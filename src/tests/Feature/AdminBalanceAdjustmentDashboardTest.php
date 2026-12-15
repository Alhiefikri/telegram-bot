<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BalanceAdjustmentRequest;
use App\Models\Customer;
use App\Models\CustomerBalanceAccount;
use App\Models\StoreBalanceEntry;
use App\Models\User;
use App\Services\StoreBalance\StoreBalanceLedger;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class AdminBalanceAdjustmentDashboardTest extends NonTransactionalDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createUsdtLedgerReadinessSchema();
    }

    public function test_owner_can_search_a_registered_customer_by_the_exact_telegram_id(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create([
            'telegram_id' => 9007199254740993,
            'first_name' => 'Exact Match',
            'username' => 'current_name',
        ]);

        $this->actingAs($owner)
            ->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '9007199254740993']))
            ->assertOk()
            ->assertSee('9007199254740993')
            ->assertSee('@current_name')
            ->assertSee('Exact Match')
            ->assertSee('Belum ada Customer dengan saldo IDR atau USDT di atas nol.')
            ->assertSee('name="_token"', false);

        $this->actingAs($owner)
            ->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '9007199254740994']))
            ->assertOk()
            ->assertSee('Customer tidak ditemukan');

        $this->assertSame(1, Customer::query()->count(), 'An unknown Telegram ID must not create a Customer.');
    }

    public function test_adjustment_dashboard_and_routes_stay_inactive_until_the_usdt_ledger_is_installed(): void
    {
        Schema::dropIfExists('customer_usdt_balance_accounting_events');
        Schema::dropIfExists('customer_usdt_balance_entries');
        Schema::dropIfExists('customer_usdt_balance_accounts');
        $owner = User::factory()->create(['role' => UserRole::Owner]);

        $this->actingAs($owner)
            ->get(route('admin.dashboard', ['tab' => 'stats']))
            ->assertOk()
            ->assertDontSee('Kelola saldo');

        $this->actingAs($owner)
            ->get(route('admin.store-balance.adjustments.index'))
            ->assertNotFound();

        $this->actingAs($owner)
            ->post(route('admin.store-balance.adjustments.previews.store'), [
                'telegram_id' => '901541',
                'amount' => '1000',
                'reason' => 'The route must remain closed before U1.',
            ])
            ->assertNotFound();
    }

    public function test_balance_adjustment_mutation_is_csrf_protected_in_production(): void
    {
        $middleware = new class($this->app, app(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        };
        $session = app('session.store');
        $session->start();
        $request = Request::create(
            route('admin.store-balance.adjustments.previews.store'),
            'POST',
            ['telegram_id' => '901541', 'amount' => '1000', 'reason' => 'CSRF boundary'],
        );
        $request->setLaravelSession($session);

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($request, fn () => response('ok'));
    }

    public function test_search_works_when_the_customer_has_no_username(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        Customer::factory()->create([
            'telegram_id' => 901542,
            'first_name' => 'No Username',
            'username' => null,
        ]);

        $this->actingAs($owner)
            ->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '901542']))
            ->assertOk()
            ->assertSee('901542')
            ->assertSee('No Username')
            ->assertSee('Username belum tersedia');
    }

    public function test_preview_is_bound_to_the_customer_snapshot_and_does_not_change_the_balance(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create([
            'telegram_id' => 9007199254740993,
            'first_name' => 'Preview Customer',
            'username' => 'before_preview',
        ]);

        $response = $this->actingAs($owner)
            ->post(route('admin.store-balance.adjustments.previews.store'), [
                'telegram_id' => '9007199254740993',
                'amount' => '12345',
                'reason' => 'Owner received the funds.',
            ])
            ->assertRedirect();
        $this->carrySessionCookie($response);

        $preview = BalanceAdjustmentRequest::query()->sole();
        $customer->update(['username' => 'changed_after_preview']);

        $this->get(route('admin.store-balance.adjustments.index', [
            'telegram_id' => '9007199254740993',
            'preview' => $preview->id,
        ]))
            ->assertOk()
            ->assertSee('9007199254740993')
            ->assertSee('@before_preview')
            ->assertSee('@changed_after_preview')
            ->assertSee('Rp 12.345')
            ->assertSee('Owner received the funds.')
            ->assertSee('Password Owner untuk tindakan ini')
            ->assertSee('name="_token"', false)
            ->assertDontSee('name="category"', false)
            ->assertDontSee('name="evidence"', false);

        $this->assertSame('pending', $preview->state);
        $this->assertDatabaseCount('store_balance_entries', 0);
        $this->assertDatabaseCount('customer_balance_accounts', 0);
        $this->assertDatabaseCount('balance_adjustment_accounting_events', 0);
    }

    public function test_owner_password_confirmation_applies_once_and_duplicate_confirmation_replays(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create(['telegram_id' => 901543, 'first_name' => 'Confirmed Customer']);

        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '901543',
            'amount' => '25000',
            'reason' => 'Adjustment approved by the Owner.',
        ])->assertRedirect();
        $this->carrySessionCookie($response);

        $preview = BalanceAdjustmentRequest::query()->sole();
        $confirmationRoute = route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id]);
        $confirmation = [
            'fingerprint' => $preview->fingerprint,
            'version' => $preview->version,
            'password' => 'owner-password',
        ];

        $response = $this->actingAs($owner)
            ->post($confirmationRoute, $confirmation)
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Penambahan saldo diterapkan'));
        $this->carrySessionCookie($response);

        $response = $this->actingAs($owner)
            ->post($confirmationRoute, $confirmation)
            ->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'diterapkan sebelumnya'));
        $this->carrySessionCookie($response);

        $this->get(route('admin.store-balance.adjustments.index', [
            'telegram_id' => '901543',
            'preview' => $preview->id,
        ]))
            ->assertOk()
            ->assertSee('Riwayat koreksi, penambahan, dan reversal IDR')
            ->assertSee('Adjustment approved by the Owner.')
            ->assertSee('DITERAPKAN')
            ->assertSee('+Rp 25.000');

        $this->assertSame('applied', $preview->fresh()->state);
        $this->assertSame(25000, (int) CustomerBalanceAccount::query()->where('customer_id', $customer->id)->value('balance'));
        $this->assertSame(1, StoreBalanceEntry::query()->count());
        $this->assertSame(1, DB::table('balance_adjustment_accounting_events')->count());
        $this->assertSame(2, DB::table('telegram_outbound_effects')->count());
    }

    public function test_owner_can_preview_and_confirm_an_exact_usdt_adjustment_once(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create(['telegram_id' => 9007199254740993, 'username' => 'usdt_customer']);

        $this->actingAs($owner)->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '9007199254740993']))
            ->assertOk()
            ->assertSee('Saldo USDT saat ini')
            ->assertSee('0 USDT')
            ->assertSee('name="currency"', false)
            ->assertSee('bukan transfer yang terverifikasi')
            ->assertSee('menduplikasi');

        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '9007199254740993',
            'currency' => 'USDT',
            'amount' => '123456789.000001',
            'reason' => 'Owner attests this adjustment.',
        ])->assertRedirect();
        $this->carrySessionCookie($response);
        $preview = BalanceAdjustmentRequest::query()->sole();
        $this->assertSame('USDT', $preview->currency);
        $this->assertSame(123456789000001, $preview->amount);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 0);

        $this->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '9007199254740993', 'preview' => $preview->id]))
            ->assertOk()
            ->assertSee('Preview penambahan USDT')
            ->assertSee('123456789.000001 USDT')
            ->assertSee('bukan transfer terverifikasi')
            ->assertSee('Password Owner untuk tindakan ini');

        $route = route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id]);
        $confirmation = ['fingerprint' => $preview->fingerprint, 'version' => $preview->version, 'password' => 'owner-password'];
        $response = $this->actingAs($owner)->post($route, array_replace($confirmation, ['password' => 'wrong-password']))
            ->assertRedirect()->assertSessionHasErrors('confirmation');
        $this->carrySessionCookie($response);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 0);
        $response = $this->actingAs($owner)->post($route, $confirmation)->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '123456789.000001 USDT'));
        $this->carrySessionCookie($response);
        $response = $this->actingAs($owner)->post($route, $confirmation)->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'diterapkan sebelumnya'));
        $this->carrySessionCookie($response);

        $this->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '9007199254740993']))
            ->assertOk()->assertSee('+123456789.000001 USDT')->assertSee('Saldo USDT saat ini');
        $this->assertDatabaseCount('customer_usdt_balance_entries', 1);
        $this->assertSame(123456789000001, (int) DB::table('customer_usdt_balance_accounts')->where('customer_id', $customer->id)->value('balance_micro'));
    }

    public function test_owner_reverses_manual_usdt_credit_with_exact_linked_debit(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create(['telegram_id' => 7104769711]);
        $lookup = ['telegram_id' => (string) $customer->telegram_id];
        $creditResponse = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), $lookup + [
            'currency' => 'USDT', 'amount' => '26000.000001', 'reason' => 'Kredit keliru',
        ])->assertRedirect();
        $this->carrySessionCookie($creditResponse);
        $credit = BalanceAdjustmentRequest::query()->sole();
        $confirmation = static fn (BalanceAdjustmentRequest $preview, string $password): array => [
            'fingerprint' => $preview->fingerprint, 'version' => $preview->version, 'password' => $password,
        ];
        $confirmRoute = static fn (BalanceAdjustmentRequest $preview): string => route('admin.store-balance.adjustments.previews.confirm', $preview);
        $this->carrySessionCookie($this->post($confirmRoute($credit), $confirmation($credit, 'owner-password'))->assertRedirect());
        $history = route('admin.store-balance.adjustments.index', $lookup);
        $this->get($history)->assertOk()->assertSee('Alasan pembatalan kredit USDT');

        $request = $lookup + ['source_id' => $credit->id, 'reason' => 'Batalkan kredit salah nominal'];
        $reversals = route('admin.store-balance.adjustments.reversals.store');
        $response = $this->post($reversals, $request)->assertRedirect();
        $this->carrySessionCookie($response);
        $reversal = BalanceAdjustmentRequest::query()->where('category', 'reversal')->sole();
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSee('Preview reversal USDT')->assertSee('26000.000001 USDT')->assertSee('Batalkan kredit salah nominal');
        $this->assertDatabaseCount('customer_usdt_balance_entries', 1);

        $this->carrySessionCookie($this->post($confirmRoute($reversal), $confirmation($reversal, 'wrong-password'))
            ->assertRedirect()->assertSessionHasErrors('confirmation'));
        $this->assertDatabaseCount('customer_usdt_balance_entries', 1);
        $this->carrySessionCookie($this->post($confirmRoute($reversal), $confirmation($reversal, 'owner-password'))
            ->assertRedirect()->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'saldo USDT sekarang 0 USDT')));
        $this->carrySessionCookie($this->post($confirmRoute($reversal), $confirmation($reversal, 'owner-password'))
            ->assertRedirect()->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'sudah diterapkan')));
        $this->post($reversals, $request)->assertRedirect()->assertSessionHasErrors('reversal');

        $this->assertDatabaseCount('customer_usdt_balance_entries', 2);
        $this->assertDatabaseHas('customer_usdt_balance_entries', [
            'kind' => 'reversal_debit', 'original_entry_id' => $credit->fresh()->usdt_ledger_entry_id,
            'amount_micro' => 26_000_000_001, 'balance_after_micro' => 0,
        ]);
        $this->assertDatabaseHas('customer_usdt_balance_accounting_events', [
            'customer_usdt_balance_entry_id' => $reversal->fresh()->usdt_ledger_entry_id,
            'debit_account' => 'customer_usdt_liability', 'credit_account' => 'owner_attested_adjustment_suspense',
        ]);
        $this->assertDatabaseHas('telegram_outbound_effects', ['source_id' => $reversal->id, 'target_type' => 'customer']);
        $this->get($history)->assertOk()->assertDontSee('Alasan pembatalan kredit USDT')->assertSee('−26000.000001 USDT');
    }

    public function test_usdt_invalid_precision_and_projection_drift_are_visible_without_affecting_idr(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $customer = Customer::factory()->create(['telegram_id' => 901550]);

        $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '901550', 'currency' => 'USDT', 'amount' => '0.0000001', 'reason' => 'Invalid precision',
        ])->assertRedirect()->assertSessionHasErrors('adjustment');
        $this->assertDatabaseCount('balance_adjustment_requests', 0);
        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '901550', 'currency' => 'USDT', 'amount' => '2.5', 'reason' => 'Check projection before confirming.',
        ])->assertRedirect();
        $this->carrySessionCookie($response);
        $preview = BalanceAdjustmentRequest::query()->sole();

        DB::table('customer_usdt_balance_accounts')->insert([
            'customer_id' => $customer->id, 'currency' => 'USDT', 'balance_micro' => 1000000,
            'version' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($owner)->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '901550', 'preview' => $preview->id]))
            ->assertOk()
            ->assertSee('Saldo USDT tidak dapat ditampilkan')
            ->assertSee('Penambahan saldo dan koreksi USDT dinonaktifkan')
            ->assertSee('Saldo Rupiah saat ini')
            ->assertSee('Konfirmasi ditahan')
            ->assertDontSee('Konfirmasi penambahan')
            ->assertDontSee('1 USDT');
    }

    public function test_unknown_invalid_and_non_owner_submissions_never_create_or_credit_a_customer(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $finance = User::factory()->create(['role' => UserRole::Finance]);
        $customer = Customer::factory()->create(['telegram_id' => 901544]);

        $this->actingAs($owner)
            ->post(route('admin.store-balance.adjustments.previews.store'), [
                'telegram_id' => '901545',
                'amount' => '1000',
                'reason' => 'Unknown customer must stop here.',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors();

        $this->actingAs($owner)
            ->post(route('admin.store-balance.adjustments.previews.store'), [
                'telegram_id' => '9007199254740993123',
                'amount' => '1000',
                'reason' => 'Out of range must stop here.',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors();

        $this->actingAs($finance)
            ->get(route('admin.store-balance.adjustments.index'))
            ->assertForbidden();

        $this->actingAs($finance)
            ->get(route('admin.dashboard', ['tab' => 'stats']))
            ->assertForbidden();

        $this->actingAs($finance)
            ->post(route('admin.store-balance.adjustments.previews.store'), [
                'telegram_id' => '901544',
                'amount' => '1000',
                'reason' => 'Non-owner must stop here.',
            ])
            ->assertForbidden();

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(0, BalanceAdjustmentRequest::query()->count());
        $this->assertSame(0, StoreBalanceEntry::query()->count());
        $this->assertSame(0, CustomerBalanceAccount::query()->count());
        $this->assertSame(901544, (int) $customer->telegram_id);
    }

    public function test_customer_adjustment_history_is_paginated_and_marks_reversal_direction(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $customer = Customer::factory()->create(['telegram_id' => 901548]);
        $now = now();

        for ($index = 0; $index < 21; $index++) {
            $reversal = $index === 20;
            DB::table('balance_adjustment_requests')->insert([
                'id' => (string) Str::uuid(),
                'customer_id' => $customer->id,
                'owner_user_id' => $owner->id,
                'telegram_id' => '901548',
                'username' => null,
                'session_binding' => hash('sha256', 'history-session-'.$index),
                'credential_binding' => hash('sha256', 'history-credential-'.$index),
                'mode' => 'single_owner',
                'currency' => 'IDR',
                'amount' => $reversal ? 30000 : 1000 + $index,
                'reason' => 'Dashboard history item '.$index,
                'category' => $reversal ? 'reversal' : 'owner_attested',
                'source_id' => null,
                'receipt_fingerprint' => null,
                'fingerprint' => hash('sha256', 'history-fingerprint-'.$index),
                'version' => 1,
                'state' => 'pending',
                'ledger_entry_id' => null,
                'expires_at' => $now->copy()->addMinutes(5),
                'resolved_at' => null,
                'created_at' => $now->copy()->addSeconds($index),
                'updated_at' => $now->copy()->addSeconds($index),
            ]);
        }

        $this->actingAs($owner)
            ->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '901548']))
            ->assertOk()
            ->assertSee('−Rp 30.000')
            ->assertSee('history_page=2')
            ->assertDontSee('Dashboard history item 0');

        $this->actingAs($owner)
            ->get(route('admin.store-balance.adjustments.index', [
                'telegram_id' => '901548',
                'history_page' => 2,
            ]))
            ->assertOk()
            ->assertSee('Dashboard history item 0');
    }

    public function test_owner_creates_and_confirms_a_linked_reversal_from_the_customer_history(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create(['telegram_id' => 901550, 'first_name' => 'Reversal Customer']);

        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '901550',
            'amount' => '5000',
            'reason' => 'Owner received the funds.',
        ])->assertRedirect();
        $this->carrySessionCookie($response);
        $credit = BalanceAdjustmentRequest::query()->where('category', 'owner_attested')->sole();

        $response = $this->actingAs($owner)->post(
            route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $credit->id]),
            ['fingerprint' => $credit->fingerprint, 'version' => 1, 'password' => 'owner-password'],
        )->assertRedirect();
        $this->carrySessionCookie($response);

        $this->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '901550']))
            ->assertOk()
            ->assertSee('aria-label="Reversal penuh penyesuaian ini"', false);

        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.reversals.store'), [
            'source_id' => $credit->id,
            'telegram_id' => '901550',
        ])->assertRedirect();
        $this->carrySessionCookie($response);

        $reversal = BalanceAdjustmentRequest::query()->where('category', 'reversal')->sole();
        $this->assertSame($credit->id, $reversal->source_id);
        $this->assertSame(5000, $reversal->amount);
        $this->assertSame('pending', $reversal->state);

        $this->get(route('admin.store-balance.adjustments.index', [
            'telegram_id' => '901550',
            'preview' => $reversal->id,
        ]))
            ->assertOk()
            ->assertSee('Preview reversal IDR')
            ->assertSee('Konfirmasi reversal')
            ->assertSee('Adjustment asal')
            ->assertSee('Rp 5.000 · Owner received the funds.');

        $response = $this->actingAs($owner)->post(
            route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $reversal->id]),
            ['fingerprint' => $reversal->fingerprint, 'version' => 1, 'password' => 'owner-password'],
        )->assertRedirect()
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Reversal saldo diterapkan'));
        $this->carrySessionCookie($response);

        $this->assertSame('applied', $reversal->fresh()->state);
        $this->assertSame(0, (int) CustomerBalanceAccount::query()->where('customer_id', $customer->id)->value('balance'));
        $this->assertSame(2, StoreBalanceEntry::query()->count());

        $this->get(route('admin.store-balance.adjustments.index', ['telegram_id' => '901550']))
            ->assertOk()
            ->assertSee('−Rp 5.000')
            ->assertSee('REVERSAL')
            ->assertDontSee('aria-label="Reversal penuh penyesuaian ini"', false);
    }

    public function test_wrong_owner_password_leaves_the_preview_pending_without_crediting_balance(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create(['telegram_id' => 901546]);

        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '901546',
            'amount' => '7000',
            'reason' => 'Wrong password keeps this pending.',
        ])->assertRedirect();
        $this->carrySessionCookie($response);

        $preview = BalanceAdjustmentRequest::query()->sole();
        $response = $this->actingAs($owner)->post(
            route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id]),
            [
                'fingerprint' => $preview->fingerprint,
                'version' => $preview->version,
                'password' => 'wrong-password',
            ],
        )->assertRedirect();
        $this->carrySessionCookie($response);

        $this->get(route('admin.store-balance.adjustments.index', ['preview' => $preview->id]))
            ->assertOk()
            ->assertSee('Password Owner tidak cocok')
            ->assertSee('Preview masih menunggu konfirmasi');

        $this->assertSame('pending', $preview->fresh()->state);
        $this->assertSame(0, StoreBalanceEntry::query()->count());
        $this->assertSame(0, (int) CustomerBalanceAccount::query()->where('customer_id', $customer->id)->value('balance'));
    }

    public function test_balance_tracking_paginates_customers_with_positive_balances(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $customers = Customer::factory()->count(22)->create();

        foreach ($customers as $index => $customer) {
            $balance = $index === 21 ? 0 : 20000 - $index;
            $accountId = DB::table('customer_balance_accounts')->insertGetId([
                'customer_id' => $customer->id,
                'balance' => $balance,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($balance > 0) {
                DB::table('store_balance_entries')->insert([
                    'customer_balance_account_id' => $accountId,
                    'kind' => 'top_up_credit',
                    'amount' => $balance,
                    'balance_after' => $balance,
                    'source_type' => 'balance_top_up',
                    'source_id' => 'dashboard-directory-'.$index,
                    'idempotency_key' => 'dashboard-directory-'.$index,
                    'created_at' => now(),
                ]);
            }
        }

        $response = $this->actingAs($owner)->get(route('admin.store-balance.adjustments.index'))->assertOk();
        $this->assertSame(20, substr_count($response->getContent(), 'aria-label="Lihat saldo'));
        $response->assertSee('Pemantauan Store Balance')
            ->assertSee('balances_page=2')
            ->assertDontSee((string) $customers[21]->telegram_id);

        $this->actingAs($owner)->get(route('admin.store-balance.adjustments.index', ['balances_page' => 2]))
            ->assertOk()
            ->assertSee((string) $customers[20]->telegram_id)
            ->assertDontSee((string) $customers[21]->telegram_id);
    }

    public function test_balance_tracking_shows_both_currencies_once_and_flags_frozen_or_unverified_usdt(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $both = Customer::factory()->create(['first_name' => 'Customer Dua Mata Uang']);
        $usdtOnly = Customer::factory()->create(['first_name' => 'Customer USDT Saja', 'telegram_id' => null]);
        $drifted = Customer::factory()->create(['first_name' => 'Customer Saldo Tidak Cocok']);

        app(StoreBalanceLedger::class)->creditTopUp($both, 32100, 'directory-both-idr', 'directory-both-idr');
        foreach ([[$both, 1250001, 1250001, null], [$usdtOnly, 2, 2, 'funding_review'], [$drifted, 0, 7654321, null]] as [$customer, $balance, $latest, $frozen]) {
            $accountId = DB::table('customer_usdt_balance_accounts')->insertGetId([
                'customer_id' => $customer->id,
                'balance_micro' => $balance,
                'version' => 1,
                'frozen_reason' => $frozen,
            ]);
            DB::table('customer_usdt_balance_entries')->insert([
                'customer_usdt_balance_account_id' => $accountId,
                'account_sequence' => 1,
                'kind' => 'funding_credit',
                'amount_micro' => $latest,
                'balance_after_micro' => $latest,
                'source_type' => 'directory_test',
                'source_id' => (string) $customer->id,
                'idempotency_key' => 'directory-usdt',
                'request_fingerprint' => hash('sha256', (string) $customer->id),
                'created_at' => now(),
            ]);
        }

        $response = $this->actingAs($owner)->get(route('admin.store-balance.adjustments.index'))
            ->assertOk()
            ->assertSeeInOrder(['Customer Dua Mata Uang', 'Rp 32.100', '1.250001 USDT'])
            ->assertSeeInOrder(['Customer USDT Saja', 'Belum memiliki Telegram ID.', 'Rp 0', '0.000002 USDT', 'Dibekukan'])
            ->assertSeeInOrder(['Customer Saldo Tidak Cocok', 'Perlu rekonsiliasi'])
            ->assertDontSee('7.654321 USDT');

        $this->assertSame(1, substr_count($response->getContent(), 'Lihat saldo Customer Dua Mata Uang'));
    }

    public function test_projection_drift_hides_amounts_and_holds_an_open_confirmation(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create([
            'telegram_id' => 901549,
            'first_name' => 'Drifted Balance Customer',
        ]);

        $response = $this->actingAs($owner)->post(route('admin.store-balance.adjustments.previews.store'), [
            'telegram_id' => '901549',
            'amount' => '7000',
            'reason' => 'Projection must be checked before applying.',
        ])->assertRedirect();
        $this->carrySessionCookie($response);
        $preview = BalanceAdjustmentRequest::query()->sole();

        app(StoreBalanceLedger::class)->creditTopUp($customer, 5000, 'dashboard-drift-fixture', 'dashboard-drift-fixture');
        DB::table('customer_balance_accounts')->where('customer_id', $customer->id)->update(['balance' => 0]);

        $this->get(route('admin.store-balance.adjustments.index', [
            'telegram_id' => '901549',
            'preview' => $preview->id,
        ]))
            ->assertOk()
            ->assertSee('Saldo Rupiah tidak dapat ditampilkan')
            ->assertSee('Penambahan saldo dan koreksi IDR dinonaktifkan')
            ->assertSee('Perlu rekonsiliasi')
            ->assertDontSee('Saldo Rupiah saat ini')
            ->assertDontSee('Rp 5.000')
            ->assertDontSee('Konfirmasi penambahan');

        $response = $this->actingAs($owner)->post(
            route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id]),
            [
                'fingerprint' => $preview->fingerprint,
                'version' => $preview->version,
                'password' => 'owner-password',
            ],
        )->assertRedirect();
        $this->carrySessionCookie($response);

        $this->get(route('admin.store-balance.adjustments.index', ['preview' => $preview->id]))
            ->assertOk()
            ->assertSee('Saldo tidak dapat diverifikasi dengan ledger');

        $this->assertSame('pending', $preview->fresh()->state);
        $this->assertSame(0, (int) CustomerBalanceAccount::query()->where('customer_id', $customer->id)->value('balance'));
        $this->assertSame(1, StoreBalanceEntry::query()->count());
        $this->assertSame(0, DB::table('balance_adjustment_accounting_events')->count());
    }

    public function test_exact_idr_target_requires_passkey_even_with_correct_owner_password(): void
    {
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $customer = Customer::factory()->create(['telegram_id' => 904101, 'locale' => 'en']);
        app(StoreBalanceLedger::class)->creditTopUp($customer, 9007199254740993, 'target-idr-funding', 'target-idr-funding');

        $this->actingAs($owner);
        $preview = $this->createTargetPreview($customer, 'IDR', '9007199254740000');
        $this->get(route('admin.store-balance.adjustments.index', ['preview' => $preview->id]))
            ->assertOk()
            ->assertSeeInOrder(['Saldo sebelum', 'Rp 9.007.199.254.740.993', 'Saldo akhir', 'Rp 9.007.199.254.740.000', 'Selisih saldo', '−Rp 993'])
            ->assertDontSee('Password Owner untuk tindakan ini');

        $confirm = route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id]);
        $payload = ['fingerprint' => $preview->fingerprint, 'version' => $preview->version, 'password' => 'owner-password'];
        $this->post($confirm, $payload)->assertRedirect()->assertSessionHasErrors([
            'confirmation' => 'Konfirmasi koreksi saldo memerlukan passkey Owner yang aktif. Daftarkan passkey di Kelola passkey Owner.',
        ]);
        $this->assertSame('pending', $preview->fresh()->state);
        $this->assertDatabaseCount('store_balance_entries', 1);

        $this->assertSame(9007199254740993, app(StoreBalanceLedger::class)->snapshot($customer)->balance());
        $this->assertDatabaseMissing('balance_adjustment_accounting_events', ['request_id' => $preview->id]);
    }

    public function test_target_requires_owner_and_disallows_negative_numeric_json_or_submicro_values(): void
    {
        $customer = Customer::factory()->create(['telegram_id' => 904104]);
        $route = route('admin.store-balance.adjustments.targets.store');
        $body = ['telegram_id' => (string) $customer->telegram_id, 'currency' => 'USDT', 'reason' => 'Saldo sebelum rekonsiliasi'];

        $this->actingAs(User::factory()->create(['role' => UserRole::Finance]))
            ->post($route, $body + ['desired_balance' => '1'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        foreach (['-1', 1, '0.0000001'] as $invalid) {
            $this->postJson($route, $body + ['desired_balance' => $invalid])->assertRedirect()->assertSessionHasErrors('target');
        }
        $this->assertDatabaseCount('balance_adjustment_requests', 0);
    }

    public function test_confirmation_rejects_both_credentials_or_an_oversized_assertion(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']));
        $customer = Customer::factory()->create(['telegram_id' => 904105]);
        $preview = $this->createTargetPreview($customer, 'IDR', '1000');
        $route = route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id]);
        $payload = ['fingerprint' => $preview->fingerprint, 'version' => $preview->version, 'passkey' => [
            'id' => 'dGVzdA', 'clientDataJSON' => 'e30', 'authenticatorData' => 'dGVzdA', 'signature' => 'dGVzdA',
        ]];

        $this->postJson($route, $payload + ['password' => 'owner-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $payload['passkey']['signature'] = str_repeat('A', 2049);
        $this->postJson($route, $payload)->assertUnprocessable()->assertJsonValidationErrors('passkey.signature');
        $this->assertSame('pending', $preview->fresh()->state);
        $this->assertDatabaseCount('store_balance_entries', 0);
    }

    private function createTargetPreview(Customer $customer, string $currency, string $target): BalanceAdjustmentRequest
    {
        $response = $this->post(route('admin.store-balance.adjustments.targets.store'), [
            'telegram_id' => (string) $customer->telegram_id, 'currency' => $currency,
            'desired_balance' => $target, 'reason' => 'Koreksi setelah rekonsiliasi',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->carrySessionCookie($response);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return BalanceAdjustmentRequest::query()->findOrFail($query['preview']);
    }

    private function carrySessionCookie(TestResponse $response): void
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie, 'The browser session cookie should be returned after an admin request.');
        $this->withCookie(config('session.cookie'), $cookie->getValue());
    }

    private function createUsdtLedgerReadinessSchema(): void
    {
        foreach ([
            'customer_usdt_balance_accounts',
            'customer_usdt_balance_entries',
            'customer_usdt_balance_accounting_events',
        ] as $tableName) {
            if (Schema::hasTable($tableName)) {
                continue;
            }

            Schema::create($tableName, static function (Blueprint $table): void {
                $table->id();
            });
        }
    }
}

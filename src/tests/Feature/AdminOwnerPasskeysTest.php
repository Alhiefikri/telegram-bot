<?php

namespace Tests\Feature;

use App\Enums\StoreBalanceEntryKind;
use App\Enums\UsdtBalanceEntryKind;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BalanceAdjustmentRequest;
use App\Models\Customer;
use App\Models\CustomerBalanceAccount;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\StoreBalance\StoreBalanceActivityService;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\UsdtBalance\CustomerUsdtActivityService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class AdminOwnerPasskeysTest extends NonTransactionalDatabaseTestCase
{
    private const RP_ID = 'passkeys.example.test';

    private const ORIGIN = 'https://'.self::RP_ID.':8443';

    private const PASSWORD = 'owner-passkey-test-password';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => self::ORIGIN, 'services.telegram.admin_telegram_chat_id' => '998877']);
        Queue::fake();
        $this->withoutVite();
        $this->withCredentials();
        foreach (['customer_usdt_balance_accounts', 'customer_usdt_balance_entries', 'customer_usdt_balance_accounting_events'] as $table) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, fn (Blueprint $table) => $table->id());
            }
        }
    }

    public function test_enrollment_and_revocation_require_a_fresh_owner_password(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $this->get($this->url('admin.owner-passkeys.index'))->assertForbidden();
        $owner = $this->signInOwner();
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $this->jsonPost('admin.owner-passkeys.enrollment.options', ['label' => 'Bitwarden'])->assertUnprocessable();

        $bitwarden = $this->startEnrollment('Bitwarden');
        $attestation = $this->attestation($bitwarden);
        $this->jsonPost('admin.owner-passkeys.enrollment.store', $attestation)->assertCreated();
        $this->jsonPost('admin.owner-passkeys.enrollment.store', $attestation)->assertUnprocessable();
        $this->enroll('Google Password Manager');
        $this->get($this->url('admin.owner-passkeys.index'))->assertOk()->assertSee('Bitwarden')->assertSee('Google Password Manager');

        $record = DB::table('owner_passkey_credentials')->where('label', 'Bitwarden')->value('id');
        $url = $this->url('admin.owner-passkeys.destroy', ['credential' => $record]);
        $this->carrySession($this->delete($url, ['password' => 'wrong'])->assertSessionHasErrors('passkey'));
        $this->assertDatabaseHas('owner_passkey_credentials', ['id' => $record, 'revoked_at' => null]);
        $this->carrySession($this->delete($url, ['password' => self::PASSWORD])->assertSessionHas('status'));
        $this->get($this->url('admin.owner-passkeys.index'))->assertOk()->assertSeeInOrder(['Google Password Manager', 'Bitwarden', 'Dicabut']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $owner->id, 'action' => 'balance.adjustment.passkey.revoked']);
        $this->assertDatabaseHas('owner_passkey_credentials', ['id' => $record, 'credential_id' => null, 'public_key' => null]);
    }

    public function test_each_separately_enrolled_key_can_confirm_and_revocation_disables_an_in_flight_key(): void
    {
        $this->signInOwner();
        $bitwarden = $this->enroll('Bitwarden');
        $google = $this->enroll('Google Password Manager');
        $customer = Customer::factory()->create(['telegram_id' => 901543]);

        $first = $this->preview($customer, '25000');
        $options = $this->assertionOptions($first);
        $this->assertEqualsCanonicalizing([$bitwarden['id'], $google['id']], array_column($options['allowCredentials'], 'id'));
        $wrongKey = $this->assertion($google, $options['challenge']);
        $wrongKey['id'] = $bitwarden['id'];
        $this->confirm($first, $wrongKey)->assertUnprocessable();
        $this->assertBalance($customer, 0);

        $firstProof = $this->assertion($bitwarden, $this->assertionOptions($first)['challenge'], counter: 1);
        $this->confirm($first, $firstProof)->assertOk()->assertJsonStructure(['redirect']);
        $this->confirm($first, $firstProof)->assertUnprocessable();
        $this->assertBalance($customer, 25000);

        $second = $this->preview($customer, '17000');
        $challenge = $this->assertionOptions($second)['challenge'];
        $this->confirm($second, $this->assertion($bitwarden, $challenge, counter: 1))->assertUnprocessable();
        $this->assertBalance($customer, 25000);
        $this->confirm($second, $this->assertion($google, $this->assertionOptions($second)['challenge']))->assertOk();
        $this->assertBalance($customer, 17000);

        $third = $this->preview($customer, '0');
        $challenge = $this->assertionOptions($third)['challenge'];
        $record = DB::table('owner_passkey_credentials')->where('label', 'Bitwarden')->value('id');
        $this->carrySession($this->delete($this->url('admin.owner-passkeys.destroy', ['credential' => $record]), ['password' => self::PASSWORD])
            ->assertSessionHas('status'));
        $this->confirm($third, $this->assertion($bitwarden, $challenge, counter: 2))->assertUnprocessable();
        $this->assertBalance($customer, 17000);
        $this->confirm($third, $this->assertion($google, $this->assertionOptions($third)['challenge']))->assertOk();
        $this->assertBalance($customer, 0);
    }

    public function test_assertion_requires_the_exact_origin_request_session_and_uv_before_it_can_change_balance(): void
    {
        $this->signInOwner();
        $key = $this->enroll('Bitwarden');
        $customer = Customer::factory()->create(['telegram_id' => 901543]);
        $first = $this->preview($customer, '25000');
        $other = $this->preview($customer, '40000');

        $options = $this->assertionOptions($first);
        $this->assertSame('required', $options['userVerification']);
        $proof = $this->assertion($key, $options['challenge']);
        $this->confirm($other, $proof)->assertUnprocessable();
        $sameSession = $this->sessionCookie;
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->confirm($first, $proof)->assertUnprocessable();
        $this->withCookie(config('session.cookie'), $sameSession);

        $wrongOrigin = $this->assertion($key, $options['challenge'], origin: 'https://'.self::RP_ID);
        $this->confirm($first, $wrongOrigin)->assertUnprocessable();
        $this->confirm($first, $proof)->assertUnprocessable();

        $challenge = $this->assertionOptions($first)['challenge'];
        $this->confirm($first, $this->assertion($key, $challenge, flags: 0x01))->assertUnprocessable();
        $this->confirm($first, $this->assertion($key, $challenge))->assertUnprocessable();

        $challenge = $this->assertionOptions($first)['challenge'];
        $this->confirm($first, $this->assertion($key, $challenge, rpId: 'other.example.test'))->assertUnprocessable();

        $challenge = $this->assertionOptions($first)['challenge'];
        $this->travel(121)->seconds();
        $this->confirm($first, $this->assertion($key, $challenge))->assertUnprocessable();
        $this->assertSame('pending', $first->fresh()->state);
        $this->assertBalance($customer, 0);
        $this->confirm($first, $this->assertion($key, $this->assertionOptions($first)['challenge']))->assertOk();
        $this->assertBalance($customer, 25000);
    }

    public function test_an_attestation_without_user_verification_consumes_the_enrollment_challenge(): void
    {
        $this->signInOwner();
        $key = $this->startEnrollment('Bitwarden');
        $this->jsonPost('admin.owner-passkeys.enrollment.store', $this->attestation($key, flags: 0x41))->assertUnprocessable();
        $this->jsonPost('admin.owner-passkeys.enrollment.store', $this->attestation($key))->assertUnprocessable();
        $this->get($this->url('admin.owner-passkeys.index'))->assertOk()->assertSee('Belum ada passkey.');
    }

    public function test_verified_passkey_posts_only_the_exact_idr_delta_and_applied_audit_once(): void
    {
        $this->signInOwner();
        $key = $this->enroll('Bitwarden');
        $customer = Customer::factory()->create(['telegram_id' => 904201, 'locale' => 'en']);
        app(StoreBalanceLedger::class)->creditTopUp($customer, 9007199254740993, 'target-idr-funding', 'target-idr-funding');
        $preview = $this->preview($customer, '9007199254740000');
        $proof = $this->assertion($key, $this->assertionOptions($preview)['challenge']);
        $this->confirm($preview, $proof)->assertOk();
        $this->confirm($preview, $proof)->assertUnprocessable();

        $posting = $preview->fresh()->ledgerEntry;
        $this->assertSame(StoreBalanceEntryKind::AdminBalanceCorrectionDebit, $posting->kind);
        $this->assertSame(993, (int) $posting->amount);
        $this->assertBalance($customer, 9007199254740000);
        $this->assertDatabaseCount('store_balance_entries', 2);
        $this->assertDatabaseHas('balance_adjustment_accounting_events', [
            'request_id' => $preview->id, 'ledger_entry_id' => $posting->id, 'amount' => 993,
            'debit_account' => 'customer_idr_liability', 'credit_account' => 'correction_suspense',
        ]);
        $audit = AuditLog::query()->where('action', 'balance.adjustment.applied')->where('subject_id', $preview->id)->sole();
        $this->assertSame(-993, $audit->new_values['delta']);
        $this->assertSame('passkey', $audit->new_values['confirmation_method']);
        $notice = TelegramOutboundEffect::query()->where('telegram_chat_id', (string) $customer->telegram_id)->sole();
        $this->assertSame('Your balance was adjusted by −Rp 993. New balance: Rp 9.007.199.254.740.000.', $notice->outcome_metadata['message']);
        $activity = collect(app(StoreBalanceActivityService::class)->firstPage($customer)->items)->firstWhere('id', $posting->id);
        $this->assertSame('balance_correction', $activity->kind);
        $this->assertSame(-993, $activity->signedAmount);
    }

    public function test_passkey_corrects_usdt_in_micro_units_and_can_set_balance_to_zero(): void
    {
        $this->signInOwner();
        $key = $this->enroll('Bitwarden');
        $customer = Customer::factory()->create(['telegram_id' => 904202]);
        $credit = $this->preview($customer, '2.000001', 'USDT');
        $this->assertDatabaseCount('customer_usdt_balance_entries', 0);
        $this->confirm($credit, $this->assertion($key, $this->assertionOptions($credit)['challenge']))->assertOk();

        $debit = $this->preview($customer, '0.000000', 'USDT');
        $this->get($this->url('admin.store-balance.adjustments.index', ['preview' => $debit->id]))
            ->assertOk()
            ->assertSeeInOrder(['Saldo sebelum', '2.000001 USDT', 'Saldo akhir', '0 USDT', 'Selisih saldo', '−2.000001 USDT']);
        $this->confirm($debit, $this->assertion($key, $this->assertionOptions($debit)['challenge']))->assertOk();

        $credited = $credit->fresh()->usdtLedgerEntry;
        $debited = $debit->fresh()->usdtLedgerEntry;
        $this->assertSame(UsdtBalanceEntryKind::OwnerBalanceCorrectionCredit, $credited->kind);
        $this->assertSame(UsdtBalanceEntryKind::OwnerBalanceCorrectionDebit, $debited->kind);
        $this->assertSame(2_000_001, (int) $debited->amount_micro);
        $this->assertSame(0, (int) $debited->balance_after_micro);
        $this->assertDatabaseHas('customer_usdt_balance_accounts', ['customer_id' => $customer->id, 'balance_micro' => 0, 'version' => 2]);
        $this->assertDatabaseHas('customer_usdt_balance_accounting_events', [
            'customer_usdt_balance_entry_id' => $credited->id, 'amount_micro' => 2_000_001,
            'debit_account' => 'correction_suspense', 'credit_account' => 'customer_usdt_liability',
        ]);
        $this->assertDatabaseHas('customer_usdt_balance_accounting_events', [
            'customer_usdt_balance_entry_id' => $debited->id, 'amount_micro' => 2_000_001,
            'debit_account' => 'customer_usdt_liability', 'credit_account' => 'correction_suspense',
        ]);
        $activity = collect(app(CustomerUsdtActivityService::class)->firstPage($customer)->items)->firstWhere('cursorId', $debited->id);
        $this->assertSame(-2_000_001, $activity->signedMicro);
    }

    public function test_a_valid_passkey_cannot_confirm_a_preview_after_an_intervening_debit_and_credit(): void
    {
        $this->signInOwner();
        $key = $this->enroll('Bitwarden');
        $customer = Customer::factory()->create(['telegram_id' => 904203]);
        $ledger = app(StoreBalanceLedger::class);
        $ledger->creditTopUp($customer, 4000, 'aba-funding', 'aba-funding');
        $preview = $this->preview($customer, '1000');
        $proof = $this->assertion($key, $this->assertionOptions($preview)['challenge']);
        $ledger->debit($customer, 500, 'order', 'aba-purchase', 'aba-purchase');
        $ledger->creditTopUp($customer, 500, 'aba-replenishment', 'aba-replenishment');

        $this->get($this->url('admin.store-balance.adjustments.index', ['preview' => $preview->id]))
            ->assertOk()->assertSee('PERLU PREVIEW BARU')->assertDontSee('Konfirmasi dengan passkey');
        $this->confirm($preview, $proof)->assertUnprocessable()
            ->assertJsonPath('message', 'Saldo atau riwayat ledger berubah sejak preview dibuat. Buat preview baru.');
        $this->assertDatabaseCount('store_balance_entries', 3);
        $this->assertDatabaseMissing('balance_adjustment_accounting_events', ['request_id' => $preview->id]);
        $this->assertBalance($customer, 4000);
    }

    public function test_owner_without_an_enrolled_key_cannot_start_correction_confirmation(): void
    {
        $this->signInOwner();
        $customer = Customer::factory()->create(['telegram_id' => 904204]);
        $preview = $this->preview($customer, '1000');

        $this->jsonPost('admin.store-balance.adjustments.previews.passkey-options', [
            'fingerprint' => $preview->fingerprint, 'version' => $preview->version,
        ], ['adjustment' => $preview->id])->assertUnprocessable()
            ->assertJsonPath('message', 'Belum ada passkey aktif. Daftarkan passkey di Kelola passkey Owner.');
        $this->assertBalance($customer, 0);
    }

    private string $sessionCookie;

    private function signInOwner(): User
    {
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => self::PASSWORD]);
        $this->actingAs($owner);
        $this->carrySession($this->get($this->url('admin.owner-passkeys.index'))->assertOk());

        return $owner;
    }

    private function startEnrollment(string $label): array
    {
        $options = $this->jsonPost('admin.owner-passkeys.enrollment.options', ['label' => $label, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('publicKey.authenticatorSelection.userVerification', 'required')->json('publicKey');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $id = random_bytes(16);

        return ['privateKey' => $key, 'rawId' => $id, 'id' => $this->encode($id), 'options' => $options];
    }

    private function enroll(string $label): array
    {
        $key = $this->startEnrollment($label);
        $this->jsonPost('admin.owner-passkeys.enrollment.store', $this->attestation($key))->assertCreated();

        return $key;
    }

    private function attestation(array $key, int $flags = 0x45): array
    {
        $point = openssl_pkey_get_details($key['privateKey'])['ec'];
        // CBOR COSE EC2 / ES256 key with the actual P-256 public coordinates.
        $coseKey = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20".str_pad($point['x'], 32, "\0", STR_PAD_LEFT)
            ."\x22\x58\x20".str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $authData = $this->authData($flags, 0).str_repeat("\0", 16).pack('n', strlen($key['rawId'])).$key['rawId'].$coseKey;
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58".chr(strlen($authData)).$authData;

        return [
            'id' => $key['id'],
            'clientDataJSON' => $this->encode($this->clientData('create', $key['options']['challenge'], self::ORIGIN)),
            'attestationObject' => $this->encode($attestation),
        ];
    }

    private function assertion(array $key, string $challenge, int $flags = 0x05, int $counter = 0, string $origin = self::ORIGIN, string $rpId = self::RP_ID): array
    {
        $clientData = $this->clientData('get', $challenge, $origin);
        $authData = $this->authData($flags, $counter, $rpId);
        $this->assertTrue(openssl_sign($authData.hash('sha256', $clientData, true), $signature, $key['privateKey'], OPENSSL_ALGO_SHA256));

        return [
            'id' => $key['id'], 'clientDataJSON' => $this->encode($clientData), 'authenticatorData' => $this->encode($authData),
            'signature' => $this->encode($signature), 'userHandle' => $key['options']['user']['id'],
        ];
    }

    private function authData(int $flags, int $counter, string $rpId = self::RP_ID): string
    {
        return hash('sha256', $rpId, true).chr($flags).pack('N', $counter);
    }

    private function clientData(string $type, string $challenge, string $origin): string
    {
        return json_encode(['type' => 'webauthn.'.$type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR);
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function preview(Customer $customer, string $desired, string $currency = 'IDR'): BalanceAdjustmentRequest
    {
        $response = $this->post($this->url('admin.store-balance.adjustments.targets.store'), [
            'telegram_id' => (string) $customer->telegram_id, 'desired_balance' => $desired, 'currency' => $currency, 'reason' => 'Verified Owner correction',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->carrySession($response);
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return BalanceAdjustmentRequest::query()->findOrFail($query['preview']);
    }

    private function assertionOptions(BalanceAdjustmentRequest $preview): array
    {
        return $this->jsonPost('admin.store-balance.adjustments.previews.passkey-options', [
            'fingerprint' => $preview->fingerprint, 'version' => $preview->version,
        ], ['adjustment' => $preview->id])->assertOk()->json('publicKey');
    }

    private function confirm(BalanceAdjustmentRequest $preview, array $passkey): TestResponse
    {
        return $this->jsonPost('admin.store-balance.adjustments.previews.confirm', [
            'fingerprint' => $preview->fingerprint, 'version' => $preview->version, 'passkey' => $passkey,
        ], ['adjustment' => $preview->id]);
    }

    private function assertBalance(Customer $customer, int $balance): void
    {
        $this->assertSame($balance, (int) CustomerBalanceAccount::query()->where('customer_id', $customer->id)->value('balance'));
    }

    private function jsonPost(string $route, array $data, array $parameters = []): TestResponse
    {
        $response = $this->postJson($this->url($route, $parameters), $data);
        $this->carrySession($response);

        return $response;
    }

    private function carrySession(TestResponse $response): void
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->sessionCookie = $cookie->getValue();
        $this->withCookie(config('session.cookie'), $this->sessionCookie);
    }

    private function url(string $route, array $parameters = []): string
    {
        return self::ORIGIN.route($route, $parameters, absolute: false);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AgentBalanceCredential;
use App\Models\BalanceAdjustmentRequest;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class AgentBalanceProposalTest extends NonTransactionalDatabaseTestCase
{
    private const API = 'agent.balance-proposals.store';

    private const INDEX = 'admin.store-balance.agent-proposals.index';

    private const ISSUE = 'admin.store-balance.agent-proposals.credentials.store';

    private const REVOKE = 'admin.store-balance.agent-proposals.credentials.revoke';

    private const PREVIEW = 'admin.store-balance.agent-proposals.preview';

    private const TELEGRAM_ID = '9007199254740993';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Queue::fake();
        config(['services.telegram.admin_telegram_chat_id' => '998877']);
    }

    public function test_proposals_require_bearer_auth_and_credential_management_requires_owner(): void
    {
        $this->postJson(route(self::API), $this->credit())->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->getJson(route(self::API))->assertMethodNotAllowed();
        $this->get(route(self::INDEX))->assertRedirect(route('admin.login'));

        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $this->get(route(self::INDEX))->assertForbidden();
        $this->post(route(self::ISSUE), ['label' => 'Support workflow', 'lifetime_hours' => 24])->assertForbidden();
        $this->delete(route(self::REVOKE, 1))->assertForbidden();
        $this->post(route(self::PREVIEW, (string) Str::uuid()))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $this->postJson(route(self::API), $this->credit())->assertUnauthorized();

        $this->assertDatabaseCount('agent_balance_credentials', 0);
        $this->assertDatabaseCount('agent_balance_proposals', 0);
    }

    public function test_agent_can_submit_but_never_learns_customer_or_source_existence_or_posts_money(): void
    {
        Customer::factory()->create(['telegram_id' => self::TELEGRAM_ID]);
        [$token, $credential] = $this->issue();
        Auth::guard('web')->logout();

        foreach ([
            $this->credit(),
            $this->credit(['telegram_id' => '9007199254740994']),
            $this->credit(['currency' => 'USDT', 'amount' => '123456789.000001']),
            [
                'operation' => 'reversal', 'telegram_id' => self::TELEGRAM_ID, 'currency' => 'USDT',
                'source_id' => (string) Str::uuid(), 'reason' => 'Review original adjustment.',
            ],
        ] as $payload) {
            $response = $this->submit($token, $payload)->assertCreated();
            $proposalId = $response->json('proposal_id');
            $this->assertTrue(Str::isUuid($proposalId));
            $response->assertExactJson(['proposal_id' => $proposalId]);
            $this->assertDatabaseHas('audit_logs', ['action' => 'balance.agent_proposal.submitted', 'subject_id' => $proposalId, 'user_id' => null]);
            $this->assertDatabaseHas('agent_balance_proposals', ['id' => $proposalId, 'credential_id' => $credential->id]);
        }

        $this->submit($token, $this->credit(['currency' => 'USDT', 'amount' => '1.0000001']))->assertUnprocessable();
        $this->submit($token, $this->credit(['amount' => 25000]))->assertUnprocessable();
        $this->submit($token, $this->credit(['operation' => 'reversal', 'source_id' => (string) Str::uuid()]))->assertUnprocessable();
        $this->post(route(self::PREVIEW, $proposalId), [], ['Authorization' => 'Bearer '.$token])->assertRedirect(route('admin.login'));
        $this->post(route('admin.store-balance.adjustments.previews.confirm', $proposalId), [], ['Authorization' => 'Bearer '.$token])
            ->assertRedirect(route('admin.login'));
        $this->assertDatabaseCount('balance_adjustment_requests', 0);
        $this->assertDatabaseCount('store_balance_entries', 0);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 0);
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_owner_reads_immutable_proposal_and_only_existing_password_confirmation_can_post_it_once(): void
    {
        Customer::factory()->create(['telegram_id' => self::TELEGRAM_ID]);
        [$token, $credential] = $this->issue();
        $key = (string) Str::uuid();
        $proposalId = $this->submit($token, $this->credit(), $key)->assertCreated()->json('proposal_id');

        $this->get(route(self::INDEX))->assertOk()->assertSee('Support workflow')
            ->assertSee('Customer sent funds offline.')->assertSee('Tambah 25000 IDR')->assertDontSee($token);
        $url = route(self::PREVIEW, $proposalId);
        $response = $this->post($url, ['amount' => '1', 'reason' => 'Changed on approval'])->assertRedirect();
        $this->carrySessionCookie($response);
        $preview = BalanceAdjustmentRequest::query()->sole();
        $location = route('admin.store-balance.adjustments.index', ['telegram_id' => self::TELEGRAM_ID, 'preview' => $preview->id]);
        $response->assertRedirect($location);
        $this->assertDatabaseCount('store_balance_entries', 0);
        $this->get($location)->assertOk()->assertSee('Rp 25.000')->assertSee('Customer sent funds offline.')
            ->assertSee('Password Owner untuk tindakan ini')->assertDontSee('Changed on approval');
        $this->post($url)->assertRedirect($location);
        $this->assertDatabaseCount('balance_adjustment_requests', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'balance.agent_proposal.previewed', 'subject_id' => $proposalId, 'user_id' => $credential->issued_by_user_id,
        ]);

        $this->confirm($preview, 'wrong-password')->assertSessionHasErrors('confirmation');
        $this->assertDatabaseCount('store_balance_entries', 0);
        $this->confirm($preview)->assertSessionHas('status');
        $this->confirm($preview)->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'diterapkan sebelumnya'));
        $this->post($url)->assertRedirect(route(self::INDEX))->assertSessionHasErrors('proposal');
        $this->submit($token, $this->credit(), $key)->assertOk()->assertExactJson(['proposal_id' => $proposalId]);
        $this->assertDatabaseCount('balance_adjustment_requests', 1);
        $this->assertDatabaseCount('store_balance_entries', 1);
    }

    public function test_same_key_retries_replay_only_unchanged_proposals_and_revocation_blocks_submission_and_unopened_preview(): void
    {
        [$token, $credential] = $this->issue();
        $key = (string) Str::uuid();
        $proposalId = $this->submit($token, $this->credit(), $key)->assertCreated()->json('proposal_id');
        $this->submit($token, $this->credit(), $key)->assertOk()->assertExactJson(['proposal_id' => $proposalId]);
        $this->submit($token, $this->credit(['amount' => '15000']), $key)->assertConflict();

        $this->delete(route(self::REVOKE, $credential->id))->assertRedirect(route(self::INDEX));
        $this->submit($token, $this->credit(), $key)->assertUnauthorized();
        $this->submit($token, $this->credit())->assertUnauthorized();
        $this->post(route(self::PREVIEW, $proposalId))->assertRedirect(route(self::INDEX))->assertSessionHasErrors('proposal');
        $this->assertDatabaseCount('agent_balance_proposals', 1);
        $this->assertDatabaseCount('balance_adjustment_requests', 0);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'balance.agent_credential.revoked', 'subject_id' => $credential->id, 'user_id' => $credential->issued_by_user_id,
        ]);
    }

    public function test_expired_credential_cannot_submit_and_expired_preview_requires_fresh_proposal(): void
    {
        Customer::factory()->create(['telegram_id' => self::TELEGRAM_ID]);
        [$token] = $this->issue(lifetimeHours: 1);
        $proposalId = $this->submit($token, $this->credit())->assertCreated()->json('proposal_id');
        $url = route(self::PREVIEW, $proposalId);
        $this->carrySessionCookie($this->post($url)->assertRedirect());

        $this->travel(6)->minutes();
        $this->post($url)->assertRedirect(route(self::INDEX))->assertSessionHasErrors('proposal');
        $this->assertDatabaseCount('balance_adjustment_requests', 1);
        $newProposal = $this->submit($token, $this->credit())->assertCreated()->json('proposal_id');
        $this->post(route(self::PREVIEW, $newProposal))->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertDatabaseCount('balance_adjustment_requests', 2);
        $this->assertDatabaseCount('store_balance_entries', 0);

        $this->travel(54)->minutes();
        $this->submit($token, $this->credit())->assertUnauthorized();
        $this->assertDatabaseCount('agent_balance_proposals', 2);
    }

    public function test_reversal_proposal_uses_the_original_money_and_rejects_a_different_currency(): void
    {
        Customer::factory()->create(['telegram_id' => self::TELEGRAM_ID]);
        [$token] = $this->issue();
        $credit = $this->submit($token, $this->credit(['currency' => 'USDT', 'amount' => '1234.000001']))->assertCreated()->json('proposal_id');
        $this->carrySessionCookie($this->post(route(self::PREVIEW, $credit))->assertRedirect());
        $original = BalanceAdjustmentRequest::query()->sole();
        $this->confirm($original)->assertSessionHas('status');

        $payload = ['operation' => 'reversal', 'telegram_id' => self::TELEGRAM_ID, 'currency' => 'IDR',
            'source_id' => $original->id, 'reason' => 'Undo entire original adjustment.'];
        $mismatch = $this->submit($token, $payload)->assertCreated()->json('proposal_id');
        $this->post(route(self::PREVIEW, $mismatch))->assertRedirect(route(self::INDEX))->assertSessionHasErrors('proposal');
        $this->assertDatabaseCount('balance_adjustment_requests', 1);

        $reversal = $this->submit($token, array_replace($payload, ['currency' => 'USDT']))->assertCreated()->json('proposal_id');
        $response = $this->post(route(self::PREVIEW, $reversal))->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->carrySessionCookie($response);
        $preview = BalanceAdjustmentRequest::query()->where('category', 'reversal')->sole();
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('1234.000001 USDT')->assertSee($payload['reason']);
        $this->assertSame($original->id, $preview->source_id);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 1);
        $this->confirm($preview)->assertSessionHas('status');
        $this->assertDatabaseHas('customer_usdt_balance_accounts', ['balance_micro' => 0]);
        $this->assertDatabaseCount('customer_usdt_balance_entries', 2);
        $this->assertDatabaseCount('store_balance_entries', 0);
    }

    private function issue(int $lifetimeHours = 24): array
    {
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-password']);
        $response = $this->actingAs($owner)->post(route(self::ISSUE), ['label' => 'Support workflow', 'lifetime_hours' => $lifetimeHours])
            ->assertOk()->assertHeaderMissing('Location');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->carrySessionCookie($response);
        $token = $response->viewData('token');
        $credential = AgentBalanceCredential::query()->sole();
        $this->assertMatchesRegularExpression('/\Aabp_[a-f0-9]{64}\z/', $token);
        $this->assertSame(hash('sha256', $token), $credential->token_digest);

        return [$token, $credential];
    }

    private function submit(string $token, array $payload, ?string $key = null): TestResponse
    {
        return $this->postJson(route(self::API), $payload, ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function credit(array $override = []): array
    {
        return array_replace([
            'operation' => 'credit', 'telegram_id' => self::TELEGRAM_ID, 'currency' => 'IDR',
            'amount' => '25000', 'reason' => 'Customer sent funds offline.',
        ], $override);
    }

    private function confirm(BalanceAdjustmentRequest $preview, string $password = 'owner-password'): TestResponse
    {
        $response = $this->post(route('admin.store-balance.adjustments.previews.confirm', $preview->id), [
            'fingerprint' => $preview->fingerprint, 'version' => $preview->version, 'password' => $password,
        ])->assertRedirect();
        $this->carrySessionCookie($response);

        return $response;
    }

    private function carrySessionCookie(TestResponse $response): void
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie(config('session.cookie'), $cookie->getValue());
    }
}

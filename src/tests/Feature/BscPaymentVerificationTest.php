<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Jobs\VerifyBscPayment;
use App\Models\BscPaymentReceiver;
use App\Models\BscPaymentTransferEvidence;
use App\Models\ManualFulfillmentReview;
use App\Models\ManualPaymentSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\Bsc\BscPaymentVerification;
use App\Services\Bsc\BscRpcClientInterface;
use App\Services\Bsc\BscRpcException;
use App\Services\Bsc\BscTransferLogRpcClientInterface;
use App\Services\Bsc\BscVerificationOutcome;
use App\Services\Bsc\BscVerificationRpcClientInterface;
use App\Services\Bsc\BscVerificationSubmissionOutcome;
use App\Services\MoneyReceipts\ExternalMoneyReceiptClaims;
use App\Services\MoneyReceipts\ExternalMoneyReceiptWriter;
use App\Services\MoneyReceipts\MoneyReceiptTarget;
use App\Services\MoneyReceipts\VerifiedMoneyReceipt;
use App\Services\OrderLifecycle;
use App\Storefront\StorefrontShopPaymentStatusRefresh;
use App\Storefront\StorefrontShopSignedInvoice;
use Brick\Math\BigInteger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BscPaymentVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const CONTRACT = '0x55d398326f99059ff775485246999027b3197955';

    private object $rpc;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bsc.rpc_urls', ['https://bsc-rpc.test']);
        config()->set('services.bsc.chain_id', 56);
        config()->set('services.bsc.usdt_contract', self::CONTRACT);
        config()->set('services.bsc.expected_token_decimals', 18);

        $this->rpc = new class implements BscTransferLogRpcClientInterface, BscVerificationRpcClientInterface
        {
            public int $calls = 0;

            public int $scanCalls = 0;

            public bool $failReceipts = false;

            /** @var array<string, array<string, mixed>|null> */
            public array $receipts = [];

            /** @var array<string, array<string, mixed>|null> */
            public array $blocks = [];

            /** @var list<array<string, mixed>> */
            public array $logs = [];

            public ?\Closure $onReceipt = null;

            public function chainId(): int
            {
                $this->calls++;

                return 56;
            }

            public function contractCode(string $contract): string
            {
                $this->calls++;

                return '0x60016001';
            }

            public function tokenDecimals(string $contract): int
            {
                $this->calls++;

                return 18;
            }

            public function isValidErc1271Signature(string $contract, string $messageHashHex, string $signature): bool
            {
                $this->calls++;

                return true;
            }

            public function transactionReceipt(string $transactionHash): ?array
            {
                $this->calls++;

                if ($this->onReceipt !== null) {
                    ($this->onReceipt)($transactionHash);
                }

                if ($this->failReceipts) {
                    throw new BscRpcException('temporary RPC outage.');
                }

                return $this->receipts[$transactionHash] ?? null;
            }

            public function blockByNumber(string|int $blockNumber): ?array
            {
                $this->calls++;

                return $this->blocks[(string) $blockNumber] ?? null;
            }

            public function latestBlockNumber(): int
            {
                $this->calls++;

                return 102;
            }

            /** @return list<array<string, mixed>> */
            public function transferLogs(
                string $tokenContract,
                string $receiverAddress,
                int $fromBlock,
                int $toBlock,
            ): array {
                $this->calls++;
                $this->scanCalls++;

                return $this->logs;
            }
        };
        app()->instance(BscVerificationRpcClientInterface::class, $this->rpc);
        app()->instance(BscRpcClientInterface::class, $this->rpc);

        ManualPaymentSetting::create([
            'payment_mode' => 'manual',
            'is_active' => true,
            'bsc_payment_enabled' => true,
            'bsc_min_confirmations' => 3,
            'bsc_confirmation_grace_minutes' => 3,
            'bsc_hash_attempt_limit' => 5,
        ]);
    }

    public function test_customer_hint_resolves_multiple_discovered_transfers_and_cannot_be_reused(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $hash = '0x'.str_repeat('a', 64);
        $otherHash = '0x'.str_repeat('b', 64);
        foreach ([$hash, $otherHash] as $candidate) {
            $this->configureReceipt($payment, $candidate);
            $receipt = $this->rpc->receipts[$candidate];
            $this->rpc->logs[] = [...$receipt['logs'][0], 'transactionHash' => $candidate, 'blockNumber' => $receipt['blockNumber']];
        }
        $verifier = app(BscPaymentVerification::class);
        $this->assertSame(BscVerificationOutcome::ManualReview, $verifier->verify($payment)->outcome);
        $this->assertFalse($verifier->queueForStatusRefresh($payment));
        $scans = $this->rpc->scanCalls;
        $submission = $verifier->submitTransactionHash($payment->order_id, 'https://bscscan.com/tx/'.$hash);
        $this->assertTrue($submission->accepted());
        $this->assertFalse($verifier->submitTransactionHash($payment->order_id, strtoupper($hash))->dispatchRequired);
        (new VerifyBscPayment($payment->id, $submission->version))->handle($verifier);

        $this->assertSame($scans, $this->rpc->scanCalls);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame($hash, $payment->fresh()->provider_reference);
        $this->assertDatabaseMissing('manual_fulfillment_reviews', ['payment_id' => $payment->id, 'reason' => 'bsc_ambiguous']);

        $second = $this->payment('0x3333333333333333333333333333333333333333');
        $second->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $this->assertSame(BscVerificationSubmissionOutcome::TransactionAlreadyUsed, $verifier->submitTransactionHash($second->order_id, $hash)->outcome);
        $this->assertSame(PaymentStatus::Pending, $second->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_AWAITING_TRANSFER, $second->bscDetail()->firstOrFail()->verification_status);
    }

    public function test_wrong_customer_hash_does_not_disable_automatic_detection(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $wrong = '0x'.str_repeat('c', 64);
        $right = '0x'.str_repeat('d', 64);
        $this->configureReceipt($payment, $wrong, amountUnits: '1010000000000000000');
        $this->configureReceipt($payment, $right);
        $receipt = $this->rpc->receipts[$right];
        $this->rpc->logs = [[...$receipt['logs'][0], 'transactionHash' => $right, 'blockNumber' => $receipt['blockNumber']]];

        $verifier = app(BscPaymentVerification::class);
        $submission = $verifier->submitTransactionHash($payment->order_id, $wrong);
        $this->assertTrue($submission->accepted());
        $this->assertSame(BscVerificationOutcome::Confirmed, $verifier->verify($payment, submissionVersion: $submission->version)->outcome);
        $this->assertSame($right, $payment->fresh()->provider_reference);
        $this->assertDatabaseMissing('bsc_payment_transfer_evidence', ['tx_hash' => $wrong]);
    }

    public function test_exact_hash_cannot_override_a_competing_invoice(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $other = $this->payment('0x3333333333333333333333333333333333333333');
        $other->bscDetail()->update(['receiver_address' => $payment->bscDetail->receiver_address]);
        $hash = '0x'.str_repeat('e', 64);
        $this->configureReceipt($payment, $hash);

        $verifier = app(BscPaymentVerification::class);
        $submission = $verifier->submitTransactionHash($payment->order_id, $hash);
        $this->assertTrue($submission->accepted());
        $this->assertSame(BscVerificationOutcome::ManualReview, $verifier->verify($payment->id, submissionVersion: $submission->version)->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame('transfer_matches_another_invoice', $payment->bscDetail()->firstOrFail()->evidence_payload['reason']);
        $this->assertDatabaseMissing('bsc_payment_transfer_evidence', ['tx_hash' => $hash]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_exact_hash_only_excludes_an_invoice_whose_other_transaction_was_claimed_before_the_transfer(bool $claimedBeforeTransfer): void
    {
        Queue::fake();
        $this->freezeSecond();
        $earlier = $this->payment();
        $earlierHash = '0x'.str_repeat('a', 64);
        $this->configureReceipt($earlier, $earlierHash);
        $verifier = app(BscPaymentVerification::class);
        $submission = $verifier->submitTransactionHash($earlier->order_id, $earlierHash);
        $this->assertTrue($submission->accepted());
        $this->assertSame(BscVerificationOutcome::Confirmed, $verifier->verify($earlier->id, submissionVersion: $submission->version)->outcome);

        if ($claimedBeforeTransfer) {
            $this->travel(2)->minutes();
        }
        $payment = $this->payment('0x3333333333333333333333333333333333333333');
        $payment->bscDetail()->update(['receiver_address' => $earlier->bscDetail->receiver_address]);
        $hash = '0x'.str_repeat('b', 64);
        $this->configureReceipt($payment, $hash, blockNumber: 101, latestBlock: 103, blockTimestamp: now()->subSeconds(10));

        $submission = $verifier->submitTransactionHash($payment->order_id, $hash);
        $this->assertTrue($submission->accepted());
        (new VerifyBscPayment($payment->id, $submission->version))->handle($verifier);

        $this->assertDatabaseHas('external_money_receipt_parent_claims', ['tx_hash' => $earlierHash, 'target_id' => $earlier->id]);
        if (! $claimedBeforeTransfer) {
            $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
            $this->assertDatabaseHas('manual_fulfillment_reviews', ['payment_id' => $payment->id, 'reason' => 'bsc_ambiguous']);
            $this->assertDatabaseMissing('external_money_receipt_parent_claims', ['tx_hash' => $hash]);

            return;
        }

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame($hash, $payment->fresh()->provider_reference);
        $this->assertDatabaseHas('external_money_receipt_parent_claims', ['tx_hash' => $hash, 'target_id' => $payment->id]);
        $this->assertDatabaseMissing('manual_fulfillment_reviews', ['payment_id' => $payment->id, 'reason' => 'bsc_ambiguous']);
    }

    public function test_owner_cannot_resolve_a_bsc_review_without_verified_evidence(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $review = ManualFulfillmentReview::query()->create([
            'order_id' => $payment->order_id,
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
            'currency' => 'USDT',
            'amount' => $payment->amount,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);

        $this->expectException(InvalidOrderTransition::class);
        app(ManualFulfillmentResolutionService::class)->resolve(
            $review, User::factory()->create(['role' => UserRole::Owner]), 'fulfill', 'Test owner decision',
        );
    }

    public function test_generic_manual_completion_cannot_bypass_the_bsc_receipt_claim(): void
    {
        $payment = $this->payment();

        $this->expectException(InvalidOrderTransition::class);
        app(OrderLifecycle::class)->applyManualCompletion($payment->order);
    }

    public function test_batch_snapshot_does_not_reload_order_or_bsc_detail(): void
    {
        $payment = $this->payment()->load(['order', 'bscDetail']);
        DB::enableQueryLog();
        try {
            $this->assertSame(BscVerificationOutcome::AwaitingTransfer, app(BscPaymentVerification::class)->verify($payment)->outcome);
            $queries = array_map(fn (array $entry): string => strtolower($entry['query']), DB::getQueryLog());
            $this->assertSame([], array_values(array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "orders"')
                || str_starts_with($query, 'select * from "payment_bsc_details"'))));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_two_ambiguous_reviews_cannot_fulfill_against_one_verified_candidate(): void
    {
        Queue::fake();
        $first = $this->payment();
        $second = $this->payment('0x3333333333333333333333333333333333333333');
        foreach ([$first, $second] as $payment) {
            $payment->bscDetail()->update([
                'verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE,
                'receiver_address' => $first->bscDetail->receiver_address,
            ]);
        }
        $hash = '0x'.str_repeat('f', 64);
        $this->configureReceipt($first, $hash);
        $verifier = app(BscPaymentVerification::class);
        foreach ([$first, $second] as $payment) {
            $submission = $verifier->submitTransactionHash($payment->order_id, $hash);
            $this->assertTrue($submission->accepted());
            $this->assertSame(BscVerificationOutcome::ManualReview, $verifier->verify($payment->fresh(), submissionVersion: $submission->version)->outcome);
        }

        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $resolution = app(ManualFulfillmentResolutionService::class);
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $resolution->resolve(
            $first->manualFulfillmentReview()->firstOrFail(), $owner, 'fulfill', 'Confirmed payer attribution',
        )->state);
        try {
            $resolution->resolve($second->manualFulfillmentReview()->firstOrFail(), $owner, 'fulfill', 'Second attribution');
            $this->fail('A second review cannot fulfill with the same transaction.');
        } catch (InvalidOrderTransition) {
            $this->assertSame(PaymentStatus::Pending, $second->fresh()->status);
        }
        $this->assertDatabaseHas('external_money_receipt_parent_claims', ['tx_hash' => $hash, 'target_id' => $first->id]);
    }

    public function test_same_receiver_hash_invoices_wait_for_confirmations_then_require_owner_attribution(): void
    {
        Queue::fake();
        $first = $this->payment();
        $second = $this->payment('0x3333333333333333333333333333333333333333');
        $second->bscDetail()->update(['receiver_address' => $first->bscDetail->receiver_address]);
        $hash = '0x'.str_repeat('f', 64);
        $verifier = app(BscPaymentVerification::class);
        $submission = $verifier->submitTransactionHash($first->order_id, $hash);
        $this->assertTrue($submission->accepted());

        $this->configureReceipt($first, $hash, latestBlock: 101);
        $this->assertSame(BscVerificationOutcome::Confirming, $verifier->verify($first->fresh(), submissionVersion: $submission->version)->outcome);
        $this->assertFalse($first->manualFulfillmentReview()->exists());

        $this->configureReceipt($first, $hash);
        $this->assertSame(BscVerificationOutcome::ManualReview, $verifier->verify($first->fresh(), submissionVersion: $submission->version)->outcome);
        $this->assertSame(PaymentStatus::Pending, $first->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, $second->fresh()->status);
        $review = $first->manualFulfillmentReview()->firstOrFail();
        $this->assertSame(ManualFulfillmentReview::REASON_BSC_AMBIGUOUS, $review->reason);

        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, app(ManualFulfillmentResolutionService::class)->resolve(
            $review, $owner, 'fulfill', 'Confirmed payer attribution',
        )->state);
        $this->assertDatabaseHas('external_money_receipt_parent_claims', ['tx_hash' => $hash, 'target_id' => $first->id]);
    }

    public function test_expiry_does_not_release_a_payment_with_an_active_verification_lease(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->order()->update(['expires_at' => now()->subMinute()]);
        $payment->update(['expired_at' => now()->subMinute()]);
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $lock = Cache::lock('bsc:payment:verify:'.$payment->id, 60);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('orders:expire-pending')->assertSuccessful();
            $this->assertSame(OrderStatus::PendingPayment, $payment->order()->firstOrFail()->order_status);
            $this->assertSame(BscVerificationOutcome::VerificationInProgress, app(BscPaymentVerification::class)->verify($payment->id)->outcome);
            $this->assertSame(0, $this->rpc->calls);
        } finally {
            $lock->release();
        }

        $this->rpc->blocks['latest'] = $this->block(102, now());
        $this->artisan('orders:expire-pending')->assertSuccessful();
        $this->assertSame(OrderStatus::Expired, $payment->order()->firstOrFail()->order_status);
    }

    public function test_old_unclaimed_hash_cannot_pay_a_new_invoice_after_amount_reuse(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $hash = '0x'.str_repeat('9', 64);
        $this->configureReceipt($payment, $hash, blockTimestamp: $payment->created_at->copy()->subSecond());

        $verifier = app(BscPaymentVerification::class);
        $submission = $verifier->submitTransactionHash($payment->order_id, $hash);
        $this->assertTrue($submission->accepted());
        $this->assertSame(BscVerificationOutcome::NotFound, $verifier->verify($payment, submissionVersion: $submission->version)->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseMissing('bsc_payment_transfer_evidence', ['tx_hash' => $hash]);
    }

    public function test_customer_hash_waits_for_confirmations_without_relying_on_transfer_scan(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $hash = '0x'.str_repeat('8', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 101);

        $verifier = app(BscPaymentVerification::class);
        $submission = $verifier->submitTransactionHash($payment->order_id, $hash);
        $this->assertSame(BscVerificationOutcome::Confirming, $verifier->verify($payment, submissionVersion: $submission->version)->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertTrue($payment->bscDetail()->firstOrFail()->submitted_tx_pending);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $this->assertSame(BscVerificationOutcome::Confirmed, $verifier->verify($payment, submissionVersion: $submission->version)->outcome);
        $this->assertSame(0, $this->rpc->scanCalls);
    }

    public function test_hash_submission_is_strict_versioned_idempotent_and_does_no_rpc_work(): void
    {
        Queue::fake([VerifyBscPayment::class]);
        $payment = $this->payment();
        $hashes = array_map(fn (int $n): string => '0x'.str_pad(dechex($n), 64, '0', STR_PAD_LEFT), range(1, 6));

        $accepted = app(BscPaymentVerification::class)->submitTransactionHash($payment->order_id, '0x'.strtoupper(substr($hashes[0], 2)));

        $this->assertSame(BscVerificationSubmissionOutcome::Accepted, $accepted->outcome);
        $this->assertSame(1, $accepted->version);
        $this->assertSame(1, $payment->fresh()->bscDetail()->firstOrFail()->tx_attempts);
        $this->assertSame(0, $this->rpc->calls);

        $same = app(BscPaymentVerification::class)->submitTransactionHash($payment->order_id, $hashes[0]);
        $this->assertSame(BscVerificationSubmissionOutcome::Accepted, $same->outcome);
        $this->assertSame(1, $same->version);
        $this->assertSame(1, $payment->fresh()->bscDetail()->firstOrFail()->tx_attempts);

        $this->assertSame(
            BscVerificationSubmissionOutcome::Invalid,
            app(BscPaymentVerification::class)->submitTransactionHash($payment->order_id, '0x1234')->outcome,
        );

        foreach (array_slice($hashes, 1, 4) as $hash) {
            $this->assertSame(
                BscVerificationSubmissionOutcome::Accepted,
                app(BscPaymentVerification::class)->submitTransactionHash($payment->order_id, $hash)->outcome,
            );
        }

        $limit = app(BscPaymentVerification::class)->submitTransactionHash($payment->order_id, $hashes[5]);
        $this->assertSame(BscVerificationSubmissionOutcome::Limit, $limit->outcome);
        $this->assertSame(5, $payment->fresh()->bscDetail()->firstOrFail()->tx_attempts);
        Queue::assertPushed(VerifyBscPayment::class, 5);
    }

    public function test_submitting_a_globally_used_hash_creates_one_manual_review_without_rpc_work(): void
    {
        $first = $this->payment();
        $hash = '0x'.str_repeat('c', 64);
        $this->configureReceipt($first, $hash, latestBlock: 102);
        $this->assertSame(BscVerificationOutcome::Confirmed, app(BscPaymentVerification::class)->verify($first, $hash)->outcome);

        $second = $this->payment('0x3333333333333333333333333333333333333333');
        $beforeCalls = $this->rpc->calls;

        $result = app(BscPaymentVerification::class)->submitTransactionHash($second->order_id, 'https://bscscan.com/tx/'.$hash);

        $this->assertSame(BscVerificationSubmissionOutcome::TransactionAlreadyUsed, $result->outcome);
        $this->assertSame($beforeCalls, $this->rpc->calls);
        $this->assertSame(PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED, $second->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $second->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);

        app(BscPaymentVerification::class)->submitTransactionHash($second->order_id, $hash);

        $this->assertDatabaseCount('manual_fulfillment_reviews', 1);
    }

    public function test_submitted_hash_from_another_bsc_wallet_is_verified_from_receipt(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('b', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(
            '0x2222222222222222222222222222222222222222',
            $payment->fresh()->bscDetail->current_from_address,
        );
    }

    public function test_no_hash_verification_waits_without_rpc_work(): void
    {
        $payment = $this->payment();
        $beforeCalls = $this->rpc->calls;

        $result = app(BscPaymentVerification::class)->verify($payment);

        $this->assertSame(BscVerificationOutcome::AwaitingTransfer, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame($beforeCalls, $this->rpc->calls);
    }

    public function test_amount_unique_verification_discovers_transfer_without_customer_hash(): void
    {
        $payment = $this->payment();
        $amountUnits = '1000100000000000000';
        $payment->bscDetail()->update([
            'verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE,
            'payable_amount_micro' => 1_000_100,
            'expected_token_units' => $amountUnits,
        ]);
        $hash = '0x'.str_repeat('c', 64);
        $this->configureReceipt($payment, $hash, amountUnits: $amountUnits, latestBlock: 102);
        $receipt = $this->rpc->receipts[$hash];
        $log = $receipt['logs'][0];
        $log['transactionHash'] = $hash;
        $log['blockNumber'] = $receipt['blockNumber'];
        $this->rpc->logs = [$log];

        $result = app(BscPaymentVerification::class)->verify($payment->fresh());

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame($hash, $payment->fresh()->bscDetail->current_tx_hash);
    }

    public function test_hash_checkout_accepts_lower_tolerance_boundary_with_exact_evidence(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('1', 64);
        $this->configureReceipt($payment, $hash, amountUnits: '900000000000000000');

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame('900000000000000000', $result->evidence->amountUnits);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_scanner_accepts_upper_tolerance_boundary(): void
    {
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $hash = '0x'.str_repeat('2', 64);
        $this->configureReceipt($payment, $hash, amountUnits: '1100000000000000000');
        $receipt = $this->rpc->receipts[$hash];
        $log = $receipt['logs'][0];
        $log['transactionHash'] = $hash;
        $log['blockNumber'] = $receipt['blockNumber'];
        $this->rpc->logs = [$log];

        $result = app(BscPaymentVerification::class)->verify($payment->fresh());

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame('1100000000000000000', $result->evidence->amountUnits);
    }

    public function test_fuzzy_hash_cannot_take_another_checkout_exact_transfer(): void
    {
        $first = $this->payment();
        $second = $this->payment('0x3333333333333333333333333333333333333333');
        $second->bscDetail()->update([
            'receiver_address' => $first->bscDetail->receiver_address,
            'expected_token_units' => '1050000000000000000',
        ]);
        $hash = '0x'.str_repeat('3', 64);
        $this->configureReceipt($first, $hash, amountUnits: '1050000000000000000');

        $result = app(BscPaymentVerification::class)->verify($first, $hash);

        $this->assertSame(BscVerificationOutcome::ManualReview, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $first->fresh()->status);
        $this->assertDatabaseMissing('bsc_payment_transfer_evidence', ['tx_hash' => $hash]);
    }

    public function test_scanner_refuses_transfer_with_two_tolerant_invoice_candidates(): void
    {
        $first = $this->payment();
        $first->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $second = $this->payment('0x3333333333333333333333333333333333333333');
        $second->bscDetail()->update([
            'receiver_address' => $first->bscDetail->receiver_address,
            'expected_token_units' => '1080000000000000000',
        ]);
        $hash = '0x'.str_repeat('6', 64);
        $this->configureReceipt($first, $hash, amountUnits: '1040000000000000000');
        $receipt = $this->rpc->receipts[$hash];
        $log = $receipt['logs'][0];
        $log['transactionHash'] = $hash;
        $log['blockNumber'] = $receipt['blockNumber'];
        $this->rpc->logs = [$log];

        $result = app(BscPaymentVerification::class)->verify($first->fresh());

        $this->assertSame(BscVerificationOutcome::ManualReview, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $first->fresh()->status);
        $this->assertDatabaseMissing('bsc_payment_transfer_evidence', ['tx_hash' => $hash]);
    }

    public function test_scanner_refuses_multiple_tolerant_transfers(): void
    {
        $payment = $this->payment();
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $firstHash = '0x'.str_repeat('4', 64);
        $secondHash = '0x'.str_repeat('5', 64);
        $this->configureReceipt($payment, $firstHash, amountUnits: '950000000000000000');
        $this->configureReceipt($payment, $secondHash, amountUnits: '1050000000000000000');
        foreach ([$firstHash, $secondHash] as $hash) {
            $receipt = $this->rpc->receipts[$hash];
            $log = $receipt['logs'][0];
            $log['transactionHash'] = $hash;
            $log['blockNumber'] = $receipt['blockNumber'];
            $this->rpc->logs[] = $log;
        }

        $result = app(BscPaymentVerification::class)->verify($payment->fresh());

        $this->assertSame(BscVerificationOutcome::ManualReview, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseMissing('bsc_payment_transfer_evidence', ['tx_hash' => $firstHash]);
    }

    public function test_reused_amount_ignores_a_transfer_from_before_the_new_invoice(): void
    {
        $this->freezeTime();
        $payment = $this->payment();
        $payment->bscDetail()->update([
            'verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE,
        ]);
        $oldHash = '0x'.str_repeat('1', 64);
        $newHash = '0x'.str_repeat('2', 64);
        $this->configureReceipt($payment, $oldHash, blockNumber: 99, blockTimestamp: $payment->created_at->copy()->subSecond());
        $this->configureReceipt($payment, $newHash, blockTimestamp: $payment->created_at->copy()->addSecond());
        foreach ([$oldHash, $newHash] as $hash) {
            $receipt = $this->rpc->receipts[$hash];
            $log = $receipt['logs'][0];
            $log['transactionHash'] = $hash;
            $log['blockNumber'] = $receipt['blockNumber'];
            $this->rpc->logs[] = $log;
        }

        $result = app(BscPaymentVerification::class)->verify($payment);

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame($newHash, $payment->fresh()->provider_reference);
        $this->assertSame(0, ManualFulfillmentReview::count());
    }

    public function test_exact_transfer_stays_confirming_until_three_confirmations_then_claims_once(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('a', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 101);

        $first = app(BscPaymentVerification::class)->verify($payment, $hash);
        $this->assertSame(BscVerificationOutcome::Confirming, $first->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_CONFIRMING, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);

        $this->rpc->blocks['latest'] = $this->block(102, now()->addSeconds(1));
        $second = app(BscPaymentVerification::class)->verify($payment->fresh(), $hash);

        $this->assertSame(BscVerificationOutcome::Confirmed, $second->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Processing, $payment->fresh()->order->order_status);
        $this->assertSame($hash, $payment->fresh()->provider_reference);
        $this->assertSame(1, PaymentEvent::query()->where('provider', 'bsc')->count());
        $this->assertSame(1, $payment->fresh()->bscTransferEvidence()->count());

        $again = app(BscPaymentVerification::class)->verify($payment->fresh(), $hash);
        $this->assertSame(BscVerificationOutcome::AlreadyPaid, $again->outcome);
        $this->assertSame(1, PaymentEvent::query()->where('provider', 'bsc')->count());
    }

    public function test_confirmation_threshold_uses_the_payment_snapshot_after_setting_changes(): void
    {
        $payment = $this->payment();
        ManualPaymentSetting::current()->update(['bsc_min_confirmations' => 5]);
        $hash = '0x'.str_repeat('9', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame(3, $payment->fresh()->bscDetail->required_confirmations);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_transfer_included_after_the_deadline_becomes_late_payment_before_order_expiry_races(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('7', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $deadline = now()->subSeconds(30);
        $payment->update(['expired_at' => $deadline]);
        $payment->order()->update(['expires_at' => $deadline]);
        $this->rpc->blocks['100'] = $this->block(100, now()->subSeconds(10), '0x'.str_repeat('e', 64));

        $result = app(BscPaymentVerification::class)->verify($payment->fresh(), $hash);

        $this->assertSame(BscVerificationOutcome::ManualReview, $result->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Expired, $payment->fresh()->order->order_status);
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
        ]);
        $this->assertSame(
            BscVerificationOutcome::ManualReview,
            app(BscPaymentVerification::class)->status($payment->fresh())->outcome,
        );

        $invoice = app(StorefrontShopSignedInvoice::class)->read($payment->fresh()->order);
        $this->assertStringContainsString('ditinjau manual', strtolower($invoice->statusMessage));

        $refresh = app(StorefrontShopPaymentStatusRefresh::class)->execute($payment->fresh()->order);
        $this->assertSame('terminal', $refresh->payload()['status']);
        $this->assertFalse($refresh->payload()['is_paid']);
        $this->assertStringContainsString('ditinjau manual', strtolower($refresh->payload()['message']));
    }

    public function test_wrong_amount_is_mismatch_and_never_claims(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('b', 64);
        $this->configureReceipt($payment, $hash, amountUnits: '1100000000000000001', latestBlock: 102);

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Mismatch, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_MISMATCH, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertSame(0, PaymentEvent::query()->where('provider', 'bsc')->count());
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_MISMATCH,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);

        app(BscPaymentVerification::class)->verify($payment->fresh(), $hash);

        $this->assertDatabaseCount('manual_fulfillment_reviews', 1);
    }

    public function test_failed_receipt_fixture_never_claims_and_opens_review(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('d', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $this->rpc->receipts[$hash]['status'] = '0x0';

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Mismatch, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_MISMATCH, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertSame(0, PaymentEvent::query()->where('provider', 'bsc')->count());
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_MISMATCH,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);
    }

    public function test_incomplete_receipt_fixture_never_claims_and_opens_review(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('e', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        unset($this->rpc->receipts[$hash]['blockNumber']);

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Mismatch, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_MISMATCH, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertSame(0, PaymentEvent::query()->where('provider', 'bsc')->count());
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_MISMATCH,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);
    }

    public function test_malformed_transfer_log_fixture_never_claims_and_opens_review(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('7', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $this->rpc->receipts[$hash]['logs'][0]['topics'] = ['0xdeadbeef'];
        $this->rpc->receipts[$hash]['logs'][0]['data'] = '0xnot-hex';

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Mismatch, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_MISMATCH, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertSame(0, PaymentEvent::query()->where('provider', 'bsc')->count());
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_MISMATCH,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);
    }

    public function test_rpc_failure_stays_pending_and_reconciliation_can_recover_it(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('f', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $this->rpc->failReceipts = true;

        $failed = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::ProviderError, $failed->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_PROVIDER_ERROR, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);

        $this->rpc->failReceipts = false;
        $recovered = app(BscPaymentVerification::class)->verify($payment->fresh(), $hash);

        $this->assertSame(BscVerificationOutcome::Confirmed, $recovered->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_disabling_new_bsc_checkout_does_not_change_an_existing_payment_snapshot_or_verification(): void
    {
        $payment = $this->payment();
        $detail = $payment->bscDetail()->firstOrFail();
        $hash = '0x'.str_repeat('6', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        ManualPaymentSetting::current()->update(['bsc_payment_enabled' => false]);

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::Confirmed, $result->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame($detail->receiver_address, $payment->fresh()->bscDetail->receiver_address);
        $this->assertSame(self::CONTRACT, $payment->fresh()->bscDetail->token_contract);
    }

    public function test_a_late_exact_transfer_is_recorded_for_manual_review_without_reviving_the_order(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('9', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $payment->bscDetail()->update([
            'current_tx_hash' => $hash,
            'tx_submission_version' => 1,
            'tx_attempts' => 1,
        ]);
        $payment->update(['status' => PaymentStatus::Expired]);
        $payment->order()->update([
            'order_status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Expired,
        ]);

        $result = app(BscPaymentVerification::class)->verify($payment->fresh(), $hash, 1);

        $this->assertSame(BscVerificationOutcome::ManualReview, $result->outcome);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Expired, $payment->fresh()->order->order_status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->order->payment_status);
        $this->assertSame(PaymentBscDetail::STATUS_MANUAL_REVIEW, $payment->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertSame(1, $payment->fresh()->bscTransferEvidence()->count());
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'order_id' => $payment->order_id,
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_LATE_PAYMENT,
            'state' => ManualFulfillmentReview::STATE_PENDING,
            'provider_reference' => $hash,
        ]);
        $this->assertSame(1, PaymentEvent::query()->where('provider', 'bsc')->count());

        $again = app(BscPaymentVerification::class)->verify($payment->fresh(), $hash, 1);

        $this->assertSame(BscVerificationOutcome::AlreadyPaid, $again->outcome);
        $this->assertDatabaseCount('manual_fulfillment_reviews', 1);
        $this->assertSame(1, PaymentEvent::query()->where('provider', 'bsc')->count());
    }

    public function test_a_globally_reused_transaction_cannot_claim_a_second_payment(): void
    {
        $first = $this->payment();
        $hash = '0x'.str_repeat('c', 64);
        $this->configureReceipt($first, $hash, latestBlock: 102);
        $this->assertSame(BscVerificationOutcome::Confirmed, app(BscPaymentVerification::class)->verify($first, $hash)->outcome);

        $second = $this->payment('0x3333333333333333333333333333333333333333');
        $secondDetail = $second->bscDetail()->firstOrFail();
        $secondDetail->update([
            'current_tx_hash' => $hash,
            'tx_submission_version' => 1,
            'tx_attempts' => 1,
            'verification_status' => PaymentBscDetail::STATUS_TX_SUBMITTED,
            'expected_token_units' => $first->bscDetail()->firstOrFail()->expected_token_units,
            'receiver_address' => $first->bscDetail()->firstOrFail()->receiver_address,
            'token_contract' => self::CONTRACT,
        ]);

        $result = app(BscPaymentVerification::class)->verify($second->fresh(), $hash, 1);

        $this->assertSame(BscVerificationOutcome::TransactionAlreadyUsed, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $second->fresh()->status);
        $this->assertSame(PaymentBscDetail::STATUS_TRANSACTION_ALREADY_USED, $second->fresh()->bscDetail()->firstOrFail()->verification_status);
        $this->assertSame(1, PaymentEvent::query()->where('provider', 'bsc')->count());
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $second->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);

        app(BscPaymentVerification::class)->verify($second->fresh(), $hash, 1);

        $this->assertDatabaseCount('manual_fulfillment_reviews', 1);
    }

    public function test_a_successful_bsc_claim_owns_the_log_receipt_in_the_global_registry(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('c', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);

        $this->assertSame(BscVerificationOutcome::Confirmed, app(BscPaymentVerification::class)->verify($payment, $hash)->outcome);

        $this->assertDatabaseHas('external_money_receipts', [
            'provider' => 'bsc',
            'identity_kind' => 'bsc_log',
            'chain_id' => 56,
            'tx_hash' => $hash,
            'log_index' => 0,
            'status' => 'claimed',
            'target_type' => 'order_payment',
            'target_id' => $payment->id,
        ]);
        $this->assertDatabaseHas('external_money_receipt_parent_claims', [
            'chain_id' => 56,
            'tx_hash' => $hash,
            'status' => 'claimed',
            'target_type' => 'order_payment',
            'target_id' => $payment->id,
        ]);
    }

    public function test_a_receipt_already_claimed_by_another_adapter_blocks_verification_without_legacy_evidence(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('f', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $detail = $payment->bscDetail()->firstOrFail();

        $receipt = app(ExternalMoneyReceiptWriter::class)->receiptForBscPayment(
            $payment,
            56,
            $hash,
            0,
            $detail->receiver_address,
            '1000000000000000000',
            18,
        );
        $fixture = new VerifiedMoneyReceipt(
            identity: $receipt->identity,
            beneficiary: $receipt->beneficiary,
            currency: $receipt->currency,
            amountUnits: $receipt->amountUnits,
            decimals: $receipt->decimals,
            target: MoneyReceiptTarget::storeBalanceTopUp('fixture-top-up'),
            parentClaim: $receipt->parentClaim,
        );
        $this->assertTrue(app(ExternalMoneyReceiptClaims::class)->claim($fixture)->allowsMoneyEffect());

        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE]);
        $verifier = app(BscPaymentVerification::class);
        $this->assertSame(BscVerificationSubmissionOutcome::TransactionAlreadyUsed, $verifier->submitTransactionHash($payment->order_id, $hash)->outcome);
        $this->assertSame(0, $this->rpc->calls);
        $this->assertDatabaseMissing('manual_fulfillment_reviews', ['payment_id' => $payment->id]);
        $payment->bscDetail()->update(['verification_mode' => PaymentBscDetail::VERIFICATION_MODE_TRANSACTION_HASH]);
        $this->assertSame(BscVerificationSubmissionOutcome::TransactionAlreadyUsed, $verifier->submitTransactionHash($payment->order_id, 'https://bscscan.com/tx/'.$hash)->outcome);
        $this->assertSame(0, $this->rpc->calls);
        $this->assertSame(0, $payment->bscDetail()->sole()->tx_attempts);
        $this->assertDatabaseMissing('manual_fulfillment_reviews', ['payment_id' => $payment->id]);

        $result = $verifier->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::TransactionAlreadyUsed, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseHas('external_money_receipts', [
            'canonical_key' => $receipt->canonicalKey(),
            'target_type' => 'store_balance_top_up',
            'target_id' => 'fixture-top-up',
        ]);
        $this->assertDatabaseHas('external_money_receipt_reservations', [
            'legacy_type' => 'payment',
            'legacy_id' => $payment->id,
            'reason' => 'registry_conflict',
            'resolved_at' => null,
        ]);
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_TRANSACTION_ALREADY_USED,
        ]);
    }

    public function test_legacy_evidence_ownership_stays_the_mixed_version_guard_without_a_registry_claim(): void
    {
        // An old worker recorded the transfer against another payment before
        // the registry existed; the new worker must refuse it without ever
        // creating a registry receipt, and denylist the conflict.
        $owner = $this->payment();
        $hash = '0x'.str_repeat('9', 64);
        BscPaymentTransferEvidence::factory()->create([
            'payment_id' => $owner->id,
            'tx_hash' => $hash,
            'log_index' => 0,
            'verification_status' => PaymentBscDetail::STATUS_CONFIRMED,
        ]);

        $payment = $this->payment('0x7777777777777777777777777777777777777777');
        $this->configureReceipt($payment, $hash, latestBlock: 102);

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::TransactionAlreadyUsed, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseCount('external_money_receipts', 0);
        $this->assertDatabaseHas('external_money_receipt_reservations', [
            'legacy_type' => 'payment',
            'legacy_id' => $payment->id,
            'reason' => 'registry_conflict',
            'resolved_at' => null,
        ]);
    }

    public function test_multiple_matching_transfers_in_submitted_receipt_create_one_ambiguous_manual_review(): void
    {
        $payment = $this->payment();
        $hash = '0x'.str_repeat('a', 64);
        $this->configureReceipt($payment, $hash, latestBlock: 102);
        $receipt = $this->rpc->receipts[$hash];
        $receipt['logs'][] = [...$receipt['logs'][0], 'logIndex' => '0x1'];
        $this->rpc->receipts[$hash] = $receipt;

        $result = app(BscPaymentVerification::class)->verify($payment, $hash);

        $this->assertSame(BscVerificationOutcome::ManualReview, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseHas('manual_fulfillment_reviews', [
            'payment_id' => $payment->id,
            'reason' => ManualFulfillmentReview::REASON_BSC_AMBIGUOUS,
            'state' => ManualFulfillmentReview::STATE_PENDING,
        ]);

        app(BscPaymentVerification::class)->verify($payment->fresh(), $hash);

        $this->assertDatabaseCount('manual_fulfillment_reviews', 1);
    }

    public function test_owner_can_fulfill_a_pending_bsc_evidence_review_through_the_existing_boundary(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $hash = '0x'.str_repeat('b', 64);
        $this->configureReceipt($payment, $hash, amountUnits: '1100000000000000001', latestBlock: 102);
        app(BscPaymentVerification::class)->verify($payment, $hash);
        $review = $payment->manualFulfillmentReview()->firstOrFail();

        $resolved = app(ManualFulfillmentResolutionService::class)->resolve(
            $review,
            User::factory()->create(['role' => UserRole::Owner]),
            'fulfill',
            'Owner accepted the payment evidence after manual review.',
        );

        $this->assertSame(ManualFulfillmentReview::STATE_FULFILLED, $resolved->state);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Completed, $payment->fresh()->order->order_status);
    }

    public function test_pending_bsc_evidence_review_can_be_refunded_or_rejected(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $resolution = app(ManualFulfillmentResolutionService::class);

        $refundPayment = $this->payment();
        $refundHash = '0x'.str_repeat('d', 64);
        $this->configureReceipt($refundPayment, $refundHash, amountUnits: '1100000000000000001', latestBlock: 102);
        app(BscPaymentVerification::class)->verify($refundPayment, $refundHash);
        $refunded = $resolution->resolve(
            $refundPayment->manualFulfillmentReview()->firstOrFail(),
            $owner,
            'refund',
            'Wrong amount returned after review.',
            'REFUND-BSC-347',
            'success',
        );

        $rejectPayment = $this->payment('0x4444444444444444444444444444444444444444');
        $rejectHash = '0x'.str_repeat('e', 64);
        $this->configureReceipt($rejectPayment, $rejectHash, amountUnits: '1100000000000000001', latestBlock: 102);
        app(BscPaymentVerification::class)->verify($rejectPayment, $rejectHash);
        $rejected = $resolution->resolve(
            $rejectPayment->manualFulfillmentReview()->firstOrFail(),
            $owner,
            'reject',
            'Evidence rejected after review.',
        );

        $this->assertSame(ManualFulfillmentReview::STATE_REFUNDED, $refunded->state);
        $this->assertSame(PaymentStatus::Refunded, $refundPayment->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $refundPayment->fresh()->order->order_status);
        $this->assertSame(ManualFulfillmentReview::STATE_REJECTED, $rejected->state);
        $this->assertSame(PaymentStatus::Failed, $rejectPayment->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $rejectPayment->fresh()->order->order_status);
    }

    public function test_hash_queue_carries_the_submission_version_seen_at_dispatch(): void
    {
        Queue::fake([VerifyBscPayment::class]);
        $payment = $this->payment();
        $payment->bscDetail()->update([
            'current_tx_hash' => '0x'.str_repeat('1', 64),
            'tx_submission_version' => 2,
            'tx_attempts' => 2,
            'verification_status' => PaymentBscDetail::STATUS_TX_SUBMITTED,
        ]);

        $this->assertTrue(app(BscPaymentVerification::class)->queueForStatusRefresh($payment));
        Queue::assertPushed(VerifyBscPayment::class, fn (VerifyBscPayment $job): bool => $job->paymentId === $payment->id
            && $job->submissionVersion === 2);
    }

    public function test_versioned_verification_does_not_persist_old_evidence_after_hash_replacement(): void
    {
        Queue::fake([VerifyBscPayment::class]);
        $payment = $this->payment();
        $oldHash = '0x'.str_repeat('7', 64);
        $newHash = '0x'.str_repeat('8', 64);
        $payment->bscDetail()->update([
            'current_tx_hash' => $oldHash,
            'tx_submission_version' => 1,
            'tx_attempts' => 1,
            'verification_status' => PaymentBscDetail::STATUS_TX_SUBMITTED,
        ]);
        $this->configureReceipt($payment, $oldHash, latestBlock: 102);
        $replaced = false;
        $this->rpc->onReceipt = function () use (&$replaced, $payment, $newHash): void {
            if (! $replaced) {
                $replaced = true;
                app(BscPaymentVerification::class)->submitTransactionHash($payment->order_id, $newHash);
            }
        };

        $result = app(BscPaymentVerification::class)->verify($payment->fresh(), $oldHash, 1);

        $this->assertSame(BscVerificationOutcome::StaleSubmission, $result->outcome);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $payment->fresh()->bscTransferEvidence()->count());
        $detail = $payment->fresh()->bscDetail()->firstOrFail();
        $this->assertSame($newHash, $detail->current_tx_hash);
        $this->assertSame(2, $detail->tx_submission_version);
        $this->assertSame(PaymentBscDetail::STATUS_TX_SUBMITTED, $detail->verification_status);
    }

    public function test_expiry_checks_for_an_on_time_transfer_before_releasing_the_order(): void
    {
        Queue::fake();
        $this->freezeTime();
        $payment = $this->payment();
        $deadline = now()->subSeconds(10);
        $payment->update(['expired_at' => $deadline]);
        $payment->order->update(['expires_at' => $deadline]);
        $payment->bscDetail()->update([
            'verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE,
        ]);
        $hash = '0x'.str_repeat('9', 64);
        $this->configureReceipt($payment, $hash, blockTimestamp: $deadline->copy()->subSecond());
        $log = $this->rpc->receipts[$hash]['logs'][0];
        $log['transactionHash'] = $hash;
        $log['blockNumber'] = '0x64';
        $this->rpc->logs = [$log];

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->order->payment_status);
        $this->assertDatabaseCount('manual_fulfillment_reviews', 0);
    }

    public function test_expiry_keeps_the_order_pending_when_rpc_cannot_establish_payment_status(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->update(['expired_at' => now()->subSeconds(10)]);
        $payment->order->update(['expires_at' => now()->subSeconds(10)]);
        $payment->bscDetail()->update([
            'verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE,
        ]);
        $this->rpc->blocks['latest'] = null;

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(OrderStatus::PendingPayment, $payment->fresh()->order->order_status);
        $this->assertSame(PaymentBscDetail::STATUS_PROVIDER_ERROR, $payment->fresh()->bscDetail->verification_status);
    }

    public function test_expiry_releases_an_unpaid_order_after_a_successful_chain_scan(): void
    {
        Queue::fake();
        $payment = $this->payment();
        $payment->update(['expired_at' => now()->subSeconds(10)]);
        $payment->order->update(['expires_at' => now()->subSeconds(10)]);
        $payment->bscDetail()->update([
            'verification_mode' => PaymentBscDetail::VERIFICATION_MODE_AMOUNT_UNIQUE,
        ]);
        $this->rpc->blocks['latest'] = $this->block(102, now());

        $this->artisan('orders:expire-pending')->assertSuccessful();

        $this->assertSame(PaymentStatus::Expired, $payment->fresh()->status);
        $this->assertSame(OrderStatus::Expired, $payment->fresh()->order->order_status);
    }

    private function payment(string $address = '0x1111111111111111111111111111111111111111'): Payment
    {
        $receiver = BscPaymentReceiver::factory()->verified()->active()->create([
            'address' => $address,
            'token_contract' => self::CONTRACT,
        ]);
        $order = Order::factory()->create([
            'expires_at' => now()->addMinutes(30),
        ]);
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => 'manual',
            'method' => 'USDT_BEP20',
            'amount' => 1_000_000,
            'currency' => 'USDT',
            'status' => PaymentStatus::Pending,
            'expired_at' => now()->addMinutes(30),
            'created_at' => now()->subMinute(),
        ]);
        PaymentBscDetail::query()->create([
            'payment_id' => $payment->id,
            'receiver_id' => $receiver->id,
            'receiver_address' => $receiver->address_normalized,
            'chain_id' => 56,
            'token_contract' => self::CONTRACT,
            'token_decimals' => 18,
            'required_confirmations' => 3,
            'requires_finalized_block' => false,
            'confirmation_grace_minutes' => 3,
            'base_amount_micro' => 1_000_000,
            'payable_amount_micro' => 1_000_000,
            'expected_token_units' => '1000000000000000000',
            'verification_status' => PaymentBscDetail::STATUS_AWAITING_TRANSFER,
        ]);

        return $payment;
    }

    private function configureReceipt(
        Payment $payment,
        string $hash,
        string $amountUnits = '1000000000000000000',
        int $latestBlock = 102,
        int $blockNumber = 100,
        ?Carbon $blockTimestamp = null,
    ): void {
        $detail = $payment->bscDetail()->firstOrFail();
        $from = '0x2222222222222222222222222222222222222222';
        $blockHash = '0x'.str_repeat('e', 64);
        $this->rpc->receipts[$hash] = [
            'transactionHash' => $hash,
            'status' => '0x1',
            'blockNumber' => '0x'.dechex($blockNumber),
            'blockHash' => $blockHash,
            'logs' => [[
                'address' => self::CONTRACT,
                'topics' => [
                    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
                    $this->topicAddress($from),
                    $this->topicAddress($detail->receiver_address),
                ],
                'data' => '0x'.str_pad(BigInteger::of($amountUnits)->toBase(16), 64, '0', STR_PAD_LEFT),
                'logIndex' => '0x0',
                'blockHash' => $blockHash,
            ]],
        ];
        $this->rpc->blocks[(string) $blockNumber] = $this->block($blockNumber, $blockTimestamp ?? now()->subSeconds(20), $blockHash);
        $this->rpc->blocks['latest'] = $this->block($latestBlock, now()->addSeconds(1));
    }

    private function block(int $number, Carbon $timestamp, ?string $hash = null): array
    {
        return [
            'number' => '0x'.dechex($number),
            'timestamp' => '0x'.dechex($timestamp->timestamp),
            'hash' => $hash ?? '0x'.str_repeat(dechex($number % 15), 64),
        ];
    }

    private function topicAddress(string $address): string
    {
        return '0x'.str_pad(substr(strtolower($address), 2), 64, '0', STR_PAD_LEFT);
    }
}

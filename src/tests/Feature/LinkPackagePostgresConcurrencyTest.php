<?php

namespace Tests\Feature;

use App\Enums\CredentialFormat;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Models\ManualFulfillmentReview;
use App\Models\ProductStockItem;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\Admin\ManualFulfillmentResolutionService;
use App\Services\Credentials\CredentialDeliveryPresentation;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LinkPackageInvoice;
use Tests\Support\PostgresTestDatabase;
use Tests\Support\RunsPostgresRace;
use Tests\TestCase;

#[Group('concurrency')]
final class LinkPackagePostgresConcurrencyTest extends TestCase
{
    use RunsPostgresRace;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || env('RUN_CONCURRENCY_TESTS') !== '1' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Paket Link races require the isolated PostgreSQL concurrency lane and pcntl.');
        }
        $this->assertSame(0, PostgresTestDatabase::migrateFresh());
        Queue::fake();
        Http::preventStrayRequests();
    }

    public static function competingWriters(): array
    {
        return ['two submits' => [false], 'two submits and refund' => [true]];
    }

    #[DataProvider('competingWriters')]
    public function test_only_one_resolution_and_receipt_group_can_commit(bool $raceRefund): void
    {
        $order = LinkPackageInvoice::make();
        $review = $order->manualFulfillmentReviews()->sole();
        $owner = User::factory()->create(['role' => UserRole::Owner]);
        $items = LinkPackageInvoice::inputs($order);
        $confirmation = app(ManualFulfillmentResolutionService::class)->submitLinkPackages($review, $owner, $items)['confirmation'];
        $submit = static function () use ($review, $owner, $items, $confirmation): string {
            try {
                return app(ManualFulfillmentResolutionService::class)->submitLinkPackages($review, $owner, $items, $confirmation)->state;
            } catch (InvalidOrderTransition) {
                return 'blocked';
            }
        };
        $writers = [$submit, $submit];
        if ($raceRefund) {
            $writers[] = fn () => app(ManualFulfillmentResolutionService::class)
                ->resolve($review, $owner, 'refund', 'Fixture refund', 'fixture-refund-reference', 'success')->state;
        }
        $results = $this->race($writers);

        $resolved = $review->fresh();
        $refunded = $resolved->state === ManualFulfillmentReview::STATE_REFUNDED;
        $this->assertContains($resolved->state, [ManualFulfillmentReview::STATE_FULFILLED, ManualFulfillmentReview::STATE_REFUNDED]);
        $this->assertSame($refunded ? PaymentStatus::Refunded : PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame($refunded ? ['blocked', 'blocked'] : ['blocked', 'fulfilled'], collect($results)->take(2)->sort()->values()->all());
        $this->assertSame($refunded ? 0 : 1, ProductStockItem::query()->where('credential_format', CredentialFormat::LinkPackage)->count());
        $receipts = TelegramOutboundEffect::query()->where('effect_group_key', TelegramOutboundEffectService::manualReceiptGroupKey($order->id))->get();
        $this->assertCount($refunded ? 0 : 1, $receipts);
        $this->assertCount($refunded ? 0 : 1, app(CredentialDeliveryPresentation::class)->linkPackagesForCustomer($order->customer, $order));
        $this->assertStringNotContainsString('fixture-link', json_encode([$results, $receipts, DB::table('product_stock_items')->get()]));
    }
}

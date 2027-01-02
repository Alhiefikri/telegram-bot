<?php

namespace Tests\Feature;

use App\Enums\OrderDeliveryFormat;
use App\Enums\UserRole;
use App\Models\ManualFulfillmentReview;
use App\Models\OrderItem;
use App\Models\User;
use App\Policies\ManualFulfillmentReviewPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ManualFulfillmentReviewPolicyTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('credentialReviewCases')]
    public function test_review_reason_preserves_existing_flows_and_owner_only_order_entry(string $reason, bool $accepts, bool $admin, bool $mixed = false): void
    {
        $account = OrderItem::factory()->create();
        if ($mixed) {
            OrderItem::factory()->for($account->order)->create([
                'delivery_format' => OrderDeliveryFormat::LinkPackage,
                'link_package_origins' => ['https://activation.example.test'],
                'manual_stock' => true,
            ]);
        }
        $review = new ManualFulfillmentReview(['order_id' => $account->order_id, 'reason' => $reason]);
        $policy = new ManualFulfillmentReviewPolicy;
        $owner = (new User)->forceFill(['role' => UserRole::Owner]);
        $operator = (new User)->forceFill(['role' => UserRole::Admin]);
        $finance = (new User)->forceFill(['role' => UserRole::Finance]);

        self::assertSame($accepts, $review->acceptsLocalCredentials());
        self::assertSame($admin, $policy->provideCredentials($operator, $review));
        self::assertTrue($policy->provideCredentials($owner, $review));
        self::assertFalse($policy->provideCredentials($finance, $review));
    }

    public static function credentialReviewCases(): array
    {
        return [
            'order-specific accounts' => [ManualFulfillmentReview::REASON_LOCAL_CREDENTIALS_MISSING, true, false],
            'explicit unlimited mode' => [ManualFulfillmentReview::REASON_MANUAL_UNLIMITED, true, true],
            'finite manual stock mode' => [ManualFulfillmentReview::REASON_MANUAL_STOCK, true, true],
            'duplicate email' => [ManualFulfillmentReview::REASON_UNIQUE_EMAIL_UNAVAILABLE, true, true],
            'supplier review is not a local entry reason' => ['supplier_fulfillment', false, true],
            'mixed package order is owner-only despite stock review reason' => [ManualFulfillmentReview::REASON_MANUAL_STOCK, true, false, true],
        ];
    }
}

<?php

namespace Tests\Feature;

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TelegramOutboundEffectState;
use App\Enums\UserRole;
use App\Exceptions\InvalidOrderTransition;
use App\Models\CustomerUsdtBalanceEntry;
use App\Models\InventoryMovement;
use App\Models\ManualFulfillmentReview;
use App\Models\Order;
use App\Models\Product;
use App\Models\StoreBalanceEntry;
use App\Models\TelegramOutboundEffect;
use App\Models\User;
use App\Services\OrderLifecycle;
use App\Services\Telegram\TelegramOutboundEffectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsLatePaymentBalanceFixture;
use Tests\TestCase;

final class LatePaymentBalanceConversionTest extends TestCase
{
    use BuildsLatePaymentBalanceFixture;
    use RefreshDatabase;

    public static function rails(): array
    {
        return ['QRIS to IDR' => ['IDR'], 'BSC to USDT' => ['USDT']];
    }

    #[DataProvider('rails')]
    public function test_owner_credits_verified_late_payment_only_once_and_cannot_refund_it_again(string $currency): void
    {
        $review = $this->latePayment($currency);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-conversion-test']);
        $show = route('admin.manual-fulfillment-reviews.show', $review);
        $this->actingAs($owner)->get($show)->assertOk()->assertSee('Password Owner');
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('admin.manual-fulfillment-reviews.balance', $review), $this->payload() + ['amount' => 1, 'currency' => 'XTR'])
                ->assertRedirect($show)->assertSessionHasNoErrors();
        }

        $review->refresh();
        $entry = ($currency === 'IDR' ? StoreBalanceEntry::query() : CustomerUsdtBalanceEntry::query())
            ->where('source_id', $review->payment_id)->where('kind', 'late_payment_credit')->sole();
        $this->assertEquals($review->amount, $currency === 'IDR' ? $entry->amount : $entry->amount_micro);
        $this->assertSame($currency.':'.$entry->id, $review->balance_credit_reference);
        $this->assertSame(ManualFulfillmentReview::STATE_CREDITED_TO_BALANCE, $review->state);
        $this->assertSame(OrderStatus::Expired, $review->order->order_status);
        $this->assertSame(PaymentStatus::Paid, $review->payment->status);
        foreach (['fulfill', 'refund'] as $action) {
            $this->from($show)->post(route('admin.manual-fulfillment-reviews.resolve', $review), ['action' => $action, 'reason' => 'Ulang'])
                ->assertSessionHasErrors('review');
        }
        $this->get($show)->assertOk()->assertSee('Dialihkan ke saldo')->assertDontSee('Password Owner');
        $this->expectException(InvalidOrderTransition::class);
        app(OrderLifecycle::class)->applyPaymentRefunded($review->payment);
    }

    public static function unsafeCases(): array
    {
        return [
            'no trusted clock' => ['missing'],
            'late webhook, on-time payment' => ['on-time'],
            'paid exactly at cutoff' => ['at-deadline'],
            'sale already recorded' => ['sold'],
            'receipt acknowledgement' => ['acknowledged'],
            'ambiguous Telegram send' => ['ambiguous'],
            'refund already recorded' => ['refunded'],
            'gross payment amount changed' => ['gross-changed'],
        ];
    }

    #[DataProvider('unsafeCases')]
    public function test_rejects_unsafe_conversion(string $case): void
    {
        $review = $this->latePayment(timing: $case);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-conversion-test']);
        match ($case) {
            'sold' => InventoryMovement::factory()->create(['order_id' => $review->order_id, 'product_id' => Product::factory(), 'type' => InventoryMovementType::Sale]),
            'acknowledged' => $review->order->forceFill(['telegram_credential_message_id' => 42])->save(),
            'ambiguous' => TelegramOutboundEffect::factory()->create([
                'source_type' => Order::class, 'source_id' => $review->order_id,
                'effect_type' => TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS,
                'state' => TelegramOutboundEffectState::Unknown,
            ]),
            'refunded' => $review->update(['state' => ManualFulfillmentReview::STATE_REFUNDED, 'refund_provider_reference' => 'confirmed-outgoing']),
            'gross-changed' => $review->payment->update(['provider_total_payment' => $review->amount + 500]),
            default => null,
        };
        $this->actingAs($owner)->get(route('admin.manual-fulfillment-reviews.show', $review))->assertOk()->assertDontSee('Password Owner');
        $this->post(route('admin.manual-fulfillment-reviews.balance', $review), $this->payload())->assertSessionHasErrors('balance_conversion');
        $this->assertDatabaseMissing('store_balance_entries', ['source_id' => $review->payment_id]);
    }

    public function test_password_is_required_per_action_and_is_never_flashed(): void
    {
        $review = $this->latePayment();
        $url = route('admin.manual-fulfillment-reviews.balance', $review);
        $this->actingAs(User::factory()->create(['role' => UserRole::Finance]))->post($url, $this->payload())->assertForbidden();
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-conversion-test']);
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post($url, $this->payload('incorrect-owner-password'))->assertSessionHasErrors('password');
        $this->post($url, $this->payload(null))->assertSessionHasErrors('password');
        $this->assertNull(session()->getOldInput('password'));
        $this->assertSame(ManualFulfillmentReview::STATE_PENDING, $review->fresh()->state);
        $this->assertDatabaseMissing('store_balance_entries', ['source_id' => $review->payment_id]);
    }

    public function test_password_throttle_is_shared_across_invoices(): void
    {
        $first = route('admin.manual-fulfillment-reviews.balance', $this->latePayment());
        $secondReview = $this->latePayment();
        $second = route('admin.manual-fulfillment-reviews.balance', $secondReview);
        $owner = User::factory()->create(['role' => UserRole::Owner, 'password' => 'owner-conversion-test']);
        $this->actingAs($owner);
        for ($i = 0; $i < 6; $i++) {
            $this->post($i % 2 === 0 ? $first : $second, $this->payload('incorrect'))->assertSessionHasErrors('password');
        }
        $this->post($second, $this->payload())->assertTooManyRequests();
        $this->assertSame(ManualFulfillmentReview::STATE_PENDING, $secondReview->fresh()->state);
    }

    private function payload(?string $password = 'owner-conversion-test'): array
    {
        return ['password' => $password, 'balance_reason' => 'Pelanggan setuju menerima saldo.', 'balance_confirm' => '1'];
    }
}

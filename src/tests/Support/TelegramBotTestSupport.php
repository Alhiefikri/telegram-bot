<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\TelegramOutboundEffect;
use App\Services\Telegram\TelegramIntentSession;
use App\Services\Telegram\TelegramOutboundEffectService;
use App\Services\Telegram\TelegramReceiptNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

abstract class TelegramBotTestSupport extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.telegram', [
            'token' => 'bot-token',
            'webhook_secret' => 'secret',
            'api_base_url' => 'https://api.telegram.org',
            'webhook_fast_callback_ack' => false,
            'default_payment_method' => 'BRIVA',
        ]);
        config()->set('services.pakasir', [
            'slug' => 'sedulur-digital',
            'api_key' => 'pakasir-key',
            'base_url' => 'https://app.pakasir.test',
            'redirect_url' => null,
            'qris_only' => false,
        ]);
        config()->set('queue.default', 'sync');
    }

    protected function fakeTelegramHttp(array $extraFakes = []): void
    {
        Http::preventStrayRequests();
        $wildcardFake = $extraFakes['https://api.telegram.org/*'] ?? Http::response(['ok' => true]);
        $defaults = [
            'https://api.telegram.org/*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 123456, 'photo' => [['file_id' => 'fake-photo-file-id']]]]),
        ];
        if (! array_key_exists('https://api.telegram.org/*', $extraFakes)) {
            $defaults['https://api.telegram.org/*/sendMessage'] = Http::response(['ok' => true, 'result' => ['message_id' => 123457]]);
        }
        unset($extraFakes['https://api.telegram.org/*']);

        Http::fake(array_merge($defaults, $extraFakes, [
            'https://api.telegram.org/*' => $wildcardFake,
        ]));
    }

    protected function existingPhotoReceipt(Order $order, ?bool $documentDelivery = null, bool $compact = true): TelegramOutboundEffect
    {
        $plan = app(TelegramReceiptNotifier::class)->receiptPlan($order, $documentDelivery, $compact);
        $groupKey = TelegramOutboundEffectService::receiptEffectGroupKey($order->id);
        $first = null;
        foreach ($plan->photoUnits() as $index => $unit) {
            $sequence = $index + 1;
            $effect = TelegramOutboundEffect::query()->create([
                'effect_key' => $groupKey.':fixture:'.$sequence,
                'effect_group_key' => $groupKey,
                'sequence' => $sequence,
                'effect_type' => TelegramOutboundEffectService::TYPE_RECEIPT_CREDENTIALS,
                'source_type' => Order::class,
                'source_id' => $order->id,
                'target_type' => 'customer',
                'telegram_chat_id' => $order->customer->telegram_id,
                'queue' => TelegramOutboundEffectService::RECEIPT_QUEUE,
                'telegram_method' => $index === 0 ? 'sendPhoto' : ($plan->usesDocument() ? 'sendDocument' : 'sendMessage'),
                'template_version' => TelegramOutboundEffectService::TEMPLATE_RECEIPT_PHOTO_CAPTION,
                'state' => 'pending',
                'next_attempt_at' => now(),
                'outcome_metadata' => [
                    'render_mode' => $plan->usesDocument() ? 'photo_document' : 'photo_caption',
                    'receipt_layout_version' => $compact ? 'v2' : 'legacy',
                    'credential_layout_version' => 'copy-v1',
                    'receipt_actions_version' => TelegramOutboundEffectService::RECEIPT_ACTIONS_OPT_IN_VERSION,
                    'receipt_chunk_count' => $plan->photoUnitCount(),
                    'product_count' => $plan->productCount(),
                    'account_count' => $plan->accountCount(),
                    'contains_credentials' => $unit->containsCredentials(),
                    'unit_role' => $index === 0 ? 'invoice_caption' : 'receipt_chunk',
                    'delivery_context' => 'receipt',
                ],
            ]);
            $first ??= $effect;
        }

        return $first;
    }

    protected function postTelegramWebhook(array $payload, string $secret = 'secret'): TestResponse
    {
        return $this->postJson('/api/webhook/telegram', $payload, [
            'X-Telegram-Bot-Api-Secret-Token' => $secret,
        ]);
    }

    protected function detailPaymentAction(Customer $customer, Product $product, string $rail = 'qris', int $quantity = 1): string
    {
        $selection = app(TelegramIntentSession::class)->start($customer, $product->id, $quantity, $customer->locale ?? 'id');

        return "detail:pay:{$rail}:{$product->id}:{$selection['interactionToken']}";
    }

    /**
     * Catalog entries carry the origin token of the list they were rendered
     * from, so their product detail can return to that exact list.
     */
    protected function assertProductEntryCallback(int $productId, mixed $callbackData): void
    {
        $this->assertMatchesRegularExpression(
            '/\Aproduct:'.$productId.':o[a-f0-9]{16}\z/D',
            (string) $callbackData,
        );
    }

    protected function telegramRequestField(Request $request, string $field): mixed
    {
        $data = $request->data();
        if (array_key_exists($field, $data)) {
            return $data[$field];
        }

        foreach ($data as $part) {
            if (is_array($part) && ($part['name'] ?? null) === $field) {
                return $part['contents'] ?? null;
            }
        }

        return null;
    }

    protected function telegramEntityText(string $text, array $entity): string
    {
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $start = (int) ($entity['offset'] ?? 0) * 2;
        $length = (int) ($entity['length'] ?? 0) * 2;

        return mb_convert_encoding(substr($utf16, $start, $length), 'UTF-8', 'UTF-16LE');
    }

    protected function messageUpdate(int $id, string $text, array $from = [], int $chatId = 12345, string $chatType = 'private'): array
    {
        $fromId = $from['id'] ?? $chatId;

        return [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'chat' => ['id' => $chatId, 'type' => $chatType],
                'from' => array_merge(['id' => $fromId, 'first_name' => 'Tester'], $from),
                'text' => $text,
            ],
        ];
    }

    protected function callbackUpdate(int $id, string $callbackId, string $data, array $from = [], int $chatId = 12345, string $chatType = 'private', ?int $messageId = null): array
    {
        $fromId = $from['id'] ?? $chatId;

        return [
            'update_id' => $id,
            'callback_query' => [
                'id' => $callbackId,
                'from' => array_merge(['id' => $fromId, 'first_name' => 'Tester'], $from),
                'message' => array_filter([
                    'message_id' => $messageId,
                    'chat' => ['id' => $chatId, 'type' => $chatType],
                ], fn ($value) => $value !== null),
                'data' => $data,
            ],
        ];
    }

    protected function paymentPhotoUpdate(
        int $id,
        string $invoiceNumber,
        array $from = [],
        int $chatId = 12345,
        string $smallPhotoId = 'small-photo',
        string $largePhotoId = 'large-photo'
    ): array {
        $fromId = $from['id'] ?? $chatId;

        return [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'chat' => ['id' => $chatId],
                'from' => array_merge(['id' => $fromId, 'first_name' => 'Tester'], $from),
                'caption' => '/payment '.$invoiceNumber,
                'photo' => [
                    ['file_id' => $smallPhotoId, 'width' => 100, 'height' => 100],
                    ['file_id' => $largePhotoId, 'width' => 800, 'height' => 800],
                ],
            ],
        ];
    }
}

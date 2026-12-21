<?php

namespace Tests\Unit\Services\Telegram;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\BscPaymentReceiver;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentBscDetail;
use App\Models\TelegramUiIcon;
use App\Services\KlikQris\KlikQrisNativeQrisOutcome;
use App\Services\KlikQris\KlikQrisPayableNativeQris;
use App\Services\Pakasir\PakasirQrisTransaction;
use App\Services\Sakurupiah\SakurupiahInvoiceOutcome;
use App\Services\Telegram\CustomEmojiCapability;
use App\Services\Telegram\TelegramPaymentInstruction;
use App\Services\Telegram\TelegramPaymentInstructionRenderer;
use App\Services\Telegram\TelegramProductNameRenderer;
use App\Services\Telegram\TelegramQrCodeRenderer;
use App\Services\Telegram\TelegramTopUpSupport;
use App\Services\Telegram\TelegramTranslationCatalog;
use App\Services\Telegram\TelegramUiIcons;
use App\Services\WijayaPay\WijayaPayPayableInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramPaymentInstructionRendererTest extends TestCase
{
    use RefreshDatabase;

    private RecordingQrCodeRenderer $qrCodes;

    private string $originalTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalTimezone = date_default_timezone_get();
        config()->set('app.timezone', 'Asia/Jakarta');
        date_default_timezone_set('Asia/Jakarta');

        $this->qrCodes = new RecordingQrCodeRenderer;
        $this->instance(TelegramQrCodeRenderer::class, $this->qrCodes);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);

        parent::tearDown();
    }

    public function test_hosted_pakasir_instruction_uses_indonesian_caption_and_buyer_actions_for_id_locale(): void
    {
        $expiresAt = CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta');
        $order = $this->orderWithItems($expiresAt);
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-HOSTED-103',
            'amount' => 125000,
        ]);
        $paymentUrl = 'https://pakasir.example/pay/PKS-HOSTED-103?token=hosted-token';

        $instruction = $this->renderer()->hostedPakasir($order, $payment, $paymentUrl, false, 'id');

        $this->assertSame([$paymentUrl], $this->qrCodes->renderedContents);
        $this->assertSame('qr-png:'.$paymentUrl, $instruction->photoContents);
        $this->assertSame('qris-checkout-PKS-HOSTED-103.png', $instruction->filename);
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'id');
        $this->assertCaptionIncludes($instruction, [
            '🧾 Invoice: INV-RENDERER-103',
            '📦 Produk: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit',
            '🔢 Jumlah: 3',
            '💰 Total: Rp125.000',
            '⏳ Order aktif sampai: 04 Jul 2026 16:30 WIB',
        ]);
        $this->assertStringContainsString('📲 Scan QRIS di atas, atau tap tombol bayar untuk buka halaman pembayaran.', $instruction->caption());
        $this->assertStringContainsString('sistem akan verifikasi otomatis', $instruction->caption());
        $this->assertStringNotContainsString('Pakasir', $instruction->caption());
        $this->assertStringNotContainsString('Pakasir', json_encode($instruction->replyMarkup) ?: '');
    }

    public function test_hosted_pakasir_instruction_uses_english_caption_and_buyer_actions_for_en_locale(): void
    {
        $expiresAt = CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta');
        $order = $this->orderWithItems($expiresAt);
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-HOSTED-EN-103',
            'amount' => 125000,
        ]);
        $paymentUrl = 'https://pakasir.example/pay/PKS-HOSTED-EN-103?token=hosted-token';

        $instruction = $this->renderer()->hostedPakasir($order, $payment, $paymentUrl, false, 'en');

        $this->assertSame([$paymentUrl], $this->qrCodes->renderedContents);
        $this->assertSame('qr-png:'.$paymentUrl, $instruction->photoContents);
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'en');
        $this->assertCaptionIncludes($instruction, [
            '🧾 Invoice: INV-RENDERER-103',
            '📦 Products: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit',
            '🔢 Quantity: 3',
            '💰 Total: Rp125.000',
            '⏳ Order active until: 04 Jul 2026 16:30 WIB',
        ]);
        $this->assertStringContainsString('Scan the QRIS code above', $instruction->caption());
        $this->assertStringContainsString('payment page', $instruction->caption());
        $this->assertStringContainsString('verified automatically', $instruction->caption());
        $this->assertEnglishCaptionOmitsIndonesianPaymentCopy($instruction);
    }

    public function test_fallback_hosted_instruction_explains_redirect_in_indonesian_for_id_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-FALLBACK-ID-103',
            'amount' => 125000,
        ]);
        $paymentUrl = 'https://pakasir.example/pay/PKS-FALLBACK-ID-103?token=fallback-token';

        $instruction = $this->renderer()->hostedPakasir($order, $payment, $paymentUrl, true, 'id');

        $this->assertCaptionIncludes($instruction, [
            '⚠️ Checkout QRIS dialihkan',
            'QRIS langsung belum bisa dibuat otomatis. Order tetap pending dan stok tetap dipegang.',
            'Gunakan QR/link website di bawah untuk lanjut bayar.',
            '📦 Produk: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit',
        ]);
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'id');
    }

    public function test_fallback_hosted_instruction_explains_redirect_in_english_for_en_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-FALLBACK-EN-103',
            'amount' => 125000,
        ]);
        $paymentUrl = 'https://pakasir.example/pay/PKS-FALLBACK-EN-103?token=fallback-token';

        $instruction = $this->renderer()->hostedPakasir($order, $payment, $paymentUrl, true, 'en');

        $this->assertStringContainsString('QRIS checkout', $instruction->caption());
        $this->assertStringContainsString('could not be created automatically', $instruction->caption());
        $this->assertStringContainsString('payment link below', $instruction->caption());
        $this->assertContains('📦 Products: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit', $instruction->captionLines());
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'en');
        $this->assertEnglishCaptionOmitsIndonesianPaymentCopy($instruction);
    }

    public function test_native_qris_instruction_uses_indonesian_caption_and_buyer_actions_for_id_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-QRIS-103',
            'amount' => 125000,
            'provider_expires_at' => CarbonImmutable::parse('2026-07-04 16:00:00', 'Asia/Jakarta'),
            'expired_at' => CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'),
        ]);
        $paymentNumber = '00020101021226610016ID.CO.QRIS.ISSUE103';
        $paymentUrl = 'https://pakasir.example/pay/PKS-QRIS-103?token=native-token';
        $transaction = $this->nativeTransaction($paymentNumber);

        $instruction = $this->renderer()->nativePakasir($order, $payment, $transaction, $paymentUrl, 'id');

        $this->assertSame([$paymentNumber], $this->qrCodes->renderedContents);
        $this->assertSame('qr-png:'.$paymentNumber, $instruction->photoContents);
        $this->assertSame('qris-PKS-QRIS-103.png', $instruction->filename);
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'id');
        $this->assertCaptionIncludes($instruction, [
            '🧾 Invoice: INV-RENDERER-103',
            '📦 Produk: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit',
            '🔢 Jumlah: 3',
            '💰 Total produk: Rp125.000',
            '🏷️ Biaya QRIS: Rp875',
            '💳 Total bayar QRIS: Rp125.875',
            '⏳ Batas bayar QRIS: 04 Jul 2026 15:45 WIB',
        ]);
        $this->assertStringContainsString('QR tidak bisa discan', $instruction->caption());
        $this->assertStringContainsString('Biaya QRIS dibayar pelanggan dan sudah termasuk dalam total di atas.', $instruction->caption());
        $this->assertStringContainsString('Bayar via Website', $instruction->caption());
        $this->assertStringNotContainsString('Pakasir', $instruction->caption());
        $this->assertStringNotContainsString('Pakasir', json_encode($instruction->replyMarkup) ?: '');
    }

    public function test_native_qris_instruction_uses_english_caption_and_buyer_actions_for_en_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-QRIS-EN-103',
            'amount' => 125000,
            'provider_expires_at' => CarbonImmutable::parse('2026-07-04 16:00:00', 'Asia/Jakarta'),
            'expired_at' => CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'),
        ]);
        $paymentNumber = '00020101021226610016EN.CO.QRIS.ISSUE103';
        $paymentUrl = 'https://pakasir.example/pay/PKS-QRIS-EN-103?token=native-token';
        $transaction = $this->nativeTransaction($paymentNumber);

        $instruction = $this->renderer()->nativePakasir($order, $payment, $transaction, $paymentUrl, 'en');

        $this->assertSame([$paymentNumber], $this->qrCodes->renderedContents);
        $this->assertSame('qr-png:'.$paymentNumber, $instruction->photoContents);
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'en');
        $this->assertCaptionIncludes($instruction, [
            '🧾 Invoice: INV-RENDERER-103',
            '📦 Products: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit',
            '🔢 Quantity: 3',
            '💰 Product total: Rp125.000',
            '🏷️ QRIS fee: Rp875',
            '💳 Total QRIS payment: Rp125.875',
            '⏳ QRIS payment deadline: 04 Jul 2026 15:45 WIB',
        ]);
        $this->assertStringContainsString('If the QR code cannot be scanned', $instruction->caption());
        $this->assertStringContainsString('Pay via Website', $instruction->caption());
        $this->assertStringContainsString('verified automatically', $instruction->caption());
        $this->assertStringContainsString('The QRIS fee is paid by the customer and is included in the total above.', $instruction->caption());
        $this->assertEnglishCaptionOmitsIndonesianPaymentCopy($instruction);
    }

    public function test_klikqris_instruction_localizes_warning_for_id_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = $this->klikPayment($order, 125000, '125875.00', 125875);
        $payable = KlikQrisPayableNativeQris::fromPayment($payment);

        $instruction = $this->renderer()->klikQris($order, $payable, 'qris-png:klikqris', 'id');

        $this->assertContains('⚠️ Jangan membulatkan atau mengubah satu digit pun.', $instruction->captionLines());
        $this->assertStringNotContainsString('Do not round or change any digit.', $instruction->caption());
    }

    public function test_native_qris_expiry_from_provider_utc_is_rendered_in_configured_app_timezone(): void
    {
        config()->set('app.timezone', 'Asia/Singapore');

        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 18:00:00', 'Asia/Singapore'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-QRIS-SG-103',
            'amount' => 125000,
            'expired_at' => CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Singapore'),
        ]);
        $paymentNumber = '00020101021226610016SG.QRIS.EXPIRY103';
        $paymentUrl = 'https://pakasir.example/pay/PKS-QRIS-SG-103?token=native-token';
        $transaction = PakasirQrisTransaction::fromPayload([
            'payment' => [
                'project' => 'warung-ai',
                'order_id' => 'PKS-QRIS-SG-103',
                'amount' => 125000,
                'total_payment' => 125000,
                'payment_method' => 'qris',
                'payment_number' => $paymentNumber,
                'expired_at' => '2026-07-04T08:45:00+00:00',
            ],
        ]);

        $instruction = $this->renderer()->nativePakasir($order, $payment, $transaction, $paymentUrl, 'id');

        $this->assertContains(
            '⏳ Batas bayar QRIS: 04 Jul 2026 16:45 Asia/Singapore',
            $instruction->captionLines(),
            "Caption lines:\n".$instruction->caption(),
        );
        $this->assertStringNotContainsString('08:45', $instruction->caption());
        $this->assertStringNotContainsString('UTC', $instruction->caption());
    }

    #[DataProvider('klikQrisExactAmountDisplays')]
    public function test_klikqris_instruction_displays_the_validated_provider_total_as_rupiah(mixed $providerValue, string $expectedDisplay): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = $this->klikPayment($order, 1000, $providerValue, 1016);
        $payable = KlikQrisPayableNativeQris::fromPayment($payment);

        $instruction = $this->renderer()->klikQris($order, $payable, 'provider-qris-png', 'en');

        $this->assertSame('provider-qris-png', $instruction->photoContents);
        $this->assertContains(
            '💳 Total QRIS payment: '.$expectedDisplay,
            $instruction->captionLines(),
            "Caption lines:\n".$instruction->caption(),
        );
        $this->assertStringNotContainsString('IDR 1016.00', $instruction->caption(), 'Provider decimal padding must not reach the caption.');
    }

    public static function klikQrisExactAmountDisplays(): array
    {
        return [
            'integer' => [1016, 'Rp1.016'],
            'integer string' => ['1016', 'Rp1.016'],
            'one zero decimal' => ['1016.0', 'Rp1.016'],
            'two zero decimals' => ['1016.00', 'Rp1.016'],
        ];
    }

    public function test_klikqris_payable_payload_refuses_mismatched_persisted_provider_amount(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = $this->klikPayment($order, 1000, '1017.00', 1016);

        $this->expectException(\RuntimeException::class);

        KlikQrisPayableNativeQris::fromPayment($payment);
    }

    public function test_manual_instruction_uses_indonesian_caption_and_buyer_actions_for_id_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $manualQrContents = file_get_contents(public_path('qr-lhie.jpg'));
        $this->assertIsString($manualQrContents);

        $instruction = $this->renderer()->manual($order, [
            'label' => 'QR Manual BCA',
            'name' => 'Lhie Store QRIS',
        ], 'warung_support', 'id');

        $this->assertSame([], $this->qrCodes->renderedContents);
        $this->assertSame($manualQrContents, $instruction->photoContents);
        $this->assertSame('qr-lhie.jpg', $instruction->filename);
        $this->assertManualActions($instruction, $order, 'id');
        $this->assertCaptionIncludes($instruction, [
            '✅ Checkout berhasil dibuat',
            '🧾 Invoice: INV-RENDERER-103',
            '💰 Total: Rp 125.000',
            '💳 Bayar via: QR Manual BCA',
            '📲 Scan QR di atas dan bayar sesuai nominal.',
            '⏳ Batas bayar: 04 Jul 2026 16:30 WIB',
        ]);
        $this->assertStringNotContainsString('Sourdough Starter', $instruction->caption());
        $this->assertStringNotContainsString('/payment', $instruction->caption());
    }

    public function test_payment_deadline_month_is_resolved_by_translation_catalog(): void
    {
        $translator = Mockery::mock(Translator::class);
        $translator->shouldReceive('get')->andReturnUsing(function (string $key): string {
            return match ($key) {
                'date.month.8' => 'Catalog August',
                'payment.manual.deadline_short' => 'Deadline: :date',
                default => $key,
            };
        });
        $renderer = new TelegramPaymentInstructionRenderer(
            $this->qrCodes,
            new TelegramTranslationCatalog($translator, app(TelegramUiIcons::class)),
            app(TelegramProductNameRenderer::class),
            app(TelegramTopUpSupport::class),
            app(TelegramUiIcons::class),
        );
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-08-04 16:30:00', 'Asia/Jakarta'));

        $instruction = $renderer->manual($order, [
            'label' => 'BCA Manual QR',
            'name' => 'Lhie Store QRIS',
        ], 'warung_support', 'en');

        $this->assertStringContainsString('04 Catalog August 2026 16:30 WIB', $instruction->caption());
    }

    #[DataProvider('paymentDeadlineMonthCases')]
    public function test_payment_deadline_month_is_localized_for_each_supported_locale(string $locale, string $month): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-08-04 16:30:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-MONTH-'.$locale,
            'amount' => 125000,
        ]);

        $instruction = $this->renderer()->hostedPakasir($order, $payment, 'https://pakasir.example/pay/month', false, $locale);

        $this->assertStringContainsString('04 '.$month.' 2026 16:30 WIB', $instruction->caption());
    }

    public static function paymentDeadlineMonthCases(): array
    {
        return [
            'indonesian' => ['id', 'Agu'],
            'english' => ['en', 'Aug'],
            'malay' => ['ms', 'Ogo'],
        ];
    }

    public function test_manual_instruction_uses_english_caption_and_buyer_actions_for_en_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $manualQrContents = file_get_contents(public_path('qr-lhie.jpg'));
        $this->assertIsString($manualQrContents);

        $instruction = $this->renderer()->manual($order, [
            'label' => 'BCA Manual QR',
            'name' => 'Lhie Store QRIS',
        ], 'warung_support', 'en');

        $this->assertSame([], $this->qrCodes->renderedContents);
        $this->assertSame($manualQrContents, $instruction->photoContents);
        $this->assertSame('qr-lhie.jpg', $instruction->filename);
        $this->assertManualActions($instruction, $order, 'en');
        $this->assertCaptionIncludes($instruction, [
            '✅ Checkout created',
            '🧾 Invoice: INV-RENDERER-103',
            '💰 Total: Rp 125.000',
            '💳 Pay via: BCA Manual QR',
            '📲 Scan the QR above and pay the exact amount.',
            '⏳ Pay by: 04 Jul 2026 16:30 WIB',
        ]);
        $this->assertStringNotContainsString('Sourdough Starter', $instruction->caption());
        $this->assertStringNotContainsString('/payment', $instruction->caption());
        $this->assertEnglishCaptionOmitsIndonesianPaymentCopy($instruction);
    }

    public function test_manual_instruction_uses_malay_caption_and_buyer_actions_for_ms_locale(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $paymentOption = [
            'label' => 'QR Manual BCA',
            'name' => 'Lhie Store QRIS',
        ];

        $instruction = $this->renderer()->manual($order, $paymentOption, 'warung_support', 'ms');

        $this->assertManualActions($instruction, $order, 'ms');
        $this->assertCaptionIncludes($instruction, [
            '✅ Checkout berjaya dibuat',
            '🧾 Invois: INV-RENDERER-103',
            '💰 Jumlah: Rp 125.000',
            '💳 Bayar melalui: QR Manual BCA',
            '📲 Imbas QR di atas dan bayar mengikut jumlah tepat.',
            '⏳ Bayar sebelum: 04 Jul 2026 16:30 WIB',
        ]);
        $this->assertStringNotContainsString('Sourdough Starter', $instruction->caption());
        $this->assertStringNotContainsString('/payment', $instruction->caption());
    }

    public function test_hosted_pakasir_instruction_uses_malay_caption_and_actions(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-HOSTED-MS-103',
            'amount' => 125000,
        ]);
        $paymentUrl = 'https://pakasir.example/pay/PKS-HOSTED-MS-103?token=malay-token';

        $instruction = $this->renderer()->hostedPakasir($order, $payment, $paymentUrl, false, 'ms');

        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'ms');
        $this->assertCaptionIncludes($instruction, [
            '🧾 Invois: INV-RENDERER-103',
            '📦 Produk: 🛍️ Sourdough Starter x2, 🛍️ Kefir Kit',
            '🔢 Kuantiti: 3',
            '💰 Jumlah: Rp125.000',
            '⏳ Pesanan aktif sehingga: 04 Jul 2026 16:30 WIB',
        ]);
        $this->assertStringContainsString('📲 Imbas kod QRIS di atas', $instruction->caption());
        $this->assertStringContainsString('Selepas bayaran berjaya', $instruction->caption());
    }

    public function test_native_pakasir_instruction_uses_malay_fee_and_deadline_copy(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'merchant_ref' => 'PKS-QRIS-MS-103',
            'amount' => 125000,
            'provider_expires_at' => CarbonImmutable::parse('2026-07-04 16:00:00', 'Asia/Jakarta'),
            'expired_at' => CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'),
        ]);
        $transaction = $this->nativeTransaction('00020101021226610016MS.QRIS.ISSUE103');
        $paymentUrl = 'https://pakasir.example/pay/PKS-QRIS-MS-103?token=native-token';

        $instruction = $this->renderer()->nativePakasir($order, $payment, $transaction, $paymentUrl, 'ms');

        $this->assertCaptionIncludes($instruction, [
            '💰 Jumlah produk: Rp125.000',
            '🏷️ Yuran QRIS: Rp875',
            '💳 Jumlah bayaran QRIS: Rp125.875',
            '⏳ Tarikh akhir bayaran QRIS: 04 Jul 2026 15:45 WIB',
        ]);
        $this->assertStringContainsString('Yuran QRIS dibayar oleh pelanggan', $instruction->caption());
        $this->assertStringContainsString('Jika QR tidak boleh diimbas', $instruction->caption());
        $this->assertPakasirActions($instruction, $order, $paymentUrl, 'ms');
    }

    public function test_klikqris_payable_and_retry_states_use_malay_copy(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));
        $payment = $this->klikPayment($order, 125000, '125875.00', 125875);
        $payable = KlikQrisPayableNativeQris::fromPayment($payment);

        $instruction = $this->renderer()->klikQris($order, $payable, 'qris-png:klikqris', 'ms');
        $retry = $this->renderer()->klikQrisRetry($order, KlikQrisNativeQrisOutcome::ProviderTotalPending, 'ms')['text'];

        $this->assertCaptionIncludes($instruction, [
            '✅ Checkout QRIS berjaya dibuat',
            '🧾 Invois: INV-RENDERER-103',
            '💳 Jumlah bayaran QRIS: Rp125.875',
        ]);
        $this->assertStringContainsString('QRIS ini sah selama 15 minit', $instruction->caption());
        $this->assertStringContainsString('Menunggu jumlah akhir', $retry);
        $this->assertStringContainsString('Jangan bayar jumlah produk sahaja', $retry);
        $this->assertStringContainsString('Semak Bayaran', json_encode($instruction->replyMarkup) ?: '');
        $this->assertStringContainsString('Batalkan Pesanan', json_encode($instruction->replyMarkup) ?: '');
    }

    #[DataProvider('klikQrisUnavailableOutcomes')]
    public function test_klikqris_notice_explains_the_outcome_without_a_payment_action(
        KlikQrisNativeQrisOutcome $outcome,
        string $reason,
    ): void {
        $order = Order::factory()->create();

        $notice = $this->renderer()->klikQrisRetry($order, $outcome, 'en');

        $this->assertStringContainsString($reason, $notice['text']);
        $this->assertStringContainsString($order->invoice_number, $notice['text']);
        $this->assertStringContainsString('Manual QR is not available for this invoice', $notice['text']);
        $this->assertStringNotContainsString('Check Payment', $notice['text']);
        $this->assertSame([[
            ['text' => '❌ Cancel Order', 'callback_data' => 'buyer:cancel-pending:'.$order->id],
        ]], $notice['reply_markup']['inline_keyboard']);
        $this->assertSame([], $this->qrCodes->renderedContents);
    }

    public static function klikQrisUnavailableOutcomes(): array
    {
        return [
            'still creating' => [KlikQrisNativeQrisOutcome::Creating, 'Your automatic QR is still being created'],
            'status not confirmed' => [KlikQrisNativeQrisOutcome::RecoveryPending, 'could not confirm that your automatic QR was created'],
            'amount not confirmed' => [KlikQrisNativeQrisOutcome::ProviderTotalPending, 'The final payable amount has not been confirmed'],
            'QR cannot be displayed' => [KlikQrisNativeQrisOutcome::InvalidProviderResult, 'The automatic QR could not be displayed'],
        ];
    }

    #[DataProvider('klikQrisExpiredLocales')]
    public function test_klikqris_expiry_notice_never_offers_manual_qr_or_cancel(string $locale, string $warning): void
    {
        config()->set('services.telegram.admin_telegram_chat_id', '999');
        $order = $this->klikQrisOrderWithPendingPayment();

        $notice = $this->renderer()->klikQrisRetry($order, KlikQrisNativeQrisOutcome::Expired, $locale);

        $this->assertStringContainsString($warning, $notice['text']);
        $this->assertStringContainsString($order->invoice_number, $notice['text']);
        $this->assertSame([], $notice['reply_markup']);
    }

    public static function klikQrisExpiredLocales(): array
    {
        return [
            'Indonesian' => ['id', 'Jangan bayar QR ini'],
            'English' => ['en', 'Do not pay it'],
            'Malay' => ['ms', 'Jangan bayar QR ini'],
        ];
    }

    #[DataProvider('ineligibleKlikQrisManualAlternatives')]
    public function test_klikqris_retry_hides_manual_option_for_ineligible_payments(array $paymentOverrides, string $adminChat): void
    {
        $this->travelTo('2026-07-04 16:00:00 Asia/Jakarta');
        config()->set('services.telegram.admin_telegram_chat_id', $adminChat);
        $order = $this->klikQrisOrderWithPendingPayment($paymentOverrides);

        $notice = $this->renderer()->klikQrisRetry($order, KlikQrisNativeQrisOutcome::RecoveryPending, 'id');

        $this->assertStringContainsString('QR Manual tidak tersedia untuk invoice ini', $notice['text']);
        $this->assertStringNotContainsString('tekan Gunakan QR Manual', $notice['text']);
        $this->assertSame(['buyer:cancel-pending:'.$order->id], array_column(array_merge(...$notice['reply_markup']['inline_keyboard']), 'callback_data'));
    }

    public static function ineligibleKlikQrisManualAlternatives(): array
    {
        return [
            'no owner chat for manual review' => [[], ''],
            'already paid' => [['status' => PaymentStatus::Paid], '999'],
            'not a QR method' => [['method' => 'VA'], '999'],
            'amount differs from order' => [['amount' => 7999], '999'],
            'provider deadline reached' => [['provider_expires_at' => '2026-07-04 16:00:00'], '999'],
        ];
    }

    public function test_klikqris_manual_button_uses_saved_unicode_when_premium_icons_are_unavailable(): void
    {
        config()->set('services.telegram.admin_telegram_chat_id', '999');
        $order = $this->klikQrisOrderWithPendingPayment();
        $icon = TelegramUiIcon::query()->where('key', 'menu.manual_qr')->sole();
        $icon->update(['fallback_emoji' => '🪙', 'custom_emoji_id' => '5368324170671202286']);
        app(CustomEmojiCapability::class)->markUnavailable('Premium icon unavailable');

        $notice = $this->renderer()->klikQrisRetry($order, KlikQrisNativeQrisOutcome::RecoveryPending, 'ms');

        $this->assertSame([
            'text' => '🪙 Gunakan QR Manual',
            'callback_data' => 'checkout-manual:ask:'.$order->payments()->sole()->id,
        ], $notice['reply_markup']['inline_keyboard'][0][0]);
        $this->assertStringContainsString('disemak oleh pemilik kedai', $notice['text']);
    }

    private function klikQrisOrderWithPendingPayment(array $paymentOverrides = []): Order
    {
        $deadline = now()->addMinutes(15);
        $order = Order::factory()->create([
            'order_status' => OrderStatus::PendingPayment,
            'payment_status' => PaymentStatus::Pending,
            'currency' => 'IDR',
            'total_amount' => 8000,
            'expires_at' => $deadline,
        ]);
        Payment::factory()->for($order)->create(array_replace([
            'provider' => 'klikqris',
            'method' => 'QRIS',
            'currency' => 'IDR',
            'amount' => 8000,
            'status' => PaymentStatus::Pending,
            'expired_at' => $deadline,
        ], $paymentOverrides));

        return $order;
    }

    public function test_sakurupiah_presentation_pending_retry_copy_warns_without_provider_data(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 17:00:00', 'Asia/Jakarta'));

        $retry = $this->renderer()->sakurupiahRetry(
            $order,
            SakurupiahInvoiceOutcome::ProviderPresentationPending,
            'en',
        );

        $this->assertStringContainsString('safe QRIS payment display', $retry);
        $this->assertStringContainsString('Do not pay', $retry);
        $this->assertStringNotContainsString('provider-secret', $retry);
    }

    #[DataProvider('bscInstructionLocales')]
    public function test_bsc_instruction_renders_the_exact_snapshotted_payable_amount(
        string $locale,
        string $title,
        string $sendExactlyLabel,
        string $validityLabel,
        string $checkStatusLabel,
    ): void {
        $this->travelTo(CarbonImmutable::parse('2026-07-04 16:00:00', 'Asia/Jakarta'));
        $expiresAt = CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta');
        $order = $this->orderWithItems($expiresAt);
        $receiver = BscPaymentReceiver::factory()->verified()->active()->create([
            'address' => '0x1111111111111111111111111111111111111111',
            'token_contract' => '0x55d398326f99059ff775485246999027b3197955',
        ]);
        $payment = Payment::factory()->for($order)->create([
            'provider' => 'manual',
            'method' => 'USDT_BEP20',
            'amount' => 2_500_100,
            'currency' => 'USDT',
            'status' => PaymentStatus::Pending,
            'expired_at' => $expiresAt,
        ]);
        PaymentBscDetail::query()->create([
            'payment_id' => $payment->id,
            'receiver_id' => $receiver->id,
            'receiver_address' => $receiver->address_normalized,
            'chain_id' => 56,
            'token_contract' => $receiver->token_contract,
            'token_decimals' => 18,
            'required_confirmations' => 3,
            'requires_finalized_block' => false,
            'confirmation_grace_minutes' => 3,
            'base_amount_micro' => 2_500_000,
            'payable_amount_micro' => 2_500_100,
            'expected_token_units' => '2500100000000000000',
            'verification_status' => PaymentBscDetail::STATUS_AWAITING_TRANSFER,
        ]);

        $instruction = $this->renderer()->bsc($order, $payment, $locale);
        $text = $instruction['text'];

        $this->assertStringContainsString($title, $text);
        $this->assertStringContainsString($sendExactlyLabel."\n2.5001 USDT", $text);
        $this->assertStringNotContainsString($sendExactlyLabel."\n2.5 USDT", $text);
        $this->assertStringNotContainsString('2.5 USDT', $text);
        $this->assertStringContainsString($validityLabel, $text);
        $this->assertStringContainsString($checkStatusLabel, json_encode($instruction['reply_markup'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function bscInstructionLocales(): array
    {
        return [
            'english' => ['en', '💎 USDT BEP20 Payment', 'Send exactly:', 'Valid for 30 minutes', '✅ Check Payment Status'],
            'indonesian' => ['id', '💎 Pembayaran USDT BEP20', 'Kirim tepat:', 'Valid 30 menit', '✅ Cek Status Pembayaran'],
            'malay' => ['ms', '💎 Bayaran USDT BEP20', 'Hantar tepat:', 'Sah selama 30 minit', '✅ Semak Status Bayaran'],
        ];
    }

    public function test_binance_instruction_uses_malay_copy_and_preserves_amount_and_receiver(): void
    {
        $order = $this->orderWithItems(CarbonImmutable::parse('2026-07-04 16:30:00', 'Asia/Jakarta'));
        $payment = Payment::factory()->for($order)->create([
            'amount' => 12_345_678,
            'binance_verification_mode' => 'order_id',
        ]);

        $instruction = $this->renderer()->binancePay($order, $payment, '987654321', 'ms', true, 'BINANCE PAY ID');

        $this->assertStringContainsString('💎 Checkout Binance Pay', $instruction);
        $this->assertStringContainsString('🎫 Pesanan: INV-RENDERER-103', $instruction);
        $this->assertStringContainsString('12.345678 USDT', $instruction);
        $this->assertStringContainsString('📥 BINANCE PAY ID', $instruction);
        $this->assertStringContainsString('987654321', $instruction);
        $this->assertStringContainsString('Tekan butang Saya Sudah Bayar', $instruction);
        $this->assertStringNotContainsString('Amount to send', $instruction);
    }

    #[DataProvider('copyableAmountLocales')]
    public function test_wijayapay_copy_target_is_the_final_provider_total_not_the_product_price(string $locale): void
    {
        $expiresAt = CarbonImmutable::now()->addMinutes(15);
        $order = $this->orderWithItems($expiresAt);
        $payment = Payment::factory()->for($order)->create([
            'provider' => 'wijayapay',
            'method' => 'QRIS',
            'amount' => 125000,
            'currency' => 'IDR',
            'status' => PaymentStatus::Pending,
            'provider_reference' => 'WP-COPY-TARGET',
            'provider_create_state' => 'created',
            'provider_fee' => 875,
            'provider_total_payment' => 125875,
            'provider_expires_at' => $expiresAt,
            'expired_at' => $expiresAt,
            'provider_presentation' => [
                'mode' => 'qris_image',
                'qris_payload' => null,
                'qris_image_url' => 'https://wijayapay.com/qris/copy-target.png',
                'customer_pays_fee' => true,
                'effective_expires_at' => $expiresAt->toIso8601String(),
            ],
        ]);

        $instruction = $this->renderer()->wijayaPayQrisImage(
            $order,
            WijayaPayPayableInvoice::fromPersistedPayment($payment),
            'provider-image',
            $locale,
        );
        $entity = $instruction->options()['caption_entities'][0];
        $utf16 = mb_convert_encoding($instruction->caption(), 'UTF-16LE', 'UTF-8');

        $this->assertSame('125.875', mb_convert_encoding(
            substr($utf16, $entity['offset'] * 2, $entity['length'] * 2),
            'UTF-8',
            'UTF-16LE',
        ));
        $this->assertSame('code', $entity['type']);
    }

    public static function copyableAmountLocales(): array
    {
        return [['id'], ['ms'], ['en']];
    }

    private function renderer(): TelegramPaymentInstructionRenderer
    {
        return $this->app->make(TelegramPaymentInstructionRenderer::class);
    }

    private function orderWithItems(CarbonImmutable $expiresAt): Order
    {
        $order = Order::factory()->create([
            'invoice_number' => 'INV-RENDERER-103',
            'total_amount' => 125000,
            'expires_at' => $expiresAt,
        ]);

        OrderItem::factory()->for($order)->create([
            'product_name' => 'Sourdough Starter',
            'quantity' => 2,
            'unit_price' => 50000,
            'subtotal' => 100000,
        ]);
        OrderItem::factory()->for($order)->create([
            'product_name' => 'Kefir Kit',
            'quantity' => 1,
            'unit_price' => 25000,
            'subtotal' => 25000,
        ]);

        return $order;
    }

    private function klikPayment(Order $order, int $amount, mixed $providerValue, int $providerTotal): Payment
    {
        $providerExpiresAt = CarbonImmutable::now('Asia/Jakarta')->addMinutes(15)->startOfSecond();
        $order->update(['expires_at' => $providerExpiresAt->copy()->subMinutes(5)]);

        return Payment::factory()->for($order)->create([
            'provider' => 'klikqris',
            'provider_payment_method' => 'qris',
            'merchant_ref' => $order->invoice_number,
            'amount' => $amount,
            'provider_fee' => $providerTotal - $amount,
            'provider_total_payment' => $providerTotal,
            'provider_expires_at' => $providerExpiresAt,
            'provider_create_state' => 'created',
            'provider_payload' => ['data' => [
                'order_id' => $order->invoice_number,
                'amount' => $amount,
                'total_amount' => $providerValue,
                'status' => 'PENDING',
                'qris_url' => 'https://klikqris.com/storage/sandbox/qris_renderer.png',
                'expired_at' => $providerExpiresAt->utc()->toAtomString(),
            ]],
        ]);
    }

    private function nativeTransaction(string $paymentNumber): PakasirQrisTransaction
    {
        return PakasirQrisTransaction::fromPayload([
            'payment' => [
                'project' => 'warung-ai',
                'order_id' => 'PKS-QRIS-103',
                'amount' => 125000,
                'fee' => 875,
                'total_payment' => 125875,
                'payment_method' => 'qris',
                'payment_number' => $paymentNumber,
                'expired_at' => '2026-07-04T08:45:00+00:00',
            ],
        ]);
    }

    private function assertEnglishCaptionOmitsIndonesianPaymentCopy(TelegramPaymentInstruction $instruction): void
    {
        $caption = $instruction->caption();
        $indonesianSystemPhrases = [
            'Checkout berhasil dibuat',
            'Checkout QRIS dialihkan',
            '📦 Produk:',
            '🔢 Jumlah:',
            '💰 Total produk:',
            '🏷️ Biaya QRIS:',
            '💳 Total bayar QRIS:',
            '💳 Bayar via:',
            '⏳ Batas bayar',
            '⏳ Order aktif sampai:',
            '📦 Pesanan:',
            'Bayar dengan nominal',
            'QRIS langsung belum bisa dibuat otomatis',
            'Gunakan QR/link website',
            'Scan QRIS di atas',
            'Scan QR manual di atas',
            'Sebelum bayar, pastikan',
            'Nama QR:',
            'Nominal wajib sama persis',
            'Stok dipegang',
            'Setelah bayar',
            'Setelah pembayaran berhasil',
            'Kalau belum ada pesan otomatis',
            'Kalau kesusahan',
        ];

        foreach ($indonesianSystemPhrases as $phrase) {
            $this->assertStringNotContainsString($phrase, $caption, "Unexpected Indonesian payment copy in English caption:\n{$caption}");
        }
    }

    /**
     * @param  list<string>  $expectedLines
     */
    private function assertCaptionIncludes(TelegramPaymentInstruction $instruction, array $expectedLines): void
    {
        foreach ($expectedLines as $expectedLine) {
            $this->assertContains($expectedLine, $instruction->captionLines(), "Caption lines:\n".$instruction->caption());
        }
    }

    private function assertManualActions(TelegramPaymentInstruction $instruction, Order $order, string $locale): void
    {
        $rows = $instruction->replyMarkup['inline_keyboard'] ?? [];
        $buttons = array_merge(...$rows);
        $expectedLabels = match ($locale) {
            'en' => ['paid' => '✅ I\'ve Paid', 'cancel' => '❌ Cancel Order'],
            'ms' => ['paid' => '✅ Saya Sudah Bayar', 'cancel' => '❌ Batalkan Pesanan'],
            default => ['paid' => '✅ Saya Sudah Bayar', 'cancel' => '❌ Batalkan Order'],
        };

        $this->assertTrue(
            $this->hasButton($buttons, fn (array $button): bool => ($button['callback_data'] ?? null) === 'manual:paid:'.$order->id
                && ($button['text'] ?? null) === $expectedLabels['paid']),
            'Expected a localized manual paid button.',
        );
        $this->assertTrue(
            $this->hasButton($buttons, fn (array $button): bool => ($button['callback_data'] ?? null) === 'buyer:cancel-pending:'.$order->id
                && ($button['text'] ?? null) === $expectedLabels['cancel']),
            'Expected a localized manual cancel button.',
        );
    }

    private function assertPakasirActions(TelegramPaymentInstruction $instruction, Order $order, string $paymentUrl, string $locale): void
    {
        $rows = $instruction->replyMarkup['inline_keyboard'] ?? [];
        $buttons = array_merge(...$rows);
        $expectedLabels = match ($locale) {
            'en' => ['website' => '💳 Pay via Website', 'check' => '✅ Check Payment', 'cancel' => '❌ Cancel Order'],
            'ms' => ['website' => '💳 Bayar melalui Laman Web', 'check' => '✅ Semak Bayaran', 'cancel' => '❌ Batalkan Pesanan'],
            default => ['website' => '💳 Bayar via Website', 'check' => '✅ Cek Pembayaran', 'cancel' => '❌ Batalkan Order'],
        };

        $this->assertTrue(
            $this->hasButton($buttons, fn (array $button): bool => ($button['url'] ?? null) === $paymentUrl
                && ($button['text'] ?? null) === $expectedLabels['website']),
            'Expected a localized Pakasir website payment button.',
        );
        $this->assertTrue(
            $this->hasButton($buttons, fn (array $button): bool => ($button['callback_data'] ?? null) === 'order:'.$order->invoice_number
                && ($button['text'] ?? null) === $expectedLabels['check']),
            'Expected a localized check-payment button that refreshes the order detail.',
        );
        $this->assertTrue(
            $this->hasButton($buttons, fn (array $button): bool => ($button['callback_data'] ?? null) === 'buyer:cancel-pending:'.$order->id
                && ($button['text'] ?? null) === $expectedLabels['cancel']),
            'Expected a localized buyer cancel-pending button.',
        );
    }

    /**
     * @param  list<array{text?: string, url?: string, callback_data?: string}>  $buttons
     */
    private function hasButton(array $buttons, callable $predicate): bool
    {
        foreach ($buttons as $button) {
            if ($predicate($button)) {
                return true;
            }
        }

        return false;
    }
}

final class RecordingQrCodeRenderer extends TelegramQrCodeRenderer
{
    /** @var list<string> */
    public array $renderedContents = [];

    public function png(string $content, int $scale = 8): string
    {
        $this->renderedContents[] = $content;

        return 'qr-png:'.$content;
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\BalanceAdjustmentRejected;
use App\Exceptions\StoreBalanceProjectionMismatchException;
use App\Exceptions\UsdtBalanceFrozenException;
use App\Exceptions\UsdtBalanceProjectionMismatchException;
use App\Http\Controllers\Controller;
use App\Models\BalanceAdjustmentRequest as BalanceAdjustmentPreview;
use App\Models\Customer;
use App\Models\User;
use App\Services\Admin\BalanceAdjustmentDashboardReadiness;
use App\Services\StoreBalance\BalanceAdjustmentService;
use App\Services\StoreBalance\StoreBalanceLedger;
use App\Services\UsdtBalance\CustomerUsdtBalanceLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class AdminBalanceAdjustmentController extends Controller
{
    private const BALANCE_PAGE_SIZE = 20;

    private const HISTORY_PAGE_SIZE = 20;

    public function __construct(private readonly BalanceAdjustmentDashboardReadiness $readiness) {}

    public function index(Request $request, BalanceAdjustmentService $adjustments, StoreBalanceLedger $ledger, CustomerUsdtBalanceLedger $usdtLedger): View
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $telegramId = $request->query('telegram_id');
        $customer = null;
        $lookupError = null;

        if ($telegramId !== null) {
            try {
                $customer = $adjustments->findRegisteredCustomerByTelegramId($owner, $telegramId);
                if ($customer === null) {
                    $lookupError = 'Customer tidak ditemukan untuk Telegram ID tersebut.';
                }
            } catch (BalanceAdjustmentRejected $exception) {
                $lookupError = $this->message($exception->reason);
            }
        }

        $customerBalance = $customer === null ? null : $ledger->snapshot($customer);
        $customerUsdtBalance = $customer === null ? null : $usdtLedger->snapshot($customer);

        $previewId = $request->query('preview');
        $preview = is_string($previewId) && Str::isUuid($previewId)
            ? BalanceAdjustmentPreview::query()
                ->select(['id', 'customer_id', 'owner_user_id', 'telegram_id', 'username', 'currency', 'amount', 'reason', 'category', 'source_id', 'fingerprint', 'version', 'state', 'ledger_entry_id', 'usdt_ledger_entry_id', 'expires_at', 'resolved_at', 'balance_before', 'target_balance', 'balance_cursor'])
                ->whereKey($previewId)
                ->where('owner_user_id', $owner->id)
                ->whereIn('category', ['owner_attested', 'reversal', 'set_balance'])
                ->where('session_binding', hash('sha256', $request->session()->getId()))
                ->where('credential_binding', hash('sha256', $owner->password))
                ->first()
            : null;
        $previewCustomer = $preview === null
            ? null
            : Customer::query()->select(['id', 'telegram_id'])->find($preview->customer_id);
        $previewBalance = $previewCustomer === null ? null : ($preview->currency === 'USDT'
            ? $usdtLedger->snapshot($previewCustomer)
            : $ledger->snapshot($previewCustomer));
        $previewAvailable = $previewBalance?->isAvailable() && ($preview->currency !== 'USDT' || ! $previewBalance->isFrozen());
        $previewStale = $previewAvailable && $preview->category === 'set_balance' && ! $preview->matchesBalancePosition(
            $preview->currency === 'USDT' ? $previewBalance->balanceMicro() : $previewBalance->balance(),
            $previewBalance->cursor,
        );

        $previewUnavailable = $previewId !== null && $preview === null;
        $positiveBalances = Customer::query()
            ->leftJoin('customer_balance_accounts as idr', 'idr.customer_id', '=', 'customers.id')
            ->leftJoin('customer_usdt_balance_accounts as usdt', 'usdt.customer_id', '=', 'customers.id')
            ->where(function ($query): void {
                $query->where('idr.balance', '>', 0)
                    ->orWhere('usdt.balance_micro', '>', 0)
                    ->orWhere(function ($latest): void {
                        $latest->from('store_balance_entries')
                            ->select('balance_after')
                            ->whereColumn('customer_balance_account_id', 'idr.id')
                            ->orderByDesc('id')
                            ->limit(1);
                    }, '>', 0)
                    ->orWhere(function ($latest): void {
                        $latest->from('customer_usdt_balance_entries')
                            ->select('balance_after_micro')
                            ->whereColumn('customer_usdt_balance_account_id', 'usdt.id')
                            ->orderByDesc('id')
                            ->limit(1);
                    }, '>', 0);
            })
            ->orderByRaw('COALESCE(idr.balance, 0) DESC')
            ->orderByRaw('COALESCE(usdt.balance_micro, 0) DESC')
            ->orderBy('customers.id')
            ->paginate(self::BALANCE_PAGE_SIZE, ['customers.id', 'customers.telegram_id', 'customers.username', 'customers.first_name'], 'balances_page')
            ->withQueryString()
            ->through(fn (Customer $listedCustomer): array => [
                'customer' => $listedCustomer,
                'idr' => $customer?->id === $listedCustomer->id ? $customerBalance : $ledger->snapshot($listedCustomer),
                'usdt' => $customer?->id === $listedCustomer->id ? $customerUsdtBalance : $usdtLedger->snapshot($listedCustomer),
            ]);

        $history = $customer === null
            ? null
            : BalanceAdjustmentPreview::query()
                ->where('customer_id', $customer->id)
                ->with('ledgerEntry:id,kind,amount')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(self::HISTORY_PAGE_SIZE, [
                    'id', 'customer_id', 'telegram_id', 'username', 'amount', 'reason', 'category', 'currency', 'state', 'ledger_entry_id', 'usdt_ledger_entry_id', 'created_at', 'balance_before', 'target_balance',
                ], 'history_page')
                ->withQueryString();

        $previewOriginal = $preview !== null && $preview->category === 'reversal'
            ? BalanceAdjustmentPreview::query()->select(['id', 'amount', 'reason', 'category', 'created_at'])->find($preview->source_id)
            : null;
        $reversibleAdjustmentIds = [];
        if ($history !== null) {
            $pageIds = $history->getCollection()->pluck('id')->all();
            $blocked = array_flip($adjustments->openReversalSourceIds($pageIds));
            foreach ($history->getCollection() as $entry) {
                if ($entry->state === 'applied'
                    && BalanceAdjustmentService::isReversibleOriginal($entry)
                    && ! isset($blocked[$entry->id])) {
                    $reversibleAdjustmentIds[] = $entry->id;
                }
            }
        }

        return view('admin.store-balance.adjustments', [
            'telegramId' => is_string($telegramId) ? $telegramId : null,
            'customer' => $customer,
            'customerBalance' => $customerBalance,
            'customerUsdtBalance' => $customerUsdtBalance,
            'lookupError' => $lookupError,
            'preview' => $preview,
            'previewOriginal' => $previewOriginal,
            'previewAvailable' => $previewAvailable,
            'previewStale' => $previewStale,
            'previewUnavailable' => $previewUnavailable,
            'positiveBalances' => $positiveBalances,
            'history' => $history,
            'reversibleAdjustmentIds' => $reversibleAdjustmentIds,
        ]);
    }

    public function preview(Request $request, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $telegramId = $request->input('telegram_id');
        $amount = $request->input('amount');
        $reason = $request->input('reason');
        $currency = $request->input('currency', 'IDR');

        try {
            if (! is_string($reason) || ! is_string($currency)) {
                throw new BalanceAdjustmentRejected('invalid_amount_or_reason');
            }

            $preview = $adjustments->request($owner, $telegramId, $amount, $reason, currency: $currency);
        } catch (BalanceAdjustmentRejected $exception) {
            return redirect()
                ->route('admin.store-balance.adjustments.index', $this->lookupQuery($telegramId))
                ->withErrors(['adjustment' => $this->message($exception->reason)])
                ->withInput($this->safeInput($telegramId, $amount, $reason, $currency));
        }

        return redirect()
            ->route('admin.store-balance.adjustments.index', [
                'telegram_id' => $preview->telegram_id,
                'preview' => $preview->id,
            ])
            ->with('status', 'Preview dibuat. Periksa Customer, Telegram ID, nominal, dan alasan sebelum konfirmasi.');
    }

    public function target(Request $request, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $telegramId = $request->input('telegram_id');
        $target = $request->input('desired_balance');
        $reason = $request->input('reason');
        $currency = $request->input('currency');

        try {
            if (! is_string($reason) || ! is_string($currency)) {
                throw new BalanceAdjustmentRejected('invalid_target_or_reason');
            }
            $preview = $adjustments->requestBalanceTarget($owner, $telegramId, $target, $reason, $currency);
        } catch (BalanceAdjustmentRejected $exception) {
            return redirect()
                ->route('admin.store-balance.adjustments.index', $this->lookupQuery($telegramId))
                ->withErrors(['target' => $this->message($exception->reason)])
                ->withInput([
                    'desired_balance' => is_string($target) ? $target : '',
                    'target_reason' => is_string($reason) ? $reason : '',
                    'target_currency' => is_string($currency) ? $currency : null,
                ]);
        }

        return redirect()
            ->route('admin.store-balance.adjustments.index', ['telegram_id' => $preview->telegram_id, 'preview' => $preview->id])
            ->with('status', 'Preview koreksi dibuat. Periksa saldo sebelum, saldo akhir, dan selisih sebelum konfirmasi.');
    }

    public function reversal(Request $request, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $sourceId = $request->input('source_id');
        $telegramId = $request->input('telegram_id');
        $reason = $request->input('reason');

        try {
            if (! is_string($sourceId) || ! Str::isUuid($sourceId)) {
                throw new BalanceAdjustmentRejected('invalid_original_adjustment');
            }
            if ($reason !== null && ! is_string($reason)) {
                throw new BalanceAdjustmentRejected('invalid_reversal_reason');
            }

            $preview = $adjustments->requestReversal($owner, $telegramId, $sourceId, $reason);
        } catch (BalanceAdjustmentRejected $exception) {
            return redirect()
                ->route('admin.store-balance.adjustments.index', $this->lookupQuery($telegramId))
                ->withErrors(['reversal' => $this->message($exception->reason)]);
        }

        return redirect()
            ->route('admin.store-balance.adjustments.index', [
                'telegram_id' => $preview->telegram_id,
                'preview' => $preview->id,
            ])
            ->with('status', 'Preview reversal dibuat. Periksa adjustment asal sebelum konfirmasi.');
    }

    public function confirm(Request $request, string $adjustment, BalanceAdjustmentService $adjustments): RedirectResponse|JsonResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $usesPasskey = $request->has('passkey');
        $asJson = $usesPasskey || $request->expectsJson();
        $rules = [
            'fingerprint' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'version' => ['required', 'integer', 'in:1'],
        ];
        if ($usesPasskey) {
            $base64url = 'regex:/\A[A-Za-z0-9_-]+\z/D';
            $validator = Validator::make($request->all(), $rules + [
                'password' => ['missing'],
                'passkey' => ['required', 'array:id,clientDataJSON,authenticatorData,signature,userHandle'],
                'passkey.id' => ['bail', 'required', 'string', 'max:2048', $base64url],
                'passkey.clientDataJSON' => ['bail', 'required', 'string', 'max:4096', $base64url],
                'passkey.authenticatorData' => ['bail', 'required', 'string', 'max:4096', $base64url],
                'passkey.signature' => ['bail', 'required', 'string', 'max:2048', $base64url],
                'passkey.userHandle' => ['bail', 'nullable', 'string', 'max:128', $base64url],
            ]);
            if ($validator->fails()) {
                return response()->json(['message' => $this->message('invalid_confirmation'), 'errors' => $validator->errors()], 422);
            }
            $validated = $validator->validated();
        } else {
            $validated = $request->validate($rules + ['password' => ['required', 'string', 'max:4096']]);
        }

        try {
            $result = $adjustments->confirm(
                $owner,
                $adjustment,
                $validated['fingerprint'],
                (int) $validated['version'],
                $validated['passkey'] ?? $validated['password'],
            );
        } catch (BalanceAdjustmentRejected $exception) {
            if ($exception->reason === 'owner_required') {
                abort(403);
            }

            return $this->confirmationFailure($adjustment, $this->message($exception->reason), $asJson);
        } catch (StoreBalanceProjectionMismatchException|UsdtBalanceProjectionMismatchException|UsdtBalanceFrozenException) {
            return $this->confirmationFailure($adjustment, 'Saldo tidak dapat diverifikasi dengan ledger. Perubahan ditahan sampai rekonsiliasi dilakukan.', $asJson);
        }

        $preview = BalanceAdjustmentPreview::query()->select(['id', 'telegram_id', 'category', 'currency'])->find($adjustment);
        abort_if($preview === null, 404);
        if ($result->applied) {
            $balance = BalanceAdjustmentService::displayAmount(
                $preview->currency,
                $preview->currency === 'USDT' ? $result->balanceAfterMicro : $result->balanceAfter,
            );
            $status = match ($preview->category) {
                'set_balance' => 'Koreksi saldo diterapkan. Entry #'.$result->entryId.'; saldo akhir '.$balance.'.',
                'reversal' => 'Reversal saldo diterapkan. Entry #'.$result->entryId.'; saldo '.($preview->currency === 'USDT' ? 'USDT' : 'Rupiah').' sekarang '.$balance.'.',
                default => 'Penambahan saldo diterapkan. Entry #'.$result->entryId.'; saldo'.($preview->currency === 'IDR' ? ' Rupiah' : '').' sekarang '.$balance.'.',
            };
        } else {
            $status = match ($preview->category) {
                'set_balance' => 'Koreksi ini sudah diterapkan sebelumnya. Tidak ada perubahan kedua.',
                'reversal' => 'Reversal ini sudah diterapkan sebelumnya. Saldo tidak didebit kembali.',
                default => 'Permintaan ini sudah diterapkan sebelumnya. Saldo tidak ditambah kembali.',
            };
        }

        $redirect = redirect()
            ->route('admin.store-balance.adjustments.index', [
                'telegram_id' => $preview->telegram_id,
                'preview' => $preview->id,
            ])
            ->with('status', $status);

        return $asJson ? response()->json(['redirect' => $redirect->getTargetUrl()]) : $redirect;
    }

    public function cancel(Request $request, string $adjustment, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $validated = $request->validate([
            'fingerprint' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'version' => ['required', 'integer', 'in:1'],
        ]);

        try {
            $preview = $adjustments->close($owner, $adjustment, $validated['fingerprint'], (int) $validated['version'], 'cancelled');
        } catch (BalanceAdjustmentRejected $exception) {
            if ($exception->reason === 'owner_required') {
                abort(403);
            }

            return redirect()
                ->route('admin.store-balance.adjustments.index', ['preview' => $adjustment])
                ->withErrors(['confirmation' => $this->message($exception->reason)]);
        }

        return redirect()
            ->route('admin.store-balance.adjustments.index', [
                'telegram_id' => $preview->telegram_id,
                'preview' => $preview->id,
            ])
            ->with('status', 'Preview dibatalkan. Tidak ada saldo yang berubah.');
    }

    private function owner(Request $request): User
    {
        $owner = $request->attributes->get('adminUser');
        abort_unless($owner instanceof User && $owner->role?->canCompensateStoreBalance() === true, 403);

        return $owner;
    }

    private function assertDashboardReady(): void
    {
        abort_unless($this->readiness->isReady(), 404);
    }

    private function confirmationFailure(string $adjustment, string $message, bool $asJson): RedirectResponse|JsonResponse
    {
        return $asJson
            ? response()->json(['message' => $message], 422)
            : redirect()->route('admin.store-balance.adjustments.index', ['preview' => $adjustment])->withErrors(['confirmation' => $message]);
    }

    private function lookupQuery(mixed $telegramId): array
    {
        return is_string($telegramId) ? ['telegram_id' => $telegramId] : [];
    }

    private function safeInput(mixed $telegramId, mixed $amount, mixed $reason, mixed $currency): array
    {
        return [
            'telegram_id' => is_string($telegramId) ? $telegramId : '',
            'amount' => is_string($amount) ? $amount : '',
            'reason' => is_string($reason) ? $reason : '',
            'currency' => is_string($currency) ? $currency : 'IDR',
        ];
    }

    private function message(string $reason): string
    {
        return match ($reason) {
            'invalid_telegram_id' => 'Telegram ID harus berupa angka positif tanpa pemisah.',
            'customer_not_registered' => 'Customer tidak ditemukan untuk Telegram ID tersebut.',
            'invalid_amount_or_reason' => 'Masukkan nominal positif (IDR angka utuh atau USDT dengan ketelitian mikro) dan alasan maksimal 500 karakter.',
            'invalid_currency' => 'Pilih IDR atau USDT.',
            'invalid_target_or_reason' => 'Masukkan saldo akhir nol atau lebih (IDR angka utuh, USDT maksimal enam angka desimal) dan alasan maksimal 500 karakter.',
            'balance_target_unchanged' => 'Saldo akhir sama dengan saldo saat ini. Tidak ada perubahan untuk dikonfirmasi.',
            'balance_target_unavailable' => 'Saldo tidak dapat dikoreksi saat akun dibekukan atau ledger perlu direkonsiliasi.',
            'stale_balance_preview' => 'Saldo atau riwayat ledger berubah sejak preview dibuat. Buat preview baru.',
            'owner_required' => 'Hanya Owner yang dapat mengelola saldo.',
            'invalid_password' => 'Password Owner tidak cocok. Preview masih menunggu konfirmasi.',
            'invalid_confirmation' => 'Gunakan satu metode konfirmasi: password Owner atau passkey yang valid.',
            'passkey_required', 'passkeys_not_enrolled' => 'Konfirmasi koreksi saldo memerlukan passkey Owner yang aktif. Daftarkan passkey di Kelola passkey Owner.',
            'invalid_passkey', 'passkey_challenge_expired', 'passkey_challenge_invalid' => 'Passkey tidak dapat diverifikasi. Coba konfirmasi lagi.',
            'passkey_site_unavailable' => 'Passkey tidak tersedia di alamat ini. Buka dashboard dari alamat resmi toko.',
            'passkey_rate_limited' => 'Terlalu banyak percobaan passkey. Tunggu sebentar lalu coba lagi.',
            'stale_authentication' => 'Konfirmasi kedaluwarsa. Coba lagi jika preview masih berlaku.',
            'owner_locked' => 'Konfirmasi dikunci selama 15 menit setelah terlalu banyak password salah.',
            'confirmation_busy' => 'Konfirmasi lain sedang berjalan. Coba lagi sebentar.',
            'preview_binding_mismatch' => 'Preview tidak cocok dengan sesi Owner ini. Buat preview baru.',
            'preview_unavailable' => 'Preview sudah kedaluwarsa atau ditutup. Buat preview baru.',
            'credentials_changed' => 'Password Owner berubah. Buat preview baru untuk melanjutkan.',
            'authenticated_session_required' => 'Sesi admin tidak tersedia. Muat ulang halaman dan coba lagi.',
            'invalid_original_adjustment' => 'Adjustment asal tidak memenuhi syarat untuk reversal penuh.',
            'original_already_reversed' => 'Adjustment ini sudah pernah dibalik. Preview ini tidak memiliki efek baru.',
            'invalid_reversal_reason' => 'Isi alasan pembatalan, maksimal 500 karakter.',
            'reversal_already_open' => 'Sudah ada preview reversal aktif untuk adjustment ini.',
            'reversal_insufficient_funds' => 'Saldo tersedia tidak cukup untuk reversal penuh. Tidak ada debit; tinjau saldo dan transaksi Customer.',
            default => 'Perubahan saldo tidak dapat diproses. Periksa status dan coba lagi jika preview masih berlaku.',
        };
    }
}

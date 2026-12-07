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
use App\Services\UsdtBalance\UsdtMicroAmount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
                ->select(['id', 'customer_id', 'owner_user_id', 'telegram_id', 'username', 'currency', 'amount', 'reason', 'category', 'source_id', 'fingerprint', 'version', 'state', 'ledger_entry_id', 'usdt_ledger_entry_id', 'expires_at', 'resolved_at'])
                ->whereKey($previewId)
                ->where('owner_user_id', $owner->id)
                ->whereIn('category', ['owner_attested', 'reversal'])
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
                    'id', 'customer_id', 'telegram_id', 'username', 'amount', 'reason', 'category', 'currency', 'state', 'ledger_entry_id', 'usdt_ledger_entry_id', 'created_at',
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
            'previewCustomer' => $previewCustomer,
            'previewBalance' => $previewBalance,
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
            ->with('status', 'Preview dibuat. Periksa kembali Customer, Telegram ID, nominal, dan alasan sebelum memasukkan password Owner.');
    }

    public function reversal(Request $request, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $sourceId = $request->input('source_id');
        $telegramId = $request->input('telegram_id');

        try {
            if (! is_string($sourceId) || ! Str::isUuid($sourceId)) {
                throw new BalanceAdjustmentRejected('invalid_original_adjustment');
            }

            $preview = $adjustments->requestReversal($owner, $telegramId, $sourceId);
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
            ->with('status', 'Preview reversal dibuat. Periksa adjustment asal sebelum konfirmasi dengan password Owner.');
    }

    public function confirm(Request $request, string $adjustment, BalanceAdjustmentService $adjustments): RedirectResponse
    {
        $this->assertDashboardReady();
        $owner = $this->owner($request);
        $validated = $request->validate([
            'fingerprint' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'version' => ['required', 'integer', 'in:1'],
            'password' => ['required', 'string', 'max:4096'],
        ]);

        try {
            $result = $adjustments->confirm(
                $owner,
                $adjustment,
                $validated['fingerprint'],
                (int) $validated['version'],
                $validated['password'],
            );
        } catch (BalanceAdjustmentRejected $exception) {
            if ($exception->reason === 'owner_required') {
                abort(403);
            }

            return redirect()
                ->route('admin.store-balance.adjustments.index', ['preview' => $adjustment])
                ->withErrors(['confirmation' => $this->message($exception->reason)]);
        } catch (StoreBalanceProjectionMismatchException|UsdtBalanceProjectionMismatchException|UsdtBalanceFrozenException) {
            return redirect()
                ->route('admin.store-balance.adjustments.index', ['preview' => $adjustment])
                ->withErrors(['confirmation' => 'Saldo tidak dapat diverifikasi dengan ledger. Penambahan ditahan sampai rekonsiliasi dilakukan.']);
        }

        $preview = BalanceAdjustmentPreview::query()->select(['id', 'telegram_id', 'category', 'currency'])->find($adjustment);
        abort_if($preview === null, 404);
        $reversal = $preview->category === 'reversal';
        $balanceDisplay = $preview->currency === 'USDT'
            ? UsdtMicroAmount::formatUnits($result->balanceAfterMicro).' USDT'
            : 'Rp '.number_format($result->balanceAfter, 0, ',', '.');
        $status = $result->applied
            ? ($reversal
                ? 'Reversal saldo diterapkan. Entry #'.$result->entryId.'; saldo Rupiah sekarang Rp '.number_format($result->balanceAfter, 0, ',', '.').'.'
                : ($preview->currency === 'USDT'
                    ? 'Penambahan saldo diterapkan. Entry #'.$result->entryId.'; saldo sekarang '.$balanceDisplay.'.'
                    : 'Penambahan saldo diterapkan. Entry #'.$result->entryId.'; saldo Rupiah sekarang '.$balanceDisplay.'.'))
            : ($reversal
                ? 'Reversal ini sudah diterapkan sebelumnya. Saldo tidak didebit kembali.'
                : 'Permintaan ini sudah diterapkan sebelumnya. Saldo tidak ditambah kembali.');

        return redirect()
            ->route('admin.store-balance.adjustments.index', [
                'telegram_id' => $preview->telegram_id,
                'preview' => $preview->id,
            ])
            ->with('status', $status);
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
            'owner_required' => 'Hanya Owner yang dapat mengelola penambahan saldo.',
            'invalid_password' => 'Password Owner tidak cocok. Preview masih menunggu konfirmasi.',
            'owner_locked' => 'Konfirmasi dikunci selama 15 menit setelah terlalu banyak password salah.',
            'confirmation_busy' => 'Konfirmasi lain sedang berjalan. Coba lagi sebentar.',
            'preview_binding_mismatch' => 'Preview tidak cocok dengan sesi Owner ini. Buat preview baru.',
            'preview_unavailable' => 'Preview sudah kedaluwarsa atau ditutup. Buat preview baru.',
            'credentials_changed' => 'Password Owner berubah. Buat preview baru untuk melanjutkan.',
            'authenticated_session_required' => 'Sesi admin tidak tersedia. Muat ulang halaman dan coba lagi.',
            'invalid_original_adjustment' => 'Adjustment asal tidak memenuhi syarat untuk reversal penuh.',
            'original_already_reversed' => 'Adjustment ini sudah pernah dibalik. Preview ini tidak memiliki efek baru.',
            'reversal_already_open' => 'Sudah ada preview reversal aktif untuk adjustment ini.',
            'reversal_insufficient_funds' => 'Saldo tersedia tidak cukup untuk reversal penuh. Tidak ada debit; tinjau saldo dan transaksi Customer.',
            default => 'Penambahan saldo tidak dapat diproses. Periksa status dan coba lagi jika preview masih berlaku.',
        };
    }
}

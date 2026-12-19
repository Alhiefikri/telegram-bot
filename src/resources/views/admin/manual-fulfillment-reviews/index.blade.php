<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Manual Fulfillment Review</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="admin-page min-h-screen bg-admin-paper text-admin-ink">
    <x-admin-dashboard.linked-shell active-tab="penjualan" title="Manual Fulfillment Review">
        <a href="{{ route('admin.dashboard', ['tab' => 'penjualan']) }}" class="text-sm font-medium text-admin-accent-strong underline-offset-4 hover:underline">← Kembali ke Pesanan</a>
        <x-admin-dashboard.card as="section" padding="compact" shadow="sm" class="mt-4">
            <p class="text-xs font-medium text-admin-muted">Antrean operasional</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-admin-ink">Manual Fulfillment Review</h1>
            <p class="mt-2 text-sm leading-6 text-admin-muted">Tinjau evidence BSC, Late Payment, dan pesanan lunas yang menunggu akun lokal. Owner dapat memeriksa riwayat email pelanggan, melengkapi akun, atau mencatat keputusan resolusi.</p>

            <div class="mt-5 space-y-3">
                @forelse ($reviews as $review)
                    <a href="{{ route('admin.manual-fulfillment-reviews.show', $review) }}" class="block rounded-lg border border-admin-line bg-admin-surface p-4 transition-colors hover:bg-admin-surface-muted">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="font-semibold text-admin-ink">{{ $review->order->invoice_number }}</p>
                                <p class="mt-1 text-sm font-medium text-admin-muted">{{ strtoupper($review->payment->provider) }} · {{ $review->payment->method }} · {{ $review->currency === 'USDT' ? \App\Support\Money::usdt($review->amount) : $review->currency.' '.number_format($review->amount, 0, ',', '.') }}</p>
                                @if ($review->reason === \App\Models\ManualFulfillmentReview::REASON_UNIQUE_EMAIL_UNAVAILABLE)
                                    <p class="mt-1 text-sm font-medium text-admin-ink">Menunggu akun lokal dengan email baru untuk pelanggan</p>
                                @endif
                            </div>
                            <x-admin-dashboard.badge tone="{{ $review->state === \App\Models\ManualFulfillmentReview::STATE_PENDING ? 'amber' : 'emerald' }}">{{ match ($review->state) {
                                \App\Models\ManualFulfillmentReview::STATE_PENDING => 'Menunggu review',
                                \App\Models\ManualFulfillmentReview::STATE_CREDITED_TO_BALANCE => 'Dialihkan ke saldo',
                                default => $review->state,
                            } }}</x-admin-dashboard.badge>
                        </div>
                    </a>
                @empty
                    <x-admin-dashboard.empty-state title="Tidak ada review yang menunggu keputusan." />
                @endforelse
            </div>

            @if ($reviews->hasPages())
                <div class="mt-5">{{ $reviews->links() }}</div>
            @endif
        </x-admin-dashboard.card>
    </x-admin-dashboard.linked-shell>
</body>
</html>

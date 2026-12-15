<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Token agen dibuat · Admin LHIE STORE</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="admin-page min-h-screen bg-admin-paper text-admin-ink">
<x-admin-dashboard.linked-shell active-tab="stats" active-navigation-id="balance-adjustments" title="Token agen dibuat">
    <x-admin-dashboard.card as="section" padding="compact" shadow="sm" aria-labelledby="issued-agent-token-heading">
        <h2 id="issued-agent-token-heading" class="break-words text-xl font-semibold text-admin-ink">Token {{ $credential->label }}</h2>
        <p class="mt-2 max-w-xl text-sm leading-6 text-admin-muted">Salin token sekarang. Token ini tidak akan ditampilkan lagi setelah Anda meninggalkan halaman. Simpan di penyimpanan rahasia agen dan gunakan hanya pada header Authorization.</p>
        <code class="mt-4 block select-all break-all rounded-lg border border-admin-line bg-admin-surface-muted p-3 font-mono text-sm text-admin-ink">{{ $token }}</code>
        <p class="mt-2 text-sm text-admin-muted">Berlaku hingga {{ $credential->expires_at->format('d/m/Y H:i T') }}.</p>
        <x-admin-dashboard.button :href="route('admin.store-balance.agent-proposals.index')" variant="neutral" class="mt-4">Kembali ke usulan agen</x-admin-dashboard.button>
    </x-admin-dashboard.card>
</x-admin-dashboard.linked-shell>
</body>
</html>

<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Usulan saldo agen · Admin LHIE STORE</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="admin-page min-h-screen bg-admin-paper text-admin-ink">
<x-admin-dashboard.linked-shell active-tab="stats" active-navigation-id="balance-adjustments" title="Usulan saldo agen">
    <div class="space-y-4">
        @if (session('status'))
            <x-admin-dashboard.notice tone="success" role="status">{{ session('status') }}</x-admin-dashboard.notice>
        @endif
        @if ($errors->any())
            <x-admin-dashboard.notice tone="danger" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </x-admin-dashboard.notice>
        @endif

        <a href="{{ route('admin.store-balance.adjustments.index') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-admin-accent-strong underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-admin-focus">Kembali ke Kelola saldo Customer</a>

        <x-admin-dashboard.card as="section" padding="compact" shadow="sm" aria-labelledby="agent-proposal-heading">
            <h2 id="agent-proposal-heading" class="text-xl font-semibold text-admin-ink">Usulan saldo agen</h2>
            <p class="mt-2 text-sm leading-6 text-admin-muted">Periksa Telegram ID, nominal atau adjustment asal, dan alasan. Membuka preview tidak mengubah saldo. Saldo berubah hanya setelah konfirmasi dengan password Owner.</p>
            <ul class="mt-4 divide-y divide-admin-line">
                @forelse ($proposals as $proposal)
                    @php
                        $preview = $proposal->preview;
                        $canOpen = $preview === null
                            ? $proposal->credential->revoked_at === null
                            : $preview->state === 'pending' && now()->lt($preview->expires_at);
                        $status = match ($preview?->state) {
                            'applied' => 'Diterapkan',
                            'pending' => $canOpen ? 'Menunggu konfirmasi' : 'Preview kedaluwarsa',
                            null => $canOpen ? 'Belum ditinjau' : 'Token dicabut',
                            'expired' => 'Preview kedaluwarsa',
                            default => 'Preview ditutup',
                        };
                    @endphp
                    <li class="grid gap-3 py-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start">
                        <div class="min-w-0 space-y-2">
                            <h3 class="font-semibold text-admin-ink">
                                @if ($proposal->operation === 'credit')
                                    Tambah {{ $proposal->decimalAmount() }} {{ $proposal->currency }}
                                @else
                                    Reversal penuh {{ $proposal->currency }}
                                @endif
                            </h3>
                            <p class="text-sm text-admin-muted">{{ $status }} · {{ $proposal->created_at->format('d/m/Y H:i T') }}</p>
                            <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                                <div><dt class="text-admin-muted">Telegram ID</dt><dd class="break-all font-mono text-xs">{{ $proposal->telegram_id }}</dd></div>
                                <div><dt class="text-admin-muted">Token pengirim</dt><dd class="break-words">{{ $proposal->credential->label }} (#{{ $proposal->credential_id }})</dd></div>
                                <div><dt class="text-admin-muted">ID usulan</dt><dd class="break-all font-mono text-xs">{{ $proposal->id }}</dd></div>
                                @if ($proposal->source_id !== null)
                                    <div><dt class="text-admin-muted">ID adjustment asal</dt><dd class="break-all font-mono text-xs">{{ $proposal->source_id }}</dd></div>
                                @endif
                                <div class="sm:col-span-2"><dt class="text-admin-muted">Alasan</dt><dd class="break-words">{{ $proposal->reason }}</dd></div>
                            </dl>
                        </div>
                        @if ($canOpen)
                            <form method="POST" action="{{ route('admin.store-balance.agent-proposals.preview', $proposal->id) }}">
                                @csrf
                                <x-admin-dashboard.button type="submit" size="sm" class="w-full sm:w-auto" aria-label="Buka preview usulan {{ $proposal->id }}">Buka preview</x-admin-dashboard.button>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="py-4 text-sm text-admin-muted">Belum ada usulan. Buat token agar agen dapat mengirim usulan.</li>
                @endforelse
            </ul>
            {{ $proposals->appends(request()->only('credentials'))->links() }}
        </x-admin-dashboard.card>

        <x-admin-dashboard.card as="section" padding="compact" shadow="sm" aria-labelledby="agent-credential-heading">
            <h2 id="agent-credential-heading" class="text-xl font-semibold text-admin-ink">Token agen</h2>
            <p class="mt-2 text-sm leading-6 text-admin-muted">Token hanya untuk mengirim usulan. Token tidak dapat melihat data Customer atau mengubah saldo.</p>
            <form method="POST" action="{{ route('admin.store-balance.agent-proposals.credentials.store') }}" class="mt-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,10rem)_auto] sm:items-end">
                @csrf
                <div>
                    <x-admin-dashboard.field-label for="agent-credential-label">Nama agen</x-admin-dashboard.field-label>
                    <x-admin-dashboard.input id="agent-credential-label" name="label" :value="old('label')" maxlength="80" required />
                </div>
                <div>
                    <x-admin-dashboard.field-label for="agent-credential-lifetime">Masa berlaku</x-admin-dashboard.field-label>
                    <select id="agent-credential-lifetime" name="lifetime_hours" class="min-h-11 w-full rounded-lg border border-admin-line bg-admin-surface px-3 text-sm text-admin-ink focus:outline-none focus:ring-2 focus:ring-admin-focus focus:ring-offset-2 focus:ring-offset-admin-paper">
                        @foreach ([1 => '1 jam', 24 => '24 jam', 168 => '7 hari', 720 => '30 hari'] as $hours => $label)
                            <option value="{{ $hours }}" @selected((int) old('lifetime_hours', 24) === $hours)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <x-admin-dashboard.button type="submit" variant="neutral">Buat token</x-admin-dashboard.button>
            </form>

            <ul class="mt-4 divide-y divide-admin-line">
                @forelse ($credentials as $credential)
                    <li class="grid gap-2 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                        <div class="min-w-0">
                            <p class="break-words text-sm font-semibold text-admin-ink">{{ $credential->label }} (#{{ $credential->id }})</p>
                            <p class="mt-1 text-sm text-admin-muted">
                                @if ($credential->revoked_at !== null)
                                    Dicabut {{ $credential->revoked_at->format('d/m/Y H:i T') }}
                                @elseif ($credential->isActive())
                                    Aktif hingga {{ $credential->expires_at->format('d/m/Y H:i T') }}
                                @else
                                    Kedaluwarsa {{ $credential->expires_at->format('d/m/Y H:i T') }}
                                @endif
                            </p>
                        </div>
                        @if ($credential->revoked_at === null)
                            <form method="POST" action="{{ route('admin.store-balance.agent-proposals.credentials.revoke', $credential->id) }}">
                                @csrf
                                @method('DELETE')
                                <x-admin-dashboard.button type="submit" variant="neutral" size="sm" class="w-full sm:w-auto" aria-label="Cabut token {{ $credential->label }} #{{ $credential->id }}">Cabut token</x-admin-dashboard.button>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="py-4 text-sm text-admin-muted">Belum ada token agen.</li>
                @endforelse
            </ul>
            {{ $credentials->appends(request()->only('proposals'))->links() }}
        </x-admin-dashboard.card>
    </div>
</x-admin-dashboard.linked-shell>
</body>
</html>

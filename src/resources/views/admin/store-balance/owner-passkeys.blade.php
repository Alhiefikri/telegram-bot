<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Passkey Owner · Admin LHIE STORE</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="admin-page min-h-screen bg-admin-paper text-admin-ink">
<x-admin-dashboard.linked-shell active-tab="stats" active-navigation-id="balance-adjustments" title="Passkey Owner">
    <div class="space-y-4">
        <a href="{{ route('admin.store-balance.adjustments.index') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-admin-accent-strong underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-admin-focus">Kembali ke Kelola saldo Customer</a>
        @if (session('status'))
            <x-admin-dashboard.notice tone="success" role="status">{{ session('status') }}</x-admin-dashboard.notice>
        @endif
        @error('passkey')
            <x-admin-dashboard.notice tone="danger" role="alert">{{ $message }}</x-admin-dashboard.notice>
        @enderror
        @unless ($available)
            <x-admin-dashboard.notice tone="warning" role="status">Buka alamat resmi dashboard yang aman untuk menambah atau mencabut passkey.</x-admin-dashboard.notice>
        @endunless

        <x-admin-dashboard.card as="section" padding="compact" shadow="sm" aria-labelledby="owner-passkey-add-heading">
            <h2 id="owner-passkey-add-heading" class="text-xl font-semibold text-admin-ink">Tambah passkey</h2>
            <p class="mt-2 text-sm leading-6 text-admin-muted">Simpan dua passkey terpisah, misalnya satu di Bitwarden dan satu di Google Password Manager pada ponsel. Nama hanya untuk menandai passkey. Pilih pengelola passkey di jendela browser, bukan dari nama yang Anda masukkan.</p>
            @if ($available)
                <form method="POST" action="{{ route('admin.owner-passkeys.enrollment.store', absolute: false) }}"
                    data-owner-passkey-enrollment data-options-url="{{ route('admin.owner-passkeys.enrollment.options', absolute: false) }}"
                    class="mt-4" aria-labelledby="owner-passkey-add-heading" hidden>
                    @csrf
                    <div class="grid gap-3 sm:grid-cols-2 sm:items-end">
                        <div class="min-w-0">
                            <x-admin-dashboard.field-label for="owner-passkey-label">Nama passkey</x-admin-dashboard.field-label>
                            <x-admin-dashboard.input id="owner-passkey-label" name="label" maxlength="80" required />
                        </div>
                        <div class="min-w-0">
                            <x-admin-dashboard.field-label for="owner-passkey-enrollment-password">Password Owner</x-admin-dashboard.field-label>
                            <x-admin-dashboard.input id="owner-passkey-enrollment-password" name="password" type="password" autocomplete="current-password" maxlength="1024" required />
                        </div>
                    </div>
                    <p class="mt-2 text-sm text-admin-muted">Jika browser menawarkan pilihan perangkat lain, gunakan pilihan itu untuk menyimpan passkey di ponsel.</p>
                    <x-admin-dashboard.button type="submit" class="mt-3 w-full sm:w-auto">Daftarkan passkey</x-admin-dashboard.button>
                </form>
                <p data-owner-passkey-status class="mt-2 text-sm text-admin-ink" role="status"></p>
                <noscript><p class="mt-2 text-sm text-admin-muted">Aktifkan JavaScript di browser untuk mendaftarkan passkey.</p></noscript>
            @endif
        </x-admin-dashboard.card>

        <x-admin-dashboard.card as="section" padding="compact" shadow="sm" aria-labelledby="owner-passkey-list-heading">
            <h2 id="owner-passkey-list-heading" class="text-xl font-semibold text-admin-ink">Passkey terdaftar</h2>
            <ul class="mt-3 divide-y divide-admin-line">
                @forelse ($credentials as $credential)
                    <li class="grid gap-3 py-4 sm:grid-cols-2 sm:items-start">
                        <div class="min-w-0">
                            <h3 class="break-words font-semibold text-admin-ink">{{ $credential->label }}</h3>
                            <p class="mt-1 text-sm text-admin-muted">
                                @if ($credential->revoked_at !== null)
                                    Dicabut {{ \Illuminate\Support\Carbon::parse($credential->revoked_at)->format('d/m/Y H:i T') }}
                                @else
                                    Aktif sejak {{ \Illuminate\Support\Carbon::parse($credential->created_at)->format('d/m/Y H:i T') }}
                                @endif
                            </p>
                            @if ($credential->last_used_at !== null)
                                <p class="mt-1 text-sm text-admin-muted">Terakhir digunakan {{ \Illuminate\Support\Carbon::parse($credential->last_used_at)->format('d/m/Y H:i T') }}</p>
                            @endif
                        </div>
                        @if ($available && $credential->revoked_at === null)
                            <form method="POST" action="{{ route('admin.owner-passkeys.destroy', $credential->id) }}" aria-label="Cabut passkey {{ $credential->label }}" class="min-w-0">
                                @csrf
                                @method('DELETE')
                                <x-admin-dashboard.field-label for="owner-passkey-revoke-{{ $credential->id }}">Password Owner untuk mencabut passkey</x-admin-dashboard.field-label>
                                <x-admin-dashboard.input id="owner-passkey-revoke-{{ $credential->id }}" name="password" type="password" autocomplete="current-password" maxlength="1024" required />
                                <x-admin-dashboard.button type="submit" variant="destructive" class="mt-2 w-full sm:w-auto">Cabut passkey</x-admin-dashboard.button>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="py-4 text-sm text-admin-muted">Belum ada passkey. Daftarkan setidaknya satu passkey untuk menetapkan saldo akhir Customer.</li>
                @endforelse
            </ul>
            {{ $credentials->links() }}
        </x-admin-dashboard.card>
    </div>
</x-admin-dashboard.linked-shell>
</body>
</html>

<div class="mt-4 space-y-2 border-t border-admin-line pt-4" data-owner-passkey-controls>
    <form method="POST" action="{{ route('admin.store-balance.adjustments.previews.confirm', ['adjustment' => $preview->id], absolute: false) }}"
        data-owner-passkey-confirmation data-options-url="{{ route('admin.store-balance.adjustments.previews.passkey-options', ['adjustment' => $preview->id], absolute: false) }}"
        aria-label="Konfirmasi perubahan saldo dengan passkey Owner" hidden>
        @csrf
        <input type="hidden" name="fingerprint" value="{{ $preview->fingerprint }}">
        <input type="hidden" name="version" value="{{ $preview->version }}">
        <x-admin-dashboard.button type="submit" variant="neutral" size="sm" class="w-full sm:w-auto">Konfirmasi dengan passkey</x-admin-dashboard.button>
        <p class="mt-2 text-sm text-admin-muted">Untuk memakai passkey dari ponsel, pilih perangkat lain jika browser menawarkannya.</p>
    </form>
    <p data-owner-passkey-status class="text-sm text-admin-ink" role="status"></p>
    <a href="{{ route('admin.owner-passkeys.index') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-admin-accent-strong underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-admin-focus">Kelola passkey Owner</a>
</div>

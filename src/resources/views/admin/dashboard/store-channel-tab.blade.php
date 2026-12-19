            <div id="admin-section-store-channel" data-admin-return-target tabindex="-1" class="mt-4 space-y-4">
                @php($welcomeBanner = $storeChannel['welcome_banner'])
                <x-admin-dashboard.card id="admin-section-telegram-welcome-banner" data-admin-return-target tabindex="-1" as="section" padding="compact" shadow="sm" aria-labelledby="admin-telegram-welcome-banner-title">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0">
                            <p class="text-xs font-medium text-admin-muted">Banner sambutan bot Telegram</p>
                            <h2 id="admin-telegram-welcome-banner-title" class="mt-1 text-lg font-semibold text-admin-ink">Satu banner aktif untuk /start</h2>
                            <p class="mt-2 max-w-2xl text-sm leading-6 text-admin-muted">Hanya untuk sambutan /start di bot, bukan detail produk atau poster stok Store Channel. Upload tanpa rebuild Docker; file di persistent storage dan file_id di-cache Telegram.</p>
                        </div>
                        <div class="flex h-28 w-44 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-admin-line bg-admin-surface">
                            @if ($welcomeBanner['is_custom'])
                                <img src="{{ $welcomeBanner['image_url'] }}" alt="Preview Telegram Welcome Banner aktif" class="h-full w-full object-contain" loading="lazy" decoding="async">
                            @else
                                <span class="px-3 text-center text-xs leading-5 text-admin-muted">Fallback bawaan atau teks aktif</span>
                            @endif
                        </div>
                    </div>

                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <x-admin-dashboard.badge :tone="$welcomeBanner['is_custom'] ? 'emerald' : 'amber'">
                            {{ $welcomeBanner['is_custom'] ? 'Custom aktif · v'.$welcomeBanner['version'] : 'Fallback aktif' }}
                        </x-admin-dashboard.badge>
                        <x-admin-dashboard.badge>
                            {{ $welcomeBanner['file_id_cached'] ? 'file_id Telegram siap' : 'file_id di-cache saat pengiriman pertama' }}
                        </x-admin-dashboard.badge>
                    </div>

                    @if ($welcomeBanner['can_manage'])
                        <form method="POST" action="{{ $welcomeBanner['update_url'] }}" enctype="multipart/form-data" x-data="{ fileName: 'Belum ada file yang dipilih' }" class="mt-4 flex flex-col gap-3 rounded-lg border border-dashed border-admin-line bg-admin-surface-muted p-3 sm:flex-row sm:items-end">
                            @csrf
                            <div class="min-w-0 flex-1">
                                <x-admin-dashboard.field-label for="telegram-welcome-banner-image">Gambar banner /start</x-admin-dashboard.field-label>
                                <x-admin-dashboard.file-upload
                                    id="telegram-welcome-banner-image"
                                    name="image"
                                    label="Pilih banner /start"
                                    required
                                    feedback-expression="fileName"
                                    empty-feedback="Belum ada file yang dipilih"
                                    x-on:change="fileName = $event.target.files[0]?.name ?? 'Belum ada file yang dipilih'"
                                />
                                <p class="mt-2 text-xs text-admin-muted">JPG, PNG, atau WebP. Maksimal 5 MB; otomatis dikompresi menjadi WebP maksimal 1600px.</p>
                            </div>
                            <x-admin-dashboard.button type="submit" variant="primary" size="sm" class="w-full shrink-0 sm:w-auto">Simpan banner</x-admin-dashboard.button>
                        </form>
                        @error('image', 'welcomeBanner')
                            <x-admin-dashboard.field-error class="mt-2">{{ $message }}</x-admin-dashboard.field-error>
                        @enderror
                    @else
                        <x-admin-dashboard.notice tone="neutral" class="mt-4 text-xs">Role ini hanya bisa melihat banner. Owner/Admin dapat menggantinya dari sini.</x-admin-dashboard.notice>
                    @endif
                </x-admin-dashboard.card>
                <x-admin-dashboard.card as="section" padding="compact" shadow="sm" aria-label="Telegram Channel">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-medium text-admin-muted">Telegram Channel</p>
                            <h2 class="mt-1 text-lg font-semibold text-admin-ink">Setup Store Channel</h2>
                        </div>
                        <x-admin-dashboard.badge :tone="$storeChannel['status']['tone']">{{ $storeChannel['status']['label'] }}</x-admin-dashboard.badge>
                    </div>
                    <p class="mt-2 text-sm leading-6 text-admin-muted">{{ $storeChannel['status']['hint'] }}</p>
                    <p class="mt-2 text-xs font-medium leading-5 text-admin-muted">Poster produk untuk posting stok bertambah diatur per produk pada tab Produk → Edit produk → Poster stok bertambah. Tidak dipakai untuk sales proof, banner /start, atau pesan pelanggan.</p>

                    @error('channel_username', 'storeChannel')<x-admin-dashboard.field-error>{{ $message }}</x-admin-dashboard.field-error>@enderror
                    @error('channel_link', 'storeChannel')<x-admin-dashboard.field-error>{{ $message }}</x-admin-dashboard.field-error>@enderror

                    <form method="POST" action="{{ $storeChannel['update_url'] }}" enctype="multipart/form-data" class="mt-4 space-y-3">
                        @csrf
                        <x-admin-dashboard.field-label for="store-channel-username">Username channel (@channel)</x-admin-dashboard.field-label>
                        <x-admin-dashboard.input id="store-channel-username" name="channel_username" value="{{ old('channel_username', $storeChannel['setting']->channel_username) }}" placeholder="@lhie_store" />
                        <x-admin-dashboard.field-label for="store-channel-link">Link channel publik</x-admin-dashboard.field-label>
                        <x-admin-dashboard.input id="store-channel-link" name="channel_link" value="{{ old('channel_link', $storeChannel['setting']->channel_link) }}" placeholder="https://t.me/lhie_store" />
                        <x-admin-dashboard.field-label for="store-log-group-chat-id">Chat ID Grup Log</x-admin-dashboard.field-label>
                        <x-admin-dashboard.input id="store-log-group-chat-id" name="log_group_chat_id" value="{{ old('log_group_chat_id', $storeChannel['setting']->log_group_chat_id) }}" aria-describedby="store-log-group-hint" />
                        <p id="store-log-group-hint" class="text-xs leading-5 text-admin-muted">Tambahkan bot sebagai admin grup, lalu masukkan Chat ID negatif. Bot mengirim pesan tes saat grup berubah. Stok habis, stok bertambah, dan top-up baru diposting ke grup. Sales Proof masuk ke grup jika diaktifkan. Invoice pembeli tetap dikirim lewat DM.</p>
                        @error('log_group_chat_id', 'storeChannel')<x-admin-dashboard.field-error>{{ $message }}</x-admin-dashboard.field-error>@enderror
                        @if($storeChannel['can_manage'])
                            <x-admin-dashboard.field-label for="store-log-group-link">Link Grup Log untuk pembeli</x-admin-dashboard.field-label>
                            <x-admin-dashboard.input type="url" id="store-log-group-link" name="log_group_link" value="{{ old('log_group_link', $storeChannel['setting']->log_group_link) }}" aria-describedby="store-log-group-link-hint" />
                            <p id="store-log-group-link-hint" class="text-xs leading-5 text-admin-muted">Opsional. Masukkan link publik atau undangan untuk grup yang sama saat Chat ID Grup Log terisi. Tombol Update Stok muncul di /start dan detail produk yang habis.</p>
                            @error('log_group_link', 'storeChannel')<x-admin-dashboard.field-error>{{ $message }}</x-admin-dashboard.field-error>@enderror
                            <input type="hidden" name="require_log_group_join" value="0">
                            <x-admin-dashboard.checkbox name="require_log_group_join" :checked="old('require_log_group_join', $storeChannel['setting']->require_log_group_join)">
                                Wajib gabung Grup Log
                            </x-admin-dashboard.checkbox>
                            <p class="text-xs leading-5 text-admin-muted">Berlaku hanya untuk pesanan baru lewat bot. Pelanggan tetap bisa melihat katalog dan membuka pesanan yang sudah dibuat. Perlu link Grup Log dan bot sebagai admin grup.</p>
                            @error('require_log_group_join', 'storeChannel')<x-admin-dashboard.field-error>{{ $message }}</x-admin-dashboard.field-error>@enderror
                            <x-admin-dashboard.field-label for="wallet-log-banner">Gambar Wallet Funded</x-admin-dashboard.field-label>
                            <div x-data="{ fileName: 'Belum ada file yang dipilih' }">
                                <x-admin-dashboard.file-upload id="wallet-log-banner" name="wallet_log_banner" label="Pilih gambar Wallet Funded" feedback-expression="fileName"
                                    x-on:change="fileName = $event.target.files[0]?.name ?? 'Belum ada file yang dipilih'" />
                            </div>
                            <p class="text-xs text-admin-muted">Satu gambar untuk semua top-up IDR dan USDT. JPG, PNG, atau WebP, maksimal 5 MB.</p>
                            @if($storeChannel['setting']->wallet_log_banner_path)
                                <img class="h-24 max-w-full rounded-lg object-contain" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($storeChannel['setting']->wallet_log_banner_path) }}" alt="Gambar Wallet Funded aktif">
                                <x-admin-dashboard.checkbox name="remove_wallet_log_banner">Hapus gambar saat disimpan</x-admin-dashboard.checkbox>
                            @endif
                            @error('wallet_log_banner', 'storeChannel')<x-admin-dashboard.field-error>{{ $message }}</x-admin-dashboard.field-error>@enderror
                        @endif
                        <x-admin-dashboard.telegram-status :details="$storeChannel['details']" />
                        <x-admin-dashboard.checkbox name="sales_proof_enabled" :checked="old('sales_proof_enabled', $storeChannel['setting']->sales_proof_enabled)">
                            Sales Proof Post di Grup Log
                        </x-admin-dashboard.checkbox>
                        @if($storeChannel['show_setup_warning'])
                            <x-admin-dashboard.notice tone="warning" class="text-xs">Sales Proof aktif, tetapi Chat ID Grup Log belum diatur.</x-admin-dashboard.notice>
                        @endif
                        @if($storeChannel['can_manage'])
                            <x-admin-dashboard.button variant="primary" class="w-full" type="submit">Simpan Pengaturan</x-admin-dashboard.button>
                        @else
                            <x-admin-dashboard.notice tone="neutral" class="text-xs">Hanya owner/admin yang bisa mengubah Telegram Channel.</x-admin-dashboard.notice>
                        @endif
                    </form>
                    @if($storeChannel['can_manage'])
                        <form id="admin-store-channel-test" data-admin-return-target tabindex="-1" method="POST" action="{{ $storeChannel['test_url'] }}" class="mt-3">
                            @csrf
                            <x-admin-dashboard.button variant="neutral" class="w-full" type="submit">Test Channel</x-admin-dashboard.button>
                        </form>
                    @endif
                </x-admin-dashboard.card>

                @php($fakeSalesProof = $storeChannel['fake_sales_proof'])
                <x-admin-dashboard.card id="admin-store-channel-fake-sales-proof" data-admin-return-target tabindex="-1" as="section" padding="compact" shadow="sm" aria-label="Info pembelian fake">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-medium text-admin-muted">Fake Sales Proof</p>
                            <h2 class="mt-1 text-lg font-semibold text-admin-ink">Info Pembelian Fake</h2>
                        </div>
                        <x-admin-dashboard.badge :tone="$fakeSalesProof['can_send'] ? 'emerald' : 'amber'">
                            {{ $fakeSalesProof['can_send'] ? 'Ready' : 'Standby' }}
                        </x-admin-dashboard.badge>
                    </div>

                    <p class="mt-2 text-sm leading-6 text-admin-muted">
                        Pilih produk lalu kirim ke Grup Log, tanpa membuat data Pesanan dan tanpa mengurangi stok. Penghapusan stok manual juga memakai format yang sama.
                    </p>

                    <div class="mt-3 grid grid-cols-2 gap-2">
                        <x-admin-dashboard.mini-stat label="Manual" value="Kapan saja" align="left" />
                        <x-admin-dashboard.mini-stat label="Manual terakhir" :value="$fakeSalesProof['manual_last_sent_label']" align="left" />
                    </div>

                    @if ($fakeSalesProof['disabled_reason'])
                        <x-admin-dashboard.notice tone="warning" class="mt-3 text-xs">{{ $fakeSalesProof['disabled_reason'] }}</x-admin-dashboard.notice>
                    @endif

                    @if($storeChannel['can_manage'])
                        <form method="POST" action="{{ $fakeSalesProof['send_url'] }}" class="mt-3">
                            @csrf
                            <x-admin-dashboard.field-label for="fake-sales-proof-product" class="text-xs">Pilih produk untuk notif fake</x-admin-dashboard.field-label>
                            <x-admin-dashboard.select
                                id="fake-sales-proof-product"
                                name="product_id"
                                class="mt-2"
                                :disabled="! $fakeSalesProof['can_send']"
                            >
                                @foreach ($fakeSalesProof['product_options'] as $option)
                                    <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                                @endforeach
                            </x-admin-dashboard.select>
                            <x-admin-dashboard.button
                                variant="warning"
                                class="w-full disabled:cursor-not-allowed disabled:opacity-60"
                                type="submit"
                                :disabled="! $fakeSalesProof['can_send']"
                            >
                                Kirim Info Pembelian Fake
                            </x-admin-dashboard.button>
                        </form>
                    @else
                        <x-admin-dashboard.notice tone="neutral" class="mt-3 text-xs">Hanya owner/admin yang bisa mengirim info pembelian fake.</x-admin-dashboard.notice>
                    @endif
                </x-admin-dashboard.card>
            </div>

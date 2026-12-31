<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="light dark">
    <title>Kelola produk · {{ $workspace['product']['name'] }}</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="admin-page min-h-screen bg-admin-paper text-admin-ink">
<x-admin-dashboard.linked-shell active-tab="produk" title="Kelola produk">
    <div class="product-workspace" x-data="productWorkspace(@js($workspace))"
         x-on:workspace-stock-dirty="externalDirty = $event.detail.dirty"
         x-on:workspace-stock-busy="stockBusyChanged($event.detail.busy)"
         x-on:workspace-stock-saved="acceptStockSaved($event.detail)">
        <div class="workspace-actions">
            <a class="workspace-skip" href="#workspace-sections" x-on:click="openSection = openSection || 'detail'; $nextTick(() => document.getElementById('workspace-trigger-' + openSection)?.focus())">Langsung ke pengaturan produk</a>
            <a class="workspace-button" href="{{ route('admin.dashboard', ['tab' => 'produk']).'#product-'.$workspace['product']['id'] }}">← Kembali ke daftar produk family</a>
        </div>
        <header class="workspace-heading">
            <div class="workspace-product-identity">
                <img class="workspace-thumbnail" x-bind:src="workspace.product.image_url" alt="Gambar kartu produk tersimpan" width="72" height="72" decoding="async">
                <div><p class="workspace-muted">Produk toko #{{ $workspace['product']['id'] }}</p><h2 class="workspace-title" x-text="workspace.product.name">{{ $workspace['product']['name'] }}</h2>
                    <p class="workspace-muted" x-text="'Web: ' + (workspace.product.image_path ? 'gambar khusus' : 'default toko') + ' · Bot: ' + (workspace.product.telegram_image_path ? 'gambar khusus' : 'fallback family / teks') + ' · Channel: ' + (workspace.product.telegram_channel_image_path ? 'poster khusus' : 'tanpa poster khusus')"></p>
                    <button class="workspace-button" type="button" x-on:click="openSection = 'appearance'; $nextTick(() => document.getElementById('workspace-trigger-appearance').focus())">Atur gambar</button>
                </div>
            </div>
            <div class="workspace-overview-price"><span class="workspace-muted">Harga jual IDR tersimpan</span><strong x-text="money(workspace.product.price_amount)"></strong><span class="workspace-status" x-bind:class="workspace.product.is_active ? 'workspace-success' : 'workspace-warning'" x-text="workspace.product.is_active ? 'Aktif di katalog' : 'Tidak aktif di katalog'"></span></div>
        </header>
        <div class="workspace-toolbar"><p x-text="hasUnsaved() ? 'Ada perubahan belum disimpan. Simpan di bagian masing-masing sebelum meninggalkan halaman.' : 'Tidak ada perubahan yang belum disimpan.'" role="status"></p><button class="workspace-button" type="button" x-on:click="const section = openSection; openSection = null; $nextTick(() => section && document.getElementById('workspace-trigger-' + section).focus())" x-bind:disabled="!openSection">Tutup bagian terbuka</button></div>
        <div id="workspace-sections" class="workspace-sections">
        @foreach(['detail' => 'Detail produk', 'stock' => 'Stok lokal', 'supplier' => 'Supplier', 'price' => 'Harga jual', 'appearance' => 'Gambar & tampilan'] as $section => $sectionTitle)
            <section class="workspace-accordion" data-workspace-section="{{ $section }}" x-bind:class="{ 'is-open': openSection === '{{ $section }}' }">
                <h3><button id="workspace-trigger-{{ $section }}" class="workspace-trigger" type="button" aria-controls="workspace-panel-{{ $section }}" x-bind:aria-expanded="openSection === '{{ $section }}'" x-on:click="toggle('{{ $section }}')"><span class="workspace-number" aria-hidden="true">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) }}</span><span class="workspace-section-copy"><span class="workspace-section-title">{{ $sectionTitle }} <span class="workspace-dirty" x-cloak x-show="sectionDirty('{{ $section }}')">Belum disimpan</span></span><span class="workspace-muted" x-text="summary('{{ $section }}')"></span>@if($section === 'supplier')<span class="workspace-dirty" x-cloak x-show="supplierWarning()" x-text="supplierWarning()"></span>@endif</span><span class="workspace-chevron" aria-hidden="true" x-text="openSection === '{{ $section }}' ? '−' : '+'">+</span></button></h3>
                <div id="workspace-panel-{{ $section }}" class="workspace-panel" role="region" aria-labelledby="workspace-trigger-{{ $section }}" x-show="openSection === '{{ $section }}'" x-cloak>
                @if($section === 'detail')
                    <form data-workspace-form="detail" x-on:submit.prevent="save('detail')">
                        <div class="workspace-grid">
                            <label>Nama produk<input name="name" required maxlength="255" x-model="draft.detail.name" x-bind:aria-invalid="Boolean(error('detail', 'name'))" aria-describedby="workspace-error-name"><span class="workspace-field-error" id="workspace-error-name" x-text="error('detail', 'name')"></span></label>
                            <label>Kategori<select name="category_id" x-model="draft.detail.category_id" x-bind:aria-invalid="Boolean(error('detail', 'category_id'))" aria-describedby="workspace-error-category"><option value="">Tanpa kategori</option>@foreach($workspace['category_options'] as $category)<option value="{{ $category['id'] }}">{{ $category['name'] }}</option>@endforeach</select><span class="workspace-field-error" id="workspace-error-category" x-text="error('detail', 'category_id')"></span></label>
                        </div>
                        <fieldset class="workspace-fieldset"><legend>Deskripsi & kebijakan dalam tiga bahasa</legend><p class="workspace-muted">Teks Melayu dan English yang kosong mengikuti Bahasa Indonesia.</p>
                        <div class="workspace-actions" role="tablist" aria-label="Bahasa konten produk">
                        @foreach(['id' => 'Bahasa Indonesia', 'ms' => 'Bahasa Melayu', 'en' => 'English'] as $locale => $language)
                            <button type="button" role="tab" id="workspace-locale-{{ $locale }}" aria-controls="workspace-content-{{ $locale }}" class="workspace-button" x-bind:class="{ 'workspace-primary': contentLocale === '{{ $locale }}' }" x-bind:aria-selected="contentLocale === '{{ $locale }}'" x-bind:tabindex="contentLocale === '{{ $locale }}' ? 0 : -1" x-on:click="contentLocale = '{{ $locale }}'" x-on:keydown="localeKeydown($event, '{{ $locale }}')">{{ $language }}</button>
                        @endforeach
                        </div><div class="workspace-languages">
                        @foreach(['' => 'Bahasa Indonesia', '_ms' => 'Bahasa Melayu', '_en' => 'English'] as $suffix => $language)
                            <div id="workspace-content-{{ $suffix ? substr($suffix, 1) : 'id' }}" role="tabpanel" aria-labelledby="workspace-locale-{{ $suffix ? substr($suffix, 1) : 'id' }}" x-show="contentLocale === '{{ $suffix ? substr($suffix, 1) : 'id' }}'"><h4>{{ $language }}</h4>
                            @foreach(['description' => 'Deskripsi produk', 'warranty_policy' => 'Replacement & Refund Policy'] as $field => $label)
                                <label>{{ $label }}<textarea name="{{ $field.$suffix }}" rows="5" x-model="draft.detail.{{ $field.$suffix }}" x-bind:aria-invalid="Boolean(error('detail', '{{ $field.$suffix }}'))" aria-describedby="workspace-error-{{ $field.$suffix }}"></textarea><span id="workspace-error-{{ $field.$suffix }}" class="workspace-field-error" x-text="error('detail', '{{ $field.$suffix }}')"></span></label>
                            @endforeach</div>
                        @endforeach
                        </div></fieldset>
                        <fieldset class="workspace-fieldset"><legend>Panduan & pengiriman</legend><p class="workspace-muted">Panduan tampil jika judul dan URL diisi. Catatan pengiriman hanya dikirim ke pembeli setelah pembayaran dan akun tersedia.</p><div class="workspace-grid">
                        @foreach(['usage_guide_title' => 'Judul panduan', 'usage_guide_url' => 'URL panduan'] as $field => $label)
                            <label>{{ $label }}<input name="{{ $field }}" maxlength="{{ $field === 'usage_guide_title' ? 160 : 2048 }}" x-model="draft.detail.{{ $field }}" x-bind:aria-invalid="Boolean(error('detail', '{{ $field }}'))" aria-describedby="workspace-error-{{ $field }}"><span id="workspace-error-{{ $field }}" class="workspace-field-error" x-text="error('detail', '{{ $field }}')"></span></label>
                        @endforeach
                        <label class="workspace-full">Catatan pengiriman rahasia<textarea name="delivery_note" rows="5" autocomplete="off" x-model="draft.detail.delivery_note" x-bind:aria-invalid="Boolean(error('detail', 'delivery_note'))" aria-describedby="workspace-error-delivery-note"></textarea><span id="workspace-error-delivery-note" class="workspace-field-error" x-text="error('detail', 'delivery_note')"></span></label></div></fieldset>
                        <fieldset class="workspace-fieldset">
                            <legend>Aturan akun internal</legend>
                            <label class="workspace-checkbox"><input type="checkbox" name="unique_credential_email" x-model="draft.detail.unique_credential_email" x-bind:aria-invalid="Boolean(error('detail', 'unique_credential_email'))" aria-describedby="workspace-unique-credential-email-help workspace-error-unique-credential-email"><span>Email akun unik per pembeli untuk produk ini</span></label>
                            <p id="workspace-unique-credential-email-help" class="workspace-muted">Khusus Admin. Pembeli yang sama tidak boleh menerima email akun yang sama pada produk ini, meski kata sandinya berbeda. Pembeli lain boleh menerima email tersebut. Jika stok lokal yang sesuai tidak tersedia, pembayaran tetap berjalan dan pesanan menunggu Admin mengisi akun secara manual.</p>
                            <span id="workspace-error-unique-credential-email" class="workspace-field-error" x-text="error('detail', 'unique_credential_email')"></span>
                            <label class="workspace-checkbox"><input type="checkbox" name="manual_unlimited" x-model="draft.detail.manual_unlimited" x-bind:aria-invalid="Boolean(error('detail', 'manual_unlimited'))"><span>Stok tak terbatas (∞)</span></label>
                            <p class="workspace-muted">Stok akun lokal dipakai lebih dulu. Setelah pembayaran, kekurangannya dibeli dari supplier yang terhubung jika saldo dan stoknya cukup. Jika tidak, Admin mengisi akun yang masih kurang secara manual.</p>
                            <span class="workspace-field-error" x-text="error('detail', 'manual_unlimited')"></span>
                            <label class="workspace-checkbox"><input type="checkbox" name="manual_stock" x-model="draft.detail.manual_stock" x-bind:aria-invalid="Boolean(error('detail', 'manual_stock'))"><span>Input Manual (stok terbatas)</span></label>
                            <p class="workspace-muted">Pesanan yang sudah dibayar masuk Manual Review. Isi kredensial di pesanan; supplier otomatis tidak digunakan.</p>
                            <span class="workspace-field-error" x-text="error('detail', 'manual_stock')"></span>
                            <label>Format pengiriman
                                <select name="delivery_format" x-model="draft.detail.delivery_format">
                                    <option value="account">Akun</option>
                                    <option value="link_package">Paket Link</option>
                                </select>
                                <span class="workspace-field-error" x-text="error('detail', 'delivery_format')"></span>
                            </label>
                            <label x-show="draft.detail.delivery_format === 'link_package'">Origin HTTPS penerbit (satu per baris)
                                <textarea name="link_package_origins_input" x-model="draft.detail.link_package_origins_input" maxlength="4096" rows="3" spellcheck="false"></textarea>
                                <small>Gunakan Input Manual (stok terbatas).</small>
                                <span class="workspace-field-error" x-text="error('detail', 'link_package_origins_input')"></span>
                            </label>
                            @if (auth()->user()?->role?->canManageCustomerApiAvailability())
                                <label x-show="draft.detail.delivery_format === 'link_package'">
                                    <input type="checkbox" x-model="draft.detail.link_package_store_bot_enabled">
                                    Jual Paket Link ini di Store Bot
                                    <span class="workspace-field-error" x-text="error('detail', 'link_package_store_bot_enabled')"></span>
                                </label>
                                <label x-show="draft.detail.delivery_format === 'link_package'">
                                    <input type="checkbox" x-model="draft.detail.link_package_api_enabled">
                                    Jual lewat API reseller (aktifkan setelah rilis Store Bot)
                                    <span class="workspace-field-error" x-text="error('detail', 'link_package_api_enabled')"></span>
                                </label>
                            @endif
                            <label x-show="draft.detail.manual_stock">
                                Jumlah stok (termasuk unit yang sedang ditahan)
                                <input type="number" name="manual_stock_quantity" min="0" step="1" max="2147483647" x-model="draft.detail.manual_stock_quantity" x-bind:placeholder="'Saat ini: ' + workspace.stock.stock" x-bind:aria-invalid="Boolean(error('detail', 'manual_stock_quantity'))">
                                <span class="workspace-field-error" x-text="error('detail', 'manual_stock_quantity')"></span>
                            </label>
                        </fieldset>
                        @include('admin.products.workspace-feedback', ['formKey' => 'detail', 'saveLabel' => 'Simpan detail'])
                    </form>
                    <form data-workspace-form="family" class="workspace-fieldset" x-on:submit.prevent="save('family')"><h4>Family / pengelompokan</h4><p class="workspace-muted">Grouping hanya mengatur tampilan. Harga dan stok tetap milik produk ini; kategori harus sesuai family.</p><div class="workspace-grid">
                        <label>Family<select name="product_family_id" x-model="draft.family.family_id" x-bind:aria-invalid="Boolean(error('family', 'product_family_id'))"><option value="">Tanpa family</option>@foreach($workspace['family_options'] as $family)<option value="{{ $family['id'] }}">{{ $family['name'] }}</option>@endforeach</select></label>
                        <label for="workspace-family-option-label">Nama Plan di daftar Family (opsional)
                            <input id="workspace-family-option-label" name="family_option_label" maxlength="160" x-model="draft.family.family_option_label" x-bind:aria-invalid="Boolean(error('family', 'family_option_label'))" aria-describedby="workspace-family-option-label-help workspace-family-option-label-error">
                            <span id="workspace-family-option-label-help" class="workspace-muted">Tampil setelah nomor pada daftar Plan. Kosongkan untuk memakai nama produk.</span>
                            <span id="workspace-family-option-label-error" class="workspace-field-error" x-text="error('family', 'family_option_label')"></span>
                        </label>
                        <label>Urutan dalam family<input name="family_sort_order" type="number" step="1" min="0" x-model="draft.family.family_sort_order" x-bind:aria-invalid="Boolean(error('family', 'family_sort_order'))"></label>
                        <div class="workspace-full">
                            <button class="workspace-button" type="button" x-on:click="openSection = 'appearance'; $nextTick(() => document.getElementById('workspace-plan-button-label').focus())">Ubah label tombol Plan Telegram</button>
                        </div>
                    </div>@include('admin.products.workspace-feedback', ['formKey' => 'family', 'saveLabel' => 'Simpan grouping'])</form>
                @elseif($section === 'stock')
                    <p class="workspace-info" x-show="!workspace.product.manual_stock">Akun milik toko sendiri. Kapasitas supplier tidak dimasukkan ke daftar akun lokal. Akun paid, retired, dan repair tetap mengikuti batasan lama.</p>
                    <p class="workspace-info" x-show="workspace.product.manual_stock">Ubah jumlah stok di <button class="workspace-button" type="button" x-on:click="openSection = 'detail'">Detail produk</button>. Kredensial diisi di Manual Review.</p>
                    <div x-show="!workspace.product.manual_stock" x-data="workspaceStock(@js(\Illuminate\Support\Arr::only($workspace, ['stock_payload', 'edit_payload', 'structured_stock_input_enabled'])))" x-on:admin-dashboard:close-modal.window="handleCloseModal($event)" x-on:workspace-data-updated.window="workspaceStockPayload = $event.detail.stock_payload" x-on:submit="captureStockSubmit($event)">
                        <div class="workspace-actions"><button type="button" class="workspace-button workspace-primary" x-on:click="openStockModal(workspaceStockPayload)" x-bind:disabled="mutationBusy()">Tambah stok</button><button type="button" class="workspace-button" x-on:click="openManageStockModal(workspaceStockPayload)" x-bind:disabled="mutationBusy()">Kelola akun lokal</button></div>
                        <p class="workspace-stock-feedback" x-show="workspaceStockMessage" x-text="workspaceStockMessage" role="status" aria-live="polite"></p>
                        @include('admin.dashboard.stock-modals', ['canManageProducts' => true, 'structuredStockInputEnabled' => $workspace['structured_stock_input_enabled'] ?? false, 'workspaceStockMode' => true])
                    </div><p role="status" class="workspace-muted" x-text="feedback.stock"></p>
                @elseif($section === 'supplier')
                    <div class="workspace-panel-heading"><div><h4>Sumber pembelian produk</h4><p class="workspace-muted">Supplier aktif paling atas diprioritaskan. Cadangan hanya dipakai jika aman menurut hasil pembelian.</p></div><button type="button" class="workspace-button workspace-primary" x-on:click="openSupplierDialog()" x-bind:disabled="mutationBusy()">Tambah sumber supplier</button></div>
                    <p class="workspace-info">Kapasitas supplier adalah proyeksi eksternal, bukan stok lokal. Data katalog, saldo, dan batas pembelian tetap diperiksa saat checkout.</p>
                    <p class="workspace-empty" x-show="!workspace.sources.length">Belum ada sumber supplier. Tambahkan item katalog yang paket, durasi, dan garansinya sesuai produk ini.</p>
                    <div class="workspace-source-list"><template x-for="(source, index) in workspace.sources" :key="source.id">
                        <article class="workspace-source">
                            <div class="workspace-panel-heading"><div><h4 x-text="source.supplier.name"></h4><p x-text="source.catalog.name"></p><p class="workspace-muted workspace-wrap" x-text="'SKU ' + source.catalog.external_id"></p></div><span class="workspace-status" x-bind:class="source.is_active ? 'workspace-success' : 'workspace-warning'" x-text="!source.is_active ? 'Nonaktif' : 'Urutan ' + (index + 1)"></span></div>
                            @include('admin.products.supplier-unit-cost')
                            <p class="workspace-warning" x-show="!source.supplier.is_active">Koneksi supplier nonaktif. Mapping ini tidak dipakai untuk pembelian otomatis.</p>
                            <p class="workspace-warning" x-show="source.catalog.requires_input || !source.catalog.orderable">Sumber belum mendukung pembelian tanpa input tambahan. Tidak dapat diaktifkan untuk pengiriman otomatis.</p>
                            <div class="workspace-actions">
                                <button type="button" class="workspace-button" x-on:click="sourceAction(source, 'move', 'up')" x-bind:disabled="mutationBusy() || index === 0" x-bind:aria-label="'Naikkan prioritas ' + source.supplier.name">Naikkan</button>
                                <button type="button" class="workspace-button" x-on:click="sourceAction(source, 'move', 'down')" x-bind:disabled="mutationBusy() || index === workspace.sources.length - 1" x-bind:aria-label="'Turunkan prioritas ' + source.supplier.name">Turunkan</button>
                                <button type="button" class="workspace-button" x-on:click="sourceAction(source, 'map')" x-bind:disabled="mutationBusy() || (!source.is_active && (source.catalog.requires_input || !source.catalog.orderable))" x-text="source.is_active ? 'Nonaktifkan sumber' : 'Aktifkan sumber'"></button>
                                <button type="button" class="workspace-button workspace-danger" x-on:click="sourceAction(source, 'detach')" x-bind:disabled="mutationBusy()">Lepas mapping</button>
                            </div>
                            <p class="workspace-muted">Mapping bisa dilepas setelah pemenuhan atau pembelian yang terkait selesai.</p>
                        </article>
                    </template></div>
                    <p class="workspace-warning" x-show="workspace.sources_truncated">Daftar sumber dibatasi. Gunakan katalog privat supplier untuk melihat seluruh mapping.</p>
                    <p class="workspace-save-feedback" x-text="saving.supplier ? 'Menyimpan sumber…' : feedback.supplier" role="status" aria-live="polite"></p><ul class="workspace-field-error" role="alert"><template x-for="message in messages('supplier')" :key="message"><li x-text="message"></li></template></ul>
                @elseif($section === 'price')
                    <div class="workspace-fieldset" x-show="workspace.sources.length">
                        <h4>Referensi harga beli supplier</h4>
                        <p class="workspace-muted">Harga dan stok dari sinkronisasi terakhir. Rupiah dihitung dengan kurs koneksi supplier.</p>
                        <div class="workspace-source-list"><template x-for="source in workspace.sources" :key="source.id">
                            <article class="workspace-source">
                                <h5 x-text="source.supplier.name + ' · ' + source.catalog.name + ' (SKU ' + source.catalog.external_id + ')'"></h5>
                                @include('admin.products.supplier-unit-cost')
                            </article>
                        </template></div>
                    </div>
                    <form data-workspace-form="price" x-on:submit.prevent="save('price')"><h4>Harga dasar, reseller & harga bertingkat</h4><p class="workspace-muted">Harga IDR diisi sendiri pada mode manual. Pada mode otomatis, perubahan harga supplier dapat memperbarui harga IDR. USDT dan tingkat harga tetap diatur di sini. Harga reseller opsional per mata uang, hanya dipakai pesanan API, dan menggantikan harga bertingkat untuk mata uang itu.</p>
                        <div class="workspace-grid">
                            <label>Harga jual IDR (Rp)<input name="price_amount" type="number" min="0" step="1" required x-model="draft.price.price_amount" x-bind:readonly="workspace.policy.mode !== 'manual'" x-bind:aria-invalid="Boolean(error('price', 'price_amount'))" aria-describedby="workspace-error-price"><span class="workspace-muted" x-show="workspace.policy.mode !== 'manual'">Mengikuti kebijakan supplier otomatis. Simpan kebijakan manual untuk mengisi harga sendiri.</span><span id="workspace-error-price" class="workspace-field-error" x-text="error('price', 'price_amount')"></span></label>
                            <label>Harga USDT (opsional)<input name="usdt_price_amount" type="number" min="0" step="0.001" x-model="draft.price.usdt_price_amount" x-bind:aria-invalid="Boolean(error('price', 'usdt_price_amount'))" aria-describedby="workspace-error-usdt"><span id="workspace-error-usdt" class="workspace-field-error" x-text="error('price', 'usdt_price_amount')"></span></label>
                            <label>Harga reseller IDR (opsional)<input name="reseller_price_amount" type="number" min="1" step="1" x-model="draft.price.reseller_price_amount" x-bind:aria-invalid="Boolean(error('price', 'reseller_price_amount'))" aria-describedby="workspace-error-reseller"><span class="workspace-muted">Harga final per unit untuk pesanan API. Kosongkan untuk memakai harga retail biasa.</span><span id="workspace-error-reseller" class="workspace-field-error" x-text="error('price', 'reseller_price_amount')"></span></label>
                            <label>Harga reseller USDT (opsional)<input name="reseller_usdt_price_amount" type="number" min="0.001" step="0.001" x-model="draft.price.reseller_usdt_price_amount" x-bind:aria-invalid="Boolean(error('price', 'reseller_usdt_price_amount'))" aria-describedby="workspace-error-reseller-usdt"><span class="workspace-muted">Wajib memiliki harga USDT dasar di atas 0. Tidak digabung dengan harga bertingkat.</span><span id="workspace-error-reseller-usdt" class="workspace-field-error" x-text="error('price', 'reseller_usdt_price_amount')"></span></label>
                        </div>
                        <fieldset class="workspace-fieldset"><legend>Harga bertingkat berdasarkan jumlah</legend><p class="workspace-muted">Maksimal 5 tingkat. Jumlah mulai 2 sampai 20, naik berurutan. Harga per unit harus lebih rendah daripada tingkat sebelumnya dan harga dasar. USDT per tingkat wajib jika harga dasar USDT diisi.</p><p class="workspace-empty" x-show="!draft.price.quantity_price_tiers.length">Belum ada tingkat harga. Harga dasar digunakan untuk semua jumlah.</p><template x-for="(tier, index) in draft.price.quantity_price_tiers" :key="index"><article class="workspace-tier"><div class="workspace-grid workspace-tier-grid"><template x-for="field in [{key: 'minimum_quantity', label: 'Mulai jumlah', min: 2, max: 20, step: 1}, {key: 'price_amount', label: 'Harga IDR / unit', min: 1, step: 1}, {key: 'usdt_price_amount', label: 'Harga USDT / unit', min: 0.001, step: 0.001}]" :key="field.key"><label><span x-text="field.label"></span><input type="number" x-bind:name="'quantity_price_tiers[' + index + '][' + field.key + ']'" x-bind:min="field.min" x-bind:max="field.max" x-bind:step="field.step" x-model="tier[field.key]" x-bind:required="field.key !== 'usdt_price_amount' || Boolean(draft.price.usdt_price_amount)" x-bind:aria-label="field.label + ' tingkat ' + (index + 1)" x-bind:aria-invalid="Boolean(error('price', 'quantity_price_tiers.' + index + '.' + field.key))"><span class="workspace-field-error" x-text="error('price', 'quantity_price_tiers.' + index + '.' + field.key)"></span></label></template></div><button type="button" class="workspace-button workspace-danger" x-on:click="draft.price.quantity_price_tiers.splice(index, 1)" x-bind:aria-label="'Hapus tingkat harga ' + (index + 1)">Hapus tingkat</button></article></template><button type="button" class="workspace-button" x-on:click="addTier()" x-bind:disabled="draft.price.quantity_price_tiers.length >= 5">Tambah tingkat harga</button></fieldset>
                        @include('admin.products.workspace-feedback', ['formKey' => 'price', 'saveLabel' => 'Simpan harga dasar & tingkat'])
                    </form>
                    <form data-workspace-form="policy" class="workspace-fieldset" x-on:submit.prevent="save('policy')"><h4>Kebijakan harga supplier</h4><p class="workspace-info">Harga otomatis memakai supplier aktif dan layak pertama menurut urutan, bukan supplier termurah. Kelayakan basis harga tidak menjamin stok atau saldo saat checkout. Simpan harga dasar dan kebijakan secara terpisah.</p><div class="workspace-grid"><label>Cara menentukan harga<select name="mode" x-model="draft.policy.mode"><option value="manual">Manual: saya tentukan sendiri</option><option value="percent">Otomatis: persentase dari modal</option><option value="fixed">Otomatis: keuntungan rupiah</option><option value="hybrid">Otomatis: persentase atau keuntungan minimum</option></select></label><label x-show="draft.policy.mode !== 'manual'">Bulatkan harga jual ke atas<select name="rounding_idr" x-model="draft.policy.rounding_idr">@foreach([1,100,500,1000] as $rounding)<option value="{{ $rounding }}">{{ $rounding === 1 ? 'Tanpa pembulatan tambahan' : 'Kelipatan Rp'.number_format($rounding, 0, ',', '.') }}</option>@endforeach</select></label>
                        <label x-show="['percent','hybrid'].includes(draft.policy.mode)">Tambahan dari modal (%)<input name="markup_percent" type="text" inputmode="decimal" x-model="draft.policy.markup_percent" x-bind:aria-invalid="Boolean(error('policy', 'markup_percent'))" aria-describedby="workspace-error-percent"><span class="workspace-muted">Contoh: 12,5 berarti 12,5%. Maksimal 1000%, 2 angka desimal.</span><span id="workspace-error-percent" class="workspace-field-error" x-text="error('policy', 'markup_percent')"></span></label>
                        @foreach(['profit_idr' => 'Keuntungan rupiah / produk', 'minimum_profit_idr' => 'Keuntungan minimum / produk'] as $field => $label)
                        <label @if($field === 'profit_idr') x-show="['fixed','hybrid'].includes(draft.policy.mode)" @endif>{{ $label }}<input name="{{ $field }}" type="number" min="0" max="1000000000" step="1" x-model="draft.policy.{{ $field }}" x-bind:aria-invalid="Boolean(error('policy', '{{ $field }}'))"><span class="workspace-field-error" x-text="error('policy', '{{ $field }}')"></span></label>
                        @endforeach
                    </div><p class="workspace-muted">Mode gabungan memilih tambahan yang lebih besar antara persentase dan keuntungan rupiah. Supplier tidak dipakai jika harga jual dikurangi harga beli berada di bawah keuntungan minimum.</p>
                    @include('admin.products.workspace-feedback', ['formKey' => 'policy', 'saveLabel' => 'Simpan kebijakan harga'])</form>
                    <div class="workspace-fieldset">
                        <h4>Simulasi harga per SKU</h4>
                        <p class="workspace-muted">Memakai draf kebijakan dan data server tanpa menyimpan atau membeli. Mode manual memakai harga jual tersimpan.</p>
                        <div class="workspace-actions"><label>SKU untuk simulasi<select x-model="previewCatalogId"><option value="">Pilih sumber supplier</option><template x-for="source in workspace.sources" :key="source.id"><option x-bind:value="source.catalog_item_id" x-text="source.supplier.name + ' · ' + source.catalog.name"></option></template></select></label><label>Jumlah simulasi<input type="number" min="1" max="10000" step="1" x-model.number="previewQuantity"></label><button type="button" class="workspace-button" x-on:click="previewPrice()" x-bind:disabled="previewLoading || !previewCatalogId" x-text="previewLoading ? 'Menghitung…' : 'Hitung simulasi'"></button></div>
                        <div class="workspace-info" x-show="preview" role="status" aria-live="polite">
                            <dl class="workspace-preview-prices">
                                <div><dt>Harga beli total (<span x-text="preview?.quantity"></span> unit)</dt><dd x-text="money(preview?.cost_idr)"></dd></div>
                                <div><dt>Harga jual total</dt><dd x-text="money(preview?.retail_idr)"></dd></div>
                                <div><dt>Profit bersih</dt><dd x-text="money(preview?.profit_idr)"></dd></div>
                            </dl>
                            <p class="workspace-muted">Per unit: beli <span x-text="money(preview?.cost_unit_idr)"></span> · jual <span x-text="money(preview?.retail_unit_idr)"></span> · profit <span x-text="money(preview?.profit_unit_idr)"></span>.</p>
                            <p class="workspace-muted">Profit bersih = total harga jual − total harga beli supplier. Simulasi memakai harga grosir/diskon jumlah supplier, harga bertingkat produk, dan jumlah unit yang diisi; biaya di luar supplier belum termasuk.</p>
                            <p x-show="preview && preview.retail_idr === null">Belum dapat dihitung. Perbarui katalog supplier lalu coba lagi.</p>
                            <p class="workspace-warning" x-show="preview && preview.profit_idr < 0" x-cloak>Profit bersih negatif pada jumlah ini. Naikkan harga jual, ubah kebijakan, atau pilih SKU supplier yang lebih murah.</p>
                            <p class="workspace-warning" x-show="preview && preview.profit_unit_idr < Number(draft.policy.minimum_profit_idr || 0)" x-cloak>Profit per unit berada di bawah keuntungan minimum. Pembelian supplier akan ditolak sampai harga jual atau kebijakan diperbaiki.</p>
                            <p class="workspace-warning" x-show="workspace.sources.some((source) => source.cost && source.cost.implausible)" x-cloak>Ada koneksi supplier dengan kurs di luar rentang wajar. Simulasi ini memakai kurs tersimpan yang salah, jadi jangan pakai angkanya sebelum kurs diperbaiki di dashboard Supplier Reseller.</p>
                        </div>
                        <p class="workspace-field-error" x-text="feedback.preview" role="alert"></p>
                    </div>
                @elseif($section === 'appearance')
                    <form data-workspace-form="appearance" x-on:submit.prevent="save('appearance')">
                        <div class="workspace-grid">
                            <label>Ikon katalog (emoji/karakter)<input name="icon" maxlength="32" autocomplete="off" x-model="draft.appearance.icon" x-bind:aria-invalid="Boolean(error('appearance', 'icon'))"><span class="workspace-muted">Kosongkan untuk memakai ikon family atau default. Emoji Premium diatur melalui menu ikon produk di bot.</span><span class="workspace-field-error" x-text="error('appearance', 'icon')"></span></label>
                            <label for="workspace-plan-button-label">Label tombol Plan Telegram (opsional)
                                <input id="workspace-plan-button-label" name="telegram_plan_button_label" maxlength="20" placeholder="Plus 12 bulan" x-model="draft.appearance.telegram_plan_button_label" x-bind:aria-invalid="Boolean(error('appearance', 'telegram_plan_button_label'))" aria-describedby="workspace-plan-button-label-help workspace-plan-button-label-error">
                                <span id="workspace-plan-button-label-help" class="workspace-muted">Hanya mengubah tulisan pada tombol, bukan nama di daftar Plan. Maksimal 20 karakter. Kosongkan untuk memakai nomor.</span>
                                <span id="workspace-plan-button-label-error" class="workspace-field-error" x-text="error('appearance', 'telegram_plan_button_label')"></span>
                            </label>
                            <label>Status katalog<select name="is_active" x-model.boolean="draft.appearance.is_active"><option value="true">Aktif / tampil di katalog</option><option value="false">Tidak aktif / tidak tampil</option></select><span class="workspace-muted">Aktif bukan jaminan stok tersedia.</span></label>
                            <label>Urutan unggulan<input name="featured_rank" type="number" min="0" step="1" x-model="draft.appearance.featured_rank" x-bind:aria-invalid="Boolean(error('appearance', 'featured_rank'))"><span class="workspace-field-error" x-text="error('appearance', 'featured_rank')"></span></label>
                        </div>
                        <fieldset class="workspace-fieldset"><legend>Gambar untuk tiga tempat berbeda</legend><p class="workspace-muted">JPG, PNG, atau WebP, maksimal 5 MB per file. Storefront menjadi WebP maksimal 800px; poster Telegram maksimal 1600px. Tanpa unggahan baru, gambar tersimpan tetap dipakai.</p><div class="workspace-grid workspace-media-grid">
                    @foreach(['image' => ['Kartu produk · Web Storefront', 'image_url', 'Jika kosong, memakai ikon katalog atau gambar default toko.'], 'telegram_image' => ['Detail produk · Bot Telegram', 'telegram_image_url', 'Disarankan landscape 16:9. Jika kosong, memakai gambar detail family atau teks.'], 'telegram_channel_image' => ['Poster stok · Store Channel', 'telegram_channel_image_url', 'Poster khusus pengumuman stok di channel, bukan gambar detail bot.']] as $field => [$label, $urlField, $help])
                        <label class="workspace-media">{{ $label }}<span class="workspace-muted">{{ $help }}</span><img x-show="filePreviews.{{ $field }} || workspace.product.{{ $urlField }}" x-bind:src="filePreviews.{{ $field }} || workspace.product.{{ $urlField }} || ''" alt="Pratinjau {{ $label }}"><input name="{{ $field }}" type="file" accept="image/jpeg,image/png,image/webp" x-on:change="selectFile('{{ $field }}', $event)" x-bind:aria-invalid="Boolean(error('appearance', '{{ $field }}'))" aria-describedby="workspace-error-{{ $field }}"><span id="workspace-error-{{ $field }}" class="workspace-field-error" x-text="error('appearance', '{{ $field }}')"></span></label>
                    @endforeach
                    </div></fieldset>@include('admin.products.workspace-feedback', ['formKey' => 'appearance', 'saveLabel' => 'Simpan gambar & tampilan'])</form>
                @endif
                </div>
            </section>
        @endforeach
        </div>
        <dialog x-ref="supplierDialog" class="workspace-dialog" aria-labelledby="workspace-supplier-dialog-title" x-on:cancel.prevent="closeSupplierDialog()" x-on:close="supplierDialogOpen = false">
            <div class="workspace-panel-heading"><div><h3 id="workspace-supplier-dialog-title">Tambah sumber supplier</h3><p class="workspace-muted">Pilih item katalog privat yang sesuai produk toko.</p></div><button type="button" class="workspace-button" aria-label="Tutup pemilih supplier" x-on:click="closeSupplierDialog()">Tutup</button></div>
            <div class="workspace-grid workspace-catalog-filters">
                <label>Supplier<select aria-label="Supplier" x-model="catalogSupplier" x-on:change="$nextTick(() => searchCatalog())"><option value="">Semua supplier</option><template x-for="supplier in catalogSuppliers" :key="supplier.id"><option x-bind:value="supplier.id" x-text="supplier.name + (supplier.is_active ? '' : ' · nonaktif')"></option></template></select></label>
                <label>Cari nama produk, SKU, atau supplier<input type="search" x-ref="catalogSearch" x-model="catalogQuery" x-on:input.debounce.300ms="searchCatalog()" maxlength="120" placeholder="Contoh: muse" autocomplete="off"></label>
            </div>
            <p class="workspace-muted">Estimasi per unit memakai kurs tersimpan; USDT ≈ USD 1:1. Harga dan stok dapat berubah.</p>
            <p class="workspace-muted" x-show="catalogLoading" role="status">Memuat katalog supplier…</p><p class="workspace-field-error" x-show="catalogError" x-text="catalogError" role="alert"></p><button class="workspace-button" type="button" x-show="catalogError" x-on:click="searchCatalog()">Coba muat katalog lagi</button><p class="workspace-empty" x-show="!catalogLoading && !catalogError && !catalog.length">Tidak ada item yang cocok. Ubah pencarian atau sinkronkan katalog pada halaman Supplier.</p>
            <div class="workspace-actions" x-show="!catalogLoading && !catalogError && (catalog.length || catalogPage > 1)"><span class="workspace-muted" x-text="catalogTotal + ' item · Halaman ' + catalogPage + ' / ' + catalogLastPage" role="status"></span><button type="button" class="workspace-button" x-on:click="searchCatalog(catalogPage - 1)" x-bind:disabled="catalogLoading || catalogPage <= 1">Sebelumnya</button><button type="button" class="workspace-button" x-on:click="searchCatalog(catalogPage + 1)" x-bind:disabled="catalogLoading || catalogPage >= catalogLastPage">Berikutnya</button></div>
            <form x-on:submit.prevent="attachSupplier()">
                <fieldset class="workspace-catalog"><legend class="sr-only">Item katalog supplier</legend>
                    <template x-for="item in catalog" :key="item.id"><label class="workspace-catalog-option"><input type="radio" name="catalog_item_id" x-bind:value="item.id" x-model="catalogSelection" x-bind:disabled="item.requires_input || !item.orderable || mutationBusy()"><span><strong x-text="item.supplier.name"></strong><span x-text="item.name"></span><small class="workspace-muted workspace-wrap" x-text="'SKU ' + item.external_id"></small><span x-text="'Harga supplier: ' + (item.cost?.unit ?? 'Belum tersedia') + (item.cost?.unit == null ? '' : ' ' + (item.currency || item.supplier.currency))"></span><span class="workspace-muted" x-text="'Estimasi: ' + (item.cost?.usd == null ? 'USD belum tersedia' : 'USD ' + item.cost.usd) + ' · ' + (item.cost?.implausible ? 'IDR tidak tersedia (kurs tidak wajar)' : money(item.cost?.idr))"></span><span class="workspace-warning" x-show="item.cost?.implausible">Kurs supplier tidak wajar. Perbaiki kurs sebelum menggunakan estimasi.</span><span class="workspace-warning" x-show="item.requires_input || !item.orderable">Tidak mendukung pembelian otomatis tanpa input.</span><span class="workspace-warning" x-show="item.supplier.is_fresh === false">Data supplier kedaluwarsa.</span><span class="workspace-warning" x-show="!item.supplier.is_active">Koneksi supplier nonaktif.</span></span></label></template>
                </fieldset>
                <label class="workspace-checkbox"><input type="checkbox" required x-model="equivalentConfirmed"><span>Saya memastikan paket, durasi, dan garansinya sesuai produk toko.</span></label>
                <p class="workspace-field-error" role="alert" x-text="feedback.supplier"></p><ul class="workspace-field-error" role="alert"><template x-for="(message, index) in messages('supplier')" :key="index"><li x-text="message"></li></template></ul>
                <div class="workspace-save"><button class="workspace-button" type="button" x-on:click="closeSupplierDialog()" x-bind:disabled="mutationBusy()">Batal</button><button class="workspace-button workspace-primary" type="submit" x-bind:disabled="mutationBusy() || !catalogSelection || !equivalentConfirmed || catalogLoading" x-text="saving.supplier ? 'Menambahkan…' : 'Tambahkan sumber'"></button></div>
            </form>
        </dialog>
    </div>
</x-admin-dashboard.linked-shell>
</body>
</html>

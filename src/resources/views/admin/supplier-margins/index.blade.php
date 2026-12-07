@extends('admin.supplier-margins.layout')

@section('margin-content')
    @php($drafts = collect(old('edits', []))->take(25)->filter(fn ($edit) => is_array($edit) && (is_int($edit['id'] ?? null) || is_string($edit['id'] ?? null)))->keyBy('id'))
    <p class="text-sm leading-6 text-admin-muted">Bandingkan modal 1 unit dari semua supplier yang terhubung ke produk aktif. Selisih dihitung dari harga jual reguler IDR sebelum biaya transaksi toko.</p>
    <x-admin-dashboard.card padding="compact" shadow="sm">
        <form method="GET" action="{{ route('admin.suppliers.margins.index') }}" class="grid items-end gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <div class="grid min-w-0 gap-1 text-sm font-medium">
                <label for="margin-family">Family</label>
                <x-admin-dashboard.select id="margin-family" name="family">
                    <option value="">Semua family</option>
                    @foreach($familyOptions as $family)
                        <option value="{{ $family->id }}" @selected(($filters['family'] ?? null) === $family->id)>{{ $family->name }}</option>
                    @endforeach
                </x-admin-dashboard.select>
            </div>
            <div class="grid min-w-0 gap-1 text-sm font-medium">
                <label for="margin-product">Produk</label>
                <x-admin-dashboard.select id="margin-product" name="product">
                    <option value="">Semua produk</option>
                    @foreach($productOptions as $product)
                        <option value="{{ $product->id }}" @selected(($filters['product'] ?? null) === $product->id)>{{ $product->name }}</option>
                    @endforeach
                </x-admin-dashboard.select>
            </div>
            <label class="grid gap-1 text-sm font-medium">Target untung / unit (Rp)
                <x-admin-dashboard.input name="target" type="number" min="0" max="1000000000" step="1" inputmode="numeric" :value="$filters['target']" />
            </label>
            <div class="grid min-w-0 gap-1 text-sm font-medium">
                <label for="margin-rounding">Bulatkan saran ke atas (Rp)</label>
                <x-admin-dashboard.select id="margin-rounding" name="rounding">
                    @foreach([1, 100, 500, 1000] as $step)
                        <option value="{{ $step }}" @selected($filters['rounding'] === $step)>{{ $step }}</option>
                    @endforeach
                </x-admin-dashboard.select>
            </div>
            <label class="flex min-h-11 items-center gap-2 text-sm font-medium">
                <input type="checkbox" name="action" value="1" @checked(!empty($filters['action']))>
                Perlu Tindakan
            </label>
            <x-admin-dashboard.button type="submit" variant="neutral">Terapkan filter</x-admin-dashboard.button>
        </form>
    </x-admin-dashboard.card>

    <x-admin-dashboard.card padding="compact" shadow="sm">
        <form method="POST" action="{{ route('admin.suppliers.margins.review', $query) }}" class="grid gap-4" x-data>
            @csrf
            <p class="text-sm leading-6 text-admin-muted">Modal terverifikasi diurutkan dari yang terendah. Supplier acuan mengikuti prioritas dan kelayakan pembelian. Harga dalam USDT untuk supplier non-USDT adalah estimasi berdasarkan kurs toko. Target hanya mengubah saran; minimum produk tetap berlaku. Filter Perlu Tindakan berlaku per halaman.</p>
            @php($editIndex = 0)
            <div class="grid gap-4">
                @forelse($rows as $row)
                    <article class="min-w-0 rounded-xl border border-admin-line" aria-labelledby="margin-product-{{ $row['id'] }}" @if($row['editable']) x-data="supplierMarginRow(@js($row['cost'] === null ? null : (string) $row['cost']), @js($row['suggestion'] === null ? null : (string) $row['suggestion']))" @endif>
                        <header class="flex flex-wrap justify-between gap-x-6 gap-y-2 rounded-t-xl border-b border-admin-line bg-admin-surface-muted px-4 py-3">
                            <div class="min-w-0 wrap-anywhere">
                                <h2 id="margin-product-{{ $row['id'] }}" class="font-semibold">
                                    <a href="{{ route('admin.products.workspace', $row['id']) }}?section=price" class="inline-flex min-h-11 items-center text-admin-accent-strong underline-offset-4 hover:underline">{{ $row['name'] }}</a>
                                </h2>
                                @if($row['family'] !== null)<p class="text-sm text-admin-muted">{{ $row['family'] }}</p>@endif
                            </div>
                            <dl class="text-sm">
                                <dt class="text-admin-muted">Harga jual saat ini</dt>
                                <dd class="font-semibold tabular-nums"><x-admin-dashboard.margin-amount :amount="$row['price']" /></dd>
                                <dd class="text-admin-muted tabular-nums">{{ $row['retail_usdt'] > 0 ? \App\Support\Money::usdt($row['retail_usdt']) : 'USDT belum diatur' }}</dd>
                            </dl>
                        </header>
                        <div class="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_minmax(12rem,15rem)]">
                            <section class="min-w-0" aria-label="Perbandingan supplier">
                                <h3 class="text-sm font-semibold">Supplier ({{ $row['sources']->count() }})</h3>
                                <ul class="mt-2 divide-y divide-admin-line" role="list">
                                    @foreach($row['sources'] as $source)
                                        <li class="grid min-w-0 gap-2 py-3 text-sm sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1fr)]">
                                            <div class="wrap-anywhere">
                                                <p class="font-semibold">{{ $source['name'] ?? 'Supplier tidak tersedia' }}</p>
                                                @if($loop->first && $source['cost'] !== null && $row['sources']->count() > 1)
                                                    <p class="text-xs font-semibold">Modal terendah</p>
                                                @endif
                                                @if($source['id'] === ($row['reference']['id'] ?? null))
                                                    <p class="text-xs font-medium">Supplier acuan</p>
                                                @endif
                                                @if(! $source['active'])<p class="text-xs text-admin-muted">Sumber nonaktif</p>
                                                @elseif($source['stale'])<p class="text-xs font-semibold">Perlu refresh</p>
                                                @elseif($source['cost'] !== null && ! $source['acquirable'])<p class="text-xs text-admin-muted">Belum bisa dibeli</p>
                                                @elseif($source['cost'] !== null && ! $source['eligible'])<p class="text-xs text-admin-muted">Harga belum lolos batas pembelian</p>@endif
                                            </div>
                                            <dl class="col-span-1 grid grid-cols-2 gap-2 tabular-nums sm:col-span-2">
                                                <div class="min-w-0 wrap-anywhere">
                                                    <dt class="text-xs text-admin-muted">Modal / unit</dt>
                                                    @if($source['cost'] === null)
                                                        <dd>Belum terverifikasi</dd>
                                                    @else
                                                        <dd class="font-medium"><x-admin-dashboard.margin-amount :amount="$source['cost']" /></dd>
                                                        <dd class="text-xs text-admin-muted">
                                                            @if($source['usdt'] === null) Kurs USDT belum tersedia
                                                            @else{{ $source['currency'] === 'USDT' ? '' : '≈ ' }}{{ \App\Support\Money::usdt($source['usdt']) }}
                                                            @endif
                                                        </dd>
                                                    @endif
                                                </div>
                                                <div class="min-w-0 wrap-anywhere">
                                                    <dt class="text-xs text-admin-muted">Selisih / unit</dt>
                                                    @if($source['cost'] === null)
                                                        <dd class="text-admin-muted">Belum dihitung</dd>
                                                    @else
                                                        @php($delta = $row['price'] - $source['cost'])
                                                        <dd class="font-medium"><x-admin-dashboard.margin-amount :amount="$delta" signed /></dd>
                                                        @if($delta < 0)<dd class="text-xs font-semibold">Rugi</dd>
                                                        @elseif($delta < $row['target'])<dd class="text-xs font-semibold">Di bawah target</dd>@endif
                                                    @endif
                                                </div>
                                            </dl>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                            <div class="min-w-0 border-t border-admin-line pt-3 text-sm lg:border-l lg:border-t-0 lg:pl-4 lg:pt-0">
                                <h3 class="mb-2 font-semibold">Harga jual baru (Rp)</h3>
                                <p class="mb-2 text-xs text-admin-muted">Target / unit: <x-admin-dashboard.margin-amount :amount="$row['target']" /></p>
                                @if($row['editable'])
                                    <input type="hidden" name="edits[{{ $editIndex }}][id]" value="{{ $row['id'] }}">
                                    <input type="hidden" name="edits[{{ $editIndex }}][version]" value="{{ $row['version'] }}">
                                    @php($draft = $drafts->get($row['id']))
                                    <x-admin-dashboard.input type="text" pattern="[0-9]+" maxlength="17" inputmode="numeric" name="edits[{{ $editIndex }}][price]" aria-label="Harga IDR baru untuk {{ $row['name'] }}" placeholder="Tetap {{ $row['price'] }}" :value="($draft['version'] ?? null) === $row['version'] && is_scalar($draft['price'] ?? null) ? $draft['price'] : null" x-ref="price" x-init="update()" x-on:input="update()" />
                                    @php($editIndex++)
                                    @if($row['suggestion'] !== null)
                                        <p class="mt-2 text-xs">Saran: <x-admin-dashboard.margin-amount :amount="$row['suggestion']" /></p>
                                        <button type="button" x-cloak x-on:click="apply()" class="min-h-11 text-sm font-medium text-admin-accent-strong underline">Pakai saran</button>
                                    @endif
                                    <p aria-live="polite" class="mt-1 text-xs text-admin-muted" x-text="delta"></p>
                                @elseif($row['automatic'])
                                    <p class="text-admin-muted">Harga otomatis</p>
                                @elseif($row['truncated'])
                                    <p class="text-admin-muted">Terlalu banyak mapping; edit dari produk.</p>
                                @else
                                    <p class="text-admin-muted">Atur kebijakan harga dari produk.</p>
                                @endif
                            </div>
                        </div>
                    </article>
                @empty
                    <p class="text-sm text-admin-muted">Tidak ada produk aktif yang cocok pada halaman ini. Ubah filter atau periksa halaman berikutnya jika tersedia.</p>
                @endforelse
            </div>
            @if($rows->contains('editable', true))
                <div class="flex flex-wrap items-center gap-3">
                    <x-admin-dashboard.button type="submit" variant="primary">Tinjau &amp; Simpan</x-admin-dashboard.button>
                    <p class="text-sm text-admin-muted">Simpan perubahan sebelum berpindah halaman. Harga yang dikosongkan tidak berubah.</p>
                </div>
            @endif
        </form>
        <nav class="mt-4 flex flex-wrap gap-3" aria-label="Halaman Margin Supplier">
            @if($page->previousPageUrl())
                <x-admin-dashboard.button :href="$page->previousPageUrl()" variant="neutral" size="sm">Sebelumnya</x-admin-dashboard.button>
            @endif
            @if($page->nextPageUrl())
                <x-admin-dashboard.button :href="$page->nextPageUrl()" variant="neutral" size="sm">Berikutnya</x-admin-dashboard.button>
            @endif
        </nav>
    </x-admin-dashboard.card>
@endsection

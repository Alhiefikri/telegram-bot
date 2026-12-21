<dl class="workspace-source-cost">
    <div>
        <dt>Harga supplier / unit (API)</dt>
        <dd x-text="source.cost?.unit == null ? 'Belum tersedia' : source.cost.unit + ' ' + source.cost.currency"></dd>
    </div>
    <div x-show="source.cost?.usd != null && !['USD', 'USDT'].includes(source.cost?.currency)">
        <dt>Estimasi USD / unit</dt>
        <dd x-text="'≈ ' + source.cost?.usd + ' USD'"></dd>
    </div>
    <div>
        <dt>Setara rupiah / unit</dt>
        <dd x-text="source.cost?.implausible ? 'Kurs tidak wajar' : money(source.cost?.idr)"></dd>
    </div>
    <div>
        <dt>Stok katalog supplier</dt>
        <dd x-text="source.catalog.stock ?? 'Belum tersedia'"></dd>
    </div>
</dl>
<p class="workspace-warning" x-show="source.cost?.implausible" x-cloak>Kurs atau mata uang koneksi supplier tidak sesuai. Periksa pengaturan di dashboard Supplier Reseller, lalu sinkronkan.</p>
<p class="workspace-warning" x-show="source.supplier.is_fresh === false">Data harga dan stok supplier kedaluwarsa; sinkronkan supplier.</p>

<?php

namespace App\ApiDocs;

/**
 * Bilingual integration guides shared by the storefront and Markdown reference.
 */
final class CustomerApiGuide
{
    /**
     * @return list<array{id: string, title: array{id: string, en: string}, body: array{id: string, en: string}}>
     */
    public function sections(string $origin): array
    {
        $catalogRequest = str_replace('{origin}', rtrim($origin, '/'), <<<'MD'
```bash
curl --fail-with-body --connect-timeout 5 --max-time 15 \
  --header "Authorization: Bearer ${CUSTOMER_API_KEY}" \
  '{origin}/api/v1/products?limit=5&quantity=1'
```
MD);

        $catalogPrice = <<<'MD'
```json
{
  "data": [{
    "id": "42",
    "name": "Example Product",
    "quotes": [{
      "currency": "USD",
      "eligible": true,
      "effective_unit": "2.5",
      "total": "2.5"
    }]
  }]
}
```

```javascript
const usd = product.quotes.find((quote) => quote.currency === "USD");
const unitPrice = usd?.eligible === true ? usd.effective_unit : null;
```
MD;

        return [
            $this->section('quickstart', 'Mulai cepat', 'Quickstart', <<<'MD'
**Tampilkan katalog dan harga USD.** Jalankan GET dengan `CUSTOMER_API_KEY` dari backend. GET ini tidak membuat pesanan atau mendebit saldo.
MD
                ."\n\n".$catalogRequest."\n\n".<<<'MD'
Pada setiap produk di `data[]`, pilih entri USD dari `quotes`. Contoh ini hanya menampilkan kutipan USD; respons lengkap juga berisi IDR.
MD
                ."\n\n".$catalogPrice."\n\n".<<<'MD'
- Gunakan `effective_unit` untuk harga per unit dan `total` untuk seluruh `quantity`. Simpan nominal sebagai string desimal.
- Jika `eligible: false`, tampilkan **Harga USD belum tersedia**. Harga dasar USD yang kosong atau nol tidak dapat dipakai, meskipun nominal pada respons tertulis `"0"`.
- Untuk cek satu produk, pakai `GET /api/v1/products/{id}?quantity=1&currency=USD`. `422 currency_unavailable` berarti harga dasar USD kosong atau nol.
- Halaman berikutnya: kirim `pagination.next_cursor` sebagai `cursor` dengan filter yang sama selama `pagination.has_more` bernilai `true`.
MD, <<<'MD'
**Display the catalog and USD prices.** Run this GET with `CUSTOMER_API_KEY` from your backend. This GET creates no order and debits no balance.
MD
                ."\n\n".$catalogRequest."\n\n".<<<'MD'
For each product in `data[]`, find the USD entry in `quotes`. This excerpt shows only USD; the full response also includes IDR.
MD
                ."\n\n".$catalogPrice."\n\n".<<<'MD'
- Use `effective_unit` for the unit price and `total` for the requested `quantity`. Keep money values as decimal strings.
- If `eligible: false`, display **USD price unavailable**. A missing or zero base USD price cannot be used, even if the response contains `"0"`.
- To check one product, use `GET /api/v1/products/{id}?quantity=1&currency=USD`. `422 currency_unavailable` means the base USD price is missing or zero.
- To get the next page, pass `pagination.next_cursor` as `cursor` with the same filters while `pagination.has_more` is `true`.
MD),

            $this->section('overview', 'Akses API', 'API access', <<<'MD'
Buat API key dari Store Bot. Simpan key di backend dan kirim `Authorization: Bearer <secret>` pada setiap request. Bila menerima `401`, periksa apakah key masih aktif. Request dengan header `Origin` dari browser ditolak dengan `403 backend_only`.

API ini menyediakan katalog, saldo, pesanan dan hasil pengiriman. Pengisian saldo, refund, dan pengelolaan key tidak tersedia melalui API. Saat API dinonaktifkan, semua endpoint v1 mengembalikan `503 api_maintenance`.
MD, <<<'MD'
Create an API key in the Store Bot. Keep it on your backend and send `Authorization: Bearer <secret>` with every request. On `401`, check whether the key is active. Requests with a browser `Origin` header are rejected with `403 backend_only`.

The API provides catalog, balance, orders and delivery reads. Funding, refunds and key management are outside the API. When the API is disabled, every v1 endpoint returns `503 api_maintenance`.
MD),

            $this->section('checkout', 'Checkout', 'Checkout', <<<'MD'
**`POST /api/v1/orders` mendebit saldo reseller jika berhasil.** Checkout API dibayar dari satu dompet IDR atau USD; tidak mengirim tagihan QRIS. Dompet USD didanai USDT 1:1, bukan saldo fiat.

1. Cek `GET /api/v1/balance`, lalu ambil detail produk dengan `quantity` yang akan dibeli.
2. Pilih `preference` jika perlu (`idr_only`, `usd_only`, `idr_first`, `usd_first`); jika tidak, API memakai preferensi akun. Salin `quotes[].total` sebagai string ke `expected_totals` untuk setiap mata uang yang disetujui. Pada mode `*_first`, mata uang kedua hanya bisa dipakai jika totalnya juga disetujui. Untuk mata uang pertama yang punya harga, persetujuan total wajib.
3. Simpan satu `Idempotency-Key` per pesanan bersama body yang disetujui. Kirim keduanya ke `POST /api/v1/orders` dan simpan `data.id`. Untuk `409 price_changed`, minta persetujuan lagi dari `error.quotes` sebelum mengirim body baru dengan key baru.

Harga reseller per produk, jika diatur, menggantikan tier kuantitas pada mata uang yang sama. Harga dan stok diperiksa lagi saat checkout.
MD, <<<'MD'
**A successful `POST /api/v1/orders` debits the reseller balance.** API checkout uses one IDR or USD wallet; it does not issue a QRIS invoice. The USD wallet is funded 1:1 by USDT; it is not a fiat-custody claim.

1. Read `GET /api/v1/balance`, then fetch the product detail at the purchase `quantity`.
2. Set `preference` if needed (`idr_only`, `usd_only`, `idr_first`, `usd_first`); otherwise the account preference applies. Copy `quotes[].total` as a string into `expected_totals` for each authorized currency. In `*_first` modes, the second currency requires its own authorized total. An eligible first currency also requires its total to be authorized.
3. Save one `Idempotency-Key` per order with its authorized body. Send both to `POST /api/v1/orders` and save `data.id`. On `409 price_changed`, confirm the new quote from `error.quotes` before submitting a new body with a new key.

A configured product reseller price replaces the quantity tier in that currency. Checkout rechecks price and stock.
MD),

            $this->section('idempotency', 'Retry dan timeout', 'Retries and timeouts', <<<'MD'
Jika checkout timeout atau mengembalikan `503`, hasilnya mungkin sudah tercatat. Kirim ulang body dan key yang sama, atau cek `GET /api/v1/orders`. Key baru dapat membuat pembelian kedua.

`201` berarti pesanan baru; `200` dengan `idempotent_replay: true` berarti pesanan yang sama. `409 in_progress`: tunggu `Retry-After` lalu ulangi permintaan yang sama. `409 idempotency_conflict`: key tersebut sudah dipakai untuk body lain. Rotasi API key tidak mengubah pesanan yang sudah diterima.
MD, <<<'MD'
If checkout times out or returns `503`, it may already have accepted the order. Retry with the same body and key, or check `GET /api/v1/orders`. Never retry a purchase with a new key after a timeout: that can create a second purchase.

`201` means a new order; `200` with `idempotent_replay: true` means the same order. On `409 in_progress`, wait for `Retry-After` and repeat the identical request. `409 idempotency_conflict` means that key is already tied to another body. Rotating the API key does not change accepted orders.
MD),

            $this->section('reseller-delivery', 'Stok dan pengiriman', 'Stock and delivery', <<<'MD'
**Katalog:** pakai `stock.is_available` untuk label tersedia dan `stock.quantity_available` untuk kuantitas yang diminta. `stock.available: null` pada produk manual berarti stok tidak dibatasi, bukan pengiriman instan. Contoh: `{"stock":{"available":null,"is_available":true,"quantity_available":true}}`. Jika ada `manual_support`, beri tahu pembeli: **Pengiriman mungkin diproses manual.**

**Pesanan:** `payment_status: "paid"` berarti saldo sudah didebit. Cek `GET /api/v1/orders/{id}` dan ambil `/delivery` saat `delivery.available: true`. Ikuti cursor hingga habis. `not_ready` dan `partial` bukan alasan membeli ulang. Untuk `partial`, cek lagi nanti dari halaman pertama. API tidak menyediakan webhook pengiriman.

Sebelum meneruskan ke pembeli, klaim setiap unit secara atomik dengan pasangan `(ID pesanan API, units[].id)`. Simpan klaim sebelum mengirim; jika hasil kirim tidak pasti, periksa sebelum mengirim ulang. Pantau refund di `refund.state`; `refunded` berarti refund penuh. API tidak mengembalikan Recovery Key.
MD, <<<'MD'
**Catalog:** use `stock.is_available` for the availability label and `stock.quantity_available` for the requested quantity. For a manual product, `stock.available: null` means there is no fixed stock count; it does not promise instant delivery. Example: `{"stock":{"available":null,"is_available":true,"quantity_available":true}}`. If `manual_support` is present, tell the buyer: **Delivery may be processed manually.**

**Orders:** `payment_status: "paid"` means the balance was debited. Read `GET /api/v1/orders/{id}` and fetch `/delivery` when `delivery.available: true`. Follow the cursor until done. `not_ready` and `partial` are not reasons to buy again. For `partial`, check again later from the first page; the API does not provide delivery webhooks.

Before forwarding to the buyer, atomically claim each unit by `(API order ID, units[].id)`. Commit the claim before sending; only the worker that acquired it can send. If delivery is uncertain, do not automatically take over the claim or resend; reconcile first. Use `refund.state` to track refunds; `refunded` means fully refunded. The API does not return a Recovery Key.
MD),

            $this->section('errors', 'Penanganan error', 'Handling errors', <<<'MD'
Baca `error.code` untuk menentukan tindakan, bukan teks `error.message`. Saat menghubungi dukungan, sertakan `X-Request-ID`. Jangan sertakan API key atau kredensial hasil pembelian.
MD, <<<'MD'
Use `error.code` to decide what to do, rather than parsing `error.message`. Include `X-Request-ID` when contacting support. Keep API keys and delivered credentials out of reports.
MD),

            $this->section('limits', 'Batas permintaan', 'Rate limit handling', <<<'MD'
Batas di bawah berlaku bersamaan. Jika mendapat `429`, tunggu sesuai `Retry-After` sebelum mencoba lagi.
MD, <<<'MD'
The limits below apply together. On `429`, wait for `Retry-After` before retrying.
MD),
        ];
    }

    /**
     * @return array{id: string, title: array{id: string, en: string}, body: array{id: string, en: string}}
     */
    private function section(string $id, string $idTitle, string $enTitle, string $idBody, string $enBody): array
    {
        return [
            'id' => $id,
            'title' => ['id' => $idTitle, 'en' => $enTitle],
            'body' => ['id' => trim($idBody), 'en' => trim($enBody)],
        ];
    }
}

# Audit production: recovery outbound Telegram

## Target dan cakupan

- Target: `alhiefikri@43.134.177.28:2468`, hostname `VM-0-7-ubuntu`; SSH berhasil.
- Observasi: 3 Desember 2026, sekitar 22:04–22:09 WIB. Analisis log harian mencakup awal hari sampai 22:08 WIB.
- Checkout production: `c4eddc24`; image aplikasi yang berjalan: `sha256:dac569406a8da1f165ae9fbf339a66d7459ea0e0dd69b015d9075bb28d06fded`.
- SHA-256 source di container cocok dengan source lokal untuk recovery command, recovery service, stage runner, dan alert service.
- Audit production read-only: tidak ada restart, deploy, perubahan data, recovery manual, atau pemanggilan API Telegram. Tidak menjalankan atau menginspeksi CI/CD. Perubahan repository hanya laporan ini.

## Kesimpulan

Kegagalan recovery memang nyata: query PostgreSQL pada stage `recover_expired_leases` berulang kali melewati statement timeout. Pesan `[SELESAI]` berarti episode alert ditutup, bukan bukti semua stage selesai atau kondisi sudah stabil. Ada logic yang memperparah beban dan membuat status terlihat pulih terlalu cepat.

Tidak ada bukti dari pemeriksaan ini bahwa API Telegram sedang down. Tidak ada pengukuran end-to-end pengiriman pelanggan atau pemeriksaan transaksi keuangan.

## Bukti frekuensi

Dihitung dari event `runtime.command_finished` untuk `telegram:recover-outbound` pada log harian yang terbaca:

| Hasil child recovery | Jumlah |
| --- | ---: |
| Total selesai | 1.334 |
| Exit 0 | 1.136 |
| Exit 1 | 169 |
| Exit 124 | 29 |
| Exit 0 dengan stage masih ditunda, bagian dari exit 0 | 670 |

Log stage sampai sekitar 22:06 WIB mencatat 168 kegagalan `recover_expired_leases`, semuanya `Illuminate\Database\QueryException` dengan SQLSTATE `57014`. Ada masing-masing satu kegagalan projection receipt dan admin broadcast. Jumlah kegagalan stage tidak identik dengan jumlah child gagal.

## Temuan

### 1. High: query unknown-lease projection berulang kali timeout

**Keyakinan: tinggi untuk penyebab langsung exit 1; penyebab execution plan belum terverifikasi.**

Log PostgreSQL yang dibatasi 4.000 baris/45 menit memuat 28 statement timeout dengan query shape yang sama:

```sql
SELECT * FROM telegram_outbound_effects
WHERE state = $1 AND last_error_code = $2
  AND (unknown_at IS NULL OR unknown_at <= $3)
  AND effect_type IN ($4, $5, $6, $7, $8)
  AND id > $9
ORDER BY id ASC LIMIT 25;
```

Pemilik query: `src/app/Services/Telegram/TelegramOutboundEffectRecovery.php:102-120`. Ini query projection effect `unknown` dengan `last_error_code=lease_expired`, bukan semata query menemukan lease `sending` yang kedaluwarsa.

Statement timeout disetel 10 detik oleh `src/app/Console/Commands/RecoverTelegramOutboundEffects.php:79-80`. Exception dicatat oleh stage runner dan menghasilkan exit 1 (`:535-542`).

Cursor halaman baru diperbarui setelah SELECT berhasil (`src/app/Services/Telegram/TelegramOutboundRecoveryPage.php:80-92`); timeout meninggalkan cursor yang sama. Saat facet ini dikunjungi lagi, recovery mengulang pembacaan rentang yang sama. LIMIT membatasi hasil, bukan biaya pencarian baris.

**Dampak:** recovery facet tersebut tertunda dan menghabiskan waktu database berulang. [INFERENCE] Kesesuaian indeks/predicate dan distribusi baris merupakan kandidat perbaikan; indeks aktual dan execution plan production belum diperiksa.

### 2. High: satu partial success langsung menutup episode

**Keyakinan: tinggi, terkonfirmasi source dan log.**

- Dua child gagal berturut-turut membuka alert; satu exit 0 mereset counter dan menutup episode (`TelegramOutboundRecoveryFailureTracker.php:14,23-34`; `RunTelegramOutboundRecoveryWorker.php:53-65`).
- Stage runner boleh menunda sisa stage saat budget habis tanpa mencatat failure (`TelegramOutboundRecoveryStageRunner.php:35,50-57`). Command tetap exit 0 bila stage yang dicoba tidak gagal (`RecoverTelegramOutboundEffects.php:523-551`).
- Log 21:40–21:58 WIB menunjukkan 19 kegagalan berturut-turut. Pukul 21:59:11 exit 0 meskipun 14 stage ditunda. Pukul 22:00–22:02 gagal lagi; pukul 22:03 kembali exit 0 dengan tiga stage ditunda.

Ini menjelaskan pola gagal → selesai → gagal. Keberhasilan 21:59 tidak membuktikan lease recovery dilewati: urutan stage menunjukkan facet itu termasuk bagian yang sempat dijalankan. Yang tidak terbukti adalah seluruh recovery selesai dan sehat berkelanjutan.

Wording memperkeruh arti: penyelesaian mempertahankan summary kegagalan lama lalu menambahkan `[SELESAI] Kondisi pulih:` (`BalanceOperationsAlertService.php:260-269,787-789`). Jadi teks pengguna adalah pemberitahuan penutupan episode yang mengutip kegagalan sebelumnya, bukan error baru.

### 3. High: kapasitas disk sempit dan host mengalami tekanan I/O

**Keyakinan: tinggi untuk kondisi saat observasi; kontribusi relatif terhadap timeout belum terukur.**

- Filesystem `/`: 97% terpakai, tersisa sekitar 1,5 GB; inode 17% terpakai.
- RAM total 1,9 GiB; available sekitar 738 MiB pada snapshot awal; swap terpakai sekitar 782 MiB.
- Sampel `vmstat 1 5` sekitar 22:08 WIB menunjukkan swap aktif dan iowait 5–32% pada empat interval setelah baris rata-rata sejak boot.
- PSI I/O saat itu: `some avg60=27.45`, `full avg60=20.23`; PSI memory `some avg60=3.83`, `full avg60=1.67`.

**Dampak:** latensi query bersaing dengan I/O dan paging. Disk hampir penuh juga berisiko mengganggu penulisan PostgreSQL/log. Belum ditemukan bukti `No space left` dalam log database yang disaring; jangan menyebut disk sudah penuh atau menjadikannya satu-satunya akar masalah.

### 4. Medium: query monitoring sendiri mahal

**Keyakinan: tinggi untuk biaya query; hubungan kausal dengan setiap timeout belum terbukti.**

`BalanceOperationsAlertService.php:623-630` mengambil effect pending/failed tertua pada enam family, lalu menjalankan COUNT terpisah. Evaluator dijadwalkan setiap lima menit (`src/routes/console.php:41-44`).

Dalam sampel PostgreSQL yang sama, masing-masing query terlihat sembilan kali. Akumulasi durasi keduanya sekitar 349 detik; masing-masing mencapai sekitar 20 detik per eksekusi. Angka ini adalah penjumlahan durasi statement, bukan persentase CPU atau waktu blocking aplikasi.

**Dampak:** mekanisme monitoring menambah pekerjaan database yang sudah tertekan. [INFERENCE] Ini dapat memperburuk contention, tetapi audit tidak mengisolasi kontribusinya terhadap recovery timeout.

### 5. Medium: projection unknown dapat dikerjakan ulang tanpa perubahan

**Keyakinan: tinggi untuk perilaku kode; volume pengulangan aktual belum dihitung.**

Query unknown-lease tidak memeriksa apakah projection masih stale (`TelegramOutboundEffectRecovery.php:106-120`). Untuk stock, handler memperbarui projection lalu menghitung ulang agregat movement (`StockNotificationDeliveryPipeline.php:415-429,767-778,833-872`). Effect tetap `unknown/lease_expired`, sehingga masih eligible pada putaran berikutnya.

Satu halaman dapat mengulang agregat movement yang sama untuk beberapa recipient. Log database juga memperlihatkan 154 COUNT effect stock dengan shape agregat terkait, total sekitar 90 detik, maksimum sekitar 1,5 detik. Log tidak cukup untuk mengatribusikan seluruh COUNT itu hanya kepada recovery unknown.

**Dampak:** pekerjaan projection yang sudah sinkron dapat terus mengonsumsi database. Ini bukan alasan mengirim ulang pesan unknown; outcome ambigu tetap memerlukan review.

## Sinyal sehat dan batas interpretasi

- Enam container berstatus healthy saat snapshot; tidak ada systemd unit failed yang terlihat.
- Inspect app, scheduler, recovery dan PostgreSQL: `OOMKilled=false`, `RestartCount=0`. Ini bukan bukti tidak pernah ada OOM historis atau restart manual.
- Peak RSS child recovery yang tercatat sekitar 94 MiB, di bawah limit container 384 MiB.
- Heartbeat recovery terbaca `2026-12-03T22:07:09+07:00`. Healthcheck heartbeat dapat tetap hijau karena partial success, jadi tidak membantah temuan di atas.

## Batas cakupan

- Tidak membaca secrets/ENV, menjalankan `docker exec`, atau mengakses database langsung; indeks live, EXPLAIN, ukuran tabel, dan jumlah backlog aktual belum diverifikasi.
- Akses langsung host ke volume log ditolak. Log dibaca melalui archive stream `docker cp` ke stdout dan difilter; tidak menulis ke container.
- Journal system/kernel tidak dapat dilihat penuh oleh akun ini. Tidak memakai sudo.
- Label revision pada image kosong; identitas checkout dan kesamaan empat source utama diverifikasi terpisah, bukan diasumsikan dari tag image.
- Tidak membuktikan kehilangan pesan, kegagalan order, atau perubahan saldo dari alert ini.

## Rekomendasi, belum dieksekusi

1. Verifikasi execution plan dan indeks aktual untuk query unknown-lease, oldest/count monitoring, serta projection stock dengan akses read-only terpisah. Sesuaikan indeks/predicate berdasarkan plan; jangan langsung menaikkan timeout.
2. Hindari rekonsiliasi projection yang sudah sinkron, dan gabungkan refresh agregat stock per movement, bukan per recipient.
3. Pisahkan hasil `partial/deferred` dari bukti recovery sehat. Tutup episode setelah stage yang gagal terbukti pulih dan ada cakupan recovery memadai; tambahkan stabilisasi agar satu keberhasilan sementara tidak langsung menyatakan pulih total.
4. Kurangi biaya evaluator backlog; perbaiki pesan penyelesaian agar menyebut insiden sebelumnya secara jelas.
5. Petakan pemakai disk sebelum cleanup apa pun dan evaluasi kapasitas RAM/I/O dari sampel lebih panjang. Penghapusan data/log dan perubahan resource membutuhkan persetujuan terpisah.

Jangan reset ledger, flush Redis, menghapus effect unknown, atau resend massal sebagai cara menghilangkan alert.

## Perbaikan repository dan verifikasi

Perbaikan kode selesai setelah audit; belum dideploy ke production.

- Recovery membaca kandidat unknown/lease-expired melalui partial index kecil,
  memeriksa due time dan projection setelah LIMIT, lalu mengunci ulang state
  ledger sebelum repair. Stock hanya diperbarui ketika projection berbeda,
  dengan satu refresh agregat per movement yang berubah. Cursor baru diakui
  setelah processing dan transaksi selesai.
- Child membedakan complete coverage, partial progress, dan no progress.
  Coverage terkumpul lintas invocation yang bersih; kegagalan/interupsi
  membatalkannya. Partial progress hanya memperbarui liveness, sedangkan
  penutupan episode membutuhkan dua healthy coverage passes.
- Monitoring memakai partial covering index dan merge kandidat tertua per
  family. Count tetap exact. Perubahan umur saja tidak mengirim alert baru;
  pesan penutupan runtime tidak lagi mengutip kegagalan sebagai kondisi pulih.
- Caller shell contract-migration menangani exit partial tanpa melewati strict
  ledger-safety gate.

Verifikasi lokal:

| Pemeriksaan | Hasil |
| --- | --- |
| Unit stage coverage/failure tracker | 23 lulus |
| Feature SQLite terarah | 133 lulus; 3 pemeriksaan khusus PostgreSQL dilewati |
| PostgreSQL projection, cursor, timeout isolation, monitoring | 31 lulus |
| Shell release-script scenarios dengan command stub lokal | 33 lulus |

Kegagalan fixture awal diperbaiki: deteksi alias COUNT yang dikutip, teardown
migration SQLite, dan pemanggilan stock repair dengan koleksi kosong.
File regression terkait dijalankan ulang setelah koreksi.

Smoke PostgreSQL 16 memakai database/container disposable, dengan 300.000
terminal history, 100.000 unknown unrelated, 25 unknown expired, dan 60.000
effect backlog yang dimonitor. Query ditangkap dari service aktual:

| Query setelah perbaikan | EXPLAIN ANALYZE lokal, ms | Index |
| --- | ---: | --- |
| Kandidat unknown lease projection | 0,071 | expired_projection_idx |
| Kandidat backlog tertua | 0,199 | balance_backlog_idx |
| Exact backlog count | 11,592 | balance_backlog_idx |

Nama index pada tabel disingkat; keduanya memiliki prefix
`telegram_outbound_effects_`. Ini pengukuran satu run pada fixture sintetis,
bukan latensi production atau jaminan bebas timeout di host yang tertekan.
Tidak menjalankan CI/CD, restart production, cleanup disk, atau resend.
Risiko kapasitas disk/RAM/I/O tetap memerlukan penanganan server terpisah.

## Prasyarat keamanan release

CI untuk commit recovery pertama berhenti pada advisory
[CVE-2026-142611](https://github.com/advisories/GHSA-cq3g-fj94-c8p3),
validation bypass pada array key kosong. Lock Laravel dinaikkan dari 13.40.0
ke versi perbaikan minimum 13.43.0; tidak ada dependency lain yang dinaikkan
dan audit keamanan tetap aktif.

# PROGRESS

Terakhir diperbarui: 2026-12-01
Fase saat ini: **Sprint 4 SELESAI (6/6) — bagan akun + jurnal otomatis, kas & bank, biaya operasional, penutupan periode, dan laporan keuangan selesai dan terverifikasi runtime (0.6.0); C-11 DITUTUP. Total 28/46 butir (61%). 9 permintaan baru Owner (30 Nov 2026) disebar ke Sprint 0–7 di §2 — 2 diimplementasi (jatuh tempo 14 hari, kategori warna ketebalan), 7 masih menunggu keputusan/data Owner/Naufal**

Legenda: `[x]` selesai, `[~]` sedang dikerjakan, `[ ]` belum mulai, `[!]` terblokir

---

## 1. Ringkasan Status

| Area | Status |
|---|---|
| SRS v0.1 | Selesai (draft, menunggu jawaban klien) |
| Desain arsitektur gabungan | Selesai (usulan) |
| Kode | Sprint 0 (Core), Sprint 1 (Inventory), Sprint 2 (Sales/POS), Sprint 3 (Purchasing), Sprint 4 (Pembukuan) Selesai — 28/46 butir (61%) |
| Klien: jawaban pertanyaan terbuka | Menunggu |
| Permintaan baru 2026-11-30 | 9 butir disebar ke Sprint 0–7 (lihat §2); 2 diimplementasi — jatuh tempo piutang 30 → 14 hari (0.5.2), kategori warna ketebalan (0.5.3); 7 masih menunggu keputusan/data Owner/Naufal |

## 2. Rencana Sprint

### Sprint 0 - Core
- [x] Bootstrap plugin dan sistem migrasi tabel
- [x] Peran dan capability (Owner, Admin, Kasir, Gudang, Keuangan, Karyawan)
- [x] Audit log (append-only)
- [x] Penomoran dokumen (resmi, non-resmi, PO, dll.) tanpa celah dan aman dari race condition
- [x] Halaman pengaturan (profil toko, zona waktu, mata uang)
- [ ] Ikon dashboard per peran: kasir, 2 marketing, Super Admin, katalog produk (permintaan 2026-11-30) — dashboard menampilkan ikon/jalan pintas untuk kasir, 2 orang marketing, Super Admin, dan katalog produk. Peran Marketing belum ada di sistem (saat ini: `sb_owner`, `sb_admin`, `sb_cashier`, `sb_warehouse`, `sb_finance`, `sb_employee`) — perlu diputuskan apakah dibuat role baru `sb_marketing` atau memakai role yang ada. Terkait data 6 karyawan (Sprint 5).

### Sprint 1 - Inventory dan master data
- [x] Barang, kategori, satuan dan konversi
- [x] Harga bertingkat (eceran, grosir, proyek)
- [x] Gudang dan kartu stok (sb_stock_moves)
- [x] Impor Excel/CSV dengan validasi
- [x] Stock opname dengan persetujuan
- [x] Kategori warna berdasarkan ketebalan bahan (permintaan 2026-11-30) — DIIMPLEMENTASI 30 Nov 2026 (0.5.3): pemetaan resmi Owner — 0.8 mm kuning (#FACC15), 1 mm merah (#EF4444), 1.2 mm biru (#3B82F6), 1.6 mm oranye (#F97316), 2 mm putih (#FFFFFF). `Migration_007` tambah kolom `thickness_mm` DECIMAL(4,1) NULL di `wp_sb_products`; `ThicknessColorService` normalisasi input berantakan ('1,2 mm', '1,5MM', '0,8mm') dan kembalikan nama + hex; `ProductRepository` validasi (≥ 0, tolak negatif/non-angka) + sertakan `thickness_color`/`thickness_color_hex`; kolom Ketebalan + lencana warna di daftar produk admin dan kartu produk POS (lencana putih ber-border supaya terlihat). Ketebalan tak terpetakan (1.5, 3, 4 mm di data nyata) tampil tanpa warna — lihat pertanyaan terbuka §4.

### Sprint 2 - Sales, POS, Invoice
- [x] Pelanggan dan supplier
- [x] Penjualan dan pembatalan (void) dengan pembalikan mutasi stok otomatis
- [x] Layar kasir (POS) Admin & Frontend Shortcode `[sb_pos]`, shift kasir buka/tutup, modal awal & akhir
- [x] Halaman utama toko (`/pos/` & root `/`) otomatis terhubung ke antarmuka terminal POS Kasir responsif
- [x] Invoice resmi dan nota non-resmi, cetak thermal struk & PDF browser-ready (Rp0) — invoice resmi DISELARASKAN ke format FKP standar 1 Des 2026 (0.6.1, lihat §3/§6)
- [x] Pembayaran tunai/transfer/tempo, alokasi pembayaran, dan tracking status lunas/sebagian
- [ ] Surat jalan dan surat pre order; semua surat tercantum logo (permintaan 2026-11-30) — jenis dokumen baru: surat jalan dan surat pre order, masing-masing dengan penomoran sendiri (SOUL: penomoran per jenis dokumen). Semua surat (surat jalan, surat pre order, invoice resmi, nota non-resmi) tercantum logo toko. File logo belum ada di repo — menunggu dari Owner.
- [ ] Surat ditandatangani oleh kasir yang menerbitkan (permintaan 2026-11-30) — nama kasir tercetak di surat. Bentuk tanda tangan (nama tercetak saja vs gambar tanda tangan) menunggu konfirmasi Owner.
- [ ] Harga di kasir bisa diedit Super Admin (permintaan 2026-11-30) — harga di terminal POS dapat diubah, tapi HANYA oleh Super Admin; kasir biasa tidak boleh mengubah harga. Super Admin diasumsikan = role `sb_owner` — perlu konfirmasi Owner. Implementasi memakai capability check di POS.
- [ ] Diskon untuk customer tertentu (permintaan 2026-11-30) — pelanggan tertentu mendapat diskon (di luar harga bertingkat eceran/grosir/proyek yang sudah ada). Butuh diputuskan: diskon berupa persen atau nominal, disimpan di mana (di master pelanggan? per produk?), siapa yang boleh mengatur (Super Admin?), dan apakah diskon digabung dengan harga bertingkat atau menggantikannya.

### Sprint 3 - Pembelian, hutang, piutang
- [x] PO dan penerimaan barang
- [x] Hutang usaha dasar tercatat (grand_total − paid_amount; paid_amount tetap 0)
- [x] Pembayaran hutang usaha (selesai di Sprint 4 — lihat Sprint 4)
- [x] Piutang (umur piutang) — laporan umur piutang (ReceivablesAgingService + 5 tes); jatuh tempo kini 14 hari (diimplementasi 30 Nov 2026, lihat butir di bawah)
- [x] Jatuh tempo piutang diubah 30 hari → 14 hari (permintaan 2026-11-30) — diimplementasi 30 Nov 2026: `ReceivablesAgingService::DUE_DAYS` 30 → 14, tanggal seed dan ekspektasi bucket di `ReceivablesAgingTest` disesuaikan (tiap bucket tetap terwakili), suite 103/103 lulus dengan assert() aktif.
- [ ] Data 6 vendor (permintaan 2026-11-30) — vendor = supplier. Data dummy saat ini 4 supplier; ditambah jadi 6. Sumber data belum ditentukan — menunggu data dari Owner (nama, kontak, syarat pembayaran).

### Sprint 4 - Pembukuan
- [x] Pembayaran hutang usaha (AP payment): SupplierPaymentService + Migration_005 (tabel sb_supplier_payments, sequence BYR-SB/), 14 tes baru
- [x] Admin UI Purchasing: Daftar PO (filter status), Detail PO (baris barang, tanda terima, riwayat pembayaran, formulir catat pembayaran), Daftar Tanda Terima, Daftar Pembayaran Hutang
- [x] Bagan akun dan jurnal otomatis — DIIMPLEMENTASI 1 Des 2026 (0.6.0): `Migration_008` (sb_accounts/sb_journals/sb_journal_lines, sequence JUR-SB/) + COA standar 14 akun (draf, bisa diubah Owner) + `JournalService` (validasi balance, idempoten per dokumen sumber, reversal menaut jurnal asal). Jurnal otomatis: pembayaran hutang (Dr Hutang/Cr Kas|Bank), penjualan terbit (Dr Piutang/Cr Penjualan), pembayaran penjualan (Dr Kas|Bank/Cr Piutang), penerimaan barang (Dr Persediaan/Cr Hutang), void = jurnal pembalik. Jurnal HPP SENGAJA belum dibuat — menunggu keputusan costing C-07 (lihat §4/§5).
- [x] Kas dan bank, biaya operasional — DIIMPLEMENTASI 1 Des 2026 (0.6.0): saldo Kas/Bank DITURUNKAN dari baris jurnal (`CashBankService`), bukan pengurang manual — ini menutup C-11. Biaya operasional dicatat sebagai jurnal manual (Dr Beban/Cr Kas|Bank, ref_type manual_expense) lewat form di halaman Kas & Bank (capability sb_manage_journal).
- [x] Penutupan periode — DIIMPLEMENTASI 1 Des 2026 (0.6.0): `Migration_009` (sb_period_closes) + `PeriodService`: jurnal bertanggal ≤ tanggal tutup ditolak di JournalService (operasi sumber ikut rollback); penutupan membuat jurnal penutup (pendapatan + beban → Laba Ditahan) dan mengunci periode; form tutup periode di halaman Laporan (capability sb_close_period).
- [x] Laporan: laba rugi, neraca, arus kas, buku besar — DIIMPLEMENTASI 1 Des 2026 (0.6.0): `ReportService` (semua angka dari baris jurnal saja) + halaman admin Bagan Akun, Jurnal (daftar + detail), Kas & Bank, Laporan di bawah menu Sagara Baja. Neraca menyertakan laba periode berjalan agar selalu balance; peringatan tampil bila tidak balance.

### Sprint 5 - Karyawan dan absensi
- [!] Masukkan 6 data karyawan (permintaan 2026-11-30) — TERBLOKIR: data ada di Naufal, belum dikirim. Setelah data diterima, dimasukkan sebagai master karyawan (nama, peran, kontak) dan dipakai untuk ikon dashboard/role (Sprint 0).
- [ ] Data karyawan, dokumen, riwayat
- [ ] Absen HP/QR, shift, izin, cuti
- [ ] Rekap absensi bulanan

### Sprint 6 - Lembur dan penggajian
- [ ] Pengajuan dan persetujuan lembur
- [ ] Komponen gaji, potongan, kasbon
- [ ] Proses gaji (pratinjau, kunci), slip gaji PDF
- [ ] Jurnal penggajian

### Sprint 7 - UAT dan go-live
- [ ] Uji penerimaan dengan data nyata
- [ ] Pelatihan pengguna
- [ ] Paralel run dengan cara lama
- [ ] Go-live dan masa garansi

## 3. Log Keputusan

| Tanggal | Keputusan | Alasan |
|---|---|---|
| 2026-11-24 | Plugin kustom modular, tabel sendiri, tanpa WooCommerce | Toko fisik, perlu invoice ganda dan penggajian yang tidak ada di plugin siap pakai |
| 2026-11-24 | Referensi GitHub hanya untuk konsep, kode tidak disalin | Hindari masalah lisensi dan utang teknis |
| 2026-11-24 | Modul kasir masuk Fase 1 | Kasir adalah pintu transaksi harian |
| 2026-11-24 | Modul LMS tidak dimasukkan | Di luar kebutuhan |
| 2026-11-24 | Invoice non-resmi tetap tercatat di sistem | Mencegah penjualan nyata keluar dari pembukuan |
| 2026-11-24 | Core arsitektur Sprint 0 selesai dengan unit test mandiri | Memastikan audit log, sequence number berurutan/lock-safe, hak akses, dan pengaturan toko lolos pengujian tanpa dependensi sebelum modul inventory |
| 2026-11-24 | WordPress local runtime ditautkan via junction di Laragon (`C:\laragon\www\sagara-baja`) | Memungkinkan testing runtime WordPress nyata tanpa mencemari repo plugin dengan source core WordPress |
| 2026-11-24 | Data dummy material bangunan toko besi & baja (8 SKU representatif) | Permintaan owner menggunakan dummy data dulu untuk kategori material besi, baja ringan, semen, pasir, spandek, triplek |
| 2026-11-24 | Harga bertingkat (eceran, grosir, proyek) dan modal disimpan integer murni | Memenuhi aturan SOUL.md: tidak menggunakan float untuk nilai moneter |
| 2026-11-24 | Row lock `FOR UPDATE` dan penolakan stok minus default pada mutasi stok | Memastikan integritas saldo fisik vs kartu stok (`sb_stock_moves`) dan mencegah race condition saat multi-kasir |
| 2026-11-25 | Status PKP toko diset non-PKP saat ini (PPN 0 Rupiah di skema) | Menyesuaikan status riil toko dengan tetap menyediakan field `tax_amount` di database agar siap saat beralih PKP tanpa migrasi |
| 2026-11-25 | Format dokumen cetak (Invoice & Nota) menggunakan HTML/CSS Print Responsive murni (Rp0) | Menghindari dependensi library binary eksternal seperti dompdf/mpdf/wkhtmltopdf demi performa ringan dan ketaatan prinsip Rp0 |
| 2026-11-25 | Pengurangan stok dipicu saat penjualan berubah dari draft ke 'terbit' | Mencegah hold / keranjang belanja mengunci stok fisik yang belum disepakati pembeli |
| 2026-11-25 | Sprint 3: PO tidak mengubah stok; stok hanya bertambah saat penerimaan barang via StockService | Mencegah stok tercatat sebelum barang benar-benar diterima; satu sumber kebenaran stok tetap kartu stok |
| 2026-11-25 | Sequence 'purchase_order' (PO-SB/) sudah ada sejak Migration_001 — dipakai langsung; sequence baru 'goods_receipt' (GR-SB/) di-seed di Migration_004 | Nomor PO dan nomor tanda terima tidak boleh berbagi urutan (SOUL 4.4) |
| 2026-11-25 | Hutang usaha = grand_total − paid_amount, paid_amount tetap 0 di Sprint 3; TIDAK ada pembayaran hutang di Sprint 3 | Pembayaran hutang butuh jurnal/kas — itu Sprint 4 (Accounting). PO hanya mencatat hutang saat barang diterima |
| 2026-11-25 | Kolom `cancel_reason` ditambahkan ke sb_purchase_orders (tidak ada di spek awal) | Alasan batal wajib diisi (SOUL: koreksi beralasan); tanpa kolom ini alasan tidak punya tempat tersimpan |
| 2026-11-25 | Admin UI Purchasing TIDAK dibuat di Sprint 3 | SalesAdmin/InventoryAdmin besar dan butuh nonce + capability per aksi; UI setengah jadi dilarang SOUL 3. Service + migrasi + tes adalah deliverable; UI menyusul saat dibutuhkan |
| 2026-11-25 | Migrator menemukan migrasi lewat glob `core/Database/Migrations/*.php` (urut nama file) — tidak ada daftar migrasi yang diedit | Migration_004 terdaftar otomatis karena namanya urut setelah Migration_003 |
| 2026-11-27 | Sequence baru 'supplier_payment' prefix BYR-SB/ (Migration_005) — urutan sendiri, tidak berbagi dengan PO (PO-SB/) atau tanda terima (GR-SB/) | SOUL 4.4: penomoran per jenis dokumen |
| 2026-11-27 | PO TIDAK punya status 'lunas' — lunas diturunkan dari paid_amount == grand_total | State machine PO di Migration_004 tidak punya status lunas; menambah status baru akan mengubah mesin status Sprint 3. Status bayar (belum_bayar/sebagian/lunas) dihitung di service, bukan disimpan di PO |
| 2026-11-27 | Pembayaran hutang hanya metode tunai/transfer; pencatatan butuh capability sb_manage_purchasing (Admin/Owner) — peran Keuangan (sb_finance) hanya bisa melihat (sb_view_purchasing) | Sesuai lingkup slice + pemetaan peran yang sudah ada di Roles.php. Bila Owner ingin Keuangan bisa mencatat pembayaran, itu perubahan peran, bukan kode |
| 2026-11-27 | Slice AP payment TIDAK membuat jurnal dan TIDAK menggerakkan kas/bank — yang tercatat hanya baris sb_supplier_payments + paid_amount di PO | Bagan akun + jurnal + kas/bank adalah sisa Sprint 4. Pembayaran tercatat tapi saldo kas belum berkurang sampai jurnal dibuat — jangan anggap laporan kas sudah benar |
| 2026-11-27 | Migration_004 jalan ulang secara idempotent saat reaktivasi di runtime yang di-rebuild (schema_versions ter-reset oleh impor dump lama) — CREATE TABLE IF NOT EXISTS + seed-jika-belum-ada | Dump di repo diambil sebelum Sprint 3, jadi impor dump menimpa schema_versions dan document_sequences ke kondisi pra-Sprint 3; reaktivasi memperbaiki keduanya tanpa merusak data |
| 2026-11-26 | Jatuh tempo piutang = sale_date + 30 hari (asumsi sementara; kolom jatuh tempo belum ada di sb_sales) | Asumsi dicatat, bukan ditebak diam-diam (SOUL 1.2). Service + tes umur piutang selesai dan lulus 77 tes |
| 2026-11-30 | Jatuh tempo piutang DIUBAH 30 hari → 14 hari (2 minggu), permintaan Owner | Kebijakan toko. Diimplementasi 30 Nov 2026 (`ReceivablesAgingService::DUE_DAYS` = 14 + penyesuaian tes, suite 103/103 lulus) |
| 2026-11-30 | Pemetaan warna ketebalan bahan: 0.8 kuning, 1 merah, 1.2 biru, 1.6 oranye, 2 putih | Pemetaan resmi Owner (pesan 30 Nov 2026). Diimplementasi 30 Nov 2026 (`Migration_007` + `ThicknessColorService` + lencana di admin/POS, suite 113/113 lulus). Ketebalan 1.5/3/4 mm belum diputuskan warnanya — tampil tanpa warna |
| 2026-11-30 | Surat jalan & surat pre order diterbitkan dengan penomoran sendiri; semua surat tercantum logo toko | Kebutuhan dokumen toko; file logo belum ada — menunggu dari Owner |
| 2026-11-30 | Surat ditandatangani oleh kasir yang menerbitkan | Penanggung jawab dokumen adalah kasir; bentuk tanda tangan (nama tercetak vs gambar) menunggu konfirmasi |
| 2026-11-30 | Harga di kasir hanya boleh diedit Super Admin (diasumsikan = role `sb_owner`, perlu konfirmasi) | Kasir tidak boleh mengubah harga sendiri; perubahan harga harus lewat capability check |
| 2026-12-01 | Bagan akun standar 14 akun (kode 4 digit per jenis) dipakai sebagai DRAF awal; Owner/akuntan boleh mengubah kode/nama/akun tambahan nanti | Sprint 4 butuh COA untuk jurnal otomatis; menunggu COA final dari akuntan akan memblokir seluruh pembukuan. Pemetaan jurnal memakai kode akun, bukan ID, agar perubahan nama aman |
| 2026-12-01 | Jurnal otomatis diposting di dalam transaksi sumber yang sama; kegagalan jurnal menggagalkan (rollback) operasi sumber | Pembukuan tidak boleh diam-diam tertinggal dari transaksi (akar C-11). Jurnal idempoten per (ref_type, ref_id) dokumen sumber — replay C-13 tidak menggandakan jurnal |
| 2026-12-01 | Pemetaan metode bayar ke akun kas: tunai → Kas (1101); transfer dan QRIS → Bank (1102); metode 'kasbon' TIDAK membuat jurnal pembayaran | QRIS diselesaikan (settlement) ke rekening bank, bukan laci kas. Kasbon bukan penerimaan kas — piutang tetap tercatat dari jurnal penerbitan penjualan sampai pembayaran nyata (tunai/transfer/QRIS) diterima |
| 2026-12-01 | Saldo kas/bank selalu DITURUNKAN dari baris jurnal akun Kas/Bank; tidak ada kolom saldo/pengurang manual (menutup C-11) | Satu sumber kebenaran: jurnal. Pengurang manual terpisah adalah persis cacat C-11 (bayar tercatat, kas tidak bergerak) |
| 2026-12-01 | Penutupan periode mengunci berdasarkan tanggal jurnal: jurnal bertanggal ≤ period_end yang sudah ditutup ditolak di JournalService; jurnal penutup (ref_type period_close) dikecualikan | Jurnal penutup memang bertanggal period_end. Penolakan di titik bersama post()/reverse() membuat semua jalur (otomatis, manual, reversal) terkunci sekaligus |
| 2026-12-01 | Jurnal HPP (Dr HPP / Cr Persediaan saat penjualan) TIDAK dibuat di 0.6.0 | Nilai persediaan keluar butuh metode costing (rata-rata vs FIFO) — keputusan Owner C-07 belum diputuskan. Akibatnya laba rugi 0.6.0 belum memuat HPP dan saldo Persediaan di neraca belum berkurang karena penjualan (hanya bertambah dari penerimaan) — dicatat sebagai batas di §5 |
| 2026-12-01 | Format invoice resmi mengikuti FKP (Faktur Penjualan) standar | Permintaan user 1 Des 2026 (sempat tertulis "FKK", dikonfirmasi maksudnya FKP). Referensi struktur: `~/workspace/goals/sagara-baja-suite/files/Format_Invoice_Faktur_Penjualan.md`. Diimplementasi 0.6.1: judul FAKTUR PENJUALAN, jatuh tempo = tanggal jual + 14 hari (sumber tunggal `ReceivablesAgingService::DUE_DAYS`), status pembayaran diturunkan dari paid vs total, baris diskon hanya bila > 0, TANPA baris PPN (non-PKP), tanda tangan Hormat Kami memuat nama terang kasir penerbit. Pengaturan belum punya field logo/rekening — kop tetap teks dan info rekening dilewati sampai field-nya ada |
| 2026-12-01 | Setiap push kode WAJIB disertai pembaruan README.md + PROGRESS.md dalam commit/push yang sama; versi plugin (header + `SB_VERSION`) diselaraskan dengan changelog | Instruksi user 1 Des 2026. README sempat tertinggal dari kode berulang kali (status 0.6.0 tanpa FKP, pohon folder basi, `SB_VERSION` masih 0.1.0-planning) — dokumen yang basi menyesatkan pembaca repo. `SB_VERSION` diaudit sebelum dinaikkan: hanya dipakai untuk tampilan versi di AdminMenu dan nilai audit log aktivasi/deaktivasi — tidak ada gerbang logika versi (migrasi berjalan lewat penemuan kelas Migration_* via glob), jadi penyelarasan ke 0.6.1 aman |

## 4. Pertanyaan Terbuka (menunggu klien)

- [x] Status PKP dan perlakuan PPN? → **Bukan PKP untuk sekarang. Kolom tax_amount disiapkan di skema tapi diisi 0. Dapat diaktifkan nanti tanpa migrasi ulang.**
- [x] Definisi pasti invoice non-resmi dan siapa pemakainya? → **Keduanya: struk kasir tunai tanpa nama pelanggan, dan nota ke pelanggan langganan yang tidak minta invoice resmi.**
- [x] Perlu mode offline di kasir? → **Tidak. Kasir selalu online.**
- [ ] Jumlah SKU, karyawan, transaksi per hari, gudang? → **Sebagian terjawab 2026-11-30: karyawan 6 orang (data menyusul dari Naufal), vendor 6 (data menyusul). Sisa: jumlah SKU, transaksi per hari, gudang.**
- [ ] Data 6 karyawan (nama, peran, kontak)? → **Menunggu dari Naufal — datanya ada di Naufal, belum dikirim.**
- [ ] Data 6 vendor (nama, kontak, syarat pembayaran)? → **Menunggu — sumber data belum ditentukan.**
- [ ] File logo toko untuk semua surat? → **Belum ada di repo; menunggu file dari Owner.**
- [ ] Super Admin untuk edit harga di kasir = role `sb_owner`? → **Asumsi awal ya; perlu konfirmasi Owner.**
- [ ] Peran Marketing: role baru `sb_marketing` atau pakai role yang ada? (2 orang marketing untuk ikon dashboard)
- [x] Kategori warna berdasarkan ketebalan: nilai ketebalan & warna apa saja, siapa yang menentukan pemetaannya? → **DIJAWAB Owner 30 Nov 2026: 0.8 kuning, 1 merah, 1.2 biru, 1.6 oranye, 2 putih. Diimplementasi (0.5.3).**
- [ ] Warna untuk ketebalan 1.5, 3, 4 mm? → **Data stok nyata (sheet RILLLL) juga punya 1.5 mm (17 baris), 3 mm (2), 4 mm (1) — ketiganya kini tampil tanpa warna. Perlu diputuskan Owner apakah diberi warna juga, dan warna apa.**
- [ ] Bentuk tanda tangan kasir di surat: nama tercetak saja atau gambar tanda tangan?
- [ ] Diskon per pelanggan: persen atau nominal, disimpan di mana, apakah digabung dengan harga bertingkat?
- [ ] Metode stok: rata-rata atau FIFO? → **Kini juga memblokir jurnal HPP: selama belum diputuskan, laba rugi tidak memuat HPP dan Persediaan di neraca tidak berkurang oleh penjualan (batas 0.6.0, lihat §3/§5).**
- [ ] Skema gaji (bulanan, mingguan, harian), aturan lembur, BPJS, PPh 21?
- [ ] Cara absensi: HP, QR, atau mesin fingerprint?
- [ ] Jumlah kasir dan perangkat (printer thermal, scanner)?
- [ ] Hosting dan anggaran, target go-live?

## 5. Risiko

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Requirement invoice non-resmi ambigu | Desain salah, risiko hukum | Klarifikasi dengan Owner dan akuntan sebelum Sprint 2 |
| Stok tidak konsisten (transaksi bersamaan) | Stok minus, laporan salah | Database transaction, row lock, tes konkurensi |
| Salah hitung uang dan gaji | Kerugian finansial | Decimal/integer sen, tes tabel kasus, review ganda |
| Data gaji bocor | Pelanggaran privasi | Capability ketat, tanpa endpoint publik, uji akses |
| Scope creep | Jadwal molor | Perubahan lewat log keputusan dan persetujuan Owner |
| Hosting lemah | Kasir lambat | Spesifikasi minimum, cache, uji beban 10.000 SKU |
| Transaksi bersarang (NumberingService & StockService masing-masing COMMIT sendiri) — **DIPERBAIKI 27 Nov 2026 (C-01)** | Di MySQL nyata, COMMIT di dalam service yang dipanggil dari transaksi luar bersifat progresif — gagal di akhir penerimaan tidak membatalkan mutasi stok awal | Semua batas transaksi kini lewat `Core\Database\Transaction` (penghitung kedalaman per koneksi): COMMIT bersarang tidak lagi meng-commit transaksi luar; ROLLBACK dari kedalaman berapa pun membatalkan seluruh transaksi. Dibuktikan unit test `test_failed_receipt_rolls_back_stock_and_number` + verifikasi MySQL nyata di VM (penerimaan gagal di baris 2 → 0 mutasi stok, nomor GR tidak terpakai). Mock `MockWPDB` kini mensimulasikan snapshot/rollback agar tes regresi bermakna. Caveat: bila proses PHP mati fatal di tengah transaksi, kedalaman bisa bocor ke request berikutnya pada proses yang sama — terburuk sama dengan perilaku lama (auto-commit), bukan korupsi data |
| Batas idempotensi POS: retry checkout setelah error jaringan membuat dokumen penjualan baru | Kasir yang retry setelah timeout bisa mendapat 2 nomor invoice untuk 1 keranjang (pembayaran di dalam satu penjualan tetap idempoten) | Di luar C-13 (idempotensi pembayaran, bukan pembuatan dokumen). Dicatat sebagai batasan; perbaikan butuh kunci idempotensi di level dokumen penjualan, belum dirancang |
| Pembayaran hutang tercatat tanpa jurnal/kas — **DIPERBAIKI 1 Des 2026 (C-11 SELESAI, 0.6.0)** | Saldo kas tidak berkurang saat hutang dibayar — laporan kas/arus kas akan salah sampai jurnal dibuat | Jurnal otomatis kini diposting di transaksi yang sama untuk pembayaran hutang, penjualan, pembayaran penjualan, dan penerimaan barang (JournalService, Migration_008); saldo kas/bank diturunkan dari baris jurnal. Terbukti runtime 1 Des 2026: bayar PO Rp200.000 tunai → JUR-SB/2026/00004 Dr Hutang/Cr Kas, kas Rp450.000 → Rp250.000; neraca balance. Risiko ini ditutup |
| Laba rugi belum memuat HPP; Persediaan di neraca tidak berkurang oleh penjualan | Laba kotor terlalu tinggi dan nilai persediaan terlalu besar sampai jurnal HPP ada | Jurnal HPP menunggu keputusan metode costing Owner (C-07: rata-rata vs FIFO). Dicatat eksplisit di §3/§4 — jangan pakai laba rugi untuk keputusan margin sebelum HPP masuk |
| assert() mati di php.ini production | `php tests/run.php` tampil "SEMUA LULUS" padahal assert() tidak dieksekusi sama sekali (zend.assertions=-1 di VM ini) | tests/run.php kini BERHENTI (exit 2) bila assert() tidak aktif dan memberi tahu perintah yang benar: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php`. Risiko ini berlaku juga untuk suite lama, bukan hanya Sprint 3 |

## 6. Changelog

### 0.6.2-docs-version (2026-12-01)
- **Penyelarasan dokumen + versi (tanpa perubahan perilaku kode).** README.md diperbarui agar cocok dengan kode saat ini: status header kini memuat penyelarasan invoice FKP 0.6.1; baris modul Sales & POS menyebut invoice resmi berformat FKP; §4 (Invoice resmi dan non-resmi) menjelaskan struktur FKP (judul FAKTUR PENJUALAN, jatuh tempo +14 hari, status pembayaran + sisa tagihan, tanpa baris PPN, nama terang kasir; logo/rekening/terbilang belum tampil karena datanya belum ada); §5 pohon folder kini menampilkan semua modul yang ada di repo (accounting, purchasing dengan Admin UI-nya, plus kerangka hr/attendance/payroll/reports/invoice/pos untuk Sprint 5–7) — komentar lama "(tanpa admin UI di Sprint 3)" dihapus karena Admin UI Purchasing sudah ada sejak slice Sprint 4; §8 konvensi kini mewajibkan pembaruan README + PROGRESS dalam push yang sama.
- **Versi plugin diselaraskan ke 0.6.1:** header `Version:` dan konstanta `SB_VERSION` di `sagara-baja-suite.php` dinaikkan dari `0.1.0-planning` → `0.6.1`, menyamai changelog. Aman: audit pemakaian menunjukkan `SB_VERSION` hanya dipakai untuk tampilan versi (AdminMenu) dan nilai audit log aktivasi/deaktivasi (Plugin.php) — tidak ada logika yang bergantung pada angka versi; migrasi berjalan lewat penemuan kelas `Migration_*` (glob), bukan gerbang versi.
- **Aturan baru dicatat di Log Keputusan (§3):** mulai sekarang setiap push kode wajib disertai pembaruan README + PROGRESS di commit/push yang sama (instruksi user 1 Des 2026).
- **Tes:** suite tetap **160/160 lulus** (`php -d zend.assertions=1 -d assert.exception=1 tests/run.php` exit 0); `php -l sagara-baja-suite.php` bersih.

### 0.6.1-fkp (2026-12-01)
- **Invoice resmi diselaraskan ke format FKP (Faktur Penjualan) standar** — hanya jalur `invoice_type = resmi` di `PdfInvoiceService`; nota non-resmi TIDAK berubah. Struktur baru: kop penjual dari Pengaturan (nama, tagline, alamat, telepon, email — hanya yang terisi), judul **FAKTUR PENJUALAN**, nomor + tanggal faktur, **jatuh tempo = tanggal jual + 14 hari** (helper `PdfInvoiceService::dueDate()` membaca konstanta yang sama dengan laporan piutang, `ReceivablesAgingService::DUE_DAYS`), blok pembeli "Dibuat untuk" (nama, alamat, telepon dari master pelanggan), tabel barang 5 kolom (No | Deskripsi | Jumlah | Harga Satuan | Subtotal) dengan ketebalan + warna kategori di deskripsi bila produk punya `thickness_mm` (`SaleService::getItems()` kini memuat `product_thickness_mm`; warna via `ThicknessColorService`), ringkasan Subtotal → Diskon (hanya bila > 0) → **TOTAL** — **tanpa baris PPN** (non-PKP, tax_amount selalu 0), status pembayaran **LUNAS / BAYAR SEBAGIAN / BELUM BAYAR** diturunkan dari paid_amount vs grand_total (`PdfInvoiceService::paymentStatus()`) + baris Sisa Tagihan bila belum lunas, syarat pembayaran tempo 14 hari, dan tanda tangan **Hormat Kami dengan nama terang kasir penerbit** (parameter baru `render(..., $cashier_name)`; SalesAdmin + PosFrontend meneruskan display_name dari `cashier_user_id`).
- **Dilewati karena datanya belum ada** (tanpa baris kosong menggantung): logo toko (Pengaturan belum punya field logo — kop tetap teks) dan info rekening bank (Pengaturan belum punya field rekening). Terbilang tidak ditambahkan — belum ada helper terbilang dan di luar scope; total tampil dalam angka.
- **Tes:** 6 tes FKP baru di `PdfInvoiceServiceTest` (due date +14 termasuk lintas tahun, tiga status pembayaran + sisa, baris diskon tampil/sembunyi, tanpa baris PPN walau tax_amount terisi, blok pembeli + ketebalan/warna, nama terang kasir) + 1 asersi lama disesuaikan (judul INVOICE → FAKTUR PENJUALAN). Suite **160/160 lulus** (`php -d zend.assertions=1 -d assert.exception=1 tests/run.php` exit 0).
- **Verifikasi runtime VM: LULUS** — INV-RES/2026/00001 (Rp620.000) dan INV-RES/2026/00002 (Rp43.000, pelanggan Mandor Bambang Prakoso) ter-render sebagai FAKTUR PENJUALAN: jatuh tempo 09/12/2026 (jual 25/11/2026 + 14), status LUNAS, tanpa PPN, nama terang kasir tercetak; NOT-NR/2026/00006 (Rp450.000) tetap ter-render sebagai NOTA (jalur non-resmi utuh). Bukti render: `~/workspace/sagara-wp/fkp-render-*.html`.

### 0.6.0-accounting (2026-12-01)
- **Sprint 4 (Pembukuan) SELESAI 6/6 — total progres 28/46 butir (61%). C-11 DITUTUP.**
- **Slice A — Fondasi + jurnal otomatis.** `Migration_008_Accounting`: tabel `sb_accounts` (code unik, type asset/liability/equity/revenue/expense, normal_balance, parent_id, is_active), `sb_journals` (nomor dari sequence baru `journal`, JUR-SB/; ref_type + ref_id dengan UNIQUE KEY; kolom `reversal_of`), `sb_journal_lines` (debit/credit BIGINT, satu baris satu sisi). Seed COA standar toko material 14 akun (1101 Kas, 1102 Bank, 1103 Piutang Usaha, 1104 Persediaan Barang, 2101 Hutang Usaha, 3101 Modal Owner, 3102 Laba Ditahan, 4101 Penjualan, 5101 HPP, 5102 Beban Gaji, 5103 Beban Operasional, 5104 Beban Sewa, 5105 Beban Transportasi, 5106 Beban Listrik, Air & Telepon) — dicatat sebagai DRAF di Log Keputusan, bisa diubah Owner. `JournalService::post()` memvalidasi total debit == credit > 0, IDEMPOTEN per (ref_type, ref_id) dokumen sumber (pola C-13), semua lewat Transaction helper, audit log per jurnal; `reverse()` membuat jurnal pembalik yang menaut jurnal asal (bukan menghapus). Hook di titik sukses transaksi yang sama (kegagalan jurnal = rollback operasi sumber): pembayaran hutang Dr Hutang Usaha / Cr Kas|Bank; penjualan terbit Dr Piutang Usaha / Cr Penjualan; pembayaran penjualan Dr Kas|Bank / Cr Piutang Usaha (tunai → Kas; transfer & QRIS → Bank; 'kasbon' tanpa jurnal); penerimaan barang Dr Persediaan / Cr Hutang Usaha sebesar nilai penerimaan; void penjualan membalik jurnal penerbitan + jurnal pembayaran. Wiring diteruskan di PurchasingAdmin, SalesAdmin, dan dua situs PosFrontend.
- **Slice B — Kas & bank + biaya operasional.** `CashBankService`: saldo Kas/Bank murni turunan baris jurnal (BUKAN pengurang manual — persis yang dilarang C-11) + buku besar per akun kas/bank. `ExpenseService`: jurnal manual biaya operasional (Dr Beban / Cr Kas|Bank, ref_type `manual_expense`, ref_id dialokasikan berurutan dalam transaksi agar UNIQUE tetap terjaga). Halaman admin Kas & Bank (saldo + mutasi per akun + form biaya; lihat = sb_view_accounting, catat = sb_manage_journal sesuai peta capability Roles.php yang sudah ada — peran sb_finance memang peran akunting di Roles.php; keputusan view-only 27 Nov berlaku untuk pembayaran purchasing dan tidak diubah).
- **Slice C — Penutupan periode.** `Migration_009_PeriodClose` (sb_period_closes) + `PeriodService`: jurnal bertanggal ≤ tanggal tutup DITOLAK di titik bersama post()/reverse() JournalService (ref_type `period_close` dikecualikan; JournalService membaca tabel kunci langsung agar tidak sirkular dengan PeriodService); `closePeriod()` membuat jurnal penutup (akun pendapatan + beban dinolkan ke Laba Ditahan, laba maupun rugi, akun bersaldo berlawanan ditangani simetris) lalu mengunci periode; penutupan harus selalu maju.
- **Slice D — Laporan + admin.** `ReportService` (semua angka dari baris jurnal): laba rugi per periode (HPP tampil bila jurnalnya ada), neraca per tanggal (aset = hutang + modal + laba periode berjalan; flag `balanced` + peringatan di UI bila tidak balance), arus kas per periode (mutasi Kas/Bank per ref_type + saldo awal/akhir), buku besar per akun (saldo berjalan). Halaman admin di menu Sagara Baja: Bagan Akun, Jurnal (daftar + detail), Kas & Bank, Laporan (termasuk form Tutup Periode, capability sb_close_period) — pola PurchasingAdmin, nonce + capability di semua aksi tulis.
- **BATAS SLICE (eksplisit): jurnal HPP TIDAK dibuat** — metode costing stok (rata-rata vs FIFO) adalah keputusan Owner C-07 yang belum diputuskan. Akibatnya laba rugi belum memuat HPP dan saldo Persediaan belum berkurang oleh penjualan. Lihat Log Keputusan 2026-12-01 + Risiko §5.
- Tes: 41 tes baru (JournalService 20, CashBankExpense 8, PeriodClose 8, ReportService 5). Suite **154/154 lulus** (dari 113) dengan assert() aktif: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` (exit 0). `php -l` bersih pada semua file. MockWPDB diperluas (tabel accounts/journals/journal_lines/period_closes, seed sequence journal, handler SUM/ledger/rentang tanggal + simulasi transaksi yang sudah ada).
- **Verifikasi runtime VM (1 Des 2026, runtime dibangun ulang — DB kosong karena ganti VM; migrasi 001–009 jalan, 27 tabel wp_sb_*, COA 14 akun terseed): LULUS 21/21 cek** lewat skrip `tests/vm/accounting-verify.php`. Penjualan tunai NOT-NR/2026/00006 Rp450.000 lunas → JUR-SB/2026/00001 (sale) + JUR-SB/2026/00002 (sale_payment), kas Rp0 → Rp450.000. PO-SB/2026/00001 Rp450.000 diterima penuh (GR-SB/2026/00001 → JUR-SB/2026/00003 Dr Persediaan/Cr Hutang), bayar tunai Rp200.000 (BYR-SB/2026/00001 → JUR-SB/2026/00004 Dr Hutang/Cr Kas), kas → Rp250.000, sisa hutang Rp250.000. Biaya operasional Rp50.000 → JUR-SB/2026/00005, kas → Rp200.000. Laporan: laba rugi laba bersih Rp400.000; neraca balance (aset Rp650.000 = hutang Rp250.000 + modal/laba Rp400.000); arus kas 3 grup sesuai; buku besar Kas berakhir Rp200.000 == saldo akun. Halaman Bagan Akun/Jurnal/Kas & Bank/Laporan HTTP 200. Tutup periode 2026-12-01 → jurnal penutup JUR-SB/2026/00006; biaya bertanggal 2026-12-01 sesudahnya DITOLAK (periode terkunci, tanpa jurnal yatim), bertanggal 2026-12-02 diterima (JUR-SB/2026/00007). Data uji tertinggal di runtime disposable dan dicatat di laporan verifikasi (penjualan uji lunas tidak bisa di-void sesuai aturan lama); DB runtime kini terkunci s.d. 2026-12-01.

### 0.5.3-warna-ketebalan (2026-11-30)
- **Kategori warna berdasarkan ketebalan bahan — DIIMPLEMENTASI** (permintaan Owner 30 Nov 2026; pemetaan dijawab user hari yang sama: 0.8 kuning, 1 merah, 1.2 biru, 1.6 oranye, 2 putih).
- `Migration_007_Thickness`: tambah kolom `thickness_mm` DECIMAL(4,1) NULL di `wp_sb_products` (guarded seperti Migration_006 — hanya bila belum ada; ditemukan otomatis oleh Migrator lewat glob, tidak ada daftar migrasi yang diedit). `database/plugin_tables_dump.sql` diperbarui (kolom di CREATE TABLE + daftar kolom eksplisit di INSERT agar impor tetap jalan); `sagara_baja_dump.sql` TIDAK disentuh — snapshot DB penuh 25 Nov yang INSERT-nya posisional dan schema_versions-nya berhenti di 005.
- `ThicknessColorService` baru (`Modules/Inventory/Services`): pemetaan ketebalan → nama warna Indonesia + hex (kuning #FACC15, merah #EF4444, biru #3B82F6, oranye #F97316, putih #FFFFFF); normalisasi input berantakan dari data stok nyata ('1,2 mm', '1,5MM', '0,8mm', '2  MM'); nilai non-angka ('ok', 'besar', 'kecil') dan negatif → null; ketebalan tak terpetakan (1.5, 3, 4 mm) → null, TIDAK ditebak warnanya (pertanyaan terbuka §4). `badge_style()` memberi border abu-abu pada lencana putih supaya terlihat di latar terang.
- `ProductRepository::create()` menerima + memvalidasi `thickness_mm` (angka ≥ 0, NULL bila kosong; tolak negatif/non-angka); kolom hanya ditulis bila ada nilainya (wpdb %f mengubah NULL jadi 0.0). `find_by_id`/`find_by_sku`/`all()` menyertakan `thickness_color` + `thickness_color_hex`.
- UI: kolom Ketebalan + lencana warna di daftar produk admin (`InventoryAdmin`); lencana "Tebal X mm · warna" di kartu produk terminal POS (`PosFrontend`, query tambah `p.thickness_mm`).
- Tes baru: `ThicknessColorTest` (5 tes: kelima nilai terpetakan, normalisasi string berantakan, tak terpetakan → null, input invalid → null, gaya lencana putih) + 5 tes ketebalan di `ProductRepositoryTest` (simpan/baca 1,2 mm → biru, 1,5 mm tanpa warna, tanpa ketebalan → null, negatif ditolak, 'ok' ditolak). Suite **113/113 lulus** (dari 103) dengan assert() aktif: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` (exit 0). `php -l` lolos pada 8 file yang diubah.
- File referensi `DATA_STOK_BARANG_AutoRecovered.xlsx` (sheet RILLLL: 114 baris ber-TBL; 1.5 mm 17 baris, 3 mm 2, 4 mm 1, 'ok' 11) HANYA dipakai sebagai referensi pemetaan — datanya TIDAK diimpor dan file-nya TIDAK di-commit.
- Verifikasi runtime VM (30 Nov 2026, VM direbuild dari nol — php + mariadb install ulang, WP install ulang, dump diimpor, reaktivasi plugin): **LULUS** — migrasi 001–007 terdaftar, kolom `thickness_mm` DECIMAL(4,1) ada, 30 produk aktif, homepage 200. Skrip `/tmp/verify_thickness.php` (10/10 OK): produk uji TST-TBL-12 ('1,2 mm') tersimpan 1.2 + warna biru #3B82F6; TST-TBL-15 ('1,5 mm') tersimpan 1.5 + tanpa warna; keduanya dihapus sesudahnya, produk aktif kembali 30.

### 0.5.2-rekonsiliasi-permintaan-baru (2026-11-30)
- **Rekonsiliasi dokumen (bukan merge):** Naufal push commit `bb67497` ke branch `dev` (30 Nov 2026 09:51 WIB) berisi 9 permintaan baru Owner — tetapi berbasis PROGRESS.md lama (26 Nov) sehingga menghapus centang Sprint 0–3 dan changelog 0.5.0/0.5.1. Ke-9 permintaan dipindahkan manual ke dokumen develop saat ini: **semua centang `[x]`, changelog 0.5.0/0.5.1, angka tes 103/103, dan catatan AP payment + umur piutang + paket cacat logika dipertahankan utuh** (tidak ada satu pun item yang tadinya `[x]` jadi `[ ]`). Branch `dev` TIDAK di-merge.
- **Jatuh tempo piutang 30 → 14 hari — DIIMPLEMENTASI.** `ReceivablesAgingService::DUE_DAYS` 30 → 14 (keputusan Owner 30 Nov 2026); tanggal seed dan ekspektasi bucket di `ReceivablesAgingTest` disesuaikan agar tiap bucket tetap terwakili pada tanggal acuan 2026-11-26 (NTA-001 jatuh tempo 2026-11-30, -4 hari; NTA-002 26 hari terlambat); ditambah assertion `DUE_DAYS === 14` sebagai pengunci aturan. Suite **103/103 lulus** dengan assert() aktif: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` (exit 0). `php -l` lolos pada kedua file yang diubah.
- 9 permintaan baru: Sprint 0 ikon dashboard per peran, Sprint 1 kategori warna ketebalan, Sprint 2 surat jalan & surat pre order berlogo + tanda tangan kasir + harga POS Super Admin + diskon customer tertentu, Sprint 3 jatuh tempo piutang 14 hari (selesai) + 6 data vendor, Sprint 5 masukkan 6 data karyawan — 8 di antaranya masih menunggu keputusan/data (lihat §4): data 6 karyawan ada di Naufal (belum dikirim, TERBLOKIR), data 6 vendor, file logo, konfirmasi Super Admin = `sb_owner`?, role Marketing baru vs pakai yang ada, pemetaan warna/ketebalan, bentuk tanda tangan, aturan diskon.
- Verifikasi runtime VM TIDAK dilakukan pada putaran ini: runtime di `~/workspace/sagara-wp` mati (VM diganti 30 Nov — biner MariaDB hilang, `/run/mysqld` tidak ada, `http://127.0.0.1:8080` tidak menjawab). Bukti tes unit di atas sudah cukup untuk push; verifikasi runtime menyusul setelah runtime dibangun ulang.

### 0.5.1-logic-defects (2026-11-27)
Paket perbaikan cacat logika C-05, C-12, C-13, C-01 (disetujui user 27 Nov 2026 14:31 WIB). Suite: **103/103 lulus** (dari 91), dijalankan dengan assert() aktif: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` (exit 0).
- **C-13 — Idempotensi pembayaran (klik ganda tidak menggandakan).** Migrasi baru `Migration_006_IdempotencyKeys` menambah kolom `idempotency_key VARCHAR(64)` + UNIQUE KEY ke `wp_sb_supplier_payments` dan `wp_sb_payments` (guarded: hanya bila belum ada, agar reaktivasi setelah import dump lama tetap jalan; NULL ganda diizinkan sehingga baris lama tanpa kunci tidak pernah bentrok). `SupplierPaymentService::recordPayment()` dan `SaleService::addPayment()` menerima `idempotency_key`; pengiriman ulang dengan kunci sama mengembalikan pembayaran yang sudah tercatat (nomor sama, tanpa baris/audit baru); kunci tidak valid (kosong → perilaku lama, >64 karakter, karakter di luar `[A-Za-z0-9_-]`) ditolak. UNIQUE KEY adalah pertahanan terakhir terhadap dua submit bersamaan. Formulir `PurchasingAdmin` membawa kunci tersembunyi (`wp_generate_uuid4()` per render); `SalesAdmin::handleAddPayment()` memeriksa dulu kunci yang sudah ada agar replay tidak menulis audit `payment_added` ganda; checkout `PosFrontend` membuat satu kunci per percobaan submit (`crypto.randomUUID()`). **Temuan saat verifikasi VM (diperbaiki, bukan sekadar dicatat):** pemeriksaan replay harus jalan SEBELUM pemeriksaan sisa hutang/status — replay pertama ditolak keliru sebagai overpayment setelah PO lunas (`Jumlah bayar melebihi sisa hutang`); urutan diperbaiki di kedua service + tes regresi `test_idempotent_replay_after_po_lunas`. Batasan: retry checkout setelah error jaringan masih membuat dokumen penjualan baru (di luar C-13; lihat Risiko).
- **C-05 — Audit eksplisit `po_approve` dan `goods_receipt`.** `PurchaseOrderService::approve()` kini mencatat audit `po_approve` (draft → disetujui); `GoodsReceiptService::receive()` mencatat audit `goods_receipt` (PO, nomor tanda terima, item, penerima). Tes: `test_approve_writes_audit_log`, `test_receipt_writes_audit_log`.
- **C-12 — Uji konkurensi nyata MySQL: LULUS, tidak ada cacat baru.** Dua sesi MySQL bersamaan membayar Rp300.000 atas satu PO Rp450.000 di runtime VM: satu berhasil (BYR-SB/2026/00001), satu ditolak overpayment; akhir: 1 pembayaran, total Rp300.000 ≤ Rp450.000 (row lock FOR UPDATE + validasi ulang di dalam transaksi terbukti menahan balapan). Skrip uji disimpan di `tests/vm/concurrency-test.php` agar bisa diulang.
- **C-01 — Transaksi bersarang dihapus (satu-satunya cacat kritis, dikerjakan terakhir dan terpisah).** Helper baru `Core\Database\Transaction` (penghitung kedalaman per koneksi wpdb): `begin()` hanya mengirim `START TRANSACTION` di kedalaman 0, `commit()` hanya mengirim `COMMIT` di level terluar, `rollback()` selalu mengirim `ROLLBACK` dan mereset kedalaman ke 0. Semua situs `START TRANSACTION`/`COMMIT`/`ROLLBACK` mentah dikonversi ke helper: NumberingService, StockService (termasuk `transfer_stock`), PurchaseOrderService, GoodsReceiptService, SupplierPaymentService, SaleService, StockOpnameService, CsvImportService (termasuk jalur ROLLBACK-lalu-return di tengah), DummyDataSeeder. `MockWPDB` kini mensimulasikan transaksi MySQL (snapshot tabel di START, pulihkan di ROLLBACK) agar rollback bisa diobservasi di unit test; `Transaction::resetAll()` dipanggil di `MockWPDB::reset()`. Tes baru: 3 tes unit `TransactionTest` (nested begin/commit hanya 1 START + 1 COMMIT; rollback dari kedalaman bersarang membatalkan semua; commit/rollback tanpa transaksi = no-op) + regresi `test_failed_receipt_rolls_back_stock_and_number` (penerimaan gagal di baris 2 → 0 tanda terima, PO tetap disetujui, qty_received 0, saldo stok kembali, nomor GR tidak terpakai, tanpa audit goods_receipt, kedalaman transaksi kembali 0). **Verifikasi runtime VM (MySQL nyata, 14/14 pemeriksaan):** penerimaan gagal di baris 2 → 0 tanda terima, 0 mutasi stok, nomor GR tidak terpakai, tanpa audit; penerimaan normal sesudahnya berhasil penuh (stok +10/+5, status diterima, audit po_approve + goods_receipt tercatat, kartu stok balance). Skrip: `tests/vm/nested-transaction-test.php`.
- **Verifikasi idempotensi C-13 di VM:** kunci `vm-klik-ganda-001` dibayar 2× atas PO yang sama → kedua panggilan mengembalikan BYR-SB/2026/00002 yang sama, 1 baris, paid_amount Rp400.000. Skrip: `tests/vm/idempotency-test.php`.
- **Runtime VM dibangun ulang 27 Nov 2026 (~14:35 WIB):** VM diganti lagi, database hilang seluruhnya; dibangun ulang dari `SETUP.md` + `database/plugin_tables_dump.sql` (30 produk, 2 gudang, 4 pelanggan, 4 supplier, 7 shift, 7 penjualan; skema 001–006 terpasang). Data uji dari verifikasi paket ini di DB hasil rebuild: PO-SB/2026/00002 (Rp450.000, terbayar Rp400.000, sisa Rp50.000), BYR-SB/2026/00001 (Rp300.000 tunai), BYR-SB/2026/00002 (Rp100.000 transfer, kunci `vm-klik-ganda-001`), PO-SB/2026/00003 + GR-SB/2026/00003 dan PO-SB/2026/00004 + GR-SB/2026/00004 (dua jalan skrip verifikasi C-01; jalan pertama berhenti di pemeriksaan audit yang keliru di skrip — baseline diambil setelah approve — diperbaiki, jalan kedua lulus 14/14).
- Tidak dikerjakan (batas paket): C-11 (tanpa pengurang kas manual), C-07 (metode stok menunggu keputusan Owner), peran `sb_finance` dan `SB_VERSION` tidak diubah, README.md tidak diubah.

### 0.5.0-ap (2026-11-27)
- Migrasi database `Migration_005_AP_Payments` membuat tabel `sb_supplier_payments` (supplier_id, purchase_order_id, nomor pembayaran, jumlah integer, metode tunai/transfer, tanggal bayar, referensi, catatan, dibuat_oleh) dan men-seed sequence `supplier_payment` (BYR-SB/). Ditemukan otomatis oleh Migrator (glob) — tidak ada daftar migrasi yang diedit.
- `SupplierPaymentService`: catat pembayaran hutang hanya untuk PO yang sudah ada penerimaan barang (draft/batal/tanpa penerimaan ditolak); jumlah integer > 0 dan ≤ sisa hutang (grand_total − paid_amount), overpayment ditolak; nomor pembayaran dari NumberingService di dalam transaksi; paid_amount PO diperbarui atomik (row lock FOR UPDATE + validasi ulang di dalam transaksi); audit log per pembayaran; mengembalikan pembayaran + sisa hutang + status (lunas bila paid_amount == grand_total). PO tidak punya status 'lunas' — status bayar diturunkan, bukan disimpan.
- `PurchasingAdmin`: halaman admin di bawah menu Sagara Baja — Daftar PO (filter status, kolom sisa hutang + status bayar), Detail PO (baris barang, tanda terima, riwayat pembayaran, formulir catat pembayaran dengan nonce + capability sb_manage_purchasing), Daftar Tanda Terima, Daftar Pembayaran Hutang. Didaftarkan di `Plugin.php` seperti SalesAdmin.
- Slice ini TIDAK membuat jurnal dan TIDAK menggerakkan kas/bank (tetap terbuka di sisa Sprint 4).
- Unit Test suite AP payment lengkap (14 test: sukses sebagian, lunas penuh, overpayment, 0/negatif, draft/batal/tanpa penerimaan, sebagian-lalu-lunas, nomor unik, getOutstanding, metode tidak dikenal, PO tidak ada, daftar hutang, daftar pembayaran) lulus 100% bersama seluruh suite lama: total 86 test (dari 72), dijalankan dengan assert() aktif: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` (exit 0). Mock `MockWPDB` diperluas: tabel + sequence supplier_payment dan handler `get_results` untuk pembayaran per PO, daftar pembayaran, dan daftar PO.
- Verifikasi runtime WordPress VM (MySQL nyata): reaktivasi plugin menjalankan Migration_004 ulang (idempotent) + Migration_005; alur end-to-end nyata PO-SB/2026/00001 (Besi Beton 8mm, 10 batang × Rp45.000 = Rp450.000) → disetujui → tanda terima GR-SB/2026/00001 (stok 500 → 510) → bayar Rp200.000 tunai via Admin UI (BYR-SB/2026/00001) → bayar Rp250.000 transfer via Admin UI (BYR-SB/2026/00002) → lunas; keempat halaman admin Purchasing mengembalikan 200 saat login; 2 entri audit log 'supplier_payment'.

### 0.4.0-purchasing (2026-11-25)
- Migrasi database `Migration_004_Purchasing` membuat 4 tabel: `sb_purchase_orders`, `sb_purchase_items`, `sb_goods_receipts`, `sb_goods_receipt_items`; men-seed sequence `goods_receipt` (GR-SB/). Sequence `purchase_order` (PO-SB/) sudah ada sejak Migration_001.
- `PurchaseOrderService`: buat draft PO (total dihitung server, pajak 0 non-PKP), setujui (draft → disetujui), batalkan (draft/disetujui saja, alasan wajib, tidak bisa setelah ada penerimaan), `find`/`getItems`/`getReceipts`, `getPayableAmount` (= grand_total − paid_amount). PO tidak mengubah stok.
- `GoodsReceiptService`: terima barang hanya untuk PO disetujui/diterima_sebagian; tolak over-receipt (kumulatif ≤ qty_ordered), duplikat baris, dan qty ≤ 0; stok bertambah tepat satu kali per tanda terima lewat `StockService->add_stock` (ref_type `goods_receipt`); status PO menjadi `diterima_sebagian` atau `diterima` bila semua baris penuh; baris PO dikunci `FOR UPDATE` dan divalidasi ulang di dalam transaksi.
- Hutang usaha tercatat saat penerimaan (grand_total − paid_amount, paid_amount tetap 0). Pembayaran hutang TIDAK dibangun — Sprint 4.
- Admin UI Purchasing tidak dibangun (dicatat sebagai belum dikerjakan, bukan setengah jadi).
- Unit Test suite Purchasing lengkap (24 test: 14 PurchaseOrder + 10 GoodsReceipt) lulus 100% bersama seluruh suite lama, dijalankan dengan assert() aktif: `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` (exit 0).
- Perbaikan harness: `tests/run.php` kini menolak jalan bila `zend.assertions` tidak aktif (sebelumnya `php tests/run.php` di VM ini tampil lulus padahal assert() tidak dieksekusi — zend.assertions=-1). Mock `MockWPDB` diperluas: tabel + sequence Purchasing dan handler `get_results` untuk baris PO, tanda terima, dan baris tanda terima.

### 0.3.0-sales (2026-11-25)
- Migrasi database `Migration_003_Sales` membuat 6 tabel: `sb_customers`, `sb_suppliers`, `sb_cashier_shifts`, `sb_sales`, `sb_sale_items`, `sb_payments`.
- `CustomerRepository`: CRUD master pelanggan, limit kredit, validasi kode unik, dan pelacakan saldo piutang.
- `SupplierRepository`: CRUD master supplier material bangunan dengan kontak dan syarat pembayaran.
- `ShiftService`: Alur shift kasir POS dari buka shift dengan modal awal tunai, pencatatan transaksi terikat shift, hingga tutup shift dengan rekap uang fisik.
- `SaleService`: Mesin transaksi penjualan dari draft keranjang, penerbitan invoice dengan mutasi stok atomik `deduct_stock` dan rekonsiliasi kartu stok seimbang, multi-metode pembayaran (tunai, transfer, tempo) dengan update otomatis status `lunas`/`sebagian`, dan fungsi pembatalan (`void`) dengan pembalikan stok otomatis `add_stock`.
- `PdfInvoiceService`: Engine pencetakan dokumen nota non-resmi (kasir & langganan) dan invoice resmi A4 dengan format siap cetak printer thermal 80mm dan browser PDF (Rp0 eksternal library).
- `SalesAdmin`: Antarmuka admin WordPress terpadu untuk Terminal Kasir (POS), Riwayat Penjualan, Master Pelanggan, Master Supplier, dan Shift Kasir.
- Unit Test suite Sales lengkap (CustomerRepository, SupplierRepository, ShiftService, SaleService, PdfInvoiceService) lulus 100% (total 49 assertions di 14 suite pengujian).

### 0.2.0-inventory (2026-11-24)
- Migrasi database `Migration_002_Inventory` membuat 9 tabel: `sb_categories`, `sb_units`, `sb_warehouses`, `sb_products`, `sb_unit_conversions`, `sb_stock_balances`, `sb_stock_moves`, `sb_stock_opnames`, `sb_stock_opname_items`.
- `UnitConversionService`: Konversi multi-satuan material (batang, ikat, zak, ton, kg, m3, lembar) dengan pembuktian direct & inverse ratio serta validasi kuantitas positif.
- `ProductRepository`: CRUD master produk dengan SKU unik dan 3 tier harga integer (`sell_price_retail`, `sell_price_wholesale`, `sell_price_project`).
- `StockService`: Mutasi stok berbasis kartu stok transaksional (`sb_stock_moves`), saldo berjalan (`sb_stock_balances`), row lock `FOR UPDATE`, pencegahan stok minus default, transfer antar gudang, dan fungsi rekonsiliasi saldo vs mutasi.
- `StockOpnameService`: Alur opname lengkap dari draft, verifikasi fisik, approval, hingga posting penyesuaian otomatis ke kartu stok.
- `CsvImportService`: Fasilitas impor data produk batch via CSV dengan pembungkusan transaksi database.
- `DummyDataSeeder`: Seeder otomatis master data material bangunan (besi beton polos/ulir SNI, kanal C, reng baja ringan, semen 50kg, pasir pasang, spandek pasir, triplek cor) lengkap dengan saldo awal di gudang utama & toko.
- `InventoryAdmin`: Tampilan admin WordPress untuk Master Barang, Kartu Stok Mutasi, Stock Opname, Impor CSV, dan tombol inisialisasi Seeder dummy.
- Unit Test suite inventory lengkap (27 test cases pass 100%, lolos `php -l`).

### 0.2.0-core (2026-11-24)
- Entrypoint plugin `sagara-baja-suite.php` dibuat dengan verifikasi PHP 8.1 dan hooks.
- Autoloader PSR-4 untuk namespace `SagaraBaja\Core` dan `SagaraBaja\Modules`.
- Sistem migrasi tabel otomatis (`sb_schema_versions`) dengan migrasi awal `Migration_001_Initial_Core`.
- Pendaftaran 6 peran: `sb_owner`, `sb_admin`, `sb_cashier`, `sb_warehouse`, `sb_finance`, `sb_employee` beserta capabilities.
- Audit logger append-only (`sb_audit_logs`) dengan pelacakan pengguna, payload JSON, dan IP.
- Layanan penomoran dokumen transaksional berurutan bebas celah (`sb_document_sequences`) dengan row lock `FOR UPDATE`.
- Panel admin WordPress (Dashboard, Pengaturan Toko, dan Penampil Audit Log) dengan verifikasi nonce dan capability.
- Test suite mandiri 13 assertions lulus 100% dan lolos `php -l`.

### 0.1.0-planning (2026-11-24)
- SRS v0.1 dibuat (modul inventory, invoice, pembukuan, HR, absensi, lembur, gaji)
- Ditambahkan modul kasir (POS) dan integrasi antar modul
- Disusun desain gabungan dari referensi GitHub dan rencana sprint
- README, PROGRESS, dan SOUL dibuat

## 7. Aturan Memperbarui Berkas Ini

- Perbarui setiap selesai satu butir, bukan menunggu akhir sprint.
- Butir hanya boleh `[x]` jika kode, tes, dan dokumentasinya selesai (lihat Definition of Done di SOUL.md).
- Setiap keputusan arsitektur atau bisnis dicatat di Log Keputusan beserta alasannya.

# Sagara Baja Suite

**0.18.13: form karyawan frontend sama backend (25 Des)** — dropdown Akun Login nama+peran menggantikan kolom angka user_id; opsi Buat akun login sekalian (username/email/peran) untuk karyawan baru bila Owner/administrator, sandi awal tampil sekali.


**0.18.7: cetak dot matrix 1 lembar (25 Des)** — faktur/nota/surat jalan/nota retur kini ukuran continuous form 9,5×11 inci (`@page`, karena Paper size browser hanya Letter/A4) + panduan Custom Size printer di halaman cetak, layout dipadatkan (font 10px, padding tabel kecil, cap status + blok tanda tangan ringkas) agar muat 1 lembar dan tidak melebar ke lembar berikutnya seperti foto cetakan user.

**0.18.3: perbaikan POS marketing (25 Des)** — keranjang kanan terlihat penuh (panel flex, ringkasan tidak menutup opsi/item), subtotal+Grand Total label+angka benar terang, kategori jadi dropdown bersih (sampah/uji dibuang, ejaan mirip digabung), satuan tampil sesuai barang (kg/pcs/lembar/dll, bukan semua Batang), stok habis/harga belum diisi tidak bisa ditambah, filter grade highlight biru jelas, layout padat tanpa ruang kosong besar, tombol Lihat Pratinjau impor terlihat. Grade resmi hanya 0,8 kuning, 1 merah, 1,2 biru, 1,6 orange, 2 putih — ketebalan lain (0,7/1,5/3/4) bukan chip/filter grade. Modern no AI slop.

**0.18.2: CSS impor barang (25 Des)** — pratinjau + hasil impor CSV kini halaman mandiri ber-CSS inline rapi (sebelumnya polos karena dirender dari admin-post.php tanpa CSS wp-admin): kartu ringkasan, tabel terbaca, tombol jelas, indikator langkah.

**0.18.1: logout ke halaman login (25 Des)** — Keluar dari dashboard/app/POS/kasir mendarat di wp-login.php dengan redirect_to dashboard, bukan beranda compro.

**0.18.0: POS marketing modern no AI slop + grade ketebalan warna (25 Des)** — POS terang bersih fungsional toko besi tanpa gradien/glow/emoji, grid kartu barang, kategori+pencarian, keranjang lengket, bahasa awam tanpa modal; badge+titik grade 0,8 kuning, 1 merah, 1,2 biru, 1,6 orange, 2 putih di POS, filter grade POS+Stok, badge stok. Live stok+harga dikosongkan tidak diimpor; staging impor Excel barang+stok saja.

> **0.17.99: modul Retur + semua temuan audit retur T1-T8/S1-S11 (25 Des, perintah pengguna)** — modul tampilan Retur di Meja Kasir (`/kasir/?tab=retur`) + dashboard Ramdan/Admin/Marketing: daftar nomor/tanggal/penjualan asal/pelanggan/marketing pemilik/kasir pemroses/status, detail barang diretur (qty/satuan/kondisi/nilai/stok masuk) + pengganti (qty/satuan/nilai/stok keluar), total sama persis, cetak ulang nota, filter tanggal/status/cari barang-pelanggan, pagination; marketing hanya miliknya. T1 refund wp-admin samakan tukar-saja+lunas-saja uang tidak kembali (piutang-saja untuk belum lunas lama); T2 alokasi diskon largest-remainder+cap kumulatif dibayar; T3 pengganti digabung produk+satuan; T4 nota retur muat pengganti; T5 SJ pengganti terbit+SJ qty bersih; T6 nota/invoice qty bersih+penanda; T7 laba harian kasir cerminkan tukar+konversi satuan; T8 qty baik/rusak terpisah. S1 lunas invariant service; S2 replay idempoten terikat payload/aktor tanpa audit palsu; S3 tanggal kunci hari ini Jakarta; S4 notifikasi audience pemilik+kasir+Ramdan; S5 cap sinkron otomatis tanpa reaktivasi manual; S6 kunci saldo kanonis; S7 rusak alasan wajib+jejak stok rusak+penanda tinjauan Ramdan (bukan approval keras); S8 satuan/stok tersedia/sisa qty/semua produk tanpa LIMIT 500/error simpan isian; S9 laba grade pengganti; S10 pengakuan retur tanggal retur konsisten jurnal/laba per barang/rekap; S11 snapshot nama/SKU/grade/satuan/COGS pengganti. Suite: **1105 PASS, 2 gagal** = baseline 0.17.98 (Uji Otomatis + HPP ReportService), nol regresi. Belum dipasang staging; live tidak disentuh.
>
> **0.17.98: retur diproses kasir (25 Des, keputusan pengguna)** — retur tukar barang diproses KASIR di Meja Kasir/Dokumen (tombol Proses Retur pada penjualan lunas, form multi-pengganti 0.17.97) untuk penjualan lunas siapa pun; Admin operasional dan Ramdan (Owner) juga boleh, modal tetap hanya Ramdan. Marketing tidak lagi memproses (cap sb_create_sale_return dicabut dari sb_marketing, ditolak server-side) — hanya melihat riwayat retur penjualan miliknya. Retur penjualan belum lunas ditolak. Aturan nilai tetap: total harga bersih diretur, pengganti semua barang total sama persis, uang tidak kembali, retur baik masuk stok, pengganti berkurang, lantai modal non-Owner. Audit log mencatat pemroses + pemilik penjualan. Cap retur keluar dari owner_only_capabilities (administrator menerima cap operasionalnya saat Core diaktifkan ulang; sinkronisasi peran mencabut cap dari marketing tersimpan). Tes: kasir retur penjualan marketing lulus stok berubah, marketing proses ditolak, belum lunas ditolak, riwayat milik sendiri. Suite berdampingan baseline 0.17.97: **1081 PASS, 2 gagal** vs **1080 PASS, 2 gagal** (Uji Otomatis + HPP ReportService) — nol regresi. Belum dipasang staging; live tidak disentuh.
>
> **0.17.97: retur tukar dari total nilai retur (25 Des, keputusan pengguna)** — nilai retur = total harga bersih barang yang diretur (beli 5 retur 3, nilai tukar = total harga 3 itu); pengganti semua barang aktif boleh, beda jenis, banyak baris, total pengganti sama persis nilai retur, uang tidak kembali. Form retur kini banyak baris pengganti (+ tombol tambah, stok tampil) dengan hitungan langsung Nilai retur / Total pengganti / Sisa nilai belum terpakai bahasa awam; handler menerima replacements[] (format lama satu pengganti tetap jalan). Barang retur kondisi baik masuk lagi ke stok, stok pengganti berkurang, satu transaksi. Lantai modal pengganti dijaga: harga retail master di bawah modal ditolak non-Owner tanpa angka modal, Owner tetap boleh. Tes baru test_return_exchange_total_multi_replacement (beli 5 retur 3 tukar 2 beda jenis total sama, kurang/lebih ditolak, stok retur +3 pengganti -1/-1, bawah modal non-Owner ditolak Owner lulus). Suite berdampingan baseline 0.17.96: **1080 PASS, 2 gagal** vs **1079 PASS, 2 gagal** (Uji Otomatis + HPP ReportService) — nol regresi. Belum dipasang staging; live tidak disentuh.

> **0.17.96: sisa temuan audit dikerjakan (25 Des, perintah pengguna "kerjakan")** — T1 gerbang checkout non-Owner disamakan (Admin kasbon mati/sebagian/bawah modal ditolak, Owner Ramdan tetap haknya); T5 approve kasbon atomik+idempoten satu transaksi, batas kredit pelanggan ditegakkan (credit_limit 0 = belum diatur), surat jalan sesudah kasbon lunas. Retur tukar Rp0/pengganti nonaktif/satuan ditutup; cetak SJ/invoice/retur wp-admin cek lunas+kepemilikan. HPP per barang hanya penjualan lunas, revenue sesudah diskon dokumen, retur dikurangkan. Split plugin: pos_frontend dideklarasikan Marketing/Kasir, Core aktif sendiri menjelaskan plugin peran belum aktif, banner skema urutan benar + frontend Owner, PageManager tidak adopsi slug asing, Administrator tidak bisa angkat diri sb_owner/jabatan cap modal/cabut Owner, sb_finance legacy dicabut nilai stok+laporan keuangan, shift menghitung penerimaan meja kasir, impor CSV stok awal jurnal Dr 1104/Cr 3101 + gudang tak dikenal ditolak, target capaian bulan lunas. Absensi: cookie perangkat sesudah scan berhasil, satu perangkat satu karyawan (pemindai kasir/admin tetap sah), barcode toko baru wajib kuat; QR statis tetap keputusan produk. SbTime sapu sisa date() UTC; notifikasi target hanya bersangkutan+Ramdan; kartu penjualan marketing miliknya; data-attribute kredit/diskon POS dibuang (AJAX per pelanggan); rekap absensi karyawan biasa hanya miliknya; angka desimal Indonesia konsisten; gaji pokok hanya cap payroll Ramdan; label cetak/cap BATAL-DRAF, kolom jenis dokumen+pagination, retur cetak frontend, idempotensi retry pembayaran, lantai modal Rp1 ditutup. Tes baru AuditFixATest+AuditPlatformBTest+AuditHrUxCTest. Suite: **1079 PASS, 2 gagal** = 2 gagal baseline 0.17.95 persis (Uji Otomatis + HPP ReportService), nol regresi. Catatan pasang: cap administrator tersimpan berubah saat Core diaktifkan ulang (urutan banner skema); unique index device_token_hash ditahan sampai duplikat lama dibersihkan. Belum dipasang staging; live tidak disentuh.

> **0.17.95: perbaikan audit K1+K2+T2+T3+T4 (25 Des, keputusan pengguna)** — K1: semua jalur publish/checkout penjualan non-Owner menegakkan lantai modal (kasir/Admin tidak lagi bisa menerbitkan penjualan sendiri di bawah modal; pengecualian hanya pemegang `sb_manage_cost_price`/Ramdan) dan penjualan kasbon `menunggu_ramdan` tidak bisa diterbitkan lewat publish biasa, hanya lewat approve kasbon; pesan penolakan non-Owner tanpa angka modal. K2: tabel Laba per Barang/HPP di Laporan hanya untuk pemegang cap modal (Owner); kasir tetap melihat laba total kotor+bersih, modal satuan tidak lagi bisa dihitung dari laporan; HPP per barang kini mengonversi qty satuan non-dasar ke satuan dasar (mis. 1 ikat = 25 batang). T2: kasir hanya bisa void penjualan miliknya sendiri (handler tidak lagi meneruskan `sb_void_transaction` sebagai izin void milik orang lain; Owner/administrator tetap boleh semua) dan void menulis audit permanen `sale_void`. T3: stok keluar jalur lain (transfer, penyesuaian manual, opname, pengganti retur tukar) menghormati reservasi antrean kasir — yang boleh diambil hanya stok tersedia (gudang − ter-reservasi), penolakan menyebut rincian tersedia/gudang/ter-reservasi. T4: approve opname menghitung ulang selisih terhadap saldo kini (opname basi tidak lagi membuat stok negatif; item opname diperbarui ke angka yang benar-benar diposting) dan pembuat opname tidak boleh menyetujui opnamenya sendiri kecuali Owner (`sb_manage_cost_price`), konsisten segregasi PO. Dashboard ketik langsung: redirect kanonik WordPress dari slug halaman aplikasi ke beranda kini dibatalkan (`AppCanvas::should_block_canonical_to_home`), dan wp-admin memberi peringatan bila halaman depan situs menunjuk halaman aplikasi (tanpa mengubah pengaturan diam-diam). Tes baru `AuditK1T4Test` (8 cek). Suite VM dijalankan ulang berdampingan baseline 0.17.94 di jam yang sama: **1048 PASS, 2 gagal** vs baseline **1039 PASS, 2 gagal** (Uji Otomatis + HPP ReportService) — nol regresi baru. Belum dipasang staging; live tidak disentuh.

> **0.17.94: 5 bug UAT staging 25 Des diperbaiki** — (1) /dashboard/ akses langsung ke beranda: tidak ada kode plugin yang me-redirect ke home; akar yang terbukti dari kode adalah cache halaman menyajikan redirect basi dan update ZIP replace tidak menjalankan purge aktivasi — kini purge LiteSpeed sekali setiap versi berubah (`Plugin::maybe_purge_cache_on_version_change`) + penanda no-cache AppCanvas cadangan deteksi path URL, dan purge juga di aktivasi plugin role (`RolePlugin::activate`). (2) Angka modal tidak lagi bocor ke Marketing lewat pesan error diskon/master (hanya pemegang `sb_manage_cost_price`/Ramdan yang melihat angka; non-Owner "di bawah batas minimum"). (3) Stok tersedia vs fisik konsisten: pesan error menyebut rincian tersedia/gudang/ter-reservasi antrean kasir, badge POS menampilkan "Tersedia" (fisik − reservasi). (4) Nota/faktur/detail penjualan menampilkan subtotal kotor + Diskon Barang, baris Diskon Dokumen hanya bila > 0 (tidak lagi "Diskon Rp0"). (5) Tanggal dokumen POS/admin/frontend memakai `SbTime::today()/now()` zona toko Asia/Jakarta, bukan `date()` UTC yang dini hari WIB masih kemarin. Tes baru `Uat25DesFixTest`, assert pesan master di MarketingKasirFlowTest diperbarui. Suite VM: **1004 PASS, 8 gagal** — kedelapan gagal sama persis baseline 0.17.92, nol regresi baru. Belum dipasang staging; live tidak disentuh.

> **0.17.92: /kasir/ tampil tanpa CSS diperbaiki (25 Des)** — `sb_kasir` dan slug `kasir` ditambahkan ke `FrontendAssets` (sebelumnya tidak terdaftar, jadi stylesheet tidak pernah di-enqueue di /kasir/ dan halaman tampil polos dengan logo raksasa); `CashierWorkspaceFrontend` kini memanggil `SyncEngine::enqueue()` sebagai jaring pengaman, seperti SalesFrontend/DashboardFrontend. Tes regresi `test_kasir_needs_assets`.

> **0.17.91: gabungan meja kasir + antrean kasir + satu modal (25 Des)** — merge `develop` lokal (meja kasir 0.17.89) dengan `origin/develop` Itachi (antrean kasir 0.17.89 + satu modal 0.17.90), tanpa buang kode siapa pun, tanpa force-push. Perilaku gabungan yang diputuskan: Marketing buat nota/invoice → antrean kasir (`stock_pending=1`, qty ter-reservasi); kasir di meja baru `/kasir/` (4 tab: Antrean, Dokumen, Laba rekap harian, Absensi) terima uang lunas penuh → dalam transaksi yang sama stok keluar, jurnal HPP terposting, surat jalan otomatis terbit (supir kosong tulis tangan), kasir cetak nota/invoice + surat jalan + bukti bayar resmi bernomor `BB-SB/<tahun>/00001` (migrasi 043, dinomori ulang dari 041 karena 041 dipakai migrasi stok-antrean); kasbon/tempo — walau sudah di-approve Ramdan — TIDAK lagi mengeluarkan stok/surat jalan (pengecualian kasbon/Mitra di 0.17.89 Itachi dihapus; kasbon hanya jejak janji bayar, retur atas barang belum keluar ditolak, koreksinya void nota); kasir tidak berjualan di POS, tanpa shift; absensi wajib semua peran kecuali Admin; satu harga modal per barang 0.17.90 dipertahankan (modal Ramdan = HPP, audit + jurnal selisih stok). Koreksi merge: `checkout()` Marketing mengembalikan flag `auto_delivery_note` (surat jalan otomatis hanya di `releaseStock` sesudah lunas), `sale_stage` digabung (data lama SJ-sebelum-lunas tetap 2/4), `DeliveryNoteService::create()` ketat lunas saja. Uji Otomatis kini 13 pemeriksaan (pemeriksaan SJ-manual ganda dihapus, SJ otomatis sudah tercakup). Tes yang mengunci perilaku lama diperbarui dan disebutkan alasannya: helper retur/HPP/void memakai pelunasan tunai penuh sebagai pengganti kasbon-pelepas-stok; retur atas piutang kasbon/sebagian-bayar kini dites sebagai penolakan + void; void penjualan lunas tetap ditolak (koreksinya retur penuh). Suite VM: 1002 PASS, 8 gagal — kedelapan gagal itu sama persis dengan baseline `origin/develop` (995 PASS/8 gagal): Uji Otomatis laba_kasir, HPP laporan Gelombang2, HPP ReportService, GR Rp0 periode tertutup, addPayment periode tertutup, absensi Budi ×2, hitung dokumen dashboard. Belum dipasang/verifikasi staging.

> **0.17.89: meja kasir terpisah dari POS (25 Des)** — kasir tidak lagi berjualan di POS. Halaman baru `/kasir/` (`[sb_kasir]`, 4 tab: Antrean, Dokumen, Laba, Absensi) — Marketing pegang POS penjualan, kasir terima uang lunas penuh di antrean tagihan, surat jalan DITAHAN sampai penjualan lunas lalu diterbitkan kasir, bukti terima uang resmi bernomor `BB-SB/<tahun>/00001`, laba hanya rekap harian total saja (uang masuk per cara bayar, revenue/HPP/laba kotor, kasbon dan retur terpisah), absensi wajib semua peran kecuali Admin (scan QR dipertahankan). **1003 tes lulus exit 0** (VM; 6 gagal lama yang sudah ada di 0.17.88). Belum dipasang/verifikasi staging.

> **0.17.90: satu harga modal per barang (25 Des)** — akar UAT jual Rp15.000 ditolak "di bawah modal Rp42.143" padahal modal master sudah dibetulkan Ramdan Rp10.000: ada dua angka modal (cost_price master vs avg_cost HPP penerimaan) dan yang dipakai avg_cost. Kini SATU modal: cost_price modal Ramdan adalah satu-satunya modal/HPP, avg_cost cerminnya — disamakan saat barang dibuat, Ramdan mengubah modal, stok awal, dan penerimaan barang merata-rata modal (hasil rata-rata jadi modal baru). Ramdan ubah modal → HPP ikut, audit `product_cost_change`, jurnal selisih nilai stok (qty × selisih modal, 1104 Persediaan vs 5107 Beban Selisih Stok) dalam satu transaksi; tanpa stok tidak ada jurnal. Handler peran lain membuang kunci cost_price agar tidak mengira modal diubah. Migration_042 menyatukan data lama (modal Ramdan > 0 menang, modal kosong mengambil avg/harga beli terakhir; migrasi tidak menjurnal selisih lama) — migrasi jalan saat plugin di-AKTIFKAN, sesudah update nonaktifkan lalu aktifkan lagi sekali. Tes baru SingleCostPrice (6 cek, termasuk kasus persis UAT 42.143 vs 10.000). Suite VM: 995 PASS, 8 gagal yang sama persis di baseline 0.17.89 (batas tanggal UTC/Jakarta dini hari, bukan regresi). Belum dipasang staging/live.
>
> **0.17.89: alur nota/invoice Marketing → antrean kasir → lunas → stok + surat jalan keluar → kasir cetak (24 Des)** — keputusan pengguna sesudah audit alur: satu POS beda tombol per peran, bukan dua kali kerja. Marketing membuat nota/invoice, dokumen masuk antrean kasir (`stock_pending=1`, qty ter-reservasi agar barang sama tidak dijanjikan dua kali; stok kurang tetap ditolak saat nota dibuat), Marketing tidak menerima uang dan tidak mencetak. Kasir menerima lunas penuh → dalam transaksi yang sama stok keluar, jurnal HPP terposting, surat jalan otomatis terbit (supir kosong tulis tangan), lalu kasir mencetak nota/invoice + surat jalan. Kasbon/tempo sah yang menutup sisa tagihan (sudah di-approve Ramdan) juga mengeluarkan stok + surat jalan; kasbon sebagian tidak. Dokumen Rp0 langsung lunas + stok keluar. Surat jalan manual yang lolos gerbang kasbon/Mitra ikut mengeluarkan stok sekali saja. Void antrean tidak mengembalikan stok yang belum keluar; retur ditolak sebelum stok keluar. Jurnal penjualan/piutang tetap saat nota terbit, HPP saat barang keluar. Migration_041 menambah `sb_sales.stock_pending` + `auto_delivery_note` (default 0, dokumen lama aman tanpa backfill) — migrasi jalan saat plugin di-AKTIFKAN, jadi sesudah update nonaktifkan lalu aktifkan lagi sekali. Uji Otomatis + Peta Alur mengikuti alur baru. **1032 tes lulus exit 0** (VM). Belum dipasang staging/live.
>
> **0.17.88: izin file ZIP plugin dipaksa 0644/0755 (24 Des)** — akar dashboard staging tanpa CSS/logo raksasa: file VM berizin 0660 tersimpan apa adanya di ZIP, hasil extract cPanel ikut 0660, URL publik `assets/css/sb-frontend.css` kena 403. `tools/build-plugin-packages.php` kini memaksa external attributes Unix setiap entri ZIP (file 0100644, folder 040755, termasuk folder akar paket) via `ZipArchive::setExternalAttributesName`, apa pun izin lokal, dan gagal keras bila pengaturan izin gagal. Tes regresi izin ZIP di PluginSplitTest. **1031 tes lulus exit 0** (VM). Tanpa migrasi/capability baru, tanpa perubahan kode aplikasi.
>
> **0.17.87: logo gerbang POS tidak raksasa (24 Des)** — keluhan staging: logo besar sekali sebelum masuk kasir, UI gerbang kacau. Gerbang login/shift POS tidak memakai `.sb-app` sehingga batas `img` aplikasi tidak berlaku dan CSS tema/Elementor dari `wp_head()` bisa menimpa ukuran logo inline. Wrapper login+shift kini berclass `sb-pos-gate`, logo berclass `sb-pos-gate-logo` (atribut 64x64), aturan `!important` maks 64px proporsional + kartu gerbang terkunci 420/480px tanpa overflow dicetak inline sesudah `wp_head()` di wrapper fullscreen dan di `sb-frontend.css`. Alur login/shift/data tidak berubah. Tes regresi logo gerbang di KasirUiUxTest. **1030 tes lulus exit 0** (VM). Tanpa migrasi/capability baru.

> **0.17.86: POS bisa scroll lagi (24 Des)** — regresi 0.17.83/84: kategori grid membungkus (~70 kategori) memenuhi kolom katalog, `#sb-pos-app` height:100dvh + overflow hidden mengunci halaman dan grid produk terjepit habis (area produk kosong hitam di staging 0.17.85). Kategori kembali pill satu baris scroll-x, halaman scroll normal dan grid produk mengalir mengikuti halaman, panel kanan sticky setinggi layar dengan scroll sendiri, pembayaran sticky di bawahnya; layar sempit menumpuk dengan pembayaran tetap sticky. Tes regresi scroll POS di KasirUiUxTest. **1030 tes lulus exit 0** (VM). Tanpa migrasi/capability baru.

> **0.17.85: perbaikan UI dashboard tanpa CSS (24 Des)** — regresi staging sesudah pemecahan plugin: dashboard Owner tampil tanpa stylesheet aplikasi (logo raksasa, menu teks polos) padahal markup shortcode ter-render. Stylesheet kini di-enqueue dari dua jalur: deteksi halaman di `wp_enqueue_scripts` (ditambah fallback slug dari path URL + queried object bila global `$post` tidak menunjuk halaman aplikasi) dan jaring pengaman `FrontendAssets::enqueue_style()` dari `SyncEngine::enqueue()` yang dipanggil setiap render shortcode front-end, sehingga CSS pasti termuat walau deteksi halaman gagal. Tes regresi path fallback + enqueue shortcode + paket Core tidak mengecualikan `assets`. Tanpa migrasi/capability baru. Belum dipasang staging/live.

Sistem inventory, kasir (POS), dan invoice untuk **Sagara Baja** — toko material dan logistik bangunan di Setu, Bekasi. Dibangun sebagai plugin WordPress kustom dengan tabel database sendiri (prefix `wp_sb_*`), tanpa dependensi WooCommerce.

> **0.17.84: pemilihan grade POS (24 Des)** — POS kasir + marketing ada baris Grade (Semua Grade + tiap ketebalan dari master), grade terpilih kuning jelas menyaring kartu gabung kategori+pencarian; badge kartu Grade X mm, keranjang grade kuning per barang, nota/invoice/surat jalan mencetak Grade X mm. Tanpa migrasi/capability baru. Belum dipasang staging/live.
> 
> **0.17.81: filter grade + UI kasir rapi (24 Des)** — filter Grade/Ketebalan (opsi dari master barang + tanpa ketebalan) di modul Laba (tabel Laba per Barang baru: qty/penjualan/HPP rata-rata saat ini/laba per barang), daftar PO, dan daftar penjualan/riwayat kasir. UI kasir: POS + dashboard satu font sistem, lebar penuh 1280, logo 34px, tombol/tautan min 44px, font min 13px, header membungkus, panel kanan + grid produk bisa scroll, layar kecil menumpuk dan halaman bisa scroll (body tidak terkunci). **1028 tes lulus exit 0**. Tanpa migrasi/capability baru. Belum dipasang staging/live.
> 
> **0.17.80: Owner boleh approve PO sendiri (keputusan pengguna 24 Des)** — Ramdan (peran `sb_owner`) boleh membuat PO dan menyetujuinya sendiri, termasuk PO hasil editan terakhirnya; pengecualian segregasi hanya Owner, peran lain (Marketing, kasir approve sementara, administrator) tetap tidak boleh menyetujui PO buatan/editannya sendiri, kasir tetap boleh approve sementara PO orang lain. Self-approve Owner tercatat di audit `po_approve_sendiri_owner`. **1027 tes lulus exit 0**. Tanpa migrasi/capability baru. Belum dipasang staging/live.
>
> **0.17.79: fix UAT 24 Des** — harga jual master di bawah modal tanpa diskon kini ditolak dengan pesan akurat (harga jual vs modal per satuan, harga master salah, minta Ramdan betulkan; tidak lagi menyuruh kurangi diskon yang tidak ada); penolakan karena diskon tetap pesan sesudah diskon. Panel kanan POS bisa di-scroll (overflow-y auto + min-height 0), grid produk min-height 0. **1026 tes lulus exit 0**. Tanpa migrasi/capability baru. Belum dipasang staging/live.
>
> **0.17.78: **audit pemecahan 0.17.77** (24 Des 2026) — suite awal 1020 lulus/1 gagal (GLOB_BRACE tidak portabel), sesudah fix **1025 tes lulus exit 0**. Dipulihkan dari monolit 0.17.70/0.17.71 yang tidak ikut basis split: purge LiteSpeed saat aktivasi Core + shift terbuka dilanjutkan (open_or_resume, endpoint POS, ShiftResumeTest terdaftar lagi; no-cache halaman aplikasi ternyata sudah utuh di develop). Migrasi jabatan Driver/Kenek tidak lagi ikut mengubah jabatan Gudang/Keuangan ke Karyawan. Paket Core tidak lagi memuat compro-v2/.github. Tanpa migrasi/capability baru. Belum dipasang staging/live; main/dev tertinggal (kehilangan no-cache + ShiftResumeTest + compro-v2) — samakan lewat merge develop, jangan push langsung.
>
> **Status lokal 24 Des 2026: 0.17.77 perbaikan re-UAT tombol Terbitkan ganda + gerbang shift POS di atas 0.17.76 perbaikan UAT B1-B5, 0.17.75 absensi tanpa koordinat di
> atas scanner QR robust 0.17.74, tampilan per role 0.17.73, dan
> pemecahan plugin 0.17.72, basis monolit 0.17.69 (`d4d4360`), suite
> 1021 tes lulus VM exit 0; belum di-push, belum dipasang.** Absensi
> utama admin/kasir men-scan QR karyawan; karyawan juga bisa login
> lalu men-scan barcode toko untuk dirinya sendiri. Tidak ada GPS,
> lintang/bujur, atau radius: form barcode cukup nama + nilai,
> pengaturan GPS admin dihapus, dan kolom lokasi lama di database
> dipertahankan hanya demi data lama tanpa divalidasi/ditampilkan.
> Scanner kamera
> mencoba BarcodeDetector lalu jsQR sebagai fallback nyata, varian
> frame penuh/crop tengah/rotasi dengan inversionAttempts attemptBoth,
> kamera ideal 1280x720 + fokus kontinu bila didukung, dan status
> kamera/mencari/terbaca/ditolak/library gagal yang jelas; berlaku
> untuk QR karyawan dan barcode toko mandiri. Dashboard Owner fokus persetujuan/laporan/target/
> penggajian/pengaturan/audit; Admin operasional karyawan/absensi/
> stok/opname/pembelian/bayar supplier/kas-jurnal; Marketing PO/
> penjualan/stok/pelanggan/target/absensi; Kasir POS besar + terima
> uang/riwayat/laba/shift/persetujuan sementara/scan/absensi;
> Karyawan absensi besar + riwayat-izin/profil (kasbon-lembur/tugas
> pengiriman hanya bila capability/halaman lama memang memberi akses).
> Navigasi, submenu wp-admin, landing login, warna aksen, dan judul
> mengikuti role + capability + plugin role aktif; multi-role digabung
> tanpa duplikat. Aktivasi tidak mengubah Beranda/company profile.
> Nomor 0.17.72 dipakai agar tidak bentrok dengan
> monolit 0.17.70/0.17.71 di develop — perubahan dua versi itu TIDAK
> ikut paket ini. Struktur paket: `sagara-baja-core` +
> `sagara-baja-owner` + `sagara-baja-admin` + `sagara-baja-marketing` +
> `sagara-baja-kasir` + `sagara-baja-karyawan`. Core memegang
> database/migration/role/service/repository/aturan bisnis; plugin role
> mendaftarkan permukaan dashboard/menu/halaman/handler role tersebut
> melalui registry anti-duplikasi. Tidak ada plugin
> Gudang/Keuangan/Driver/Kenek: fungsi gudang/keuangan masuk
> Admin/Owner, Driver/Kenek adalah jabatan Karyawan. Role lama
> Driver/Kenek dimigrasikan ke Karyawan saat Core diaktifkan;
> Gudang/Keuangan disembunyikan dari pemilih tetapi tidak otomatis
> dinaikkan ke Admin dan wajib ditinjau per akun. Slug menu, shortcode,
> URL frontend, action, nonce, capability, tabel, dan option lama
> dipertahankan, termasuk Uji Otomatis/Peta Alur/Kosongkan Data Uji
> (Owner/Admin) dan approve PO sementara Kasir. Buat enam ZIP dengan
> `php tools/build-plugin-packages.php`. Staging menjalankan enam plugin
> split 0.17.76 aktif dengan monolit 0.17.69 nonaktif (re-UAT
> 24 Des 2026); 0.17.77 lokal siap dipasang ke staging, live belum
> disentuh.
> 0.17.76 memperbaiki temuan UAT 0.17.75: produk satuan dasar langsung
> bisa dijual POS dengan harga master terisi; tile/submenu Kendaraan,
> Stock Opname, dan Peta Alur tampil untuk Owner/Admin/Administrator
> sesuai capability (payroll/target tetap hanya Owner); audit log
> ditampilkan WIB dari penyimpanan UTC; ringkasan absensi berbasis
> karyawan aktif; pratinjau Kosongkan Data Uji merinci baris per tabel
> dan Penjualan Hari Ini memakai tanggal Asia/Jakarta.
0.17.69: **Kosongkan Data Uji khusus staging** (keputusan pengguna 22 Des 2026: staging dikosongkan seperti live agar uji mulai dari nol) — kartu merah di halaman **Uji Otomatis** (`/uji-otomatis/` + submenu wp-admin) hanya untuk **Owner/Admin** (`sb_wipe_test_data` baru) dan hanya tampil di situs staging. Konfirmasi dua langkah: **ketik persis `KOSONGKAN`** untuk mengaktifkan tombol hapus, lalu klik; pratinjau jumlah per kelompok tampil sebelum hapus dan hasil terhapus per kelompok sesudahnya. Menghapus seluruh data operasional sampai 0 dalam satu transaksi (urutan anak-sebelum-induk): produk, karyawan, penjualan/pembelian, jurnal, stok/mutasi/opname, retur, surat jalan, absensi/izin/lembur, penggajian/kasbon/target, pelanggan/supplier/kendaraan, shift, kunci idempotensi; penomoran dokumen direset 0 dan riwayat notifikasi dibersihkan. TIDAK menghapus user WP, tema, halaman, pengaturan toko, capability/role, master akun/kategori/satuan/konversi/gudang/jabatan/komponen gaji, dan audit log — pengosongan dicatat ke audit log (`wipe_test_data`, jumlah per kelompok) di transaksi yang sama (gagal catat = batal). Pengaman server berlapis: capability + situs wajib staging (judul mengandung STAGING atau domain `staging.*`) + kata konfirmasi persis — di live tombol tidak tampil DAN request langsung ditolak server. Tanpa migrasi; capability baru — nonaktifkan-aktifkan sekali sesudah update staging. Belum dipasang di situs mana pun.
0.17.68: **label pipa Peta Alur tidak lagi tertutup kotak + POS selebar halaman lain** (verifikasi staging 22 Des: node sudah besar lebar sama, tetapi 5 label pipa tertutup kotak — pesanan, nota + surat jalan, PO disetujui, gaji + target, bayar supplier — dan POS layar-penuh tidak sama lebar halaman lain) — akar label tertutup: SVG pipa digambar sebelum node dan node z-index 1 sehingga label berada di bawah kotak; kini label dirender di **lapisan SVG terpisah paling atas (z-index 3)** dengan **latar pill putih solid**, posisi tepat di **tengah celah antar tepi node** (bukan menempel kotak, geser bergantian lama dihapus). POS kini container **1280px margin sama** seperti halaman aplikasi lain (sebelumnya membentang selebar monitor). Tanpa migrasi/capability baru. Redesign total Peta Alur (screenshot pengguna "ini kusut"): pipa **ortogonal siku rapi** horizontal-vertikal gaya n8n (kurva menyilang dihapus), node berurutan kiri→kanan mengikuti alur utama (Konsumen→Marketing→Kasir→Stok/Jurnal; Marketing→Ramdan→Supplier→Stok; Ramdan→Penggajian), Ramdan pindah baris tengah, pipa silang jarak jauh Marketing→Penggajian dibuang (bonus lewat Ramdan→Penggajian), pipa panjang lewat jalur atas/bawah kanvas, label di segmen lurus, jarak antar node lebih lega.
0.17.67: **Audit UI/UX semua halaman aplikasi** (keluhan pengguna 22 Des: Peta Alur kekecilan dipadatkan ke tengah, "buat aja lebar kaya yg lain", audit UI/UX) — SATU lebar penuh 1280px sama untuk semua halaman (dashboard, POS, penjualan, stok, pembelian, karyawan, penggajian, laporan, pengaturan, scan, uji otomatis, peta alur; inline 1100px di 7 halaman + scan sempit 680px + peta-alur khusus 1400px dihapus), kartu/form sempit 560-760px kini memakai lebar halaman, node Peta Alur lebih besar terbaca (judul 17px, tugas 14.5px, label pipa 13px, kanvas min 640px), font minimum 13px (label 11-12px lama dinaikkan), tombol/input min 44px seragam termasuk POS, tabel gulir horizontal rapi anti-meluber, POS dua kolom menumpuk di HP, margin body tema dihapus di halaman aplikasi. Tanpa migrasi/capability baru.
> **Status (24 Des 2026): paket lokal 0.17.77** (suite 1021 tes lulus VM exit 0).
> Staging terpasang enam plugin split 0.17.76 aktif, monolit 0.17.69 nonaktif; 0.17.77 dipasang staging dulu, live sesudah persetujuan user.
> 0.17.77 memperbaiki re-UAT 0.17.76: satu tombol Terbitkan per draf
> (atribut hidden tidak lagi dikalahkan display tombol) dengan
> konfirmasi dua langkah tetap, dan gerbang /pos/ mengenali shift
> terbuka milik user login sendiri walau ada shift user lain, halaman
> POS no-cache agar gerbang tidak basi.
> 0.17.66: **Peta Alur memakai shell aplikasi penuh** — akar logo raksasa/menu tautan polos/konten sempit di staging: slug `peta-alur` + shortcode `sb_flow_map` (dan `uji-otomatis`/`sb_self_test`) belum terdaftar di FrontendAssets sehingga CSS aplikasi + template kanvas tidak termuat di halaman itu; kini terdaftar, header logo kecil + menu rapi sama seperti dashboard, container diagram lebar 1400px margin aman, label pipa disingkat (≤18 karakter) posisi bergantian sepanjang pipa dengan latar halo. Tanpa migrasi/capability baru.
> 0.17.65: **kerapihan tampilan** (keluhan pengguna 22 Des: berantakan, font tidak seragam, konten kepotong, logo kegedean) — Peta Alur node **grid 4×3 sejajar rapi** (kanvas tetap 1180px yang kepotong di container dihapus), pipa digambar JS dari posisi node nyata + label digeser bergantian anti-tumpuk, jarak konsisten, HP tumpuk vertikal; **font seragam** satu keluarga sistem di semua halaman aplikasi (judul 22/16, isi 15, tabel/tombol/label 14, kecil 13) menang atas gaya inline lama; **margin penuh** container max 1200px padding clamp 16–36px, tanpa overflow horizontal; **logo diperkecil** header 44→34px (HP 30px), kartu login maks 44px, dashboard/pengaturan maks 40px. Tanpa migrasi/capability baru.
> 0.17.64: halaman **Peta Alur** gaya n8n (Owner/Admin saja, `sb_view_flow_map`) — tile Dashboard + halaman depan `/peta-alur/`: diagram node + pipa animasi aliran data antar akun (Konsumen → Marketing → Kasir → Ramdan → Supplier/Gudang → Stok, Jurnal/Laporan/Laba, Penggajian), tiap node berisi tugas bahasa sederhana, pipa berlabel data yang mengalir (penjualan, uang lunas, PO, barang, absensi, bonus) dengan titik mengalir, klik node menyorot pipa terkait + penjelasan singkat, warna putih-biru kuning aksen, HP tumpuk vertikal, tanpa library berat. Tanpa migrasi; capability baru — nonaktifkan-aktifkan sekali sesudah update.
> 0.17.63: tombol **Uji Otomatis** (Owner/Admin saja, `sb_run_self_test`) — tile Dashboard + halaman depan `/uji-otomatis/` (submenu wp-admin cadangan untuk Owner/administrator): sekali klik menjalankan alur nyata Marketing buat penjualan, surat jalan terbit, bayar sebagian ditolak, kasir terima lunas, retur tukar beda barang nilai sama, target + bonus Marketing, laba tampil kasir, harga di bawah modal ditolak, stok kurang ditolak, PO Marketing di-approve Ramdan + approve sementara kasir, dan scan QR absensi — hasil hijau/merah per fitur bahasa sederhana + ringkasan X/Y lulus + waktu. Data uji berlabel jelas "UJI OTOMATIS" (barang/pelanggan/supplier/karyawan uji) dibuat khusus lalu **dibersihkan otomatis** (rollback transaksi per kelompok; pemeriksaan terakhir membuktikan tidak ada sisa), stok barang asli tidak berubah, aman dijalankan berulang. Sekalian perbaikan: kartu laba dashboard kasir/Owner kini benar-benar tampil (ReportService dipanggil tanpa PeriodService sehingga selalu gagal diam-diam). Tanpa migrasi; capability baru — nonaktifkan-aktifkan sekali sesudah update.
> 0.17.62: retur tukar boleh **beda barang asal nilai sama**; **kasbon tidak dianjurkan** — pilihan kasbon disembunyikan dari Marketing, hanya Ramdan mengaktifkan di Pengaturan (approve Ramdan tetap); Marketing **gaji + target tanpa komisi** — form target di dashboard Ramdan (target/bulan + bonus **persen dari kelebihan**, capaian **penjualan lunas saja**, bonus masuk bruto gaji + slip), Marketing lihat progres sendiri; **kasir scan QR absensi** semua karyawan termasuk Marketing + dirinya; kasir **langsung terima uang tanpa shift** (fitur shift tetap ada, tidak menghalangi); Ramdan tidak di tempat kasir boleh **approve sementara PO + kasbon** (audit `*_approve_sementara_kasir`, pembuat tetap tidak bisa approve sendiri); **penggajian hanya Ramdan** (cap dicabut dari Keuangan, administrator WP tidak menerima). Migration_040 (sb_sales_targets + payroll_items.bonus_amount).
> 0.17.61: **alur peran baru** — konsumen beli ke **Marketing** (2 user, penjualan+PO hanya punya sendiri, diskon fleksibel teraudit tapi tidak boleh di bawah modal, stok kurang ditolak, boleh tambah pelanggan, lihat jumlah stok tanpa modal, retur tukar barang uang tidak kembali); **Kasir** terima uang harus **lunas** (tempo hanya kasbon disetujui Ramdan), riwayat transaksi, laba kotor+bersih, cetak; surat jalan terbit bareng invoice, supir tulis tangan; **Ramdan** approve PO+kasbon, harga modal hanya Ramdan, kerjaan Gudang/Keuangan di Owner. Void hanya Ramdan+kasir. Migration_039 (created_by penjualan, status approve kasbon, jenis retur tukar).
> 0.17.60: form Tambah Karyawan wp-admin bisa **membuat akun login sekalian**
> (centang khusus Owner: username + email + centang peran Sagara, kata sandi acak
> ditampilkan sekali sesudah simpan, tanpa email notifikasi, akun langsung tertaut,
> rollback bila simpan karyawan gagal); penanda daftar karyawan jadi
> **"Belum tertaut akun"** (wp-admin + frontend, karyawan aktif saja di wp-admin);
> peringatan ringan sesudah simpan bila jabatan dan peran akun tertaut tidak selaras.
> Tanpa migrasi/capability baru.
> 0.17.59: UI **Impor Barang** dari CSV (Sagara Baja → Impor Barang,
> Owner/Admin): upload → pratinjau ringkasan (baris siap/dilewati, total
> qty + nilai modal, 5 baris pertama) → konfirmasi dua langkah → hasil
> per baris; SKU lama dilewati tidak ditimpa, contoh CSV bisa diunduh,
> parser tahan BOM/titik-koma/angka Indonesia. Tanpa migrasi.
> 0.17.58: UX pass bahasa awam — penjelasan satu kalimat tiap halaman,
> label tile "Kasir (POS)"/"Hitung Stok (Opname)", Draft→"Draf (belum dikirim)",
> empty state berlangkah berikut, buat ulang QR konfirmasi dua langkah,
> tombol/input target sentuh 44px. Tanpa ubah logika/capability/migrasi.
> 0.17.57: impor CSV produk mendukung kolom `thickness_mm` opsional (dinormalisasi
> '1,5 mm' → 1.5, kosong = NULL, non-angka/negatif ditolak per baris) untuk
> persiapan impor data stok aktual 21 Des 2026.
> 0.17.56: warna ketebalan **1,5 mm = oranye** (#F97316) sesuai keputusan pengguna
> 21 Des 2026 (0,8 kuning, 1 merah, 1,2 biru, 1,5 oranye, 2 putih); 1,6 oranye lama
> dipertahankan, 3/4 mm tetap tanpa warna menunggu keputusan.
> 0.17.55: konfirmasi tombol Terbitkan draf jadi **dua langkah inline**
> ("Terbitkan" → "Yakin? [Ya, Terbitkan] [Batal]") di daftar Penjualan wp-admin +
> detail /penjualan/, menggantikan confirm() native (keputusan user 21 Des 2026);
> tanpa JS tombol submit langsung tetap tampil. Handler/nonce/capability tidak berubah.
> 0.17.54: tombol **Terbitkan** untuk draf penjualan — dulu draf wp-admin tidak bisa
> diterbitkan dari UI mana pun (handler ada, tombol tidak dirender). Kini ada di daftar
> Penjualan wp-admin dan detail /penjualan/ frontend, hanya status draft +
> sb_process_sale, gerbang shift tetap berlaku; pembayaran dicatat sesudah terbit.
> 0.17.53: QR absensi unik OTOMATIS per karyawan (Migration_038 + backfill karyawan lama) —
> admin tidak membuat barcode manual lagi; alur utama admin men-scan QR karyawan dari
> /scan-absensi/ (kamera HP + fallback manual), QR bisa dilihat/diunduh/dicetak di detail
> karyawan dan dibuat ulang Owner/Admin (kode lama mati). Scan mandiri karyawan tetap ada.
> **Migration_038 — nonaktifkan-aktifkan plugin sekali sesudah update.**
> 0.17.52: jalan pintas dashboard per peran dilengkapi tile Katalog Produk + Stock Opname,
> UI stock opname (tab Opname di /stok/: draf Gudang, persetujuan Owner/Admin), dan form
> jurnal pembalik di wp-admin Jurnal. Capability persetujuan opname baru — nonaktifkan-aktifkan
> plugin sekali sesudah update agar peran tersimpan menerimanya.
> Audit menyeluruh Naufal tuntas (18 TINGGI + 61 SEDANG + 50 RENDAH, 0.17.23–0.17.40);
> bug uji menyeluruh staging B1–B8 selesai di 0.17.47–0.17.50; 0.17.51 membenarkan nama
> Penerima di surat jalan/invoice/nota, dropdown Akun Login form karyawan, dan halaman error simpan karyawan.

## Situs terpasang & alur rilis

| Situs | Isi | Versi plugin |
|---|---|---|
| https://sagarabaja.com (live) | Company profile publik (tema `sagara-baja-compro`, katalog 24 produk); aplikasi (`/dashboard/`, `/pos/`, dst.) hanya untuk login; data bersih tanpa dummy | 0.17.53 |
| https://staging.sagarabaja.com | Uji coba dengan data dummy + akun uji per peran; label merah **STAGING** | 0.17.54 |

Alur rilis: kembangkan di `develop` → pasang & uji di **staging** → laporkan hasil →
naik ke **live** hanya sesudah persetujuan eksplisit user. Di wp-admin live ada menu
**WP Staging** (khusus Administrator) yang membuka staging di tab baru; di staging ada
label merah STAGING + menu **← Kembali ke Live**. Migrasi/capability baru hanya berjalan
saat plugin **diaktifkan**: sesudah update yang membawa migrasi, nonaktifkan lalu aktifkan
lagi sekali. Catatan: aktivasi plugin menyetel Dashboard sebagai halaman depan — di live
kembalikan Pengaturan → Membaca → halaman depan **Beranda** (company profile) sesudahnya.

Email: hosting menonaktifkan `mail()` PHP, jadi kedua situs memakai SMTP
(`noreply@sagarabaja.com` via FluentSMTP). Pembayaran non-tunai (transfer/QRIS/kasbon)
cukup dicatat metodenya — **tanpa payment gateway** (keputusan user 14 Des 2026).
Kas awal shift bisa ditetapkan tetap oleh Owner di Pengaturan; form buka/tutup shift
cukup satu kolom jumlah total.

Dokumen lain: [PROGRESS.md](PROGRESS.md) (status & riwayat), [INSTALL.md](INSTALL.md)
(panduan instalasi). Panduan pengguna + checklist demo masih versi 0.17.21.

<details><summary>Riwayat versi ringkas (0.17.18–0.17.52)</summary>

Ringkas perjalanan versi terakhir: 0.17.18 anti submit dobel + penutupan periode + shift (suite 762), 0.17.19 persetujuan/jabatan/sinkron/error (808), 0.17.20 Marketing bisa lihat stok + peran Gudang/Keuangan bisa diberikan lewat UI (808), 0.17.21 kelompok RENDAH tuntas + Migration_033 (819 di VM), 0.17.22 perbaikan deadlock draft PO bersamaan (825 di VM), 0.17.23 T-01 Harga Pokok kartu stok digerbangi `sb_view_stock_value` (Owner/Admin/Keuangan) + T-02 batas kredit hanya Owner/Admin ber-audit dan gerbang SJ terhadap total piutang + T-03 diskon baris tercatat audit (835 di VM), 0.17.24 T-04 pengedit terakhir PO tidak bisa menyetujui + T-05 laba rugi periode tertutup tidak nol + T-06 jurnal pembalik manual hanya biaya manual (838 di VM), 0.17.25 balapan T-07 edit item gaji vs kunci + T-08 tutup periode vs posting jurnal + T-13 urutan kunci saldo kanonis (841 di VM), 0.17.26 idempotensi T-09 pelunasan hutang + T-10 surat jalan/kasbon/lembur/izin (844 di VM), 0.17.27 fondasi T-11 error tiap statement migrasi + kunci migrasi dan T-12 hasil START/COMMIT/ROLLBACK diperiksa (846 di VM), 0.17.28 T-14 seeder dummy hanya instalasi kosong + T-15 peran jabatan kustom bisa diberikan + T-16 form payroll komponen otomatis read-only + T-17 Owner tidak bisa menyentuh administrator + T-18 nonaktifkan karyawan mencabut peran login (851 di VM), 0.17.29 SEDANG Tema 1 absensi: titik/barcode/radius hanya Owner (nilai+koordinat tidak lagi dibagikan ke staf), jeda minimum scan masuk→pulang 5 menit, absensi manual backdate wajib alasan + audit dan tidak untuk diri sendiri, koreksi jam absensi manajer beralasan + audit (856 di VM), 0.17.30 SEDANG Tema 2 lampiran/dokumen: lampiran izin/sakit + dokumen karyawan bernama acak 128-bit, folder uploads/sb-leaves + sb-employee-docs dilindungi index/.htaccess/web.config, unduhan lampiran hanya handler ber-capability+nonce (URL publik dicabut), alasan izin hanya manajer/HR/Owner/Admin atau pemiliknya (861 di VM), 0.17.31 SEDANG Tema 3 bypass gaji sendiri ditutup: Admin tidak bisa melepas/menautkan akun loginnya sendiri, gaji data yang pernah tertaut ke Admin tetap terkunci walau tautan dilepas Owner (riwayat tautan + audit), perubahan gaji pokok ber-audit pelaku di semua jalur (864 di VM; tanpa migrasi/capability baru)., 0.17.32 SEDANG Tema 4 transfer/QRIS checkout wajib lunas penuh di server (sebagian/nol ditolak rollback; tunai sebagian/kasbon/pelunasan piutang bertahap tetap sah) (869 di VM; tanpa migrasi/capability baru)., 0.17.33 SEDANG Tema 5 gudang fiktif/nonaktif ditolak semua jalur stok/shift/PO/GR/opname/penjualan (pembalik dokumen lama tetap bisa) + gerbang shift checkout FOR UPDATE anti race tutup shift (873 di VM; tanpa migrasi/capability baru)., 0.17.34 SEDANG Tema 6 konsentrasi hak: master pelanggan hanya sb_process_sale (URL langsung Marketing tertutup), hapus master sb_delete_master Owner/Admin, harga beli PO sb_view_purchase_price Owner/Admin/Keuangan/Marketing termasuk cetak, adjust Gudang terverifikasi beralasan+audit, konsentrasi Keuangan dicatat risiko diterima (878 di VM; 2 capability baru — nonaktifkan-aktifkan sekali sesudah pull). 0.17.35 SEDANG Tema 7 payroll: lembur masa depan ditolak, persetujuan wajib absensi masuk dan lembur lama tanpa absensi tidak dibayar, tarif lembur di-snapshot saat persetujuan (Migration_035), potongan otomatis terpotong sebagian tercatat expected_amount dan tampil di slip, BPJS/PPh 21 legacy+komponen anti-dobel, konfigurasi payroll ber-UI dan tidak terhapus simpan umum, slip merinci komponen dinamis; kasbon tanpa batas/pelunasan di luar gaji tertahan kebijakan Owner (886 di VM; Migration_035 — nonaktifkan-aktifkan sekali sesudah pull). 0.17.36 SEDANG Tema 8 database/kinerja: unique barcode/konversi/opname/surat jalan + 9 index komposit + konversi ENGINE InnoDB (Migration_036, duplikat lama gagal keras berdetail log), laporan keuangan agregasi GROUP BY SQL, dump SQL basi (termasuk yang memuat wp_options) dihapus dari repo — data dummy lewat seeder, uang/qty DECIMAL dihitung integer berskala; FK/CHECK menyeluruh + normalisasi timestamp tertahan beralasan di PROGRESS (892 di VM; Migration_036 — nonaktifkan-aktifkan sekali sesudah pull). 0.17.37 SEDANG Tema 9 frontend: innerHTML keranjang POS di-escape, total layar berskala persis server (tidak selisih Rp1), kas buka/tutup shift negatif ditolak server+UI (896 di VM; tanpa migrasi baru) — Batch C Tema 7–9 selesai. 0.17.38 RENDAH Batch A: guard ABSPATH di 14 file terakhir (13 plugin + snippet WPCode), cookie device token absensi HttpOnly + SameSite=Lax + Secure bila HTTPS, sapu capability mati/tak terjangkau (`sb_view_own_data` tetap dicadangkan terdokumentasi; grant invoice/nota Keuangan yang tidak membuka jalur mana pun dicatat menunggu keputusan Owner) (900 di VM; tanpa migrasi/capability baru). 0.17.39 RENDAH Batch B: 12 query daftar front-end/wp-admin dari `SELECT *` jadi kolom eksplisit (token checkout + kolom audit sensitif tidak ikut terkirim), batas kredit negatif ditolak, `vat_rate_pct` di-clamp 0–100, timezone pengaturan divalidasi (903 di VM; tanpa migrasi/capability baru). 0.17.40 RENDAH Batch C: kunci idempotensi selesai > 90 hari dibersihkan cron harian (klaim belum selesai tidak disentuh), retensi audit log tertahan kebijakan Owner — **audit menyeluruh Naufal tuntas: 18 TINGGI (0.17.23–0.17.28) + 61 SEDANG (0.17.29–0.17.37) + 50 RENDAH (0.17.38–0.17.40)**, sisa hanya daftar tertahan beralasan/kebijakan di PROGRESS (905 di VM; tanpa migrasi/capability baru). 0.17.41 alur pembayaran POS disederhanakan atas keputusan user 14 Des 2026: pembayaran non-tunai cukup dicatat metodenya (Tunai/Transfer/QRIS/Kasbon) TANPA payment gateway — rencana Midtrans yang ditahan tidak dibangun; layar POS 4 tombol metode besar, nominal transfer/QRIS otomatis pas terkunci, kembalian/sisa piutang tampil besar, cara bayar tercetak di nota/faktur dan terlihat di daftar penjualan (906 di VM; tanpa migrasi/capability baru). 0.17.42 perbaikan pemindai tes di Windows: path relatif dinormalisasi (\ → /) sebelum pencocokan pengecualian tests/ di AuditRendahBatchA dan pola jalur tampil AuditRendahBatchB — sebelumnya tes Laragon Windows menandai semua file tests\ sebagai file produksi tanpa guard ABSPATH dan pemindai SELECT * diam-diam kosong (907 di VM; tanpa migrasi/capability baru). 0.17.43 hitung pecahan buka/tutup shift (baris per pecahan 100.000–100, subtotal+total otomatis, rincian opsional tapi bila diisi harus menjumlah persis ke total dan tersimpan JSON via Migration_037; data lama tanpa rincian tetap terbaca) + modal kas awal tetap dari Pengaturan Owner (`sb_fixed_opening_cash`, bawaan Rp 0 = tidak ditetapkan; form Buka Shift menampilkan modal tetap, total terisi otomatis, selisih diperingatkan live tanpa memblokir) (913 di VM; **Migration_037 — nonaktifkan-aktifkan plugin sekali sesudah pull**). 0.17.44 hitung pecahan shift DIBATALKAN atas koreksi user 14 Des 2026 sesudah melihat tampilannya ("cukup jumlah total") — form Buka/Tutup Shift kembali satu kolom total, kas awal tetap dipertahankan (petunjuk modal tetap, total terisi otomatis, peringatan selisih live tanpa memblokir); kolom rincian Migration_037 dibiarkan ada tapi tidak lagi diisi, tanpa migrasi destruktif (911 di VM; tanpa migrasi/capability baru). 0.17.45 temuan uji multi-user runtime VM 14 Des 2026: nominal rupiah dihapus dari catatan ChangeLog modul purchasing (PO dibuat/diubah/disetujui, pembayaran hutang) karena peristiwa purchasing juga terlihat Gudang (`sb_receive_goods`) yang tidak berhak harga beli (`sb_view_purchase_price`) — total PO/pembayaran sebelumnya bocor lewat lonceng notifikasi; nominal tetap ada di catatan accounting dan halaman Pembelian bagi pemegang cap harga beli (911 di VM; tanpa migrasi/capability baru). 0.17.46 penjaga anti-fatal layar pengguna (temuan pemasangan staging 14 Des 2026: pembuatan pengguna menampilkan galat kritis sesudah akun tersimpan 6/6; reproduksi runtime VM WP 7.2 + PHP 8.1 + tema bawaan + id_ID + instalasi segar dari ZIP + seed dummy bersih 6/6 dan plugin tidak punya hook pembuatan pengguna — gejala persis hanya tereproduksi bila mailer hosting melempar Error saat notifikasi pengguna baru; hook editable_roles/map_meta_cap/centang peran/simpan peran kini berpenjaga Throwable dengan fallback aman + log, 4 regresi baru UserRolesAdminTest, suite 911 VM; tanpa migrasi/capability baru). Penyebab pasti di staging menunggu log server hosting; workaround membuat akun: matikan centang notifikasi email pengguna baru. 0.17.47 perbaikan bug uji menyeluruh staging 18 Des 2026 tema akuntansi: B1 kasbon ber-uang-muka — uang muka dicatat pembayaran tunai nyata (paid_amount naik, jurnal Kas masuk, piutang sisa) dan janji kasbon hanya sisanya, uang muka menutup total ditolak arahkan Tunai; B2 refund retur tanpa metode eksplisit mengikuti kantong pembayaran asal (transfer/QRIS dari Bank, tunai dari Kas) dan form retur wp-admin terpilih otomatis mengikuti pembayaran asal; B7 laba rugi HPP tampil sekali — daftar/total beban operasional di luar HPP, laba bersih = laba kotor − beban operasional (total_expense lama dipertahankan untuk kompatibilitas). Tes tanggal tetap AttendanceAdminHandler yang bertabrakan hari ini dijadikan relatif. Suite 914 VM; tanpa migrasi/capability baru. 0.17.48 perbaikan bug uji staging 18 Des 2026 tema POS/shift: B3 keranjang POS dibersihkan langsung saat transaksi berhasil (tidak menunggu OK dialog) lalu nota dicetak otomatis; B4 bagian Void Penjualan selalu terlihat di detail penjualan dan penjualan lunas dijelaskan koreksinya nota retur (aturan void lama utuh); B5 tutup shift menghitung kas seharusnya (modal + tunai masuk − refund tunai) dan selisihnya — tampil di dialog tutup shift dan Riwayat Shift wp-admin, selisih dijurnal Kas vs Beban Operasional (5103) agar laporan kas-bank mencerminkan uang fisik. Suite 917 VM; tanpa migrasi/capability baru. 0.17.49 perbaikan bug uji staging 18 Des 2026 tema waktu/penggajian: B6 semua cap waktu bisnis memakai helper SbTime zona pengaturan plugin (Asia/Jakarta) — dulu current_time mengikuti zona WordPress (staging UTC) sehingga jam nota/mutasi stok/absensi mundur 7 jam; 32 pemakaian di 21 file diganti, baris lama tidak diubah. B8 karyawan nonaktif dikeluarkan dari draf penggajian (periode terkunci lama tidak berubah; rekap absensi historis tetap). Suite 920 VM; tanpa migrasi/capability baru. 0.17.50 sisa bug B3 dari uji ulang staging 0.17.49: dialog Transaksi Berhasil tidak tertutup OK/Enter dan nota tidak tampil — akar masalah cetak otomatis print() iframe tersembunyi memanggil pratinjau cetak modal Chrome yang memblokir halaman. Iframe + cetak otomatis dihapus; dialog sukses kini punya tombol Cetak Nota yang membuka nota di tab baru dari gestur klik kasir, OK/Enter/Escape/klik latar selalu menutup dialog (delegasi overlay), aset sb-notify ber-?ver= anti cache basi. Suite 921 VM; tanpa migrasi/capability baru. 0.17.51 temuan cek manual user 19 Des 2026: blok Penerima surat jalan terisi nama penerima SJ/pelanggan pemesan dan blok Penerima invoice/nota terisi nama pelanggan (sebelumnya garis kosong tetap); dropdown Akun Login form karyawan kini menawarkan semua pemegang peran Sagara kecuali yang sudah tertaut ke karyawan lain, label "Nama - Peran" (sebelumnya hanya pemegang sb_employee sehingga akun Kasir/Admin tidak bisa ditautkan dan nama tanda tangan jatuh ke label jabatan); error simpan karyawan redirect kembali ke form wp-admin dengan pesan + isian utuh lewat transient (sebelumnya halaman polos dari admin-post.php). Hormat Kami tetap pembuat SJ / kasir shift invoice; nota retur tidak diubah atas keputusan user. Suite 928 VM; tanpa migrasi/capability baru. Tracker §2 PROGRESS.md: **52/62 (84%)** — angka dipertahankan apa adanya (dua butir tak tercentang yang pekerjaannya sebenarnya selesai diberi catatan status di PROGRESS.md, centangnya menunggu keputusan). 0.17.52 tiga butir sisa: (a) tile jalan pintas dashboard per peran dilengkapi — tile per capability sebenarnya sudah ada (Kasir POS, Marketing Penjualan/Pembelian, Owner/Admin semua modul), yang belum ada tile Katalog Produk (ke master produk) dan tile Stock Opname (pengelola/persetuju stok); (b) UI stock opname dibangun sebagai tab Opname halaman Stok — service-nya sudah ada tapi tanpa UI dan cap persetujuannya sempat dihapus 0.17.6; kini Gudang (`sb_manage_inventory`) membuat draf hitung fisik (qty sistem dibaca server, bukan dari POST) dan hanya Owner/Admin (`sb_approve_stock_opname`, disambungkan lagi) menyetujui, selisih berjurnal lewat service; (c) form jurnal pembalik `reverseManual` ditambah di wp-admin Jurnal (sebelumnya hanya front-end Laporan) dengan gerbang `sb_manage_journal` yang sama. Suite 932 VM; tanpa migrasi, 1 capability disambungkan lagi — **nonaktifkan-aktifkan sekali sesudah update**.

</details>

---

## Demo cepat (Laragon, Windows)

```bash
git clone https://github.com/Jimsipelaut/sagara-baja-suite.git
# Symlink ke wp-content/plugins/sagara-baja-suite, aktifkan plugin
# Login sebagai Super Admin → menu Barang → "Muat Data Dummy Material Bangunan"
# Buka http://localhost/sagara-baja/ → Login → Buka Shift → produk dummy siap
```

**Panduan instalasi lengkap → [INSTALL.md](INSTALL.md)**

---

## 1. Tujuan

Satu sistem terpadu yang menghubungkan transaksi harian toko dengan stok, pembukuan, dan penggajian, sehingga:

- stok selalu sama dengan total mutasi,
- setiap transaksi dapat ditelusuri sampai jurnal dan pembuat datanya,
- data gaji dan keuangan hanya dapat dilihat peran yang berwenang.

---

## 2. Modul

| Modul | Status | Cakupan |
|---|---|---|
| **Core** | ✅ Selesai | Peran & hak akses, audit log, penomoran dokumen, pengaturan toko; ikon/jalan pintas dashboard per peran (kasir, marketing, Owner/Admin, katalog produk, stock opname) selesai 0.17.52 |
| **Inventory** | ✅ Selesai | Barang, satuan & konversi, harga bertingkat, multi-gudang, kartu stok, stock opname, impor CSV; kategori warna berdasarkan ketebalan bahan (0,8 kuning; 1 merah; 1,2 biru; 1,6 oranye; 2 putih); CRUD produk di Master Barang khusus Super Admin — tambah/ubah/hapus permanen (ditolak bila sudah ada riwayat stok/penjualan/pembelian), SKU tidak bisa diubah (0.12.0; 0.12.1: nilai form dipertahankan bila validasi gagal; lebar kolom tabel diperbaiki; 0.13.0: hapus permanen menggantikan nonaktifkan; kotak isi harga di form produk dilebarkan (regular-text) agar nilai "Rp ..." tampil lengkap) |
| **Sales & POS** | ✅ Selesai | Pelanggan, supplier, shift kasir, terminal POS frontend, invoice resmi berformat FKP (Faktur Penjualan standar) & nota non-resmi, surat jalan (SJ-SB/, dari penjualan terbit, format contoh lapangan, logo toko terpasang), pembayaran multi-metode, laporan umur piutang (jatuh tempo 14 hari), harga POS dapat diedit Super Admin saja (cap `sb_edit_pos_price`, validasi server-side + audit log, 0.11.0); logo toko terpasang di semua surat + kasir + dashboard (pengaturan `store_logo`, 0.13.0); pelanggan wajib di POS (tanpa penjualan umum; daftar cepat di POS, kode `PLG-####`), label **Pelanggan Mitra** di semua UI dengan diskon semua pelanggan 0% — kasir bertanya ke Owner lalu menginput diskon manual di POS; pembayaran POS Tunai/Transfer/QRIS/Kasbon dicatat manual tanpa payment gateway (keputusan user 14 Des 2026, 0.17.41: 4 tombol metode besar, nominal transfer/QRIS otomatis pas; transfer + QRIS ke Bank 1102, tunai ke Kas 1101, Kasbon tanpa jurnal pembayaran); rencana: surat pre order, 6 data vendor menyusul |
| **Dashboard Depan** | ✅ Selesai (Fase 3, 0.14.0) | Pola E-Knowledge: operasional harian di front-end, wp-admin dikunci untuk peran operasional (hanya `administrator` + `sb_owner`); **10 halaman live** — Dashboard Utama (juga beranda situs sejak 0.15.1), POS, Penjualan (Fase 1, 0.9.0) + Stok & Gudang, Pembelian, Pembukuan & Laporan, Karyawan & Absensi, Penggajian (Fase 2, 0.10.0) + Scan Absensi (0.13.0) + Pengaturan Toko (0.14.0); semua halaman modul memakai service/renderer back office yang sama; tampilan biru–putih bersama + snippet header WPCode (0.13.1, lihat "Tampilan front-end biru–putih" di §5) |
| **Purchasing** | ✅ Selesai (Sprint 3 + Sprint 4 slice) | PO (draft → disetujui → diterima/batal; penyetuju harus berbeda dari pembuat), penerimaan barang (sebagian/penuh, tolak over-receipt), hutang usaha tercatat; pembayaran hutang (AP payment, Migration_005, nomor BYR-SB/) dibatasi nilai barang yang sudah diterima dan hanya metode tunai/transfer (QRIS ditolak). **Segregasi tugas sejak 0.17.17:** buat/setujui PO `sb_manage_purchasing` (Marketing), terima barang `sb_receive_goods` (Gudang), bayar hutang supplier `sb_pay_supplier` (Keuangan); Admin/Owner memegang ketiganya. Draft PO bersamaan dari beberapa user tidak lagi deadlock sejak 0.17.22 |
| **Accounting** | ✅ Selesai (Sprint 4) | Bagan akun (COA standar 19 akun, termasuk 2102 Hutang Gaji sejak 0.8.6, 2103 Hutang BPJS, 2104 Hutang PPh 21, 1105 Piutang Karyawan sejak 0.17.11, dan 5107 Beban Selisih Stok sejak 0.17.17 untuk jurnal penyesuaian stok), jurnal otomatis dari penjualan/pembelian/pembayaran (idempoten per dokumen, nomor JUR-SB/), jurnal manual biaya operasional, pelunasan Hutang Gaji/BPJS/PPh 21 (2102/2103/2104) dari Kas/Bank sejak 0.17.14 (Dr hutang / Cr Kas-Bank, saldo tersisa terlihat, overpay dan periode tertutup ditolak, tercatat audit `payable_payment`), kas & bank (saldo turunan jurnal), penutupan periode terkunci, laporan laba rugi/neraca/arus kas/buku besar; jurnal HPP rata-rata bergerak (moving-average) sudah dibangun sejak 0.17.11 — harga pokok rata-rata diperbarui tiap penerimaan barang dan HPP dijurnal tiap penjualan (lihat §5); pelunasan Hutang Gaji/BPJS/PPh 21 (setor) sudah dibangun sejak 0.17.14, keputusan yang masih terbuka tinggal kasbon karyawan lama (jurnal awal vs manual) |
| HR | ✅ Selesai (Sprint 5, tahap 1) | Master data karyawan + seeder data contoh (0.7.0); data asli karyawan hanya dimasukkan via halaman admin, tidak pernah di repo — koreksi form 6 karyawan masih menunggu, absensi, izin/cuti, rekap bulanan (0.7.1), scan barcode/QR tanpa koordinat (0.17.75), halaman detail karyawan: tab Data/Dokumen/Riwayat — dokumen KTP/KK/NPWP/Kontrak Kerja/Lainnya (maks 5 MB, pdf/jpg/png) + riwayat perubahan otomatis (0.8.4); tautan akun login ↔ karyawan (kolom `user_id`, 0.13.0). **Master Jabatan (sejak 0.17.7):** jabatan dikelola di halaman **Jabatan** (hanya Owner) — bawaan Kasir/Marketing/Driver/Kenek, jabatan kustom bisa menyalin hak akses peran yang ada atau dibuat dengan cap pilihan; kolom Jabatan di form karyawan kini dropdown dari master, bukan teks bebas |
| Attendance | ✅ Selesai (Sprint 5) | Absensi check-in/out, izin/cuti, rekap bulanan selesai; admin/kasir scan QR karyawan atau karyawan scan barcode toko sendiri (device binding anti titip absen pada scan mandiri, jam buka 07:00 / terlambat setelah 08:00 bisa diubah di Pengaturan; tanpa GPS/radius sejak 0.17.75), izin/cuti via baris pending + ACC admin + lampiran, laporan + export CSV; halaman Scan Absensi front-end 0.13.0: pegawai scan untuk dirinya sendiri dari HP (/scan-absensi/, identitas dari akun login); 0.17.6: identitas scan/manual/izin selalu dari akun login kecuali pemegang `sb_manage_employees` (izin: juga `sb_approve_leave`), ekspor CSV hanya `sb_view_employees`; rekap tidak menghitung alpa (butuh kalender hari kerja); jadwal shift kerja karyawan belum dibangun |
| Payroll | ✅ Selesai (Sprint 6) | Pengajuan/persetujuan lembur (tarif per jam = gaji pokok / 173, konfigurabel), komponen gaji + kasbon + potongan (BPJS/PPh 21 opsional, default nonaktif), proses gaji per periode (pratinjau, kunci), slip gaji HTML siap cetak, jurnal penggajian (0.17.11: Dr Beban Gaji sebesar bruto; Cr Hutang Gaji sebesar neto, Cr Hutang BPJS/PPh 21 sebesar potongan masing-masing, Cr Piutang Karyawan sebesar potongan kasbon; pencairan kasbon yang disetujui dijurnal Dr Piutang Karyawan / Cr Kas (sejak 0.17.21 sumbernya bisa dipilih Kas atau Bank); periode sebelum 0.8.6 tercatat Cr Hutang Usaha, periode 0.8.6–0.17.10 tercatat Cr Hutang Gaji sebesar bruto), laporan gaji per periode + kasbon berjalan (tab Laporan, 0.8.1), komponen gaji sebagai data yang bisa di-CRUD Super Admin dari halaman Komponen Gaji (0.8.3) |
| Reports | 🔲 Sprint 7 (proses ditunda) | Laporan per modul sudah ada (laporan keuangan 0.6.0, laporan gaji 0.8.1, rekap absensi, kartu stok; umur piutang tampil di halaman Pembukuan & Laporan); tersisa dashboard terpadu + ekspor Excel/PDF dan 4 butir proses UAT/pelatihan/paralel/go-live (DITUNDA user 2 Des 2026 ke lain waktu) |

Spesifikasi lengkap ada di dokumen SRS (kebutuhan fungsional, non-fungsional, alur bisnis, pertanyaan terbuka).

---

## 3. Data dummy siap pakai

Data dummy dimuat lewat seeder bawaan plugin, bukan dump SQL: login Super Admin → menu **Barang** → tombol **"Muat Data Dummy Material Bangunan"** (hanya untuk instalasi yang belum punya transaksi penjualan). Dump SQL lama (`database/plugin_tables_dump.sql` + `database/sagara_baja_dump.sql`) **dihapus dari repo di 0.17.36** — keduanya tertinggal jauh dari skema saat ini (impornya menimpa tabel ke bentuk lama) dan dump penuh memuat isi `wp_options` yang tidak boleh ada di repo publik. Skema selalu dibuat migrasi saat plugin diaktifkan; jangan impor dump lama dari salinan mana pun ke instalasi berjalan.

**30 produk dummy** mencakup: Besi Beton Ulir/Polos SNI (6–16mm), Hollow Galvanis, Wiremesh M6/M8, Kanal C75, Reng Baja Ringan, Atap Spandek, Genteng Metal, Semen Tiga Roda 50kg, Semen Gresik 40kg, Mortar Perekat Hebel, Bata Ringan Hebel, Pasir Pasang, Batu Split, Triplek 9/12/18mm, Papan GRC, Baut Roofing, Paku Kayu.

**Rencana:** 6 data vendor menyusul (data dari Owner); data asli 6 karyawan hanya via halaman admin (tidak di repo) dan koreksi form-nya masih menunggu.

---

## 4. Invoice resmi dan non-resmi

Dua jenis dokumen dengan penomoran terpisah. Keduanya **tetap tercatat penuh** di sistem (stok keluar, kas masuk, audit log). Sistem tidak menyediakan cara menyembunyikan transaksi nyata dari pembukuan. Penentuan perlakuan pajak ada pada Owner dan akuntan.

Invoice resmi mengikuti format **FKP (Faktur Penjualan) standar** (sejak 0.6.1): judul FAKTUR PENJUALAN, nomor + tanggal faktur, jatuh tempo = tanggal jual + 14 hari, blok pembeli dari master pelanggan, tabel barang (ketebalan + warna kategori tampil di deskripsi bila ada), ringkasan Subtotal → Diskon (bila ada) → TOTAL **tanpa baris PPN** (toko non-PKP), status pembayaran LUNAS / BAYAR SEBAGIAN / BELUM BAYAR beserta sisa tagihan, syarat pembayaran, dan tanda tangan Hormat Kami dengan nama terang kasir penerbit. Logo toko tampil di kop (pengaturan `store_logo`, default logo bawaan toko, 0.13.0). Info rekening belum tampil — Pengaturan belum punya field-nya; terbilang belum ada (belum ada helper-nya).

Surat jalan sudah terbit dengan penomoran sendiri (SJ-SB/, sejak 0.8.6): dibuat dari penjualan yang sudah terbit, satu aktif per penjualan, format mengikuti contoh lapangan (kendaraan/driver, tabel barang, tanda tangan Penerima/Driver/Hormat Kami dengan nama terang penerbit). Rencana: surat pre order diterbitkan dengan penomoran sendiri; semua surat (surat jalan, surat pre order, invoice, nota) tercantum logo toko (terpasang 0.13.0; surat pre order belum dibangun) dan ditandatangani oleh kasir yang menerbitkan.

## 5. Arsitektur

- Platform: WordPress 6.x, PHP 8.1+, MySQL/MariaDB
- Satu plugin modular, tabel berawalan `wp_sb_*`, tanpa ketergantungan WooCommerce
- Transaksi lintas modul berjalan atomik dalam satu database transaction
- **Row lock** `SELECT … FOR UPDATE` pada setiap mutasi stok — mencegah race condition multi-kasir
- **Nilai moneter** disimpan `BIGINT` (satuan Rupiah) atau `DECIMAL`, tidak pernah `float`
- Antarmuka: halaman front-end terproteksi untuk operasional harian (pola E-Knowledge, sejak 0.9.0) + halaman admin kustom (back office) untuk Administrator & Owner saja

Halaman front-end (dibuat otomatis saat aktivasi, idempoten — page id tersimpan di option):

| Halaman | URL | Shortcode | Isi |
|---|---|---|---|
| Dashboard Utama (juga beranda situs) | `/dashboard/` | `[sb_dashboard]` | Sapaan, tile menu per peran (semua bertaut), ringkasan penjualan hari ini / stok menipis / shift aktif |
| POS Kasir | `/pos/` | `[sb_pos]` | Terminal kasir layar penuh + shift |
| Penjualan | `/penjualan/` | `[sb_sales]` | Daftar + detail penjualan, cetak invoice, surat jalan, tambah pembayaran + batalkan penjualan, master pelanggan |
| Stok & Gudang | `/stok/` | `[sb_stock]` | Saldo per gudang + badge warna ketebalan, kartu stok, stok menipis; transfer + penyesuaian stok (`sb_manage_inventory`); tab Stock Opname (0.17.52): draf hitung fisik `sb_manage_inventory`, persetujuan Owner/Admin `sb_approve_stock_opname`; Master Data: barang (katalog produk), kategori, satuan & konversi, gudang |
| Pembelian | `/pembelian/` | `[sb_purchasing]` | Daftar + detail PO; **buat + ubah PO**, setujui/batalkan, penerimaan barang (`sb_receive_goods`, Gudang) + pembayaran hutang supplier (`sb_pay_supplier`, Keuangan; hanya tunai/transfer), master supplier — segregasi tugas sejak 0.17.17, Admin/Owner memegang semua tahap |
| Pembukuan & Laporan | `/laporan/` | `[sb_reports]` | Laba rugi, neraca, arus kas, buku besar, umur piutang, jurnal, kas & bank; catat biaya operasional dan bayar hutang gaji/BPJS/PPh 21 dari Kas/Bank (`sb_manage_journal`, saldo hutang terlihat, overpay ditolak); tutup periode (`sb_close_period`) |
| Karyawan & Absensi | `/karyawan/` | `[sb_hr]` | CRUD karyawan + dokumen + riwayat, nonaktifkan + reset perangkat, rekap absensi bulanan, izin/cuti + persetujuan (`sb_approve_leave`), tautan halaman Scan Absensi front-end |
| Penggajian | `/penggajian/` | `[sb_payroll]` | Periode gaji: pratinjau → proses → kunci, ubah item draft, cetak slip gaji, laporan penggajian; komponen gaji (Owner), lembur, kasbon, gaji pokok |
| Scan Absensi | `/scan-absensi/` | `[sb_scan_attendance]` | Admin/kasir scan QR karyawan, atau pegawai login lalu scan barcode toko untuk dirinya sendiri; identitas scan mandiri dari akun login tertaut; device binding + jam buka 07:00/terlambat 08:00; scan kedua = pulang; tanpa koordinat |
| Pengaturan Toko | `/pengaturan/` | `[sb_settings]` | Form pengaturan toko (nama, slogan, alamat, kontak, logo, jam absensi) — hanya Owner (`sb_manage_settings`) |

**Kunci wp-admin (`AccessControl`):** user berperang operasional — `sb_admin`/`sb_cashier`/`sb_warehouse`/`sb_finance`/`sb_employee`/`sb_marketing`/`sb_driver`/`sb_kenek` (8 peran bawaan; Marketing terkunci sejak perannya dibuat 0.17.3, Driver/Kenek sejak 0.17.14) ditambah peran kustom Jabatan dari `sb_positions.role_key` — yang membuka /wp-admin dialihkan ke Dashboard Utama, admin bar disembunyikan, dan login diarahkan ke Dashboard Utama. Yang tetap boleh wp-admin: `administrator` + `sb_owner` (Owner, akun Ramdan). admin-ajax.php & admin-post.php dikecualikan (dipakai POS dan cetak dokumen front-end); daftar peran yang dikunci bisa diubah via konstanta `SB_LOCKED_ADMIN_ROLES` atau filter `sb_locked_admin_roles`.

### Semua form di halaman depan + tanpa refresh (sejak 0.14.0, Fase 3)

Sejak 0.14.0 **tidak ada lagi form operasional yang hanya ada di wp-admin** — setiap input/output plugin bisa dilakukan dari halaman depan pada tabel di atas (menu wp-admin plugin tetap tampil untuk administrator/sb_owner sebagai jalur cadangan). Yang tetap di wp-admin hanyalah milik **WP inti, bukan form plugin**: manajemen user WordPress, WPCode, Elementor, dan pengelolaan plugin itu sendiri. Dua pengecualian bentuk: POS memang sudah AJAX penuh sejak awal, dan halaman Scan Absensi mempertahankan alur redirect-nya (halaman kios satu tujuan — hasil scan adalah layarnya).

Semua form halaman depan (atribut `data-sb-form`) dikirim via **AJAX** (`admin-ajax.php`) dan hasilnya mengganti fragmen halaman di tempat — tidak ada reload penuh untuk simpan/hapus/setujui. Handler admin-post tetap terdaftar sebagai fallback bila JavaScript mati. Di baliknya:

- `Core\Frontend\DataVersion` — penanda versi data per modul (dashboard, sales, stock, purchasing, hr, payroll, accounting, settings) di option `sb_data_versions`. Setiap penulisan yang berhasil di service/repository — dari halaman depan, wp-admin, maupun POS — menaikkan versi modulnya; versi `dashboard` ikut naik karena ringkasannya agregat.
- `Core\Frontend\SyncEngine` — endpoint ringan `sb_data_versions` (peta versi) dan `sb_fe_fragment` (HTML fragmen satu modul), plus pembungkus handler AJAX seragam (cek capability → nonce → proses → JSON berisi pesan + versi terbaru + fragmen pengganti).
- `assets/js/sb-sync.js` — memeriksa versi tiap **±20 detik** (dilewati saat tab tidak terlihat) dan memuat ulang hanya fragmen modul yang versinya berubah; **BroadcastChannel** memberi sinkron instan antar-tab dalam browser yang sama.

Batas yang jujur: antar perangkat/peramban, sinkronnya **per interval polling (±20 detik), bukan push server** — tetapi halaman tidak pernah perlu di-refresh manual. Cetak dokumen (invoice, surat jalan, slip gaji) tetap tautan biasa karena hasilnya dokumen cetak, bukan pengiriman form.

### Kerangka aplikasi + navigasi tanpa reload + stepper (sejak 0.15.0, Fase 3.1)

Sejak 0.15.0 semua halaman depan (kecuali POS — lihat di bawah) dirender di dalam **kerangka aplikasi** yang sama oleh `Core\Frontend\AppShell`:

- **Bar atas bermerek** — logo + nama toko dari Pengaturan, navigasi utama berisi hanya halaman yang boleh diakses user yang login (mengikuti capability, sumbernya sama dengan tile Dashboard) dengan penanda aktif pada halaman semasa, lalu nama user + tautan **Keluar**.
- **Judul + breadcrumb** — setiap tampilan modul diawali breadcrumb *Dashboard / Modul / Sub-halaman* dan judul halaman; keduanya bagian dari fragmen, jadi ikut berganti saat tampilan berpindah.

**Navigasi di dalam modul tidak lagi memuat ulang halaman.** Tautan daftar ↔ detail ↔ form, tab, dan form filter memakai atribut `data-sb-nav` / `data-sb-nav-form`: `sb-sync.js` memuat fragmen tujuan lewat endpoint `sb_fe_fragment`, mengganti konten di tempat, dan memperbarui URL dengan `pushState` (tombol Back/Forward browser tetap bekerja). URL berparameter (`?po_id=…`, `?view=…`, `?tab=…`) tetap sah sebagai tautan langsung dan fallback bila JavaScript mati. Master data kini tampil sebagai **tab** sejajar halaman operasional: Stok = *Stok | Mutasi | Master Data*, Pembelian = *Daftar PO | Supplier*, Karyawan = *Karyawan | Absensi & Izin*.

**Alur bertahap dengan satu aksi utama.** Detail PO menampilkan stepper **Draft → Disetujui → Penerimaan Barang → Pembayaran → Selesai** dan kartu "Langkah berikutnya" berisi satu tombol primer sesuai status (draft: *Setujui PO*; disetujui: *Terima Barang*; diterima: *Bayar Hutang*; selesai: pemberitahuan lunas) — aksi lain tampil sekunder. Detail Penjualan memakai pola yang sama: **Terbit → Surat Jalan → Pembayaran → Lunas**.

**Header ganda — matikan salah satu.** Plugin kini menggambar bar atasnya sendiri. Bila situs juga mengaktifkan **snippet header WPCode** (`snippets/wpcode-header-sagara-baja.php`), header akan tampil dobel. Matikan bar bawaan plugin dengan salah satu cara:

```php
// wp-config.php
define( 'SB_APP_SHELL', false );
```

atau lewat filter di tema/plugin pendamping: `add_filter( 'sb_app_shell_enabled', '__return_false' );`

**Pengecualian POS:** halaman kasir adalah terminal layar penuh (gelap) yang sudah memiliki header bermereknya sendiri (logo + nama toko + kasir + shift), jadi tidak dibungkus kerangka aplikasi terang. Layar tamu (ajakan login) dan kartu "Akses Ditolak" juga tetap tanpa bar atas.

### Kanvas aplikasi: tema tidak terlihat + beranda Dashboard (sejak 0.15.1, Fase 3.2)

Sejak 0.15.1 halaman-halaman plugin adalah **aplikasi penuh**, bukan halaman blog bertema. `Core\Frontend\AppCanvas` (filter `template_include`, prioritas 99) menukar template setiap halaman aplikasi dengan **template kanvas bawaan plugin** `templates/app-canvas.php` — berkas polos yang hanya memuat `wp_head()`, konten halaman (`the_content()`), dan `wp_footer()`. Header tema, judul halaman tema, menu daftar-semua-halaman bawaan WordPress, dan sidebar tema **tidak dirender sama sekali** di halaman aplikasi; yang tampil hanya bar aplikasi plugin + konten modulnya. Aset plugin (`sb-frontend.css`, `sb-sync.js`) tetap termuat lewat `wp_head()`/`wp_footer()` kanvas. Halaman yang dikenali sebagai halaman aplikasi memakai aturan yang sama dengan pemuat aset: slug halaman yang dikelola plugin (dashboard, pos, penjualan, stok, pembelian, laporan, karyawan, penggajian, scan-absensi, pengaturan), halaman yang kontennya memuat shortcode plugin, atau halaman rakitan Elementor yang meta `_elementor_data`-nya memuat shortcode plugin. Halaman WordPress di luar itu tidak disentuh dan tetap memakai tema seperti biasa.

Melengkapinya: **judul halaman plugin bersih** tanpa sufiks nama toko ("Dashboard", "Penjualan", "Pengaturan Toko", dst. — judul tab browser tetap wajar lewat mekanisme WordPress), judul halaman lama yang masih bersufiks **bermigrasi otomatis dan idempoten** setiap halaman dipastikan (`PageManager`), dan **admin bar WordPress disembunyikan khusus di halaman aplikasi** untuk semua peran — wp-admin tetap dapat dibuka langsung lewat URL oleh peran yang berhak.

**Halaman depan situs adalah Dashboard.** Atas instruksi pemilik situs, root situs menunjuk ke halaman Dashboard plugin (`show_on_front` = page, `page_on_front` = halaman Dashboard) — diatur idempoten saat aktivasi/pembuatan halaman Dashboard; halaman Kasir POS tidak lagi dipasang sebagai beranda dan tetap diakses dari /pos/ atau navigasi aplikasi.

### Notifikasi perubahan antar-halaman (sejak 0.16.0)

Mesin sinkron Fase 3 memuat ulang fragmen secara diam-diam; sejak 0.16.0 setiap perubahan juga **muncul sebagai notifikasi yang bisa dibaca manusia** di halaman yang terdampak, supaya pemakai tahu ada PO/stok bertambah atau berkurang tanpa menebak. Arsitekturnya menempel pada mesin yang sama, tanpa push server dan tanpa mengubah interval polling:

- **Log peristiwa (`Core\Frontend\ChangeLog`).** Setiap `DataVersion::bump()` kini juga mencatat satu peristiwa ringkas berbahasa Indonesia ke ring-buffer option `sb_change_events` (maks 100 peristiwa terakhir, id naik monoton): modul, teks peristiwa (APA yang berubah + angka kunci + nama pelaku, ditempel otomatis sebagai "(oleh Nama)"), `user_id` pelaku, token tab pelaku (`sb_client_id`), dan waktu. Service/repository boleh mendaftarkan **pesan spesifik** lewat `ChangeLog::note($module, $pesan)` tepat sebelum bump — mis. "Stok berkurang: Hollow 4×4 -5 di Gudang Utama — NOT-NR/2026/00012 (sisa 37)"; bump mengonsumsi pesan itu, dan bila tidak ada pesan spesifik tercatat **pesan generik per modul** ("Data Pembelian diperbarui.") — jadi tidak ada bump tanpa peristiwa. Pencatatan terjadi di lapisan service/repository, sehingga penulisan dari front-end, POS, maupun wp-admin sama-sama tercatat.
- **Pengiriman.** Endpoint versi yang sudah ada (`sb_data_versions`, dan respons fragmen/form AJAX) kini juga mengembalikan peristiwa baru sejak id terakhir yang dilihat klien (`sb_since_event`), tersaring **capability per modul** — user hanya menerima peristiwa modul yang boleh ia akses. Polling tetap ±20 detik; `BroadcastChannel` meneruskan peristiwa seketika antar-tab satu browser. Setiap tab menghasilkan token `sb_client_id` di `sessionStorage` yang dikirim pada semua permintaan AJAX; peristiwa perbuatan tab sendiri (user_id + client_id sama) **ditekan di klien** — pelaku tidak menerima notif atas perbuatannya sendiri, tetapi user yang sama di tab/perangkat lain tetap menerimanya.
- **Tampilan.** Peristiwa yang relevan dengan halaman semasa muncul sebagai **toast** bertumpuk di pojok halaman (label modul + teks + waktu relatif, ±8 detik, bisa ditutup): Dashboard menerima semua modul yang user berhak, halaman Stok ikut menerima Penjualan dan Pembelian karena stoknya terdampak, halaman lain menerima modulnya sendiri. **Lonceng di bar aplikasi (`AppShell`)** membawa badge jumlah belum dibaca dan panel berisi 20 peristiwa terakhir; membuka panel menandai semua terbaca (endpoint `sb_notif_mark_read`; status baca per user disimpan di user_meta `sb_notif_last_read`), jadi notifikasi yang terlewat tetap bisa dibaca kembali.

### Surat jalan memuat penerima + kuantitas nilai aktual (sejak 0.16.1)

Dua perbaikan dokumen cetak atas laporan user:

- **Surat jalan memuat penerima pengiriman.** `sb_delivery_notes` punya kolom `recipient_name` / `recipient_address` / `recipient_phone` (Migration_019). Form pembuatan surat jalan (front-end maupun wp-admin) menampilkan ketiganya **terisi awal dari data pelanggan** penjualan dan dapat diubah — penerima di lokasi antar sering berbeda dari pembeli. Cetakan menampilkan blok berbingkai **"DIANTAR KEPADA:"** sebagai blok utama dengan rantai fallback: isian penerima tersimpan → data pelanggan → "Umum"; blok Pelanggan tetap ada di bawahnya sebagai info pembeli.
- **Kuantitas tercetak sebagai nilai aktual.** Semua dokumen cetak (Faktur Penjualan, nota/struk POS — keduanya dari `PdfInvoiceService` — dan surat jalan termasuk totalnya) memformat jumlah dengan `MoneyFormat::qty()`: bulat tanpa desimal (5 → "5"), pecahan dengan koma Indonesia tanpa nol ekor (2.5 → "2,5"), ribuan berpemisah titik. Format uang tidak berubah (tetap integer Rupiah).

### Perbaikan bug Fase A (sejak 0.17.1)

Tiga perbaikan atas laporan pengujian user:

- **Stepper PO sampai Selesai.** PO yang sudah diterima penuh dan lunas kini menampilkan kelima tahap tercentang, termasuk "Selesai"; kartu langkah berikutnya diganti pemberitahuan selesai. Pola yang sama berlaku untuk stepper penjualan (lunas = semua tahap tercentang).
- **Warna tombol tautan.** Aturan tautan umum di stylesheet kini mengecualikan tombol (`.sb-app a:not(.sb-btn)`), sehingga teks tombol tautan — mis. "+ Buat PO Baru" — terbaca putih di atas latar biru dalam keadaan normal, bukan baru saat hover.
- **Penautan akun untuk scan absensi.** Daftar karyawan (wp-admin dan /karyawan/) kini menandai karyawan yang akun loginnya belum ditautkan ("Belum ditautkan — tidak bisa scan absensi"); halaman scan memberi tombol pintas ke daftar karyawan bagi pengelola. Aturan penautannya sendiri tidak berubah: akun login tetap ditautkan admin lewat kolom Akun Login di form karyawan.

### Pelanggan Mitra + dokumen (sejak 0.17.2)

Fase B atas permintaan user:

- **Pelanggan Mitra.** Master pelanggan punya jenis **Biasa** vs **Mitra** + persentase diskon per pelanggan Mitra (`is_special` + `discount_pct`, Migration_020). Kebijakan toko (7 Des 2026): semua pelanggan dibiarkan diskon 0% — diskon diberikan manual oleh kasir di POS (field "Diskon Nota (Rp)") setelah bertanya ke Owner mau dikasih diskon berapa per transaksi; mekanisme diskon otomatis (%) tetap ada di kode beserta tesnya, tapi tidak dipakai karena semua % = 0; bila % diisi, komponennya tersimpan di `special_discount_amount` dan dirinci di invoice, dan total tidak pernah minus (clamp C-14 tetap berlaku). Pemilih pelanggan di POS memisahkan grup **Pelanggan Mitra — diskon otomatis** dari **Pelanggan Biasa**; pelanggan baru dari daftar cepat selalu Biasa dan tidak pernah masuk suggestion Mitra.
- **Dua tabel master pelanggan.** Halaman Master Pelanggan (front-end /penjualan/ dan wp-admin) kini menampilkan tabel **Pelanggan Biasa** dan **Pelanggan Mitra** terpisah; masing-masing baris punya tombol **Ubah**, **Hapus** (nonaktifkan), dan **Pindah** (Biasa ↔ Mitra; pindah ke Biasa menghapus diskonnya).
- **Modal konfirmasi terpusat.** Semua `confirm()` bawaan browser diganti `SbConfirm` (`assets/js/sb-confirm.js` + `assets/css/sb-confirm.css`): modal di tengah layar bergaya aplikasi dengan tombol Batal / Ya, Lanjutkan. Berlaku untuk semua konfirmasi — form front-end (`data-sb-confirm`, 12 tempat), POS (bayar sebagian), dan wp-admin (hapus barcode/dokumen/barang/komponen, nonaktifkan, reset perangkat, kunci periode).
- **Tanda tangan mengikuti konteks.** Cetakan invoice/nota menampilkan nama kasir dari **shift yang aktif saat penjualan terjadi** (`shift_id` → kasir shift; tanpa shift jatuh ke kasir dokumen). PO kini bisa dicetak (`Cetak PO` di detail, `PoPrintService`) dengan blok tanda tangan **Dibuat Oleh / Marketing / Supplier** — blok Marketing terisi dari data sejak 0.17.3: penyetuju Marketing → pembuat Marketing → user `sb_marketing` yang ditunjuk (ID terkecil) → garis kosong bila belum ada user Marketing sama sekali. Surat jalan sudah menampilkan nama driver dari data surat jalan.
- **Redesain invoice (disetujui user).** Faktur Penjualan resmi disusun ulang jadi 5 blok tegas berurutan: (1) kop toko + nomor FAKTUR PENJUALAN, (2) "Ditagihkan Kepada" (nama + alamat pelanggan), (3) tabel barang, (4) ringkasan uang (subtotal, diskon, sudah dibayar, sisa) + cap status **LUNAS / BAYAR SEBAGIAN / BELUM BAYAR** yang besar, (5) tanda tangan kasir sesuai shift. Berlaku untuk semua jalur cetak invoice (front-end, POS, wp-admin); riwayat pembayaran per baris tidak lagi dicetak di faktur — angkanya sudah diringkas di blok 4.

### Kendaraan & driver surat jalan (sejak 0.17.3)

Fase C atas laporan pengujian user:

- **Master kendaraan.** Tabel `sb_vehicles` (Migration_021): Nama, Jenis, **Nomor Plat (wajib, unik)**, Status aktif. Dikelola di tab **Master Data** halaman Stok & Gudang (/stok/), kemampuan `sb_manage_inventory` seperti master lainnya. Plat dinormalisasi (huruf besar, satu spasi); plat yang sudah dipakai tidak bisa diduplikasi; kendaraan yang sudah dipakai surat jalan tidak bisa dihapus (nonaktifkan saja).
- **Pemilih driver hanya karyawan berjabatan "Driver".** Jabatan karyawan kini dipilih dari master Jabatan (sejak 0.17.7) — pemilih driver di form surat jalan hanya menampilkan karyawan **aktif** yang jabatannya persis "Driver" (bukan "Supir", "Sopir", "Supir Truk", atau jabatan lain). Sejak 0.17.5 jabatan supir bernama "Driver" saja (keputusan user 6 Des 2026) — 0.17.4 sempat memakai ejaan "supir" untuk filter/validasi padahal data memakai "Sopir", sehingga pemilih praktis kosong; diperbaiki di 0.17.5. Bila belum ada karyawan Driver, pemilih kosong dan form memakai isian teks bebas lama dengan petunjuk membuat data karyawan Driver dulu.
- **Surat jalan menyimpan referensi.** Form buat surat jalan memilih kendaraan ("Nama — PLAT") dan driver dari master; surat jalan menyimpan `vehicle_id` + `driver_employee_id`, dan cetakan menampilkan nama driver dari data karyawan + plat kendaraan. Bila master kosong, isian teks bebas lama tetap dipakai (kompatibel mundur). **Validasi service (0.17.5, port dari implementasi alternatif):** surat jalan menolak karyawan bukan-Driver atau nonaktif dan kendaraan nonaktif — baik lewat pemilih form maupun pemanggilan langsung ke service; tanda tangan surat jalan tetap nama penerbit.

### Struktur organisasi (sejak 0.17.4)

Fase D atas laporan pengujian user:

- **Bagan struktur organisasi.** Tab **"Struktur Organisasi"** di halaman Karyawan & Absensi (/karyawan/) dan halaman yang sama di wp-admin (Karyawan → Struktur Organisasi). **Ramdan di puncak sebagai Owner sekaligus Admin** (dibaca dari akun berperang `sb_owner`); di bawahnya karyawan aktif dikelompokkan per jabatan. Tampil bersih bergaya aplikasi, tanpa foto.
- **Batas yang dicatat:** data karyawan belum menyimpan atasan langsung, jadi susunan di bawah Owner adalah pengelompokan per jabatan, bukan garis atasan–bawahan — tertulis di catatan kaki bagan.

### Pengetatan hak akses absensi (sejak 0.17.6)

Atas temuan audit hak akses 7 Des 2026 (F1, F5, F3):

- **Scan tidak bisa titip absen.** `AttendanceAdmin::handle_scan()` mengambil identitas selalu dari akun login yang ditautkan ke data karyawan — `employee_id` dari POST diabaikan, baik dari halaman front-end maupun dari request langsung ke admin-post. Hanya pemegang `sb_manage_employees` yang boleh scan atas nama karyawan lain (cabang wp-admin). `redirect_to` tetap hanya menentukan tujuan redirect.
- **Check-in/out manual.** Atas nama karyawan lain wajib `sb_manage_employees`; diri sendiri tetap boleh dengan `sb_record_attendance` (identitas dari akun tertaut).
- **Izin/cuti.** Mengajukan atas nama orang lain wajib `sb_manage_employees` atau `sb_approve_leave`; non-manajer hanya untuk diri sendiri. Di form pengajuan izin front-end (/karyawan/), dropdown karyawan non-manajer hanya berisi dirinya sendiri; akun yang belum ditautkan ke data karyawan melihat pesan penautan, bukan dropdown kosong.
- **Ekspor CSV absensi.** Kini memakai `sb_view_employees` — hanya Owner dan SB Admin.
- **Bukan temuan (F4):** rekap absensi dan daftar izin semua karyawan sengaja terlihat semua peran — owner, kasir, marketing, dan driver semuanya karyawan (keputusan user 7 Des 2026).
- **Penjualan & seed dummy (GRUP 3, 0.17.6).** Cetak invoice POS (`ajaxPrint`) kini wajib `sb_view_sales` (sebelumnya hanya nonce); simpan/nonaktifkan/pindah pelanggan kini wajib `sb_process_sale` (Marketing kehilangan akses tulis master pelanggan), simpan supplier wajib `sb_manage_purchasing` (gudang dan keuangan kehilangan akses, Marketing tetap boleh); muat data dummy kini hanya Super Admin dan administrator WordPress (`sb_manage_products`, gudang tidak lagi boleh).
- **Capability mati disambungkan (GRUP 4, 0.17.6, F7).** `sb_create_sales` kini membuka checkout POS dan pembuatan penjualan wp-admin (bersama `sb_process_sale`); jenis dokumen dijaga cap spesifiknya — invoice resmi wajib `sb_create_invoice_resmi`, nota wajib `sb_create_nota_nonresmi`; void penjualan menerima `sb_void_transaction` atau `sb_process_sale` (kasir tetap bisa void). `sb_approve_stock_opname` dihapus saat itu — tidak ada alur opname di plugin (disambungkan lagi 0.17.52 saat UI opname dibangun, hanya Owner/Admin); `sb_view_own_data` tetap dicadangkan untuk layanan mandiri pegawai (mis. slip gaji sendiri) dan bukan filter absensi.

### Kontras header & kuantitas tanpa desimal (sejak 0.17.7)

Atas laporan user 7 Des 2026 (judul banner biru tidak terbaca, tombol Keluar pudar; pesan 10 barang tampil "10,000"):

- **Header banner biru kini kontras.** Nama merek, tagline, dan nama pengguna di bar atas kini putih eksplisit; tombol **Keluar** kini pil putih solid dengan teks biru gelap (sebelumnya outline putih pudar). Berlaku di semua halaman front-end (Dashboard, POS, Scan Absensi, Karyawan, Stok, Pembelian, Laporan, Penggajian, prompt login) karena semuanya memakai bar yang sama. Bila setelah pull masih tampak gelap, hard-refresh browser (Ctrl+Shift+R) — CSS memakai nomor versi plugin sebagai penanda cache.
- **Kuantitas tanpa nol ekor.** Akar masalahnya: nilai DECIMAL dari database di-echo mentah ("10.000") sehingga terbaca sepuluh ribu. Kini semua tampilan kuantitas di PO, tanda terima, kartu stok, dan master barang memakai `MoneyFormat::qty()` — 10 tampil "10", 10,5 tampil "10,5", tidak pernah "10,00" atau "10,000". Nominal Rupiah tetap tanpa desimal ("Rp 13.000.000").

### Checkout POS menjawab sukses langsung (sejak 0.17.7)

- **Checkout, buka/tutup shift, dan daftar cepat pelanggan kini menjawab sukses langsung.** Sebelumnya respons sukses dikirim dari dalam blok `try/catch`; di harness tes itu tertangkap dan dibungkus lagi jadi respons error (di WordPress nyata tidak terjadi apa-apa karena respons sukses langsung menghentikan request). Perilaku kasir tidak berubah.
- **Tes kasir cetakan tidak lagi bocor antar kelas tes.** Registry pengguna mock kini dibersihkan di awal tiap run kelas tes, jadi nama kasir di cetakan selalu dari shift-nya, bukan sisa tes lain.

### Redirect admin-post tidak lagi tertelan (sejak 0.17.7)

- **Simpan pelanggan/supplier dan pindah pelanggan kini redirect dengan benar.** Sebelumnya `wp_redirect()` dipanggil dari dalam blok `try/catch`; di harness tes itu tertangkap dan berubah jadi pesan error (di WordPress nyata tidak terjadi apa-apa karena redirect langsung menghentikan request). Perilaku admin tidak berubah: gagal tetap menampilkan pesan error, berhasil tetap kembali ke daftar.
- **Koreksi diagnosis:** tes yang gagal bukan penolakan Marketing — pemeriksaan cap `sb_process_sale` bekerja dan Marketing tetap ditolak saat menyimpan pelanggan; yang gagal adalah jalur sukses (redirect) yang tertelan. Keamanan akses tidak berubah.

### Nama tanda tangan pelaku transaksi (sejak 0.17.8)

- **Nama di blok tanda tangan kini nama pelaku transaksinya, bukan nama yang mencetak.** Berlaku di invoice resmi, nota, PO, surat jalan, dan slip gaji: nama diambil dari akun pelaku saat transaksi dilakukan (pelaku tersimpan bersama dokumen), jadi mencetak ulang sebagai orang lain tidak mengubah nama yang tercetak.
- **Bila akun pelaku tertaut ke data karyawan, tampil nama karyawannya; bila belum tertaut, tampil jabatannya saja** (mis. "Marketing", "Admin") — bukan nama akun WordPress. Bila tidak ada pelaku sama sekali, blok tetap garis kosong.
- **PO.** Urutan tidak berubah: penyetuju Marketing, lalu pembuat Marketing, lalu user Marketing yang ditunjuk (ID terkecil); hanya sumber namanya yang kini mengikuti aturan di atas.
- **Surat jalan.** Nama driver tetap snapshot dari data karyawan saat surat jalan dibuat; bila snapshot kosong, nama diambil dari data karyawan drivernya, dan bila data karyawan itu sudah dihapus tampil "Driver". Tanpa driver, kotak kendaraan tetap menampilkan "—".
- **Surat jalan (sejak 0.17.10).** Blok tanda tangan tengah kini "Driver" (bukan "Gudang"): memakai nama driver yang sama dengan di kotak kendaraan; tanpa driver tampil garis kosong. Penerima dan Hormat Kami tidak berubah.
- **Slip gaji.** "Diterima oleh" tetap nama karyawan penerima (snapshot saat gaji dihitung). "Hormat Kami" kini diisi nama pengunci periode gaji (nama karyawan tertaut, atau label perannya bila belum tertaut); slip periode yang belum dikunci tetap garis kosong.

### Kasbon tetap terbit + gerbang shift + checkout atomik (sejak 0.17.11)

- **Penjualan Kasbon tidak lagi langsung lunas.** Kasbon/tempo di POS kini menerbitkan dokumen berstatus "terbit" dengan sisa tagihan penuh — piutangnya masuk laporan umur piutang (jatuh tempo 14 hari) dan bisa dilunasi kemudian lewat form "Catat Pembayaran (Piutang)" di detail penjualan. Form pelunasan tidak lagi menawarkan metode Kasbon (piutang dilunasi dengan uang nyata: Tunai/Transfer/QRIS).
- **Lebih bayar tidak lagi lolos.** Transfer/QRIS yang melebihi sisa tagihan ditolak dengan pesan yang menyebut nominal dan sisanya; Tunai berlebih dipotong ke sisa tagihan dan kelebihannya dicatat sebagai kembalian di riwayat pembayaran.
- **Checkout POS kini memeriksa shift di server, bukan hanya di tampilan.** Penjualan ditolak bila tidak ada shift terbuka, shift sudah ditutup, shift milik kasir lain, atau gudang penjualan berbeda dari gudang shift. Jalur back-office wp-admin tidak memakai shift dan tidak berubah.
- **Checkout POS kini atomik.** Pembuatan dokumen, potong stok, dan pembayaran terjadi dalam satu transaksi: bila pembayaran gagal, tidak ada dokumen yang tertinggal, stok tidak terpotong, dan nomor dokumen tidak terpakai — kasir cukup mengulang checkout dari keranjang.
- **Faktur resmi menampilkan status kasbon dengan benar.** Dokumen kasbon penuh berlabel "BELUM BAYAR" dengan sisa penuh; "Sudah Dibayar" hanya menghitung uang nyata (kasbon diabaikan). Dokumen total Rp0 tetap berlabel "LUNAS".

### Jurnal penerimaan bersih, bayar hutang dibatasi barang diterima & HPP rata-rata (sejak 0.17.11)

- **Jurnal penerimaan kini memakai nilai bersih diskon.** Diskon baris dan diskon header dialokasikan ke tiap baris penerimaan, jadi jurnal penerimaan (Persediaan / Hutang Usaha) sama dengan total PO — bila barang diterima penuh, jumlah jurnal penerimaan sama persis dengan grand total PO.
- **Hutang supplier hanya bisa dibayar sebesar barang yang sudah diterima.** Pembayaran yang melebihi nilai barang diterima ditolak dengan pesan yang menyebut nilai yang sudah diterima; PO baru bisa dibayar lunas setelah barangnya diterima penuh.
- **Penyetuju PO harus berbeda dari pembuatnya.** Pembuat PO tidak bisa menyetujui PO buatannya sendiri — harus disetujui pengguna lain. PO lama yang pembuatnya tidak tercatat tetap bisa disetujui seperti biasa.
- **Harga pokok kini rata-rata bergerak dan HPP dijurnal tiap penjualan.** Setiap penerimaan barang memperbarui harga pokok rata-rata produk dari nilai bersih penerimaan; saat penjualan terbit, dibuat jurnal HPP (Harga Pokok Penjualan / Persediaan) sebesar jumlah terjual × harga pokok rata-rata. Bila produk belum pernah diterima, dipakai harga beli terakhir, lalu harga pokok yang diisi di Master Barang. Membatalkan penjualan juga membatalkan jurnal HPP-nya.
- **Laporan laba rugi menampilkan laba kotor.** Di bawah Total Pendapatan kini ada baris Harga Pokok Penjualan dan Laba Kotor, di wp-admin maupun halaman laporan front-end.
- **Batasan yang perlu diketahui.** Penjualan lama sebelum perubahan ini tidak punya HPP dan tidak bisa dihitung mundur dari jurnal, jadi laba kotor historis tidak tersedia. Stok awal yang masuk tanpa nilai jurnal bisa membuat saldo Persediaan tampak negatif sampai ada jurnal penilaian stok awal (perlu keputusan Owner).

### Otorisasi penjualan & pelanggan Mitra (sejak 0.17.13)

- **Menerbitkan penjualan dari wp-admin sama aturannya dengan POS** (perbaikan T3 audit logika 8 Des 2026): wajib ada shift terbuka milik penerbit di gudang itu (Owner dikecualikan), harga baris divalidasi ke harga master — mengubah harga hanya boleh Super Admin/Owner dan tercatat di audit — atribusi kasir selalu pengguna yang login, dan tanggal penjualan tidak bisa di-backdate bebas (koreksi tanggal hanya Owner).
- **Pelanggan Mitra hanya ditetapkan Owner/Admin** (perbaikan K4): mengubah pelanggan menjadi Mitra, memindah jenisnya, atau mengubah persen diskonnya butuh capability `sb_manage_special_customers` (Owner + Admin). Kasir tetap bisa mendaftarkan pelanggan biasa (termasuk daftar cepat di POS) dan mengedit data dasar pelanggan, tapi tidak bisa menjadikan pelanggan Mitra diskon 100% sendiri.
- **Kasir hanya bisa membatalkan (void) penjualannya sendiri.** Void penjualan kasir lain hanya Owner/Admin (`sb_void_transaction`).
- **Diskon kasir tanpa batas, tapi tercatat audit** (keputusan user 8 Des 2026): kasir boleh memberi diskon berapa pun tanpa persetujuan, namun setiap penjualan terbit berdiskon kasir di atas Rp0 tercatat di audit log (`sale_discount`) berisi kasir, nomor dokumen, subtotal, nominal + persen diskon kasir, komponen diskon Mitra terpisah, dan grand total — dari jalur POS, front-end, maupun wp-admin.

### Retur penjualan / nota kredit (sejak 0.17.11)

- **Penjualan yang sudah terbit atau lunas bisa diretur lewat nota retur (RT-SB/).** Dari daftar Penjualan, klik **Retur** pada baris penjualannya, isi qty retur per baris dan kondisi hasil cek barang. Hanya barang kondisi **Baik** yang kembali ke stok jual; barang **Rusak** tercatat tapi tidak menambah stok.
- **Nilai retur mengikuti harga dan diskon baris asal — dan diskon dokumen.** Retur 1 dari 2 batang yang harganya didiskon dihitung proporsional dari nilai barisnya, bukan dari harga satuan penuh. Diskon kasir dan diskon Mitra di dokumen juga ikut diperhitungkan (sejak 0.17.12, perbaikan K1 audit 8 Des 2026): penjualan subtotal Rp100.000 dengan diskon Rp50.000 yang lunas Rp50.000, diretur separuh, mengembalikan Rp25.000 — sesuai uang yang benar-benar dibayar untuk barang itu; retur penuh mengembalikan persis total yang dibayar. Qty retur kumulatif tidak bisa melebihi qty terjual — retur kedua atas barang yang sama ditolak bila sudah habis.
- **Piutang dan uang kembali menyesuaikan otomatis.** Retur atas penjualan yang belum lunas mengurangi piutang (tanpa uang keluar); retur atas penjualan lunas mengembalikan uang tunai (dari Kas) atau transfer (dari Bank); retur atas penjualan yang dibayar sebagian mengurangi piutang dulu sampai habis, sisanya baru refund. Harga pokok barang baik yang kembali juga dibalik ke Persediaan.
- **Retur penuh mengubah status penjualan menjadi "diretur".** Retur sebagian membuat penjualan tetap terbit/lunas dengan sisa yang disesuaikan. Penjualan yang sudah diretur penuh tidak bisa di-void — bila retur itu salah, batalkan nota retur-nya (stok, jurnal, dan total penjualan pulih seperti semula). Sejak 0.17.12 (perbaikan K2), penjualan yang sudah diretur SEBAGIAN juga tidak bisa di-void langsung — retur sisa barangnya, atau batalkan nota retur-nya dulu baru void penjualan. Dokumen lunas tetap tidak bisa di-void langsung; retur adalah jalur koreksinya.
- **Nota retur bisa dicetak.** Berisi nomor retur, tanggal, penjualan asal, pelanggan, barang + qty + kondisi + nilai, rincian pengembalian (kurangi piutang / refund), dan tanda tangan Penerima, Petugas, dan toko.
- **Batasan yang perlu diketahui.** Harga pokok yang dibalik memakai harga pokok rata-rata saat retur, bukan saat penjualan — bila harga pokok berubah di antaranya, ada selisih kecil. Barang rusak tidak dilacak stoknya di sistem (tidak ada gudang rusak). Surat jalan yang sudah terbit tidak ikut berubah saat barangnya diretur.

### Pengiriman sebagian & gerbang surat jalan (sejak 0.17.11)

- **Surat jalan kini bisa sebagian.** Satu penjualan boleh punya beberapa surat jalan aktif — tiap surat jalan memuat sebagian item/qty-nya (mis. kirim 4 dari 10 batang dulu, sisanya surat jalan berikutnya). Form buat surat jalan menampilkan sisa qty per baris; qty terkirim kumulatif tidak bisa melebihi qty terjual. Cetakan surat jalan hanya menampilkan barang yang dikirim surat jalan itu, dan Total Item dihitung dari baris surat jalan tersebut.
- **Kirim sebelum lunas hanya untuk Kasbon atau pelanggan Mitra.** Penjualan yang belum lunas tidak bisa dibuatkan surat jalan kecuali penjualannya Kasbon (tercatat sebagai baris pembayaran Kasbon) atau pelanggannya Mitra. Selain itu sistem menolak dengan pesan yang menyebut sisa tagihan dan menyuruh mencatat Kasbon dulu atau melunasi dulu. Penjualan yang sudah lunas selalu bisa dibuatkan surat jalan.
- **Membatalkan penjualan ikut membatalkan surat jalannya.** Semua surat jalan aktif atas penjualan yang dibatalkan ikut batal dengan alasan yang sama, dan tidak bisa dicetak lagi sebagai dokumen sah. Surat jalan yang sudah batal tetap bisa dicetak ulang sebagai arsip — cetakannya memuat penanda DIBATALKAN beserta alasannya.
- **Faktur resmi penjualan batal menampilkan cap BATAL.** Seperti nota yang sudah menampilkan badge BATAL, faktur resmi kini menampilkan cap BATAL merah beserta alasan pembatalan; cap status bayar (LUNAS/BELUM BAYAR) tetap dihitung dari uang nyata.
- **Batasan yang perlu diketahui.** Penjualan Kasbon dari POS yang dibuat sebelum perubahan ini tidak punya baris pembayaran Kasbon tercatat, jadi gerbang menolak surat jalannya sampai Kasbon dicatat sekali lewat Catat Pembayaran di back-office. Retur penuh tidak membatalkan surat jalan — barangnya memang sudah dikirim, retur adalah koreksi tersendiri; surat jalan baru juga tidak bisa dibuat dari penjualan yang sudah diretur penuh.

### Draft PO bersamaan tidak lagi deadlock (sejak 0.17.22, usulan)

- **Beberapa user kini bisa menyimpan draft PO pada detik yang sama.** Bug dari uji multi-user 13 Des 2026 — 4 draft PO paralel hanya 1 yang berhasil, sisanya kena "Gagal mencatat kunci idempotensi" walau kuncinya berbeda — akar masalahnya terbukti: `IdempotencyRegistry::claim()` lama membaca `SELECT ... FOR UPDATE` untuk baris kunci yang belum ada, sehingga mengambil gap/next-key lock pada rentang indeks unik `(scope, idem_key)`; insert transaksi lain (bahkan kunci berbeda) bertabrakan dengan gap lock itu dan membentuk deadlock InnoDB.
- **Perbaikannya:** klaim kini satu upsert atomik `INSERT ... ON DUPLICATE KEY UPDATE result_id = IF(result_id IS NULL, 0, result_id)`, lalu baris dibaca `FOR UPDATE` sesudahnya. `result_id` NULL = klaim baru milik transaksi ini, 0 = baris lama belum selesai (ditolak), > 0 = pengiriman ulang yang mengembalikan dokumen asal. Kunci sama tetap tidak membuat dokumen dobel; kunci berbeda dari user berbeda semuanya berhasil bersamaan. Karena registry-nya generik, perbaikan yang sama berlaku untuk penerimaan barang, transfer stok, penyesuaian stok, dan biaya operasional.
- **Bukti:** reproduksi MariaDB REPEATABLE READ 4 proses — pola lama 20/20 putaran hanya 1/4 sukses (3 kena deadlock 1213), pola upsert sentinel 20/20 putaran 4/4 sukses untuk kunci berbeda maupun kunci sama (1 pembuat + 3 replay hasil yang sama). Suite 825 tes lulus di VM (6 tes regresi baru `IdempotencyRegistryTest`); tes Laragon tetap otoritas akhir.
- **Tidak ada migrasi database baru dan tidak ada kewajiban deaktivasi-reaktivasi untuk 0.17.22.** (Kewajiban reaktivasi sekali saat naik dari sebelum 0.17.21 untuk Migration_033 tetap berlaku bila belum dilakukan.) Versi 0.17.22 adalah usulan; Jim menetapkan nomor final.

### Kelompok RENDAH audit tuntas (sejak 0.17.21)

Sisa terakhir audit logika backend 8 Des 2026 selesai — dengan ini kelompok KRITIS, TINGGI, SEDANG, dan RENDAH semuanya tuntas:

- **Kartu stok membawa nilai.** Tiap mutasi kini mencatat nilai Rupiah dan saldo nilai berjalan (kolom Nilai Mutasi + Saldo Nilai di kartu stok), sehingga valuasi persediaan bisa direkonsiliasi dari kartu terhadap akun Persediaan. Baris lama tampil "—" (nilainya tidak ditebak).
- **Koreksi jurnal lewat jurnal pembalik.** Jurnal biaya operasional manual yang salah bisa dibalik dari daftar Jurnal front-end Laporan dan — sejak 0.17.52 — juga dari wp-admin Jurnal (gerbang `sb_manage_journal`: Owner/Admin/Keuangan; di wp-admin praktis Owner/administrator) dengan alasan wajib — jurnal asal tidak diubah/dihapus, dan jurnal yang sudah dibalik tidak bisa dibalik lagi. Jurnal lain dikoreksi lewat dokumen sumbernya (sejak T-06 0.17.24 hanya biaya manual yang boleh dibalik manual).
- **Surat jalan wajib master.** Driver dan kendaraan surat jalan baru harus dipilih dari master karyawan (jabatan Driver) dan master kendaraan; teks bebas ditolak. Surat jalan lama tetap terbaca. Plat kendaraan dinormalisasi ("B9413FUD" = "B 9413 FUD").
- **Tanggal dokumen divalidasi.** Tanggal PO dan tanggal pembayaran supplier harus valid dan tidak di masa depan; perkiraan terima tidak boleh mendahului tanggal PO.
- **Absensi lebih adil.** Perangkat hanya terikat sesudah scan lolos validasi jarak — scan yang gagal tidak lagi mengikat HP.
- **Potongan manual tidak lenyap.** Hitung ulang gaji mempertahankan potongan manual yang sudah diinput (termasuk komponen yang masternya dinonaktifkan); bila bruto turun di bawah potongan tersimpan, hitung ulang ditolak dengan pesan jelas, bukan menolkan diam-diam.
- **Kasbon bisa dari Bank.** Saat menyetujui kasbon, sumber pencairan bisa dipilih Kas (default) atau Bank.
- **Gaji pokok terlindungi.** Admin tidak bisa mengubah gaji pokoknya sendiri (minta Owner), dan setiap perubahan gaji pokok tercatat di audit log. Penautan akun login karyawan divalidasi: akun harus ada, belum tertaut, dan bukan Owner/Administrator.
- **Update ke 0.17.21 wajib deaktivasi-reaktivasi plugin sekali** agar Migration_033 (kolom nilai kartu stok) terpasang dan capability jurnal Admin tersinkron.

### Marketing bisa lihat stok + peran Gudang/Keuangan bisa diberikan (sejak 0.17.20)

Penyesuaian untuk skenario tim kecil saat live (2 Marketing + 1 Kasir + Owner sebagai super admin):

- **Marketing kini bisa melihat stok** (halaman Stok & Gudang, tile dashboard, dan ringkasan Stok Menipis) — lihat saja, sama seperti Kasir. Marketing tetap tidak bisa mengubah stok, transfer, penyesuaian, atau master data, dan tetap tidak punya akses POS. Tujuannya supaya PO tidak dibuat "buta" tanpa tahu sisa stok.
- **Peran Gudang dan Keuangan kini muncul di pemilih peran** (centang peran di halaman pengguna wp-admin, hanya Owner yang bisa mengubahnya). Sebelumnya dua peran ini ada di sistem tapi tidak bisa diberikan lewat UI, sehingga terima barang (GR) dan bayar hutang supplier praktis hanya bisa Owner/Admin. Sekarang peran Gudang (terima barang) atau Keuangan (bayar supplier) bisa ditempelkan ke akun yang ada — satu akun boleh memegang beberapa peran — supaya toko tidak berhenti saat Owner pergi. Labelnya diselaraskan menjadi "Gudang" dan "Keuangan".
- **Segregasi tugas tidak berubah**: Marketing tetap hanya PO (tidak bisa terima barang/bayar supplier dari perannya sendiri); yang berubah hanya Owner kini bisa mendelegasikan dua langkah itu secara eksplisit.
- **Update ke 0.17.20 wajib deaktivasi-reaktivasi plugin sekali** agar hak lihat stok Marketing dan label peran baru tersinkron ke peran yang sudah ada. Tidak ada migrasi database baru.

### Persetujuan, jabatan, sinkron, dan error (sejak 0.17.19)

- **Pengajuan tidak bisa diputuskan sendiri.** Izin, lembur, dan kasbon harus diputuskan orang lain dari pembuat/pemiliknya. Kasbon karyawan nonaktif tidak bisa disetujui; lembur maks kumulatif 1.440 menit/hari dan tidak bisa masuk periode gaji terkunci; periode gaji masa depan tidak bisa diproses/dikunci. Kode komponen `bpjs`/`pph21` terkunci agar potongannya selalu masuk hutang titipan yang benar.
- **Rename jabatan mengikuti karyawan.** Mengganti nama jabatan memperbarui semua karyawan pemakainya sekaligus, jabatan terpakai tidak bisa dihapus, karyawan nonaktif tengah bulan tetap masuk rekap/gaji masa aktifnya, check-out lewat tengah malam menutup hari check-in, dan rentang izin maks 366 hari.
- **Sinkron ber-nonce dan tidak bocor.** Endpoint versi/fragmen/notifikasi wajib nonce + capability; peristiwa HR hanya untuk peran berhak data karyawan. Notifikasi perubahan diterbitkan sesudah transaksi commit dan menjangkau modul hilir (mis. jurnal membump akuntansi).
- **Error bersih.** Kegagalan database/server tampil sebagai pesan yang bisa ditindaklanjuti; detail SQL teknis hanya masuk log server, bukan layar user.
- **Form bayar supplier menyodorkan nominal yang memang bisa dibayar** (terkecil antara sisa hutang dan nilai barang diterima belum dibayar). Gudang/satuan dasar/konversi yang masih dirujuk tidak bisa diubah merusak referensi berjalan.
- **Update ke 0.17.19 wajib deaktivasi-reaktivasi plugin sekali** agar Migration_031 (`requested_by`) dan Migration_032 (`deactivated_at`) terpasang.

### Anti submit dobel + penutupan periode + shift (sejak 0.17.18)

- **Klik ganda tidak lagi menggandakan dokumen.** Penerimaan barang, transfer stok, penyesuaian stok, buat PO, dan biaya operasional membawa token tersembunyi per form: submit yang sama (klik ganda, retry jaringan, kirim ulang tanpa JavaScript) mengembalikan dokumen asal — stok, hutang, dan jurnal tidak dobel. Form yang dimuat ulang mendapat token baru untuk transaksi berikutnya yang sah. Token yang sama mengembalikan dokumen asal; token berbeda dari user berbeda yang dikirim bersamaan semuanya berhasil (sejak 0.17.22 — sebelumnya bisa deadlock, lihat bagian draft PO bersamaan di atas).
- **Penutupan periode lebih benar.** Akun beban/pendapatan yang sudah dinonaktifkan tapi masih bersaldo ikut ditutup ke laba ditahan; tanggal akhir periode di masa depan ditolak; transaksi bertanggal di periode yang sudah ditutup ditolak walau nilainya Rp0. Membuka kembali periode yang sudah ditutup **belum bisa** dari aplikasi.
- **Shift lebih aman.** Satu kasir tidak bisa punya dua shift terbuka di gudang yang sama, dan shift hanya bisa ditutup oleh kasir pemiliknya (atau Owner/Admin) — uang penutup tercatat di audit.
- **Keputusan tidak bisa dobel.** Izin, lembur, dan kasbon yang sudah diputuskan tidak bisa diputuskan lagi; jurnal kasbon hanya terposting untuk keputusan yang pertama.
- **Update ke 0.17.18 wajib deaktivasi-reaktivasi plugin sekali** agar migrasi baru (tabel kunci idempotensi + nomor urut biaya) terpasang.

### Notifikasi pop-up POS + pelanggan Mitra + search (sejak 0.17.9)

- **Notifikasi POS kini pop-up bergaya aplikasi, bukan `alert()` bawaan browser.** Komponen baru `SbNotify` (`assets/js/sb-notify.js` + `assets/css/sb-notify.css`, meniru pola `SbConfirm`): pop-up di tengah layar dengan ikon centang beranimasi (sukses, hijau) atau silang (gagal, merah), judul + baris pesan (mis. No. Dokumen, Total), tombol OK. Berlaku untuk semua 13 notifikasi POS (checkout sukses/gagal, buka/tutup shift, daftar cepat pelanggan, validasi). Urutan checkout tidak berubah: struk tetap dicetak dulu, baru pop-up muncul. Halaman lain tidak berubah (toast/notice tetap seperti semula).
- **Label "Pelanggan Khusus" kini "Pelanggan Mitra" di seluruh UI.** Jenis pelanggan tetap dua (Biasa vs Mitra, `is_special`); hanya nama tampilnya yang berubah — di pemilih POS, tabel master pelanggan, form Ubah, tombol "Pindah ke Mitra", dan rincian diskon di faktur. Nama kode (`is_special`, `discount_pct`) tidak berubah.
- **Pemilih pelanggan POS kini bisa dicari.** Kolom ketik di atas daftar pelanggan: ketik nama atau kode, muncul pelanggan yang cocok, tetap berkelompok Biasa/Mitra dengan kode + label diskon. Memilih pelanggan tetap menghitung ulang diskon seperti semula. Daftar cepat tetap membuat pelanggan Biasa (kasir tidak bisa membuat Mitra dari POS — Mitra hanya lewat Master Pelanggan).
- **Daftar pelanggan kini bisa dicari.** Master Pelanggan wp-admin dan front-end (/penjualan/) punya kotak "Cari kode atau nama..." yang menyaring daftar.
- **Kebijakan diskon (keputusan user 7 Des 2026).** Semua pelanggan dibiarkan diskon 0% di data; diskon diberikan manual oleh kasir di POS (field "Diskon Nota (Rp)") setelah bertanya ke Owner mau dikasih diskon berapa per transaksi. Mekanisme diskon otomatis (%) tetap ada di kode beserta tesnya, tapi tidak dipakai karena semua % = 0. Untuk mengubah CUST-001..004 menjadi Mitra: Master Pelanggan → "Pindah ke Mitra" (tanpa perlu isi %).

### Pelanggan wajib — tidak ada penjualan umum (sejak 0.17.0)

Atas instruksi pemilik toko, **setiap penjualan baru wajib terikat ke pelanggan terdaftar** — tidak ada lagi konsep "pelanggan umum":

- **Validasi di `SaleService`.** Membuat penjualan (checkout POS maupun form penjualan) tanpa `customer_id` yang valid dan aktif ditolak di server dengan pesan "Pilih atau daftarkan pelanggan dulu — penjualan umum tidak tersedia." Opsi "Umum" sudah tidak ada di semua pemilih pelanggan. Pembayaran kasbon/tempo dengan sendirinya selalu terikat pelanggan terdaftar.
- **Daftar cepat di POS.** Di samping pemilih pelanggan ada tombol **"+ Pelanggan Baru"** yang membuka form ringkas — Nama, Alamat lengkap, dan Telepon (ketiganya wajib) — disimpan lewat endpoint `sb_pos_customer_quick` ke master pelanggan yang sama (`CustomerRepository::createQuick()`, kode pelanggan otomatis berurutan `PLG-####`). Pelanggan baru langsung terpilih untuk transaksi yang sedang berjalan; kasir boleh memakai jalur cepat ini dengan capability penjualan yang ia pegang, sementara CRUD master pelanggan penuh tetap pada capability master seperti sebelumnya.
- **Data lama tidak berubah.** Penjualan historis tanpa pelanggan tetap tampil dan tercetak seperti semula (label "Umum" pada invoice/surat jalan kini hanya muncul untuk dokumen lama tersebut); penjualan baru selalu tampil dengan nama pelanggan.

### Tampilan front-end biru–putih (sejak 0.13.1)

Semua shortcode front-end memakai satu stylesheet bersama, `assets/css/sb-frontend.css`, yang dimuat oleh `Core\Frontend\FrontendAssets` **hanya** di halaman yang memuat shortcode plugin — dideteksi dari slug halaman plugin, shortcode di isi konten, atau shortcode di data Elementor (`_elementor_data`, tempat widget Shortcode Elementor menyimpan teksnya). Setiap output shortcode terbungkus container `.sb-app` (maks. 1100px, terpusat) dengan kartu, tabel, tombol, dan formulir bergaya sama, plus aturan responsif untuk HP.

Palet mengikuti logo Sagara Baja (`assets/images/logo.png`, biru royal ± `#0050f0`) di atas putih:

| Variabel CSS | Nilai | Pemakaian |
|---|---|---|
| `--sb-blue` | `#0050e6` | Biru utama: tombol, tautan, aksen |
| `--sb-blue-dark` | `#003fa8` | Hover & ujung gelap gradasi hero/header |
| `--sb-navy` | `#0a2470` | Teks penekanan di atas biru muda |
| `--sb-sky` | `#e8f1fe` | Latar header tabel & chip |
| `--sb-mist` | `#f4f8ff` | Latar section bergantian |
| `--sb-border` | `#d3e0f5` | Garis tepi kartu & tabel |
| `--sb-ink` / `--sb-muted` | `#0f172a` / `#64748b` | Teks utama / sekunder |
| `--sb-white` | `#ffffff` | Latar kartu |

**Header bermerek (WPCode):** berkas `snippets/wpcode-header-sagara-baja.php` adalah snippet PHP siap tempel untuk plugin WPCode di situs toko — mencetak header biru–putih (logo + nama toko dari Pengaturan, navigasi sesuai capability user, nama user + Keluar) hanya di halaman front-end plugin (9 halaman saat 0.13.1; halaman Pengaturan menyusul di 0.14.0 sehingga kini ada 10 halaman front-end), lewat hook `wp_body_open`. Petunjuk pemasangan lengkap ada di kepala berkas itu. Snippet bersifat mandiri (CSS-nya ikut tercetak), jadi header tetap tampil walau stylesheet plugin belum termuat.

**Panduan merakit halaman di Elementor:** tidak perlu widget HTML khusus — shortcode merender seluruh isi halaman.

1. Buat/edit Page WordPress (atau pakai halaman otomatis plugin — isinya sudah shortcode yang benar).
2. Edit dengan Elementor → tambahkan satu **Section** (container penuh, lebar konten "Boxed" ±1100px selaras container plugin).
3. Di dalam section, letakkan satu **widget Shortcode** dan isi dengan shortcode halamannya, mis. `[sb_dashboard]`, `[sb_sales]`, `[sb_stock]`, dst.
4. Header: aktifkan snippet WPCode di atas; matikan header tema khusus untuk halaman-halaman plugin bila tampil dobel (Theme Builder → kondisi tampilan).
5. Simpan. Stylesheet plugin termuat otomatis karena shortcode terdeteksi dari data Elementor — tidak perlu menambahkan CSS apa pun di Elementor.

```
sagara-baja-suite/
├── sagara-baja-suite.php
├── core/                   # Bootstrap, Migrator, Roles, AuditLog, DocumentSequence, Settings
├── modules/
│   ├── inventory/          # ProductRepository, StockService, StockOpnameService, CsvImport, Seeders, StockFrontend (halaman /stok/)
│   ├── sales/              # CustomerRepository, SupplierRepository, ShiftService, SaleService, PdfInvoiceService, DeliveryNoteService, PosFrontend, SalesFrontend (halaman /penjualan/)
│   ├── dashboard/          # DashboardFrontend (halaman /dashboard/, Dashboard Depan 0.9.0)
│   ├── purchasing/         # PurchaseOrderService, GoodsReceiptService, SupplierPaymentService, PurchasingAdmin (Admin UI sejak slice Sprint 4), PurchasingFrontend (halaman /pembelian/)
│   ├── accounting/         # JournalService, CashBankService, ExpenseService, PeriodService, ReportService, AccountingAdmin, ReportsFrontend (halaman /laporan/)
│   ├── hr/                 # EmployeeRepository, EmployeeDocumentRepository, EmployeeHistoryRepository, EmployeeSeeder, HrAdmin (Sprint 5 selesai 0.8.4), HrFrontend (halaman /karyawan/)
│   ├── attendance/         # AttendanceService, BarcodeService, ScanService, AttendanceAdmin (Sprint 5 + revisi 0.8.2) + ScanFrontend /scan-absensi/ (0.13.0)
│   ├── payroll/            # PayrollService, PayrollComponentService, PayslipService, PayrollReportService, PayrollAdmin, PayrollComponentAdmin (Sprint 6 + laporan gaji 0.8.1 + komponen gaji 0.8.3), PayrollFrontend (halaman /penggajian/)
│   ├── reports/            # Kerangka — Sprint 7 (dashboard + ekspor menyusul; laporan per modul ada di modul masing-masing)
│   ├── invoice/            # Kerangka — dokumen cetak saat ini di sales/PdfInvoiceService
│   └── pos/                # Kerangka — terminal POS saat ini di sales/PosFrontend
├── assets/                 # css/sb-frontend.css (gaya front-end bersama) + js/sb-sync.js (AJAX + sinkron antar-halaman) + images/logo.png
├── snippets/               # Snippet siap tempel untuk situs: header WPCode biru–putih
└── tests/                  # Unit test mandiri (tanpa PHPUnit)
```

---

## 6. Peran pengguna

| Peran WordPress | Akses |
|---|---|
| `sb_owner` (Owner / Super Admin) | Semua fitur termasuk laporan keuangan dan gaji; satu-satunya peran yang dapat mengubah **semua** pengaturan; satu-satunya peran yang dapat memberi peran (cap manajemen pengguna WordPress) |
| `sb_admin` (Admin) | Dashboard, inventory, POS/penjualan, purchasing (ketiga tahap: PO, terima barang, bayar supplier), karyawan, absensi, dan akuntansi (lihat + jurnal, termasuk jurnal pembalik manual sejak 0.17.21); tanpa pengaturan toko dan penggajian |
| `sb_cashier` (Kasir) | Terminal POS, shift kasir, cetak struk; **Harga Pokok tetap disembunyikan dari kasir POS** |
| `sb_warehouse` (Gudang, bisa diberikan lewat UI sejak 0.17.20) | Stok masuk/keluar, opname, transfer gudang, dan **terima barang** penerimaan PO (`sb_receive_goods`, segregasi pembelian sejak 0.17.17) |
| `sb_finance` (Keuangan, bisa diberikan lewat UI sejak 0.17.20) | Invoice, jurnal, laporan keuangan dan piutang/hutang, penggajian; di Purchasing **bayar hutang supplier** (`sb_pay_supplier`, segregasi pembelian sejak 0.17.17; hanya tunai/transfer) |
| `sb_employee` | Hanya absensi + data diri sendiri; slip gaji sendiri BELUM bisa dilihat (belum ada halamannya — pekerjaan lanjutan) |
| `sb_driver` (Driver, sejak 0.17.7) | Hanya absensi + data diri sendiri (sama seperti Karyawan) |
| `sb_kenek` (Kenek, sejak 0.17.7) | Hanya absensi + data diri sendiri (sama seperti Karyawan) |
| `sb_marketing` (Marketing, sejak 0.17.3) | Dashboard, Penjualan (lihat), **Stok & Gudang (lihat saja, sejak 0.17.20)**, Pembelian — hanya PO: buat/setujui PO + cetak PO (blok Marketing terisi namanya), tanpa terima barang/bayar supplier; absensi + data diri sendiri; tanpa pengaturan toko, POS/kasir, ubah stok, akuntansi, penggajian, dan kelola karyawan |

Peran Marketing (2 orang, keputusan user 6 Des 2026): role baru `sb_marketing` — lihat §6 PROGRESS 0.17.3 untuk aturan nama blok Marketing di cetak PO. **Owner** untuk edit harga di kasir = `sb_owner` (dikonfirmasi user 2 Des 2026).

**Multi-peran (sejak 0.17.7):** satu akun boleh memegang beberapa peran sekaligus — Owner mencentang peran-peran itu di halaman profil/pengguna wp-admin (mis. Ramdan = Owner + Admin, Putri = Marketing + Admin). **8 peran** yang bisa diberikan lewat UI (Owner, Admin, Kasir, Marketing, Gudang, Keuangan, Driver, Kenek — Gudang/Keuangan masuk pemilih peran sejak 0.17.20); peran lain (mis. `administrator`, `sb_employee`) tidak bisa diberikan dari sini dan tidak diubah. Pemberian peran hanya untuk Owner (`sb_manage_settings`).

**Koreksi harness tes (0.17.7, tanpa perubahan perilaku produk):** mock `sanitize_title` di `tests/bootstrap.php` kini meniru WordPress — karakter tak valid dibuang (mis. 'Supervisor!' → slug `sb_supervisor`), sehingga jabatan yang menghasilkan slug sama tetap ditolak sebagai duplikat; sebelumnya mock menghasilkan `sb_supervisor-` dan penolakan itu lolos di tes. `UserRolesAdminTest` juga membersihkan registry pengguna mock di awal/akhir agar tidak mencemari tes lain. Lihat §6 PROGRESS 0.17.7-perbaikan-tes-laragon.

**Akses wp-admin (sejak 0.9.0):** hanya `administrator` dan `sb_owner` (akun Owner a.n. Ramdan — keputusan user 2 Des 2026) yang bisa masuk wp-admin. Semua peran operasional lain dikunci oleh `AccessControl` dan bekerja dari Dashboard Depan (/dashboard/): login mereka diarahkan ke sana dan admin bar disembunyikan.

---

## 7. Referensi

Konsep dan alur dipelajari dari proyek open source berikut. Kode tidak disalin.

- WP ERP (HR, payroll, akuntansi double entry)
- Ready POS, wePOS, StoreCashier (kasir, sesi register, audit)
- Open Source Point of Sale (stok, penawaran ke invoice, cash up)

---

## 8. Konvensi pengembangan

- Seluruh aturan kerja dan standar mutu ada di [SOUL.md](SOUL.md). Wajib dibaca sebelum mengubah kode.
- Branch: `main` (stabil, selalu lulus test), `develop` (aktif), `dev` (aktif, milik kontributor Naufal).
- Commit: `tipe(modul): ringkasan`, misalnya `feat(inventory): tambah konversi satuan`.
- Jalankan `php -d zend.assertions=1 -d assert.exception=1 tests/run.php` sebelum setiap commit — harus exit 0. (Tanpa flag itu, `php tests/run.php` menolak jalan: assert() tidak aktif di php.ini production dan hasil "lulus" akan palsu.)
- Setiap perubahan perilaku disertai tes dan pembaruan README.md + [PROGRESS.md](PROGRESS.md) dalam commit/push yang sama — dokumen tidak boleh tertinggal dari kode (keputusan 2026-12-01).

---

## 9. Dokumen proyek

| Berkas | Fungsi |
|---|---|
| README.md | Gambaran proyek dan status |
| INSTALL.md | Panduan instalasi lengkap (Laragon, cPanel, symlink, import SQL) |
| PROGRESS.md | Status sprint, log keputusan, risiko, changelog |
| SOUL.md | Prinsip dan aturan kerja developer (termasuk anti AI slop dan mitigasi cacat logika) |

---

## 10. Lisensi

Belum ditentukan. Putuskan bersama klien sebelum rilis (kepemilikan kode, hak pakai, dan kewajiban pemeliharaan).


## 0.18.13
- Buka Periode Baru juga di wp-admin Laporan. PPh21+BPJS dihapus (paksa 0, kolom/slip disembunyikan). Acc kasbon/cuti/lembur satu klik Setujui/Tolak besar tanpa pilih kas/bank. Dropdown pelanggan POS fixed tidak kepotong. PWA Absen: manifest+SW+meta+tombol Unduh Aplikasi Absen di /scan-absensi/, icon 192/512.

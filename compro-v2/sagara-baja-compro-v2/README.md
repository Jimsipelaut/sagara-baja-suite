# Sagara Baja Compro v2

Tema WordPress company profile publik Sagara Baja, gaya industrial
editorial terinspirasi **Q Industrial** (Awwwards Site of the Day,
https://www.awwwards.com/sites/q-industrial): hero hitam pekat,
tipografi grotesk (Archivo) sangat besar, aksen merah `#CA0000`,
strip kategori berjalan, katalog editorial bernomor dengan filter
kategori + pencarian, band foto etalase, CTA merah, footer dengan
wordmark raksasa.

Konten sama persis dengan tema v1 (`sagara-baja-compro`, sumber
repo `Jimsipelaut/Sagara_new`): teks hero/keunggulan/CTA, katalog
24 produk dari `produk.json`, ulasan komentar WordPress termoderasi (2.3.0, pengganti Cusdis), kontak
+62 8212 792 0930, email, Facebook/TikTok, peta, dan copyright.
Hanya kulit/layout yang berubah. Tanpa Tailwind CDN; 3D hanya
bangunan katalog (Three.js, dibatasi pixelRatio-nya) — ringan di HP.

## Pasang

1. WordPress → Tampilan → Tema → Tambah Baru → Unggah
   `sagara-baja-compro-v2.zip` → Aktifkan.
2. Saat diaktifkan tema memasang halaman **Beranda** sebagai
   halaman depan (compro tampil di root). Dashboard aplikasi
   tetap di `/dashboard/`, digerbang login plugin.
3. Sesudah nonaktifkan-aktifkan ulang plugin Sagara Baja Suite,
   plugin memasang Dashboard lagi sebagai halaman depan —
   aktifkan ulang tema ini atau atur Pengaturan → Membaca →
   Halaman depan = Beranda.

Tema lama v1 tidak diubah; kembali ke v1 cukup aktifkan tema
"Sagara Baja Compro" lagi.

## Animasi & foto hero (2.1.0)

Enam animasi diadaptasi dari [Animorio](https://animorio.com)
(lisensi gratis untuk situs sendiri/klien komersial, bukan jual
ulang — https://animorio.com/en/license/): Title behind the ridge
(hero berlapis), Duotone tiles (ubin kategori), Scroll highlighter
(manifesto keunggulan), Serum product card (kartu katalog; segmen =
jenis pertanyaan karena data produk tanpa varian/harga), Key
takeaways (akordeon keunggulan), Download CV button (tombol progres
membuka katalog; tidak ada PDF katalog). GSAP 3.15.0 +
ScrollTrigger + Lenis 1.3.26 dari CDN jsDelivr; tanpa CDN/JS atau
`prefers-reduced-motion`, konten tetap tampil dan berfungsi.

Foto hero `img/hero-baja.webp` (rangka baja merah): foto oleh
**Zane Holmes** di Pexels —
https://www.pexels.com/photo/low-angle-view-of-a-steel-construction-26872298/
— Lisensi Pexels (bebas dipakai komersial, atribusi tidak wajib,
dicatat di sini). Dikompres WebP 1600px ±170 KB, tanpa watermark.
Foto lama `img/banner.webp` tidak lagi dipakai hero.

Foto band partner `img/partner-baja.webp` (interior gudang baja
berisi rak pipa/profil baja, 2.2.1 menggantikan foto etalase/rak
cat lama; pilihan pengguna dari referensi): foto oleh
**Zakhar Vozhdaienko** di Pexels —
https://www.pexels.com/photo/industrial-warehouse-with-steel-pipe-storage-36878025/
— Lisensi Pexels (bebas dipakai komersial, atribusi tidak wajib,
dicatat di sini). Dikompres WebP 1600px ±205 KB, tanpa watermark.

Bagian "Dari Fondasi Sampai Atap": ilustrasi bangunan SVG rangka
baja di atas foto hero yang diredupkan; enam komponen (fondasi
penulangan, rangka baja profil, pipa & hollow, plat & lantai deck,
atap & rangka, aksesoris) ter-highlight berurutan saat scroll dan
kliknya memfilter katalog. Label hanya nama produk/kategori nyata
dari `produk.json`.

## Bangunan 3D & hover abu-abu (2.2.0)

- Bagian "Dari Fondasi Sampai Atap" kini model **3D Three.js**
  (`assets/js/building3d.js`, Three.js 0.160.0 dari jsDelivr):
  gedung rangka baja prosedural — fondasi cakar ayam + wiremesh,
  kolom/rafter WF + bracing, kusen hollow + pipa galvanis, lantai
  deck bondek + plat, atap spandek berusuk + truss baja ringan,
  baut + gulungan kawat las. Kamera berputar dan naik mengikuti
  scroll (ScrollTrigger scrub), komponen aktif ter-highlight merah
  sinkron label 01–06, klik komponen/label memfilter katalog.
  Pencahayaan hitam–merah–abu, bayangan lembut.
- Performa: pixelRatio maks 1,75, ±355 mesh geometri sederhana,
  render berhenti saat bagian di luar layar/tab tersembunyi.
- Fallback: tanpa WebGL, `prefers-reduced-motion`, atau CDN gagal
  → ilustrasi SVG lama tampil statis lengkap, klik tetap berfungsi.
- Hover produk **abu-abu**: ubin kategori dan kartu katalog
  grayscale, hover/tap/fokus menjadi warna asli. Merah hanya
  aksen tipografi, tombol, dan highlighter keunggulan.


## Ulasan & performa (2.3.0)

- **Ulasan tanpa layanan luar**: form nama + rating bintang 1–5 +
  ulasan di bagian Testimoni, tersimpan sebagai komentar halaman
  Beranda **menunggu moderasi** — admin menyetujui/menolak di
  wp-admin > Komentar; yang disetujui tampil di halaman depan.
  AJAX + cadangan POST tanpa JS, anti-spam nonce + honeypot +
  jebakan waktu + batas tautan + batas 5 kiriman/jam/IP.
  Embed Cusdis dihapus (layanannya down).
- **Performa**: awal halaman hanya `script.js` (defer). GSAP +
  ScrollTrigger dimuat malas saat bagian animasi mendekat/browser
  idle, Lenis hanya desktop pointer halus (HP scroll native),
  Three.js + `building3d.js` hanya saat bagian 3D mendekat.
  Peta Google klik-untuk-muat. Font Archivo 3 bobot +
  `display=swap` + preconnect, hero di-preload. Gambar
  dikompres ulang (logo 49→3 KB, hero 170→123 KB, partner
  205→95 KB), katalog/ubin lazy + decoding async + dimensi.
  3D: pixelRatio maks 1,5 (HP 1,25), bayangan 512 di layar kecil.

## UI/UX (2.4.0)

Perbaikan audit UI/UX 22 Des 2026 (nomor 1–6), gaya Q Industrial,
animasi Animorio + gedung 3D, hover abu-abu→warna, dan isi
`produk.json` tidak berubah:

1. Pencarian katalog menembus semua kategori (filter aktif direset
   saat mengetik), tombol × bersihkan pencarian, hasil kosong
   menampilkan kata kunci + tombol Reset filter.
2. Kontras + ukuran teks kecil dinaikkan (menu, eyebrow, label
   ubin, segmen produk, daftar 3D, footer, form ulasan); kontrol
   utama target klik ≥44px.
3. Keunggulan langsung terbaca: teks manifesto tidak lagi pucat,
   sorot merah jadi garis bawah (bukan coretan), akordeon 3 poin
   tidak ditutup otomatis.
4. Ulasan kosong tampil ringkas; peta menampilkan placeholder
   "Memuat peta…" saat diklik; footer menampilkan alamat yang
   sudah ada di tema (Setu, Cijengkol — Bekasi) + format telepon
   rapi + tautan Kontak. Jam buka tidak ditampilkan (tidak ada
   datanya).
5. Katalog ringkas: ubin kategori lebih pendek, pencarian besar
   di awal baris filter, pill + ubin sinkron satu sistem, grid
   hasil sedikit tidak menyisakan bidang kosong raksasa, urutan
   kategori 3D disamakan dengan katalog.
6. Tombol produk "Tanya via WhatsApp" berikon WA, target klik
   besar, pilihan awal Harga, kalimat pesan otomatis diperbaiki.


## Shimakawa + Rogers-O'Brien (2.5.0)

Konsep pilihan pengguna 22 Des 2026 ("konsep Shimakawa sama yang
pertama oke", lalu "animasinya juga dong samain kaya 2 web itu"):

- **Header pill melayang** putih blur (Shimakawa) dengan split nav
  logo di tengah + CTA merah "Hubungi Kami" (Rogers-O'Brien);
  turun masuk saat muat, menyusut sesudah scroll. HP: logo +
  CTA + burger.
- **Hero full-screen** foto rangka baja merah yang sudah ada
  (Zane Holmes/Pexels, lisensi sama) dengan overlay gradasi
  hitam-merah, bingkai garis tipis, label vertikal
  "Setu, Cijengkol — Bekasi", headline condensed Oswald raksasa
  dua baris kiri bawah (SAGARA / BAJA outline) reveal masker
  per baris, parallax + scale foto perlahan saat scroll.
  Keterbatasan foto: aset tema tidak punya foto pekerja
  membelakangi kamera ala Shimakawa dan tidak mengunduh foto
  orang tanpa lisensi jelas, jadi komposisi tipografi + overlay
  di atas foto baja yang ada.
- **Progress tipis bawah hero**: pesan keunggulan berganti
  (01 SNI, 02 Harga Kompetitif, 03 Pengiriman Tepat Waktu —
  teks keunggulan yang sudah ada) dengan bar merah + tombol
  pemilih; jeda saat hover/fokus, tidak berputar di
  reduced-motion.
- **Side rail vertikal** desktop (Katalog/Telepon/WhatsApp,
  geser masuk berurutan, menggantikan tombol WA melayang di
  desktop; HP tetap tombol melayang).
- **Animasi sekarakter referensi**: reveal masker per baris,
  header pill berubah saat scroll, marquee jeda saat hover,
  CTA magnetik halus (pointer halus saja), reveal antar-section
  + garis merah menyapu di kepala bagian, ubin kategori dan
  kartu katalog stagger. GSAP ScrollTrigger tetap lazy,
  `prefers-reduced-motion` mematikan semuanya.
- Tipografi bagian lain diselaraskan Oswald condensed.
  Perbaikan 2.4.0 (pencarian menembus filter, kontras, tombol
  Tanya via WhatsApp, ulasan ringkas, footer alamat), gedung
  3D, katalog 24 produk, dan hover abu-abu→warna tidak berubah.
  Font tambah Oswald 500/600/700 (display=swap).

## Perbaikan staging (2.5.1)

- Breakpoint desktop turun ke 1024px: logo tengah split nav +
  side rail ramping tampil mulai 1024px (sebelumnya >1100px,
  sehingga di ±1024px konsep 2.5.0 tidak terlihat).
- Hero 100svh dipadatkan (headline dibatasi svh, meta/progress
  rapat, overlay merah diperkuat) agar headline + CTA +
  progress terlihat tanpa scroll di 1024x768 dan HP.
- Label segmen produk (SPESIFIKASI) tidak terpotong.
- Gedung 3D lebih terang (cahaya, fog, tone mapping, label).
- scroll-margin-top bagian + header pill berbingkai merah.

## 2.5.2 (22 Des 2026)
Preloader logo SB sekali per sesi: layar hitam, logo + SAGARA BAJA reveal, garis merah menyapu, tirai terbelah maks ~1,2 dtk; klik/tekan lewati; reduced-motion & tanpa JS tanpa preloader.

## 2.6.0 (22 Des 2026)
Warna dasar biru-putih-hitam-kuning menggantikan aksen merah:
biru tua `#0B3C8C`, biru `#1256C4`, kuning `#FFC400` (CTA teks
hitam), hitam, putih; foto hero rangka merah diberi duotone/
overlay biru kuat. Navbar logo + tulisan SAGARA BAJA di kiri,
menu tengah, CTA kuning kanan. Loading screen pola SILENCIO
(Awwwards): panel biru tua-hitam, logo SB menguat, SAGARA BAJA
condensed raksasa reveal ter-masking, garis kuning menyapu,
panel terangkat membuka hero; total maks ~1,6 dtk, sekali per
sesi, klik lewati, reduced-motion/tanpa JS tanpa preloader.
Gedung 3D aktif kuning, rim biru. Fungsi katalog/ulasan/WA utuh.


## 2.6.1 (22 Des 2026)
Layer/duotone biru hero dihilangkan atas keluhan pengguna: foto
hero diganti gudang baja `partner-baja.webp` (netral, tutup pipa
biru + crane kuning selaras palet) tampil natural dengan gradasi
hitam dari bawah/kiri; biru hanya aksen tipis (garis/badge/hover).
Loading screen hitam dominan dengan glow biru halus; marquee dan
section CTA hitam beraksen kuning-biru, bukan bidang biru datar.
Palet biru-putih-hitam-kuning dan semua fungsi tetap.

## 2.7.0 (22 Des 2026)
Loading screen Blueprint Baja (adaptasi Heron AI, Awwwards,
konsep 1 pilihan pengguna): layar hitam grid blueprint biru
tipis, garis kuning SVG menggambar rangka gedung baja
(kolom-kuda-kuda-atap), logo SB transparan muncul di
sambungan puncak, garis progres kuning + persen mono,
langkah 001 MENYIAPKAN BAJA - 002 MEMUAT KATALOG - 003 SIAP,
SAGARA BAJA reveal kiri bawah, tirai terbelah vertikal;
total maks 1,4 dtk, sekali per sesi, klik/tekan lewati,
reduced-motion tanpa preloader, HP garis dikurangi.
Logo dibuat transparan beneran (alpha dari luminansi,
tanpa kotak): `logo-transparan.webp` putih untuk loading
screen/footer/favicon, `logo-biru.webp` untuk navbar pill
putih. Fungsi lain 2.6.1 utuh.

## 2.7.1 (22 Des 2026)
Logo loading screen dibuat 3D lalu fade in: lapisan logo
transparan bertumpuk offset translateZ membentuk ketebalan
ekstrusi biru tua ke kuning, masuk rotateY/rotateX miring +
fade + scale, kilau cahaya menyapu permukaan (mask logo),
bayangan jatuh, menetap frontal menyala di puncak rangka
blueprint. CSS transform saja tanpa WebGL, total tetap maks
1,4 dtk, sekali per sesi, reduced-motion tanpa preloader.
Navbar logo hover tilt 3D halus di desktop. Blueprint dan
semua fungsi 2.7.0 utuh.

## 2.8.0 (22 Des 2026)
Loading screen Bangunan 3D + SAGARA BAJA gaya Valorant:
rangka gudang baja CSS 3D terakit bertahap (lantai grid,
kolom, balok, atap spandek, kamera berputar pelan), logo 3D
di puncak, nama condensed miring potongan sudut tajam +
glitch slice. Total ~2,7 dtk sekali per sesi.

## 2.8.1 (22 Des 2026)
Koreksi warna pengguna: putih-biru dominan, hitam latar,
kuning hanya aksen sekunder tipis (garis kecil, ujung
progres, slash kecil). Loading screen nama putih + BAJA
outline biru terang, atap bangunan baja biru-putih terang,
CTA/pill katalog biru teks putih, marquee biru-putih,
manifesto sorot biru muda, gedung 3D aktif biru terang.
Font nama kembali condensed tegak elegan gaya pertama (tanpa skew/glitch). Transisi keluar: pintu gudang terbuka bercahaya, kamera zoom/fade menembus pintu masuk ke hero/home. Fungsi 2.8.0 utuh.

## 2.9.0
Loading screen tanpa bangunan: logo SB transparan 3D besar di tengah
(ekstrusi biru berlapis, fade in miring lalu tegak, kilau menyapu,
cahaya biru halus), SAGARA BAJA condensed tegak reveal ter-masking,
progres biru aksen kuning tipis + persen/langkah, keluar fade+scale
ke hero. ~2,4 dtk, sekali per sesi, klik lewati, reduced-motion aman.


## 2.10.0
Hero dinaikkan ke tengah layar (judul, deskripsi, tombol, dan
progress keunggulan muat satu layar desktop + HP, tidak kepotong).
Loading screen scaffolding: rangka pipa baja terakit bertahap,
siluet pekerja berhelm/rompi memasang logo SB dan huruf
SAGARA BAJA satu-satu berurutan di tengah rangka. Putih-biru
dominan, kuning aksen tipis, ~2 dtk, sekali per sesi, klik lewati,
reduced-motion aman. Tanpa bangunan.

## 2.10.1
Model 3D Rangka Baja lebih interaktif: scroll roda atau seret
mouse/sentuh di atas preview memutar kamera orbit (dengan damping
dan inersia ringan) tanpa menggulir halaman; scroll/seret di luar
preview tetap menggulir halaman seperti biasa. Petunjuk kecil
"Scroll di bangunan untuk memutar" tampil di preview. Klik komponen
untuk filter katalog tetap bekerja, fallback SVG tidak berubah.

## 2.10.2
Background footer animasi loop mengisi blank space: grid blueprint
bergeser pelan, pipa/hollow baja melintas beda arah/kecepatan, teks
outline SAGARA BAJA + BESI & BAJA · BEKASI berjalan dua arah, cahaya
biru berdenyut dan sapuan garis kuning tipis. Murni CSS
(transform/opacity, tanpa JS/gambar), di belakang teks footer dan
tidak mengganggu keterbacaan, putih-biru dominan kuning aksen tipis,
reduced-motion animasi mati.

## 2.10.3
- Loading screen tanpa scaffolding/pekerja/bangunan: logo SB dirakit dari 9 potongan menyatu, huruf SAGARA BAJA masuk satu-satu, aksen kuning tipis, ~2 detik sekali per sesi.
- Hero naik, putar model 3D saat scroll di bangunan, dan footer animasi loop dari 2.10.2 dipertahankan.

## 2.10.4
- Loading screen simpel elegan (pilihan pengguna): logo SB utuh
  fade+scale halus, SAGARA BAJA reveal bersih (BAJA outline biru),
  garis biru tipis, subteks kecil. Tanpa potongan/scaffolding/
  pekerja/bangunan/persen. ~1,5 detik, sekali per sesi, klik lewati,
  reduced-motion aman.
- Footer animasi disederhanakan (koreksi pengguna): hanya teks
  outline SAGARA BAJA raksasa berjalan pelan (58 detik/putaran) di
  posisi kata footer; grid blueprint, pipa melintas, teks dua arah,
  cahaya berdenyut, dan sapuan garis dibuang. Reduced-motion diam.
- Hero naik + putar model 3D saat scroll di bangunan dipertahankan.

## 2.10.5
- Footer balik animasi loop 2.10.2 (grid blueprint, pipa melintas, teks outline dua arah, glow, sapuan kuning) — pengguna: cakepan yg sebelumnya.
- Loading tanpa logo, hanya kata SAGARA BAJA: huruf masked-rise per huruf + blur settle (inspirasi Animorio Logo loader), counter 0–100 + curtain wipe (pola Awwwards Site of the Year), putih-biru kuning aksen tipis, ~2 detik sekali per sesi.

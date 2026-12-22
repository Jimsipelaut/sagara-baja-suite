<?php
/**
 * Halaman depan publik Sagara Baja v2 (company profile).
 *
 * Gaya 2.5.0 gabungan Shimakawa + Rogers-O'Brien di atas Q Industrial: header pill melayang, hero foto overlay hitam-biru, tipografi grotesk raksasa,
 * warna biru-putih-hitam-kuning, katalog editorial + filter kategori.
 * Seluruh teks, produk, kontak, dan CTA sama persis dengan v1
 * (repo vanilla Jimsipelaut/Sagara_new). Halaman aplikasi tetap
 * di slug-nya sendiri dan digerbang login plugin.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$sb_uri = esc_url( get_template_directory_uri() );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<script>
/* 2.10.8 preloader teks saja SAGARA BAJA (tanpa logo): huruf masked-rise
   + blur settle + counter + curtain wipe, dilambatkan total ~2,85 dtk.
   Tampil SETIAP refresh (tanpa batas sekali per sesi), kecuali
   reduced-motion; pengaman inline menghapusnya maks 3,6 dtk walau
   script utama gagal. Tanpa JS kelas tidak pernah terpasang. */
(function(){try{
  if(window.matchMedia('(prefers-reduced-motion: reduce)').matches)return;
  document.documentElement.classList.add('sb-preload');
  setTimeout(function(){document.documentElement.classList.remove('sb-preload');},3600);
}catch(e){}})();
</script>
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>

<div class="preloader" id="sb-preloader" aria-hidden="true">
  <div class="preloader-panel tx-panel"></div>
  <div class="preloader-in tx-in">
    <p class="tx-name"><span class="tx-word"><span class="tx-letter " style="--i:0">S</span><span class="tx-letter " style="--i:1">A</span><span class="tx-letter " style="--i:2">G</span><span class="tx-letter " style="--i:3">A</span><span class="tx-letter " style="--i:4">R</span><span class="tx-letter " style="--i:5">A</span></span><span class="tx-word tx-word-baja"><span class="tx-letter tx-letter-b" style="--i:6">B</span><span class="tx-letter tx-letter-b" style="--i:7">A</span><span class="tx-letter tx-letter-b" style="--i:8">J</span><span class="tx-letter tx-letter-b" style="--i:9">A</span></span></p>
    <span class="tx-line" aria-hidden="true"></span>
    <p class="tx-sub">Pusat Besi &amp; Baja — Bekasi</p>
    <p class="tx-count" data-tx-count>0</p>
  </div>
</div>

<header class="topbar">
  <a class="brand" href="#hero" aria-label="Sagara Baja — Beranda">
    <img src="<?php echo $sb_uri; ?>/img/logo-biru.webp" alt="Logo Sagara Baja" width="42" height="46" decoding="async">
    <span>Sagara Baja</span>
  </a>
  <nav class="topnav" aria-label="Navigasi utama">
    <a href="#hero">Beranda</a>
    <a href="#features">Keunggulan</a>
    <a href="#products">Produk Kami</a>
    <a href="#testimonials">Ulasan</a>
    <a href="#contact">Kontak Kami</a>
  </nav>
  <div class="topbar-right">
    <a class="btn-wa" target="_blank" rel="noopener"
       href="https://wa.me/6282127920930?text=Halo,%20Sagara%20Baja,%20saya%20ingin%20berkonsultasi%20mengenai%20kebutuhan%20proyek%20saya.">Hubungi Kami</a>
    <button class="burger" id="open-button" aria-label="Buka menu" aria-expanded="false" aria-controls="mobilemenu">&#9776;</button>
  </div>
</header>

<div class="mobilemenu" id="mobilemenu">
  <button class="close" id="close-button" aria-label="Tutup menu">&times;</button>
  <a href="#hero">Beranda</a>
  <a href="#features">Keunggulan</a>
  <a href="#products">Produk Kami</a>
  <a href="#testimonials">Ulasan</a>
  <a href="#contact">Kontak Kami</a>
</div>

<main>
  <!-- HERO — Animorio "Title behind the ridge": foto banner yang sama
       dua lapis, judul di tengah, siluet lapis depan (clip-path) di
       atasnya; saat scroll judul naik dari balik siluet (GSAP scrub). -->
  <section class="hero" id="hero">
    <img class="hero-img" src="<?php echo $sb_uri; ?>/img/partner-baja.webp" alt="Gudang baja Sagara Baja" fetchpriority="high" decoding="async">
    <div class="hero-haze" aria-hidden="true"></div>
    <div class="wrap hero-in">
      <div class="hero-title">
        <p class="eyebrow"><span class="eyebrow-rule" aria-hidden="true"></span>Pusat Besi &amp; Baja — Bekasi</p>
        <h1><span class="hero-line">Sagara</span><span class="hero-line row2"><span class="baja">Baja</span><span class="dot" aria-hidden="true"></span></span></h1>
      </div>
      <div class="hero-meta">
        <p class="hero-tag">Menyediakan segala kebutuhan konstruksi Anda dengan harga terbaik dan kualitas terjamin.</p>
        <div class="hero-cta">
          <a href="#products" class="btn btn-red">Katalog Produk</a>
          <a href="#contact" class="btn btn-ghost">Hubungi Kami</a>
        </div>
      </div>
    </div>
    <p class="hero-side-label" aria-hidden="true">Setu, Cijengkol — Bekasi</p>
    <div class="wrap hero-progress-wrap">
      <div class="hero-progress" data-hero-progress>
        <p class="hero-msg" data-hero-msg aria-live="polite"><b>01</b><span>Produk Berkualitas (SNI)</span></p>
        <div class="hero-progress-track" aria-hidden="true"><span data-hero-bar></span></div>
        <div class="hero-progress-btns" role="tablist" aria-label="Keunggulan Sagara Baja">
          <button type="button" role="tab" aria-selected="true" data-hero-dot="0">01 SNI</button>
          <button type="button" role="tab" aria-selected="false" data-hero-dot="1">02 Harga</button>
          <button type="button" role="tab" aria-selected="false" data-hero-dot="2">03 Pengiriman</button>
        </div>
      </div>
    </div>
    <div class="hero-ridge" aria-hidden="true">
      <img src="<?php echo $sb_uri; ?>/img/partner-baja.webp" alt="">
    </div>
  </section>

  <!-- STRIP KATEGORI -->
  <div class="strip" aria-hidden="true">
    <div class="strip-track">
      <?php
      $sb_kategori = [ 'Besi Beton &amp; Penulangan', 'Pipa &amp; Hollow', 'Baja Profil', 'Plat &amp; Lantai Deck', 'Atap &amp; Rangka', 'Aksesoris' ];
      for ( $sb_i = 0; $sb_i < 2; $sb_i++ ) {
        foreach ( $sb_kategori as $sb_k ) {
          echo '<span>' . $sb_k . '</span><b>&#9679;</b>';
        }
      }
      ?>
    </div>
  </div>

  <!-- KEUNGGULAN -->
  <section class="features" id="features">
    <div class="wrap">
      <div class="sec-head reveal">
        <div>
          <p class="eyebrow">Keunggulan</p>
          <h2>Mengapa Memilih<br>Sagara Baja?</h2>
        </div>
        <p>Komitmen kami untuk kepuasan dan kesuksesan proyek Anda.</p>
      </div>
      <!-- Animorio "Scroll highlighter": manifesto dari teks keunggulan
           yang sudah ada persis; kata terungkap mengikuti scroll,
           tiga judul keunggulan tersorot merah. -->
      <p class="manifesto" data-manifesto><span data-frase>Produk Berkualitas (SNI)</span> — kami hanya menyediakan produk besi dan baja dengan standar kualitas terbaik untuk menjamin kekuatan dan ketahanan konstruksi Anda. <span data-frase>Harga Kompetitif</span> — dapatkan penawaran harga terbaik di area Bekasi dan sekitarnya, solusi hemat untuk proyek skala besar maupun kecil. <span data-frase>Pengiriman Tepat Waktu</span> — dengan armada kami sendiri, kami menjamin pengiriman yang andal dan sesuai jadwal untuk menjaga kelancaran proyek Anda.</p>

      <!-- Animorio "Key takeaways": akordeon ringkasan keunggulan. -->
      <div class="kt reveal" data-kt>
        <h3 class="kt-head">
          <button class="kt-btn" type="button" data-kt-btn aria-expanded="true" aria-controls="kt-points">
            <svg class="kt-lines" viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 4h11"/><path d="M2.5 8h11"/><path d="M2.5 12h7"/></svg>
            <span>Keunggulan Sagara Baja</span>
            <span class="kt-meta">3 poin</span>
            <svg class="kt-chev" viewBox="0 0 12 12" aria-hidden="true"><path d="M3 4.5l3 3 3-3"/></svg>
          </button>
        </h3>
        <div class="kt-fold" data-kt-fold>
          <ul class="kt-points" id="kt-points">
            <li>
              <svg viewBox="0 0 16 16" aria-hidden="true"><path pathLength="1" d="M3.5 8.4l3 3 6-6.6"/></svg>
              <div><p class="num">01</p><h4>Produk Berkualitas (SNI)</h4>
              <p>Kami hanya menyediakan produk besi dan baja dengan standar kualitas terbaik untuk menjamin kekuatan dan ketahanan konstruksi Anda.</p></div>
            </li>
            <li>
              <svg viewBox="0 0 16 16" aria-hidden="true"><path pathLength="1" d="M3.5 8.4l3 3 6-6.6"/></svg>
              <div><p class="num">02</p><h4>Harga Kompetitif</h4>
              <p>Dapatkan penawaran harga terbaik di area Bekasi dan sekitarnya. Solusi hemat untuk proyek skala besar maupun kecil.</p></div>
            </li>
            <li>
              <svg viewBox="0 0 16 16" aria-hidden="true"><path pathLength="1" d="M3.5 8.4l3 3 6-6.6"/></svg>
              <div><p class="num">03</p><h4>Pengiriman Tepat Waktu</h4>
              <p>Dengan armada kami sendiri, kami menjamin pengiriman yang andal dan sesuai jadwal untuk menjaga kelancaran proyek Anda.</p></div>
            </li>
          </ul>
        </div>
      </div>
    </div>
  </section>


  <!-- BANGUNAN DARI KATALOG: model 3D Three.js rangka baja
       (assets/js/building3d.js); komponen ter-highlight berurutan
       saat scroll halaman, sedangkan scroll roda/seret di atas
       preview memutar kamera orbit tanpa menggulir halaman. Tanpa
       WebGL/reduced-motion: ilustrasi SVG di bawah yang tampil.
       Label hanya nama produk/kategori nyata dari produk.json.
       Klik komponen/label = filter katalog kategori terkait. -->
  <section class="building" id="building">
    <img class="building-bg" src="<?php echo $sb_uri; ?>/img/hero-baja.webp" alt="" loading="lazy" decoding="async" aria-hidden="true">
    <div class="wrap">
      <div class="sec-head reveal">
        <div>
          <p class="eyebrow">Satu Bangunan, Satu Toko</p>
          <h2>Dari Fondasi<br>Sampai Atap</h2>
        </div>
        <p>Scroll untuk melihat komponennya — semuanya dari katalog kami. Klik komponen untuk melihat produknya.</p>
      </div>
      <div class="bld-grid">
        <div class="bld-stage" data-bld>
          <div class="bld-canvas" data-bld-canvas data-lenis-prevent><span class="bld-badge">Model 3D &mdash; Rangka Baja</span><span class="bld-orbit-hint">Scroll di bangunan untuk memutar</span></div>
          <svg class="bld-svg" viewBox="0 0 920 640" role="img"
               aria-label="Ilustrasi bangunan rangka baja: fondasi besi beton, rangka baja profil, pipa dan hollow, lantai deck, atap spandek, aksesoris">
            <!-- tanah -->
            <line x1="30" y1="586" x2="890" y2="586" class="bld-ground"/>
            <g class="bld-hatch" aria-hidden="true">
              <path d="M70 586l-16 20M150 586l-16 20M230 586l-16 20M310 586l-16 20M390 586l-16 20M470 586l-16 20M550 586l-16 20M630 586l-16 20M710 586l-16 20M790 586l-16 20M860 586l-16 20"/>
            </g>

            <!-- 1 fondasi: penulangan -->
            <g class="bld-part" data-cat="penulangan" tabindex="0" role="button" aria-label="Besi Beton dan Penulangan">
              <path class="fill-soft" d="M150 586l26-58h84l26 58zM634 586l26-58h84l26 58z"/>
              <path class="ln" d="M150 586l26-58h84l26 58M634 586l26-58h84l26 58"/>
              <path class="ln thin" d="M196 586v-58M218 586v-58M240 586v-58M680 586v-58M702 586v-58M724 586v-58"/>
              <path class="ln thin" d="M186 560h64M186 540h64M670 560h64M670 540h64"/>
              <path class="ln thin" d="M286 586h348M286 566h348M330 586v-20M390 586v-20M450 586v-20M510 586v-20M570 586v-20"/>
            </g>

            <!-- 2 rangka: baja profil -->
            <g class="bld-part" data-cat="profil" tabindex="0" role="button" aria-label="Baja Profil">
              <path class="fill-steel" d="M200 528V250h36v278zM684 528V250h36v278z"/>
              <path class="ln" d="M200 528V250h36v278M684 528V250h36v278"/>
              <path class="fill-steel" d="M188 222h544v28H188z"/>
              <path class="ln" d="M188 222h544v28H188z"/>
              <path class="ln thin" d="M236 500L684 278M684 500L236 278"/>
              <path class="ln" d="M444 250v278h32V250"/>
            </g>

            <!-- 3 pipa & hollow: kusen + pipa tegak -->
            <g class="bld-part" data-cat="pipa" tabindex="0" role="button" aria-label="Pipa dan Hollow">
              <rect class="fill-glass" x="272" y="292" width="132" height="150"/>
              <rect class="fill-glass" x="516" y="292" width="132" height="150"/>
              <path class="ln" d="M272 292h132v150H272zM516 292h132v150H516z"/>
              <path class="ln thin" d="M338 292v150M272 367h132M582 292v150M516 367h132"/>
              <path class="ln" d="M762 528V292M782 528V292M762 292h20"/>
              <path class="ln thin" d="M762 340h20M762 420h20"/>
              <rect class="fill-glass" x="272" y="466" width="376" height="62"/>
              <path class="ln" d="M272 466h376v62H272z"/>
              <path class="ln thin" d="M366 466v62M460 466v62M554 466v62"/>
            </g>

            <!-- 4 plat & lantai deck -->
            <g class="bld-part" data-cat="plat" tabindex="0" role="button" aria-label="Plat dan Lantai Deck">
              <path class="fill-deck" d="M188 442h544l-14 24H202z"/>
              <path class="ln" d="M188 442h544l-14 24H202z"/>
              <path class="ln thin" d="M240 442l-6 24M320 442l-6 24M400 442l-6 24M480 442l-6 24M560 442l-6 24M640 442l-6 24"/>
            </g>

            <!-- 5 atap & rangka -->
            <g class="bld-part" data-cat="atap" tabindex="0" role="button" aria-label="Atap dan Rangka">
              <path class="fill-roof" d="M140 226L460 78l320 148-22 26L460 122 162 252z"/>
              <path class="ln" d="M140 226L460 78l320 148M162 252L460 122l298 130"/>
              <path class="ln thin" d="M236 186l224-64 224 64M300 158l160-46 160 46"/>
              <path class="ln thin" d="M460 122v100M340 160l-40 62M580 160l40 62M460 160l-120 62M460 160l120 62"/>
              <path class="ln thin" d="M210 208l18 30M300 168l18 30M390 130l18 30M520 130l-18 30M610 168l-18 30M700 208l-18 30"/>
            </g>

            <!-- 6 aksesoris: baut & titik las -->
            <g class="bld-part" data-cat="aksesoris" tabindex="0" role="button" aria-label="Aksesoris">
              <g class="fill-acc">
                <circle cx="218" cy="236" r="8"/><circle cx="460" cy="236" r="8"/><circle cx="702" cy="236" r="8"/>
                <circle cx="218" cy="454" r="8"/><circle cx="702" cy="454" r="8"/>
                <circle cx="460" cy="100" r="8"/><circle cx="772" cy="300" r="7"/>
              </g>
              <path class="ln spark" d="M460 66v-22M438 74l-16-16M482 74l16-16M772 262v-20M752 270l-14-14M792 270l14-14"/>
            </g>
          </svg>
        </div>
        <ol class="bld-list">
          <li><button type="button" data-cat="penulangan"><b>01</b><span><strong>Besi Beton &amp; Penulangan</strong><small>Besi Beton · Wiremesh · Ring Cakar Ayam</small></span></button></li>
          <li><button type="button" data-cat="pipa"><b>02</b><span><strong>Pipa &amp; Hollow</strong><small>Pipa Galvanis · Hollo Hitam · Hollo Galvanis</small></span></button></li>
          <li><button type="button" data-cat="profil"><b>03</b><span><strong>Baja Profil</strong><small>Besi WF · Besi H-Beam · Besi UNP · Besi Siku</small></span></button></li>
          <li><button type="button" data-cat="plat"><b>04</b><span><strong>Plat &amp; Lantai Deck</strong><small>Plat Eser Galvanis · Plat Eser Hitam · Plat Bordes · Bondek Galvalum</small></span></button></li>
          <li><button type="button" data-cat="atap"><b>05</b><span><strong>Atap &amp; Rangka</strong><small>Atap Spandek Polos · Atap Spandek Pasir · Baja Ringan · Atap UPVC Single/Double · Seng Baja Ringan</small></span></button></li>
          <li><button type="button" data-cat="aksesoris"><b>06</b><span><strong>Aksesoris</strong><small>WD 4x6 · WD 14 · Kawat las RD 260 · Produk Lainnya</small></span></button></li>
        </ol>
      </div>
    </div>
  </section>

  <!-- KATALOG -->
  <section class="products" id="products">
    <div class="wrap">
      <div class="sec-head reveal">
        <div>
          <p class="eyebrow">Katalog</p>
          <h2>Produk Kami</h2>
        </div>
        <p>Pilih kategori untuk melihat produk yang tersedia.</p>
      </div>

      <!-- Animorio "Duotone tiles": ubin kategori abu-abu (grayscale);
           hover/tap/fokus = warna asli, ubin lain memudar.
           Klik memilih filter kategori di bawah. -->
      <div class="tiles" data-tiles>
        <?php
        $sb_tiles = [
          [ 'penulangan', 'Besi Beton &amp; Penulangan', 'BesiBeton.webp', 3 ],
          [ 'pipa', 'Pipa &amp; Hollow', 'PipaGalvanis.webp', 3 ],
          [ 'profil', 'Baja Profil', 'BesiWF.webp', 4 ],
          [ 'plat', 'Plat &amp; Lantai Deck', 'BondekGalvalum.webp', 4 ],
          [ 'atap', 'Atap &amp; Rangka', 'SpandekPolos.webp', 6 ],
          [ 'aksesoris', 'Aksesoris', 'RD.webp', 4 ],
        ];
        foreach ( $sb_tiles as $sb_t ) {
          echo '<button type="button" class="tile" data-tile="' . esc_attr( $sb_t[0] ) . '">'
            . '<span class="tile-media"><img src="' . $sb_uri . '/img/' . esc_attr( $sb_t[2] ) . '" alt="" loading="lazy" decoding="async" width="360" height="480">'
            . '<span class="tile-layer tile-layer--grey" aria-hidden="true"></span>'
            . '<span class="tile-label"><span class="tile-dot" aria-hidden="true"></span>' . $sb_t[1] . '</span></span>'
            . '<span class="tile-foot"><span class="tile-count">' . (int) $sb_t[3] . ' produk</span></span>'
            . '</button>';
        }
        ?>
      </div>

      <div class="filters" role="tablist" aria-label="Filter kategori produk">
        <span class="search-wrap">
          <input class="search" id="product-search" type="search" placeholder="Cari produk, mis. spandek&hellip;" aria-label="Cari produk">
          <button type="button" class="search-clear" id="product-search-clear" aria-label="Bersihkan pencarian" hidden>&times;</button>
        </span>
        <button class="product-tab active-tab" data-filter="semua">Semua</button>
        <button class="product-tab" data-filter="penulangan">Besi Beton &amp; Penulangan</button>
        <button class="product-tab" data-filter="pipa">Pipa &amp; Hollow</button>
        <button class="product-tab" data-filter="profil">Baja Profil</button>
        <button class="product-tab" data-filter="plat">Plat &amp; Lantai Deck</button>
        <button class="product-tab" data-filter="atap">Atap &amp; Rangka</button>
        <button class="product-tab" data-filter="aksesoris">Aksesoris</button>
      </div>
      <p class="count" id="product-count"></p>
      <div class="grid" id="product-grid"></div>
    </div>
  </section>

  <!-- BAND GUDANG -->
  <section class="yard">
    <img src="<?php echo $sb_uri; ?>/img/partner-baja.webp" alt="Gudang baja Sagara Baja berisi rak pipa dan profil baja" loading="lazy" decoding="async">
    <div class="wrap in reveal">
      <p class="eyebrow">Sagara Baja — Bekasi</p>
      <h2>Partner terpercaya kebutuhan <em>besi &amp; baja</em> konstruksi Anda</h2>
    </div>
  </section>

  <!-- ULASAN -->
  <section class="testi" id="testimonials">
    <div class="wrap">
      <div class="sec-head reveal">
        <div>
          <p class="eyebrow">Testimoni</p>
          <h2>Ulasan &amp; Testimoni<br>Pelanggan</h2>
        </div>
        <p>Bagikan pengalaman Anda bersama Sagara Baja.</p>
      </div>
      <?php
      /* Ulasan 2.3.0: komentar WordPress halaman Beranda.
         Hanya yang DISETUJUI admin yang tampil; kiriman baru
         menunggu moderasi di wp-admin > Komentar. */
      $sb_beranda_id = (int) get_option( 'page_on_front' );
      $sb_ulasan = $sb_beranda_id ? get_comments( [
        'post_id' => $sb_beranda_id,
        'status'  => 'approve',
        'type'    => 'comment',
        'number'  => 24,
        'orderby' => 'comment_date',
        'order'   => 'DESC',
      ] ) : [];
      $sb_status = isset( $_GET['ulasan'] ) ? sanitize_key( wp_unslash( $_GET['ulasan'] ) ) : '';
      $sb_pesan  = isset( $_GET['pesan'] ) ? sanitize_text_field( wp_unslash( $_GET['pesan'] ) ) : '';
      ?>
      <?php if ( $sb_ulasan ) : ?>
      <div class="review-list">
        <?php foreach ( $sb_ulasan as $sb_u ) :
          $sb_rating = (int) get_comment_meta( $sb_u->comment_ID, 'sb_rating', true );
          ?>
        <article class="review">
          <?php if ( $sb_rating >= 1 && $sb_rating <= 5 ) : ?>
          <p class="review-stars" aria-label="Rating <?php echo (int) $sb_rating; ?> dari 5"><?php echo str_repeat( '&#9733;', $sb_rating ) . str_repeat( '&#9734;', 5 - $sb_rating ); ?></p>
          <?php endif; ?>
          <p class="review-text"><?php echo esc_html( $sb_u->comment_content ); ?></p>
          <p class="review-meta"><strong><?php echo esc_html( $sb_u->comment_author ); ?></strong>
            <span><?php echo esc_html( wp_date( 'j F Y', strtotime( $sb_u->comment_date ) ) ); ?></span></p>
        </article>
        <?php endforeach; ?>
      </div>
      <?php else : ?>
      <p class="review-empty">Belum ada ulasan yang ditampilkan. Jadilah yang pertama membagikan pengalaman Anda.</p>
      <?php endif; ?>

      <form class="review-form reveal" id="review-form" method="post"
            action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <h3>Tulis Ulasan</h3>
        <input type="hidden" name="action" value="sb_kirim_ulasan">
        <?php wp_nonce_field( 'sb_kirim_ulasan', 'sb_ulasan_nonce' ); ?>
        <input type="hidden" name="sb_mulai" value="<?php echo (int) time(); ?>">
        <p class="hp" aria-hidden="true"><label>Website
          <input type="text" name="sb_website" tabindex="-1" autocomplete="off"></label></p>
        <div class="review-grid">
          <label class="review-field">Nama
            <input type="text" name="sb_nama" maxlength="60" required
                   placeholder="Nama Anda" autocomplete="name">
          </label>
          <fieldset class="review-field review-rating">
            <legend>Rating</legend>
            <div class="stars">
              <?php for ( $sb_i = 5; $sb_i >= 1; $sb_i-- ) : ?>
              <input type="radio" id="sb-star-<?php echo $sb_i; ?>" name="sb_rating" value="<?php echo $sb_i; ?>" required>
              <label for="sb-star-<?php echo $sb_i; ?>" aria-label="<?php echo $sb_i; ?> bintang">&#9733;</label>
              <?php endfor; ?>
            </div>
          </fieldset>
        </div>
        <label class="review-field">Ulasan
          <textarea name="sb_ulasan" rows="4" maxlength="1000" required
                    placeholder="Ceritakan pengalaman Anda berbelanja di Sagara Baja&hellip;"></textarea>
        </label>
        <button class="btn btn-red review-submit" type="submit">Kirim Ulasan</button>
        <p class="review-note">Ulasan tampil setelah disetujui admin.</p>
        <p class="review-status" role="status" aria-live="polite"><?php
          if ( $sb_pesan ) {
            echo esc_html( $sb_pesan );
          }
        ?></p>
      </form>
    </div>
  </section>

  <!-- CTA -->
  <section class="cta">
    <div class="wrap reveal">
      <h2>Siap Memulai<br>Proyek Anda?</h2>
      <p>Hubungi kami sekarang untuk konsultasi gratis atau untuk mendapatkan penawaran harga terbaik untuk kebutuhan besi dan baja Anda.</p>
      <a class="btn btn-ink" target="_blank" rel="noopener"
         href="https://wa.me/6282127920930?text=Halo,%20Sagara%20Baja,%20saya%20ingin%20berkonsultasi%20mengenai%20kebutuhan%20proyek%20saya.">Konsultasi via WhatsApp</a>
      <!-- Animorio "Download CV button" diadaptasi jujur: tidak ada PDF
           katalog, jadi tombol progres ini membuka katalog di halaman
           ini (24 produk), bukan pura-pura mengunduh berkas. -->
      <div class="dl-wrap">
        <button class="dl-btn" type="button" data-dl data-dl-target="#products">
          <span class="dl-fill" aria-hidden="true"></span>
          <span class="dl-icon" aria-hidden="true">
            <svg class="dl-page" viewBox="0 0 20 20"><path class="dl-sheet" d="M5 2.5h6.5L15.5 6.5v10.5a.5.5 0 0 1-.5.5H5a.5.5 0 0 1-.5-.5V3a.5.5 0 0 1 .5-.5zM11.5 2.5v4h4"/><path class="dl-line" pathLength="1" d="M7 9.5h6"/><path class="dl-line" pathLength="1" d="M7 12h6"/><path class="dl-line" pathLength="1" d="M7 14.5h3.5"/></svg>
            <svg class="dl-tick" viewBox="0 0 20 20"><path pathLength="1" d="M4.5 10.6l3.7 3.7 7.3-8.3"/></svg>
          </span>
          <span class="dl-label" data-dl-label>Buka Katalog Produk</span>
          <span class="dl-meta" data-dl-meta>24 produk</span>
        </button>
        <p class="dl-status" role="status" data-dl-status></p>
      </div>
    </div>
  </section>
</main>

<footer id="contact">
  <div class="foot-bg" aria-hidden="true">
    <span class="foot-bg-grid"></span>
    <span class="foot-bg-glow"></span>
    <span class="foot-bg-track foot-bg-track-1"><span>Sagara Baja&nbsp;&mdash;&nbsp;Sagara Baja&nbsp;&mdash;&nbsp;Sagara Baja&nbsp;&mdash;&nbsp;Sagara Baja&nbsp;&mdash;&nbsp;</span><span>Sagara Baja&nbsp;&mdash;&nbsp;Sagara Baja&nbsp;&mdash;&nbsp;Sagara Baja&nbsp;&mdash;&nbsp;Sagara Baja&nbsp;&mdash;&nbsp;</span></span>
    <span class="foot-bg-track foot-bg-track-2"><span>Besi &amp; Baja&nbsp;&middot;&nbsp;Bekasi&nbsp;&middot;&nbsp;Besi &amp; Baja&nbsp;&middot;&nbsp;Bekasi&nbsp;&middot;&nbsp;Besi &amp; Baja&nbsp;&middot;&nbsp;Bekasi&nbsp;&middot;&nbsp;</span><span>Besi &amp; Baja&nbsp;&middot;&nbsp;Bekasi&nbsp;&middot;&nbsp;Besi &amp; Baja&nbsp;&middot;&nbsp;Bekasi&nbsp;&middot;&nbsp;Besi &amp; Baja&nbsp;&middot;&nbsp;Bekasi&nbsp;&middot;&nbsp;</span></span>
    <span class="foot-bg-sweep"></span>
  </div>
  <div class="wrap">
    <div class="foot-grid">
      <div>
        <a class="brand" href="#hero" style="margin-bottom:20px">
          <img src="<?php echo $sb_uri; ?>/img/logo-transparan.webp" alt="Logo Sagara Baja" width="42" height="46" decoding="async">
          <span>Sagara Baja</span>
        </a>
        <p>Partner terpercaya untuk semua kebutuhan besi dan baja konstruksi Anda di wilayah Bekasi dan sekitarnya.</p>
        <div class="social">
          <a href="https://www.facebook.com/profile.php?id=61569775030891" aria-label="Facebook" target="_blank" rel="noopener">
            <svg viewBox="0 0 320 512" xmlns="http://www.w3.org/2000/svg"><path fill="#ffffff" d="M279.14 288l14.22-92.66h-88.91v-60.13c0-25.35 12.42-50.06 52.24-50.06h40.42V6.26S271.16 0 240.33 0c-73.14 0-121.1 44.38-121.1 124.72v70.62H56.89V288h62.34v224h100.2V288z"/></svg>
          </a>
          <a href="http://www.tiktok.com/@sagarabajabekasi" aria-label="TikTok" target="_blank" rel="noopener">
            <svg viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg"><path fill="#ffffff" d="M33.1,7.1c-1.6-1.3-2.9-3-3.7-5h-4v31.4c0,1.9-1.5,3.5-3.5,3.5S18.5,35.4,18.5,33.5c0-1.8,1.4-3.3,3.2-3.5V25c-4.9,0.3-8.7,4.4-8.4,9.3c0.3,4.8,4.3,8.5,9.1,8.5c5.1,0,9.1-4.1,9.1-9.1V17.1c2.3,1.6,5,2.7,8,2.9v-4.3C36.3,15.5,34.5,11.6,33.1,7.1z"/></svg>
          </a>
        </div>
      </div>
      <div>
        <h5>Navigasi</h5>
        <ul>
          <li><a href="#hero">Beranda</a></li>
          <li><a href="#features">Keunggulan</a></li>
          <li><a href="#products">Produk</a></li>
          <li><a href="#testimonials">Ulasan</a></li>
          <li><a href="#contact">Kontak</a></li>
        </ul>
      </div>
      <div>
        <h5>Hubungi Kami</h5>
        <div class="map-facade" data-map>
          <button type="button" class="map-btn" data-map-btn
            data-map-src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3965.5350029323145!2d107.03426757966373!3d-6.324636877330144!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x2e699100698b46ff%3A0xb0eb588d6c7f6008!2sTOKO%20BESI%20SAGARA%20BAJA%20SETU%20CIJENGKOL!5e0!3m2!1sid!2sid">
            <span class="map-pin" aria-hidden="true">&#9679;</span>
            <span>Toko Besi Sagara Baja<br><small>Setu, Cijengkol — Bekasi</small></span>
            <span class="map-open">Buka Peta</span>
          </button>
        </div>
        <ul>
          <li>Toko Besi Sagara Baja, Setu, Cijengkol — Bekasi</li>
          <li><a href="tel:+6282127920930">+62 821-2792-0930</a></li>
          <li><a href="mailto:ramdannh2110@gmail.com">ramdannh2110@gmail.com</a></li>
        </ul>
      </div>
    </div>
    <div class="foot-word" aria-hidden="true">Sagara Baja</div>
    <div class="copy">
      <span>&copy; <?php echo esc_html( wp_date( 'Y' ) ); ?> Sagara Baja. By Lunaris Agency.</span>
      <span>Pusat Besi &amp; Baja Terlengkap di Bekasi</span>
    </div>
  </div>
</footer>

<aside class="side-rail" aria-label="Kontak cepat">
  <a href="#products"><span>Katalog</span></a>
  <a href="tel:+6282127920930"><span>Telepon</span></a>
  <a class="side-rail-wa" target="_blank" rel="noopener"
     href="https://wa.me/6282127920930?text=Halo,%20Sagara%20Baja,%20saya%20ingin%20berkonsultasi%20mengenai%20kebutuhan%20proyek%20saya."><span>WhatsApp</span></a>
</aside>

<a class="wa-float" target="_blank" rel="noopener"
   href="https://wa.me/6282127920930?text=Halo,%20Sagara%20Baja,%20saya%20ingin%20berkonsultasi%20mengenai%20kebutuhan%20proyek%20saya.">Chat WhatsApp</a>

<?php wp_footer(); ?>
</body>
</html>

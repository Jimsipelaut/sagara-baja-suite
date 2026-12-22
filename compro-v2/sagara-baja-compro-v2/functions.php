<?php
/**
 * Sagara Baja Compro v2 — fungsi tema company profile publik.
 *
 * Gaya industrial editorial terinspirasi Q Industrial (Awwwards
 * Site of the Day): hero hitam, tipografi grotesk raksasa, aksen
 * biru-putih-hitam-kuning, katalog editorial + filter. Konten sama persis
 * dengan v1. Halaman aplikasi Sagara Baja Suite (/dashboard/,
 * /pos/, dst.) dirender plugin, digerbang login, dan tidak
 * ditautkan dari tema ini.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'after_setup_theme', static function (): void {
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'html5', [ 'search-form', 'gallery', 'caption' ] );
} );

/**
 * Saat tema diaktifkan: halaman depan publik = Beranda (compro).
 * Plugin memasang Dashboard sebagai halaman depan saat plugin
 * diaktifkan; tema ini mengembalikannya ke Beranda. Sesudah
 * nonaktifkan-aktifkan ulang PLUGIN, aktifkan ulang tema ini
 * (atau Pengaturan > Membaca > Halaman depan = Beranda).
 */
add_action( 'after_switch_theme', static function (): void {
	$beranda = get_page_by_path( 'beranda' );
	if ( ! $beranda ) {
		$page_id = wp_insert_post( [
			'post_title'     => 'Beranda',
			'post_name'      => 'beranda',
			'post_content'   => '',
			'post_status'    => 'publish',
			'post_type'      => 'page',
			'comment_status' => 'open',
			'ping_status'    => 'closed',
		] );
	} else {
		$page_id = $beranda->ID;
	}
	if ( $page_id && ! is_wp_error( $page_id ) ) {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', (int) $page_id );
	}
} );

add_filter( 'pre_get_document_title', static function ( string $title ): string {
	if ( is_front_page() ) {
		return 'Sagara Baja - Pusat Besi & Baja Terlengkap di Bekasi';
	}
	return $title;
} );

add_action( 'wp_head', static function (): void {
	if ( ! is_front_page() ) {
		return;
	}
	$theme_uri = get_template_directory_uri();
	?>
<meta name="description" content="Sagara Baja adalah partner terpercaya untuk semua kebutuhan besi dan baja konstruksi Anda di wilayah Bekasi dan sekitarnya. Harga kompetitif, produk SNI.">
<meta name="keywords" content="toko besi bekasi, jual baja ringan, harga besi beton, atap spandek, sagara baja">
<meta property="og:title" content="Sagara Baja - Pusat Besi & Baja Terlengkap di Bekasi">
<meta property="og:description" content="Menyediakan segala kebutuhan konstruksi Anda dengan harga terbaik dan kualitas terjamin.">
<meta property="og:image" content="<?php echo esc_url( $theme_uri . '/img/hero-baja.webp' ); ?>">
<meta property="og:url" content="<?php echo esc_url( home_url( '/' ) ); ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" type="image/webp" href="<?php echo esc_url( $theme_uri . '/img/logo-transparan.webp' ); ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="preload" as="image" href="<?php echo esc_url( $theme_uri . '/img/hero-baja.webp' ); ?>" fetchpriority="high">
	<?php
}, 1 );

/**
 * Aset v2: font Archivo + Oswald condensed untuk headline + style.css + script.js.
 * Tanpa Tailwind CDN; 3D hanya bangunan katalog (Three.js,
 * pixelRatio dibatasi, pause di luar layar) — ringan di HP.
 * Hanya halaman depan memuat font + script katalog.
 */
add_action( 'wp_enqueue_scripts', static function (): void {
	$theme_uri = get_template_directory_uri();
	$version   = wp_get_theme()->get( 'Version' );

	wp_enqueue_style( 'sagara-baja-compro-v2', get_stylesheet_uri(), [], $version );

	if ( ! is_front_page() ) {
		return;
	}

	/* 2.3.0 performa: font hanya bobot yang dipakai (700/800/900),
	   display=swap; GSAP/ScrollTrigger/Lenis/Three.js TIDAK lagi
	   dimuat di awal — script.js memuatnya malas (lazy) saat bagian
	   animasi/3D mendekat atau browser idle. Lenis hanya perangkat
	   pointer halus (desktop), bukan sentuh/HP. */
	wp_enqueue_style(
		'sagara-baja-compro-v2-font',
		'https://fonts.googleapis.com/css2?family=Archivo:wght@700;800;900&family=Oswald:wght@500;600;700&display=swap',
		[],
		null
	);

	wp_enqueue_script(
		'sagara-baja-compro-v2',
		$theme_uri . '/assets/js/script.js',
		[],
		$version,
		[ 'strategy' => 'defer', 'in_footer' => true ]
	);
	wp_localize_script( 'sagara-baja-compro-v2', 'SB_COMPRO', [
		'produkUrl'  => $theme_uri . '/produk.json',
		'themeUrl'   => $theme_uri,
		'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
		'gsapUrl'    => 'https://cdn.jsdelivr.net/npm/gsap@3.15.0/dist/gsap.min.js',
		'scrollTriggerUrl' => 'https://cdn.jsdelivr.net/npm/gsap@3.15.0/dist/ScrollTrigger.min.js',
		'lenisUrl'   => 'https://cdn.jsdelivr.net/npm/lenis@1.3.26/dist/lenis.min.js',
		'threeUrl'   => 'https://cdn.jsdelivr.net/npm/three@0.160.0/build/three.min.js',
		'building3dUrl' => $theme_uri . '/assets/js/building3d.js?v=' . $version,
	] );
} );

/**
 * Ulasan pelanggan 2.3.0 — komentar WordPress bawaan (pengganti
 * Cusdis yang layanannya down). Pengunjung mengirim nama + rating
 * bintang + ulasan; tersimpan sebagai komentar halaman Beranda
 * dengan status MENUNGGU MODERASI (comment_approved = 0) — tidak
 * pernah tampil otomatis. Admin menyetujui/menolak di wp-admin >
 * Komentar. Yang sudah disetujui tampil di bagian ulasan.
 * Anti-spam dasar: nonce, honeypot, jebakan waktu isi, batas
 * tautan, dan batas laju per IP. Tanpa layanan luar.
 */
function sb_ulasan_proses(): array {
	if ( ! isset( $_POST['sb_ulasan_nonce'] ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sb_ulasan_nonce'] ) ), 'sb_kirim_ulasan' ) ) {
		return [ false, 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.' ];
	}
	// Honeypot: kolom tersembunyi yang hanya diisi bot.
	if ( ! empty( $_POST['sb_website'] ) ) {
		return [ true, 'Terima kasih! Ulasan Anda kami terima dan menunggu persetujuan admin.' ];
	}
	// Jebakan waktu: formulir manusia butuh > 3 detik.
	$mulai = isset( $_POST['sb_mulai'] ) ? (int) $_POST['sb_mulai'] : 0;
	if ( $mulai > 0 && time() - $mulai < 3 ) {
		return [ false, 'Terlalu cepat. Tunggu sebentar lalu kirim lagi.' ];
	}
	$nama   = isset( $_POST['sb_nama'] ) ? sanitize_text_field( wp_unslash( $_POST['sb_nama'] ) ) : '';
	$ulasan = isset( $_POST['sb_ulasan'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sb_ulasan'] ) ) : '';
	$rating = isset( $_POST['sb_rating'] ) ? (int) $_POST['sb_rating'] : 0;
	if ( '' === $nama || mb_strlen( $nama ) > 60 ) {
		return [ false, 'Nama wajib diisi (maksimal 60 karakter).' ];
	}
	if ( mb_strlen( $ulasan ) < 3 || mb_strlen( $ulasan ) > 1000 ) {
		return [ false, 'Ulasan wajib diisi (3–1000 karakter).' ];
	}
	if ( $rating < 1 || $rating > 5 ) {
		return [ false, 'Pilih rating bintang 1–5.' ];
	}
	if ( preg_match_all( '#https?://#i', $ulasan ) > 1 ) {
		return [ false, 'Ulasan tidak boleh memuat banyak tautan.' ];
	}
	// Batas laju: maks 5 ulasan per jam per IP.
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$key = 'sb_ulasan_' . md5( $ip );
	$n   = (int) get_transient( $key );
	if ( $n >= 5 ) {
		return [ false, 'Batas pengiriman tercapai. Coba lagi nanti.' ];
	}
	$beranda_id = (int) get_option( 'page_on_front' );
	if ( ! $beranda_id ) {
		$beranda    = get_page_by_path( 'beranda' );
		$beranda_id = $beranda ? (int) $beranda->ID : 0;
	}
	if ( ! $beranda_id ) {
		return [ false, 'Halaman ulasan tidak ditemukan.' ];
	}
	$comment_id = wp_insert_comment( [
		'comment_post_ID'      => $beranda_id,
		'comment_author'       => $nama,
		'comment_author_email' => '',
		'comment_author_url'   => '',
		'comment_content'      => $ulasan,
		'comment_type'         => 'comment',
		'comment_parent'       => 0,
		'user_id'              => get_current_user_id(),
		'comment_author_IP'    => $ip,
		'comment_agent'        => isset( $_SERVER['HTTP_USER_AGENT'] )
			? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 254 ) : '',
		'comment_date'         => current_time( 'mysql' ),
		'comment_approved'     => 0, // selalu menunggu moderasi admin
	] );
	if ( ! $comment_id ) {
		return [ false, 'Gagal menyimpan ulasan. Coba lagi.' ];
	}
	add_comment_meta( $comment_id, 'sb_rating', $rating, true );
	set_transient( $key, $n + 1, HOUR_IN_SECONDS );
	return [ true, 'Terima kasih! Ulasan Anda kami terima dan akan tampil setelah disetujui admin.' ];
}

add_action( 'wp_ajax_sb_kirim_ulasan', static function (): void {
	[ $ok, $pesan ] = sb_ulasan_proses();
	wp_send_json( [ 'ok' => $ok, 'pesan' => $pesan ], $ok ? 200 : 400 );
} );
add_action( 'wp_ajax_nopriv_sb_kirim_ulasan', static function (): void {
	[ $ok, $pesan ] = sb_ulasan_proses();
	wp_send_json( [ 'ok' => $ok, 'pesan' => $pesan ], $ok ? 200 : 400 );
} );
// Cadangan tanpa JS: POST biasa lalu kembali ke bagian ulasan.
$sb_ulasan_post = static function (): void {
	[ $ok, $pesan ] = sb_ulasan_proses();
	$url = add_query_arg(
		[ 'ulasan' => $ok ? 'terkirim' : 'gagal', 'pesan' => rawurlencode( $pesan ) ],
		home_url( '/' )
	) . '#testimonials';
	wp_safe_redirect( $url );
	exit;
};
add_action( 'admin_post_sb_kirim_ulasan', $sb_ulasan_post );
add_action( 'admin_post_nopriv_sb_kirim_ulasan', $sb_ulasan_post );

<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * =====================================================================
 *  SNIPPET WPCode — Header Bermerek Sagara Baja (biru–putih)
 * =====================================================================
 *
 *  CARA PASANG (di situs WordPress toko, BUKAN di dalam plugin):
 *
 *  1. WP Admin → Code Snippets (WPCode) → Add New → "Add Your Custom
 *     Code" → pilih tipe kode: PHP Snippet.
 *  2. Tempel SELURUH isi berkas ini (termasuk baris komentar ini boleh,
 *     tapi JANGAN sertakan tag pembuka "<?php" ganda — berkas ini
 *     dimulai dengan satu tag pembuka, salin apa adanya).
 *  3. Insertion: "Run Everywhere" (snippet PHP WPCode selalu berjalan
 *     site-wide; kode di bawah MENYARING sendiri — header hanya dicetak
 *     di 9 halaman front-end Sagara Baja Suite dan hanya di front-end,
 *     tidak di wp-admin).
 *  4. Aktifkan snippet (toggle ON) lalu simpan.
 *  5. Header menempel lewat hook `wp_body_open` — didukung tema modern
 *     dan Elementor (Hello/Theme Builder). Bila tema Anda tidak
 *     memanggil hook itu, header tidak akan muncul; ganti baris
 *     add_action di bawah dari 'wp_body_open' menjadi 'wp_footer'
 *     (header tampil sebagai bilah mengambang di atas konten) atau
 *     pasang lewat Elementor Theme Builder.
 *  6. Bila header TEMA juga tampil di halaman-halaman itu (dobel),
 *     matikan header tema khusus untuk halaman plugin dari Theme
 *     Builder / Customizer — halaman plugin adalah Page biasa
 *     (dashboard, pos, penjualan, stok, pembelian, laporan, karyawan,
 *     penggajian, scan-absensi).
 *
 *  Isi header: logo toko (pengaturan `store_logo` plugin; kosong =
 *  tanpa logo) + nama & tagline toko (Pengaturan Sagara Baja) +
 *  navigasi ke halaman front-end SESUAI capability user yang login
 *  (sama seperti tile Dashboard Utama) + nama user & tautan Keluar.
 *  Tamu hanya melihat merek + tautan Masuk.
 *
 *  Gaya: gradasi biru logo Sagara Baja (#003fa8 → #0050e6) di atas
 *  putih — palet yang sama dengan stylesheet plugin
 *  (assets/css/sb-frontend.css). Snippet ini mandiri: CSS dicetak
 *  bersama markup (kelas awalan `sbh-`), tidak bergantung pada
 *  stylesheet plugin.
 *
 *  Berkas sumber: snippets/wpcode-header-sagara-baja.php di repo
 *  sagara-baja-suite (sejak 0.13.1). Mengedit perilaku: edit di repo
 *  lalu tempel ulang ke WPCode.
 * =====================================================================
 */

if ( ! function_exists( 'sb_header_is_frontend_page' ) ) {
	/**
	 * Apakah halaman yang sedang dibuka adalah salah satu halaman
	 * front-end Sagara Baja Suite? (slug halaman plugin, atau konten /
	 * data Elementor memuat shortcode plugin).
	 */
	function sb_header_is_frontend_page() {
		if ( is_admin() ) {
			return false;
		}
		global $post;
		if ( ! is_object( $post ) ) {
			return false;
		}
		$slugs = array( 'pos', 'dashboard', 'penjualan', 'stok', 'pembelian', 'laporan', 'karyawan', 'penggajian', 'scan-absensi' );
		if ( isset( $post->post_name ) && in_array( $post->post_name, $slugs, true ) ) {
			return true;
		}
		$tags = array( 'sb_pos', 'sb_dashboard', 'sb_sales', 'sb_stock', 'sb_purchasing', 'sb_reports', 'sb_hr', 'sb_payroll', 'sb_scan_attendance' );
		$texts = array( isset( $post->post_content ) ? (string) $post->post_content : '' );
		$elementor = get_post_meta( $post->ID, '_elementor_data', true );
		if ( is_string( $elementor ) && $elementor !== '' ) {
			$texts[] = $elementor;
		}
		foreach ( $texts as $text ) {
			foreach ( $tags as $tag ) {
				if ( $text !== '' && false !== strpos( $text, '[' . $tag ) ) {
					return true;
				}
			}
		}
		return false;
	}
}

if ( ! function_exists( 'sb_header_page_url' ) ) {
	/** URL halaman front-end plugin (PageManager bila tersedia). */
	function sb_header_page_url( $option_key, $slug ) {
		if ( class_exists( '\\SagaraBaja\\Core\\Frontend\\PageManager' ) ) {
			return \SagaraBaja\Core\Frontend\PageManager::page_url( $option_key, $slug );
		}
		return home_url( '/' . $slug . '/' );
	}
}

if ( ! function_exists( 'sb_header_setting' ) ) {
	/** Baca pengaturan toko plugin dengan cadangan aman. */
	function sb_header_setting( $key, $fallback = '' ) {
		if ( class_exists( '\\SagaraBaja\\Core\\Settings\\SettingsRepository' ) ) {
			$value = \SagaraBaja\Core\Settings\SettingsRepository::get( $key, $fallback );
			return is_string( $value ) && $value !== '' ? $value : $fallback;
		}
		return $fallback;
	}
}

if ( ! function_exists( 'sb_header_render' ) ) {
	/**
	 * Cetak header bermerek Sagara Baja di awal <body> — hanya di
	 * halaman front-end plugin.
	 */
	function sb_header_render() {
		if ( ! sb_header_is_frontend_page() ) {
			return;
		}

		$store_name = sb_header_setting( 'store_name', get_bloginfo( 'name' ) );
		$tagline    = sb_header_setting( 'store_tagline', get_bloginfo( 'description' ) );
		$logo       = sb_header_setting( 'store_logo', '' );

		global $post;
		$current_slug = isset( $post->post_name ) ? (string) $post->post_name : '';

		// Navigasi sesuai capability — cermin tile Dashboard Utama.
		$nav = array(
			array( 'Dashboard', sb_header_page_url( 'sb_dashboard_page_id', 'dashboard' ), 'dashboard', array() ),
			array( 'POS Kasir', home_url( '/pos/' ), 'pos', array( 'sb_access_pos', 'sb_process_sale' ) ),
			array( 'Penjualan', sb_header_page_url( 'sb_sales_page_id', 'penjualan' ), 'penjualan', array( 'sb_view_sales' ) ),
			array( 'Stok & Gudang', sb_header_page_url( 'sb_stock_page_id', 'stok' ), 'stok', array( 'sb_view_inventory' ) ),
			array( 'Pembelian', sb_header_page_url( 'sb_purchasing_page_id', 'pembelian' ), 'pembelian', array( 'sb_view_purchasing' ) ),
			array( 'Pembukuan & Laporan', sb_header_page_url( 'sb_reports_page_id', 'laporan' ), 'laporan', array( 'sb_view_accounting', 'sb_view_financial_reports' ) ),
			array( 'Karyawan & Absensi', sb_header_page_url( 'sb_hr_page_id', 'karyawan' ), 'karyawan', array( 'sb_view_employees', 'sb_record_attendance' ) ),
			array( 'Scan Absensi', sb_header_page_url( 'sb_scan_page_id', 'scan-absensi' ), 'scan-absensi', array( 'sb_record_attendance' ) ),
			array( 'Penggajian', sb_header_page_url( 'sb_payroll_page_id', 'penggajian' ), 'penggajian', array( 'sb_view_payroll' ) ),
			array( 'Pengaturan', admin_url( 'admin.php?page=sb-settings' ), '', array( 'sb_manage_settings' ) ),
		);
		?>
		<style>
			.sbh-header{position:sticky;top:0;z-index:999;background:linear-gradient(90deg,#003fa8,#0050e6);color:#fff;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;box-shadow:0 2px 10px rgba(10,36,112,.25);}
			.sbh-inner{max-width:1100px;margin:0 auto;padding:10px 16px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;}
			.sbh-brand{display:flex;align-items:center;gap:12px;text-decoration:none;color:#fff;margin-right:auto;}
			.sbh-logo{background:#fff;border-radius:8px;padding:4px 8px;display:flex;align-items:center;}
			.sbh-logo img{height:34px;max-width:130px;object-fit:contain;display:block;}
			.sbh-name{font-size:17px;font-weight:700;line-height:1.2;color:#fff;}
			.sbh-tagline{font-size:12px;opacity:.85;line-height:1.2;color:#fff;}
			.sbh-nav{display:flex;gap:4px;flex-wrap:wrap;align-items:center;}
			.sbh-nav a{color:#e8f1fe;text-decoration:none;font-size:13.5px;font-weight:600;padding:7px 11px;border-radius:8px;}
			.sbh-nav a:hover{background:rgba(255,255,255,.14);color:#fff;}
			.sbh-nav a.sbh-active{background:#fff;color:#003fa8;}
			.sbh-user{display:flex;gap:10px;align-items:center;font-size:13.5px;}
			.sbh-user span{color:#fff;}
			.sbh-user a{background:#fff;color:#003fa8;font-weight:600;text-decoration:none;padding:5px 14px;border-radius:999px;}
			@media (max-width:720px){.sbh-tagline{display:none;}.sbh-inner{gap:10px;padding:8px 12px;}.sbh-nav a{padding:6px 8px;font-size:13px;}}
		</style>
		<header class="sbh-header">
			<div class="sbh-inner">
				<a class="sbh-brand" href="<?php echo esc_url( sb_header_page_url( 'sb_dashboard_page_id', 'dashboard' ) ); ?>">
					<?php if ( $logo !== '' ) : ?>
						<span class="sbh-logo"><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $store_name ); ?>"></span>
					<?php endif; ?>
					<span>
						<span class="sbh-name"><?php echo esc_html( $store_name ); ?></span><br>
						<span class="sbh-tagline"><?php echo esc_html( $tagline ); ?></span>
					</span>
				</a>
				<?php if ( is_user_logged_in() ) : ?>
					<nav class="sbh-nav">
						<?php foreach ( $nav as $item ) : ?>
							<?php
							$allowed = empty( $item[3] );
							foreach ( $item[3] as $cap ) {
								if ( current_user_can( $cap ) ) {
									$allowed = true;
									break;
								}
							}
							if ( ! $allowed ) {
								continue;
							}
							?>
							<a href="<?php echo esc_url( $item[1] ); ?>"<?php echo $item[2] !== '' && $item[2] === $current_slug ? ' class="sbh-active"' : ''; ?>><?php echo esc_html( $item[0] ); ?></a>
						<?php endforeach; ?>
					</nav>
					<div class="sbh-user">
						<span><?php echo esc_html( wp_get_current_user()->display_name ); ?></span>
						<a href="<?php echo esc_url( wp_logout_url( wp_login_url( home_url( '/dashboard/' ) ) ) ); ?>">Keluar</a>
					</div>
				<?php else : ?>
					<div class="sbh-user">
						<a href="<?php echo esc_url( wp_login_url( sb_header_page_url( 'sb_dashboard_page_id', 'dashboard' ) ) ); ?>">Masuk</a>
					</div>
				<?php endif; ?>
			</div>
		</header>
		<?php
	}
	add_action( 'wp_body_open', 'sb_header_render', 5 );
}

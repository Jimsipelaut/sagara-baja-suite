<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

/**
 * 0.17.54 — Tombol Terbitkan untuk draf penjualan.
 *
 * Temuan uji staging 21 Des 2026: draf dari wp-admin (Kasir/POS →
 * Simpan sebagai Draft) tidak bisa diterbitkan dari UI mana pun —
 * handler admin_post_sb_sale_publish ada, tetapi daftar Penjualan
 * wp-admin hanya merender Cetak/Surat Jalan/Retur dan detail
 * frontend /penjualan hanya punya aksi untuk terbit/lunas.
 *
 * Perbaikan: form Terbitkan di daftar wp-admin (action lama
 * sb_sale_publish) + form di detail frontend (action baru
 * sb_fe_sale_publish + AJAX), capability sama persis dengan
 * handler lama (sb_process_sale), nonce sb_sale_publish, hanya
 * untuk status draft. Handler tidak menerima pembayaran awal —
 * pembayaran dicatat sesudah terbit.
 */
class DraftPublishUiTest {
	public function run(): void {
		$this->test_wp_admin_tombol_terbitkan_hanya_draft_dan_cap();
		echo "  [PASS] test_wp_admin_tombol_terbitkan_hanya_draft_dan_cap\n";
		$this->test_frontend_detail_tombol_terbitkan_draf();
		echo "  [PASS] test_frontend_detail_tombol_terbitkan_draf\n";
		$this->test_handler_tidak_dilonggarkan();
		echo "  [PASS] test_handler_tidak_dilonggarkan\n";
		$this->test_konfirmasi_dua_langkah_tanpa_confirm_native();
		echo "  [PASS] test_konfirmasi_dua_langkah_tanpa_confirm_native\n";
	}

	private function test_wp_admin_tombol_terbitkan_hanya_draft_dan_cap(): void {
		$admin = (string) file_get_contents( __DIR__ . '/../../modules/sales/Admin/SalesAdmin.php' );

		$list_pos    = strpos( $admin, 'function pageSaleList' );
		$publish_pos = strpos( $admin, "value=\"sb_sale_publish\"" );
		assert( $list_pos !== false && $publish_pos !== false && $publish_pos > $list_pos, '0.17.54: form Terbitkan dirender di daftar Penjualan wp-admin.' );
		assert( str_contains( $admin, "\$s['status'] === 'draft' && current_user_can( 'sb_process_sale' )" ), '0.17.54: tombol wp-admin hanya untuk status draft + pemegang sb_process_sale.' );
		assert( str_contains( $admin, "wp_nonce_field( 'sb_sale_publish', '_wpnonce', true, false )" ), '0.17.54: form wp-admin membawa nonce sb_sale_publish sesuai handler.' );
		assert( str_contains( $admin, 'name="sale_id"' ), '0.17.54: form wp-admin mengirim sale_id.' );
		assert( str_contains( $admin, '>Terbitkan</button>' ), '0.17.54: tombol berlabel Terbitkan.' );
	}

	private function test_frontend_detail_tombol_terbitkan_draf(): void {
		$fe = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/SalesFrontend.php' );

		assert( str_contains( $fe, "add_action( 'admin_post_sb_fe_sale_publish'" ), '0.17.54: handler frontend sb_fe_sale_publish terdaftar.' );
		assert( str_contains( $fe, "add_action( 'wp_ajax_sb_fe_sale_publish'" ), '0.17.54: AJAX sb_fe_sale_publish terdaftar (form data-sb-form).' );
		assert( str_contains( $fe, "\$sale['status'] === 'draft'" ), '0.17.54: blok Terbitkan frontend hanya untuk status draft.' );
		assert( str_contains( $fe, 'value="sb_fe_sale_publish"' ), '0.17.54: form detail frontend memakai action sb_fe_sale_publish.' );
		assert( str_contains( $fe, "wp_create_nonce( 'sb_sale_publish' )" ), '0.17.54: form frontend membawa nonce sb_sale_publish.' );
		assert( str_contains( $fe, '>Terbitkan Penjualan</button>' ), '0.17.54: tombol frontend berlabel Terbitkan Penjualan.' );
		// Tombol hanya untuk pemegang cap proses; peran lihat-saja
		// (mis. Marketing) hanya melihat penjelasan.
		$draft_pos  = strpos( $fe, "\$sale['status'] === 'draft'" );
		$button_pos = strpos( $fe, '>Terbitkan Penjualan</button>' );
		$cap_pos    = strpos( $fe, 'if ( $can_process || self::is_marketing_scope() )', (int) $draft_pos );
		assert( $draft_pos !== false && $button_pos !== false && $cap_pos !== false && $cap_pos < $button_pos, '0.17.54: tombol frontend digerbangi $can_process (sb_process_sale).' );
	}

	private function test_handler_tidak_dilonggarkan(): void {
		$admin = (string) file_get_contents( __DIR__ . '/../../modules/sales/Admin/SalesAdmin.php' );
		$fe    = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/SalesFrontend.php' );

		// Handler lama tetap: cap sb_process_sale + nonce + gerbang shift.
		$handler_pos = strpos( $admin, 'function handleSalePublish' );
		assert( $handler_pos !== false, '0.17.54: handleSalePublish wp-admin tetap ada.' );
		$handler = substr( $admin, (int) $handler_pos, 900 );
		assert( str_contains( $handler, "current_user_can( 'sb_process_sale' )" ), '0.17.54: handler wp-admin tetap wajib sb_process_sale.' );
		assert( str_contains( $handler, "check_admin_referer( 'sb_sale_publish' )" ), '0.17.54: handler wp-admin tetap cek nonce sb_sale_publish.' );
		assert( str_contains( $handler, "'require_shift' => true" ), '0.17.54: handler wp-admin tetap wajib shift terbuka.' );

		// Handler frontend cermin persis: cap sama, nonce sama,
		// processSalePublish meneruskan gerbang shift + audit.
		$fe_handler_pos = strpos( $fe, 'function handleSalePublish' );
		assert( $fe_handler_pos !== false, '0.17.54: handleSalePublish frontend ada.' );
		$fe_handler = substr( $fe, (int) $fe_handler_pos, 700 );
		assert( str_contains( $fe_handler, "current_user_can( 'sb_process_sale' )" ), '0.17.54: handler frontend wajib sb_process_sale (tidak dilonggarkan).' );
		assert( str_contains( $fe_handler, "check_admin_referer( 'sb_sale_publish' )" ), '0.17.54: handler frontend cek nonce sb_sale_publish.' );
		assert( str_contains( $fe, 'function processSalePublish' ), '0.17.54: processSalePublish ada (jalur admin-post + AJAX).' );
		assert( str_contains( $fe, "handle_ajax_any( [ 'sb_process_sale', Capabilities::CREATE_SALES ], 'sb_sale_publish'" ), '0.17.61: AJAX publish kasir atau Marketing (own-only di proses).' );
		$process_pos = strpos( $fe, 'function processSalePublish' );
		$process     = substr( $fe, (int) $process_pos, 2600 );
		assert( str_contains( $process, "'require_shift' => true" ), '0.17.54: publish frontend tetap wajib shift terbuka.' );
		assert( str_contains( $process, "AuditLogger::log( 'sale_publish'" ), '0.17.54: publish frontend tercatat audit sale_publish seperti wp-admin.' );
	}

	/**
	 * 0.17.55 — konfirmasi dua langkah inline menggantikan
	 * confirm() native (keputusan pengguna 21 Des 2026): confirm()
	 * ter-dismiss otomatis oleh browser pengujian dan kurang enak
	 * di HP. Markup: tombol langkah pertama + kotak "Yakin?
	 * [Ya, Terbitkan] [Batal]"; tanpa JS tombol submit langsung
	 * tampil (progressive). Handler/nonce/capability tidak berubah.
	 */
	private function test_konfirmasi_dua_langkah_tanpa_confirm_native(): void {
		$admin = (string) file_get_contents( __DIR__ . '/../../modules/sales/Admin/SalesAdmin.php' );
		$fe    = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/SalesFrontend.php' );

		// wp-admin: tidak ada confirm() native tersisa di file ini,
		// form Terbitkan memakai pola dua langkah.
		assert( ! str_contains( $admin, 'return confirm(' ), '0.17.55: tidak ada confirm() native di SalesAdmin.' );
		foreach ( [ 'data-sb-twostep', 'data-sb-twostep-start', 'data-sb-twostep-confirm', 'data-sb-twostep-cancel', 'data-sb-twostep-direct', '>Ya, Terbitkan</button>', 'Yakin terbitkan ke antrean kasir?' ] as $needle ) {
			assert( str_contains( $admin, $needle ), "0.17.55: markup dua langkah wp-admin memuat {$needle}." );
		}
		// Submit langsung (tanpa JS) tetap ada dan tidak hidden.
		assert( str_contains( $admin, 'data-sb-twostep-direct>Terbitkan</button>' ), '0.17.55: fallback tanpa JS wp-admin = submit langsung tampil.' );

		// Frontend: blok draf memakai pola yang sama dan tidak lagi
		// memakai data-sb-confirm untuk publish (void/SJ tetap modal).
		$draft_pos = strpos( $fe, "\$sale['status'] === 'draft'" );
		$publish_form_pos = strpos( $fe, 'value="sb_fe_sale_publish"' );
		assert( $draft_pos !== false && $publish_form_pos !== false, '0.17.55: blok draf + form publish frontend ada.' );
		$publish_block = substr( $fe, (int) $draft_pos, (int) $publish_form_pos - (int) $draft_pos + 1200 );
		assert( ! str_contains( $publish_block, 'data-sb-confirm' ), '0.17.55: form Terbitkan frontend tidak memakai data-sb-confirm.' );
		assert( ! str_contains( $publish_block, 'return confirm(' ) && ! str_contains( $publish_block, 'onsubmit' ), '0.17.55: tidak ada confirm() native di blok Terbitkan frontend.' );
		foreach ( [ 'data-sb-twostep', 'data-sb-twostep-start', 'data-sb-twostep-confirm', 'data-sb-twostep-cancel', 'data-sb-twostep-direct', '>Ya, Terbitkan</button>', 'Yakin terbitkan ke antrean kasir?' ] as $needle ) {
			assert( str_contains( $publish_block, $needle ), "0.17.55: markup dua langkah frontend memuat {$needle}." );
		}
		assert( str_contains( $publish_block, 'data-sb-twostep-direct>Terbitkan Penjualan</button>' ), '0.17.55: fallback tanpa JS frontend = submit langsung tampil.' );
	}
}

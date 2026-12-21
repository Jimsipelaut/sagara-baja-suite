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
		$cap_pos    = strpos( $fe, 'if ( $can_process )', (int) $draft_pos );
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
		assert( str_contains( $fe, "SyncEngine::handle_ajax( 'sb_process_sale', 'sb_sale_publish'" ), '0.17.54: AJAX publish digerbangi sb_process_sale + nonce sb_sale_publish.' );
		$process_pos = strpos( $fe, 'function processSalePublish' );
		$process     = substr( $fe, (int) $process_pos, 900 );
		assert( str_contains( $process, "'require_shift' => true" ), '0.17.54: publish frontend tetap wajib shift terbuka.' );
		assert( str_contains( $process, "AuditLogger::log( 'sale_publish'" ), '0.17.54: publish frontend tercatat audit sale_publish seperti wp-admin.' );
	}
}

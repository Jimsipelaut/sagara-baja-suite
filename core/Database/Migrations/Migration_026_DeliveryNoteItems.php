<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_026_DeliveryNoteItems
 *
 * Baris surat jalan (0.17.11 Gelombang 4, keputusan user 8 Des 2026
 * butir 7: "pengiriman sebagian diizinkan").
 *
 * Sebelum gelombang ini surat jalan tidak punya baris sendiri
 * (Migration_016): satu SJ selalu berarti SELURUH isi penjualan,
 * dan cetakan mengambil semua baris penjualan. Tabel baru ini
 * mencatat qty yang dikirim per baris penjualan untuk tiap SJ:
 *   sb_delivery_note_items — satu baris per baris penjualan yang
 *   dimuat satu surat jalan (mengacu ke sb_sale_items, bukan ke
 *   produk saja — supaya penjaga kumulatif per baris bisa dicek
 *   dan cetakan menampilkan hanya item SJ itu).
 *
 * Aturan yang ditegakkan di DeliveryNoteService, bukan di skema:
 * - Qty terkirim kumulatif per baris penjualan (hanya SJ berstatus
 *   'issued' yang dihitung — SJ void tidak mengurangi sisa) tidak
 *   boleh melebihi qty terjual.
 * - SJ lama (sebelum migrasi ini) tidak punya baris: cetakan
 *   memakai seluruh baris penjualan sebagai fallback, jadi dokumen
 *   lama tetap tercetak seperti sebelumnya.
 */
class Migration_026_DeliveryNoteItems {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}delivery_note_items` (
			`id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`delivery_note_id` BIGINT UNSIGNED NOT NULL,
			`sale_item_id`     BIGINT UNSIGNED NOT NULL,
			`product_id`       BIGINT UNSIGNED NOT NULL,
			`unit_id`          BIGINT UNSIGNED NOT NULL,
			`qty`              DECIMAL(15,4)   NOT NULL,
			PRIMARY KEY (`id`),
			KEY `idx_delivery_note_items_note` (`delivery_note_id`),
			KEY `idx_delivery_note_items_sale_item` (`sale_item_id`)
		) {$charset};";

		$this->wpdb->query( $sql );
	}

	public function down(): void {
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}delivery_note_items`" );
	}
}

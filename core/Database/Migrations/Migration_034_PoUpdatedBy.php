<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_034_PoUpdatedBy
 *
 * 0.17.24 (T-04 audit menyeluruh Naufal): pengedit terakhir draft
 * PO dicatat agar segregasi persetujuan tidak bisa diakali
 * edit-lalu-setujui.
 *
 * sb_purchase_orders.updated_by (BIGINT NULL) — ID user WP yang
 * terakhir mengubah draft lewat updateDraft(). approve() menolak
 * penyetuju yang sama dengan pembuat (created_by) ATAU pengedit
 * terakhir ini. Baris lama NULL (belum pernah diubah sesudah
 * migrasi; aturan pembuat tetap berlaku).
 *
 * Idempoten: kolom hanya ditambah bila belum ada.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.24, nonaktifkan lalu aktifkan lagi
 * plugin sekali.
 */
class Migration_034_PoUpdatedBy {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'purchase_orders';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'updated_by' )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `updated_by` BIGINT NULL DEFAULT NULL"
			);
		}
	}

	public function down(): void {
		$table = $this->prefix . 'purchase_orders';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'updated_by' )
		);
		if ( $has ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `updated_by`" );
		}
	}
}

<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_039_SaleCreatedBy
 *
 * 0.17.61 (keputusan user 22 Des 2026): konsumen beli ke Marketing,
 * kasir menerima uangnya. Pembuat penjualan harus tercatat terpisah
 * dari kasir penerima uang agar daftar Marketing hanya memuat
 * penjualan punya sendiri (2 marketing, masing-masing sendiri).
 *
 * - sb_sales.created_by BIGINT NULL + index.
 * - Backfill: dokumen lama created_by = cashier_user_id (pembuat
 *   lama memang kasir yang membuat+menerima).
 *
 * Idempoten. Migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update nonaktifkan lalu aktifkan lagi sekali (capability
 * peran baru juga tersinkron saat aktivasi).
 */
class Migration_039_SaleCreatedBy {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'sales';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'created_by' )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `created_by` BIGINT UNSIGNED NULL DEFAULT NULL"
			);
		}
		$index = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'idx_sb_sales_created_by' )
		);
		if ( ! $index ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD KEY `idx_sb_sales_created_by` (`created_by`)"
			);
		}
		$this->wpdb->query(
			"UPDATE `{$table}` SET created_by = cashier_user_id WHERE created_by IS NULL AND cashier_user_id IS NOT NULL"
		);
		// Kasbon Marketing menunggu approve Ramdan.
		foreach ( [
			'kasbon_approval_status' => "VARCHAR(20) NULL DEFAULT NULL",
			'kasbon_approved_by'     => "BIGINT UNSIGNED NULL DEFAULT NULL",
			'kasbon_approved_at'     => "DATETIME NULL DEFAULT NULL",
		] as $col => $def ) {
			$has_col = $this->wpdb->get_var(
				$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $col )
			);
			if ( ! $has_col ) {
				$this->wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}" );
			}
		}

		// Retur tukar barang (uang tidak kembali): jenis + barang
		// pengganti tercatat agar void bisa membalik stoknya.
		$rtable = $this->prefix . 'sale_returns';
		foreach ( [
			'return_type'      => "VARCHAR(20) NOT NULL DEFAULT 'refund'",
			'replacement_json' => "LONGTEXT NULL DEFAULT NULL",
		] as $col => $def ) {
			$has_col = $this->wpdb->get_var(
				$this->wpdb->prepare( "SHOW COLUMNS FROM `{$rtable}` LIKE %s", $col )
			);
			if ( ! $has_col ) {
				$this->wpdb->query( "ALTER TABLE `{$rtable}` ADD COLUMN `{$col}` {$def}" );
			}
		}
	}

	public function down(): void {
		$table = $this->prefix . 'sales';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'created_by' )
		);
		if ( $has ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `created_by`" );
		}
	}
}

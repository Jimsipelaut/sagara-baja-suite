<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_007_Thickness
 *
 * Menambah kolom ketebalan bahan ke master produk (kategori warna, Sprint 1):
 *   sb_products.thickness_mm DECIMAL(4,1) NULL
 *
 * Ketebalan dipakai ThicknessColorService untuk memetakan produk ke warna
 * kategori (0.8 kuning, 1.0 merah, 1.2 biru, 1.6 oranye, 2.0 putih — pemetaan
 * resmi Owner 30 Nov 2026). NULL berarti "tidak ada ketebalan" — produk lama
 * dan produk tanpa ketebalan tetap tampil tanpa warna.
 *
 * Idempoten dan aman diulang: kolom hanya ditambah bila belum ada, sehingga
 * reaktivasi plugin setelah impor dump lama (yang menimpa schema_versions)
 * tetap bisa menjalankan migrasi ini (pola yang sama seperti Migration_006).
 */
class Migration_007_Thickness {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'products';
		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$table}` LIKE 'thickness_mm'"
		);
		if ( empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `thickness_mm` DECIMAL(4,1) DEFAULT NULL AFTER `min_stock`"
			);
		}
	}

	public function down(): void {
		$table = $this->prefix . 'products';
		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$table}` LIKE 'thickness_mm'"
		);
		if ( ! empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` DROP COLUMN `thickness_mm`"
			);
		}
	}
}

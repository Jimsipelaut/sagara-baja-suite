<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_040_SalesTargets
 *
 * 0.17.62 (keputusan user 22 Des 2026): Marketing tidak dapat
 * komisi — gaji + target. Ramdan mengatur target penjualan per
 * Marketing per bulan dan nominal bonus bila target terlampaui.
 *
 * - sb_sales_targets: satu baris per (user_id Marketing, period
 *   YYYY-MM): target_amount (Rupiah) + bonus_percent (% dari kelebihan capaian).
 * - sb_payroll_items.bonus_amount: bonus target yang masuk bruto
 *   item gaji periode itu (snapshot saat proses gaji; periode
 *   terkunci tidak berubah bila target diubah sesudahnya).
 *
 * Idempoten. Migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update nonaktifkan lalu aktifkan lagi sekali.
 */
class Migration_040_SalesTargets {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;
		$this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$p}sales_targets` (
				`id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`user_id`       BIGINT UNSIGNED NOT NULL,
				`period`        VARCHAR(7)      NOT NULL,
				`target_amount` BIGINT          NOT NULL DEFAULT 0,
				`bonus_percent` DECIMAL(6,2)    NOT NULL DEFAULT 0,
				`created_by`    BIGINT UNSIGNED NULL DEFAULT NULL,
				`created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				`updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (`id`),
				UNIQUE KEY `uq_sb_sales_target_user_period` (`user_id`, `period`),
				KEY `idx_sb_sales_target_period` (`period`)
			) {$charset};"
		);

		$items = $p . 'payroll_items';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$items}` LIKE %s", 'bonus_amount' )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$items}` ADD COLUMN `bonus_amount` BIGINT NOT NULL DEFAULT 0"
			);
		}
	}

	public function down(): void {
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$this->prefix}sales_targets`" );
	}
}

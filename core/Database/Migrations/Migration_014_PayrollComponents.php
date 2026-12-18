<?php
namespace SagaraBaja\Core\Database\Migrations;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_014_PayrollComponents
 *
 * Komponen gaji sebagai data master (Sprint 6, Fase 5 — lanjutan Payroll,
 * keputusan user 2026-12-02): Super Admin bisa menambah, mengubah,
 * menonaktifkan, dan menghapus komponen potongan maupun lemburan dari
 * halaman pengaturan — daftar komponen TIDAK di-hardcode di kode.
 *
 *   sb_payroll_components — master komponen: code unik, nama, jenis
 *   (potongan/lembur), cara hitung + nilai, aktif/nonaktif.
 *   Cara hitung per jenis:
 *     potongan: 'manual' (nilai diisi per item draft, calc_value NULL),
 *       'tetap' (Rp tetap per periode), 'persen_gaji' (% dari gaji pokok).
 *     lembur: 'pengali' (pengali atas tarif per jam = gaji pokok / 173).
 *   sb_payroll_item_components — nilai komponen yang dipakai satu item
 *   gaji, beserta snapshot nama + jenis komponen saat itu, agar riwayat
 *   periode terkunci tetap benar walau master diubah atau dinonaktifkan.
 *   sb_overtime_requests.component_id — jenis lembur tiap pengajuan
 *   (NULL = lembur biasa, pengali default 1 seperti perilaku lama).
 *
 * Kolom bpjs_amount / pph21_amount / other_deduction di sb_payroll_items
 * SENGAJA TIDAK dihapus: kolom itu menyimpan rincian periode TERKUNCI
 * yang sudah ada. Komponen master 'bpjs'/'pph21' (manual) adalah
 * pengganti ke depan; nilai lama tetap terbaca apa adanya.
 *
 * Seed awal (ASUMSI, Owner bisa mengubahnya — lihat PROGRESS.md):
 *   BPJS (manual), PPh 21 (manual), Denda (manual),
 *   Lembur (pengali 1, sama dengan perilaku lama).
 */
class Migration_014_PayrollComponents {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}payroll_components` (
			`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`code`       VARCHAR(50)     NOT NULL,
			`name`       VARCHAR(100)    NOT NULL,
			`kind`       ENUM('potongan','lembur') NOT NULL,
			`calc_type`  VARCHAR(20)     NOT NULL,
			`calc_value` DECIMAL(12,4)   DEFAULT NULL,
			`is_active`  TINYINT(1)      NOT NULL DEFAULT 1,
			`created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_payroll_component_code` (`code`),
			KEY `idx_payroll_component_kind` (`kind`),
			KEY `idx_payroll_component_active` (`is_active`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}payroll_item_components` (
			`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`item_id`        BIGINT UNSIGNED NOT NULL,
			`component_id`   BIGINT UNSIGNED NOT NULL,
			`component_name` VARCHAR(100)    NOT NULL,
			`component_kind` VARCHAR(20)     NOT NULL,
			`amount`         BIGINT          NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_payroll_item_component` (`item_id`, `component_id`),
			KEY `idx_payroll_item_component_item` (`item_id`),
			KEY `idx_payroll_item_component_component` (`component_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$overtimes  = $this->prefix . 'overtime_requests';
		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$overtimes}` LIKE 'component_id'"
		);
		if ( empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$overtimes}` ADD COLUMN `component_id` BIGINT UNSIGNED DEFAULT NULL AFTER `minutes`"
			);
		}

		$this->seed_if_missing( 'bpjs', 'BPJS', 'potongan', 'manual', null );
		$this->seed_if_missing( 'pph21', 'PPh 21', 'potongan', 'manual', null );
		$this->seed_if_missing( 'denda', 'Denda', 'potongan', 'manual', null );
		$this->seed_if_missing( 'lembur', 'Lembur', 'lembur', 'pengali', 1 );
	}

	public function down(): void {
		$p = $this->prefix;

		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}payroll_item_components`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}payroll_components`" );

		$overtimes  = $this->prefix . 'overtime_requests';
		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$overtimes}` LIKE 'component_id'"
		);
		if ( ! empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$overtimes}` DROP COLUMN `component_id`"
			);
		}
	}

	private function seed_if_missing( string $code, string $name, string $kind, string $calc_type, mixed $calc_value ): void {
		$table = $this->prefix . 'payroll_components';
		$exists = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table}` WHERE code = %s", $code )
		);
		if ( $exists ) {
			return;
		}
		$now = function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' );
		$this->wpdb->insert( $table, [
			'code'       => $code,
			'name'       => $name,
			'kind'       => $kind,
			'calc_type'  => $calc_type,
			'calc_value' => $calc_value,
			'is_active'  => 1,
			'created_at' => $now,
			'updated_at' => $now,
		] );
	}
}

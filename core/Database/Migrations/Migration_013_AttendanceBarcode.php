<?php
namespace SagaraBaja\Core\Database\Migrations;

use SagaraBaja\Core\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_013_AttendanceBarcode
 *
 * Revisi absensi Sprint 5 (0.8.2), mengikuti aplikasi referensi
 * absensi-karyawan-gps-barcode (Laravel) — konsep diadaptasi, kode
 * tidak disalin:
 *   sb_barcodes — titik absen: nama, nilai unik, lat/lng, radius meter.
 *   sb_employee_devices — ikatan 1 karyawan = 1 perangkat (hash token).
 *   sb_attendances — kolom baru barcode_id, latitude, longitude,
 *   status, note, attachment.
 *
 * Pemetaan nama dari referensi: time_in/time_out referensi tetap
 * check_in/check_out di plugin (nama kolom Fase 2 tidak diubah).
 */
class Migration_013_AttendanceBarcode {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}barcodes` (
			`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`name`           VARCHAR(100)    NOT NULL,
			`value`          VARCHAR(100)    NOT NULL,
			`latitude`       DECIMAL(10,7)   DEFAULT NULL,
			`longitude`      DECIMAL(11,7)   DEFAULT NULL,
			`radius`         INT UNSIGNED    NOT NULL,
			`created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_barcode_value` (`value`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}employee_devices` (
			`id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id`        BIGINT UNSIGNED NOT NULL,
			`device_token_hash`  VARCHAR(64)     NOT NULL,
			`created_at`         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`last_seen_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_device_employee` (`employee_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$this->add_column_if_missing( 'attendances', 'barcode_id', "ADD COLUMN `barcode_id` BIGINT UNSIGNED DEFAULT NULL" );
		$this->add_column_if_missing( 'attendances', 'latitude', "ADD COLUMN `latitude` DECIMAL(10,7) DEFAULT NULL" );
		$this->add_column_if_missing( 'attendances', 'longitude', "ADD COLUMN `longitude` DECIMAL(11,7) DEFAULT NULL" );
		$this->add_column_if_missing( 'attendances', 'status', "ADD COLUMN `status` ENUM('present','late','excused','sick','absent','pending_excused','pending_sick') NOT NULL DEFAULT 'absent'" );
		$this->add_column_if_missing( 'attendances', 'note', "ADD COLUMN `note` VARCHAR(255) DEFAULT NULL" );
		$this->add_column_if_missing( 'attendances', 'attachment', "ADD COLUMN `attachment` VARCHAR(255) DEFAULT NULL" );

		$this->backfill_status();
	}

	public function down(): void {
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}employee_devices`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}barcodes`" );
		foreach ( [ 'barcode_id', 'latitude', 'longitude', 'status', 'note', 'attachment' ] as $column ) {
			$this->drop_column_if_exists( 'attendances', $column );
		}
	}

	private function drop_column_if_exists( string $table, string $column ): void {
		$found = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$this->prefix}{$table}` LIKE '{$column}'"
		);
		if ( ! empty( $found ) ) {
			$this->wpdb->query( "ALTER TABLE `{$this->prefix}{$table}` DROP COLUMN `{$column}`" );
		}
	}

	private function add_column_if_missing( string $table, string $column, string $definition ): void {
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
				$this->prefix . $table,
				$column
			)
		);
		if ( (int) $found === 0 ) {
			$this->wpdb->query( "ALTER TABLE `{$this->prefix}{$table}` {$definition}" );
		}
	}

	private function backfill_status(): void {
		$start = SettingsRepository::get( 'sb_attendance_start_time', '08:00' );
		if ( ! is_string( $start ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $start ) ) {
			$start = '08:00';
		}
		$table = $this->prefix . 'attendances';
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE `{$table}` SET `status` = 'late' WHERE `check_in` IS NOT NULL AND TIME(`check_in`) > %s",
				$start . ':00'
			)
		);
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE `{$table}` SET `status` = 'present' WHERE `check_in` IS NOT NULL AND TIME(`check_in`) <= %s",
				$start . ':00'
			)
		);
	}
}

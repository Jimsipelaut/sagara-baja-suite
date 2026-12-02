<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_011_Attendance
 *
 * Absensi harian + izin/cuti (Sprint 5, Fase 2):
 *   sb_attendances — satu baris per karyawan per tanggal (UNIQUE
 *   employee_id + work_date). Kolom method mencatat cara absensi
 *   dicatat: 'manual' (admin), 'hp', atau 'qr' bila nanti ada
 *   endpoint perangkat. Metode HP/QR/fingerprint sendiri BELUM
 *   diputuskan Owner — lihat PROGRESS.md.
 *   sb_leaves — pengajuan izin/cuti/sakit dengan state machine
 *   diajukan -> disetujui/ditolak.
 */
class Migration_011_Attendance {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}attendances` (
			`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id`    BIGINT UNSIGNED NOT NULL,
			`work_date`      DATE            NOT NULL,
			`check_in`       DATETIME        DEFAULT NULL,
			`check_out`      DATETIME        DEFAULT NULL,
			`method`         ENUM('hp','qr','manual') NOT NULL DEFAULT 'manual',
			`notes`          VARCHAR(255)    DEFAULT NULL,
			`created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_attendance_day` (`employee_id`, `work_date`),
			KEY `idx_attendance_date` (`work_date`),
			KEY `idx_attendance_employee` (`employee_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}leaves` (
			`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id`    BIGINT UNSIGNED NOT NULL,
			`type`           ENUM('izin','cuti','sakit') NOT NULL,
			`start_date`     DATE            NOT NULL,
			`end_date`       DATE            NOT NULL,
			`reason`         TEXT            DEFAULT NULL,
			`status`         ENUM('diajukan','disetujui','ditolak') NOT NULL DEFAULT 'diajukan',
			`decided_by`     BIGINT UNSIGNED DEFAULT NULL,
			`decided_at`     DATETIME        DEFAULT NULL,
			`created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			KEY `idx_leaves_employee` (`employee_id`),
			KEY `idx_leaves_dates` (`start_date`, `end_date`)
		) {$charset};";
		$this->wpdb->query( $sql );
	}

	public function down(): void {
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}attendances`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}leaves`" );
	}
}

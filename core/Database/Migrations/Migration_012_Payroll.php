<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_012_Payroll
 *
 * Penggajian bulanan (Sprint 6, Fase 3):
 *   sb_employees.base_salary — gaji pokok bulanan per karyawan (BIGINT
 *   Rupiah, default 0). Satu nilai per karyawan, tanpa riwayat: koreksi
 *   gaji pokok berlaku untuk periode berikutnya, bukan periode yang
 *   sudah dikunci (SOUL 4.5).
 *   sb_payroll_periods — satu baris per periode YYYY-MM, status
 *   draft/terkunci. UNIQUE pada period membuat proses gaji idempoten
 *   per periode (SOUL 4.5).
 *   sb_payroll_items — satu baris per karyawan per periode (UNIQUE
 *   period_id + employee_id), berisi rincian komponen yang sudah
 *   dihitung: gaji pokok, lembur, bruto, potongan (kasbon, BPJS, PPh 21,
 *   lain-lain), neto. Nama + jabatan disalin (snapshot) agar slip
 *   periode lama tetap benar walau master karyawan berubah.
 *   sb_payroll_item_advances — jejak kasbon apa saja yang dipotong pada
 *   satu item gaji, beserta jumlahnya. Dipakai untuk membalik potongan
 *   bila periode draft dihitung ulang.
 *   sb_cash_advances — kasbon dengan state machine eksplisit:
 *   diajukan -> disetujui/ditolak; disetujui -> dipotong (potong
 *   sebagian, sisa > 0) -> lunas; disetujui -> lunas (lunas sekali
 *   potong). Kolom deducted_amount mencatat jumlah yang sudah dipotong.
 *   sb_overtime_requests — pengajuan lembur: diajukan ->
 *   disetujui/ditolak. Hanya lembur yang disetujui yang dihitung
 *   dalam gaji; durasi disimpan dalam menit (integer, tanpa float).
 */
class Migration_012_Payroll {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$employees = $this->prefix . 'employees';
		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$employees}` LIKE 'base_salary'"
		);
		if ( empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$employees}` ADD COLUMN `base_salary` BIGINT NOT NULL DEFAULT 0 AFTER `phone`"
			);
		}

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}payroll_periods` (
			`id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`period`           CHAR(7)         NOT NULL,
			`status`           ENUM('draft','terkunci') NOT NULL DEFAULT 'draft',
			`total_gross`      BIGINT          NOT NULL DEFAULT 0,
			`total_deductions` BIGINT          NOT NULL DEFAULT 0,
			`total_net`        BIGINT          NOT NULL DEFAULT 0,
			`journal_id`       BIGINT UNSIGNED DEFAULT NULL,
			`locked_by`        BIGINT UNSIGNED DEFAULT NULL,
			`locked_at`        DATETIME        DEFAULT NULL,
			`created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_payroll_period` (`period`),
			KEY `idx_payroll_period_status` (`status`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}payroll_items` (
			`id`                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`period_id`               BIGINT UNSIGNED NOT NULL,
			`employee_id`             BIGINT UNSIGNED NOT NULL,
			`employee_code`           VARCHAR(20)     NOT NULL,
			`name`                    VARCHAR(100)    NOT NULL,
			`position`                VARCHAR(50)     NOT NULL,
			`base_salary`             BIGINT          NOT NULL DEFAULT 0,
			`overtime_minutes`        INT UNSIGNED    NOT NULL DEFAULT 0,
			`overtime_amount`         BIGINT          NOT NULL DEFAULT 0,
			`gross`                   BIGINT          NOT NULL DEFAULT 0,
			`cash_advance_deduction`  BIGINT          NOT NULL DEFAULT 0,
			`bpjs_amount`             BIGINT          NOT NULL DEFAULT 0,
			`pph21_amount`            BIGINT          NOT NULL DEFAULT 0,
			`other_deduction`         BIGINT          NOT NULL DEFAULT 0,
			`total_deductions`        BIGINT          NOT NULL DEFAULT 0,
			`net`                     BIGINT          NOT NULL DEFAULT 0,
			`status`                  ENUM('draft','terkunci') NOT NULL DEFAULT 'draft',
			`created_at`              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_payroll_item` (`period_id`, `employee_id`),
			KEY `idx_payroll_item_period` (`period_id`),
			KEY `idx_payroll_item_employee` (`employee_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}payroll_item_advances` (
			`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`item_id`    BIGINT UNSIGNED NOT NULL,
			`advance_id` BIGINT UNSIGNED NOT NULL,
			`amount`     BIGINT          NOT NULL,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_payroll_item_advance` (`item_id`, `advance_id`),
			KEY `idx_payroll_item_advance_item` (`item_id`),
			KEY `idx_payroll_item_advance_advance` (`advance_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}cash_advances` (
			`id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id`      BIGINT UNSIGNED NOT NULL,
			`amount`           BIGINT          NOT NULL,
			`deducted_amount`  BIGINT          NOT NULL DEFAULT 0,
			`request_date`     DATE            NOT NULL,
			`reason`           VARCHAR(255)    DEFAULT NULL,
			`status`           ENUM('diajukan','disetujui','ditolak','dipotong','lunas') NOT NULL DEFAULT 'diajukan',
			`decided_by`       BIGINT UNSIGNED DEFAULT NULL,
			`decided_at`       DATETIME        DEFAULT NULL,
			`deducted_period`  CHAR(7)         DEFAULT NULL,
			`created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			KEY `idx_cash_advance_employee` (`employee_id`),
			KEY `idx_cash_advance_status` (`status`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}overtime_requests` (
			`id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id` BIGINT UNSIGNED NOT NULL,
			`work_date`   DATE            NOT NULL,
			`minutes`     INT UNSIGNED    NOT NULL,
			`reason`      VARCHAR(255)    DEFAULT NULL,
			`status`      ENUM('diajukan','disetujui','ditolak') NOT NULL DEFAULT 'diajukan',
			`decided_by`  BIGINT UNSIGNED DEFAULT NULL,
			`decided_at`  DATETIME        DEFAULT NULL,
			`created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			KEY `idx_overtime_employee` (`employee_id`),
			KEY `idx_overtime_date` (`work_date`),
			KEY `idx_overtime_status` (`status`)
		) {$charset};";
		$this->wpdb->query( $sql );
	}

	public function down(): void {
		$p = $this->prefix;

		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}payroll_item_advances`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}payroll_items`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}payroll_periods`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}cash_advances`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}overtime_requests`" );

		$employees = $this->prefix . 'employees';
		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$employees}` LIKE 'base_salary'"
		);
		if ( ! empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$employees}` DROP COLUMN `base_salary`"
			);
		}
	}
}

<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_015_EmployeeDocsHistory
 *
 * Dokumen + riwayat karyawan (Sprint 5, butir terakhir — 0.8.4):
 *   sb_employee_documents — berkas per karyawan (KTP, KK, NPWP,
 *   Kontrak Kerja, Lainnya), disimpan di uploads/sb-employee-docs.
 *   sb_employee_history — jejak perubahan per karyawan: ditambah,
 *   jabatan/gaji pokok/status diubah, dokumen diunggah/dihapus.
 *   Riwayat dicatat otomatis oleh repository (bukan oleh halaman
 *   admin), supaya jejaknya ada walau perubahan datang dari
 *   seeder atau service lain.
 */
class Migration_015_EmployeeDocsHistory {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}employee_documents` (
			`id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id`  BIGINT UNSIGNED NOT NULL,
			`doc_type`     ENUM('KTP','KK','NPWP','Kontrak Kerja','Lainnya') NOT NULL,
			`label`        VARCHAR(100)    NOT NULL,
			`file_path`    VARCHAR(255)    NOT NULL,
			`file_size`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`mime_type`    VARCHAR(100)    NOT NULL,
			`uploaded_by`  BIGINT UNSIGNED DEFAULT NULL,
			`created_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			KEY `idx_employee_documents_employee` (`employee_id`),
			KEY `idx_employee_documents_type` (`doc_type`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}employee_history` (
			`id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_id` BIGINT UNSIGNED NOT NULL,
			`event`       VARCHAR(30)     NOT NULL,
			`old_value`   VARCHAR(255)    DEFAULT NULL,
			`new_value`   VARCHAR(255)    DEFAULT NULL,
			`note`        TEXT            DEFAULT NULL,
			`changed_by`  BIGINT UNSIGNED DEFAULT NULL,
			`created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			KEY `idx_employee_history_employee` (`employee_id`),
			KEY `idx_employee_history_event` (`event`)
		) {$charset};";
		$this->wpdb->query( $sql );
	}

	public function down(): void {
		$p = $this->prefix;

		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}employee_history`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}employee_documents`" );
	}
}

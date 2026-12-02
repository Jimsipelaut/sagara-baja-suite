<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_010_HR
 *
 * Master data karyawan (Sprint 5, Fase 1):
 *   sb_employees — satu baris per karyawan. Kode karyawan memakai
 *   sequence 'employee' (prefix KRY-, pad 3, tanpa reset tahunan)
 *   yang diterbitkan NumberingService, satu urutan untuk semua
 *   karyawan (SOUL 4.4: penomoran per jenis dokumen).
 *
 * NIK unik bila diisi; karyawan yang dinonaktifkan (is_active = 0)
 * tetap tersimpan dan tidak muncul di daftar aktif.
 */
class Migration_010_HR {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}employees` (
			`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`employee_code`  VARCHAR(20)     NOT NULL,
			`name`           VARCHAR(100)    NOT NULL,
			`position`       VARCHAR(50)     NOT NULL,
			`birth_place`    VARCHAR(50)     DEFAULT NULL,
			`birth_date`     DATE            DEFAULT NULL,
			`gender`         ENUM('L','P')   DEFAULT NULL,
			`religion`       VARCHAR(20)     DEFAULT NULL,
			`address`        TEXT            DEFAULT NULL,
			`nik`            VARCHAR(16)     DEFAULT NULL,
			`phone`          VARCHAR(20)     DEFAULT NULL,
			`is_active`      TINYINT(1)      NOT NULL DEFAULT 1,
			`created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_employees_code` (`employee_code`),
			UNIQUE KEY `uq_employees_nik` (`nik`),
			KEY `idx_employees_position` (`position`),
			KEY `idx_employees_is_active` (`is_active`)
		) {$charset};";
		$this->wpdb->query( $sql );

		// Seed sequence penomoran karyawan (KRY-001, KRY-002, ...), jika belum ada.
		$table_seq = $this->prefix . 'document_sequences';
		$exists    = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table_seq}` WHERE doc_type = %s", 'employee' )
		);
		if ( ! $exists ) {
			$this->wpdb->insert(
				$table_seq,
				[
					'doc_type'       => 'employee',
					'prefix'         => 'KRY-',
					'current_number' => 0,
					'pad_length'     => 3,
					'reset_period'   => 'never',
					'last_period'    => null,
					'updated_at'     => current_time( 'mysql', true ),
				],
				[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
			);
		}
	}

	public function down(): void {
		$p         = $this->prefix;
		$table_seq = $this->prefix . 'document_sequences';
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}employees`" );
		$this->wpdb->query(
			$this->wpdb->prepare( "DELETE FROM `{$table_seq}` WHERE doc_type = %s", 'employee' )
		);
	}
}

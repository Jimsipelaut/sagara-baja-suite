<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_038_EmployeeQrCode
 *
 * 0.17.53 (keputusan user 21 Des 2026): tiap karyawan punya
 * barcode/QR unik sendiri yang dibuat OTOMATIS saat karyawan
 * ditambahkan — admin tidak membuat barcode manual lagi, admin
 * yang men-scan QR karyawan untuk catat masuk/pulang.
 *
 * - sb_employees.qr_code VARCHAR(64) NULL + UNIQUE KEY.
 * - Backfill: karyawan lama tanpa qr_code dibuatkan kode acak
 *   di migrasi ini (aman: hanya baris NULL/kosong yang diisi).
 *
 * Idempoten: kolom/index hanya ditambah bila belum ada.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.53, nonaktifkan lalu aktifkan lagi
 * plugin sekali.
 */
class Migration_038_EmployeeQrCode {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'employees';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'qr_code' )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `qr_code` VARCHAR(64) NULL DEFAULT NULL"
			);
		}
		$index = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", 'uq_sb_employees_qr_code' )
		);
		if ( ! $index ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD UNIQUE KEY `uq_sb_employees_qr_code` (`qr_code`)"
			);
		}
		// Backfill karyawan lama yang belum punya QR.
		$ids = $this->wpdb->get_col(
			"SELECT id FROM `{$table}` WHERE qr_code IS NULL OR qr_code = ''"
		);
		foreach ( (array) $ids as $id ) {
			for ( $try = 0; $try < 5; $try++ ) {
				$code   = 'SBQR-' . strtoupper( bin2hex( random_bytes( 10 ) ) );
				$result = $this->wpdb->update( $table, [ 'qr_code' => $code ], [ 'id' => (int) $id ] );
				if ( $result !== false ) {
					break;
				}
			}
		}
	}

	public function down(): void {
		$table = $this->prefix . 'employees';
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'qr_code' )
		);
		if ( $has ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `qr_code`" );
		}
	}
}

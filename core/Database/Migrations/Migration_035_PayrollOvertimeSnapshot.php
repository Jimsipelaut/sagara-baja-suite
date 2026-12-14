<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_035_PayrollOvertimeSnapshot
 *
 * 0.17.35 (SEDANG Tema 7 payroll audit menyeluruh Naufal):
 *
 * - sb_overtime_requests.hourly_rate (BIGINT NULL) — snapshot tarif
 *   lembur per jam (Rupiah) yang dibekukan saat pengajuan DISETUJUI,
 *   dihitung dari gaji pokok + pembagi/pengali konfigurasi + pengali
 *   jenis lembur pada saat itu. Perubahan gaji pokok, konfigurasi,
 *   atau penonaktifan jenis lembur sesudah persetujuan tidak lagi
 *   mengubah nilai lembur yang sudah disetujui. Baris lama yang
 *   sudah disetujui sebelum migrasi NULL — tarifnya tidak bisa
 *   direkonstruksi, jadi perhitungan gaji memakai tarif berjalan
 *   sebagai fallback lama untuk baris itu saja.
 * - sb_payroll_item_components.expected_amount (BIGINT NULL) —
 *   nilai penuh komponen potongan otomatis ('tetap'/'persen_gaji')
 *   sebelum dibatasi sisa bruto. Bila amount < expected_amount,
 *   potongan terpotong sebagian (atau nol) karena sisa bruto tidak
 *   cukup — selisihnya kini tercatat dan tampil di slip/form item,
 *   bukan hilang diam-diam. Baris lama/manual NULL (= amount).
 *
 * Idempoten: kolom hanya ditambah bila belum ada.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.35, nonaktifkan lalu aktifkan lagi
 * plugin sekali.
 */
class Migration_035_PayrollOvertimeSnapshot {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$this->add_column_if_missing( 'overtime_requests', 'hourly_rate', 'BIGINT NULL DEFAULT NULL' );
		$this->add_column_if_missing( 'payroll_item_components', 'expected_amount', 'BIGINT NULL DEFAULT NULL' );
	}

	public function down(): void {
		$this->drop_column_if_exists( 'overtime_requests', 'hourly_rate' );
		$this->drop_column_if_exists( 'payroll_item_components', 'expected_amount' );
	}

	private function add_column_if_missing( string $table_suffix, string $column, string $definition ): void {
		$table = $this->prefix . $table_suffix;
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}"
			);
		}
	}

	private function drop_column_if_exists( string $table_suffix, string $column ): void {
		$table = $this->prefix . $table_suffix;
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		if ( $has ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
		}
	}
}

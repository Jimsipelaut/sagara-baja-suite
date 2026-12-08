<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_031_ApprovalRequestedBy
 *
 * 0.17.19 batch B butir 1 (kelompok SEDANG audit logika 8 Des 2026):
 * kolom requested_by (ID user WP pembuat pengajuan) pada tiga tabel
 * pengajuan yang diputuskan orang lain:
 *   sb_leaves            — izin/cuti/sakit
 *   sb_cash_advances     — kasbon
 *   sb_overtime_requests — lembur
 *
 * Sebelum migrasi ini pengajuan tidak mencatat pembuatnya, sehingga
 * pembuat/pemilik pengajuan bisa memutuskan pengajuannya sendiri
 * (pola segregasi yang sama dengan PO di 0.17.11 Gel.2 M7).
 * requested_by diisi handler dari get_current_user_id() saat
 * pengajuan dibuat; baris lama mendapat NULL dan tetap bisa
 * diputuskan siapa pun yang berwenang — kecuali pemiliknya sendiri
 * bila karyawan tertaut akun login (sb_employees.user_id), yang
 * tetap diperiksa saat decide tanpa bergantung kolom ini.
 *
 * Idempoten (pola Migration_021): kolom hanya ditambah bila belum
 * ada; down() hanya melepas kolom yang ada.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN — sesudah
 * update ke 0.17.19, nonaktifkan lalu aktifkan lagi plugin sekali.
 * Pengajuan baru lewat handler sebelum migrasi berjalan akan gagal
 * keras (unknown column requested_by), bukan diam-diam kehilangan
 * pembuatnya.
 */
class Migration_031_ApprovalRequestedBy {
	private \wpdb $wpdb;
	private string $prefix;

	/** Tabel pengajuan yang mendapat kolom requested_by. */
	private const TABLES = [ 'leaves', 'cash_advances', 'overtime_requests' ];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		foreach ( self::TABLES as $name ) {
			$table = $this->prefix . $name;
			if ( $this->has_column( $table, 'requested_by' ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `requested_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `employee_id`"
			);
		}
	}

	public function down(): void {
		foreach ( array_reverse( self::TABLES ) as $name ) {
			$table = $this->prefix . $name;
			if ( ! $this->has_column( $table, 'requested_by' ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` DROP COLUMN `requested_by`"
			);
		}
	}

	private function has_column( string $table, string $column ): bool {
		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		return ! empty( $has );
	}
}

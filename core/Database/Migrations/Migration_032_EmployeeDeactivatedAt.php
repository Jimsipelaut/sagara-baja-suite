<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_032_EmployeeDeactivatedAt
 *
 * 0.17.19 (kelompok SEDANG audit logika 8 Des 2026, batch B —
 * master Jabatan/HR):
 *
 * sb_employees.deactivated_at — kapan karyawan dinonaktifkan
 * (DATETIME NULL; NULL = aktif / belum diketahui). Sebelumnya
 * hanya ada is_active, sehingga rekap absensi dan payroll yang
 * menyaring "karyawan aktif saja" menghilangkan karyawan yang
 * dinonaktifkan di tengah bulan: hari aktifnya bulan itu tidak
 * ter-rekap dan gajinya tidak terproses. Dengan tanggal ini,
 * EmployeeRepository::listForPeriod() memuat karyawan nonaktif
 * untuk periode yang memuat/mendahului tanggal nonaktifnya, dan
 * tetap mengecualikan karyawan lama yang nonaktif sebelum
 * periode.
 *
 * Backfill: karyawan yang SUDAH nonaktif sebelum migrasi diisi
 * dari catatan riwayat status terakhir ('status_diubah' ->
 * Nonaktif di sb_employee_history, yang memang dicatat
 * EmployeeRepository::deactivate()). Yang tidak punya catatan
 * riwayat dibiarkan NULL — jalur rekap/payroll memperlakukannya
 * dari bukti aktivitas di periode itu (absensi/lembur), bukan
 * menebak tanggal.
 *
 * Idempoten: kolom hanya ditambah bila belum ada; backfill hanya
 * mengisi yang masih NULL.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.19, nonaktifkan lalu aktifkan lagi
 * plugin sekali. Sebelum itu, menonaktifkan karyawan gagal
 * keras (kolom belum ada) dan banner penjaga skema tampil —
 * bukan gagal senyap.
 */
class Migration_032_EmployeeDeactivatedAt {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'employees';

		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'deactivated_at' )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `deactivated_at` DATETIME NULL DEFAULT NULL"
			);
		}

		$this->backfill_from_history( $table );
	}

	/**
	 * Isi deactivated_at karyawan nonaktif yang masih NULL dari
	 * catatan status terakhirnya di riwayat. Karyawan aktif tidak
	 * disentuh; tanggal yang sudah terisi tidak ditimpa.
	 */
	private function backfill_from_history( string $table ): void {
		$history_table = $this->prefix . 'employee_history';
		$employees     = (array) $this->wpdb->get_results(
			"SELECT * FROM `{$table}` ORDER BY name ASC",
			ARRAY_A
		);

		foreach ( $employees as $employee ) {
			if ( (int) ( $employee['is_active'] ?? 1 ) === 1 ) {
				continue;
			}
			if ( trim( (string) ( $employee['deactivated_at'] ?? '' ) ) !== '' ) {
				continue;
			}
			$rows = (array) $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT * FROM `{$history_table}` WHERE employee_id = %d ORDER BY created_at DESC, id DESC LIMIT %d",
					(int) $employee['id'],
					100
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				if ( (string) ( $row['event'] ?? '' ) !== 'status_diubah' ) {
					continue;
				}
				// Hanya catatan status TERBARU yang berlaku.
				if ( (string) ( $row['new_value'] ?? '' ) === 'Nonaktif'
					&& trim( (string) ( $row['created_at'] ?? '' ) ) !== ''
				) {
					$this->wpdb->update(
						$table,
						[ 'deactivated_at' => (string) $row['created_at'] ],
						[ 'id' => (int) $employee['id'] ]
					);
				}
				break;
			}
		}
	}

	public function down(): void {
		$table = $this->prefix . 'employees';

		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'deactivated_at' )
		);
		if ( ! $has ) {
			return;
		}

		$this->wpdb->query(
			"ALTER TABLE `{$table}` DROP COLUMN `deactivated_at`"
		);
	}
}

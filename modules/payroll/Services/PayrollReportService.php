<?php
namespace SagaraBaja\Modules\Payroll\Services;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PayrollReportService
 *
 * Laporan penggajian (Sprint 7, pelengkap Sprint 6) — hanya membaca,
 * tidak pernah menulis: ringkasan satu periode gaji dari
 * sb_payroll_periods + sb_payroll_items, dan daftar kasbon yang masih
 * berjalan dari sb_cash_advances.
 *
 * Invariant:
 * - Angka laporan = angka tersimpan: total ringkasan diambil dari
 *   baris sb_payroll_periods (yang dipelihara PayrollService lewat
 *   refreshPeriodTotals), bukan dihitung ulang dari item — supaya
 *   laporan selalu sama dengan yang tampil di halaman Penggajian.
 * - Periode yang belum diproses mengembalikan ringkasan kosong/nol,
 *   bukan error: laporan boleh dibuka sebelum periode itu diproses.
 * - Kasbon berjalan = status 'disetujui'/'dipotong' dengan sisa
 *   (amount − deducted_amount) > 0; yang diajukan, ditolak, atau
 *   lunas tidak masuk.
 * - Semua uang integer Rupiah.
 */
class PayrollReportService {

	private PayrollService $payroll;

	public function __construct( ?PayrollService $payroll = null ) {
		$this->payroll = $payroll ?? new PayrollService();
	}

	/**
	 * Ringkasan satu periode gaji.
	 *
	 * @return array{period:string, status:string|null, employee_count:int, total_gross:int, total_deductions:int, total_net:int, journal_id:int|null, items:array}
	 * @throws \InvalidArgumentException
	 */
	public function periodSummary( string $period ): array {
		$row = $this->payroll->findPeriod( $period );
		if ( $row === null ) {
			return [
				'period'           => $period,
				'status'           => null,
				'employee_count'   => 0,
				'total_gross'      => 0,
				'total_deductions' => 0,
				'total_net'        => 0,
				'journal_id'       => null,
				'items'            => [],
			];
		}

		$items = $this->payroll->listItems( (int) $row['id'] );
		return [
			'period'           => (string) $row['period'],
			'status'           => (string) ( $row['status'] ?? '' ),
			'employee_count'   => count( $items ),
			'total_gross'      => (int) ( $row['total_gross'] ?? 0 ),
			'total_deductions' => (int) ( $row['total_deductions'] ?? 0 ),
			'total_net'        => (int) ( $row['total_net'] ?? 0 ),
			'journal_id'       => ! empty( $row['journal_id'] ) ? (int) $row['journal_id'] : null,
			'items'            => $items,
		];
	}

	/**
	 * Kasbon yang masih berjalan, urut pengajuan tertua dulu.
	 * Tiap baris ditambah kunci 'remaining' (sisa yang belum dipotong).
	 *
	 * @return array<int, array>
	 */
	public function outstandingAdvances(): array {
		$rows = array_merge(
			$this->payroll->listCashAdvances( 'disetujui' ),
			$this->payroll->listCashAdvances( 'dipotong' )
		);
		usort(
			$rows,
			fn( $a, $b ) => [ (string) ( $a['request_date'] ?? '' ), (int) ( $a['id'] ?? 0 ) ]
				<=> [ (string) ( $b['request_date'] ?? '' ), (int) ( $b['id'] ?? 0 ) ]
		);

		$outstanding = [];
		foreach ( $rows as $row ) {
			$remaining = (int) ( $row['amount'] ?? 0 ) - (int) ( $row['deducted_amount'] ?? 0 );
			if ( $remaining <= 0 ) {
				continue;
			}
			$row['remaining'] = $remaining;
			$outstanding[]    = $row;
		}
		return $outstanding;
	}
}

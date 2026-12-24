<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PayablePaymentService;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * AuditT09T10Test — idempotensi T-09/T-10 audit menyeluruh
 * Naufal (0.17.26): pelunasan hutang gaji/titipan, surat jalan,
 * pengajuan kasbon, lembur, dan izin/cuti menerima kunci
 * idempotensi per tampilan form; kiriman ulang kunci yang sama
 * mengembalikan dokumen asal tanpa menggandakan.
 */
class AuditT09T10Test {
	public function run(): void {
		$this->test_t09_pelunasan_hutang_idempoten();
		$this->test_t10_surat_jalan_idempoten();
		$this->test_t10_kasbon_lembur_izin_idempoten();
	}

	private function test_t09_pelunasan_hutang_idempoten(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal  = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payables = new PayablePaymentService( $wpdb, $journal );

		$journal->post( 'payroll', 1, '2026-12-01', [
			[ 'account_code' => '5101', 'debit' => 1000000, 'credit' => 0 ],
			[ 'account_code' => '2102', 'debit' => 0, 'credit' => 1000000 ],
		], 'Jurnal gaji', 1 );

		$data = [
			'date' => '2026-12-10', 'account_code' => '2102', 'amount' => 400000,
			'source' => 'bank', 'description' => 'Bayar gaji', 'created_by' => 1,
			'idempotency_key' => 'pay-key-1',
		];
		$first  = $payables->recordPayment( $data );
		$second = $payables->recordPayment( $data );
		assert( (int) $second['id'] === (int) $first['id'], 'T-09: kiriman ulang harus jurnal yang sama' );

		$account = $journal->getAccountByCode( '2102' );
		assert( $payables->outstandingFor( (int) $account['id'] ) === 600000, 'T-09: sisa hutang hanya berkurang sekali (600.000)' );

		// Kunci berbeda = pembayaran baru yang sah.
		$data['idempotency_key'] = 'pay-key-2';
		$third = $payables->recordPayment( $data );
		assert( (int) $third['id'] !== (int) $first['id'], 'T-09: kunci berbeda pembayaran baru' );
		assert( $payables->outstandingFor( (int) $account['id'] ) === 200000, 'T-09: sisa sesudah pembayaran kedua 200.000' );
		echo "  [PASS] test_t09_pelunasan_hutang_idempoten\n";
	}

	private function test_t10_surat_jalan_idempoten(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-4040', 'name' => 'Hollow Galvanis 40x40',
			'base_unit_id' => 1, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_vehicles', [
			'id' => 1, 'name' => 'Truk Engkel', 'type' => 'Truk', 'plate_no' => 'B 9413 FUD', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id' => 1, 'employee_code' => 'KRY-0001', 'name' => 'Aziz', 'position' => 'Driver', 'is_active' => 1,
		] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$sales     = new SaleService( $wpdb, $numbering, $stock );
		$notes     = new DeliveryNoteService( $wpdb, $numbering );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/SJ', 1, 45000, 'Stok Awal Testing' );

		$sale_id = $sales->createDraft( [
			'invoice_type'    => 'non_resmi',
			'customer_id'     => 1,
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'sale_date'       => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 4, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$sales->publish( $sale_id );
		// 0.17.89: gerbang SJ hanya lolos bila lunas.
		$sales->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 200000, 'created_by' => 1 ] );

		$data = [
			'vehicle_id' => 1, 'driver_employee_id' => 1,
			'idempotency_key' => 'sj-key-1',
		];
		$first  = $notes->create( $sale_id, $data, 1 );
		$second = $notes->create( $sale_id, $data, 1 );
		assert( (int) $second['id'] === (int) $first['id'], 'T-10: SJ kiriman ulang harus dokumen yang sama' );
		assert( count( $notes->listBySale( $sale_id ) ) === 1, 'T-10: hanya satu surat jalan tercatat' );
		echo "  [PASS] test_t10_surat_jalan_idempoten\n";
	}

	private function test_t10_kasbon_lembur_izin_idempoten(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll = new PayrollService( $wpdb, $journal );
		$attend  = new AttendanceService( $wpdb );

		$wpdb->insert( $wpdb->prefix . 'sb_employees', [
			'id' => 1, 'employee_code' => 'KRY-0001', 'name' => 'Karyawan Uji',
			'position' => 'Kasir', 'is_active' => 1, 'base_salary' => 3000000,
		] );

		$today = date( 'Y-m-d' );

		$a1 = $payroll->requestCashAdvance( 1, 500000, $today, 'Kebutuhan', 1, 'kasbon-key-1' );
		$a2 = $payroll->requestCashAdvance( 1, 500000, $today, 'Kebutuhan', 1, 'kasbon-key-1' );
		assert( $a2 === $a1, 'T-10: kasbon kiriman ulang harus pengajuan yang sama' );
		assert( count( $payroll->listCashAdvances() ) === 1, 'T-10: hanya satu pengajuan kasbon' );

		$o1 = $payroll->requestOvertime( 1, $today, 120, 'Lembur', null, 1, 'lembur-key-1' );
		$o2 = $payroll->requestOvertime( 1, $today, 120, 'Lembur', null, 1, 'lembur-key-1' );
		assert( $o2 === $o1, 'T-10: lembur kiriman ulang harus pengajuan yang sama' );
		assert( count( $payroll->listOvertimeRequests() ) === 1, 'T-10: hanya satu pengajuan lembur' );

		$start = date( 'Y-m-d', strtotime( '+7 days' ) );
		$end   = date( 'Y-m-d', strtotime( '+8 days' ) );
		$l1 = $attend->recordLeave( 1, 'cuti', $start, $end, 'Liburan', null, 1, 'izin-key-1' );
		$l2 = $attend->recordLeave( 1, 'cuti', $start, $end, 'Liburan', null, 1, 'izin-key-1' );
		assert( $l2 === $l1, 'T-10: izin kiriman ulang harus pengajuan yang sama' );
		assert( count( $attend->listLeaves() ) === 1, 'T-10: hanya satu pengajuan izin' );
		echo "  [PASS] test_t10_kasbon_lembur_izin_idempoten\n";
	}
}

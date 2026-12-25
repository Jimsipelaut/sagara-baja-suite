<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_011_Attendance;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_014_PayrollComponents;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Migrations\Migration_033_StockMoveValue;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;

/**
 * AuditRendahTest — kelompok RENDAH audit logika backend 8 Des 2026
 * (0.17.21), satu tes per butir:
 * 1 insert_id tidak tertimpa ChangeLog/DataVersion;
 * 2 plat "B9413FUD" = "B 9413 FUD";
 * 3 SJ teks bebas tanpa ID master ditolak;
 * 4 tanggal PO/pembayaran supplier divalidasi;
 * 5 kartu stok membawa nilai (Migration_033);
 * 6 device binding sesudah validasi jarak;
 * 7 potongan manual tidak lenyap saat hitung ulang;
 * 8 jurnal pembalik manual beralasan, sekali saja;
 * 9 penautan akun login divalidasi;
 * 10 kasbon bisa dicairkan dari Bank;
 * 11 Admin tidak bisa mengubah gaji pokok sendiri + audit.
 */
class AuditRendahTest {

	public function run(): void {
		$this->test_insert_id_tidak_tertimpa();
		$this->test_plat_normalisasi_kanonis();
		$this->test_sj_teks_bebas_ditolak();
		$this->test_tanggal_po_dan_pembayaran();
		$this->test_kartu_stok_bernilai();
		$this->test_device_binding_sesudah_validasi();
		$this->test_potongan_manual_tidak_lenyap();
		$this->test_jurnal_pembalik_manual();
		$this->test_penautan_akun_divalidasi();
		$this->test_kasbon_dari_bank();
		$this->test_gaji_pokok_sendiri_dan_audit();
	}

	private function fresh(): \MockWPDB {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['_mock_users'] = [];
		unset( $GLOBALS['_mock_current_user_id'] );
		return $wpdb;
	}

	/** @return array{0:\MockWPDB,1:PayrollService,2:EmployeeRepository,3:JournalService,4:PayrollComponentService} */
	private function freshPayroll( string $today = '2026-12-11' ): array {
		$wpdb = $this->fresh();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_011_Attendance( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_014_PayrollComponents( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal    = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll    = new PayrollService( $wpdb, $journal, null, static fn(): string => $today );
		$employees  = new EmployeeRepository( $wpdb );
		$components = new PayrollComponentService( $wpdb );
		return [ $wpdb, $payroll, $employees, $journal, $components ];
	}

	private function expectInvalid( callable $fn, string $message ): void {
		try {
			$fn();
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
			return;
		} catch ( \Throwable $e ) {
			assert( false, $message . ' (dapat ' . get_class( $e ) . ': ' . $e->getMessage() . ')' );
		}
		assert( false, $message );
	}

	// 1 ────────────────────────────────────────────────────────────────
	private function test_insert_id_tidak_tertimpa(): void {
		[ $wpdb, $payroll, $employees ] = $this->freshPayroll();

		$suppliers = new SupplierRepository( $wpdb );
		$sid = $suppliers->create( [ 'code' => 'SUP-01', 'name' => 'Supplier Uji' ] );
		assert( $sid > 0 && $suppliers->find( $sid ) !== null, 'ID supplier yang dikembalikan harus menunjuk barisnya.' );

		$emp = $employees->create( [ 'name' => 'Karyawan Uji', 'position' => 'Kasir', 'base_salary' => 2000000 ] );
		$history = new EmployeeHistoryRepository( $wpdb );
		$hid = $history->record( $emp, EmployeeHistoryRepository::EVENT_POSITION_CHANGED, 'Kasir', 'Marketing', null, 1 );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_employee_history WHERE id = %d", $hid ), ARRAY_A );
		assert( $row !== null && (int) $row['employee_id'] === $emp, 'ID riwayat yang dikembalikan harus menunjuk barisnya.' );

		$ot = $payroll->requestOvertime( $emp, '2026-12-10', 60, 'lembur uji', null, 9 );
		assert( $payroll->findOvertimeRequest( $ot ) !== null, 'ID lembur yang dikembalikan harus menunjuk barisnya.' );

		$adv = $payroll->requestCashAdvance( $emp, 100000, '2026-12-11', 'kasbon uji', 9 );
		assert( $payroll->findCashAdvance( $adv ) !== null, 'ID kasbon yang dikembalikan harus menunjuk barisnya.' );
		echo "  [PASS] test_insert_id_tidak_tertimpa\n";
	}

	// 2 ────────────────────────────────────────────────────────────────
	private function test_plat_normalisasi_kanonis(): void {
		$wpdb = $this->fresh();
		assert( VehicleRepository::normalize_plate( 'B9413FUD' ) === 'B 9413 FUD', 'Plat tanpa spasi harus dikanonisasi.' );
		assert( VehicleRepository::normalize_plate( 'b-9413-fud' ) === 'B 9413 FUD', 'Plat bertanda hubung harus dikanonisasi.' );
		$vehicles = new VehicleRepository( $wpdb );
		$vehicles->create( 'Truk A', 'Truk', 'B9413FUD' );
		$this->expectInvalid( fn() => $vehicles->create( 'Truk B', 'Truk', 'B 9413 FUD' ), 'Plat sama beda spasi harus ditolak duplikat.' );
		echo "  [PASS] test_plat_normalisasi_kanonis\n";
	}

	// 3 ────────────────────────────────────────────────────────────────
	private function test_sj_teks_bebas_ditolak(): void {
		$wpdb = $this->fresh();
		$vehicles  = new VehicleRepository( $wpdb );
		$employees = new EmployeeRepository( $wpdb );
		$this->expectInvalid(
			fn() => DeliveryNoteService::resolveTransport( [ 'vehicle_no' => 'B 9413 FUD' ], $vehicles, $employees ),
			'Nomor kendaraan teks bebas harus ditolak.'
		);
		$this->expectInvalid(
			fn() => DeliveryNoteService::resolveTransport( [ 'driver_name' => 'Aziz' ], $vehicles, $employees ),
			'Nama driver teks bebas harus ditolak.'
		);
		$ok = DeliveryNoteService::resolveTransport( [ 'vehicle_no' => '', 'driver_name' => '' ], $vehicles, $employees );
		assert( $ok['vehicle_id'] === null && $ok['driver_employee_id'] === null, 'SJ tanpa info angkutan tetap boleh.' );
		echo "  [PASS] test_sj_teks_bebas_ditolak\n";
	}

	// 4 ────────────────────────────────────────────────────────────────
	private function test_tanggal_po_dan_pembayaran(): void {
		$wpdb = $this->fresh();
		$numbering = new NumberingService( $wpdb );
		$suppliers = new SupplierRepository( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$po        = new PurchaseOrderService( $wpdb, $numbering, $suppliers );
		$pay       = new SupplierPaymentService( $wpdb, $numbering, $po, $suppliers, $journal );
		$base = [
			'supplier_id' => 1, 'warehouse_id' => 1, 'created_by' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 1, 'unit_cost' => 10000 ] ],
		];
		$future = date( 'Y-m-d', strtotime( '+7 days' ) );
		$this->expectInvalid( fn() => $po->createDraft( $base + [ 'po_date' => $future ] ), 'Tanggal PO masa depan harus ditolak.' );
		$this->expectInvalid( fn() => $po->createDraft( $base + [ 'po_date' => '2026-02-30' ] ), 'Tanggal PO tidak nyata harus ditolak.' );
		$this->expectInvalid(
			fn() => $po->createDraft( $base + [ 'po_date' => date( 'Y-m-d' ), 'expected_date' => '2020-01-01' ] ),
			'Perkiraan terima mendahului tanggal PO harus ditolak.'
		);
		$this->expectInvalid(
			fn() => $pay->recordPayment( 999, [ 'amount' => 1000, 'method' => 'tunai', 'created_by' => 1, 'payment_date' => $future ] ),
			'Tanggal pembayaran masa depan harus ditolak.'
		);
		$this->expectInvalid(
			fn() => $pay->recordPayment( 999, [ 'amount' => 1000, 'method' => 'tunai', 'created_by' => 1, 'payment_date' => 'bukan-tanggal' ] ),
			'Tanggal pembayaran rusak harus ditolak.'
		);
		echo "  [PASS] test_tanggal_po_dan_pembayaran\n";
	}

	// 5 ────────────────────────────────────────────────────────────────
	private function test_kartu_stok_bernilai(): void {
		$wpdb = $this->fresh();
		( new Migration_033_StockMoveValue( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$joined = implode( ' ', $wpdb->queries );
		assert( str_contains( $joined, 'value_change' ) && str_contains( $joined, 'balance_value_after' ), 'Migration_033 harus menambah kolom nilai kartu stok.' );

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow', 'base_unit_id' => 1, 'status' => 'active' ] );
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 10.0, 'initial_stock', 'SEED', 1, 45000, 'awal' );
		$stock->deduct_stock( 1, 1, 4.0, 'sale', 'NOT-1', 1, 0, 'jual' );
		$rec = $stock->reconcile( 1, 1 );
		assert( $rec['is_balanced'], 'Kartu qty harus seimbang.' );
		assert( $rec['balance_value'] === 270000, 'Saldo nilai harus 6 × 45.000 = 270.000. Dapat: ' . var_export( $rec['balance_value'], true ) );
		assert( $rec['moves_value_sum'] === 270000, 'Jumlah nilai mutasi harus sama dengan saldo nilai.' );
		echo "  [PASS] test_kartu_stok_bernilai\n";
	}

	// 6 ────────────────────────────────────────────────────────────────
	private function test_device_binding_sesudah_validasi(): void {
		$wpdb = $this->fresh();
		( new Migration_011_Attendance( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$employees = new EmployeeRepository( $wpdb );
		$emp = $employees->create( [ 'name' => 'Karyawan Scan', 'position' => 'Kenek' ] );
		( new BarcodeService( $wpdb ) )->create( 'Toko', 'SBTOKO-C3D4E5F60718293A' );
		$scan = new ScanService( $wpdb );

		// Scan barcode salah: gagal DAN tidak mengikat perangkat.
		try {
			$scan->scanCheckIn( $emp, 'BC-SALAH', 'dev-baru', '2026-12-11 07:30:00' );
			assert( false, 'Scan barcode salah harus ditolak.' );
		} catch ( \Throwable $e ) {
			assert( true );
		}
		$devices = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sb_employee_devices", ARRAY_A ) ?: [];
		assert( $devices === [], 'Scan gagal tidak boleh mengikat perangkat.' );

		// Scan sah dengan barcode toko: berhasil dan perangkat terikat.
		$scan->scanCheckIn( $emp, 'SBTOKO-C3D4E5F60718293A', 'dev-baru', '2026-12-11 07:30:00' );
		$devices = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sb_employee_devices", ARRAY_A ) ?: [];
		assert( count( $devices ) === 1, 'Scan sah harus mengikat perangkat.' );
		echo "  [PASS] test_device_binding_sesudah_validasi\n";
	}

	// 7 ────────────────────────────────────────────────────────────────
	private function test_potongan_manual_tidak_lenyap(): void {
		[ $wpdb, $payroll, $employees, $journal, $components ] = $this->freshPayroll();
		$emp = $employees->create( [ 'name' => 'Karyawan Gaji', 'position' => 'Kasir', 'base_salary' => 2000000 ] );
		$comp = $components->createComponent( [ 'code' => 'seragam', 'name' => 'Seragam', 'kind' => 'potongan', 'calc_type' => 'manual' ] );

		$period = $payroll->process( '2026-12', 1 );
		$items  = $payroll->listItems( (int) $period['id'] );
		assert( count( $items ) === 1, 'Satu item gaji harus terbentuk.' );
		$payroll->updateDraftItem( (int) $items[0]['id'], [ 'other_deduction' => 1500000, 'components' => [ $comp => 50000 ] ] );

		// Bruto turun di bawah potongan manual tersimpan: hitung
		// ulang DITOLAK, bukan menolkan potongan diam-diam.
		$employees->update( $emp, [ 'base_salary' => 1000000 ] );
		$this->expectInvalid( fn() => $payroll->process( '2026-12', 1 ), 'Hitung ulang yang menelan potongan manual harus ditolak.' );

		// Master komponen dinonaktifkan: nilai manual tetap dipertahankan.
		$employees->update( $emp, [ 'base_salary' => 2000000 ] );
		$components->deactivateComponent( $comp );
		$period2 = $payroll->process( '2026-12', 1 );
		$items2  = $payroll->listItems( (int) $period2['id'] );
		assert( (int) $items2[0]['total_deductions'] === 1550000, 'Potongan manual 1.500.000 + seragam 50.000 harus dipertahankan. Dapat: ' . $items2[0]['total_deductions'] );
		echo "  [PASS] test_potongan_manual_tidak_lenyap\n";
	}

	// 8 ────────────────────────────────────────────────────────────────
	private function test_jurnal_pembalik_manual(): void {
		[ $wpdb, $payroll, $employees, $journal ] = $this->freshPayroll();
		$j = $journal->post( 'manual_expense', 1, '2026-12-10', [
			[ 'account_code' => '5101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '1101', 'debit' => 0, 'credit' => 100000 ],
		], 'Biaya salah catat', 1 );
		$this->expectInvalid( fn() => $journal->reverseManual( (int) $j['id'], '2026-12-11', '  ', 1 ), 'Koreksi tanpa alasan harus ditolak.' );
		$rev = $journal->reverseManual( (int) $j['id'], '2026-12-11', 'salah nominal', 1 );
		assert( (int) ( $rev['reversal_of'] ?? 0 ) === (int) $j['id'], 'Pembalik harus mereferensikan jurnal asal.' );
		try {
			$journal->reverseManual( (int) $j['id'], '2026-12-11', 'lagi', 1 );
			assert( false, 'Membalik jurnal yang sudah dibalik harus ditolak.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}
		$sale = $journal->post( 'sale', 1, '2026-12-10', [
			[ 'account_code' => '1103', 'debit' => 50000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 50000 ],
		], 'Penjualan', 1 );
		$this->expectInvalid( fn() => $journal->reverseManual( (int) $sale['id'], '2026-12-11', 'koreksi', 1 ), 'Jurnal penjualan tidak boleh dikoreksi manual.' );
		echo "  [PASS] test_jurnal_pembalik_manual\n";
	}

	// 9 ────────────────────────────────────────────────────────────────
	private function test_penautan_akun_divalidasi(): void {
		$wpdb = $this->fresh();
		$employees = new EmployeeRepository( $wpdb );
		$GLOBALS['_mock_users'] = [
			41 => [ 'exists' => false ],
			42 => [ 'roles' => [ 'sb_owner' ] ],
			43 => [ 'roles' => [ 'sb_kasir' ] ],
		];
		$this->expectInvalid( fn() => $employees->create( [ 'name' => 'A', 'position' => 'Kasir', 'user_id' => 41 ] ), 'Akun tidak ada harus ditolak.' );
		$this->expectInvalid( fn() => $employees->create( [ 'name' => 'B', 'position' => 'Kasir', 'user_id' => 42 ] ), 'Akun Owner tidak boleh ditautkan.' );
		$employees->create( [ 'name' => 'C', 'position' => 'Kasir', 'user_id' => 43 ] );
		$this->expectInvalid( fn() => $employees->create( [ 'name' => 'D', 'position' => 'Kasir', 'user_id' => 43 ] ), 'Akun yang sudah tertaut harus ditolak.' );
		echo "  [PASS] test_penautan_akun_divalidasi\n";
	}

	// 10 ───────────────────────────────────────────────────────────────
	private function test_kasbon_dari_bank(): void {
		[ $wpdb, $payroll, $employees, $journal ] = $this->freshPayroll();
		$emp = $employees->create( [ 'name' => 'Karyawan Kasbon', 'position' => 'Kasir', 'base_salary' => 3000000 ] );
		$adv = $payroll->requestCashAdvance( $emp, 200000, '2026-12-11', 'kebutuhan', 9 );
		$payroll->decideCashAdvance( $adv, 'disetujui', 1, 'bank' );
		$bank = $journal->getAccountByCode( '1102' );
		assert( $journal->accountBalance( (int) $bank['id'] ) === -200000, 'Kasbon dari Bank harus mengkredit 1102.' );
		$adv2 = $payroll->requestCashAdvance( $emp, 50000, '2026-12-11', 'lagi', 9 );
		$this->expectInvalid( fn() => $payroll->decideCashAdvance( $adv2, 'disetujui', 1, 'dompet' ), 'Sumber kasbon tak dikenal harus ditolak.' );
		echo "  [PASS] test_kasbon_dari_bank\n";
	}

	// 11 ───────────────────────────────────────────────────────────────
	private function test_gaji_pokok_sendiri_dan_audit(): void {
		$wpdb = $this->fresh();
		$employees = new EmployeeRepository( $wpdb );
		$GLOBALS['_mock_users'] = [
			31 => [ 'roles' => [ 'sb_admin' ] ],
			32 => [ 'roles' => [ 'sb_owner' ] ],
		];
		$admin_emp = $employees->create( [ 'name' => 'Admin Sendiri', 'position' => 'Admin', 'base_salary' => 5000000, 'user_id' => 31 ] );
		$GLOBALS['_mock_current_user_id'] = 31;
		$this->expectInvalid( fn() => $employees->update( $admin_emp, [ 'base_salary' => 9000000 ] ), 'Admin tidak boleh mengubah gaji pokoknya sendiri.' );

		$other = $employees->create( [ 'name' => 'Karyawan Lain', 'position' => 'Kasir', 'base_salary' => 2000000 ] );
		$employees->update( $other, [ 'base_salary' => 2500000 ] );
		$logs = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sb_audit_logs", ARRAY_A ) ?: [];
		$found = false;
		foreach ( $logs as $log ) {
			if ( ( $log['action'] ?? '' ) === 'employee_base_salary_changed' ) {
				$found = true;
			}
		}
		assert( $found, 'Perubahan gaji pokok harus tercatat di audit log.' );
		unset( $GLOBALS['_mock_current_user_id'] );
		echo "  [PASS] test_gaji_pokok_sendiri_dan_audit\n";
	}
}

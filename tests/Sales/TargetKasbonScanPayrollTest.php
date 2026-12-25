<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Sales\Services\SalesTargetService;

/**
 * 0.17.62 — tambahan keputusan user 22 Des 2026: retur tukar boleh
 * beda barang asal nilai sama; kasbon tidak dianjurkan (sembunyi
 * dari Marketing, Ramdan yang aktifkan); Marketing gaji+target
 * tanpa komisi (form target Ramdan, bonus masuk gaji); scan QR
 * absensi oleh kasir; penggajian hanya Ramdan.
 */
class TargetKasbonScanPayrollTest {
	private SaleService $svc;
	private StockService $stock;

	public function run(): void {
		$this->setupData();
		$this->test_return_exchange_different_product_same_value();
		$this->test_kasbon_hidden_until_ramdan_enables();
		$this->test_target_form_progress_and_bonus_payroll();
		$this->test_kasir_scans_qr();
		$this->test_payroll_only_ramdan();
		$this->test_kasir_approve_sementara_and_no_shift();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
	}

	private function loginCaps( array $caps, int $userId = 1 ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
		$GLOBALS['_mock_current_user_id'] = $userId;
	}

	private function roleCaps( string $role ): array {
		return array_keys( array_filter( Roles::get_role_definitions()[ $role ]['caps'] ) );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_users'] = [
			1 => [ 'display_name' => 'Marketing Satu', 'user_login' => 'mkt1', 'roles' => [ Roles::ROLE_MARKETING ] ],
			2 => [ 'display_name' => 'Marketing Dua', 'user_login' => 'mkt2', 'roles' => [ Roles::ROLE_MARKETING ] ],
			3 => [ 'display_name' => 'Ramdan', 'user_login' => 'ramdan', 'roles' => [ Roles::ROLE_OWNER ] ],
		];
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-1', 'name' => 'Pelanggan Uji', 'phone' => '08', 'address' => 'Jl Uji', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-1', 'name' => 'Hollow Uji', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'sell_price_wholesale' => 50000, 'sell_price_project' => 50000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'PIP-1', 'name' => 'Pipa Uji', 'base_unit_id' => 1, 'is_active' => 1,
			'cost_price' => 80000, 'sell_price_retail' => 100000, 'sell_price_wholesale' => 100000, 'sell_price_project' => 100000,
		] );
		$numbering = new NumberingService( $wpdb );
		$this->stock = new StockService( $wpdb );
		$this->svc = new SaleService( $wpdb, $numbering, $this->stock, new JournalService( $wpdb, $numbering ) );
		$this->stock->add_stock( 1, 1, 20.0, 'initial_stock', 'SEED/TK', 1, 40000, 'Stok awal' );
		$this->stock->add_stock( 2, 1, 20.0, 'initial_stock', 'SEED/TK', 1, 80000, 'Stok awal' );
	}

	private function checkoutMarketing( array $over = [] ): int {
		return $this->svc->checkout( array_merge( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 1, 'created_by' => 1,
			'marketing_checkout' => true, 'discount_amount' => 0,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		], $over['data'] ?? [] ), array_merge( [
			'method' => 'tunai', 'amount' => 999999, 'created_by' => 1,
		], $over['payment'] ?? [] ) );
	}

	private function test_return_exchange_different_product_same_value(): void {
		$id = $this->checkoutMarketing(); // 2 x Hollow 50rb = 100rb
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'transfer' ] );
		$item_id = (int) $this->svc->getItems( $id )[0]['id'];
		$hollow_before = (float) $this->stock->get_balance( 1, 1 );
		$pipa_before   = (float) $this->stock->get_balance( 2, 1 );
		// Beda barang, nilai sama: 2 Hollow (100rb) -> 1 Pipa (100rb).
		// 0.17.98: diproses kasir, bukan marketing pemilik penjualan.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ) );
		SalesFrontend::processSaleReturnExchange( [
			'sale_id' => $id,
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ] ],
			'replacement_product_id' => 2, 'replacement_qty' => 1, 'reason' => 'Tukar pipa',
		] );
		assert( (float) $this->stock->get_balance( 1, 1 ) === $hollow_before + 2.0, 'Barang lama kembali ke stok.' );
		assert( (float) $this->stock->get_balance( 2, 1 ) === $pipa_before - 1.0, 'Barang pengganti beda produk keluar stok.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Tukar beda barang: uang tidak kembali.' );
		echo "  [PASS] test_return_exchange_different_product_same_value\n";
	}

	private function test_kasbon_hidden_until_ramdan_enables(): void {
		assert( SettingsRepository::kasbonEnabled() === false, 'Kasbon bawaan mati.' );
		$thrown = null;
		try { $this->checkoutMarketing( [ 'payment' => [ 'method' => 'kasbon', 'amount' => 0 ] ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'Kasbon/tempo tidak diaktifkan' ), 'Kasbon Marketing ditolak selama belum diaktifkan Ramdan.' );
		// Ramdan aktifkan di Pengaturan -> kasbon jalan, tetap tunggu approve.
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 1 ] );
		assert( SettingsRepository::kasbonEnabled() === true, 'Kasbon aktif sesudah Ramdan menyalakan.' );
		$id = $this->checkoutMarketing( [ 'payment' => [ 'method' => 'kasbon', 'amount' => 0 ] ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'draft' && ( $sale['kasbon_approval_status'] ?? '' ) === 'menunggu_ramdan', 'Kasbon aktif tetap menunggu approve Ramdan.' );
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 0 ] );
		echo "  [PASS] test_kasbon_hidden_until_ramdan_enables\n";
	}

	private function test_target_form_progress_and_bonus_payroll(): void {
		global $wpdb;
		$period = date( 'Y-m' );
		// Marketing tidak bisa atur target.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 1 );
		$thrown = null;
		try { DashboardFrontend::processTargetSave( [ 'marketing_user_id' => 1, 'period' => $period, 'target_amount' => 90000, 'bonus_percent' => 50 ] ); }
		catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Marketing tidak mengatur target sendiri.' );
		// Ramdan atur target Marketing 1: capaian bulan ini 100rb > 90rb.
		$this->loginCaps( $this->roleCaps( Roles::ROLE_OWNER ), 3 );
		$progress = DashboardFrontend::processTargetSave( [ 'marketing_user_id' => 1, 'period' => $period, 'target_amount' => 'Rp 90.000', 'bonus_percent' => '50' ] );
		assert( $progress['achieved'] === 100000 && $progress['exceeded'] === true && $progress['excess'] === 10000 && $progress['bonus_due'] === 5000, 'Bonus 50% dari kelebihan 10rb = 5rb (lunas saja). Dapat: ' . json_encode( $progress ) );
		// Marketing 2 tidak ikut capaian Marketing 1.
		$other = ( new SalesTargetService() )->progress( 2, $period );
		assert( $other['achieved'] === 0 && $other['bonus_due'] === 0, 'Progres target per Marketing sendiri.' );
		// Form Ramdan + progres sendiri Marketing tampil di dashboard.
		$html_ramdan = DashboardFrontend::render_sales_target_section( $period );
		assert( str_contains( $html_ramdan, 'Simpan Target' ) && str_contains( $html_ramdan, 'Marketing Satu' ), 'Ramdan melihat form target semua Marketing.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 1 );
		$html_mkt = DashboardFrontend::render_sales_target_section( $period );
		assert( str_contains( $html_mkt, 'Target Saya' ) && ! str_contains( $html_mkt, 'Simpan Target' ) && ! str_contains( $html_mkt, 'Marketing Dua' ), 'Marketing hanya progres sendiri, tanpa form.' );
		// Bonus masuk bruto penggajian karyawan tertaut akun Marketing 1.
		$employees = new EmployeeRepository( $wpdb );
		$emp_id = $employees->create( [ 'name' => 'Marketing Satu', 'position' => 'Marketing', 'base_salary' => 3000000 ] );
		$wpdb->update( $wpdb->prefix . 'sb_employees', [ 'user_id' => 1 ], [ 'id' => $emp_id ] );
		$payroll = new PayrollService( $wpdb, new JournalService( $wpdb, new NumberingService( $wpdb ) ) );
		$preview = $payroll->preview( $period );
		$mine = null;
		foreach ( $preview['items'] as $item ) {
			if ( (int) $item['employee_id'] === $emp_id ) { $mine = $item; }
		}
		assert( $mine !== null && (int) $mine['bonus_amount'] === 5000 && (int) $mine['gross'] === 3005000, 'Bonus target masuk bruto gaji. Dapat: ' . json_encode( $mine ) );
		echo "  [PASS] test_target_form_progress_and_bonus_payroll\n";
	}

	private function test_kasir_scans_qr(): void {
		$defs = Roles::get_role_definitions();
		assert( ! empty( $defs[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::SCAN_EMPLOYEE_QR ] ), 'Kasir memegang cap scan QR.' );
		assert( empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::SCAN_EMPLOYEE_QR ] ), 'Marketing tidak scan QR orang lain.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		assert( ScanFrontend::can_scan_others() === true, 'Kasir bisa scan QR karyawan.' );
		$labels = array_column( DashboardFrontend::tiles_for_current_user(), 'label' );
		assert( in_array( 'Scan QR Karyawan', $labels, true ), 'Tile kasir Scan QR Karyawan.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_OWNER ), 3 );
		assert( ScanFrontend::can_scan_others() === true, 'Ramdan tetap bisa scan QR.' );
		// Kasir scan semua karyawan termasuk Marketing + dirinya.
		global $wpdb;
		$employees = new EmployeeRepository( $wpdb );
		$mkt = $employees->create( [ 'name' => 'Marketing Scan', 'position' => 'Marketing' ] );
		$ksr = $employees->create( [ 'name' => 'Kasir Scan', 'position' => 'Kasir' ] );
		$scan = new ScanService( $wpdb );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		$in_mkt = $scan->adminScanQr( (string) $employees->find( $mkt )['qr_code'], date( 'Y-m-d' ) . ' 07:30:00' );
		$in_ksr = $scan->adminScanQr( (string) $employees->find( $ksr )['qr_code'], date( 'Y-m-d' ) . ' 07:31:00' );
		assert( $in_mkt['action'] === 'check_in' && $in_ksr['action'] === 'check_in', 'Kasir scan Marketing + dirinya sendiri.' );
		echo "  [PASS] test_kasir_scans_qr\n";
	}

	private function test_payroll_only_ramdan(): void {
		$defs = Roles::get_role_definitions();
		foreach ( [ Capabilities::VIEW_PAYROLL, Capabilities::PROCESS_PAYROLL, Capabilities::LOCK_PAYROLL ] as $cap ) {
			assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ $cap ] ), "Ramdan memegang {$cap}." );
			foreach ( [ Roles::ROLE_FINANCE, Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_WAREHOUSE ] as $role ) {
				assert( empty( $defs[ $role ]['caps'][ $cap ] ), "{$role} tidak memegang {$cap} (penggajian hanya Ramdan)." );
			}
		}
		assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_SALES_TARGET ] )
			&& empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::MANAGE_SALES_TARGET ] )
			&& empty( $defs[ Roles::ROLE_ADMIN ]['caps'][ Capabilities::MANAGE_SALES_TARGET ] ), 'Target hanya Ramdan.' );
		echo "  [PASS] test_payroll_only_ramdan\n";
	}
	private function test_kasir_approve_sementara_and_no_shift(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_purchase_orders', [
			'id' => 1, 'doc_number' => 'PO-SB/TK1', 'created_by' => 1,
			'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => date( 'Y-m-d' ),
			'grand_total' => 100000, 'paid_amount' => 0, 'status' => 'draft',
		] );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 1 );
		$thrown = null;
		try { PurchasingFrontend::processPoApprove( [ 'po_id' => 1 ] ); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Marketing tidak approve PO sendiri.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		$res = PurchasingFrontend::processPoApprove( [ 'po_id' => 1 ] );
		assert( str_contains( $res['message'], 'sementara' ), 'Kasir approve PO sementara.' );
		$po = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_purchase_orders WHERE id = %d", 1 ), ARRAY_A );
		assert( $po['status'] === 'disetujui' && (int) $po['approved_by'] === 4, 'PO disetujui kasir tercatat.' );
		$audit = array_filter( (array) ( $wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [] ), static fn( $r ) => ( $r['action'] ?? '' ) === 'po_approve_sementara_kasir' );
		assert( count( $audit ) >= 1, 'Audit approve sementara kasir PO.' );
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 1 ] );
		$id = $this->checkoutMarketing( [ 'payment' => [ 'method' => 'kasbon', 'amount' => 0 ] ] );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_MARKETING ), 1 );
		$thrown = null;
		try { SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] ); } catch ( \Throwable $e ) { $thrown = $e; }
		assert( $thrown !== null, 'Marketing tidak approve kasbon sendiri.' );
		$this->loginCaps( $this->roleCaps( Roles::ROLE_CASHIER ), 4 );
		$res = SalesFrontend::processKasbonApprove( [ 'sale_id' => $id ] );
		assert( str_contains( $res['message'], 'sementara' ) && $this->svc->find( $id )['status'] === 'terbit', 'Kasir approve kasbon sementara.' );
		$audit = array_filter( (array) ( $wpdb->tables[ $wpdb->prefix . 'sb_audit_logs' ] ?? [] ), static fn( $r ) => ( $r['action'] ?? '' ) === 'kasbon_approve_sementara_kasir' );
		assert( count( $audit ) >= 1, 'Audit approve sementara kasir kasbon.' );
		SettingsRepository::update( [ 'sb_kasbon_enabled' => 0 ] );
		SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 100000, 'method' => 'tunai' ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Kasir terima tunai langsung tanpa shift.' );
		echo "  [PASS] test_kasir_approve_sementara_and_no_shift\n";
	}

}

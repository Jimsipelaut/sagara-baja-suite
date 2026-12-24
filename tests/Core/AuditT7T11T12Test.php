<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;

/**
 * AuditT7T11T12Test — perbaikan T7 + T11 + T12 audit logika
 * 8 Des 2026 (0.17.17).
 *
 * T7: penyesuaian stok manual berjurnal selisih seimbang terhadap
 * Persediaan 1104 (lawan 5107 Beban Selisih Stok, Migration_029)
 * senilai qty dasar × HPP rata-rata bergerak berlaku; alasan
 * wajib; stok awal adjust-in masuk GL dan menanam avg_cost;
 * handler hanya pemegang sb_manage_inventory (Gudang/Admin/Owner).
 * T11: segregasi tugas pembelian — cap PO (sb_manage_purchasing),
 * terima barang (sb_receive_goods), bayar hutang supplier
 * (sb_pay_supplier) terpisah di definisi peran + handler.
 * Marketing hanya PO, Gudang hanya GR, Keuangan hanya bayar,
 * Admin/Owner semuanya.
 * T12: kasbon direncanakan saat process() draft, diterapkan
 * (status dipotong/lunas) hanya saat lock(). Draft Januari tanpa
 * kunci tidak menghanguskan potongan Februari; kunci Januari
 * sesudah Februari mengonsumsi kasbon ditolak sampai diproses
 * ulang; penerapan tepat sekali.
 */
class AuditT7T11T12Test {
	private StockService $stock;
	private JournalService $journal;
	private PayrollService $payroll;
	private EmployeeRepository $employees;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->seed( $wpdb );

		$this->journal   = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$this->stock     = new StockService( $wpdb );
		// Skenario memakai periode 2027-01/02: injeksi 'hari ini' sesudahnya (0.17.19 menolak proses/kunci periode masa depan).
		$this->payroll   = new PayrollService( $wpdb, $this->journal, null, static fn(): string => '2027-03-01' );
		$this->employees = new EmployeeRepository( $wpdb );

		// Stok awal produk 1: 100 batang (mutasi seed, bukan adjust).
		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/T7-001', 1, 42000, 'Stok Awal Testing' );

		// T7 — adjust berjurnal + alasan wajib.
		$this->test_adjust_out_berjurnal_selisih();
		$this->test_adjust_in_berjurnal_selisih();
		$this->test_adjust_tanpa_alasan_ditolak();
		$this->test_stok_awal_adjust_in_masuk_gl_dan_tanam_avg();
		$this->test_handler_adjust_cap_salah_ditolak();

		// T11 — segregasi tugas pembelian.
		$this->test_pemetaan_cap_peran_pembelian();
		$this->test_handler_gr_dan_bayar_cap_terpisah();

		// T12 — kasbon saat kunci, bukan draft.
		$this->test_draft_januari_tidak_menghanguskan_februari();
	}

	private function seed( $wpdb ): void {
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [
			'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1,
		] );
		// Produk 1: satu modal/HPP 42000 (0.17.90 cost_price = avg_cost).
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-T7', 'name' => 'Besi Beton 8mm', 'base_unit_id' => 1,
			'cost_price' => 42000, 'avg_cost' => 42000,
			'sell_price_retail' => 50000, 'sell_price_wholesale' => 48000,
			'sell_price_project' => 46000, 'is_active' => 1,
		] );
		// Produk 2: belum pernah dibeli (avg_cost kosong), stok awal
		// dinilai dari cost_price master 30000.
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'BJA-T7B', 'name' => 'Besi Beton 10mm', 'base_unit_id' => 1,
			'cost_price' => 30000, 'avg_cost' => null,
			'sell_price_retail' => 40000, 'sell_price_wholesale' => 38000,
			'sell_price_project' => 36000, 'is_active' => 1,
		] );
	}

	/** Baris jurnal per kode akun: [code => [debit, credit]]. */
	private function lines_by_code( array $journal ): array {
		global $wpdb;
		$out = [];
		foreach ( $journal['lines'] as $line ) {
			$acc = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_accounts WHERE id = %d", (int) $line['account_id'] ),
				ARRAY_A
			);
			$out[ (string) $acc['code'] ] = [ (int) $line['debit'], (int) $line['credit'] ];
		}
		return $out;
	}

	private function assert_journal_balance( array $journal, string $label ): void {
		$debit  = array_sum( array_column( $journal['lines'], 'debit' ) );
		$credit = array_sum( array_column( $journal['lines'], 'credit' ) );
		assert( (int) $debit === (int) $credit && (int) $debit > 0, "{$label}: jurnal harus seimbang dan > 0." );
	}

	// ── T7 ────────────────────────────────────────────────────────────────

	private function test_adjust_out_berjurnal_selisih(): void {
		$result = $this->stock->adjust_stock( 1, 1, 'out', 10.0, 'Rusak karat di gudang', 1 );
		assert( (int) $result['adjustment_value'] === 420000, 'Nilai adjust-out harus 10 × avg 42000 = 420000.' );
		assert( ! empty( $result['journal_id'] ), 'Adjust-out harus menghasilkan jurnal selisih.' );
		assert( $this->stock->get_balance( 1, 1 ) === 90.0, 'Saldo stok harus 90 sesudah adjust-out 10.' );

		$journal = $this->journal->findByRef( 'stock_adjustment', (int) $result['move_id'] );
		assert( $journal !== null, 'Jurnal selisih harus ditemukan lewat ref stock_adjustment.' );
		$this->assert_journal_balance( $journal, 'Adjust-out' );
		$lines = $this->lines_by_code( $journal );
		assert( $lines['5107'] === [ 420000, 0 ], 'Adjust-out: Dr Beban Selisih Stok 5107 sebesar nilai valuasi.' );
		assert( $lines['1104'] === [ 0, 420000 ], 'Adjust-out: Cr Persediaan 1104 sebesar nilai valuasi.' );
		echo "  [PASS] test_adjust_out_berjurnal_selisih\n";
	}

	private function test_adjust_in_berjurnal_selisih(): void {
		$result = $this->stock->adjust_stock( 1, 1, 'in', 5.0, 'Kelebihan hitung opname parsial', 1 );
		assert( (int) $result['adjustment_value'] === 210000, 'Nilai adjust-in harus 5 × avg 42000 = 210000.' );
		assert( $this->stock->get_balance( 1, 1 ) === 95.0, 'Saldo stok harus 95 sesudah adjust-in 5.' );

		$journal = $this->journal->findByRef( 'stock_adjustment', (int) $result['move_id'] );
		assert( $journal !== null, 'Jurnal selisih adjust-in harus ada.' );
		$this->assert_journal_balance( $journal, 'Adjust-in' );
		$lines = $this->lines_by_code( $journal );
		assert( $lines['1104'] === [ 210000, 0 ], 'Adjust-in: Dr Persediaan 1104 sebesar nilai valuasi.' );
		assert( $lines['5107'] === [ 0, 210000 ], 'Adjust-in: Cr Beban Selisih Stok 5107 sebesar nilai valuasi.' );
		echo "  [PASS] test_adjust_in_berjurnal_selisih\n";
	}

	private function test_adjust_tanpa_alasan_ditolak(): void {
		foreach ( [ '', '   ' ] as $reason ) {
			$thrown = null;
			try {
				$this->stock->adjust_stock( 1, 1, 'out', 1.0, $reason, 1 );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = $e;
			}
			assert( $thrown !== null, 'Adjust tanpa alasan harus ditolak service.' );
		}
		assert( $this->stock->get_balance( 1, 1 ) === 95.0, 'Adjust ditolak tidak boleh mengubah saldo stok.' );
		echo "  [PASS] test_adjust_tanpa_alasan_ditolak\n";
	}

	private function test_stok_awal_adjust_in_masuk_gl_dan_tanam_avg(): void {
		global $wpdb;
		$result = $this->stock->adjust_stock( 2, 1, 'in', 20.0, 'Stok awal migrasi data', 1 );
		assert( (int) $result['adjustment_value'] === 600000, 'Stok awal harus dinilai 20 × cost_price 30000 = 600000.' );

		$journal = $this->journal->findByRef( 'stock_adjustment', (int) $result['move_id'] );
		assert( $journal !== null, 'Stok awal adjust-in harus masuk GL (jurnal ada).' );
		$lines = $this->lines_by_code( $journal );
		assert( $lines['1104'] === [ 600000, 0 ], 'Stok awal: Dr Persediaan 1104 600000.' );
		assert( $lines['5107'] === [ 0, 600000 ], 'Stok awal: Cr Beban Selisih Stok 5107 600000.' );

		$product = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_products WHERE id = %d", 2 ),
			ARRAY_A
		);
		assert( (float) ( $product['avg_cost'] ?? 0 ) === 30000.0, 'avg_cost harus tertanam 30000 agar GR pertama merata-rata, bukan menilai ulang penuh.' );
		echo "  [PASS] test_stok_awal_adjust_in_masuk_gl_dan_tanam_avg\n";
	}

	private function login_with_caps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function assert_handler_denied( callable $handler, string $label ): void {
		$thrown = null;
		try {
			$handler();
		} catch ( \SB_Test_Wp_Die_Exception $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, "{$label}: handler harus menolak cap yang salah." );
	}

	private function test_handler_adjust_cap_salah_ditolak(): void {
		// Kasir/Marketing tidak boleh menyesuaikan stok.
		$this->login_with_caps( [ 'sb_view_inventory', 'sb_manage_purchasing' ] );
		$this->assert_handler_denied( static fn () => StockFrontend::handleAdjust(), 'Adjust stok tanpa sb_manage_inventory' );

		$roles = Roles::get_role_definitions();
		foreach ( [ Roles::ROLE_WAREHOUSE, Roles::ROLE_ADMIN, Roles::ROLE_OWNER ] as $role ) {
			assert( ! empty( $roles[ $role ]['caps']['sb_manage_inventory'] ), "{$role} harus memegang sb_manage_inventory." );
		}
		foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_FINANCE ] as $role ) {
			assert( empty( $roles[ $role ]['caps']['sb_manage_inventory'] ), "{$role} TIDAK boleh memegang sb_manage_inventory." );
		}
		echo "  [PASS] test_handler_adjust_cap_salah_ditolak\n";
	}

	// ── T11 ───────────────────────────────────────────────────────────────

	private function test_pemetaan_cap_peran_pembelian(): void {
		$roles = Roles::get_role_definitions();
		$has   = static fn ( string $role, string $cap ): bool => ! empty( $roles[ $role ]['caps'][ $cap ] );

		// Marketing: hanya PO.
		assert( $has( Roles::ROLE_MARKETING, 'sb_manage_purchasing' ), 'Marketing harus bisa buat/setujui PO.' );
		assert( ! $has( Roles::ROLE_MARKETING, 'sb_receive_goods' ), 'Marketing TIDAK boleh menerima barang.' );
		assert( ! $has( Roles::ROLE_MARKETING, 'sb_pay_supplier' ), 'Marketing TIDAK boleh membayar hutang supplier.' );

		// Gudang: terima barang, bukan PO/bayar.
		assert( $has( Roles::ROLE_WAREHOUSE, 'sb_receive_goods' ), 'Gudang harus bisa menerima barang.' );
		assert( ! $has( Roles::ROLE_WAREHOUSE, 'sb_manage_purchasing' ), 'Gudang TIDAK boleh mengelola PO.' );
		assert( ! $has( Roles::ROLE_WAREHOUSE, 'sb_pay_supplier' ), 'Gudang TIDAK boleh membayar hutang supplier.' );

		// Keuangan: bayar hutang, bukan PO/GR.
		assert( $has( Roles::ROLE_FINANCE, 'sb_pay_supplier' ), 'Keuangan harus bisa membayar hutang supplier.' );
		assert( ! $has( Roles::ROLE_FINANCE, 'sb_manage_purchasing' ), 'Keuangan TIDAK boleh mengelola PO.' );
		assert( ! $has( Roles::ROLE_FINANCE, 'sb_receive_goods' ), 'Keuangan TIDAK boleh menerima barang.' );

		// Admin + Owner: semuanya.
		foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_OWNER ] as $role ) {
			foreach ( [ 'sb_manage_purchasing', 'sb_receive_goods', 'sb_pay_supplier' ] as $cap ) {
				assert( $has( $role, $cap ), "{$role} harus memegang {$cap}." );
			}
		}
		echo "  [PASS] test_pemetaan_cap_peran_pembelian\n";
	}

	private function test_handler_gr_dan_bayar_cap_terpisah(): void {
		// Marketing (cap PO saja): GR + bayar ditolak handler.
		$this->login_with_caps( [ 'sb_view_purchasing', 'sb_manage_purchasing' ] );
		$this->assert_handler_denied( static fn () => PurchasingFrontend::handleGoodsReceipt(), 'Marketing terima barang' );
		$this->assert_handler_denied( static fn () => PurchasingFrontend::handleRecordPayment(), 'Marketing bayar supplier' );

		// Gudang (cap GR saja): bayar + buat PO ditolak.
		$this->login_with_caps( [ 'sb_view_purchasing', 'sb_receive_goods' ] );
		$this->assert_handler_denied( static fn () => PurchasingFrontend::handleRecordPayment(), 'Gudang bayar supplier' );
		$this->assert_handler_denied( static fn () => PurchasingFrontend::handlePoSave(), 'Gudang buat PO' );

		// Keuangan (cap bayar saja): buat PO + GR ditolak.
		$this->login_with_caps( [ 'sb_view_purchasing', 'sb_pay_supplier' ] );
		$this->assert_handler_denied( static fn () => PurchasingFrontend::handlePoSave(), 'Keuangan buat PO' );
		$this->assert_handler_denied( static fn () => PurchasingFrontend::handleGoodsReceipt(), 'Keuangan terima barang' );
		echo "  [PASS] test_handler_gr_dan_bayar_cap_terpisah\n";
	}

	// ── T12 ───────────────────────────────────────────────────────────────

	private function test_draft_januari_tidak_menghanguskan_februari(): void {
		$emp     = $this->employees->create( [ 'name' => 'Karyawan T12', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$advance = $this->payroll->requestCashAdvance( $emp, 1000000, '2027-01-05', 'Keperluan mendesak' );
		$this->payroll->decideCashAdvance( $advance, 'disetujui', 1 );

		// Draft Januari: rencana potongan ada, kasbon belum berubah.
		$jan = $this->payroll->process( '2027-01', 1 );
		assert( (int) $jan['items'][0]['cash_advance_deduction'] === 1000000, 'Draft Januari harus merencanakan potongan 1000000.' );
		$row = $this->payroll->findCashAdvance( $advance );
		assert( (string) $row['status'] === 'disetujui', 'Draft Januari: kasbon harus tetap disetujui.' );
		assert( (int) $row['deducted_amount'] === 0, 'Draft Januari: kasbon belum tercatat dipotong.' );

		// Januari tidak jadi dikunci → Februari tetap memotong penuh.
		$feb = $this->payroll->process( '2027-02', 1 );
		assert( (int) $feb['items'][0]['cash_advance_deduction'] === 1000000, 'Februari harus tetap memotong 1000000 (draft Januari tidak menghanguskan).' );
		$row = $this->payroll->findCashAdvance( $advance );
		assert( (string) $row['status'] === 'disetujui', 'Draft Februari: kasbon masih disetujui sebelum kunci.' );

		// Kunci Februari: kasbon lunas tepat sekali.
		$this->payroll->lock( '2027-02', 1 );
		$row = $this->payroll->findCashAdvance( $advance );
		assert( (string) $row['status'] === 'lunas', 'Kunci Februari: kasbon harus lunas.' );
		assert( (int) $row['deducted_amount'] === 1000000, 'Kunci Februari: kasbon tercatat dipotong tepat 1000000.' );
		assert( (string) $row['deducted_period'] === '2027-02', 'Periode potong tercatat Februari.' );

		// Kunci kedua Februari ditolak; kasbon tidak terpotong ganda.
		$thrown = null;
		try {
			$this->payroll->lock( '2027-02', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Kunci kedua periode yang sama harus ditolak.' );

		// Draft Januari lama rencananya sudah dikonsumsi Februari:
		// kunci Januari ditolak sampai diproses ulang.
		$thrown = null;
		try {
			$this->payroll->lock( '2027-01', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Kunci draft Januari yang rencananya sudah dikonsumsi harus ditolak.' );
		$row = $this->payroll->findCashAdvance( $advance );
		assert( (int) $row['deducted_amount'] === 1000000, 'Penolakan kunci tidak boleh memotong kasbon lagi.' );

		// Proses ulang Januari: tidak ada lagi potongan; kunci lolos.
		$jan2 = $this->payroll->process( '2027-01', 1 );
		assert( (int) $jan2['items'][0]['cash_advance_deduction'] === 0, 'Proses ulang Januari: kasbon sudah lunas, potongan 0.' );
		$this->payroll->lock( '2027-01', 1 );
		$row = $this->payroll->findCashAdvance( $advance );
		assert( (string) $row['status'] === 'lunas' && (int) $row['deducted_amount'] === 1000000, 'Kasbon tetap lunas tepat sekali sesudah semua kunci.' );
		echo "  [PASS] test_draft_januari_tidak_menghanguskan_februari\n";
	}
}

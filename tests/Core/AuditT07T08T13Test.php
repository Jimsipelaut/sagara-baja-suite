<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_009_PeriodClose;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;

/**
 * AuditT07T08T13Test — perbaikan balapan T-07/T-08/T-13 audit
 * menyeluruh Naufal (0.17.25). Balapan sesungguhnya butuh dua
 * koneksi MySQL; yang dibuktikan di mock adalah guard/urutan
 * kunci yang menutup jendelanya:
 *
 * T-07: updateDraftItem mengunci baris periode + membaca ulang
 * status di dalam transaksi — periode terkunci menolak edit
 * walau status item masih draft (keadaan sesudah lock() commit
 * di tengah edit).
 * T-08: posting jurnal + penutupan periode membaca period_closes
 * dengan FOR UPDATE (serialisasi), jurnal bertanggal periode
 * tertutup ditolak, penutupan kedua ditolak.
 * T-13: lockBalancesCanonical mengunci pasangan saldo urutan
 * (product_id, warehouse_id) menaik apa pun urutan masukannya.
 */
class AuditT07T08T13Test {
	public function run(): void {
		$this->test_t07_edit_item_periode_terkunci_ditolak();
		$this->test_t08_posting_dan_tutup_mengunci_period_closes();
		$this->test_t13_kunci_saldo_urutan_kanonis();
	}

	private function test_t07_edit_item_periode_terkunci_ditolak(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll = new PayrollService( $wpdb, $journal );

		$wpdb->insert( $wpdb->prefix . 'sb_payroll_periods', [
			'id' => 1, 'period' => '2026-12', 'status' => 'draft',
			'total_gross' => 2000000, 'total_deductions' => 0, 'total_net' => 2000000,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_payroll_items', [
			'id' => 1, 'period_id' => 1, 'employee_id' => 1, 'name' => 'Karyawan Uji',
			'status' => 'draft', 'gross' => 2000000, 'bpjs_amount' => 0, 'pph21_amount' => 0,
			'other_deduction' => 0, 'cash_advance_deduction' => 0,
			'total_deductions' => 0, 'net' => 2000000,
		] );

		// Edit sah saat draft.
		$updated = $payroll->updateDraftItem( 1, [ 'other_deduction' => 50000 ] );
		assert( (int) $updated['other_deduction'] === 50000, 'T-07: edit draft harus jalan' );

		// Simulasikan lock() yang commit di tengah edit: periode
		// terkunci, item belum sempat ditandai (jendela balapan).
		$wpdb->update( $wpdb->prefix . 'sb_payroll_periods', [ 'status' => 'terkunci' ], [ 'id' => 1 ] );
		$thrown = null;
		try {
			$payroll->updateDraftItem( 1, [ 'other_deduction' => 99000 ] );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-07: edit item periode terkunci harus ditolak' );
		$item = $payroll->findItem( 1 );
		assert( (int) $item['other_deduction'] === 50000, 'T-07: nilai item tidak berubah sesudah penolakan' );
		echo "  [PASS] test_t07_edit_item_periode_terkunci_ditolak\n";
	}

	private function test_t08_posting_dan_tutup_mengunci_period_closes(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_009_PeriodClose( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$periods = new PeriodService( $wpdb, $journal, static fn(): string => '2027-04-01' );

		$journal->post( 'sale', 1, '2026-12-10', [
			[ 'account_code' => '1101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 100000 ],
		], 'Penjualan Des', 1 );

		// Posting membaca kunci periode dengan FOR UPDATE.
		$locking = array_filter( $wpdb->queries, static fn( $q ) => str_contains( $q, 'sb_period_closes' ) && str_contains( $q, 'FOR UPDATE' ) );
		assert( $locking !== [], 'T-08: posting jurnal harus membaca period_closes FOR UPDATE' );

		$periods->closePeriod( '2026-12-31', 1 );

		// Jurnal bertanggal periode tertutup ditolak.
		$thrown = null;
		try {
			$journal->post( 'sale', 2, '2026-12-20', [
				[ 'account_code' => '1101', 'debit' => 50000, 'credit' => 0 ],
				[ 'account_code' => '4101', 'debit' => 0, 'credit' => 50000 ],
			], 'Penjualan telat', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-08: jurnal periode tertutup harus ditolak' );

		// Penutupan kedua tanggal sama/lebih awal ditolak.
		$thrown = null;
		try {
			$periods->closePeriod( '2026-12-31', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-08: penutupan kedua harus ditolak' );
		echo "  [PASS] test_t08_posting_dan_tutup_mengunci_period_closes\n";
	}

	private function test_t13_kunci_saldo_urutan_kanonis(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang 1', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 2, 'code' => 'GDG-2', 'name' => 'Gudang 2', 'is_active' => 1 ] );
		foreach ( [ 1, 2 ] as $pid ) {
			$wpdb->insert( $wpdb->prefix . 'sb_products', [
				'id' => $pid, 'sku' => 'BJA-00' . $pid, 'name' => 'Produk ' . $pid, 'base_unit_id' => 1,
				'cost_price' => 10000, 'sell_price_retail' => 15000, 'is_active' => 1,
			] );
		}
		$stock = new StockService( $wpdb );

		$wpdb->queries = [];
		$stock->lockBalancesCanonical( [ [ 2, 2 ], [ 1, 2 ], [ 2, 1 ], [ 1, 1 ], [ 1, 1 ] ] );
		$locks = array_values( array_filter(
			$wpdb->queries,
			static fn( $q ) => str_contains( $q, 'sb_stock_balances' ) && str_contains( $q, 'FOR UPDATE' )
		) );
		assert( count( $locks ) === 4, 'T-13: pasangan duplikat dikunci sekali. Dapat: ' . count( $locks ) );
		$order = array_map( static function ( $q ) {
			preg_match( '/product_id = (\d+) AND warehouse_id = (\d+)/', $q, $m );
			return [ (int) $m[1], (int) $m[2] ];
		}, $locks );
		assert( $order === [ [ 1, 1 ], [ 1, 2 ], [ 2, 1 ], [ 2, 2 ] ], 'T-13: urutan kunci kanonis menaik. Dapat: ' . json_encode( $order ) );
		echo "  [PASS] test_t13_kunci_saldo_urutan_kanonis\n";
	}
}

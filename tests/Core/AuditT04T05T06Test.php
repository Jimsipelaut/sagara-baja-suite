<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_009_PeriodClose;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

/**
 * AuditT04T05T06Test — perbaikan T-04/T-05/T-06 audit menyeluruh
 * Naufal (0.17.24).
 *
 * T-04: pengedit terakhir draft PO dicatat (updated_by,
 * Migration_034); approve menolak penyetuju = pembuat ATAU
 * pengedit terakhir.
 * T-05: laba rugi periode yang sudah ditutup menampilkan hasil
 * periode itu (jurnal period_close dikecualikan), neraca tetap
 * benar.
 * T-06: reverseManual hanya untuk jurnal manual_expense; jurnal
 * bersubledger (GR/pembayaran supplier/payroll/kasbon/setor
 * hutang titipan) ditolak agar GL dan subledger tidak berpisah.
 */
class AuditT04T05T06Test {
	public function run(): void {
		$this->test_t04_pengedit_terakhir_tidak_bisa_menyetujui();
		$this->test_t05_laba_rugi_periode_tertutup_tidak_nol();
		$this->test_t06_pembalik_manual_hanya_biaya_manual();
	}

	private function seedPo( $wpdb ): PurchaseOrderService {
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [ 'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1,
			'cost_price' => 40000, 'sell_price_retail' => 50000, 'is_active' => 1,
		] );
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
	}

	private function poData( array $extra = [] ): array {
		return $extra + [
			'supplier_id'     => 1,
			'warehouse_id'    => 1,
			'po_date'         => date( 'Y-m-d' ),
			'expected_date'   => date( 'Y-m-d', strtotime( '+7 days' ) ),
			'discount_amount' => 0,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	private function test_t04_pengedit_terakhir_tidak_bisa_menyetujui(): void {
		global $wpdb;
		$svc = $this->seedPo( $wpdb );

		// Pembuat user 7, pengedit terakhir user 8.
		$id = $svc->createDraft( $this->poData( [ 'created_by' => 7 ] ) );
		$svc->updateDraft( $id, $this->poData( [ 'updated_by' => 8 ] ) );
		$po = $svc->find( $id );
		assert( (int) ( $po['updated_by'] ?? 0 ) === 8, 'T-04: updated_by pengedit terakhir harus tercatat' );

		// Pengedit terakhir menyetujui → ditolak (dulu lolos karena
		// hanya created_by yang dibandingkan).
		$thrown = null;
		try {
			$svc->approve( $id, 8 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-04: pengedit terakhir menyetujui PO harus ditolak' );
		assert( str_contains( $thrown->getMessage(), 'pengedit terakhir' ), 'T-04: pesan menyebut pengedit terakhir' );
		assert( $svc->find( $id )['status'] === 'draft', 'T-04: PO tetap draft sesudah penolakan' );

		// Pembuat tetap ditolak; orang ketiga boleh.
		$thrown = null;
		try {
			$svc->approve( $id, 7 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T-04: pembuat menyetujui PO sendiri tetap ditolak' );
		$svc->approve( $id, 9 );
		assert( $svc->find( $id )['status'] === 'disetujui', 'T-04: penyetuju ketiga boleh menyetujui' );
		echo "  [PASS] test_t04_pengedit_terakhir_tidak_bisa_menyetujui\n";
	}

	private function test_t05_laba_rugi_periode_tertutup_tidak_nol(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_009_PeriodClose( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$numbering = new NumberingService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$periods   = new PeriodService( $wpdb, $journal, static fn(): string => '2027-04-01' );
		$reports   = new ReportService( $wpdb, $journal, $periods );

		// Pendapatan 1.000.000, beban 400.000 pada Des 2026.
		$journal->post( 'sale', 1, '2026-12-10', [
			[ 'account_code' => '1101', 'debit' => 1000000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 1000000 ],
		], 'Penjualan Des', 1 );
		$journal->post( 'manual_expense', 1, '2026-12-11', [
			[ 'account_code' => '5101', 'debit' => 400000, 'credit' => 0 ],
			[ 'account_code' => '1101', 'debit' => 0, 'credit' => 400000 ],
		], 'Beban Des', 1 );

		$before = $reports->incomeStatement( '2026-12-01', '2026-12-31' );
		assert( $before['net_profit'] === 600000, 'T-05: laba sebelum tutup 600.000. Dapat: ' . $before['net_profit'] );

		$periods->closePeriod( '2026-12-31', 1 );

		$after = $reports->incomeStatement( '2026-12-01', '2026-12-31' );
		assert( $after['total_revenue'] === 1000000, 'T-05: pendapatan periode tertutup tetap 1.000.000. Dapat: ' . $after['total_revenue'] );
		assert( $after['total_expense'] === 400000, 'T-05: beban periode tertutup tetap 400.000. Dapat: ' . $after['total_expense'] );
		assert( $after['net_profit'] === 600000, 'T-05: laba periode tertutup tidak nol. Dapat: ' . $after['net_profit'] );

		// Neraca tetap balance dan laba sudah di ekuitas.
		$bs = $reports->balanceSheet( '2026-12-31' );
		assert( $bs['total_assets'] === $bs['total_liabilities'] + $bs['total_equity'], 'T-05: neraca sesudah tutup tetap balance' );
		echo "  [PASS] test_t05_laba_rugi_periode_tertutup_tidak_nol\n";
	}

	private function test_t06_pembalik_manual_hanya_biaya_manual(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );

		// Jurnal bersubledger tidak boleh dibalik manual.
		foreach ( [ 'supplier_payment', 'goods_receipt', 'payroll', 'cash_advance', 'payable_payment' ] as $i => $ref ) {
			$j = $journal->post( $ref, $i + 1, '2026-12-10', [
				[ 'account_code' => '5101', 'debit' => 100000, 'credit' => 0 ],
				[ 'account_code' => '1101', 'debit' => 0, 'credit' => 100000 ],
			], 'Jurnal ' . $ref, 1 );
			$thrown = null;
			try {
				$journal->reverseManual( (int) $j['id'], '2026-12-11', 'koreksi', 1 );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = $e;
			}
			assert( $thrown !== null, "T-06: jurnal {$ref} tidak boleh dibalik manual" );
			assert( str_contains( $thrown->getMessage(), 'dokumen sumbernya' ), "T-06: pesan {$ref} mengarahkan ke dokumen sumber" );
		}

		// Biaya operasional manual tetap bisa dibalik.
		$j = $journal->post( 'manual_expense', 99, '2026-12-10', [
			[ 'account_code' => '5101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '1101', 'debit' => 0, 'credit' => 100000 ],
		], 'Biaya salah catat', 1 );
		$rev = $journal->reverseManual( (int) $j['id'], '2026-12-11', 'salah nominal', 1 );
		assert( (int) ( $rev['reversal_of'] ?? 0 ) === (int) $j['id'], 'T-06: pembalik biaya manual tetap jalan' );
		echo "  [PASS] test_t06_pembalik_manual_hanya_biaya_manual\n";
	}
}

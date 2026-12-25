<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\ReceivablesAgingService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * 0.17.47 — Bug uji menyeluruh staging 18 Des 2026 (B1, B2, B7).
 *
 * - B1: kasbon ber-uang-muka — uang muka uang nyata tunai (paid_amount
 *   naik, jurnal Kas, piutang sisa), janji kasbon hanya sisanya.
 * - B2: kantong pembayaran asal (transfer/QRIS → Bank, tunai →
 *   Kas) tetap terdeteksi suggestedRefundMethod, tetapi sejak
 *   aturan T1 retur penjualan lunas hanya tukar barang — uang
 *   TIDAK keluar dari Kas/Bank walau pembayaran asal transfer.
 * - B7: laba rugi — HPP sekali; beban operasional di luar HPP dan
 *   laba bersih = laba kotor − beban operasional.
 */
class BugStagingB1B2B7Test {
	private SaleService $svc;
	private SaleReturnService $returns;
	private JournalService $journal;
	private ShiftService $shifts;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'cost_price' => 40000, 'sell_price_retail' => 50000,
			'is_active' => 1, 'status' => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$numbering     = new NumberingService( $wpdb );
		$stock         = new StockService( $wpdb );
		$this->journal = new JournalService( $wpdb, $numbering );
		$this->shifts  = new ShiftService( $wpdb );
		$this->svc     = new SaleService( $wpdb, $numbering, $stock, $this->journal, $this->shifts );
		$this->returns = new SaleReturnService( $wpdb, $numbering, $stock, $this->svc, $this->journal );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );

		$this->test_b1_kasbon_uang_muka();
		echo "  [PASS] test_b1_kasbon_uang_muka\n";
		$this->test_b2_refund_mengikuti_pembayaran_asal();
		echo "  [PASS] test_b2_refund_mengikuti_pembayaran_asal\n";
		$this->test_b7_laba_rugi_hpp_sekali( $wpdb, $numbering );
		echo "  [PASS] test_b7_laba_rugi_hpp_sekali\n";
	}

	private function base_data(): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	/** B1: kasbon Rp100.000 uang muka Rp40.000 → piutang sisa Rp60.000. */
	private function test_b1_kasbon_uang_muka(): void {
		global $wpdb;
		// Audit sisa T1: kasbon ber-uang-muka langsung hanya Owner.
		$GLOBALS['_mock_caps'] = [ 'sb_manage_cost_price' => true ];
		$shift_id = $this->shifts->open( 1, 1, 500000 );
		$data     = $this->base_data();
		$data['shift_id']     = $shift_id;
		$data['pos_checkout'] = true;

		$id = $this->svc->checkout( $data, [
			'method' => 'kasbon', 'amount' => 40000, 'created_by' => 1,
			'idempotency_key' => 'b1-checkout-1',
		] );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['paid_amount'] === 40000, 'B1: uang muka harus menambah paid_amount. Dapat: ' . $sale['paid_amount'] . '.' );
		assert( $sale['status'] === 'terbit', 'B1: kasbon ber-uang-muka tetap terbit (belum lunas).' );

		$by_method = [];
		foreach ( $this->svc->getPayments( $id ) as $p ) {
			$by_method[ $p['method'] ] = ( $by_method[ $p['method'] ] ?? 0 ) + (int) $p['amount'];
		}
		assert( ( $by_method['tunai'] ?? 0 ) === 40000, 'B1: uang muka tercatat tunai Rp40.000.' );
		assert( ( $by_method['kasbon'] ?? 0 ) === 60000, 'B1: janji kasbon hanya sisa Rp60.000.' );

		$aging = ( new ReceivablesAgingService( $wpdb ) )->getAging( date( 'Y-m-d' ) );
		$found = null;
		foreach ( $aging['rows'] ?? $aging as $row ) {
			if ( is_array( $row ) && (int) ( $row['sale_id'] ?? $row['id'] ?? 0 ) === $id ) {
				$found = $row;
			}
		}
		if ( $found !== null ) {
			$outstanding = (int) ( $found['outstanding'] ?? $found['sisa'] ?? $found['amount'] ?? -1 );
			assert( $outstanding === 60000, 'B1: umur piutang sisa Rp60.000. Dapat: ' . $outstanding . '.' );
		}

		// Jurnal pembayaran uang muka: Kas (1101) debit Rp40.000.
		$kas_debit = 0;
		foreach ( $wpdb->tables[ $wpdb->prefix . 'sb_journal_lines' ] ?? [] as $line ) {
			$account = $this->journal->getAccountByCode( '1101' );
			if ( (int) $line['account_id'] === (int) $account['id'] ) {
				$kas_debit += (int) $line['debit'];
			}
		}
		assert( $kas_debit === 40000, 'B1: uang muka masuk jurnal Kas Rp40.000. Dapat: ' . $kas_debit . '.' );

		// Uang muka menutup total ditolak (bukan kasbon).
		$threw = false;
		try {
			$this->svc->checkout( $data, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		} catch ( \InvalidArgumentException $e ) {
			$threw = true;
		}
		assert( $threw, 'B1: kasbon uang muka = total harus ditolak, arahkan ke Tunai.' );
		$GLOBALS['_mock_caps'] = [];
	}

	/** B2/T1: lunas transfer → refund tunai ditolak, tukar saja, Bank/Kas utuh. */
	private function test_b2_refund_mengikuti_pembayaran_asal(): void {
		$id = $this->svc->createDraft( $this->base_data() );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'transfer', 'amount' => 100000, 'created_by' => 1 ] );
		$item_id = (int) $this->svc->getItems( $id )[0]['id'];
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );

		// Jalur refund lama atas penjualan lunas harus ditolak.
		$thrown = null;
		try {
			$this->returns->create( [
				'sale_id' => $id, 'return_date' => $today, 'created_by' => 1,
				'reason' => 'Uji B2',
				'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
			] );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'uang tidak kembali' ), 'B2/T1: refund penjualan lunas transfer harus ditolak.' );

		$return_id = $this->returns->createExchange( [
			'sale_id'      => $id,
			'return_date'  => $today,
			'created_by'   => 1,
			'reason'       => 'Uji B2 tukar',
			'items'        => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		] );
		$retur = $this->returns->find( $return_id );
		assert( (int) $retur['total_amount'] === 50000, 'B2: nilai tukar Rp50.000.' );
		assert( (int) $retur['refund_cash_amount'] === 0 && (int) $retur['refund_receivable_amount'] === 0, 'B2/T1: tidak ada refund/piutang pada tukar.' );
		assert( $this->journal->findByRef( 'sale_return', $return_id ) === null, 'B2/T1: tidak ada jurnal refund penjualan.' );

		// Jurnal HPP tukar tidak boleh menyentuh Kas 1101 / Bank 1102.
		$bank = $this->journal->getAccountByCode( '1102' );
		$kas  = $this->journal->getAccountByCode( '1101' );
		foreach ( [ 'sale_return_cogs', 'sale_exchange_cogs' ] as $ref ) {
			$journal = $this->journal->findByRef( $ref, $return_id );
			assert( $journal !== null, "B2: jurnal {$ref} ada." );
			foreach ( $journal['lines'] as $line ) {
				assert( (int) $line['account_id'] !== (int) $bank['id'] && (int) $line['account_id'] !== (int) $kas['id'], 'B2/T1: uang tidak keluar Bank/Kas.' );
			}
		}
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas' && (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'B2/T1: penjualan lunas utuh sesudah tukar.' );

		// Penentu kantong asal tetap: QRIS → transfer, tunai terbesar → tunai.
		assert( SaleReturnService::suggestedRefundMethod( [ [ 'method' => 'qris', 'amount' => 10 ] ] ) === 'transfer', 'B2: QRIS → Bank.' );
		assert( SaleReturnService::suggestedRefundMethod( [
			[ 'method' => 'tunai', 'amount' => 70000 ],
			[ 'method' => 'transfer', 'amount' => 30000 ],
			[ 'method' => 'kasbon', 'amount' => 999999 ],
		] ) === 'tunai', 'B2: kantong tunai terbesar menang, kasbon diabaikan.' );
	}

	/** B7: HPP sekali — bersih = kotor − beban operasional. */
	private function test_b7_laba_rugi_hpp_sekali( $wpdb, NumberingService $numbering ): void {
		$reports = new ReportService( $wpdb, $this->journal, new PeriodService( $wpdb, $this->journal ) );
		$is      = $reports->incomeStatement( '2000-01-01', '2100-01-01' );
		assert( isset( $is['operating_expenses'], $is['total_operating_expense'] ), 'B7: beban operasional tersedia.' );
		foreach ( $is['operating_expenses'] as $e ) {
			assert( (string) $e['account']['code'] !== '5101', 'B7: HPP tidak muncul lagi di beban operasional.' );
		}
		assert(
			$is['total_expense'] === $is['total_cogs'] + $is['total_operating_expense'],
			'B7: total beban = HPP + beban operasional.'
		);
		assert(
			$is['net_profit'] === $is['gross_profit'] - $is['total_operating_expense'],
			'B7: laba bersih = laba kotor − beban operasional (HPP sekali).'
		);
	}
}

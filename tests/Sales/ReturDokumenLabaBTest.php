<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Sales\Services\CashierDailyRecapService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\ReturnDocumentItems;
use SagaraBaja\Modules\Sales\Services\SaleReturnPrintService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Kelompok B audit retur: dokumen/laporan.
 * T4 nota retur pengganti + label tukar; T5 SJ pengganti + cetak
 * ulang qty bersih + sisa 0 karena retur; T6 nota/invoice cetak
 * ulang qty bersih konsisten subtotal; T7 laba harian kasir
 * retur tukar (HPP + konversi + label tukar selesai); S9 laba
 * grade pengganti beda grade; S10 pengakuan retur tanggal retur
 * di jurnal/laba per barang/rekap; replacement_json toleran
 * lama + snapshot fallback master.
 */
class ReturDokumenLabaBTest {
	private SaleService $svc;
	private StockService $stock;
	private SaleReturnService $returns;
	private DeliveryNoteService $notes;
	private ReportService $reports;

	public function run(): void {
		$this->setupData();
		$this->test_parse_replacement_toleran_snapshot_fallback();
		$main = $this->test_t4_t5_t6_t7_s9_s10_skenario_utama();
		$this->test_label_hanya_tukar_selesai_dan_refund_rekap( $main );
		$this->test_konversi_satuan_pengganti_dan_penjualan();
		$this->test_diskon_invoice_bersih_refund_dan_tukar();
		$this->test_sisa_nol_karena_retur_dan_diretur_penuh();
		$this->test_ui_sj_memuat_pengganti_dan_label_retur();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		echo "  [PASS] ReturDokumenLabaBTest\n";
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_caps'] = array_fill_keys( [
			Capabilities::PROCESS_SALE, Capabilities::CREATE_SALES, Capabilities::ACCESS_POS,
			Capabilities::EDIT_POS_PRICE, Capabilities::MANAGE_COST_PRICE, Capabilities::CREATE_SALE_RETURN,
		], true );
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_current_user_id'] = 1;
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 2, 'code' => 'IKT', 'name' => 'Ikat' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-1', 'name' => 'Pelanggan Uji', 'phone' => '08', 'address' => 'Jl Uji', 'is_active' => 1, 'credit_limit' => 0 ] );
		$products = [
			[ 1, 'HLO-A', 'Hollow A', 1.0, 40000, 50000 ],
			[ 2, 'HLO-B', 'Hollow B', 2.0, 30000, 50000 ],
			[ 3, 'PLT-C', 'Plat C', null, 10000, 25000 ],
			[ 5, 'KCL-E', 'Kecil E', null, 1000, 2000 ],
			[ 6, 'HLO-F', 'Hollow F', 1.0, 30000, 45000 ],
		];
		foreach ( $products as [ $id, $sku, $name, $grade, $cost, $retail ] ) {
			$wpdb->insert( $wpdb->prefix . 'sb_products', [
				'id' => $id, 'sku' => $sku, 'name' => $name, 'thickness_mm' => $grade,
				'base_unit_id' => 1, 'category_id' => 0, 'is_active' => 1,
				'cost_price' => $cost, 'sell_price_retail' => $retail,
				'sell_price_wholesale' => $retail, 'sell_price_project' => $retail,
			] );
		}
		$numbering = new NumberingService( $wpdb );
		$this->stock = new StockService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$this->svc = new SaleService( $wpdb, $numbering, $this->stock, $journal );
		$this->returns = new SaleReturnService( $wpdb, $numbering, $this->stock, $this->svc, $journal );
		$this->notes = new DeliveryNoteService( $wpdb, $numbering );
		$this->reports = new ReportService( $wpdb, $journal, new PeriodService( $wpdb, $journal ) );
		foreach ( [ 1 => 40000, 2 => 30000, 3 => 10000, 5 => 1000, 6 => 30000 ] as $pid => $cost ) {
			$this->stock->add_stock( $pid, 1, 500.0, 'initial_stock', 'SEED/B' . $pid, 1, $cost, 'Stok awal' );
		}
		( new UnitConversionService( $wpdb ) )->register_conversion( 2, 1, 25.0, 5 );
		( new UnitConversionService( $wpdb ) )->register_conversion( 2, 1, 25.0, 1 );
	}

	private function today(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
	}

	private function ago( int $days ): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )
			->modify( '-' . $days . ' days' )->format( 'Y-m-d' );
	}

	/** Samakan tanggal jurnal penjualan/pembayaran/HPP dengan tanggal fixture. */
	private function backdateJournals( int $sale_id, string $date ): void {
		global $wpdb;
		$payment_ids = array_map( static fn( $p ) => (int) $p['id'], $this->svc->getPayments( $sale_id ) );
		foreach ( $wpdb->tables[ $wpdb->prefix . 'sb_journals' ] ?? [] as $jid => $j ) {
			$ref = (string) ( $j['ref_type'] ?? '' );
			$ref_id = (int) ( $j['ref_id'] ?? 0 );
			if ( ( in_array( $ref, [ 'sale', 'sale_cogs' ], true ) && $ref_id === $sale_id )
				|| ( $ref === 'sale_payment' && in_array( $ref_id, $payment_ids, true ) ) ) {
				$wpdb->tables[ $wpdb->prefix . 'sb_journals' ][ $jid ]['journal_date'] = $date;
			}
		}
	}

	/** Penjualan lunas tunai; tanggal bayar disamakan tanggal jual. */
	private function lunas( string $date, array $items, int $discount = 0, string $type = 'resmi' ): int {
		global $wpdb;
		$total = -$discount;
		foreach ( $items as $item ) {
			$total += (int) round( $item['qty'] * $item['unit_price'] ) - (int) ( $item['discount_amount'] ?? 0 );
		}
		$id = $this->svc->checkout( [
			'invoice_type' => $type, 'sale_date' => $date, 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 1, 'created_by' => 1,
			'discount_amount' => $discount, 'items' => $items,
		], [ 'method' => 'tunai', 'amount' => $total, 'created_by' => 1 ] );
		foreach ( $this->svc->getPayments( $id ) as $p ) {
			$wpdb->update( $wpdb->prefix . 'sb_payments', [ 'payment_date' => $date . ' 10:00:00' ], [ 'id' => (int) $p['id'] ] );
		}
		$this->backdateJournals( $id, $date );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Fixture penjualan harus lunas.' );
		return $id;
	}

	/**
	 * Penjualan lama belum lunas, stok sudah keluar (jalur
	 * piutang-saja): terbit, bayar sebagian, stok dilepas.
	 */
	private function piutang( string $date, array $items, int $paid, int $discount = 0 ): int {
		global $wpdb;
		$id = $this->svc->createDraft( [
			'invoice_type' => 'resmi', 'sale_date' => $date, 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 1, 'created_by' => 1,
			'discount_amount' => $discount, 'items' => $items,
		] );
		$this->svc->publish( $id );
		if ( $paid > 0 ) {
			$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => $paid, 'created_by' => 1 ] );
		}
		$this->svc->releaseStock( $id, 1 );
		foreach ( $this->svc->getPayments( $id ) as $p ) {
			$wpdb->update( $wpdb->prefix . 'sb_payments', [ 'payment_date' => $date . ' 10:00:00' ], [ 'id' => (int) $p['id'] ] );
		}
		$this->backdateJournals( $id, $date );
		assert( $this->svc->find( $id )['status'] === 'terbit', 'Fixture piutang harus terbit belum lunas.' );
		return $id;
	}

	private function item( int $pid, float $qty, int $price, int $unit = 1 ): array {
		return [ 'product_id' => $pid, 'unit_id' => $unit, 'qty' => $qty, 'unit_price' => $price, 'discount_amount' => 0 ];
	}

	private function profitRow( string $from, string $to, $grade, int $pid ): ?array {
		foreach ( $this->reports->productProfit( $from, $to, $grade ) as $row ) {
			if ( (int) $row['product_id'] === $pid ) {
				return $row;
			}
		}
		return null;
	}

	private function test_parse_replacement_toleran_snapshot_fallback(): void {
		global $wpdb;
		// Objek tunggal + kunci alias lama, tanpa line_total.
		$single = ReturnDocumentItems::parseReplacements( '{"id":2,"quantity":3,"unit":1,"price":50000}' );
		assert( count( $single ) === 1 && $single[0]['line_total'] === 150000, 'Parse objek tunggal alias harus jalan.' );
		// Terbunkus + tanpa unit_price.
		$wrapped = ReturnDocumentItems::parseReplacements( [ 'replacements' => [ [ 'product_id' => 2, 'jumlah' => 2, 'nilai' => 100000 ] ] ] );
		assert( $wrapped[0]['unit_price'] === 50000, 'unit_price diturunkan dari nilai/qty.' );
		assert( ReturnDocumentItems::parseReplacements( 'bukan json' ) === [], 'JSON rusak = kosong, bukan error.' );
		assert( ReturnDocumentItems::parseReplacements( null ) === [], 'Null = kosong.' );
		// Snapshot menang atas master; field kosong fallback master.
		$enriched = ReturnDocumentItems::enrichReplacements( ReturnDocumentItems::parseReplacements( [
			[ 'product_id' => 2, 'qty' => 1, 'unit_id' => 1, 'unit_price' => 50000, 'line_total' => 50000,
			  'product_name' => 'Nama Snapshot Lama', 'thickness_mm' => 9.9 ],
			[ 'product_id' => 1, 'qty' => 1, 'unit_id' => 1, 'unit_price' => 50000, 'line_total' => 50000 ],
		] ), $wpdb );
		assert( $enriched[0]['product_name'] === 'Nama Snapshot Lama' && $enriched[0]['product_thickness_mm'] === 9.9, 'Snapshot nama/grade tidak ditimpa master.' );
		assert( $enriched[0]['unit_name'] === 'Batang', 'Satuan kosong fallback master satuan.' );
		assert( $enriched[1]['product_name'] === 'Hollow A' && $enriched[1]['product_thickness_mm'] === 1.0, 'Data lama tanpa snapshot fallback master barang.' );
		// Label penyelesaian.
		assert( str_contains( ReturnDocumentItems::settlementLabel( [ 'return_type' => 'tukar', 'total_amount' => 100000, 'refund_receivable_amount' => 0, 'refund_cash_amount' => 0 ] ), 'Tukar barang (uang tidak kembali)' ), 'Label tukar benar.' );
		$mixed = ReturnDocumentItems::settlementLabel( [ 'return_type' => 'refund', 'total_amount' => 100000, 'refund_receivable_amount' => 40000, 'refund_cash_amount' => 60000, 'refund_method' => 'transfer' ] );
		assert( str_contains( $mixed, 'Kurangi piutang' ) && str_contains( $mixed, 'Refund Transfer' ), 'Label refund campuran menyebut keduanya.' );
		echo "  [PASS] test_parse_replacement_toleran_snapshot_fallback\n";
	}

	/** @return array{sale_id:int,return_id:int} */
	private function test_t4_t5_t6_t7_s9_s10_skenario_utama(): array {
		global $wpdb;
		$sale_day = $this->ago( 5 );
		$today = $this->today();
		$sale_id = $this->lunas( $sale_day, [ $this->item( 1, 5, 50000 ) ] );
		$sj = $this->notes->findActiveBySale( $sale_id ) ?? $this->notes->create( $sale_id, [], 1 );
		$item_id = (int) $this->svc->getItems( $sale_id )[0]['id'];
		$return_id = $this->returns->createExchange( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Salah grade',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 2, 'qty' => 2, 'unit_id' => 1 ] ],
		] );
		$retur = $this->returns->find( $return_id );
		$sale = $this->svc->find( $sale_id );

		// T4: nota retur memuat pengganti nama/qty/satuan/nilai + label tukar.
		$html = ( new SaleReturnPrintService() )->render(
			$retur, $sale, $this->returns->getItems( $return_id ),
			[ 'store_name' => 'Sagara Baja' ], null, 'Kasir',
			ReturnDocumentItems::replacementsForReturn( $retur, $wpdb ), $wpdb
		);
		foreach ( [ 'Barang Pengganti', 'Hollow B', '2 Batang', 'Rp 50.000', 'Total Pengganti', 'Rp 100.000', 'Tukar Barang (uang tidak kembali)' ] as $needle ) {
			assert( str_contains( $html, $needle ), "T4 nota retur harus memuat '{$needle}'." );
		}
		assert( ! str_contains( $html, 'Kurangi piutang' ) && ! str_contains( $html, 'nilai retur Rp 0' ), 'T4 nota tukar bukan kurangi piutang / Rp0.' );

		// T5: sisa asal 0 tetapi pengganti bisa SJ.
		$summary = $this->notes->deliveryStatusSummary( $sale_id );
		assert( array_sum( $summary['remaining'] ) === 0.0 && $summary['replacement_remaining_total'] === 2.0 && $summary['remaining_total'] === 2.0, 'T5 sisa pengganti 2 walau sisa asal 0.' );
		assert( $summary['zero_due_to_return'] === false && $summary['all_shipped'] === false, 'T5 belum semua terkirim selama pengganti belum SJ.' );
		$sj_repl = $this->notes->create( $sale_id, [
			'items' => [],
			'replacement_items' => [ [ 'product_id' => 2, 'unit_id' => 1, 'qty' => 2 ] ],
		], 1 );
		$repl_lines = $this->notes->getItems( (int) $sj_repl['id'] );
		assert( count( $repl_lines ) === 1 && (int) $repl_lines[0]['sale_item_id'] === 0 && (int) $repl_lines[0]['product_id'] === 2, 'T5 SJ pengganti baris sale_item_id 0 produk pengganti.' );
		$thrown = null;
		try {
			$this->notes->create( $sale_id, [ 'items' => [], 'replacement_items' => [ [ 'product_id' => 2, 'unit_id' => 1, 'qty' => 1 ] ] ], 1 );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'T5 SJ pengganti kedua melebihi hak kirim harus ditolak.' );
		// Cetak ulang SJ asal qty bersih 3 + penanda; SJ pengganti berpenanda.
		$old_items = $this->notes->printItems( $sj );
		assert( (float) $old_items[0]['qty'] === 3.0 && str_contains( (string) $old_items[0]['return_marker'], 'qty bersih sesudah retur 2' ), 'T5 cetak ulang SJ asal qty bersih 3.' );
		$sj_html = ( new DeliveryNotePrintService() )->render( $sj, $sale, $old_items, [ 'store_name' => 'Sagara Baja' ], null, 'Kasir', $wpdb );
		assert( str_contains( $sj_html, '3 Batang' ) && str_contains( $sj_html, 'qty bersih' ), 'T5 HTML SJ qty bersih + penanda.' );
		$new_items = $this->notes->printItems( $sj_repl );
		assert( str_contains( (string) $new_items[0]['return_marker'], 'barang pengganti retur tukar' ), 'T5 SJ pengganti berpenanda.' );

		// T6: invoice cetak ulang qty bersih + pengganti, konsisten.
		$returns = ReturnDocumentItems::returnsForSale( $wpdb, $sale_id );
		[ $net_sale, $net_items ] = ReturnDocumentItems::netInvoice( $sale, $this->svc->getItems( $sale_id ), $returns );
		$line_sum = array_sum( array_map( static fn( $i ) => (int) $i['line_total'], $net_items ) );
		assert( (float) $net_items[0]['qty'] === 3.0 && (int) $net_items[0]['line_total'] === 150000, 'T6 baris asal bersih 3 / Rp150rb.' );
		assert( (int) $net_items[1]['product_id'] === 2 && (float) $net_items[1]['qty'] === 2.0 && (int) $net_items[1]['line_total'] === 100000, 'T6 baris pengganti tampil.' );
		assert( $line_sum === (int) $net_sale['subtotal'] && (int) $net_sale['subtotal'] - (int) $net_sale['discount_amount'] === (int) $net_sale['grand_total'], 'T6 baris konsisten subtotal/grand.' );
		$inv_html = ( new PdfInvoiceService() )->render( $sale, $this->svc->getItems( $sale_id ), $this->svc->getPayments( $sale_id ), [ 'store_name' => 'Sagara Baja' ], null, 'Kasir', $returns );
		assert( str_contains( $inv_html, 'qty bersih' ) && str_contains( $inv_html, 'barang pengganti retur tukar' ) && str_contains( $inv_html, 'Hollow B' ), 'T6 HTML invoice penanda retur/pengganti.' );

		// S10 jurnal: retur diakui tanggal retur (hari ini, S3).
		$st = $this->reports->incomeStatement( $today, $today );
		assert( $st['total_revenue'] === 0 && $st['total_cogs'] === -20000, 'S10 jurnal tukar hari ini: revenue 0, HPP bersih -20rb (pengganti 60rb - kembali 80rb). Dapat rev ' . $st['total_revenue'] . ' cogs ' . $st['total_cogs'] );

		// T7/S10 rekap kasir.
		$recap = new CashierDailyRecapService( $wpdb );
		$r_sale = $recap->dailyRecap( $sale_day );
		assert( $r_sale['revenue'] === 250000 && $r_sale['cogs'] === 200000 && $r_sale['gross_profit'] === 50000 && $r_sale['returns_count'] === 0, 'T7 rekap hari lunas utuh.' );
		$r_today = $recap->dailyRecap( $today );
		assert( $r_today['returns_count'] === 1 && $r_today['return_revenue_adjustment'] === 0 && $r_today['return_cogs_adjustment'] === -20000 && $r_today['return_profit_adjustment'] === 20000, 'T7 rekap tanggal retur: HPP tukar -20rb, laba +20rb.' );
		assert( $r_today['revenue'] === 0 && $r_today['cogs'] === -20000 && $r_today['gross_profit'] === 20000, 'T7 laba harian tanggal retur mencerminkan tukar.' );

		// S9/S10 laba per barang + grade.
		$a_sale = $this->profitRow( $sale_day, $sale_day, null, 1 );
		assert( $a_sale !== null && $a_sale['qty'] === 5.0 && $a_sale['revenue'] === 250000 && $a_sale['cogs'] === 200000, 'S10 laba barang hari jual utuh. Dapat ' . var_export( $a_sale, true ) );
		assert( $this->profitRow( $sale_day, $sale_day, null, 2 ) === null, 'S10 pengganti belum diakui hari jual.' );
		$a_today = $this->profitRow( $today, $today, null, 1 );
		$b_today = $this->profitRow( $today, $today, null, 2 );
		assert( $a_today !== null && $a_today['qty'] === -2.0 && $a_today['revenue'] === -100000 && $a_today['cogs'] === -80000, 'S10 pengurang retur tanggal retur.' );
		assert( $b_today !== null && $b_today['qty'] === 2.0 && $b_today['revenue'] === 100000 && $b_today['cogs'] === 60000, 'S10 pengganti tanggal retur.' );
		assert( $this->profitRow( $today, $today, '2.0', 2 ) !== null && $this->profitRow( $today, $today, '2.0', 1 ) === null, 'S9 filter grade pengganti beda grade ikut grade-nya.' );
		assert( $this->profitRow( $today, $today, '1.0', 1 ) !== null && $this->profitRow( $today, $today, '1.0', 2 ) === null, 'S9 filter grade asal tidak menarik pengganti beda grade.' );
		echo "  [PASS] test_t4_t5_t6_t7_s9_s10_skenario_utama\n";
		return [ 'sale_id' => $sale_id, 'return_id' => $return_id ];
	}

	private function test_label_hanya_tukar_selesai_dan_refund_rekap( array $main ): void {
		global $wpdb;
		$today = $this->today();
		$sale_day = $this->ago( 5 );
		$recap = new CashierDailyRecapService( $wpdb );
		$before = $recap->dailyRecap( $today );
		// Retur piutang-saja + tukar batal pada hari yang sama tidak
		// menambah label tukar. Penjualan lama 3x50rb, terbayar
		// 100rb, piutang 50rb; retur 1 mengurangi piutang 50rb
		// sehingga dokumen menjadi lunas (grand 100rb = paid).
		$sale_id = $this->piutang( $sale_day, [ $this->item( 1, 3, 50000 ) ], 100000 );
		$item_id = (int) $this->svc->getItems( $sale_id )[0]['id'];
		$refund_id = $this->returns->create( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Refund piutang',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
		] );
		$refund = $this->returns->find( $refund_id );
		assert( (int) $refund['refund_receivable_amount'] === 50000 && (int) $refund['refund_cash_amount'] === 0, 'T1: retur piutang-saja, uang tidak keluar.' );
		$sale = $this->svc->find( $sale_id );
		assert( $sale['status'] === 'lunas' && (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Sesudah piutang habis dokumen lunas.' );
		$void_id = $this->returns->createExchange( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Batal',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 2, 'qty' => 1, 'unit_id' => 1 ] ],
		] );
		$this->returns->void( $void_id, 'Salah catat', 1, true );
		$after = $recap->dailyRecap( $today );
		assert( $after['returns_count'] === $before['returns_count'], 'T7 label hanya tukar selesai (refund piutang + tukar batal tidak dihitung). Dapat ' . $after['returns_count'] );
		// Delta penyesuaian: refund piutang laba -10rb
		// (revenue -50rb, HPP kembali -40rb).
		assert( $after['return_profit_adjustment'] - $before['return_profit_adjustment'] === -10000, 'S10 rekap refund piutang tanggal retur mengurangi laba 10rb.' );
		assert( $after['return_revenue_adjustment'] - $before['return_revenue_adjustment'] === -50000, 'S10 rekap refund piutang revenue -50rb tanggal retur.' );
		// Hari jual: hanya penjualan utama lunas yang diakui
		// revenue-nya; penjualan piutang belum pelunasan uang.
		$r_sale = $recap->dailyRecap( $sale_day );
		assert( $r_sale['revenue'] === 250000, 'S10 revenue hari lunas penjualan utama saja. Dapat ' . $r_sale['revenue'] );
		echo "  [PASS] test_label_hanya_tukar_selesai_dan_refund_rekap\n";
	}

	private function test_konversi_satuan_pengganti_dan_penjualan(): void {
		global $wpdb;
		$today = $this->today();
		$recap = new CashierDailyRecapService( $wpdb );
		$before = $recap->dailyRecap( $today );
		// Pengganti 1 ikat Kecil E (25 batang × modal 1rb = HPP 25rb)
		// menukar 1 Hollow A (HPP kembali 40rb) senilai 50rb.
		$sale_id = $this->lunas( $this->ago( 5 ), [ $this->item( 1, 1, 50000 ) ] );
		$item_id = (int) $this->svc->getItems( $sale_id )[0]['id'];
		$this->returns->createExchange( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Tukar ikat',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 5, 'qty' => 1, 'unit_id' => 2 ] ],
		] );
		$after = $recap->dailyRecap( $today );
		assert( $after['return_cogs_adjustment'] - $before['return_cogs_adjustment'] === -15000, 'T7 HPP pengganti ikat dikonversi 25× (delta -15rb).' );
		$e_today = $this->profitRow( $today, $today, null, 5 );
		assert( $e_today !== null && $e_today['qty'] === 25.0 && $e_today['cogs'] === 25000, 'S10 laba barang pengganti qty dasar hasil konversi.' );
		// Penjualan satuan ikat kemarin: HPP rekap hari lunas dikonversi.
		$yesterday = $this->ago( 1 );
		$this->lunas( $yesterday, [ $this->item( 5, 1, 50000, 2 ) ] );
		$r_y = $recap->dailyRecap( $yesterday );
		assert( $r_y['revenue'] === 50000 && $r_y['cogs'] === 25000 && $r_y['gross_profit'] === 25000, 'T7 HPP penjualan ikat dikonversi ke batang.' );
		echo "  [PASS] test_konversi_satuan_pengganti_dan_penjualan\n";
	}

	private function test_diskon_invoice_bersih_refund_dan_tukar(): void {
		global $wpdb;
		$today = $this->today();
		// Retur piutang-saja sebagian berdiskon header: grand 90rb,
		// terbayar 45rb, piutang 45rb; retur 1 bersih 45rb
		// menghabiskan piutang.
		$sale_id = $this->piutang( $this->ago( 5 ), [ $this->item( 1, 2, 50000 ) ], 45000, 10000 );
		$item_id = (int) $this->svc->getItems( $sale_id )[0]['id'];
		$this->returns->create( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Refund piutang',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
		] );
		[ $net_sale, $net_items ] = ReturnDocumentItems::netInvoice(
			$this->svc->find( $sale_id ), $this->svc->getItems( $sale_id ),
			ReturnDocumentItems::returnsForSale( $wpdb, $sale_id )
		);
		assert( (float) $net_items[0]['qty'] === 1.0 && (int) $net_sale['subtotal'] === 50000 && (int) $net_sale['discount_amount'] === 5000 && (int) $net_sale['grand_total'] === 45000, 'T6 refund piutang berdiskon: baris/subtotal/diskon/grand konsisten.' );
		// Tukar berdiskon header: pengganti senilai bersih 45rb.
		$sale2 = $this->lunas( $this->ago( 5 ), [ $this->item( 1, 2, 50000 ) ], 10000 );
		$item2 = (int) $this->svc->getItems( $sale2 )[0]['id'];
		$this->returns->createExchange( [
			'sale_id' => $sale2, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Tukar',
			'items' => [ [ 'sale_item_id' => $item2, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 6, 'qty' => 1, 'unit_id' => 1 ] ],
		] );
		[ $net_sale2, $net_items2 ] = ReturnDocumentItems::netInvoice(
			$this->svc->find( $sale2 ), $this->svc->getItems( $sale2 ),
			ReturnDocumentItems::returnsForSale( $wpdb, $sale2 )
		);
		$sum2 = array_sum( array_map( static fn( $i ) => (int) $i['line_total'], $net_items2 ) );
		assert( $sum2 === 95000 && (int) $net_sale2['subtotal'] === 95000 && (int) $net_sale2['discount_amount'] === 5000 && (int) $net_sale2['grand_total'] === 90000, 'T6 tukar berdiskon: jatah diskon bagian ditukar keluar dari diskon cetakan, grand tetap.' );
		echo "  [PASS] test_diskon_invoice_bersih_refund_dan_tukar\n";
	}

	private function test_sisa_nol_karena_retur_dan_diretur_penuh(): void {
		global $wpdb;
		$today = $this->today();
		$sale_day = $this->ago( 5 );
		$recap = new CashierDailyRecapService( $wpdb );
		$before = $recap->dailyRecap( $today );
		// Diretur penuh piutang-saja tanpa SJ: penjualan lama
		// 2x25rb belum terbayar, stok sudah keluar; sisa 0 karena
		// retur, bukan terkirim.
		$sale_id = $this->piutang( $sale_day, [ $this->item( 3, 2, 25000 ) ], 0 );
		foreach ( $this->notes->listActiveBySale( $sale_id ) as $note ) {
			$this->notes->void( (int) $note['id'], 'Belum kirim', 1 );
		}
		$item_id = (int) $this->svc->getItems( $sale_id )[0]['id'];
		$this->returns->create( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1, 'reason' => 'Batal semua',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ] ],
		] );
		assert( $this->svc->find( $sale_id )['status'] === 'diretur', 'Fixture diretur penuh.' );
		$summary = $this->notes->deliveryStatusSummary( $sale_id );
		assert( $summary['remaining_total'] === 0.0 && $summary['zero_due_to_return'] === true && $summary['all_shipped'] === false, 'T5 sisa 0 karena retur bukan otomatis terkirim.' );
		$c_sale = $this->profitRow( $sale_day, $sale_day, null, 3 );
		$c_today = $this->profitRow( $today, $today, null, 3 );
		assert( $c_sale !== null && $c_sale['qty'] === 2.0 && $c_sale['revenue'] === 50000, 'S10 penjualan diretur penuh tetap diakui hari jual.' );
		assert( $c_today !== null && $c_today['qty'] === -2.0 && $c_today['revenue'] === -50000 && $c_today['cogs'] === -20000, 'S10 refund piutang penuh diakui tanggal retur.' );
		$after = $recap->dailyRecap( $today );
		assert( $after['revenue'] - $before['revenue'] === -50000 && $after['cogs'] - $before['cogs'] === -20000 && $after['gross_profit'] - $before['gross_profit'] === -30000, 'S10 delta rekap refund piutang penuh tanggal retur.' );
		echo "  [PASS] test_sisa_nol_karena_retur_dan_diretur_penuh\n";
	}

	private function test_ui_sj_memuat_pengganti_dan_label_retur(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( [
			'modules/sales/Admin/SalesAdmin.php',
			'modules/sales/Frontend/SalesFrontend.php',
			'modules/sales/Frontend/CashierWorkspaceFrontend.php',
		] as $file ) {
			$src = (string) file_get_contents( $root . '/' . $file );
			assert( str_contains( $src, 'replacement_items' ), "T5 form SJ {$file} memuat barang pengganti." );
			assert( str_contains( $src, 'sudah diretur, bukan terkirim' ), "T5 UI {$file} sisa 0 karena retur berlabel benar." );
			assert( str_contains( $src, 'deliveryStatusSummary' ), "T5 UI {$file} memakai ringkasan sisa kirim." );
		}
		$admin = (string) file_get_contents( $root . '/modules/sales/Admin/SalesAdmin.php' );
		assert( str_contains( $admin, 'settlementLabel' ), 'T4 daftar wp-admin label penyelesaian dari helper.' );
		echo "  [PASS] test_ui_sj_memuat_pengganti_dan_label_retur\n";
	}
}

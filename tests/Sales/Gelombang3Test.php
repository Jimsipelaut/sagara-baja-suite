<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleReturnPrintService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Gelombang 3 (0.17.11) — Retur / nota kredit (S10).
 *
 * Aturan yang dibuktikan di sini (dimigrasikan ke T1/S3: penjualan
 * lunas hanya tukar barang, uang tidak kembali; retur piutang-saja
 * hanya penjualan lama stok-sudah-keluar yang belum lunas):
 * - Tukar sebagian item baik → stok asal kembali, pengganti keluar,
 *   HPP dibalik (Dr 1104 / Cr 5101) + HPP pengganti; penjualan
 *   lunas utuh, tanpa jurnal refund Kas/Bank.
 * - Kondisi rusak → stok asal TIDAK kembali dan HPP asal tidak
 *   dibalik; pengganti tetap keluar senilai retur.
 * - Penjualan lama belum lunas (stok sudah keluar) → retur
 *   mengurangi piutang 1103 (Dr 4101 / Cr 1103) tanpa uang keluar,
 *   walau pembayaran asal transfer.
 * - Qty retur kumulatif per baris tidak boleh melebihi qty terjual.
 * - Tukar penuh → penjualan tetap 'lunas' utuh dan tidak bisa
 *   di-void; void retur tukar memulihkan stok/jurnal dua arah.
 * - Retur atas penjualan batal/draft ditolak; kunci idempotensi
 *   mencegah retur ganda; cetakan nota retur memuat nomor, kondisi,
 *   jumlah, label tukar, dan blok tanda tangan.
 */
class Gelombang3Test {
	private SaleService $svc;
	private SaleReturnService $returns;
	private SaleReturnPrintService $print;
	private StockService $stock;
	private JournalService $journal;
	private NumberingService $numbering;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [
			'id'   => 1,
			'code' => 'BTM',
			'name' => 'Batang',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id'        => 1,
			'code'      => 'PLG-0001',
			'name'      => 'Pelanggan Uji',
			'phone'     => '081200000001',
			'address'   => 'Jl. Uji No. 1',
			'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'cost_price'   => 40000,
			'sell_price_retail' => 50000,
			'is_active'    => 1,
			'status'       => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 2,
			'sku'          => 'BJA-002',
			'name'         => 'Besi Beton Polos 10mm',
			'base_unit_id' => 1,
			'cost_price'   => 60000,
			'sell_price_retail' => 70000,
			'is_active'    => 1,
			'status'       => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->svc       = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );
		$this->returns   = new SaleReturnService( $wpdb, $this->numbering, $this->stock, $this->svc, $this->journal );
		$this->print     = new SaleReturnPrintService();

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );
		$this->stock->add_stock( 2, 1, 100.0, 'initial_stock', 'SEED/002', 1, 60000, 'Stok Awal Testing' );

		$this->test_retur_sebagian_baik_stok_kembali_dan_jurnal();
		$this->test_retur_rusak_tidak_kembali_ke_stok();
		$this->test_retur_lunas_tukar_uang_tidak_keluar();
		$this->test_retur_piutang_transfer_tanpa_uang_keluar();
		$this->test_retur_piutang_kasbon_tanpa_uang_keluar();
		$this->test_retur_bayar_sebagian_campur_piutang_dan_refund();
		$this->test_qty_melebihi_terjual_ditolak();
		$this->test_retur_kedua_kumulatif_ditolak();
		$this->test_retur_penuh_tukar_status_lunas();
		$this->test_retur_penjualan_batal_dan_draft_ditolak();
		$this->test_void_retur_memulihkan_semua();
		$this->test_idempotensi_kunci_sama();
		$this->test_cetak_nota_retur();
		$this->test_retur_nilai_proporsional_diskon_baris();
	}

	/** Penjualan 2 × Rp50.000 = Rp100.000, terbit. */
	private function sale_100k(): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		// 0.17.91 (gabungan): barang keluar hanya sesudah kasir
		// menerima lunas penuh (tunai) — kasbon tidak lagi.
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		return $id;
	}

	private function first_item_id( int $sale_id ): int {
		$items = $this->svc->getItems( $sale_id );
		return (int) $items[0]['id'];
	}

	private function today(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
	}

	private function retur_data( int $sale_id, array $items, string $method = 'tunai', ?string $idem = null ): array {
		$data = [
			'sale_id'       => $sale_id,
			'return_date'   => $this->today(),
			'created_by'    => 1,
			'refund_method' => $method,
			'reason'        => 'Barang cacat',
			'items'         => $items,
		];
		if ( $idem !== null ) {
			$data['idempotency_key'] = $idem;
		}
		return $data;
	}

	/** Retur tukar T1: pengganti produk 1 @Rp50.000 sebanyak $repl_qty. */
	private function tukar_data( int $sale_id, array $items, float $repl_qty, ?string $idem = null ): array {
		$data = $this->retur_data( $sale_id, $items, 'tunai', $idem );
		unset( $data['refund_method'] );
		$data['replacements'] = [ [ 'product_id' => 1, 'qty' => $repl_qty ] ];
		return $data;
	}

	private function lineFor( array $journal, string $code ): ?array {
		$account = $this->journal->getAccountByCode( $code );
		foreach ( $journal['lines'] as $line ) {
			if ( (int) $line['account_id'] === (int) $account['id'] ) {
				return $line;
			}
		}
		return null;
	}

	private function returns_count( ?int $sale_id = null ): int {
		if ( $sale_id === null ) {
			global $wpdb;
			return count( $wpdb->tables[ $wpdb->prefix . 'sb_sale_returns' ] );
		}
		return count( $this->returns->listBySale( $sale_id ) );
	}

	/** 1) Tukar sebagian item baik → stok asal kembali, pengganti keluar, jurnal HPP dua arah. */
	private function test_retur_sebagian_baik_stok_kembali_dan_jurnal(): void {
		$id = $this->sale_100k();
		assert( $this->stock->get_balance( 1, 1 ) === 98.0, 'Stok harus 98 setelah penjualan 2 batang.' );
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 1 ) );
		$retur = $this->returns->find( $rid );
		assert( str_starts_with( (string) $retur['doc_number'], 'RT-SB/' ), "Nomor retur harus berawalan RT-SB/. Dapat: {$retur['doc_number']}." );
		assert( $retur['status'] === 'selesai', "Retur baru harus 'selesai'. Dapat: {$retur['status']}." );
		assert( (int) $retur['total_amount'] === 50000, 'Nilai retur 1 batang harus 50000.' );
		assert( (int) $retur['refund_receivable_amount'] === 0, 'Tukar tidak mengurangi piutang.' );
		assert( (int) $retur['refund_cash_amount'] === 0, 'T1: refund tunai harus 0, uang tidak kembali.' );
		assert( (int) $retur['cogs_amount'] === 40000, 'HPP retur 1 batang baik harus 40000 (avg cost).' );
		// Stok neto tetap 98: asal kembali +1, pengganti keluar -1.
		assert( $this->stock->get_balance( 1, 1 ) === 98.0, 'Stok neto 98 sesudah tukar 1 dengan 1.' );
		global $wpdb;
		$moves = array_values( array_filter(
			$wpdb->tables[ $wpdb->prefix . 'sb_stock_moves' ] ?? [],
			static fn( $m ) => ( $m['ref_id'] ?? '' ) === $retur['doc_number']
		) );
		$by_type = [];
		foreach ( $moves as $m ) {
			$by_type[ $m['ref_type'] ] = ( $by_type[ $m['ref_type'] ] ?? 0.0 ) + (float) $m['qty_change'];
		}
		assert( ( $by_type['sale_return'] ?? 0.0 ) === 1.0, 'Kartu stok: retur masuk +1.' );
		assert( ( $by_type['sale_exchange'] ?? 0.0 ) === -1.0, 'Kartu stok: pengganti keluar -1.' );

		assert( $this->journal->findByRef( 'sale_return', $rid ) === null, 'T1: tidak ada jurnal refund penjualan/Kas.' );
		$cogs = $this->journal->findByRef( 'sale_return_cogs', $rid );
		assert( $cogs !== null, 'Retur item baik harus membuat jurnal balik HPP.' );
		$dr_cogs = $this->lineFor( $cogs, '1104' );
		$cr_cogs = $this->lineFor( $cogs, '5101' );
		assert( $dr_cogs !== null && (int) $dr_cogs['debit'] === 40000, 'Jurnal balik HPP harus Dr Persediaan 1104 sebesar 40000.' );
		assert( $cr_cogs !== null && (int) $cr_cogs['credit'] === 40000, 'Jurnal balik HPP harus Cr HPP 5101 sebesar 40000.' );
		$repl_cogs = $this->journal->findByRef( 'sale_exchange_cogs', $rid );
		assert( $repl_cogs !== null && (int) $this->lineFor( $repl_cogs, '5101' )['debit'] === 40000, 'Jurnal HPP pengganti Dr 5101 40000.' );
		assert( (int) $this->lineFor( $repl_cogs, '1104' )['credit'] === 40000, 'Jurnal HPP pengganti Cr 1104 40000.' );

		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Penjualan ditukar sebagian harus tetap 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Grand/paid asal utuh 100000 sesudah tukar.' );
		echo "  [PASS] test_retur_sebagian_baik_stok_kembali_dan_jurnal\n";
	}

	/** 2) Kondisi rusak → stok asal TIDAK kembali, HPP asal tidak dibalik, pengganti keluar. */
	private function test_retur_rusak_tidak_kembali_ke_stok(): void {
		$stock_before = $this->stock->get_balance( 1, 1 );
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		assert( $stock_after_sale === $stock_before - 2.0, 'Stok harus berkurang 2 setelah penjualan.' );
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'rusak' ],
		], 1 ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['total_amount'] === 50000, 'Nilai retur rusak tetap 50000.' );
		assert( (int) $retur['cogs_amount'] === 0, 'Item rusak tidak boleh membalik HPP (cogs_amount harus 0).' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale - 1.0, 'Stok turun 1: rusak tidak masuk, pengganti keluar.' );
		assert( $this->journal->findByRef( 'sale_return', $rid ) === null, 'T1: tidak ada jurnal refund.' );
		assert( $this->journal->findByRef( 'sale_return_cogs', $rid ) === null, 'Retur rusak TIDAK boleh membuat jurnal balik HPP.' );
		assert( $this->journal->findByRef( 'sale_exchange_cogs', $rid ) !== null, 'HPP pengganti tetap dijurnal.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 100000, 'Grand total asal utuh walau barang rusak ditukar.' );
		echo "  [PASS] test_retur_rusak_tidak_kembali_ke_stok\n";
	}

	/** 3) Penjualan lunas: refund tunai ditolak, tukar jalan, Kas utuh. */
	private function test_retur_lunas_tukar_uang_tidak_keluar(): void {
		$id = $this->sale_100k();
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sebelum diretur.' );
		$thrown = null;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
			], 'tunai' ) );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'uang tidak kembali' ), 'T1: refund tunai penjualan lunas harus ditolak.' );
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 1 ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['refund_receivable_amount'] === 0, 'Penjualan lunas tidak punya piutang untuk dikurangi.' );
		assert( (int) $retur['refund_cash_amount'] === 0, 'Refund tunai harus 0.' );
		assert( $this->journal->findByRef( 'sale_return', $rid ) === null, 'Tidak ada jurnal Cr Kas 1101.' );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Penjualan ditukar sebagian harus tetap 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Grand total dan paid asal utuh 100000.' );
		echo "  [PASS] test_retur_lunas_tukar_uang_tidak_keluar\n";
	}

	/** 4) Penjualan lama belum lunas (stok keluar, bayar transfer sebagian) → piutang-saja. */
	private function test_retur_piutang_transfer_tanpa_uang_keluar(): void {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'transfer', 'amount' => 40000, 'created_by' => 1 ] );
		// Penjualan lama: stok sudah keluar walau piutang tersisa.
		$this->svc->releaseStock( $id, 1 );
		$stock_before = $this->stock->get_balance( 1, 1 );
		$rid = $this->returns->create( $this->retur_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 'transfer' ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['refund_receivable_amount'] === 50000, 'Retur mengurangi piutang 50000.' );
		assert( (int) $retur['refund_cash_amount'] === 0, 'Uang tidak keluar walau pembayaran asal transfer.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before + 1.0, 'Barang baik kembali ke stok.' );
		$j = $this->journal->findByRef( 'sale_return', $rid );
		assert( $j !== null, 'Jurnal retur piutang ada.' );
		assert( (int) $this->lineFor( $j, '4101' )['debit'] === 50000, 'Jurnal Dr 4101 50000.' );
		assert( (int) $this->lineFor( $j, '1103' )['credit'] === 50000, 'Jurnal Cr Piutang 1103 50000.' );
		assert( $this->lineFor( $j, '1102' ) === null && $this->lineFor( $j, '1101' ) === null, 'Jurnal tidak menyentuh Bank 1102/Kas 1101.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 50000 && (int) $sale['paid_amount'] === 40000 && $sale['status'] === 'terbit', 'Sisa grand 50000, paid 40000, terbit.' );
		echo "  [PASS] test_retur_piutang_transfer_tanpa_uang_keluar\n";
	}

	/** 5) Retur atas piutang kasbon ditolak — barang belum keluar. */
	private function test_retur_piutang_kasbon_tanpa_uang_keluar(): void {
		$stock_before = $this->stock->get_balance( 1, 1 );
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'kasbon', 'amount' => 100000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'terbit' && (int) $sale['paid_amount'] === 0, 'Kasbon penuh harus tetap terbit dengan paid 0.' );
		assert( ! empty( $sale['stock_pending'] ), 'Kasbon tidak mengeluarkan stok (masih antrean kasir).' );
		$thrown = null;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 2, 'condition' => 'baik' ],
			] ) );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'belum keluar stok' ), 'Retur atas piutang kasbon (barang belum keluar) harus ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before, 'Stok harus tetap — tidak ada yang keluar/dikembalikan.' );
		$this->svc->void( $id, 'Kasbon batal', 1 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Void nota kasbon harus membatalkan penjualan.' );
		echo "  [PASS] test_retur_piutang_kasbon_tanpa_uang_keluar\n";
	}

	/** 6) Bayar sebagian tidak mengeluarkan stok; sesudah lunas hanya tukar. */
	private function test_retur_bayar_sebagian_campur_piutang_dan_refund(): void {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 60000, 'created_by' => 1 ] );
		assert( ! empty( $this->svc->find( $id )['stock_pending'] ), 'Bayar sebagian belum mengeluarkan stok.' );
		$thrown = null;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
			], 'tunai' ) );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Retur sebelum lunas (stok belum keluar) harus ditolak.' );
		// Lunasi sisa, barang keluar; refund ditolak, tukar jalan.
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 40000, 'created_by' => 1 ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sesudah sisa dibayar.' );
		$thrown = null;
		try {
			$this->returns->create( $this->retur_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
			], 'tunai' ) );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'uang tidak kembali' ), 'T1: refund sesudah lunas ditolak.' );
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 1 ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['refund_receivable_amount'] === 0 && (int) $retur['refund_cash_amount'] === 0, 'Tukar: piutang/refund 0.' );
		assert( $this->journal->findByRef( 'sale_return', $rid ) === null, 'Tidak ada jurnal Cr Kas.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Grand total dan paid asal utuh 100000.' );
		assert( $sale['status'] === 'lunas', "Penjualan harus 'lunas' setelah tukar. Dapat: {$sale['status']}." );
		echo "  [PASS] test_retur_bayar_sebagian_campur_piutang_dan_refund\n";
	}

	/** 7) Qty retur melebihi qty terjual ditolak tanpa sisa. */
	private function test_qty_melebihi_terjual_ditolak(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$before_returns = $this->returns_count();
		$thrown = false;
		try {
			$this->returns->createExchange( $this->tukar_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 3, 'condition' => 'baik' ],
			], 3 ) );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur 3 batang atas penjualan 2 batang harus ditolak.' );
		assert( $this->returns_count() === $before_returns, 'Retur yang ditolak tidak boleh meninggalkan dokumen.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Retur yang ditolak tidak boleh mengubah stok.' );
		assert( (int) $this->svc->find( $id )['grand_total'] === 100000, 'Retur yang ditolak tidak boleh mengubah total penjualan.' );
		assert( Transaction::depth( $GLOBALS['wpdb'] ) === 0, 'Kedalaman transaksi harus kembali 0 setelah penolakan.' );
		echo "  [PASS] test_qty_melebihi_terjual_ditolak\n";
	}

	/** 8) Tukar kedua kumulatif: 1 + 1 diterima (pas 2 terjual), tukar ke-3 ditolak. */
	private function test_retur_kedua_kumulatif_ditolak(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$item_id = $this->first_item_id( $id );
		$this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
		], 1 ) );
		$this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
		], 1 ) );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok neto tetap: 2 kembali, 2 pengganti keluar.' );
		$thrown = false;
		try {
			$this->returns->createExchange( $this->tukar_data( $id, [
				[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
			], 1 ) );
		} catch ( \Throwable $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Tukar ketiga (kumulatif 3 atas terjual 2) harus ditolak.' );
		assert( $this->returns_count( $id ) === 2, 'Hanya 2 retur yang boleh tercatat untuk penjualan ini.' );
		echo "  [PASS] test_retur_kedua_kumulatif_ditolak\n";
	}

	/** 9) Tukar penuh → penjualan tetap lunas utuh; void penjualan ditolak. */
	private function test_retur_penuh_tukar_status_lunas(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 2, 'condition' => 'baik' ],
		], 2 ) );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Tukar penuh harus tetap 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Grand/paid asal utuh 100000.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok neto tetap sesudah tukar penuh 2 dengan 2.' );
		$thrown = false;
		try {
			$this->svc->void( $id, 'Batal saja', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = str_contains( $e->getMessage(), 'lunas' ) || str_contains( $e->getMessage(), 'nota retur' );
		}
		assert( $thrown, 'Void penjualan lunas ber-retur tukar harus ditolak.' );
		echo "  [PASS] test_retur_penuh_tukar_status_lunas\n";
	}

	/** 10) Retur atas penjualan batal dan draft ditolak. */
	private function test_retur_penjualan_batal_dan_draft_ditolak(): void {
		$draft_id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$thrown = false;
		try {
			$this->returns->createExchange( $this->tukar_data( $draft_id, [
				[ 'sale_item_id' => $this->first_item_id( $draft_id ), 'qty' => 1, 'condition' => 'baik' ],
			], 1 ) );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur atas draft harus ditolak.' );

		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->void( $id, 'Pelanggan batal', 1 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Penjualan harus batal setelah void.' );
		$thrown = false;
		try {
			$this->returns->createExchange( $this->tukar_data( $id, [
				[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
			], 1 ) );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Retur atas penjualan batal harus ditolak.' );
		assert( $this->returns_count( $id ) === 0 && $this->returns_count( $draft_id ) === 0, 'Tidak boleh ada retur tercatat dari penolakan ini.' );
		echo "  [PASS] test_retur_penjualan_batal_dan_draft_ditolak\n";
	}

	/** 11) Void retur tukar → stok dan jurnal HPP dua arah pulih. */
	private function test_void_retur_memulihkan_semua(): void {
		$id = $this->sale_100k();
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 1 ) );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok neto tetap sesudah tukar 1 dengan 1.' );
		$this->returns->void( $rid, 'Retur salah catat', 1 );
		$retur = $this->returns->find( $rid );
		assert( $retur['status'] === 'batal', "Retur yang di-void harus 'batal'. Dapat: {$retur['status']}." );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok kembali seperti setelah penjualan, setelah void retur.' );
		global $wpdb;
		$void_moves = array_values( array_filter(
			$wpdb->tables[ $wpdb->prefix . 'sb_stock_moves' ] ?? [],
			static fn( $m ) => str_contains( (string) ( $m['ref_id'] ?? '' ), '/VOID' )
		) );
		$by_type = [];
		foreach ( $void_moves as $m ) {
			$by_type[ $m['ref_type'] ] = ( $by_type[ $m['ref_type'] ] ?? 0.0 ) + (float) $m['qty_change'];
		}
		assert( ( $by_type['sale_return_void'] ?? 0.0 ) === -1.0, 'Void: stok asal ditarik lagi -1.' );
		assert( ( $by_type['sale_exchange_void'] ?? 0.0 ) === 1.0, 'Void: pengganti kembali +1.' );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Penjualan asal harus tetap 'lunas'. Dapat: {$sale['status']}." );
		assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000, 'Total dan paid penjualan asal utuh 100000.' );
		$orig_cogs = $this->journal->findByRef( 'sale_return_cogs', $rid );
		assert( $orig_cogs !== null && $this->journal->findReversalOf( (int) $orig_cogs['id'] ) !== null, 'Jurnal HPP retur harus punya jurnal pembalik setelah void.' );
		$repl_cogs = $this->journal->findByRef( 'sale_exchange_cogs', $rid );
		assert( $repl_cogs !== null && $this->journal->findReversalOf( (int) $repl_cogs['id'] ) !== null, 'Jurnal HPP pengganti harus punya jurnal pembalik setelah void.' );
		$thrown = false;
		try {
			$this->returns->void( $rid, 'Void kedua', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		assert( $thrown, 'Void retur yang sudah batal harus ditolak.' );
		echo "  [PASS] test_void_retur_memulihkan_semua\n";
	}

	/** 12) Kunci idempotensi sama → retur tukar lama dikembalikan, tanpa duplikat. */
	private function test_idempotensi_kunci_sama(): void {
		$id = $this->sale_100k();
		$before_stock = $this->stock->get_balance( 1, 1 );
		$rid1 = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 1, 'RT-KEY-1' ) );
		$rid2 = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'baik' ],
		], 1, 'RT-KEY-1' ) );
		assert( $rid1 === $rid2, 'Pengiriman ulang dengan kunci sama harus mengembalikan ID retur yang sama.' );
		assert( $this->returns->wasLastCreateReplay() === true, 'Replay ditandai replay.' );
		assert( $this->returns_count( $id ) === 1, 'Hanya 1 retur yang boleh tercatat untuk kunci yang sama.' );
		assert( $this->stock->get_balance( 1, 1 ) === $before_stock, 'Stok neto tetap (tukar sekali, tanpa duplikat).' );
		echo "  [PASS] test_idempotensi_kunci_sama\n";
	}

	/** 13) Cetakan nota retur tukar memuat nomor, kondisi, jumlah, label tukar, tanda tangan. */
	private function test_cetak_nota_retur(): void {
		$id = $this->sale_100k();
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => $this->first_item_id( $id ), 'qty' => 1, 'condition' => 'rusak' ],
		], 1 ) );
		$retur    = $this->returns->find( $rid );
		$sale     = $this->svc->find( $id );
		$items    = $this->returns->getItems( $rid );
		$store    = [ 'store_name' => 'Sagara Baja', 'store_address' => 'Bekasi', 'store_phone' => '021-123' ];
		$customer = [ 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji', 'address' => 'Jl. Uji No. 1', 'phone' => '081200000001' ];
		$html = $this->print->render( $retur, $sale, $items, $store, $customer, 'Owner Sagara' );
		assert( str_contains( $html, 'NOTA RETUR' ), 'Cetakan harus berjudul NOTA RETUR.' );
		assert( str_contains( $html, $retur['doc_number'] ), 'Cetakan harus memuat nomor retur.' );
		assert( str_contains( $html, $sale['doc_number'] ), 'Cetakan harus memuat nomor penjualan asal.' );
		assert( str_contains( $html, 'Rusak' ), 'Cetakan harus memuat kondisi Rusak.' );
		assert( str_contains( $html, 'Rp 50.000' ), 'Cetakan harus memuat nilai retur Rp 50.000.' );
		assert( str_contains( $html, 'Tukar' ) && str_contains( $html, 'uang tidak kembali' ), 'Cetakan harus memuat label tukar uang tidak kembali.' );
		assert( ! str_contains( $html, 'Refund Tunai' ), 'Cetakan tukar tidak boleh memuat refund tunai.' );
		assert( str_contains( $html, 'Penerima' ) && str_contains( $html, 'Petugas' ), 'Cetakan harus memuat blok tanda tangan Penerima dan Petugas.' );
		assert( str_contains( $html, 'Owner Sagara' ), 'Cetakan harus memuat nama terang petugas.' );
		echo "  [PASS] test_cetak_nota_retur\n";
	}

	/** 14) Nilai tukar proporsional terhadap diskon baris. */
	private function test_retur_nilai_proporsional_diskon_baris(): void {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 20000 ],
				[ 'product_id' => 2, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 70000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 150000, 'created_by' => 1 ] );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 150000, 'Grand total harus 150000 (80000 + 70000).' );
		$items = $this->svc->getItems( $id );
		// Nilai bersih retur 40000 ditukar 0,8 batang produk 1 @50000.
		$rid = $this->returns->createExchange( $this->tukar_data( $id, [
			[ 'sale_item_id' => (int) $items[0]['id'], 'qty' => 1, 'condition' => 'baik' ],
		], 0.8 ) );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['total_amount'] === 40000, 'Retur 1 dari 2 batang (line 80000) harus bernilai 40000, bukan 50000.' );
		$snapshot = json_decode( (string) $retur['replacement_json'], true );
		assert( (int) $snapshot[0]['line_total'] === 40000, 'Pengganti senilai bersih 40000.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 150000, 'Grand total asal utuh 150000 sesudah tukar.' );
		echo "  [PASS] test_retur_nilai_proporsional_diskon_baris\n";
	}
}

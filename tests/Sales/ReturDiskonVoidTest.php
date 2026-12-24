<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * 0.17.12 — Perbaikan K1 + K2 audit logika backend 8 Des 2026.
 *
 * K1: nilai retur proporsional terhadap yang benar-benar dibayar
 * (grand_total sesudah diskon kasir + diskon Mitra), bukan terhadap
 * subtotal sebelum diskon header. Skenario audit: subtotal
 * Rp100.000, diskon Rp50.000, lunas Rp50.000 → retur separuh qty
 * mengembalikan Rp25.000 (dulu Rp50.000 — pelanggan memegang separuh
 * barang dan seluruh uangnya kembali); retur penuh mengembalikan
 * persis Rp50.000. Sisa dokumen tetap memenuhi invarian
 * grand = subtotal − discount_amount.
 *
 * K2: void penjualan yang sudah punya nota retur selesai (retur
 * sebagian) ditolak — dulu stok dikembalikan seluruh qty dan jurnal
 * dibalik penuh padahal retur sudah mengembalikan sebagian, sehingga
 * stok berlebih dan pendapatan negatif. Koreksinya: retur sisa,
 * atau batalkan nota retur dulu baru void penjualan.
 */
class ReturDiskonVoidTest {
	private SaleService $svc;
	private SaleReturnService $returns;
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
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id'           => 2,
			'code'         => 'PLG-0002',
			'name'         => 'Mitra Uji',
			'phone'        => '081200000002',
			'address'      => 'Jl. Mitra No. 2',
			'is_active'    => 1,
			'is_special'   => 1,
			'discount_pct' => 50,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'           => 1,
			'sku'          => 'BJA-001',
			'name'         => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1,
			'cost_price'   => 40000,
			'status'       => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->svc       = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal );
		$this->returns   = new SaleReturnService( $wpdb, $this->numbering, $this->stock, $this->svc, $this->journal );

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );

		$this->test_k1_retur_separuh_diskon_kasir();
		$this->test_k1_retur_penuh_diskon_kasir();
		$this->test_k1_dua_retur_berurutan();
		$this->test_k1_diskon_mitra_dan_void_retur();
		$this->test_k1_belum_lunas_mengurangi_piutang();
		$this->test_k2_void_setelah_retur_sebagian_ditolak();
		$this->test_k2_void_tanpa_retur_tetap_bisa();
	}

	/** Penjualan 2 × Rp50.000 = subtotal Rp100.000, diskon header $discount, terbit. */
	private function sale_diskon( int $discount, int $customer_id = 1 ): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => $customer_id,
			'discount_amount' => $discount,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		// 0.17.91: helper hanya menerbitkan (antrean kasir) —
		// tiap tes melunasi sendiri bila butuh barang keluar.
		return $id;
	}

	private function first_item_id( int $sale_id ): int {
		$items = $this->svc->getItems( $sale_id );
		return (int) $items[0]['id'];
	}

	private function retur( int $sale_id, float $qty ): int {
		return $this->returns->create( [
			'sale_id'       => $sale_id,
			'return_date'   => date( 'Y-m-d' ),
			'created_by'    => 1,
			'refund_method' => 'tunai',
			'reason'        => 'Barang cacat',
			'items'         => [
				[ 'sale_item_id' => $this->first_item_id( $sale_id ), 'qty' => $qty, 'condition' => 'baik' ],
			],
		] );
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

	/** K1 persis skenario audit: retur separuh → refund Rp25.000, bukan Rp50.000. */
	private function test_k1_retur_separuh_diskon_kasir(): void {
		$id = $this->sale_diskon( 50000 );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['subtotal'] === 100000 && (int) $sale['grand_total'] === 50000, 'Subtotal 100000, grand 50000 sesudah diskon kasir 50000.' );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1 ] );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sesudah bayar 50000.' );

		$rid = $this->retur( $id, 1 );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['total_amount'] === 25000, "Nilai retur separuh harus 25000 (proporsional grand), bukan 50000. Dapat: {$retur['total_amount']}." );
		assert( (int) $retur['refund_cash_amount'] === 25000 && (int) $retur['refund_receivable_amount'] === 0, 'Refund tunai harus 25000, piutang 0 (sudah lunas).' );

		$sale = $this->svc->find( $id );
		assert( (int) $sale['subtotal'] === 50000, "Sisa subtotal harus 50000. Dapat: {$sale['subtotal']}." );
		assert( (int) $sale['discount_amount'] === 25000, "Sisa diskon harus 25000. Dapat: {$sale['discount_amount']}." );
		assert( (int) $sale['grand_total'] === 25000 && (int) $sale['paid_amount'] === 25000, 'Sisa grand & paid harus 25000.' );
		assert( (int) $sale['subtotal'] - (int) $sale['discount_amount'] === (int) $sale['grand_total'], 'Invarian grand = subtotal − diskon harus berlaku.' );
		assert( $sale['status'] === 'lunas', 'Sisa dokumen tetap lunas.' );

		$journal = $this->journal->findByRef( 'sale_return', $rid );
		assert( $journal !== null, 'Jurnal retur harus ada.' );
		assert( (int) $this->lineFor( $journal, '4101' )['debit'] === 25000, 'Jurnal Dr 4101 harus 25000.' );
		assert( (int) $this->lineFor( $journal, '1101' )['credit'] === 25000, 'Jurnal Cr 1101 (refund tunai) harus 25000.' );
		echo "  [PASS] test_k1_retur_separuh_diskon_kasir\n";
	}

	/** K1: retur penuh atas dokumen lunas berdiskon → refund persis grand_total. */
	private function test_k1_retur_penuh_diskon_kasir(): void {
		$id = $this->sale_diskon( 50000 );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1 ] );

		$rid = $this->retur( $id, 2 );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['total_amount'] === 50000, "Retur penuh harus bernilai persis grand 50000. Dapat: {$retur['total_amount']}." );
		assert( (int) $retur['refund_cash_amount'] === 50000, 'Refund tunai retur penuh harus 50000.' );

		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'diretur', "Retur penuh → status 'diretur'. Dapat: {$sale['status']}." );
		assert( (int) $sale['subtotal'] === 0 && (int) $sale['discount_amount'] === 0, 'Subtotal & diskon sisa harus 0.' );
		assert( (int) $sale['grand_total'] === 0 && (int) $sale['paid_amount'] === 0, 'Grand & paid sisa harus 0.' );
		echo "  [PASS] test_k1_retur_penuh_diskon_kasir\n";
	}

	/** K1: dua retur separuh berurutan → total refund = grand, rasio diskon stabil. */
	private function test_k1_dua_retur_berurutan(): void {
		$id = $this->sale_diskon( 50000 );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1 ] );

		$rid1 = $this->retur( $id, 1 );
		$rid2 = $this->retur( $id, 1 );
		$total = (int) $this->returns->find( $rid1 )['total_amount'] + (int) $this->returns->find( $rid2 )['total_amount'];
		assert( $total === 50000, "Dua retur separuh harus berjumlah persis grand 50000. Dapat: {$total}." );
		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'diretur' && (int) $sale['grand_total'] === 0, 'Sesudah retur kedua penjualan diretur penuh.' );
		echo "  [PASS] test_k1_dua_retur_berurutan\n";
	}

	/** K1 diskon Mitra 50% + void retur memulihkan subtotal/diskon/komponen Mitra. */
	private function test_k1_diskon_mitra_dan_void_retur(): void {
		$id = $this->sale_diskon( 0, 2 );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['special_discount_amount'] === 50000 && (int) $sale['grand_total'] === 50000, 'Diskon Mitra 50% dari 100000 = 50000, grand 50000.' );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1 ] );

		$rid = $this->retur( $id, 1 );
		assert( (int) $this->returns->find( $rid )['total_amount'] === 25000, 'Retur separuh dokumen Mitra harus 25000.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['special_discount_amount'] === 25000, "Komponen Mitra sisa harus 25000. Dapat: {$sale['special_discount_amount']}." );

		$this->returns->void( $rid, 'Retur salah catat', 1 );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['subtotal'] === 100000, "Void retur: subtotal pulih 100000. Dapat: {$sale['subtotal']}." );
		assert( (int) $sale['discount_amount'] === 50000, "Void retur: diskon pulih 50000. Dapat: {$sale['discount_amount']}." );
		assert( (int) $sale['special_discount_amount'] === 50000, "Void retur: komponen Mitra pulih 50000. Dapat: {$sale['special_discount_amount']}." );
		assert( (int) $sale['grand_total'] === 50000 && (int) $sale['paid_amount'] === 50000 && $sale['status'] === 'lunas', 'Void retur: grand/paid/status pulih.' );
		echo "  [PASS] test_k1_diskon_mitra_dan_void_retur\n";
	}

	/** K1 belum lunas: retur ditolak — barang belum keluar stok. */
	private function test_k1_belum_lunas_mengurangi_piutang(): void {
		$id = $this->sale_diskon( 50000 );
		// 0.17.91: penjualan belum lunas = barang belum keluar,
		// jadi tidak ada yang bisa diretur. Koreksinya void.
		$thrown = null;
		try {
			$this->retur( $id, 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'belum keluar stok' ), 'Retur atas penjualan belum lunas harus ditolak.' );
		$sale = $this->svc->find( $id );
		assert( (int) $sale['grand_total'] === 50000 && $sale['status'] === 'terbit', 'Sisa grand 50000, status terbit (piutang 50000).' );
		$this->svc->void( $id, 'Pelanggan batal', 1 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Void nota belum lunas harus bisa.' );
		echo "  [PASS] test_k1_belum_lunas_mengurangi_piutang\n";
	}

	/** K2: void sesudah retur sebagian ditolak; stok & jurnal tidak berubah. */
	private function test_k2_void_setelah_retur_sebagian_ditolak(): void {
		$id = $this->sale_diskon( 0 );
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$stock_after_sale = $this->stock->get_balance( 1, 1 );
		$rid = $this->retur( $id, 1 );
		$stock_after_return = $this->stock->get_balance( 1, 1 );
		assert( $stock_after_return === $stock_after_sale + 1.0, 'Stok bertambah 1 sesudah retur sebagian.' );

		$thrown = null;
		try {
			$this->svc->void( $id, 'Salah input', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Void penjualan ber-retur sebagian harus ditolak.' );
		assert( str_contains( $thrown->getMessage(), 'nota retur' ), 'Pesan penolakan harus menyebut nota retur. Dapat: ' . $thrown->getMessage() );

		$sale = $this->svc->find( $id );
		assert( $sale['status'] === 'lunas', "Status harus tetap 'lunas' sesudah void ditolak. Dapat: {$sale['status']}." );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_return, 'Stok tidak boleh berubah oleh void yang ditolak.' );
		$sale_journal = $this->journal->findByRef( 'sale', $id );
		assert( $sale_journal !== null && $this->journal->findReversalOf( (int) $sale_journal['id'] ) === null, 'Jurnal penjualan tidak boleh punya pembalik sesudah void ditolak.' );

		// Jalur koreksi yang benar: batalkan nota retur dulu.
		// 0.17.91: penjualan lunas tidak bisa di-void — koreksi
		// penuhnya retur penuh, bukan void.
		$this->returns->void( $rid, 'Retur salah catat', 1 );
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Sesudah retur dibatalkan, penjualan kembali lunas.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale, 'Stok kembali ke sesudah penjualan.' );
		$this->retur( $id, 2 );
		assert( $this->svc->find( $id )['status'] === 'diretur', 'Retur penuh sesudahnya membuat penjualan diretur.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_after_sale + 2.0, 'Stok kembali penuh sesudah retur penuh.' );
		echo "  [PASS] test_k2_void_setelah_retur_sebagian_ditolak\n";
	}

	/** K2 kontrol: void penjualan terbit tanpa retur tetap bisa (perilaku lama). */
	private function test_k2_void_tanpa_retur_tetap_bisa(): void {
		$id = $this->sale_diskon( 0 );
		$this->svc->void( $id, 'Salah input', 1 );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Void tanpa retur harus tetap bisa.' );
		echo "  [PASS] test_k2_void_tanpa_retur_tetap_bisa\n";
	}
}

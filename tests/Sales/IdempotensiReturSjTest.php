<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Database\Migrations\Migration_026_DeliveryNoteItems;
use SagaraBaja\Core\Database\Migrations\Migration_028_CheckoutIdempotencyKey;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * 0.17.15 — Perbaikan K5 + K3 + T5 audit logika backend 8 Des 2026.
 *
 * K5: kunci idempotensi level checkout. Retry checkout dengan kunci
 * yang sama (error jaringan sesudah server commit) mengembalikan
 * dokumen asal — satu dokumen, stok/jurnal/pembayaran sekali.
 * Kunci beda = transaksi beda = dua dokumen. Draft wp-admin dengan
 * kunci formulir yang sama juga satu draft.
 *
 * K3: baris duplikat sale_item_id dalam satu retur tukar (T1:
 * lunas tukar saja) digabung sebelum validasi sisa; dua baris qty
 * penuh ditolak, stok kembali tepat sekali dan pengganti keluar
 * tepat sekali. Kondisi berbeda (baik + rusak) tetap dijaga
 * kumulatif.
 *
 * T5: qty surat jalan adalah sisa bersih terjual − terkirim −
 * diretur (jual 10, retur tukar 4 → SJ asal 10 ditolak, SJ asal 6
 * lolos; SJ tanpa items mengirim sisa bersih asal + pengganti).
 * Void retur atas penjualan yang sudah batal ditolak — penjualan
 * batal tidak hidup lagi.
 */
class IdempotensiReturSjTest {
	private SaleService $svc;
	private SaleReturnService $returns;
	private DeliveryNoteService $notes;
	private ShiftService $shifts;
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
			'cost_price'   => 40000,
			'sell_price_retail' => 50000,
			'is_active'    => 1,
			'status'       => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_026_DeliveryNoteItems( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		// Migrasi 028 idempoten: aman dijalankan dua kali.
		( new Migration_028_CheckoutIdempotencyKey( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_028_CheckoutIdempotencyKey( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$this->numbering = new NumberingService( $wpdb );
		$this->stock     = new StockService( $wpdb );
		$this->journal   = new JournalService( $wpdb, $this->numbering );
		$this->shifts    = new ShiftService( $wpdb );
		$this->svc       = new SaleService( $wpdb, $this->numbering, $this->stock, $this->journal, $this->shifts );
		$this->returns   = new SaleReturnService( $wpdb, $this->numbering, $this->stock, $this->svc, $this->journal );
		$this->notes     = new DeliveryNoteService( $wpdb, $this->numbering );

		$this->stock->add_stock( 1, 1, 1000.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok Awal Testing' );
		$this->stock->add_stock( 2, 1, 1000.0, 'initial_stock', 'SEED/002', 1, 40000, 'Stok Awal Testing' );

		$this->test_k5_checkout_kunci_sama_satu_dokumen();
		$this->test_k5_kunci_beda_dua_dokumen();
		$this->test_k5_draft_kunci_sama_satu_draft();
		$this->test_k3_duplikat_qty_penuh_ditolak();
		$this->test_k3_duplikat_digabung_stok_sekali();
		$this->test_k3_baik_rusak_melebihi_ditolak();
		$this->test_t5_sj_memperhitungkan_retur();
		$this->test_t5_sj_tanpa_items_kirim_sisa_bersih();
		$this->test_t5_void_retur_penjualan_batal_ditolak();
	}

	private function checkout_data( int $shift_id, string $key, float $qty = 2 ): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'shift_id'        => $shift_id,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'pos_checkout'    => true,
			'checkout_idempotency_key' => $key,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	/** Penjualan terbit qty $qty × Rp50.000; lunas bila $pay. */
	private function published_sale( float $qty, bool $pay = true ): int {
		$id = $this->svc->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		] );
		$this->svc->publish( $id );
		if ( $pay ) {
			$this->svc->addPayment( $id, [
				'method'     => 'tunai',
				'amount'     => (int) $this->svc->find( $id )['grand_total'],
				'created_by' => 1,
			] );
		}
		return $id;
	}

	/** Retur tukar T1: pengganti produk 2 senilai qty retur × Rp50.000. */
	private function tukar( int $sale_id, array $items, float $repl_qty ): int {
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		return $this->returns->createExchange( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1,
			'reason' => 'Uji tukar',
			'items' => $items,
			'replacements' => [ [ 'product_id' => 2, 'qty' => $repl_qty ] ],
		] );
	}

	private function first_item_id( int $sale_id ): int {
		$items = $this->svc->getItems( $sale_id );
		return (int) $items[0]['id'];
	}

	private function table_count( string $table ): int {
		global $wpdb;
		return count( $wpdb->tables[ $wpdb->prefix . $table ] ?? [] );
	}

	/** K5: retry checkout kunci sama = dokumen asal, tanpa dobel apa pun. */
	private function test_k5_checkout_kunci_sama_satu_dokumen(): void {
		$shift_id = $this->shifts->open( 1, 1, 0 );
		$stock_before = $this->stock->get_balance( 1, 1 );
		$sales_before = $this->table_count( 'sb_sales' );

		$payment = [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1, 'idempotency_key' => 'k5-retry-001' ];
		$id1 = $this->svc->checkout( $this->checkout_data( $shift_id, 'k5-retry-001' ), $payment );
		// Retry sesudah "error jaringan": payload sama, kunci sama.
		$id2 = $this->svc->checkout( $this->checkout_data( $shift_id, 'k5-retry-001' ), $payment );

		assert( $id2 === $id1, "Retry kunci sama harus mengembalikan dokumen asal ({$id1}), dapat {$id2}." );
		assert( $this->table_count( 'sb_sales' ) === $sales_before + 1, 'Hanya satu dokumen penjualan yang boleh tercipta.' );
		assert( count( $this->svc->getPayments( $id1 ) ) === 1, 'Hanya satu pembayaran yang boleh tercatat.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before - 2.0, 'Stok hanya terpotong sekali (2).' );
		$sale = $this->svc->find( $id1 );
		assert( ( $sale['checkout_idempotency_key'] ?? null ) === 'k5-retry-001', 'Kunci checkout tersimpan di dokumen.' );
		assert( $sale['status'] === 'lunas' && (int) $sale['grand_total'] === 100000, 'Dokumen asal lunas Rp100.000.' );
		echo "  [PASS] test_k5_checkout_kunci_sama_satu_dokumen\n";
	}

	/** K5 kontrol: kunci beda = transaksi beda = dua dokumen. */
	private function test_k5_kunci_beda_dua_dokumen(): void {
		$shift_id = (int) $this->shifts->getOpenShift( 1, 1 )['id'];
		$sales_before = $this->table_count( 'sb_sales' );

		$id1 = $this->svc->checkout(
			$this->checkout_data( $shift_id, 'k5-beda-001', 1 ),
			[ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1, 'idempotency_key' => 'k5-beda-001' ]
		);
		$id2 = $this->svc->checkout(
			$this->checkout_data( $shift_id, 'k5-beda-002', 1 ),
			[ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1, 'idempotency_key' => 'k5-beda-002' ]
		);

		assert( $id2 !== $id1, 'Kunci beda harus membuat dokumen baru.' );
		assert( $this->table_count( 'sb_sales' ) === $sales_before + 2, 'Dua dokumen untuk dua kunci berbeda.' );
		echo "  [PASS] test_k5_kunci_beda_dua_dokumen\n";
	}

	/** K5 jalur wp-admin: kirim ulang form draft kunci sama = satu draft. */
	private function test_k5_draft_kunci_sama_satu_draft(): void {
		$data = [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'checkout_idempotency_key' => 'k5-draft-001',
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
		$sales_before = $this->table_count( 'sb_sales' );
		$id1 = $this->svc->createDraft( $data );
		$id2 = $this->svc->createDraft( $data );
		assert( $id2 === $id1, 'Draft kunci sama harus mengembalikan draft asal.' );
		assert( $this->table_count( 'sb_sales' ) === $sales_before + 1, 'Hanya satu draft yang tercipta.' );
		echo "  [PASS] test_k5_draft_kunci_sama_satu_draft\n";
	}

	/** K3: dua baris duplikat qty penuh ditolak; stok tidak berubah. */
	private function test_k3_duplikat_qty_penuh_ditolak(): void {
		$id = $this->published_sale( 2 );
		$item_id = $this->first_item_id( $id );
		$stock_before = $this->stock->get_balance( 1, 1 );
		$returns_before = $this->table_count( 'sb_sale_returns' );

		$thrown = null;
		try {
			$this->tukar( $id, [
				[ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ],
				[ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ],
			], 4 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Retur duplikat qty penuh (2+2 atas terjual 2) harus ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before, 'Stok tidak boleh berubah oleh retur yang ditolak.' );
		assert( $this->table_count( 'sb_sale_returns' ) === $returns_before, 'Tidak ada nota retur yang tercipta.' );
		echo "  [PASS] test_k3_duplikat_qty_penuh_ditolak\n";
	}

	/** K3: duplikat sebagian digabung jadi satu baris; stok kembali tepat sekali. */
	private function test_k3_duplikat_digabung_stok_sekali(): void {
		$id = $this->published_sale( 2 );
		$item_id = $this->first_item_id( $id );
		$stock_before = $this->stock->get_balance( 1, 1 );

		$stock2_before = $this->stock->get_balance( 2, 1 );
		$rid = $this->tukar( $id, [
			[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
			[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ],
		], 2 );
		$lines = $this->returns->getItems( $rid );
		assert( count( $lines ) === 1, 'Duplikat harus digabung menjadi satu baris retur. Dapat: ' . count( $lines ) );
		assert( (float) $lines[0]['qty'] === 2.0, 'Qty gabungan harus 2.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before + 2.0, 'Stok kembali tepat 2, bukan berlipat.' );
		assert( $this->stock->get_balance( 2, 1 ) === $stock2_before - 2.0, 'Pengganti keluar tepat 2, bukan berlipat.' );
		echo "  [PASS] test_k3_duplikat_digabung_stok_sekali\n";
	}

	/** K3: baik + rusak atas baris yang sama tetap dijaga kumulatif. */
	private function test_k3_baik_rusak_melebihi_ditolak(): void {
		$id = $this->published_sale( 2 );
		$item_id = $this->first_item_id( $id );
		$stock_before = $this->stock->get_balance( 1, 1 );

		$thrown = null;
		try {
			$this->tukar( $id, [
				[ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ],
				[ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'rusak' ],
			], 3 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Baik 2 + rusak 1 atas terjual 2 harus ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before, 'Stok tidak berubah oleh retur yang ditolak.' );
		echo "  [PASS] test_k3_baik_rusak_melebihi_ditolak\n";
	}

	/** T5 persis skenario tugas: jual 10, retur 4 → SJ 10 ditolak, SJ 6 lolos. */
	private function test_t5_sj_memperhitungkan_retur(): void {
		$id = $this->published_sale( 10 );
		$item_id = $this->first_item_id( $id );
		$this->tukar( $id, [ [ 'sale_item_id' => $item_id, 'qty' => 4, 'condition' => 'baik' ] ], 4 );

		$remaining = $this->notes->remainingQtyBySaleItem( $id );
		assert( ( $remaining[ $item_id ] ?? null ) === 6.0, 'Sisa bersih kirim harus 6 (10 − 0 terkirim − 4 diretur). Dapat: ' . var_export( $remaining[ $item_id ] ?? null, true ) );

		$thrown = null;
		try {
			$this->notes->create( $id, [ 'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 10 ] ] ], 1 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'SJ qty 10 sesudah retur 4 harus ditolak.' );
		assert( str_contains( $thrown->getMessage(), 'sudah diretur 4' ), 'Pesan harus menyebut qty diretur. Dapat: ' . $thrown->getMessage() );

		$note = $this->notes->create( $id, [ 'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 6 ] ] ], 1 );
		assert( ( $note['status'] ?? '' ) === 'issued', 'SJ qty 6 (sisa bersih) harus lolos.' );
		$remaining = $this->notes->remainingQtyBySaleItem( $id );
		assert( ( $remaining[ $item_id ] ?? null ) === 0.0, 'Sisa bersih sesudah SJ 6 harus 0.' );
		echo "  [PASS] test_t5_sj_memperhitungkan_retur\n";
	}

	/** T5: SJ tanpa items mengirim sisa bersih, bukan qty penuh asal. */
	private function test_t5_sj_tanpa_items_kirim_sisa_bersih(): void {
		$id = $this->published_sale( 10 );
		$item_id = $this->first_item_id( $id );
		$this->tukar( $id, [ [ 'sale_item_id' => $item_id, 'qty' => 4, 'condition' => 'baik' ] ], 4 );

		$note = $this->notes->create( $id, [], 1 );
		$lines = $this->notes->getItems( (int) $note['id'] );
		$origin = array_values( array_filter( $lines, static fn( $l ) => (int) $l['sale_item_id'] > 0 ) );
		$repl = array_values( array_filter( $lines, static fn( $l ) => (int) $l['sale_item_id'] === 0 ) );
		assert( count( $origin ) === 1 && (float) $origin[0]['qty'] === 6.0, 'SJ tanpa items harus memuat sisa bersih asal 6.' );
		assert( count( $repl ) === 1 && (int) $repl[0]['product_id'] === 2 && (float) $repl[0]['qty'] === 4.0, 'SJ tanpa items harus memuat pengganti tukar 4.' );

		$thrown = null;
		try {
			$this->notes->create( $id, [], 1 );
		} catch ( \InvalidArgumentException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'SJ kedua tanpa items harus ditolak — tidak ada sisa bersih.' );
		echo "  [PASS] test_t5_sj_tanpa_items_kirim_sisa_bersih\n";
	}

	/** T5: void retur atas penjualan batal ditolak; tidak hidup lagi. */
	private function test_t5_void_retur_penjualan_batal_ditolak(): void {
		global $wpdb;
		$id = $this->published_sale( 2, false );
		// 0.17.91: hanya lunas tunai yang mengeluarkan stok.
		$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		$item_id = $this->first_item_id( $id );
		$rid = $this->tukar( $id, [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ], 1 );
		$stock_before = $this->stock->get_balance( 1, 1 );

		// Simulasikan keadaan lama: penjualan asal sudah batal
		// (void penjualan ber-retur kini ditolak K2, tapi data lama /
		// jalur lain bisa meninggalkan keadaan ini).
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'status' => 'batal' ], [ 'id' => $id ] );

		$thrown = null;
		try {
			$this->returns->void( $rid, 'Retur salah catat', 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null, 'Void retur atas penjualan batal harus ditolak.' );
		assert( $this->svc->find( $id )['status'] === 'batal', 'Penjualan batal tidak boleh hidup lagi jadi terbit/lunas.' );
		assert( $this->returns->find( $rid )['status'] === 'selesai', 'Retur tetap selesai sesudah void ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === $stock_before, 'Stok tidak berubah oleh void retur yang ditolak.' );
		echo "  [PASS] test_t5_void_retur_penjualan_batal_ditolak\n";
	}
}

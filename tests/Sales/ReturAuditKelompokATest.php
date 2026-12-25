<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * Audit retur kelompok A: T1/T2/T3 + S1/S2/S3/S7 (+ snapshot S11).
 */
class ReturAuditKelompokATest {
	private SaleService $svc;
	private SaleReturnService $returns;
	private StockService $stock;

	public function run(): void {
		$this->setupData();
		$this->test_t1_s1_lunas_tukar_saja_uang_tidak_keluar();
		$this->test_t2_diskon_largest_remainder_kumulatif();
		$this->test_t3_pengganti_digabung_sebelum_pembulatan();
		$this->test_s2_replay_terikat_payload_aktor_tipe_dan_void();
		$this->test_s3_tanggal_dikunci_hari_ini_jakarta();
		$this->test_s7_rusak_wajib_alasan_dan_jejak();
		$GLOBALS['_mock_caps'] = [];
		echo "  [PASS] ReturAuditKelompokATest\n";
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_current_user_id'] = 1;
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_COST_PRICE => true ];
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-1', 'name' => 'Pelanggan Uji', 'phone' => '08',
			'address' => 'Jl Uji', 'is_active' => 1, 'credit_limit' => 0,
		] );
		$products = [
			[ 1, 'HLO-12', 'Hollow 40x40', 40000, 50000, 1.2 ],
			[ 2, 'KCL-3', 'Barang Tiga Rupiah', 1, 3, null ],
			[ 3, 'DIS-100', 'Barang Diskon', 10, 100, null ],
			[ 4, 'SAT-1', 'Barang Satu Rupiah', 0, 1, null ],
		];
		foreach ( $products as [ $id, $sku, $name, $cost, $price, $thickness ] ) {
			$wpdb->insert( $wpdb->prefix . 'sb_products', [
				'id' => $id, 'sku' => $sku, 'name' => $name, 'base_unit_id' => 1,
				'category_id' => 0, 'is_active' => 1, 'cost_price' => $cost,
				'sell_price_retail' => $price, 'sell_price_wholesale' => $price,
				'sell_price_project' => $price, 'thickness_mm' => $thickness,
			] );
		}
		$numbering = new NumberingService( $wpdb );
		$this->stock = new StockService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$this->svc = new SaleService( $wpdb, $numbering, $this->stock, $journal );
		$this->returns = new SaleReturnService( $wpdb, $numbering, $this->stock, $this->svc, $journal );
		foreach ( [ 1, 2, 3, 4 ] as $product_id ) {
			$this->stock->add_stock( $product_id, 1, 1000.0, 'initial_stock', 'SEED/A' . $product_id, 1, 1, 'Stok awal' );
		}
	}

	private function today(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
	}

	private function paidSale( array $items, int $discount = 0 ): int {
		$id = $this->svc->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => $this->today(), 'warehouse_id' => 1,
			'customer_id' => 1, 'cashier_user_id' => 1, 'created_by' => 1,
			'discount_amount' => $discount, 'items' => $items,
		] );
		$this->svc->publish( $id );
		$grand = (int) $this->svc->find( $id )['grand_total'];
		if ( $grand > 0 ) {
			$this->svc->addPayment( $id, [ 'method' => 'tunai', 'amount' => $grand, 'created_by' => 1 ] );
		}
		assert( $this->svc->find( $id )['status'] === 'lunas', 'Setup penjualan harus lunas.' );
		return $id;
	}

	private function expectThrow( callable $fn, string $needle, string $message ): void {
		$thrown = null;
		try {
			$fn();
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert(
			$thrown !== null && str_contains( $thrown->getMessage(), $needle ),
			$message . ' Pesan: ' . ( $thrown ? $thrown->getMessage() : '(tidak ada error)' )
		);
	}

	private function test_t1_s1_lunas_tukar_saja_uang_tidak_keluar(): void {
		$id = $this->paidSale( [
			[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
		] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		$this->expectThrow(
			fn() => $this->returns->create( [
				'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1,
				'refund_method' => 'tunai', 'reason' => 'uji',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			] ),
			'uang tidak kembali',
			'T1: service refund penjualan lunas harus menolak uang keluar.'
		);
		// S1: status dipalsukan terbit walau paid penuh tetap ditolak service.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'status' => 'terbit' ], [ 'id' => $id ] );
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1, 'reason' => 'uji',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
			] ),
			'sudah lunas',
			'S1: invariant lunas harus ditegakkan service dalam transaksi.'
		);
		$wpdb->update( $wpdb->prefix . 'sb_sales', [ 'status' => 'lunas' ], [ 'id' => $id ] );
		$rid = $this->returns->createExchange( [
			'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1, 'reason' => 'tukar',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		] );
		$retur = $this->returns->find( $rid );
		assert( (int) $retur['refund_cash_amount'] === 0, 'T1: refund_cash_amount tukar harus 0.' );
		$snapshot = json_decode( (string) $retur['replacement_json'], true );
		assert( $snapshot[0]['product_name'] === 'Hollow 40x40', 'S11: snapshot nama pengganti.' );
		assert( (float) $snapshot[0]['grade_thickness_mm'] === 1.2, 'S11: snapshot grade pengganti.' );
		assert( $snapshot[0]['unit_name'] === 'Batang', 'S11: snapshot satuan pengganti.' );
		assert( (int) $snapshot[0]['cogs_amount'] > 0, 'S11: COGS pengganti tercatat di snapshot.' );
		echo "  [PASS] test_t1_s1_lunas_tukar_saja_uang_tidak_keluar\n";
	}

	private function test_t2_diskon_largest_remainder_kumulatif(): void {
		$items = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$items[] = [ 'product_id' => 3, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 100, 'discount_amount' => 0 ];
		}
		$id = $this->paidSale( $items, 100 );
		assert( (int) $this->svc->find( $id )['paid_amount'] === 200, 'T2 setup dibayar 200.' );
		$values = [];
		foreach ( $this->svc->getItems( $id ) as $sale_item ) {
			// Nilai yang benar menurut largest-remainder 34/33/33.
			$expected = $values === [] ? 66 : 67;
			$rid = $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1, 'reason' => 'tukar bertahap',
				'items' => [ [ 'sale_item_id' => (int) $sale_item['id'], 'qty' => 1, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 4, 'qty' => $expected ] ],
			] );
			$values[] = (int) $this->returns->find( $rid )['total_amount'];
		}
		assert( $values === [ 66, 67, 67 ], 'T2: alokasi diskon harus 66/67/67. Dapat ' . json_encode( $values ) );
		assert( array_sum( $values ) === 200, 'T2: kumulatif retur tidak boleh melewati dibayar 200.' );
		echo "  [PASS] test_t2_diskon_largest_remainder_kumulatif\n";
	}

	private function test_t3_pengganti_digabung_sebelum_pembulatan(): void {
		$id = $this->paidSale( [
			[ 'product_id' => 2, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 3, 'discount_amount' => 0 ],
		] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		// Terpisah: round(0,5×3)+round(0,5×3)=2+2=4.
		// Digabung dulu: round(1×3)=3, sama dengan nilai retur.
		$rid = $this->returns->createExchange( [
			'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1, 'reason' => 'tukar',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [
				[ 'product_id' => 2, 'qty' => 0.5, 'unit_id' => 1 ],
				[ 'product_id' => 2, 'qty' => 0.5 ],
			],
		] );
		$snapshot = json_decode( (string) $this->returns->find( $rid )['replacement_json'], true );
		assert( count( $snapshot ) === 1, 'T3: pengganti sama harus satu baris sesudah digabung.' );
		assert( (float) $snapshot[0]['qty'] === 1.0 && (int) $snapshot[0]['line_total'] === 3, 'T3: pembulatan sesudah gabung harus Rp3.' );
		echo "  [PASS] test_t3_pengganti_digabung_sebelum_pembulatan\n";
	}

	private function test_s2_replay_terikat_payload_aktor_tipe_dan_void(): void {
		$id = $this->paidSale( [
			[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
		] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		$payload = [
			'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1, 'reason' => 'tukar',
			'idempotency_key' => 'retur-a-s2',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		];
		$rid = $this->returns->createExchange( $payload );
		assert( $this->returns->wasLastCreateReplay() === false, 'S2: buat pertama bukan replay.' );
		$again = $this->returns->createExchange( $payload );
		assert( $again === $rid && $this->returns->wasLastCreateReplay() === true, 'S2: replay persis mengembalikan retur lama dan ditandai replay.' );
		$changed = $payload;
		$changed['created_by'] = 2;
		$this->expectThrow(
			fn() => $this->returns->createExchange( $changed ),
			'payload/aktor/tipe berbeda',
			'S2: replay aktor berbeda harus ditolak.'
		);
		$changed = $payload;
		$changed['replacements'] = [ [ 'product_id' => 1, 'qty' => 0.5 ], [ 'product_id' => 1, 'qty' => 0.5 ] ];
		$again = $this->returns->createExchange( $changed );
		assert( $again === $rid, 'S2/T3: payload pengganti yang setara sesudah digabung adalah replay sah.' );
		$this->expectThrow(
			fn() => $this->returns->create( [
				'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 1, 'reason' => 'tukar',
				'idempotency_key' => 'retur-a-s2',
				'items' => $payload['items'],
			] ),
			'payload/aktor/tipe berbeda',
			'S2: kunci tukar tidak boleh replay sebagai refund.'
		);
		$this->returns->void( $rid, 'Salah catat', 1, true );
		$this->expectThrow(
			fn() => $this->returns->void( $rid, 'Salah catat', 1, true ),
			"Hanya retur berstatus 'selesai'",
			'S2: void replay tidak boleh sukses palsu.'
		);
		$this->expectThrow(
			fn() => $this->returns->createExchange( $payload ),
			'sudah dibatalkan',
			'S2: replay retur batal tidak boleh sukses palsu.'
		);
		echo "  [PASS] test_s2_replay_terikat_payload_aktor_tipe_dan_void\n";
	}

	private function test_s3_tanggal_dikunci_hari_ini_jakarta(): void {
		$id = $this->paidSale( [
			[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ],
		] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		$yesterday = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )
			->modify( '-1 day' )->format( 'Y-m-d' );
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => $yesterday, 'created_by' => 1, 'reason' => 'tukar',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
				'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
			] ),
			'Asia/Jakarta',
			'S3: tanggal kemarin harus ditolak.'
		);
		$rid = $this->returns->createExchange( [
			'sale_id' => $id, 'created_by' => 1, 'reason' => 'tukar',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		] );
		assert( $this->returns->find( $rid )['return_date'] === $this->today(), 'S3: tanggal kosong menjadi hari ini Jakarta.' );
		echo "  [PASS] test_s3_tanggal_dikunci_hari_ini_jakarta\n";
	}

	private function test_s7_rusak_wajib_alasan_dan_jejak(): void {
		global $wpdb;
		$id = $this->paidSale( [
			[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ],
		] );
		$item = (int) $this->svc->getItems( $id )[0]['id'];
		$this->expectThrow(
			fn() => $this->returns->createExchange( [
				'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 3, 'reason' => '',
				'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'rusak' ] ],
				'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
			] ),
			'wajib diisi bila ada barang kondisi rusak',
			'S7: rusak tanpa alasan harus ditolak.'
		);
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_current_user_id'] = 3;
		$before = $this->stock->get_balance( 1, 1 );
		$rid = $this->returns->createExchange( [
			'sale_id' => $id, 'return_date' => $this->today(), 'created_by' => 3,
			'reason' => 'Pecah saat diterima',
			'items' => [ [ 'sale_item_id' => $item, 'qty' => 1, 'condition' => 'rusak' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		] );
		$after = $this->stock->get_balance( 1, 1 );
		assert( $after === $before - 1.0, 'S7: rusak tidak masuk stok jual; hanya pengganti yang keluar.' );
		$doc_no = $this->returns->find( $rid )['doc_number'];
		$traces = array_values( array_filter(
			$wpdb->tables['wp_sb_stock_moves'] ?? [],
			static fn( $row ) => ( $row['ref_type'] ?? '' ) === 'sale_return_damaged'
				&& ( $row['ref_id'] ?? '' ) === $doc_no
		) );
		assert( count( $traces ) === 1, 'S7: satu jejak kartu stok rusak.' );
		assert( (float) $traces[0]['qty_change'] === 0.0, 'S7: jejak rusak qty_change=0 agar rekonsiliasi utuh.' );
		assert( str_contains( (string) $traces[0]['notes'], 'Menunggu tinjauan Ramdan' ), 'S7: jejak non-Owner menunggu tinjauan Ramdan.' );
		$audits = array_values( array_filter(
			$wpdb->tables['wp_sb_audit_logs'] ?? [],
			static fn( $row ) => ( $row['action'] ?? '' ) === 'sale_return_damaged_pending_ramdan'
		) );
		assert( $audits !== [], 'S7: audit pending Ramdan tercatat.' );
		$GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_COST_PRICE => true ];
		$GLOBALS['_mock_current_user_id'] = 1;
		echo "  [PASS] test_s7_rusak_wajib_alasan_dan_jejak\n";
	}
}

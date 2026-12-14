<?php
namespace SagaraBaja\Tests\Inventory;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockOpnameService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * AuditSedangTema5Test — SEDANG Tema 5 audit menyeluruh Naufal
 * (0.17.33): gudang fiktif/nonaktif ditolak jalur stok masuk/keluar/
 * transfer/adjust/opname, shift, PO/GR, dan penjualan; pembalik
 * dokumen lama (void/retur) tetap bisa di gudang nonaktif; gerbang
 * shift checkout mengunci baris shift FOR UPDATE sehingga tutup
 * shift bersamaan terserialisasi dengan checkout.
 */
class AuditSedangTema5Test {
	private StockService $stock;
	private ShiftService $shifts;
	private SaleService $sales;
	private PurchaseOrderService $pos;
	private GoodsReceiptService $gr;
	private StockOpnameService $opname;

	public function run(): void {
		global $wpdb;
		$wpdb->reset();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		// Gudang 3 = nonaktif; gudang 99 = fiktif (tidak disemai).
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 3, 'code' => 'GDG-LAMA', 'name' => 'Gudang Lama', 'is_active' => 0 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'status' => 'active',
		] );

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$numbering    = new NumberingService( $wpdb );
		$this->stock  = new StockService( $wpdb );
		$journal      = new JournalService( $wpdb, $numbering );
		$this->shifts = new ShiftService( $wpdb );
		$this->sales  = new SaleService( $wpdb, $numbering, $this->stock, $journal, $this->shifts );
		$this->pos    = new PurchaseOrderService( $wpdb, $numbering, new SupplierRepository( $wpdb ) );
		$this->gr     = new GoodsReceiptService( $wpdb, $numbering, $this->stock, $this->pos, $journal );
		$this->opname = new StockOpnameService( $wpdb, $this->stock, $numbering );

		$this->stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 45000, 'Stok Awal' );

		$this->test_stok_gudang_fiktif_nonaktif_ditolak();
		$this->test_pembalik_dokumen_lama_tetap_bisa();
		$this->test_shift_po_gr_opname_penjualan_ditolak();
		$this->test_gerbang_shift_mengunci_baris();
	}

	private function expectReject( callable $fn, string $needle, string $message ): void {
		try {
			$fn();
			assert( false, $message );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), $needle ), $message . ' Pesan: ' . $e->getMessage() );
		}
	}

	public function test_stok_gudang_fiktif_nonaktif_ditolak(): void {
		$this->expectReject( fn() => $this->stock->add_stock( 1, 99, 5.0, 'initial_stock', 'X', 1 ), 'tidak ditemukan', 'Stok masuk gudang fiktif harus ditolak.' );
		$this->expectReject( fn() => $this->stock->add_stock( 1, 3, 5.0, 'initial_stock', 'X', 1 ), 'nonaktif', 'Stok masuk gudang nonaktif harus ditolak.' );
		$this->expectReject( fn() => $this->stock->deduct_stock( 1, 99, 5.0, 'pos_sale', 'X', 1 ), 'tidak ditemukan', 'Stok keluar gudang fiktif harus ditolak.' );
		$this->expectReject( fn() => $this->stock->deduct_stock( 1, 3, 5.0, 'pos_sale', 'X', 1 ), 'nonaktif', 'Stok keluar gudang nonaktif harus ditolak.' );
		$this->expectReject( fn() => $this->stock->transfer_stock( 1, 1, 3, 5.0, 1, null, 1 ), 'nonaktif', 'Transfer ke gudang nonaktif harus ditolak.' );
		$this->expectReject( fn() => $this->stock->transfer_stock( 1, 99, 1, 5.0, 1, null, 1 ), 'tidak ditemukan', 'Transfer dari gudang fiktif harus ditolak.' );
		$this->expectReject( fn() => $this->stock->adjust_stock( 1, 3, 'in', 5.0, 'Alasan uji', 1 ), 'nonaktif', 'Adjust gudang nonaktif harus ditolak.' );
		assert( $this->stock->get_balance( 1, 1 ) === 100.0, 'Penolakan gudang tidak boleh mengubah saldo gudang aktif.' );
		echo "  [PASS] test_stok_gudang_fiktif_nonaktif_ditolak\n";
	}

	public function test_pembalik_dokumen_lama_tetap_bisa(): void {
		// Void/retur dokumen lama: gudang ada tapi nonaktif tetap
		// boleh dibalik; gudang fiktif tetap ditolak.
		$this->stock->add_stock( 1, 3, 5.0, 'void_reversal', 'DOC/VOID', 1 );
		assert( $this->stock->get_balance( 1, 3 ) === 5.0, 'Pembalik void di gudang nonaktif harus tetap bisa.' );
		$this->expectReject( fn() => $this->stock->add_stock( 1, 99, 5.0, 'void_reversal', 'DOC/VOID', 1 ), 'tidak ditemukan', 'Pembalik ke gudang fiktif tetap ditolak.' );
		echo "  [PASS] test_pembalik_dokumen_lama_tetap_bisa\n";
	}

	public function test_shift_po_gr_opname_penjualan_ditolak(): void {
		global $wpdb;
		$this->expectReject( fn() => $this->shifts->open( 7, 99 ), 'tidak ditemukan', 'Buka shift gudang fiktif harus ditolak.' );
		$this->expectReject( fn() => $this->shifts->open( 7, 3 ), 'nonaktif', 'Buka shift gudang nonaktif harus ditolak.' );

		$po_data = [
			'supplier_id' => 1, 'warehouse_id' => 3, 'po_date' => date( 'Y-m-d' ),
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000, 'discount_amount' => 0 ] ],
		];
		$this->expectReject( fn() => $this->pos->createDraft( $po_data ), 'nonaktif', 'PO ke gudang nonaktif harus ditolak.' );
		$po_data['warehouse_id'] = 99;
		$this->expectReject( fn() => $this->pos->createDraft( $po_data ), 'tidak ditemukan', 'PO ke gudang fiktif harus ditolak.' );

		// GR: PO sah di gudang 1, lalu gudang dinonaktifkan sebelum terima.
		$po_data['warehouse_id'] = 1;
		$po_id = $this->pos->createDraft( $po_data );
		$this->pos->approve( $po_id, 2 );
		$item_id = (int) $this->pos->getItems( $po_id )[0]['id'];
		$wpdb->update( $wpdb->prefix . 'sb_warehouses', [ 'is_active' => 0 ], [ 'id' => 1 ] );
		$this->expectReject(
			fn() => $this->gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 10 ] ], 3 ),
			'nonaktif',
			'GR ke gudang yang kini nonaktif harus ditolak.'
		);
		$wpdb->update( $wpdb->prefix . 'sb_warehouses', [ 'is_active' => 1 ], [ 'id' => 1 ] );

		$this->expectReject(
			fn() => $this->opname->create_draft( 3, [ [ 'product_id' => 1, 'system_qty' => 100, 'physical_qty' => 98 ] ], null, 1 ),
			'nonaktif',
			'Opname gudang nonaktif harus ditolak.'
		);

		$this->expectReject(
			fn() => $this->sales->createDraft( [
				'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ),
				'warehouse_id' => 3, 'cashier_user_id' => 1, 'customer_id' => 1,
				'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
			] ),
			'nonaktif',
			'Penjualan di gudang nonaktif harus ditolak.'
		);
		echo "  [PASS] test_shift_po_gr_opname_penjualan_ditolak\n";
	}

	public function test_gerbang_shift_mengunci_baris(): void {
		global $wpdb;
		$shift_id = $this->shifts->open( 1, 1, 0 );

		// Checkout sah: gerbang harus membaca baris shift FOR UPDATE
		// (lock yang menahan close() bersamaan sampai commit).
		$wpdb->queries = [];
		$sale_id = $this->sales->checkout( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ),
			'warehouse_id' => 1, 'shift_id' => $shift_id, 'pos_checkout' => true,
			'cashier_user_id' => 1, 'customer_id' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		], [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1 ] );
		assert( $sale_id > 0, 'Checkout dengan shift terbuka harus berhasil.' );
		$locked = false;
		foreach ( $wpdb->queries as $q ) {
			if ( str_contains( $q, 'sb_cashier_shifts' ) && str_contains( $q, 'FOR UPDATE' ) ) {
				$locked = true;
			}
		}
		assert( $locked, 'Gerbang shift checkout harus mengunci baris shift FOR UPDATE (race tutup shift).' );

		// Tutup shift sesudah checkout commit tetap bisa; checkout
		// berikutnya dengan shift tertutup ditolak.
		$this->shifts->close( $shift_id, 50000, '', 1 );
		$this->expectReject(
			fn() => $this->sales->checkout( [
				'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ),
				'warehouse_id' => 1, 'shift_id' => $shift_id, 'pos_checkout' => true,
				'cashier_user_id' => 1, 'customer_id' => 1,
				'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
			], [ 'method' => 'tunai', 'amount' => 50000, 'created_by' => 1 ] ),
			'sudah ditutup',
			'Checkout sesudah shift ditutup harus ditolak.'
		);
		echo "  [PASS] test_gerbang_shift_mengunci_baris\n";
	}
}

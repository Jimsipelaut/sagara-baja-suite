<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Database\Migrations\Migration_029_StockAdjustmentAccount;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Repositories\MasterDataRepository;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * AuditSedangBMasterTest — kelompok SEDANG audit logika 8 Des 2026,
 * batch B/master (0.17.19): form pembayaran supplier menyodorkan
 * batas barang diterima (bukan sisa hutang penuh yang pasti ditolak),
 * master data tidak bisa dihapus/diubah merusak referensi berjalan
 * (gudang dirujuk draft PO/dokumen berjalan, base_unit_id produk
 * berstok/berriwayat, konversi satuan duplikat), dan HPP/COGS dibaca
 * FOR UPDATE di dalam transaksi penjualan/retur/penyesuaian.
 * Keputusan HPP retur = rata-rata saat retur TIDAK berubah.
 */
class AuditSedangBMasterTest {

	public function run(): void {
		$this->test_max_payable_dan_form_pembayaran();
		$this->test_gudang_dirujuk_draft_po_tidak_bisa_hapus_nonaktif();
		$this->test_gudang_bebas_bisa_nonaktif_dan_hapus();
		$this->test_base_unit_produk_berriwayat_tidak_bisa_diganti();
		$this->test_konversi_duplikat_ditolak_dan_register_global_idempoten();
		$this->test_cogs_dibaca_for_update_penjualan_retur_adjust();
	}

	// ── Setup ────────────────────────────────────────────────────────────

	private function freshDb(): \MockWPDB {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['po_id'], $_GET['status'] );
		return $wpdb;
	}

	private function seedMaster( \MockWPDB $wpdb ): void {
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 2, 'code' => 'IKAT', 'name' => 'Ikat' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 2, 'code' => 'GDG-2', 'name' => 'Gudang Toko', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton 8mm', 'base_unit_id' => 1,
			'cost_price' => 40000, 'avg_cost' => 40000,
			'sell_price_retail' => 50000, 'sell_price_wholesale' => 48000, 'sell_price_project' => 46000,
			'status' => 'active', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'Supplier Uji', 'phone' => '021-999', 'is_active' => 1,
		] );
	}

	private function poService( \MockWPDB $wpdb ): PurchaseOrderService {
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
	}

	private function paymentService( \MockWPDB $wpdb ): SupplierPaymentService {
		$numbering = new NumberingService( $wpdb );
		return new SupplierPaymentService( $wpdb, $numbering, $this->poService( $wpdb ), new SupplierRepository( $wpdb ), new JournalService( $wpdb, $numbering ) );
	}

	private function expectThrow( callable $fn, string $needle, string $message ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			assert( str_contains( $e->getMessage(), $needle ), $message . ' Pesan: ' . $e->getMessage() );
			return;
		}
		assert( false, $message . ' (tidak ada exception)' );
	}

	// ── 1. Form pembayaran supplier ──────────────────────────────────────

	private function test_max_payable_dan_form_pembayaran(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$po = $this->poService( $wpdb );
		$po_id = $po->createDraft( [
			'supplier_id' => 1, 'warehouse_id' => 1, 'po_date' => date( 'Y-m-d' ),
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ] ],
		] );
		$po->approve( $po_id );
		$item_id = (int) $po->getItems( $po_id )[0]['id'];

		$numbering = new NumberingService( $wpdb );
		$gr = new GoodsReceiptService( $wpdb, $numbering, new StockService( $wpdb ), $po, new JournalService( $wpdb, $numbering ) );
		$gr->receive( $po_id, [ [ 'po_item_id' => $item_id, 'qty_received' => 4 ] ], 1, 'Terima sebagian' );

		$pay = $this->paymentService( $wpdb );
		$out = $pay->getOutstanding( $po_id );
		assert( $out['outstanding'] === 500000, 'Sisa hutang harus 500.000. Dapat: ' . $out['outstanding'] );
		assert( $out['received_net_value'] === 200000, 'Nilai barang diterima harus 200.000. Dapat: ' . $out['received_net_value'] );
		assert( $out['max_payable'] === 200000, 'max_payable harus min(sisa, diterima belum dibayar) = 200.000. Dapat: ' . $out['max_payable'] );

		// Form front-end menyodorkan batasnya, bukan sisa penuh.
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_view_purchasing', 'sb_pay_supplier' ], true );
		$_GET['po_id'] = $po_id;
		$html = PurchasingFrontend::render_shortcode();
		unset( $_GET['po_id'] );
		assert( str_contains( $html, 'value="Rp 200.000"' ), 'Nilai awal form bayar harus Rp 200.000 (batas barang diterima).' );
		assert( ! str_contains( $html, 'value="Rp 500.000"' ), 'Form tidak boleh menyodorkan sisa hutang penuh Rp 500.000.' );
		assert( str_contains( $html, 'maks. Rp 200.000' ), 'Form harus menampilkan batas yang bisa dibayar sekarang.' );

		// Server tetap memvalidasi: bayar sisa penuh tetap ditolak.
		$this->expectThrow(
			fn() => $pay->recordPayment( $po_id, [ 'amount' => 500000, 'method' => 'tunai', 'created_by' => 1 ] ),
			'melebihi nilai barang yang sudah diterima',
			'Bayar melebihi nilai barang diterima harus tetap ditolak server.'
		);

		// Bayar sebesar batas lolos; sesudahnya tidak ada lagi yang bisa
		// dibayar sampai sisa barang diterima (form disembunyikan).
		$pay->recordPayment( $po_id, [ 'amount' => 200000, 'method' => 'tunai', 'created_by' => 1 ] );
		$out = $pay->getOutstanding( $po_id );
		assert( $out['outstanding'] === 300000 && $out['max_payable'] === 0, 'Sesudah bayar batas: sisa 300.000, max_payable 0.' );
		$_GET['po_id'] = $po_id;
		$html = PurchasingFrontend::render_shortcode();
		unset( $_GET['po_id'] );
		assert( ! str_contains( $html, 'sb_fe_supplier_payment' ), 'Form bayar tidak boleh tampil bila barang diterima sudah terbayar penuh.' );
		assert( str_contains( $html, 'sudah terbayar penuh' ), 'Detail harus menjelaskan sisa menunggu penerimaan barang.' );

		echo "  [PASS] test_max_payable_dan_form_pembayaran\n";
	}

	// ── 2. Gudang dirujuk dokumen berjalan ───────────────────────────────

	private function test_gudang_dirujuk_draft_po_tidak_bisa_hapus_nonaktif(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$po = $this->poService( $wpdb );
		// Draft PO tujuan gudang 2: belum ada saldo/mutasi apa pun.
		$po->createDraft( [
			'supplier_id' => 1, 'warehouse_id' => 2, 'po_date' => date( 'Y-m-d' ),
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 5, 'unit_cost' => 50000 ] ],
		] );
		$repo = new MasterDataRepository( $wpdb );

		$this->expectThrow(
			fn() => $repo->delete_warehouse( 2 ),
			'masih dirujuk 1 PO',
			'Hapus gudang tujuan draft PO harus ditolak.'
		);
		assert( $repo->find_warehouse( 2 ) !== null, 'Gudang yang ditolak hapusnya harus tetap ada.' );

		$this->expectThrow(
			fn() => $repo->update_warehouse( 2, 'GDG-2', 'Gudang Toko', '', false ),
			'dokumen berjalan',
			'Nonaktifkan gudang tujuan draft PO harus ditolak.'
		);
		assert( (int) $repo->find_warehouse( 2 )['is_active'] === 1, 'Gudang harus tetap aktif sesudah penolakan.' );

		// Draft penjualan + shift terbuka juga dokumen berjalan.
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 90, 'doc_number' => 'INV-90', 'warehouse_id' => 1, 'status' => 'draft' ] );
		$this->expectThrow(
			fn() => $repo->update_warehouse( 1, 'GDG-1', 'Gudang Utama', '', false ),
			'draft penjualan',
			'Nonaktifkan gudang ber-draft-penjualan harus ditolak.'
		);
		$this->expectThrow(
			fn() => $repo->delete_warehouse( 1 ),
			'penjualan',
			'Hapus gudang yang dirujuk penjualan harus ditolak.'
		);

		echo "  [PASS] test_gudang_dirujuk_draft_po_tidak_bisa_hapus_nonaktif\n";
	}

	private function test_gudang_bebas_bisa_nonaktif_dan_hapus(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$repo = new MasterDataRepository( $wpdb );
		// PO batal = bukan dokumen berjalan: boleh nonaktif, tapi hapus
		// tetap ditolak karena riwayat merujuk gudang itu.
		$wpdb->insert( $wpdb->prefix . 'sb_purchase_orders', [
			'id' => 91, 'doc_number' => 'PO-91', 'supplier_id' => 1, 'warehouse_id' => 2,
			'po_date' => date( 'Y-m-d' ), 'grand_total' => 0, 'paid_amount' => 0, 'status' => 'batal',
		] );
		$repo->update_warehouse( 2, 'GDG-2', 'Gudang Toko', '', false );
		assert( (int) $repo->find_warehouse( 2 )['is_active'] === 0, 'Gudang tanpa dokumen berjalan harus bisa dinonaktifkan.' );
		$this->expectThrow(
			fn() => $repo->delete_warehouse( 2 ),
			'masih dirujuk',
			'Hapus gudang berriwayat PO (walau batal) harus ditolak.'
		);
		// Gudang benar-benar bebas: hapus lolos.
		$id = $repo->create_warehouse( 'GDG-3', 'Gudang Cadangan' );
		$repo->delete_warehouse( $id );
		assert( $repo->find_warehouse( $id ) === null, 'Gudang tanpa rujukan apa pun harus bisa dihapus.' );

		echo "  [PASS] test_gudang_bebas_bisa_nonaktif_dan_hapus\n";
	}

	// ── 3. base_unit_id produk berstok/berriwayat ────────────────────────

	private function test_base_unit_produk_berriwayat_tidak_bisa_diganti(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$repo = new ProductRepository( $wpdb );

		// Produk 1: avg_cost tercatat (berriwayat) — ganti satuan ditolak,
		// ubah field lain + satuan yang sama tetap lolos.
		$this->expectThrow(
			fn() => $repo->update( 1, [ 'base_unit_id' => 2 ] ),
			'tidak bisa diganti',
			'Ganti base_unit_id produk ber-avg_cost harus ditolak.'
		);
		$repo->update( 1, [ 'name' => 'Besi Beton 8mm SNI', 'base_unit_id' => 1 ] );
		assert( $repo->find_by_id( 1 )['name'] === 'Besi Beton 8mm SNI', 'Ubah nama dengan satuan sama harus lolos.' );

		// Produk berstok (saldo ada) tanpa avg_cost: tetap ditolak.
		$id = $repo->create( [ 'sku' => 'BJA-002', 'name' => 'Besi 10mm', 'base_unit_id' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_stock_balances', [ 'product_id' => $id, 'warehouse_id' => 1, 'qty' => 5 ] );
		$this->expectThrow(
			fn() => $repo->update( $id, [ 'base_unit_id' => 2 ] ),
			'saldo stok',
			'Ganti base_unit_id produk berstok harus ditolak.'
		);

		// Produk bersih tanpa riwayat: boleh diganti (koreksi awal).
		$id2 = $repo->create( [ 'sku' => 'BJA-003', 'name' => 'Besi 12mm', 'base_unit_id' => 1 ] );
		$repo->update( $id2, [ 'base_unit_id' => 2 ] );
		assert( (int) $repo->find_by_id( $id2 )['base_unit_id'] === 2, 'Produk tanpa riwayat harus boleh ganti satuan dasar.' );

		echo "  [PASS] test_base_unit_produk_berriwayat_tidak_bisa_diganti\n";
	}

	// ── 4. Konversi satuan duplikat ──────────────────────────────────────

	private function test_konversi_duplikat_ditolak_dan_register_global_idempoten(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		$repo = new MasterDataRepository( $wpdb );

		$product_id = $repo->save_conversion( 0, 1, 2, 1, 20.0 );
		$global_id = $repo->save_conversion( 0, null, 2, 1, 25.0 );
		$this->expectThrow(
			fn() => $repo->save_conversion( 0, null, 2, 1, 30.0 ),
			'sudah ada',
			'Konversi global duplikat (pasangan sama) harus ditolak.'
		);
		$this->expectThrow(
			fn() => $repo->save_conversion( 0, 1, 2, 1, 21.0 ),
			'sudah ada',
			'Konversi produk duplikat harus ditolak.'
		);
		// Ubah aturan yang sama (id sama) lolos; ubah MENJADI duplikat
		// aturan lain ditolak.
		$repo->save_conversion( $product_id, 1, 2, 1, 22.0 );
		$this->expectThrow(
			fn() => $repo->save_conversion( $product_id, null, 2, 1, 22.0 ),
			'sudah ada',
			'Ubah konversi menjadi duplikat global harus ditolak.'
		);
		assert( count( $repo->list_conversions() ) === 2, 'Hanya dua aturan konversi yang boleh tersimpan.' );

		// register_conversion global: registrasi ulang memperbarui baris
		// yang sama, bukan menyisipkan duplikat (bug NULL %d lama).
		$svc = new UnitConversionService( $wpdb );
		$svc->register_conversion( 2, 1, 26.0 );
		$rows = array_values( array_filter(
			$repo->list_conversions(),
			static fn( $r ) => empty( $r['product_id'] ) && (int) $r['from_unit_id'] === 2 && (int) $r['to_unit_id'] === 1
		) );
		assert( count( $rows ) === 1 && (int) $rows[0]['id'] === $global_id, 'Register ulang konversi global harus memperbarui baris lama.' );
		assert( (float) $rows[0]['multiplier'] === 26.0, 'Pengali global harus terbarui ke 26.' );
		// Rasio produk tetap menang atas global.
		assert( $svc->convert( 1, 2, 1, 1 ) === 22.0, 'Konversi spesifik produk harus dipakai untuk produk itu.' );

		echo "  [PASS] test_konversi_duplikat_ditolak_dan_register_global_idempoten\n";
	}

	// ── 5. COGS/HPP dibaca FOR UPDATE ────────────────────────────────────

	private function test_cogs_dibaca_for_update_penjualan_retur_adjust(): void {
		$wpdb = $this->freshDb();
		$this->seedMaster( $wpdb );
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_029_StockAdjustmentAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$numbering = new NumberingService( $wpdb );
		$stock = new StockService( $wpdb );
		$journal = new JournalService( $wpdb, $numbering );
		$sales = new SaleService( $wpdb, $numbering, $stock, $journal );
		$returns = new SaleReturnService( $wpdb, $numbering, $stock, $sales, $journal );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/001', 1, 40000, 'Stok awal' );

		$cogs_locked_queries = static function () use ( $wpdb ): int {
			$n = 0;
			foreach ( $wpdb->queries as $q ) {
				if ( str_contains( $q, 'avg_cost, last_purchase_cost, cost_price' ) && str_contains( $q, 'FOR UPDATE' ) ) {
					$n++;
				}
			}
			return $n;
		};

		// Nota terbit antrean kasir (0.17.89): HPP belum dibaca;
		// kasir lunas → stok keluar, HPP dibaca terkunci.
		$wpdb->queries = [];
		$sale_id = $sales->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ),
			'warehouse_id' => 1, 'cashier_user_id' => 1, 'customer_id' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		] );
		$sales->publish( $sale_id );
		assert( $cogs_locked_queries() === 0, 'Publish antrean kasir belum membaca harga pokok.' );
		$sales->addPayment( $sale_id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		assert( $cogs_locked_queries() >= 1, 'Lunas harus membaca harga pokok FOR UPDATE.' );
		$cogs_journal = $journal->findByRef( 'sale_cogs', $sale_id );
		assert( $cogs_journal !== null, 'Jurnal HPP penjualan harus terposting sesudah lunas.' );

		// Retur: tetap rata-rata saat retur (avg 40.000), dibaca terkunci.
		$wpdb->queries = [];
		$item_id = (int) $sales->getItems( $sale_id )[0]['id'];
		// T1: penjualan lunas hanya tukar barang.
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		$return_id = $returns->createExchange( [
			'sale_id' => $sale_id, 'return_date' => $today, 'created_by' => 1,
			'reason' => 'Cacat',
			'items' => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements' => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		] );
		assert( $cogs_locked_queries() >= 1, 'Retur harus membaca harga pokok FOR UPDATE.' );
		assert( (int) $returns->find( $return_id )['cogs_amount'] === 40000, 'HPP retur tetap rata-rata saat retur: 1 × 40.000.' );

		// Penyesuaian stok: nilai jurnal dari bacaan terkunci, kartu stok
		// dicap unit_cost yang sama.
		$wpdb->queries = [];
		$result = $stock->adjust_stock( 1, 1, 'out', 3.0, 'Rusak di gudang', 1 );
		assert( $cogs_locked_queries() >= 1, 'Adjust stok harus membaca harga pokok FOR UPDATE.' );
		assert( $result['adjustment_value'] === 120000, 'Nilai adjust harus 3 × 40.000 = 120.000. Dapat: ' . $result['adjustment_value'] );
		$move = $wpdb->tables[ $wpdb->prefix . 'sb_stock_moves' ][ (int) $result['move_id'] ] ?? null;
		assert( $move !== null && (int) $move['unit_cost'] === 40000, 'Kartu stok adjust harus dicap unit_cost terkunci 40.000.' );

		echo "  [PASS] test_cogs_dibaca_for_update_penjualan_retur_adjust\n";
	}
}

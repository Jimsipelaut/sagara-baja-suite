<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;

/**
 * PurchasingFrontendTest — halaman Pembelian front-end (Fase 2, 0.10.0).
 *
 * PO dibangun lewat service asli (pola GoodsReceiptTest). Yang diuji:
 * tamu → ajakan login; tanpa cap → ditolak; daftar memuat PO + nama
 * supplier + sisa hutang; detail memuat baris barang, formulir
 * penerimaan + pembayaran hanya untuk sb_manage_purchasing; alur
 * kritis handler (penerimaan lewat GoodsReceiptService, pembayaran
 * lewat SupplierPaymentService) benar-benar mengubah stok & hutang;
 * pembuatan halaman /pembelian/ idempoten; hook terdaftar.
 */
class PurchasingFrontendTest {

	private int $po_id = 0;
	private int $po_item_id = 0;
	private string $doc_number = '';

	public function run(): void {
		$this->setupData();
		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_list_shows_po_supplier_and_outstanding();
		$this->test_detail_forms_only_for_manage_cap();
		$this->test_receipt_flow_adds_stock_and_enables_payment();
		$this->test_payment_flow_reduces_outstanding();
		$this->test_register_hooks();
		$this->test_ensure_page_idempotent();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['po_id'], $_GET['status'] );
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function po_service(): PurchaseOrderService {
		global $wpdb;
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
	}

	private function gr_service(): GoodsReceiptService {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		return new GoodsReceiptService( $wpdb, $numbering, new StockService( $wpdb ), $this->po_service(), new JournalService( $wpdb, $numbering ) );
	}

	private function payment_service(): SupplierPaymentService {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		return new SupplierPaymentService( $wpdb, $numbering, $this->po_service(), new SupplierRepository( $wpdb ), new JournalService( $wpdb, $numbering ) );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts']    = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options']  = [];
		$GLOBALS['_mock_filters']  = [];
		$this->resetState();

		// COA untuk jurnal penerimaan + pembayaran hutang.
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1, 'status' => 'active' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [ 'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel', 'phone' => '021-999', 'is_active' => 1 ] );

		$po = $this->po_service();
		$this->po_id = $po->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ],
			],
		] );
		$po->approve( $this->po_id );
		$items = $po->getItems( $this->po_id );
		$this->po_item_id = (int) $items[0]['id'];
		$this->doc_number = (string) $po->find( $this->po_id )['doc_number'];
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = PurchasingFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman pembelian.' );
		assert( ! str_contains( $html, $this->doc_number ), 'Tamu tidak boleh melihat data PO.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_no_cap_access_denied(): void {
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$html = PurchasingFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'User tanpa sb_view_purchasing harus ditolak.' );
		assert( ! str_contains( $html, $this->doc_number ), 'User tanpa cap tidak boleh melihat PO.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	private function test_list_shows_po_supplier_and_outstanding(): void {
		$this->loginWithCaps( [ 'sb_view_purchasing' ] );
		$list = PurchasingFrontend::list_pos();
		assert( count( $list ) === 1 && (int) $list[0]['id'] === $this->po_id, 'list_pos harus memuat PO uji.' );

		$html = PurchasingFrontend::render_shortcode();
		assert( str_contains( $html, $this->doc_number ), 'Daftar harus memuat nomor PO.' );
		assert( str_contains( $html, 'PT Krakatau Steel' ), 'Daftar harus memuat nama supplier.' );
		// 0.17.45: tanpa sb_view_purchase_price total PO tidak boleh
		// muncul di mana pun (termasuk lonceng notifikasi).
		assert( ! str_contains( $html, 'Rp 500.000' ), 'Tanpa sb_view_purchase_price total PO tidak boleh bocor.' );
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_view_purchase_price' ] );
		$html = PurchasingFrontend::render_shortcode();
		assert( str_contains( $html, 'Rp 500.000' ), 'Daftar harus memuat total/sisa hutang PO untuk pemegang sb_view_purchase_price.' );
		assert( str_contains( $html, 'Disetujui' ), 'Daftar harus memuat label status Disetujui.' );
		echo "  [PASS] test_list_shows_po_supplier_and_outstanding\n";
	}

	private function test_detail_forms_only_for_manage_cap(): void {
		$this->loginWithCaps( [ 'sb_view_purchasing' ] );
		$_GET['po_id'] = $this->po_id;
		$html = PurchasingFrontend::render_shortcode();
		assert( str_contains( $html, 'Besi Beton Polos 8mm' ), 'Detail harus memuat baris barang.' );
		assert( ! str_contains( $html, 'sb_fe_goods_receipt' ), 'Tanpa sb_receive_goods form penerimaan TIDAK boleh tampil.' );

		// T11 (0.17.17): cap PO saja (Marketing) tidak membuka form
		// penerimaan — itu tugas Gudang (sb_receive_goods).
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_purchasing' ] );
		$html = PurchasingFrontend::render_shortcode();
		assert( ! str_contains( $html, 'sb_fe_goods_receipt' ), 'Pemegang cap PO saja TIDAK boleh melihat form penerimaan (segregasi T11).' );

		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_receive_goods' ] );
		$html = PurchasingFrontend::render_shortcode();
		unset( $_GET['po_id'] );
		assert( str_contains( $html, 'sb_fe_goods_receipt' ), 'Pemegang sb_receive_goods harus melihat form penerimaan front-end.' );
		assert( str_contains( $html, 'Catat Penerimaan' ), 'Tombol catat penerimaan harus tampil.' );
		assert( str_contains( $html, 'data-sb-decimal' ), 'Input qty penerimaan harus memakai format-live desimal (data-sb-decimal).' );
		// Pembayaran belum bisa: belum ada penerimaan barang.
		assert( ! str_contains( $html, 'sb_fe_supplier_payment' ), 'Form pembayaran TIDAK boleh tampil sebelum ada penerimaan.' );
		echo "  [PASS] test_detail_forms_only_for_manage_cap\n";
	}

	private function test_receipt_flow_adds_stock_and_enables_payment(): void {
		global $wpdb;
		// Alur yang sama dengan PurchasingFrontend::handleGoodsReceipt.
		$receipt_id = $this->gr_service()->receive( $this->po_id, [
			[ 'po_item_id' => $this->po_item_id, 'qty_received' => 10 ],
		], 1, 'Terima penuh via front-end' );
		assert( $receipt_id > 0, 'Penerimaan harus menghasilkan tanda terima.' );
		assert( ( new StockService( $wpdb ) )->get_balance( 1, 1 ) === 10.0, 'Stok harus bertambah 10 setelah penerimaan.' );
		$po = $this->po_service()->find( $this->po_id );
		assert( $po['status'] === 'diterima', 'Status PO harus diterima setelah terima penuh.' );

		// T11 (0.17.17): form pembayaran hanya pemegang sb_pay_supplier.
		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_manage_purchasing' ] );
		$_GET['po_id'] = $this->po_id;
		$html = PurchasingFrontend::render_shortcode();
		assert( ! str_contains( $html, 'sb_fe_supplier_payment' ), 'Pemegang cap PO saja TIDAK boleh melihat form pembayaran (segregasi T11).' );

		$this->loginWithCaps( [ 'sb_view_purchasing', 'sb_pay_supplier' ] );
		$html = PurchasingFrontend::render_shortcode();
		unset( $_GET['po_id'] );
		assert( str_contains( $html, 'sb_fe_supplier_payment' ), 'Form pembayaran harus tampil setelah ada penerimaan + hutang tersisa.' );
		assert( str_contains( $html, 'Tanda Terima' ), 'Daftar tanda terima harus tampil di detail.' );
		assert( str_contains( $html, 'data-sb-money' ), 'Input jumlah bayar harus memakai format-live rupiah (data-sb-money).' );
		assert( str_contains( $html, 'value="Rp 500.000"' ), 'Jumlah bayar harus terisi sisa hutang dengan format rupiah.' );
		echo "  [PASS] test_receipt_flow_adds_stock_and_enables_payment\n";
	}

	private function test_payment_flow_reduces_outstanding(): void {
		// Alur yang sama dengan PurchasingFrontend::handleRecordPayment.
		$result = $this->payment_service()->recordPayment( $this->po_id, [
			'amount'          => 200000,
			'method'          => 'tunai',
			'payment_date'    => date( 'Y-m-d' ),
			'reference'       => 'KW-001',
			'notes'           => 'Cicilan pertama',
			'idempotency_key' => 'fe-test-key-1',
			'created_by'      => 1,
		] );
		assert( (int) $result['payment_id'] > 0, 'Pembayaran harus tercatat.' );
		$out = $this->payment_service()->getOutstanding( $this->po_id );
		assert( (int) $out['outstanding'] === 300000, 'Sisa hutang harus 300.000 setelah bayar 200.000. Dapat: ' . $out['outstanding'] );
		echo "  [PASS] test_payment_flow_reduces_outstanding\n";
	}

	private function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		PurchasingFrontend::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'shortcode:sb_purchasing', $tags, true ), 'Shortcode [sb_purchasing] harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_goods_receipt', $tags, true ), 'Handler penerimaan front-end harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_supplier_payment', $tags, true ), 'Handler pembayaran front-end harus terdaftar.' );
		echo "  [PASS] test_register_hooks\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = PurchasingFrontend::ensure_page();
		$second = PurchasingFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page pembelian harus idempoten.' );
		assert( (int) get_option( PurchasingFrontend::PAGE_OPTION ) === $first, 'Page id pembelian harus tersimpan di option.' );
		assert( str_contains( PurchasingFrontend::page_url(), '/pembelian/' ), 'URL pembelian harus /pembelian/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_purchasing]', 'Konten halaman harus shortcode [sb_purchasing].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}

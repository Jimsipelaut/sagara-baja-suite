<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Admin\SalesAdmin;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * B1 UAT — produk baru Master Barang tidak bisa dijual di POS wp-admin.
 *
 * Akar masalah: form Kasir/POS wp-admin (SalesAdmin::pagePOS) mengirim
 * hidden unit_id hardcoded "1" dan harga satuan kosong, tanpa JS yang
 * menyinkronkan pilihan produk ke data-unit/data-price option-nya.
 * Produk baru yang satuan dasarnya bukan unit id 1 (mis. Pcs id 7)
 * terkirim sebagai satuan non-dasar, lalu validateItemPrices menolak
 * karena tidak ada baris konversi — padahal jual satuan dasar tidak
 * butuh konversi sama sekali.
 *
 * Regresi yang dijaga:
 * - render POS membawa unit_id satuan dasar + harga retail produk
 *   terpilih sejak awal, dan JS menyinkronkan ulang saat produk diganti;
 * - produk baru satuan dasar tanpa baris konversi: harga lolos
 *   validasi dan draft berhasil dengan total harga master;
 * - satuan non-dasar tanpa konversi tetap ditolak jelas (aturan lama);
 * - form Master Barang (wp-admin + frontend) menautkan Konversi
 *   Satuan yang sudah ada untuk penjualan satuan lain.
 */
class PosBaseUnitNewProductTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$this->seed( $wpdb );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$sales     = new SaleService( $wpdb, $numbering, $stock );
		$admin     = new SalesAdmin(
			$sales,
			new ShiftService( $wpdb ),
			new PdfInvoiceService(),
			new CustomerRepository( $wpdb ),
			new SupplierRepository( $wpdb ),
			new AuditLogger( $wpdb ),
			new SettingsRepository( $wpdb )
		);

		$this->test_render_pos_membawa_satuan_dasar_dan_harga( $admin );
		$this->test_produk_baru_satuan_dasar_tanpa_konversi_bisa_draft( $wpdb, $sales );
		$this->test_satuan_non_dasar_tanpa_konversi_tetap_ditolak( $sales );
		$this->test_form_master_barang_menautkan_konversi_satuan();
	}

	private function seed( $wpdb ): void {
		// Unit id 1 = Batang (yang dulu hardcoded di form POS).
		// Produk baru memakai satuan dasar Pcs id 7 — sengaja bukan 1.
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 7, 'code' => 'PCS', 'name' => 'Pcs' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		// Produk baru seperti temuan UAT: harga retail Rp15.000,
		// grosir/proyek kosong, TANPA baris konversi satuan apa pun.
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id'                   => 10,
			'sku'                  => 'BARU-001',
			'name'                 => 'Barang Baru UAT',
			'category_id'          => 0,
			'base_unit_id'         => 7,
			'is_active'            => 1,
			'cost_price'           => 10000,
			'sell_price_retail'    => 15000,
			'sell_price_wholesale' => 0,
			'sell_price_project'   => 0,
		] );
		assert( ( $wpdb->tables['wp_sb_unit_conversions'] ?? [] ) === [], 'Fixture harus tanpa baris konversi.' );
	}

	private function test_render_pos_membawa_satuan_dasar_dan_harga( SalesAdmin $admin ): void {
		$GLOBALS['_mock_caps'] = [ 'sb_process_sale' => true ];
		ob_start();
		$admin->pagePOS();
		$html = (string) ob_get_clean();

		assert( str_contains( $html, 'data-unit="7"' ), 'Option produk harus membawa data-unit satuan dasar (7).' );
		assert( str_contains( $html, 'data-price="15000"' ), 'Option produk harus membawa data-price harga retail (15000).' );
		// Nilai awal form (tanpa JS pun) harus satuan dasar + harga
		// produk terpilih — bukan unit_id 1 dan harga kosong.
		assert(
			str_contains( $html, 'name="items[0][unit_id]" value="7"' ),
			'Hidden unit_id POS harus terisi satuan dasar produk terpilih (7), bukan hardcoded 1.'
		);
		assert(
			str_contains( $html, 'name="items[0][unit_price]" value="Rp 15.000"' ),
			'Harga satuan POS harus terisi otomatis harga retail produk (Rp 15.000), bukan kosong.'
		);
		// Ganti produk harus menyinkronkan ulang unit + harga dari
		// data-unit/data-price option terpilih.
		assert( str_contains( $html, 'id="sb-pos-product"' ), 'Select produk POS harus punya id untuk sinkronisasi JS.' );
		assert( str_contains( $html, 'dataset.unit' ) && str_contains( $html, 'dataset.price' ), 'JS POS harus membaca data-unit/data-price option terpilih.' );
		assert( str_contains( $html, "addEventListener('change'" ), 'JS POS harus menyinkronkan saat produk diganti.' );
		echo "  [PASS] test_render_pos_membawa_satuan_dasar_dan_harga\n";
	}

	private function test_produk_baru_satuan_dasar_tanpa_konversi_bisa_draft( $wpdb, SaleService $sales ): void {
		$item = [ 'product_id' => 10, 'unit_id' => 7, 'qty' => 1, 'unit_price' => 15000, 'discount_amount' => 0 ];

		// Harga satuan dasar persis master bukan override dan tidak
		// butuh konversi — kasir biasa pun lolos.
		$overrides = $sales->validateItemPrices( [ $item ], false );
		assert( $overrides === [], 'Harga satuan dasar produk baru harus lolos tanpa override/konversi.' );

		$sale_id = $sales->createDraft( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'discount_amount' => 0,
			'items'           => [ $item ],
		] );
		$sale = $sales->find( $sale_id );
		assert( $sale !== null && $sale['status'] === 'draft', 'Draft produk baru satuan dasar harus berhasil dibuat.' );
		assert( (int) $sale['grand_total'] === 15000, 'Total draft harus Rp15.000 sesuai harga master. Dapat: ' . ( $sale['grand_total'] ?? 'null' ) );
		$items = $sales->getItems( $sale_id );
		assert( count( $items ) === 1, 'Draft harus punya tepat 1 baris.' );
		assert( (int) $items[0]['unit_id'] === 7, 'Baris draft harus memakai satuan dasar (7).' );
		assert( (int) $items[0]['unit_price'] === 15000, 'Harga baris draft harus 15000.' );
		assert( ( $wpdb->tables['wp_sb_unit_conversions'] ?? [] ) === [], 'Draft satuan dasar tidak boleh membutuhkan/membuat baris konversi.' );
		echo "  [PASS] test_produk_baru_satuan_dasar_tanpa_konversi_bisa_draft\n";
	}

	private function test_satuan_non_dasar_tanpa_konversi_tetap_ditolak( SaleService $sales ): void {
		// Aturan lama dipertahankan: jual dalam satuan lain (Batang
		// id 1 untuk produk bersatuan dasar Pcs) tanpa konversi
		// terdaftar ditolak untuk siapa pun, pesan menyebut konversi.
		foreach ( [ false, true ] as $can_edit ) {
			$thrown = null;
			try {
				$sales->validateItemPrices( [
					[ 'product_id' => 10, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 15000, 'price_tier' => 'retail' ],
				], $can_edit );
			} catch ( \InvalidArgumentException $e ) {
				$thrown = $e;
			}
			assert( $thrown !== null, 'Satuan non-dasar tanpa konversi harus tetap ditolak (can_edit=' . var_export( $can_edit, true ) . ').' );
			assert( str_contains( $thrown->getMessage(), 'konversi' ), 'Pesan penolakan harus menyebut konversi satuan. Dapat: ' . $thrown->getMessage() );
		}
		echo "  [PASS] test_satuan_non_dasar_tanpa_konversi_tetap_ditolak\n";
	}

	private function test_form_master_barang_menautkan_konversi_satuan(): void {
		$inventory_admin = (string) file_get_contents( __DIR__ . '/../../modules/inventory/Admin/InventoryAdmin.php' );
		assert(
			str_contains( $inventory_admin, "'master_tab' => 'conversions'" ) && str_contains( $inventory_admin, 'Konversi Satuan' ),
			'Form Master Barang wp-admin harus menautkan halaman Konversi Satuan yang sudah ada.'
		);
		$stock_frontend = (string) file_get_contents( __DIR__ . '/../../modules/inventory/Frontend/StockFrontend.php' );
		$products_form  = strpos( $stock_frontend, 'function render_master_products' );
		$link_pos       = strpos( $stock_frontend, "'master_tab' => 'conversions'", (int) $products_form );
		assert(
			$products_form !== false && $link_pos !== false,
			'Form Barang frontend harus menautkan tab Konversi Satuan dari form produk.'
		);
		echo "  [PASS] test_form_master_barang_menautkan_konversi_satuan\n";
	}
}

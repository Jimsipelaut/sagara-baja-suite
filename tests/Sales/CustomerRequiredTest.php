<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * 0.17.0 — Pelanggan wajib: tidak ada lagi "pelanggan umum".
 *
 * Mencakup:
 *  - SaleService menolak penjualan baru tanpa customer_id / dengan
 *    pelanggan tak dikenal / nonaktif (pesan penolakan resmi user).
 *  - Daftar cepat (CustomerRepository::createQuick): nama + alamat +
 *    telepon wajib, kode otomatis PLG-#### berurutan.
 *  - POS: endpoint daftar cepat mengembalikan pelanggan baru, dan
 *    checkout POS tanpa pelanggan ditolak sebelum dokumen dibuat;
 *    checkout dengan pelanggan hasil daftar cepat berhasil end-to-end.
 *  - Dokumen historis tanpa pelanggan tetap tercetak dengan fallback
 *    "Umum" (data lama tidak diubah).
 */
class CustomerRequiredTest {

	public function run(): void {
		$this->test_create_draft_without_customer_rejected();
		$this->test_create_draft_unknown_customer_rejected();
		$this->test_create_draft_inactive_customer_rejected();
		$this->test_quick_register_validation();
		$this->test_quick_register_auto_code_sequence();
		$this->test_pos_quick_register_then_checkout_end_to_end();
		$this->test_pos_checkout_without_customer_rejected();
		$this->test_legacy_sale_without_customer_still_prints_umum();
	}

	// ── Setup ────────────────────────────────────────────────────────────────

	private function seedMaster( bool $with_coa = false ): void {
		global $wpdb;
		$wpdb->reset();
		// 0.17.89: pelaku checkout POS adalah penjual (Marketing/
		// Owner) — kasir murni tidak checkout POS.
		$GLOBALS['_mock_caps'] = [ 'sb_access_pos' => true, 'sb_process_sale' => true, 'sb_create_sales' => true ];

		if ( $with_coa ) {
			( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		}

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm', 'base_unit_id' => 1,
			'status' => 'active', 'sell_price_retail' => 50000, 'sell_price_wholesale' => 45000,
			'sell_price_project' => 40000,
		] );
		$stock = new StockService( $wpdb );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/CUST-170', 1, 45000, 'Stok awal uji pelanggan wajib' );
	}

	private function saleService(): SaleService {
		global $wpdb;
		return new SaleService( $wpdb, new NumberingService( $wpdb ), new StockService( $wpdb ) );
	}

	// 0.17.11: checkout POS wajib shift terbuka (gerbang server) — buka
	// shift kasir 1 gudang 1 dan kembalikan ID-nya untuk payload checkout.
	private function openShift(): int {
		global $wpdb;
		return ( new ShiftService( $wpdb ) )->open( 1, 1, 0 );
	}

	private function baseData( array $extra = [] ): array {
		return array_merge( [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		], $extra );
	}

	private function expectInvalid( callable $fn, string $message_part, string $label ): \InvalidArgumentException {
		try {
			$fn();
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), $message_part ), "{$label}: pesan harus memuat \"{$message_part}\", dapat: {$e->getMessage()}" );
			return $e;
		}
		assert( false, "{$label}: harus melempar InvalidArgumentException." );
		throw new \LogicException( 'unreachable' );
	}

	// ── Validasi SaleService ─────────────────────────────────────────────────

	private function test_create_draft_without_customer_rejected(): void {
		$this->seedMaster();
		$svc = $this->saleService();

		// Tanpa kunci customer_id sama sekali.
		$this->expectInvalid( fn() => $svc->createDraft( $this->baseData() ), 'penjualan umum tidak tersedia', 'tanpa customer_id' );
		// customer_id null.
		$this->expectInvalid( fn() => $svc->createDraft( $this->baseData( [ 'customer_id' => null ] ) ), 'penjualan umum tidak tersedia', 'customer_id null' );
		// customer_id 0.
		$this->expectInvalid( fn() => $svc->createDraft( $this->baseData( [ 'customer_id' => 0 ] ) ), 'penjualan umum tidak tersedia', 'customer_id 0' );

		global $wpdb;
		assert( count( $wpdb->tables['wp_sb_sales'] ) === 0, 'Tidak boleh ada dokumen penjualan yang tercipta tanpa pelanggan.' );
		echo "  [PASS] test_create_draft_without_customer_rejected\n";
	}

	private function test_create_draft_unknown_customer_rejected(): void {
		$this->seedMaster();
		$svc = $this->saleService();
		$this->expectInvalid(
			fn() => $svc->createDraft( $this->baseData( [ 'customer_id' => 999 ] ) ),
			'Pelanggan tidak ditemukan atau sudah nonaktif',
			'pelanggan tak dikenal'
		);
		echo "  [PASS] test_create_draft_unknown_customer_rejected\n";
	}

	private function test_create_draft_inactive_customer_rejected(): void {
		$this->seedMaster();
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 5, 'code' => 'PLG-0050', 'name' => 'Pelanggan Lama', 'is_active' => 0,
		] );
		$svc = $this->saleService();
		$this->expectInvalid(
			fn() => $svc->createDraft( $this->baseData( [ 'customer_id' => 5 ] ) ),
			'Pelanggan tidak ditemukan atau sudah nonaktif',
			'pelanggan nonaktif'
		);
		echo "  [PASS] test_create_draft_inactive_customer_rejected\n";
	}

	// ── Daftar cepat ─────────────────────────────────────────────────────────

	private function test_quick_register_validation(): void {
		$this->seedMaster();
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );

		$this->expectInvalid( fn() => $repo->createQuick( [ 'name' => '', 'address' => 'Jl. X', 'phone' => '0812' ] ), 'Nama pelanggan wajib diisi', 'nama kosong' );
		$this->expectInvalid( fn() => $repo->createQuick( [ 'name' => 'Budi', 'address' => '', 'phone' => '0812' ] ), 'Alamat pelanggan wajib diisi', 'alamat kosong' );
		$this->expectInvalid( fn() => $repo->createQuick( [ 'name' => 'Budi', 'address' => 'Jl. X', 'phone' => '' ] ), 'Telepon pelanggan wajib diisi', 'telepon kosong' );
		assert( count( $wpdb->tables['wp_sb_customers'] ) === 0, 'Daftar cepat yang tidak lengkap tidak boleh menyimpan pelanggan.' );
		echo "  [PASS] test_quick_register_validation\n";
	}

	private function test_quick_register_auto_code_sequence(): void {
		$this->seedMaster();
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );

		$first = $repo->createQuick( [ 'name' => 'Toko Maju', 'address' => 'Jl. Raya Setu No. 8, Bekasi', 'phone' => '081211112222' ] );
		$row   = $repo->find( $first );
		assert( $row !== null, 'Pelanggan daftar cepat harus tersimpan.' );
		assert( $row['code'] === 'PLG-0001', 'Kode otomatis pertama harus PLG-0001, dapat: ' . $row['code'] );
		assert( $row['address'] === 'Jl. Raya Setu No. 8, Bekasi', 'Alamat daftar cepat harus tersimpan lengkap.' );
		assert( $row['phone'] === '081211112222', 'Telepon daftar cepat harus tersimpan.' );

		$second = $repo->createQuick( [ 'name' => 'CV Lancar', 'address' => 'Jl. Industri No. 2, Cikarang', 'phone' => '081233334444' ] );
		assert( $repo->find( $second )['code'] === 'PLG-0002', 'Kode otomatis kedua harus PLG-0002.' );

		// Kode PLG manual yang lebih besar dihormati urutannya.
		$repo->create( [ 'code' => 'PLG-0007', 'name' => 'Manual Tujuh' ] );
		$third = $repo->createQuick( [ 'name' => 'PT Delapan', 'address' => 'Jl. Delapan No. 8', 'phone' => '081288889999' ] );
		assert( $repo->find( $third )['code'] === 'PLG-0008', 'Kode otomatis harus melanjutkan dari PLG terbesar (PLG-0008).' );
		echo "  [PASS] test_quick_register_auto_code_sequence\n";
	}

	// ── POS end-to-end ───────────────────────────────────────────────────────

	/**
	 * Jalankan handler AJAX POS dan tangkap payload JSON-nya.
	 * wp_send_json_* di harness melempar SB_Test_Json_Exception
	 * (mensimulasikan exit di WordPress nyata); handler POS mengirim
	 * respons sukses SETELAH try/catch agar eksepsi sukses itu tidak
	 * ditangkap catch lalu dibungkus lagi jadi respons error —
	 * keberhasilan dibaca langsung dari payload['success'].
	 */
	private function callPosAjax( callable $fn ): \SB_Test_Json_Exception {
		try {
			$fn();
		} catch ( \SB_Test_Json_Exception $e ) {
			return $e;
		}
		assert( false, 'Handler AJAX POS harus menjawab JSON.' );
		throw new \LogicException( 'unreachable' );
	}

	private function test_pos_quick_register_then_checkout_end_to_end(): void {
		$this->seedMaster( true );
		global $wpdb;

		// 1) Daftar cepat lewat endpoint POS.
		$_POST    = [ 'name' => 'Haji Udin', 'address' => 'Kp. Cijengkol RT 03/05, Setu, Bekasi', 'phone' => '081377778888' ];
		$_REQUEST = [ '_nonce' => 'nonce-sb_pos_customer_nonce' ];
		$e = $this->callPosAjax( fn() => PosFrontend::ajaxCustomerQuick() );
		assert( str_contains( (string) ( $e->payload['data']['message'] ?? '' ), '"success":true' ) || ( $e->payload['success'] ?? false ) === true,
			'Daftar cepat POS harus sukses. Payload: ' . wp_json_encode( $e->payload ) );

		$customers = array_values( $wpdb->tables['wp_sb_customers'] );
		assert( count( $customers ) === 1, ' Tepat satu pelanggan baru harus tercipta dari daftar cepat POS.' );
		$customer = $customers[0];
		assert( $customer['name'] === 'Haji Udin', 'Nama pelanggan POS harus tersimpan.' );
		assert( $customer['code'] === 'PLG-0001', 'Kode pelanggan POS harus otomatis PLG-0001.' );
		assert( $customer['address'] === 'Kp. Cijengkol RT 03/05, Setu, Bekasi', 'Alamat pelanggan POS harus tersimpan.' );
		$customer_id = (int) $customer['id'];

		// 2) Checkout POS memakai pelanggan baru itu — berhasil penuh.
		$shift_id = $this->openShift();
		$_POST = [
			'_nonce'         => 'nonce-sb_pos_checkout_nonce',
			'invoice_type'   => 'non_resmi',
			'customer_id'    => $customer_id,
			'warehouse_id'   => 1,
			'shift_id'       => $shift_id,
			'discount_amount' => 0,
			'payment_method' => 'tunai',
			'paid_amount'    => 100000,
			'idempotency_key' => 'pos-cust-170-e2e',
			'items'          => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'price_tier' => 'retail', 'discount_amount' => 0 ],
			],
		];
		$_REQUEST = $_POST;
		$e = $this->callPosAjax( fn() => PosFrontend::ajaxCheckout() );
		assert( ( $e->payload['success'] ?? false ) === true,
			'Checkout POS dengan pelanggan baru harus sukses. Payload: ' . wp_json_encode( $e->payload ) );

		$sales = array_values( $wpdb->tables['wp_sb_sales'] );
		assert( count( $sales ) === 1, 'Checkout harus membuat tepat satu dokumen penjualan.' );
		assert( (int) $sales[0]['customer_id'] === $customer_id, 'Dokumen harus terikat ke pelanggan hasil daftar cepat.' );
		assert( $sales[0]['status'] === 'lunas', 'Checkout tunai penuh harus lunas.' );
		echo "  [PASS] test_pos_quick_register_then_checkout_end_to_end\n";
	}

	private function test_pos_checkout_without_customer_rejected(): void {
		$this->seedMaster( true );
		global $wpdb;
		// Shift dibuka dulu agar penolakan datang dari validasi pelanggan
		// (bukan dari gerbang shift).
		$shift_id = $this->openShift();

		$_POST = [
			'_nonce'         => 'nonce-sb_pos_checkout_nonce',
			'invoice_type'   => 'non_resmi',
			'customer_id'    => '',
			'warehouse_id'   => 1,
			'shift_id'       => $shift_id,
			'discount_amount' => 0,
			'payment_method' => 'tunai',
			'paid_amount'    => 100000,
			'items'          => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'price_tier' => 'retail', 'discount_amount' => 0 ],
			],
		];
		$_REQUEST = $_POST;
		$e = $this->callPosAjax( fn() => PosFrontend::ajaxCheckout() );
		assert( ( $e->payload['success'] ?? true ) === false, 'Checkout POS tanpa pelanggan harus menjawab error.' );
		assert( str_contains( (string) ( $e->payload['data']['message'] ?? '' ), 'penjualan umum tidak tersedia' ),
			'Pesan penolakan POS harus pesan resmi pelanggan wajib. Payload: ' . wp_json_encode( $e->payload ) );
		assert( count( $wpdb->tables['wp_sb_sales'] ) === 0, 'Checkout tanpa pelanggan tidak boleh membuat dokumen.' );
		echo "  [PASS] test_pos_checkout_without_customer_rejected\n";
	}

	// ── Data lama ────────────────────────────────────────────────────────────

	private function test_legacy_sale_without_customer_still_prints_umum(): void {
		// Dokumen historis (dibuat sebelum 0.17.0) tanpa pelanggan:
		// tidak dimigrasikan, tetap terbaca & tercetak dengan "Umum".
		$items = [
			[ 'product_id' => 1, 'product_name' => 'Hollow Galvanis 40x40', 'product_thickness_mm' => 1.2, 'unit_id' => 1, 'unit_name' => 'Batang', 'qty' => 5, 'unit_price' => 50000, 'discount_amount' => 0, 'line_total' => 250000 ],
		];
		$store = [
			'store_name' => 'Sagara Baja', 'store_tagline' => '', 'store_address' => 'Setu, Bekasi',
			'store_phone' => '082127920930', 'store_email' => '', 'store_logo' => '',
		];
		$sale = [
			'doc_number' => 'NOT-NR/2026/00001', 'invoice_type' => 'non_resmi', 'sale_date' => '2026-11-20',
			'customer_id' => null, 'subtotal' => 250000, 'discount_amount' => 0, 'tax_amount' => 0,
			'grand_total' => 250000, 'paid_amount' => 250000, 'status' => 'lunas',
		];

		$invoice_html = ( new PdfInvoiceService() )->render( $sale, $items, [], $store, null, 'Dita' );
		assert( str_contains( $invoice_html, 'Umum' ), 'Invoice dokumen lama tanpa pelanggan harus tetap tercetak dengan fallback "Umum".' );

		$note = [
			'doc_number' => 'SJ-SB/2026/00001', 'sale_id' => 1, 'issued_at' => '2026-11-20 09:00:00',
			'vehicle_no' => 'B 9000 XX', 'driver_name' => 'Budi', 'notes' => '', 'status' => 'issued', 'created_by' => 1,
		];
		$sj_html = ( new DeliveryNotePrintService() )->render( $note, $sale, $items, $store, null, 'Dita' );
		assert( str_contains( $sj_html, 'Umum' ), 'Surat jalan dokumen lama tanpa pelanggan harus tetap tercetak dengan fallback "Umum".' );
		echo "  [PASS] test_legacy_sale_without_customer_still_prints_umum\n";
	}
}

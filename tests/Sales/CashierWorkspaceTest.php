<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Frontend\CashierWorkspaceFrontend;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Services\CashierDailyRecapService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;

/**
 * CashierWorkspaceTest — redesign meja kasir 0.17.89.
 *
 * Yang diuji:
 * - surat jalan ditahan sampai lunas, terbit sesudah lunas penuh;
 * - bukti bayar resmi bernomor (BB-SB/...) tepat saat pelunasan;
 * - bayar sebagian di kasir ditolak;
 * - kasir tidak bisa membuat penjualan via POS (shortcode + AJAX);
 * - marketing tidak melihat laba / tidak bisa membuka meja kasir;
 * - rekap harian: uang masuk per cara bayar, revenue, HPP, laba kotor,
 *   kasbon dan retur terpisah;
 * - absensi tetap tersedia untuk kasir (dan peran non-Admin lain).
 */
class CashierWorkspaceTest {

	private SaleService $sales;
	private DeliveryNoteService $notes;

	public function run(): void {
		$this->seed();
		$this->test_sj_blocked_before_payment();
		$this->test_sj_released_after_full_payment_and_receipt_numbered();
		$this->test_partial_payment_rejected_at_cashier();
		$this->test_cashier_cannot_create_sale_via_pos();
		$this->test_marketing_cannot_see_profit_or_cashier_workspace();
		$this->test_daily_recap_totals();
		$this->test_attendance_still_available_to_cashier();
	}

	private function seed(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_caps'] = [];
		$GLOBALS['_mock_logged_in'] = false;
		$GLOBALS['_mock_posts'] = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options'] = [];
		$GLOBALS['_mock_filters'] = [];

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [ 'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji', 'is_active' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'HLO-4040', 'name' => 'Hollow Galvanis 40x40', 'base_unit_id' => 1,
			'status' => 'active', 'cost_price' => 45000,
			'sell_price_retail' => 50000, 'sell_price_wholesale' => 45000, 'sell_price_project' => 40000,
		] );

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$this->sales = new SaleService( $wpdb, $numbering, $stock );
		$this->notes = new DeliveryNoteService( $wpdb, $numbering );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/KASIR-1789', 1, 45000, 'Stok Awal Testing' );
	}

	private function loginCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
		$GLOBALS['_mock_current_user_id'] = 1;
	}

	private function makeSale( int $qty = 2, int $unit_price = 50000 ): int {
		$id = $this->sales->createDraft( [
			'invoice_type' => 'non_resmi', 'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1,
			'cashier_user_id' => 1, 'customer_id' => 1, 'created_by' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => $qty, 'unit_price' => $unit_price, 'discount_amount' => 0 ] ],
		] );
		$this->sales->publish( $id );
		return $id;
	}

	private function test_sj_blocked_before_payment(): void {
		$id = $this->makeSale(); // 2 × 50.000 = 100.000, belum bayar.
		assert( $this->notes->findActiveBySale( $id ) === null, 'Surat jalan tidak boleh ikut terbit bersama invoice.' );
		$thrown = false;
		try {
			$this->notes->create( $id, [], 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
			assert( str_contains( $e->getMessage(), 'ditahan sampai penjualan' ), 'Pesan harus menyebut surat jalan ditahan sampai lunas. Dapat: ' . $e->getMessage() );
		}
		assert( $thrown, 'Surat jalan atas penjualan belum lunas harus ditolak.' );
		assert( $this->notes->listBySale( $id ) === [], 'Penolakan tidak boleh meninggalkan SJ.' );
		echo "  [PASS] test_sj_blocked_before_payment\n";
	}

	private function test_sj_released_after_full_payment_and_receipt_numbered(): void {
		$id = $this->makeSale();
		$this->sales->addPayment( $id, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );
		assert( $this->sales->find( $id )['status'] === 'lunas', 'Penjualan harus lunas sesudah bayar penuh.' );

		$receipt = $this->sales->receiptForSale( $id );
		assert( $receipt !== null && preg_match( '/^BB-SB\/\d{4}\/\d{5}$/', (string) ( $receipt['receipt_number'] ?? '' ) ) === 1, 'Bukti bayar harus bernomor BB-SB/<tahun>/<5 digit>. Dapat: ' . var_export( $receipt['receipt_number'] ?? null, true ) );
		assert( (int) ( $receipt['amount'] ?? 0 ) === 100000 && ( $receipt['method'] ?? '' ) === 'tunai', 'Bukti bayar harus memuat jumlah dan cara bayar pelunasan.' );

		$note = $this->notes->create( $id, [], 1 );
		assert( $note['status'] === 'issued', 'Surat jalan sesudah lunas harus terbit.' );
		assert( trim( (string) ( $note['driver_name'] ?? '' ) ) === '', 'Nama supir surat jalan harus kosong (ditulis tangan).' );
		echo "  [PASS] test_sj_released_after_full_payment_and_receipt_numbered\n";
	}

	private function test_partial_payment_rejected_at_cashier(): void {
		$id = $this->makeSale();
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		$thrown = null;
		try {
			SalesFrontend::processSalePayment( [ 'sale_id' => $id, 'amount' => 50000, 'method' => 'tunai' ] );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && str_contains( $thrown->getMessage(), 'harus lunas' ), 'Bayar sebagian di kasir harus ditolak. Dapat: ' . ( $thrown ? $thrown->getMessage() : 'tanpa error' ) );
		assert( (int) $this->sales->find( $id )['paid_amount'] === 0, 'Penolakan bayar sebagian tidak boleh mencatat pembayaran.' );
		assert( $this->sales->receiptForSale( $id ) === null, 'Penjualan belum lunas tidak boleh punya bukti bayar.' );
		echo "  [PASS] test_partial_payment_rejected_at_cashier\n";
	}

	private function test_cashier_cannot_create_sale_via_pos(): void {
		// Kasir murni: sb_process_sale tanpa sb_create_sales.
		$this->loginCaps( [ Capabilities::PROCESS_SALE, Capabilities::VIEW_SALES ] );
		assert( CashierWorkspaceFrontend::is_cashier_only_scope(), 'Kasir murni harus dikenali sebagai cashier-only scope.' );

		$html = PosFrontend::render_shortcode();
		assert( str_contains( $html, 'Kasir tidak berjualan di POS' ), 'Shortcode POS untuk kasir harus menampilkan penolakan, bukan katalog.' );
		assert( str_contains( $html, '/kasir/' ), 'Penolakan POS kasir harus menaut ke Meja Kasir.' );

		// AJAX checkout kasir ditolak JSON, tanpa dokumen baru.
		$before = count( (array) ( $GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->prefix . 'sb_sales' ] ?? [] ) );
		$_POST = [
			'_nonce' => 'nonce-sb_pos_checkout_nonce', 'invoice_type' => 'non_resmi',
			'sale_date' => date( 'Y-m-d' ), 'warehouse_id' => 1, 'customer_id' => 1,
			'items' => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000 ] ],
			'payment' => [ 'method' => 'tunai', 'amount' => 50000 ],
		];
		$_REQUEST = $_POST;
		$thrown = null;
		try {
			PosFrontend::ajaxCheckout();
		} catch ( \SB_Test_Json_Exception $e ) {
			$thrown = $e;
		}
		assert( $thrown !== null && ( $thrown->payload['success'] ?? true ) === false, 'AJAX checkout POS kasir harus menjawab JSON error.' );
		assert( str_contains( (string) ( $thrown->payload['data']['message'] ?? '' ), '/kasir/' ), 'Pesan penolakan AJAX harus mengarahkan ke Meja Kasir.' );
		$after = count( (array) ( $GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->prefix . 'sb_sales' ] ?? [] ) );
		assert( $after === $before, 'Checkout kasir yang ditolak tidak boleh membuat dokumen penjualan.' );
		echo "  [PASS] test_cashier_cannot_create_sale_via_pos\n";
	}

	private function test_marketing_cannot_see_profit_or_cashier_workspace(): void {
		$defs = Roles::get_role_definitions();
		assert( empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::VIEW_PROFIT ] ), 'Marketing tidak boleh memegang sb_view_profit.' );
		assert( ! empty( $defs[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::VIEW_PROFIT ] ), 'Kasir harus memegang sb_view_profit (rekap harian).' );

		// Marketing memakai POS penjualan: tidak punya sb_process_sale,
		// jadi meja kasir menolaknya.
		$marketing_caps = array_keys( array_filter( $defs[ Roles::ROLE_MARKETING ]['caps'] ) );
		$this->loginCaps( $marketing_caps );
		assert( ! CashierWorkspaceFrontend::is_cashier_scope(), 'Marketing tidak boleh masuk scope meja kasir.' );
		$html = CashierWorkspaceFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'Meja kasir harus menolak Marketing.' );
		echo "  [PASS] test_marketing_cannot_see_profit_or_cashier_workspace\n";
	}

	private function test_daily_recap_totals(): void {
		global $wpdb;
		// Data bersih: tes sebelumnya di kelas ini juga membayar tunai
		// hari ini dan akan ikut terhitung bila tidak di-reset.
		$this->seed();
		$today = SbTime::today(); // Zona toko (WIB), sama dengan cap payment_date.

		// Penjualan lunas tunai hari ini: 2 × 50.000 = 100.000,
		// HPP 2 × 45.000 = 90.000, laba kotor 10.000.
		$paid = $this->makeSale();
		$this->sales->addPayment( $paid, [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1 ] );

		// Penjualan kasbon tercatat hari ini (bukan uang masuk, terpisah).
		$kasbon_sale = $this->makeSale( 1, 50000 );
		$this->sales->addPayment( $kasbon_sale, [ 'method' => 'kasbon', 'amount' => 50000, 'created_by' => 1 ] );

		// Penjualan belum bayar: tidak masuk uang/revenue hari ini.
		$this->makeSale( 1, 50000 );

		$recap = ( new CashierDailyRecapService( $wpdb ) )->dailyRecap( $today );
		assert( (int) $recap['total_received'] === 100000, 'Uang masuk hari ini harus 100.000. Dapat: ' . $recap['total_received'] );
		assert( (int) $recap['received_by_method']['tunai'] === 100000, 'Uang tunai hari ini harus 100.000.' );
		assert( (int) $recap['lunas_count'] === 1, 'Hanya 1 penjualan lunas hari ini. Dapat: ' . $recap['lunas_count'] );
		assert( (int) $recap['revenue'] === 100000, 'Revenue lunas hari ini harus 100.000. Dapat: ' . $recap['revenue'] );
		assert( (int) $recap['cogs'] === 90000, 'HPP penjualan lunas harus 90.000. Dapat: ' . $recap['cogs'] );
		assert( (int) $recap['gross_profit'] === 10000, 'Laba kotor hari ini harus 10.000. Dapat: ' . $recap['gross_profit'] );
		assert( (int) $recap['kasbon_recorded'] === 50000 && (int) $recap['kasbon_count'] === 1, 'Kasbon tercatat terpisah 50.000 (1 baris).' );
		assert( ! isset( $recap['per_item'] ) && ! isset( $recap['items'] ), 'Rekap harian hanya total — tanpa rincian harga modal per barang.' );
		echo "  [PASS] test_daily_recap_totals\n";
	}

	private function test_attendance_still_available_to_cashier(): void {
		$defs = Roles::get_role_definitions();
		foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_MARKETING, Roles::ROLE_EMPLOYEE ] as $role ) {
			assert( ! empty( $defs[ $role ]['caps'][ Capabilities::RECORD_ATTENDANCE ] ), "{$role} wajib memegang sb_record_attendance (absensi wajib semua peran kecuali Admin)." );
		}
		assert( ! empty( $defs[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::SCAN_EMPLOYEE_QR ] ), 'Kasir wajib bisa scan QR absensi.' );

		$this->loginCaps( array_keys( array_filter( $defs[ Roles::ROLE_CASHIER ]['caps'] ) ) );
		$html = CashierWorkspaceFrontend::render_shortcode();
		assert( str_contains( $html, 'Absensi' ), 'Meja kasir harus memuat tab Absensi untuk kasir.' );
		assert( str_contains( $html, 'Antrean' ) && str_contains( $html, 'Dokumen' ) && str_contains( $html, 'Laba' ), 'Meja kasir harus memuat keempat tab: Antrean, Dokumen, Laba, Absensi.' );
		echo "  [PASS] test_attendance_still_available_to_cashier\n";
	}
}

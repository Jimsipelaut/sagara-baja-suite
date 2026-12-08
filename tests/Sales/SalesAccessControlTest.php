<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Admin\SalesAdmin;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * Pengetatan hak akses handler penjualan (0.17.6, temuan audit F2/F6).
 *
 * F2 — `PosFrontend::ajaxPrint()` sebelumnya hanya memeriksa nonce,
 * tanpa capability: siapa pun yang login dan memegang nonce bisa
 * mencetak invoice penjualan. Kini wajib `sb_view_sales` (pola yang
 * sama seperti `handlePrintInvoice`), dicek SEBELUM nonce.
 * Jalur sukses penuh (echo PDF + exit) tidak bisa dites di harness
 * karena `exit` mematikan runner — sebagai gantinya, tes membuktikan
 * gerbang capability dilewati dengan nonce tidak valid (gagal di
 * nonce, bukan di capability) dan penjualan tak dikenal (gagal di
 * pencarian, bukan di capability).
 *
 * F6 — `handleSaveCustomer` / `handleDeactivateCustomer` /
 * `handleMoveCustomer` sebelumnya dijaga `sb_view_sales` (baca),
 * padahal padanan front-end-nya memakai `sb_process_sale`; kini
 * ketiganya memakai `sb_process_sale`. `handleSaveSupplier`
 * memakai `sb_manage_purchasing`.
 */
class SalesAccessControlTest {
    private SalesAdmin $admin;
    private CustomerRepository $customers;
    private SupplierRepository $suppliers;

    public function run(): void {
        global $wpdb;
        $wpdb->reset();
        $this->customers = new CustomerRepository( $wpdb );
        $this->suppliers = new SupplierRepository( $wpdb );
        $numbering = new NumberingService( $wpdb );
        $stock     = new StockService( $wpdb );
        $journal   = new JournalService( $wpdb, $numbering );
        $this->admin = new SalesAdmin(
            new SaleService( $wpdb, $numbering, $stock, $journal ),
            new ShiftService( $wpdb ),
            new PdfInvoiceService(),
            $this->customers,
            $this->suppliers,
            new AuditLogger( $wpdb ),
            new SettingsRepository( $wpdb )
        );

        // F2 — cetak POS.
        $this->test_ajax_print_denied_without_cap();
        $this->test_ajax_print_denied_without_cap_even_with_invalid_nonce();
        $this->test_ajax_print_with_cap_reaches_nonce_check();
        $this->test_ajax_print_with_cap_reaches_sale_lookup();
        $this->test_ajax_print_role_matrix();

        // F6 — handler pelanggan & supplier.
        $this->test_role_matrix_f6();
        $this->test_save_customer_denied_for_marketing();
        $this->test_save_customer_allowed_for_cashier();
        $this->test_deactivate_customer_denied_for_marketing();
        $this->test_deactivate_customer_allowed_for_cashier();
        $this->test_move_customer_denied_for_marketing();
        $this->test_move_customer_denied_for_cashier();
        $this->test_move_customer_allowed_for_admin();
        $this->test_save_supplier_denied_for_warehouse();
        $this->test_save_supplier_denied_for_finance();
        $this->test_save_supplier_allowed_for_marketing();
    }

    private function reset_request(): void {
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        $GLOBALS['_mock_caps'] = [];
        $GLOBALS['_mock_redirect_url'] = null;
        // Isolasi antar metode: tiap tes mulai dari database kosong.
        // Dulu tes "allowed" selalu gagal sebelum menyimpan, jadi benih
        // PLG-0001 tidak pernah bertabrakan; kini tes itu berhasil
        // menyimpan, dan benih berikutnya dengan kode yang sama akan
        // ditolak repository sebagai duplikat.
        $GLOBALS['wpdb']->reset();
    }

    private function expect_wp_die( callable $handler, string $contains ): void {
        try {
            $handler();
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( str_contains( $e->getMessage(), $contains ), 'Pesan wp_die harus memuat "' . $contains . '". Didapat: ' . $e->getMessage() );
            return;
        }
        assert( false, 'Handler harus ditolak dengan wp_die ("' . $contains . '").' );
    }

    private function expect_redirect( callable $handler ): string {
        try {
            $handler();
        } catch ( \SB_Test_Redirect_Exception $e ) {
            return $e->url;
        }
        assert( false, 'Handler harus redirect.' );
        return '';
    }

    private function redirect_params( string $url ): array {
        $params = [];
        $query = parse_url( $url, PHP_URL_QUERY );
        if ( is_string( $query ) ) {
            parse_str( $query, $params );
        }
        return $params;
    }

    private function valid_nonce( string $action ): void {
        $_REQUEST['_wpnonce'] = wp_create_nonce( $action );
    }

    private function seed_customer( string $code = 'PLG-0001' ): int {
        return $this->customers->create( [
            'code' => $code, 'name' => 'Pelanggan Uji',
            'phone' => '081200000001', 'address' => 'Jl. Uji No. 1',
        ] );
    }

    // ── F2 ───────────────────────────────────────────────────────────────────

    public function test_ajax_print_denied_without_cap(): void {
        $this->reset_request();
        $_GET['id'] = 1;
        $_GET['_nonce'] = wp_create_nonce( 'sb_pos_checkout_nonce' );

        $this->expect_wp_die( [ PosFrontend::class, 'ajaxPrint' ], 'Akses ditolak.' );
        echo "  [PASS] test_ajax_print_denied_without_cap\n";
    }

    public function test_ajax_print_denied_without_cap_even_with_invalid_nonce(): void {
        $this->reset_request();
        $_GET['id'] = 1;
        $_GET['_nonce'] = 'nonce-salah';

        // Capability dicek SEBELUM nonce: tanpa cap, penolakan harus
        // menyebut akses, bukan nonce.
        $this->expect_wp_die( [ PosFrontend::class, 'ajaxPrint' ], 'Akses ditolak.' );
        echo "  [PASS] test_ajax_print_denied_without_cap_even_with_invalid_nonce\n";
    }

    public function test_ajax_print_with_cap_reaches_nonce_check(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_SALES => true ];
        $_GET['id'] = 1;
        $_GET['_nonce'] = 'nonce-salah';

        $this->expect_wp_die( [ PosFrontend::class, 'ajaxPrint' ], 'nonce invalid' );
        echo "  [PASS] test_ajax_print_with_cap_reaches_nonce_check\n";
    }

    public function test_ajax_print_with_cap_reaches_sale_lookup(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_SALES => true ];
        $_GET['id'] = 999;
        $_GET['_nonce'] = wp_create_nonce( 'sb_pos_checkout_nonce' );

        $this->expect_wp_die( [ PosFrontend::class, 'ajaxPrint' ], 'Transaksi tidak ditemukan.' );
        echo "  [PASS] test_ajax_print_with_cap_reaches_sale_lookup\n";
    }

    public function test_ajax_print_role_matrix(): void {
        $roles = Roles::get_role_definitions();

        assert( ! empty( $roles[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::VIEW_SALES ] ), 'Gagal: Marketing memegang sb_view_sales sehingga boleh mencetak invoice POS.' );
        assert( ! empty( $roles[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::VIEW_SALES ] ), 'Gagal: Kasir memegang sb_view_sales sehingga boleh mencetak invoice POS.' );
        assert( empty( $roles[ Roles::ROLE_EMPLOYEE ]['caps'][ Capabilities::VIEW_SALES ] ), 'Pelanggaran: Karyawan biasa tidak boleh memegang sb_view_sales.' );
        assert( empty( $roles[ Roles::ROLE_WAREHOUSE ]['caps'][ Capabilities::VIEW_SALES ] ), 'Pelanggaran: Gudang tidak boleh memegang sb_view_sales.' );
        echo "  [PASS] test_ajax_print_role_matrix\n";
    }

    // ── F6 ───────────────────────────────────────────────────────────────────

    public function test_role_matrix_f6(): void {
        $roles = Roles::get_role_definitions();

        // Marketing: lihat penjualan ya, proses penjualan tidak.
        assert( ! empty( $roles[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::VIEW_SALES ] ), 'Gagal: Marketing harus memegang sb_view_sales.' );
        assert( empty( $roles[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::PROCESS_SALE ] ), 'Pelanggaran: Marketing tidak boleh memegang sb_process_sale.' );
        // Marketing BOLEH kelola supplier (memegang sb_manage_purchasing).
        assert( ! empty( $roles[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::MANAGE_PURCHASING ] ), 'Gagal: Marketing harus memegang sb_manage_purchasing.' );
        // Gudang & keuangan: lihat pembelian ya, kelola pembelian tidak.
        foreach ( [ Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE ] as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::VIEW_PURCHASING ] ), "Gagal: {$role} harus memegang sb_view_purchasing." );
            assert( empty( $roles[ $role ]['caps'][ Capabilities::MANAGE_PURCHASING ] ), "Pelanggaran: {$role} tidak boleh memegang sb_manage_purchasing." );
        }
        // Kasir memegang sb_process_sale.
        assert( ! empty( $roles[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::PROCESS_SALE ] ), 'Gagal: Kasir harus memegang sb_process_sale.' );
        echo "  [PASS] test_role_matrix_f6\n";
    }

    public function test_save_customer_denied_for_marketing(): void {
        $this->reset_request();
        // Marketing: punya sb_view_sales, tanpa sb_process_sale.
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_SALES => true ];
        $this->valid_nonce( 'sb_save_customer' );
        $_POST = [
            'customer_id' => 0, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
            'phone' => '081200000001', 'address' => 'Jl. Uji No. 1',
            'credit_limit' => 0, 'is_special' => '0', 'discount_pct' => 0,
        ];

        $this->expect_wp_die( [ $this->admin, 'handleSaveCustomer' ], 'Akses ditolak.' );
        assert( $this->customers->findByCode( 'PLG-0001' ) === null, 'Pelanggan tidak boleh tersimpan saat ditolak.' );
        echo "  [PASS] test_save_customer_denied_for_marketing\n";
    }

    public function test_save_customer_allowed_for_cashier(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $this->valid_nonce( 'sb_save_customer' );
        $_POST = [
            'customer_id' => 0, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
            'phone' => '081200000001', 'address' => 'Jl. Uji No. 1',
            'credit_limit' => 0, 'is_special' => '0', 'discount_pct' => 0,
        ];

        $url = $this->expect_redirect( [ $this->admin, 'handleSaveCustomer' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Redirect sukses harus membawa saved=1. URL: ' . $url );
        assert( $this->customers->findByCode( 'PLG-0001' ) !== null, 'Pelanggan harus tersimpan untuk pemegang sb_process_sale.' );
        echo "  [PASS] test_save_customer_allowed_for_cashier\n";
    }

    public function test_deactivate_customer_denied_for_marketing(): void {
        $this->reset_request();
        $id = $this->seed_customer();
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_SALES => true ];
        $this->valid_nonce( 'sb_deactivate_customer' );
        $_POST = [ 'customer_id' => $id ];

        $this->expect_wp_die( [ $this->admin, 'handleDeactivateCustomer' ], 'Akses ditolak.' );
        $customer = $this->customers->find( $id );
        assert( (int) ( $customer['is_active'] ?? 1 ) === 1, 'Pelanggan tidak boleh dinonaktifkan saat ditolak.' );
        echo "  [PASS] test_deactivate_customer_denied_for_marketing\n";
    }

    public function test_deactivate_customer_allowed_for_cashier(): void {
        $this->reset_request();
        $id = $this->seed_customer();
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $this->valid_nonce( 'sb_deactivate_customer' );
        $_POST = [ 'customer_id' => $id ];

        $url = $this->expect_redirect( [ $this->admin, 'handleDeactivateCustomer' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Redirect sukses harus membawa saved=1. URL: ' . $url );
        $customer = $this->customers->find( $id );
        assert( (int) ( $customer['is_active'] ?? 1 ) === 0, 'Pelanggan harus nonaktif untuk pemegang sb_process_sale.' );
        echo "  [PASS] test_deactivate_customer_allowed_for_cashier\n";
    }

    public function test_move_customer_denied_for_marketing(): void {
        $this->reset_request();
        $id = $this->seed_customer();
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_SALES => true ];
        $this->valid_nonce( 'sb_move_customer' );
        $_POST = [ 'customer_id' => $id, 'target' => 'special' ];

        $this->expect_wp_die( [ $this->admin, 'handleMoveCustomer' ], 'Akses ditolak.' );
        $customer = $this->customers->find( $id );
        assert( (int) ( $customer['is_special'] ?? 0 ) === 0, 'Jenis pelanggan tidak boleh berubah saat ditolak.' );
        echo "  [PASS] test_move_customer_denied_for_marketing\n";
    }

    public function test_move_customer_denied_for_cashier(): void {
        // K4 (0.17.13): kasir (sb_process_sale saja) tidak lagi boleh
        // memindah pelanggan jadi Mitra — butuh sb_manage_special_customers.
        $this->reset_request();
        $id = $this->seed_customer();
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $this->valid_nonce( 'sb_move_customer' );
        $_POST = [ 'customer_id' => $id, 'target' => 'special' ];

        $this->expect_wp_die( [ $this->admin, 'handleMoveCustomer' ], 'hanya boleh Owner/Admin' );
        $customer = $this->customers->find( $id );
        assert( (int) ( $customer['is_special'] ?? 0 ) === 0, 'Jenis pelanggan tidak boleh berubah untuk kasir.' );
        echo "  [PASS] test_move_customer_denied_for_cashier\n";
    }

    public function test_move_customer_allowed_for_admin(): void {
        $this->reset_request();
        $id = $this->seed_customer();
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true, Capabilities::MANAGE_SPECIAL_CUSTOMERS => true ];
        $this->valid_nonce( 'sb_move_customer' );
        $_POST = [ 'customer_id' => $id, 'target' => 'special' ];

        $url = $this->expect_redirect( [ $this->admin, 'handleMoveCustomer' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Redirect sukses harus membawa saved=1. URL: ' . $url );
        $customer = $this->customers->find( $id );
        assert( (int) ( $customer['is_special'] ?? 0 ) === 1, 'Pelanggan harus pindah ke Khusus untuk pemegang sb_manage_special_customers.' );
        echo "  [PASS] test_move_customer_allowed_for_admin\n";
    }

    public function test_save_supplier_denied_for_warehouse(): void {
        $this->reset_request();
        // Gudang: punya sb_view_purchasing, tanpa sb_manage_purchasing.
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_PURCHASING => true ];
        $this->valid_nonce( 'sb_save_supplier' );
        $_POST = [
            'code' => 'SUP-001', 'name' => 'Supplier Uji',
            'phone' => '081200000002', 'address' => 'Jl. Uji No. 2',
        ];

        $this->expect_wp_die( [ $this->admin, 'handleSaveSupplier' ], 'Akses ditolak.' );
        assert( $this->suppliers->findByCode( 'SUP-001' ) === null, 'Supplier tidak boleh tersimpan saat ditolak.' );
        echo "  [PASS] test_save_supplier_denied_for_warehouse\n";
    }

    public function test_save_supplier_denied_for_finance(): void {
        $this->reset_request();
        // Keuangan: punya sb_view_purchasing, tanpa sb_manage_purchasing.
        $GLOBALS['_mock_caps'] = [ Capabilities::VIEW_PURCHASING => true ];
        $this->valid_nonce( 'sb_save_supplier' );
        $_POST = [
            'code' => 'SUP-001', 'name' => 'Supplier Uji',
            'phone' => '081200000002', 'address' => 'Jl. Uji No. 2',
        ];

        $this->expect_wp_die( [ $this->admin, 'handleSaveSupplier' ], 'Akses ditolak.' );
        assert( $this->suppliers->findByCode( 'SUP-001' ) === null, 'Supplier tidak boleh tersimpan saat ditolak.' );
        echo "  [PASS] test_save_supplier_denied_for_finance\n";
    }

    public function test_save_supplier_allowed_for_marketing(): void {
        $this->reset_request();
        // Marketing memegang sb_manage_purchasing (buat/ubah/setujui PO).
        $GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_PURCHASING => true ];
        $this->valid_nonce( 'sb_save_supplier' );
        $_POST = [
            'code' => 'SUP-001', 'name' => 'Supplier Uji',
            'phone' => '081200000002', 'address' => 'Jl. Uji No. 2',
        ];

        $url = $this->expect_redirect( [ $this->admin, 'handleSaveSupplier' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Redirect sukses harus membawa saved=1. URL: ' . $url );
        assert( $this->suppliers->findByCode( 'SUP-001' ) !== null, 'Supplier harus tersimpan untuk pemegang sb_manage_purchasing.' );
        echo "  [PASS] test_save_supplier_allowed_for_marketing\n";
    }
}

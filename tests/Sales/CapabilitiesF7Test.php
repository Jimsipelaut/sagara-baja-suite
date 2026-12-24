<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Admin\SalesAdmin;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * Capability mati temuan audit F7 (0.17.6, GRUP 4).
 *
 * Keputusan per cap (rincian + alasan di PROGRESS.md §6 0.17.6):
 * - sb_create_sales — SAMBUNG (gerbang OR dengan sb_process_sale) ke
 *   checkout POS, halaman + handler draft wp-admin.
 * - sb_create_invoice_resmi / sb_create_nota_nonresmi — SAMBUNG
 *   (gerbang OR dengan sb_process_sale) ke kedua titik pembuatan
 *   penjualan, dipilih menurut invoice_type yang diminta.
 * - sb_void_transaction — SAMBUNG (gerbang OR dengan sb_process_sale)
 *   ke void penjualan wp-admin, front-end admin-post, dan AJAX.
 * - sb_approve_stock_opname — HAPUS di 0.17.6 (tidak ada handler
 *   yang memanggil StockOpnameService); DISAMBUNGKAN LAGI di
 *   0.17.52 saat UI stock opname dibangun (persetujuan Owner/Admin).
 * - sb_view_own_data — CADANGKAN: tetap ada, belum diwujudkan
 *   (bukan filter absensi — F4 dibatalkan user).
 *
 * Pola bukti gerbang mengikuti SalesAccessControlTest (F2/F6):
 * jalur sukses penuh yang memakai exit tidak dites; gerbang
 * capability dibuktikan lewat penolakan tanpa cap dan lewat
 * "sampai ke cek nonce" (nonce tidak valid) bagi pemegang cap.
 */
class CapabilitiesF7Test {
    private SalesAdmin $admin;
    // 0.17.11: checkout POS wajib shift terbuka (gerbang server) — shift
    // kasir 1 gudang 1 dibuka di seed_pos, ID-nya dipakai payload checkout.
    private int $shift_id = 0;

    public function run(): void {
        global $wpdb;
        $wpdb->reset();
        $this->seed_pos( $wpdb );

        $customers = new CustomerRepository( $wpdb );
        $suppliers = new SupplierRepository( $wpdb );
        $numbering = new NumberingService( $wpdb );
        $stock     = new StockService( $wpdb );
        $journal   = new JournalService( $wpdb, $numbering );
        $this->admin = new SalesAdmin(
            new SaleService( $wpdb, $numbering, $stock, $journal ),
            new ShiftService( $wpdb ),
            new PdfInvoiceService(),
            $customers,
            $suppliers,
            new AuditLogger( $wpdb ),
            new SettingsRepository( $wpdb )
        );

        // Matriks peran.
        $this->test_create_sales_holders();
        $this->test_invoice_caps_holders();
        $this->test_void_cap_holders_only_owner_admin();
        $this->test_view_own_data_reserved_unchanged();
        $this->test_approve_stock_opname_reconnected();

        // Draft penjualan wp-admin (sb_create_sales + cap jenis).
        $this->test_draft_denied_without_any_create_cap();
        $this->test_draft_denied_resmi_without_invoice_cap();
        $this->test_draft_reaches_nonce_with_create_caps();
        $this->test_draft_reaches_nonce_with_process_sale_only();

        // Void penjualan wp-admin.
        $this->test_void_denied_without_caps();
        $this->test_void_reaches_nonce_with_void_cap_only();
        $this->test_void_reaches_nonce_with_process_sale_only();

        // Checkout POS.
        $this->test_checkout_denied_without_caps();
        $this->test_checkout_allowed_with_create_sales_and_nota_cap();
        $this->test_checkout_denied_resmi_without_invoice_cap();
        $this->test_checkout_resmi_allowed_with_invoice_cap();
        $this->test_checkout_allowed_with_process_sale_only();

        // Void penjualan front-end (admin-post + AJAX).
        $this->test_fe_void_denied_without_caps();
        $this->test_fe_void_reaches_nonce_with_void_cap_only();
        $this->test_ajax_sale_void_denied_without_caps();
        $this->test_ajax_sale_void_reaches_nonce_with_void_cap_only();
        $this->test_ajax_sale_void_reaches_nonce_with_process_sale_only();
    }

    // ── Setup ────────────────────────────────────────────────────────────────

    private function seed_pos( $wpdb ): void {
        ( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
        $wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
        $wpdb->insert( $wpdb->prefix . 'sb_customers', [
            'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
            'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
        ] );
        $wpdb->insert( $wpdb->prefix . 'sb_products', [
            'id'                   => 1,
            'sku'                  => 'BJA-001',
            'name'                 => 'Besi Beton Polos 8mm',
            'base_unit_id'         => 1,
            'status'               => 'active',
            'sell_price_retail'    => 50000,
            'sell_price_wholesale' => 45000,
            'sell_price_project'   => 40000,
        ] );
        $stock = new StockService( $wpdb );
        $stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/F7-001', 1, 45000, 'Stok awal uji F7' );
        $this->shift_id = ( new ShiftService( $wpdb ) )->open( 1, 1, 0 );
    }

    private function reset_request(): void {
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        $GLOBALS['_mock_caps'] = [];
        $GLOBALS['_mock_redirect_url'] = null;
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

    private function expect_json_error( callable $handler, string $contains ): \SB_Test_Json_Exception {
        try {
            $handler();
        } catch ( \SB_Test_Json_Exception $e ) {
            assert( ( $e->payload['success'] ?? true ) === false, 'Respons JSON harus error. Payload: ' . wp_json_encode( $e->payload ) );
            assert( str_contains( (string) ( $e->payload['data']['message'] ?? '' ), $contains ), 'Pesan JSON harus memuat "' . $contains . '". Payload: ' . wp_json_encode( $e->payload ) );
            return $e;
        }
        assert( false, 'Handler harus menjawab JSON error ("' . $contains . '").' );
        throw new \LogicException( 'unreachable' );
    }

    private function call_pos_ajax( callable $fn ): \SB_Test_Json_Exception {
        try {
            $fn();
        } catch ( \SB_Test_Json_Exception $e ) {
            return $e;
        }
        assert( false, 'Handler AJAX POS harus menjawab JSON.' );
        throw new \LogicException( 'unreachable' );
    }

    private function checkout_post( string $invoice_type ): array {
        return [
            '_nonce'          => 'nonce-sb_pos_checkout_nonce',
            'invoice_type'    => $invoice_type,
            'customer_id'     => 1,
            'warehouse_id'    => 1,
            'shift_id'        => $this->shift_id,
            'discount_amount' => 0,
            'payment_method'  => 'tunai',
            'paid_amount'     => 100000,
            'idempotency_key' => 'pos-f7-' . $invoice_type . '-' . uniqid(),
            'items'           => [
                [ 'product_id' => 1, 'unit_id' => 1, 'qty' => 1, 'unit_price' => 50000, 'price_tier' => 'retail', 'discount_amount' => 0 ],
            ],
        ];
    }

    private function sales_count(): int {
        global $wpdb;
        return count( $wpdb->tables['wp_sb_sales'] );
    }

    // ── Matriks peran ────────────────────────────────────────────────────────

    private function test_create_sales_holders(): void {
        $roles = Roles::get_role_definitions();

        // 0.17.89: kasir tidak lagi membuat penjualan.
        foreach ( [ Roles::ROLE_OWNER, Roles::ROLE_ADMIN, Roles::ROLE_MARKETING ] as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::CREATE_SALES ] ), "Gagal: {$role} wajib memegang sb_create_sales." );
        }
        assert( empty( $roles[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::CREATE_SALES ] ), "Pelanggaran: kasir tidak boleh memegang sb_create_sales." );
        foreach ( [ Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::CREATE_SALES ] ), "Pelanggaran: {$role} tidak boleh memegang sb_create_sales." );
        }
        echo "  [PASS] test_create_sales_holders\n";
    }

    private function test_invoice_caps_holders(): void {
        $roles = Roles::get_role_definitions();

        foreach ( [ Roles::ROLE_OWNER, Roles::ROLE_ADMIN, Roles::ROLE_FINANCE, Roles::ROLE_MARKETING ] as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::CREATE_INVOICE_RESMI ] ), "Gagal: {$role} wajib memegang sb_create_invoice_resmi." );
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::CREATE_NOTA_NONRESMI ] ), "Gagal: {$role} wajib memegang sb_create_nota_nonresmi." );
        }
        foreach ( [ Roles::ROLE_WAREHOUSE, Roles::ROLE_EMPLOYEE ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::CREATE_INVOICE_RESMI ] ), "Pelanggaran: {$role} tidak boleh memegang sb_create_invoice_resmi." );
            assert( empty( $roles[ $role ]['caps'][ Capabilities::CREATE_NOTA_NONRESMI ] ), "Pelanggaran: {$role} tidak boleh memegang sb_create_nota_nonresmi." );
        }
        echo "  [PASS] test_invoice_caps_holders\n";
    }

    private function test_void_cap_holders_only_owner_admin(): void {
        $roles = Roles::get_role_definitions();

        // 0.17.61: batalkan penjualan hanya Ramdan (Owner) + kasir.
        foreach ( [ Roles::ROLE_OWNER, Roles::ROLE_CASHIER ] as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::VOID_TRANSACTION ] ), "Gagal: {$role} wajib memegang sb_void_transaction." );
        }
        foreach ( [ Roles::ROLE_ADMIN, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::VOID_TRANSACTION ] ), "Pelanggaran: {$role} tidak boleh memegang sb_void_transaction." );
        }
        echo "  [PASS] test_void_cap_holders_only_owner_admin\n";
    }

    private function test_view_own_data_reserved_unchanged(): void {
        $roles = Roles::get_role_definitions();

        // DICADANGKAN, bukan dihapus: semua peran yang memegangnya
        // sebelum 0.17.6 tetap memegangnya; cap belum diwujudkan di
        // handler mana pun.
        foreach ( [ Roles::ROLE_OWNER, Roles::ROLE_ADMIN, Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING ] as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::VIEW_OWN_DATA ] ), "Gagal: {$role} wajib tetap memegang sb_view_own_data (dicadangkan)." );
        }
        assert( in_array( Capabilities::VIEW_OWN_DATA, Roles::get_all_capabilities(), true ), 'Gagal: sb_view_own_data wajib tetap terdaftar di Capabilities.' );
        echo "  [PASS] test_view_own_data_reserved_unchanged\n";
    }

    private function test_approve_stock_opname_reconnected(): void {
        // 0.17.52: UI stock opname ada — cap persetujuan terdaftar
        // lagi dan hanya Owner (semua cap) + Admin yang memegangnya;
        // Gudang membuat draf lewat sb_manage_inventory, bukan
        // menyetujui opnamenya sendiri.
        assert( in_array( 'sb_approve_stock_opname', Roles::get_all_capabilities(), true ), 'sb_approve_stock_opname harus terdaftar di Capabilities sejak UI opname 0.17.52.' );
        $roles = Roles::get_role_definitions();
        foreach ( [ Roles::ROLE_OWNER, Roles::ROLE_ADMIN ] as $role ) {
            assert( ! empty( $roles[ $role ]['caps'][ Capabilities::APPROVE_STOCK_OPNAME ] ), "Gagal: {$role} wajib memegang sb_approve_stock_opname." );
        }
        foreach ( [ Roles::ROLE_CASHIER, Roles::ROLE_WAREHOUSE, Roles::ROLE_FINANCE, Roles::ROLE_EMPLOYEE, Roles::ROLE_MARKETING, Roles::ROLE_DRIVER, Roles::ROLE_KENEK ] as $role ) {
            assert( empty( $roles[ $role ]['caps'][ Capabilities::APPROVE_STOCK_OPNAME ] ), "Pelanggaran: {$role} tidak boleh memegang sb_approve_stock_opname." );
        }
        echo "  [PASS] test_approve_stock_opname_reconnected\n";
    }

    // ── Draft penjualan wp-admin ─────────────────────────────────────────────

    private function test_draft_denied_without_any_create_cap(): void {
        $this->reset_request();
        $_POST = [ 'invoice_type' => 'non_resmi' ];

        $this->expect_wp_die( [ $this->admin, 'handleSaleDraft' ], 'Akses ditolak.' );
        echo "  [PASS] test_draft_denied_without_any_create_cap\n";
    }

    private function test_draft_denied_resmi_without_invoice_cap(): void {
        $this->reset_request();
        // Hanya sb_create_sales (tanpa cap jenis): nota boleh, invoice
        // resmi tidak.
        $GLOBALS['_mock_caps'] = [ Capabilities::CREATE_SALES => true ];
        $_POST = [ 'invoice_type' => 'resmi' ];

        $this->expect_wp_die( [ $this->admin, 'handleSaleDraft' ], 'Akses ditolak.' );
        echo "  [PASS] test_draft_denied_resmi_without_invoice_cap\n";
    }

    private function test_draft_reaches_nonce_with_create_caps(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::CREATE_SALES => true, Capabilities::CREATE_NOTA_NONRESMI => true ];
        $_POST = [ 'invoice_type' => 'non_resmi' ];

        // Tanpa nonce: lolos kedua gerbang, gagal di nonce.
        $this->expect_wp_die( [ $this->admin, 'handleSaleDraft' ], 'Nonce tidak valid.' );
        echo "  [PASS] test_draft_reaches_nonce_with_create_caps\n";
    }

    private function test_draft_reaches_nonce_with_process_sale_only(): void {
        $this->reset_request();
        // Jalur lama tetap jalan: sb_process_sale saja (tanpa cap
        // spesifik) sampai ke cek nonce, untuk kedua jenis dokumen.
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $_POST = [ 'invoice_type' => 'resmi' ];

        $this->expect_wp_die( [ $this->admin, 'handleSaleDraft' ], 'Nonce tidak valid.' );
        echo "  [PASS] test_draft_reaches_nonce_with_process_sale_only\n";
    }

    // ── Void penjualan wp-admin ──────────────────────────────────────────────

    private function test_void_denied_without_caps(): void {
        $this->reset_request();
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji tolak' ];

        $this->expect_wp_die( [ $this->admin, 'handleSaleVoid' ], 'Akses ditolak.' );
        echo "  [PASS] test_void_denied_without_caps\n";
    }

    private function test_void_reaches_nonce_with_void_cap_only(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::VOID_TRANSACTION => true ];
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji cap void' ];

        $this->expect_wp_die( [ $this->admin, 'handleSaleVoid' ], 'Nonce tidak valid.' );
        echo "  [PASS] test_void_reaches_nonce_with_void_cap_only\n";
    }

    private function test_void_reaches_nonce_with_process_sale_only(): void {
        $this->reset_request();
        // 0.17.61: sb_process_sale saja tidak cukup void.
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji kasir void' ];

        $this->expect_wp_die( [ $this->admin, 'handleSaleVoid' ], 'Akses ditolak' );
        echo "  [PASS] test_void_reaches_nonce_with_process_sale_only\n";
    }

    // ── Checkout POS ─────────────────────────────────────────────────────────

    private function test_checkout_denied_without_caps(): void {
        $this->reset_request();
        $_POST = $this->checkout_post( 'non_resmi' );
        $_REQUEST = $_POST;
        $before = $this->sales_count();

        $this->expect_json_error( fn() => PosFrontend::ajaxCheckout(), 'Akses ditolak.' );
        assert( $this->sales_count() === $before, 'Checkout yang ditolak tidak boleh membuat dokumen.' );
        echo "  [PASS] test_checkout_denied_without_caps\n";
    }

    private function test_checkout_allowed_with_create_sales_and_nota_cap(): void {
        $this->reset_request();
        // Pemegang sb_create_sales + sb_create_nota_nonresmi saja
        // (tanpa sb_process_sale / sb_access_pos) boleh checkout nota.
        $GLOBALS['_mock_caps'] = [ Capabilities::CREATE_SALES => true, Capabilities::CREATE_NOTA_NONRESMI => true ];
        $_POST = $this->checkout_post( 'non_resmi' );
        $_REQUEST = $_POST;
        $before = $this->sales_count();

        $e = $this->call_pos_ajax( fn() => PosFrontend::ajaxCheckout() );
        assert( ( $e->payload['success'] ?? false ) === true, 'Checkout nota dengan cap spesifik harus sukses. Payload: ' . wp_json_encode( $e->payload ) );
        assert( $this->sales_count() === $before + 1, 'Checkout harus membuat tepat satu dokumen penjualan.' );
        echo "  [PASS] test_checkout_allowed_with_create_sales_and_nota_cap\n";
    }

    private function test_checkout_denied_resmi_without_invoice_cap(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::CREATE_SALES => true, Capabilities::CREATE_NOTA_NONRESMI => true ];
        $_POST = $this->checkout_post( 'resmi' );
        $_REQUEST = $_POST;
        $before = $this->sales_count();

        $this->expect_json_error( fn() => PosFrontend::ajaxCheckout(), 'Akses ditolak.' );
        assert( $this->sales_count() === $before, 'Checkout resmi yang ditolak tidak boleh membuat dokumen.' );
        echo "  [PASS] test_checkout_denied_resmi_without_invoice_cap\n";
    }

    private function test_checkout_resmi_allowed_with_invoice_cap(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::CREATE_SALES => true, Capabilities::CREATE_INVOICE_RESMI => true ];
        $_POST = $this->checkout_post( 'resmi' );
        $_REQUEST = $_POST;
        $before = $this->sales_count();

        $e = $this->call_pos_ajax( fn() => PosFrontend::ajaxCheckout() );
        assert( ( $e->payload['success'] ?? false ) === true, 'Checkout resmi dengan cap spesifik harus sukses. Payload: ' . wp_json_encode( $e->payload ) );
        assert( $this->sales_count() === $before + 1, 'Checkout harus membuat tepat satu dokumen penjualan.' );
        echo "  [PASS] test_checkout_resmi_allowed_with_invoice_cap\n";
    }

    // 0.17.89: sb_process_sale saja = kasir murni — kasir TIDAK
    // berjualan di POS; checkout ditolak dan diarahkan ke /kasir/.
    private function test_checkout_allowed_with_process_sale_only(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $_POST = $this->checkout_post( 'resmi' );
        $_REQUEST = $_POST;
        $before = $this->sales_count();

        $e = $this->call_pos_ajax( fn() => PosFrontend::ajaxCheckout() );
        assert( ( $e->payload['success'] ?? false ) === false, 'Checkout POS dengan sb_process_sale saja harus ditolak (kasir). Payload: ' . wp_json_encode( $e->payload ) );
        assert( str_contains( (string) ( $e->payload['data']['message'] ?? '' ), '/kasir/' ), 'Penolakan kasir harus mengarahkan ke Meja Kasir.' );
        assert( $this->sales_count() === $before, 'Checkout kasir yang ditolak tidak boleh membuat dokumen.' );

        // Dengan sb_create_sales (penjual), checkout tetap sukses.
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true, Capabilities::CREATE_SALES => true ];
        $e = $this->call_pos_ajax( fn() => PosFrontend::ajaxCheckout() );
        assert( ( $e->payload['success'] ?? false ) === true, 'Checkout resmi dengan sb_process_sale + sb_create_sales harus sukses. Payload: ' . wp_json_encode( $e->payload ) );
        assert( $this->sales_count() === $before + 1, 'Checkout harus membuat tepat satu dokumen penjualan.' );
        echo "  [PASS] test_checkout_allowed_with_process_sale_only\n";
    }

    // ── Void penjualan front-end ─────────────────────────────────────────────

    private function test_fe_void_denied_without_caps(): void {
        $this->reset_request();
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji tolak' ];

        $this->expect_wp_die( [ SalesFrontend::class, 'handleSaleVoid' ], 'Akses ditolak.' );
        echo "  [PASS] test_fe_void_denied_without_caps\n";
    }

    private function test_fe_void_reaches_nonce_with_void_cap_only(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::VOID_TRANSACTION => true ];
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji cap void' ];

        $this->expect_wp_die( [ SalesFrontend::class, 'handleSaleVoid' ], 'Nonce tidak valid.' );
        echo "  [PASS] test_fe_void_reaches_nonce_with_void_cap_only\n";
    }

    private function test_ajax_sale_void_denied_without_caps(): void {
        $this->reset_request();
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji tolak' ];
        $_REQUEST = $_POST;

        $this->expect_json_error( fn() => SalesFrontend::ajaxSaleVoid(), 'tidak memiliki wewenang' );
        echo "  [PASS] test_ajax_sale_void_denied_without_caps\n";
    }

    private function test_ajax_sale_void_reaches_nonce_with_void_cap_only(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::VOID_TRANSACTION => true ];
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji cap void' ];
        $_REQUEST = $_POST;

        // Lolos gerbang capability (OR), gagal di nonce AJAX.
        $this->expect_wp_die( fn() => SalesFrontend::ajaxSaleVoid(), 'Nonce AJAX tidak valid.' );
        echo "  [PASS] test_ajax_sale_void_reaches_nonce_with_void_cap_only\n";
    }

    private function test_ajax_sale_void_reaches_nonce_with_process_sale_only(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::PROCESS_SALE => true ];
        $_POST = [ 'sale_id' => 1, 'void_reason' => 'Uji kasir void' ];
        $_REQUEST = $_POST;

        $this->expect_json_error( fn() => SalesFrontend::ajaxSaleVoid(), 'tidak memiliki wewenang' );
        echo "  [PASS] test_ajax_sale_void_reaches_nonce_with_process_sale_only\n";
    }
}

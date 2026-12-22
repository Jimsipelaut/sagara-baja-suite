<?php
namespace SagaraBaja\Tests\Inventory;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Modules\Inventory\Admin\InventoryAdmin;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;

/**
 * Tes handler admin-post CRUD produk (InventoryAdmin) + render form.
 *
 * Handler di WordPress nyata diakhiri wp_safe_redirect + exit dan
 * penolakan memakai wp_die; di harness ketiganya diganti lemparan
 * pengecualian (tests/bootstrap.php: SB_Test_Redirect_Exception dan
 * SB_Test_Wp_Die_Exception) supaya tes bisa mengasersi tanpa mematikan
 * runner.
 */
class InventoryAdminTest {
    private ProductRepository $repo;

    public function __construct() {
    }

    public function run(): void {
        global $wpdb;
        $wpdb->reset();
        $this->repo = new ProductRepository();

        $wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );

        $this->test_save_denied_without_cap();
        $this->test_save_denied_with_invalid_nonce();
        $this->test_save_create_success();
        $this->test_save_create_success_via_manage_options();
        $this->test_save_validation_failure_preserves_values();
        $this->test_save_accepts_formatted_values();
        $this->test_save_edit_unknown_id();
        $this->test_delete_denied_without_cap();
        $this->test_delete_denied_with_invalid_nonce();
        $this->test_delete_success();
        $this->test_delete_blocked_by_history();
        $this->test_delete_unknown_id();
        $this->test_form_prefills_preserved_values();
        $this->test_form_edit_shows_database_values();
        $this->test_seed_denied_for_warehouse();
        $this->test_seed_allowed_for_owner();
        $this->test_seed_allowed_via_manage_options();
    }

    private function reset_request(): void {
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        $GLOBALS['_mock_caps'] = [];
        $GLOBALS['_mock_redirect_url'] = null;
    }

    private function as_owner(): void {
        $GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_PRODUCTS => true, Capabilities::MANAGE_COST_PRICE => true ]; // Ramdan (Owner)
    }

    private function valid_save_nonce(): void {
        $_REQUEST['sb_save_product_nonce'] = wp_create_nonce( 'sb_save_product_action' );
    }

    private function valid_delete_nonce(): void {
        $_REQUEST['sb_delete_product_nonce'] = wp_create_nonce( 'sb_delete_product_action' );
    }

    private function valid_seed_nonce(): void {
        $_REQUEST['sb_seed_dummy_nonce'] = wp_create_nonce( 'sb_seed_dummy_action' );
    }

    private function save_post( array $overrides ): void {
        $_POST = array_merge( [
            'product_id'           => 0,
            'sku'                  => 'SB-UJI-001',
            'barcode'              => '',
            'name'                 => 'Produk Uji',
            'category_id'          => 0,
            'base_unit_id'         => 1,
            'thickness_mm'         => '',
            'cost_price'           => 10000,
            'sell_price_retail'    => 15000,
            'sell_price_wholesale' => 14000,
            'sell_price_project'   => 13000,
            'min_stock'            => 0,
        ], $overrides );
    }

    private function call_handler_expect_redirect( callable $handler ): string {
        try {
            $handler();
        } catch ( \SB_Test_Redirect_Exception $e ) {
            return $e->url;
        }
        assert( false, 'Handler harus redirect (wp_safe_redirect).' );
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

    public function test_save_denied_without_cap(): void {
        $this->reset_request();
        $this->valid_save_nonce();
        $this->save_post( [] );

        try {
            InventoryAdmin::handle_save_product();
            assert( false, 'Simpan tanpa capability harus ditolak dengan wp_die.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( str_contains( $e->getMessage(), 'tidak memiliki wewenang' ), 'Pesan wp_die harus menyebut wewenang. Didapat: ' . $e->getMessage() );
        }
        echo "  [PASS] test_save_denied_without_cap\n";
    }

    public function test_save_denied_with_invalid_nonce(): void {
        $this->reset_request();
        $this->as_owner();
        $_REQUEST['sb_save_product_nonce'] = 'nonce-salah';
        $this->save_post( [] );

        try {
            InventoryAdmin::handle_save_product();
            assert( false, 'Simpan dengan nonce tidak valid harus ditolak.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( $e->getMessage() === 'Nonce tidak valid.', 'Pesan harus "Nonce tidak valid.". Didapat: ' . $e->getMessage() );
        }
        echo "  [PASS] test_save_denied_with_invalid_nonce\n";
    }

    public function test_save_create_success(): void {
        $this->reset_request();
        $this->as_owner();
        $this->valid_save_nonce();
        $this->save_post( [] );

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_save_product' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Redirect sukses harus membawa saved=1. URL: ' . $url );

        $product = $this->repo->find_by_sku( 'SB-UJI-001' );
        assert( $product !== null, 'Produk baru harus tersimpan di database.' );
        assert( $product['name'] === 'Produk Uji', 'Nama produk harus sesuai.' );
        echo "  [PASS] test_save_create_success\n";
    }

    public function test_save_create_success_via_manage_options(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ 'manage_options' => true ];
        $this->valid_save_nonce();
        $this->save_post( [ 'sku' => 'SB-UJI-002', 'name' => 'Produk Admin WP' ] );

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_save_product' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Administrator WordPress harus bisa menyimpan. URL: ' . $url );

        $product = $this->repo->find_by_sku( 'SB-UJI-002' );
        assert( $product !== null, 'Produk dari administrator WordPress harus tersimpan.' );
        echo "  [PASS] test_save_create_success_via_manage_options\n";
    }

    public function test_save_validation_failure_preserves_values(): void {
        $this->reset_request();
        $this->as_owner();
        $this->valid_save_nonce();
        $this->save_post( [
            'sku'               => 'SB-UJI-003',
            'barcode'           => '998877',
            'name'              => '',
            'thickness_mm'      => '1,2',
            'sell_price_retail' => 50000,
        ] );

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_save_product' ] );
        $params = $this->redirect_params( $url );

        // Pesan error harus tampil utuh (tidak double-encode: spasi tetap
        // spasi setelah parse, bukan %20).
        assert( ( $params['error'] ?? '' ) === 'Nama barang wajib diisi.', 'Pesan error harus persis. Didapat: ' . var_export( $params['error'] ?? null, true ) );
        // Nilai ketikan harus ikut terbawa supaya form kembali terisi.
        assert( ( $params['f_sku'] ?? '' ) === 'SB-UJI-003', 'SKU ketikan harus terbawa. Didapat: ' . var_export( $params['f_sku'] ?? null, true ) );
        assert( ( $params['f_name'] ?? null ) === '', 'Nama kosong harus terbawa sebagai string kosong.' );
        assert( ( $params['f_barcode'] ?? '' ) === '998877', 'Barcode ketikan harus terbawa.' );
        assert( ( $params['f_thickness_mm'] ?? '' ) === '1,2', 'Ketebalan ketikan harus terbawa apa adanya.' );
        assert( ( $params['f_sell_price_retail'] ?? '' ) === '50000', 'Harga retail ketikan harus terbawa.' );
        // Produk gagal validasi tidak boleh tersimpan.
        assert( $this->repo->find_by_sku( 'SB-UJI-003' ) === null, 'Produk gagal validasi tidak boleh tersimpan.' );
        echo "  [PASS] test_save_validation_failure_preserves_values\n";
    }

    public function test_save_accepts_formatted_values(): void {
        $this->reset_request();
        $this->as_owner();
        $this->valid_save_nonce();
        $this->save_post( [
            'sku'               => 'SB-UJI-007',
            'cost_price'        => 'Rp 45.000',
            'sell_price_retail' => 'Rp 54.000',
            'min_stock'         => '1.250,5',
        ] );

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_save_product' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['saved'] ?? '' ) === '1', 'Simpan nilai berformat harus sukses. URL: ' . $url );

        $product = $this->repo->find_by_sku( 'SB-UJI-007' );
        assert( $product !== null, 'Produk dengan nilai berformat harus tersimpan.' );
        assert( (int) $product['cost_price'] === 45000, 'Harga pokok "Rp 45.000" harus tersimpan 45000. Dapat: ' . $product['cost_price'] );
        assert( (int) $product['sell_price_retail'] === 54000, 'Harga retail "Rp 54.000" harus tersimpan 54000 (bukan 54 seperti perangkap (int)). Dapat: ' . $product['sell_price_retail'] );
        assert( (float) $product['min_stock'] === 1250.5, 'Stok minimum "1.250,5" harus tersimpan 1250.5. Dapat: ' . $product['min_stock'] );
        echo "  [PASS] test_save_accepts_formatted_values\n";
    }

    public function test_save_edit_unknown_id(): void {
        $this->reset_request();
        $this->as_owner();
        $this->valid_save_nonce();
        $this->save_post( [ 'product_id' => 999999, 'name' => 'Produk Tidak Ada' ] );

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_save_product' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['error'] ?? '' ) === 'Produk #999999 tidak ditemukan.', 'Pesan error harus persis. Didapat: ' . var_export( $params['error'] ?? null, true ) );
        assert( ( $params['action'] ?? '' ) === 'edit', 'Redirect harus kembali ke form ubah.' );
        assert( ( $params['id'] ?? '' ) === '999999', 'Redirect harus membawa id yang sama.' );
        echo "  [PASS] test_save_edit_unknown_id\n";
    }

    public function test_delete_denied_without_cap(): void {
        $this->reset_request();
        $this->valid_delete_nonce();
        $_POST = [ 'product_id' => 1 ];

        try {
            InventoryAdmin::handle_delete_product();
            assert( false, 'Hapus tanpa capability harus ditolak dengan wp_die.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( str_contains( $e->getMessage(), 'tidak memiliki wewenang' ), 'Pesan wp_die harus menyebut wewenang.' );
        }
        echo "  [PASS] test_delete_denied_without_cap\n";
    }

    public function test_delete_denied_with_invalid_nonce(): void {
        $this->reset_request();
        $this->as_owner();
        $_REQUEST['sb_delete_product_nonce'] = 'nonce-salah';
        $_POST = [ 'product_id' => 1 ];

        try {
            InventoryAdmin::handle_delete_product();
            assert( false, 'Hapus dengan nonce tidak valid harus ditolak.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( $e->getMessage() === 'Nonce tidak valid.', 'Pesan harus "Nonce tidak valid.". Didapat: ' . $e->getMessage() );
        }
        echo "  [PASS] test_delete_denied_with_invalid_nonce\n";
    }

    public function test_delete_success(): void {
        global $wpdb;
        $this->reset_request();
        $this->as_owner();
        $this->valid_delete_nonce();

        $id = $this->repo->create( [
            'sku'          => 'SB-UJI-DEL',
            'name'         => 'Produk Hapus Handler',
            'base_unit_id' => 1,
        ] );
        $_POST = [ 'product_id' => $id ];

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_delete_product' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['deleted'] ?? '' ) === '1', 'Redirect harus membawa deleted=1. URL: ' . $url );

        assert( $this->repo->find_by_id( $id ) === null, 'Produk harus hilang setelah dihapus.' );

        $found = null;
        foreach ( $wpdb->tables['wp_sb_audit_logs'] as $row ) {
            if ( ( $row['action'] ?? '' ) === 'delete_product' && (string) ( $row['object_id'] ?? '' ) === 'SB-UJI-DEL' ) {
                $found = $row;
            }
        }
        assert( $found !== null, 'Hapus produk harus tercatat di audit log (delete_product).' );
        echo "  [PASS] test_delete_success\n";
    }

    public function test_delete_blocked_by_history(): void {
        global $wpdb;
        $this->reset_request();
        $this->as_owner();
        $this->valid_delete_nonce();

        $id = $this->repo->create( [
            'sku'          => 'SB-UJI-DEL2',
            'name'         => 'Produk Ada Riwayat',
            'base_unit_id' => 1,
        ] );
        $wpdb->insert( 'wp_sb_stock_moves', [ 'product_id' => $id, 'qty_change' => 5 ] );
        $_POST = [ 'product_id' => $id ];

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_delete_product' ] );
        $params = $this->redirect_params( $url );
        assert( str_contains( $params['error'] ?? '', 'pergerakan stok' ), 'Pesan error harus menyebut pergerakan stok. Didapat: ' . var_export( $params['error'] ?? null, true ) );
        assert( $this->repo->find_by_id( $id ) !== null, 'Produk yang ditolak hapusnya harus tetap ada.' );
        echo "  [PASS] test_delete_blocked_by_history\n";
    }

    public function test_delete_unknown_id(): void {
        $this->reset_request();
        $this->as_owner();
        $this->valid_delete_nonce();
        $_POST = [ 'product_id' => 999999 ];

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_delete_product' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['error'] ?? '' ) === 'Produk #999999 tidak ditemukan.', 'Pesan error harus persis. Didapat: ' . var_export( $params['error'] ?? null, true ) );
        echo "  [PASS] test_delete_unknown_id\n";
    }

    public function test_form_prefills_preserved_values(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [
            Capabilities::VIEW_INVENTORY   => true,
            Capabilities::MANAGE_PRODUCTS => true,
        ];
        $_GET = [
            'action'              => 'add',
            'error'               => 'Nama barang wajib diisi.',
            'f_sku'               => 'SB-UJI-004',
            'f_name'              => 'Besi Uji',
            'f_thickness_mm'      => '1,2',
            'f_sell_price_retail' => '60000',
        ];

        ob_start();
        InventoryAdmin::render_products_page();
        $html = (string) ob_get_clean();

        assert( str_contains( $html, 'Nama barang wajib diisi.' ), 'Pesan error harus tampil di form.' );
        assert( str_contains( $html, 'value="SB-UJI-004"' ), 'SKU ketikan harus terisi kembali di form.' );
        assert( str_contains( $html, 'value="Besi Uji"' ), 'Nama ketikan harus terisi kembali di form.' );
        assert( str_contains( $html, 'value="1,2"' ), 'Ketebalan ketikan harus terisi kembali di form.' );
        assert( str_contains( $html, 'value="Rp 60.000"' ), 'Harga retail ketikan harus terisi kembali di form dengan format rupiah.' );
        assert( str_contains( $html, 'Harga Retail (Rp)' ), 'Label form harus "Harga Retail", bukan "Harga Eceran".' );
        assert( str_contains( $html, 'data-sb-money' ), 'Input harga harus memakai format-live (data-sb-money).' );
        assert( str_contains( $html, 'class="regular-text"' ), 'Input harga harus memakai regular-text agar nilai "Rp ..." tampil lengkap.' );
        assert( ! str_contains( $html, 'small-text' ), 'Input form produk tidak boleh memakai small-text (nilai "Rp ..." terpotong).' );
        assert( ! str_contains( $html, 'Eceran' ), 'Kata "Eceran" tidak boleh lagi tampil di halaman produk.' );
        echo "  [PASS] test_form_prefills_preserved_values\n";
    }

    public function test_form_edit_shows_database_values(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [
            Capabilities::VIEW_INVENTORY   => true,
            Capabilities::MANAGE_PRODUCTS => true,
        ];

        $id = $this->repo->create( [
            'sku'               => 'SB-UJI-005',
            'name'              => 'Kanal C Uji',
            'base_unit_id'      => 1,
            'thickness_mm'      => '1,2 mm',
            'sell_price_retail' => 80000,
        ] );
        $_GET = [ 'action' => 'edit', 'id' => $id ];

        ob_start();
        InventoryAdmin::render_products_page();
        $html = (string) ob_get_clean();

        assert( str_contains( $html, 'value="SB-UJI-005"' ), 'SKU dari database harus tampil (read-only) di form ubah.' );
        assert( str_contains( $html, 'readonly' ), 'SKU di form ubah harus read-only.' );
        assert( str_contains( $html, 'value="Kanal C Uji"' ), 'Nama dari database harus terisi di form ubah.' );
        assert( str_contains( $html, 'value="1.2"' ), 'Ketebalan dari database (1.2) harus terisi di form ubah.' );
        assert( str_contains( $html, 'value="Rp 80.000"' ), 'Harga retail dari database harus terisi di form ubah dengan format rupiah.' );
        assert( str_contains( $html, 'Harga Retail (Rp)' ), 'Label form ubah harus "Harga Retail", bukan "Harga Eceran".' );
        assert( str_contains( $html, 'class="regular-text"' ), 'Input harga di form ubah harus memakai regular-text agar nilai "Rp ..." tampil lengkap.' );
        assert( ! str_contains( $html, 'small-text' ), 'Input form produk tidak boleh memakai small-text (nilai "Rp ..." terpotong).' );
        echo "  [PASS] test_form_edit_shows_database_values\n";
    }

    public function test_seed_denied_for_warehouse(): void {
        $this->reset_request();
        // Gudang: memegang sb_manage_inventory, tanpa sb_manage_products.
        $GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_INVENTORY => true ];
        $this->valid_seed_nonce();

        try {
            InventoryAdmin::handle_seed_dummy();
            assert( false, 'Seed dummy oleh gudang harus ditolak dengan wp_die.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( str_contains( $e->getMessage(), 'tidak memiliki wewenang' ), 'Pesan wp_die harus menyebut wewenang. Didapat: ' . $e->getMessage() );
        }
        assert( $this->repo->find_by_sku( 'SB-BESI-08' ) === null, 'Data dummy tidak boleh masuk saat ditolak.' );
        echo "  [PASS] test_seed_denied_for_warehouse\n";
    }

    public function test_seed_allowed_for_owner(): void {
        $this->reset_request();
        $this->as_owner();
        $this->valid_seed_nonce();

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_seed_dummy' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['seeded'] ?? '' ) === '1', 'Redirect sukses harus membawa seeded=1. URL: ' . $url );

        $product = $this->repo->find_by_sku( 'SB-BESI-08' );
        assert( $product !== null, 'Seeder harus mengisi produk dummy untuk Super Admin.' );
        echo "  [PASS] test_seed_allowed_for_owner\n";
    }

    public function test_seed_allowed_via_manage_options(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ 'manage_options' => true ];
        $this->valid_seed_nonce();

        $url = $this->call_handler_expect_redirect( [ InventoryAdmin::class, 'handle_seed_dummy' ] );
        $params = $this->redirect_params( $url );
        assert( ( $params['seeded'] ?? '' ) === '1', 'Administrator WordPress harus bisa seed dummy. URL: ' . $url );
        echo "  [PASS] test_seed_allowed_via_manage_options\n";
    }
}

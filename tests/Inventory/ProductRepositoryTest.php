<?php
namespace SagaraBaja\Tests\Inventory;

use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;

class ProductRepositoryTest {
    private ProductRepository $repo;

    public function __construct() {
    }

    public function run(): void {
        global $wpdb;
        $wpdb->reset();
        $this->repo = new ProductRepository();

        $wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );

        $this->test_create_product_success();
        $this->test_duplicate_sku_throws_exception();
        $this->test_pricing_tiers_integrity();
        $this->test_create_with_thickness();
        $this->test_thickness_unmapped_has_no_color();
        $this->test_thickness_absent_is_null();
        $this->test_thickness_negative_rejected();
        $this->test_thickness_invalid_string_rejected();
        $this->test_update_product_success();
        $this->test_update_rejects_empty_name();
        $this->test_update_rejects_invalid_thickness();
        $this->test_update_rejects_unknown_id();
        $this->test_delete_success_without_history();
        $this->test_delete_blocked_by_stock_moves();
        $this->test_delete_blocked_by_sale_items();
        $this->test_delete_blocked_by_purchase_items();
        $this->test_delete_rejects_unknown_id();
    }

    public function test_create_product_success(): void {
        $id = $this->repo->create( [
            'sku'                  => 'SB-CNL-075',
            'barcode'              => '1234567890',
            'name'                 => 'Kanal C Baja Ringan',
            'base_unit_id'         => 1,
            'cost_price'           => 70000,
            'sell_price_retail'    => 80000,
            'sell_price_wholesale' => 77000,
            'sell_price_project'   => 75000,
            'min_stock'            => 20,
        ] );

        assert( $id > 0, "ID produk baru harus > 0." );

        $product = $this->repo->find_by_sku( 'SB-CNL-075' );
        assert( $product !== null, "Produk harus ditemukan via SKU." );
        assert( $product['name'] === 'Kanal C Baja Ringan', "Nama produk harus sesuai." );
        echo "  [PASS] test_create_product_success\n";
    }

    public function test_duplicate_sku_throws_exception(): void {
        try {
            $this->repo->create( [
                'sku'          => 'SB-CNL-075',
                'name'         => 'Kanal C Duplikat',
                'base_unit_id' => 1,
            ] );
            assert( false, "SKU duplikat harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }
        echo "  [PASS] test_duplicate_sku_throws_exception\n";
    }

    public function test_pricing_tiers_integrity(): void {
        $product = $this->repo->find_by_sku( 'SB-CNL-075' );
        $id = (int) $product['id'];

        $retail    = $this->repo->get_price_for_tier( $id, 'retail' );
        $wholesale = $this->repo->get_price_for_tier( $id, 'wholesale' );
        $project   = $this->repo->get_price_for_tier( $id, 'project' );

        assert( $retail === 80000, "Harga eceran harus 80.000. Didapat: " . $retail );
        assert( $wholesale === 77000, "Harga grosir harus 77.000. Didapat: " . $wholesale );
        assert( $project === 75000, "Harga proyek harus 75.000. Didapat: " . $project );
        echo "  [PASS] test_pricing_tiers_integrity\n";
    }

    public function test_create_with_thickness(): void {
        // String berantakan '1,2 mm' harus tersimpan sebagai 1.2 + warna biru.
        $id = $this->repo->create( [
            'sku'          => 'SB-TBL-12',
            'name'         => 'Hollo Hitam 20x20',
            'base_unit_id' => 1,
            'thickness_mm' => '1,2 mm',
        ] );
        assert( $id > 0, "ID produk ketebalan harus > 0." );

        $product = $this->repo->find_by_sku( 'SB-TBL-12' );
        assert( $product !== null, "Produk ketebalan harus ditemukan via SKU." );
        assert( (float) $product['thickness_mm'] === 1.2, "thickness_mm harus 1.2. Didapat: " . var_export( $product['thickness_mm'] ?? null, true ) );
        assert( $product['thickness_color'] === 'biru', "Warna 1,2 mm harus 'biru'. Didapat: " . var_export( $product['thickness_color'] ?? null, true ) );
        assert( $product['thickness_color_hex'] === '#3B82F6', "Hex 1,2 mm harus '#3B82F6'." );

        // Ketebalan putih (2 mm) juga tersimpan dengan warnanya.
        $this->repo->create( [
            'sku'          => 'SB-TBL-20',
            'name'         => 'Hollo Hitam 30x30',
            'base_unit_id' => 1,
            'thickness_mm' => 2,
        ] );
        $white = $this->repo->find_by_sku( 'SB-TBL-20' );
        assert( $white['thickness_color'] === 'putih', "Warna 2 mm harus 'putih'." );
        assert( $white['thickness_color_hex'] === '#FFFFFF', "Hex 2 mm harus '#FFFFFF'." );
        echo "  [PASS] test_create_with_thickness\n";
    }

    public function test_thickness_unmapped_has_no_color(): void {
        $this->repo->create( [
            'sku'          => 'SB-TBL-15',
            'name'         => 'Hollo Hitam 25x25',
            'base_unit_id' => 1,
            'thickness_mm' => '1,5 mm',
        ] );
        $product = $this->repo->find_by_sku( 'SB-TBL-15' );
        assert( (float) $product['thickness_mm'] === 1.5, "thickness_mm 1,5 harus tersimpan sebagai 1.5." );
        assert( $product['thickness_color'] === 'oranye', "Ketebalan 1,5 mm harus oranye (0.17.56)." );
        assert( $product['thickness_color_hex'] === '#F97316', "Hex 1,5 mm harus #F97316." );

        // find_by_id dan all() juga menyertakan warna (atau null).
        $by_id = $this->repo->find_by_id( (int) $product['id'] );
        assert( $by_id['thickness_color'] === 'oranye', "find_by_id 1,5 mm harus oranye." );
        $all = $this->repo->all();
        $found = array_filter( $all, static fn( $p ) => $p['sku'] === 'SB-TBL-12' );
        $found = array_values( $found );
        assert( count( $found ) === 1 && $found[0]['thickness_color'] === 'biru', "all() harus menyertakan warna biru untuk SB-TBL-12." );
        echo "  [PASS] test_thickness_unmapped_has_no_color\n";
    }

    public function test_thickness_absent_is_null(): void {
        // Produk lama tanpa ketebalan: thickness null, tanpa warna.
        $product = $this->repo->find_by_sku( 'SB-CNL-075' );
        assert( ( $product['thickness_mm'] ?? null ) === null, "Produk tanpa ketebalan harus null." );
        assert( $product['thickness_color'] === null, "Produk tanpa ketebalan harus tanpa warna." );
        assert( $product['thickness_color_hex'] === null, "Hex produk tanpa ketebalan harus null." );
        echo "  [PASS] test_thickness_absent_is_null\n";
    }

    public function test_thickness_negative_rejected(): void {
        try {
            $this->repo->create( [
                'sku'          => 'SB-TBL-NEG',
                'name'         => 'Produk Ketebalan Negatif',
                'base_unit_id' => 1,
                'thickness_mm' => -1,
            ] );
            assert( false, "Ketebalan negatif harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }
        echo "  [PASS] test_thickness_negative_rejected\n";
    }

    public function test_thickness_invalid_string_rejected(): void {
        try {
            $this->repo->create( [
                'sku'          => 'SB-TBL-OK',
                'name'         => 'Produk Ketebalan OK',
                'base_unit_id' => 1,
                'thickness_mm' => 'ok',
            ] );
            assert( false, "Ketebalan 'ok' harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }
        echo "  [PASS] test_thickness_invalid_string_rejected\n";
    }

    public function test_update_product_success(): void {
        $product = $this->repo->find_by_sku( 'SB-CNL-075' );
        $id = (int) $product['id'];

        $this->repo->update( $id, [
            'name'              => 'Kanal C Baja Ringan 75mm',
            'sell_price_retail' => 85000,
            'thickness_mm'      => '1,2 mm',
        ] );

        $updated = $this->repo->find_by_id( $id );
        assert( $updated !== null, "Produk harus tetap ditemukan setelah update." );
        assert( $updated['name'] === 'Kanal C Baja Ringan 75mm', "Nama produk harus berubah." );
        assert( (int) $updated['sell_price_retail'] === 85000, "Harga eceran harus menjadi 85.000." );
        assert( (int) $updated['sell_price_wholesale'] === 77000, "Harga grosir tidak boleh ikut berubah." );
        assert( $updated['sku'] === 'SB-CNL-075', "SKU tidak boleh berubah lewat update." );
        assert( (float) $updated['thickness_mm'] === 1.2, "Ketebalan harus tersimpan sebagai 1.2." );
        assert( $updated['thickness_color'] === 'biru', "Warna 1,2 mm harus 'biru'." );
        assert( (int) $updated['is_active'] === 1, "Status aktif tidak boleh berubah lewat update." );
        echo "  [PASS] test_update_product_success\n";
    }

    public function test_update_rejects_empty_name(): void {
        $product = $this->repo->find_by_sku( 'SB-CNL-075' );
        try {
            $this->repo->update( (int) $product['id'], [ 'name' => '' ] );
            assert( false, "Nama kosong harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }
        echo "  [PASS] test_update_rejects_empty_name\n";
    }

    public function test_update_rejects_invalid_thickness(): void {
        $product = $this->repo->find_by_sku( 'SB-CNL-075' );
        $id = (int) $product['id'];

        try {
            $this->repo->update( $id, [ 'thickness_mm' => 'ok' ] );
            assert( false, "Ketebalan 'ok' harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }

        try {
            $this->repo->update( $id, [ 'thickness_mm' => -1 ] );
            assert( false, "Ketebalan negatif harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }
        echo "  [PASS] test_update_rejects_invalid_thickness\n";
    }

    public function test_update_rejects_unknown_id(): void {
        try {
            $this->repo->update( 999999, [ 'name' => 'Produk Tidak Ada' ] );
            assert( false, "Update id tidak dikenal harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }

        try {
            $this->repo->delete( 999999 );
            assert( false, "Delete id tidak dikenal harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( true );
        }
        echo "  [PASS] test_update_rejects_unknown_id\n";
    }

    public function test_delete_success_without_history(): void {
        global $wpdb;

        $id = $this->repo->create( [
            'sku'          => 'SB-DEL-001',
            'name'         => 'Produk Hapus Bersih',
            'base_unit_id' => 1,
        ] );

        $this->repo->delete( $id );

        assert( $this->repo->find_by_id( $id ) === null, "Produk tanpa riwayat harus hilang setelah dihapus." );
        assert( $this->repo->find_by_sku( 'SB-DEL-001' ) === null, "Produk terhapus tidak boleh ditemukan via SKU." );

        $found = null;
        foreach ( $wpdb->tables['wp_sb_audit_logs'] as $row ) {
            if ( ( $row['action'] ?? '' ) === 'delete_product' && (string) ( $row['object_id'] ?? '' ) === 'SB-DEL-001' ) {
                $found = $row;
            }
        }
        assert( $found !== null, "Hapus produk harus tercatat di audit log (delete_product)." );
        echo "  [PASS] test_delete_success_without_history\n";
    }

    public function test_delete_blocked_by_stock_moves(): void {
        global $wpdb;

        $id = $this->repo->create( [
            'sku'          => 'SB-DEL-002',
            'name'         => 'Produk Ada Mutasi',
            'base_unit_id' => 1,
        ] );
        $wpdb->insert( 'wp_sb_stock_moves', [ 'product_id' => $id, 'qty_change' => 10 ] );

        try {
            $this->repo->delete( $id );
            assert( false, "Produk dengan pergerakan stok harus ditolak hapusnya." );
        } catch ( \RuntimeException $e ) {
            assert( str_contains( $e->getMessage(), 'pergerakan stok' ), "Pesan penolakan harus menyebut pergerakan stok. Didapat: " . $e->getMessage() );
        }
        assert( $this->repo->find_by_id( $id ) !== null, "Produk yang ditolak hapusnya harus tetap ada." );
        echo "  [PASS] test_delete_blocked_by_stock_moves\n";
    }

    public function test_delete_blocked_by_sale_items(): void {
        global $wpdb;

        $id = $this->repo->create( [
            'sku'          => 'SB-DEL-003',
            'name'         => 'Produk Ada Penjualan',
            'base_unit_id' => 1,
        ] );
        $wpdb->insert( 'wp_sb_sale_items', [ 'product_id' => $id, 'qty' => 2 ] );

        try {
            $this->repo->delete( $id );
            assert( false, "Produk dengan item penjualan harus ditolak hapusnya." );
        } catch ( \RuntimeException $e ) {
            assert( str_contains( $e->getMessage(), 'penjualan' ), "Pesan penolakan harus menyebut penjualan. Didapat: " . $e->getMessage() );
        }
        assert( $this->repo->find_by_id( $id ) !== null, "Produk yang ditolak hapusnya harus tetap ada." );
        echo "  [PASS] test_delete_blocked_by_sale_items\n";
    }

    public function test_delete_blocked_by_purchase_items(): void {
        global $wpdb;

        $id = $this->repo->create( [
            'sku'          => 'SB-DEL-004',
            'name'         => 'Produk Ada Pembelian',
            'base_unit_id' => 1,
        ] );
        $wpdb->insert( 'wp_sb_purchase_items', [ 'product_id' => $id, 'qty' => 5 ] );

        try {
            $this->repo->delete( $id );
            assert( false, "Produk dengan item pembelian harus ditolak hapusnya." );
        } catch ( \RuntimeException $e ) {
            assert( str_contains( $e->getMessage(), 'pembelian' ), "Pesan penolakan harus menyebut pembelian. Didapat: " . $e->getMessage() );
        }
        assert( $this->repo->find_by_id( $id ) !== null, "Produk yang ditolak hapusnya harus tetap ada." );
        echo "  [PASS] test_delete_blocked_by_purchase_items\n";
    }

    public function test_delete_rejects_unknown_id(): void {
        try {
            $this->repo->delete( 999999 );
            assert( false, "Delete id tidak dikenal harus ditolak dengan InvalidArgumentException." );
        } catch ( \InvalidArgumentException $e ) {
            assert( str_contains( $e->getMessage(), 'tidak ditemukan' ), "Pesan harus menyebut produk tidak ditemukan. Didapat: " . $e->getMessage() );
        }
        echo "  [PASS] test_delete_rejects_unknown_id\n";
    }
}

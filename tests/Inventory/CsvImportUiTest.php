<?php
namespace SagaraBaja\Tests\Inventory;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Modules\Inventory\Admin\InventoryAdmin;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\CsvImportService;

/**
 * 0.17.59 — UI Impor Barang CSV: parser tahan banting (BOM, titik-koma,
 * angka Indonesia, header salah), pratinjau ringkasan, handler
 * capability/nonce, impor sebagian gagal (SKU lama dilewati).
 */
class CsvImportUiTest {
    public function run(): void {
        global $wpdb;
        $wpdb->reset();
        $wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );
        $wpdb->insert( 'wp_sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama Setu', 'is_active' => 1 ] );

        $this->test_parse_bom_semicolon_id_numbers();
        $this->test_parse_bad_header_message();
        $this->test_summarize_problems_and_totals();
        $this->test_preview_denied_without_cap();
        $this->test_preview_denied_bad_nonce();
        $this->test_preview_then_run_partial_failure();
        $this->test_run_token_single_use();
    }

    private function reset_request(): void {
        $_POST = []; $_GET = []; $_REQUEST = []; $_FILES = [];
        $GLOBALS['_mock_caps'] = [];
        $GLOBALS['_mock_redirect_url'] = null;
    }

    private function as_owner(): void {
        $GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_PRODUCTS => true ];
    }

    private function test_parse_bom_semicolon_id_numbers(): void {
        $csv = "\xEF\xBB\xBFsku;name;category;unit;cost_price;sell_price_retail;initial_stock;warehouse_code;thickness_mm;kolom_asing\n"
            . "IMP-1;Hollo Uji;Hollo;btg;32.600;35.860;1,5;GD-UTAMA;0,8;x\n"
            . "\n"
            . "IMP-2;Besi Uji;Besi;btg;65000;72000;10;GD-UTAMA;;y\n";
        $parsed = CsvImportService::parse_csv( $csv );
        assert( count( $parsed['rows'] ) === 2, 'Dua baris data harus terparse, baris kosong dilewati.' );
        assert( $parsed['rows'][0]['cost_price'] === 32600, 'Harga 32.600 harus jadi 32600.' );
        assert( abs( $parsed['rows'][0]['initial_stock'] - 1.5 ) < 0.001, 'Qty 1,5 harus jadi 1.5.' );
        assert( count( $parsed['warnings'] ) === 1, 'Kolom asing harus diperingatkan.' );
        echo "  [PASS] test_parse_bom_semicolon_id_numbers\n";
    }

    private function test_parse_bad_header_message(): void {
        try {
            CsvImportService::parse_csv( "kode;barang\nA;B\n" );
            assert( false, 'Header tanpa sku/name harus ditolak.' );
        } catch ( \InvalidArgumentException $e ) {
            assert( str_contains( $e->getMessage(), 'sku' ), 'Pesan harus menyebut kolom wajib.' );
        }
        echo "  [PASS] test_parse_bad_header_message\n";
    }

    private function test_summarize_problems_and_totals(): void {
        $rows = [
            [ 'sku' => 'A-1', 'name' => 'Satu', 'cost_price' => 1000, 'initial_stock' => 2, 'thickness_mm' => '1,5' ],
            [ 'sku' => 'A-1', 'name' => 'Dobel', 'cost_price' => 1000, 'initial_stock' => 5 ],
            [ 'sku' => 'LAMA', 'name' => 'Sudah Ada', 'cost_price' => 1000, 'initial_stock' => 5 ],
            [ 'sku' => '', 'name' => 'Tanpa SKU', 'cost_price' => 1000, 'initial_stock' => 5 ],
        ];
        $s = CsvImportService::summarize( $rows, static fn( string $sku ) => $sku === 'LAMA' );
        assert( $s['total_rows'] === 4 && $s['ready_rows'] === 1, 'Hanya 1 baris siap.' );
        assert( count( $s['problems'] ) === 3, 'Tiga baris bermasalah.' );
        assert( abs( $s['total_qty'] - 2 ) < 0.001 && $s['total_value'] === 2000, 'Total hanya dari baris siap.' );
        echo "  [PASS] test_summarize_problems_and_totals\n";
    }

    private function upload_csv( string $csv ): void {
        $tmp = tempnam( sys_get_temp_dir(), 'sbimp' );
        file_put_contents( $tmp, $csv );
        $_FILES['csv_file'] = [ 'name' => 'impor.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $csv ) ];
    }

    private function test_preview_denied_without_cap(): void {
        $this->reset_request();
        $GLOBALS['_mock_caps'] = [ Capabilities::MANAGE_INVENTORY => true ]; // Gudang tidak boleh
        $_REQUEST['sb_import_products_nonce'] = wp_create_nonce( 'sb_import_products_action' );
        try {
            InventoryAdmin::handle_import_preview();
            assert( false, 'Tanpa sb_manage_products harus ditolak.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( true );
        }
        echo "  [PASS] test_preview_denied_without_cap\n";
    }

    private function test_preview_denied_bad_nonce(): void {
        $this->reset_request();
        $this->as_owner();
        $_REQUEST['sb_import_products_nonce'] = 'nonce-salah';
        try {
            InventoryAdmin::handle_import_preview();
            assert( false, 'Nonce salah harus ditolak.' );
        } catch ( \SB_Test_Wp_Die_Exception $e ) {
            assert( true );
        }
        echo "  [PASS] test_preview_denied_bad_nonce\n";
    }

    private function test_preview_then_run_partial_failure(): void {
        // Produk lama yang SKU-nya akan dilewati.
        ( new ProductRepository() )->create( [
            'sku' => 'IMP-LAMA', 'name' => 'Produk Lama', 'base_unit_id' => 1,
            'cost_price' => 500, 'sell_price_retail' => 600,
        ] );

        $this->reset_request();
        $this->as_owner();
        $_REQUEST['sb_import_products_nonce'] = wp_create_nonce( 'sb_import_products_action' );
        $this->upload_csv(
            "sku,name,category,unit,cost_price,sell_price_retail,initial_stock,warehouse_code,thickness_mm\n"
            . "IMP-BARU,Hollo Baru,Hollo,btg,1000,1100,3,GD-UTAMA,\"1,5\"\n"
            . "IMP-LAMA,Produk Lama,Hollo,btg,1000,1100,3,GD-UTAMA,\n"
        );
        ob_start();
        InventoryAdmin::handle_import_preview();
        $html = (string) ob_get_clean();
        assert( str_contains( $html, 'Pratinjau Impor Barang' ), 'Pratinjau harus tampil.' );
        assert( str_contains( $html, 'sb-imp' ) && str_contains( $html, 'sb-stats' ) && str_contains( $html, 'sb-tablewrap' ), '0.18.2 pratinjau harus ber-CSS mandiri rapi (admin-post tanpa CSS wp-admin).' );
        assert( str_contains( $html, 'sudah terdaftar' ), 'SKU lama harus diperingatkan di pratinjau.' );
        assert( preg_match( '/name="import_token" value="([^"]+)"/', $html, $m ) === 1, 'Token impor harus ada.' );
        $token = $m[1];
        assert( ( new ProductRepository() )->find_by_sku( 'IMP-BARU' ) === null, 'Pratinjau belum boleh menyimpan.' );

        $this->reset_request();
        $this->as_owner();
        $_REQUEST['sb_import_products_run_nonce'] = wp_create_nonce( 'sb_import_products_run_action' );
        $_POST['import_token'] = $token;
        ob_start();
        InventoryAdmin::handle_import_run();
        $html = (string) ob_get_clean();
        assert( str_contains( $html, 'Berhasil: 1 barang' ), 'Satu barang harus berhasil.' );
        assert( str_contains( $html, 'sb-notice ok' ), '0.18.2 hasil impor harus ber-CSS mandiri.' );
        assert( str_contains( $html, 'Dilewati: 1 baris' ), 'Satu baris dilewati dilaporkan.' );
        $p = ( new ProductRepository() )->find_by_sku( 'IMP-BARU' );
        assert( $p !== null && abs( (float) $p['thickness_mm'] - 1.5 ) < 0.001, 'Produk baru + ketebalan harus masuk.' );
        $GLOBALS['_sb_import_token'] = $token;
        echo "  [PASS] test_preview_then_run_partial_failure\n";
    }

    private function test_run_token_single_use(): void {
        $this->reset_request();
        $this->as_owner();
        $_REQUEST['sb_import_products_run_nonce'] = wp_create_nonce( 'sb_import_products_run_action' );
        $_POST['import_token'] = $GLOBALS['_sb_import_token'];
        try {
            InventoryAdmin::handle_import_run();
            assert( false, 'Token bekas harus ditolak (redirect error).' );
        } catch ( \SB_Test_Redirect_Exception $e ) {
            assert( str_contains( (string) $GLOBALS['_mock_redirect_url'], 'error=' ), 'Redirect harus membawa pesan error.' );
        }
        echo "  [PASS] test_run_token_single_use\n";
    }
}

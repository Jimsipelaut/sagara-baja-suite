<?php
namespace SagaraBaja\Tests\Inventory;

use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\CsvImportService;

/**
 * 0.17.57 — impor CSV mendukung kolom thickness_mm opsional:
 * dinormalisasi ('1,5 mm' → 1.5), kosong = NULL, non-angka/negatif
 * ditolak per baris tanpa menggagalkan baris lain.
 */
class CsvImportThicknessTest {
    public function run(): void {
        global $wpdb;
        $wpdb->reset();

        $wpdb->insert( 'wp_sb_units', [ 'id' => 1, 'code' => 'btg', 'name' => 'Batang' ] );
        $wpdb->insert( 'wp_sb_warehouses', [ 'id' => 1, 'code' => 'GD-UTAMA', 'name' => 'Gudang Utama Setu', 'is_active' => 1 ] );
        // Audit B: stok awal berjurnal 1104/3101 — COA harus ada.
        $wpdb->insert( 'wp_sb_accounts', [ 'id' => 1, 'code' => '1104', 'name' => 'Persediaan Barang', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => 1 ] );
        $wpdb->insert( 'wp_sb_accounts', [ 'id' => 2, 'code' => '3101', 'name' => 'Modal Owner', 'type' => 'equity', 'normal_balance' => 'credit', 'is_active' => 1 ] );

        $result = ( new CsvImportService() )->import_rows( [
            [
                'sku' => 'IMP-T15', 'name' => 'Hollo Uji 1,5', 'category' => 'Hollo',
                'unit' => 'btg', 'cost_price' => 1000, 'sell_price_retail' => 1100,
                'initial_stock' => 3, 'warehouse_code' => 'GD-UTAMA',
                'thickness_mm' => '1,5 mm',
            ],
            [
                'sku' => 'IMP-TNONE', 'name' => 'Barang Tanpa Ketebalan', 'category' => 'Hollo',
                'unit' => 'btg', 'cost_price' => 1000, 'sell_price_retail' => 1100,
                'initial_stock' => 0, 'warehouse_code' => 'GD-UTAMA',
                'thickness_mm' => '',
            ],
            [
                'sku' => 'IMP-TBAD', 'name' => 'Barang Ketebalan Rusak', 'category' => 'Hollo',
                'unit' => 'btg', 'cost_price' => 1000, 'sell_price_retail' => 1100,
                'initial_stock' => 0, 'warehouse_code' => 'GD-UTAMA',
                'thickness_mm' => 'ok',
            ],
            [
                'sku' => 'IMP-TNEG', 'name' => 'Barang Ketebalan Negatif', 'category' => 'Hollo',
                'unit' => 'btg', 'cost_price' => 1000, 'sell_price_retail' => 1100,
                'initial_stock' => 0, 'warehouse_code' => 'GD-UTAMA',
                'thickness_mm' => '-1',
            ],
        ] );

        assert( $result['success'] === true, 'Impor harus sukses meski ada baris rusak.' );
        assert( $result['imported'] === 2, 'Hanya 2 baris valid yang diimpor.' );
        assert( count( $result['errors'] ) === 2, 'Dua baris ketebalan rusak harus jadi error per baris.' );

        $repo = new ProductRepository();
        $p = $repo->find_by_sku( 'IMP-T15' );
        assert( $p !== null, 'Produk 1,5mm harus terimpor.' );
        assert( abs( (float) $p['thickness_mm'] - 1.5 ) < 0.001, 'thickness_mm harus 1.5.' );
        assert( ( $p['thickness_color'] ?? null ) === 'oranye', '1,5mm harus berwarna oranye.' );
        echo "  [PASS] test_import_thickness_normalized\n";

        $p2 = $repo->find_by_sku( 'IMP-TNONE' );
        assert( $p2 !== null, 'Produk tanpa ketebalan harus terimpor.' );
        assert( empty( $p2['thickness_mm'] ), 'thickness_mm kosong harus NULL/0.' );
        echo "  [PASS] test_import_thickness_absent_is_null\n";

        assert( $repo->find_by_sku( 'IMP-TBAD' ) === null, 'Ketebalan non-angka tidak boleh terimpor.' );
        assert( $repo->find_by_sku( 'IMP-TNEG' ) === null, 'Ketebalan negatif tidak boleh terimpor.' );
        echo "  [PASS] test_import_thickness_invalid_rows_rejected\n";
    }
}

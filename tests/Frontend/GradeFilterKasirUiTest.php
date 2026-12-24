<?php
namespace SagaraBaja\Tests\Frontend;
/** 0.17.81: filter grade Laba/PO/penjualan + UI kasir rapi. */
class GradeFilterKasirUiTest {
	public function run(): void {
		$root = dirname( __DIR__, 2 );
		$read = static fn( string $f ): string => (string) file_get_contents( $root . '/' . $f );
		$report = $read( 'modules/accounting/Services/ReportService.php' );
		assert( str_contains( $report, 'function productProfit' ) && str_contains( $report, 'thickness_mm' ), 'Laba per barang + grade harus ada.' );
		assert( str_contains( $read( 'modules/accounting/Frontend/ReportsFrontend.php' ), 'Laba per Barang' ), 'Tabel laba per barang harus tampil.' );
		assert( str_contains( $read( 'modules/purchasing/Frontend/PurchasingFrontend.php' ), 'grade_select_html' ), 'Filter grade PO harus ada.' );
		assert( str_contains( $read( 'modules/sales/Frontend/SalesFrontend.php' ), 'grade_select_html' ), 'Filter grade penjualan harus ada.' );
		$css = $read( 'assets/css/sb-frontend.css' );
		assert( str_contains( $css, '0.17.81 UI kasir' ) && str_contains( $css, 'max-width: 1280px' ), 'UI kasir 1280 harus ada.' );
		assert( str_contains( $css, '#sb-pos-app button' ) && str_contains( $css, 'min-height: 44px' ), 'Tombol kasir 44px.' );
		$pos = $read( 'modules/sales/Frontend/PosFrontend.php' );
		assert( ! str_contains( $pos, 'height: 100vh; overflow: hidden' ), 'POS tidak boleh terkunci tidak bisa scroll.' );
		echo "  [PASS] test_grade_filter_kasir_ui\n";
	}
}

<?php
// 0.18.0 POS modern no AI slop + grade warna + filter stok.
$pos = file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
$css = file_get_contents( __DIR__ . '/../../assets/css/sb-pos-modern.css' );
$stock = file_get_contents( __DIR__ . '/../../modules/inventory/Frontend/StockFrontend.php' );
assert( str_contains( $pos, 'sb-pos-modern.css' ), 'POS memuat CSS modern' );
assert( str_contains( $pos, 'sb-grade-dot' ), 'pill grade titik warna' );
assert( ! str_contains( $pos, '🛒' ) && ! str_contains( $pos, '💵' ), 'tanpa emoji slop' );
assert( ! str_contains( $css, 'linear-gradient' ) && ! str_contains( $css, 'box-shadow:0 0' ), 'tanpa gradien/glow' );
assert( str_contains( $css, '#pos-right-panel{display:flex!important' ), 'panel keranjang flex terlihat penuh (0.18.3, bukan sticky menutup)' );
assert( str_contains( $stock, 'grade_select_html' ), 'filter grade stok' );
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
assert( ThicknessColorService::color_name( 0.8 ) === 'kuning' );
assert( ThicknessColorService::color_name( 1.0 ) === 'merah' );
assert( ThicknessColorService::color_name( 1.2 ) === 'biru' );
assert( ThicknessColorService::color_name( 1.6 ) === 'oranye' );
assert( ThicknessColorService::color_name( 2.0 ) === 'putih' );
echo "[PASS] PosModern0180Test\n";

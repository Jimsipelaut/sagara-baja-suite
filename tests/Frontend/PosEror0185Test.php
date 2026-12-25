<?php
// 0.18.6 POS marketing eror serius diperbaiki + terang lebar modern.
$pos = file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
$css = file_get_contents( __DIR__ . '/../../assets/css/sb-pos-modern.css' );
$pdf = file_get_contents( __DIR__ . '/../../modules/sales/Services/PdfInvoiceService.php' );
// Penyebab fatal: closure $unit_label di login, dipakai di grid.
assert( str_contains( $pos, 'private static function unit_label( array $prod ): string' ), 'unit_label method, bukan closure salah taruh' );
assert( ! str_contains( $pos, '$unit_label = static function' ), 'closure unit_label lama hilang' );
assert( ! str_contains( $pos, '$unit_label( $prod )' ), 'grid tidak memanggil variabel closure' );
assert( substr_count( $pos, 'self::unit_label( $prod )' ) >= 2, 'grid memakai self::unit_label' );
// CSS modern dimuat sebelum grid agar POS terang sejak awal.
assert( strpos( $pos, 'sb-pos-modern.css' ) < strpos( $pos, 'id="products-grid"' ), 'CSS POS dimuat sebelum grid' );
assert( substr_count( $pos, 'sb-pos-modern.css' ) === 1, 'CSS POS tidak dobel' );
// Lebar penuh, tidak sempit 1280 gelap.
assert( str_contains( $pos, 'max-width:none;margin:0;background:#f4f6f8' ), 'POS lebar penuh terang' );
assert( ! str_contains( $pos, 'max-width:1280px;margin:0 auto;background:#090d16' ), 'POS sempit gelap hilang' );
assert( str_contains( $css, '#sb-pos-app{width:100%!important;max-width:none!important' ), 'CSS POS lebar penuh' );
assert( str_contains( $css, '#pos-right-panel{flex:0 0 400px!important' ), 'keranjang tetap 400px jelas' );
// Kategori ringkas.
assert( str_contains( $pos, "'Kategori lain ('" ), 'kategori kecil digabung Kategori lain' );
assert( str_contains( $pos, '$cat[\'count\'] >= 5' ), 'kategori utama >=5 barang' );
// Konfigurasi cetak LX-310.
assert( str_contains( $pdf, 'Epson LX-310' ) && str_contains( $pdf, 'Continuous Form 3 Ply NCR' ), 'panduan cetak LX-310 3 Ply NCR' );
assert( str_contains( $pdf, '241,3 × 279,4 mm' ) && str_contains( $pdf, 'Browser → Windows Driver' ), 'ukuran + metode cetak LX-310' );
echo "[PASS] PosEror0185Test\n";

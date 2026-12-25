<?php
// 0.18.3 perbaikan audit POS marketing.
$pos = file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
$css = file_get_contents( __DIR__ . '/../../assets/css/sb-pos-modern.css' );
$inv = file_get_contents( __DIR__ . '/../../modules/inventory/Admin/InventoryAdmin.php' );
assert( str_contains( $pos, 'id="pos-category"' ), 'kategori dropdown ringkas' );
assert( ! str_contains( $pos, 'id="category-pills"' ), 'chip kategori sampah hilang' );
assert( str_contains( $pos, 'kategori uji' ), 'kategori uji dibuang' );
assert( str_contains( $pos, 'unit_label' ) && str_contains( $pos, "'KG' => 'kg'" ), 'satuan tampil sesuai barang' );
assert( str_contains( $pos, 'data-disabled' ) && str_contains( $pos, "el.dataset.disabled === '1'" ), 'stok0/harga0 tidak bisa ditambah' );
assert( str_contains( $pos, 'Harga belum diisi' ) && str_contains( $pos, 'Habis' ), 'penanda harga0/stok0' );
assert( str_contains( $css, '.grade-pill.active{background:#1d4ed8!important;color:#fff!important' ), 'filter grade highlight jelas' );
assert( str_contains( $css, '#cart-list{flex:1 1 auto!important' ), 'daftar keranjang terlihat' );
assert( str_contains( $css, '.sb-pos-pay{flex:0 1 auto;max-height:58%;overflow-y:auto;position:static!important' ), 'ringkasan tidak menutup keranjang' );
assert( strpos( $pos, 'id="row-special-discount"' ) < strpos( $pos, 'Diskon Nota (Rp)' ), 'struktur diskon tidak bersarang' );
assert( str_contains( $inv, 'button button-primary button-hero' ), 'tombol Lihat Pratinjau terlihat' );
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
assert( ThicknessColorService::GRADES === [0.8,1.0,1.2,1.6,2.0], 'grade resmi hanya lima' );
assert( ThicknessColorService::color_name(1.5) === null && ThicknessColorService::color_name(0.7) === null && ThicknessColorService::color_name(3.0) === null, 'ketebalan lain bukan grade' );
assert( ThicknessColorService::color_name(1.6) === 'oranye', '1,6 orange' );
echo "[PASS] PosMarketing0183Test\n";

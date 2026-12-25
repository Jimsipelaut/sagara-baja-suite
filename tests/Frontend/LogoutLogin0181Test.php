<?php
// 0.18.1 logout mendarat di halaman login, bukan beranda compro.
use SagaraBaja\Core\Frontend\AppShell;
$url = AppShell::logout_url();
assert( str_contains( $url, 'wp-login.php?action=logout' ), 'logout lewat wp-login' );
$decoded = urldecode( urldecode( $url ) );
assert( str_contains( $decoded, 'wp-login.php?redirect_to=' ), 'sesudah logout ke halaman login' );
assert( str_contains( $decoded, '/dashboard/' ), 'login berikutnya kembali dashboard' );
assert( ! str_contains( $decoded, 'redirect_to=http://example.test&' ), 'tidak ke beranda compro' );
foreach ( [ 'core', 'modules' ] as $dir ) {
    $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/../../' . $dir ) );
    foreach ( $it as $f ) {
        if ( $f->isFile() && $f->getExtension() === 'php' ) {
            assert( ! str_contains( file_get_contents( $f->getPathname() ), 'wp_logout_url( home_url' ), 'logout beranda tersisa di ' . $f->getPathname() );
        }
    }
}
echo "[PASS] LogoutLogin0181Test\n";

<?php
/**
 * Buat enam ZIP plugin Sagara Baja 0.17.89 dari monorepo lokal.
 * Pemakaian: php tools/build-plugin-packages.php [folder-output]
 */
if ( defined( 'ABSPATH' ) ) {
    exit;
}
$root = dirname( __DIR__ );
$output = $argv[1] ?? $root . '/dist';
if ( ! class_exists( 'ZipArchive' ) ) {
    fwrite( STDERR, "ZipArchive tidak tersedia.\n" );
    exit( 2 );
}
if ( ! is_dir( $output ) && ! mkdir( $output, 0777, true ) ) {
    fwrite( STDERR, "Folder output tidak dapat dibuat: {$output}\n" );
    exit( 2 );
}

// 0.17.89: izin entri ZIP dipaksa, apa pun izin file lokal.
// File VM berizin 0660 tersimpan apa adanya di ZIP, lalu hasil
// extract cPanel ikut 0660 sehingga aset publik (CSS/JS/gambar)
// kena 403 dan halaman tampil tanpa CSS (logo raksasa).
// Atribut Unix: file 0100644, folder 040755.
function set_zip_permissions( ZipArchive $zip, string $name, bool $is_dir ): void {
    $mode = $is_dir ? 040755 : 0100644;
    if ( ! $zip->setExternalAttributesName( $name, ZipArchive::OPSYS_UNIX, $mode << 16 ) ) {
        fwrite( STDERR, "Gagal mengatur izin entri ZIP: {$name}\n" );
        exit( 1 );
    }
}

function add_tree( ZipArchive $zip, string $source, string $prefix, array $exclude_top = [] ): void {
    $zip->addEmptyDir( $prefix );
    set_zip_permissions( $zip, $prefix . '/', true );
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ( $iterator as $item ) {
        $path = $item->getPathname();
        $relative = str_replace( '\\', '/', substr( $path, strlen( $source ) + 1 ) );
        $top = explode( '/', $relative )[0];
        if ( in_array( $top, $exclude_top, true ) ) {
            continue;
        }
        $zip_path = $prefix . '/' . $relative;
        if ( $item->isDir() ) {
            $zip->addEmptyDir( $zip_path );
            set_zip_permissions( $zip, $zip_path . '/', true );
        } else {
            $zip->addFile( $path, $zip_path );
            set_zip_permissions( $zip, $zip_path, false );
        }
    }
}

$packages = [
    'sagara-baja-core' => [ $root, [ '.git', '.gitignore', 'plugins', 'tests', 'dist', 'packages', 'tools', 'snippets', 'compro-v2', '.github', 'README.md', 'PROGRESS.md', 'INSTALL.md', 'SOUL.md' ] ],
];
foreach ( [ 'owner', 'admin', 'marketing', 'kasir', 'karyawan' ] as $role ) {
    $packages[ 'sagara-baja-' . $role ] = [ $root . '/plugins/sagara-baja-' . $role, [] ];
}

foreach ( $packages as $slug => [ $source, $exclude ] ) {
    $file = rtrim( $output, '/' ) . '/' . $slug . '-0.17.89.zip';
    $zip = new ZipArchive();
    if ( $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
        fwrite( STDERR, "Gagal membuat {$file}\n" );
        exit( 1 );
    }
    add_tree( $zip, $source, $slug, $exclude );
    $zip->close();
    echo $file . "\n";
}

<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ProtectedUpload (SEDANG Tema 2 audit menyeluruh Naufal, 0.17.30)
 *
 * Berkas sensitif (lampiran izin/sakit, dokumen karyawan) tinggal
 * di uploads/ yang secara bawaan bisa diakses publik lewat URL.
 * Perlindungan berlapis yang bisa dilakukan dari plugin:
 * 1. Nama berkas acak 128-bit — URL tidak bisa ditebak dari nama
 *    asli (mis. "surat-sakit-budi.pdf").
 * 2. Folder diberi index.php kosong + .htaccess (Apache) +
 *    web.config (IIS) penolak akses langsung.
 * 3. Unduhan hanya lewat handler ber-capability + nonce (di
 *    pemanggil), bukan tautan publik uploads/.
 * Batas jujur: di Nginx .htaccess/web.config tidak dibaca —
 * nama acak + handler adalah pertahanan yang tersisa dari sisi
 * plugin; penolakan lokasi uploads/sb-* di konfigurasi Nginx
 * adalah pekerjaan server/hosting.
 */
final class ProtectedUpload {

	/** Nama berkas acak tak tertebak dengan ekstensi yang sama. */
	public static function random_file_name( string $extension ): string {
		$ext = strtolower( preg_replace( '/[^a-z0-9]/', '', $extension ) );
		return bin2hex( random_bytes( 16 ) ) . ( $ext !== '' ? '.' . $ext : '' );
	}

	/**
	 * Tulis berkas perlindungan folder (index.php, .htaccess,
	 * web.config). Isi diperbarui bila berbeda agar folder lama
	 * ikut mendapat aturan terbaru. Diam bila folder tidak ada.
	 */
	public static function protect_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = [
			'index.php'  => "<?php\n// Mencegah penelusuran isi folder.\n",
			'.htaccess'  => "Options -Indexes\n<Files *>\n\tRequire all denied\n\tOrder Deny,Allow\n\tDeny from all\n</Files>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n",
		];
		foreach ( $files as $name => $content ) {
			$path = rtrim( $dir, '/' ) . '/' . $name;
			if ( ! file_exists( $path ) || file_get_contents( $path ) !== $content ) {
				file_put_contents( $path, $content );
			}
		}
	}

	/**
	 * Path absolut berkas $relative di dalam $base_dir, atau null
	 * bila berkas tidak ada / keluar dari folder dasar (path
	 * traversal). Pemanggil wajib memeriksa capability + nonce
	 * SEBELUM memanggil ini untuk unduhan.
	 */
	public static function resolve_inside( string $base_dir, string $relative ): ?string {
		$base = realpath( rtrim( $base_dir, '/' ) );
		if ( $base === false ) {
			return null;
		}
		$real = realpath( rtrim( $base_dir, '/' ) . '/' . ltrim( $relative, '/' ) );
		if ( $real === false || ! is_file( $real ) ) {
			return null;
		}
		if ( $real !== $base && ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		return $real;
	}

	public static function mime_for_extension( string $extension ): string {
		return match ( strtolower( $extension ) ) {
			'jpg', 'jpeg' => 'image/jpeg',
			'png'         => 'image/png',
			'pdf'         => 'application/pdf',
			default       => 'application/octet-stream',
		};
	}
}

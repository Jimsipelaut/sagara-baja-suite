<?php
namespace SagaraBaja\Tests\Frontend;

/**
 * Kontrak scanner kamera absensi (0.17.74): BarcodeDetector dan
 * jsQR berlapis, varian frame, status jelas, kamera 720p/fokus.
 */
class ScanCameraRobustTest {

	public function run(): void {
		$src = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/attendance/Frontend/ScanFrontend.php' );

		// Kedua scanner dipakai pada halaman admin dan mandiri.
		assert( substr_count( $src, 'render_scanner_script(' ) >= 3, 'Scanner bersama harus dipakai admin + mandiri.' );
		assert( str_contains( $src, "render_scanner_script( 'sb-admin-qr', 'sb-admin-qr-code', 'SBQR-', true )" ), 'Scanner admin harus tetap SBQR dan auto-submit.' );
		assert( str_contains( $src, "render_scanner_script( 'sb-fe-scan', 'sb-fe-scan-barcode', '', false )" ), 'Scanner mandiri harus mengisi barcode titik absensi.' );

		// Detector native gagal/kosong harus lanjut ke jsQR, bukan eksklusif.
		assert( str_contains( $src, 'detector.detect(video)' ), 'BarcodeDetector harus dicoba.' );
		assert( str_contains( $src, 'if (!foundByDetector && scanning && !finished) { tryJsQr(); }' ), 'jsQR harus fallback nyata sesudah detector kosong/gagal.' );
		assert( ! str_contains( $src, '} else if (window.jsQR' ), 'Pola eksklusif detector-atau-jsQR lama tidak boleh kembali.' );

		// Varian frame jsQR + throttle.
		foreach ( [ 'drawVariant', '0.72', '0.52', 'rotate = 90', 'rotate = 270', "inversionAttempts:'attemptBoth'", '960 / Math.max(sw, sh)', 'setTimeout(loop, 110)' ] as $needle ) {
			assert( str_contains( $src, $needle ), 'Varian/throttle jsQR hilang: ' . $needle );
		}

		// Kamera dan fokus.
		foreach ( [ "facingMode:{ideal:'environment'}", 'width:{ideal:1280}', 'height:{ideal:720}', "focusMode:'continuous'", 'getCapabilities()' ] as $needle ) {
			assert( str_contains( $src, $needle ), 'Constraint kamera hilang: ' . $needle );
		}

		// Status yang terlihat pengguna, termasuk kegagalan library.
		foreach ( [
			'Kamera aktif, mencari QR',
			'QR terbaca, mencatat absensi',
			'Barcode terbaca. Tekan Scan untuk mencatat absensi.',
			'Kamera ditolak atau tidak tersedia',
			'Library pemindai QR gagal dimuat. Isi kode secara manual',
			'role="status" aria-live="polite"',
		] as $needle ) {
			assert( str_contains( $src, $needle ), 'Status scanner hilang: ' . $needle );
		}

		// Kontrak lama tidak berubah.
		foreach ( [ 'sb_admin_qr_scan', 'sb_admin_qr_scan_nonce', 'sb_scan_attendance', 'sb_scan_attendance_nonce', 'name="qr_code"', 'name="barcode_value"' ] as $needle ) {
			assert( str_contains( $src, $needle ), 'Kontrak scan lama berubah: ' . $needle );
		}
		assert( ! str_contains( $src, 'geolocation' ) && ! str_contains( $src, 'Ambil GPS' ) && ! str_contains( $src, 'name="latitude"' ) && ! str_contains( $src, 'name="longitude"' ), 'Scanner tidak boleh meminta koordinat.' );
		echo "  [PASS] test_scan_camera_robust_contract\n";
		$this->test_qr_libraries_bundled_locally_no_cdn();
	}

	private function test_qr_libraries_bundled_locally_no_cdn(): void {
		$scan = (string) file_get_contents( SB_PLUGIN_DIR . 'modules/attendance/Frontend/ScanFrontend.php' );
		assert( ! str_contains( $scan, 'cdnjs.cloudflare.com' ), 'Scanner/kartu QR tidak boleh bergantung CDN cdnjs.' );
		assert( ! str_contains( $scan, 'https://cdn' ), 'Tidak boleh ada URL CDN library QR.' );
		foreach ( [ 'assets/js/vendor/jsQR.js', 'assets/js/vendor/jsQR-LICENSE.txt', 'assets/js/vendor/qrcode.min.js', 'assets/js/vendor/qrcodejs-LICENSE.txt' ] as $rel ) {
			assert( is_file( SB_PLUGIN_DIR . $rel ) && filesize( SB_PLUGIN_DIR . $rel ) > 0, "Aset QR lokal hilang: {$rel}" );
		}
		$assets = (string) file_get_contents( SB_PLUGIN_DIR . 'core/Frontend/FrontendAssets.php' );
		assert( str_contains( $assets, "wp_enqueue_script( self::JSQR_HANDLE" ), 'jsQR lokal harus di-enqueue dari plugin.' );
		assert( str_contains( $assets, "wp_enqueue_script( self::QRCODE_HANDLE" ), 'qrcodejs lokal harus di-enqueue dari plugin.' );
		echo "  [PASS] test_qr_libraries_bundled_locally_no_cdn\n";
	}
}

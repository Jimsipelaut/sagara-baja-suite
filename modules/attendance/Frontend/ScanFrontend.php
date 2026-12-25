<?php
namespace SagaraBaja\Modules\Attendance\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\EmployeeQrService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ScanFrontend — halaman Scan Absensi front-end (0.13.0).
 *
 * Shortcode: [sb_scan_attendance]
 * Halaman otomatis: /scan-absensi/ (id tersimpan di option
 * 'sb_scan_page_id', dibuat idempoten via PageManager).
 *
 * Pegawai login dengan akunnya sendiri lalu scan barcode untuk
 * DIRINYA SENDIRI — tidak ada dropdown pilih karyawan di halaman
 * ini (anti titip absen). Identitas pegawai diambil dari tautan
 * akun login ↔ data karyawan (kolom user_id di sb_employees,
 * Migration_018; ditautkan admin di form karyawan).
 *
 * Dua cara absen, tanpa koordinat: admin/kasir men-scan QR
 * karyawan, atau karyawan login men-scan barcode toko untuk
 * dirinya sendiri. Pengiriman memakai handler admin-post yang
 * sudah ada; validasi barcode/QR, device binding (scan mandiri),
 * dan jam buka berjalan di ScanService.
 */
class ScanFrontend {

	public const PAGE_SLUG   = 'scan-absensi';
	public const PAGE_OPTION = 'sb_scan_page_id';
	public const PAGE_TITLE  = 'Scan Absensi';

	public static function register(): void {
		add_shortcode( 'sb_scan_attendance', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'init', [ self::class, 'maybe_serve_pwa' ] ); // 0.18.13
		add_action( 'wp_head', [ self::class, 'pwa_head' ] );
	}

	// 0.18.13 PWA Absen: manifest + service worker + tombol unduh.
	public static function maybe_serve_pwa(): void {
		if ( isset( $_GET['sb_pwa_manifest'] ) ) {
			header( 'Content-Type: application/manifest+json' );
			$icon = ( defined( 'SB_PLUGIN_URL' ) ? SB_PLUGIN_URL : '' ) . 'assets/images/';
			echo wp_json_encode( [ 'name' => 'Absen Sagara Baja', 'short_name' => 'Absen SB', 'start_url' => self::page_url(), 'scope' => self::page_url(), 'display' => 'standalone', 'background_color' => '#ffffff', 'theme_color' => '#2563eb', 'icons' => [ [ 'src' => $icon . 'icon-192.png', 'sizes' => '192x192', 'type' => 'image/png' ], [ 'src' => $icon . 'icon-512.png', 'sizes' => '512x512', 'type' => 'image/png' ] ] ] );
			exit;
		}
		if ( isset( $_GET['sb_pwa_sw'] ) ) {
			header( 'Content-Type: application/javascript' );
			echo "self.addEventListener('install',e=>self.skipWaiting());self.addEventListener('fetch',e=>{});";
			exit;
		}
	}
	public static function pwa_head(): void {
		if ( ! is_page( self::PAGE_SLUG ) ) { return; }
		echo '<link rel="manifest" href="' . esc_url( home_url( '/?sb_pwa_manifest=1' ) ) . '">';
		echo '<meta name="theme-color" content="#2563eb"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="Absen SB">';
		echo '<link rel="apple-touch-icon" href="' . esc_url( ( defined( 'SB_PLUGIN_URL' ) ? SB_PLUGIN_URL : '' ) . 'assets/images/icon-192.png' ) . '">';
	}
	public static function pwa_install_button(): string {
		$sw = home_url( '/?sb_pwa_sw=1' ); $scope = self::page_url();
		return '<div style="margin:16px 0;text-align:center"><button type="button" id="sb-pwa-install" style="padding:14px 22px;background:#2563eb;color:#fff;border:none;border-radius:10px;font-size:16px;font-weight:700;cursor:pointer">📱 Unduh Aplikasi Absen</button>'
		. '<p style="font-size:13px;color:#64748b;margin:8px 0 0">Pasang di HP, buka langsung tanpa cari link. Tampilannya tetap seperti website ini.</p></div>'
		. '<script>(function(){var d=null;if("serviceWorker" in navigator){navigator.serviceWorker.register(' . wp_json_encode( $sw ) . ',{scope:' . wp_json_encode( $scope ) . '}).catch(function(){});}window.addEventListener("beforeinstallprompt",function(e){e.preventDefault();d=e;});var b=document.getElementById("sb-pwa-install");if(b){b.addEventListener("click",function(){if(d){d.prompt();}else{alert("Di Chrome HP: menu ⋮ → Tambahkan ke layar utama / Instal aplikasi. Di iPhone Safari: Bagikan → Tambah ke Layar Utama.");}});}})();</script>';
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_scan_attendance]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	/**
	 * Data karyawan yang tertaut ke akun WP yang sedang login, atau
	 * null bila akun belum ditautkan. Dipakai render halaman ini dan
	 * (lewat repository yang sama) handler scan front-end — identitas
	 * selalu dari login, bukan dari POST.
	 */
	public static function employee_for_current_user(): ?array {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return null;
		}
		return ( new EmployeeRepository() )->findByUserId( $user_id );
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		// Audit B (RENDAH): scan ikut jaring pengaman CSS/sync
		// seperti shortcode lain.
		SyncEngine::enqueue();
		if ( ! is_user_logged_in() ) {
			return self::pwa_install_button() . self::render_login_view();
		}
		if ( ! current_user_can( 'sb_record_attendance' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang absensi.' );
		}

		// Alur utama 0.17.53: Owner/Admin men-scan QR karyawan.
		// 0.17.62: kasir yang men-scan (sb_scan_employee_qr).
		$mode = isset( $_GET['mode'] ) ? sanitize_text_field( wp_unslash( $_GET['mode'] ) ) : '';
		if ( self::can_scan_others() && $mode !== 'self' ) {
			return self::pwa_install_button() . self::render_admin_scan_view();
		}

		$employee = self::employee_for_current_user();
		if ( $employee === null ) {
			return self::render_unlinked_view();
		}
		if ( (int) ( $employee['is_active'] ?? 0 ) !== 1 ) {
			return self::render_denied_view( 'Akun Anda terhubung ke data karyawan yang sudah nonaktif. Hubungi admin.' );
		}

		return self::pwa_install_button() . self::render_scan_view( $employee );
	}

	/** Boleh men-scan QR karyawan lain: kasir, Ramdan/Owner, pengelola karyawan. */
	public static function can_scan_others(): bool {
		return current_user_can( Capabilities::SCAN_EMPLOYEE_QR )
			|| current_user_can( Capabilities::MANAGE_EMPLOYEES );
	}

	private static function render_scan_view( array $employee ): string {
		$notice      = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error       = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$scan_status = isset( $_GET['scan_status'] ) ? sanitize_text_field( wp_unslash( $_GET['scan_status'] ) ) : '';

		$scan    = new ScanService();
		$service = new AttendanceService();
		$today   = substr( (string) SbTime::now(), 0, 10 );
		$day     = $service->getDay( (int) $employee['id'], $today );

		ob_start();
		echo AppShell::head( 'Scan Absensi', self::page_url() );
		?>
		<p style="margin:0 0 16px;color:#475569;font-size:15px;"><?php echo esc_html( $employee['name'] . ' (' . $employee['employee_code'] . ')' ); ?> — <?php echo esc_html( $employee['position'] ); ?></p>

		<?php if ( $notice === 'scanin' ) : ?><div class="sb-notice sb-notice-success">Absen masuk berhasil dicatat (<?php echo esc_html( AttendanceAdmin::status_label( $scan_status ) ); ?>).</div><?php endif; ?>
		<?php if ( $notice === 'scanout' ) : ?><div class="sb-notice sb-notice-success">Absen pulang berhasil dicatat.</div><?php endif; ?>
		<?php if ( $error !== '' ) : ?><div class="sb-notice sb-notice-error"><?php echo esc_html( $error ); ?></div><?php endif; ?>

		<p style="margin:0 0 8px;color:#475569;font-size:14px;">Tunjukkan QR di atas ke admin/kasir, atau scan barcode toko di bawah untuk absen sendiri. Mesin absen buka pukul <?php echo esc_html( $scan->openTime() ); ?>; masuk setelah <?php echo esc_html( $service->startTime() ); ?> dihitung terlambat. Scan kedua di hari yang sama tercatat sebagai pulang (jeda minimum 5 menit sesudah masuk).</p>
		<p style="margin:0 0 18px;font-size:14px;"><strong>Status hari ini:</strong>
		<?php if ( ! $day || empty( $day['check_in'] ) ) : ?>
			<?php echo esc_html( $day ? AttendanceAdmin::status_label( (string) ( $day['status'] ?? '' ) ) : 'Belum masuk' ); ?>
		<?php elseif ( empty( $day['check_out'] ) ) : ?>
			<?php echo esc_html( sprintf( 'Sudah masuk pukul %s (%s)', substr( (string) $day['check_in'], 11 ), AttendanceAdmin::status_label( (string) ( $day['status'] ?? '' ) ) ) ); ?>
		<?php else : ?>
			<?php echo esc_html( sprintf( 'Sudah pulang pukul %s', substr( (string) $day['check_out'], 11 ) ) ); ?>
		<?php endif; ?>
		</p>

		<?php echo self::render_qr_card( $employee, false ); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sb-card" style="margin-top:16px;">
			<input type="hidden" name="action" value="sb_scan_attendance">
			<input type="hidden" name="redirect_to" value="<?php echo esc_attr( self::page_url() ); ?>">
			<?php wp_nonce_field( 'sb_scan_attendance_action', 'sb_scan_attendance_nonce' ); ?>
			<video id="sb-fe-scan-video" playsinline muted style="width:100%;max-height:320px;background:#0f172a;border-radius:12px;display:none;"></video>
			<canvas id="sb-fe-scan-canvas" style="display:none;"></canvas>
			<p style="margin:12px 0;"><button type="button" id="sb-fe-scan-camera" class="sb-btn sb-btn-primary" style="padding:13px 22px;font-size:16px;">Buka Kamera Scan</button>
			<span id="sb-fe-scan-msg" role="status" aria-live="polite" style="color:#64748b;font-size:14px;margin-left:8px;"></span></p>
			<div style="margin-bottom:16px;">
				<label for="sb-fe-scan-barcode" style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Nilai Barcode</label>
				<input type="text" id="sb-fe-scan-barcode" name="barcode_value" required autocomplete="off" placeholder="Scan atau ketik nilai barcode" autofocus style="width:100%;box-sizing:border-box;padding:14px;font-size:17px;">
			</div>
			<button type="submit" class="sb-btn sb-btn-primary" style="width:100%;padding:15px;font-size:17px;">Scan</button>
		</form>
		<p style="margin:14px 0 0;color:#64748b;font-size:13px;">Perangkat ini diikat ke akun Anda pada scan pertama (anti titip absen). Bila ganti HP, minta admin melepas ikatan dari halaman Karyawan.</p>
		<?php echo self::render_scanner_script( 'sb-fe-scan', 'sb-fe-scan-barcode', '', false ); ?>
		<?php
		return self::wrap( ob_get_clean() );
	}

	/**
	 * Halaman scan admin/kasir: kamera membaca QR karyawan
	 * (BarcodeDetector dan jsQR sama-sama dicoba), fallback input
	 * manual kode. Karyawan hadir di hadapan admin/kasir.
	 */
	private static function render_admin_scan_view(): string {
		$notice        = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error         = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$employee_name = isset( $_GET['employee_name'] ) ? sanitize_text_field( wp_unslash( $_GET['employee_name'] ) ) : '';
		$scan          = new ScanService();
		ob_start();
		echo AppShell::head( 'Scan QR Karyawan', self::page_url() );
		?>
		<p style="margin:0 0 16px;color:#475569;font-size:15px;">Admin/kasir: arahkan kamera ke QR karyawan (kartu/HP karyawan) untuk catat masuk/pulang. Mesin buka pukul <?php echo esc_html( $scan->openTime() ); ?>; scan kedua di hari yang sama tercatat pulang (jeda minimum 5 menit). <a href="<?php echo esc_url( add_query_arg( 'mode', 'self', self::page_url() ) ); ?>">Scan untuk diri sendiri</a></p>
		<?php if ( $notice === 'adminscanin' ) : ?><div class="sb-notice sb-notice-success">Absen masuk <?php echo esc_html( $employee_name ); ?> berhasil dicatat.</div><?php endif; ?>
		<?php if ( $notice === 'adminscanout' ) : ?><div class="sb-notice sb-notice-success">Absen pulang <?php echo esc_html( $employee_name ); ?> berhasil dicatat.</div><?php endif; ?>
		<?php if ( $error !== '' ) : ?><div class="sb-notice sb-notice-error"><?php echo esc_html( $error ); ?></div><?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sb-card" id="sb-admin-qr-form">
			<input type="hidden" name="action" value="sb_admin_qr_scan">
			<input type="hidden" name="redirect_to" value="<?php echo esc_attr( self::page_url() ); ?>">
			<?php wp_nonce_field( 'sb_admin_qr_scan_action', 'sb_admin_qr_scan_nonce' ); ?>
			<video id="sb-admin-qr-video" playsinline muted style="width:100%;max-height:320px;background:#0f172a;border-radius:12px;display:none;"></video>
			<canvas id="sb-admin-qr-canvas" style="display:none;"></canvas>
			<p style="margin:12px 0;"><button type="button" id="sb-admin-qr-camera" class="sb-btn sb-btn-primary" style="padding:13px 22px;font-size:16px;">Buka Kamera Scan</button>
			<span id="sb-admin-qr-msg" role="status" aria-live="polite" style="color:#64748b;font-size:14px;margin-left:8px;"></span></p>
			<div style="margin-bottom:16px;">
				<label for="sb-admin-qr-code" style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Kode QR Karyawan (manual bila kamera tidak bisa)</label>
				<input type="text" id="sb-admin-qr-code" name="qr_code" required autocomplete="off" placeholder="SBQR-..." style="width:100%;box-sizing:border-box;padding:14px;font-size:17px;">
			</div>
			<button type="submit" class="sb-btn sb-btn-primary" style="width:100%;padding:15px;font-size:17px;">Catat Absensi</button>
		</form>
		<?php echo self::render_scanner_script( 'sb-admin-qr', 'sb-admin-qr-code', 'SBQR-', true ); ?>
		<?php
		return self::wrap( ob_get_clean() );
	}


	/**
	 * Scanner kamera bersama untuk QR karyawan dan barcode titik
	 * absensi. BarcodeDetector dan jsQR sama-sama dicoba: detector
	 * native yang tidak menemukan kode tidak lagi menghalangi jsQR.
	 * jsQR memeriksa frame penuh yang diperkecil, crop tengah, dan
	 * rotasi bergantian dengan throttle agar UI tidak membeku.
	 */
	private static function render_scanner_script( string $prefix, string $input_id, string $required_prefix, bool $auto_submit ): string {
		$prefix_json   = wp_json_encode( $prefix );
		$input_json    = wp_json_encode( $input_id );
		$required_json = wp_json_encode( $required_prefix );
		$submit_json   = $auto_submit ? 'true' : 'false';
		ob_start();
		?>
		<?php // jsQR lokal di-enqueue FrontendAssets (assets/js/vendor/jsQR.js). ?>
		<script>
		(function () {
			var prefix = <?php echo $prefix_json; ?>;
			var requiredPrefix = <?php echo $required_json; ?>;
			var autoSubmit = <?php echo $submit_json; ?>;
			var btn = document.getElementById(prefix + '-camera');
			var msg = document.getElementById(prefix + '-msg');
			var video = document.getElementById(prefix + '-video');
			var canvas = document.getElementById(prefix + '-canvas');
			var input = document.getElementById(<?php echo $input_json; ?>);
			if (!btn || !msg || !video || !canvas || !input) { return; }
			var form = input.form;
			var stream = null, scanning = false, finished = false, cycle = 0;
			var detector = null;
			try {
				if ('BarcodeDetector' in window) {
					detector = new BarcodeDetector({formats:['qr_code']});
				}
			} catch (e) { detector = null; }
			function setStatus(text) { msg.textContent = text; }
			function libraryReady() { return !!detector || typeof window.jsQR === 'function'; }
			if (!libraryReady()) {
				setStatus('Library pemindai QR gagal dimuat. Isi kode secara manual di bawah.');
			}
			function validCode(code) {
				code = String(code || '').trim();
				return code && (!requiredPrefix || code.indexOf(requiredPrefix) === 0) ? code : '';
			}
			function stopCamera() {
				scanning = false;
				if (stream) { stream.getTracks().forEach(function(t){ t.stop(); }); }
				stream = null;
			}
			function done(rawCode) {
				var code = validCode(rawCode);
				if (!code || finished) { return false; }
				finished = true;
				stopCamera();
				input.value = code;
				input.dispatchEvent(new Event('input', {bubbles:true}));
				input.dispatchEvent(new Event('change', {bubbles:true}));
				if (autoSubmit && form) {
					setStatus('QR terbaca, mencatat absensi...');
					form.submit();
				} else {
					setStatus('Barcode terbaca. Tekan Scan untuk mencatat absensi.');
					input.focus();
				}
				return true;
			}
			function drawVariant(kind) {
				var vw = video.videoWidth, vh = video.videoHeight;
				if (!vw || !vh) { return null; }
				var sx = 0, sy = 0, sw = vw, sh = vh, rotate = 0;
				if (kind === 1 || kind === 2) {
					var ratio = kind === 1 ? 0.72 : 0.52;
					sw = Math.floor(vw * ratio); sh = Math.floor(vh * ratio);
					sx = Math.floor((vw - sw) / 2); sy = Math.floor((vh - sh) / 2);
				} else if (kind === 3) { rotate = 90; }
				else if (kind === 4) { rotate = 270; }
				var scale = Math.min(1, 960 / Math.max(sw, sh));
				var dw = Math.max(1, Math.round(sw * scale));
				var dh = Math.max(1, Math.round(sh * scale));
				canvas.width = rotate ? dh : dw;
				canvas.height = rotate ? dw : dh;
				var ctx = canvas.getContext('2d', {willReadFrequently:true});
				ctx.save();
				if (rotate === 90) { ctx.translate(canvas.width, 0); ctx.rotate(Math.PI / 2); }
				if (rotate === 270) { ctx.translate(0, canvas.height); ctx.rotate(-Math.PI / 2); }
				ctx.drawImage(video, sx, sy, sw, sh, 0, 0, dw, dh);
				ctx.restore();
				return ctx.getImageData(0, 0, canvas.width, canvas.height);
			}
			function tryJsQr() {
				if (typeof window.jsQR !== 'function') { return false; }
				// Dua varian per siklus: cukup agresif untuk QR miring/
				// silau dari layar HP, tetapi tidak memblokir UI.
				for (var i = 0; i < 2; i++) {
					var kind = (cycle + i) % 5;
					var img = drawVariant(kind);
					if (!img) { continue; }
					var found = window.jsQR(img.data, img.width, img.height, {inversionAttempts:'attemptBoth'});
					if (found && done(found.data)) { return true; }
				}
				return false;
			}
			function schedule() {
				if (scanning && !finished) { window.setTimeout(loop, 110); }
			}
			function loop() {
				if (!scanning || finished) { return; }
				cycle++;
				var detectorAttempt = detector
					? detector.detect(video).then(function(codes){
						for (var i = 0; i < codes.length; i++) {
							if (done(codes[i].rawValue)) { return true; }
						}
						return false;
					}).catch(function(){ return false; })
					: Promise.resolve(false);
				detectorAttempt.then(function(foundByDetector){
					if (!foundByDetector && scanning && !finished) { tryJsQr(); }
					if (scanning && !finished && cycle % 12 === 0) {
						setStatus('Kamera aktif, mencari QR. Dekatkan QR, luruskan, dan kurangi silau layar.');
					}
					schedule();
				});
			}
			function applyFocus(track) {
				if (!track || !track.getCapabilities || !track.applyConstraints) { return; }
				try {
					var caps = track.getCapabilities();
					if (caps.focusMode && caps.focusMode.indexOf('continuous') !== -1) {
						track.applyConstraints({advanced:[{focusMode:'continuous'}]}).catch(function(){});
					}
				} catch (e) {}
			}
			btn.addEventListener('click', function(){
				if (scanning) { return; }
				if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
					setStatus('Kamera tidak didukung browser ini. Isi kode secara manual di bawah.');
					return;
				}
				if (!libraryReady()) {
					setStatus('Library pemindai QR gagal dimuat. Isi kode secara manual di bawah.');
					return;
				}
				finished = false;
				setStatus('Membuka kamera...');
				navigator.mediaDevices.getUserMedia({
					video:{
						facingMode:{ideal:'environment'},
						width:{ideal:1280},
						height:{ideal:720}
					},
					audio:false
				}).then(function(s){
					stream = s;
					video.srcObject = s;
					video.style.display = 'block';
					applyFocus(s.getVideoTracks()[0]);
					return video.play();
				}).then(function(){
					scanning = true;
					setStatus('Kamera aktif, mencari QR...');
					loop();
				}).catch(function(){
					stopCamera();
					setStatus('Kamera ditolak atau tidak tersedia. Izinkan kamera, atau isi kode secara manual.');
				});
			});
		})();
		</script>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Kartu QR karyawan (gambar QR via qrcodejs lokal + unduh/cetak).
	 * Dipakai detail karyawan (admin) dan halaman scan mandiri
	 * (karyawan menunjukkan QR-nya ke admin).
	 */
	public static function render_qr_card( array $employee, bool $can_regenerate ): string {
		$code = ( new EmployeeQrService() )->ensureForEmployee( (int) $employee['id'] );
		$uid  = 'sb-qr-' . (int) $employee['id'];
		ob_start();
		?>
		<div class="sb-card" style="max-width:360px;text-align:center;margin-top:16px;">
			<h3 style="margin:0 0 4px;font-size:16px;">QR Absensi</h3>
			<p style="margin:0 0 12px;color:#475569;font-size:14px;"><?php echo esc_html( $employee['name'] . ' (' . $employee['employee_code'] . ')' ); ?><br>Tunjukkan QR ini ke admin/kasir untuk absen masuk/pulang.</p>
			<div id="<?php echo esc_attr( $uid ); ?>" style="display:flex;justify-content:center;"></div>
			<p style="margin:10px 0;font-family:monospace;font-size:13px;"><?php echo esc_html( $code ); ?></p>
			<p style="margin:0;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
				<button type="button" class="sb-btn sb-btn-secondary" onclick="sbQrDownload('<?php echo esc_js( $uid ); ?>','<?php echo esc_js( (string) $employee['employee_code'] ); ?>')">Unduh QR</button>
				<button type="button" class="sb-btn sb-btn-secondary" onclick="window.print()">Cetak Kartu</button>
			</p>
			<?php if ( $can_regenerate ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;">
				<input type="hidden" name="action" value="sb_employee_qr_regenerate">
				<?php wp_nonce_field( 'sb_employee_qr_regenerate_action', 'sb_employee_qr_regenerate_nonce' ); ?>
				<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $employee['id'] ); ?>">
				<span data-sb-twostep>
					<button type="button" data-sb-twostep-open style="min-height:44px;padding:9px 14px;background:#fff;border:1px solid #d97706;color:#92400e;border-radius:8px;font-weight:600;cursor:pointer;">Buat Ulang QR (kode lama mati)</button>
					<span data-sb-twostep-confirm hidden>
						<span style="display:block;font-size:14px;margin-bottom:8px;">Yakin? QR lama langsung tidak bisa dipakai lagi.</span>
						<button type="submit" style="min-height:44px;padding:9px 14px;background:#d97706;border:1px solid #d97706;color:#fff;border-radius:8px;font-weight:600;cursor:pointer;">Ya, Buat Ulang</button>
						<button type="button" data-sb-twostep-cancel style="min-height:44px;padding:9px 14px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;font-weight:600;cursor:pointer;">Batal</button>
					</span>
				</span>
			</form>
			<script>
			(function(){document.querySelectorAll('[data-sb-twostep]').forEach(function(w){var o=w.querySelector('[data-sb-twostep-open]'),c=w.querySelector('[data-sb-twostep-confirm]'),x=w.querySelector('[data-sb-twostep-cancel]');if(!o||!c)return;o.addEventListener('click',function(){o.hidden=true;c.hidden=false;});if(x)x.addEventListener('click',function(){c.hidden=true;o.hidden=false;});});})();
			</script>
			<?php endif; ?>
		</div>
		<?php // 0.18.7 muat qrcodejs langsung agar QR tampil juga wp-admin. ?><script src="<?php echo esc_url( \SagaraBaja\Core\Frontend\FrontendAssets::qrcode_url() ); ?>"></script>
		<script>
		(function(){ var el=document.getElementById('<?php echo esc_js( $uid ); ?>'); if(el && window.QRCode){ new QRCode(el,{text:'<?php echo esc_js( $code ); ?>',width:220,height:220,correctLevel:QRCode.CorrectLevel.M}); } })();
		function sbQrDownload(uid, name){ var c=document.querySelector('#'+uid+' canvas'); var img=document.querySelector('#'+uid+' img'); var url=c?c.toDataURL('image/png'):(img?img.src:''); if(!url)return; var a=document.createElement('a'); a.href=url; a.download='qr-absensi-'+name+'.png'; a.click(); }
		</script>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_unlinked_view(): string {
		ob_start();
		?>
		<div class="sb-card" style="text-align:center;">
			<h2 style="margin:0 0 10px;font-size:20px;">Akun Belum Ditautkan</h2>
			<p style="margin:0 0 8px;color:#475569;font-size:15px;">Akun login Anda belum ditautkan ke data karyawan, jadi halaman ini belum bisa dipakai untuk scan.</p>
			<p style="margin:0;color:#475569;font-size:15px;">Minta admin menautkan akun Anda di halaman Karyawan (kolom Akun Login).</p>
			<?php if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) : ?>
				<p style="margin:18px 0 0;"><a class="sb-btn sb-btn-primary" href="<?php echo esc_url( HrFrontend::page_url() ); ?>">Buka Daftar Karyawan</a></p>
				<p style="margin:10px 0 0;color:#64748b;font-size:13px;">Anda pengelola karyawan: cari nama karyawan di daftar — baris yang belum tertaut ditandai — lalu tautkan akunnya di form Ubah (kolom Akun Login).</p>
			<?php endif; ?>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function wrap( string $inner ): string {
		// Kerangka aplikasi yang sama seperti halaman lain (Fase 3.1),
		// dalam container sempit khas halaman kios scan. Alur scan tetap
		// redirect admin-post — halaman ini memang tanpa fragmen AJAX.
		return '<div class="sb-app sb-container">'
			. AppShell::bar( 'scan' )
			. $inner . '</div>';
	}

	private static function render_denied_view( string $message ): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">' . esc_html( $message ) . '</p><p><a href="' . esc_url( AppShell::logout_url() ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<?php if ( ! empty( $settings['store_logo'] ) ) : ?>
				<img src="<?php echo esc_url( $settings['store_logo'] ); ?>" alt="Logo Sagara Baja" style="max-height:64px;max-width:200px;object-fit:contain;margin-bottom:12px;">
			<?php else : ?>
				<div style="font-size:40px;margin-bottom:12px;">📱</div>
			<?php endif; ?>
			<h2 style="margin:0 0 8px;font-size:22px;">Scan Absensi — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun karyawan Anda untuk scan absensi masuk dan pulang dari HP.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}
}

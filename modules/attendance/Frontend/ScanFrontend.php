<?php
namespace SagaraBaja\Modules\Attendance\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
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
 * Pengiriman memakai handler admin-post sb_scan_attendance yang
 * sudah ada (AttendanceAdmin::handle_scan) dengan parameter
 * redirect_to ke halaman ini; validasi GPS → barcode → device
 * binding → jarak → jam buka tetap berjalan di ScanService.
 * Halaman scan wp-admin untuk admin/owner tidak berubah.
 */
class ScanFrontend {

	public const PAGE_SLUG   = 'scan-absensi';
	public const PAGE_OPTION = 'sb_scan_page_id';
	public const PAGE_TITLE  = 'Scan Absensi';

	public static function register(): void {
		add_shortcode( 'sb_scan_attendance', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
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
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_record_attendance' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang absensi.' );
		}

		// Alur utama 0.17.53: Owner/Admin men-scan QR karyawan.
		// 0.17.62: kasir yang men-scan (sb_scan_employee_qr).
		$mode = isset( $_GET['mode'] ) ? sanitize_text_field( wp_unslash( $_GET['mode'] ) ) : '';
		if ( self::can_scan_others() && $mode !== 'self' ) {
			return self::render_admin_scan_view();
		}

		$employee = self::employee_for_current_user();
		if ( $employee === null ) {
			return self::render_unlinked_view();
		}
		if ( (int) ( $employee['is_active'] ?? 0 ) !== 1 ) {
			return self::render_denied_view( 'Akun Anda terhubung ke data karyawan yang sudah nonaktif. Hubungi admin.' );
		}

		return self::render_scan_view( $employee );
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

		<p style="margin:0 0 8px;color:#475569;font-size:14px;">Mesin absen buka pukul <?php echo esc_html( $scan->openTime() ); ?>; masuk setelah <?php echo esc_html( $service->startTime() ); ?> dihitung terlambat. Scan kedua di hari yang sama tercatat sebagai pulang (jeda minimum 5 menit sesudah masuk).</p>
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
			<div style="margin-bottom:16px;">
				<label for="sb-fe-scan-barcode" style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Nilai Barcode</label>
				<input type="text" id="sb-fe-scan-barcode" name="barcode_value" required autocomplete="off" placeholder="Scan atau ketik nilai barcode" autofocus style="width:100%;box-sizing:border-box;padding:14px;font-size:17px;">
			</div>
			<div style="margin-bottom:16px;">
				<span style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Lokasi GPS</span>
				<button type="button" id="sb-fe-scan-gps" class="sb-btn sb-btn-secondary" style="padding:12px 20px;font-size:15px;">Ambil GPS</button>
				<span id="sb-fe-scan-gps-msg" style="color:#64748b;font-size:14px;margin-left:8px;"></span><br>
				<input type="text" id="sb-fe-scan-lat" name="latitude" readonly placeholder="Lintang" style="width:48%;box-sizing:border-box;padding:10px;font-size:15px;margin-top:8px;">
				<input type="text" id="sb-fe-scan-lng" name="longitude" readonly placeholder="Bujur" style="width:48%;box-sizing:border-box;padding:10px;font-size:15px;margin-top:8px;">
			</div>
			<button type="submit" class="sb-btn sb-btn-primary" style="width:100%;padding:15px;font-size:17px;">Scan</button>
		</form>
		<p style="margin:14px 0 0;color:#64748b;font-size:13px;">Perangkat ini diikat ke akun Anda pada scan pertama (anti titip absen). Bila ganti HP, minta admin melepas ikatan dari halaman Karyawan.</p>
		<script>
		(function () {
			var btn = document.getElementById( 'sb-fe-scan-gps' );
			var msg = document.getElementById( 'sb-fe-scan-gps-msg' );
			if ( ! btn ) { return; }
			btn.addEventListener( 'click', function () {
				if ( ! navigator.geolocation ) {
					msg.textContent = 'Perangkat ini tidak mendukung GPS.';
					return;
				}
				msg.textContent = 'Mengambil lokasi...';
				navigator.geolocation.getCurrentPosition( function ( pos ) {
					document.getElementById( 'sb-fe-scan-lat' ).value = pos.coords.latitude;
					document.getElementById( 'sb-fe-scan-lng' ).value = pos.coords.longitude;
					msg.textContent = 'Lokasi didapat.';
				}, function () {
					msg.textContent = 'Gagal mengambil lokasi. Izinkan akses lokasi di browser.';
				} );
			} );
		})();
		</script>
		<?php
		return self::wrap( ob_get_clean() );
	}

	/**
	 * Halaman scan admin: kamera HP admin membaca QR karyawan
	 * (BarcodeDetector bawaan browser bila ada, fallback jsQR
	 * CDN), fallback input manual kode. GPS opsional mengikuti
	 * pengaturan sb_attendance_admin_gps_check.
	 */
	private static function render_admin_scan_view(): string {
		$notice        = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error         = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$employee_name = isset( $_GET['employee_name'] ) ? sanitize_text_field( wp_unslash( $_GET['employee_name'] ) ) : '';
		$scan          = new ScanService();
		ob_start();
		echo AppShell::head( 'Scan QR Karyawan', self::page_url() );
		?>
		<p style="margin:0 0 16px;color:#475569;font-size:15px;">Arahkan kamera ke QR karyawan (kartu/HP karyawan) untuk catat masuk/pulang. Mesin buka pukul <?php echo esc_html( $scan->openTime() ); ?>; scan kedua di hari yang sama tercatat pulang (jeda minimum 5 menit). <a href="<?php echo esc_url( add_query_arg( 'mode', 'self', self::page_url() ) ); ?>">Scan untuk diri sendiri</a></p>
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
			<span id="sb-admin-qr-msg" style="color:#64748b;font-size:14px;margin-left:8px;"></span></p>
			<div style="margin-bottom:16px;">
				<label for="sb-admin-qr-code" style="display:block;font-weight:600;margin-bottom:6px;font-size:15px;">Kode QR Karyawan (manual bila kamera tidak bisa)</label>
				<input type="text" id="sb-admin-qr-code" name="qr_code" required autocomplete="off" placeholder="SBQR-..." style="width:100%;box-sizing:border-box;padding:14px;font-size:17px;">
			</div>
			<input type="hidden" id="sb-admin-qr-lat" name="latitude">
			<input type="hidden" id="sb-admin-qr-lng" name="longitude">
			<button type="submit" class="sb-btn sb-btn-primary" style="width:100%;padding:15px;font-size:17px;">Catat Absensi</button>
		</form>
		<script src="https://cdnjs.cloudflare.com/ajax/libs/jsQR/1.4.0/jsQR.min.js"></script>
		<script>
		(function () {
			var btn = document.getElementById('sb-admin-qr-camera'), msg = document.getElementById('sb-admin-qr-msg');
			var video = document.getElementById('sb-admin-qr-video'), canvas = document.getElementById('sb-admin-qr-canvas');
			var input = document.getElementById('sb-admin-qr-code'), form = document.getElementById('sb-admin-qr-form');
			var stream = null, detector = ('BarcodeDetector' in window) ? new BarcodeDetector({formats:['qr_code']}) : null;
			if (navigator.geolocation) { navigator.geolocation.getCurrentPosition(function(p){ document.getElementById('sb-admin-qr-lat').value=p.coords.latitude; document.getElementById('sb-admin-qr-lng').value=p.coords.longitude; }, function(){}); }
			function done(code){ if(stream){stream.getTracks().forEach(function(t){t.stop();});} input.value = code.trim(); msg.textContent = 'QR terbaca, mencatat...'; form.submit(); }
			function loop(){
				if (!stream) return;
				if (detector) {
					detector.detect(video).then(function(codes){ if(codes.length){ done(codes[0].rawValue); } else { requestAnimationFrame(loop); } }).catch(function(){ requestAnimationFrame(loop); });
				} else if (window.jsQR && video.videoWidth) {
					canvas.width = video.videoWidth; canvas.height = video.videoHeight;
					var ctx = canvas.getContext('2d'); ctx.drawImage(video,0,0);
					var img = ctx.getImageData(0,0,canvas.width,canvas.height);
					var found = window.jsQR(img.data, img.width, img.height);
					if (found) { done(found.data); return; }
					requestAnimationFrame(loop);
				} else { requestAnimationFrame(loop); }
			}
			btn.addEventListener('click', function(){
				if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { msg.textContent = 'Kamera tidak didukung browser ini, isi kode manual.'; return; }
				navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'}}).then(function(s){
					stream = s; video.srcObject = s; video.style.display='block'; video.play();
					msg.textContent = 'Arahkan kamera ke QR karyawan...'; loop();
				}).catch(function(){ msg.textContent = 'Kamera ditolak/tidak tersedia, isi kode manual.'; });
			});
		})();
		</script>
		<?php
		return self::wrap( ob_get_clean() );
	}

	/**
	 * Kartu QR karyawan (gambar QR via qrcodejs CDN + unduh/cetak).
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
			<p style="margin:0 0 12px;color:#475569;font-size:14px;"><?php echo esc_html( $employee['name'] . ' (' . $employee['employee_code'] . ')' ); ?><br>Tunjukkan QR ini ke kasir untuk absen masuk/pulang.</p>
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
		<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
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
		return '<div class="sb-app sb-container sb-container-narrow">'
			. AppShell::bar( 'scan' )
			. $inner . '</div>';
	}

	private static function render_denied_view( string $message ): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">' . esc_html( $message ) . '</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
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

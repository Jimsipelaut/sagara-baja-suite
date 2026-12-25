<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\SurfaceRegistry;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Mesin sinkron tanpa refresh (Fase 3 Dashboard Depan).
 *
 * Tiga endpoint AJAX (admin-ajax.php — dikecualikan dari kunci wp-admin
 * untuk role operasional):
 *  - sb_data_versions : peta versi data per modul (DataVersion).
 *  - sb_fe_fragment   : HTML fragmen satu modul untuk konteks halaman
 *                       tertentu, dirender oleh kelas Frontend pemiliknya.
 *  - sb_notif_mark_read: tandai peristiwa lonceng terbaca.
 *  - wp_ajax_sb_fe_*  : pengiriman form halaman depan (didaftarkan oleh
 *                       tiap kelas Frontend dengan nama aksi yang sama
 *                       seperti pasangan admin_post_sb_fe_* miliknya).
 *
 * Ketiga endpoint sinkron di atas wajib nonce (NONCE_ACTION, dikirim
 * sb-sync.js sebagai _ajax_nonce dari konfigurasi SB_SYNC) DAN
 * capability staf sinkron (ChangeLog::sync_caps()); endpoint fragmen
 * ditambah capability modulnya sendiri (fragment_caps()). Login saja
 * tidak cukup — akun WordPress tanpa capability Sagara Baja ditolak.
 * Peta versi yang dikirim pun disaring per capability modul, dan
 * peristiwa disaring ChangeLog::module_caps() (peristiwa HR hanya
 * untuk peran berhak data karyawan, bukan pemegang
 * sb_record_attendance).
 *
 * JS bersama assets/js/sb-sync.js memuat ulang fragmen yang modulnya
 * berubah: instan antar-tab satu browser lewat BroadcastChannel, dan
 * per interval polling ±20 detik antar-perangkat (bukan push server).
 *
 * Semua endpoint menangkap \Throwable (batch error mentah 0.17.19):
 * TypeError/Error tidak lagi menjadi halaman error 500 non-JSON,
 * melainkan JSON error berpesan bersih; detailnya ke error_log.
 * Payload dibangun di dalam try dan wp_send_json_* dipanggil di
 * luar try (di WordPress ia mengakhiri request; di harness tes ia
 * melempar pengecualian alur kontrol yang tidak boleh tertangkap).
 */
class SyncEngine {

	/** Aksi nonce bersama ketiga endpoint sinkron. */
	public const NONCE_ACTION = 'sb_sync';

	public static function register(): void {
		add_action( 'wp_ajax_sb_data_versions', [ self::class, 'ajax_versions' ] );
		add_action( 'wp_ajax_sb_fe_fragment', [ self::class, 'ajax_fragment' ] );
		add_action( 'wp_ajax_sb_notif_mark_read', [ self::class, 'ajax_notif_mark_read' ] );
	}

	/**
	 * Peta modul => kelas Frontend yang merender fragmennya.
	 *
	 * @return array<string,class-string>
	 */
	public static function fragment_routes(): array {
		$routes = [
			'dashboard'  => \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::class,
			'sales'      => \SagaraBaja\Modules\Sales\Frontend\SalesFrontend::class,
			// 0.17.89: meja kasir — modul sinkron sendiri, bukan 'sales'.
			'kasir'      => \SagaraBaja\Modules\Sales\Frontend\CashierWorkspaceFrontend::class,
			'stock'      => \SagaraBaja\Modules\Inventory\Frontend\StockFrontend::class,
			'purchasing' => \SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend::class,
			'hr'         => \SagaraBaja\Modules\Hr\Frontend\HrFrontend::class,
			'payroll'    => \SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend::class,
			'accounting' => \SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend::class,
			'settings'   => \SagaraBaja\Core\Frontend\SettingsFrontend::class,
			'selftest'   => \SagaraBaja\Core\Frontend\SelfTestFrontend::class,
			'flowmap'    => \SagaraBaja\Core\Frontend\FlowMapFrontend::class,
		];
		if ( ! SurfaceRegistry::is_finalized() ) {
			return $routes;
		}
		$component_by_module = [
			'dashboard' => 'dashboard_frontend',
			'sales' => 'sales_frontend',
			'kasir' => 'cashier_workspace_frontend',
			'stock' => 'stock_frontend',
			'purchasing' => 'purchasing_frontend',
			'hr' => 'hr_frontend',
			'payroll' => 'payroll_frontend',
			'accounting' => 'reports_frontend',
			'settings' => 'settings_frontend',
			'selftest' => 'self_test_frontend',
			'flowmap' => 'flow_map_frontend',
		];
		foreach ( $routes as $module => $class ) {
			if ( ! SurfaceRegistry::is_declared( $component_by_module[ $module ] ) ) {
				unset( $routes[ $module ] );
			}
		}
		return $routes;
	}

	/**
	 * Render fragmen satu modul. Pemeriksaan capability dilakukan oleh
	 * kelas Frontend pemilik modul (sama seperti shortcode-nya).
	 *
	 * @param array<string,mixed> $params Konteks halaman (id, view, periode, dst).
	 */
	public static function render_fragment( string $module, array $params ): string {
		$routes = self::fragment_routes();
		if ( ! isset( $routes[ $module ] ) ) {
			return '';
		}
		$class = $routes[ $module ];
		if ( ! method_exists( $class, 'render_fragment' ) ) {
			return '';
		}
		return (string) $class::render_fragment( $params );
	}

	/** Endpoint: peta versi data per modul + peristiwa perubahan baru. */
	public static function ajax_versions(): void {
		self::guard_sync();
		try {
			$payload = array_merge( [ 'versions' => self::visible_versions() ], self::events_payload() );
		} catch ( \Throwable $e ) {
			self::send_clean_error( $e, 'Gagal memuat versi data' );
			return;
		}
		wp_send_json_success( $payload );
	}

	/**
	 * Gerbang bersama endpoint sinkron: login + capability staf
	 * sinkron + nonce. Menjawab JSON error dan berhenti (di
	 * WordPress nyata wp_send_json_error mengakhiri request).
	 */
	private static function guard_sync(): void {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => 'Silakan masuk terlebih dahulu.' ], 401 );
		}
		if ( ! ChangeLog::current_user_can_sync() ) {
			wp_send_json_error( [ 'message' => 'Anda tidak memiliki wewenang untuk tindakan ini.' ], 403 );
		}
		$nonce = '';
		if ( isset( $_POST['_ajax_nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['_ajax_nonce'] ) );
		} elseif ( isset( $_POST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
		}
		if ( ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( [ 'message' => 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.' ], 403 );
		}
	}

	/**
	 * Capability yang memberi hak meminta fragmen satu modul lewat
	 * endpoint — cermin gerbang render_fragment() kelas pemiliknya.
	 * Modul 'hr' tetap boleh untuk sb_record_attendance (seksi
	 * Absensi & Izin memang untuk pemegangnya; seksi karyawan di
	 * dalamnya disaring HrFrontend sendiri), berbeda dari peristiwa
	 * HR yang lebih ketat. 'dashboard' boleh untuk staf sinkron mana
	 * pun (ringkasannya disaring per capability di dalamnya).
	 *
	 * @return string[]
	 */
	public static function fragment_caps( string $module ): array {
		$map = [
			'dashboard'  => ChangeLog::sync_caps(),
			'sales'      => [ 'sb_view_sales' ],
			'kasir'      => [ 'sb_process_sale' ],
			'stock'      => [ 'sb_view_inventory' ],
			'purchasing' => [ 'sb_view_purchasing' ],
			'hr'         => [ 'sb_view_employees', 'sb_record_attendance' ],
			'payroll'    => [ 'sb_view_payroll' ],
			'accounting' => [ 'sb_view_accounting', 'sb_view_financial_reports' ],
			'settings'   => [ 'sb_manage_settings' ],
			'selftest'   => [ 'sb_run_self_test' ],
			'flowmap'    => [ 'sb_view_flow_map' ],
		];
		return $map[ $module ] ?? [];
	}

	/**
	 * Peta versi yang boleh diterima user semasa: modul yang
	 * peristiwanya boleh ia terima, ditambah 'hr' untuk pemegang
	 * sb_record_attendance (fragmen Absensi harus ikut segar walau
	 * peristiwa HR tidak dikirim ke mereka) dan 'dashboard' untuk
	 * staf sinkron mana pun.
	 *
	 * @return array<string,int>
	 */
	public static function visible_versions(): array {
		$all = DataVersion::all();
		$out = [];
		foreach ( $all as $module => $version ) {
			if ( ChangeLog::current_user_can_module( $module )
				|| ( $module === 'hr' && function_exists( 'current_user_can' ) && current_user_can( 'sb_record_attendance' ) ) ) {
				$out[ $module ] = $version;
			}
		}
		return $out;
	}

	/**
	 * Jawab JSON error berpesan bersih untuk Throwable apa pun;
	 * detail teknisnya dicatat ke error_log. Pesan domain
	 * (InvalidArgument/Runtime) diteruskan; sisanya pesan umum
	 * dengan status 500 (tetap JSON, bisa dibaca sb-sync.js).
	 */
	private static function send_clean_error( \Throwable $e, string $context ): void {
		$known = $e instanceof \InvalidArgumentException || $e instanceof \RuntimeException;
		if ( ! $known ) {
			// Hanya kegagalan tak terduga yang dicatat; penolakan
			// domain (validasi/stok) adalah alur normal, bukan error
			// server, dan mencatatnya hanya memenuhi log.
			SafeError::logThrowable( $e, $context );
		}
		wp_send_json_error(
			[ 'message' => SafeError::publicMessage( $e, 'Terjadi kesalahan di server. Coba lagi; bila berulang, hubungi pengelola.' ) ],
			$known ? null : 500
		);
	}

	/**
	 * Muatan notifikasi untuk respons AJAX (0.16.0): peristiwa yang boleh
	 * diterima user semasa sejak id terakhir yang dilihat klien
	 * (parameter sb_since_event), id peristiwa terakhir, dan jumlah
	 * belum dibaca untuk lonceng. Peristiwa perbuatan sendiri ikut
	 * dikirim — penekanannya terjadi di klien (user_id + client_id).
	 *
	 * @return array{events:array<int,array<string,mixed>>, latest_event_id:int, unread:int}
	 */
	public static function events_payload(): array {
		$since = isset( $_POST['sb_since_event'] ) ? (int) $_POST['sb_since_event'] : 0;
		$events = [];
		foreach ( ChangeLog::visible_since( $since ) as $event ) {
			$events[] = ChangeLog::client_shape( $event );
		}
		return [
			'events'          => $events,
			'latest_event_id' => ChangeLog::latest_id(),
			'unread'          => ChangeLog::unread_count( (int) get_current_user_id() ),
		];
	}

	/** Endpoint: panel lonceng dibuka — tandai semua peristiwa terbaca. */
	public static function ajax_notif_mark_read(): void {
		self::guard_sync();
		try {
			ChangeLog::mark_read( (int) get_current_user_id() );
			$payload = [
				'unread'          => 0,
				'latest_event_id' => ChangeLog::latest_id(),
			];
		} catch ( \Throwable $e ) {
			self::send_clean_error( $e, 'Gagal menandai notifikasi terbaca' );
			return;
		}
		wp_send_json_success( $payload );
	}

	/** Endpoint: HTML fragmen satu modul untuk konteks yang diminta. */
	public static function ajax_fragment(): void {
		self::guard_sync();
		$module = isset( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';
		if ( ! isset( self::fragment_routes()[ $module ] ) ) {
			wp_send_json_error( [ 'message' => 'Modul tidak dikenal.' ], 400 );
		}
		$allowed = false;
		foreach ( self::fragment_caps( $module ) as $cap ) {
			if ( current_user_can( $cap ) ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			wp_send_json_error( [ 'message' => 'Anda tidak memiliki wewenang untuk tindakan ini.' ], 403 );
		}
		$params = [];
		if ( isset( $_POST['params'] ) ) {
			$decoded = json_decode( (string) wp_unslash( $_POST['params'] ), true );
			if ( is_array( $decoded ) ) {
				$params = $decoded;
			}
		}
		try {
			$html    = self::render_fragment( $module, $params );
			$payload = array_merge( [ 'module' => $module, 'html' => $html, 'versions' => self::visible_versions() ], self::events_payload() );
		} catch ( \Throwable $e ) {
			self::send_clean_error( $e, "Gagal memuat fragmen modul {$module}" );
			return;
		}
		wp_send_json_success( $payload );
	}

	/**
	 * Pembungkus standar handler AJAX form halaman depan: periksa
	 * capability + nonce, jalankan proses, lalu jawab JSON berisi pesan,
	 * versi data terbaru, dan fragmen modul yang perlu diganti di tempat
	 * (tanpa reload halaman).
	 *
	 * @param callable():array{message?:string} $process
	 */
	public static function handle_ajax( string $capability, string $nonce_action, callable $process, string ...$fragment_modules ): void {
		self::handle_ajax_internal( $capability, $nonce_action, null, $process, $fragment_modules );
	}

	/**
	 * Varian handle_ajax() dengan gerbang OR: lolos bila pengguna
	 * memegang SALAH SATU capability yang diberikan. Dipakai saat
	 * capability spesifik baru disambungkan tanpa mencabut akses
	 * lama (0.17.6 F7 — void penjualan: sb_void_transaction ATAU
	 * sb_process_sale; kasir hari ini void lewat sb_process_sale
	 * dan tidak memegang sb_void_transaction).
	 *
	 * @param string[] $capabilities
	 * @param callable():array{message?:string} $process
	 */
	public static function handle_ajax_any( array $capabilities, string $nonce_action, callable $process, string ...$fragment_modules ): void {
		self::handle_ajax_internal( $capabilities, $nonce_action, null, $process, $fragment_modules );
	}

	/**
	 * Varian handle_ajax() untuk form yang nonce-nya memakai nama field
	 * kustom (warisan back office, mis. 'sb_leave_decide_nonce') sehingga
	 * check_ajax_referer() — yang hanya membaca _ajax_nonce/_wpnonce —
	 * tidak bisa dipakai; verifikasi dilakukan dengan wp_verify_nonce().
	 *
	 * @param callable():array{message?:string} $process
	 */
	public static function handle_ajax_nonce_field( string $capability, string $nonce_action, string $nonce_field, callable $process, string ...$fragment_modules ): void {
		self::handle_ajax_internal( $capability, $nonce_action, $nonce_field, $process, $fragment_modules );
	}

	/**
	 * @param string|string[] $capability Satu capability, atau daftar
	 *                                     capability (gerbang OR: cukup
	 *                                     salah satu).
	 * @param callable():array{message?:string} $process
	 * @param string[] $fragment_modules
	 */
	private static function handle_ajax_internal( string|array $capability, string $nonce_action, ?string $nonce_field, callable $process, array $fragment_modules ): void {
		$allowed = false;
		foreach ( (array) $capability as $cap ) {
			if ( current_user_can( $cap ) ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			wp_send_json_error( [ 'message' => 'Anda tidak memiliki wewenang untuk tindakan ini.' ], 403 );
		}
		$nonce_ok = $nonce_field !== null
			? ( isset( $_POST[ $nonce_field ] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) ), $nonce_action ) )
			: check_ajax_referer( $nonce_action );
		if ( ! $nonce_ok ) {
			wp_send_json_error( [ 'message' => 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.' ], 403 );
		}
		try {
			$result = $process();
		} catch ( \Throwable $e ) {
			self::send_clean_error( $e, 'Gagal memproses formulir halaman depan' );
			return;
		}
		$params = [];
		if ( isset( $_POST['sb_frag_params'] ) ) {
			$decoded = json_decode( (string) wp_unslash( $_POST['sb_frag_params'] ), true );
			if ( is_array( $decoded ) ) {
				$params = $decoded;
			}
		}
		// Proses boleh mengganti konteks fragmen (mis. setelah PO dibuat,
		// fragmen yang diganti adalah detail PO barunya, bukan form buat).
		if ( isset( $result['frag_params'] ) && is_array( $result['frag_params'] ) ) {
			$params = array_merge( $params, $result['frag_params'] );
		}
		try {
			$fragments = [];
			foreach ( $fragment_modules as $module ) {
				$fragments[ $module ] = self::render_fragment( $module, $params );
			}
			$payload = array_merge( [
				'message'     => isset( $result['message'] ) ? (string) $result['message'] : 'Tersimpan.',
				'versions'    => self::visible_versions(),
				'fragments'   => $fragments,
				// Konteks fragmen hasil penggabungan (termasuk frag_params dari
				// proses) — sb-sync.js menyimpannya ke data-sb-params pembungkus
				// dan URL (pushState), agar penyegaran berkala tidak mengembalikan
				// user ke view lama (mis. form buat PO) setelah konteks berpindah.
				'frag_params' => $params,
			], self::events_payload() );
		} catch ( \Throwable $e ) {
			// Prosesnya sendiri sudah berhasil; yang gagal hanya
			// memuat ulang tampilan. Pesan harus jujur soal itu agar
			// user tidak mengirim ulang dan menggandakan data.
			SafeError::logThrowable( $e, 'Gagal memuat ulang fragmen sesudah formulir tersimpan' );
			wp_send_json_error( [ 'message' => 'Data tersimpan, tetapi tampilan gagal dimuat ulang. Muat ulang halaman untuk melihat hasil terbaru.' ], 500 );
			return;
		}
		wp_send_json_success( $payload );
	}

	/**
	 * Muat JS sinkron bersama + konfigurasi awalnya. Dipanggil dari render
	 * shortcode halaman depan mana pun; aman dipanggil berkali-kali.
	 */
	public static function enqueue(): void {
		if ( ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		// Audit B: render shortcode aplikasi = konten
		// per-pengguna, termasuk sisipan di halaman publik —
		// responsnya tidak boleh masuk cache halaman.
		AppCanvas::mark_no_cache();
		// Jaring pengaman CSS aplikasi (regresi staging 24 Des 2026:
		// dashboard tampil tanpa CSS sesudah pemecahan plugin).
		// SyncEngine::enqueue() dipanggil setiap render shortcode
		// front-end, jadi stylesheet aplikasi pasti ter-enqueue
		// walau deteksi halaman di wp_enqueue_scripts gagal;
		// WordPress mencetaknya di footer bila head sudah lewat.
		FrontendAssets::enqueue_style();
		wp_enqueue_script( 'sb-sync', SB_PLUGIN_URL . 'assets/js/sb-sync.js', [], SB_VERSION, true );
		// 0.17.2: modal konfirmasi terpusat (SbConfirm) — dimuat bersama
		// sb-sync.js agar selalu tersedia saat form data-sb-confirm dikirim.
		wp_enqueue_script( 'sb-confirm', SB_PLUGIN_URL . 'assets/js/sb-confirm.js', [], SB_VERSION, true );
		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( 'sb-confirm', SB_PLUGIN_URL . 'assets/css/sb-confirm.css', [], SB_VERSION );
		}
		if ( function_exists( 'wp_localize_script' ) ) {
			wp_localize_script( 'sb-sync', 'SB_SYNC', [
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::NONCE_ACTION ) : '',
				'interval'        => 20000,
				'versions'        => self::visible_versions(),
				// Notifikasi Perubahan (0.16.0): id user semasa (penekanan
				// peristiwa perbuatan sendiri di klien) + id peristiwa
				// terakhir saat halaman dimuat (toast hanya untuk yang
				// datang sesudahnya; riwayat tampil di panel lonceng).
				'userId'          => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				'latestEventId'   => ChangeLog::latest_id(),
			] );
		}
	}

	/**
	 * Atribut pembungkus fragmen untuk markup halaman depan.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function fragment_attrs( string $module, array $params = [] ): string {
		return ' data-sb-fragment="' . esc_attr( $module ) . '" data-sb-params="' . esc_attr( (string) wp_json_encode( $params ) ) . '"';
	}

	/**
	 * Atribut tautan navigasi di dalam fragmen (Fase 3.1): tautan dengan
	 * atribut ini dimuat ulang sebagai fragmen AJAX oleh sb-sync.js
	 * (tanpa reload, URL diperbarui via pushState). Href-nya tetap URL
	 * halaman yang sama + query, jadi tautan tetap bekerja sebagai
	 * tautan langsung/fallback bila JavaScript mati.
	 *
	 * @param array<string,mixed> $params Konteks fragmen tujuan.
	 */
	public static function nav_attrs( array $params = [] ): string {
		return ' data-sb-nav data-sb-params="' . esc_attr( (string) wp_json_encode( $params ) ) . '"';
	}
}

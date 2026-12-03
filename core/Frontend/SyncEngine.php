<?php
namespace SagaraBaja\Core\Frontend;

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
 *  - wp_ajax_sb_fe_*  : pengiriman form halaman depan (didaftarkan oleh
 *                       tiap kelas Frontend dengan nama aksi yang sama
 *                       seperti pasangan admin_post_sb_fe_* miliknya).
 *
 * JS bersama assets/js/sb-sync.js memuat ulang fragmen yang modulnya
 * berubah: instan antar-tab satu browser lewat BroadcastChannel, dan
 * per interval polling ±20 detik antar-perangkat (bukan push server).
 */
class SyncEngine {

	public static function register(): void {
		add_action( 'wp_ajax_sb_data_versions', [ self::class, 'ajax_versions' ] );
		add_action( 'wp_ajax_sb_fe_fragment', [ self::class, 'ajax_fragment' ] );
	}

	/**
	 * Peta modul => kelas Frontend yang merender fragmennya.
	 *
	 * @return array<string,class-string>
	 */
	public static function fragment_routes(): array {
		return [
			'dashboard'  => \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::class,
			'sales'      => \SagaraBaja\Modules\Sales\Frontend\SalesFrontend::class,
			'stock'      => \SagaraBaja\Modules\Inventory\Frontend\StockFrontend::class,
			'purchasing' => \SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend::class,
			'hr'         => \SagaraBaja\Modules\Hr\Frontend\HrFrontend::class,
			'payroll'    => \SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend::class,
			'accounting' => \SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend::class,
			'settings'   => \SagaraBaja\Core\Frontend\SettingsFrontend::class,
		];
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

	/** Endpoint: peta versi data per modul. */
	public static function ajax_versions(): void {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => 'Silakan masuk terlebih dahulu.' ], 401 );
		}
		wp_send_json_success( [ 'versions' => DataVersion::all() ] );
	}

	/** Endpoint: HTML fragmen satu modul untuk konteks yang diminta. */
	public static function ajax_fragment(): void {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => 'Silakan masuk terlebih dahulu.' ], 401 );
		}
		$module = isset( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';
		$params = [];
		if ( isset( $_POST['params'] ) ) {
			$decoded = json_decode( (string) wp_unslash( $_POST['params'] ), true );
			if ( is_array( $decoded ) ) {
				$params = $decoded;
			}
		}
		$html = self::render_fragment( $module, $params );
		wp_send_json_success( [ 'module' => $module, 'html' => $html, 'versions' => DataVersion::all() ] );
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
	 * @param callable():array{message?:string} $process
	 * @param string[] $fragment_modules
	 */
	private static function handle_ajax_internal( string $capability, string $nonce_action, ?string $nonce_field, callable $process, array $fragment_modules ): void {
		if ( ! current_user_can( $capability ) ) {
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
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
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
		$fragments = [];
		foreach ( $fragment_modules as $module ) {
			$fragments[ $module ] = self::render_fragment( $module, $params );
		}
		wp_send_json_success( [
			'message'     => isset( $result['message'] ) ? (string) $result['message'] : 'Tersimpan.',
			'versions'    => DataVersion::all(),
			'fragments'   => $fragments,
			// Konteks fragmen hasil penggabungan (termasuk frag_params dari
			// proses) — sb-sync.js menyimpannya ke data-sb-params pembungkus
			// dan URL (pushState), agar penyegaran berkala tidak mengembalikan
			// user ke view lama (mis. form buat PO) setelah konteks berpindah.
			'frag_params' => $params,
		] );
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
		wp_enqueue_script( 'sb-sync', SB_PLUGIN_URL . 'assets/js/sb-sync.js', [], SB_VERSION, true );
		if ( function_exists( 'wp_localize_script' ) ) {
			wp_localize_script( 'sb-sync', 'SB_SYNC', [
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'interval' => 20000,
				'versions' => DataVersion::all(),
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

<?php
namespace SagaraBaja\Core\Frontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Log peristiwa perubahan antar-halaman (Notifikasi Perubahan, 0.16.0).
 *
 * Mesin sinkron Fase 3 memuat ulang fragmen secara diam-diam; user minta
 * perubahan dari halaman/orang lain MUNCUL sebagai notifikasi yang bisa
 * dibaca manusia. Kelas ini mencatat setiap penulisan data sebagai satu
 * peristiwa ringkas berbahasa Indonesia:
 *
 *   { id, module, message, actor_id, actor_name, client_id, time, ts }
 *
 * - Disimpan sebagai ring-buffer dalam satu option `sb_change_events`
 *   (maks 100 peristiwa terakhir, terpotong otomatis), id naik monoton.
 * - `message` menyebut APA yang berubah + angka kunci; nama pelaku
 *   ditempelkan otomatis oleh record() sebagai "(oleh Nama)" agar semua
 *   peristiwa seragam menyebut SIAPA yang mengubah.
 * - `client_id` adalah token per tab browser (sessionStorage di
 *   sb-sync.js, dikirim sebagai parameter `sb_client_id`): peristiwa
 *   dari tab pelaku sendiri ditekan di klien, jadi orang tidak menerima
 *   notif atas perbuatannya sendiri — tetapi user yang sama di tab /
 *   perangkat lain tetap menerimanya.
 *
 * Pencatatan menempel pada DataVersion::bump(): service/repository boleh
 * mendaftarkan pesan spesifik lewat note() tepat sebelum bump; bump
 * mengonsumsi pesan itu. Bila tidak ada pesan spesifik, bump mencatat
 * pesan generik per modul — jadi tidak ada bump tanpa peristiwa. Dalam
 * satu request, bump berulang untuk modul yang sama tanpa pesan spesifik
 * baru tidak menggandakan peristiwa generik.
 *
 * Penyaringan per user memakai capability modul yang sama seperti tile
 * Dashboard: user hanya menerima peristiwa modul yang boleh ia akses.
 * Status baca (lonceng) disimpan per user di user_meta
 * `sb_notif_last_read` (id peristiwa terakhir yang sudah dibaca).
 */
class ChangeLog {

	public const OPTION_KEY     = 'sb_change_events';
	public const META_LAST_READ = 'sb_notif_last_read';
	public const MAX_EVENTS     = 100;

	/** @var array<string,string> Pesan spesifik menunggu bump (per request). */
	private static array $pending = [];

	/** @var array<string,bool> Modul yang sudah punya peristiwa pada request ini. */
	private static array $recorded = [];

	/**
	 * Label manusia per modul (judul toast + panel lonceng).
	 *
	 * @return array<string,string>
	 */
	public static function module_labels(): array {
		return [
			'dashboard'  => 'Dashboard',
			'sales'      => 'Penjualan',
			'stock'      => 'Stok & Gudang',
			'purchasing' => 'Pembelian',
			'hr'         => 'Karyawan & Absensi',
			'payroll'    => 'Penggajian',
			'accounting' => 'Pembukuan & Laporan',
			'settings'   => 'Pengaturan',
		];
	}

	public static function module_label( string $module ): string {
		$labels = self::module_labels();
		return $labels[ $module ] ?? $module;
	}

	/**
	 * Capability yang memberi hak melihat peristiwa satu modul (salah
	 * satu cukup) — selaras tile Dashboard di DashboardFrontend.
	 * Modul 'dashboard' tidak dibatasi (semua user login).
	 *
	 * @return string[]
	 */
	public static function module_caps( string $module ): array {
		$map = [
			'sales'      => [ 'sb_view_sales', 'sb_process_sale', 'sb_access_pos' ],
			'stock'      => [ 'sb_view_inventory' ],
			'purchasing' => [ 'sb_view_purchasing' ],
			'hr'         => [ 'sb_view_employees', 'sb_record_attendance' ],
			'payroll'    => [ 'sb_view_payroll' ],
			'accounting' => [ 'sb_view_accounting', 'sb_view_financial_reports' ],
			'settings'   => [ 'sb_manage_settings' ],
			'dashboard'  => [],
		];
		return $map[ $module ] ?? [];
	}

	/** Apakah user semasa boleh menerima peristiwa modul ini. */
	public static function current_user_can_module( string $module ): bool {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}
		$caps = self::module_caps( $module );
		if ( $caps === [] ) {
			return true;
		}
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		foreach ( $caps as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	// ── Pencatatan ────────────────────────────────────────────────────────

	/**
	 * Daftarkan pesan spesifik untuk bump modul ini berikutnya pada
	 * request yang sama. Dipanggil service/repository tepat sebelum
	 * DataVersion::bump() dengan teks yang menyebut dokumen/angka kunci.
	 */
	public static function note( string $module, string $message ): void {
		if ( in_array( $module, DataVersion::modules(), true ) && trim( $message ) !== '' ) {
			self::$pending[ $module ] = $message;
		}
	}

	/**
	 * Catat satu peristiwa sekarang. Mengembalikan id peristiwa, atau
	 * null bila modul tidak dikenal / penyimpanan tidak tersedia.
	 *
	 * Pelaku + client_id bawaan diambil dari konteks request (user yang
	 * login + parameter sb_client_id); keduanya boleh diberikan eksplisit.
	 */
	public static function record( string $module, string $message, ?int $actor_id = null, ?string $client_id = null ): ?int {
		if ( ! in_array( $module, DataVersion::modules(), true ) ) {
			return null;
		}
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return null;
		}
		$actor_id   = $actor_id ?? ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		$actor_name = self::actor_name( $actor_id );
		$client_id  = $client_id ?? self::request_client_id();

		$text = trim( $message );
		if ( $text === '' ) {
			return null;
		}
		if ( $actor_name !== '' && ! str_contains( $text, $actor_name ) ) {
			$text .= ' (oleh ' . $actor_name . ')';
		}

		$store = self::store();
		$id    = $store['next_id'];
		$store['events'][] = [
			'id'         => $id,
			'module'     => $module,
			'message'    => $text,
			'actor_id'   => $actor_id,
			'actor_name' => $actor_name,
			'client_id'  => $client_id,
			'time'       => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
			'ts'         => time(),
		];
		$store['next_id'] = $id + 1;
		if ( count( $store['events'] ) > self::MAX_EVENTS ) {
			$store['events'] = array_values( array_slice( $store['events'], -self::MAX_EVENTS ) );
		}
		update_option( self::OPTION_KEY, $store, false );
		self::$recorded[ $module ] = true;
		return $id;
	}

	/**
	 * Dipanggil DataVersion::bump() untuk setiap modul yang dinaikkan:
	 * konsumsi pesan spesifik yang menunggu; bila tidak ada dan modul ini
	 * belum punya peristiwa pada request ini, catat pesan generik.
	 */
	public static function record_for_bump( string $module ): void {
		if ( isset( self::$pending[ $module ] ) ) {
			$message = self::$pending[ $module ];
			unset( self::$pending[ $module ] );
			self::record( $module, $message );
			return;
		}
		if ( ! empty( self::$recorded[ $module ] ) ) {
			return;
		}
		self::record( $module, self::generic_message( $module ) );
	}

	/** Pesan fallback per modul bila titik tulis belum punya pesan spesifik. */
	public static function generic_message( string $module ): string {
		$map = [
			'dashboard'  => 'Ringkasan Dashboard diperbarui.',
			'sales'      => 'Data Penjualan diperbarui.',
			'stock'      => 'Data Stok & Gudang diperbarui.',
			'purchasing' => 'Data Pembelian diperbarui.',
			'hr'         => 'Data Karyawan & Absensi diperbarui.',
			'payroll'    => 'Data Penggajian diperbarui.',
			'accounting' => 'Data Pembukuan & Laporan diperbarui.',
			'settings'   => 'Pengaturan toko diperbarui.',
		];
		return $map[ $module ] ?? 'Data diperbarui.';
	}

	/** Token tab pelaku dari request semasa (parameter sb_client_id). */
	public static function request_client_id(): string {
		$raw = '';
		if ( isset( $_POST['sb_client_id'] ) ) {
			$raw = (string) $_POST['sb_client_id'];
		} elseif ( isset( $_GET['sb_client_id'] ) ) {
			$raw = (string) $_GET['sb_client_id'];
		}
		$clean = preg_replace( '/[^A-Za-z0-9\-_]/', '', $raw );
		return substr( (string) $clean, 0, 64 );
	}

	private static function actor_name( int $actor_id ): string {
		if ( $actor_id <= 0 ) {
			return '';
		}
		if ( function_exists( 'wp_get_current_user' ) && function_exists( 'get_current_user_id' ) && (int) get_current_user_id() === $actor_id ) {
			$user = wp_get_current_user();
			if ( $user && ! empty( $user->display_name ) ) {
				return (string) $user->display_name;
			}
		}
		if ( function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $actor_id );
			if ( $user && ! empty( $user->display_name ) ) {
				return (string) $user->display_name;
			}
		}
		return '';
	}

	// ── Pembacaan ─────────────────────────────────────────────────────────

	/**
	 * Isi mentah ring-buffer: [ 'next_id' => int, 'events' => array ].
	 *
	 * @return array{next_id:int, events:array<int,array<string,mixed>>}
	 */
	public static function store(): array {
		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION_KEY, [] ) : [];
		if ( ! is_array( $stored ) || ! isset( $stored['events'] ) || ! is_array( $stored['events'] ) ) {
			return [ 'next_id' => 1, 'events' => [] ];
		}
		$next = isset( $stored['next_id'] ) ? (int) $stored['next_id'] : 1;
		if ( $next < 1 ) {
			$next = 1;
		}
		return [ 'next_id' => $next, 'events' => array_values( $stored['events'] ) ];
	}

	/** Id peristiwa terakhir yang tercatat (0 bila belum ada). */
	public static function latest_id(): int {
		$store = self::store();
		return $store['next_id'] - 1;
	}

	/**
	 * Semua peristiwa dengan id > $since_id, urut lama → baru.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function since( int $since_id ): array {
		$out = [];
		foreach ( self::store()['events'] as $event ) {
			if ( (int) ( $event['id'] ?? 0 ) > $since_id ) {
				$out[] = $event;
			}
		}
		return $out;
	}

	/**
	 * Peristiwa sejak $since_id yang boleh diterima user semasa
	 * (penyaringan capability per modul).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function visible_since( int $since_id ): array {
		$out = [];
		foreach ( self::since( $since_id ) as $event ) {
			if ( self::current_user_can_module( (string) ( $event['module'] ?? '' ) ) ) {
				$out[] = $event;
			}
		}
		return $out;
	}

	/**
	 * Peristiwa terakhir yang boleh diterima user semasa, terbaru dulu —
	 * untuk panel lonceng saat halaman pertama kali dirender.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent_visible( int $limit = 20 ): array {
		$events = self::visible_since( 0 );
		$events = array_reverse( $events );
		return array_slice( $events, 0, max( 1, $limit ) );
	}

	// ── Status baca (lonceng) ─────────────────────────────────────────────

	/** Id peristiwa terakhir yang sudah dibaca user (0 = belum pernah). */
	public static function last_read( int $user_id ): int {
		if ( $user_id <= 0 || ! function_exists( 'get_user_meta' ) ) {
			return 0;
		}
		return (int) get_user_meta( $user_id, self::META_LAST_READ, true );
	}

	/**
	 * Jumlah peristiwa belum dibaca untuk user semasa: peristiwa yang
	 * boleh ia terima, lebih baru dari penanda bacanya, dan BUKAN
	 * perbuatannya sendiri.
	 */
	public static function unread_count( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$count = 0;
		foreach ( self::visible_since( self::last_read( $user_id ) ) as $event ) {
			if ( (int) ( $event['actor_id'] ?? 0 ) !== $user_id ) {
				$count++;
			}
		}
		return $count;
	}

	/** Tandai semua peristiwa s.d. id terakhir sebagai sudah dibaca user. */
	public static function mark_read( int $user_id, ?int $up_to = null ): void {
		if ( $user_id <= 0 || ! function_exists( 'update_user_meta' ) ) {
			return;
		}
		$target = $up_to ?? self::latest_id();
		if ( $target > self::last_read( $user_id ) ) {
			update_user_meta( $user_id, self::META_LAST_READ, $target );
		}
	}

	/** Bentuk ringkas peristiwa untuk dikirim ke klien (sb-sync.js). */
	public static function client_shape( array $event ): array {
		return [
			'id'         => (int) ( $event['id'] ?? 0 ),
			'module'     => (string) ( $event['module'] ?? '' ),
			'label'      => self::module_label( (string) ( $event['module'] ?? '' ) ),
			'message'    => (string) ( $event['message'] ?? '' ),
			'actor_id'   => (int) ( $event['actor_id'] ?? 0 ),
			'actor_name' => (string) ( $event['actor_name'] ?? '' ),
			'client_id'  => (string) ( $event['client_id'] ?? '' ),
			'time'       => (string) ( $event['time'] ?? '' ),
			'ts'         => (int) ( $event['ts'] ?? 0 ),
		];
	}

	/** Lupakan keadaan per-request (dipakai tes). */
	public static function reset_request_state(): void {
		self::$pending  = [];
		self::$recorded = [];
	}
}

<?php
namespace SagaraBaja\Core\Frontend;
use SagaraBaja\Core\Helpers\SbTime;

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
 *   Penulisan ring-buffer berjalan di bawah advisory lock bersama
 *   DataVersion::with_store_lock() agar peristiwa bersamaan tidak
 *   saling menimpa.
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
 * Peristiwa sensitif boleh dibatasi lebih jauh dengan AUDIENCE
 * (note()/record() $audience_user_ids + $audience_caps): peristiwa
 * ber-audience hanya terlihat user yang disebut / pemegang cap
 * audience, di dalam gerbang modulnya. Contoh: notifikasi target/
 * bonus Marketing hanya untuk Marketing bersangkutan + Ramdan
 * (sb_manage_sales_target), bukan semua pemegang cap penjualan
 * (kasir/Marketing lain). Audience tidak pernah dikirim ke klien
 * (client_shape whitelist).
 * Status baca (lonceng) disimpan per user di user_meta
 * `sb_notif_last_read` (id peristiwa terakhir yang sudah dibaca).
 */
class ChangeLog {

	public const OPTION_KEY     = 'sb_change_events';
	public const META_LAST_READ = 'sb_notif_last_read';
	public const MAX_EVENTS     = 100;

	/** @var array<string,array<int,array{message:string,audience_user_ids:int[],audience_caps:string[]}>> Pesan spesifik menunggu bump (per request). */
	private static array $pending = [];

	/** @var array<string,array{owner_id:int,processed_by:int}|null> Cache pemilik/pemroses retur per nomor dokumen (S4). */
	private static array $return_audience_cache = [];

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
	 * Modul 'dashboard' dibatasi ke akun staf sinkron (sync_caps()).
	 *
	 * @return string[]
	 */
	public static function module_caps( string $module ): array {
		$map = [
			'sales'      => [ 'sb_view_sales', 'sb_process_sale', 'sb_access_pos', 'sb_manage_shifts' ],
			'stock'      => [ 'sb_view_inventory', 'sb_manage_inventory', 'sb_manage_products' ],
			'purchasing' => [ 'sb_view_purchasing', 'sb_manage_purchasing', 'sb_receive_goods', 'sb_pay_supplier' ],
			// Peristiwa HR (karyawan, izin/cuti, dokumen) hanya untuk
			// peran yang berhak atas data karyawan. sb_record_attendance
			// SENGAJA tidak termasuk: semua peran operasional memegangnya
			// untuk absen, jadi memasukkannya membocorkan peristiwa HR
			// ke kasir/gudang/driver/dll (batch SEDANG B). Halaman
			// Absensi & Izin sendiri tetap bisa dibuka pemegang
			// sb_record_attendance — itu gerbang fragmen, bukan peristiwa.
			'hr'         => [ 'sb_view_employees', 'sb_manage_employees', 'sb_approve_leave' ],
			'payroll'    => [ 'sb_view_payroll', 'sb_process_payroll', 'sb_lock_payroll' ],
			'accounting' => [ 'sb_view_accounting', 'sb_view_financial_reports', 'sb_manage_journal', 'sb_close_period' ],
			'settings'   => [ 'sb_manage_settings' ],
			'dashboard'  => self::sync_caps(),
		];
		return $map[ $module ] ?? [];
	}

	/**
	 * Capability yang menandai akun staf Sagara Baja yang boleh memakai
	 * mesin sinkron (polling versi, fragmen, lonceng). Akun WordPress
	 * tanpa satu pun capability ini (mis. subscriber) tidak berhak
	 * atas endpoint sinkron mana pun. sb_record_attendance termasuk di
	 * sini karena halaman Karyawan & Absensi memang untuk pemegangnya
	 * — tetapi ia tidak memberi hak peristiwa HR (lihat module_caps).
	 *
	 * @return string[]
	 */
	public static function sync_caps(): array {
		return [
			'sb_access_dashboard',
			'sb_view_sales', 'sb_process_sale', 'sb_access_pos', 'sb_manage_shifts',
			'sb_view_inventory', 'sb_manage_inventory', 'sb_manage_products',
			'sb_view_purchasing', 'sb_manage_purchasing', 'sb_receive_goods', 'sb_pay_supplier',
			'sb_view_employees', 'sb_manage_employees', 'sb_approve_leave', 'sb_record_attendance',
			'sb_view_payroll', 'sb_process_payroll', 'sb_lock_payroll',
			'sb_view_accounting', 'sb_view_financial_reports', 'sb_manage_journal', 'sb_close_period',
			'sb_manage_settings',
		];
	}

	/** Apakah user semasa memegang salah satu capability sinkron. */
	public static function current_user_can_sync(): bool {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		foreach ( self::sync_caps() as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/** Apakah user semasa boleh menerima peristiwa modul ini. */
	public static function current_user_can_module( string $module ): bool {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}
		$caps = self::module_caps( $module );
		if ( $caps === [] ) {
			return false;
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
	/**
	 * @param int[]    $audience_user_ids Batasi ke user ini saja (kosong = aturan modul).
	 * @param string[] $audience_caps     Batasi ke pemegang salah satu cap ini.
	 */
	public static function note( string $module, string $message, array $audience_user_ids = [], array $audience_caps = [] ): void {
		if ( in_array( $module, DataVersion::modules(), true ) && trim( $message ) !== '' ) {
			self::$pending[ $module ][] = [
				'message'           => $message,
				'audience_user_ids' => array_values( array_map( 'intval', $audience_user_ids ) ),
				'audience_caps'     => array_values( array_map( 'strval', $audience_caps ) ),
			];
		}
	}

	/**
	 * Ambil (dan kosongkan) pesan spesifik yang menunggu bump modul
	 * ini. Dipanggil DataVersion::bump() agar pesan ikut antrean
	 * transaksi bump-nya.
	 *
	 * @return array<int,array{message:string,audience_user_ids:int[],audience_caps:string[]}>
	 */
	public static function take_pending_notes( string $module ): array {
		$notes = self::$pending[ $module ] ?? [];
		unset( self::$pending[ $module ] );
		return $notes;
	}

	/** Buang semua pesan spesifik yang belum terkonsumsi (rollback). */
	public static function discard_pending_notes(): void {
		self::$pending = [];
	}

	/**
	 * Catat satu peristiwa sekarang. Mengembalikan id peristiwa, atau
	 * null bila modul tidak dikenal / penyimpanan tidak tersedia.
	 *
	 * Pelaku + client_id bawaan diambil dari konteks request (user yang
	 * login + parameter sb_client_id); keduanya boleh diberikan eksplisit.
	 */
	/**
	 * @param int[]    $audience_user_ids Batasi ke user ini saja (kosong = aturan modul).
	 * @param string[] $audience_caps     Batasi ke pemegang salah satu cap ini.
	 */
	public static function record( string $module, string $message, ?int $actor_id = null, ?string $client_id = null, array $audience_user_ids = [], array $audience_caps = [] ): ?int {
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

		// Read-modify-write ring-buffer di bawah lock bersama yang
		// sama dengan penerbitan versi (DataVersion::with_store_lock)
		// dan membaca option melewati cache: dua request bersamaan
		// tidak saling menimpa peristiwa / memakai next_id yang sama.
		return DataVersion::with_store_lock( static function () use ( $module, $text, $actor_id, $actor_name, $client_id, $audience_user_ids, $audience_caps ): int {
			$store = self::normalize_store( DataVersion::fresh_option( self::OPTION_KEY, [] ) );
			$id    = $store['next_id'];
			$store['events'][] = [
				'id'         => $id,
				'module'     => $module,
				'message'    => $text,
				'actor_id'   => $actor_id,
				'actor_name' => $actor_name,
				'client_id'  => $client_id,
				'time'       => function_exists( 'current_time' ) ? SbTime::now() : gmdate( 'Y-m-d H:i:s' ),
				'ts'         => time(),
				'audience_user_ids' => array_values( array_map( 'intval', $audience_user_ids ) ),
				'audience_caps'     => array_values( array_map( 'strval', $audience_caps ) ),
			];
			$store['next_id'] = $id + 1;
			if ( count( $store['events'] ) > self::MAX_EVENTS ) {
				$store['events'] = array_values( array_slice( $store['events'], -self::MAX_EVENTS ) );
			}
			update_option( self::OPTION_KEY, $store, false );
			self::$recorded[ $module ] = true;
			return $id;
		} );
	}

	/**
	 * Dipanggil penerbitan DataVersion untuk setiap modul yang
	 * dinaikkan: catat semua pesan spesifik paket bump ini; bila
	 * tidak ada dan modul ini belum punya peristiwa pada request
	 * ini, catat satu pesan generik.
	 *
	 * @param array<int,string|array{message:string,audience_user_ids?:int[],audience_caps?:string[]}> $notes
	 *        Pesan spesifik dari note() untuk bump ini (string lama tetap diterima).
	 */
	public static function record_for_bump( string $module, array $notes = [] ): void {
		if ( $notes === [] ) {
			$notes = self::take_pending_notes( $module );
		}
		if ( $notes !== [] ) {
			foreach ( $notes as $note ) {
				if ( is_array( $note ) ) {
					self::record(
						$module,
						(string) ( $note['message'] ?? '' ),
						null,
						null,
						(array) ( $note['audience_user_ids'] ?? [] ),
						(array) ( $note['audience_caps'] ?? [] )
					);
				} else {
					self::record( $module, (string) $note );
				}
			}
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
		return self::normalize_store( $stored );
	}

	/**
	 * @return array{next_id:int, events:array<int,array<string,mixed>>}
	 */
	private static function normalize_store( mixed $stored ): array {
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
			if ( self::current_user_can_module( (string) ( $event['module'] ?? '' ) )
				&& self::current_user_in_audience( $event ) ) {
				$out[] = $event;
			}
		}
		return $out;
	}

	/**
	 * User semasa termasuk audience peristiwa ini? Peristiwa tanpa
	 * audience mengikuti aturan modul saja. Peristiwa ber-audience
	 * hanya untuk user yang disebut atau pemegang cap audience.
	 *
	 * @param array<string,mixed> $event
	 */
	public static function current_user_in_audience( array $event ): bool {
		$user_ids = array_map( 'intval', (array) ( $event['audience_user_ids'] ?? [] ) );
		$caps     = array_map( 'strval', (array) ( $event['audience_caps'] ?? [] ) );
		if ( $user_ids === [] && $caps === [] ) {
			// Peristiwa target/bonus LAMA (sebelum audience ada)
			// masih di ring-buffer: jangan terus bocorkan nominal
			// target/bonus ke semua pemegang cap penjualan —
			// hanya Ramdan sampai peristiwa lama terputar keluar.
			$message = (string) ( $event['message'] ?? '' );
			// S4: peristiwa retur lama dan baru dari service inti
			// belum membawa audience tersimpan. Jangan bocorkan ke
			// Marketing lain: hanya Marketing pemilik penjualan,
			// kasir/pemroses, Admin/Ramdan pemegang cap retur.
			if ( (string) ( $event['module'] ?? '' ) === 'sales'
				&& preg_match( '/^Retur(?: tukar(?: barang)?)?\s+(\S+)\s/', $message, $matches ) ) {
				return self::return_event_visible( $event, (string) $matches[1] );
			}
			if ( str_starts_with( $message, 'Target penjualan Marketing periode' ) ) {
				return function_exists( 'current_user_can' ) && current_user_can( 'sb_manage_sales_target' );
			}
			return true;
		}
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid > 0 && in_array( $uid, $user_ids, true ) ) {
			return true;
		}
		if ( function_exists( 'current_user_can' ) ) {
			foreach ( $caps as $cap ) {
				if ( $cap !== '' && current_user_can( $cap ) ) {
					return true;
				}
			}
		}
		return false;
	}


	/**
	 * Audience peristiwa retur tanpa audience tersimpan (S4).
	 * Pemilik penjualan dan pemroses dikenali dari dokumen retur;
	 * kasir/Admin/Ramdan dikenali dari capability retur/proses.
	 * Bila dokumen tidak ditemukan, gagal tertutup untuk Marketing.
	 *
	 * @param array<string,mixed> $event
	 */
	private static function return_event_visible( array $event, string $doc_number ): bool {
		if ( function_exists( 'current_user_can' ) ) {
			foreach ( [ 'sb_create_sale_return', 'sb_process_sale', 'sb_manage_cost_price', 'manage_options' ] as $cap ) {
				if ( current_user_can( $cap ) ) {
					return true;
				}
			}
		}
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 ) {
			return false;
		}
		if ( $uid === (int) ( $event['actor_id'] ?? 0 ) ) {
			return true;
		}
		$audience = self::return_audience( $doc_number );
		return $audience !== null
			&& ( $uid === $audience['owner_id'] || $uid === $audience['processed_by'] );
	}

	/** @return array{owner_id:int,processed_by:int}|null */
	private static function return_audience( string $doc_number ): ?array {
		if ( array_key_exists( $doc_number, self::$return_audience_cache ) ) {
			return self::$return_audience_cache[ $doc_number ];
		}
		$result = null;
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_results' ) ) {
			$prefix = (string) ( $wpdb->prefix ?? 'wp_' );
			$returns = (array) $wpdb->get_results( "SELECT * FROM {$prefix}sb_sale_returns ORDER BY id ASC", ARRAY_A );
			foreach ( $returns as $retur ) {
				if ( (string) ( $retur['doc_number'] ?? '' ) !== $doc_number ) {
					continue;
				}
				$owner_id = 0;
				$sales = (array) $wpdb->get_results( "SELECT * FROM {$prefix}sb_sales ORDER BY id ASC", ARRAY_A );
				foreach ( $sales as $sale ) {
					if ( (int) ( $sale['id'] ?? 0 ) === (int) ( $retur['sale_id'] ?? 0 ) ) {
						$owner_id = (int) ( $sale['created_by'] ?? 0 ) ?: (int) ( $sale['cashier_user_id'] ?? 0 );
						break;
					}
				}
				$result = [
					'owner_id'     => $owner_id,
					'processed_by' => (int) ( $retur['created_by'] ?? 0 ),
				];
				break;
			}
		}
		self::$return_audience_cache[ $doc_number ] = $result;
		return $result;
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
		DataVersion::discard_pending();
	}
}

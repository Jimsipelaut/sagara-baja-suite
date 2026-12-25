<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Database\Transaction;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Penanda versi data per modul — jantung mesin sinkron tanpa refresh
 * (Fase 3 Dashboard Depan).
 *
 * Setiap penulisan data (lewat service/repository, dari halaman depan
 * MAUPUN wp-admin) menaikkan penghitung versi modul terkait yang disimpan
 * dalam satu option `sb_data_versions`. JS bersama (sb-sync.js) memeriksa
 * versi ini secara berkala (±20 detik) dan memuat ulang fragmen halaman
 * yang modulnya berubah; antar-tab dalam browser yang sama sinkronnya
 * instan lewat BroadcastChannel.
 *
 * Aturan bump (batch SEDANG B audit 8 Des 2026):
 * - Bump di dalam transaksi database TIDAK langsung ditulis ke option:
 *   ia diantrekan dan baru diterbitkan (flush) saat transaksi terluar
 *   COMMIT; ROLLBACK membuang antrean. Sebelumnya bump+peristiwa
 *   ditulis sebelum commit sehingga kegagalan sesudahnya meninggalkan
 *   notifikasi palsu (cache option sudah terlanjur berubah walau
 *   tulisan bisnisnya batal).
 * - Bump berulang untuk modul yang sama dalam satu transaksi digabung
 *   (coalesce): versi modul naik tepat satu kali per transaksi,
 *   sedangkan semua pesan spesifik ChangeLog::note() tetap tercatat
 *   satu per satu. Ini menutup bump dobel hilir (mis. StockService +
 *   service penjualan, JournalService + service sumber) tanpa
 *   menghilangkan peristiwa spesifiknya.
 * - Penerbitan (versi + peristiwa) berjalan di bawah advisory lock
 *   MySQL bersama (GET_LOCK, pola ShiftService) dengan cache option
 *   dibypass sebelum membaca, sehingga dua request bersamaan tidak
 *   saling menimpa hasil read-modify-write option versi/peristiwa.
 *   Bila lock tidak tersedia (tanpa $wpdb / GET_LOCK gagal), jalur
 *   lama tanpa lock tetap dipakai agar operasi bisnis yang sudah
 *   commit tidak ikut gagal hanya karena notifikasi.
 */
class DataVersion {

	public const OPTION_KEY = 'sb_data_versions';

	/** @var array<string,bool> Modul yang bump-nya menunggu commit. */
	private static array $queued_modules = [];

	/** @var array<string,array<int,array{message:string,audience_user_ids:int[],audience_caps:string[]}>> Pesan spesifik menunggu commit, per modul. */
	private static array $queued_notes = [];

	/** Kedalaman with_store_lock() pada request ini (reentransi). */
	private static int $lock_depth = 0;

	/** Sedang menerbitkan antrean (cegah flush bersarang). */
	private static bool $flushing = false;

	/**
	 * Daftar modul yang versinya dilacak. Kunci = nama fragmen yang dipakai
	 * markup halaman depan (data-sb-fragment="...").
	 *
	 * @return string[]
	 */
	public static function modules(): array {
		return [ 'dashboard', 'sales', 'stock', 'purchasing', 'hr', 'payroll', 'accounting', 'settings' ];
	}

	/**
	 * Seluruh peta versi saat ini (modul yang belum pernah ditulis = 0).
	 *
	 * @return array<string,int>
	 */
	public static function all(): array {
		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION_KEY, [] ) : [];
		return self::normalize( $stored );
	}

	public static function get( string $module ): int {
		$all = self::all();
		return $all[ $module ] ?? 0;
	}

	/**
	 * Naikkan versi satu atau beberapa modul. Dipanggil dari service /
	 * repository SETELAH penulisan yang berhasil, sehingga penulisan
	 * dari halaman depan, wp-admin, maupun POS semuanya terhitung.
	 * Di dalam transaksi: diantrekan sampai commit terluar (lihat
	 * docblock kelas). Di luar transaksi: langsung diterbitkan.
	 */
	public static function bump( string ...$modules ): void {
		$valid = [];
		foreach ( $modules as $module ) {
			if ( in_array( $module, self::modules(), true ) && ! in_array( $module, $valid, true ) ) {
				$valid[] = $module;
			}
		}
		if ( $valid === [] ) {
			return;
		}

		// Pesan spesifik yang menunggu untuk modul ini ikut antrean
		// bump-nya, supaya pesan dari transaksi yang rollback tidak
		// menempel ke bump berikutnya.
		$notes = [];
		foreach ( $valid as $module ) {
			$notes[ $module ] = ChangeLog::take_pending_notes( $module );
		}

		if ( self::$flushing || self::in_transaction() ) {
			foreach ( $valid as $module ) {
				self::$queued_modules[ $module ] = true;
				foreach ( $notes[ $module ] as $note ) {
					self::$queued_notes[ $module ][] = $note;
				}
			}
			return;
		}

		self::publish( $valid, $notes );
		// Bump yang masuk selama publish ikut diterbitkan sekarang.
		if ( self::$queued_modules !== [] ) {
			self::flush_pending();
		}
	}

	/**
	 * Terbitkan bump yang diantrekan selama transaksi. Dipanggil
	 * Transaction::commit() saat transaksi terluar benar-benar commit.
	 */
	public static function flush_pending(): void {
		if ( self::$queued_modules === [] || self::$flushing ) {
			return;
		}
		$modules = array_keys( self::$queued_modules );
		$notes   = self::$queued_notes;
		self::$queued_modules = [];
		self::$queued_notes   = [];
		self::publish( $modules, $notes );
		// Bump yang masuk selama publish (seharusnya tidak ada) ikut
		// diterbitkan sekarang, bukan menunggu commit berikutnya.
		if ( self::$queued_modules !== [] ) {
			self::flush_pending();
		}
	}

	/**
	 * Buang bump + pesan spesifik yang menunggu. Dipanggil
	 * Transaction::rollback(): tulisan bisnisnya batal, jadi versi
	 * dan peristiwanya tidak boleh terbit.
	 */
	public static function discard_pending(): void {
		self::$queued_modules = [];
		self::$queued_notes   = [];
		ChangeLog::discard_pending_notes();
	}

	/** Apakah ada bump yang menunggu commit (dipakai tes). */
	public static function has_pending(): bool {
		return self::$queued_modules !== [];
	}

	/**
	 * Jalankan $fn di bawah advisory lock bersama untuk option versi
	 * + peristiwa. Reentrant pada request yang sama (publish memegang
	 * lock, ChangeLog::record() di dalamnya tidak mengambil ulang).
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public static function with_store_lock( callable $fn ): mixed {
		if ( self::$lock_depth > 0 ) {
			self::$lock_depth++;
			try {
				return $fn();
			} finally {
				self::$lock_depth--;
			}
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return $fn();
		}

		$lock_name = 'sb_sync_store_' . (string) ( $wpdb->prefix ?? 'wp_' );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 10 ) );
		if ( (int) $locked !== 1 ) {
			// Lock tidak didapat (timeout / DB tanpa GET_LOCK): jangan
			// gagalkan operasi yang sudah berhasil hanya demi
			// notifikasi — terbitkan tanpa lock seperti perilaku lama.
			return $fn();
		}

		self::$lock_depth = 1;
		try {
			return $fn();
		} finally {
			self::$lock_depth = 0;
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Baca option melewati cache per-request: di bawah lock, nilai
	 * yang dibaca harus nilai terbaru dari database, bukan salinan
	 * yang dibaca request ini sebelum request lain menulis.
	 */
	public static function fresh_option( string $key, mixed $default = [] ): mixed {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, 'options' );
		}
		return function_exists( 'get_option' ) ? get_option( $key, $default ) : $default;
	}

	/**
	 * Tulis kenaikan versi + peristiwa satu paket bump, atomik
	 * terhadap penerbit lain lewat with_store_lock().
	 *
	 * @param string[] $modules
	 * @param array<string,array<int,array{message:string,audience_user_ids:int[],audience_caps:string[]}>> $notes Pesan spesifik per modul.
	 */
	private static function publish( array $modules, array $notes ): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		self::$flushing = true;
		try {
			self::with_store_lock( static function () use ( $modules, $notes ): void {
				$current = self::normalize( self::fresh_option( self::OPTION_KEY, [] ) );
				foreach ( $modules as $module ) {
					$current[ $module ]++;
				}
				// Ringkasan Dashboard merangkum modul lain (penjualan
				// hari ini, stok menipis): setiap penulisan di modul
				// mana pun turut menaikkan versi dashboard agar
				// ringkasannya ikut segar.
				if ( ! in_array( 'dashboard', $modules, true ) ) {
					$current['dashboard']++;
				}
				update_option( self::OPTION_KEY, $current, false );

				// Notifikasi Perubahan (0.16.0): setiap modul yang
				// disebut eksplisit menjadi peristiwa yang bisa dibaca
				// manusia — pesan spesifik dari note() bila ada (semua
				// dicatat), selain itu satu pesan generik per modul per
				// request. Kenaikan implisit 'dashboard' tidak membuat
				// peristiwa sendiri.
				foreach ( $modules as $module ) {
					ChangeLog::record_for_bump( $module, $notes[ $module ] ?? [] );
				}
			} );
		} finally {
			self::$flushing = false;
		}
	}

	private static function in_transaction(): bool {
		$wpdb = $GLOBALS['wpdb'] ?? null;
		return $wpdb instanceof \wpdb && Transaction::depth( $wpdb ) > 0;
	}

	/**
	 * @return array<string,int>
	 */
	private static function normalize( mixed $stored ): array {
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		$out = [];
		foreach ( self::modules() as $module ) {
			$out[ $module ] = isset( $stored[ $module ] ) ? (int) $stored[ $module ] : 0;
		}
		return $out;
	}
}

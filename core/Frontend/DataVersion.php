<?php
namespace SagaraBaja\Core\Frontend;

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
 * Mekanisme ini sengaja sederhana: satu option berisi peta modul => int.
 * Tidak ada antrean, tidak ada tabel baru.
 */
class DataVersion {

	public const OPTION_KEY = 'sb_data_versions';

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
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		$out = [];
		foreach ( self::modules() as $module ) {
			$out[ $module ] = isset( $stored[ $module ] ) ? (int) $stored[ $module ] : 0;
		}
		return $out;
	}

	public static function get( string $module ): int {
		$all = self::all();
		return $all[ $module ] ?? 0;
	}

	/**
	 * Naikkan versi satu atau beberapa modul. Dipanggil dari service /
	 * repository pada setiap penulisan yang berhasil, sehingga penulisan
	 * dari halaman depan, wp-admin, maupun POS semuanya terhitung.
	 */
	public static function bump( string ...$modules ): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		$current = self::all();
		$changed = false;
		foreach ( $modules as $module ) {
			if ( in_array( $module, self::modules(), true ) ) {
				$current[ $module ]++;
				$changed = true;
			}
		}
		// Ringkasan Dashboard merangkum modul lain (penjualan hari ini,
		// stok menipis): setiap penulisan di modul mana pun turut
		// menaikkan versi dashboard agar ringkasannya ikut segar.
		if ( $changed && ! in_array( 'dashboard', $modules, true ) ) {
			$current['dashboard']++;
		}
		if ( $changed ) {
			update_option( self::OPTION_KEY, $current, false );
			// Notifikasi Perubahan (0.16.0): setiap bump juga menjadi
			// satu peristiwa yang bisa dibaca manusia di halaman lain —
			// pesan spesifik dari ChangeLog::note() bila ada, selain itu
			// pesan generik per modul. Hanya modul yang disebut eksplisit
			// yang dicatat; kenaikan implisit 'dashboard' tidak membuat
			// peristiwa sendiri (Dashboard menerima semua modul).
			foreach ( $modules as $module ) {
				if ( in_array( $module, self::modules(), true ) ) {
					ChangeLog::record_for_bump( $module );
				}
			}
		}
	}
}

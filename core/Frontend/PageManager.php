<?php
namespace SagaraBaja\Core\Frontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PageManager
 *
 * Pembuat halaman front-end otomatis yang IDEMPOTEN (Fase Dashboard
 * Depan, pola E-Knowledge):
 *
 *   1. Bila option penyimpan page id sudah terisi dan halamannya masih
 *      ada (bukan trash), id itu dipakai — tidak ada pembuatan ulang.
 *   2. Bila belum, cari halaman by slug di wp_posts (pola yang sama
 *      dengan PosFrontend::ensure_pos_page) agar halaman buatan manual
 *      / sisa aktivasi lama tidak diduplikasi.
 *   3. Bila tetap tidak ada, buat lewat wp_insert_post lalu simpan
 *      page id ke option.
 *   4. Judul halaman yang SUDAH ada diselaraskan dengan judul resmi
 *      semasa (migrasi judul idempoten, 0.15.1): halaman lama yang
 *      masih berjudul "Dashboard — Sagara Baja" diperbarui menjadi
 *      "Dashboard" pada ensure berikutnya, tanpa membuat halaman baru.
 *
 * Mengembalikan page id (0 bila pembuatan gagal).
 */
class PageManager {

	public static function ensure_page( string $slug, string $title, string $shortcode, string $option_key ): int {
		global $wpdb;

		$posts_table = isset( $wpdb->posts ) && $wpdb->posts ? $wpdb->posts : $wpdb->prefix . 'posts';

		$page_id = (int) get_option( $option_key, 0 );
		$found   = false;
		if ( $page_id > 0 ) {
			$status = $wpdb->get_var(
				$wpdb->prepare( "SELECT post_status FROM {$posts_table} WHERE ID = %d", $page_id )
			);
			if ( $status && $status !== 'trash' ) {
				$found = true;
			} else {
				$page_id = 0;
			}
		}

		if ( ! $found ) {
			$page_id = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT ID FROM {$posts_table} WHERE post_name = %s AND post_type = 'page' AND post_status != 'trash' LIMIT 1", $slug )
			);
		}

		if ( ! $page_id ) {
			$created = wp_insert_post( [
				'post_title'     => $title,
				'post_name'      => $slug,
				'post_content'   => $shortcode,
				'post_status'    => 'publish',
				'post_type'      => 'page',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			] );
			$page_id = is_wp_error( $created ) ? 0 : (int) $created;
		}

		if ( $page_id > 0 ) {
			update_option( $option_key, $page_id );
			self::sync_title( $page_id, $title, $posts_table );
		}

		return $page_id;
	}

	/**
	 * Selaraskan judul halaman yang sudah ada dengan judul resmi.
	 * Hanya menulis bila berbeda (idempoten, tanpa tulis-ulang percuma).
	 */
	private static function sync_title( int $page_id, string $title, string $posts_table ): void {
		global $wpdb;

		if ( ! function_exists( 'wp_update_post' ) ) {
			return;
		}
		$current = $wpdb->get_var(
			$wpdb->prepare( "SELECT post_title FROM {$posts_table} WHERE ID = %d", $page_id )
		);
		if ( is_string( $current ) && $current !== $title ) {
			wp_update_post( [
				'ID'         => $page_id,
				'post_title' => $title,
			] );
		}
	}

	/**
	 * URL sebuah halaman front-end: permalink dari page id tersimpan,
	 * jatuh kembali ke /{slug}/ bila halaman belum dibuat.
	 */
	public static function page_url( string $option_key, string $slug ): string {
		$page_id = (int) get_option( $option_key, 0 );
		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( is_string( $url ) && $url !== '' ) {
				return $url;
			}
		}
		return home_url( '/' . $slug . '/' );
	}
}

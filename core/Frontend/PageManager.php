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
 *   2. Bila belum, cari halaman by slug di wp_posts — tetapi hanya
 *      diadopsi bila isinya memuat shortcode aplikasi (audit B:
 *      halaman asing berslug sama tidak diadopsi/ditimpa judulnya).
 *      Halaman aplikasi draft/private/trash dipulihkan ke publish.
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

		// Audit B: slug saja BUKAN bukti halaman aplikasi. Halaman
		// asing yang kebetulan memakai slug sama (mis. /dashboard/
		// buatan tema) tidak boleh diadopsi, judulnya tidak boleh
		// ditimpa, dan option tidak boleh menunjuk ke sana. Yang
		// boleh dipakai ulang hanya halaman yang isinya memang
		// memuat shortcode aplikasi ini.
		$candidates = [];
		$stored_id  = (int) get_option( $option_key, 0 );
		if ( $stored_id > 0 ) {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT ID, post_status, post_content, post_title FROM {$posts_table} WHERE ID = %d AND post_type = 'page'", $stored_id ),
				ARRAY_A
			);
			if ( is_array( $row ) && ! empty( $row['ID'] ) ) {
				$candidates[] = $row;
			}
		}
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT ID, post_status, post_content, post_title FROM {$posts_table} WHERE post_name = %s AND post_type = 'page'", $slug ),
			ARRAY_A
		) as $row ) {
			if ( is_array( $row ) && ! empty( $row['ID'] )
				&& ! in_array( (int) $row['ID'], array_map( static fn( $c ) => (int) $c['ID'], $candidates ), true ) ) {
				$candidates[] = $row;
			}
		}

		$app_pages = array_values( array_filter(
			$candidates,
			static fn( array $row ): bool => self::content_has_shortcode( (string) ( $row['post_content'] ?? '' ), $shortcode )
		) );
		// Halaman aplikasi terbit didahulukan, lalu draft/private/
		// pending, terakhir trash — semuanya dipulihkan ke publish
		// di bawah, bukan diduplikasi.
		$rank = static function ( array $row ): int {
			return match ( (string) ( $row['post_status'] ?? '' ) ) {
				'publish' => 0,
				'trash'   => 2,
				default   => 1,
			};
		};
		usort( $app_pages, static fn( array $a, array $b ): int => $rank( $a ) <=> $rank( $b ) );

		$page_id = 0;
		if ( $app_pages !== [] ) {
			$page_id = (int) $app_pages[0]['ID'];
			$updates = [ 'ID' => $page_id ];
			if ( (string) ( $app_pages[0]['post_status'] ?? '' ) !== 'publish' ) {
				$updates['post_status'] = 'publish';
			}
			if ( (string) ( $app_pages[0]['post_title'] ?? '' ) !== $title ) {
				$updates['post_title'] = $title;
			}
			if ( count( $updates ) > 1 && function_exists( 'wp_update_post' ) ) {
				wp_update_post( $updates );
			}
		} else {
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
		}

		return $page_id;
	}

	/** Isi halaman benar-benar memuat shortcode aplikasi ini? */
	public static function content_has_shortcode( string $content, string $shortcode ): bool {
		if ( ! preg_match( '/\[\s*([a-z0-9_]+)/i', $shortcode, $m ) ) {
			return false;
		}
		return (bool) preg_match( '/\[\s*' . preg_quote( $m[1], '/' ) . '(\s|\]|\/)/i', $content );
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

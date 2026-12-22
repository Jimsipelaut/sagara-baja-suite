<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * ShiftResumeTest — 0.17.71: /pos/ tidak boleh buntu saat kasir
 * masih punya shift terbuka (bug staging 22 Des 2026: form "Buka
 * Shift Kasir Baru" tampil untuk Owner, menekan Buka hanya error
 * "Kasir masih memiliki shift terbuka (ID: 6)").
 *
 * Yang dikunci:
 *  - open_or_resume() tanpa shift terbuka membuka shift baru.
 *  - open_or_resume() dengan shift terbuka mengembalikan shift
 *    yang sama (resumed=true), TIDAK membuat baris baru, dan kas
 *    awal lama tidak ditimpa.
 *  - open() murni tetap menolak duplikat (invariant lama utuh).
 *  - Endpoint POS memakai open_or_resume (resume = sukses, JS
 *    reload masuk terminal dengan shift terbuka + Tutup Shift).
 */
class ShiftResumeTest {
	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ] );

		$shifts = new ShiftService( $wpdb );

		$first = $shifts->open_or_resume( 7, 1, 500000, 'Shift Owner' );
		assert( $first['shift_id'] > 0 && $first['resumed'] === false, 'Tanpa shift terbuka harus membuka shift baru.' );
		echo "  [PASS] test_open_or_resume_membuka_shift_baru\n";

		$again = $shifts->open_or_resume( 7, 1, 999999, 'Coba buka lagi' );
		assert( $again['shift_id'] === $first['shift_id'], 'Shift terbuka harus dilanjutkan, bukan dibuat baru.' );
		assert( $again['resumed'] === true, 'Resume harus ditandai resumed=true.' );
		$rows = array_values( $wpdb->tables[ $wpdb->prefix . 'sb_cashier_shifts' ] ?? [] );
		assert( count( $rows ) === 1, 'Resume tidak boleh menambah baris shift.' );
		assert( (int) $rows[0]['opening_cash'] === 500000, 'Kas awal shift lama tidak boleh ditimpa saat resume.' );
		echo "  [PASS] test_open_or_resume_melanjutkan_shift_terbuka\n";

		$threw = false;
		try {
			$shifts->open( 7, 1, 0 );
		} catch ( \RuntimeException $e ) {
			$threw = str_contains( $e->getMessage(), 'masih memiliki shift terbuka' );
		}
		assert( $threw, 'open() murni tetap harus menolak shift duplikat.' );
		echo "  [PASS] test_open_murni_tetap_menolak_duplikat\n";

		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $src, 'open_or_resume' ), 'Endpoint buka shift POS harus memakai open_or_resume agar tidak buntu.' );
		echo "  [PASS] test_endpoint_pos_memakai_resume\n";
	}
}

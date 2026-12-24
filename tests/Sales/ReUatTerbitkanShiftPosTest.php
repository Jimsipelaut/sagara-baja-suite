<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * Re-UAT 0.17.76 — dua bug UI:
 * 1) Tombol Terbitkan draft wp-admin tampil ganda. Akar: atribut
 *    hidden pada tombol langkah pertama dikalahkan display
 *    .button/.sb-btn, jadi tombol dua langkah + fallback langsung
 *    sama-sama terlihat. Perbaikan: display:none inline awal +
 *    JS menukar style.display, bukan hanya properti hidden.
 * 2) /pos/ tetap gerbang buka shift padahal user login punya shift
 *    terbuka (bersamaan shift user lain). Gerbang kini memakai
 *    resolver shift milik user sendiri + halaman POS no-cache agar
 *    tampilan gerbang lama tidak disajikan dari cache.
 */
class ReUatTerbitkanShiftPosTest {
	public function run(): void {
		$this->test_satu_tombol_terbitkan_awal();
		echo "  [PASS] test_satu_tombol_terbitkan_awal\n";
		$this->test_matriks_shift_pos();
		echo "  [PASS] test_matriks_shift_pos\n";
	}

	private function test_satu_tombol_terbitkan_awal(): void {
		$admin = (string) file_get_contents( __DIR__ . '/../../modules/sales/Admin/SalesAdmin.php' );
		$fe    = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/SalesFrontend.php' );
		foreach ( [ $admin, $fe ] as $src ) {
			assert( str_contains( $src, 'data-sb-twostep-start hidden style="display:none"' ), 'Tombol langkah pertama harus benar-benar tersembunyi awal (display:none inline).' );
			assert( str_contains( $src, 'direct.style.display="none"' ), 'JS harus menyembunyikan fallback langsung via style.display.' );
			assert( str_contains( $src, 'start.style.display=""' ), 'JS harus menampilkan tombol langkah pertama via style.display.' );
			assert( str_contains( $src, 'data-sb-twostep-confirm hidden' ), 'Konfirmasi dua langkah tetap ada.' );
			assert( str_contains( $src, '>Ya, Terbitkan</button>' ), 'Tombol Ya, Terbitkan tetap ada.' );
		}
		assert( substr_count( $admin, 'data-sb-twostep-direct>Terbitkan</button>' ) === 1, 'Satu fallback Terbitkan wp-admin.' );
	}

	private function test_matriks_shift_pos(): void {
		global $wpdb;
		$wpdb->reset();
		$shifts = new ShiftService( $wpdb );

		// Tidak ada shift sama sekali.
		assert( $shifts->getOpenShiftForUser( 8 ) === null, 'Tanpa shift: gerbang POS tetap tertutup.' );
		assert( PosFrontend::open_shift_for_user( 8 ) === null, 'Resolver POS tanpa shift harus null.' );

		// Hanya shift user lain terbuka: bukan shift sendiri.
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [
			'id' => 7, 'cashier_user_id' => 2, 'warehouse_id' => 1,
			'status' => 'open', 'opened_at' => '2026-12-24 08:00:00', 'opening_cash' => 0,
		] );
		assert( $shifts->getOpenShiftForUser( 8 ) === null, 'Shift user lain tidak boleh dianggap shift sendiri.' );
		assert( (int) $shifts->getOpenShiftForUser( 2 )['id'] === 7, 'Pemilik shift user lain tetap dikenali untuk dirinya.' );

		// Shift sendiri terbuka bersamaan shift user lain (kasus UAT:
		// admin-staging shift 8 + Kasir shift 7): harus dikenali.
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [
			'id' => 8, 'cashier_user_id' => 8, 'warehouse_id' => 1,
			'status' => 'open', 'opened_at' => '2026-12-24 09:00:00', 'opening_cash' => 0,
		] );
		$own = PosFrontend::open_shift_for_user( 8 );
		assert( $own !== null && (int) $own['id'] === 8, 'Shift sendiri harus dikenali walau ada shift user lain.' );
		assert( ( $own['warehouse_name'] ?? '' ) === 'Gudang Utama', 'Nama gudang shift sendiri ikut terbaca.' );

		// Shift sendiri yang sudah ditutup tidak membuka gerbang.
		$wpdb->update( $wpdb->prefix . 'sb_cashier_shifts', [ 'status' => 'closed' ], [ 'id' => 8 ] );
		assert( PosFrontend::open_shift_for_user( 8 ) === null, 'Shift tertutup tidak boleh membuka POS.' );

		// Dua shift sendiri beda gudang: yang paling baru dipilih.
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [
			'id' => 9, 'cashier_user_id' => 8, 'warehouse_id' => 2,
			'status' => 'open', 'opened_at' => '2026-12-24 10:00:00', 'opening_cash' => 0,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_cashier_shifts', [
			'id' => 10, 'cashier_user_id' => 8, 'warehouse_id' => 1,
			'status' => 'open', 'opened_at' => '2026-12-24 11:00:00', 'opening_cash' => 0,
		] );
		assert( (int) PosFrontend::open_shift_for_user( 8 )['id'] === 10, 'Shift sendiri paling baru yang dipakai POS.' );

		$pos = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'self::open_shift_for_user( $user_id )' ), 'Gerbang POS memakai resolver shift user login.' );
		assert( str_contains( $pos, 'nocache_headers()' ), 'Halaman POS no-cache agar gerbang shift tidak basi.' );
	}
}

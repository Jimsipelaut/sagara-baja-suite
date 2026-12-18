<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * ShiftFixedCashTest — kas awal tetap + buka/tutup shift cukup
 * total (0.17.43 kas awal tetap; 0.17.44 hitung pecahan
 * DIBATALKAN).
 *
 * Sejarah: 0.17.43 menambahkan hitung pecahan per lembar/keping
 * di form Buka/Tutup Shift atas permintaan user, tapi sesudah
 * melihat tampilannya user mengoreksi 14 Des 2026: "kayanya pas
 * mulai shift cukup jumlah total, tapi kalau tutup juga sama
 * jangan jadi pecahan kaya gini". Jadi form kembali sederhana —
 * satu kolom total — sedangkan kas awal tetap dipertahankan.
 * Nama file ini dipertahankan dari 0.17.43 (push snapshot tidak
 * bisa menghapus file), isinya sudah bukan soal pecahan.
 *
 * Aturan yang dibuktikan:
 * - Buka/tutup shift cukup jumlah total manual; kolom rincian
 *   pecahan (Migration_037) tidak lagi diisi.
 * - Total negatif ditolak server, buka maupun tutup.
 * - Pengaturan modal kas awal tetap (sb_fixed_opening_cash)
 *   bawaan 0, tersimpan dari format "Rp 2.000.000", negatif jadi
 *   0, tidak terhapus simpan pengaturan umum, dan hanya Owner
 *   yang memegang sb_manage_settings untuk mengubahnya.
 * - Markup POS: tidak ada baris pecahan; petunjuk modal tetap +
 *   peringatan selisih tetap ada di form Buka Shift.
 */
class ShiftFixedCashTest {
	public function run(): void {
		$this->test_buka_tutup_cukup_total();
		$this->test_total_negatif_ditolak();
		$this->test_pengaturan_kas_awal_tetap();
		$this->test_markup_tanpa_pecahan_modal_tetap_ada();
	}

	private function test_buka_tutup_cukup_total(): void {
		global $wpdb;
		$wpdb->reset();
		$shifts = new ShiftService( $wpdb );

		$shift_id = $shifts->open( 7, 1, 2000000 );
		$row = $shifts->find( $shift_id );
		assert( (int) $row['opening_cash'] === 2000000, 'kas awal = total yang diisi kasir' );
		assert( ! isset( $row['opening_denominations'] ), 'kolom pecahan tidak lagi diisi' );

		$shifts->close( $shift_id, 2103000, '', 7 );
		$row = $shifts->find( $shift_id );
		assert( $row['status'] === 'closed' );
		assert( (int) $row['closing_cash'] === 2103000, 'kas akhir = total yang diisi kasir' );
		assert( ! isset( $row['closing_denominations'] ), 'kolom pecahan tutup tidak lagi diisi' );
		echo "  [PASS] test_buka_tutup_cukup_total\n";
	}

	private function test_total_negatif_ditolak(): void {
		global $wpdb;
		$wpdb->reset();
		$shifts = new ShiftService( $wpdb );

		$thrown = false;
		try {
			$shifts->open( 7, 1, -1000 );
		} catch ( \InvalidArgumentException ) {
			$thrown = true;
		}
		assert( $thrown, 'kas awal negatif harus ditolak' );
		assert( $shifts->getOpenShift( 7, 1 ) === null, 'shift gagal tidak boleh tercipta' );

		$shift_id = $shifts->open( 7, 1, 500000 );
		$thrown = false;
		try {
			$shifts->close( $shift_id, -1000, '', 7 );
		} catch ( \InvalidArgumentException ) {
			$thrown = true;
		}
		assert( $thrown, 'kas akhir negatif harus ditolak' );
		assert( $shifts->find( $shift_id )['status'] === 'open', 'shift tetap terbuka sesudah tutup gagal' );
		echo "  [PASS] test_total_negatif_ditolak\n";
	}

	private function test_pengaturan_kas_awal_tetap(): void {
		global $_mock_options;
		$_mock_options = [];

		assert( SettingsRepository::get( 'sb_fixed_opening_cash' ) === 0, 'bawaan 0 = tidak ditetapkan' );

		SettingsRepository::update( [ 'sb_fixed_opening_cash' => 'Rp 2.000.000' ] );
		assert( SettingsRepository::get( 'sb_fixed_opening_cash' ) === 2000000, 'format Rp tersimpan sebagai angka' );

		// Simpan pengaturan umum tanpa kunci ini tidak menghapusnya.
		SettingsRepository::update( [ 'store_name' => 'Sagara Baja Baru' ] );
		assert( SettingsRepository::get( 'sb_fixed_opening_cash' ) === 2000000, 'simpan umum tidak menghapus modal tetap' );

		SettingsRepository::update( [ 'sb_fixed_opening_cash' => '-500000' ] );
		assert( SettingsRepository::get( 'sb_fixed_opening_cash' ) === 0, 'negatif jadi 0' );

		// Hanya Owner memegang sb_manage_settings (gerbang halaman
		// Pengaturan front-end + wp-admin).
		foreach ( Roles::get_role_definitions() as $role => $definition ) {
			$has = ! empty( $definition['caps'][ Capabilities::MANAGE_SETTINGS ] );
			assert( $has === ( $role === Roles::ROLE_OWNER ), "sb_manage_settings hanya Owner, bukan {$role}" );
		}
		echo "  [PASS] test_pengaturan_kas_awal_tetap\n";
	}

	private function test_markup_tanpa_pecahan_modal_tetap_ada(): void {
		$pos = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );

		// Hitung pecahan dibatalkan: tidak ada baris/input/JS pecahan.
		assert( ! str_contains( $pos, 'render_denomination_fields' ), 'tidak ada baris pecahan di form shift' );
		assert( ! str_contains( $pos, 'sb-denom' ), 'tidak ada input/JS pecahan' );
		assert( ! str_contains( $pos, '_denominations' ), 'rincian pecahan tidak dikirim/disimpan lagi' );
		assert( ! str_contains( $pos, 'Hitung uang di laci per pecahan' ), 'judul pecahan hilang' );

		// Satu kolom total di buka dan tutup shift.
		assert( substr_count( $pos, 'name="opening_cash" value=' ) === 1, 'Buka Shift satu kolom total' );
		assert( substr_count( $pos, 'name="closing_cash" required' ) === 1, 'Tutup Shift satu kolom total' );
		assert( str_contains( $pos, 'Modal Kas Awal di Laci (Rp)' ), 'label kas awal sederhana' );

		// Kas awal tetap dipertahankan.
		assert( str_contains( $pos, 'Modal tetap toko:' ), 'petunjuk modal tetap tampil di Buka Shift' );
		assert( str_contains( $pos, 'sb_fixed_opening_cash' ), 'Buka Shift membaca pengaturan modal tetap' );
		assert( str_contains( $pos, 'sb-fixed-cash-warning' ), 'peringatan selisih modal tetap ada' );

		$settings = (string) file_get_contents( __DIR__ . '/../../core/Frontend/SettingsFrontend.php' );
		assert( str_contains( $settings, 'Modal Kas Awal Tetap (Rp)' ), 'Pengaturan punya kolom modal kas awal tetap' );
		assert( str_contains( $settings, 'Capabilities::MANAGE_SETTINGS' ), 'Pengaturan digerbangi sb_manage_settings' );
		echo "  [PASS] test_markup_tanpa_pecahan_modal_tetap_ada\n";
	}
}

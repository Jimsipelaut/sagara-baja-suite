<?php
namespace SagaraBaja\Tests\Sales;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * ShiftDenominationsTest — 0.17.43: hitung pecahan + kas awal tetap
 * (keputusan user 14 Des 2026 "Buatkan hitung pecahan + kas awal
 * tetap").
 *
 * Aturan yang dibuktikan:
 * - Rincian pecahan buka/tutup shift tersimpan (JSON) dan terbaca
 *   kembali; jumlah rincian harus persis sama dengan total kas.
 * - Pecahan tidak dikenal, jumlah negatif, atau bukan bilangan
 *   bulat ditolak server.
 * - Alur lama tanpa rincian tetap jalan; data lama tanpa rincian
 *   (NULL) tetap terbaca sebagai null.
 * - Pengaturan modal kas awal tetap (sb_fixed_opening_cash)
 *   bawaan 0, tersimpan dari format "Rp 2.000.000", negatif jadi 0,
 *   tidak terhapus simpan pengaturan umum, dan hanya Owner yang
 *   memegang sb_manage_settings untuk mengubahnya.
 */
class ShiftDenominationsTest {
	public function run(): void {
		$this->test_normalisasi_dan_total();
		$this->test_rincian_tidak_cocok_ditolak();
		$this->test_buka_tutup_dengan_rincian_tersimpan();
		$this->test_alur_lama_tanpa_rincian();
		$this->test_pengaturan_kas_awal_tetap();
		$this->test_markup_form_pecahan_dan_modal_tetap();
	}

	private function test_normalisasi_dan_total(): void {
		// Kunci/nilai string dari POST diterima, nol dibuang, urut
		// terbesar ke terkecil.
		$clean = ShiftService::normalizeDenominations(
			[ '50000' => '4', '100000' => '15', '1000' => '0', '500' => '' ],
			1700000
		);
		assert( $clean === [ 100000 => 15, 50000 => 4 ], 'rincian bersih terurut dan tanpa nol' );
		assert( ShiftService::denominationsTotal( $clean ) === 1700000 );

		// Tanpa rincian / semua nol = null (cara cepat total manual).
		assert( ShiftService::normalizeDenominations( null, 2000000 ) === null );
		assert( ShiftService::normalizeDenominations( [], 2000000 ) === null );
		assert( ShiftService::normalizeDenominations( [ 100000 => 0, 50000 => '' ], 2000000 ) === null );

		// Baca kembali JSON tersimpan; data lama NULL/rusak = null.
		assert( ShiftService::decodeDenominations( '{"100000":15,"50000":4}' ) === [ 100000 => 15, 50000 => 4 ] );
		assert( ShiftService::decodeDenominations( null ) === null );
		assert( ShiftService::decodeDenominations( '' ) === null );
		assert( ShiftService::decodeDenominations( 'bukan json' ) === null );
		echo "  [PASS] test_normalisasi_dan_total\n";
	}

	private function test_rincian_tidak_cocok_ditolak(): void {
		$cases = [
			// Jumlah rincian != total.
			[ [ 100000 => 10 ], 2000000 ],
			// Pecahan tidak dikenal.
			[ [ 75000 => 2 ], 150000 ],
			// Jumlah negatif.
			[ [ 100000 => -1 ], -100000 ],
			// Bukan bilangan bulat.
			[ [ 100000 => '1.5' ], 150000 ],
			[ [ 100000 => 'banyak' ], 100000 ],
		];
		foreach ( $cases as [ $raw, $total ] ) {
			$thrown = false;
			try {
				ShiftService::normalizeDenominations( $raw, $total );
			} catch ( \InvalidArgumentException ) {
				$thrown = true;
			}
			assert( $thrown, 'rincian tidak valid harus ditolak: ' . json_encode( $raw ) );
		}
		echo "  [PASS] test_rincian_tidak_cocok_ditolak\n";
	}

	private function test_buka_tutup_dengan_rincian_tersimpan(): void {
		global $wpdb;
		$wpdb->reset();
		$shifts = new ShiftService( $wpdb );

		$opening = [ '100000' => '15', '50000' => '10' ]; // Rp 2.000.000
		$shift_id = $shifts->open( 7, 1, 2000000, '', $opening );
		$row = $shifts->find( $shift_id );
		assert( (int) $row['opening_cash'] === 2000000 );
		assert(
			ShiftService::decodeDenominations( $row['opening_denominations'] ?? null ) === [ 100000 => 15, 50000 => 10 ],
			'rincian buka tersimpan dan terbaca'
		);

		$closing = [ 100000 => 20, 20000 => 5, 1000 => 3 ]; // Rp 2.103.000
		$shifts->close( $shift_id, 2103000, '', 7, false, $closing );
		$row = $shifts->find( $shift_id );
		assert( $row['status'] === 'closed' );
		assert( (int) $row['closing_cash'] === 2103000 );
		assert(
			ShiftService::decodeDenominations( $row['closing_denominations'] ?? null ) === $closing,
			'rincian tutup tersimpan dan terbaca'
		);

		// Rincian tidak cocok saat buka: ditolak, shift tidak tercipta.
		$thrown = false;
		try {
			$shifts->open( 8, 1, 2000000, '', [ 100000 => 10 ] );
		} catch ( \InvalidArgumentException ) {
			$thrown = true;
		}
		assert( $thrown, 'buka shift rincian tidak cocok harus ditolak' );
		assert( $shifts->getOpenShift( 8, 1 ) === null, 'shift gagal tidak boleh tercipta' );
		echo "  [PASS] test_buka_tutup_dengan_rincian_tersimpan\n";
	}

	private function test_alur_lama_tanpa_rincian(): void {
		global $wpdb;
		$wpdb->reset();
		$shifts = new ShiftService( $wpdb );

		// Panggilan lama persis seperti sebelum 0.17.43.
		$shift_id = $shifts->open( 7, 1, 500000 );
		$row = $shifts->find( $shift_id );
		assert( ! isset( $row['opening_denominations'] ), 'tanpa rincian kolom tidak diisi (NULL di DB)' );
		$shifts->close( $shift_id, 650000, '', 7 );
		$row = $shifts->find( $shift_id );
		assert( $row['status'] === 'closed' && (int) $row['closing_cash'] === 650000 );
		assert( ShiftService::decodeDenominations( $row['closing_denominations'] ?? null ) === null );
		echo "  [PASS] test_alur_lama_tanpa_rincian\n";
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

	private function test_markup_form_pecahan_dan_modal_tetap(): void {
		$pos = (string) file_get_contents( __DIR__ . '/../../modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, "render_denomination_fields( 'opening' )" ), 'form Buka Shift punya hitung pecahan' );
		assert( str_contains( $pos, "render_denomination_fields( 'closing' )" ), 'form Tutup Shift punya hitung pecahan' );
		assert( str_contains( $pos, 'Modal tetap toko:' ), 'petunjuk modal tetap tampil di Buka Shift' );
		assert( str_contains( $pos, 'sb_fixed_opening_cash' ), 'Buka Shift membaca pengaturan modal tetap' );
		assert( str_contains( $pos, 'sb-fixed-cash-warning' ), 'peringatan selisih modal tetap ada' );

		$settings = (string) file_get_contents( __DIR__ . '/../../core/Frontend/SettingsFrontend.php' );
		assert( str_contains( $settings, 'Modal Kas Awal Tetap (Rp)' ), 'Pengaturan punya kolom modal kas awal tetap' );
		assert( str_contains( $settings, 'Capabilities::MANAGE_SETTINGS' ), 'Pengaturan digerbangi sb_manage_settings' );
		echo "  [PASS] test_markup_form_pecahan_dan_modal_tetap\n";
	}
}

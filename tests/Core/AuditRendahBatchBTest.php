<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;

/**
 * AuditRendahBatchBTest — Batch B kelompok RENDAH audit menyeluruh
 * Naufal (0.17.39):
 * - tidak ada SELECT * di jalur tampil front-end/wp-admin (kolom
 *   eksplisit; checkout_idempotency_key dan kolom audit sensitif
 *   tidak ikut terkirim ke layar daftar);
 * - batas kredit pelanggan negatif ditolak server;
 * - vat_rate_pct di-clamp 0–100 dan timezone mustahil jatuh ke
 *   nilai sekarang.
 */
class AuditRendahBatchBTest {

	public function run(): void {
		$this->test_tidak_ada_select_bintang_di_jalur_tampil();
		$this->test_batas_kredit_negatif_ditolak();
		$this->test_pengaturan_mustahil_dinormalkan();
	}

	private function test_tidak_ada_select_bintang_di_jalur_tampil(): void {
		$root  = dirname( __DIR__, 2 );
		$dirs  = [ 'core/Admin', 'modules' ];
		$found = [];
		foreach ( $dirs as $dir ) {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $it as $file ) {
				if ( ! $file->isFile() || $file->getExtension() !== 'php' ) {
					continue;
				}
				// Normalisasi '\' Windows ke '/' agar pola jalur tampil
				// tetap cocok; tanpa ini pemindai diam-diam kosong di Windows.
				$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
				if ( ! preg_match( '#/(Frontend|Admin)/#', $rel ) && ! str_starts_with( $rel, 'core/Admin/' ) ) {
					continue;
				}
				$source = (string) file_get_contents( $file->getPathname() );
				if ( str_contains( $source, 'SELECT *' ) ) {
					$found[] = $rel;
				}
			}
		}
		assert( $found === [], 'SELECT * masih ada di jalur tampil: ' . implode( ', ', $found ) );
		echo "  [PASS] test_tidak_ada_select_bintang_di_jalur_tampil\n";
	}

	private function test_batas_kredit_negatif_ditolak(): void {
		global $wpdb;
		$repo = new CustomerRepository( $wpdb );
		$threw = false;
		try {
			$repo->create( [ 'code' => 'PLG-NEG', 'name' => 'Negatif', 'credit_limit' => -1000 ] );
		} catch ( \InvalidArgumentException $e ) {
			$threw = true;
		}
		assert( $threw, 'Batas kredit negatif harus ditolak.' );
		echo "  [PASS] test_batas_kredit_negatif_ditolak\n";
	}

	private function test_pengaturan_mustahil_dinormalkan(): void {
		global $_mock_options;
		$_mock_options = [];
		SettingsRepository::update( [ 'vat_rate_pct' => 250, 'timezone' => 'Bukan/Zona' ] );
		$settings = SettingsRepository::get_all();
		assert( (float) $settings['vat_rate_pct'] === 100.0, 'vat_rate_pct harus di-clamp ke 100.' );
		assert( $settings['timezone'] === 'Asia/Jakarta', 'Timezone mustahil harus jatuh ke nilai sekarang.' );
		SettingsRepository::update( [ 'vat_rate_pct' => -5, 'timezone' => 'Asia/Makassar' ] );
		$settings = SettingsRepository::get_all();
		assert( (float) $settings['vat_rate_pct'] === 0.0, 'vat_rate_pct negatif harus di-clamp ke 0.' );
		assert( $settings['timezone'] === 'Asia/Makassar', 'Timezone sah harus tersimpan.' );
		echo "  [PASS] test_pengaturan_mustahil_dinormalkan\n";
	}
}

<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;

/**
 * AuditRendahBatchATest — Batch A kelompok RENDAH audit menyeluruh
 * Naufal (0.17.38):
 * - guard ABSPATH di semua file PHP produksi (di luar tests/);
 * - cookie device token absensi HttpOnly + SameSite=Lax + Secure
 *   bila HTTPS (satu-satunya setcookie() produksi; tidak ada JS
 *   yang membaca cookie itu);
 * - sapu capability mati/tak terjangkau: semua cap terdaftar
 *   dirujuk di kode produksi di luar definisi/grant, kecuali
 *   sb_view_own_data yang DICADANGKAN terdokumentasi; cap khusus
 *   Owner (manage_settings/manage_products/edit_pos_price) tetap
 *   terjangkau Owner dan tidak bocor ke peran lain.
 */
class AuditRendahBatchATest {

	public function run(): void {
		$this->test_normalisasi_path_windows();
		$this->test_semua_file_produksi_berguard_abspath();
		$this->test_cookie_device_token_aman();
		$this->test_capability_tidak_mati_kecuali_cadangan();
		$this->test_cap_khusus_owner_terjangkau_tanpa_bocor();
	}

	/**
	 * Normalisasi pemisah direktori ke '/': di Windows getPathname()
	 * memakai '\', sehingga pencocokan awalan 'tests/' dan perbandingan
	 * path persis ('core/Auth/...') gagal semua — file tes ikut
	 * terlaporkan sebagai file produksi tanpa guard (temuan Laragon
	 * Windows 14 Des 2026).
	 */
	private static function normalizeRelPath( string $path ): string {
		return str_replace( '\\', '/', $path );
	}

	private function test_normalisasi_path_windows(): void {
		// Simulasi path Windows: pengecualian tests/ harus tetap kena.
		$rel_test = self::normalizeRelPath( 'tests\Core\AuditRendahBatchATest.php' );
		assert( $rel_test === 'tests/Core/AuditRendahBatchATest.php', 'Normalisasi path Windows gagal.' );
		assert( str_starts_with( $rel_test, 'tests/' ), 'File tes Windows harus terkecuali dari pemindai produksi.' );
		// File produksi Windows TIDAK boleh ikut terkecuali.
		$rel_prod = self::normalizeRelPath( 'modules\sales\Services\SaleService.php' );
		assert( ! str_starts_with( $rel_prod, 'tests/' ), 'File produksi tidak boleh terkecuali.' );
		assert( self::normalizeRelPath( 'core\Auth\Roles.php' ) === 'core/Auth/Roles.php', 'Perbandingan path persis harus cocok sesudah normalisasi.' );
		echo "  [PASS] test_normalisasi_path_windows\n";
	}

	/** @return string[] path relatif file PHP produksi */
	private function productionPhpFiles(): array {
		$root  = dirname( __DIR__, 2 );
		$files = [];
		$it    = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $it as $file ) {
			if ( ! $file->isFile() || $file->getExtension() !== 'php' ) {
				continue;
			}
			$rel = self::normalizeRelPath( substr( $file->getPathname(), strlen( $root ) + 1 ) );
			if ( str_starts_with( $rel, 'tests/' ) || str_starts_with( $rel, '.git/' ) ) {
				continue;
			}
			$files[] = $rel;
		}
		sort( $files );
		return $files;
	}

	private function test_semua_file_produksi_berguard_abspath(): void {
		$root    = dirname( __DIR__, 2 );
		$missing = [];
		foreach ( $this->productionPhpFiles() as $rel ) {
			$source = (string) file_get_contents( $root . '/' . $rel );
			if ( ! preg_match( "/defined\\s*\\(\\s*'ABSPATH'\\s*\\)/", $source ) ) {
				$missing[] = $rel;
			}
		}
		assert( $missing === [], 'File produksi tanpa guard ABSPATH: ' . implode( ', ', $missing ) );
		echo "  [PASS] test_semua_file_produksi_berguard_abspath\n";
	}

	private function test_cookie_device_token_aman(): void {
		$root = dirname( __DIR__, 2 );

		// Setiap setcookie()/setrawcookie() produksi wajib membawa
		// httponly + samesite + secure di panggilan yang sama.
		$found = 0;
		foreach ( $this->productionPhpFiles() as $rel ) {
			$source = (string) file_get_contents( $root . '/' . $rel );
			if ( preg_match_all( '/\bset(?:raw)?cookie\s*\(/', $source, $m, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $m[0] as $match ) {
					$found++;
					$call = substr( $source, $match[1], 600 );
					assert( str_contains( $call, "'httponly' => true" ), "{$rel}: setcookie tanpa HttpOnly." );
					assert( str_contains( $call, "'samesite' => 'Lax'" ) || str_contains( $call, "'samesite' => 'Strict'" ), "{$rel}: setcookie tanpa SameSite Lax/Strict." );
					assert( str_contains( $call, "'secure'" ) && str_contains( $call, 'is_ssl()' ), "{$rel}: setcookie tanpa Secure bersyarat is_ssl()." );
				}
			}
		}
		assert( $found === 1, "Diharapkan tepat 1 setcookie() produksi (device token), ditemukan {$found} — cookie baru wajib diaudit flag-nya." );

		// HttpOnly aman karena tidak ada JS yang membaca cookie:
		// tidak ada document.cookie / nama cookie di aset JS.
		$js_files = glob( $root . '/assets/js/*.js' ) ?: [];
		assert( $js_files !== [], 'Aset JS tidak ditemukan untuk dipindai.' );
		foreach ( $js_files as $js ) {
			$source = (string) file_get_contents( $js );
			assert( ! str_contains( $source, 'document.cookie' ), basename( $js ) . ' membaca document.cookie — HttpOnly akan memecahnya.' );
			assert( ! str_contains( $source, 'sb_device_token' ), basename( $js ) . ' merujuk cookie device token.' );
		}
		echo "  [PASS] test_cookie_device_token_aman\n";
	}

	private function test_capability_tidak_mati_kecuali_cadangan(): void {
		$root   = dirname( __DIR__, 2 );
		$corpus = '';
		foreach ( $this->productionPhpFiles() as $rel ) {
			// Definisi + grant peran bukan "pengecekan".
			if ( $rel === 'core/Auth/Capabilities.php' || $rel === 'core/Auth/Roles.php' ) {
				continue;
			}
			$corpus .= (string) file_get_contents( $root . '/' . $rel ) . "\n";
		}

		$constants = ( new \ReflectionClass( Capabilities::class ) )->getConstants();
		assert( count( $constants ) === 47, 'Jumlah capability terdaftar berubah — sapu ulang cap mati/tak terjangkau. (47 sejak +sb_wipe_test_data 0.17.69; 46 sejak +sb_view_flow_map 0.17.64.)' );
		foreach ( $constants as $name => $value ) {
			$referenced = str_contains( $corpus, "'{$value}'" )
				|| str_contains( $corpus, 'Capabilities::' . $name );
			if ( $name === 'VIEW_OWN_DATA' ) {
				// DICADANGKAN terdokumentasi (0.17.6 F7): belum
				// diwujudkan, bukan filter absensi. Bila kelak
				// disambungkan, perbarui tes + PROGRESS ini.
				assert( ! $referenced, 'sb_view_own_data kini dirujuk — perbarui catatan cadangan di PROGRESS + tes ini.' );
				continue;
			}
			assert( $referenced, "Capability {$value} ({$name}) tidak dirujuk di mana pun di kode produksi — cap mati." );
		}
		echo "  [PASS] test_capability_tidak_mati_kecuali_cadangan\n";
	}

	private function test_cap_khusus_owner_terjangkau_tanpa_bocor(): void {
		$definitions = Roles::get_role_definitions();
		$owner_caps  = $definitions[ Roles::ROLE_OWNER ]['caps'];

		// Semua cap terdaftar terjangkau Owner (get_all_capabilities).
		foreach ( Roles::get_all_capabilities() as $cap ) {
			assert( ! empty( $owner_caps[ $cap ] ), "Owner wajib memegang {$cap}." );
		}

		// Tiga cap khusus Owner disengaja (pengaturan, CRUD produk,
		// edit harga POS): tidak diberikan ke peran non-Owner mana
		// pun, jadi "dicek tapi tak terjangkau" hanya untuk peran
		// yang memang tidak boleh — bukan cap mati.
		$owner_only = [
			Capabilities::MANAGE_SETTINGS,
			Capabilities::MANAGE_PRODUCTS,
			Capabilities::EDIT_POS_PRICE,
		];
		foreach ( $definitions as $role => $data ) {
			if ( $role === Roles::ROLE_OWNER ) {
				continue;
			}
			foreach ( $owner_only as $cap ) {
				assert( empty( $data['caps'][ $cap ] ), "{$role} tidak boleh memegang cap khusus Owner {$cap}." );
			}
		}

		// Cap cadangan tetap diberikan agar layanan mandiri pegawai
		// kelak tidak perlu migrasi peran.
		foreach ( $definitions as $role => $data ) {
			assert( ! empty( $data['caps'][ Capabilities::VIEW_OWN_DATA ] ), "{$role} wajib tetap memegang sb_view_own_data (dicadangkan)." );
		}
		echo "  [PASS] test_cap_khusus_owner_terjangkau_tanpa_bocor\n";
	}
}

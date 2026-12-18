<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Helpers\SbTime;

/**
 * 0.17.49 — Bug uji menyeluruh staging 18 Des 2026 (B6, B8).
 *
 * - B6: cap waktu bisnis memakai zona pengaturan plugin
 *   (Asia/Jakarta), bukan zona WordPress (staging UTC → jam mundur
 *   7 jam). Tidak ada lagi current_time('mysql') di modul/core.
 * - B8: karyawan nonaktif dikeluarkan dari draf penggajian
 *   (dibuktikan juga di AuditSedangBJabatanHrTest yang disesuaikan).
 */
class BugStagingB6B8Test {
	public function run(): void {
		$this->test_b6_sbtime_zona_jakarta();
		echo "  [PASS] test_b6_sbtime_zona_jakarta\n";
		$this->test_b6_tidak_ada_current_time_mysql();
		echo "  [PASS] test_b6_tidak_ada_current_time_mysql\n";
		$this->test_b8_payroll_hanya_aktif();
		echo "  [PASS] test_b8_payroll_hanya_aktif\n";
	}

	private function test_b6_sbtime_zona_jakarta(): void {
		assert( SbTime::timezone()->getName() === 'Asia/Jakarta', 'B6: zona bawaan Asia/Jakarta.' );
		$jakarta = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d H' );
		assert( substr( SbTime::now(), 0, 13 ) === $jakarta, 'B6: SbTime::now() jam Jakarta, bukan UTC.' );
		assert( SbTime::today() === substr( SbTime::now(), 0, 10 ), 'B6: today konsisten dengan now.' );
	}

	private function test_b6_tidak_ada_current_time_mysql(): void {
		$dirs = [ __DIR__ . '/../../modules', __DIR__ . '/../../core' ];
		foreach ( $dirs as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir ) );
			foreach ( $it as $file ) {
				if ( ! $file->isFile() || $file->getExtension() !== 'php' ) {
					continue;
				}
				foreach ( file( $file->getPathname() ) as $line ) {
					$trim = ltrim( $line );
					if ( str_starts_with( $trim, '*' ) || str_starts_with( $trim, '//' ) ) {
						continue; // komentar boleh menyebut pola lama
					}
					assert(
						! str_contains( $line, "current_time( 'mysql' )" ),
						'B6: ' . $file->getFilename() . ' masih memakai current_time mysql: ' . trim( $line )
					);
				}
			}
		}
	}

	private function test_b8_payroll_hanya_aktif(): void {
		$payroll = (string) file_get_contents( __DIR__ . '/../../modules/payroll/Services/PayrollService.php' );
		$start = strpos( $payroll, 'private function employeesForPeriod' );
		assert( $start !== false, 'B8: employeesForPeriod ada.' );
		$body = substr( $payroll, (int) $start, 1200 );
		assert( str_contains( $body, "if ( (int) ( \$employee['is_active'] ?? 1 ) !== 1 )" ), 'B8: karyawan nonaktif dilewati di draf gaji.' );
	}
}

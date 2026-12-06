<?php
namespace SagaraBaja\Modules\Hr\Seeders;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * EmployeeSeeder
 *
 * Memasukkan 3 data CONTOH karyawan ke sb_employees (untuk demo/pengujian).
 * Idempoten: karyawan yang NIK-nya sudah ada dilewati, jadi menjalankan
 * ulang seeder tidak menambah baris. Kode karyawan (KRY-001 s.d. KRY-003)
 * diterbitkan berurutan sesuai urutan data di bawah (via sequence employee).
 *
 * Data di sini SENGAJA palsu dan mudah dikenali (nama "Karyawan Contoh",
 * NIK 000000000000000N). Data ASLI 6 karyawan toko TIDAK BOLEH masuk ke
 * repo ini — repo publik. Data asli dimasukkan lewat halaman admin HR
 * setelah plugin dipasang (keputusan user 2 Des 2026; koreksi bacaan
 * formulir — posisi Zainul, NIK vs tanggal lahir Atep, ejaan Diden/Lutvan —
 * dipakai saat pengisian via admin, bukan di sini).
 *
 * Riwayat: seeder ini sempat berisi 6 data asli (commit 1e64524, 2 Des 2026),
 * diubah jadi data contoh pada 2 Des 2026. Data lama tetap ada di histori
 * commit tersebut sampai histori ditulis ulang (keputusan pemilik repo).
 */
class EmployeeSeeder {
	private \wpdb $wpdb;
	private EmployeeRepository $repo;

	/**
	 * Data contoh (nama jelas palsu).
	 *
	 * @var array<int, array{name:string, position:string, birth_place:string, birth_date:string, gender:string, religion:string, address:string, nik:string, phone:string}>
	 */
	private const EMPLOYEES = [
		[
			'name'        => 'Karyawan Contoh 1',
			'position'    => 'Kasir',
			'birth_place' => 'Bekasi',
			'birth_date'  => '1998-05-12',
			'gender'      => 'L',
			'religion'    => 'Islam',
			'address'     => 'Jl. Contoh No. 1, Bekasi',
			'nik'         => '0000000000000001',
			'phone'       => '080000000001',
		],
		[
			'name'        => 'Karyawan Contoh 2',
			'position'    => 'Gudang',
			'birth_place' => 'Bekasi',
			'birth_date'  => '2000-08-20',
			'gender'      => 'P',
			'religion'    => 'Islam',
			'address'     => 'Jl. Contoh No. 2, Bekasi',
			'nik'         => '0000000000000002',
			'phone'       => '080000000002',
		],
		[
			'name'        => 'Karyawan Contoh 3',
			'position'    => 'Driver',
			'birth_place' => 'Bekasi',
			'birth_date'  => '1995-02-03',
			'gender'      => 'L',
			'religion'    => 'Islam',
			'address'     => 'Jl. Contoh No. 3, Bekasi',
			'nik'         => '0000000000000003',
			'phone'       => '080000000003',
		],
	];

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
		$this->repo = new EmployeeRepository( $this->wpdb );
	}

	/**
	 * @return array{created:int, skipped:int, codes:string[]}
	 */
	public function run(): array {
		Transaction::begin( $this->wpdb );

		try {
			$created = 0;
			$skipped = 0;
			$codes   = [];

			foreach ( self::EMPLOYEES as $employee ) {
				$existing = $this->repo->findByNik( $employee['nik'] );
				if ( $existing ) {
					$skipped++;
					continue;
				}

				$id   = $this->repo->create( $employee );
				$row  = $this->repo->find( $id );
				$codes[] = $row['employee_code'];
				$created++;
			}

			Transaction::commit( $this->wpdb );

			return [
				'created' => $created,
				'skipped' => $skipped,
				'codes'   => $codes,
			];
		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}
}

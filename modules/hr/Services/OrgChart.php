<?php
namespace SagaraBaja\Modules\Hr\Services;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Bagan struktur organisasi Sagara Baja (0.17.4, Fase D).
 *
 * Ramdan — pemegang peran `sb_owner` — di puncak sebagai Owner sekaligus
 * Admin. Di bawahnya karyawan aktif dikelompokkan per jabatan.
 *
 * BATAS YANG DICATAT: tabel `sb_employees` TIDAK punya kolom atasan
 * (manager/atasan langsung), jadi bagan ini BUKAN garis atasan–bawahan —
 * susunan di bawah Owner adalah pengelompokan per jabatan, dan itu
 * ditulis jujur di catatan kaki bagan. Bila suatu hari kolom atasan
 * ditambahkan, `build()`-lah tempat yang diubah (kelompok → pohon).
 *
 * Tanpa foto: data foto karyawan tidak konsisten (tidak ada kolom foto
 * di sb_employees), mengikuti pola bagan HR Employees yang sudah
 * terbukti — kartu tanpa foto, jabatan di atas, nama di bawah.
 */
class OrgChart {

	public const ROLE_LABEL = 'Owner & Admin';

	/**
	 * Susun data bagan dari array polos (murni, bisa dites tanpa WP).
	 *
	 * @param array<int, array{name?:string, position?:string}> $employees Baris karyawan (aktif).
	 * @param array<int, string>                               $owner_names Nama tampilan pemegang peran sb_owner.
	 * @return array{owner: string[], groups: array<int, array{position: string, members: string[]}>}
	 */
	public static function build( array $employees, array $owner_names ): array {
		$owners = [];
		foreach ( $owner_names as $name ) {
			$name = trim( (string) $name );
			if ( $name !== '' && ! in_array( $name, $owners, true ) ) {
				$owners[] = $name;
			}
		}
		sort( $owners, SORT_STRING );

		$grouped = [];
		foreach ( $employees as $row ) {
			$name = trim( (string) ( $row['name'] ?? '' ) );
			if ( $name === '' ) {
				continue;
			}
			$position = trim( (string) ( $row['position'] ?? '' ) );
			if ( $position === '' ) {
				$position = 'Tanpa Jabatan';
			}
			$grouped[ $position ][] = $name;
		}
		ksort( $grouped, SORT_STRING );

		$groups = [];
		foreach ( $grouped as $position => $members ) {
			sort( $members, SORT_STRING );
			$groups[] = [
				'position' => $position,
				'members'  => $members,
			];
		}

		return [
			'owner'  => $owners,
			'groups' => $groups,
		];
	}

	/**
	 * Muat data bagan dari WordPress: pemilik dari pengguna berperang
	 * `sb_owner`, karyawan dari master karyawan (hanya yang aktif).
	 *
	 * @return array{owner: string[], groups: array<int, array{position: string, members: string[]}>}
	 */
	public static function load(): array {
		$owners = [];
		if ( function_exists( 'get_users' ) ) {
			$users = get_users( [
				'role'    => Roles::ROLE_OWNER,
				'orderby' => 'display_name',
				'order'   => 'ASC',
			] );
			foreach ( (array) $users as $user ) {
				$name = is_object( $user )
					? (string) ( $user->display_name ?? '' )
					: (string) ( $user['display_name'] ?? '' );
				if ( trim( $name ) !== '' ) {
					$owners[] = $name;
				}
			}
		}
		$employees = ( new EmployeeRepository() )->list( '', 500, 0 );

		return self::build( $employees, $owners );
	}

	/**
	 * Render bagan sebagai HTML (kelas .sb-orgchart di sb-frontend.css).
	 *
	 * @param array{owner: string[], groups: array<int, array{position: string, members: string[]}>} $chart
	 */
	public static function render( array $chart ): string {
		$owners = $chart['owner'] ?? [];
		$groups = $chart['groups'] ?? [];

		ob_start();
		?>
		<div class="sb-orgchart">
			<div class="sb-orgchart-level">
				<?php if ( $owners ) : ?>
					<?php foreach ( $owners as $owner ) : ?>
						<div class="sb-orgchart-card sb-orgchart-card--owner">
							<span class="sb-orgchart-role"><?php echo esc_html( self::ROLE_LABEL ); ?></span>
							<strong class="sb-orgchart-name"><?php echo esc_html( $owner ); ?></strong>
						</div>
					<?php endforeach; ?>
				<?php else : ?>
					<div class="sb-orgchart-card sb-orgchart-card--owner">
						<span class="sb-orgchart-role"><?php echo esc_html( self::ROLE_LABEL ); ?></span>
						<strong class="sb-orgchart-name">Belum diatur</strong>
					</div>
				<?php endif; ?>
			</div>
			<?php if ( $groups ) : ?>
				<div class="sb-orgchart-connector" aria-hidden="true"></div>
				<div class="sb-orgchart-groups">
					<?php foreach ( $groups as $group ) : ?>
						<div class="sb-orgchart-group">
							<div class="sb-orgchart-group-title"><?php echo esc_html( $group['position'] ); ?></div>
							<ul class="sb-orgchart-members">
								<?php foreach ( $group['members'] as $member ) : ?>
									<li><?php echo esc_html( $member ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p class="sb-orgchart-empty">Belum ada karyawan aktif untuk ditampilkan di bagan.</p>
			<?php endif; ?>
			<p class="sb-orgchart-note">Bagan dikelompokkan per jabatan. Data atasan langsung belum tersimpan di sistem, jadi susunan di bawah Owner masih per jabatan, bukan garis atasan&ndash;bawahan.</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

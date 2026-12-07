<?php
namespace SagaraBaja\Core\Database\Migrations;

use SagaraBaja\Modules\Hr\Repositories\PositionRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_023_Positions
 *
 * Master jabatan (0.17.7, Peran & Jabatan):
 *
 *   sb_positions (baru) — daftar jabatan yang boleh dipakai di form
 *     karyawan; kolom Jabatan di form karyawan kini dropdown dari
 *     master ini, bukan teks bebas:
 *     name       nama jabatan (mis. "Driver") — unik
 *     slug       'sb_' + slug nama (mis. 'sb_driver') — unik; BUKAN
 *                slug peran, walau untuk jabatan kustom nilainya
 *                dipakai juga sebagai slug peran WP yang dibuat
 *                dari jabatan itu (lihat PositionsAdmin)
 *     role_key   slug peran WP yang ditautkan (mis. 'sb_cashier');
 *                NULL = jabatan hanya label posisi, tanpa hak login
 *     is_builtin 1 = bawaan sistem (Kasir, Marketing, Driver,
 *                Kenek) — tidak bisa diubah/dihapus dari halaman
 *                Jabatan
 *
 *   Migrasi data lama (idempoten, defensif): nilai position lama di
 *   sb_employees dinormalisasi ('Marketing & Admin' → 'Marketing',
 *   'driver' → 'Driver', dst.) dan tiap nilai yang belum ada dibuat
 *   entri jabatannya; karyawan 'Marketing & Admin' yang punya akun
 *   tertaut mendapat peran sb_admin di akun itu. Baris karyawan
 *   ditulis ulang ke nama jabatan hasil normalisasi.
 *
 * Idempoten: tabel dibuat IF NOT EXISTS; seed bawaan dicek dulu
 * per nama; tiap nilai lama dicek dulu sebelum dibuat; penulisan
 * ulang posisi karyawan hanya untuk nilai yang berubah.
 */
class Migration_023_Positions {
	private \wpdb $wpdb;
	private string $prefix;

	/** @var array<int, array{name: string, role_key: string}> Jabatan bawaan. */
	private const BUILTIN_POSITIONS = [
		[ 'name' => 'Kasir', 'role_key' => 'sb_cashier' ],
		[ 'name' => 'Marketing', 'role_key' => 'sb_marketing' ],
		[ 'name' => 'Driver', 'role_key' => 'sb_driver' ],
		[ 'name' => 'Kenek', 'role_key' => 'sb_kenek' ],
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$p}positions` (
				`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`name`       VARCHAR(100)    NOT NULL,
				`slug`       VARCHAR(100)    NOT NULL,
				`role_key`   VARCHAR(100)    DEFAULT NULL,
				`is_builtin` TINYINT(1)      NOT NULL DEFAULT 0,
				`created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				`updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (`id`),
				UNIQUE KEY `uq_positions_name` (`name`),
				UNIQUE KEY `uq_positions_slug` (`slug`)
			) {$charset};"
		);

		$repo = new PositionRepository( $this->wpdb );

		foreach ( self::BUILTIN_POSITIONS as $builtin ) {
			if ( $repo->find_by_name( $builtin['name'] ) ) {
				continue;
			}
			$repo->create( $builtin['name'], $builtin['role_key'], true );
		}

		$this->migrate_legacy_positions( $repo );
	}

	public function down(): void {
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$this->prefix}positions`" );
	}

	/**
	 * Normalisasi satu nilai jabatan lama ke nama jabatan kanonis.
	 * Metode murni (tanpa database) agar bisa dites langsung.
	 */
	public static function normalize_position( string $raw ): string {
		$clean = preg_replace( '/\s+/', ' ', trim( $raw ) );
		$clean = $clean === null ? '' : $clean;

		if ( $clean === '' ) {
			return '';
		}

		$compact = str_replace( ' ', '', strtolower( $clean ) );

		$canonical = [
			'marketing&admin' => 'Marketing',
			'marketing'       => 'Marketing',
			'kasir'           => 'Kasir',
			'driver'          => 'Driver',
			'kenek'           => 'Kenek',
			'karyawan'        => 'Karyawan',
		];

		return $canonical[ $compact ] ?? $clean;
	}

	/**
	 * Peran WP untuk satu nama jabatan kanonis, atau null bila jabatan
	 * itu hanya label posisi tanpa hak login. Metode murni.
	 */
	public static function map_position_to_role( string $normalized ): ?string {
		$map = [
			'karyawan' => 'sb_employee',
			'kasir'    => 'sb_cashier',
			'marketing' => 'sb_marketing',
			'driver'   => 'sb_driver',
			'kenek'    => 'sb_kenek',
		];

		return $map[ strtolower( trim( $normalized ) ) ] ?? null;
	}

	/**
	 * Baca DISTINCT position dari sb_employees, normalisasi tiap nilai,
	 * buat entri master yang belum ada, dan tulis ulang posisi karyawan
	 * ke nama kanonisnya.
	 */
	private function migrate_legacy_positions( PositionRepository $repo ): void {
		$employees_table = $this->wpdb->prefix . 'sb_employees';

		$raw_values = $this->wpdb->get_col( "SELECT DISTINCT position FROM `{$employees_table}`" );

		if ( ! is_array( $raw_values ) ) {
			return;
		}

		foreach ( $raw_values as $raw ) {
			$raw = (string) $raw;

			if ( trim( $raw ) === '' ) {
				continue;
			}

			$normalized = self::normalize_position( $raw );

			if ( $normalized === '' ) {
				continue;
			}

			if ( $repo->find_by_name( $normalized ) === null ) {
				$repo->create( $normalized, self::map_position_to_role( $normalized ), false );
			}

			if ( $normalized !== $raw ) {
				if ( $normalized === 'Marketing' && strtolower( str_replace( ' ', '', trim( $raw ) ) ) === 'marketing&admin' ) {
					$this->grant_admin_to_linked_accounts( $employees_table, $raw );
				}

				$this->wpdb->update(
					$employees_table,
					[ 'position' => $normalized ],
					[ 'position' => $raw ]
				);
			}
		}
	}

	/**
	 * Karyawan 'Marketing & Admin' yang punya akun tertaut mendapat
	 * peran sb_admin di akun WordPress-nya (keputusan desain 0.17.7:
	 * satu akun boleh memegang banyak peran; Ramdan/Owner sekaligus
	 * Admin dan Putri Marketing + Admin adalah contohnya). Defensif:
	 * akun atau peran yang tidak ada dilewati tanpa gagal.
	 */
	private function grant_admin_to_linked_accounts( string $employees_table, string $raw_position ): void {
		if ( ! function_exists( 'get_role' ) || ! get_role( 'sb_admin' ) ) {
			return;
		}

		$user_ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT user_id FROM `{$employees_table}` WHERE position = %s",
				$raw_position
			)
		);

		if ( ! is_array( $user_ids ) ) {
			return;
		}

		foreach ( $user_ids as $user_id ) {
			$user_id = (int) $user_id;

			if ( $user_id <= 0 || ! function_exists( 'get_user_by' ) ) {
				continue;
			}

			$user = get_user_by( 'id', $user_id );

			if ( $user && method_exists( $user, 'add_role' ) ) {
				$user->add_role( 'sb_admin' );
			}
		}
	}
}

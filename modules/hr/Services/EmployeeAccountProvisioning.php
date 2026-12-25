<?php
namespace SagaraBaja\Modules\Hr\Services;

use SagaraBaja\Core\Auth\Roles;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Pembuatan akun login sekalian saat tambah karyawan (0.17.60).
 *
 * Data karyawan dan akun login tetap dua hal terpisah (tidak semua
 * karyawan butuh login, pemberian peran hanya Owner), tetapi form
 * Tambah Karyawan wp-admin kini menawarkan jalan pintas satu kali
 * simpan: akun WordPress dibuatkan sistem dengan peran Sagara yang
 * dicentang Owner, kata sandi acak kuat ditampilkan sekali ke
 * Owner untuk diserahkan ke karyawan, dan akun langsung tertaut
 * ke karyawan baru itu. Email notifikasi TIDAK dikirim: hosting
 * menonaktifkan mail() dan pengiriman notifikasi pengguna baru
 * pernah fatal di staging.
 *
 * Kelas ini memegang logika murni (siapa boleh, validasi isian,
 * deteksi jabatan-peran tidak selaras, penanda belum tertaut)
 * agar bisa dites tanpa WordPress; pembuatan/penghapusan akun
 * nyata dibungkus fungsi WordPress yang dijaga function_exists.
 */
class EmployeeAccountProvisioning {

	/**
	 * Jabatan yang namanya sama dengan label peran Sagara.
	 * Jabatan di luar daftar ini (mis. "Karyawan") tidak pernah
	 * memicu peringatan ketidakselarasan.
	 *
	 * @return array<string,string> label jabatan => kunci peran
	 */
	public static function position_role_map(): array {
		return [
			'Owner'     => Roles::ROLE_OWNER,
			'Admin'     => Roles::ROLE_ADMIN,
			'Kasir'     => Roles::ROLE_CASHIER,
			'Marketing' => Roles::ROLE_MARKETING,
			'Gudang'    => Roles::ROLE_EMPLOYEE,
			'Keuangan'  => Roles::ROLE_EMPLOYEE,
			'Driver'    => Roles::ROLE_EMPLOYEE,
			'Kenek'     => Roles::ROLE_EMPLOYEE,
		];
	}

	/**
	 * Hanya Owner (sb_owner) dan administrator WordPress yang
	 * boleh membuatkan akun + memberi peran dari form karyawan —
	 * sejalan aturan pemberian peran hanya Owner. Admin biasa
	 * (sb_admin) tidak boleh, walau ia boleh mengelola karyawan.
	 *
	 * @param string[] $actor_roles Peran akun yang sedang login.
	 */
	public static function can_provision( array $actor_roles ): bool {
		return in_array( Roles::ROLE_OWNER, $actor_roles, true )
			|| in_array( 'administrator', $actor_roles, true );
	}

	/**
	 * Peran yang boleh diberikan aktor ini ke akun baru (audit B):
	 * sb_owner hanya oleh Owner sendiri — administrator yang
	 * membuatkan akun tidak boleh menciptakan Owner baru dengan
	 * kata sandi yang ia ketahui.
	 *
	 * @param string[] $actor_roles
	 * @param string[] $assignable
	 * @return string[]
	 */
	public static function allowed_roles_for( array $actor_roles, array $assignable ): array {
		// 0.18.10: Owner tidak pernah ditawarkan di form karyawan —
		// tautan akun sb_owner ke data karyawan ditolak repository,
		// jadi checkbox-nya hanya membuat simpan selalu gagal.
		return array_values( array_diff( $assignable, [ Roles::ROLE_OWNER ] ) );
	}

	/**
	 * Normalisasi username isian: huruf kecil, tanpa spasi tepi.
	 * Karakter di luar a-z 0-9 . _ - ditolak oleh validasi, bukan
	 * diam-diam dibuang, agar Owner tahu username yang tersimpan
	 * persis seperti yang ia ketik.
	 */
	public static function normalize_username( string $username ): string {
		return strtolower( trim( $username ) );
	}

	/**
	 * Validasi isian akun baru. Mengembalikan pesan error Bahasa
	 * Indonesia, atau null bila lolos. Keunikan username/email
	 * dicek pemanggil (butuh database) dan diteruskan sebagai
	 * bendera agar fungsi ini murni dan bisa dites.
	 *
	 * @param string[] $roles         Kunci peran yang dicentang.
	 * @param string[] $allowed_roles Kunci peran yang boleh diberikan.
	 */
	public static function validate_new_account(
		string $username,
		string $email,
		array $roles,
		array $allowed_roles,
		bool $username_taken,
		bool $email_taken,
		string $password = ''
	): ?string {
		$username = self::normalize_username( $username );
		if ( $username === '' ) {
			return 'Username akun login wajib diisi bila "Buat akun login sekalian" dicentang.';
		}
		if ( strlen( $username ) < 3 || strlen( $username ) > 60
			|| ! preg_match( '/^[a-z0-9._-]+$/', $username ) ) {
			return 'Username hanya boleh huruf kecil, angka, titik, garis bawah, dan tanda hubung (3-60 karakter).';
		}
		if ( $username_taken ) {
			return 'Username "' . $username . '" sudah dipakai akun lain. Pilih username lain.';
		}

		$email = trim( $email );
		if ( $email === '' || filter_var( $email, FILTER_VALIDATE_EMAIL ) === false ) {
			return 'Email akun login wajib diisi dengan alamat email yang valid.';
		}
		if ( $email_taken ) {
			return 'Email "' . $email . '" sudah dipakai akun lain. Pakai email lain.';
		}

		$roles = array_values( array_unique( array_map( 'strval', $roles ) ) );
		if ( $roles === [] ) {
			return 'Pilih minimal satu peran Sagara untuk akun login baru.';
		}
		foreach ( $roles as $role ) {
			if ( ! in_array( $role, $allowed_roles, true ) ) {
				return 'Peran "' . $role . '" tidak boleh diberikan dari form karyawan.';
			}
		}
		if ( $password !== '' && strlen( $password ) < 8 ) {
			return 'Kata sandi awal minimal 8 karakter, atau kosongkan agar dibuatkan acak.';
		}
		return null;
	}

	/**
	 * Peringatan ringan (tidak memblokir simpan) bila jabatan
	 * karyawan sama namanya dengan label peran Sagara tetapi akun
	 * tertautnya tidak memegang peran itu — mis. jabatan Kasir
	 * tetapi akunnya hanya Driver. Kadang disengaja, jadi cukup
	 * diingatkan sesudah simpan.
	 *
	 * @param string[] $held_roles Peran yang dipegang akun tertaut.
	 */
	public static function position_role_warning( string $position, array $held_roles ): ?string {
		$map = self::position_role_map();
		$position = trim( $position );
		if ( ! isset( $map[ $position ] ) ) {
			return null;
		}
		if ( in_array( $map[ $position ], $held_roles, true ) ) {
			return null;
		}
		return 'Perhatian: jabatan karyawan ini "' . $position
			. '", tetapi akun login tertautnya tidak memegang peran ' . $position
			. '. Aksesnya mengikuti peran akun, bukan jabatan. Bila ini disengaja, abaikan peringatan ini.';
	}

	/**
	 * Penanda "Belum tertaut akun" di daftar karyawan: hanya
	 * karyawan aktif tanpa akun login tertaut. Karyawan nonaktif
	 * tidak ditandai — ia memang tidak perlu login lagi.
	 *
	 * @param array $employee Baris karyawan (user_id, is_active).
	 */
	public static function needs_unlinked_badge( array $employee ): bool {
		return (int) ( $employee['is_active'] ?? 1 ) === 1
			&& (int) ( $employee['user_id'] ?? 0 ) <= 0;
	}

	/**
	 * Buat akun WordPress baru dengan peran Sagara terpilih dan
	 * kata sandi acak kuat. Tanpa email notifikasi (mail()
	 * hosting mati). Mengembalikan [user_id, kata_sandi] atau
	 * pesan error string bila gagal.
	 *
	 * @param string[] $roles Kunci peran (sudah tervalidasi).
	 * @return array{user_id:int,password:string}|string
	 */
	public static function create_account( string $username, string $email, string $display_name, array $roles, string $password = '' ) {
		if ( ! function_exists( 'wp_insert_user' ) || ! function_exists( 'wp_generate_password' ) ) {
			return 'Pembuatan akun login tidak tersedia di lingkungan ini.';
		}
		$roles    = array_values( $roles );
		$password = $password !== '' ? $password : wp_generate_password( 16, true, true );
		$user_id  = wp_insert_user( [
			'user_login'   => self::normalize_username( $username ),
			'user_email'   => trim( $email ),
			'user_pass'    => $password,
			'display_name' => $display_name,
			'role'         => $roles[0],
		] );
		if ( is_wp_error( $user_id ) || (int) $user_id <= 0 ) {
			$message = is_wp_error( $user_id ) ? $user_id->get_error_message() : '';
			return 'Gagal membuat akun login.' . ( $message !== '' ? ' ' . $message : '' );
		}
		$user_id = (int) $user_id;
		if ( count( $roles ) > 1 && function_exists( 'get_user_by' ) ) {
			$user = get_user_by( 'id', $user_id );
			if ( $user && method_exists( $user, 'add_role' ) ) {
				foreach ( array_slice( $roles, 1 ) as $extra_role ) {
					$user->add_role( $extra_role );
				}
			}
		}
		return [ 'user_id' => $user_id, 'password' => $password ];
	}

	/**
	 * Rollback akun yang baru dibuat bila simpan karyawan gagal
	 * sesudahnya, agar tidak ada akun yatim tanpa data karyawan.
	 */
	public static function delete_account( int $user_id ): void {
		if ( $user_id > 0 && function_exists( 'wp_delete_user' ) ) {
			wp_delete_user( $user_id );
		}
	}
}

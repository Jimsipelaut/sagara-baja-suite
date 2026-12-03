<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_018_EmployeeUserLink
 *
 * Menautkan data karyawan ke akun login WordPress (0.13.0):
 *   sb_employees.user_id — ID pengguna WP (BIGINT, NULL bila belum
 *   ditautkan), UNIQUE supaya satu akun hanya untuk satu karyawan.
 *
 * Latar: halaman Scan Absensi front-end (/scan-absensi/) mengenali
 * pegawai dari akun yang sedang login — tanpa tautan ini pegawai
 * tidak bisa dibedakan dari akunnya. Kolom email tidak dipakai
 * sebagai penaut karena sb_employees tidak punya kolom email.
 *
 * Idempoten: kolom hanya ditambah bila belum ada (instalasi lama
 * yang menjalankan migrasi dua kali tidak gagal); down() hanya
 * melepas kolom bila ada.
 */
class Migration_018_EmployeeUserLink {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'employees';

		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'user_id' )
		);
		if ( $has ) {
			return;
		}

		$this->wpdb->query(
			"ALTER TABLE `{$table}` ADD COLUMN `user_id` BIGINT UNSIGNED NULL DEFAULT NULL, ADD UNIQUE KEY `uq_employees_user_id` (`user_id`)"
		);
	}

	public function down(): void {
		$table = $this->prefix . 'employees';

		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'user_id' )
		);
		if ( ! $has ) {
			return;
		}

		$this->wpdb->query(
			"ALTER TABLE `{$table}` DROP KEY `uq_employees_user_id`, DROP COLUMN `user_id`"
		);
	}
}

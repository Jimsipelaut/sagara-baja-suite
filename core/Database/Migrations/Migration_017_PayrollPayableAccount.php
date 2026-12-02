<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_017_PayrollPayableAccount
 *
 * Menambah akun khusus Hutang Gaji ke bagan akun:
 *   2102 Hutang Gaji (liability, saldo normal kredit).
 *
 * Latar: sejak 0.8.0 jurnal penggajian saat kunci periode memakai
 * 2101 Hutang Usaha karena COA seed (Migration_008, 14 akun) belum
 * punya akun penampung gaji — tercatat sebagai batas terbuka di
 * PROGRESS §3. Akun ini menutup batas itu:
 * - Instalasi baru: Migrator menjalankan semua migrasi berurutan,
 *   jadi 2102 ikut ter-seed lewat migrasi ini (COA menjadi 15 akun).
 * - Instalasi lama: insert hanya bila code 2102 belum ada
 *   (idempoten, pola seed Migration_008) — penyesuaian manual di
 *   database tidak tertimpa.
 * - Jurnal payroll periode yang SUDAH terkunci tidak diubah; hanya
 *   periode yang dikunci setelah migrasi ini yang kredit ke 2102.
 */
class Migration_017_PayrollPayableAccount {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table_acc = $this->prefix . 'accounts';

		$exists = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table_acc}` WHERE code = %s", '2102' )
		);
		if ( $exists ) {
			return;
		}

		$this->wpdb->insert(
			$table_acc,
			[
				'code'           => '2102',
				'name'           => 'Hutang Gaji',
				'type'           => 'liability',
				'normal_balance' => 'credit',
				'parent_id'      => null,
				'is_active'      => 1,
			],
			[ '%s', '%s', '%s', '%s', '%d', '%d' ]
		);
	}

	public function down(): void {
		// Akun yang sudah dipakai baris jurnal tidak boleh hilang —
		// down() hanya menonaktifkan, tidak menghapus baris akun.
		$table_acc = $this->prefix . 'accounts';
		$this->wpdb->update(
			$table_acc,
			[ 'is_active' => 0 ],
			[ 'code' => '2102' ],
			[ '%d' ],
			[ '%s' ]
		);
	}
}

<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_027_PayrollDeductionAccounts
 *
 * Menambah tiga akun penampung potongan gaji ke bagan akun
 * (temuan audit M26, keputusan user 8 Des 2026 butir 6):
 *   2103 Hutang BPJS     (liability, saldo normal kredit) — potongan
 *     BPJS yang ditahan dari gaji karyawan sampai disetor ke BPJS.
 *   2104 Hutang PPh 21   (liability, saldo normal kredit) — potongan
 *     PPh 21 yang ditahan dari gaji karyawan sampai disetor ke negara.
 *   1105 Piutang Karyawan (asset, saldo normal debit) — kasbon yang
 *     sudah dicairkan ke karyawan; potongan kasbon di gaji mengurangi
 *     akun ini (bukan mengurangi Hutang Gaji).
 *
 * Jurnal kunci periode (PayrollService::lock) kini memecah potongan:
 *   Dr 5102 Beban Gaji (bruto)
 *   Cr 2102 Hutang Gaji (neto yang dibayar ke karyawan)
 *   Cr 2103 Hutang BPJS / Cr 2104 Hutang PPh 21 (bila ada)
 *   Cr 1105 Piutang Karyawan (potongan kasbon, bila ada)
 *   Cr 5102 Beban Gaji (potongan lain — denda/komponen kustom — yang
 *     ditahan perusahaan sehingga beban gaji bersih berkurang; bukan
 *     hutang titipan karena tidak ada pihak ketiga yang dibayar).
 * Pencairan kasbon yang disetujui (PayrollService::decideCashAdvance)
 * kini dijurnal Dr 1105 / Cr 1101 Kas, supaya piutang itu ada dulu
 * sebelum potongannya menguranginya.
 *
 * Pola sama seperti Migration_017 (akun 2102):
 * - Instalasi baru: migrasi berjalan berurutan, ketiga akun ikut
 *   ter-seed lewat migrasi ini (COA menjadi 18 akun).
 * - Instalasi lama: insert hanya bila code belum ada (idempoten) —
 *   penyesuaian manual di database tidak tertimpa.
 * - Jurnal payroll periode yang SUDAH terkunci tidak diubah; hanya
 *   periode yang dikunci setelah migrasi ini yang memakai akun baru.
 *
 * Batasan yang dicatat: kasbon yang disetujui SEBELUM migrasi ini
 * tidak punya jurnal pencairan (dulu pencairan tidak dijurnal), jadi
 * pemotongan pertamanya setelah migrasi ini mengkredit 1105 tanpa
 * debit tandingan — saldo 1105 bisa negatif sebesar sisa kasbon lama
 * itu sampai Owner mencatat jurnal pembuka manual (Dr 1105 / Cr 1101)
 * bila mau meluruskannya. Kasbon yang disetujui setelah migrasi ini
 * selalu punya jurnal pencairan, jadi saldonya benar.
 */
class Migration_027_PayrollDeductionAccounts {
	private \wpdb $wpdb;
	private string $prefix;

	/**
	 * @var array<int, array{0:string, 1:string, 2:string, 3:string}>
	 */
	private const ACCOUNTS = [
		[ '2103', 'Hutang BPJS', 'liability', 'credit' ],
		[ '2104', 'Hutang PPh 21', 'liability', 'credit' ],
		[ '1105', 'Piutang Karyawan', 'asset', 'debit' ],
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table_acc = $this->prefix . 'accounts';

		foreach ( self::ACCOUNTS as [ $code, $name, $type, $normal_balance ] ) {
			$exists = $this->wpdb->get_var(
				$this->wpdb->prepare( "SELECT id FROM `{$table_acc}` WHERE code = %s", $code )
			);
			if ( $exists ) {
				continue;
			}
			$this->wpdb->insert(
				$table_acc,
				[
					'code'           => $code,
					'name'           => $name,
					'type'           => $type,
					'normal_balance' => $normal_balance,
					'parent_id'      => null,
					'is_active'      => 1,
				],
				[ '%s', '%s', '%s', '%s', '%d', '%d' ]
			);
		}
	}

	public function down(): void {
		// Akun yang sudah dipakai baris jurnal tidak boleh hilang —
		// down() hanya menonaktifkan, tidak menghapus baris akun.
		$table_acc = $this->prefix . 'accounts';
		foreach ( self::ACCOUNTS as [ $code ] ) {
			$this->wpdb->update(
				$table_acc,
				[ 'is_active' => 0 ],
				[ 'code' => $code ],
				[ '%d' ],
				[ '%s' ]
			);
		}
	}
}

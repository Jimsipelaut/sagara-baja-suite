<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_029_StockAdjustmentAccount
 *
 * Menambah akun lawan penyesuaian stok ke bagan akun
 * (T7 audit logika 8 Des 2026):
 *   5107 Beban Selisih Stok (expense, saldo normal debit) —
 *     penyesuaian stok manual (termasuk selisih opname) kini
 *     berjurnal terhadap 1104 Persediaan Barang pada nilai HPP
 *     rata-rata bergerak: keluar Dr 5107 / Cr 1104, masuk
 *     Dr 1104 / Cr 5107. Sebelumnya adjust mengubah saldo stok
 *     tanpa jurnal, sehingga 1104 tidak pernah sama dengan
 *     valuasi stok sesudah satu penyesuaian.
 *
 * Pola sama seperti Migration_017/027:
 * - Instalasi baru: migrasi berjalan berurutan, akun ikut ter-seed
 *   lewat migrasi ini (COA menjadi 19 akun).
 * - Instalasi lama: insert hanya bila code belum ada (idempoten) —
 *   penyesuaian manual di database tidak tertimpa.
 * - Penyesuaian stok yang sudah tercatat sebelum migrasi ini
 *   TIDAK dijurnal mundur; hanya penyesuaian sesudahnya yang
 *   berjurnal. Selisih lama antara 1104 dan valuasi stok tetap
 *   ada sampai Owner meluruskannya lewat penyesuaian berjurnal
 *   berikutnya atau jurnal pembuka manual.
 */
class Migration_029_StockAdjustmentAccount {
	private \wpdb $wpdb;
	private string $prefix;

	/**
	 * @var array<int, array{0:string, 1:string, 2:string, 3:string}>
	 */
	private const ACCOUNTS = [
		[ '5107', 'Beban Selisih Stok', 'expense', 'debit' ],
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

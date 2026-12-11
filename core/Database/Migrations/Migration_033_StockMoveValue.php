<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_033_StockMoveValue
 *
 * 0.17.21 (kelompok RENDAH audit logika 8 Des 2026): kartu stok
 * membawa nilai.
 *
 * sb_stock_moves.value_change (BIGINT NULL) — nilai Rupiah mutasi
 * ini (bertanda: masuk positif, keluar negatif), dihitung
 * StockService dari harga pokok yang berlaku (nilai bersih
 * penerimaan untuk GR, rata-rata bergerak untuk keluar/adjust).
 * sb_stock_moves.balance_value_after (BIGINT NULL) — saldo nilai
 * berjalan per produk+gudang sesudah mutasi ini, sehingga
 * valuasi persediaan bisa direkonsiliasi dari kartu stok dan
 * dibandingkan dengan akun 1104 Persediaan.
 *
 * Baris lama dibiarkan NULL (nilai historisnya tidak ditebak);
 * mutasi pertama sesudah migrasi menyemai saldo nilai dari saldo
 * qty sebelum mutasi × harga pokok berlaku. Tampilan kartu
 * menunjukkan '—' untuk baris lama.
 *
 * Idempoten: kolom hanya ditambah bila belum ada.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.21, nonaktifkan lalu aktifkan lagi
 * plugin sekali.
 */
class Migration_033_StockMoveValue {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'stock_moves';

		foreach ( [ 'value_change', 'balance_value_after' ] as $column ) {
			$has = $this->wpdb->get_var(
				$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
			);
			if ( ! $has ) {
				$this->wpdb->query(
					"ALTER TABLE `{$table}` ADD COLUMN `{$column}` BIGINT NULL DEFAULT NULL"
				);
			}
		}
	}

	public function down(): void {
		$table = $this->prefix . 'stock_moves';

		foreach ( [ 'value_change', 'balance_value_after' ] as $column ) {
			$has = $this->wpdb->get_var(
				$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
			);
			if ( $has ) {
				$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
			}
		}
	}
}

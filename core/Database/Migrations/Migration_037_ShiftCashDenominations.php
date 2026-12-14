<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_037_ShiftCashDenominations
 *
 * 0.17.43 (keputusan user 14 Des 2026: hitung pecahan + kas awal
 * tetap):
 *
 * - sb_cashier_shifts.opening_denominations (TEXT NULL) — rincian
 *   pecahan uang di laci saat shift DIBUKA, JSON objek
 *   {pecahan: jumlah lembar/keping}, mis. {"100000":15,"50000":10}.
 * - sb_cashier_shifts.closing_denominations (TEXT NULL) — rincian
 *   yang sama saat shift DITUTUP.
 *
 * NULL = shift lama / kasir tidak mengisi rincian; total kas tetap
 * di opening_cash/closing_cash seperti sebelumnya, data lama tetap
 * terbaca.
 *
 * 0.17.44: hitung pecahan DIBATALKAN user 14 Des 2026 sesudah
 * melihat tampilannya ("cukup jumlah total") — form buka/tutup
 * shift kembali satu kolom total. Kolom ini dibiarkan ada (tidak
 * ada migrasi destruktif) tapi tidak lagi diisi kode mana pun;
 * instalasi yang belum menjalankan migrasi ini tetap aman.
 *
 * Idempoten: kolom hanya ditambah bila belum ada (SHOW COLUMNS).
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.43, nonaktifkan lalu aktifkan lagi
 * plugin sekali.
 */
class Migration_037_ShiftCashDenominations {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$this->add_column_if_missing( 'cashier_shifts', 'opening_denominations', 'TEXT NULL DEFAULT NULL' );
		$this->add_column_if_missing( 'cashier_shifts', 'closing_denominations', 'TEXT NULL DEFAULT NULL' );
	}

	public function down(): void {
		$this->drop_column_if_exists( 'cashier_shifts', 'opening_denominations' );
		$this->drop_column_if_exists( 'cashier_shifts', 'closing_denominations' );
	}

	private function add_column_if_missing( string $table_suffix, string $column, string $definition ): void {
		$table = $this->prefix . $table_suffix;
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}"
			);
		}
	}

	private function drop_column_if_exists( string $table_suffix, string $column ): void {
		$table = $this->prefix . $table_suffix;
		$has   = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		if ( $has ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
		}
	}
}

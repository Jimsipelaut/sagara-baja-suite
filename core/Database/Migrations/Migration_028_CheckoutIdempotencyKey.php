<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_028_CheckoutIdempotencyKey
 *
 * 0.17.15 (K5 audit logika 8 Des 2026): kunci idempotensi level
 * CHECKOUT di dokumen penjualan:
 *   sb_sales.checkout_idempotency_key — satu token per transaksi/
 *   keranjang, dibuat klien (POS) dan dipakai ulang pada setiap
 *   percobaan kirim untuk transaksi yang sama.
 *
 * Sebelumnya kunci C-13 hanya ada di level pembayaran
 * (sb_payments.idempotency_key, Migration_006) dan klien membuat
 * token BARU per percobaan — retry checkout sesudah error jaringan
 * (server sudah commit, respons hilang, kasir klik lagi) membuat
 * dokumen penjualan kedua lengkap dengan stok, jurnal, dan
 * pembayaran dobel.
 *
 * Desain sama seperti Migration_006: maks. 64 karakter
 * [A-Za-z0-9_-], NULL berarti "tanpa kunci" (pemanggil lama) dan
 * baris tanpa kunci tidak pernah dianggap duplikat. UNIQUE KEY
 * adalah pengaman terakhir di database untuk dua pengiriman
 * bersamaan dengan kunci yang sama; SaleService memeriksa kunci
 * yang sudah tercatat dan mengembalikan dokumen asal alih-alih
 * membuat yang baru.
 *
 * Idempoten dan aman diulang: kolom dan index hanya ditambah bila
 * belum ada.
 */
class Migration_028_CheckoutIdempotencyKey {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'sales';

		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$table}` LIKE 'checkout_idempotency_key'"
		);
		if ( empty( $has_column ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `checkout_idempotency_key` VARCHAR(64) DEFAULT NULL"
			);
		}

		$has_index = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SHOW INDEX FROM `{$table}` WHERE Key_name = %s",
				'uq_sales_checkout_idem'
			)
		);
		if ( empty( $has_index ) ) {
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD UNIQUE KEY `uq_sales_checkout_idem` (`checkout_idempotency_key`)"
			);
		}
	}

	public function down(): void {
		$table = $this->prefix . 'sales';

		$has_index = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SHOW INDEX FROM `{$table}` WHERE Key_name = %s",
				'uq_sales_checkout_idem'
			)
		);
		if ( ! empty( $has_index ) ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `uq_sales_checkout_idem`" );
		}

		$has_column = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$table}` LIKE 'checkout_idempotency_key'"
		);
		if ( ! empty( $has_column ) ) {
			$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `checkout_idempotency_key`" );
		}
	}
}

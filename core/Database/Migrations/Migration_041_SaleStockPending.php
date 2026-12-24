<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_041_SaleStockPending
 *
 * 0.17.89 (keputusan user 24 Des 2026): Marketing membuat nota/
 * invoice, dokumen masuk antrean kasir, stok keluar + surat jalan
 * terbit SESUDAH kasir menerima uang lunas, lalu kasir mencetak.
 * Satu POS, beda tombol per peran — bukan dua kali kerja.
 *
 * - sb_sales.stock_pending TINYINT(1) NOT NULL DEFAULT 0:
 *   1 = nota/invoice sudah terbit (antrean kasir) tetapi barang
 *   BELUM keluar stok; 0 = stok sudah keluar (atau dokumen lama/
 *   draf). Default 0 membuat dokumen lama yang stoknya sudah
 *   terpotong saat terbit tetap benar tanpa backfill.
 * - sb_sales.auto_delivery_note TINYINT(1) NOT NULL DEFAULT 0:
 *   1 = surat jalan otomatis diterbitkan saat stok keluar
 *   (penjualan Marketing), supir kosong ditulis tangan.
 *
 * Idempoten. Migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update nonaktifkan lalu aktifkan lagi sekali.
 */
class Migration_041_SaleStockPending {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'sales';
		foreach ( [
			'stock_pending'      => 'TINYINT(1) NOT NULL DEFAULT 0',
			'auto_delivery_note' => 'TINYINT(1) NOT NULL DEFAULT 0',
		] as $col => $def ) {
			$has = $this->wpdb->get_var(
				$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $col )
			);
			if ( ! $has ) {
				$this->wpdb->query(
					"ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}"
				);
			}
		}
	}

	public function down(): void {
		$table = $this->prefix . 'sales';
		foreach ( [ 'stock_pending', 'auto_delivery_note' ] as $col ) {
			$has = $this->wpdb->get_var(
				$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $col )
			);
			if ( $has ) {
				$this->wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$col}`" );
			}
		}
	}
}

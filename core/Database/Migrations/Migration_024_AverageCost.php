<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_024_AverageCost
 *
 * Costing rata-rata bergerak + jurnal HPP (0.17.11 Gelombang 2,
 * keputusan audit 8 Des 2026 butir 2 / temuan S3, S4, C-07):
 *
 *   sb_products
 *     avg_cost           DECIMAL(19,4) NULL — harga pokok rata-rata
 *       bergerak per satuan dasar; diperbarui tiap penerimaan barang
 *       dari nilai BERSIH penerimaan (lihat
 *       ProductRepository::applyReceiptCost). NULL = produk belum
 *       pernah ada penerimaan barang.
 *     last_purchase_cost DECIMAL(19,4) NULL — harga beli bersih
 *       terakhir per satuan dasar (nilai baris penerimaan terbaru);
 *       cadangan bila avg_cost belum ada.
 *     Kolom lama `cost_price` TIDAK disentuh — itu harga pokok
 *     master yang diisi manual di form produk, bukan hasil hitungan.
 *
 *   sb_goods_receipt_items
 *     net_amount BIGINT NULL — nilai bersih baris penerimaan
 *       (setelah diskon baris + bagian diskon header PO); dipakai
 *       jurnal penerimaan dan batas bayar hutang. NULL = baris lama
 *       sebelum 0.17.11 — untuk baris itu nilai terima dihitung
 *       proporsional dari grand_total (lihat
 *       PurchaseOrderService::getReceivedNetValue), bukan 0, supaya
 *       PO lama yang sudah diterima tetap bisa dibayar.
 *
 * Idempoten: tiap kolom ditambah hanya bila belum ada (pola
 * Migration_013). Tidak ada backfill: avg_cost terbentuk di
 * penerimaan pertama sesudah migrasi; net_amount baris lama
 * dibiarkan NULL dan ditangani jalur fallback di service.
 */
class Migration_024_AverageCost {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$this->add_column_if_missing( 'products', 'avg_cost', "ADD COLUMN `avg_cost` DECIMAL(19,4) DEFAULT NULL COMMENT 'Harga pokok rata-rata bergerak per satuan dasar (0.17.11 Gel.2)'" );
		$this->add_column_if_missing( 'products', 'last_purchase_cost', "ADD COLUMN `last_purchase_cost` DECIMAL(19,4) DEFAULT NULL COMMENT 'Harga beli bersih terakhir per satuan dasar (0.17.11 Gel.2)'" );
		$this->add_column_if_missing( 'goods_receipt_items', 'net_amount', "ADD COLUMN `net_amount` BIGINT DEFAULT NULL COMMENT 'Nilai bersih baris penerimaan setelah diskon (0.17.11 Gel.2); NULL = baris lama'" );
	}

	public function down(): void {
		$this->drop_column_if_exists( 'products', 'avg_cost' );
		$this->drop_column_if_exists( 'products', 'last_purchase_cost' );
		$this->drop_column_if_exists( 'goods_receipt_items', 'net_amount' );
	}

	private function drop_column_if_exists( string $table, string $column ): void {
		$found = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$this->prefix}{$table}` LIKE '{$column}'"
		);
		if ( ! empty( $found ) ) {
			$this->wpdb->query( "ALTER TABLE `{$this->prefix}{$table}` DROP COLUMN `{$column}`" );
		}
	}

	private function add_column_if_missing( string $table, string $column, string $definition ): void {
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
				$this->prefix . $table,
				$column
			)
		);
		if ( (int) $found === 0 ) {
			$this->wpdb->query( "ALTER TABLE `{$this->prefix}{$table}` {$definition}" );
		}
	}
}

<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_025_SaleReturns
 *
 * Retur penjualan / nota kredit (0.17.11 Gelombang 3, temuan audit
 * S10, keputusan user 8 Des 2026 butir 5):
 *
 *   sb_sale_returns
 *     Dokumen retur atas satu penjualan yang sudah terbit/lunas.
 *     Nomor sendiri via sequence 'sale_return' (RT-SB/).
 *     State machine: 'selesai' → 'batal' saja. Retur dicatat saat
 *     barang fisik SUDAH diterima dan kondisinya SUDAH dicek — tidak
 *     ada status draft (lihat SaleReturnService).
 *     total_amount            nilai retur (Rp, proporsional per baris)
 *     refund_receivable_amount bagian yang mengurangi piutang
 *     refund_cash_amount      bagian yang dikembalikan tunai/transfer
 *     cogs_amount             HPP yang dibalik (hanya item kondisi baik)
 *     refund_method           'tunai' | 'transfer' — dipakai hanya
 *                             bila ada bagian refund tunai/transfer.
 *     idempotency_key         kunci sekali-kirim (pola C-13, lihat
 *                             SaleService::addPayment); NULL = tanpa kunci.
 *
 *   sb_sale_return_items
 *     Satu baris per item penjualan yang diretur (mengacu ke
 *     sb_sale_items, bukan ke produk saja — supaya harga/diskon
 *     baris asal bisa dipakai proporsional dan retur kumulatif per
 *     baris bisa dicek).
 *     condition               'baik' | 'rusak'. Hanya 'baik' yang
 *                             kembali ke stok jual; 'rusak' tercatat
 *                             tapi tidak menambah stok.
 *
 *   sb_sales.status
 *     ENUM ditambah 'diretur': penjualan yang SEMUA barangnya sudah
 *     kembali (retur penuh). Penjualan yang diretur sebagian tetap
 *     'terbit'/'lunas' dengan grand_total & paid_amount yang sudah
 *     disesuaikan (lihat SaleReturnService::create).
 *
 * Idempoten: tabel dibuat hanya bila belum ada; sequence di-seed hanya
 * bila doc_type belum ada; status ENUM diubah hanya bila 'diretur'
 * belum ada di daftar nilai ENUM.
 */
class Migration_025_SaleReturns {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}sale_returns` (
			`id`                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`doc_number`               VARCHAR(30)     NOT NULL,
			`sale_id`                  BIGINT UNSIGNED NOT NULL,
			`return_date`              DATE            NOT NULL,
			`status`                   ENUM('selesai','batal') NOT NULL DEFAULT 'selesai',
			`refund_method`            ENUM('tunai','transfer') NOT NULL DEFAULT 'tunai',
			`total_amount`             BIGINT          NOT NULL DEFAULT 0,
			`refund_receivable_amount` BIGINT          NOT NULL DEFAULT 0,
			`refund_cash_amount`       BIGINT          NOT NULL DEFAULT 0,
			`cogs_amount`              BIGINT          NOT NULL DEFAULT 0,
			`reason`                   TEXT            DEFAULT NULL,
			`notes`                    TEXT            DEFAULT NULL,
			`void_reason`              TEXT            DEFAULT NULL,
			`idempotency_key`          VARCHAR(64)     DEFAULT NULL,
			`created_by`               BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`created_at`               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_sale_returns_doc_number` (`doc_number`),
			UNIQUE KEY `uq_sale_returns_idem` (`idempotency_key`),
			KEY `idx_sale_returns_sale` (`sale_id`),
			KEY `idx_sale_returns_date` (`return_date`),
			KEY `idx_sale_returns_status` (`status`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}sale_return_items` (
			`id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`return_id`       BIGINT UNSIGNED NOT NULL,
			`sale_item_id`    BIGINT UNSIGNED NOT NULL,
			`product_id`      BIGINT UNSIGNED NOT NULL,
			`unit_id`         BIGINT UNSIGNED NOT NULL,
			`qty`             DECIMAL(15,4)   NOT NULL,
			`condition`       ENUM('baik','rusak') NOT NULL DEFAULT 'baik',
			`unit_price`      BIGINT          NOT NULL,
			`discount_amount` BIGINT          NOT NULL DEFAULT 0,
			`line_total`      BIGINT          NOT NULL,
			PRIMARY KEY (`id`),
			KEY `idx_sale_return_items_return` (`return_id`),
			KEY `idx_sale_return_items_sale_item` (`sale_item_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		// Sequence penomoran nota retur (RT-SB/), bila belum ada.
		$table_seq = $this->prefix . 'document_sequences';
		$exists = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table_seq}` WHERE doc_type = %s", 'sale_return' )
		);
		if ( ! $exists ) {
			$this->wpdb->insert(
				$table_seq,
				[
					'doc_type'       => 'sale_return',
					'prefix'         => 'RT-SB/',
					'current_number' => 0,
					'pad_length'     => 5,
					'reset_period'   => 'yearly',
					'last_period'    => null,
					'updated_at'     => current_time( 'mysql', true ),
				],
				[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
			);
		}

		// Status 'diretur' di sb_sales, bila belum ada.
		$columns = $this->wpdb->get_results(
			"SHOW COLUMNS FROM `{$p}sales` LIKE 'status'"
		);
		$type = '';
		if ( ! empty( $columns ) ) {
			$first = is_array( $columns[0] ) ? $columns[0] : (array) $columns[0];
			$type  = (string) ( $first['Type'] ?? '' );
		}
		if ( $type === '' || stripos( $type, "'diretur'" ) === false ) {
			$this->wpdb->query(
				"ALTER TABLE `{$p}sales` MODIFY `status` ENUM('draft','terbit','lunas','batal','diretur') NOT NULL DEFAULT 'draft'"
			);
		}
	}

	public function down(): void {
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}sale_return_items`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}sale_returns`" );
		$this->wpdb->delete(
			$this->prefix . 'document_sequences',
			[ 'doc_type' => 'sale_return' ]
		);
		$this->wpdb->query(
			"ALTER TABLE `{$p}sales` MODIFY `status` ENUM('draft','terbit','lunas','batal') NOT NULL DEFAULT 'draft'"
		);
	}
}

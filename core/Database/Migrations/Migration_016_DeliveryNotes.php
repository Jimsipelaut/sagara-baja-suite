<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_016_DeliveryNotes
 *
 * Membuat tabel surat jalan (Sprint 2, permintaan Owner 2026-11-30):
 *   sb_delivery_notes — satu baris per surat jalan yang diterbitkan
 *   atas satu penjualan.
 *
 * Desain:
 * - Surat jalan hanya terbit atas penjualan yang SUDAH diterbitkan
 *   (status 'terbit'/'lunas' di sb_sales) — penegakan di
 *   DeliveryNoteService, bukan di skema.
 * - Satu penjualan punya MAKSIMAL satu surat jalan aktif (status
 *   'issued') pada satu waktu. Pembatalan memakai status 'void' +
 *   alasan (baris tidak pernah dihapus, pola void SaleService), dan
 *   setelah void penjualan boleh punya surat jalan baru.
 * - Nomor dokumen memakai sequence sendiri 'delivery_note' (SJ-SB/),
 *   tidak berbagi dengan invoice/nota (SOUL 4.4, pola Migration_005).
 * - Kendaraan + driver dicatat saat pembuatan (mengikuti contoh surat
 *   jalan lapangan: kotak No. Kendaraan + nama driver).
 * - Surat jalan TIDAK menggerakkan stok dan TIDAK membuat jurnal —
 *   stok sudah terpotong saat penjualan diterbitkan.
 */
class Migration_016_DeliveryNotes {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}delivery_notes` (
			`id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`doc_number`   VARCHAR(30)     NOT NULL,
			`sale_id`      BIGINT UNSIGNED NOT NULL,
			`issued_at`    DATETIME        NOT NULL,
			`vehicle_no`   VARCHAR(30)     DEFAULT NULL,
			`driver_name`  VARCHAR(100)    DEFAULT NULL,
			`notes`        TEXT            DEFAULT NULL,
			`status`       ENUM('issued','void') NOT NULL DEFAULT 'issued',
			`void_reason`  VARCHAR(255)    DEFAULT NULL,
			`voided_by`    BIGINT UNSIGNED DEFAULT NULL,
			`voided_at`    DATETIME        DEFAULT NULL,
			`created_by`   BIGINT UNSIGNED NOT NULL,
			`created_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			`updated_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_delivery_notes_number` (`doc_number`),
			KEY `idx_delivery_notes_sale` (`sale_id`),
			KEY `idx_delivery_notes_status` (`status`)
		) {$charset};";

		$this->wpdb->query( $sql );

		// Seed sequence penomoran surat jalan (SJ-SB/), jika belum ada.
		$table_seq = $this->prefix . 'document_sequences';
		$exists = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table_seq}` WHERE doc_type = %s", 'delivery_note' )
		);
		if ( ! $exists ) {
			$this->wpdb->insert(
				$table_seq,
				[
					'doc_type'       => 'delivery_note',
					'prefix'         => 'SJ-SB/',
					'current_number' => 0,
					'pad_length'     => 5,
					'reset_period'   => 'yearly',
					'last_period'    => null,
					'updated_at'     => current_time( 'mysql', true ),
				],
				[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
			);
		}
	}

	public function down(): void {
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}delivery_notes`" );
	}
}

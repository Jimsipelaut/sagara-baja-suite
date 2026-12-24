<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_043_PaymentReceipt
 *
 * 0.17.91 (dinomori ulang dari 041 — 041 dipakai migrasi
 * stok-antrean Itachi; keputusan user 25 Des 2026 — meja kasir baru):
 * bukti terima uang adalah dokumen resmi bernomor, bukan struk.
 *
 * - sb_payments.receipt_number: nomor bukti bayar (BB-SB/<tahun>/NNNNN)
 *   yang diterbitkan kasir tepat saat satu pembayaran melunasi
 *   penjualan. Pembayaran kasbon dan pembayaran sebagian tidak
 *   mendapat nomor bukti (bukan uang masuk / bukan pelunasan).
 * - Sequence 'bukti_bayar' di sb_document_sequences (prefix BB-SB/).
 *
 * Idempoten. Migrasi hanya berjalan saat plugin di-AKTIFKAN.
 */
class Migration_043_PaymentReceipt {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$payments = $this->prefix . 'payments';
		$has      = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$payments}` LIKE %s", 'receipt_number' )
		);
		if ( ! $has ) {
			$this->wpdb->query(
				"ALTER TABLE `{$payments}` ADD COLUMN `receipt_number` VARCHAR(30) NULL DEFAULT NULL"
			);
		}

		$table_seq = $this->prefix . 'document_sequences';
		$exists    = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table_seq}` WHERE doc_type = %s", 'bukti_bayar' )
		);
		if ( ! $exists ) {
			$this->wpdb->insert(
				$table_seq,
				[
					'doc_type'       => 'bukti_bayar',
					'prefix'         => 'BB-SB/',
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
		$this->wpdb->query(
			"ALTER TABLE `{$this->prefix}payments` DROP COLUMN `receipt_number`"
		);
	}
}

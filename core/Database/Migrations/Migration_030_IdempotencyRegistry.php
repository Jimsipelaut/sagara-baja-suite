<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_030_IdempotencyRegistry
 *
 * 0.17.18 (kelompok SEDANG audit logika 8 Des 2026):
 *
 * 1. Tabel sb_idempotency_keys — registry kunci idempotensi generik
 *    untuk submit yang tidak punya kolom kunci di tabel dokumennya:
 *    penerimaan barang (GR), transfer stok, penyesuaian stok,
 *    pembuatan PO, dan biaya operasional. Submit dobel (klik ganda/
 *    retry/no-JS resubmit) dengan token form yang sama mengembalikan
 *    hasil asal, bukan menggandakan dokumen/stok/hutang/jurnal.
 *    UNIQUE KEY (scope, idem_key) adalah pengaman terakhir di
 *    database untuk dua pengiriman bersamaan.
 *
 * 2. Sequence dokumen 'manual_expense' dan 'payable_payment' untuk
 *    alokasi ref_id jurnal manual. Sebelumnya ExpenseService (dan
 *    PayablePaymentService) memakai MAX(ref_id)+1 tanpa kunci:
 *    dua biaya bersamaan bisa mengalokasikan ref_id yang sama,
 *    lalu JournalService::post() mengembalikan jurnal yang pertama
 *    sebagai "sudah ada" — biaya kedua hilang diam-diam sementara
 *    UI bilang sukses. Sequence dialokasikan NumberingService
 *    dengan row lock FOR UPDATE (pola nomor dokumen lain), dan
 *    current_number di-seed dari MAX(ref_id) yang sudah ada supaya
 *    ref_id baru tidak menabrak jurnal lama.
 *
 * Idempoten dan aman diulang: tabel dibuat bila belum ada, sequence
 * hanya disisipkan bila belum terdaftar.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN — sesudah
 * update ke 0.17.18, nonaktifkan lalu aktifkan lagi plugin sekali.
 */
class Migration_030_IdempotencyRegistry {
	private \wpdb $wpdb;
	private string $prefix;

	/** Sequence ref_id jurnal manual: doc_type => [prefix, ref_type]. */
	private const SEQUENCES = [
		'manual_expense'  => [ 'EXP-', 'manual_expense' ],
		'payable_payment' => [ 'PAY-', 'payable_payment' ],
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'idempotency_keys';
		$charset_collate = method_exists( $this->wpdb, 'get_charset_collate' )
			? $this->wpdb->get_charset_collate()
			: '';

		// dbDelta tidak dipakai: CREATE TABLE IF NOT EXISTS cukup dan
		// kegagalannya terlihat oleh Migrator (T10: query gagal =
		// migrasi gagal keras, tidak dicatat sukses).
		$this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$table}` (
				`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`scope` VARCHAR(100) NOT NULL,
				`idem_key` VARCHAR(64) NOT NULL,
				`result_id` BIGINT UNSIGNED NULL,
				`actor_user_id` BIGINT UNSIGNED NULL,
				`created_at` DATETIME NOT NULL,
				`updated_at` DATETIME NOT NULL,
				PRIMARY KEY (`id`),
				UNIQUE KEY `uq_idem_scope_key` (`scope`, `idem_key`)
			) {$charset_collate}"
		);

		$table_seq     = $this->prefix . 'document_sequences';
		$table_journal = $this->prefix . 'journals';
		foreach ( self::SEQUENCES as $doc_type => [ $prefix, $ref_type ] ) {
			$exists = $this->wpdb->get_var(
				$this->wpdb->prepare( "SELECT id FROM `{$table_seq}` WHERE doc_type = %s", $doc_type )
			);
			if ( $exists ) {
				continue;
			}
			// Seed dari ref_id terbesar yang sudah terpakai agar
			// alokasi berikutnya tidak menabrak jurnal lama.
			$max = $this->wpdb->get_var(
				$this->wpdb->prepare(
					"SELECT COALESCE(MAX(ref_id), 0) FROM `{$table_journal}` WHERE ref_type = %s",
					$ref_type
				)
			);
			$this->wpdb->insert(
				$table_seq,
				[
					'doc_type'       => $doc_type,
					'prefix'         => $prefix,
					'current_number' => $max !== null ? (int) $max : 0,
					'pad_length'     => 5,
					'reset_period'   => 'never',
					'last_period'    => null,
					'updated_at'     => current_time( 'mysql', true ),
				],
				[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
			);
		}
	}

	public function down(): void {
		// Tabel klaim dan sequence tidak dihapus: menghapusnya akan
		// membuka lagi celah submit dobel dan tabrakan ref_id untuk
		// data yang sudah tercatat. down() sengaja no-op.
	}
}

<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_008_Accounting
 *
 * Fondasi akuntansi double-entry (Slice A):
 *   sb_accounts      — bagan akun (chart of accounts), kode 4 digit.
 *   sb_journals      — header jurnal; satu jurnal per dokumen sumber,
 *                      dijamin oleh UNIQUE KEY (ref_type, ref_id).
 *   sb_journal_lines — baris jurnal (debit/kredit, integer Rupiah).
 *
 * Desain:
 * - Semua nilai uang: integer Rupiah (BIGINT). Tidak ada float untuk uang.
 * - Nomor jurnal memakai sequence baru 'journal' (JUR-SB/), urutan sendiri
 *   — tidak berbagi dengan dokumen operasional lain (SOUL 4.4).
 * - Seed bagan akun hanya bila code belum ada, supaya penyesuaian manual
 *   di database tidak tertimpa saat migrasi berjalan ulang.
 * - Jurnal pembalik (reversal) menunjuk jurnal asal lewat reversal_of dan
 *   memakai ref_type 'reversal' dengan ref_id = id jurnal asal.
 */
class Migration_008_Accounting {
	private \wpdb $wpdb;
	private string $prefix;

	/**
	 * Bagan akun awal: [code, name, type, normal_balance].
	 *
	 * @var array<int, array{0:string, 1:string, 2:string, 3:string}>
	 */
	private const CHART_OF_ACCOUNTS = [
		[ '1101', 'Kas', 'asset', 'debit' ],
		[ '1102', 'Bank', 'asset', 'debit' ],
		[ '1103', 'Piutang Usaha', 'asset', 'debit' ],
		[ '1104', 'Persediaan Barang', 'asset', 'debit' ],
		[ '2101', 'Hutang Usaha', 'liability', 'credit' ],
		[ '3101', 'Modal Owner', 'equity', 'credit' ],
		[ '3102', 'Laba Ditahan', 'equity', 'credit' ],
		[ '4101', 'Penjualan', 'revenue', 'credit' ],
		[ '5101', 'Harga Pokok Penjualan', 'expense', 'debit' ],
		[ '5102', 'Beban Gaji', 'expense', 'debit' ],
		[ '5103', 'Beban Operasional', 'expense', 'debit' ],
		[ '5104', 'Beban Sewa', 'expense', 'debit' ],
		[ '5105', 'Beban Transportasi', 'expense', 'debit' ],
		[ '5106', 'Beban Listrik, Air & Telepon', 'expense', 'debit' ],
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}accounts` (
			`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`code`           VARCHAR(10)     NOT NULL,
			`name`           VARCHAR(100)    NOT NULL,
			`type`           ENUM('asset','liability','equity','revenue','expense') NOT NULL,
			`normal_balance` ENUM('debit','credit') NOT NULL,
			`parent_id`      BIGINT UNSIGNED DEFAULT NULL,
			`is_active`      TINYINT(1)      NOT NULL DEFAULT 1,
			`created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_accounts_code` (`code`),
			KEY `idx_accounts_parent` (`parent_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}journals` (
			`id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`journal_no`  VARCHAR(30)     NOT NULL,
			`journal_date` DATE           NOT NULL,
			`ref_type`    VARCHAR(50)     NOT NULL,
			`ref_id`      BIGINT UNSIGNED NOT NULL,
			`description` VARCHAR(255)    DEFAULT NULL,
			`reversal_of` BIGINT UNSIGNED DEFAULT NULL,
			`created_by`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_journals_no` (`journal_no`),
			UNIQUE KEY `uq_journals_ref` (`ref_type`, `ref_id`),
			KEY `idx_journals_date` (`journal_date`),
			KEY `idx_journals_reversal_of` (`reversal_of`)
		) {$charset};";
		$this->wpdb->query( $sql );

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}journal_lines` (
			`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`journal_id` BIGINT UNSIGNED NOT NULL,
			`account_id` BIGINT UNSIGNED NOT NULL,
			`debit`      BIGINT          NOT NULL DEFAULT 0,
			`credit`     BIGINT          NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `idx_journal_lines_journal` (`journal_id`),
			KEY `idx_journal_lines_account` (`account_id`)
		) {$charset};";
		$this->wpdb->query( $sql );

		// Seed sequence penomoran jurnal (JUR-SB/), jika belum ada.
		$table_seq = $this->prefix . 'document_sequences';
		$exists = $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT id FROM `{$table_seq}` WHERE doc_type = %s", 'journal' )
		);
		if ( ! $exists ) {
			$this->wpdb->insert(
				$table_seq,
				[
					'doc_type'       => 'journal',
					'prefix'         => 'JUR-SB/',
					'current_number' => 0,
					'pad_length'     => 5,
					'reset_period'   => 'yearly',
					'last_period'    => null,
					'updated_at'     => current_time( 'mysql', true ),
				],
				[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
			);
		}

		// Seed bagan akun — hanya bila code belum ada.
		$table_acc = $this->prefix . 'accounts';
		foreach ( self::CHART_OF_ACCOUNTS as [ $code, $name, $type, $normal_balance ] ) {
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
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}journal_lines`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}journals`" );
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}accounts`" );
	}
}

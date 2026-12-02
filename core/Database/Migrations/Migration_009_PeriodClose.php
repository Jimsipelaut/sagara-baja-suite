<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_009_PeriodClose
 *
 * Penutupan periode akuntansi (Slice C):
 *   sb_period_closes — satu baris per penutupan periode. period_end adalah
 *                      tanggal terakhir periode yang ditutup; UNIQUE KEY
 *                      mencegah tanggal yang sama ditutup dua kali.
 *                      closing_journal_id menunjuk jurnal penutup
 *                      (ref_type 'period_close') yang memindahkan saldo
 *                      akun revenue/expense periode itu ke Laba Ditahan —
 *                      NULL bila periode tidak punya aktivitas sama sekali.
 *
 * Desain:
 * - Penutupan selalu maju: PeriodService menolak period_end yang tidak
 *   lebih besar dari penutupan terbesar yang sudah ada.
 * - JournalService membaca MAX(period_end) dari tabel ini untuk mengunci
 *   pembuatan jurnal bertanggal <= tanggal tutup terakhir.
 */
class Migration_009_PeriodClose {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$sql = "CREATE TABLE IF NOT EXISTS `{$p}period_closes` (
			`id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`period_end`         DATE            NOT NULL,
			`closing_journal_id` BIGINT UNSIGNED DEFAULT NULL,
			`closed_by`          BIGINT UNSIGNED NOT NULL,
			`closed_at`          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uq_period_closes_end` (`period_end`)
		) {$charset};";
		$this->wpdb->query( $sql );
	}

	public function down(): void {
		$p = $this->prefix;
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$p}period_closes`" );
	}
}

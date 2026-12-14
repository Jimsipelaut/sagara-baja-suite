<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_036_UniqueAndIndexes;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\Decimal;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;

/**
 * AuditSedangTema8Test — SEDANG Tema 8 database/kinerja audit
 * menyeluruh Naufal (0.17.36):
 * - unique barcode/konversi/opname/surat jalan + index komposit
 *   lewat Migration_036, duplikat lama gagal keras (tidak senyap,
 *   tidak menghapus data);
 * - laporan keuangan agregasi GROUP BY di SQL;
 * - dump SQL basi terhapus dari repo;
 * - uang/qty DECIMAL dihitung integer berskala (Decimal).
 * FK/CHECK menyeluruh + normalisasi timestamp ditahan dengan
 * alasan di PROGRESS.
 */
class AuditSedangTema8Test {

	public function run(): void {
		$this->test_migrasi_036_unique_dan_index();
		$this->test_migrasi_036_duplikat_gagal_keras();
		$this->test_barcode_duplikat_ditolak_aplikasi();
		$this->test_laporan_agregasi_sql();
		$this->test_dump_sql_terhapus_dari_repo();
		$this->test_decimal_berskala_persis();
	}

	private function freshWpdb(): \MockWPDB {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	private function test_migrasi_036_unique_dan_index(): void {
		$wpdb = $this->freshWpdb();
		( new Migration_036_UniqueAndIndexes( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$queries = implode( "\n", array_map( 'strval', $wpdb->queries ) );
		foreach ( [ 'uq_products_barcode', 'uq_unit_conversion_scope', 'uq_opname_item_product', 'uq_delivery_item_sale_item' ] as $unique ) {
			assert( str_contains( $queries, 'ADD UNIQUE KEY `' . $unique . '`' ), "Migration_036 harus memasang unique {$unique}." );
		}
		foreach ( [ 'idx_overtime_emp_status_date', 'idx_cash_advance_emp_status', 'idx_shifts_cashier_status', 'idx_stock_moves_prod_wh_date', 'idx_delivery_notes_sale_status', 'idx_journals_ref_date' ] as $index ) {
			assert( str_contains( $queries, 'ADD KEY `' . $index . '`' ), "Migration_036 harus memasang index {$index}." );
		}
		assert( str_contains( $queries, "SET barcode = NULL WHERE barcode = ''" ), 'Barcode kosong lama harus dinormalkan ke NULL sebelum unique.' );
		echo "  [PASS] test_migrasi_036_unique_dan_index\n";
	}

	private function test_migrasi_036_duplikat_gagal_keras(): void {
		$wpdb = $this->freshWpdb();
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 1, 'sku' => 'A-1', 'barcode' => '8990001', 'name' => 'Produk A', 'base_unit_id' => 1 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [ 'id' => 2, 'sku' => 'A-2', 'barcode' => '8990001', 'name' => 'Produk B', 'base_unit_id' => 1 ] );
		try {
			( new Migration_036_UniqueAndIndexes( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
			assert( false, 'Duplikat barcode lama harus membuat migrasi gagal keras.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), 'duplikat' ), 'Pesan kegagalan harus menyebut duplikat.' );
		}
		$queries = implode( "\n", array_map( 'strval', $wpdb->queries ) );
		assert( ! str_contains( $queries, 'ADD UNIQUE KEY `uq_products_barcode`' ), 'Unique barcode tidak boleh dipasang di atas duplikat.' );
		assert( count( $wpdb->tables['wp_sb_products'] ) === 2, 'Data duplikat tidak boleh dihapus/digabung diam-diam.' );
		// Index aman tetap terpasang sebelum kegagalan unique.
		assert( str_contains( $queries, 'ADD KEY `idx_overtime_emp_status_date`' ), 'Index non-unique harus tetap terpasang.' );
		echo "  [PASS] test_migrasi_036_duplikat_gagal_keras\n";
	}

	private function test_barcode_duplikat_ditolak_aplikasi(): void {
		$wpdb = $this->freshWpdb();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$repo = new ProductRepository( $wpdb );
		$repo->create( [ 'sku' => 'BJA-001', 'barcode' => '8990001', 'name' => 'Besi A', 'base_unit_id' => 1 ] );
		try {
			$repo->create( [ 'sku' => 'BJA-002', 'barcode' => '8990001', 'name' => 'Besi B', 'base_unit_id' => 1 ] );
			assert( false, 'Barcode duplikat harus ditolak aplikasi.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( str_contains( $e->getMessage(), 'Barcode' ), 'Pesan harus menyebut barcode.' );
		}
		// Tanpa barcode tetap boleh berkali-kali (NULL bebas).
		$repo->create( [ 'sku' => 'BJA-003', 'name' => 'Besi C', 'base_unit_id' => 1 ] );
		$repo->create( [ 'sku' => 'BJA-004', 'name' => 'Besi D', 'base_unit_id' => 1 ] );
		echo "  [PASS] test_barcode_duplikat_ditolak_aplikasi\n";
	}

	private function test_laporan_agregasi_sql(): void {
		$wpdb = $this->freshWpdb();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$kas = $journal->getAccountByCode( '1101' );
		$pendapatan = $journal->getAccountByCode( '4101' );
		assert( $kas !== null && $pendapatan !== null, 'Akun Kas/Pendapatan harus ada.' );
		$journal->post( 'sale', 1, '2026-12-10', [
			[ 'account_code' => '1101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 100000 ],
		], 'Penjualan uji' );
		$reports = new ReportService( $wpdb, $journal, new PeriodService( $wpdb, $journal ) );
		$before = count( $wpdb->queries );
		$income = $reports->incomeStatement( '2026-12-01', '2026-12-31' );
		$cash = $reports->cashFlow( '2026-12-01', '2026-12-31' );
		$new_queries = implode( "\n", array_map( 'strval', array_slice( $wpdb->queries, $before ) ) );
		assert( str_contains( $new_queries, 'GROUP BY l.account_id' ), 'Laba rugi harus agregasi GROUP BY akun di SQL.' );
		assert( str_contains( $new_queries, 'GROUP BY j.ref_type' ), 'Arus kas harus agregasi GROUP BY ref_type di SQL.' );
		assert( ! str_contains( $new_queries, 'j.ref_id AS ref_id' ), 'Laporan tidak boleh lagi menarik semua baris jurnal ke PHP.' );
		assert( (int) $income['total_revenue'] === 100000, 'Total pendapatan harus 100000.' );
		assert( (int) $cash['total_in'] === 100000 && (int) $cash['net'] === 100000, 'Arus kas masuk harus 100000.' );
		echo "  [PASS] test_laporan_agregasi_sql\n";
	}

	private function test_dump_sql_terhapus_dari_repo(): void {
		$root = __DIR__ . '/../..';
		assert( ! file_exists( $root . '/database/sagara_baja_dump.sql' ), 'Dump penuh memuat wp_options tidak boleh ada di repo.' );
		assert( ! file_exists( $root . '/database/plugin_tables_dump.sql' ), 'Dump tabel basi tidak boleh ada di repo.' );
		$readme = (string) file_get_contents( $root . '/README.md' );
		$install = (string) file_get_contents( $root . '/INSTALL.md' );
		assert( ! str_contains( $readme, 'Import database/plugin_tables_dump.sql' ), 'README tidak boleh menyuruh impor dump.' );
		assert( ! str_contains( $install, 'mysql -u root -p sagara_baja < database/' ), 'INSTALL tidak boleh menyuruh impor dump.' );
		echo "  [PASS] test_dump_sql_terhapus_dari_repo\n";
	}

	private function test_decimal_berskala_persis(): void {
		// Kasus tepi float: 2,675 x 1000 dalam float = 2674,999...
		assert( Decimal::qtyTimesMoney( '2.675', 1000 ) === 2675, '2,675 x Rp1.000 harus persis 2675.' );
		assert( Decimal::qtyTimesMoney( '0.1', 3 ) === 0, '0,1 x Rp3 = 0,3 dibulatkan 0.' );
		assert( Decimal::percentOf( 999999, '7.5' ) === 75000, '7,5% dari 999999 = 74999,925 dibulatkan 75000.' );
		assert( Decimal::toScaled( '1.23455' ) === 12346, 'Parse string desimal membulatkan digit ke-5.' );
		assert( Decimal::toScaled( 2.5 ) === 25000, 'Float lama 2.5 menjadi 25000 berskala.' );
		assert( Decimal::multiplyScaled( Decimal::toScaled( '0.1' ), Decimal::toScaled( '0.1' ) ) === 100, '0,1 x 0,1 = 0,01 persis.' );
		assert( Decimal::divideScaled( Decimal::toScaled( '1' ), Decimal::toScaled( '3' ) ) === 3333, '1/3 = 0,3333 pada 4 desimal.' );
		assert( Decimal::divRoundHalfUp( -5, 2 ) === -3, 'Pembulatan setengah menjauhi nol.' );
		echo "  [PASS] test_decimal_berskala_persis\n";
	}
}

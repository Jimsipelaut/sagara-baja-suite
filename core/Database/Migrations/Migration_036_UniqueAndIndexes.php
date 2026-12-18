<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_036_UniqueAndIndexes
 *
 * 0.17.36 (SEDANG Tema 8 database/kinerja audit menyeluruh Naufal):
 *
 * Unique yang hilang (model existing memang menganggapnya unik,
 * selama ini hanya dijaga kode aplikasi):
 * - sb_products.barcode — satu barcode satu produk (NULL bebas;
 *   string kosong lama dinormalkan ke NULL dulu).
 * - sb_unit_conversions (product_id, from_unit_id, to_unit_id) —
 *   catatan: product_id NULL (konversi global) tidak terikat
 *   unique MySQL, jadi duplikat global tetap dijaga
 *   UnitConversionService di PHP seperti sebelumnya.
 * - sb_stock_opname_items (opname_id, product_id).
 * - sb_delivery_note_items (delivery_note_id, sale_item_id) —
 *   satu baris surat jalan per baris penjualan per surat;
 *   pengiriman sebagian adalah surat berbeda, tetap sah.
 *
 * Pola aman duplikat lama: sebelum tiap unique dipasang, duplikat
 * existing diperiksa. Bila ditemukan, migrasi GAGAL KERAS dengan
 * detail di log server (tabel + nilai duplikat) dan TIDAK dicatat
 * terpasang — tidak ada data yang dihapus/digabung diam-diam dan
 * tidak ada kegagalan senyap. Perbaiki duplikatnya (gabung/hapus
 * manual lewat UI), lalu nonaktifkan-aktifkan plugin untuk
 * mencoba lagi. Index non-unique dan konversi ENGINE di bawah
 * berjalan lebih dulu supaya kegagalan unique tidak menahan
 * perbaikan yang aman.
 *
 * Index komposit untuk query nyata: lembur per karyawan+status+
 * tanggal (payroll), kasbon karyawan+status, shift terbuka per
 * kasir/gudang, kartu stok per produk+gudang+tanggal, surat jalan
 * aktif per penjualan, izin per status+tanggal, penjualan per
 * status+tanggal, jurnal per ref_type+tanggal.
 *
 * ENGINE eksplisit: tabel sb_* yang belum InnoDB dikonversi ke
 * InnoDB (transaksi + FOR UPDATE yang dipakai di mana-mana hanya
 * benar di InnoDB). Tabel baru dari migrasi lama mengandalkan
 * default server; konversi ini menutup instalasi yang default-nya
 * bukan InnoDB.
 *
 * Yang SENGAJA tidak dikerjakan di sini (dicatat di PROGRESS):
 * FK/CHECK menyeluruh (48 tabel, risiko migrasi data lama +
 * urutan hapus master yang selama ini dijaga service) dan
 * normalisasi timestamp GMT/lokal (nilai lama tidak bisa
 * dibedakan asal zonanya, konversi membabi buta menggeser jam
 * dokumen).
 *
 * Idempoten: index hanya ditambah bila belum ada.
 *
 * CATATAN: migrasi hanya berjalan saat plugin di-AKTIFKAN —
 * sesudah update ke 0.17.36, nonaktifkan lalu aktifkan lagi
 * plugin sekali.
 */
class Migration_036_UniqueAndIndexes {
	private \wpdb $wpdb;
	private string $prefix;

	/** @var array<string, array{0:string,1:string}> nama index => [tabel, kolom] */
	private const INDEXES = [
		'idx_overtime_emp_status_date'   => [ 'overtime_requests', '`employee_id`, `status`, `work_date`' ],
		'idx_cash_advance_emp_status'    => [ 'cash_advances', '`employee_id`, `status`' ],
		'idx_shifts_cashier_status'      => [ 'cashier_shifts', '`cashier_user_id`, `status`' ],
		'idx_shifts_warehouse_status'    => [ 'cashier_shifts', '`warehouse_id`, `status`' ],
		'idx_stock_moves_prod_wh_date'   => [ 'stock_moves', '`product_id`, `warehouse_id`, `move_date`' ],
		'idx_delivery_notes_sale_status' => [ 'delivery_notes', '`sale_id`, `status`' ],
		'idx_leaves_status_start'        => [ 'leaves', '`status`, `start_date`' ],
		'idx_sales_status_date'          => [ 'sales', '`status`, `sale_date`' ],
		'idx_journals_ref_date'          => [ 'journals', '`ref_type`, `journal_date`' ],
	];

	/**
	 * Unique: nama => [tabel, kolom, SQL cek duplikat (mengembalikan
	 * baris duplikat), label untuk pesan].
	 *
	 * @var array<string, array{0:string,1:string,2:string,3:string}>
	 */
	private function uniques(): array {
		$p = $this->prefix;
		return [
			'uq_products_barcode' => [
				'products',
				'`barcode`',
				"SELECT barcode AS dup_key, COUNT(*) AS dup_count FROM `{$p}products` WHERE barcode IS NOT NULL GROUP BY barcode HAVING COUNT(*) > 1 LIMIT 5",
				'barcode produk',
			],
			'uq_unit_conversion_scope' => [
				'unit_conversions',
				'`product_id`, `from_unit_id`, `to_unit_id`',
				"SELECT CONCAT(product_id, ':', from_unit_id, ':', to_unit_id) AS dup_key, COUNT(*) AS dup_count FROM `{$p}unit_conversions` WHERE product_id IS NOT NULL GROUP BY product_id, from_unit_id, to_unit_id HAVING COUNT(*) > 1 LIMIT 5",
				'konversi satuan per produk',
			],
			'uq_opname_item_product' => [
				'stock_opname_items',
				'`opname_id`, `product_id`',
				"SELECT CONCAT(opname_id, ':', product_id) AS dup_key, COUNT(*) AS dup_count FROM `{$p}stock_opname_items` GROUP BY opname_id, product_id HAVING COUNT(*) > 1 LIMIT 5",
				'item opname per produk',
			],
			'uq_delivery_item_sale_item' => [
				'delivery_note_items',
				'`delivery_note_id`, `sale_item_id`',
				"SELECT CONCAT(delivery_note_id, ':', sale_item_id) AS dup_key, COUNT(*) AS dup_count FROM `{$p}delivery_note_items` GROUP BY delivery_note_id, sale_item_id HAVING COUNT(*) > 1 LIMIT 5",
				'item surat jalan per baris penjualan',
			],
		];
	}

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$this->convert_engines_to_innodb();
		foreach ( self::INDEXES as $name => [ $table, $columns ] ) {
			$this->add_index_if_missing( $table, $name, $columns, false );
		}
		// Barcode kosong lama = tidak ada barcode.
		$this->wpdb->query(
			"UPDATE `{$this->prefix}products` SET barcode = NULL WHERE barcode = ''"
		);
		foreach ( $this->uniques() as $name => [ $table, $columns, $dup_sql, $label ] ) {
			if ( $this->index_exists( $table, $name ) ) {
				continue;
			}
			$duplicates = (array) $this->wpdb->get_results( $dup_sql, ARRAY_A );
			if ( $duplicates !== [] ) {
				$detail = [];
				foreach ( $duplicates as $row ) {
					$detail[] = (string) ( $row['dup_key'] ?? '?' ) . ' x' . (int) ( $row['dup_count'] ?? 0 );
				}
				// Gagal keras + detail ke log: migrasi tidak dicatat
				// terpasang, aktivasi berikutnya mencoba lagi sesudah
				// duplikat diperbaiki manual. Tidak ada data disentuh.
				error_log(
					'[SagaraBaja] Migration_036: unique ' . $name . ' (' . $label . ') belum bisa dipasang, '
					. 'duplikat lama ditemukan: ' . implode( ', ', $detail )
					. '. Perbaiki duplikatnya lalu nonaktifkan-aktifkan plugin.'
				);
				throw new \RuntimeException(
					'Migration_036: ada data duplikat lama untuk ' . $label
					. ' sehingga unique belum bisa dipasang (detail di log server). '
					. 'Perbaiki duplikatnya lalu nonaktifkan dan aktifkan lagi plugin.'
				);
			}
			$this->add_index_if_missing( $table, $name, $columns, true );
		}
	}

	public function down(): void {
		foreach ( array_keys( $this->uniques() ) as $name ) {
			$table = $this->uniques()[ $name ][0];
			$this->drop_index_if_exists( $table, $name );
		}
		foreach ( self::INDEXES as $name => [ $table ] ) {
			$this->drop_index_if_exists( $table, $name );
		}
	}

	private function convert_engines_to_innodb(): void {
		$rows = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES '
				. 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s',
				$this->prefix . '%'
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$table  = (string) ( $row['TABLE_NAME'] ?? '' );
			$engine = (string) ( $row['ENGINE'] ?? '' );
			if ( $table === '' || strcasecmp( $engine, 'InnoDB' ) === 0 ) {
				continue;
			}
			// Nama tabel dari information_schema milik prefix kita
			// sendiri; tetap divalidasi polanya sebelum masuk SQL.
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				continue;
			}
			$this->wpdb->query( "ALTER TABLE `{$table}` ENGINE = InnoDB" );
		}
	}

	private function index_exists( string $table_suffix, string $name ): bool {
		$table = $this->prefix . $table_suffix;
		$found = $this->wpdb->get_results(
			$this->wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $name )
		);
		return ! empty( $found );
	}

	private function add_index_if_missing( string $table_suffix, string $name, string $columns, bool $unique ): void {
		if ( $this->index_exists( $table_suffix, $name ) ) {
			return;
		}
		$table = $this->prefix . $table_suffix;
		$kind  = $unique ? 'UNIQUE KEY' : 'KEY';
		$this->wpdb->query( "ALTER TABLE `{$table}` ADD {$kind} `{$name}` ({$columns})" );
	}

	private function drop_index_if_exists( string $table_suffix, string $name ): void {
		if ( ! $this->index_exists( $table_suffix, $name ) ) {
			return;
		}
		$table = $this->prefix . $table_suffix;
		$this->wpdb->query( "ALTER TABLE `{$table}` DROP KEY `{$name}`" );
	}
}

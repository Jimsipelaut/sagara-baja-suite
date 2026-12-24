<?php
namespace SagaraBaja\Core\SelfTest;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * StagingDataWipe — fitur "Kosongkan Data Uji" khusus staging
 * (0.17.69, keputusan pengguna 22 Des 2026: staging dikosongkan
 * seperti live agar uji berikutnya mulai dari nol).
 *
 * Menghapus SELURUH data operasional (produk, karyawan, penjualan,
 * pembelian, jurnal, stok/mutasi, retur, surat jalan, absensi,
 * penggajian, target, pelanggan/supplier/kendaraan dummy, shift,
 * kasbon, kunci idempotensi) dan mereset penomoran dokumen ke 0.
 * TIDAK menyentuh: user WordPress, tema, halaman, pengaturan toko,
 * capability/role, master akun/kategori/satuan/konversi/gudang/
 * jabatan/komponen gaji, dan audit log (tindakan pengosongan justru
 * dicatat ke audit log yang tidak ikut terhapus).
 *
 * Pengaman berlapis (server-side, bukan hanya menyembunyikan tombol):
 *  1. Capability sb_wipe_test_data (Owner/Admin saja) — dicek handler.
 *  2. Situs WAJIB staging: judul situs mengandung "STAGING" atau
 *     domain berawalan "staging." — di live tombol tidak tampil DAN
 *     wipe() menolak walau request dipanggil langsung.
 *  3. Konfirmasi dua langkah: pengguna mengetik persis "KOSONGKAN"
 *     untuk mengaktifkan tombol; server memeriksa kata yang sama
 *     persis (huruf besar, tanpa spasi tambahan).
 * Seluruh penghapusan berjalan dalam satu transaksi database dengan
 * urutan anak-sebelum-induk; satu langkah gagal = rollback penuh.
 * Audit log ditulis di dalam transaksi yang sama dan kegagalannya
 * membatalkan pengosongan (fail-closed).
 */
class StagingDataWipe {

	public const CONFIRM_WORD = 'KOSONGKAN';

	/**
	 * Kelompok data operasional yang dikosongkan, urutan eksekusi
	 * anak sebelum induk (baris dokumen → dokumen → master dummy).
	 * Nama tabel tanpa prefix wp_sb_.
	 *
	 * @return array<string,string[]>
	 */
	public static function groups(): array {
		return [
			'Penjualan, retur & surat jalan' => [
				'sale_return_items', 'sale_returns',
				'delivery_note_items', 'delivery_notes',
				'payments', 'sale_items', 'sales', 'cashier_shifts',
			],
			'Pembelian' => [
				'supplier_payments', 'goods_receipt_items', 'goods_receipts',
				'purchase_items', 'purchase_orders',
			],
			'Penggajian, kasbon & target' => [
				'payroll_item_advances', 'payroll_item_components',
				'payroll_items', 'payroll_periods',
				'cash_advances', 'sales_targets',
			],
			'Karyawan & absensi' => [
				'attendances', 'leaves', 'overtime_requests',
				'employee_devices', 'employee_documents', 'employee_history',
				'barcodes', 'employees',
			],
			'Akuntansi (jurnal)' => [
				'journal_lines', 'journals', 'period_closes',
			],
			'Produk & stok' => [
				'stock_opname_items', 'stock_opnames',
				'stock_moves', 'stock_balances', 'products',
			],
			'Pelanggan, supplier & kendaraan' => [
				'customers', 'suppliers', 'vehicles',
			],
			'Lainnya' => [
				'idempotency_keys',
			],
		];
	}

	/**
	 * Tabel plugin yang sengaja TIDAK dikosongkan (master/konfigurasi
	 * + audit log). document_sequences tidak dihapus barisnya, hanya
	 * penomorannya direset ke 0 seperti instalasi baru.
	 *
	 * @return string[]
	 */
	public static function kept_tables(): array {
		return [
			'accounts', 'categories', 'units', 'unit_conversions',
			'warehouses', 'positions', 'payroll_components',
			'audit_logs', 'document_sequences',
		];
	}

	private \wpdb $wpdb;
	private ?string $site_title;
	private ?string $site_url;

	/** @var array<string,bool>|null cache keberadaan tabel */
	private ?array $existing = null;

	public function __construct( ?\wpdb $wpdb = null, ?string $site_title = null, ?string $site_url = null ) {
		$this->wpdb       = $wpdb ?? $GLOBALS['wpdb'];
		$this->site_title = $site_title;
		$this->site_url   = $site_url;
	}

	// ── Pengaman staging ────────────────────────────────────────────────────

	/**
	 * Situs staging bila judul situs mengandung "STAGING" (tidak peka
	 * huruf besar/kecil) ATAU domain berawalan "staging.".
	 */
	public static function is_staging_site( string $site_title, string $site_url ): bool {
		if ( stripos( $site_title, 'staging' ) !== false ) {
			return true;
		}
		$host = (string) parse_url( $site_url, PHP_URL_HOST );
		return (bool) preg_match( '/^staging\./i', $host );
	}

	public function is_staging(): bool {
		return self::is_staging_site(
			$this->site_title ?? self::current_site_title(),
			$this->site_url ?? self::current_site_url()
		);
	}

	public static function current_site_title(): string {
		if ( function_exists( 'get_bloginfo' ) ) {
			return (string) get_bloginfo( 'name' );
		}
		return function_exists( 'get_option' ) ? (string) get_option( 'blogname', '' ) : '';
	}

	public static function current_site_url(): string {
		if ( function_exists( 'home_url' ) ) {
			return (string) home_url( '/' );
		}
		return function_exists( 'get_option' ) ? (string) get_option( 'home', '' ) : '';
	}

	// ── Hitung & kosongkan ──────────────────────────────────────────────────

	/**
	 * Jumlah baris saat ini per kelompok (untuk pratinjau di UI dan
	 * hasil sesudah pengosongan). Tabel yang belum ada (migrasi
	 * tertunda) dihitung 0 dan dilewati saat penghapusan.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		$counts = [];
		foreach ( self::groups() as $label => $tables ) {
			$total = 0;
			foreach ( $tables as $table ) {
				$total += $this->count_table( $table );
			}
			$counts[ $label ] = $total;
		}
		return $counts;
	}

	/**
	 * Label awam per tabel untuk rincian pratinjau.
	 *
	 * @return array<string,string>
	 */
	public static function table_labels(): array {
		return [
			'sale_return_items'       => 'baris retur penjualan',
			'sale_returns'            => 'retur penjualan',
			'delivery_note_items'     => 'baris surat jalan',
			'delivery_notes'          => 'surat jalan',
			'payments'                => 'pembayaran penjualan',
			'sale_items'              => 'baris penjualan',
			'sales'                   => 'dokumen penjualan',
			'cashier_shifts'          => 'shift kasir',
			'supplier_payments'       => 'pembayaran supplier',
			'goods_receipt_items'     => 'baris penerimaan barang',
			'goods_receipts'          => 'penerimaan barang',
			'purchase_items'          => 'baris pembelian',
			'purchase_orders'         => 'purchase order',
			'payroll_item_advances'   => 'potongan kasbon di gaji',
			'payroll_item_components' => 'komponen gaji per karyawan',
			'payroll_items'           => 'slip gaji',
			'payroll_periods'         => 'periode gaji',
			'cash_advances'           => 'kasbon karyawan',
			'sales_targets'           => 'target penjualan',
			'attendances'             => 'baris absensi',
			'leaves'                  => 'pengajuan izin/cuti',
			'overtime_requests'       => 'pengajuan lembur',
			'employee_devices'        => 'perangkat karyawan',
			'employee_documents'      => 'dokumen karyawan',
			'employee_history'        => 'riwayat karyawan',
			'barcodes'                => 'barcode titik absensi',
			'employees'               => 'karyawan',
			'journal_lines'           => 'baris jurnal',
			'journals'                => 'jurnal',
			'period_closes'           => 'tutup periode',
			'stock_opname_items'      => 'baris stock opname',
			'stock_opnames'           => 'stock opname',
			'stock_moves'             => 'mutasi stok',
			'stock_balances'          => 'saldo stok',
			'products'                => 'produk',
			'customers'               => 'pelanggan',
			'suppliers'               => 'supplier',
			'vehicles'                => 'kendaraan',
			'idempotency_keys'        => 'kunci anti-dobel kiriman',
		];
	}

	/**
	 * Pratinjau per kelompok BESERTA rinciannya (B5 UAT 24 Des
	 * 2026). Angka kelompok adalah TOTAL BARIS semua tabel
	 * terkait yang akan dihapus — bukan jumlah dokumen di daftar
	 * tampilannya. Tanpa rincian, "Karyawan & absensi: 32"
	 * terbaca seolah 32 karyawan padahal karyawan aktif 10
	 * (sisanya baris absensi/riwayat/dll), dan "Penjualan: 2"
	 * terbaca 2 penjualan padahal daftar penjualan kosong
	 * (2 baris itu shift kasir). Rincian menyebut tiap tabel
	 * yang tidak kosong; karyawan dirinci aktifnya dan dokumen
	 * penjualan selalu disebut walau 0 agar cocok dengan daftar.
	 *
	 * @return array<string,array{total:int,detail:string}>
	 */
	public function counts_detail(): array {
		$labels = self::table_labels();
		$detail = [];
		foreach ( self::groups() as $label => $tables ) {
			$total = 0;
			$parts = [];
			foreach ( $tables as $table ) {
				$count  = $this->count_table( $table );
				$total += $count;
				if ( $table === 'employees' ) {
					$active  = $this->count_table_where( $table, 'is_active = 1' );
					$parts[] = $count . ' karyawan (' . $active . ' aktif)';
				} elseif ( $table === 'sales' ) {
					$parts[] = $count . ' dokumen penjualan';
				} elseif ( $count > 0 ) {
					$parts[] = $count . ' ' . ( $labels[ $table ] ?? $table );
				}
			}
			$detail[ $label ] = [
				'total'  => $total,
				'detail' => $parts ? implode( ' + ', $parts ) : 'kosong',
			];
		}
		return $detail;
	}

	/**
	 * Kosongkan seluruh data operasional. Melempar RuntimeException
	 * bila bukan staging atau kata konfirmasi tidak persis
	 * "KOSONGKAN" — kedua penolakan terjadi SEBELUM ada data terhapus.
	 *
	 * @return array{groups:array<string,int>,total:int,sequences_reset:int,wiped_at:string}
	 */
	public function wipe( string $confirmation ): array {
		if ( ! $this->is_staging() ) {
			throw new \RuntimeException(
				'Pengosongan data uji ditolak: situs ini bukan staging (judul situs tidak mengandung STAGING dan domain bukan staging.*). Fitur ini tidak pernah berjalan di live.'
			);
		}
		if ( $confirmation !== self::CONFIRM_WORD ) {
			throw new \RuntimeException(
				'Pengosongan dibatalkan: kata konfirmasi harus diketik persis KOSONGKAN.'
			);
		}

		$deleted = [];
		$total   = 0;
		Transaction::begin( $this->wpdb );
		try {
			foreach ( self::groups() as $label => $tables ) {
				$group_total = 0;
				foreach ( $tables as $table ) {
					$group_total += $this->delete_table( $table );
				}
				$deleted[ $label ] = $group_total;
				$total            += $group_total;
			}
			$sequences_reset = $this->reset_sequences();

			// Audit di dalam transaksi yang sama: gagal catat =
			// pengosongan batal seluruhnya (fail-closed). Tabel
			// audit_logs sendiri tidak pernah dikosongkan.
			$audit_id = ( new AuditLogger( $this->wpdb ) )->record(
				'wipe_test_data',
				'staging_data',
				'kosongkan-data-uji',
				null,
				[
					'groups'          => $deleted,
					'total'           => $total,
					'sequences_reset' => $sequences_reset,
					'site_title'      => $this->site_title ?? self::current_site_title(),
					'site_url'        => $this->site_url ?? self::current_site_url(),
				]
			);
			if ( $audit_id === false ) {
				throw new \RuntimeException( 'Pengosongan dibatalkan: audit log tidak bisa ditulis.' );
			}

			// Semua modul berubah: naikkan versi data agar halaman
			// terbuka ikut segar (diterbitkan sesudah COMMIT).
			DataVersion::bump( ...DataVersion::modules() );
			Transaction::commit( $this->wpdb );
		} catch ( \Throwable $e ) {
			try {
				Transaction::rollback( $this->wpdb );
			} catch ( \Throwable $rollback_error ) {
				error_log( '[SagaraBaja] Rollback pengosongan data uji gagal: ' . $rollback_error->getMessage() );
			}
			throw $e;
		}

		// Riwayat notifikasi (lonceng) berisi peristiwa data dummy
		// yang baru terhapus — bersihkan sesudah COMMIT, tetapi
		// next_id dipertahankan agar penanda baca tiap user
		// (sb_notif_last_read) tidak menelan notifikasi baru.
		// Gagal di sini tidak membatalkan pengosongan yang sudah
		// ter-commit; cukup dicatat ke log.
		try {
			if ( function_exists( 'update_option' ) ) {
				$store = ChangeLog::store();
				update_option( ChangeLog::OPTION_KEY, [ 'next_id' => $store['next_id'], 'events' => [] ], false );
			}
		} catch ( \Throwable $e ) {
			error_log( '[SagaraBaja] Gagal membersihkan riwayat notifikasi sesudah pengosongan data uji: ' . $e->getMessage() );
		}

		return [
			'groups'          => $deleted,
			'total'           => $total,
			'sequences_reset' => $sequences_reset,
			'wiped_at'        => SbTime::now(),
		];
	}

	private function table_name( string $table ): string {
		return $this->wpdb->prefix . SB_TABLE_PREFIX . $table;
	}

	private function table_exists( string $table ): bool {
		if ( $this->existing === null ) {
			$this->existing = [];
		}
		if ( ! array_key_exists( $table, $this->existing ) ) {
			$found = $this->wpdb->get_var(
				$this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table_name( $table ) )
			);
			$this->existing[ $table ] = ! empty( $found );
		}
		return $this->existing[ $table ];
	}

	private function count_table( string $table ): int {
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		return (int) $this->wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table_name( $table )}`" );
	}

	/** COUNT(*) dengan syarat tetap dari kode sendiri (bukan input). */
	private function count_table_where( string $table, string $where ): int {
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		return (int) $this->wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table_name( $table )}` WHERE {$where}" );
	}

	private function delete_table( string $table ): int {
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		$count = $this->count_table( $table );
		$this->wpdb->last_error = '';
		$result = $this->wpdb->query( "DELETE FROM `{$this->table_name( $table )}`" );
		if ( $result === false || trim( (string) ( $this->wpdb->last_error ?? '' ) ) !== '' ) {
			throw new \RuntimeException(
				"Pengosongan dibatalkan: gagal menghapus tabel {$table}."
			);
		}
		return $count;
	}

	/**
	 * Penomoran dokumen kembali mulai dari awal seperti instalasi
	 * baru (baris sequence + prefix dipertahankan).
	 */
	private function reset_sequences(): int {
		if ( ! $this->table_exists( 'document_sequences' ) ) {
			return 0;
		}
		$this->wpdb->last_error = '';
		$result = $this->wpdb->query(
			"UPDATE `{$this->table_name( 'document_sequences' )}` SET current_number = 0, last_period = NULL"
		);
		if ( $result === false || trim( (string) ( $this->wpdb->last_error ?? '' ) ) !== '' ) {
			throw new \RuntimeException( 'Pengosongan dibatalkan: gagal mereset penomoran dokumen.' );
		}
		return (int) $result;
	}
}

<?php
namespace SagaraBaja\Core\SelfTest;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Repositories\MasterDataRepository;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\SalesTargetService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SelfTestRunner — mesin "Uji Otomatis" (0.17.63).
 *
 * Sekali klik menjalankan alur nyata Marketing → Kasir → Ramdan
 * memakai data uji berlabel jelas "UJI OTOMATIS" (barang, pelanggan,
 * supplier, karyawan uji dibuat khusus untuk uji ini), lalu hasilnya
 * ditampilkan hijau/merah per fitur dengan bahasa sederhana.
 *
 * KEAMANAN DATA (penting):
 * - Setiap kelompok uji berjalan di dalam SATU transaksi database
 *   yang SELALU di-ROLLBACK di akhir kelompok. Data uji, dokumen,
 *   stok, jurnal, nomor dokumen, dan audit di dalam kelompok tidak
 *   pernah tersimpan permanen — data asli dan stok barang asli tidak
 *   disentuh sama sekali. Pemeriksaan terakhir membuktikan data uji
 *   sudah tidak ada sesudah uji selesai.
 * - Barang/pelanggan/supplier/karyawan uji memakai kode unik per
 *   jalan (label waktu + acak) sehingga aman dijalankan berulang,
 *   termasuk bila jalan sebelumnya berhenti di tengah: sisa berlabel
 *   "UJI OTOMATIS" mudah dikenali dan tidak menimpa data asli.
 * - Pelaku Marketing/Ramdan memakai ID aktor uji khusus (bukan akun
 *   asli) agar capaian target dan kepemilikan dokumen uji tidak
 *   bercampur dengan orang asli. Gerbang peran kasir/marketing
 *   disimulasikan lewat filter `user_has_cap` hanya selama satu
 *   pemeriksaan berjalan dan selalu dilepas sesudahnya (finally);
 *   tidak ada akun yang dibuat/diubah dan tidak ada pengaturan yang
 *   ditulis (menulis option di dalam transaksi akan mengotori cache).
 * - Hanya satu uji boleh berjalan pada satu waktu (advisory lock
 *   MySQL). Selama uji berjalan, nomor dokumen dikunci sesaat oleh
 *   transaksi — jalankan saat toko tidak sedang ramai transaksi.
 *
 * Catatan transaksi bersarang: service yang gagal memanggil
 * Transaction::rollback() yang membatalkan SELURUH transaksi
 * kelompok (semantik C-01). Karena itu pemeriksaan "harus ditolak"
 * yang gagal di dalam service (harga di bawah modal, stok kurang)
 * berjalan di kelompoknya sendiri, dan pemeriksaan berikutnya dalam
 * kelompok yang transaksinya sudah batal ditandai gagal tanpa
 * menulis apa pun (tidak ada tulisan auto-commit yang bocor).
 */
class SelfTestRunner {

	/** ID aktor uji khusus — bukan akun WordPress asli. */
	public const MARKETING_ACTOR_ID = 990000001;
	public const RAMDAN_ACTOR_ID    = 990000002;

	private \wpdb $wpdb;
	private string $run_label;
	private int $actor_id;
	/** @var array<int, array{key:string,label:string,ok:bool,detail:string,duration_ms:int}> */
	private array $checks = [];
	/** @var string[] kode data uji untuk pemeriksaan pembersihan */
	private array $cleanup_probes = [];

	public function __construct( ?\wpdb $wpdb = null ) {
		global $wpdb;
		$this->wpdb      = $wpdb ?? $GLOBALS['wpdb'];
		$this->actor_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		// Label pendek: kode karyawan maksimal 20 karakter
		// (sb_employees.employee_code VARCHAR(20)).
		$this->run_label = date( 'mdHis' ) . random_int( 100, 999 );
	}

	/**
	 * Jalankan seluruh uji otomatis.
	 *
	 * @return array{run_label:string,started_at:string,finished_at:string,
	 *               duration_ms:int,passed:int,total:int,
	 *               checks:array<int,array{key:string,label:string,ok:bool,detail:string,duration_ms:int}>}
	 * @throws \RuntimeException bila uji lain sedang berjalan atau
	 *         pemanggil sudah berada di dalam transaksi database.
	 */
	public function run(): array {
		if ( Transaction::depth( $this->wpdb ) > 0 ) {
			throw new \RuntimeException( 'Uji Otomatis tidak bisa dijalankan dari dalam transaksi database lain.' );
		}
		$lock = $this->wpdb->get_var( "SELECT GET_LOCK('sb_self_test', 0)" );
		if ( (string) $lock !== '1' ) {
			throw new \RuntimeException( 'Uji Otomatis lain sedang berjalan. Tunggu sampai selesai, lalu coba lagi.' );
		}

		$started = microtime( true );
		$started_at = date( 'Y-m-d H:i:s' );
		try {
			$this->group_sales_flow();
			$this->group_below_cost();
			$this->group_stock_insufficient();
			$this->group_purchase_orders();
			$this->group_scan_qr();
			$this->check_cleanup();
		} finally {
			// Jaring pengaman terakhir: tidak boleh ada transaksi uji
			// yang tertinggal terbuka sesudah mesin selesai.
			if ( Transaction::depth( $this->wpdb ) > 0 ) {
				Transaction::rollback( $this->wpdb );
			}
			$this->wpdb->get_var( "SELECT RELEASE_LOCK('sb_self_test')" );
		}

		$passed = count( array_filter( $this->checks, static fn( $c ) => $c['ok'] ) );
		$result = [
			'run_label'   => $this->run_label,
			'started_at'  => $started_at,
			'finished_at' => date( 'Y-m-d H:i:s' ),
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'passed'      => $passed,
			'total'       => count( $this->checks ),
			'checks'      => $this->checks,
		];

		// Jejak permanen bahwa uji pernah dijalankan (di luar
		// transaksi uji, jadi tidak ikut ter-rollback). Kegagalan
		// mencatat audit tidak menggagalkan hasil uji.
		try {
			AuditLogger::log( 'self_test_run', 'self_test', $this->run_label, null, [
				'passed'      => $passed,
				'total'       => $result['total'],
				'duration_ms' => $result['duration_ms'],
				'failed'      => array_values( array_map(
					static fn( $c ) => $c['key'],
					array_filter( $this->checks, static fn( $c ) => ! $c['ok'] )
				) ),
			] );
		} catch ( \Throwable $e ) {
			// Diam: hasil uji tetap ditampilkan ke pengguna.
		}

		return $result;
	}

	// ── Kelompok uji ────────────────────────────────────────────────

	/**
	 * Alur utama: Marketing buat penjualan → surat jalan → kasir
	 * (sebagian ditolak, lunas diterima) → retur tukar beda barang →
	 * target+bonus → laba kasir. Satu transaksi, rollback di akhir.
	 */
	private function group_sales_flow(): void {
		$ctx = new \stdClass();
		$this->group(
			[
				[ 'marketing_sale', 'Marketing bisa membuat penjualan', fn() => $this->check_marketing_sale( $ctx ) ],
				[ 'surat_jalan', 'Surat jalan ditahan sampai lunas', fn() => $this->check_surat_jalan( $ctx ) ],
				[ 'partial_rejected', 'Bayar sebagian di kasir ditolak', fn() => $this->check_partial_rejected( $ctx ) ],
				[ 'kasir_lunas', 'Kasir menerima pembayaran lunas', fn() => $this->check_kasir_lunas( $ctx ) ],
				[ 'surat_jalan_terbit', 'Surat jalan diterbitkan kasir sesudah lunas', fn() => $this->check_surat_jalan_terbit( $ctx ) ],
				[ 'retur_tukar', 'Retur tukar beda barang, nilai sama, uang tidak kembali', fn() => $this->check_retur_tukar( $ctx ) ],
				[ 'target_bonus', 'Target Marketing dan bonus kelebihan terhitung benar', fn() => $this->check_target_bonus( $ctx ) ],
				[ 'laba_kasir', 'Laba tampil untuk kasir (Marketing tidak melihat laba)', fn() => $this->check_laba_kasir( $ctx ) ],
			],
			function () use ( $ctx ): void {
				[ $ctx->unit_id, $ctx->warehouse_id ] = $this->ensure_unit_warehouse();
				$ctx->product_a = $this->create_test_product( 'A', 40000, 50000, 20.0, $ctx->unit_id, $ctx->warehouse_id );
				$ctx->product_b = $this->create_test_product( 'B', 80000, 100000, 20.0, $ctx->unit_id, $ctx->warehouse_id );
				$ctx->customer_id = $this->create_test_customer( 'SALES' );
				$ctx->sales = $this->sale_service();
				$ctx->stock = new StockService( $this->wpdb );
				// Laba bulan ini SEBELUM penjualan uji: selisih sesudah
				// uji harus persis laba penjualan uji, berapa pun laba
				// data asli bulan ini.
				$ctx->gross_before = $this->gross_profit_this_month();
				$ctx->sale_id = 0;
			}
		);
	}

	private function check_marketing_sale( \stdClass $ctx ): string {
		$ctx->sale_id = $ctx->sales->checkout( [
			'invoice_type'       => 'non_resmi',
			'sale_date'          => date( 'Y-m-d' ),
			'warehouse_id'       => $ctx->warehouse_id,
			'customer_id'        => $ctx->customer_id,
			'cashier_user_id'    => self::MARKETING_ACTOR_ID,
			'created_by'         => self::MARKETING_ACTOR_ID,
			'marketing_checkout' => true,
			'discount_amount'    => 0,
			'notes'              => 'UJI OTOMATIS ' . $this->run_label . ' — dokumen uji, dibersihkan otomatis.',
			'items'              => [ [ 'product_id' => $ctx->product_a, 'unit_id' => $ctx->unit_id, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
		], [ 'method' => 'tunai', 'amount' => 0, 'created_by' => self::MARKETING_ACTOR_ID ] );

		$sale = $ctx->sales->find( $ctx->sale_id );
		$this->assert( $sale !== null && $sale['status'] === 'terbit', 'Penjualan Marketing tidak terbit.' );
		$this->assert( (int) $sale['grand_total'] === 100000, 'Total penjualan uji harus ' . MoneyFormat::rupiah( 100000 ) . ', dapat ' . MoneyFormat::rupiah( (int) $sale['grand_total'] ) . '.' );
		$this->assert( (int) $sale['paid_amount'] === 0, 'Penjualan Marketing harus belum bayar (uang diterima kasir).' );
		$this->assert( (int) $sale['created_by'] === self::MARKETING_ACTOR_ID, 'Pembuat penjualan (Marketing) tidak tercatat.' );
		$this->assert( (float) $ctx->stock->get_balance( $ctx->product_a, $ctx->warehouse_id ) === 18.0, 'Stok barang uji harus berkurang 20 → 18.' );
		return 'Penjualan uji ' . $sale['doc_number'] . ' terbit ' . MoneyFormat::rupiah( 100000 ) . ', belum bayar, stok barang uji berkurang.';
	}

	// 0.17.89: surat jalan TIDAK ikut terbit bersama invoice —
	// ditahan sampai kasir menerima uang lunas.
	private function check_surat_jalan( \stdClass $ctx ): string {
		$notes = new DeliveryNoteService( $this->wpdb, new NumberingService( $this->wpdb ) );
		$sj = $notes->findActiveBySale( (int) $ctx->sale_id );
		$this->assert( $sj === null, 'Surat jalan ikut terbit bersama invoice penjualan Marketing (harus ditahan sampai lunas).' );
		// Penolakan create() atas penjualan belum lunas TIDAK diuji di
		// sini: create() yang gagal me-rollback seluruh transaksi
		// kelompok uji ini (Transaction::rollback selalu ke kedalaman
		// 0). Gerbang itu sudah diuji unit (Gelombang4/AuditT4).
		return 'Surat jalan ditahan: belum ada SJ atas penjualan belum lunas.';
	}

	private function check_surat_jalan_terbit( \stdClass $ctx ): string {
		$notes = new DeliveryNoteService( $this->wpdb, new NumberingService( $this->wpdb ) );
		$sj = $notes->create( (int) $ctx->sale_id, [], $this->actor_id );
		$this->assert( ( $sj['status'] ?? '' ) === 'issued', 'Surat jalan sesudah lunas tidak terbit.' );
		$this->assert( trim( (string) ( $sj['driver_name'] ?? '' ) ) === '', 'Nama supir surat jalan harus kosong (ditulis tangan).' );
		$ctx->sj_id = (int) $sj['id'];
		return 'Surat jalan ' . $sj['doc_number'] . ' diterbitkan kasir sesudah lunas, kolom supir kosong untuk ditulis tangan.';
	}

	private function check_partial_rejected( \stdClass $ctx ): string {
		$error = null;
		$this->with_role_caps( Roles::ROLE_CASHIER, function () use ( $ctx, &$error ): void {
			try {
				SalesFrontend::processSalePayment( [ 'sale_id' => $ctx->sale_id, 'amount' => 50000, 'method' => 'tunai' ] );
			} catch ( \Throwable $e ) {
				$error = $e;
			}
		} );
		$this->assert( $error !== null && str_contains( $error->getMessage(), 'harus lunas' ), 'Bayar sebagian ' . MoneyFormat::rupiah( 50000 ) . ' di kasir TIDAK ditolak.' );
		$this->assert( (int) $ctx->sales->find( (int) $ctx->sale_id )['paid_amount'] === 0, 'Penolakan bayar sebagian tetap mencatat pembayaran.' );
		return 'Bayar sebagian ' . MoneyFormat::rupiah( 50000 ) . ' dari ' . MoneyFormat::rupiah( 100000 ) . ' ditolak kasir, tidak ada pembayaran tercatat.';
	}

	private function check_kasir_lunas( \stdClass $ctx ): string {
		$this->with_role_caps( Roles::ROLE_CASHIER, static function () use ( $ctx ): void {
			SalesFrontend::processSalePayment( [ 'sale_id' => $ctx->sale_id, 'amount' => 100000, 'method' => 'tunai' ] );
		} );
		$sale = $ctx->sales->find( (int) $ctx->sale_id );
		$this->assert( $sale['status'] === 'lunas' && (int) $sale['paid_amount'] === 100000, 'Pembayaran lunas kasir tidak tercatat sebagai lunas.' );
		return 'Kasir menerima ' . MoneyFormat::rupiah( 100000 ) . ' tepat sisa tagihan, penjualan menjadi lunas.';
	}

	private function check_retur_tukar( \stdClass $ctx ): string {
		$defs = Roles::get_role_definitions();
		$this->assert( ! empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::CREATE_SALE_RETURN ] ), 'Marketing tidak memegang hak mencatat retur.' );
		$this->assert( empty( $defs[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::CREATE_SALE_RETURN ] ), 'Kasir bisa mencatat retur.' );

		$item_id = (int) $ctx->sales->getItems( (int) $ctx->sale_id )[0]['id'];
		// Retur dicatat Marketing/Ramdan (sb_create_sale_return);
		// Admin yang menjalankan uji tidak memegang cap itu, jadi
		// handler dijalankan dengan simulasi hak Ramdan (Owner).
		$this->with_role_caps( Roles::ROLE_OWNER, function () use ( $ctx, $item_id ): void {
			SalesFrontend::processSaleReturnExchange( [
				'sale_id'                => $ctx->sale_id,
				'items'                  => [ [ 'sale_item_id' => $item_id, 'qty' => 2, 'condition' => 'baik' ] ],
				'replacement_product_id' => $ctx->product_b,
				'replacement_qty'        => 1,
				'reason'                 => 'UJI OTOMATIS ' . $this->run_label . ' — tukar beda barang nilai sama.',
			] );
		} );
		$sale = $ctx->sales->find( (int) $ctx->sale_id );
		$this->assert( (int) $sale['grand_total'] === 100000 && (int) $sale['paid_amount'] === 100000 && $sale['status'] === 'lunas', 'Tukar barang mengubah total/pembayaran (uang seharusnya tidak kembali).' );
		$this->assert( (float) $ctx->stock->get_balance( $ctx->product_a, $ctx->warehouse_id ) === 20.0, 'Barang lama tidak kembali ke stok.' );
		$this->assert( (float) $ctx->stock->get_balance( $ctx->product_b, $ctx->warehouse_id ) === 19.0, 'Barang pengganti tidak keluar dari stok.' );
		return '2 barang uji A (' . MoneyFormat::rupiah( 100000 ) . ') ditukar 1 barang uji B (' . MoneyFormat::rupiah( 100000 ) . '): stok dua arah benar, uang tidak kembali.';
	}

	private function check_target_bonus( \stdClass $ctx ): string {
		$defs = Roles::get_role_definitions();
		$this->assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::MANAGE_SALES_TARGET ] ), 'Ramdan (Owner) tidak memegang hak mengatur target.' );
		$this->assert( empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::MANAGE_SALES_TARGET ] ), 'Marketing bisa mengatur targetnya sendiri.' );

		$period = date( 'Y-m' );
		$progress = ( new SalesTargetService( $this->wpdb ) )->setTarget(
			self::MARKETING_ACTOR_ID,
			$period,
			90000,
			50.0,
			$this->actor_id
		);
		$this->assert( $progress['achieved'] === 100000, 'Capaian target harus penjualan lunas uji ' . MoneyFormat::rupiah( 100000 ) . ', dapat ' . MoneyFormat::rupiah( (int) $progress['achieved'] ) . '.' );
		$this->assert( $progress['excess'] === 10000 && $progress['bonus_due'] === 5000, 'Bonus 50% dari kelebihan ' . MoneyFormat::rupiah( 10000 ) . ' harus ' . MoneyFormat::rupiah( 5000 ) . ', dapat ' . MoneyFormat::rupiah( (int) $progress['bonus_due'] ) . '.' );
		return 'Target ' . MoneyFormat::rupiah( 90000 ) . ', capaian lunas ' . MoneyFormat::rupiah( 100000 ) . ', kelebihan ' . MoneyFormat::rupiah( 10000 ) . ', bonus 50% = ' . MoneyFormat::rupiah( 5000 ) . '.';
	}

	private function check_laba_kasir( \stdClass $ctx ): string {
		$defs = Roles::get_role_definitions();
		$this->assert( ! empty( $defs[ Roles::ROLE_CASHIER ]['caps'][ Capabilities::VIEW_PROFIT ] ), 'Kasir tidak memegang hak melihat laba.' );
		$this->assert( empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::VIEW_PROFIT ] ), 'Marketing bisa melihat laba.' );

		$kasir_labels = $this->with_role_caps( Roles::ROLE_CASHIER, static fn() => array_column( DashboardFrontend::tiles_for_current_user(), 'label' ) );
		$this->assert( in_array( 'Laba Kotor & Bersih', $kasir_labels, true ), 'Tile Laba tidak tampil di dashboard kasir.' );
		$marketing_labels = $this->with_role_caps( Roles::ROLE_MARKETING, static fn() => array_column( DashboardFrontend::tiles_for_current_user(), 'label' ) );
		$this->assert( ! in_array( 'Laba Kotor & Bersih', $marketing_labels, true ), 'Tile Laba tampil di dashboard Marketing.' );

		// Kartu laba ringkasan dashboard benar-benar dirender untuk
		// kasir (bukan hanya tile-nya) dan tidak untuk Marketing.
		$kasir_html = $this->with_role_caps( Roles::ROLE_CASHIER, static fn() => DashboardFrontend::render_fragment( [] ) );
		$this->assert( str_contains( $kasir_html, 'Laba Kotor Bulan Ini' ), 'Kartu laba tidak tampil di ringkasan dashboard kasir.' );
		$marketing_html = $this->with_role_caps( Roles::ROLE_MARKETING, static fn() => DashboardFrontend::render_fragment( [] ) );
		$this->assert( ! str_contains( $marketing_html, 'Laba Kotor Bulan Ini' ), 'Kartu laba tampil di ringkasan dashboard Marketing.' );

		$delta = $this->gross_profit_this_month() - (int) $ctx->gross_before;
		$this->assert( $delta === 20000, 'Laba kotor penjualan uji harus ' . MoneyFormat::rupiah( 20000 ) . ' (jual ' . MoneyFormat::rupiah( 100000 ) . ' − modal ' . MoneyFormat::rupiah( 80000 ) . '), selisih laporan ' . MoneyFormat::rupiah( $delta ) . '.' );
		return 'Tile Laba tampil untuk kasir, tidak untuk Marketing; laba kotor penjualan uji ' . MoneyFormat::rupiah( 20000 ) . ' masuk laporan.';
	}

	private function group_below_cost(): void {
		$ctx = new \stdClass();
		$this->group(
			[ [ 'below_cost', 'Harga di bawah modal ditolak', function () use ( $ctx ): string {
				$error = null;
				try {
					$ctx->sales->checkout( [
						'invoice_type'       => 'non_resmi',
						'sale_date'          => date( 'Y-m-d' ),
						'warehouse_id'       => $ctx->warehouse_id,
						'customer_id'        => $ctx->customer_id,
						'cashier_user_id'    => self::MARKETING_ACTOR_ID,
						'created_by'         => self::MARKETING_ACTOR_ID,
						'marketing_checkout' => true,
						'discount_amount'    => 30000,
						'notes'              => 'UJI OTOMATIS ' . $this->run_label . ' — harus ditolak di bawah modal.',
						'items'              => [ [ 'product_id' => $ctx->product_id, 'unit_id' => $ctx->unit_id, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
					], [ 'method' => 'tunai', 'amount' => 0, 'created_by' => self::MARKETING_ACTOR_ID ] );
				} catch ( \Throwable $e ) {
					$error = $e;
				}
				$this->assert( $error !== null && str_contains( $error->getMessage(), 'di bawah modal' ), 'Jual bersih ' . MoneyFormat::rupiah( 70000 ) . ' di bawah modal ' . MoneyFormat::rupiah( 80000 ) . ' TIDAK ditolak.' );
				return 'Diskon membuat harga bersih ' . MoneyFormat::rupiah( 70000 ) . ' di bawah modal ' . MoneyFormat::rupiah( 80000 ) . ' — ditolak server, tidak ada dokumen dibuat.';
			} ] ],
			function () use ( $ctx ): void {
				[ $ctx->unit_id, $ctx->warehouse_id ] = $this->ensure_unit_warehouse();
				$ctx->product_id = $this->create_test_product( 'C', 40000, 50000, 20.0, $ctx->unit_id, $ctx->warehouse_id );
				$ctx->customer_id = $this->create_test_customer( 'MODAL' );
				$ctx->sales = $this->sale_service();
			}
		);
	}

	private function group_stock_insufficient(): void {
		$ctx = new \stdClass();
		$this->group(
			[ [ 'stock_insufficient', 'Stok kurang ditolak', function () use ( $ctx ): string {
				$error = null;
				try {
					$ctx->sales->checkout( [
						'invoice_type'       => 'non_resmi',
						'sale_date'          => date( 'Y-m-d' ),
						'warehouse_id'       => $ctx->warehouse_id,
						'customer_id'        => $ctx->customer_id,
						'cashier_user_id'    => self::MARKETING_ACTOR_ID,
						'created_by'         => self::MARKETING_ACTOR_ID,
						'marketing_checkout' => true,
						'discount_amount'    => 0,
						'notes'              => 'UJI OTOMATIS ' . $this->run_label . ' — harus ditolak stok kurang.',
						'items'              => [ [ 'product_id' => $ctx->product_id, 'unit_id' => $ctx->unit_id, 'qty' => 999, 'unit_price' => 50000, 'discount_amount' => 0 ] ],
					], [ 'method' => 'tunai', 'amount' => 0, 'created_by' => self::MARKETING_ACTOR_ID ] );
				} catch ( \Throwable $e ) {
					$error = $e;
				}
				$this->assert( $error !== null && str_contains( $error->getMessage(), 'Stok tidak mencukupi' ), 'Jual 999 padahal stok barang uji 20 TIDAK ditolak.' );
				return 'Jual 999 padahal stok barang uji hanya 20 — ditolak, stok tidak menjadi minus.';
			} ] ],
			function () use ( $ctx ): void {
				[ $ctx->unit_id, $ctx->warehouse_id ] = $this->ensure_unit_warehouse();
				$ctx->product_id = $this->create_test_product( 'D', 40000, 50000, 20.0, $ctx->unit_id, $ctx->warehouse_id );
				$ctx->customer_id = $this->create_test_customer( 'STOK' );
				$ctx->sales = $this->sale_service();
			}
		);
	}

	private function group_purchase_orders(): void {
		$ctx = new \stdClass();
		$this->group(
			[
				[ 'po_ramdan', 'PO Marketing disetujui Ramdan', fn() => $this->check_po_ramdan( $ctx ) ],
				[ 'po_kasir_sementara', 'PO disetujui sementara oleh kasir saat Ramdan tidak di tempat', fn() => $this->check_po_kasir_sementara( $ctx ) ],
			],
			function () use ( $ctx ): void {
				[ $ctx->unit_id, $ctx->warehouse_id ] = $this->ensure_unit_warehouse();
				$ctx->product_id = $this->create_test_product( 'E', 40000, 50000, 0.0, $ctx->unit_id, $ctx->warehouse_id );
				$ctx->supplier_id = $this->create_test_supplier();
				$ctx->pos = new PurchaseOrderService( $this->wpdb, new NumberingService( $this->wpdb ), new SupplierRepository( $this->wpdb ) );
			}
		);
	}

	private function create_test_po( \stdClass $ctx ): int {
		return $ctx->pos->createDraft( [
			'supplier_id'     => $ctx->supplier_id,
			'warehouse_id'    => $ctx->warehouse_id,
			'po_date'         => date( 'Y-m-d' ),
			'expected_date'   => date( 'Y-m-d', strtotime( '+7 days' ) ),
			'discount_amount' => 0,
			'notes'           => 'UJI OTOMATIS ' . $this->run_label . ' — PO uji, dibersihkan otomatis.',
			'created_by'      => self::MARKETING_ACTOR_ID,
			'items'           => [ [ 'product_id' => $ctx->product_id, 'unit_id' => $ctx->unit_id, 'qty_ordered' => 2, 'unit_cost' => 40000, 'discount_amount' => 0 ] ],
		] );
	}

	private function check_po_ramdan( \stdClass $ctx ): string {
		$defs = Roles::get_role_definitions();
		$this->assert( ! empty( $defs[ Roles::ROLE_OWNER ]['caps'][ Capabilities::APPROVE_PO ] ), 'Ramdan (Owner) tidak memegang hak approve PO.' );
		$this->assert( empty( $defs[ Roles::ROLE_MARKETING ]['caps'][ Capabilities::APPROVE_PO ] ), 'Marketing bisa approve PO.' );

		$po_id = $this->create_test_po( $ctx );
		$ctx->pos->approve( $po_id, self::RAMDAN_ACTOR_ID, false );
		$po = $ctx->pos->find( $po_id );
		$this->assert( $po['status'] === 'disetujui' && (int) $po['approved_by'] === self::RAMDAN_ACTOR_ID, 'PO uji tidak disetujui Ramdan.' );
		$this->assert( (int) $po['created_by'] === self::MARKETING_ACTOR_ID, 'Pembuat PO (Marketing) tidak tercatat.' );
		return 'PO uji ' . $po['doc_number'] . ' dibuat Marketing, disetujui Ramdan.';
	}

	private function check_po_kasir_sementara( \stdClass $ctx ): string {
		$po_id = $this->create_test_po( $ctx );
		$result = $this->with_role_caps( Roles::ROLE_CASHIER, static fn() => PurchasingFrontend::processPoApprove( [ 'po_id' => $po_id ] ) );
		$this->assert( str_contains( (string) ( $result['message'] ?? '' ), 'sementara' ), 'Approve kasir tidak tercatat sebagai approve sementara.' );
		$po = $ctx->pos->find( $po_id );
		$this->assert( $po['status'] === 'disetujui' && (int) $po['approved_by'] === $this->actor_id, 'PO uji tidak disetujui kasir.' );
		$audit = $this->wpdb->get_var( $this->wpdb->prepare(
			"SELECT COUNT(*) FROM {$this->wpdb->prefix}sb_audit_logs WHERE action = %s AND object_id = %s",
			'po_approve_sementara_kasir',
			(string) $po['doc_number']
		) );
		$this->assert( (int) $audit >= 1, 'Audit approve sementara kasir tidak tercatat.' );
		return 'PO uji ' . $po['doc_number'] . ' disetujui sementara oleh kasir dan tercatat di audit.';
	}

	private function group_scan_qr(): void {
		$ctx = new \stdClass();
		$this->group(
			[ [ 'scan_qr', 'Kasir bisa scan QR absensi karyawan', function () use ( $ctx ): string {
				$can_kasir = $this->with_role_caps( Roles::ROLE_CASHIER, static fn() => ScanFrontend::can_scan_others() );
				$this->assert( $can_kasir === true, 'Kasir tidak bisa membuka scan QR karyawan.' );
				$can_marketing = $this->with_role_caps( Roles::ROLE_MARKETING, static fn() => ScanFrontend::can_scan_others() );
				$this->assert( $can_marketing === false, 'Marketing bisa scan QR karyawan lain.' );

				$scan = new ScanService( $this->wpdb );
				$open = $scan->openTime();
				$when = date( 'Y-m-d H:i:s', strtotime( date( 'Y-m-d' ) . ' ' . $open . ' +30 minutes' ) );
				$result = $scan->adminScanQr( $ctx->qr_code, $when );
				$this->assert( ( $result['action'] ?? '' ) === 'check_in', 'Scan QR karyawan uji tidak tercatat sebagai absen masuk.' );
				$this->assert( (int) ( $result['employee']['id'] ?? 0 ) === (int) $ctx->employee_id, 'Scan QR mengenali karyawan yang salah.' );
				return 'QR karyawan uji dikenali, absen masuk tercatat pukul ' . substr( $when, 11, 5 ) . ' (jam buka mesin ' . $open . ').';
			} ] ],
			function () use ( $ctx ): void {
				$code = 'UJI-' . $this->run_label;
				$this->cleanup_probes[] = [ 'sb_employees', 'employee_code', $code ];
				$employees = new EmployeeRepository( $this->wpdb );
				$ctx->employee_id = $employees->create( [
					'employee_code' => $code,
					'name'          => 'UJI OTOMATIS — Karyawan Uji (jangan dipakai)',
					'position'      => 'Uji Otomatis',
					'base_salary'   => 0,
				] );
				$ctx->qr_code = (string) ( $employees->find( $ctx->employee_id )['qr_code'] ?? '' );
				$this->assert( $ctx->qr_code !== '', 'QR absensi karyawan uji tidak dibuat otomatis.' );
			}
		);
	}

	/**
	 * Pemeriksaan terakhir (di luar transaksi): seluruh data uji
	 * berlabel jalan ini harus sudah tidak ada. Ini bukti rollback
	 * pembersihan benar-benar bekerja di database situs ini.
	 */
	private function check_cleanup(): void {
		$started = microtime( true );
		$leftovers = [];
		foreach ( $this->cleanup_probes as [ $table, $column, $value ] ) {
			$count = $this->wpdb->get_var( $this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->wpdb->prefix}{$table} WHERE {$column} = %s",
				$value
			) );
			if ( (int) $count > 0 ) {
				$leftovers[] = $value;
			}
		}
		$ok = $leftovers === [];
		$this->checks[] = [
			'key'         => 'cleanup',
			'label'       => 'Data uji dibersihkan, data asli tidak berubah',
			'ok'          => $ok,
			'detail'      => $ok
				? 'Semua barang, pelanggan, supplier, dan karyawan uji jalan ini sudah dibersihkan; tidak ada data uji tersisa.'
				: 'Masih ada data uji tersisa: ' . implode( ', ', $leftovers ) . '. Hapus/nonaktifkan data berlabel UJI OTOMATIS itu, lalu periksa mesin database (tabel harus InnoDB agar pembersihan bekerja).',
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
		];
	}

	// ── Kerangka kelompok ───────────────────────────────────────────

	/**
	 * Jalankan satu kelompok pemeriksaan dalam satu transaksi yang
	 * selalu di-rollback. Persiapan gagal = semua pemeriksaan
	 * kelompok itu gagal dengan alasan persiapan. Transaksi yang
	 * sudah batal oleh pemeriksaan sebelumnya = pemeriksaan berikut
	 * gagal tanpa menulis apa pun.
	 *
	 * @param array<int, array{0:string,1:string,2:callable}> $defs
	 */
	private function group( array $defs, callable $setup ): void {
		Transaction::begin( $this->wpdb );
		try {
			try {
				$setup();
			} catch ( \Throwable $e ) {
				foreach ( $defs as [ $key, $label ] ) {
					$this->record( $key, $label, false, 'Persiapan data uji gagal: ' . $e->getMessage(), 0 );
				}
				return;
			}
			foreach ( $defs as [ $key, $label, $check ] ) {
				if ( Transaction::depth( $this->wpdb ) === 0 ) {
					$this->record( $key, $label, false, 'Tidak dijalankan: pemeriksaan sebelumnya gagal dan data uji kelompok ini sudah dibatalkan demi keamanan data.', 0 );
					continue;
				}
				$started = microtime( true );
				try {
					$detail = (string) $check();
					$this->record( $key, $label, true, $detail, (int) round( ( microtime( true ) - $started ) * 1000 ) );
				} catch ( \Throwable $e ) {
					$this->record( $key, $label, false, $e->getMessage(), (int) round( ( microtime( true ) - $started ) * 1000 ) );
				}
			}
		} finally {
			if ( Transaction::depth( $this->wpdb ) > 0 ) {
				Transaction::rollback( $this->wpdb );
			}
		}
	}

	private function record( string $key, string $label, bool $ok, string $detail, int $duration_ms ): void {
		$this->checks[] = [
			'key'         => $key,
			'label'       => $label,
			'ok'          => $ok,
			'detail'      => function_exists( 'mb_substr' ) ? mb_substr( trim( $detail ), 0, 500 ) : substr( trim( $detail ), 0, 500 ),
			'duration_ms' => $duration_ms,
		];
	}

	private function assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new \RuntimeException( $message );
		}
	}

	/**
	 * Jalankan $fn seolah pengguna saat ini hanya memegang capability
	 * peran $role (simulasi gerbang peran kasir/marketing). Filter
	 * hanya berlaku untuk pengguna saat ini dan selalu dilepas.
	 */
	private function with_role_caps( string $role, callable $fn ): mixed {
		$caps = array_filter( Roles::get_role_definitions()[ $role ]['caps'] ?? [] );
		$actor_id = $this->actor_id;
		$filter = static function ( $allcaps, $caps_requested = [], $args = [], $user = null ) use ( $caps, $actor_id ) {
			if ( $user !== null && isset( $user->ID ) && (int) $user->ID !== $actor_id ) {
				return $allcaps;
			}
			return $caps;
		};
		add_filter( 'user_has_cap', $filter, 999, 4 );
		$role_filter = static fn() => [ $role ];
		add_filter( 'sb_current_experience_roles', $role_filter, 999 );
		try {
			return $fn();
		} finally {
			remove_filter( 'user_has_cap', $filter, 999 );
			remove_filter( 'sb_current_experience_roles', $role_filter, 999 );
		}
	}

	// ── Data uji ────────────────────────────────────────────────────

	/** @return array{0:int,1:int} [unit_id, warehouse_id] aktif; dibuat berlabel uji bila belum ada. */
	private function ensure_unit_warehouse(): array {
		$master = new MasterDataRepository( $this->wpdb );
		$units = $master->list_units();
		$unit_id = $units !== [] ? (int) $units[0]['id'] : $master->create_unit( 'UJI-OTM', 'UJI OTOMATIS — Satuan Uji' );
		$warehouses = $master->list_warehouses( true );
		$warehouse_id = $warehouses !== [] ? (int) $warehouses[0]['id'] : $master->create_warehouse( 'GD-UJI-OTM', 'UJI OTOMATIS — Gudang Uji' );
		return [ $unit_id, $warehouse_id ];
	}

	private function create_test_product( string $suffix, int $cost, int $sell, float $stock_qty, int $unit_id, int $warehouse_id ): int {
		$sku = 'UJI-' . $this->run_label . '-' . $suffix;
		$this->cleanup_probes[] = [ 'sb_products', 'sku', $sku ];
		$product_id = ( new ProductRepository( $this->wpdb ) )->create( [
			'sku'                  => $sku,
			'name'                 => 'UJI OTOMATIS — Barang Uji ' . $suffix . ' (jangan dipakai)',
			'base_unit_id'         => $unit_id,
			'cost_price'           => $cost,
			'sell_price_retail'    => $sell,
			'sell_price_wholesale' => $sell,
			'sell_price_project'   => $sell,
		] );
		if ( $stock_qty > 0 ) {
			( new StockService( $this->wpdb ) )->add_stock(
				$product_id,
				$warehouse_id,
				$stock_qty,
				'initial_stock',
				'UJI-OTOMATIS-' . $this->run_label,
				$unit_id,
				$cost,
				'Stok awal data uji otomatis — dibersihkan sesudah uji.',
				$this->actor_id
			);
		}
		return $product_id;
	}

	private function create_test_customer( string $suffix ): int {
		$code = 'UJI-' . $this->run_label . '-' . $suffix;
		$this->cleanup_probes[] = [ 'sb_customers', 'code', $code ];
		return ( new CustomerRepository( $this->wpdb ) )->create( [
			'code'    => $code,
			'name'    => 'UJI OTOMATIS — Pelanggan Uji (jangan dipakai)',
			'notes'   => 'Pelanggan uji otomatis ' . $this->run_label . ' — dibersihkan sesudah uji.',
		] );
	}

	private function create_test_supplier(): int {
		$code = 'UJI-' . $this->run_label . '-SUP';
		$this->cleanup_probes[] = [ 'sb_suppliers', 'code', $code ];
		return ( new SupplierRepository( $this->wpdb ) )->create( [
			'code'    => $code,
			'name'    => 'UJI OTOMATIS — Supplier Uji (jangan dipakai)',
			'notes'   => 'Supplier uji otomatis ' . $this->run_label . ' — dibersihkan sesudah uji.',
		] );
	}

	private function sale_service(): SaleService {
		$numbering = new NumberingService( $this->wpdb );
		return new SaleService( $this->wpdb, $numbering, new StockService( $this->wpdb ), new JournalService( $this->wpdb, $numbering ) );
	}

	private function gross_profit_this_month(): int {
		$numbering = new NumberingService( $this->wpdb );
		$journal = new JournalService( $this->wpdb, $numbering );
		$report = new ReportService( $this->wpdb, $journal, new PeriodService( $this->wpdb, $journal ) );
		$pl = $report->incomeStatement( date( 'Y-m-01' ), date( 'Y-m-d' ) );
		return (int) $pl['gross_profit'];
	}
}

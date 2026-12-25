<?php
namespace SagaraBaja\Tests\Frontend;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Auth\UserRolesAdmin;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_012_Payroll;
use SagaraBaja\Core\Database\Migrations\Migration_014_PayrollComponents;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Core\Database\Migrations\Migration_025_SaleReturns;
use SagaraBaja\Core\Database\Migrations\Migration_027_PayrollDeductionAccounts;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Attendance\Services\AttendanceService;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Repositories\PositionRepository;
use SagaraBaja\Modules\Inventory\Services\StockOpnameService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

/**
 * AuditSedangBSyncTest — batch SEDANG B butir 3 (0.17.19):
 * SyncEngine / DataVersion / ChangeLog.
 *
 * Yang dibuktikan:
 * - Tiga endpoint sinkron wajib login + capability staf + nonce
 *   sb_sync; fragmen ditambah capability modulnya; peta versi dan
 *   peristiwa disaring per capability. Peristiwa HR TIDAK bocor ke
 *   pemegang sb_record_attendance (semua peran operasional
 *   memegangnya), walau fragmen Absensi dan versi hr tetap untuk
 *   mereka.
 * - sb-sync.js mengirim nonce hanya lewat helper post() (tiga
 *   endpoint sinkron), bukan pada submit form data-sb-form.
 * - Bump di dalam transaksi diantrekan sampai commit terluar,
 *   dibuang saat rollback, dan digabung per modul per transaksi
 *   (versi naik tepat sekali; semua pesan spesifik tetap tercatat;
 *   pesan generik tidak dobel).
 * - Penerbitan versi+peristiwa dan ChangeLog::record() berjalan di
 *   bawah satu pasangan GET_LOCK/RELEASE_LOCK bersama. CATATAN
 *   JUJUR: mock satu proses tidak membuktikan konkurensi MySQL
 *   nyata — yang dibuktikan di sini adalah lock diambil tepat
 *   sekali per paket terbit dan id peristiwa monoton tanpa hilang
 *   pada pencatatan berurutan.
 * - Bump hilir: jurnal baru (post/reverse) menaikkan accounting
 *   tepat sekali, replay idempoten tidak bump; publish/pembayaran/
 *   retur/void penjualan, penerimaan barang, pembayaran supplier,
 *   dan kunci payroll menaikkan modul hilirnya (stok/akuntansi)
 *   tepat sekali per transaksi.
 * - Jalur yang dulu tanpa bump: shift buka/tutup, barcode CRUD,
 *   jabatan CRUD, ganti peran user, draf/setuju opname, konversi
 *   satuan, lepas ikatan perangkat.
 * - Bump sesudah tulis berhasil: pengaturan tanpa perubahan tidak
 *   bump, pengajuan izin menaikkan versi hr (dulu bump-nya tidak
 *   terjangkau), replay pembayaran/retur tidak bump.
 */
class AuditSedangBSyncTest {

	public function run(): void {
		$this->test_endpoints_reject_unauthenticated_no_cap_and_bad_nonce();
		$this->test_versions_endpoint_filtered_and_hr_event_not_leaked();
		$this->test_fragment_guard_and_hr_fragment_for_attendance();
		$this->test_mark_read_success_with_nonce_and_cap();
		$this->test_js_sends_sync_nonce_only_via_post();
		$this->test_bump_deferred_until_outermost_commit_and_coalesced();
		$this->test_rollback_discards_bump_and_notes();
		$this->test_publish_and_record_use_single_lock_pair();
		$this->test_journal_bumps_accounting_once_replay_does_not();
		$this->test_downstream_sale_return_void_receipt_supplier_payment();
		$this->test_payroll_lock_bumps_accounting_once();
		$this->test_missing_paths_shift_barcode_position();
		$this->test_role_change_settings_supplier_and_leave_bump_after_write();
		$this->test_opname_conversion_and_device_reset_bump();
		$this->resetState();
	}

	// ── Util ─────────────────────────────────────────────────────────────

	private function resetState(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_options']   = [];
		$GLOBALS['_mock_user_meta'] = [];
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_filters']   = [];
		$GLOBALS['_mock_posts']     = [];
		$GLOBALS['_mock_users']     = [];
		$GLOBALS['_mock_logged_in'] = true;
		$_POST    = [];
		$_GET     = [];
		$_REQUEST = [];
		ChangeLog::reset_request_state();
	}

	/** Kosongkan hanya keadaan sinkron (versi + peristiwa + antrean). */
	private function clearSync(): void {
		unset( $GLOBALS['_mock_options'][ DataVersion::OPTION_KEY ] );
		unset( $GLOBALS['_mock_options'][ ChangeLog::OPTION_KEY ] );
		ChangeLog::reset_request_state();
	}

	/** @param string[] $caps */
	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function withNonce(): void {
		$_POST['_ajax_nonce'] = wp_create_nonce( SyncEngine::NONCE_ACTION );
	}

	/** @return array<string,mixed> Payload JSON mock. */
	private function callAjax( callable $fn ): array {
		try {
			$fn();
		} catch ( \SB_Test_Json_Exception $e ) {
			return $e->payload;
		}
		assert( false, 'Endpoint AJAX harus menjawab lewat wp_send_json_* (pengecualian mock).' );
		return [];
	}

	/** @return array<int,array<string,mixed>> */
	private function eventsOf( string $module ): array {
		return array_values( array_filter(
			ChangeLog::since( 0 ),
			static fn( $e ) => (string) ( $e['module'] ?? '' ) === $module
		) );
	}

	// ── Endpoint: gerbang nonce + capability ─────────────────────────────

	private function test_endpoints_reject_unauthenticated_no_cap_and_bad_nonce(): void {
		$endpoints = [
			'sb_data_versions'    => static fn() => SyncEngine::ajax_versions(),
			'sb_fe_fragment'      => static fn() => SyncEngine::ajax_fragment(),
			'sb_notif_mark_read'  => static fn() => SyncEngine::ajax_notif_mark_read(),
		];

		foreach ( $endpoints as $name => $fn ) {
			// Belum login (nonce pun benar): ditolak.
			$this->resetState();
			$GLOBALS['_mock_logged_in'] = false;
			$_POST = [ 'module' => 'sales' ];
			$this->withNonce();
			$payload = $this->callAjax( $fn );
			assert( $payload['success'] === false, "{$name} harus menolak user belum login." );

			// Login tanpa capability Sagara Baja (subscriber): ditolak
			// walau nonce benar.
			$this->resetState();
			$this->loginWithCaps( [ 'read' ] );
			$_POST = [ 'module' => 'sales' ];
			$this->withNonce();
			$payload = $this->callAjax( $fn );
			assert( $payload['success'] === false, "{$name} harus menolak login tanpa capability staf." );

			// Capability staf tanpa nonce: ditolak.
			$this->resetState();
			$this->loginWithCaps( [ 'sb_view_sales' ] );
			$_POST = [ 'module' => 'sales' ];
			$payload = $this->callAjax( $fn );
			assert( $payload['success'] === false, "{$name} harus menolak tanpa nonce." );

			// Capability staf dengan nonce salah: ditolak.
			$this->resetState();
			$this->loginWithCaps( [ 'sb_view_sales' ] );
			$_POST = [ 'module' => 'sales', '_ajax_nonce' => 'nonce-ngawur' ];
			$payload = $this->callAjax( $fn );
			assert( $payload['success'] === false, "{$name} harus menolak nonce salah." );
		}
		echo "  [PASS] test_endpoints_reject_unauthenticated_no_cap_and_bad_nonce\n";
	}

	private function test_versions_endpoint_filtered_and_hr_event_not_leaked(): void {
		$this->resetState();
		ChangeLog::record( 'hr', 'Karyawan baru ditambahkan.' );
		ChangeLog::record( 'sales', 'Penjualan diterbitkan.' );
		$GLOBALS['_mock_options'][ DataVersion::OPTION_KEY ] = array_fill_keys( DataVersion::modules(), 5 );

		// Pemegang sb_record_attendance saja (kasir/gudang/driver):
		// versi hr + dashboard terlihat (fragmen Absensi harus segar),
		// versi modul lain tidak, dan peristiwa HR tidak dikirim.
		$this->loginWithCaps( [ 'sb_record_attendance' ] );
		$_POST = [];
		$this->withNonce();
		$payload = $this->callAjax( static fn() => SyncEngine::ajax_versions() );
		assert( $payload['success'] === true, 'Endpoint versi harus sukses untuk staf sinkron + nonce.' );
		$versions = $payload['data']['versions'];
		assert( ( $versions['hr'] ?? null ) === 5, 'Versi hr harus terlihat pemegang sb_record_attendance.' );
		assert( isset( $versions['dashboard'] ), 'Versi dashboard harus terlihat staf sinkron.' );
		assert( ! isset( $versions['sales'] ) && ! isset( $versions['payroll'] ) && ! isset( $versions['accounting'] ), 'Versi modul tanpa hak tidak boleh dikirim.' );
		assert( $payload['data']['events'] === [], 'Peristiwa HR/penjualan tidak boleh bocor ke pemegang sb_record_attendance.' );

		// Pemegang sb_view_employees: peristiwa HR diterima, penjualan tidak.
		$this->loginWithCaps( [ 'sb_view_employees' ] );
		$_POST = [];
		$this->withNonce();
		$payload = $this->callAjax( static fn() => SyncEngine::ajax_versions() );
		assert( $payload['success'] === true, 'Endpoint versi harus sukses untuk pemegang sb_view_employees.' );
		$modules = array_column( $payload['data']['events'], 'module' );
		assert( $modules === [ 'hr' ], 'Hanya peristiwa HR yang boleh diterima pemegang sb_view_employees. Dapat: ' . implode( ',', $modules ) . '.' );
		echo "  [PASS] test_versions_endpoint_filtered_and_hr_event_not_leaked\n";
	}

	private function test_fragment_guard_and_hr_fragment_for_attendance(): void {
		$this->resetState();

		// Modul tidak dikenal: ditolak walau nonce + capability benar.
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$_POST = [ 'module' => 'modul_ngawur' ];
		$this->withNonce();
		$payload = $this->callAjax( static fn() => SyncEngine::ajax_fragment() );
		assert( $payload['success'] === false, 'Fragmen modul tidak dikenal harus ditolak.' );

		// Modul dikenal tanpa capability modulnya: ditolak.
		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$_POST = [ 'module' => 'payroll' ];
		$this->withNonce();
		$payload = $this->callAjax( static fn() => SyncEngine::ajax_fragment() );
		assert( $payload['success'] === false, 'Fragmen payroll harus ditolak tanpa sb_view_payroll.' );

		// Fragmen HR boleh untuk sb_record_attendance (seksi Absensi).
		$this->loginWithCaps( [ 'sb_record_attendance' ] );
		$_POST = [ 'module' => 'hr', 'params' => '{}' ];
		$this->withNonce();
		$payload = $this->callAjax( static fn() => SyncEngine::ajax_fragment() );
		assert( $payload['success'] === true, 'Fragmen HR harus boleh untuk pemegang sb_record_attendance.' );
		assert( ( $payload['data']['module'] ?? '' ) === 'hr' && is_string( $payload['data']['html'] ?? null ), 'Payload fragmen HR harus memuat html.' );
		echo "  [PASS] test_fragment_guard_and_hr_fragment_for_attendance\n";
	}

	private function test_mark_read_success_with_nonce_and_cap(): void {
		$this->resetState();
		ChangeLog::record( 'sales', 'Penjualan diterbitkan.' );

		$this->loginWithCaps( [ 'sb_view_sales' ] );
		$_POST = [];
		$this->withNonce();
		$payload = $this->callAjax( static fn() => SyncEngine::ajax_notif_mark_read() );
		assert( $payload['success'] === true, 'Mark read harus sukses dengan capability + nonce.' );
		assert( ( $payload['data']['unread'] ?? null ) === 0, 'Unread harus 0 sesudah mark read.' );
		assert( ChangeLog::last_read( 1 ) === ChangeLog::latest_id(), 'Penanda baca harus maju ke id terakhir.' );
		echo "  [PASS] test_mark_read_success_with_nonce_and_cap\n";
	}

	private function test_js_sends_sync_nonce_only_via_post(): void {
		$js = (string) file_get_contents( __DIR__ . '/../../assets/js/sb-sync.js' );
		assert( str_contains( $js, 'cfg.nonce' ), 'sb-sync.js harus membaca nonce dari konfigurasi SB_SYNC.' );
		assert( substr_count( $js, "append('_ajax_nonce'" ) === 1, 'Nonce sinkron hanya boleh ditambahkan satu kali, di helper post().' );
		assert( str_contains( $js, "fd.append('_ajax_nonce', syncNonce);" ), 'Helper post() harus mengirim _ajax_nonce dari SB_SYNC.nonce.' );
		echo "  [PASS] test_js_sends_sync_nonce_only_via_post\n";
	}

	// ── Antrean transaksi + coalesce + rollback ──────────────────────────

	private function test_bump_deferred_until_outermost_commit_and_coalesced(): void {
		global $wpdb;
		$this->resetState();

		Transaction::begin( $wpdb );
		ChangeLog::note( 'sales', 'Penjualan A diterbitkan.' );
		DataVersion::bump( 'sales' );
		ChangeLog::note( 'sales', 'Penjualan B diterbitkan.' );
		DataVersion::bump( 'sales', 'stock' );
		DataVersion::bump( 'stock' );

		assert( DataVersion::has_pending(), 'Bump dalam transaksi harus mengantre.' );
		assert( DataVersion::get( 'sales' ) === 0 && DataVersion::get( 'stock' ) === 0, 'Versi tidak boleh naik sebelum commit.' );
		assert( ChangeLog::since( 0 ) === [], 'Peristiwa tidak boleh terbit sebelum commit.' );

		// Commit bersarang (bukan terluar) belum menerbitkan.
		Transaction::begin( $wpdb );
		Transaction::commit( $wpdb );
		assert( DataVersion::get( 'sales' ) === 0, 'Commit bersarang tidak boleh menerbitkan bump.' );

		Transaction::commit( $wpdb );
		assert( ! DataVersion::has_pending(), 'Antrean harus kosong sesudah commit terluar.' );
		assert( DataVersion::get( 'sales' ) === 1, 'Dua bump sales dalam satu transaksi harus naik tepat sekali.' );
		assert( DataVersion::get( 'stock' ) === 1, 'Dua bump stock dalam satu transaksi harus naik tepat sekali.' );
		assert( DataVersion::get( 'dashboard' ) === 1, 'Dashboard ikut naik tepat sekali per paket terbit.' );

		$sales_events = $this->eventsOf( 'sales' );
		assert( count( $sales_events ) === 2, 'Kedua pesan spesifik sales harus tercatat satu per satu.' );
		assert( str_contains( $sales_events[0]['message'], 'Penjualan A' ) && str_contains( $sales_events[1]['message'], 'Penjualan B' ), 'Urutan pesan spesifik harus dipertahankan.' );
		$stock_events = $this->eventsOf( 'stock' );
		assert( count( $stock_events ) === 1, 'Bump generik berulang tidak boleh menggandakan peristiwa.' );
		assert( str_contains( $stock_events[0]['message'], ChangeLog::generic_message( 'stock' ) ), 'Peristiwa stock tanpa note harus generik.' );
		echo "  [PASS] test_bump_deferred_until_outermost_commit_and_coalesced\n";
	}

	private function test_rollback_discards_bump_and_notes(): void {
		global $wpdb;
		$this->resetState();

		Transaction::begin( $wpdb );
		ChangeLog::note( 'hr', 'Karyawan batal ditambahkan.' );
		DataVersion::bump( 'hr' );
		Transaction::rollback( $wpdb );

		assert( ! DataVersion::has_pending(), 'Rollback harus membuang antrean bump.' );
		assert( DataVersion::get( 'hr' ) === 0, 'Versi hr tidak boleh naik untuk tulisan yang batal.' );
		assert( ChangeLog::since( 0 ) === [], 'Peristiwa tulisan batal tidak boleh terbit.' );

		// Pesan spesifik yang batal tidak menempel ke bump berikutnya.
		DataVersion::bump( 'hr' );
		$events = $this->eventsOf( 'hr' );
		assert( count( $events ) === 1 && str_contains( $events[0]['message'], ChangeLog::generic_message( 'hr' ) ), 'Bump sesudah rollback harus generik, bukan pesan batal.' );
		echo "  [PASS] test_rollback_discards_bump_and_notes\n";
	}

	private function test_publish_and_record_use_single_lock_pair(): void {
		global $wpdb;
		$this->resetState();
		$wpdb->queries = [];

		// Paket multi-modul: satu GET_LOCK + satu RELEASE_LOCK untuk
		// versi dan semua peristiwanya.
		DataVersion::bump( 'sales', 'stock', 'hr' );
		$get     = count( array_filter( $wpdb->queries, static fn( $q ) => str_contains( $q, 'GET_LOCK' ) && ! str_contains( $q, 'RELEASE_LOCK' ) ) );
		$release = count( array_filter( $wpdb->queries, static fn( $q ) => str_contains( $q, 'RELEASE_LOCK' ) ) );
		assert( $get === 1 && $release === 1, "Paket terbit harus memakai tepat satu pasangan lock. Dapat GET={$get} RELEASE={$release}." );

		// record() mandiri juga di bawah lock yang sama.
		$wpdb->queries = [];
		ChangeLog::record( 'sales', 'Peristiwa mandiri.' );
		$get     = count( array_filter( $wpdb->queries, static fn( $q ) => str_contains( $q, 'GET_LOCK' ) && ! str_contains( $q, 'RELEASE_LOCK' ) ) );
		$release = count( array_filter( $wpdb->queries, static fn( $q ) => str_contains( $q, 'RELEASE_LOCK' ) ) );
		assert( $get === 1 && $release === 1, "ChangeLog::record() harus memakai tepat satu pasangan lock. Dapat GET={$get} RELEASE={$release}." );

		// Pencatatan berurutan: id monoton, tidak ada yang hilang.
		$ids = [];
		for ( $i = 1; $i <= 5; $i++ ) {
			$ids[] = ChangeLog::record( 'stock', "Peristiwa berurutan {$i}." );
		}
		assert( $ids === [ $ids[0], $ids[0] + 1, $ids[0] + 2, $ids[0] + 3, $ids[0] + 4 ], 'Id peristiwa berurutan harus monoton tanpa celah.' );
		assert( count( $this->eventsOf( 'stock' ) ) === 6, 'Semua peristiwa stock (1 paket + 5 berurutan) harus tercatat.' );
		echo "  [PASS] test_publish_and_record_use_single_lock_pair\n";
	}

	// ── Bump hilir lewat jurnal ──────────────────────────────────────────

	private function seedAccountingAndMaster(): array {
		global $wpdb;
		$this->resetState();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_025_SaleReturns( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTM', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_customers', [
			'id' => 1, 'code' => 'PLG-0001', 'name' => 'Pelanggan Uji',
			'phone' => '081200000001', 'address' => 'Jl. Uji No. 1', 'is_active' => 1,
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_warehouses', [ 'id' => 1, 'code' => 'GDG-UTAMA', 'name' => 'Gudang Utama' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'cost_price' => 40000, 'sell_price_retail' => 50000,
			'is_active' => 1, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 2, 'sku' => 'SMN-001', 'name' => 'Semen Tiga Roda 50kg',
			'base_unit_id' => 1, 'status' => 'active',
		] );
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Krakatau Steel',
			'phone' => '021-999', 'is_active' => 1,
		] );

		$numbering = new NumberingService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$stock     = new StockService( $wpdb );
		$suppliers = new SupplierRepository( $wpdb );
		$po        = new PurchaseOrderService( $wpdb, $numbering, $suppliers );
		$sales     = new SaleService( $wpdb, $numbering, $stock, $journal );
		$stock->add_stock( 1, 1, 100.0, 'initial_stock', 'SEED/SYNC-001', 1, 40000, 'Stok awal uji sinkron' );
		$this->clearSync();

		return [
			'numbering' => $numbering,
			'journal'   => $journal,
			'stock'     => $stock,
			'suppliers' => $suppliers,
			'po'        => $po,
			'gr'        => new GoodsReceiptService( $wpdb, $numbering, $stock, $po, $journal ),
			'pay'       => new SupplierPaymentService( $wpdb, $numbering, $po, $suppliers, $journal ),
			'sales'     => $sales,
			'returns'   => new SaleReturnService( $wpdb, $numbering, $stock, $sales, $journal ),
		];
	}

	private function saleData(): array {
		return [
			'invoice_type'    => 'non_resmi',
			'sale_date'       => date( 'Y-m-d' ),
			'warehouse_id'    => 1,
			'cashier_user_id' => 1,
			'customer_id'     => 1,
			'items'           => [
				[ 'product_id' => 1, 'unit_id' => 1, 'qty' => 2, 'unit_price' => 50000, 'discount_amount' => 0 ],
			],
		];
	}

	private function test_journal_bumps_accounting_once_replay_does_not(): void {
		$svc     = $this->seedAccountingAndMaster();
		$journal = $svc['journal'];
		$lines   = [
			[ 'account_code' => '1101', 'debit' => 100000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 100000 ],
		];

		$posted = $journal->post( 'manual', 991, date( 'Y-m-d' ), $lines, 'Jurnal uji sinkron', 1 );
		assert( DataVersion::get( 'accounting' ) === 1, 'Jurnal baru harus menaikkan accounting tepat sekali.' );
		assert( count( $this->eventsOf( 'accounting' ) ) === 1, 'Jurnal baru harus menghasilkan tepat satu peristiwa accounting.' );

		$journal->post( 'manual', 991, date( 'Y-m-d' ), $lines, 'Jurnal uji sinkron', 1 );
		assert( DataVersion::get( 'accounting' ) === 1, 'Replay post jurnal tidak boleh bump.' );

		$journal->reverse( (int) $posted['id'], date( 'Y-m-d' ), 'Pembalik uji sinkron', 1 );
		assert( DataVersion::get( 'accounting' ) === 2, 'Jurnal pembalik baru harus menaikkan accounting tepat sekali.' );

		$journal->reverse( (int) $posted['id'], date( 'Y-m-d' ), 'Pembalik uji sinkron', 1 );
		assert( DataVersion::get( 'accounting' ) === 2, 'Replay reverse jurnal tidak boleh bump.' );
		echo "  [PASS] test_journal_bumps_accounting_once_replay_does_not\n";
	}

	private function test_downstream_sale_return_void_receipt_supplier_payment(): void {
		$svc = $this->seedAccountingAndMaster();

		// Publish antrean kasir (0.17.89): sales + accounting
		// tepat +1, stock belum bergerak (barang belum keluar).
		$sale_id = $svc['sales']->createDraft( $this->saleData() );
		$this->clearSync();
		$svc['sales']->publish( $sale_id );
		assert( DataVersion::get( 'sales' ) === 1, 'Publish harus menaikkan sales tepat sekali.' );
		assert( DataVersion::get( 'stock' ) === 0, 'Publish antrean kasir tidak menaikkan stock.' );
		assert( DataVersion::get( 'accounting' ) === 1, 'Publish harus menaikkan accounting tepat sekali (hilir jurnal).' );

		// Pembayaran + replay idempoten.
		$this->clearSync();
		$payment = [ 'method' => 'tunai', 'amount' => 100000, 'created_by' => 1, 'idempotency_key' => 'sync-pay-001' ];
		$svc['sales']->addPayment( $sale_id, $payment );
		assert( DataVersion::get( 'sales' ) === 1 && DataVersion::get( 'accounting' ) === 1 && DataVersion::get( 'stock' ) === 1, 'Pembayaran lunas harus menaikkan sales+accounting+stock tepat sekali (stok keluar).' );
		$svc['sales']->addPayment( $sale_id, $payment );
		assert( DataVersion::get( 'sales' ) === 1 && DataVersion::get( 'accounting' ) === 1 && DataVersion::get( 'stock' ) === 1, 'Replay pembayaran tidak boleh bump.' );

		// Retur tukar (T1: lunas tukar saja) + replay idempoten:
		// sales + stock + accounting +1.
		$item_id = (int) $svc['sales']->getItems( $sale_id )[0]['id'];
		$this->clearSync();
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		$return_data = [
			'sale_id'         => $sale_id,
			'return_date'     => $today,
			'created_by'      => 1,
			'reason'          => 'Barang cacat',
			'idempotency_key' => 'sync-ret-001',
			'items'           => [ [ 'sale_item_id' => $item_id, 'qty' => 1, 'condition' => 'baik' ] ],
			'replacements'    => [ [ 'product_id' => 1, 'qty' => 1 ] ],
		];
		$svc['returns']->createExchange( $return_data );
		assert( DataVersion::get( 'sales' ) === 1, 'Retur harus menaikkan sales tepat sekali.' );
		assert( DataVersion::get( 'stock' ) === 1, 'Retur barang baik harus menaikkan stock tepat sekali (hilir).' );
		assert( DataVersion::get( 'accounting' ) === 1, 'Retur harus menaikkan accounting tepat sekali (hilir jurnal).' );
		$svc['returns']->createExchange( $return_data );
		assert( DataVersion::get( 'sales' ) === 1 && DataVersion::get( 'stock' ) === 1 && DataVersion::get( 'accounting' ) === 1, 'Replay retur tidak boleh bump.' );

		// Void penjualan terbit lain: sales + stock + accounting +1
		// (jurnal pembalik penjualan+pembayaran digabung satu kenaikan).
		$sale2 = $svc['sales']->createDraft( $this->saleData() );
		$svc['sales']->publish( $sale2 );
		// 0.17.91: void hanya atas penjualan antrean kasir (stok
		// belum keluar) — tidak ada stok yang dibalik, jadi stock
		// TIDAK bump; sales + accounting (jurnal pembalik penjualan)
		// tetap naik tepat sekali.
		$this->clearSync();
		$svc['sales']->void( $sale2, 'Salah input harga', 1 );
		assert( DataVersion::get( 'sales' ) === 1, 'Void harus menaikkan sales tepat sekali.' );
		assert( DataVersion::get( 'stock' ) === 0, 'Void antrean kasir tidak boleh menaikkan stock (belum ada stok keluar).' );
		assert( DataVersion::get( 'accounting' ) === 1, 'Void harus menaikkan accounting tepat sekali (hilir jurnal pembalik).' );

		// Penerimaan barang: purchasing + stock + accounting +1.
		$po_id = $svc['po']->createDraft( [
			'supplier_id'  => 1,
			'warehouse_id' => 1,
			'po_date'      => date( 'Y-m-d' ),
			'items'        => [ [ 'product_id' => 1, 'unit_id' => 1, 'qty_ordered' => 10, 'unit_cost' => 50000 ] ],
		] );
		$svc['po']->approve( $po_id );
		$po_item = (int) $svc['po']->getItems( $po_id )[0]['id'];
		$this->clearSync();
		$svc['gr']->receive( $po_id, [ [ 'po_item_id' => $po_item, 'qty_received' => 4 ] ], 1 );
		assert( DataVersion::get( 'purchasing' ) === 1, 'Penerimaan barang harus menaikkan purchasing tepat sekali.' );
		assert( DataVersion::get( 'stock' ) === 1, 'Penerimaan barang harus menaikkan stock tepat sekali (hilir).' );
		assert( DataVersion::get( 'accounting' ) === 1, 'Penerimaan barang harus menaikkan accounting tepat sekali (hilir jurnal).' );

		// Pembayaran supplier: purchasing + accounting +1, peristiwa
		// accounting spesifik (bukan generik jurnal) dan tepat satu.
		$this->clearSync();
		$supplier_payment = [ 'amount' => 50000, 'method' => 'tunai', 'created_by' => 1, 'idempotency_key' => 'sync-sup-001' ];
		$svc['pay']->recordPayment( $po_id, $supplier_payment );
		assert( DataVersion::get( 'purchasing' ) === 1 && DataVersion::get( 'accounting' ) === 1, 'Pembayaran supplier harus menaikkan purchasing+accounting tepat sekali.' );
		$accounting_events = $this->eventsOf( 'accounting' );
		assert( count( $accounting_events ) === 1, 'Pembayaran supplier harus menghasilkan tepat satu peristiwa accounting.' );
		assert( ! str_contains( $accounting_events[0]['message'], ChangeLog::generic_message( 'accounting' ) ), 'Peristiwa accounting spesifik harus menang atas generik jurnal.' );
		$svc['pay']->recordPayment( $po_id, $supplier_payment );
		assert( DataVersion::get( 'purchasing' ) === 1 && DataVersion::get( 'accounting' ) === 1, 'Replay pembayaran supplier tidak boleh bump.' );
		echo "  [PASS] test_downstream_sale_return_void_receipt_supplier_payment\n";
	}

	private function test_payroll_lock_bumps_accounting_once(): void {
		global $wpdb;
		$this->resetState();
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_012_Payroll( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_014_PayrollComponents( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_027_PayrollDeductionAccounts( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$journal   = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$payroll   = new PayrollService( $wpdb, $journal );
		$employees = new EmployeeRepository( $wpdb );
		$employees->create( [ 'name' => 'Karyawan Sinkron', 'position' => 'Kenek', 'base_salary' => 2000000 ] );
		$payroll->process( '2026-12', 1 );

		$this->clearSync();
		$payroll->lock( '2026-12', 1 );
		assert( DataVersion::get( 'payroll' ) === 1, 'Kunci payroll harus menaikkan payroll tepat sekali.' );
		assert( DataVersion::get( 'accounting' ) === 1, 'Kunci payroll harus menaikkan accounting tepat sekali (hilir jurnal).' );
		assert( count( $this->eventsOf( 'accounting' ) ) === 1, 'Kunci payroll harus menghasilkan tepat satu peristiwa accounting.' );
		echo "  [PASS] test_payroll_lock_bumps_accounting_once\n";
	}

	// ── Jalur yang dulu tanpa bump ───────────────────────────────────────

	private function test_missing_paths_shift_barcode_position(): void {
		global $wpdb;
		$this->resetState();

		$shifts   = new ShiftService( $wpdb );
		$shift_id = $shifts->open( 7, 1, 100000 );
		assert( DataVersion::get( 'sales' ) === 1, 'Buka shift harus menaikkan sales.' );
		assert( str_contains( $this->eventsOf( 'sales' )[0]['message'], 'Shift kasir dibuka' ), 'Peristiwa buka shift harus spesifik.' );
		$shifts->close( $shift_id, 150000, '', 7 );
		assert( DataVersion::get( 'sales' ) === 2, 'Tutup shift harus menaikkan sales lagi.' );
		assert( str_contains( $this->eventsOf( 'sales' )[1]['message'], 'Shift kasir ditutup' ), 'Peristiwa tutup shift harus spesifik.' );

		$barcodes   = new BarcodeService();
		$barcode_id = $barcodes->create( 'Toko Utama', 'SBTOKO-E5F60718293A4B5C' );
		assert( DataVersion::get( 'hr' ) === 1, 'Buat barcode harus menaikkan hr.' );
		$barcodes->update( $barcode_id, [ 'name' => 'Toko Utama Baru' ] );
		assert( DataVersion::get( 'hr' ) === 2, 'Ubah barcode harus menaikkan hr.' );
		$barcodes->delete( $barcode_id );
		assert( DataVersion::get( 'hr' ) === 3, 'Hapus barcode harus menaikkan hr.' );

		$positions   = new PositionRepository();
		$position_id = $positions->create( 'Jabatan Sinkron', null, false );
		assert( DataVersion::get( 'hr' ) === 4, 'Buat jabatan harus menaikkan hr.' );
		$positions->update( $position_id, 'Jabatan Sinkron Baru', null );
		assert( DataVersion::get( 'hr' ) === 5, 'Ubah jabatan harus menaikkan hr.' );
		$positions->delete( $position_id );
		assert( DataVersion::get( 'hr' ) === 6, 'Hapus jabatan harus menaikkan hr.' );
		echo "  [PASS] test_missing_paths_shift_barcode_position\n";
	}

	private function test_role_change_settings_supplier_and_leave_bump_after_write(): void {
		global $wpdb;
		$this->resetState();

		// Pengaturan tanpa perubahan: tidak ditulis, tidak bump.
		assert( SettingsRepository::update( [ 'store_name' => 'Sagara Baja' ] ) === false, 'Pengaturan yang sama harus mengembalikan false.' );
		assert( DataVersion::get( 'settings' ) === 0, 'Pengaturan tanpa perubahan tidak boleh bump.' );
		assert( SettingsRepository::update( [ 'store_name' => 'Sagara Baja Sinkron' ] ) === true, 'Pengaturan berubah harus tersimpan.' );
		assert( DataVersion::get( 'settings' ) === 1, 'Pengaturan berubah harus menaikkan settings tepat sekali.' );
		assert( SettingsRepository::update( [ 'store_name' => 'Sagara Baja Sinkron' ] ) === false, 'Simpan ulang nilai sama harus false.' );
		assert( DataVersion::get( 'settings' ) === 1, 'Simpan ulang nilai sama tidak boleh bump.' );

		// Ganti peran: simpan himpunan sama tidak bump, berubah bump.
		$this->clearSync();
		$GLOBALS['_mock_caps']  = [ 'sb_manage_settings' => true ];
		$GLOBALS['_mock_users'] = [ 2 => [ 'display_name' => 'User 2', 'user_login' => 'user2', 'roles' => [ 'sb_cashier' ] ] ];
		$_POST = [
			UserRolesAdmin::NONCE_FIELD => wp_create_nonce( UserRolesAdmin::NONCE_ACTION ),
			UserRolesAdmin::FIELD       => [ 'sb_cashier' ],
		];
		UserRolesAdmin::handle_save_roles( 2 );
		assert( DataVersion::get( 'settings' ) === 0, 'Simpan peran yang sama tidak boleh bump settings.' );
		$_POST = [
			UserRolesAdmin::NONCE_FIELD => wp_create_nonce( UserRolesAdmin::NONCE_ACTION ),
			UserRolesAdmin::FIELD       => [ 'sb_cashier', 'sb_employee' ],
		];
		UserRolesAdmin::handle_save_roles( 2 );
		assert( DataVersion::get( 'settings' ) === 1, 'Perubahan peran harus menaikkan settings tepat sekali.' );

		// Supplier: ubah + nonaktifkan bump sesudah tulis.
		$wpdb->insert( $wpdb->prefix . 'sb_suppliers', [
			'id' => 1, 'code' => 'SUP-001', 'name' => 'PT Lama', 'phone' => '021-1', 'is_active' => 1,
		] );
		$suppliers = new SupplierRepository( $wpdb );
		$this->clearSync();
		$suppliers->update( 1, [ 'name' => 'PT Baru' ] );
		assert( DataVersion::get( 'purchasing' ) === 1, 'Ubah supplier harus menaikkan purchasing.' );
		$suppliers->deactivate( 1 );
		assert( DataVersion::get( 'purchasing' ) === 2, 'Nonaktifkan supplier harus menaikkan purchasing.' );

		// Pengajuan izin: versi hr naik + satu peristiwa spesifik
		// (dulu bump-nya tidak terjangkau sesudah return).
		$employees   = new EmployeeRepository( $wpdb );
		$employee_id = $employees->create( [ 'name' => 'Karyawan Izin', 'position' => 'Kenek' ] );
		$this->clearSync();
		( new AttendanceService( $wpdb ) )->recordLeave( $employee_id, 'izin', '2026-12-07', '2026-12-07', 'Keperluan keluarga' );
		assert( DataVersion::get( 'hr' ) === 1, 'Pengajuan izin harus menaikkan hr tepat sekali.' );
		$hr_events = $this->eventsOf( 'hr' );
		assert( count( $hr_events ) === 1 && str_contains( $hr_events[0]['message'], 'Pengajuan izin' ), 'Pengajuan izin harus menghasilkan satu peristiwa spesifik.' );
		echo "  [PASS] test_role_change_settings_supplier_and_leave_bump_after_write\n";
	}

	private function test_opname_conversion_and_device_reset_bump(): void {
		global $wpdb;
		$this->resetState();
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 1, 'code' => 'BTG', 'name' => 'Batang' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_units', [ 'id' => 2, 'code' => 'IKT', 'name' => 'Ikat' ] );
		$wpdb->insert( $wpdb->prefix . 'sb_products', [
			'id' => 1, 'sku' => 'BJA-001', 'name' => 'Besi Beton Polos 8mm',
			'base_unit_id' => 1, 'status' => 'active',
		] );
		( new StockService( $wpdb ) )->add_stock( 1, 1, 50.0, 'initial_stock', 'SEED/SYNC-002', 1 );
		$this->clearSync();

		// Opname: draf bump, setuju tanpa selisih tetap bump.
		$opname    = new StockOpnameService( $wpdb );
		$opname_id = $opname->create_draft( 1, [ [ 'product_id' => 1, 'system_qty' => 50.0, 'physical_qty' => 50.0 ] ], 'Opname sinkron', 1 );
		assert( DataVersion::get( 'stock' ) === 1, 'Draf opname harus menaikkan stock.' );
		$opname->approve( $opname_id, 2 ); // T4: penyetuju != pembuat
		assert( DataVersion::get( 'stock' ) === 2, 'Setuju opname tanpa selisih tetap harus menaikkan stock.' );
		assert( DataVersion::get( 'accounting' ) === 0, 'Opname tanpa selisih tidak boleh menaikkan accounting.' );

		// Konversi satuan: buat + ubah bump, satuan sama tidak.
		$conversion = new UnitConversionService( $wpdb );
		assert( $conversion->register_conversion( 1, 1, 1.0 ) === true, 'Konversi satuan sama harus true.' );
		assert( DataVersion::get( 'stock' ) === 2, 'Konversi satuan sama tidak boleh bump.' );
		$conversion->register_conversion( 2, 1, 25.0 );
		assert( DataVersion::get( 'stock' ) === 3, 'Buat konversi satuan harus menaikkan stock.' );
		$conversion->register_conversion( 2, 1, 30.0 );
		assert( DataVersion::get( 'stock' ) === 4, 'Ubah konversi satuan harus menaikkan stock.' );

		// Lepas ikatan perangkat: bump hanya bila ada yang terhapus.
		$wpdb->insert( $wpdb->prefix . 'sb_employee_devices', [
			'employee_id' => 9, 'device_token_hash' => hash( 'sha256', 'dev-sync' ),
			'created_at' => '2026-12-01 07:00:00', 'last_seen_at' => '2026-12-01 07:00:00',
		] );
		$scan = new ScanService( $wpdb );
		assert( $scan->resetDevice( 9 ) === 1, 'Reset perangkat terikat harus menghapus satu baris.' );
		assert( DataVersion::get( 'hr' ) === 1, 'Reset perangkat harus menaikkan hr.' );
		assert( $scan->resetDevice( 9 ) === 0, 'Reset perangkat kosong harus menghapus nol baris.' );
		assert( DataVersion::get( 'hr' ) === 1, 'Reset perangkat kosong tidak boleh bump.' );
		echo "  [PASS] test_opname_conversion_and_device_reset_bump\n";
	}
}

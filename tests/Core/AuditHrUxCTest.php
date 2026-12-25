<?php
namespace SagaraBaja\Tests\Core;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Attendance\Services\BarcodeService;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend;
use SagaraBaja\Modules\Sales\Frontend\PosFrontend;
use SagaraBaja\Modules\Sales\Frontend\SalesFrontend;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Services\SalesTargetService;

/**
 * Audit sisa Kelompok C (HR/UX, 25 Des 2026): perangkat absensi
 * satu karyawan, barcode acak aman, cookie sesudah scan berhasil,
 * SbTime untuk default periode, notifikasi target ber-audience,
 * kartu penjualan Marketing miliknya, data POS/master pelanggan
 * dibatasi, rekap/izin hanya milik sendiri, angka desimal persis,
 * label status manusiawi, gaji pokok hanya cap penggajian.
 */
class AuditHrUxCTest {

	private const BARCODE = 'SBTOKO-9F3A7C1E8B2D4056';

	public function run(): void {
		$this->test_device_one_employee_and_admin_qr();
		$this->test_barcode_strong_and_legacy();
		$this->test_cookie_only_after_successful_scan();
		$this->test_sbtime_defaults();
		$this->test_target_notification_audience();
		$this->test_dashboard_marketing_own_sales();
		$this->test_pos_customer_terms_and_master();
		$this->test_recap_and_leaves_own_only();
		$this->test_numbers_exact();
		$this->test_status_labels();
		$this->test_base_salary_payroll_cap_only();
		$this->resetGlobals();
	}

	private function resetGlobals(): void {
		$GLOBALS['_mock_caps']            = [];
		$GLOBALS['_mock_current_user_id'] = 1;
		$GLOBALS['_mock_users']           = [];
		unset( $GLOBALS['_mock_current_roles'] );
		$GLOBALS['_mock_logged_in'] = true;
		$_POST = [];
		$_GET  = [];
	}

	private function setCaps( array $caps ): void {
		$GLOBALS['_mock_caps'] = array_fill_keys( $caps, true );
	}

	private function source( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative );
	}

	private function test_device_one_employee_and_admin_qr(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$employees = new EmployeeRepository();
		$barcodes  = new BarcodeService();
		$scan      = new ScanService();
		$a = $employees->create( [ 'name' => 'Karyawan Perangkat A', 'position' => 'Kenek' ] );
		$b = $employees->create( [ 'name' => 'Karyawan Perangkat B', 'position' => 'Driver' ] );
		$c = $employees->create( [ 'name' => 'Karyawan Perangkat C', 'position' => 'Gudang' ] );
		$barcodes->create( 'Toko Utama', self::BARCODE );

		$in = $scan->scanCheckIn( $a, self::BARCODE, 'token-hp-sama', '2026-12-21 07:30:00' );
		assert( $in['action'] === 'check_in', 'Scan mandiri pertama harus masuk + mengikat perangkat.' );
		assert( $scan->hasDevice( $a ), 'Perangkat karyawan A harus terikat sesudah scan berhasil.' );

		// Token/browser yang sama untuk karyawan lain ditolak.
		try {
			$scan->scanCheckIn( $b, self::BARCODE, 'token-hp-sama', '2026-12-21 07:35:00' );
			assert( false, 'Satu perangkat tidak boleh dipakai karyawan kedua.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), 'Satu perangkat hanya untuk satu karyawan' ), 'Pesan penolakan perangkat bersama harus jelas.' );
		}
		assert( ! $scan->hasDevice( $b ), 'Karyawan B tidak boleh ikut terikat ke perangkat A.' );

		// Pemilik perangkat tetap bisa pulang dengan token sama.
		$out = $scan->scanCheckIn( $a, self::BARCODE, 'token-hp-sama', '2026-12-21 17:00:00' );
		assert( $out['action'] === 'check_out', 'Pemilik perangkat tetap bisa scan pulang.' );

		// Alur sah kasir/admin memindai QR banyak karyawan: tanpa
		// ikatan perangkat, B dan C tetap bisa dicatat.
		$code_b = (string) $employees->find( $b )['qr_code'];
		$code_c = (string) $employees->find( $c )['qr_code'];
		$rb = $scan->adminScanQr( $code_b, '2026-12-21 07:40:00' );
		$rc = $scan->adminScanQr( $code_c, '2026-12-21 07:41:00' );
		assert( $rb['action'] === 'check_in' && $rc['action'] === 'check_in', 'Kasir/admin sah memindai QR banyak karyawan.' );
		assert( ! $scan->hasDevice( $b ) && ! $scan->hasDevice( $c ), 'Scan QR kasir/admin tidak mengikat perangkat siapa pun.' );

		// Manajer memindai barcode atas nama orang lain
		// ($bindDevice=false): tidak ditolak ikatan HP karyawan dan
		// tidak mengikat perangkat manajer ke karyawan itu.
		$d = $employees->create( [ 'name' => 'Karyawan Perangkat D', 'position' => 'Kenek' ] );
		$scan->scanCheckIn( $d, self::BARCODE, 'token-hp-d', '2026-12-21 07:30:00' );
		$rd = $scan->scanCheckIn( $d, self::BARCODE, 'token-browser-manajer', '2026-12-21 17:00:00', false );
		assert( $rd['action'] === 'check_out', 'Scan manajer atas nama karyawan lain harus jalan tanpa ikatan perangkat.' );
		$device_d = $scan->findDevice( $d );
		assert( $device_d !== null && hash_equals( (string) $device_d['device_token_hash'], hash( 'sha256', 'token-hp-d' ) ), 'Ikatan perangkat karyawan tidak boleh tertimpa perangkat manajer.' );
		echo "  [PASS] test_device_one_employee_and_admin_qr\n";
	}

	private function test_barcode_strong_and_legacy(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$barcodes  = new BarcodeService();
		$employees = new EmployeeRepository();
		$scan      = new ScanService();

		foreach ( [ 'BC-1', 'BC-TOKO-01', 'barcode-toko', 'aaaaaaaaaaaaaaaa1', '1234567890123456' ] as $weak ) {
			try {
				$barcodes->create( 'Lemah', $weak );
				assert( false, "Barcode lemah {$weak} harus ditolak." );
			} catch ( \InvalidArgumentException $e ) {
				assert( str_contains( $e->getMessage(), 'terlalu lemah' ), 'Pesan barcode lemah harus jelas.' );
			}
		}
		$generated = BarcodeService::generateValue();
		assert( preg_match( '/^SBTOKO-[0-9A-F]{24}$/', $generated ) === 1, 'Nilai barcode hasil generate harus acak 24 hex.' );
		$id = $barcodes->create( 'Toko Acak', $generated );
		assert( $id > 0 && $barcodes->findByValue( $generated ) !== null, 'Barcode hasil generate harus diterima.' );
		assert( BarcodeService::generateValue() !== BarcodeService::generateValue(), 'Nilai generate harus acak, bukan tetap.' );

		// Barcode lama lemah yang sudah ada tetap bisa scan dan
		// ganti nama saja; mengganti nilainya wajib kuat.
		$wpdb->insert( $wpdb->prefix . 'sb_barcodes', [
			'name' => 'Barcode Lama', 'value' => 'BC-LEGACY',
			'latitude' => null, 'longitude' => null, 'radius' => 0,
			'created_at' => '2026-12-01 07:00:00', 'updated_at' => '2026-12-01 07:00:00',
		] );
		$legacy = $barcodes->findByValue( 'BC-LEGACY' );
		assert( $legacy !== null, 'Barcode lama harus tetap ditemukan untuk scan.' );
		$emp = $employees->create( [ 'name' => 'Karyawan Legacy', 'position' => 'Kenek' ] );
		$r = $scan->scanCheckIn( $emp, 'BC-LEGACY', 'token-legacy', '2026-12-21 07:30:00' );
		assert( $r['action'] === 'check_in', 'Barcode lama lemah tetap bisa dipakai scan.' );
		$barcodes->update( (int) $legacy['id'], [ 'name' => 'Barcode Lama Diganti Nama', 'value' => 'BC-LEGACY' ] );
		assert( $barcodes->find( (int) $legacy['id'] )['name'] === 'Barcode Lama Diganti Nama', 'Ganti nama barcode lama dengan nilai sama harus boleh.' );
		try {
			$barcodes->update( (int) $legacy['id'], [ 'value' => 'BC-BARU-LEMAH' ] );
			assert( false, 'Mengganti nilai barcode ke nilai lemah harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		// Nilai barcode rahasia tidak masuk audit log.
		$admin = $this->source( 'modules/attendance/Admin/AttendanceAdmin.php' );
		assert( ! preg_match( "/AuditLogger::log\\( 'barcode_(create|update)'[^;]*'value'/", $admin ), 'Audit log barcode tidak boleh memuat nilai barcode.' );
		echo "  [PASS] test_barcode_strong_and_legacy\n";
	}

	private function test_cookie_only_after_successful_scan(): void {
		$admin = $this->source( 'modules/attendance/Admin/AttendanceAdmin.php' );
		$start = strpos( $admin, 'function handle_scan' );
		$end   = strpos( $admin, 'function handle_admin_qr_scan' );
		assert( $start !== false && $end !== false && $end > $start, 'handle_scan harus ditemukan.' );
		$segment = substr( $admin, $start, $end - $start );
		$scan_pos   = strpos( $segment, 'scanCheckIn(' );
		$cookie_pos = strpos( $segment, 'setcookie(' );
		assert( $scan_pos !== false && $cookie_pos !== false && $cookie_pos > $scan_pos, 'Cookie token perangkat hanya boleh diterbitkan sesudah scanCheckIn berhasil.' );
		assert( str_contains( $segment, '$bind_device' ), 'Scan atas nama orang lain tidak menerbitkan cookie perangkat.' );
		echo "  [PASS] test_cookie_only_after_successful_scan\n";
	}

	private function test_sbtime_defaults(): void {
		$checks = [
			'modules/dashboard/Frontend/DashboardFrontend.php' => [ "SbTime::format( 'Y-m' )", "SbTime::format( 'Y-m-01' )", 'SbTime::today()' ],
			'modules/hr/Frontend/HrFrontend.php'               => [ "SbTime::format( 'Y-m' )" ],
			'modules/payroll/Frontend/PayrollFrontend.php'     => [ "SbTime::format( 'Y-m' )", 'SbTime::today()' ],
			'modules/sales/Frontend/PosFrontend.php'           => [ "substr( (string) \$shift['opened_at'], 11, 5 )" ],
			'core/SelfTest/SelfTestRunner.php'                 => [ 'SbTime::today()', "SbTime::format( 'Y-m' )" ],
		];
		foreach ( $checks as $file => $needles ) {
			$src = $this->source( $file );
			foreach ( $needles as $needle ) {
				assert( str_contains( $src, $needle ), "{$file} harus memakai {$needle}." );
			}
			assert( ! str_contains( $src, "date( 'Y-m' )" ) && ! str_contains( $src, "date( 'Y-m-d' )" ), "{$file} tidak boleh default periode/tanggal dari date() UTC." );
		}
		// kasbon_approved_at sudah SbTime sejak 0.17.96 — verifikasi tetap.
		$sales = $this->source( 'modules/sales/Frontend/SalesFrontend.php' );
		assert( preg_match( "/'kasbon_approved_at'\\s*=>\\s*SbTime::now\\(\\)/", $sales ) === 1, 'kasbon_approved_at harus SbTime::now().' );
		echo "  [PASS] test_sbtime_defaults\n";
	}

	private function test_target_notification_audience(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$GLOBALS['_mock_options'] = [];
		ChangeLog::reset_request_state();

		( new SalesTargetService() )->setTarget( 42, '2026-12', 10000000, 10.0, 1 );
		$events = ChangeLog::since( 0 );
		$target_events = array_values( array_filter( $events, static fn( $e ) => str_contains( (string) $e['message'], 'Target penjualan Marketing' ) ) );
		assert( count( $target_events ) === 1, 'Satu notifikasi target harus tercatat.' );
		$event = $target_events[0];
		assert( ( $event['audience_user_ids'] ?? [] ) === [ 42 ], 'Audience notifikasi target harus Marketing bersangkutan.' );
		assert( ( $event['audience_caps'] ?? [] ) === [ Capabilities::MANAGE_SALES_TARGET ], 'Audience cap notifikasi target harus Ramdan.' );
		$shape = ChangeLog::client_shape( $event );
		assert( ! isset( $shape['audience_user_ids'] ) && ! isset( $shape['audience_caps'] ), 'Audience tidak boleh dikirim ke klien.' );

		$visible_for = function ( int $uid, array $caps ): bool {
			$GLOBALS['_mock_current_user_id'] = $uid;
			$this->setCaps( $caps );
			foreach ( ChangeLog::visible_since( 0 ) as $e ) {
				if ( str_contains( (string) $e['message'], 'Target penjualan Marketing' ) ) {
					return true;
				}
			}
			return false;
		};
		assert( $visible_for( 42, [ 'sb_view_sales' ] ), 'Marketing bersangkutan melihat notifikasi targetnya.' );
		assert( $visible_for( 1, [ 'sb_view_sales', Capabilities::MANAGE_SALES_TARGET ] ), 'Ramdan melihat notifikasi target.' );
		assert( ! $visible_for( 43, [ 'sb_view_sales' ] ), 'Marketing lain tidak melihat nominal target rekannya.' );
		assert( ! $visible_for( 44, [ 'sb_view_sales', 'sb_process_sale' ] ), 'Kasir tidak melihat nominal target/bonus Marketing.' );

		// Peristiwa lama tanpa audience: hanya Ramdan.
		ChangeLog::record( 'sales', 'Target penjualan Marketing periode 2026-11 diatur Ramdan: Rp 9.000.000, bonus 5% dari kelebihan.' );
		assert( $visible_for( 1, [ 'sb_view_sales', Capabilities::MANAGE_SALES_TARGET ] ), 'Ramdan melihat peristiwa target lama.' );
		$GLOBALS['_mock_current_user_id'] = 42;
		$this->setCaps( [ 'sb_view_sales' ] );
		$legacy_visible = false;
		foreach ( ChangeLog::visible_since( 0 ) as $e ) {
			if ( str_contains( (string) $e['message'], '2026-11' ) ) {
				$legacy_visible = true;
			}
		}
		assert( ! $legacy_visible, 'Peristiwa target lama tanpa audience tidak bocor ke Marketing/kasir.' );

		// Peristiwa modul biasa tanpa audience tetap aturan lama.
		ChangeLog::record( 'sales', 'Data Penjualan diperbarui.' );
		$GLOBALS['_mock_current_user_id'] = 44;
		$this->setCaps( [ 'sb_view_sales' ] );
		$generic = false;
		foreach ( ChangeLog::visible_since( 0 ) as $e ) {
			if ( str_contains( (string) $e['message'], 'Data Penjualan diperbarui' ) ) {
				$generic = true;
			}
		}
		assert( $generic, 'Peristiwa penjualan biasa tetap terlihat pemegang cap penjualan.' );
		echo "  [PASS] test_target_notification_audience\n";
	}

	private function test_dashboard_marketing_own_sales(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$today = SbTime::today();
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 1, 'doc_number' => 'NOT-1', 'sale_date' => $today, 'status' => 'lunas', 'grand_total' => 100000, 'created_by' => 42, 'cashier_user_id' => 44 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 2, 'doc_number' => 'NOT-2', 'sale_date' => $today, 'status' => 'terbit', 'grand_total' => 50000, 'created_by' => 43, 'cashier_user_id' => 44 ] );
		$wpdb->insert( $wpdb->prefix . 'sb_sales', [ 'id' => 3, 'doc_number' => 'NOT-3', 'sale_date' => $today, 'status' => 'draft', 'grand_total' => 999999, 'created_by' => 42, 'cashier_user_id' => 44 ] );

		// Marketing merangkap cap kasir/proses: tetap hanya miliknya.
		$GLOBALS['_mock_current_user_id'] = 42;
		$GLOBALS['_mock_users'] = [ 42 => [ 'display_name' => 'Marketing A', 'roles' => [ 'sb_marketing', 'sb_cashier' ] ] ];
		$this->setCaps( [ 'sb_create_sales', 'sb_process_sale', 'sb_view_sales' ] );
		assert( DashboardFrontend::is_marketing_sales_scope(), 'Marketing merangkap kasir tetap scope Marketing.' );
		$sum = DashboardFrontend::sales_today_summary();
		assert( $sum['count'] === 1 && $sum['total'] === 100000, "Kartu Marketing harus 1 dokumen Rp100.000 miliknya. Dapat {$sum['count']}/{$sum['total']}." );

		// Kasir murni: total toko.
		$GLOBALS['_mock_current_user_id'] = 44;
		$GLOBALS['_mock_users'] = [ 44 => [ 'display_name' => 'Kasir', 'roles' => [ 'sb_cashier' ] ] ];
		$this->setCaps( [ 'sb_process_sale', 'sb_view_sales' ] );
		$sum = DashboardFrontend::sales_today_summary();
		assert( $sum['count'] === 2 && $sum['total'] === 150000, 'Kasir murni melihat total toko terbit/lunas.' );

		// Owner merangkap Marketing: total toko.
		$GLOBALS['_mock_current_user_id'] = 1;
		$GLOBALS['_mock_users'] = [ 1 => [ 'display_name' => 'Ramdan', 'roles' => [ 'sb_owner', 'sb_marketing' ] ] ];
		$this->setCaps( [ 'sb_create_sales', 'sb_process_sale', 'sb_view_sales', 'manage_options' ] );
		$sum = DashboardFrontend::sales_today_summary();
		assert( $sum['count'] === 2 && $sum['total'] === 150000, 'Owner melihat total toko.' );
		echo "  [PASS] test_dashboard_marketing_own_sales\n";
	}

	private function test_pos_customer_terms_and_master(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$repo = new CustomerRepository( $wpdb );
		$mitra = $repo->create( [ 'code' => 'PLG-MITRA', 'name' => 'Mitra Uji', 'credit_limit' => 777000000, 'is_special' => 1, 'discount_pct' => 7.5 ] );
		$biasa = $repo->create( [ 'code' => 'PLG-BIASA', 'name' => 'Biasa Uji', 'credit_limit' => 123000000, 'is_special' => 0, 'discount_pct' => 0 ] );

		// HTML POS tidak dump credit_limit / persen semua pelanggan.
		$pos = $this->source( 'modules/sales/Frontend/PosFrontend.php' );
		assert( ! str_contains( $pos, 'data-limit' ), 'POS tidak boleh mencetak data-limit.' );
		assert( ! str_contains( $pos, 'data-discount-pct' ), 'POS tidak boleh mencetak data-discount-pct semua pelanggan.' );
		assert( str_contains( $pos, 'SELECT id, code, name, is_special FROM' ), 'Query pelanggan POS tidak mengambil credit_limit/discount_pct.' );
		assert( str_contains( $pos, 'Mitra, diskon otomatis' ), 'Label Mitra POS tanpa persen.' );

		// Endpoint per pelanggan terpilih.
		$this->setCaps( [ Capabilities::CREATE_SALES ] );
		$terms = PosFrontend::processCustomerTerms( [ 'customer_id' => $mitra ] );
		assert( $terms['is_special'] === true && $terms['discount_pct'] === 7.5, 'Persen Mitra terpilih harus persis 7,5.' );
		assert( ! isset( $terms['credit_limit'] ), 'Endpoint syarat pelanggan tidak mengembalikan credit_limit.' );
		$terms = PosFrontend::processCustomerTerms( [ 'customer_id' => $biasa ] );
		assert( $terms['is_special'] === false && $terms['discount_pct'] === 0.0, 'Pelanggan biasa persen 0.' );
		$this->setCaps( [] );
		try {
			PosFrontend::processCustomerTerms( [ 'customer_id' => $mitra ] );
			assert( false, 'User tanpa hak POS tidak boleh mengambil persen Mitra.' );
		} catch ( \RuntimeException $e ) {
			assert( true );
		}

		// Master pelanggan: simpan oleh non-pemegang cap
		// mempertahankan credit/diskon lama walau POST mencoba ubah.
		$GLOBALS['_mock_current_user_id'] = 44;
		$GLOBALS['_mock_users'] = [ 44 => [ 'display_name' => 'Kasir', 'roles' => [ 'sb_cashier' ] ] ];
		$this->setCaps( [ 'sb_process_sale' ] );
		// Form baru tidak mengirim field sensitif sama sekali.
		SalesFrontend::processCustomerSave( [
			'customer_id' => $mitra, 'code' => 'PLG-MITRA', 'name' => 'Mitra Uji Baru Nama',
			'phone' => '0812', 'address' => 'Jl Uji', 'notes' => '',
		] );
		// POST buatan yang mencoba mengubahnya tetap ditolak.
		try {
			SalesFrontend::processCustomerSave( [
				'customer_id' => $mitra, 'code' => 'PLG-MITRA', 'name' => 'Mitra Uji Baru Nama',
				'phone' => '0812', 'address' => 'Jl Uji', 'notes' => '',
				'credit_limit' => 1, 'is_special' => '0', 'discount_pct' => 99,
			] );
			assert( false, 'Non-pemegang cap mengubah kredit/diskon harus ditolak.' );
		} catch ( \InvalidArgumentException $e ) {
			assert( true );
		}
		$after = $repo->find( $mitra );
		assert( (int) $after['credit_limit'] === 777000000, 'Batas kredit lama harus dipertahankan untuk non-pemegang cap.' );
		assert( (int) $after['is_special'] === 1 && (float) $after['discount_pct'] === 7.5, 'Jenis Mitra + diskon lama harus dipertahankan.' );
		assert( $after['name'] === 'Mitra Uji Baru Nama', 'Field biasa tetap bisa diubah kasir.' );

		// Pelanggan baru oleh non-pemegang cap: biasa, tanpa kredit/diskon.
		SalesFrontend::processCustomerSave( [
			'customer_id' => 0, 'code' => 'PLG-BARU', 'name' => 'Baru Uji',
			'phone' => '', 'address' => '', 'notes' => '',
		] );
		$baru = $repo->findByCode( 'PLG-BARU' );
		assert( $baru !== null && (int) $baru['credit_limit'] === 0 && (int) $baru['is_special'] === 0 && (float) $baru['discount_pct'] === 0.0, 'Pelanggan baru non-pemegang cap harus biasa tanpa kredit/diskon.' );

		$sales = $this->source( 'modules/sales/Frontend/SalesFrontend.php' );
		assert( str_contains( $sales, 'if ( $can_special ) : ?><th>Batas Kredit</th>' ), 'Kolom Batas Kredit master hanya pemegang cap.' );
		assert( ! str_contains( $sales, 'hidden" name="credit_limit"' ), 'Hidden credit_limit master harus hilang.' );
		assert( ! str_contains( $sales, 'hidden" name="discount_pct"' ), 'Hidden discount_pct master harus hilang.' );
		echo "  [PASS] test_pos_customer_terms_and_master\n";
	}

	private function test_recap_and_leaves_own_only(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$employees = new EmployeeRepository();
		$budi = $employees->create( [ 'name' => 'Budi Rekap', 'position' => 'Kasir', 'user_id' => 42 ] );
		$siti = $employees->create( [ 'name' => 'Siti Rekap', 'position' => 'Gudang', 'user_id' => 43 ] );
		foreach ( [ $budi, $siti ] as $eid ) {
			$wpdb->insert( $wpdb->prefix . 'sb_attendances', [
				'employee_id' => $eid, 'work_date' => '2026-12-21',
				'check_in' => '2026-12-21 07:30:00', 'check_out' => '2026-12-21 17:00:00',
				'status' => 'present', 'method' => 'qr',
			] );
			$wpdb->insert( $wpdb->prefix . 'sb_leaves', [
				'employee_id' => $eid, 'type' => 'izin',
				'start_date' => '2026-12-22', 'end_date' => '2026-12-22',
				'reason' => 'Keperluan ' . $eid, 'status' => 'diajukan',
			] );
		}

		// Karyawan biasa (tertaut Budi): hanya baris Budi.
		$GLOBALS['_mock_current_user_id'] = 42;
		$this->setCaps( [ Capabilities::RECORD_ATTENDANCE ] );
		$recap = HrFrontend::monthly_recap( 2026, 12 );
		assert( count( $recap ) === 1 && (int) $recap[0]['employee_id'] === $budi, 'Rekap karyawan biasa hanya miliknya.' );
		$leaves = HrFrontend::list_leaves();
		assert( count( $leaves ) === 1 && (int) $leaves[0]['employee_id'] === $budi, 'Daftar izin karyawan biasa hanya miliknya.' );
		assert( AttendanceAdmin::visible_employee_id() === $budi, 'visible_employee_id karyawan biasa = dirinya.' );

		// Kasir pemindai QR tanpa cap berhak: tetap hanya dirinya
		// (tidak tertaut = kosong), bukan rekap semua.
		$GLOBALS['_mock_current_user_id'] = 44;
		$this->setCaps( [ Capabilities::RECORD_ATTENDANCE, Capabilities::SCAN_EMPLOYEE_QR ] );
		assert( HrFrontend::monthly_recap( 2026, 12 ) === [], 'Kasir scan QR tidak otomatis mendapat rekap semua.' );
		assert( HrFrontend::list_leaves() === [], 'Kasir scan QR tidak otomatis mendapat izin semua.' );

		// Pihak berhak melihat semua.
		foreach ( [ Capabilities::VIEW_EMPLOYEES, Capabilities::MANAGE_EMPLOYEES, Capabilities::APPROVE_LEAVE ] as $cap ) {
			$GLOBALS['_mock_current_user_id'] = 1;
			$this->setCaps( [ $cap ] );
			assert( count( HrFrontend::monthly_recap( 2026, 12 ) ) === 2, "Pemegang {$cap} melihat rekap semua." );
			assert( count( HrFrontend::list_leaves() ) === 2, "Pemegang {$cap} melihat izin semua." );
			assert( AttendanceAdmin::visible_employee_id() === null, "Pemegang {$cap} visible = semua." );
		}
		echo "  [PASS] test_recap_and_leaves_own_only\n";
	}

	private function test_numbers_exact(): void {
		assert( MoneyFormat::qty( 2.5 ) === '2,5', 'Qty 2.5 harus tampil 2,5 bukan 3.' );
		assert( MoneyFormat::qty( 2.755 ) === '2,755', 'Qty 2.755 harus tampil 2,755 bukan 2,76.' );
		assert( MoneyFormat::qty( 1250.5 ) === '1.250,5', 'Qty 1250.5 harus tampil 1.250,5.' );
		assert( MoneyFormat::qty( 1000.0 ) === '1.000', 'Qty 1000 harus tampil 1.000.' );

		$script = MoneyFormat::script();
		assert( str_contains( $script, 'maximumFractionDigits: 4' ), 'formatDecimal JS harus 4 desimal.' );
		assert( ! str_contains( $script, 'maximumFractionDigits: 2' ), 'formatDecimal JS tidak boleh 2 desimal (membulatkan 2,755).' );
		assert( str_contains( $script, "pieces.slice(1).join('')" ), 'formatDecimalInput harus mempertahankan pecahan yang diketik.' );

		$pos = $this->source( 'modules/sales/Frontend/PosFrontend.php' );
		assert( str_contains( $pos, 'MoneyFormat::qty( $sb_available )' ), 'Stok tersedia POS memakai MoneyFormat::qty.' );
		assert( ! str_contains( $pos, 'number_format( $sb_available, 0 )' ), 'Stok POS tidak boleh dibulatkan ke bilangan bulat.' );
		$stock = $this->source( 'modules/inventory/Services/StockService.php' );
		assert( str_contains( $stock, 'return MoneyFormat::qty( $qty );' ), 'fmt_qty stok memakai MoneyFormat::qty.' );
		echo "  [PASS] test_numbers_exact\n";
	}

	private function test_status_labels(): void {
		assert( StatusLabel::label( 'draft' ) === 'Draf', 'draft -> Draf.' );
		assert( StatusLabel::label( 'terbit' ) === 'Terbit — menunggu kasir', 'terbit label manusiawi.' );
		assert( StatusLabel::label( 'lunas' ) === 'Lunas', 'lunas -> Lunas.' );
		assert( StatusLabel::label( 'void' ) === 'Dibatalkan (Void)', 'void label manusiawi.' );
		assert( StatusLabel::label( 'diajukan' ) === 'Menunggu keputusan', 'diajukan label manusiawi.' );
		assert( StatusLabel::label( 'terkunci' ) === 'Terkunci (final)', 'terkunci label manusiawi.' );
		assert( StatusLabel::label( 'pending_excused' ) === 'Menunggu persetujuan izin/cuti', 'pending_excused label manusiawi.' );
		assert( StatusLabel::label( 'status_baru_aneh' ) === 'Status Baru Aneh', 'Status tak dikenal tidak tampil snake_case mentah.' );
		assert( StatusLabel::label( '' ) === '-', 'Status kosong tampil strip.' );
		assert( AttendanceAdmin::status_label( 'present' ) === 'Hadir', 'Status absensi hadir.' );
		assert( AttendanceAdmin::status_label( 'aneh_sekali' ) === 'Aneh Sekali', 'Fallback status absensi manusiawi.' );
		echo "  [PASS] test_status_labels\n";
	}

	private function test_base_salary_payroll_cap_only(): void {
		global $wpdb;
		$wpdb->reset();
		$this->resetGlobals();
		$employees = new EmployeeRepository();
		$emp = $employees->create( [ 'name' => 'Karyawan Gaji', 'position' => 'Kasir', 'base_salary' => 3000000 ] );

		// Admin: MANAGE_EMPLOYEES saja tidak cukup.
		$this->setCaps( [ Capabilities::MANAGE_EMPLOYEES, Capabilities::VIEW_EMPLOYEES ] );
		try {
			PayrollFrontend::processSetSalary( [ 'employee_id' => $emp, 'base_salary' => 9000000 ] );
			assert( false, 'MANAGE_EMPLOYEES saja tidak boleh menetapkan gaji pokok.' );
		} catch ( \RuntimeException $e ) {
			assert( str_contains( $e->getMessage(), 'Hanya Ramdan' ), 'Penolakan gaji pokok harus jelas.' );
		}
		assert( (int) $employees->find( $emp )['base_salary'] === 3000000, 'Gaji pokok tidak berubah oleh Admin.' );

		// Ramdan: cap penggajian boleh.
		$this->setCaps( [ Capabilities::PROCESS_PAYROLL ] );
		PayrollFrontend::processSetSalary( [ 'employee_id' => $emp, 'base_salary' => 4500000 ] );
		assert( (int) $employees->find( $emp )['base_salary'] === 4500000, 'Pemegang PROCESS_PAYROLL menetapkan gaji pokok.' );

		// Handler wp-admin + render memakai cap yang sama.
		$admin = $this->source( 'modules/payroll/Admin/PayrollAdmin.php' );
		assert( str_contains( $admin, 'function handle_set_salary' ) && str_contains( $admin, 'Capabilities::PROCESS_PAYROLL' ), 'PayrollAdmin gaji pokok memakai PROCESS_PAYROLL.' );
		assert( ! str_contains( $admin, '$can_edit  = current_user_can( Capabilities::MANAGE_EMPLOYEES )' ), 'Form gaji pokok wp-admin tidak tampil untuk MANAGE_EMPLOYEES saja.' );
		echo "  [PASS] test_base_salary_payroll_cap_only\n";
	}
}

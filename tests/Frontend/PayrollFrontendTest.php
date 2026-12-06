<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_017_PayrollPayableAccount;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend;

/**
 * PayrollFrontendTest — halaman Penggajian front-end (Fase 2, 0.10.0).
 *
 * Data dibangun lewat repository/service asli (pola
 * PayrollServiceTest). Yang diuji: tamu → ajakan login; tanpa cap →
 * ditolak; pratinjau periode baru memuat hitungan + formulir proses
 * hanya untuk sb_process_payroll; alur kritis handler (proses → kunci
 * lewat PayrollService) menghasilkan draft lalu periode terkunci
 * dengan tautan slip; laporan penggajian tampil; pembuatan halaman
 * /penggajian/ idempoten; hook terdaftar.
 */
class PayrollFrontendTest {

	private string $period = '';

	public function run(): void {
		$this->setupData();
		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_preview_shows_items_and_process_form_gating();
		$this->test_process_and_lock_flow();
		$this->test_report_view();
		$this->test_register_hooks();
		$this->test_ensure_page_idempotent();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['period'], $_GET['view'] );
	}

	private function loginWithCaps( array $caps ): void {
		$GLOBALS['_mock_logged_in'] = true;
		$GLOBALS['_mock_caps']      = array_fill_keys( $caps, true );
	}

	private function setupData(): void {
		global $wpdb;
		$wpdb->reset();
		$GLOBALS['_mock_posts']    = [];
		$GLOBALS['_mock_post_seq'] = 100;
		$GLOBALS['_mock_options']  = [];
		$GLOBALS['_mock_filters']  = [];
		$this->resetState();

		// COA + akun Hutang Gaji untuk jurnal penguncian periode.
		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_017_PayrollPayableAccount( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$repo = new EmployeeRepository();
		$repo->create( [ 'name' => 'Karyawan A', 'position' => 'Kenek', 'base_salary' => 3000000 ] );
		$repo->create( [ 'name' => 'Karyawan B', 'position' => 'Driver', 'base_salary' => 2000000 ] );

		$this->period = date( 'Y-m' );
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = PayrollFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman penggajian.' );
		assert( ! str_contains( $html, 'Karyawan A' ), 'Tamu tidak boleh melihat data gaji.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_no_cap_access_denied(): void {
		$this->loginWithCaps( [ 'sb_view_sales', 'sb_process_sale' ] );
		$html = PayrollFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'Kasir tanpa sb_view_payroll harus ditolak.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	private function test_preview_shows_items_and_process_form_gating(): void {
		$this->loginWithCaps( [ 'sb_view_payroll' ] );
		$_GET['period'] = $this->period;
		$html = PayrollFrontend::render_shortcode();
		assert( str_contains( $html, 'Pratinjau' ), 'Periode baru harus tampil sebagai pratinjau.' );
		assert( str_contains( $html, 'Karyawan A' ) && str_contains( $html, 'Karyawan B' ), 'Pratinjau harus memuat hitungan kedua karyawan.' );
		assert( str_contains( $html, 'Rp 3.000.000' ), 'Pratinjau harus memuat gaji pokok Karyawan A.' );
		assert( ! str_contains( $html, 'sb_fe_payroll_process' ), 'Tanpa sb_process_payroll formulir proses TIDAK boleh tampil.' );

		$this->loginWithCaps( [ 'sb_view_payroll', 'sb_process_payroll' ] );
		$html = PayrollFrontend::render_shortcode();
		unset( $_GET['period'] );
		assert( str_contains( $html, 'sb_fe_payroll_process' ), 'Pemegang sb_process_payroll harus melihat formulir proses front-end.' );
		assert( str_contains( $html, 'sb_payroll_process_nonce' ), 'Formulir proses harus memakai nonce yang sama dengan back office.' );
		echo "  [PASS] test_preview_shows_items_and_process_form_gating\n";
	}

	private function test_process_and_lock_flow(): void {
		// Alur yang sama dengan handleProcess + handleLock front-end.
		$service = new PayrollService();
		$result  = $service->process( $this->period, 1 );
		assert( (int) $result['total_gross'] === 5000000, 'Total bruto draft harus Rp 5.000.000. Dapat: ' . $result['total_gross'] );

		$periods = PayrollFrontend::list_periods();
		assert( count( $periods ) === 1 && $periods[0]['status'] === 'draft', 'Daftar periode harus memuat draft baru.' );

		$this->loginWithCaps( [ 'sb_view_payroll', 'sb_process_payroll', 'sb_lock_payroll' ] );
		$_GET['period'] = $this->period;
		$html = PayrollFrontend::render_shortcode();
		assert( str_contains( $html, 'sb_fe_print_payslip' ), 'Detail draft harus memuat tautan cetak slip gaji front-end.' );
		assert( str_contains( $html, 'sb_fe_payroll_lock' ), 'Detail draft harus memuat formulir kunci untuk sb_lock_payroll.' );

		$locked = $service->lock( $this->period, 1 );
		assert( ! empty( $locked['journal_id'] ), 'Penguncian harus memposting jurnal gaji.' );
		$row = $service->findPeriod( $this->period );
		assert( $row !== null && $row['status'] === 'terkunci', 'Periode harus berstatus terkunci.' );

		$html = PayrollFrontend::render_shortcode();
		unset( $_GET['period'] );
		assert( ! str_contains( $html, 'sb_fe_payroll_lock' ), 'Periode terkunci tidak boleh menampilkan formulir kunci lagi.' );
		echo "  [PASS] test_process_and_lock_flow\n";
	}

	private function test_report_view(): void {
		$this->loginWithCaps( [ 'sb_view_payroll' ] );
		$_GET['view']   = 'report';
		$_GET['period'] = $this->period;
		$html = PayrollFrontend::render_shortcode();
		unset( $_GET['view'], $_GET['period'] );
		assert( str_contains( $html, 'Laporan Penggajian' ), 'Tampilan laporan penggajian harus tampil.' );
		assert( str_contains( $html, 'Kasbon Berjalan' ), 'Laporan harus memuat seksi kasbon berjalan.' );
		assert( str_contains( $html, 'Rp 5.000.000' ), 'Ringkasan laporan harus memuat total bruto periode.' );
		echo "  [PASS] test_report_view\n";
	}

	private function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		PayrollFrontend::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'shortcode:sb_payroll', $tags, true ), 'Shortcode [sb_payroll] harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_payroll_process', $tags, true ), 'Handler proses front-end harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_payroll_lock', $tags, true ), 'Handler kunci front-end harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_print_payslip', $tags, true ), 'Handler cetak slip front-end harus terdaftar.' );
		echo "  [PASS] test_register_hooks\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = PayrollFrontend::ensure_page();
		$second = PayrollFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page penggajian harus idempoten.' );
		assert( (int) get_option( PayrollFrontend::PAGE_OPTION ) === $first, 'Page id penggajian harus tersimpan di option.' );
		assert( str_contains( PayrollFrontend::page_url(), '/penggajian/' ), 'URL penggajian harus /penggajian/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_payroll]', 'Konten halaman harus shortcode [sb_payroll].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}

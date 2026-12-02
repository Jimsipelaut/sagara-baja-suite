<?php
namespace SagaraBaja\Tests\Frontend;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Database\Migrations\Migration_008_Accounting;
use SagaraBaja\Core\Database\Migrations\Migration_009_PeriodClose;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend;

/**
 * ReportsFrontendTest — halaman Pembukuan & Laporan front-end
 * (Fase 2, 0.10.0).
 *
 * Jurnal dibangun lewat JournalService asli di atas COA Migration_008.
 * Yang diuji: tamu → ajakan login; tanpa cap akuntansi → ditolak;
 * finance melihat laba rugi + jurnal + kas; seksi tutup periode hanya
 * untuk sb_close_period; umur piutang tampil; pembuatan halaman
 * /laporan/ idempoten; hook terdaftar.
 */
class ReportsFrontendTest {

	private string $journal_no = '';

	public function run(): void {
		$this->setupData();
		$this->test_guest_sees_login_invitation();
		$this->test_no_cap_access_denied();
		$this->test_finance_sees_reports_and_journals();
		$this->test_close_period_section_only_for_close_cap();
		$this->test_aging_view_renders();
		$this->test_register_hooks();
		$this->test_ensure_page_idempotent();
	}

	private function resetState(): void {
		$GLOBALS['_mock_caps']      = [];
		$GLOBALS['_mock_logged_in'] = false;
		unset( $_GET['report'], $_GET['account_id'], $_GET['from'], $_GET['to'], $_GET['as_of'] );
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

		( new Migration_008_Accounting( $wpdb, $wpdb->prefix . 'sb_' ) )->up();
		( new Migration_009_PeriodClose( $wpdb, $wpdb->prefix . 'sb_' ) )->up();

		$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
		$posted  = $journal->post( 'manual', 1, date( 'Y-m-d' ), [
			[ 'account_code' => '1101', 'debit' => 1000000, 'credit' => 0 ],
			[ 'account_code' => '4101', 'debit' => 0, 'credit' => 1000000 ],
		], 'Penjualan tunai uji laporan', 1 );
		$this->journal_no = (string) $posted['journal_no'];
	}

	private function test_guest_sees_login_invitation(): void {
		$GLOBALS['_mock_logged_in'] = false;
		$html = ReportsFrontend::render_shortcode();
		assert( str_contains( $html, 'Masuk (Login)' ), 'Tamu harus melihat ajakan login di halaman laporan.' );
		assert( ! str_contains( $html, 'Laba Rugi' ), 'Tamu tidak boleh melihat isi laporan.' );
		echo "  [PASS] test_guest_sees_login_invitation\n";
	}

	private function test_no_cap_access_denied(): void {
		$this->loginWithCaps( [ 'sb_view_sales', 'sb_process_sale' ] );
		$html = ReportsFrontend::render_shortcode();
		assert( str_contains( $html, 'Akses Ditolak' ), 'Kasir tanpa cap akuntansi harus ditolak.' );
		assert( ! str_contains( $html, $this->journal_no ), 'User tanpa cap tidak boleh melihat jurnal.' );
		echo "  [PASS] test_no_cap_access_denied\n";
	}

	private function test_finance_sees_reports_and_journals(): void {
		$this->loginWithCaps( [ 'sb_view_accounting', 'sb_view_financial_reports', 'sb_manage_journal' ] );

		$html = ReportsFrontend::render_shortcode();
		assert( str_contains( $html, 'Laba Rugi' ), 'Finance harus melihat laporan laba rugi.' );
		assert( str_contains( $html, 'Rp 1.000.000' ), 'Laba rugi harus memuat pendapatan dari jurnal uji.' );

		$_GET['report'] = 'jurnal';
		$html = ReportsFrontend::render_shortcode();
		assert( str_contains( $html, $this->journal_no ), 'Daftar jurnal harus memuat nomor jurnal uji.' );
		assert( str_contains( $html, 'Penjualan tunai uji laporan' ), 'Daftar jurnal harus memuat keterangan jurnal.' );

		$_GET['report'] = 'kas';
		$html = ReportsFrontend::render_shortcode();
		unset( $_GET['report'] );
		assert( str_contains( $html, 'Kas &amp; Bank' ) || str_contains( $html, 'Kas & Bank' ), 'Tampilan kas & bank harus tampil.' );
		assert( str_contains( $html, 'Rp 1.000.000' ), 'Saldo kas harus Rp 1.000.000 dari jurnal uji.' );
		echo "  [PASS] test_finance_sees_reports_and_journals\n";
	}

	private function test_close_period_section_only_for_close_cap(): void {
		$this->loginWithCaps( [ 'sb_view_accounting', 'sb_view_financial_reports' ] );
		$html = ReportsFrontend::render_shortcode();
		assert( ! str_contains( $html, 'sb_fe_close_period' ), 'Tanpa sb_close_period formulir tutup periode TIDAK boleh tampil.' );

		$this->loginWithCaps( [ 'sb_view_accounting', 'sb_view_financial_reports', 'sb_close_period' ] );
		$html = ReportsFrontend::render_shortcode();
		assert( str_contains( $html, 'sb_fe_close_period' ), 'Finance (sb_close_period) harus melihat formulir tutup periode front-end.' );
		assert( str_contains( $html, 'Tutup Periode' ), 'Seksi tutup periode harus tampil.' );
		echo "  [PASS] test_close_period_section_only_for_close_cap\n";
	}

	private function test_aging_view_renders(): void {
		$this->loginWithCaps( [ 'sb_view_financial_reports' ] );
		$_GET['report'] = 'piutang';
		$html = ReportsFrontend::render_shortcode();
		unset( $_GET['report'] );
		assert( str_contains( $html, 'Umur Piutang' ), 'Tampilan umur piutang harus tampil.' );
		assert( str_contains( $html, 'Total Piutang' ), 'Ringkasan total piutang harus tampil.' );
		echo "  [PASS] test_aging_view_renders\n";
	}

	private function test_register_hooks(): void {
		$GLOBALS['_mock_hooks'] = [];
		ReportsFrontend::register();
		$tags = array_map( static fn( $h ) => $h[0] . ':' . $h[1], $GLOBALS['_mock_hooks'] );
		assert( in_array( 'shortcode:sb_reports', $tags, true ), 'Shortcode [sb_reports] harus terdaftar.' );
		assert( in_array( 'action:admin_post_sb_fe_close_period', $tags, true ), 'Handler tutup periode front-end harus terdaftar.' );
		echo "  [PASS] test_register_hooks\n";
	}

	private function test_ensure_page_idempotent(): void {
		$first  = ReportsFrontend::ensure_page();
		$second = ReportsFrontend::ensure_page();
		assert( $first > 0 && $first === $second, 'ensure_page laporan harus idempoten.' );
		assert( (int) get_option( ReportsFrontend::PAGE_OPTION ) === $first, 'Page id laporan harus tersimpan di option.' );
		assert( str_contains( ReportsFrontend::page_url(), '/laporan/' ), 'URL laporan harus /laporan/.' );
		assert( $GLOBALS['_mock_posts'][ $first ]['post_content'] === '[sb_reports]', 'Konten halaman harus shortcode [sb_reports].' );
		echo "  [PASS] test_ensure_page_idempotent\n";
	}
}

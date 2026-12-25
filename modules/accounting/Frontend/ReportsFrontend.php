<?php
namespace SagaraBaja\Modules\Accounting\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\CashBankService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PayablePaymentService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Sales\Services\ReceivablesAgingService;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ReportsFrontend — halaman Pembukuan & Laporan front-end (Fase 2
 * Dashboard Depan, pola E-Knowledge).
 *
 * Shortcode: [sb_reports]
 * Halaman otomatis: /laporan/ (id tersimpan di option
 * 'sb_reports_page_id', dibuat idempoten via PageManager).
 *
 * Sifatnya BACA, memakai service yang sama dengan AccountingAdmin:
 *   - laporan keuangan (sb_view_financial_reports): laba rugi, neraca,
 *     arus kas, buku besar (ReportService) + umur piutang
 *     (ReceivablesAgingService),
 *   - jurnal + kas & bank (sb_view_accounting): JournalService::listJournals
 *     dan CashBankService (saldo selalu turunan jurnal).
 *
 * Aksi tulis: Tutup Periode untuk pemegang sb_close_period (cap yang
 * sama dengan back office), lewat PeriodService dengan nonce yang sama;
 * redirect kembali ke /laporan/.
 *
 * Fase 3 menambahkan pencatatan Biaya Operasional (ExpenseService,
 * cap sb_manage_journal — sebelumnya hanya AccountingAdmin di wp-admin)
 * dan mengubah semua form menjadi pengiriman AJAX tanpa reload; isi
 * halaman adalah fragmen modul 'accounting' untuk mesin sinkron.
 */
class ReportsFrontend {

	public const PAGE_SLUG   = 'laporan';
	public const PAGE_OPTION = 'sb_reports_page_id';
	public const PAGE_TITLE  = 'Pembukuan & Laporan';

	public static function register(): void {
		add_shortcode( 'sb_reports', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_close_period', [ self::class, 'handleClosePeriod' ] );
		add_action( 'wp_ajax_sb_fe_close_period',    [ self::class, 'ajaxClosePeriod' ] );
		add_action( 'admin_post_sb_fe_open_period', [ self::class, 'handleOpenPeriod' ] );
		add_action( 'wp_ajax_sb_fe_open_period',    [ self::class, 'ajaxOpenPeriod' ] );
		add_action( 'admin_post_sb_fe_record_expense', [ self::class, 'handleRecordExpense' ] );
		add_action( 'wp_ajax_sb_fe_record_expense',    [ self::class, 'ajaxRecordExpense' ] );
		add_action( 'admin_post_sb_fe_pay_payable', [ self::class, 'handlePayPayable' ] );
		add_action( 'wp_ajax_sb_fe_pay_payable',    [ self::class, 'ajaxPayPayable' ] );
		add_action( 'admin_post_sb_fe_reverse_journal', [ self::class, 'handleReverseJournal' ] );
		add_action( 'wp_ajax_sb_fe_reverse_journal',    [ self::class, 'ajaxReverseJournal' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_reports]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	private static function report_url( string $report, array $extra = [] ): string {
		$url = add_query_arg( 'report', $report, self::page_url() );
		foreach ( $extra as $key => $value ) {
			$url = add_query_arg( (string) $key, $value, $url );
		}
		return $url;
	}

	// ── Layanan (boot sama dengan AccountingAdmin) ───────────────────────────

	private static function journal(): JournalService {
		global $wpdb;
		return new JournalService( $wpdb, new NumberingService( $wpdb ) );
	}

	private static function periods(): PeriodService {
		return new PeriodService( $GLOBALS['wpdb'], self::journal() );
	}

	private static function reports(): ReportService {
		$journal = self::journal();
		return new ReportService( $GLOBALS['wpdb'], $journal, new PeriodService( $GLOBALS['wpdb'], $journal ) );
	}

	private static function cash_bank(): CashBankService {
		return new CashBankService( $GLOBALS['wpdb'], self::journal() );
	}

	private static function expenses(): ExpenseService {
		return new ExpenseService( $GLOBALS['wpdb'], self::journal() );
	}

	private static function payables(): PayablePaymentService {
		return new PayablePaymentService( $GLOBALS['wpdb'], self::journal() );
	}

	private static function rp( int $amount ): string {
		return 'Rp ' . number_format( $amount, 0, ',', '.' );
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		$can_reports = current_user_can( 'sb_view_financial_reports' );
		$can_books   = current_user_can( 'sb_view_accounting' );
		if ( ! $can_reports && ! $can_books && ! current_user_can( 'sb_view_profit' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat pembukuan & laporan.' );
		}
		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'pembukuan', 'accounting', $params, self::render_fragment( $params ) );
	}

	/**
	 * Konteks halaman saat ini dari query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_params(): array {
		return [
			'report' => sanitize_text_field( wp_unslash( $_GET['report'] ?? 'labarugi' ) ),
			'from'   => sanitize_text_field( wp_unslash( $_GET['from'] ?? '' ) ),
			'to'     => sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) ),
			'as_of'  => sanitize_text_field( wp_unslash( $_GET['as_of'] ?? '' ) ),
			'grade'  => sanitize_text_field( wp_unslash( $_GET['grade'] ?? '' ) ),
		];
	}

	/**
	 * Fragmen modul 'accounting' untuk mesin sinkron (Fase 3).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		$can_reports = current_user_can( 'sb_view_financial_reports' );
		$can_books   = current_user_can( 'sb_view_accounting' );
		if ( ! $can_reports && ! $can_books && ! current_user_can( 'sb_view_profit' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat pembukuan & laporan.' );
		}
		return self::render_main_inner( $params );
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private static function render_main_inner( array $params ): string {
		$can_reports = current_user_can( 'sb_view_financial_reports' );
		$can_books   = current_user_can( 'sb_view_accounting' );

		$report = (string) ( $params['report'] ?? 'labarugi' );
		$allowed = [ 'labarugi', 'neraca', 'aruskas', 'bukubesar', 'piutang', 'jurnal', 'kas' ];
		if ( ! in_array( $report, $allowed, true ) ) {
			$report = 'labarugi';
		}
		// Jatuh kembali ke tampilan yang boleh diakses user.
		if ( in_array( $report, [ 'neraca', 'aruskas', 'bukubesar', 'piutang' ], true ) && ! $can_reports ) {
			$report = 'labarugi';
		}
		if ( $report === 'labarugi' && ! $can_reports && ! current_user_can( 'sb_view_profit' ) ) {
			$report = 'jurnal';
		}
		if ( in_array( $report, [ 'jurnal', 'kas' ], true ) && ! $can_books ) {
			$report = 'labarugi';
		}

		$today = substr( SbTime::now(), 0, 10 );
		$from  = (string) ( $params['from'] ?? '' );
		$to    = (string) ( $params['to'] ?? '' );
		$as_of = (string) ( $params['as_of'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) )  $from  = substr( $today, 0, 8 ) . '01';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) )    $to    = $today;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $as_of ) ) $as_of = $today;

		$report_labels = [ 'labarugi' => 'Laba Rugi', 'neraca' => 'Neraca', 'aruskas' => 'Arus Kas', 'bukubesar' => 'Buku Besar', 'piutang' => 'Umur Piutang', 'jurnal' => 'Jurnal', 'kas' => 'Kas & Bank' ];

		ob_start();
		echo AppShell::head( 'Pembukuan & Laporan', self::page_url(), $report_labels[ $report ] ?? null );
		?>
		<?php if ( isset( $_GET['closed'] ) ) : ?><div class="sb-notice sb-notice-success">Periode berhasil ditutup<?php echo ! empty( $_GET['close_journal'] ) ? ' — jurnal penutup ' . esc_html( sanitize_text_field( $_GET['close_journal'] ) ) : ''; ?>.</div><?php endif; ?>
		<?php if ( ! empty( $_GET['close_error'] ) ) : ?><div class="sb-notice sb-notice-error"><?php echo esc_html( sanitize_text_field( $_GET['close_error'] ) ); ?></div><?php endif; ?>

		<div class="sb-pills">
			<?php if ( $can_reports ) : ?>
				<?php foreach ( [ 'labarugi' => 'Laba Rugi', 'neraca' => 'Neraca', 'aruskas' => 'Arus Kas', 'bukubesar' => 'Buku Besar', 'piutang' => 'Umur Piutang' ] as $key => $label ) : ?>
					<a class="sb-pill<?php echo $report === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url( self::report_url( $key ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'report' => $key, 'from' => '', 'to' => '', 'as_of' => '' ] ); ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			<?php endif; ?>
			<?php if ( $can_books ) : ?>
				<?php foreach ( [ 'jurnal' => 'Jurnal', 'kas' => 'Kas & Bank' ] as $key => $label ) : ?>
					<a class="sb-pill<?php echo $report === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url( self::report_url( $key ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'report' => $key, 'from' => '', 'to' => '', 'as_of' => '' ] ); ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<?php
		switch ( $report ) {
			case 'neraca':    echo self::render_balance_sheet( $as_of ); break;
			case 'aruskas':   echo self::render_cash_flow( $from, $to ); break;
			case 'bukubesar': echo self::render_general_ledger( $from, $to ); break;
			case 'piutang':   echo self::render_aging(); break;
			case 'jurnal':    echo self::render_journals(); break;
			case 'kas':       echo self::render_cash_bank(); break;
			default:          echo self::render_income_statement( $from, $to, (string) ( $params['grade'] ?? '' ) ); break;
		}
		echo self::render_expense_section();
		echo self::render_payable_section();
		echo self::render_close_period_section();
		?>
		<?php
		return (string) ob_get_clean();
	}

	/** Formulir + daftar Biaya Operasional — hanya untuk pemegang sb_manage_journal (Fase 3). */
	private static function render_expense_section(): string {
		if ( ! current_user_can( Capabilities::MANAGE_JOURNAL ) ) {
			return '';
		}
		$accounts = array_values( array_filter(
			self::journal()->listAccounts( true ),
			static fn( $acc ) => ( $acc['type'] ?? '' ) === 'expense'
		) );
		$expenses = self::expenses()->listExpenses( 20 );
		ob_start();
		echo MoneyFormat::script();
		?>
		<h3 style="margin-top:18px;">Biaya Operasional</h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:560px;">
			<input type="hidden" name="action" value="sb_fe_record_expense">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_record_expense' ) ); ?>">
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<div style="display:grid;gap:10px;">
				<label style="font-size:13px;">Tanggal<br><input type="date" name="date" value="<?php echo esc_attr( SbTime::today() ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Akun Beban<br>
					<select name="expense_account_code" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<?php foreach ( $accounts as $acc ) : ?><option value="<?php echo esc_attr( (string) $acc['code'] ); ?>"><?php echo esc_html( (string) $acc['code'] . ' — ' . (string) $acc['name'] ); ?></option><?php endforeach; ?>
					</select></label>
				<label style="font-size:13px;">Jumlah (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Sumber Dana<br>
					<select name="source" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><option value="kas">Kas</option><option value="bank">Bank</option></select></label>
				<label style="font-size:13px;">Keterangan<br><input type="text" name="description" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			</div>
			<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Catat Biaya</button></p>
		</form>
		<?php if ( $expenses ) : ?>
			<div class="sb-card" style="padding-top:6px;padding-bottom:6px;">
				<?php foreach ( $expenses as $e ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( (string) ( $e['journal_no'] ?? '' ) ); ?></strong> — <?php echo esc_html( (string) ( $e['journal_date'] ?? '' ) ); ?> · <?php echo esc_html( (string) ( $e['description'] ?? '' ) ); ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}


	/**
	 * Formulir + saldo Bayar Hutang Gaji & Titipan — hanya pemegang
	 * sb_manage_journal (0.17.14, T1 audit logika). Sisa hutang per
	 * akun tampil sebelum membayar; nominal melebihi sisa ditolak
	 * service.
	 */
	private static function render_payable_section(): string {
		if ( ! current_user_can( Capabilities::MANAGE_JOURNAL ) ) {
			return '';
		}
		$balances = self::payables()->payableBalances();
		$payments = self::payables()->listPayments( 20 );
		ob_start();
		echo MoneyFormat::script();
		?>
		<h3 style="margin-top:18px;">Bayar Hutang Gaji &amp; Titipan</h3>
		<p style="font-size:13px;color:#64748b;margin:0 0 12px;">Pelunasan Hutang Gaji (2102), Hutang BPJS (2103), dan Hutang PPh 21 (2104) dari Kas/Bank. Sisa hutang di bawah ini adalah saldo jurnal saat ini.</p>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Akun Hutang</th><th>Sisa Hutang</th></tr></thead>
			<tbody>
			<?php if ( ! $balances ) : ?><tr><td colspan="2" style="color:#64748b;">Akun hutang gaji/titipan belum ada di bagan akun.</td></tr><?php endif; ?>
			<?php foreach ( $balances as $entry ) : ?>
				<tr><td><?php echo esc_html( (string) $entry['account']['code'] . ' — ' . (string) $entry['account']['name'] ); ?></td><td><strong><?php echo esc_html( self::rp( (int) $entry['outstanding'] ) ); ?></strong></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table></div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:560px;">
			<input type="hidden" name="action" value="sb_fe_pay_payable">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_pay_payable' ) ); ?>">
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<div style="display:grid;gap:10px;">
				<label style="font-size:13px;">Tanggal<br><input type="date" name="date" value="<?php echo esc_attr( SbTime::today() ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Akun Hutang<br>
					<select name="account_code" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<?php foreach ( $balances as $entry ) : ?><option value="<?php echo esc_attr( (string) $entry['account']['code'] ); ?>"><?php echo esc_html( (string) $entry['account']['code'] . ' — ' . (string) $entry['account']['name'] . ' (sisa ' . self::rp( (int) $entry['outstanding'] ) . ')' ); ?></option><?php endforeach; ?>
					</select></label>
				<label style="font-size:13px;">Jumlah (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Sumber Dana<br>
					<select name="source" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><option value="bank">Bank</option><option value="kas">Kas</option></select></label>
				<label style="font-size:13px;">Keterangan<br><input type="text" name="description" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			</div>
			<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Catat Pembayaran Hutang</button></p>
		</form>
		<?php if ( $payments ) : ?>
			<div class="sb-card" style="padding-top:6px;padding-bottom:6px;">
				<?php foreach ( $payments as $pay ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( (string) ( $pay['journal_no'] ?? '' ) ); ?></strong> — <?php echo esc_html( (string) ( $pay['journal_date'] ?? '' ) ); ?> · <?php echo esc_html( (string) ( $pay['description'] ?? '' ) ); ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	private static function filter_form( string $report, string $from, string $to, string $as_of, string $extra = '' ): string {
		ob_start();
		?>
		<form method="get" class="sb-card sb-section" data-sb-nav-form style="font-size:14px;display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
			<input type="hidden" name="report" value="<?php echo esc_attr( $report ); ?>">
			<label>Dari<br><input type="date" name="from" value="<?php echo esc_attr( $from ); ?>"></label>
			<label>Sampai<br><input type="date" name="to" value="<?php echo esc_attr( $to ); ?>"></label>
			<label>Per Tanggal (Neraca)<br><input type="date" name="as_of" value="<?php echo esc_attr( $as_of ); ?>"></label>
			<?php echo $extra; ?>
			<button type="submit" class="sb-btn">Tampilkan</button>
		</form>
		<?php
		return ob_get_clean();
	}

	private static function table_open(): string {
		return '<div class="sb-table-wrap sb-section"><table>';
	}

	private static function render_income_statement( string $from, string $to, string $grade = '' ): string {
		$data = self::reports()->incomeStatement( $from, $to );
		$grade_options = self::reports()->gradeOptions();
		if ( $grade !== '' && $grade !== 'none' && ! in_array( round( (float) $grade, 1 ), $grade_options, true ) ) { $grade = ''; }
		$extra = '<label>Grade / Ketebalan<br><select name="grade"><option value="">— Semua grade —</option>';
		foreach ( $grade_options as $g ) {
			$val = number_format( $g, 1, '.', '' );
			$extra .= '<option value="' . esc_attr( $val ) . '"' . ( $grade === $val ? ' selected' : '' ) . '>' . esc_html( str_replace( '.', ',', $val ) . ' mm' ) . '</option>';
		}
		$extra .= '<option value="none"' . ( $grade === 'none' ? ' selected' : '' ) . '>Tanpa ketebalan</option></select></label>';
		ob_start();
		echo self::filter_form( 'labarugi', $from, $to, $to, current_user_can( Capabilities::MANAGE_COST_PRICE ) ? $extra : '' );
		?>
		<h3>Laba Rugi — <?php echo esc_html( $from ); ?> s.d. <?php echo esc_html( $to ); ?></h3>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Akun</th><th>Jumlah</th></tr></thead>
			<tbody>
				<tr><th colspan="2">Pendapatan</th></tr>
				<?php if ( ! $data['revenues'] ) : ?><tr><td colspan="2" style="color:#64748b;">Tidak ada pendapatan pada periode ini.</td></tr><?php endif; ?>
				<?php foreach ( $data['revenues'] as $e ) : ?><tr><td><?php echo esc_html( $e['account']['code'] . ' — ' . $e['account']['name'] ); ?></td><td><?php echo esc_html( self::rp( (int) $e['amount'] ) ); ?></td></tr><?php endforeach; ?>
				<tr style="border-top:2px solid #d3e0f5;"><th>Total Pendapatan</th><th><?php echo esc_html( self::rp( (int) $data['total_revenue'] ) ); ?></th></tr>
				<tr><th>Harga Pokok Penjualan</th><th><?php echo esc_html( self::rp( (int) $data['total_cogs'] ) ); ?></th></tr>
				<tr><th>Laba Kotor</th><th><?php echo esc_html( self::rp( (int) $data['gross_profit'] ) ); ?></th></tr>
				<tr><th colspan="2">Beban Operasional (di luar HPP)</th></tr>
				<?php if ( ! $data['operating_expenses'] ) : ?><tr><td colspan="2" style="color:#64748b;">Tidak ada beban operasional pada periode ini.</td></tr><?php endif; ?>
				<?php foreach ( $data['operating_expenses'] as $e ) : ?><tr><td><?php echo esc_html( $e['account']['code'] . ' — ' . $e['account']['name'] ); ?></td><td><?php echo esc_html( self::rp( (int) $e['amount'] ) ); ?></td></tr><?php endforeach; ?>
				<tr style="border-top:2px solid #d3e0f5;"><th>Total Beban Operasional</th><th><?php echo esc_html( self::rp( (int) $data['total_operating_expense'] ) ); ?></th></tr>
				<tr style="border-top:2px solid #0f172a;"><th>Laba/Rugi Bersih</th><th><?php echo esc_html( self::rp( (int) $data['net_profit'] ) ); ?></th></tr>
			</tbody>
		</table></div>
		<?php // K2 audit 25 Des 2026 (0.17.95): tabel per barang
		// memuat HPP per barang — modal satuan bisa dihitung dari
		// HPP/qty, padahal modal hanya Ramdan. Kasir (sb_view_profit)
		// tetap melihat laba TOTAL di atas; rincian per barang
		// hanya pemegang sb_manage_cost_price (Owner). ?>
		<?php if ( current_user_can( Capabilities::MANAGE_COST_PRICE ) ) : ?>
		<h3>Laba per Barang<?php echo $grade !== '' ? ' — grade ' . esc_html( $grade === 'none' ? 'tanpa ketebalan' : str_replace( '.', ',', $grade ) . ' mm' ) : ''; ?></h3>
		<p style="font-size:13px;color:#64748b;">HPP memakai harga pokok rata-rata barang saat ini, qty dalam satuan dasar.</p>
		<?php $rows = self::reports()->productProfit( $from, $to, $grade === '' ? null : $grade ); ?>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Barang</th><th>Grade</th><th>Qty Terjual</th><th>Penjualan</th><th>HPP</th><th>Laba</th></tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?><tr><td colspan="6" style="color:#64748b;">Belum ada penjualan barang pada periode/grade ini.</td></tr><?php endif; ?>
			<?php foreach ( $rows as $r ) : ?><tr><td><?php echo esc_html( $r['name'] ); ?></td><td><?php echo esc_html( $r['thickness_mm'] === null ? '—' : str_replace( '.', ',', number_format( $r['thickness_mm'], 1, '.', '' ) ) . ' mm' ); ?></td><td><?php echo esc_html( MoneyFormat::qty( (float) $r['qty'] ) ); ?></td><td><?php echo esc_html( self::rp( $r['revenue'] ) ); ?></td><td><?php echo esc_html( self::rp( $r['cogs'] ) ); ?></td><td><strong><?php echo esc_html( self::rp( $r['profit'] ) ); ?></strong></td></tr><?php endforeach; ?>
			</tbody>
		</table></div>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	private static function render_balance_sheet( string $as_of ): string {
		$data = self::reports()->balanceSheet( $as_of );
		ob_start();
		echo self::filter_form( 'neraca', $as_of, $as_of, $as_of );
		?>
		<h3>Neraca — per <?php echo esc_html( $as_of ); ?></h3>
		<?php if ( ! $data['balanced'] ) : ?><div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Neraca tidak balance — total aset tidak sama dengan hutang + modal. Periksa jurnal-jurnal sumbernya.</div><?php endif; ?>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Akun</th><th>Jumlah</th></tr></thead>
			<tbody>
			<?php foreach ( [ 'Aset' => [ $data['assets'], $data['total_assets'], 'Total Aset' ], 'Hutang' => [ $data['liabilities'], $data['total_liabilities'], 'Total Hutang' ] ] as $title => [ $entries, $total, $total_label ] ) : ?>
				<tr><th colspan="2"><?php echo esc_html( $title ); ?></th></tr>
				<?php foreach ( $entries as $e ) : ?><tr><td><?php echo esc_html( $e['account']['code'] . ' — ' . $e['account']['name'] ); ?></td><td><?php echo esc_html( self::rp( (int) $e['amount'] ) ); ?></td></tr><?php endforeach; ?>
				<tr style="border-top:2px solid #d3e0f5;"><th><?php echo esc_html( $total_label ); ?></th><th><?php echo esc_html( self::rp( (int) $total ) ); ?></th></tr>
			<?php endforeach; ?>
				<tr><th colspan="2">Modal</th></tr>
				<?php foreach ( $data['equities'] as $e ) : ?><tr><td><?php echo esc_html( $e['account']['code'] . ' — ' . $e['account']['name'] ); ?></td><td><?php echo esc_html( self::rp( (int) $e['amount'] ) ); ?></td></tr><?php endforeach; ?>
				<tr><td>Laba Periode Berjalan</td><td><?php echo esc_html( self::rp( (int) $data['current_earnings'] ) ); ?></td></tr>
				<tr style="border-top:2px solid #d3e0f5;"><th>Total Modal</th><th><?php echo esc_html( self::rp( (int) $data['total_equity'] ) ); ?></th></tr>
			</tbody>
		</table></div>
		<?php
		return ob_get_clean();
	}

	private static function render_cash_flow( string $from, string $to ): string {
		$data = self::reports()->cashFlow( $from, $to );
		ob_start();
		echo self::filter_form( 'aruskas', $from, $to, $to );
		?>
		<h3>Arus Kas — <?php echo esc_html( $from ); ?> s.d. <?php echo esc_html( $to ); ?></h3>
		<p style="font-size:14px;">Saldo awal Kas + Bank: <strong><?php echo esc_html( self::rp( (int) $data['opening_balance'] ) ); ?></strong></p>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Sumber (Ref)</th><th>Masuk</th><th>Keluar</th><th>Neto</th></tr></thead>
			<tbody>
				<?php if ( ! $data['groups'] ) : ?><tr><td colspan="4" style="padding:12px;color:#64748b;">Tidak ada mutasi kas/bank pada rentang ini.</td></tr><?php endif; ?>
				<?php foreach ( $data['groups'] as $g ) : ?>
					<tr><td><?php echo esc_html( $g['ref_type'] ); ?></td><td><?php echo esc_html( self::rp( (int) $g['inflow'] ) ); ?></td><td><?php echo esc_html( self::rp( (int) $g['outflow'] ) ); ?></td><td><?php echo esc_html( self::rp( (int) $g['net'] ) ); ?></td></tr>
				<?php endforeach; ?>
				<tr style="border-top:2px solid #d3e0f5;"><th>Total</th><th><?php echo esc_html( self::rp( (int) $data['total_in'] ) ); ?></th><th><?php echo esc_html( self::rp( (int) $data['total_out'] ) ); ?></th><th><?php echo esc_html( self::rp( (int) $data['net'] ) ); ?></th></tr>
			</tbody>
		</table></div>
		<p style="font-size:14px;">Saldo akhir Kas + Bank: <strong><?php echo esc_html( self::rp( (int) $data['closing_balance'] ) ); ?></strong></p>
		<?php
		return ob_get_clean();
	}

	private static function render_general_ledger( string $from, string $to ): string {
		$accounts   = self::journal()->listAccounts();
		$account_id = (int) ( $_GET['account_id'] ?? 0 );
		if ( $account_id <= 0 ) {
			$kas        = self::journal()->getAccountByCode( CashBankService::CODE_KAS );
			$account_id = $kas !== null ? (int) $kas['id'] : (int) ( $accounts[0]['id'] ?? 0 );
		}
		$selected = null;
		foreach ( $accounts as $a ) {
			if ( (int) $a['id'] === $account_id ) { $selected = $a; break; }
		}
		$options = '<label>Akun<br><select name="account_id" style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;">';
		foreach ( $accounts as $a ) {
			$options .= '<option value="' . esc_attr( (int) $a['id'] ) . '"' . ( (int) $a['id'] === $account_id ? ' selected' : '' ) . '>' . esc_html( $a['code'] . ' — ' . $a['name'] ) . '</option>';
		}
		$options .= '</select></label>';

		ob_start();
		echo self::filter_form( 'bukubesar', $from, $to, $to, $options );
		if ( $selected === null ) {
			echo '<p style="font-size:14px;">Akun tidak ditemukan.</p>';
			return ob_get_clean();
		}
		$ledger = self::reports()->generalLedger( $account_id, $from, $to );
		?>
		<h3>Buku Besar — <?php echo esc_html( $selected['code'] . ' ' . $selected['name'] ); ?> (<?php echo esc_html( $from ); ?> s.d. <?php echo esc_html( $to ); ?>)</h3>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Tanggal</th><th>No. Jurnal</th><th>Keterangan</th><th>Debit</th><th>Kredit</th><th>Saldo</th></tr></thead>
			<tbody>
				<?php if ( ! $ledger ) : ?><tr><td colspan="6" style="padding:12px;color:#64748b;">Belum ada mutasi pada akun ini dalam rentang ini.</td></tr><?php endif; ?>
				<?php foreach ( $ledger as $row ) : ?>
					<tr><td><?php echo esc_html( $row['journal_date'] ); ?></td><td><?php echo esc_html( $row['journal_no'] ); ?></td><td><?php echo esc_html( $row['description'] ?? '-' ); ?></td><td><?php echo esc_html( self::rp( (int) $row['debit'] ) ); ?></td><td><?php echo esc_html( self::rp( (int) $row['credit'] ) ); ?></td><td><strong><?php echo esc_html( self::rp( (int) $row['running_balance'] ) ); ?></strong></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
		return ob_get_clean();
	}

	private static function render_aging(): string {
		global $wpdb;
		$aging = ( new ReceivablesAgingService( $wpdb ) )->getAging();
		$labels = [
			ReceivablesAgingService::BUCKET_NOT_DUE => 'Belum Jatuh Tempo',
			ReceivablesAgingService::BUCKET_1_30    => '1–30 hari',
			ReceivablesAgingService::BUCKET_31_60   => '31–60 hari',
			ReceivablesAgingService::BUCKET_61_90   => '61–90 hari',
			ReceivablesAgingService::BUCKET_OVER_90 => '> 90 hari',
		];
		ob_start();
		?>
		<h3>Umur Piutang — per <?php echo esc_html( $aging['as_of'] ); ?> (jatuh tempo 14 hari)</h3>
		<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;margin-bottom:16px;">
			<?php foreach ( $labels as $key => $label ) : ?>
				<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px;">
					<div style="font-size:12px;color:#64748b;text-transform:uppercase;"><?php echo esc_html( $label ); ?></div>
					<div style="font-size:18px;font-weight:700;margin-top:4px;"><?php echo esc_html( self::rp( (int) ( $aging['totals'][ $key ] ?? 0 ) ) ); ?></div>
				</div>
			<?php endforeach; ?>
			<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:12px;padding:14px;">
				<div style="font-size:12px;color:#64748b;text-transform:uppercase;">Total Piutang</div>
				<div style="font-size:18px;font-weight:700;margin-top:4px;"><?php echo esc_html( self::rp( (int) ( $aging['totals']['total'] ?? 0 ) ) ); ?></div>
			</div>
		</div>
		<?php echo self::table_open(); ?>
			<thead><tr><th>Dokumen</th><th>Pelanggan</th><th>Tanggal</th><th>Jatuh Tempo</th><th>Sisa</th><th>Telat (hari)</th><th>Kelompok</th></tr></thead>
			<tbody>
				<?php if ( ! $aging['rows'] ) : ?><tr><td colspan="7" style="padding:12px;color:#64748b;">Tidak ada piutang terbuka.</td></tr><?php endif; ?>
				<?php foreach ( $aging['rows'] as $r ) : ?>
					<tr><td><?php echo esc_html( $r['doc_number'] ); ?></td><td><?php echo esc_html( $r['customer_name'] ); ?></td><td><?php echo esc_html( $r['sale_date'] ); ?></td><td><?php echo esc_html( $r['due_date'] ); ?></td><td><strong><?php echo esc_html( self::rp( (int) $r['outstanding'] ) ); ?></strong></td><td><?php echo esc_html( (string) max( 0, (int) $r['days_overdue'] ) ); ?></td><td><?php echo esc_html( $labels[ $r['bucket'] ] ?? $r['bucket'] ); ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
		return ob_get_clean();
	}

	private static function render_journals(): string {
		$journals   = self::journal()->listJournals( 50 );
		$can_manage = current_user_can( Capabilities::MANAGE_JOURNAL );
		// Jurnal yang sudah punya pembalik di daftar ini ditandai —
		// koreksi kedua ditolak service, tombolnya tidak ditawarkan.
		$reversed_ids = [];
		foreach ( $journals as $j ) {
			if ( ! empty( $j['reversal_of'] ) ) {
				$reversed_ids[ (int) $j['reversal_of'] ] = (string) $j['journal_no'];
			}
		}
		ob_start();
		?>
		<h3>Jurnal Terbaru</h3>
		<?php if ( $can_manage ) : ?><p style="font-size:13px;color:#64748b;">Jurnal yang salah (biaya, pembayaran supplier, penerimaan barang, kasbon, payroll, pelunasan titipan) dikoreksi dengan <strong>jurnal pembalik</strong> — jurnal asal tidak diubah/dihapus. Isi alasan lalu klik Balik; sesudahnya catat ulang yang benar bila perlu.</p><?php endif; ?>
		<?php echo self::table_open(); ?>
			<thead><tr><th>No. Jurnal</th><th>Tanggal</th><th>Referensi</th><th>Keterangan</th><?php if ( $can_manage ) : ?><th>Koreksi</th><?php endif; ?></tr></thead>
			<tbody>
				<?php if ( ! $journals ) : ?><tr><td colspan="<?php echo $can_manage ? 5 : 4; ?>" style="padding:12px;color:#64748b;">Belum ada jurnal.</td></tr><?php endif; ?>
				<?php foreach ( $journals as $j ) : ?>
					<tr><td><strong><?php echo esc_html( $j['journal_no'] ); ?></strong></td><td><?php echo esc_html( $j['journal_date'] ); ?></td><td><?php echo esc_html( (string) ( $j['ref_type'] ?? '' ) ); ?></td><td><?php echo esc_html( $j['description'] ?? '-' ); ?></td>
					<?php if ( $can_manage ) : ?><td>
						<?php if ( ! empty( $j['reversal_of'] ) ) : ?><span style="color:#64748b;font-size:12px;">jurnal pembalik</span>
						<?php elseif ( isset( $reversed_ids[ (int) $j['id'] ] ) ) : ?><span style="color:#64748b;font-size:12px;">sudah dibalik (<?php echo esc_html( $reversed_ids[ (int) $j['id'] ] ); ?>)</span>
						<?php elseif ( in_array( (string) ( $j['ref_type'] ?? '' ), JournalService::CORRECTABLE_REF_TYPES, true ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Balik jurnal <?php echo esc_attr( $j['journal_no'] ); ?>? Jurnal pembalik akan dibuat; jurnal asal tetap ada." style="display:flex;gap:6px;">
							<input type="hidden" name="action" value="sb_fe_reverse_journal">
							<?php wp_nonce_field( 'sb_reverse_journal' ); ?>
							<input type="hidden" name="journal_id" value="<?php echo esc_attr( (int) $j['id'] ); ?>">
							<input type="text" name="reason" required placeholder="Alasan koreksi" style="flex:1;min-width:140px;">
							<button type="submit">Balik</button>
						</form>
						<?php else : ?><span style="color:#94a3b8;font-size:12px;">—</span><?php endif; ?>
					</td><?php endif; ?></tr>
				<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
		return ob_get_clean();
	}

	private static function render_cash_bank(): string {
		$balances   = self::cash_bank()->getBalances();
		$account_id = (int) ( $_GET['account_id'] ?? 0 );
		$selected   = null;
		foreach ( $balances as $entry ) {
			if ( $account_id > 0 && (int) $entry['account']['id'] === $account_id ) { $selected = $entry['account']; break; }
		}
		if ( $selected === null && $balances ) {
			$selected = $balances[0]['account'];
		}
		ob_start();
		?>
		<h3>Kas &amp; Bank</h3>
		<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px;margin-bottom:16px;">
			<?php foreach ( $balances as $entry ) : ?>
				<a href="<?php echo esc_url( self::report_url( 'kas', [ 'account_id' => (int) $entry['account']['id'] ] ) ); ?>" style="display:block;background:#fff;border:1px solid <?php echo $selected && (int) $selected['id'] === (int) $entry['account']['id'] ? '#2563eb' : '#e2e8f0'; ?>;border-radius:12px;padding:16px;text-decoration:none;color:#0f172a;">
					<div style="font-size:12px;color:#64748b;text-transform:uppercase;"><?php echo esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ); ?></div>
					<div style="font-size:20px;font-weight:700;margin-top:4px;"><?php echo esc_html( self::rp( (int) $entry['balance'] ) ); ?></div>
				</a>
			<?php endforeach; ?>
			<?php if ( ! $balances ) : ?><p style="font-size:14px;color:#64748b;">Belum ada akun kas/bank.</p><?php endif; ?>
		</div>
		<?php if ( $selected !== null ) : ?>
			<?php $ledger = self::reports()->generalLedger( (int) $selected['id'] ); ?>
			<h4 style="margin:0 0 10px;">Mutasi <?php echo esc_html( $selected['code'] . ' ' . $selected['name'] ); ?></h4>
			<?php echo self::table_open(); ?>
				<thead><tr><th>Tanggal</th><th>No. Jurnal</th><th>Keterangan</th><th>Debit</th><th>Kredit</th><th>Saldo</th></tr></thead>
				<tbody>
					<?php if ( ! $ledger ) : ?><tr><td colspan="6" style="padding:12px;color:#64748b;">Belum ada mutasi pada akun ini.</td></tr><?php endif; ?>
					<?php foreach ( $ledger as $row ) : ?>
						<tr><td><?php echo esc_html( $row['journal_date'] ); ?></td><td><?php echo esc_html( $row['journal_no'] ); ?></td><td><?php echo esc_html( $row['description'] ?? '-' ); ?></td><td><?php echo esc_html( self::rp( (int) $row['debit'] ) ); ?></td><td><?php echo esc_html( self::rp( (int) $row['credit'] ) ); ?></td><td><strong><?php echo esc_html( self::rp( (int) $row['running_balance'] ) ); ?></strong></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table></div>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	/** Formulir + daftar Tutup Periode — hanya untuk pemegang sb_close_period. */
	private static function render_close_period_section(): string {
		if ( ! current_user_can( 'sb_close_period' ) ) {
			return '';
		}
		$closes = self::periods()->getCloses();
		ob_start();
		?>
		<h3 style="margin-top:18px;">Tutup Periode</h3>
		<p style="font-size:13px;color:#64748b;margin:0 0 12px;">Menutup periode memindahkan saldo pendapatan &amp; beban periode itu ke Laba Ditahan dan mengunci jurnal bertanggal sampai tanggal tutup.</p>
		<?php if ( ! $closes ) : ?>
			<p style="font-size:14px;">Belum ada periode yang ditutup.</p>
		<?php else : ?>
			<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;margin-bottom:14px;">
				<?php foreach ( $closes as $close ) : ?>
					<?php
					$journal_label = '-';
					if ( ! empty( $close['closing_journal_id'] ) ) {
						$closing       = self::journal()->getJournal( (int) $close['closing_journal_id'] );
						$journal_label = $closing !== null ? $closing['journal_no'] : ( '#' . (int) $close['closing_journal_id'] );
					}
					?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;">Periode s.d. <strong><?php echo esc_html( $close['period_end'] ); ?></strong> — jurnal penutup <?php echo esc_html( $journal_label ); ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Tutup periode sampai tanggal ini? Jurnal periode itu akan dikunci." style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;max-width:480px;">
			<input type="hidden" name="action" value="sb_fe_close_period">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_close_period' ) ); ?>">
			<label style="font-size:13px;display:block;margin-bottom:12px;">Tanggal Akhir Periode<br>
				<input type="date" name="period_end" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			<button type="submit" style="padding:11px 18px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Tutup Periode</button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Buka periode baru? Periode terakhir yang ditutup akan dibuka kembali." style="margin-top:12px;">
			<input type="hidden" name="action" value="sb_fe_open_period">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_open_period' ) ); ?>">
			<button type="submit" style="padding:11px 18px;background:#16a34a;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Buka Periode Baru</button>
		</form>
		<?php
		return ob_get_clean();
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_denied_view( string $message ): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">' . esc_html( $message ) . '</p><p><a href="' . esc_url( AppShell::logout_url() ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">📊</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Pembukuan &amp; Laporan — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat jurnal, kas &amp; bank, dan laporan keuangan.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Proses (dipakai jalur admin-post & AJAX) ─────────────────────────────

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processClosePeriod( array $post ): array {
		$close = self::periods()->closePeriod(
			sanitize_text_field( wp_unslash( $post['period_end'] ?? '' ) ),
			get_current_user_id()
		);
		$label = ! empty( $close['closing_journal']['journal_no'] ) ? ' — jurnal penutup ' . (string) $close['closing_journal']['journal_no'] : '';
		return [ 'message' => 'Periode berhasil ditutup' . $label . '.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processRecordExpense( array $post ): array {
		self::expenses()->recordExpense( [
			'date'                 => sanitize_text_field( wp_unslash( $post['date'] ?? '' ) ),
			'expense_account_code' => sanitize_text_field( wp_unslash( $post['expense_account_code'] ?? '' ) ),
			'amount'               => MoneyFormat::parse_post_money( $post['amount'] ?? 0 ),
			'source'               => sanitize_text_field( wp_unslash( $post['source'] ?? '' ) ),
			'description'          => sanitize_textarea_field( wp_unslash( $post['description'] ?? '' ) ),
			'created_by'           => get_current_user_id(),
			'idempotency_key'      => sanitize_text_field( wp_unslash( $post['idempotency_key'] ?? '' ) ) ?: null,
		] );
		return [ 'message' => 'Biaya operasional berhasil dicatat.' ];
	}

	// ── Handler admin-post (front-end, fallback tanpa JavaScript) ────────────

	public static function handleClosePeriod(): void {
		if ( ! current_user_can( 'sb_close_period' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_close_period' );
		try {
			$close = self::periods()->closePeriod(
				sanitize_text_field( wp_unslash( $_POST['period_end'] ?? '' ) ),
				get_current_user_id()
			);
			$url = self::page_url() . '?closed=1';
			if ( ! empty( $close['closing_journal']['journal_no'] ) ) {
				$url .= '&close_journal=' . urlencode( (string) $close['closing_journal']['journal_no'] );
			}
			wp_safe_redirect( $url );
		} catch ( \Throwable $e ) {
			wp_safe_redirect( self::page_url() . '?close_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processPayPayable( array $post ): array {
		self::payables()->recordPayment( [
			'date'         => sanitize_text_field( wp_unslash( $post['date'] ?? '' ) ),
			'account_code' => sanitize_text_field( wp_unslash( $post['account_code'] ?? '' ) ),
			'amount'       => MoneyFormat::parse_post_money( $post['amount'] ?? 0 ),
			'source'       => sanitize_text_field( wp_unslash( $post['source'] ?? '' ) ),
			'description'  => sanitize_textarea_field( wp_unslash( $post['description'] ?? '' ) ),
			'created_by'   => get_current_user_id(),
			'idempotency_key' => sanitize_text_field( wp_unslash( $post['idempotency_key'] ?? '' ) ) ?: null,
		] );
		return [ 'message' => 'Pembayaran hutang berhasil dicatat.' ];
	}

	/**
	 * Koreksi jurnal manual (0.17.21): jurnal pembalik beralasan.
	 * Gerbang cap sb_manage_journal (Owner/Admin/Keuangan) dijaga
	 * handler; service menegakkan jenis jurnal + belum pernah dibalik.
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processReverseJournal( array $post ): array {
		$journal = self::journal()->reverseManual(
			(int) ( $post['journal_id'] ?? 0 ),
			sanitize_text_field( wp_unslash( $post['date'] ?? '' ) ) ?: SbTime::today(),
			sanitize_textarea_field( wp_unslash( $post['reason'] ?? '' ) ),
			get_current_user_id()
		);
		return [ 'message' => 'Jurnal pembalik ' . (string) $journal['journal_no'] . ' berhasil dibuat.' ];
	}

	public static function handleReverseJournal(): void {
		if ( ! current_user_can( Capabilities::MANAGE_JOURNAL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_reverse_journal' );
		try {
			self::processReverseJournal( $_POST );
			wp_safe_redirect( self::page_url() . '?journal_reversed=1' );
		} catch ( \Throwable $e ) {
			wp_safe_redirect( self::page_url() . '?close_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handlePayPayable(): void {
		if ( ! current_user_can( Capabilities::MANAGE_JOURNAL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_pay_payable' );
		try {
			self::processPayPayable( $_POST );
			wp_safe_redirect( self::page_url() . '?payable=1' );
		} catch ( \Throwable $e ) {
			wp_safe_redirect( self::page_url() . '?close_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleRecordExpense(): void {
		if ( ! current_user_can( Capabilities::MANAGE_JOURNAL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_record_expense' );
		try {
			self::processRecordExpense( $_POST );
			wp_safe_redirect( self::page_url() . '?expense=1' );
		} catch ( \Throwable $e ) {
			wp_safe_redirect( self::page_url() . '?close_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	// ── Handler AJAX (tanpa reload, Fase 3) ──────────────────────────────────

	public static function processOpenPeriod(): array { $r=self::periods()->reopenLatest(get_current_user_id()); return ['message'=>'Periode baru dibuka. Periode s.d. '.$r['period_end'].' dibuka kembali.']; }
	public static function handleOpenPeriod(): void { if(!current_user_can('sb_close_period')) wp_die('Akses ditolak.'); check_admin_referer('sb_open_period'); try{self::processOpenPeriod(); wp_safe_redirect(self::page_url().'?opened=1');}catch(\Throwable $e){wp_safe_redirect(self::page_url().'?close_error='.urlencode($e->getMessage()));} exit; }
	public static function ajaxOpenPeriod(): void { SyncEngine::handle_ajax(Capabilities::CLOSE_PERIOD,'sb_open_period',static fn(): array => self::processOpenPeriod(),'accounting'); }
	public static function ajaxClosePeriod(): void {
		SyncEngine::handle_ajax( Capabilities::CLOSE_PERIOD, 'sb_close_period', static fn (): array => self::processClosePeriod( $_POST ), 'accounting' );
	}

	public static function ajaxRecordExpense(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_JOURNAL, 'sb_record_expense', static fn (): array => self::processRecordExpense( $_POST ), 'accounting' );
	}

	public static function ajaxPayPayable(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_JOURNAL, 'sb_pay_payable', static fn (): array => self::processPayPayable( $_POST ), 'accounting' );
	}

	public static function ajaxReverseJournal(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_JOURNAL, 'sb_reverse_journal', static fn (): array => self::processReverseJournal( $_POST ), 'accounting' );
	}
}

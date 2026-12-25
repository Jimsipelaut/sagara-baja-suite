<?php
namespace SagaraBaja\Modules\Accounting\Admin;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Modules\Accounting\Services\CashBankService;
use SagaraBaja\Modules\Accounting\Services\ExpenseService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Accounting\Services\PayablePaymentService;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * AccountingAdmin
 *
 * Halaman admin WordPress untuk modul Accounting (Slice B + D):
 *   - Kas & Bank: saldo Kas + Bank (turunan baris jurnal), mutasi per
 *     akun (buku besar dengan saldo berjalan), dan formulir Catat Biaya
 *     Operasional.
 *   - Bagan Akun: daftar akun + saldo saat ini (Slice D).
 *   - Jurnal: daftar jurnal + detail barisnya (Slice D), plus form
 *     jurnal pembalik manual (0.17.52, reverseManual — sebelumnya
 *     hanya ada di halaman front-end Laporan; gerbang
 *     sb_manage_journal = Owner/Admin/Keuangan, di wp-admin
 *     praktis Owner/administrator karena peran operasional
 *     terkunci dari wp-admin).
 *   - Laporan: laba rugi, neraca, arus kas, buku besar, dan formulir
 *     Tutup Periode (Slice D).
 *
 * Setiap aksi POST diperiksa:
 *   1. current_user_can() dengan capability yang tepat
 *      (lihat = sb_view_accounting, catat biaya = sb_manage_journal —
 *      mengikuti peta capability di Core\Auth\Roles).
 *   2. nonce WordPress.
 *   3. Validasi diserahkan ke Service layer (ExpenseService).
 *
 * Saldo yang tampil selalu dihitung dari jurnal saat halaman dibuka —
 * halaman ini tidak menyimpan saldo apa pun.
 */
class AccountingAdmin {

	private CashBankService $cash_bank;
	private ExpenseService $expense_service;
	private PayablePaymentService $payable_service;
	private JournalService $journal;
	private ?ReportService $reports;
	private ?PeriodService $periods;

	public function __construct(
		CashBankService $cash_bank,
		ExpenseService $expense_service,
		JournalService $journal,
		?ReportService $reports = null,
		?PeriodService $periods = null,
		?PayablePaymentService $payable_service = null
	) {
		$this->cash_bank       = $cash_bank;
		$this->expense_service = $expense_service;
		$this->journal         = $journal;
		$this->reports         = $reports;
		$this->periods         = $periods;
		$this->payable_service = $payable_service
			?? new PayablePaymentService( $GLOBALS['wpdb'], $journal );
	}

	public static function register(): void {
		$instance = self::boot();
		add_action( 'admin_menu', [ $instance, 'addMenus' ] );
		add_action( 'admin_post_sb_record_expense', [ $instance, 'handleRecordExpense' ] );
		add_action( 'admin_post_sb_pay_payable', [ $instance, 'handlePayPayable' ] );
		add_action( 'admin_post_sb_close_period', [ $instance, 'handleClosePeriod' ] );
		add_action( 'admin_post_sb_open_period_admin', [ $instance, 'handleOpenPeriod' ] );
		add_action( 'admin_post_sb_reverse_journal', [ $instance, 'handleReverseJournal' ] );
	}

	private static function boot(): self {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$cash_bank = new CashBankService( $wpdb, $journal );
		$expenses  = new ExpenseService( $wpdb, $journal );
		$payables  = new PayablePaymentService( $wpdb, $journal );
		$periods   = new PeriodService( $wpdb, $journal );
		$reports   = new ReportService( $wpdb, $journal, $periods );
		return new self( $cash_bank, $expenses, $journal, $reports, $periods, $payables );
	}

	// ── Menu ─────────────────────────────────────────────────────────────────

	public function addMenus(): void {
		add_submenu_page( 'sagara-baja', 'Kas & Bank', 'Kas & Bank', 'sb_view_accounting', 'sb-cash-bank', [ $this, 'pageCashBank' ] );
		add_submenu_page( 'sagara-baja', 'Bagan Akun', 'Bagan Akun', 'sb_view_accounting', 'sb-accounts', [ $this, 'pageAccounts' ] );
		add_submenu_page( 'sagara-baja', 'Jurnal', 'Jurnal', 'sb_view_accounting', 'sb-journals', [ $this, 'pageJournals' ] );
		add_submenu_page( 'sagara-baja', 'Laporan', 'Laporan', 'sb_view_financial_reports', 'sb-reports', [ $this, 'pageReports' ] );
	}

	/** Format Rupiah sederhana untuk semua tampilan halaman modul ini. */
	private function rp( int $amount ): string {
		return 'Rp ' . number_format( $amount, 0, ',', '.' );
	}

	// ── Halaman: Kas & Bank ──────────────────────────────────────────────────

	public function pageCashBank(): void {
		if ( ! current_user_can( 'sb_view_accounting' ) ) {
			wp_die( 'Akses ditolak.' );
		}

		$balances = $this->cash_bank->getBalances();

		// Akun yang mutasinya ditampilkan: ?account_id=, harus salah satu
		// akun kas/bank; default Kas (entri pertama).
		$selected = null;
		$requested_id = (int) ( $_GET['account_id'] ?? 0 );
		foreach ( $balances as $entry ) {
			if ( $requested_id > 0 && (int) $entry['account']['id'] === $requested_id ) {
				$selected = $entry['account'];
				break;
			}
		}
		if ( $selected === null && ! empty( $balances ) ) {
			$selected = $balances[0]['account'];
		}

		$just_recorded = isset( $_GET['expense'] ) && $_GET['expense'] === '1';
		$just_paid     = isset( $_GET['payable'] ) && $_GET['payable'] === '1';
		$error         = isset( $_GET['expense_error'] ) ? sanitize_text_field( wp_unslash( $_GET['expense_error'] ) ) : '';

		echo '<div class="wrap"><h1>Kas &amp; Bank</h1>';
		echo '<p class="description">Saldo dihitung langsung dari jurnal — setiap pembayaran, penerimaan, dan biaya yang terjurnal otomatis tercermin di sini.</p>';

		if ( $just_recorded ) {
			echo '<div class="notice notice-success is-dismissible"><p>Biaya operasional berhasil dicatat.</p></div>';
		}
		if ( $just_paid ) {
			echo '<div class="notice notice-success is-dismissible"><p>Pembayaran hutang berhasil dicatat.</p></div>';
		}
		if ( $error !== '' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
		}

		// Ringkasan saldo
		echo '<h2>Saldo</h2>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Akun</th><th>Saldo</th></tr></thead><tbody>';
		if ( empty( $balances ) ) {
			echo '<tr><td colspan="2">Akun Kas/Bank belum ada di bagan akun.</td></tr>';
		}
		foreach ( $balances as $entry ) {
			echo '<tr>';
			echo '<td>' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ) . '</td>';
			echo '<td><strong>Rp ' . esc_html( number_format( (int) $entry['balance'], 0, ',', '.' ) ) . '</strong></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		// Mutasi per akun
		if ( $selected !== null ) {
			$ledger = $this->cash_bank->getLedger( (int) $selected['id'] );

			echo '<h2>Mutasi — ' . esc_html( $selected['code'] . ' ' . $selected['name'] ) . '</h2>';
			echo '<form method="get" style="margin:12px 0">';
			echo '<input type="hidden" name="page" value="sb-cash-bank">';
			echo '<label for="account_id">Akun:</label> ';
			echo '<select name="account_id" id="account_id" onchange="this.form.submit()">';
			foreach ( $balances as $entry ) {
				$acc      = $entry['account'];
				$sel_attr = (int) $acc['id'] === (int) $selected['id'] ? ' selected' : '';
				echo '<option value="' . esc_attr( (int) $acc['id'] ) . '"' . $sel_attr . '>' . esc_html( $acc['code'] . ' — ' . $acc['name'] ) . '</option>';
			}
			echo '</select></form>';

			echo '<table class="wp-list-table widefat fixed striped">';
			echo '<thead><tr><th>Tanggal</th><th>No. Jurnal</th><th>Keterangan</th><th>Debit</th><th>Kredit</th><th>Saldo</th></tr></thead><tbody>';
			if ( empty( $ledger ) ) {
				echo '<tr><td colspan="6">Belum ada mutasi pada akun ini.</td></tr>';
			}
			foreach ( $ledger as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( $row['journal_date'] ) . '</td>';
				echo '<td>' . esc_html( $row['journal_no'] ) . '</td>';
				echo '<td>' . esc_html( $row['description'] ?? '-' ) . '</td>';
				echo '<td>Rp ' . esc_html( number_format( (int) $row['debit'], 0, ',', '.' ) ) . '</td>';
				echo '<td>Rp ' . esc_html( number_format( (int) $row['credit'], 0, ',', '.' ) ) . '</td>';
				echo '<td><strong>Rp ' . esc_html( number_format( (int) $row['running_balance'], 0, ',', '.' ) ) . '</strong></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		// Formulir catat biaya operasional (hanya hak kelola jurnal)
		if ( current_user_can( 'sb_manage_journal' ) ) {
			$expense_accounts = array_filter(
				$this->journal->listAccounts( true ),
				fn( $acc ) => ( $acc['type'] ?? '' ) === 'expense'
			);
			$nonce = wp_create_nonce( 'sb_record_expense' );
			echo '<h2>Catat Biaya Operasional</h2>';
			echo MoneyFormat::script();
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;border:1px solid #ccd0d4;max-width:600px">';
			echo '<input type="hidden" name="action" value="sb_record_expense">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
			echo '<input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
			echo '<p><label>Tanggal:</label><br><input type="date" name="date" value="' . esc_attr( SbTime::today() ) . '" required></p>';
			echo '<p><label>Akun Beban:</label><br><select name="expense_account_code" required>';
			foreach ( $expense_accounts as $acc ) {
				echo '<option value="' . esc_attr( $acc['code'] ) . '">' . esc_html( $acc['code'] . ' — ' . $acc['name'] ) . '</option>';
			}
			echo '</select></p>';
			echo '<p><label>Jumlah (Rp):</label><br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" placeholder="Rp 0" required></p>';
			echo '<p><label>Sumber Dana:</label><br><select name="source"><option value="kas">Kas</option><option value="bank">Bank</option></select></p>';
			echo '<p><label>Keterangan:</label><br><input type="text" name="description" style="width:400px" required></p>';
			echo '<button type="submit" class="button button-primary">Catat Biaya</button>';
			echo '</form>';
		} else {
			echo '<p>Anda hanya bisa melihat — pencatatan biaya butuh hak kelola jurnal.</p>';
		}

		// Formulir bayar hutang gaji & titipan (0.17.14, T1 audit
		// logika) — hanya hak kelola jurnal, sama seperti biaya.
		if ( current_user_can( 'sb_manage_journal' ) ) {
			$payable_balances = $this->payable_service->payableBalances();
			echo '<h2>Bayar Hutang Gaji &amp; Titipan</h2>';
			echo '<p class="description">Pelunasan Hutang Gaji (2102), Hutang BPJS (2103), dan Hutang PPh 21 (2104) dari Kas/Bank. Sisa hutang adalah saldo jurnal saat ini; pembayaran melebihi sisa ditolak.</p>';
			echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Akun Hutang</th><th>Sisa Hutang</th></tr></thead><tbody>';
			if ( empty( $payable_balances ) ) {
				echo '<tr><td colspan="2">Akun hutang gaji/titipan belum ada di bagan akun.</td></tr>';
			}
			foreach ( $payable_balances as $entry ) {
				echo '<tr>';
				echo '<td>' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ) . '</td>';
				echo '<td><strong>Rp ' . esc_html( number_format( (int) $entry['outstanding'], 0, ',', '.' ) ) . '</strong></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
			$nonce = wp_create_nonce( 'sb_pay_payable' );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;border:1px solid #ccd0d4;max-width:600px;margin-top:12px">';
			echo '<input type="hidden" name="action" value="sb_pay_payable">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
			echo '<input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
			echo '<p><label>Tanggal:</label><br><input type="date" name="date" value="' . esc_attr( SbTime::today() ) . '" required></p>';
			echo '<p><label>Akun Hutang:</label><br><select name="account_code" required>';
			foreach ( $payable_balances as $entry ) {
				echo '<option value="' . esc_attr( $entry['account']['code'] ) . '">' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] . ' (sisa Rp ' . number_format( (int) $entry['outstanding'], 0, ',', '.' ) . ')' ) . '</option>';
			}
			echo '</select></p>';
			echo '<p><label>Jumlah (Rp):</label><br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" placeholder="Rp 0" required></p>';
			echo '<p><label>Sumber Dana:</label><br><select name="source"><option value="bank">Bank</option><option value="kas">Kas</option></select></p>';
			echo '<p><label>Keterangan:</label><br><input type="text" name="description" style="width:400px" required></p>';
			echo '<button type="submit" class="button button-primary">Catat Pembayaran Hutang</button>';
			echo '</form>';
		}

		echo '</div>';
	}

	// ── Halaman: Bagan Akun (Slice D) ────────────────────────────────────────

	public function pageAccounts(): void {
		if ( ! current_user_can( 'sb_view_accounting' ) ) {
			wp_die( 'Akses ditolak.' );
		}

		$accounts = $this->journal->listAccounts();

		echo '<div class="wrap"><h1>Bagan Akun</h1>';
		echo '<p class="description">Saldo saat ini dihitung langsung dari jurnal dan ditampilkan bertanda normal akun (debit/kredit).</p>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Kode</th><th>Nama</th><th>Jenis</th><th>Saldo Normal</th><th>Saldo Saat Ini</th><th>Status</th></tr></thead><tbody>';
		if ( empty( $accounts ) ) {
			echo '<tr><td colspan="6">Bagan akun masih kosong.</td></tr>';
		}
		foreach ( $accounts as $account ) {
			$raw    = $this->journal->accountBalance( (int) $account['id'] );
			$normal = ( $account['normal_balance'] ?? 'debit' ) === 'credit' ? 'credit' : 'debit';
			// Saldo bertanda normal akun: akun normal-kredit dibalik tandanya
			// supaya saldo wajarnya tampil positif.
			$signed = $normal === 'credit' ? -$raw : $raw;
			echo '<tr>';
			echo '<td>' . esc_html( $account['code'] ) . '</td>';
			echo '<td>' . esc_html( $account['name'] ) . '</td>';
			echo '<td>' . esc_html( $account['type'] ) . '</td>';
			echo '<td>' . esc_html( $normal === 'credit' ? 'Kredit' : 'Debit' ) . '</td>';
			echo '<td><strong>' . esc_html( $this->rp( $signed ) ) . '</strong> (' . esc_html( $normal === 'credit' ? 'Kredit' : 'Debit' ) . ')</td>';
			echo '<td>' . esc_html( (int) ( $account['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	// ── Halaman: Jurnal (Slice D) ────────────────────────────────────────────

	public function pageJournals(): void {
		if ( ! current_user_can( 'sb_view_accounting' ) ) {
			wp_die( 'Akses ditolak.' );
		}

		$journal_id = (int) ( $_GET['journal_id'] ?? 0 );

		echo '<div class="wrap"><h1>Jurnal</h1>';
		if ( isset( $_GET['reversed'] ) && $_GET['reversed'] === '1' ) {
			$rev_no = isset( $_GET['reversal_no'] ) ? sanitize_text_field( wp_unslash( $_GET['reversal_no'] ) ) : '';
			echo '<div class="notice notice-success is-dismissible"><p>Jurnal pembalik' . ( $rev_no !== '' ? ' ' . esc_html( $rev_no ) : '' ) . ' berhasil dibuat. Jurnal asal tidak diubah.</p></div>';
		}
		if ( isset( $_GET['reverse_error'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['reverse_error'] ) ) ) . '</p></div>';
		}
		if ( current_user_can( 'sb_manage_journal' ) ) {
			echo '<p class="description">Jurnal biaya operasional manual yang salah dikoreksi dengan <strong>jurnal pembalik</strong> beralasan — jurnal asal tidak diubah/dihapus, dan jurnal yang sudah dibalik tidak bisa dibalik lagi. Jurnal lain dikoreksi lewat dokumen sumbernya.</p>';
		}

		if ( $journal_id > 0 ) {
			$journal = $this->journal->getJournal( $journal_id );
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=sb-journals' ) ) . '">&larr; Kembali ke daftar jurnal</a></p>';
			if ( $journal === null ) {
				echo '<div class="notice notice-error"><p>Jurnal tidak ditemukan.</p></div></div>';
				return;
			}

			$accounts_by_id = [];
			foreach ( $this->journal->listAccounts() as $account ) {
				$accounts_by_id[ (int) $account['id'] ] = $account;
			}

			echo '<h2>' . esc_html( $journal['journal_no'] ) . '</h2>';
			echo '<table class="wp-list-table widefat fixed striped" style="max-width:700px"><tbody>';
			echo '<tr><th style="width:180px">Tanggal</th><td>' . esc_html( $journal['journal_date'] ) . '</td></tr>';
			echo '<tr><th>Ref</th><td>' . esc_html( $journal['ref_type'] . ' #' . (int) $journal['ref_id'] ) . '</td></tr>';
			echo '<tr><th>Keterangan</th><td>' . esc_html( $journal['description'] ?? '-' ) . '</td></tr>';
			echo '</tbody></table>';

			$total_debit  = 0;
			$total_credit = 0;
			echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Akun</th><th>Debit</th><th>Kredit</th></tr></thead><tbody>';
			foreach ( $journal['lines'] as $line ) {
				$account = $accounts_by_id[ (int) $line['account_id'] ] ?? null;
				$label   = $account !== null ? $account['code'] . ' — ' . $account['name'] : 'Akun #' . (int) $line['account_id'];
				$total_debit  += (int) $line['debit'];
				$total_credit += (int) $line['credit'];
				echo '<tr>';
				echo '<td>' . esc_html( $label ) . '</td>';
				echo '<td>' . esc_html( $this->rp( (int) $line['debit'] ) ) . '</td>';
				echo '<td>' . esc_html( $this->rp( (int) $line['credit'] ) ) . '</td>';
				echo '</tr>';
			}
			echo '<tr><th>Total</th><th>' . esc_html( $this->rp( $total_debit ) ) . '</th><th>' . esc_html( $this->rp( $total_credit ) ) . '</th></tr>';
			echo '</tbody></table>';
			$reverse_form = $this->reverseFormHtml( $journal );
			if ( $reverse_form !== '' ) {
				echo '<h2>Koreksi Jurnal</h2>' . $reverse_form;
			}
			echo '</div>';
			return;
		}

		$journals = $this->journal->listJournals();
		$can_manage = current_user_can( 'sb_manage_journal' );
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Tanggal</th><th>No. Jurnal</th><th>Ref</th><th>Keterangan</th><th>Total Debit</th>' . ( $can_manage ? '<th>Koreksi (Jurnal Pembalik)</th>' : '' ) . '</tr></thead><tbody>';
		if ( empty( $journals ) ) {
			echo '<tr><td colspan="' . ( $can_manage ? 6 : 5 ) . '">Belum ada jurnal.</td></tr>';
		}
		foreach ( $journals as $row ) {
			$total_debit = 0;
			foreach ( $this->journal->getLines( (int) $row['id'] ) as $line ) {
				$total_debit += (int) $line['debit'];
			}
			$detail_url = admin_url( 'admin.php?page=sb-journals&journal_id=' . (int) $row['id'] );
			echo '<tr>';
			echo '<td>' . esc_html( $row['journal_date'] ) . '</td>';
			echo '<td><a href="' . esc_url( $detail_url ) . '">' . esc_html( $row['journal_no'] ) . '</a></td>';
			echo '<td>' . esc_html( $row['ref_type'] . ' #' . (int) $row['ref_id'] ) . '</td>';
			echo '<td>' . esc_html( $row['description'] ?? '-' ) . '</td>';
			echo '<td>' . esc_html( $this->rp( $total_debit ) ) . '</td>';
			if ( $can_manage ) {
				echo '<td>' . $this->reverseFormHtml( $row ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}


	/**
	 * Form jurnal pembalik satu jurnal (0.17.52) — hanya untuk
	 * pemegang sb_manage_journal dan jurnal yang memang boleh
	 * dikoreksi manual (JournalService::CORRECTABLE_REF_TYPES,
	 * kini hanya biaya operasional manual), belum pernah dibalik,
	 * dan bukan jurnal pembalik itu sendiri. Alasan wajib;
	 * service menegakkan semuanya lagi di server.
	 */
	private function reverseFormHtml( array $journal ): string {
		if ( ! current_user_can( 'sb_manage_journal' ) ) {
			return '';
		}
		if ( ! empty( $journal['reversal_of'] ) ) {
			return '<span style="color:#64748b;">jurnal pembalik</span>';
		}
		if ( ! in_array( (string) ( $journal['ref_type'] ?? '' ), JournalService::CORRECTABLE_REF_TYPES, true ) ) {
			return '<span style="color:#94a3b8;">—</span>';
		}
		$existing = $this->journal->findReversalOf( (int) $journal['id'] );
		if ( $existing !== null ) {
			return '<span style="color:#64748b;">sudah dibalik (' . esc_html( $existing['journal_no'] ) . ')</span>';
		}
		$nonce = wp_create_nonce( 'sb_reverse_journal_admin' );
		$today = substr( SbTime::now(), 0, 10 );
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-sb-confirm="Balik jurnal ' . esc_attr( $journal['journal_no'] ) . '? Jurnal pembalik akan dibuat; jurnal asal tetap ada." style="display:flex;gap:6px;flex-wrap:wrap;">'
			. '<input type="hidden" name="action" value="sb_reverse_journal">'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">'
			. '<input type="hidden" name="journal_id" value="' . esc_attr( (int) $journal['id'] ) . '">'
			. '<input type="date" name="date" value="' . esc_attr( $today ) . '" required>'
			. '<input type="text" name="reason" required placeholder="Alasan koreksi (wajib)">'
			. '<button type="submit" class="button">Balik Jurnal</button>'
			. '</form>';
	}

	// ── Halaman: Laporan (Slice D) ───────────────────────────────────────────

	public function pageReports(): void {
		if ( ! current_user_can( 'sb_view_financial_reports' ) ) {
			wp_die( 'Akses ditolak.' );
		}

		$today = substr( SbTime::now(), 0, 10 );
		$report = sanitize_text_field( wp_unslash( $_GET['report'] ?? 'labarugi' ) );
		if ( ! in_array( $report, [ 'labarugi', 'neraca', 'aruskas', 'bukubesar' ], true ) ) {
			$report = 'labarugi';
		}
		$from  = sanitize_text_field( wp_unslash( $_GET['from'] ?? '' ) );
		$to    = sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) );
		$as_of = sanitize_text_field( wp_unslash( $_GET['as_of'] ?? '' ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			$from = substr( $today, 0, 8 ) . '01';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			$to = $today;
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $as_of ) ) {
			$as_of = $today;
		}

		$accounts     = $this->journal->listAccounts();
		$account_id   = (int) ( $_GET['account_id'] ?? 0 );
		if ( $account_id <= 0 ) {
			$kas = $this->journal->getAccountByCode( CashBankService::CODE_KAS );
			$account_id = $kas !== null ? (int) $kas['id'] : (int) ( $accounts[0]['id'] ?? 0 );
		}

		$just_closed   = isset( $_GET['closed'] ) && $_GET['closed'] === '1';
		$close_journal = isset( $_GET['close_journal'] ) ? sanitize_text_field( wp_unslash( $_GET['close_journal'] ) ) : '';
		$close_error   = isset( $_GET['close_error'] ) ? sanitize_text_field( wp_unslash( $_GET['close_error'] ) ) : '';

		echo '<div class="wrap"><h1>Laporan Keuangan</h1>';
		if ( $just_closed ) {
			$msg = 'Periode berhasil ditutup.';
			if ( $close_journal !== '' ) {
				$msg .= ' Jurnal penutup: ' . $close_journal . '.';
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		if ( $close_error !== '' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $close_error ) . '</p></div>';
		}

		// Pemilih laporan + tanggal
		echo '<form method="get" style="margin:12px 0;background:#fff;padding:16px;border:1px solid #ccd0d4;max-width:900px">';
		echo '<input type="hidden" name="page" value="sb-reports">';
		echo '<p><label>Jenis Laporan:</label> ';
		echo '<select name="report">';
		foreach ( [ 'labarugi' => 'Laba Rugi', 'neraca' => 'Neraca', 'aruskas' => 'Arus Kas', 'bukubesar' => 'Buku Besar' ] as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . ( $report === $value ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label>Dari:</label> <input type="date" name="from" value="' . esc_attr( $from ) . '"> ';
		echo '<label>Sampai:</label> <input type="date" name="to" value="' . esc_attr( $to ) . '"> ';
		echo '<label>Per Tanggal (Neraca):</label> <input type="date" name="as_of" value="' . esc_attr( $as_of ) . '"></p>';
		echo '<p><label>Akun (Buku Besar):</label> <select name="account_id">';
		foreach ( $accounts as $account ) {
			echo '<option value="' . esc_attr( (int) $account['id'] ) . '"' . ( (int) $account['id'] === $account_id ? ' selected' : '' ) . '>' . esc_html( $account['code'] . ' — ' . $account['name'] ) . '</option>';
		}
		echo '</select></p>';
		echo '<button type="submit" class="button button-primary">Tampilkan</button>';
		echo '</form>';

		if ( $report === 'labarugi' ) {
			$this->renderIncomeStatement( $from, $to );
		} elseif ( $report === 'neraca' ) {
			$this->renderBalanceSheet( $as_of );
		} elseif ( $report === 'aruskas' ) {
			$this->renderCashFlow( $from, $to );
		} else {
			$this->renderGeneralLedger( $account_id, $from, $to, $accounts );
		}

		$this->renderClosePeriodSection();

		echo '</div>';
	}

	private function renderIncomeStatement( string $from, string $to ): void {
		$data = $this->reports->incomeStatement( $from, $to );
		echo '<h2>Laba Rugi — ' . esc_html( $from ) . ' s.d. ' . esc_html( $to ) . '</h2>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Akun</th><th>Jumlah</th></tr></thead><tbody>';
		echo '<tr><th colspan="2">Pendapatan</th></tr>';
		if ( empty( $data['revenues'] ) ) {
			echo '<tr><td colspan="2">Tidak ada pendapatan pada periode ini.</td></tr>';
		}
		foreach ( $data['revenues'] as $entry ) {
			echo '<tr><td>' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ) . '</td><td>' . esc_html( $this->rp( (int) $entry['amount'] ) ) . '</td></tr>';
		}
		echo '<tr><th>Total Pendapatan</th><th>' . esc_html( $this->rp( (int) $data['total_revenue'] ) ) . '</th></tr>';
		echo '<tr><th>Harga Pokok Penjualan</th><th>' . esc_html( $this->rp( (int) $data['total_cogs'] ) ) . '</th></tr>';
		echo '<tr><th>Laba Kotor</th><th>' . esc_html( $this->rp( (int) $data['gross_profit'] ) ) . '</th></tr>';
		echo '<tr><th colspan="2">Beban Operasional (di luar HPP)</th></tr>';
		if ( empty( $data['operating_expenses'] ) ) {
			echo '<tr><td colspan="2">Tidak ada beban operasional pada periode ini.</td></tr>';
		}
		foreach ( $data['operating_expenses'] as $entry ) {
			echo '<tr><td>' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ) . '</td><td>' . esc_html( $this->rp( (int) $entry['amount'] ) ) . '</td></tr>';
		}
		echo '<tr><th>Total Beban Operasional</th><th>' . esc_html( $this->rp( (int) $data['total_operating_expense'] ) ) . '</th></tr>';
		echo '<tr><th>Laba/Rugi Bersih</th><th>' . esc_html( $this->rp( (int) $data['net_profit'] ) ) . '</th></tr>';
		echo '</tbody></table>';
	}

	private function renderBalanceSheet( string $as_of ): void {
		$data = $this->reports->balanceSheet( $as_of );
		echo '<h2>Neraca — per ' . esc_html( $as_of ) . '</h2>';
		if ( ! $data['balanced'] ) {
			echo '<div class="notice notice-error"><p>Neraca tidak balance — total aset tidak sama dengan hutang + modal. Periksa jurnal-jurnal sumbernya.</p></div>';
		}
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Akun</th><th>Jumlah</th></tr></thead><tbody>';
		foreach ( [ 'Aset' => [ $data['assets'], $data['total_assets'], 'Total Aset' ], 'Hutang' => [ $data['liabilities'], $data['total_liabilities'], 'Total Hutang' ] ] as $title => [ $entries, $total, $total_label ] ) {
			echo '<tr><th colspan="2">' . esc_html( $title ) . '</th></tr>';
			foreach ( $entries as $entry ) {
				echo '<tr><td>' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ) . '</td><td>' . esc_html( $this->rp( (int) $entry['amount'] ) ) . '</td></tr>';
			}
			echo '<tr><th>' . esc_html( $total_label ) . '</th><th>' . esc_html( $this->rp( (int) $total ) ) . '</th></tr>';
		}
		echo '<tr><th colspan="2">Modal</th></tr>';
		foreach ( $data['equities'] as $entry ) {
			echo '<tr><td>' . esc_html( $entry['account']['code'] . ' — ' . $entry['account']['name'] ) . '</td><td>' . esc_html( $this->rp( (int) $entry['amount'] ) ) . '</td></tr>';
		}
		echo '<tr><td>Laba Periode Berjalan</td><td>' . esc_html( $this->rp( (int) $data['current_earnings'] ) ) . '</td></tr>';
		echo '<tr><th>Total Modal</th><th>' . esc_html( $this->rp( (int) $data['total_equity'] ) ) . '</th></tr>';
		echo '</tbody></table>';
	}

	private function renderCashFlow( string $from, string $to ): void {
		$data = $this->reports->cashFlow( $from, $to );
		echo '<h2>Arus Kas — ' . esc_html( $from ) . ' s.d. ' . esc_html( $to ) . '</h2>';
		echo '<p>Saldo awal Kas + Bank: <strong>' . esc_html( $this->rp( (int) $data['opening_balance'] ) ) . '</strong></p>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Sumber (Ref)</th><th>Masuk</th><th>Keluar</th><th>Neto</th></tr></thead><tbody>';
		if ( empty( $data['groups'] ) ) {
			echo '<tr><td colspan="4">Tidak ada mutasi kas/bank pada rentang ini.</td></tr>';
		}
		foreach ( $data['groups'] as $group ) {
			echo '<tr>';
			echo '<td>' . esc_html( $group['ref_type'] ) . '</td>';
			echo '<td>' . esc_html( $this->rp( (int) $group['inflow'] ) ) . '</td>';
			echo '<td>' . esc_html( $this->rp( (int) $group['outflow'] ) ) . '</td>';
			echo '<td>' . esc_html( $this->rp( (int) $group['net'] ) ) . '</td>';
			echo '</tr>';
		}
		echo '<tr><th>Total</th><th>' . esc_html( $this->rp( (int) $data['total_in'] ) ) . '</th><th>' . esc_html( $this->rp( (int) $data['total_out'] ) ) . '</th><th>' . esc_html( $this->rp( (int) $data['net'] ) ) . '</th></tr>';
		echo '</tbody></table>';
		echo '<p>Saldo akhir Kas + Bank: <strong>' . esc_html( $this->rp( (int) $data['closing_balance'] ) ) . '</strong></p>';
	}

	private function renderGeneralLedger( int $account_id, string $from, string $to, array $accounts ): void {
		$selected = null;
		foreach ( $accounts as $account ) {
			if ( (int) $account['id'] === $account_id ) {
				$selected = $account;
				break;
			}
		}
		if ( $selected === null ) {
			echo '<p>Akun tidak ditemukan.</p>';
			return;
		}
		$ledger = $this->reports->generalLedger( $account_id, $from, $to );
		echo '<h2>Buku Besar — ' . esc_html( $selected['code'] . ' ' . $selected['name'] ) . ' (' . esc_html( $from ) . ' s.d. ' . esc_html( $to ) . ')</h2>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Tanggal</th><th>No. Jurnal</th><th>Keterangan</th><th>Debit</th><th>Kredit</th><th>Saldo</th></tr></thead><tbody>';
		if ( empty( $ledger ) ) {
			echo '<tr><td colspan="6">Belum ada mutasi pada akun ini dalam rentang ini.</td></tr>';
		}
		foreach ( $ledger as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( $row['journal_date'] ) . '</td>';
			echo '<td>' . esc_html( $row['journal_no'] ) . '</td>';
			echo '<td>' . esc_html( $row['description'] ?? '-' ) . '</td>';
			echo '<td>' . esc_html( $this->rp( (int) $row['debit'] ) ) . '</td>';
			echo '<td>' . esc_html( $this->rp( (int) $row['credit'] ) ) . '</td>';
			echo '<td><strong>' . esc_html( $this->rp( (int) $row['running_balance'] ) ) . '</strong></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/** Formulir + daftar Tutup Periode — hanya untuk pemegang sb_close_period. */
	private function renderClosePeriodSection(): void {
		if ( ! current_user_can( 'sb_close_period' ) ) {
			return;
		}
		$closes = $this->periods->getCloses();

		echo '<h2>Tutup Periode</h2>';
		echo '<p class="description">Menutup periode memindahkan saldo pendapatan &amp; beban periode itu ke Laba Ditahan dan mengunci jurnal bertanggal sampai tanggal tutup.</p>';
		if ( empty( $closes ) ) {
			echo '<p>Belum ada periode yang ditutup.</p>';
		} else {
			echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Periode s.d.</th><th>Jurnal Penutup</th><th>Ditutup Oleh</th></tr></thead><tbody>';
			foreach ( $closes as $close ) {
				$journal_label = '-';
				if ( ! empty( $close['closing_journal_id'] ) ) {
					$closing = $this->journal->getJournal( (int) $close['closing_journal_id'] );
					$journal_label = $closing !== null ? $closing['journal_no'] : '#' . (int) $close['closing_journal_id'];
				}
				echo '<tr>';
				echo '<td>' . esc_html( $close['period_end'] ) . '</td>';
				echo '<td>' . esc_html( $journal_label ) . '</td>';
				echo '<td>' . esc_html( (int) $close['closed_by'] ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		$nonce = wp_create_nonce( 'sb_close_period' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;border:1px solid #ccd0d4;max-width:600px;margin-top:12px">';
		echo '<input type="hidden" name="action" value="sb_close_period">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		echo '<p><label>Tanggal Akhir Periode:</label><br><input type="date" name="period_end" required></p>';
		echo '<button type="submit" class="button button-primary">Tutup Periode</button>';
		echo '</form>';
		// 0.18.13: Buka Periode Baru juga di wp-admin (sama frontend).
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px" onsubmit="return confirm(\'Buka periode baru? Periode terakhir yang ditutup akan dibuka kembali.\')">';
		echo '<input type="hidden" name="action" value="sb_open_period_admin">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'sb_open_period_admin' ) ) . '">';
		echo '<button type="submit" class="button" style="background:#16a34a;color:#fff;border-color:#16a34a;font-weight:600">Buka Periode Baru</button>';
		echo '</form>';
	}

	// ── Handler POST ──────────────────────────────────────────────────────────

	public function handleRecordExpense(): void {
		if ( ! current_user_can( 'sb_manage_journal' ) ) {
			wp_die( 'Akses ditolak.', 403 );
		}
		check_admin_referer( 'sb_record_expense' );

		try {
			$this->expense_service->recordExpense( [
				'date'                 => sanitize_text_field( $_POST['date'] ?? '' ),
				'expense_account_code' => sanitize_text_field( $_POST['expense_account_code'] ?? '' ),
				'amount'               => MoneyFormat::parse_post_money( $_POST['amount'] ?? 0 ),
				'source'               => sanitize_text_field( $_POST['source'] ?? '' ),
				'description'          => sanitize_text_field( $_POST['description'] ?? '' ),
				'created_by'           => get_current_user_id(),
				'idempotency_key'      => sanitize_text_field( $_POST['idempotency_key'] ?? '' ) ?: null,
			] );
			// Audit log jurnal sudah dicatat di dalam JournalService::post() — tidak diulang di sini.
			wp_redirect( admin_url( 'admin.php?page=sb-cash-bank&expense=1' ) );
		} catch ( \Throwable $e ) {
			wp_redirect( admin_url( 'admin.php?page=sb-cash-bank&expense_error=' . urlencode( $e->getMessage() ) ) );
		}
		exit;
	}

	public function handlePayPayable(): void {
		if ( ! current_user_can( 'sb_manage_journal' ) ) {
			wp_die( 'Akses ditolak.', 403 );
		}
		check_admin_referer( 'sb_pay_payable' );

		try {
			$this->payable_service->recordPayment( [
				'date'         => sanitize_text_field( $_POST['date'] ?? '' ),
				'account_code' => sanitize_text_field( $_POST['account_code'] ?? '' ),
				'amount'       => MoneyFormat::parse_post_money( $_POST['amount'] ?? 0 ),
				'source'       => sanitize_text_field( $_POST['source'] ?? '' ),
				'description'  => sanitize_text_field( $_POST['description'] ?? '' ),
				'created_by'   => get_current_user_id(),
				'idempotency_key' => sanitize_text_field( $_POST['idempotency_key'] ?? '' ) ?: null,
			] );
			wp_redirect( admin_url( 'admin.php?page=sb-cash-bank&payable=1' ) );
		} catch ( \Throwable $e ) {
			wp_redirect( admin_url( 'admin.php?page=sb-cash-bank&expense_error=' . urlencode( $e->getMessage() ) ) );
		}
		exit;
	}


	/**
	 * Jurnal pembalik manual dari wp-admin (0.17.52). Gerbang sama
	 * dengan jalur front-end Laporan: sb_manage_journal
	 * (Owner/Admin/Keuangan) + nonce; jenis jurnal, alasan,
	 * tanggal, dan belum-pernah-dibalik ditegakkan
	 * JournalService::reverseManual().
	 */
	public function handleReverseJournal(): void {
		if ( ! current_user_can( 'sb_manage_journal' ) ) {
			wp_die( 'Akses ditolak.', 403 );
		}
		check_admin_referer( 'sb_reverse_journal_admin' );

		try {
			$journal = $this->journal->reverseManual(
				(int) ( $_POST['journal_id'] ?? 0 ),
				sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ) ?: substr( SbTime::now(), 0, 10 ),
				sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ),
				get_current_user_id()
			);
		} catch ( \Throwable $e ) {
			wp_redirect( admin_url( 'admin.php?page=sb-journals&reverse_error=' . urlencode( $e->getMessage() ) ) );
			exit;
		}
		wp_redirect( admin_url( 'admin.php?page=sb-journals&reversed=1&reversal_no=' . urlencode( (string) $journal['journal_no'] ) ) );
		exit;
	}

	public function handleClosePeriod(): void {
		if ( ! current_user_can( 'sb_close_period' ) ) {
			wp_die( 'Akses ditolak.', 403 );
		}
		check_admin_referer( 'sb_close_period' );

		try {
			$close = $this->periods->closePeriod(
				sanitize_text_field( wp_unslash( $_POST['period_end'] ?? '' ) ),
				get_current_user_id()
			);
			$url = 'admin.php?page=sb-reports&closed=1';
			if ( ! empty( $close['closing_journal']['journal_no'] ) ) {
				$url .= '&close_journal=' . urlencode( (string) $close['closing_journal']['journal_no'] );
			}
			wp_redirect( admin_url( $url ) );
		} catch ( \Throwable $e ) {
			wp_redirect( admin_url( 'admin.php?page=sb-reports&close_error=' . urlencode( $e->getMessage() ) ) );
		}
		exit;
	}
	public function handleOpenPeriod(): void {
		if ( ! current_user_can( 'sb_close_period' ) ) { wp_die( 'Akses ditolak.', 403 ); }
		check_admin_referer( 'sb_open_period_admin' );
		try {
			$r = $this->periods->reopenLatest( get_current_user_id() );
			wp_redirect( admin_url( 'admin.php?page=sb-reports&opened=1&period_end=' . urlencode( (string) $r['period_end'] ) ) );
		} catch ( \Throwable $e ) {
			wp_redirect( admin_url( 'admin.php?page=sb-reports&close_error=' . urlencode( $e->getMessage() ) ) );
		}
		exit;
	}
}

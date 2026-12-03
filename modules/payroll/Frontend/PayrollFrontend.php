<?php
namespace SagaraBaja\Modules\Payroll\Frontend;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Payroll\Services\PayrollReportService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Payroll\Services\PayslipService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PayrollFrontend — halaman Penggajian front-end (Fase 2 Dashboard
 * Depan, pola E-Knowledge).
 *
 * Shortcode: [sb_payroll]
 * Halaman otomatis: /penggajian/ (id tersimpan di option
 * 'sb_payroll_page_id', dibuat idempoten via PageManager).
 *
 * Cakupan mengikuti PayrollAdmin untuk alur periode:
 *   - daftar periode + status (sb_view_payroll),
 *   - pratinjau periode baru → proses (sb_process_payroll) → kunci
 *     (sb_lock_payroll) lewat PayrollService, dengan nonce + audit log
 *     yang sama seperti back office,
 *   - cetak slip gaji memakai PayslipService (renderer HTML yang sama),
 *   - laporan penggajian (PayrollReportService): ringkasan per periode
 *     + kasbon berjalan.
 *
 * Komponen gaji (CRUD) SENGAJA tidak dipindah — tetap khusus Super
 * Admin di wp-admin (PayrollComponentAdmin).
 */
class PayrollFrontend {

	public const PAGE_SLUG   = 'penggajian';
	public const PAGE_OPTION = 'sb_payroll_page_id';
	public const PAGE_TITLE  = 'Penggajian — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_payroll', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_payroll_process', [ self::class, 'handleProcess' ] );
		add_action( 'admin_post_sb_fe_payroll_lock',    [ self::class, 'handleLock' ] );
		add_action( 'admin_post_sb_fe_print_payslip',   [ self::class, 'handlePrintPayslip' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_payroll]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	private static function detail_url( string $period ): string {
		return add_query_arg( 'period', $period, self::page_url() );
	}

	private static function rp( int $amount ): string {
		return MoneyFormat::rupiah( $amount );
	}

	// ── Data ─────────────────────────────────────────────────────────────────

	/**
	 * Daftar periode penggajian (sumber sama dengan PayrollAdmin).
	 *
	 * @return array<int, array>
	 */
	public static function list_periods(): array {
		return ( new PayrollService() )->listPeriods();
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_payroll' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat penggajian.' );
		}

		$view = sanitize_text_field( $_GET['view'] ?? '' );
		if ( $view === 'report' ) {
			return self::render_report();
		}
		$period = sanitize_text_field( $_GET['period'] ?? '' );
		if ( preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			return self::render_detail( $period );
		}
		return self::render_list();
	}

	private static function notices(): string {
		$out = '';
		if ( isset( $_GET['processed'] ) ) {
			$out .= '<div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Periode berhasil diproses menjadi draft.</div>';
		}
		if ( isset( $_GET['locked'] ) ) {
			$out .= '<div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Periode berhasil dikunci dan jurnal gaji diposting.</div>';
		}
		if ( ! empty( $_GET['payroll_error'] ) ) {
			$out .= '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:12px 16px;margin-bottom:14px;">' . esc_html( sanitize_text_field( $_GET['payroll_error'] ) ) . '</div>';
		}
		return $out;
	}

	private static function render_list(): string {
		$periods     = self::list_periods();
		$can_process = current_user_can( 'sb_process_payroll' );

		ob_start();
		?>
		<h2 style="margin:0 0 16px;font-size:24px;">Penggajian</h2>
		<?php echo self::notices(); ?>
		<p style="margin:0 0 14px;font-size:14px;"><a href="<?php echo esc_url( add_query_arg( 'view', 'report', self::page_url() ) ); ?>" style="color:#2563eb;">Laporan Penggajian →</a></p>

		<?php if ( $can_process ) : ?>
			<form method="get" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:16px;margin-bottom:16px;font-size:14px;display:flex;gap:12px;align-items:end;flex-wrap:wrap;">
				<label>Periode Baru (pratinjau dulu, baru proses)<br>
					<input type="month" name="period" value="<?php echo esc_attr( date( 'Y-m' ) ); ?>" required style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<button type="submit" style="padding:9px 18px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Lihat Pratinjau</button>
			</form>
		<?php endif; ?>

		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Periode</th><th style="padding:12px;">Status</th><th style="padding:12px;">Total Bruto</th><th style="padding:12px;">Total Potongan</th><th style="padding:12px;">Total Neto</th></tr></thead>
				<tbody>
				<?php foreach ( $periods as $p ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><a href="<?php echo esc_url( self::detail_url( (string) $p['period'] ) ); ?>" style="color:#2563eb;font-weight:600;text-decoration:none;"><?php echo esc_html( PayslipService::periodLabel( (string) $p['period'] ) ); ?></a></td>
						<td style="padding:12px;"><?php echo esc_html( (string) $p['status'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $p['total_gross'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $p['total_deductions'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><strong><?php echo esc_html( self::rp( (int) ( $p['total_net'] ?? 0 ) ) ); ?></strong></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $periods ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada periode penggajian.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function render_detail( string $period ): string {
		$service = new PayrollService();
		try {
			$row = $service->findPeriod( $period );
		} catch ( \InvalidArgumentException $e ) {
			return self::wrap( '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">' . esc_html( $e->getMessage() ) . ' <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>' );
		}

		$can_process = current_user_can( 'sb_process_payroll' );
		$can_lock    = current_user_can( 'sb_lock_payroll' );

		ob_start();
		?>
		<h2 style="margin:0 0 4px;font-size:24px;"><?php echo esc_html( PayslipService::periodLabel( $period ) ); ?><?php echo $row ? ' — ' . esc_html( (string) $row['status'] ) : ' — Pratinjau'; ?></h2>
		<p style="margin:0 0 16px;color:#64748b;font-size:14px;"><a href="<?php echo esc_url( self::page_url() ); ?>">Semua Periode</a></p>
		<?php echo self::notices(); ?>
		<?php
		if ( $row ) {
			$items = $service->listItems( (int) $row['id'] );
			echo '<p style="font-size:14px;">Total bruto <strong>' . esc_html( self::rp( (int) $row['total_gross'] ) ) . '</strong>, total potongan <strong>' . esc_html( self::rp( (int) $row['total_deductions'] ) ) . '</strong>, total neto <strong>' . esc_html( self::rp( (int) $row['total_net'] ) ) . '</strong>.'
				. ( ! empty( $row['journal_id'] ) ? ' Jurnal gaji #' . esc_html( (string) (int) $row['journal_id'] ) . '.' : '' ) . '</p>';
			echo self::render_items_table( $items, true );

			if ( (string) $row['status'] === 'draft' ) {
				if ( $can_process ) {
					echo self::action_form( 'sb_fe_payroll_process', 'sb_payroll_process_action', 'sb_payroll_process_nonce', $period, 'Hitung Ulang Draft', false );
				}
				if ( $can_lock ) {
					echo self::action_form( 'sb_fe_payroll_lock', 'sb_payroll_lock_action', 'sb_payroll_lock_nonce', $period, 'Kunci Periode + Posting Jurnal', true );
				}
			}
		} else {
			$preview = $service->preview( $period );
			echo '<p style="font-size:14px;">Ini pratinjau hitungan — belum tersimpan. Total bruto <strong>' . esc_html( self::rp( (int) $preview['total_gross'] ) ) . '</strong>, total potongan <strong>' . esc_html( self::rp( (int) $preview['total_deductions'] ) ) . '</strong>, total neto <strong>' . esc_html( self::rp( (int) $preview['total_net'] ) ) . '</strong>.</p>';
			echo self::render_items_table( $preview['items'], false );
			if ( $can_process ) {
				echo self::action_form( 'sb_fe_payroll_process', 'sb_payroll_process_action', 'sb_payroll_process_nonce', $period, 'Proses Periode Ini', false );
			} else {
				echo '<p style="font-size:14px;color:#64748b;">Anda hanya bisa melihat pratinjau — pemrosesan butuh hak proses penggajian.</p>';
			}
		}
		?>
		<?php
		return self::wrap( ob_get_clean() );
	}

	/**
	 * Tabel item gaji — dipakai untuk item tersimpan maupun pratinjau.
	 * Tombol slip hanya untuk item tersimpan (punya id).
	 *
	 * @param array<int, array> $items
	 */
	private static function render_items_table( array $items, bool $stored ): string {
		ob_start();
		?>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;margin-bottom:18px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Kode</th><th style="padding:12px;">Nama</th><th style="padding:12px;">Gaji Pokok</th><th style="padding:12px;">Lembur</th><th style="padding:12px;">Bruto</th><th style="padding:12px;">Kasbon</th><th style="padding:12px;">Potongan</th><th style="padding:12px;">Neto</th><?php echo $stored ? '<th style="padding:12px;">Aksi</th>' : ''; ?></tr></thead>
				<tbody>
				<?php if ( ! $items ) : ?><tr><td colspan="<?php echo $stored ? 9 : 8; ?>" style="padding:20px;text-align:center;color:#64748b;">Tidak ada karyawan aktif pada periode ini.</td></tr><?php endif; ?>
				<?php foreach ( $items as $item ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><strong><?php echo esc_html( (string) ( $item['employee_code'] ?? '' ) ); ?></strong></td>
						<td style="padding:12px;"><?php echo esc_html( (string) ( $item['name'] ?? '' ) ); ?><br><span style="color:#64748b;font-size:12px;"><?php echo esc_html( (string) ( $item['position'] ?? '' ) ); ?></span></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $item['base_salary'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( PayslipService::minutesLabel( (int) ( $item['overtime_minutes'] ?? 0 ) ) . ' — ' . self::rp( (int) ( $item['overtime_amount'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $item['gross'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $item['cash_advance_deduction'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $item['total_deductions'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><strong><?php echo esc_html( self::rp( (int) ( $item['net'] ?? 0 ) ) ); ?></strong></td>
						<?php if ( $stored ) : ?>
							<?php $print_url = admin_url( 'admin-post.php?action=sb_fe_print_payslip&id=' . (int) $item['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_payslip_' . (int) $item['id'] ) ); ?>
							<td style="padding:12px;"><a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Slip Gaji</a></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function action_form( string $action, string $nonce_action, string $nonce_field, string $period, string $label, bool $primary ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 8px 8px 0;">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $nonce_field ); ?>" value="<?php echo esc_attr( wp_create_nonce( $nonce_action ) ); ?>">
			<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
			<button type="submit" style="padding:10px 16px;border-radius:6px;font-weight:600;cursor:pointer;<?php echo $primary ? 'background:#2563eb;color:#fff;border:none;' : 'background:#fff;border:1px solid #2563eb;color:#2563eb;'; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
		return ob_get_clean();
	}

	private static function render_report(): string {
		$reports = new PayrollReportService();
		$periods = self::list_periods();
		$period  = sanitize_text_field( $_GET['period'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			$period = $periods ? (string) $periods[0]['period'] : date( 'Y-m' );
		}
		$summary   = $reports->periodSummary( $period );
		$advances  = $reports->outstandingAdvances();
		$employees = [];
		foreach ( ( new \SagaraBaja\Modules\Hr\Repositories\EmployeeRepository() )->list( '', 1000, 0 ) as $emp ) {
			$employees[ (int) $emp['id'] ] = $emp['name'];
		}

		ob_start();
		?>
		<h2 style="margin:0 0 4px;font-size:24px;">Laporan Penggajian</h2>
		<p style="margin:0 0 16px;color:#64748b;font-size:14px;"><a href="<?php echo esc_url( self::page_url() ); ?>">← Semua Periode</a></p>
		<form method="get" style="margin-bottom:14px;font-size:14px;">
			<input type="hidden" name="view" value="report">
			<label>Periode:
				<select name="period" onchange="this.form.submit()" style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
					<?php foreach ( $periods as $p ) : ?>
						<option value="<?php echo esc_attr( (string) $p['period'] ); ?>" <?php echo $period === (string) $p['period'] ? 'selected' : ''; ?>><?php echo esc_html( PayslipService::periodLabel( (string) $p['period'] ) . ' — ' . (string) $p['status'] ); ?></option>
					<?php endforeach; ?>
					<?php if ( ! $periods ) : ?><option value="<?php echo esc_attr( $period ); ?>"><?php echo esc_html( PayslipService::periodLabel( $period ) ); ?></option><?php endif; ?>
				</select>
			</label>
		</form>

		<?php if ( $summary['status'] === null ) : ?>
			<p style="font-size:14px;">Periode <?php echo esc_html( PayslipService::periodLabel( $period ) ); ?> belum diproses.</p>
		<?php else : ?>
			<p style="font-size:14px;"><?php echo esc_html( PayslipService::periodLabel( $period ) ); ?> — status <strong><?php echo esc_html( (string) $summary['status'] ); ?></strong>, <?php echo esc_html( (string) $summary['employee_count'] ); ?> karyawan. Total bruto <strong><?php echo esc_html( self::rp( (int) $summary['total_gross'] ) ); ?></strong>, total potongan <strong><?php echo esc_html( self::rp( (int) $summary['total_deductions'] ) ); ?></strong>, total neto <strong><?php echo esc_html( self::rp( (int) $summary['total_net'] ) ); ?></strong><?php echo $summary['journal_id'] ? ' · Jurnal gaji #' . esc_html( (string) $summary['journal_id'] ) : ''; ?>.</p>
			<?php echo self::render_items_table( $summary['items'], true ); ?>
		<?php endif; ?>

		<h3 style="margin:0 0 10px;">Kasbon Berjalan</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Karyawan</th><th style="padding:12px;">Tanggal Pengajuan</th><th style="padding:12px;">Jumlah</th><th style="padding:12px;">Sudah Dipotong</th><th style="padding:12px;">Sisa</th><th style="padding:12px;">Status</th></tr></thead>
				<tbody>
				<?php if ( ! $advances ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Tidak ada kasbon berjalan.</td></tr><?php endif; ?>
				<?php foreach ( $advances as $adv ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><?php echo esc_html( $employees[ (int) $adv['employee_id'] ] ?? ( '#' . (int) $adv['employee_id'] ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( (string) ( $adv['request_date'] ?? '' ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $adv['amount'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( self::rp( (int) ( $adv['deducted_amount'] ?? 0 ) ) ); ?></td>
						<td style="padding:12px;"><strong><?php echo esc_html( self::rp( (int) ( $adv['remaining'] ?? 0 ) ) ); ?></strong></td>
						<td style="padding:12px;"><?php echo esc_html( (string) ( $adv['status'] ?? '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container" style="max-width:1100px;margin:0 auto;padding:24px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_denied_view( string $message ): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">' . esc_html( $message ) . '</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">💰</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Penggajian — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk memproses penggajian dan mencetak slip gaji.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Handler admin-post (front-end) — nonce & audit sama seperti PayrollAdmin ──

	public static function handleProcess(): void {
		if ( ! current_user_can( 'sb_process_payroll' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_payroll_process_action', 'sb_payroll_process_nonce' );
		$period = sanitize_text_field( wp_unslash( $_POST['period'] ?? '' ) );
		try {
			$result = ( new PayrollService() )->process( $period, get_current_user_id() );
			AuditLogger::log( 'payroll_process', 'payroll_period', $period, null, [ 'total_gross' => (int) $result['total_gross'], 'total_net' => (int) $result['total_net'] ] );
			wp_safe_redirect( self::detail_url( $period ) . '&processed=1' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( self::detail_url( $period ) . '&payroll_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleLock(): void {
		if ( ! current_user_can( 'sb_lock_payroll' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_payroll_lock_action', 'sb_payroll_lock_nonce' );
		$period = sanitize_text_field( wp_unslash( $_POST['period'] ?? '' ) );
		try {
			$result = ( new PayrollService() )->lock( $period, get_current_user_id() );
			AuditLogger::log( 'payroll_lock', 'payroll_period', $period, [ 'status' => 'draft' ], [ 'status' => 'terkunci', 'journal_id' => $result['journal_id'] ] );
			wp_safe_redirect( self::detail_url( $period ) . '&locked=1' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( self::detail_url( $period ) . '&payroll_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handlePrintPayslip(): void {
		if ( ! current_user_can( 'sb_view_payroll' ) ) wp_die( 'Akses ditolak.' );
		$item_id = (int) ( $_GET['id'] ?? 0 );
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sb_print_payslip_' . $item_id ) ) {
			wp_die( 'Tautan slip tidak valid.' );
		}
		try {
			$payslip = ( new PayrollService() )->getPayslip( $item_id );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		$store = SettingsRepository::get_all();
		echo ( new PayslipService() )->render( $payslip['item'], $payslip['period'], $payslip['employee'], $store );
		exit;
	}
}

<?php
namespace SagaraBaja\Modules\Payroll\Admin;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
use SagaraBaja\Modules\Payroll\Services\PayrollReportService;
use SagaraBaja\Modules\Payroll\Services\PayrollService;
use SagaraBaja\Modules\Payroll\Services\PayslipService;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Halaman admin WordPress untuk penggajian: daftar periode + proses /
 * kunci, detail per karyawan (pratinjau + penyesuaian potongan),
 * slip gaji siap cetak, pengajuan + persetujuan lembur, kasbon,
 * pengaturan gaji pokok per karyawan, dan laporan penggajian
 * (ringkasan periode + kasbon berjalan, hanya baca).
 *
 * Pemetaan capability (mengikuti Roles.php yang sudah ada):
 * halaman + slip memakai sb_view_payroll; proses + ubah item draft
 * memakai sb_process_payroll; kunci memakai sb_lock_payroll;
 * putusan lembur memakai sb_approve_overtime; gaji pokok memakai
 * sb_process_payroll (hanya Ramdan/Owner — lebih ketat dari
 * sb_manage_employees yang juga dipegang Admin). Peran yang
 * memegang sb_view_payroll / sb_process_payroll / sb_lock_payroll
 * saat ini hanya Owner — Admin/Keuangan tidak punya akses payroll.
 */
class PayrollAdmin {
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menus' ], 20 );
		add_action( 'admin_post_sb_payroll_process', [ self::class, 'handle_process' ] );
		add_action( 'admin_post_sb_payroll_lock', [ self::class, 'handle_lock' ] );
		add_action( 'admin_post_sb_payroll_update_item', [ self::class, 'handle_update_item' ] );
		add_action( 'admin_post_sb_payroll_set_salary', [ self::class, 'handle_set_salary' ] );
		add_action( 'admin_post_sb_overtime_save', [ self::class, 'handle_overtime_save' ] );
		add_action( 'admin_post_sb_overtime_decide', [ self::class, 'handle_overtime_decide' ] );
		add_action( 'admin_post_sb_cash_advance_save', [ self::class, 'handle_cash_advance_save' ] );
		add_action( 'admin_post_sb_cash_advance_decide', [ self::class, 'handle_cash_advance_decide' ] );
		add_action( 'admin_post_sb_print_payslip', [ self::class, 'handle_print_payslip' ] );
	}

	public static function add_menus(): void {
		add_submenu_page(
			'sagara-baja',
			__( 'Penggajian', 'sagara-baja-suite' ),
			__( 'Penggajian', 'sagara-baja-suite' ),
			Capabilities::VIEW_PAYROLL,
			'sb-payroll',
			[ self::class, 'render_payroll_page' ]
		);
	}

	public static function handle_process(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_process_action', 'sb_payroll_process_nonce' );

		$period  = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		$service = new PayrollService();

		try {
			$result = $service->process( $period, get_current_user_id() );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [] );
		}

		AuditLogger::log( 'payroll_process', 'payroll_period', $period, null, [ 'total_gross' => (int) $result['total_gross'], 'total_net' => (int) $result['total_net'] ] );

		self::redirect_with_notice( 'processed', [ 'view' => 'detail', 'period' => $period ] );
	}

	public static function handle_lock(): void {
		if ( ! current_user_can( Capabilities::LOCK_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_lock_action', 'sb_payroll_lock_nonce' );

		$period  = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		$service = new PayrollService();

		try {
			$result = $service->lock( $period, get_current_user_id() );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'detail', 'period' => $period ] );
		}

		AuditLogger::log( 'payroll_lock', 'payroll_period', $period, [ 'status' => 'draft' ], [ 'status' => 'terkunci', 'journal_id' => $result['journal_id'] ] );

		self::redirect_with_notice( 'locked', [ 'view' => 'detail', 'period' => $period ] );
	}

	public static function handle_update_item(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_update_item_action', 'sb_payroll_update_item_nonce' );

		$item_id = isset( $_POST['item_id'] ) ? (int) $_POST['item_id'] : 0;
		$period  = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		$data    = [];
		foreach ( [ 'bpjs_amount', 'pph21_amount', 'other_deduction' ] as $field ) {
			if ( isset( $_POST[ $field ] ) ) {
				$data[ $field ] = MoneyFormat::parse_post_money( $_POST[ $field ] );
			}
		}
		if ( isset( $_POST['components'] ) && is_array( $_POST['components'] ) ) {
			$components = [];
			foreach ( $_POST['components'] as $component_id => $amount ) {
				$components[ (int) $component_id ] = MoneyFormat::parse_post_money( $amount );
			}
			$data['components'] = $components;
		}
		$service = new PayrollService();

		try {
			$service->updateDraftItem( $item_id, $data );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'detail', 'period' => $period ] );
		}

		AuditLogger::log( 'payroll_item_update', 'payroll_item', (string) $item_id, null, $data );

		self::redirect_with_notice( 'itemupdated', [ 'view' => 'detail', 'period' => $period ] );
	}

	public static function handle_set_salary(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_set_salary_action', 'sb_payroll_set_salary_nonce' );

		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$amount      = isset( $_POST['base_salary'] ) ? MoneyFormat::parse_post_money( $_POST['base_salary'] ) : 0;
		$service     = new PayrollService();

		try {
			$service->setBaseSalary( $employee_id, $amount );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'salaries' ] );
		}

		self::redirect_with_notice( 'salarysaved', [ 'view' => 'salaries' ] );
	}

	public static function handle_overtime_save(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_overtime_save_action', 'sb_overtime_save_nonce' );

		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$work_date   = isset( $_POST['work_date'] ) ? sanitize_text_field( wp_unslash( $_POST['work_date'] ) ) : '';
		$minutes     = isset( $_POST['minutes'] ) ? (int) $_POST['minutes'] : 0;
		$reason      = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$component_id = isset( $_POST['component_id'] ) && (int) $_POST['component_id'] > 0 ? (int) $_POST['component_id'] : null;
		$service     = new PayrollService();

		try {
			$id = $service->requestOvertime( $employee_id, $work_date, $minutes, $reason, $component_id, get_current_user_id(), sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ?? '' ) ) ?: null );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'overtime' ] );
		}

		AuditLogger::log( 'overtime_create', 'overtime', (string) $id, null, [ 'employee_id' => $employee_id, 'work_date' => $work_date, 'minutes' => $minutes, 'component_id' => $component_id ] );

		self::redirect_with_notice( 'overtimesaved', [ 'view' => 'overtime' ] );
	}

	public static function handle_overtime_decide(): void {
		if ( ! current_user_can( Capabilities::APPROVE_OVERTIME ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_overtime_decide_action', 'sb_overtime_decide_nonce' );

		$overtime_id = isset( $_POST['overtime_id'] ) ? (int) $_POST['overtime_id'] : 0;
		$decision    = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : '';
		$service     = new PayrollService();

		try {
			$service->decideOvertime( $overtime_id, $decision, get_current_user_id() );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'overtime' ] );
		}

		AuditLogger::log( 'overtime_decide', 'overtime', (string) $overtime_id, [ 'status' => 'diajukan' ], [ 'status' => $decision ] );

		self::redirect_with_notice( 'overtimedecided', [ 'view' => 'overtime' ] );
	}

	public static function handle_cash_advance_save(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_cash_advance_save_action', 'sb_cash_advance_save_nonce' );

		$employee_id  = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$amount       = isset( $_POST['amount'] ) ? MoneyFormat::parse_post_money( $_POST['amount'] ) : 0;
		$request_date = isset( $_POST['request_date'] ) ? sanitize_text_field( wp_unslash( $_POST['request_date'] ) ) : '';
		$reason       = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		$service      = new PayrollService();

		try {
			$id = $service->requestCashAdvance( $employee_id, $amount, $request_date, $reason, get_current_user_id(), sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ?? '' ) ) ?: null );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'advances' ] );
		}

		AuditLogger::log( 'cash_advance_create', 'cash_advance', (string) $id, null, [ 'employee_id' => $employee_id, 'amount' => $amount, 'request_date' => $request_date ] );

		self::redirect_with_notice( 'advancesaved', [ 'view' => 'advances' ] );
	}

	public static function handle_cash_advance_decide(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_cash_advance_decide_action', 'sb_cash_advance_decide_nonce' );

		$advance_id = isset( $_POST['advance_id'] ) ? (int) $_POST['advance_id'] : 0;
		$decision   = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : '';
		$service    = new PayrollService();

		$source = isset( $_POST['source_account'] ) ? sanitize_text_field( wp_unslash( $_POST['source_account'] ) ) : 'kas';
		try {
			$service->decideCashAdvance( $advance_id, $decision, get_current_user_id(), $source );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [ 'view' => 'advances' ] );
		}

		AuditLogger::log( 'cash_advance_decide', 'cash_advance', (string) $advance_id, [ 'status' => 'diajukan' ], [ 'status' => $decision, 'source_account' => $source ] );

		self::redirect_with_notice( 'advancedecided', [ 'view' => 'advances' ] );
	}

	public static function handle_print_payslip(): void {
		if ( ! current_user_can( Capabilities::VIEW_PAYROLL ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		$item_id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sb_print_payslip_' . $item_id ) ) {
			wp_die( esc_html__( 'Tautan slip tidak valid.', 'sagara-baja-suite' ) );
		}

		$service = new PayrollService();
		try {
			$payslip = $service->getPayslip( $item_id );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}

		$store  = SettingsRepository::get_all();
		$render = new PayslipService();
		echo $render->render( $payslip['item'], $payslip['period'], $payslip['employee'], $store, $GLOBALS['wpdb'], $payslip['components'] ?? [] );
		exit;
	}

	public static function render_payroll_page(): void {
		if ( ! current_user_can( Capabilities::VIEW_PAYROLL ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$view = isset( $_GET['view'] ) ? sanitize_text_field( wp_unslash( $_GET['view'] ) ) : 'periods';
		if ( ! in_array( $view, [ 'periods', 'detail', 'overtime', 'advances', 'salaries', 'laporan' ], true ) ) {
			$view = 'periods';
		}

		$notice = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error  = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Penggajian', 'sagara-baja-suite' ); ?></h1>

			<?php echo MoneyFormat::script(); ?>

			<?php if ( $notice === 'processed' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Gaji periode tersebut berhasil diproses (draft).', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'locked' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Periode gaji berhasil dikunci dan jurnal gaji sudah diposting.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'itemupdated' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Potongan item gaji berhasil diubah.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'salarysaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Gaji pokok berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'overtimesaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pengajuan lembur berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'overtimedecided' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pengajuan lembur berhasil diputuskan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'advancesaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pengajuan kasbon berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'advancedecided' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Pengajuan kasbon berhasil diputuskan.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $error !== '' ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper" style="margin-top:15px;">
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll', 'view' => 'periods' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'periods' || $view === 'detail' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Periode Gaji', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll', 'view' => 'overtime' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'overtime' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Lembur', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll', 'view' => 'advances' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'advances' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Kasbon', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll', 'view' => 'salaries' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'salaries' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Gaji Pokok', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll', 'view' => 'laporan' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab <?php echo $view === 'laporan' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Laporan', 'sagara-baja-suite' ); ?></a>
			</nav>

			<?php
			if ( $view === 'detail' ) {
				self::render_detail_view();
			} elseif ( $view === 'overtime' ) {
				self::render_overtime_view();
			} elseif ( $view === 'advances' ) {
				self::render_advances_view();
			} elseif ( $view === 'salaries' ) {
				self::render_salaries_view();
			} elseif ( $view === 'laporan' ) {
				self::render_report_view();
			} else {
				self::render_periods_view();
			}
			?>
		</div>
		<?php
	}

	private static function render_periods_view(): void {
		$service = new PayrollService();
		$periods = $service->listPeriods();
		$can_process = current_user_can( Capabilities::PROCESS_PAYROLL );
		?>
		<h2 style="margin-top:15px;"><?php esc_html_e( 'Proses Gaji Periode Baru', 'sagara-baja-suite' ); ?></h2>
		<?php if ( $can_process ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sb_payroll_process">
				<?php wp_nonce_field( 'sb_payroll_process_action', 'sb_payroll_process_nonce' ); ?>
				<label for="sb-payroll-period"><?php esc_html_e( 'Periode', 'sagara-baja-suite' ); ?></label>
				<input type="month" id="sb-payroll-period" name="period" value="<?php echo esc_attr( SbTime::format( 'Y-m' ) ); ?>" required>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Proses Gaji (Draft)', 'sagara-baja-suite' ); ?></button>
			</form>
			<p><?php esc_html_e( 'Proses membuat draft per karyawan aktif (gaji pokok + lembur yang disetujui − kasbon yang disetujui). Draft boleh diproses ulang; kunci membuat periode final dan memposting jurnal gaji.', 'sagara-baja-suite' ); ?></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Daftar Periode', 'sagara-baja-suite' ); ?></h2>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Periode', 'sagara-baja-suite' ); ?></th>
					<th style="width: 100px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Total Bruto', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Total Potongan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Total Neto', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Jurnal', 'sagara-baja-suite' ); ?></th>
					<th style="width: 100px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $periods ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Belum ada periode gaji. Proses periode pertama di atas.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $periods as $p ) : ?>
						<tr>
							<td><strong><?php echo esc_html( PayslipService::periodLabel( (string) $p['period'] ) ); ?></strong></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $p['status'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $p['total_gross'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $p['total_deductions'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $p['total_net'] ) ); ?></td>
							<td><?php echo ! empty( $p['journal_id'] ) ? esc_html( '#' . (int) $p['journal_id'] ) : '-'; ?></td>
							<td><a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll', 'view' => 'detail', 'period' => $p['period'] ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Detail', 'sagara-baja-suite' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_detail_view(): void {
		$service = new PayrollService();
		$period  = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $period ) ) {
			echo '<p>' . esc_html__( 'Periode tidak valid.', 'sagara-baja-suite' ) . '</p>';
			return;
		}
		$row = $service->findPeriod( $period );
		if ( ! $row ) {
			echo '<p>' . esc_html__( 'Periode gaji belum diproses.', 'sagara-baja-suite' ) . '</p>';
			return;
		}
		$items      = $service->listItems( (int) $row['id'] );
		$is_draft   = (string) $row['status'] === 'draft';
		$can_lock   = $is_draft && current_user_can( Capabilities::LOCK_PAYROLL );
		$can_process = $is_draft && current_user_can( Capabilities::PROCESS_PAYROLL );
		$component_service = new PayrollComponentService();
		$manual_components = [];
		foreach ( $component_service->listComponents( 'potongan', true ) as $component ) {
			if ( (string) ( $component['calc_type'] ?? '' ) === 'manual' ) {
				$manual_components[] = $component;
			}
		}
		$item_components = [];
		foreach ( $items as $item ) {
			$item_components[ (int) $item['id'] ] = $component_service->listItemComponents( (int) $item['id'] );
		}
		?>
		<h2 style="margin-top:15px;"><?php echo esc_html( PayslipService::periodLabel( $period ) . ' — ' . (string) $row['status'] ); ?></h2>
		<p>
			<?php echo esc_html( sprintf( __( 'Total bruto %s, total potongan %s, total neto %s.', 'sagara-baja-suite' ), self::rupiah( (int) $row['total_gross'] ), self::rupiah( (int) $row['total_deductions'] ), self::rupiah( (int) $row['total_net'] ) ) ); ?>
			<?php if ( ! empty( $row['journal_id'] ) ) : ?>
				<?php echo esc_html( sprintf( __( 'Jurnal gaji #%d.', 'sagara-baja-suite' ), (int) $row['journal_id'] ) ); ?>
			<?php endif; ?>
		</p>
		<?php if ( $can_process ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
				<input type="hidden" name="action" value="sb_payroll_process">
				<?php wp_nonce_field( 'sb_payroll_process_action', 'sb_payroll_process_nonce' ); ?>
				<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Hitung Ulang Draft', 'sagara-baja-suite' ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( $can_lock ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" data-sb-confirm="<?php echo esc_attr( __( 'Kunci periode ini? Gaji yang sudah dikunci tidak dapat diubah dan jurnal gaji akan diposting.', 'sagara-baja-suite' ) ); ?>">
				<input type="hidden" name="action" value="sb_payroll_lock">
				<?php wp_nonce_field( 'sb_payroll_lock_action', 'sb_payroll_lock_nonce' ); ?>
				<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Kunci Periode + Posting Jurnal', 'sagara-baja-suite' ); ?></button>
			</form>
		<?php endif; ?>

		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th style="width: 80px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Gaji Pokok', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Lembur', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Bruto', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Kasbon', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Potongan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Neto', 'sagara-baja-suite' ); ?></th>
					<th style="width: 210px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $items ) ) : ?>
					<tr><td colspan="9"><?php esc_html_e( 'Tidak ada karyawan aktif pada periode ini.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $items as $item ) : ?>
						<tr>
							<td><strong><?php echo esc_html( (string) $item['employee_code'] ); ?></strong></td>
							<td><?php echo esc_html( (string) $item['name'] ); ?><br><small><?php echo esc_html( (string) $item['position'] ); ?></small><?php $breakdown = self::component_breakdown( $item_components[ (int) $item['id'] ] ?? [] ); if ( $breakdown !== '' ) : ?><br><small><?php echo esc_html( $breakdown ); ?></small><?php endif; ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $item['base_salary'] ) ); ?></td>
							<td><?php echo esc_html( PayslipService::minutesLabel( (int) $item['overtime_minutes'] ) . ' — ' . self::rupiah( (int) $item['overtime_amount'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $item['gross'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $item['cash_advance_deduction'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $item['total_deductions'] ) ); ?></td>
							<td><strong><?php echo esc_html( self::rupiah( (int) $item['net'] ) ); ?></strong></td>
							<td>
								<a href="<?php echo esc_url( admin_url( 'admin-post.php?action=sb_print_payslip&id=' . (int) $item['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_payslip_' . (int) $item['id'] ) ) ); ?>" class="button" target="_blank"><?php esc_html_e( 'Slip Gaji', 'sagara-baja-suite' ); ?></a>
								<?php if ( $is_draft && $can_process ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_payroll_update_item">
										<?php wp_nonce_field( 'sb_payroll_update_item_action', 'sb_payroll_update_item_nonce' ); ?>
										<input type="hidden" name="item_id" value="<?php echo esc_attr( (int) $item['id'] ); ?>">
										<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
										<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="bpjs_amount" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) $item['bpjs_amount'] ) ); ?>" style="width:120px;" title="<?php esc_attr_e( 'BPJS', 'sagara-baja-suite' ); ?>">
										<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="pph21_amount" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) $item['pph21_amount'] ) ); ?>" style="width:120px;" title="<?php esc_attr_e( 'PPh 21', 'sagara-baja-suite' ); ?>">
										<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="other_deduction" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) $item['other_deduction'] ) ); ?>" style="width:120px;" title="<?php esc_attr_e( 'Potongan lain', 'sagara-baja-suite' ); ?>">
										<?php foreach ( $manual_components as $component ) : ?>
											<?php $current = 0; foreach ( $item_components[ (int) $item['id'] ] ?? [] as $ic ) { if ( (int) $ic['component_id'] === (int) $component['id'] ) { $current = (int) $ic['amount']; } } ?>
											<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="components[<?php echo esc_attr( (int) $component['id'] ); ?>]" value="<?php echo esc_attr( MoneyFormat::rupiah( $current ) ); ?>" style="width:120px;" title="<?php echo esc_attr( (string) $component['name'] ); ?>">
										<?php endforeach; ?>
										<button type="submit" class="button"><?php esc_html_e( 'Simpan Potongan', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php if ( $is_draft ) : ?>
			<p><?php esc_html_e( 'Kolom angka pada tombol Simpan Potongan adalah BPJS, PPh 21, potongan lain-lain, lalu komponen potongan manual yang aktif (rupiah). Keduanya opsional dan default 0 — skema BPJS/PPh 21 belum diputuskan Owner. Komponen potongan tetap/persen dihitung otomatis dari master komponen gaji dan tidak bisa diubah per item.', 'sagara-baja-suite' ); ?></p>
		<?php endif; ?>
		<?php
	}

	private static function render_overtime_view(): void {
		$service   = new PayrollService();
		$repo      = new EmployeeRepository();
		$employees = $repo->list( '', 1000, 0 );
		$requests  = $service->listOvertimeRequests();
		$names     = self::employee_names( array_column( $requests, 'employee_id' ) );
		$can_decide = current_user_can( Capabilities::APPROVE_OVERTIME );
		$config     = $service->overtimeRateConfig();
		$component_service = new PayrollComponentService();
		$overtime_types    = $component_service->listComponents( 'lembur', true );
		$type_names        = [];
		foreach ( $overtime_types as $type ) {
			$type_names[ (int) $type['id'] ] = (string) $type['name'];
		}
		?>
		<h2 style="margin-top:15px;"><?php esc_html_e( 'Ajukan Lembur', 'sagara-baja-suite' ); ?></h2>
		<p><?php echo esc_html( sprintf( __( 'Tarif lembur per jam = gaji pokok / %d × pengali jenis lembur (default %s bila tanpa jenis). Hanya lembur yang disetujui yang dihitung dalam gaji.', 'sagara-baja-suite' ), $config['divisor'], rtrim( rtrim( number_format( $config['multiplier'], 2, ',', '.' ), '0' ), ',' ) ) ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sb_overtime_save">
			<?php wp_nonce_field( 'sb_overtime_save_action', 'sb_overtime_save_nonce' ); ?>
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<table class="form-table">
				<tr>
					<th scope="row"><label for="sb-ot-employee"><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></label></th>
					<td>
						<select id="sb-ot-employee" name="employee_id" required>
							<option value=""><?php esc_html_e( '— Pilih —', 'sagara-baja-suite' ); ?></option>
							<?php foreach ( $employees as $emp ) : ?>
								<option value="<?php echo esc_attr( (int) $emp['id'] ); ?>"><?php echo esc_html( $emp['name'] . ' (' . $emp['employee_code'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ot-date"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="date" id="sb-ot-date" name="work_date" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ot-minutes"><?php esc_html_e( 'Durasi (menit)', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="number" id="sb-ot-minutes" name="minutes" min="1" max="1440" step="1" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ot-type"><?php esc_html_e( 'Jenis Lembur', 'sagara-baja-suite' ); ?></label></th>
					<td>
						<select id="sb-ot-type" name="component_id">
							<option value=""><?php esc_html_e( '— Lembur biasa (pengali default) —', 'sagara-baja-suite' ); ?></option>
							<?php foreach ( $overtime_types as $type ) : ?>
								<option value="<?php echo esc_attr( (int) $type['id'] ); ?>"><?php echo esc_html( (string) $type['name'] . ' (× ' . rtrim( rtrim( number_format( (float) $type['calc_value'], 2, ',', '.' ), '0' ), ',' ) . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ot-reason"><?php esc_html_e( 'Alasan', 'sagara-baja-suite' ); ?></label></th>
					<td><textarea id="sb-ot-reason" name="reason" rows="2" class="large-text"></textarea></td>
				</tr>
			</table>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Pengajuan', 'sagara-baja-suite' ); ?></button></p>
		</form>

		<h2><?php esc_html_e( 'Daftar Pengajuan Lembur', 'sagara-baja-suite' ); ?></h2>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></th>
					<th style="width: 130px;"><?php esc_html_e( 'Durasi', 'sagara-baja-suite' ); ?></th>
					<th style="width: 140px;"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Alasan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 100px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 170px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $requests ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Belum ada pengajuan lembur.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $requests as $req ) : ?>
						<tr>
							<td><?php echo esc_html( $names[ (int) $req['employee_id'] ] ?? ( '#' . (int) $req['employee_id'] ) ); ?></td>
							<td><?php echo esc_html( (string) $req['work_date'] ); ?></td>
							<td><?php echo esc_html( PayslipService::minutesLabel( (int) $req['minutes'] ) ); ?></td>
							<td><?php echo esc_html( ! empty( $req['component_id'] ) ? ( $type_names[ (int) $req['component_id'] ] ?? ( '#' . (int) $req['component_id'] ) ) : 'Lembur biasa' ); ?></td>
							<td><?php echo esc_html( (string) ( $req['reason'] ?? '-' ) ); ?></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $req['status'] ) ); ?></td>
							<td>
								<?php if ( $req['status'] === 'diajukan' && $can_decide ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_overtime_decide">
										<?php wp_nonce_field( 'sb_overtime_decide_action', 'sb_overtime_decide_nonce' ); ?>
										<input type="hidden" name="overtime_id" value="<?php echo esc_attr( (int) $req['id'] ); ?>">
										<input type="hidden" name="decision" value="disetujui">
										<button type="submit" class="button button-primary"><?php esc_html_e( 'Setujui', 'sagara-baja-suite' ); ?></button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_overtime_decide">
										<?php wp_nonce_field( 'sb_overtime_decide_action', 'sb_overtime_decide_nonce' ); ?>
										<input type="hidden" name="overtime_id" value="<?php echo esc_attr( (int) $req['id'] ); ?>">
										<input type="hidden" name="decision" value="ditolak">
										<button type="submit" class="button"><?php esc_html_e( 'Tolak', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php else : ?>
									-
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_advances_view(): void {
		$service   = new PayrollService();
		$repo      = new EmployeeRepository();
		$employees = $repo->list( '', 1000, 0 );
		$advances  = $service->listCashAdvances();
		$names     = self::employee_names( array_column( $advances, 'employee_id' ) );
		$can_decide = current_user_can( Capabilities::PROCESS_PAYROLL );
		?>
		<h2 style="margin-top:15px;"><?php esc_html_e( 'Ajukan Kasbon', 'sagara-baja-suite' ); ?></h2>
		<p><?php esc_html_e( 'Hanya kasbon yang disetujui yang dipotong dari gaji periode berjalan. Sisa yang belum lunas dibawa ke periode berikut.', 'sagara-baja-suite' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sb_cash_advance_save">
			<?php wp_nonce_field( 'sb_cash_advance_save_action', 'sb_cash_advance_save_nonce' ); ?>
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<table class="form-table">
				<tr>
					<th scope="row"><label for="sb-ca-employee"><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></label></th>
					<td>
						<select id="sb-ca-employee" name="employee_id" required>
							<option value=""><?php esc_html_e( '— Pilih —', 'sagara-baja-suite' ); ?></option>
							<?php foreach ( $employees as $emp ) : ?>
								<option value="<?php echo esc_attr( (int) $emp['id'] ); ?>"><?php echo esc_html( $emp['name'] . ' (' . $emp['employee_code'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ca-amount"><?php esc_html_e( 'Jumlah (Rp)', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-ca-amount" name="amount" placeholder="Rp 0" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ca-date"><?php esc_html_e( 'Tanggal Pengajuan', 'sagara-baja-suite' ); ?></label></th>
					<td><input type="date" id="sb-ca-date" name="request_date" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb-ca-reason"><?php esc_html_e( 'Alasan', 'sagara-baja-suite' ); ?></label></th>
					<td><textarea id="sb-ca-reason" name="reason" rows="2" class="large-text"></textarea></td>
				</tr>
			</table>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Pengajuan', 'sagara-baja-suite' ); ?></button></p>
		</form>

		<h2><?php esc_html_e( 'Daftar Kasbon', 'sagara-baja-suite' ); ?></h2>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Jumlah', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Sudah Dipotong', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Alasan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 100px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 170px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $advances ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Belum ada pengajuan kasbon.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $advances as $adv ) : ?>
						<tr>
							<td><?php echo esc_html( $names[ (int) $adv['employee_id'] ] ?? ( '#' . (int) $adv['employee_id'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $adv['amount'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $adv['deducted_amount'] ) ); ?></td>
							<td><?php echo esc_html( (string) $adv['request_date'] ); ?></td>
							<td><?php echo esc_html( (string) ( $adv['reason'] ?? '-' ) ); ?></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $adv['status'] ) ); ?></td>
							<td>
								<?php if ( $adv['status'] === 'diajukan' && $can_decide ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_cash_advance_decide">
										<?php wp_nonce_field( 'sb_cash_advance_decide_action', 'sb_cash_advance_decide_nonce' ); ?>
										<input type="hidden" name="advance_id" value="<?php echo esc_attr( (int) $adv['id'] ); ?>">
										<input type="hidden" name="decision" value="disetujui">
										<button type="submit" class="button button-primary"><?php esc_html_e( 'Setujui', 'sagara-baja-suite' ); ?></button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_cash_advance_decide">
										<?php wp_nonce_field( 'sb_cash_advance_decide_action', 'sb_cash_advance_decide_nonce' ); ?>
										<input type="hidden" name="advance_id" value="<?php echo esc_attr( (int) $adv['id'] ); ?>">
										<input type="hidden" name="decision" value="ditolak">
										<button type="submit" class="button"><?php esc_html_e( 'Tolak', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php else : ?>
									-
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_salaries_view(): void {
		$repo      = new EmployeeRepository();
		$employees = $repo->list( '', 1000, 0 );
		// Gaji pokok hanya Ramdan: cap penggajian, bukan MANAGE_EMPLOYEES (Admin).
		$can_edit  = current_user_can( Capabilities::PROCESS_PAYROLL );
		?>
		<h2 style="margin-top:15px;"><?php esc_html_e( 'Gaji Pokok Bulanan', 'sagara-baja-suite' ); ?></h2>
		<p><?php esc_html_e( 'Gaji pokok dipakai sebagai dasar hitung gaji dan tarif lembur (gaji pokok / 173 per jam). Perubahan berlaku untuk periode berikutnya, bukan periode yang sudah dikunci.', 'sagara-baja-suite' ); ?></p>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th style="width: 100px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
					<th style="width: 150px;"><?php esc_html_e( 'Jabatan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 180px;"><?php esc_html_e( 'Gaji Pokok', 'sagara-baja-suite' ); ?></th>
					<?php if ( $can_edit ) : ?>
						<th style="width: 260px;"><?php esc_html_e( 'Ubah', 'sagara-baja-suite' ); ?></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $employees ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'Belum ada karyawan aktif.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $employees as $emp ) : ?>
						<tr>
							<td><strong><?php echo esc_html( (string) $emp['employee_code'] ); ?></strong></td>
							<td><?php echo esc_html( (string) $emp['name'] ); ?></td>
							<td><?php echo esc_html( (string) $emp['position'] ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) ( $emp['base_salary'] ?? 0 ) ) ); ?></td>
							<?php if ( $can_edit ) : ?>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_payroll_set_salary">
										<?php wp_nonce_field( 'sb_payroll_set_salary_action', 'sb_payroll_set_salary_nonce' ); ?>
										<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
										<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="base_salary" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) ( $emp['base_salary'] ?? 0 ) ) ); ?>" style="width:160px;">
										<button type="submit" class="button"><?php esc_html_e( 'Simpan', 'sagara-baja-suite' ); ?></button>
									</form>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_report_view(): void {
		$payroll = new PayrollService();
		$reports = new PayrollReportService( $payroll );
		$periods = $payroll->listPeriods();

		$period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : '';
		if ( $period === '' && ! empty( $periods ) ) {
			$period = (string) $periods[0]['period'];
		}
		$summary = null;
		if ( $period !== '' && preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $period ) ) {
			$summary = $reports->periodSummary( $period );
		}

		$advances = $reports->outstandingAdvances();
		$names    = self::employee_names( array_column( $advances, 'employee_id' ) );
		$total_remaining = 0;
		foreach ( $advances as $adv ) {
			$total_remaining += (int) ( $adv['remaining'] ?? 0 );
		}
		?>
		<h2 style="margin-top:15px;"><?php esc_html_e( 'Laporan Penggajian', 'sagara-baja-suite' ); ?></h2>
		<p><?php esc_html_e( 'Ringkasan gaji per periode dan kasbon yang masih berjalan. Laporan ini hanya membaca data — tidak mengubah gaji, kasbon, atau periode.', 'sagara-baja-suite' ); ?></p>

		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="sb-payroll">
			<input type="hidden" name="view" value="laporan">
			<label for="sb-report-period"><?php esc_html_e( 'Periode', 'sagara-baja-suite' ); ?></label>
			<select id="sb-report-period" name="period">
				<?php if ( empty( $periods ) ) : ?>
					<option value=""><?php esc_html_e( '— Belum ada periode —', 'sagara-baja-suite' ); ?></option>
				<?php else : ?>
					<?php foreach ( $periods as $p ) : ?>
						<option value="<?php echo esc_attr( (string) $p['period'] ); ?>" <?php selected( $period, (string) $p['period'] ); ?>><?php echo esc_html( PayslipService::periodLabel( (string) $p['period'] ) . ' — ' . (string) $p['status'] ); ?></option>
					<?php endforeach; ?>
				<?php endif; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Tampilkan', 'sagara-baja-suite' ); ?></button>
		</form>

		<?php if ( $summary === null ) : ?>
			<p><?php esc_html_e( 'Pilih periode yang sudah diproses untuk melihat ringkasannya.', 'sagara-baja-suite' ); ?></p>
		<?php elseif ( $summary['status'] === null ) : ?>
			<h2><?php echo esc_html( PayslipService::periodLabel( $period ) ); ?></h2>
			<p><?php esc_html_e( 'Periode ini belum diproses — ringkasan masih kosong (semua total Rp 0).', 'sagara-baja-suite' ); ?></p>
		<?php else : ?>
			<h2><?php echo esc_html( PayslipService::periodLabel( $period ) . ' — ' . (string) $summary['status'] ); ?></h2>
			<p>
				<?php echo esc_html( sprintf( __( '%d karyawan — total bruto %s, total potongan %s, total neto %s.', 'sagara-baja-suite' ), (int) $summary['employee_count'], self::rupiah( (int) $summary['total_gross'] ), self::rupiah( (int) $summary['total_deductions'] ), self::rupiah( (int) $summary['total_net'] ) ) ); ?>
				<?php if ( ! empty( $summary['journal_id'] ) ) : ?>
					<?php echo esc_html( sprintf( __( 'Jurnal gaji #%d.', 'sagara-baja-suite' ), (int) $summary['journal_id'] ) ); ?>
				<?php endif; ?>
			</p>
			<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
				<thead>
					<tr>
						<th style="width: 80px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
						<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Gaji Pokok', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Lembur', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Bruto', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Kasbon', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Potongan', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Neto', 'sagara-baja-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $summary['items'] ) ) : ?>
						<tr><td colspan="8"><?php esc_html_e( 'Tidak ada karyawan pada periode ini.', 'sagara-baja-suite' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $summary['items'] as $item ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $item['employee_code'] ); ?></strong></td>
								<td><?php echo esc_html( (string) $item['name'] ); ?><br><small><?php echo esc_html( (string) $item['position'] ); ?></small></td>
								<td><?php echo esc_html( self::rupiah( (int) $item['base_salary'] ) ); ?></td>
								<td><?php echo esc_html( PayslipService::minutesLabel( (int) $item['overtime_minutes'] ) . ' — ' . self::rupiah( (int) $item['overtime_amount'] ) ); ?></td>
								<td><?php echo esc_html( self::rupiah( (int) $item['gross'] ) ); ?></td>
								<td><?php echo esc_html( self::rupiah( (int) $item['cash_advance_deduction'] ) ); ?></td>
								<td><?php echo esc_html( self::rupiah( (int) $item['total_deductions'] ) ); ?></td>
								<td><strong><?php echo esc_html( self::rupiah( (int) $item['net'] ) ); ?></strong></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Kasbon yang Masih Berjalan', 'sagara-baja-suite' ); ?></h2>
		<p><?php echo esc_html( sprintf( __( 'Total sisa yang belum dipotong: %s.', 'sagara-baja-suite' ), self::rupiah( $total_remaining ) ) ); ?></p>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Jumlah', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Sudah Dipotong', 'sagara-baja-suite' ); ?></th>
					<th style="width: 120px;"><?php esc_html_e( 'Sisa', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Tanggal', 'sagara-baja-suite' ); ?></th>
					<th style="width: 100px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
					<th style="width: 110px;"><?php esc_html_e( 'Periode Potong', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $advances ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Tidak ada kasbon yang masih berjalan.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $advances as $adv ) : ?>
						<tr>
							<td><?php echo esc_html( $names[ (int) $adv['employee_id'] ] ?? ( '#' . (int) $adv['employee_id'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $adv['amount'] ) ); ?></td>
							<td><?php echo esc_html( self::rupiah( (int) $adv['deducted_amount'] ) ); ?></td>
							<td><strong><?php echo esc_html( self::rupiah( (int) $adv['remaining'] ) ); ?></strong></td>
							<td><?php echo esc_html( (string) $adv['request_date'] ); ?></td>
							<td><?php echo esc_html( StatusLabel::label( (string) $adv['status'] ) ); ?></td>
							<td><?php echo ! empty( $adv['deducted_period'] ) ? esc_html( PayslipService::periodLabel( (string) $adv['deducted_period'] ) ) : '-'; ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function employee_names( array $ids ): array {
		$repo  = new EmployeeRepository();
		$names = [];
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			$emp = $repo->find( $id );
			if ( $emp ) {
				$names[ $id ] = (string) $emp['name'] . ' (' . (string) $emp['employee_code'] . ')';
			}
		}
		return $names;
	}

	private static function component_breakdown( array $rows ): string {
		$parts = [];
		foreach ( $rows as $row ) {
			$amount = (int) ( $row['amount'] ?? 0 );
			if ( $amount <= 0 ) {
				continue;
			}
			$name  = (string) ( $row['component_name'] ?? '' );
			$sign  = (string) ( $row['component_kind'] ?? '' ) === 'lembur' ? '+' : '−';
			$parts[] = $name . ' ' . $sign . self::rupiah( $amount );
		}
		return implode( '; ', $parts );
	}

	private static function rupiah( int $amount ): string {
		return 'Rp ' . number_format( $amount, 0, ',', '.' );
	}

	private static function redirect_with_notice( string $notice, array $extra = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sb-payroll', 'notice' => $notice ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function redirect_with_error( string $message, array $extra = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sb-payroll', 'error' => $message ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}
}

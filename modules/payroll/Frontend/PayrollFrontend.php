<?php
namespace SagaraBaja\Modules\Payroll\Frontend;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;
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
 * Fase 3 memindahkan seluruh operasional penggajian ke halaman ini:
 * komponen gaji (CRUD — tetap khusus Super Admin sb_manage_settings,
 * sama seperti PayrollComponentAdmin), lembur, kasbon, penetapan gaji
 * pokok (sb_process_payroll — hanya Ramdan/Owner, lebih ketat dari
 * sb_manage_employees yang juga dipegang Admin), dan ubah item draft. Semua form tersimpan via AJAX tanpa
 * reload; fallback admin-post tetap bekerja.
 */
class PayrollFrontend {

	public const PAGE_SLUG   = 'penggajian';
	public const PAGE_OPTION = 'sb_payroll_page_id';
	public const PAGE_TITLE  = 'Penggajian';

	public static function register(): void {
		add_shortcode( 'sb_payroll', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_payroll_process', [ self::class, 'handleProcess' ] );
		add_action( 'admin_post_sb_fe_payroll_lock',    [ self::class, 'handleLock' ] );
		add_action( 'admin_post_sb_fe_print_payslip',   [ self::class, 'handlePrintPayslip' ] );
		add_action( 'wp_ajax_sb_fe_payroll_process',    [ self::class, 'ajaxProcess' ] );
		add_action( 'wp_ajax_sb_fe_payroll_lock',       [ self::class, 'ajaxLock' ] );
		// Fase 3: komponen gaji, lembur, kasbon, gaji pokok, ubah item draft.
		add_action( 'admin_post_sb_fe_payroll_component_save',   [ self::class, 'handleComponentSave' ] );
		add_action( 'wp_ajax_sb_fe_payroll_component_save',      [ self::class, 'ajaxComponentSave' ] );
		add_action( 'admin_post_sb_fe_payroll_component_delete', [ self::class, 'handleComponentDelete' ] );
		add_action( 'wp_ajax_sb_fe_payroll_component_delete',    [ self::class, 'ajaxComponentDelete' ] );
		add_action( 'admin_post_sb_fe_payroll_component_toggle', [ self::class, 'handleComponentToggle' ] );
		add_action( 'wp_ajax_sb_fe_payroll_component_toggle',    [ self::class, 'ajaxComponentToggle' ] );
		add_action( 'admin_post_sb_fe_payroll_update_item', [ self::class, 'handleUpdateItem' ] );
		add_action( 'wp_ajax_sb_fe_payroll_update_item',    [ self::class, 'ajaxUpdateItem' ] );
		add_action( 'admin_post_sb_fe_payroll_set_salary',  [ self::class, 'handleSetSalary' ] );
		add_action( 'wp_ajax_sb_fe_payroll_set_salary',     [ self::class, 'ajaxSetSalary' ] );
		add_action( 'admin_post_sb_fe_overtime_save',    [ self::class, 'handleOvertimeSave' ] );
		add_action( 'wp_ajax_sb_fe_overtime_save',       [ self::class, 'ajaxOvertimeSave' ] );
		add_action( 'admin_post_sb_fe_overtime_decide',  [ self::class, 'handleOvertimeDecide' ] );
		add_action( 'wp_ajax_sb_fe_overtime_decide',     [ self::class, 'ajaxOvertimeDecide' ] );
		add_action( 'admin_post_sb_fe_cash_advance_save',   [ self::class, 'handleCashAdvanceSave' ] );
		add_action( 'wp_ajax_sb_fe_cash_advance_save',      [ self::class, 'ajaxCashAdvanceSave' ] );
		add_action( 'admin_post_sb_fe_cash_advance_decide', [ self::class, 'handleCashAdvanceDecide' ] );
		add_action( 'wp_ajax_sb_fe_cash_advance_decide',    [ self::class, 'ajaxCashAdvanceDecide' ] );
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
		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'penggajian', 'payroll', $params, self::render_fragment( $params ) );
	}

	/**
	 * Konteks halaman saat ini dari query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_params(): array {
		return [
			'view'           => sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) ),
			'period'         => sanitize_text_field( wp_unslash( $_GET['period'] ?? '' ) ),
			'component_edit' => (int) ( $_GET['component_edit'] ?? 0 ),
		];
	}

	/**
	 * Fragmen modul 'payroll' untuk mesin sinkron (Fase 3).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_payroll' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat penggajian.' );
		}
		$view = (string) ( $params['view'] ?? '' );
		if ( $view === 'report' ) {
			return self::render_report_inner( (string) ( $params['period'] ?? '' ) );
		}
		if ( $view === 'components' ) {
			return self::render_components_inner( (int) ( $params['component_edit'] ?? 0 ) );
		}
		if ( $view === 'overtime' ) {
			return self::render_overtime_inner();
		}
		if ( $view === 'advances' ) {
			return self::render_advances_inner();
		}
		if ( $view === 'salaries' ) {
			return self::render_salaries_inner();
		}
		$period = (string) ( $params['period'] ?? '' );
		if ( preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			return self::render_detail_inner( $period );
		}
		return self::render_list_inner();
	}

	private static function notices(): string {
		$out = '';
		if ( isset( $_GET['processed'] ) ) {
			$out .= '<div class="sb-notice sb-notice-success">Gaji berhasil dihitung sebagai draf — periksa dulu, kunci periode bila sudah benar.</div>';
		}
		if ( isset( $_GET['locked'] ) ) {
			$out .= '<div class="sb-notice sb-notice-success">Periode berhasil dikunci dan jurnal gaji diposting.</div>';
		}
		if ( ! empty( $_GET['payroll_error'] ) ) {
			$out .= '<div class="sb-notice sb-notice-error">' . esc_html( sanitize_text_field( $_GET['payroll_error'] ) ) . '</div>';
		}
		return $out;
	}

	/**
	 * Pilihan view Penggajian (Fase 3.1): pil navigasi antar-view yang
	 * berpindah via fragmen AJAX — Periode | Laporan | Lembur | Kasbon |
	 * Gaji Pokok | Komponen Gaji (Super Admin).
	 */
	private static function render_view_pills( string $active ): string {
		$base  = [ 'period' => '', 'component_edit' => 0 ];
		$items = [
			[ 'key' => '', 'label' => 'Periode', 'url' => self::page_url(), 'params' => array_merge( $base, [ 'view' => '' ] ) ],
			[ 'key' => 'report', 'label' => 'Laporan Penggajian', 'url' => add_query_arg( 'view', 'report', self::page_url() ), 'params' => array_merge( $base, [ 'view' => 'report' ] ) ],
			[ 'key' => 'overtime', 'label' => 'Lembur', 'url' => add_query_arg( 'view', 'overtime', self::page_url() ), 'params' => array_merge( $base, [ 'view' => 'overtime' ] ) ],
			[ 'key' => 'advances', 'label' => 'Kasbon', 'url' => add_query_arg( 'view', 'advances', self::page_url() ), 'params' => array_merge( $base, [ 'view' => 'advances' ] ) ],
			[ 'key' => 'salaries', 'label' => 'Gaji Pokok', 'url' => add_query_arg( 'view', 'salaries', self::page_url() ), 'params' => array_merge( $base, [ 'view' => 'salaries' ] ) ],
		];
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$items[] = [ 'key' => 'components', 'label' => 'Komponen Gaji (Super Admin)', 'url' => add_query_arg( 'view', 'components', self::page_url() ), 'params' => array_merge( $base, [ 'view' => 'components' ] ) ];
		}
		ob_start();
		?>
		<div class="sb-pills">
			<?php foreach ( $items as $item ) : ?>
				<a class="sb-pill<?php echo $item['key'] === $active ? ' is-active' : ''; ?>" href="<?php echo esc_url( $item['url'] ); ?>"<?php echo SyncEngine::nav_attrs( $item['params'] ); ?>><?php echo esc_html( $item['label'] ); ?></a>
			<?php endforeach; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_list(): string {
		return self::wrap( self::render_list_inner() );
	}

	private static function render_list_inner(): string {
		$periods     = self::list_periods();
		$can_process = current_user_can( 'sb_process_payroll' );

		ob_start();
		echo AppShell::head( 'Penggajian', self::page_url() );
		echo self::render_view_pills( '' );
		?>
		<?php echo self::notices(); ?>
		<?php if ( $can_process ) : ?>
			<form method="get" class="sb-card sb-section" data-sb-nav-form style="font-size:14px;display:flex;gap:12px;align-items:end;flex-wrap:wrap;">
				<label>Periode Baru (pratinjau dulu, baru proses)<br>
					<input type="month" name="period" value="<?php echo esc_attr( SbTime::format( 'Y-m' ) ); ?>" required></label>
				<button type="submit" class="sb-btn">Lihat Pratinjau</button>
			</form>
		<?php endif; ?>

		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Periode</th><th>Status</th><th>Total Bruto</th><th>Total Potongan</th><th>Total Neto</th></tr></thead>
				<tbody>
				<?php foreach ( $periods as $p ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( self::detail_url( (string) $p['period'] ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'period' => (string) $p['period'], 'component_edit' => 0 ] ); ?>><strong><?php echo esc_html( PayslipService::periodLabel( (string) $p['period'] ) ); ?></strong></a></td>
						<td><?php echo esc_html( StatusLabel::label( (string) $p['status'] ) ); ?></td>
						<td class="sb-num"><?php echo esc_html( self::rp( (int) ( $p['total_gross'] ?? 0 ) ) ); ?></td>
						<td class="sb-num"><?php echo esc_html( self::rp( (int) ( $p['total_deductions'] ?? 0 ) ) ); ?></td>
						<td class="sb-num"><strong><?php echo esc_html( self::rp( (int) ( $p['total_net'] ?? 0 ) ) ); ?></strong></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $periods ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada periode gaji. Pilih bulan di atas lalu proses untuk menghitung gaji karyawan.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_detail( string $period ): string {
		return self::wrap( self::render_detail_inner( $period ) );
	}

	private static function render_detail_inner( string $period ): string {
		$service = new PayrollService();
		try {
			$row = $service->findPeriod( $period );
		} catch ( \InvalidArgumentException $e ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">' . esc_html( $e->getMessage() ) . ' <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>';
		}

		$can_process = current_user_can( 'sb_process_payroll' );
		$can_lock    = current_user_can( 'sb_lock_payroll' );

		ob_start();
		echo AppShell::head( 'Penggajian', self::page_url(), PayslipService::periodLabel( $period ) . ( $row ? ' — ' . StatusLabel::label( (string) $row['status'] ) : ' — Pratinjau' ) );
		echo self::render_view_pills( '' );
		?>
		<?php echo self::notices(); ?>
		<?php
		if ( $row ) {
			$items = $service->listItems( (int) $row['id'] );
			echo '<p style="font-size:14px;">Total bruto <strong>' . esc_html( self::rp( (int) $row['total_gross'] ) ) . '</strong>, total potongan <strong>' . esc_html( self::rp( (int) $row['total_deductions'] ) ) . '</strong>, total neto <strong>' . esc_html( self::rp( (int) $row['total_net'] ) ) . '</strong>.'
				. ( ! empty( $row['journal_id'] ) ? ' Jurnal gaji #' . esc_html( (string) (int) $row['journal_id'] ) . '.' : '' ) . '</p>';
			echo self::render_items_table( $items, true );

			if ( (string) $row['status'] === 'draft' && $can_process ) {
				echo self::render_item_edit_forms( $items, $period );
			}

			if ( (string) $row['status'] === 'draft' ) {
				if ( $can_process ) {
					echo self::action_form( 'sb_fe_payroll_process', 'sb_payroll_process_action', 'sb_payroll_process_nonce', $period, 'Hitung Ulang Draf Gaji', false );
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
		return (string) ob_get_clean();
	}

	/**
	 * Form ubah item draft (Fase 3 — sebelumnya hanya PayrollAdmin):
	 * BPJS, PPh21, potongan lain, dan nominal komponen manual per item.
	 *
	 * @param array<int, array> $items
	 */
	private static function render_item_edit_forms( array $items, string $period ): string {
		$component_service = new PayrollComponentService();
		$names = [];
		$editable = [];
		foreach ( $component_service->listComponents() as $c ) {
			$names[ (int) $c['id'] ] = (string) $c['name'];
			// T-16 (0.17.28): hanya komponen potongan MANUAL yang
			// boleh diubah lewat form ini — service menolak
			// komponen otomatis/lembur, jadi merendernya editable
			// membuat form selalu gagal pada kasus umum.
			$editable[ (int) $c['id'] ] = (string) ( $c['kind'] ?? '' ) === 'potongan'
				&& (string) ( $c['calc_type'] ?? '' ) === 'manual';
		}
		ob_start();
		echo MoneyFormat::script();
		?>
		<h3>Ubah Rincian Draf Gaji</h3>
		<?php foreach ( $items as $item ) : ?>
			<?php $item_components = $component_service->listItemComponents( (int) $item['id'] ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card" style="margin-bottom:12px;">
				<input type="hidden" name="action" value="sb_fe_payroll_update_item">
				<?php wp_nonce_field( 'sb_fe_payroll_update_item_action' ); ?>
				<input type="hidden" name="item_id" value="<?php echo esc_attr( (int) $item['id'] ); ?>">
				<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
				<p style="margin:0 0 10px;font-size:14px;"><strong><?php echo esc_html( (string) ( $item['name'] ?? '' ) ); ?></strong> <span style="color:#64748b;">(<?php echo esc_html( (string) ( $item['employee_code'] ?? '' ) ); ?>)</span></p>
				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;">
					<label style="font-size:13px;">BPJS (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="bpjs_amount" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) ( $item['bpjs_amount'] ?? 0 ) ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">PPh21 (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="pph21_amount" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) ( $item['pph21_amount'] ?? 0 ) ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Potongan Lain (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="other_deduction" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) ( $item['other_deduction'] ?? 0 ) ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php foreach ( $item_components as $ic ) : ?>
						<?php if ( ! empty( $editable[ (int) $ic['component_id'] ] ) ) : ?>
						<label style="font-size:13px;"><?php echo esc_html( $names[ (int) $ic['component_id'] ] ?? ( 'Komponen #' . (int) $ic['component_id'] ) ); ?> (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="components[<?php echo esc_attr( (int) $ic['component_id'] ); ?>]" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) ( $ic['amount'] ?? 0 ) ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<?php else : ?>
						<div style="font-size:13px;"><?php echo esc_html( $names[ (int) $ic['component_id'] ] ?? ( (string) ( $ic['component_name'] ?? '' ) !== '' ? (string) $ic['component_name'] : 'Komponen #' . (int) $ic['component_id'] ) ); ?> (Rp, otomatis)<br><span style="display:block;padding:9px;border:1px solid #e2e8f0;border-radius:6px;background:#f8fafc;color:#475569;"><?php echo esc_html( MoneyFormat::rupiah( (int) ( $ic['amount'] ?? 0 ) ) ); ?><?php if ( isset( $ic['expected_amount'] ) && $ic['expected_amount'] !== null && (int) $ic['expected_amount'] > (int) ( $ic['amount'] ?? 0 ) ) : ?><br><span style="color:#b45309;">Seharusnya <?php echo esc_html( MoneyFormat::rupiah( (int) $ic['expected_amount'] ) ); ?> — terpotong sebagian karena sisa gaji tidak cukup.</span><?php endif; ?></span></div>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
				<p style="margin:12px 0 0;"><button type="submit" class="sb-btn">Simpan Item</button></p>
			</form>
		<?php endforeach; ?>
		<?php
		return (string) ob_get_clean();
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
		<div class="sb-table-wrap sb-section">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Gaji Pokok</th><th>Lembur</th><th>Bruto</th><th>Kasbon</th><th>Potongan</th><th>Neto</th><?php echo $stored ? '<th>Aksi</th>' : ''; ?></tr></thead>
				<tbody>
				<?php if ( ! $items ) : ?><tr><td colspan="<?php echo $stored ? 9 : 8; ?>" style="padding:20px;text-align:center;color:#64748b;">Tidak ada karyawan aktif — tambahkan karyawan dulu di menu Karyawan & Absensi.</td></tr><?php endif; ?>
				<?php foreach ( $items as $item ) : ?>
					<tr>
						<td><strong><?php echo esc_html( (string) ( $item['employee_code'] ?? '' ) ); ?></strong></td>
						<td><?php echo esc_html( (string) ( $item['name'] ?? '' ) ); ?><br><span style="color:#64748b;font-size:12px;"><?php echo esc_html( (string) ( $item['position'] ?? '' ) ); ?></span></td>
						<td><?php echo esc_html( self::rp( (int) ( $item['base_salary'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( PayslipService::minutesLabel( (int) ( $item['overtime_minutes'] ?? 0 ) ) . ' — ' . self::rp( (int) ( $item['overtime_amount'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( self::rp( (int) ( $item['gross'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( self::rp( (int) ( $item['cash_advance_deduction'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( self::rp( (int) ( $item['total_deductions'] ?? 0 ) ) ); ?></td>
						<td><strong><?php echo esc_html( self::rp( (int) ( $item['net'] ?? 0 ) ) ); ?></strong></td>
						<?php if ( $stored ) : ?>
							<?php $print_url = admin_url( 'admin-post.php?action=sb_fe_print_payslip&id=' . (int) $item['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_payslip_' . (int) $item['id'] ) ); ?>
							<td><a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Slip Gaji</a></td>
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
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:inline-block;margin:0 8px 8px 0;">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $nonce_field ); ?>" value="<?php echo esc_attr( wp_create_nonce( $nonce_action ) ); ?>">
			<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
			<button type="submit" class="sb-btn<?php echo $primary ? '' : ' sb-btn-secondary'; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
		return ob_get_clean();
	}

	private static function render_report(): string {
		return self::wrap( self::render_report_inner( sanitize_text_field( wp_unslash( $_GET['period'] ?? '' ) ) ) );
	}

	private static function render_report_inner( string $period ): string {
		$reports = new PayrollReportService();
		$periods = self::list_periods();
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			$period = $periods ? (string) $periods[0]['period'] : SbTime::format( 'Y-m' );
		}
		$summary   = $reports->periodSummary( $period );
		$advances  = $reports->outstandingAdvances();
		$employees = [];
		foreach ( ( new \SagaraBaja\Modules\Hr\Repositories\EmployeeRepository() )->list( '', 1000, 0 ) as $emp ) {
			$employees[ (int) $emp['id'] ] = $emp['name'];
		}

		ob_start();
		echo AppShell::head( 'Penggajian', self::page_url(), 'Laporan Penggajian' );
		echo self::render_view_pills( 'report' );
		?>
		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<input type="hidden" name="view" value="report">
			<label>Periode:
				<select name="period" onchange="this.form.submit()">
					<?php foreach ( $periods as $p ) : ?>
						<option value="<?php echo esc_attr( (string) $p['period'] ); ?>" <?php echo $period === (string) $p['period'] ? 'selected' : ''; ?>><?php echo esc_html( PayslipService::periodLabel( (string) $p['period'] ) . ' — ' . StatusLabel::label( (string) $p['status'] ) ); ?></option>
					<?php endforeach; ?>
					<?php if ( ! $periods ) : ?><option value="<?php echo esc_attr( $period ); ?>"><?php echo esc_html( PayslipService::periodLabel( $period ) ); ?></option><?php endif; ?>
				</select>
			</label>
		</form>

		<?php if ( $summary['status'] === null ) : ?>
			<p style="font-size:14px;">Periode <?php echo esc_html( PayslipService::periodLabel( $period ) ); ?> belum diproses.</p>
		<?php else : ?>
			<p style="font-size:14px;"><?php echo esc_html( PayslipService::periodLabel( $period ) ); ?> — status <strong><?php echo esc_html( StatusLabel::label( (string) $summary['status'] ) ); ?></strong>, <?php echo esc_html( (string) $summary['employee_count'] ); ?> karyawan. Total bruto <strong><?php echo esc_html( self::rp( (int) $summary['total_gross'] ) ); ?></strong>, total potongan <strong><?php echo esc_html( self::rp( (int) $summary['total_deductions'] ) ); ?></strong>, total neto <strong><?php echo esc_html( self::rp( (int) $summary['total_net'] ) ); ?></strong><?php echo $summary['journal_id'] ? ' · Jurnal gaji #' . esc_html( (string) $summary['journal_id'] ) : ''; ?>.</p>
			<?php echo self::render_items_table( $summary['items'], true ); ?>
		<?php endif; ?>

		<h3>Kasbon Berjalan</h3>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Karyawan</th><th>Tanggal Pengajuan</th><th>Jumlah</th><th>Sudah Dipotong</th><th>Sisa</th><th>Status</th></tr></thead>
				<tbody>
				<?php if ( ! $advances ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Tidak ada kasbon berjalan.</td></tr><?php endif; ?>
				<?php foreach ( $advances as $adv ) : ?>
					<tr>
						<td><?php echo esc_html( $employees[ (int) $adv['employee_id'] ] ?? ( '#' . (int) $adv['employee_id'] ) ); ?></td>
						<td><?php echo esc_html( (string) ( $adv['request_date'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( self::rp( (int) ( $adv['amount'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( self::rp( (int) ( $adv['deducted_amount'] ?? 0 ) ) ); ?></td>
						<td><strong><?php echo esc_html( self::rp( (int) ( $adv['remaining'] ?? 0 ) ) ); ?></strong></td>
						<td><?php echo esc_html( StatusLabel::label( (string) ( $adv['status'] ?? '' ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── Seksi Fase 3: komponen, lembur, kasbon, gaji pokok ───────────────────

	private static function section_header( string $title ): string {
		$view = [ 'Komponen Gaji' => 'components', 'Lembur' => 'overtime', 'Kasbon' => 'advances', 'Gaji Pokok Karyawan' => 'salaries' ][ $title ] ?? '';
		return AppShell::head( 'Penggajian', self::page_url(), $title )
			. self::render_view_pills( $view )
			. self::notices();
	}

	/** @return array<int, array> Karyawan aktif untuk pilihan form. */
	private static function active_employees(): array {
		return array_values( array_filter(
			( new EmployeeRepository() )->list( '', 1000, 0 ),
			static fn( $e ) => ! empty( $e['is_active'] )
		) );
	}

	private static function render_components_inner( int $edit_id ): string {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return self::section_header( 'Komponen Gaji' )
				. '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Komponen gaji hanya dapat dikelola Super Admin (sb_manage_settings).</div>';
		}
		$service = new PayrollComponentService();
		$rows    = $service->listComponents();
		$editing = $edit_id > 0 ? $service->getComponent( $edit_id ) : null;

		ob_start();
		echo self::section_header( 'Komponen Gaji' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:640px;">
			<input type="hidden" name="action" value="sb_fe_payroll_component_save">
			<?php wp_nonce_field( 'sb_fe_payroll_component_save_action' ); ?>
			<input type="hidden" name="component_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">
			<h3><?php echo $editing ? 'Ubah Komponen' : 'Tambah Komponen'; ?></h3>
			<div style="display:grid;gap:10px;">
				<?php if ( ! $editing ) : ?>
					<label style="font-size:13px;">Kode (huruf kecil, angka, _)<br><input type="text" name="code" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<?php endif; ?>
				<label style="font-size:13px;">Nama<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Jenis<br>
					<select name="kind" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="potongan" <?php echo ( $editing['kind'] ?? 'potongan' ) === 'potongan' ? 'selected' : ''; ?>>Potongan</option>
						<option value="lembur" <?php echo ( $editing['kind'] ?? '' ) === 'lembur' ? 'selected' : ''; ?>>Lembur</option>
					</select></label>
				<label style="font-size:13px;">Cara Hitung<br>
					<select name="calc_type" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="manual" <?php echo ( $editing['calc_type'] ?? 'manual' ) === 'manual' ? 'selected' : ''; ?>>Manual — nilai diisi per rincian gaji (draf)</option>
						<option value="tetap" <?php echo ( $editing['calc_type'] ?? '' ) === 'tetap' ? 'selected' : ''; ?>>Tetap — Rp tetap per periode</option>
						<option value="persen_gaji" <?php echo ( $editing['calc_type'] ?? '' ) === 'persen_gaji' ? 'selected' : ''; ?>>Persen gaji — % dari gaji pokok</option>
						<option value="pengali" <?php echo ( $editing['calc_type'] ?? '' ) === 'pengali' ? 'selected' : ''; ?>>Pengali — pengali tarif lembur per jam (khusus jenis Lembur)</option>
					</select></label>
				<label style="font-size:13px;">Nilai Hitung (Rp tetap / persen / pengali — kosongkan untuk Manual)<br><input type="text" name="calc_value" value="<?php echo esc_attr( (string) ( $editing['calc_value'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<?php if ( $editing ) : ?><label style="font-size:13px;"><input type="checkbox" name="is_active" value="1" <?php echo (int) ( $editing['is_active'] ?? 1 ) === 1 ? 'checked' : ''; ?>> Komponen aktif</label><?php endif; ?>
			</div>
			<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Simpan Komponen</button>
			<?php if ( $editing ) : ?><a href="<?php echo esc_url( add_query_arg( 'view', 'components', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'components', 'period' => '', 'component_edit' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal ubah</a><?php endif; ?></p>
		</form>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Jenis</th><th>Cara Hitung</th><th>Nilai</th><th>Status</th><th>Aksi</th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $c ) : ?>
					<tr>
						<td><code><?php echo esc_html( (string) $c['code'] ); ?></code></td>
						<td><?php echo esc_html( (string) $c['name'] ); ?></td>
						<td><?php echo esc_html( (string) $c['kind'] ); ?></td>
						<td><?php echo esc_html( (string) $c['calc_type'] ); ?></td>
						<td><?php echo esc_html( (string) ( $c['calc_value'] ?? '—' ) ); ?></td>
						<td><?php echo (int) ( $c['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif'; ?></td>
						<td style="white-space:nowrap;">
							<a href="<?php echo esc_url( add_query_arg( [ 'view' => 'components', 'component_edit' => (int) $c['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'components', 'period' => '', 'component_edit' => (int) $c['id'] ] ); ?>>Ubah</a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:inline;margin-left:8px;">
								<input type="hidden" name="action" value="sb_fe_payroll_component_toggle">
								<?php wp_nonce_field( 'sb_fe_payroll_component_toggle_action' ); ?>
								<input type="hidden" name="component_id" value="<?php echo esc_attr( (int) $c['id'] ); ?>">
								<input type="hidden" name="active" value="<?php echo (int) ( $c['is_active'] ?? 1 ) === 1 ? '0' : '1'; ?>">
								<button type="submit" style="background:none;border:none;color:#2563eb;cursor:pointer;padding:0;font-size:14px;"><?php echo (int) ( $c['is_active'] ?? 1 ) === 1 ? 'Nonaktifkan' : 'Aktifkan'; ?></button>
							</form>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Hapus komponen ini? Komponen yang sudah dipakai item gaji tidak bisa dihapus." style="display:inline;margin-left:8px;">
								<input type="hidden" name="action" value="sb_fe_payroll_component_delete">
								<?php wp_nonce_field( 'sb_fe_payroll_component_delete_action' ); ?>
								<input type="hidden" name="component_id" value="<?php echo esc_attr( (int) $c['id'] ); ?>">
								<button type="submit" style="background:none;border:none;color:#dc2626;cursor:pointer;padding:0;font-size:14px;">Hapus</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="7" style="padding:20px;text-align:center;color:#64748b;">Belum ada komponen gaji.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_overtime_inner(): string {
		$service     = new PayrollService();
		$rows        = $service->listOvertimeRequests();
		$employees   = self::active_employees();
		$can_process = current_user_can( Capabilities::PROCESS_PAYROLL );
		$can_approve = current_user_can( Capabilities::APPROVE_OVERTIME );
		$components  = ( new PayrollComponentService() )->listComponents( 'lembur', true );
		$names       = [];
		foreach ( ( new EmployeeRepository() )->list( '', 1000, 0 ) as $emp ) {
			$names[ (int) $emp['id'] ] = $emp['name'];
		}

		ob_start();
		echo self::section_header( 'Lembur' );
		?>
		<?php if ( $can_process ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section">
				<input type="hidden" name="action" value="sb_fe_overtime_save">
				<?php wp_nonce_field( 'sb_fe_overtime_save_action' ); ?>
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<h3>Ajukan Lembur</h3>
				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;">
					<label style="font-size:13px;">Karyawan<br>
						<select name="employee_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $employees as $emp ) : ?><option value="<?php echo esc_attr( (int) $emp['id'] ); ?>"><?php echo esc_html( $emp['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Tanggal<br><input type="date" name="work_date" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Durasi (menit)<br><input type="number" name="minutes" min="1" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Jenis Lembur<br>
						<select name="component_id" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<option value="0">Lembur biasa (pengali default)</option>
							<?php foreach ( $components as $c ) : ?><option value="<?php echo esc_attr( (int) $c['id'] ); ?>"><?php echo esc_html( (string) $c['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Alasan<br><input type="text" name="reason" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				</div>
				<p style="margin:12px 0 0;"><button type="submit" class="sb-btn">Kirim Pengajuan</button></p>
			</form>
		<?php endif; ?>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Karyawan</th><th>Tanggal</th><th>Durasi</th><th>Alasan</th><th>Status</th><th>Keputusan</th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $names[ (int) $r['employee_id'] ] ?? ( '#' . (int) $r['employee_id'] ) ); ?></td>
						<td><?php echo esc_html( (string) $r['work_date'] ); ?></td>
						<td><?php echo esc_html( PayslipService::minutesLabel( (int) $r['minutes'] ) ); ?></td>
						<td><?php echo esc_html( (string) ( $r['reason'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( StatusLabel::label( (string) $r['status'] ) ); ?></td>
						<td style="white-space:nowrap;">
							<?php if ( $can_approve && (string) $r['status'] === 'diajukan' ) : ?>
								<?php foreach ( [ 'disetujui' => 'Setujui', 'ditolak' => 'Tolak' ] as $decision => $label ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:inline;">
										<input type="hidden" name="action" value="sb_fe_overtime_decide">
										<?php wp_nonce_field( 'sb_fe_overtime_decide_action' ); ?>
										<input type="hidden" name="overtime_id" value="<?php echo esc_attr( (int) $r['id'] ); ?>">
										<input type="hidden" name="decision" value="<?php echo esc_attr( $decision ); ?>">
										<?php if ( $decision === 'disetujui' ) : ?><label style="font-size:12px;color:#64748b;">dari <select name="source_account"><option value="kas">Kas</option><option value="bank">Bank</option></select></label><?php endif; ?>
										<button type="submit" class="sb-btn<?php echo $decision === 'disetujui' ? '' : ' sb-btn-danger'; ?>" style="padding:7px 12px;"><?php echo esc_html( $label ); ?></button>
									</form>
								<?php endforeach; ?>
							<?php else : ?>—<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada pengajuan lembur.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_advances_inner(): string {
		$service     = new PayrollService();
		$rows        = $service->listCashAdvances();
		$employees   = self::active_employees();
		$can_process = current_user_can( Capabilities::PROCESS_PAYROLL );
		$names       = [];
		foreach ( ( new EmployeeRepository() )->list( '', 1000, 0 ) as $emp ) {
			$names[ (int) $emp['id'] ] = $emp['name'];
		}

		ob_start();
		echo self::section_header( 'Kasbon' );
		echo MoneyFormat::script();
		?>
		<?php if ( $can_process ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section">
				<input type="hidden" name="action" value="sb_fe_cash_advance_save">
				<?php wp_nonce_field( 'sb_fe_cash_advance_save_action' ); ?>
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<h3>Ajukan Kasbon</h3>
				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;">
					<label style="font-size:13px;">Karyawan<br>
						<select name="employee_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $employees as $emp ) : ?><option value="<?php echo esc_attr( (int) $emp['id'] ); ?>"><?php echo esc_html( $emp['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Jumlah (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Tanggal Pengajuan<br><input type="date" name="request_date" value="<?php echo esc_attr( SbTime::today() ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Alasan<br><input type="text" name="reason" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				</div>
				<p style="margin:12px 0 0;"><button type="submit" class="sb-btn">Kirim Pengajuan</button></p>
			</form>
		<?php endif; ?>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Karyawan</th><th>Tanggal</th><th>Jumlah</th><th>Alasan</th><th>Status</th><th>Keputusan</th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $names[ (int) $r['employee_id'] ] ?? ( '#' . (int) $r['employee_id'] ) ); ?></td>
						<td><?php echo esc_html( (string) $r['request_date'] ); ?></td>
						<td><?php echo esc_html( self::rp( (int) $r['amount'] ) ); ?></td>
						<td><?php echo esc_html( (string) ( $r['reason'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( StatusLabel::label( (string) $r['status'] ) ); ?></td>
						<td style="white-space:nowrap;">
							<?php if ( $can_process && (string) $r['status'] === 'diajukan' ) : ?>
								<?php foreach ( [ 'disetujui' => 'Setujui', 'ditolak' => 'Tolak' ] as $decision => $label ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:inline;">
										<input type="hidden" name="action" value="sb_fe_cash_advance_decide">
										<?php wp_nonce_field( 'sb_fe_cash_advance_decide_action' ); ?>
										<input type="hidden" name="advance_id" value="<?php echo esc_attr( (int) $r['id'] ); ?>">
										<input type="hidden" name="decision" value="<?php echo esc_attr( $decision ); ?>">
										<?php if ( $decision === 'disetujui' ) : ?><label style="font-size:12px;color:#64748b;">dari <select name="source_account"><option value="kas">Kas</option><option value="bank">Bank</option></select></label><?php endif; ?>
										<button type="submit" class="sb-btn<?php echo $decision === 'disetujui' ? '' : ' sb-btn-danger'; ?>" style="padding:7px 12px;"><?php echo esc_html( $label ); ?></button>
									</form>
								<?php endforeach; ?>
							<?php else : ?>—<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada pengajuan kasbon.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_salaries_inner(): string {
		$employees   = ( new EmployeeRepository() )->list( '', 1000, 0 );
		// Gaji pokok hanya Ramdan: cap penggajian, bukan MANAGE_EMPLOYEES (Admin).
		$can_manage  = current_user_can( Capabilities::PROCESS_PAYROLL );

		ob_start();
		echo self::section_header( 'Gaji Pokok Karyawan' );
		echo MoneyFormat::script();
		?>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Jabatan</th><th>Gaji Pokok Saat Ini</th><?php if ( $can_manage ) : ?><th>Tetapkan Gaji Pokok</th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $employees as $emp ) : ?>
					<tr>
						<td><strong><?php echo esc_html( (string) $emp['employee_code'] ); ?></strong></td>
						<td><?php echo esc_html( (string) $emp['name'] ); ?></td>
						<td><?php echo esc_html( (string) $emp['position'] ); ?></td>
						<td><?php echo esc_html( self::rp( (int) ( $emp['base_salary'] ?? 0 ) ) ); ?></td>
						<?php if ( $can_manage ) : ?>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:flex;gap:8px;">
									<input type="hidden" name="action" value="sb_fe_payroll_set_salary">
									<?php wp_nonce_field( 'sb_fe_payroll_set_salary_action' ); ?>
									<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
									<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="base_salary" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) ( $emp['base_salary'] ?? 0 ) ) ); ?>" style="width:150px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
									<button type="submit" class="sb-btn">Simpan</button>
								</form>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $employees ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada karyawan.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container">'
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

	// ── Proses (dipakai jalur admin-post & AJAX) — audit sama seperti PayrollAdmin ──

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processProcess( array $post ): array {
		$period = sanitize_text_field( wp_unslash( $post['period'] ?? '' ) );
		$result = ( new PayrollService() )->process( $period, get_current_user_id() );
		AuditLogger::log( 'payroll_process', 'payroll_period', $period, null, [ 'total_gross' => (int) $result['total_gross'], 'total_net' => (int) $result['total_net'] ] );
		return [ 'message' => 'Gaji berhasil dihitung sebagai draf — periksa dulu, kunci periode bila sudah benar.', 'frag_params' => [ 'view' => '', 'period' => $period ] ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processLock( array $post ): array {
		$period = sanitize_text_field( wp_unslash( $post['period'] ?? '' ) );
		$result = ( new PayrollService() )->lock( $period, get_current_user_id() );
		AuditLogger::log( 'payroll_lock', 'payroll_period', $period, [ 'status' => 'draft' ], [ 'status' => 'terkunci', 'journal_id' => $result['journal_id'] ] );
		return [ 'message' => 'Periode berhasil dikunci dan jurnal gaji diposting.', 'frag_params' => [ 'view' => '', 'period' => $period ] ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processComponentSave( array $post ): array {
		$component_id = (int) ( $post['component_id'] ?? 0 );
		$kind         = sanitize_key( wp_unslash( $post['kind'] ?? '' ) );
		$calc_type    = sanitize_key( wp_unslash( $post['calc_type'] ?? '' ) );
		$calc_value   = sanitize_text_field( wp_unslash( $post['calc_value'] ?? '' ) );
		$service      = new PayrollComponentService();
		$data = [
			'name'       => sanitize_text_field( wp_unslash( $post['name'] ?? '' ) ),
			'kind'       => $kind,
			'calc_type'  => $calc_type,
			'calc_value' => $calc_value === '' ? null : $calc_value,
		];
		if ( $component_id === 0 ) {
			$data['code'] = sanitize_key( wp_unslash( $post['code'] ?? '' ) );
			$id = $service->createComponent( $data );
		} else {
			$data['is_active'] = isset( $post['is_active'] ) ? 1 : 0;
			$service->updateComponent( $component_id, $data );
			$id = $component_id;
		}
		AuditLogger::log( 'payroll_component_save', 'payroll_component', (string) $id, null, $data );
		return [ 'message' => 'Komponen gaji berhasil disimpan.', 'frag_params' => [ 'view' => 'components', 'component_edit' => 0 ] ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processComponentDelete( array $post ): array {
		$component_id = (int) ( $post['component_id'] ?? 0 );
		( new PayrollComponentService() )->deleteComponent( $component_id );
		AuditLogger::log( 'payroll_component_delete', 'payroll_component', (string) $component_id, null, null );
		return [ 'message' => 'Komponen gaji berhasil dihapus.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processComponentToggle( array $post ): array {
		$component_id = (int) ( $post['component_id'] ?? 0 );
		$active       = isset( $post['active'] ) && (int) $post['active'] === 1;
		( new PayrollComponentService() )->setActive( $component_id, $active );
		AuditLogger::log( 'payroll_component_toggle', 'payroll_component', (string) $component_id, null, [ 'is_active' => $active ? 1 : 0 ] );
		return [ 'message' => $active ? 'Komponen diaktifkan.' : 'Komponen dinonaktifkan.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processUpdateItem( array $post ): array {
		$item_id = (int) ( $post['item_id'] ?? 0 );
		$period  = sanitize_text_field( wp_unslash( $post['period'] ?? '' ) );
		$data    = [];
		foreach ( [ 'bpjs_amount', 'pph21_amount', 'other_deduction' ] as $field ) {
			if ( isset( $post[ $field ] ) ) {
				$data[ $field ] = MoneyFormat::parse_post_money( $post[ $field ] );
			}
		}
		if ( isset( $post['components'] ) && is_array( $post['components'] ) ) {
			$components = [];
			foreach ( $post['components'] as $component_id => $amount ) {
				$components[ (int) $component_id ] = MoneyFormat::parse_post_money( $amount );
			}
			$data['components'] = $components;
		}
		( new PayrollService() )->updateDraftItem( $item_id, $data );
		AuditLogger::log( 'payroll_item_update', 'payroll_item', (string) $item_id, null, $data );
		return [ 'message' => 'Item gaji berhasil diubah.', 'frag_params' => [ 'view' => '', 'period' => $period ] ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processSetSalary( array $post ): array {
		// Gerbang internal juga: pemanggil lain tidak boleh
		// melewati handler. Hanya Ramdan (sb_process_payroll).
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) {
			throw new \RuntimeException( 'Hanya Ramdan (Owner) yang menetapkan gaji pokok.' );
		}
		( new PayrollService() )->setBaseSalary(
			(int) ( $post['employee_id'] ?? 0 ),
			MoneyFormat::parse_post_money( $post['base_salary'] ?? 0 )
		);
		return [ 'message' => 'Gaji pokok berhasil ditetapkan.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processOvertimeSave( array $post ): array {
		$employee_id  = (int) ( $post['employee_id'] ?? 0 );
		$work_date    = sanitize_text_field( wp_unslash( $post['work_date'] ?? '' ) );
		$minutes      = (int) ( $post['minutes'] ?? 0 );
		$reason       = sanitize_textarea_field( wp_unslash( $post['reason'] ?? '' ) );
		$component_id = isset( $post['component_id'] ) && (int) $post['component_id'] > 0 ? (int) $post['component_id'] : null;
		$id = ( new PayrollService() )->requestOvertime( $employee_id, $work_date, $minutes, $reason, $component_id, get_current_user_id(), sanitize_text_field( wp_unslash( $post['idempotency_key'] ?? '' ) ) ?: null );
		AuditLogger::log( 'overtime_create', 'overtime', (string) $id, null, [ 'employee_id' => $employee_id, 'work_date' => $work_date, 'minutes' => $minutes, 'component_id' => $component_id ] );
		return [ 'message' => 'Pengajuan lembur berhasil dikirim.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processOvertimeDecide( array $post ): array {
		$overtime_id = (int) ( $post['overtime_id'] ?? 0 );
		$decision    = sanitize_text_field( wp_unslash( $post['decision'] ?? '' ) );
		( new PayrollService() )->decideOvertime( $overtime_id, $decision, get_current_user_id() );
		AuditLogger::log( 'overtime_decide', 'overtime', (string) $overtime_id, [ 'status' => 'diajukan' ], [ 'status' => $decision ] );
		return [ 'message' => 'Keputusan lembur berhasil disimpan.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processCashAdvanceSave( array $post ): array {
		$employee_id  = (int) ( $post['employee_id'] ?? 0 );
		$amount       = MoneyFormat::parse_post_money( $post['amount'] ?? 0 );
		$request_date = sanitize_text_field( wp_unslash( $post['request_date'] ?? '' ) );
		$reason       = sanitize_textarea_field( wp_unslash( $post['reason'] ?? '' ) );
		$id = ( new PayrollService() )->requestCashAdvance( $employee_id, $amount, $request_date, $reason, get_current_user_id(), sanitize_text_field( wp_unslash( $post['idempotency_key'] ?? '' ) ) ?: null );
		AuditLogger::log( 'cash_advance_create', 'cash_advance', (string) $id, null, [ 'employee_id' => $employee_id, 'amount' => $amount, 'request_date' => $request_date ] );
		return [ 'message' => 'Pengajuan kasbon berhasil dikirim.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processCashAdvanceDecide( array $post ): array {
		$advance_id = (int) ( $post['advance_id'] ?? 0 );
		$decision   = sanitize_text_field( wp_unslash( $post['decision'] ?? '' ) );
		$source     = sanitize_text_field( wp_unslash( $post['source_account'] ?? 'kas' ) );
		( new PayrollService() )->decideCashAdvance( $advance_id, $decision, get_current_user_id(), $source );
		AuditLogger::log( 'cash_advance_decide', 'cash_advance', (string) $advance_id, [ 'status' => 'diajukan' ], [ 'status' => $decision, 'source_account' => $source ] );
		return [ 'message' => 'Keputusan kasbon berhasil disimpan.' ];
	}

	// ── Handler admin-post (front-end, fallback tanpa JavaScript) ────────────

	public static function handleProcess(): void {
		if ( ! current_user_can( 'sb_process_payroll' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_payroll_process_action', 'sb_payroll_process_nonce' );
		$period = sanitize_text_field( wp_unslash( $_POST['period'] ?? '' ) );
		try {
			self::processProcess( $_POST );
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
			self::processLock( $_POST );
			wp_safe_redirect( self::detail_url( $period ) . '&locked=1' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( self::detail_url( $period ) . '&payroll_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleComponentSave(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_payroll_component_save_action' );
		try {
			self::processComponentSave( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'components', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleComponentDelete(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_payroll_component_delete_action' );
		try {
			self::processComponentDelete( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'components', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleComponentToggle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_payroll_component_toggle_action' );
		try {
			self::processComponentToggle( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'components', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleUpdateItem(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_payroll_update_item_action' );
		$period = sanitize_text_field( wp_unslash( $_POST['period'] ?? '' ) );
		try {
			self::processUpdateItem( $_POST );
			wp_safe_redirect( self::detail_url( $period ) . '&processed=1' );
		} catch ( \Throwable $e ) {
			wp_safe_redirect( self::detail_url( $period ) . '&payroll_error=' . urlencode( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSetSalary(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_payroll_set_salary_action' );
		try {
			self::processSetSalary( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'salaries', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleOvertimeSave(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_overtime_save_action' );
		try {
			self::processOvertimeSave( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'overtime', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleOvertimeDecide(): void {
		if ( ! current_user_can( Capabilities::APPROVE_OVERTIME ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_overtime_decide_action' );
		try {
			self::processOvertimeDecide( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'overtime', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleCashAdvanceSave(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_cash_advance_save_action' );
		try {
			self::processCashAdvanceSave( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'advances', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleCashAdvanceDecide(): void {
		if ( ! current_user_can( Capabilities::PROCESS_PAYROLL ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_fe_cash_advance_decide_action' );
		try {
			self::processCashAdvanceDecide( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'advances', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	// ── Handler AJAX (tanpa reload, Fase 3) ──────────────────────────────────

	public static function ajaxProcess(): void {
		SyncEngine::handle_ajax_nonce_field( Capabilities::PROCESS_PAYROLL, 'sb_payroll_process_action', 'sb_payroll_process_nonce', static fn (): array => self::processProcess( $_POST ), 'payroll' );
	}

	public static function ajaxLock(): void {
		SyncEngine::handle_ajax_nonce_field( Capabilities::LOCK_PAYROLL, 'sb_payroll_lock_action', 'sb_payroll_lock_nonce', static fn (): array => self::processLock( $_POST ), 'payroll' );
	}

	public static function ajaxComponentSave(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_SETTINGS, 'sb_fe_payroll_component_save_action', static fn (): array => self::processComponentSave( $_POST ), 'payroll' );
	}

	public static function ajaxComponentDelete(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_SETTINGS, 'sb_fe_payroll_component_delete_action', static fn (): array => self::processComponentDelete( $_POST ), 'payroll' );
	}

	public static function ajaxComponentToggle(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_SETTINGS, 'sb_fe_payroll_component_toggle_action', static fn (): array => self::processComponentToggle( $_POST ), 'payroll' );
	}

	public static function ajaxUpdateItem(): void {
		SyncEngine::handle_ajax( Capabilities::PROCESS_PAYROLL, 'sb_fe_payroll_update_item_action', static fn (): array => self::processUpdateItem( $_POST ), 'payroll' );
	}

	public static function ajaxSetSalary(): void {
		SyncEngine::handle_ajax( Capabilities::PROCESS_PAYROLL, 'sb_fe_payroll_set_salary_action', static fn (): array => self::processSetSalary( $_POST ), 'payroll' );
	}

	public static function ajaxOvertimeSave(): void {
		SyncEngine::handle_ajax( Capabilities::PROCESS_PAYROLL, 'sb_fe_overtime_save_action', static fn (): array => self::processOvertimeSave( $_POST ), 'payroll' );
	}

	public static function ajaxOvertimeDecide(): void {
		SyncEngine::handle_ajax( Capabilities::APPROVE_OVERTIME, 'sb_fe_overtime_decide_action', static fn (): array => self::processOvertimeDecide( $_POST ), 'payroll' );
	}

	public static function ajaxCashAdvanceSave(): void {
		SyncEngine::handle_ajax( Capabilities::PROCESS_PAYROLL, 'sb_fe_cash_advance_save_action', static fn (): array => self::processCashAdvanceSave( $_POST ), 'payroll' );
	}

	public static function ajaxCashAdvanceDecide(): void {
		SyncEngine::handle_ajax( Capabilities::PROCESS_PAYROLL, 'sb_fe_cash_advance_decide_action', static fn (): array => self::processCashAdvanceDecide( $_POST ), 'payroll' );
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
		echo ( new PayslipService() )->render( $payslip['item'], $payslip['period'], $payslip['employee'], $store, $GLOBALS['wpdb'], $payslip['components'] ?? [] );
		exit;
	}
}

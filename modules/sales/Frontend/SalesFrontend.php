<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Accounting\Services\JournalService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SalesFrontend — halaman Penjualan front-end (Fase 1 Dashboard Depan).
 *
 * Shortcode: [sb_sales]
 * Halaman otomatis: /penjualan/ (id tersimpan di option
 * 'sb_sales_page_id', dibuat idempoten via PageManager).
 *
 * Isi: daftar penjualan (visibilitas sama seperti SalesAdmin: semua
 * penjualan untuk pemegang sb_view_sales), detail ringkas (baris
 * barang + pembayaran), cetak invoice, dan buat/lihat/void surat
 * jalan — semua memakai service yang sama dengan back office
 * (SaleService, DeliveryNoteService, renderer yang sama).
 *
 * Aksi tulis/cetak berjalan lewat admin-post.php dengan action
 * berawalan sb_fe_ dan nonce yang sama namanya dengan back office;
 * yang membedakan hanya tujuan redirect-nya (kembali ke /penjualan/,
 * BUKAN wp-admin — user operasional kini dikunci dari wp-admin oleh
 * AccessControl, dan admin-post.php termasuk yang dikecualikan).
 */
class SalesFrontend {

	public const PAGE_SLUG   = 'penjualan';
	public const PAGE_OPTION = 'sb_sales_page_id';
	public const PAGE_TITLE  = 'Penjualan — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_sales', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_print_invoice',        [ self::class, 'handlePrintInvoice' ] );
		add_action( 'admin_post_sb_fe_print_delivery_note',  [ self::class, 'handlePrintDeliveryNote' ] );
		add_action( 'admin_post_sb_fe_delivery_note_create', [ self::class, 'handleDeliveryNoteCreate' ] );
		add_action( 'admin_post_sb_fe_delivery_note_void',   [ self::class, 'handleDeliveryNoteVoid' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_sales]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	private static function detail_url( int $sale_id ): string {
		return add_query_arg( 'sale_id', $sale_id, self::page_url() );
	}

	// ── Layanan ──────────────────────────────────────────────────────────────

	private static function sales(): SaleService {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		return new SaleService( $wpdb, $numbering, new StockService( $wpdb ), new JournalService( $wpdb, $numbering ) );
	}

	private static function notes(): DeliveryNoteService {
		global $wpdb;
		return new DeliveryNoteService( $wpdb, new NumberingService( $wpdb ) );
	}

	private static function customers(): CustomerRepository {
		global $wpdb;
		return new CustomerRepository( $wpdb );
	}

	// ── Data ─────────────────────────────────────────────────────────────────

	/**
	 * Daftar penjualan terbaru (pola SalesAdmin::pageSaleList).
	 *
	 * @return array<int, array>
	 */
	public static function list_sales( int $limit = 100 ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_sales ORDER BY created_at DESC LIMIT %d", $limit ),
			ARRAY_A
		);
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_sales' ) ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Akun Anda tidak memiliki wewenang melihat penjualan.</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
		}

		$sale_id = (int) ( $_GET['sale_id'] ?? 0 );
		return $sale_id > 0 ? self::render_detail( $sale_id ) : self::render_list();
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container" style="max-width:1100px;margin:0 auto;padding:24px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_list(): string {
		$sales    = self::list_sales();
		$customer = [];
		foreach ( self::customers()->list( '', 200 ) as $c ) {
			$customer[ (int) $c['id'] ] = $c['name'];
		}

		ob_start();
		?>
		<h2 style="margin:0 0 16px;font-size:24px;">Penjualan</h2>
		<?php if ( isset( $_GET['sj_created'] ) ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Surat jalan berhasil diterbitkan.</div><?php endif; ?>
		<?php if ( isset( $_GET['sj_voided'] ) ) : ?><div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Surat jalan berhasil dibatalkan (void).</div><?php endif; ?>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;">
					<th style="padding:12px;">No. Dokumen</th><th style="padding:12px;">Jenis</th><th style="padding:12px;">Tanggal</th><th style="padding:12px;">Pelanggan</th><th style="padding:12px;">Total</th><th style="padding:12px;">Status</th><th style="padding:12px;">Aksi</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $sales as $s ) : ?>
					<?php $print_url = admin_url( 'admin-post.php?action=sb_fe_print_invoice&id=' . $s['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_' . $s['id'] ) ); ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><a href="<?php echo esc_url( self::detail_url( (int) $s['id'] ) ); ?>" style="color:#2563eb;font-weight:600;text-decoration:none;"><?php echo esc_html( $s['doc_number'] ); ?></a></td>
						<td style="padding:12px;"><?php echo esc_html( $s['invoice_type'] === 'resmi' ? 'Invoice Resmi' : 'Nota' ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $s['sale_date'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $s['customer_id'] ? ( $customer[ (int) $s['customer_id'] ] ?? ( 'ID#' . $s['customer_id'] ) ) : 'Umum' ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $s['grand_total'], 0, ',', '.' ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $s['status'] ); ?></td>
						<td style="padding:12px;white-space:nowrap;"><a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak</a>
						<?php if ( in_array( $s['status'], [ 'terbit', 'lunas' ], true ) ) : ?> | <a href="<?php echo esc_url( self::detail_url( (int) $s['id'] ) ); ?>">Surat Jalan</a><?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $sales ) : ?><tr><td colspan="7" style="padding:20px;text-align:center;color:#64748b;">Belum ada penjualan.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function render_detail( int $sale_id ): string {
		$sales = self::sales();
		$sale  = $sales->find( $sale_id );
		if ( ! $sale ) {
			return self::wrap( '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Dokumen penjualan tidak ditemukan. <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>' );
		}

		$items    = $sales->getItems( $sale_id );
		$payments = $sales->getPayments( $sale_id );
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;
		$notes    = self::notes();
		$active   = $notes->findActiveBySale( $sale_id );
		$history  = $notes->listBySale( $sale_id );
		$can_process = current_user_can( 'sb_process_sale' );
		$print_url   = admin_url( 'admin-post.php?action=sb_fe_print_invoice&id=' . $sale_id . '&_wpnonce=' . wp_create_nonce( 'sb_print_' . $sale_id ) );

		ob_start();
		?>
		<h2 style="margin:0 0 4px;font-size:24px;"><?php echo esc_html( $sale['doc_number'] ); ?></h2>
		<p style="margin:0 0 16px;color:#64748b;font-size:14px;">
			<?php echo esc_html( $sale['invoice_type'] === 'resmi' ? 'Invoice Resmi' : 'Nota Non-Resmi' ); ?> · <?php echo esc_html( $sale['sale_date'] ); ?> ·
			Pelanggan: <strong><?php echo esc_html( $customer['name'] ?? 'Umum' ); ?></strong> · Status: <strong><?php echo esc_html( $sale['status'] ); ?></strong> ·
			<a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak Invoice</a> · <a href="<?php echo esc_url( self::page_url() ); ?>">Semua Penjualan</a>
		</p>

		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;margin-bottom:18px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Barang</th><th style="padding:12px;">Qty</th><th style="padding:12px;">Harga</th><th style="padding:12px;">Diskon</th><th style="padding:12px;">Jumlah</th></tr></thead>
				<tbody>
				<?php foreach ( $items as $it ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><?php echo esc_html( $it['product_name'] ?? ( '#' . $it['product_id'] ) ); ?><?php echo ! empty( $it['unit_name'] ) ? ' <span style="color:#64748b;">(' . esc_html( $it['unit_name'] ) . ')</span>' : ''; ?></td>
						<td style="padding:12px;"><?php echo esc_html( rtrim( rtrim( number_format( (float) $it['qty'], 2, ',', '.' ), '0' ), ',' ) ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $it['unit_price'], 0, ',', '.' ) ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) ( $it['discount_amount'] ?? 0 ), 0, ',', '.' ) ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $it['line_total'], 0, ',', '.' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr style="border-top:2px solid #e2e8f0;"><td colspan="4" style="padding:12px;text-align:right;">Subtotal</td><td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $sale['subtotal'], 0, ',', '.' ) ); ?></td></tr>
					<tr><td colspan="4" style="padding:12px;text-align:right;">Diskon</td><td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $sale['discount_amount'], 0, ',', '.' ) ); ?></td></tr>
					<tr><td colspan="4" style="padding:12px;text-align:right;"><strong>Grand Total</strong></td><td style="padding:12px;"><strong>Rp <?php echo esc_html( number_format( (int) $sale['grand_total'], 0, ',', '.' ) ); ?></strong></td></tr>
					<tr><td colspan="4" style="padding:12px;text-align:right;">Terbayar</td><td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $sale['paid_amount'], 0, ',', '.' ) ); ?></td></tr>
				</tfoot>
			</table>
		</div>

		<?php if ( $payments ) : ?>
			<h3 style="margin:0 0 10px;">Pembayaran</h3>
			<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;margin-bottom:18px;">
				<?php foreach ( $payments as $p ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><?php echo esc_html( $p['method'] ); ?> — Rp <?php echo esc_html( number_format( (int) $p['amount'], 0, ',', '.' ) ); ?> <span style="color:#64748b;">(<?php echo esc_html( $p['created_at'] ?? '' ); ?>)</span></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<h3 style="margin:0 0 10px;">Surat Jalan</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">
			<?php if ( $active ) : ?>
				<?php $sj_print = admin_url( 'admin-post.php?action=sb_fe_print_delivery_note&id=' . $active['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $active['id'] ) ); ?>
				<p style="margin:0 0 12px;">Surat jalan aktif: <strong><?php echo esc_html( $active['doc_number'] ); ?></strong> — <a href="<?php echo esc_url( $sj_print ); ?>" target="_blank">Cetak</a></p>
				<?php if ( $can_process ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;flex-wrap:wrap;">
						<input type="hidden" name="action" value="sb_fe_delivery_note_void">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_delivery_note_void' ) ); ?>">
						<input type="hidden" name="note_id" value="<?php echo esc_attr( $active['id'] ); ?>">
						<input type="text" name="void_reason" required placeholder="Alasan pembatalan" style="flex:1;min-width:220px;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<button type="submit" style="padding:9px 16px;background:#fff;border:1px solid #dc2626;color:#dc2626;border-radius:6px;cursor:pointer;">Void Surat Jalan</button>
					</form>
				<?php endif; ?>
			<?php elseif ( in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) : ?>
				<?php if ( $can_process ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:grid;gap:10px;max-width:520px;">
						<input type="hidden" name="action" value="sb_fe_delivery_note_create">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_delivery_note_create' ) ); ?>">
						<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
						<label style="font-size:13px;">No. Kendaraan<br><input type="text" name="vehicle_no" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Nama Supir<br><input type="text" name="driver_name" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Keterangan<br><textarea name="notes" rows="2" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></textarea></label>
						<button type="submit" style="padding:11px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Terbitkan Surat Jalan</button>
					</form>
				<?php else : ?>
					<p style="margin:0;color:#64748b;">Belum ada surat jalan aktif untuk penjualan ini.</p>
				<?php endif; ?>
			<?php else : ?>
				<p style="margin:0;color:#92400e;">Surat jalan hanya bisa dibuat dari penjualan yang sudah terbit.</p>
			<?php endif; ?>

			<?php if ( $history ) : ?>
				<h4 style="margin:18px 0 8px;">Riwayat</h4>
				<?php foreach ( $history as $n ) : ?>
					<?php $n_print = admin_url( 'admin-post.php?action=sb_fe_print_delivery_note&id=' . $n['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $n['id'] ) ); ?>
					<p style="font-size:14px;margin:0;padding:7px 0;border-top:1px dashed #e2e8f0;"><strong><?php echo esc_html( $n['doc_number'] ); ?></strong> — <?php echo esc_html( $n['issued_at'] ); ?> · <?php echo esc_html( $n['vehicle_no'] ?? '-' ); ?> / <?php echo esc_html( $n['driver_name'] ?? '-' ); ?> · <?php echo esc_html( $n['status'] === 'issued' ? 'Aktif' : 'Void' ); ?> · <a href="<?php echo esc_url( $n_print ); ?>" target="_blank">Cetak</a></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">🛒</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Penjualan — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat penjualan, mencetak invoice, dan menerbitkan surat jalan.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Handler admin-post (front-end) ───────────────────────────────────────

	public static function handlePrintInvoice(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_' . $id );

		$sales = self::sales();
		$sale  = $sales->find( $id );
		if ( ! $sale ) wp_die( 'Dokumen tidak ditemukan.' );

		$items    = $sales->getItems( $id );
		$payments = $sales->getPayments( $id );
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;

		$cashier      = ! empty( $sale['cashier_user_id'] ) ? get_userdata( (int) $sale['cashier_user_id'] ) : false;
		$cashier_name = $cashier ? $cashier->display_name : null;

		echo ( new PdfInvoiceService() )->render( $sale, $items, $payments, $store, $customer, $cashier_name );
		exit;
	}

	public static function handlePrintDeliveryNote(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_sj_' . $id );

		$notes = self::notes();
		$note  = $notes->find( $id );
		if ( ! $note ) wp_die( 'Surat jalan tidak ditemukan.' );

		$sales = self::sales();
		$sale  = $sales->find( (int) $note['sale_id'] );
		if ( ! $sale ) wp_die( 'Dokumen penjualan asal tidak ditemukan.' );

		$items    = $sales->getItems( (int) $note['sale_id'] );
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;

		$issuer      = ! empty( $note['created_by'] ) ? get_userdata( (int) $note['created_by'] ) : false;
		$issuer_name = $issuer ? $issuer->display_name : null;

		echo ( new DeliveryNotePrintService() )->render( $note, $sale, $items, $store, $customer, $issuer_name );
		exit;
	}

	public static function handleDeliveryNoteCreate(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_delivery_note_create' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::notes()->create( $sale_id, [
				'vehicle_no'  => sanitize_text_field( $_POST['vehicle_no'] ?? '' ),
				'driver_name' => sanitize_text_field( $_POST['driver_name'] ?? '' ),
				'notes'       => sanitize_textarea_field( $_POST['notes'] ?? '' ),
			], get_current_user_id() );
			wp_safe_redirect( self::detail_url( $sale_id ) . '&sj_created=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal membuat surat jalan: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleDeliveryNoteVoid(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_delivery_note_void' );
		$note_id = (int) ( $_POST['note_id'] ?? 0 );
		$reason  = sanitize_textarea_field( $_POST['void_reason'] ?? '' );
		try {
			$notes   = self::notes();
			$note    = $notes->find( $note_id );
			$notes->void( $note_id, $reason, get_current_user_id() );
			$sale_id = $note ? (int) $note['sale_id'] : 0;
			wp_safe_redirect( self::detail_url( $sale_id ) . '&sj_voided=' . $note_id );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}
}

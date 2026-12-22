<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\PaymentMethod;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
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
	public const PAGE_TITLE  = 'Penjualan';

	public static function register(): void {
		add_shortcode( 'sb_sales', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_print_invoice',        [ self::class, 'handlePrintInvoice' ] );
		add_action( 'admin_post_sb_fe_print_delivery_note',  [ self::class, 'handlePrintDeliveryNote' ] );
		add_action( 'admin_post_sb_fe_delivery_note_create', [ self::class, 'handleDeliveryNoteCreate' ] );
		add_action( 'admin_post_sb_fe_delivery_note_void',   [ self::class, 'handleDeliveryNoteVoid' ] );
		add_action( 'wp_ajax_sb_fe_delivery_note_create',    [ self::class, 'ajaxDeliveryNoteCreate' ] );
		add_action( 'wp_ajax_sb_fe_delivery_note_void',      [ self::class, 'ajaxDeliveryNoteVoid' ] );
		// Fase 3: pembayaran piutang + void penjualan + master pelanggan.
		add_action( 'admin_post_sb_fe_sale_payment',    [ self::class, 'handleSalePayment' ] );
		add_action( 'wp_ajax_sb_fe_sale_payment',       [ self::class, 'ajaxSalePayment' ] );
		add_action( 'admin_post_sb_fe_sale_void',       [ self::class, 'handleSaleVoid' ] );
		add_action( 'wp_ajax_sb_fe_sale_void',          [ self::class, 'ajaxSaleVoid' ] );
		// 0.17.54: terbitkan draf penjualan dari detail frontend —
		// dulu draf wp-admin tidak punya jalur terbit di UI mana pun.
		add_action( 'admin_post_sb_fe_sale_publish',    [ self::class, 'handleSalePublish' ] );
		add_action( 'wp_ajax_sb_fe_sale_publish',       [ self::class, 'ajaxSalePublish' ] );
		add_action( 'admin_post_sb_fe_customer_save',   [ self::class, 'handleCustomerSave' ] );
		add_action( 'wp_ajax_sb_fe_customer_save',      [ self::class, 'ajaxCustomerSave' ] );
		add_action( 'admin_post_sb_fe_customer_deactivate', [ self::class, 'handleCustomerDeactivate' ] );
		add_action( 'wp_ajax_sb_fe_customer_deactivate',    [ self::class, 'ajaxCustomerDeactivate' ] );
		// 0.17.2: pindah jenis pelanggan (Biasa ↔ Khusus).
		add_action( 'admin_post_sb_fe_customer_move', [ self::class, 'handleCustomerMove' ] );
		add_action( 'wp_ajax_sb_fe_customer_move',    [ self::class, 'ajaxCustomerMove' ] );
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
		$sales = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, doc_number, invoice_type, sale_date, customer_id, warehouse_id, shift_id, cashier_user_id, subtotal, discount_amount, tax_amount, grand_total, paid_amount, status, void_reason, notes, created_at, updated_at FROM {$wpdb->prefix}sb_sales ORDER BY created_at DESC LIMIT %d", $limit ),
			ARRAY_A
		);
		// 0.17.41: cara bayar terlihat langsung di daftar penjualan
		// (Tunai/Transfer/QRIS/Kasbon) tanpa membuka detail.
		foreach ( $sales as &$sale ) {
			$payments = (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT method FROM {$wpdb->prefix}sb_payments WHERE sale_id = %d ORDER BY payment_date ASC", (int) $sale['id'] ),
				ARRAY_A
			);
			$sale['payment_methods'] = PaymentMethod::summary( $payments );
		}
		unset( $sale );
		return $sales;
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_sales' ) ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Akun Anda tidak memiliki wewenang melihat penjualan.</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
		}

		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'penjualan', 'sales', $params, self::render_fragment( $params ) );
	}

	/**
	 * Indeks tahap stepper penjualan (Fase 3.1, dikoreksi 0.17.1):
	 * Terbit(0) → Surat Jalan(1) → Pembayaran(2) → Lunas(3). Tahap
	 * semasa adalah pekerjaan berikutnya: terbit tanpa surat jalan
	 * menunggu surat jalan (1), dengan surat jalan + sisa tagihan
	 * menunggu pembayaran (2). Bila penjualan LUNAS, kembalikan 4
	 * (= jumlah tahap): semua tahap tercentang, sama seperti pola PO.
	 *
	 * @param array $sale
	 */
	public static function sale_stage( array $sale, bool $has_active_note, int $outstanding ): int {
		if ( ( $sale['status'] ?? '' ) === 'lunas' ) {
			return 4;
		}
		if ( ( $sale['status'] ?? '' ) !== 'terbit' ) {
			return 0;
		}
		if ( ! $has_active_note ) {
			return 1;
		}
		return $outstanding > 0 ? 2 : 4;
	}

	/**
	 * Konteks halaman saat ini dari query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_params(): array {
		return [
			'view'          => sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) ) === 'customers' ? 'customers' : '',
			'sale_id'       => (int) ( $_GET['sale_id'] ?? 0 ),
			'customer_edit' => (int) ( $_GET['customer_edit'] ?? 0 ),
			's'             => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
		];
	}

	/**
	 * Fragmen modul 'sales' untuk mesin sinkron (Fase 3).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_sales' ) ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Akun Anda tidak memiliki wewenang melihat penjualan.</p></div>';
		}
		if ( ( $params['view'] ?? '' ) === 'customers' ) {
			// SEDANG Tema 6 (0.17.34): master pelanggan (telepon,
			// batas kredit, diskon Mitra) hanya sb_process_sale —
			// tombolnya memang sudah digerbangi cap itu, tetapi URL
			// langsung ?view=customers dulu terbuka untuk semua
			// pemegang sb_view_sales (termasuk Marketing).
			if ( ! current_user_can( 'sb_process_sale' ) ) {
				return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Master pelanggan hanya untuk kasir/Admin/Owner.</p></div>';
			}
			return self::render_customers_inner( (int) ( $params['customer_edit'] ?? 0 ), (string) ( $params['s'] ?? '' ) );
		}
		$sale_id = (int) ( $params['sale_id'] ?? 0 );
		return $sale_id > 0 ? self::render_detail_inner( $sale_id ) : self::render_list_inner();
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container" style="max-width:1100px;margin:0 auto;padding:24px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_list(): string {
		return self::wrap( self::render_list_inner() );
	}

	private static function render_list_inner(): string {
		$sales    = self::list_sales();
		$customer = [];
		foreach ( self::customers()->list( '', 200 ) as $c ) {
			$customer[ (int) $c['id'] ] = $c['name'];
		}

		ob_start();
		echo AppShell::head( 'Penjualan', self::page_url() );
		?>
		<?php if ( current_user_can( 'sb_process_sale' ) ) : ?>
			<p class="sb-actions" style="margin-bottom:14px;"><a class="sb-btn sb-btn-secondary" href="<?php echo esc_url( add_query_arg( 'view', 'customers', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'customers', 'sale_id' => 0, 'customer_edit' => 0 ] ); ?>>Master Pelanggan</a></p>
		<?php endif; ?>
		<?php if ( isset( $_GET['sj_created'] ) ) : ?><div class="sb-notice sb-notice-success">Surat jalan berhasil diterbitkan.</div><?php endif; ?>
		<?php if ( isset( $_GET['sj_voided'] ) ) : ?><div class="sb-notice" style="background:#fff7ed;border:1px solid #fed7aa;">Surat jalan berhasil dibatalkan (void).</div><?php endif; ?>
		<div class="sb-table-wrap">
			<table>
				<thead><tr>
					<th>No. Dokumen</th><th>Jenis</th><th>Tanggal</th><th>Pelanggan</th><th>Total</th><th>Cara Bayar</th><th>Status</th><th>Aksi</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $sales as $s ) : ?>
					<?php $print_url = admin_url( 'admin-post.php?action=sb_fe_print_invoice&id=' . $s['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_' . $s['id'] ) ); ?>
					<tr>
						<td><a href="<?php echo esc_url( self::detail_url( (int) $s['id'] ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'sale_id' => (int) $s['id'], 'customer_edit' => 0 ] ); ?>><strong><?php echo esc_html( $s['doc_number'] ); ?></strong></a></td>
						<td><?php echo esc_html( $s['invoice_type'] === 'resmi' ? 'Invoice Resmi' : 'Nota' ); ?></td>
						<td><?php echo esc_html( $s['sale_date'] ); ?></td>
						<td><?php echo esc_html( $s['customer_id'] ? ( $customer[ (int) $s['customer_id'] ] ?? ( 'ID#' . $s['customer_id'] ) ) : 'Umum' ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $s['grand_total'], 0, ',', '.' ) ); ?></td>
						<td><?php echo esc_html( $s['payment_methods'] ?? '—' ); ?></td>
						<td><?php echo esc_html( $s['status'] ); ?></td>
						<td style="white-space:nowrap;"><a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak</a>
						<?php if ( in_array( $s['status'], [ 'terbit', 'lunas' ], true ) ) : ?> | <a href="<?php echo esc_url( self::detail_url( (int) $s['id'] ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'sale_id' => (int) $s['id'], 'customer_edit' => 0 ] ); ?>>Surat Jalan</a><?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $sales ) : ?><tr><td colspan="8" style="padding:20px;text-align:center;color:#64748b;">Belum ada penjualan. Transaksi pertama dibuat lewat menu Kasir (POS).</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_detail( int $sale_id ): string {
		return self::wrap( self::render_detail_inner( $sale_id ) );
	}

	private static function render_detail_inner( int $sale_id ): string {
		$sales = self::sales();
		$sale  = $sales->find( $sale_id );
		if ( ! $sale ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Dokumen penjualan tidak ditemukan. <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>';
		}

		$items    = $sales->getItems( $sale_id );
		$payments = $sales->getPayments( $sale_id );
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;
		$notes    = self::notes();
		$active   = $notes->findActiveBySale( $sale_id );
		$history  = $notes->listBySale( $sale_id );
		$can_process = current_user_can( 'sb_process_sale' );
		$print_url   = admin_url( 'admin-post.php?action=sb_fe_print_invoice&id=' . $sale_id . '&_wpnonce=' . wp_create_nonce( 'sb_print_' . $sale_id ) );

		$outstanding = (int) $sale['grand_total'] - (int) $sale['paid_amount'];

		ob_start();
		echo AppShell::head( 'Penjualan', self::page_url(), (string) $sale['doc_number'] );
		?>
		<p class="sb-card-sub" style="margin-bottom:16px;">
			<?php echo esc_html( $sale['invoice_type'] === 'resmi' ? 'Invoice Resmi' : 'Nota Non-Resmi' ); ?> · <?php echo esc_html( $sale['sale_date'] ); ?> ·
			Pelanggan: <strong><?php echo esc_html( $customer['name'] ?? 'Umum' ); ?></strong> · Status: <strong><?php echo esc_html( $sale['status'] ); ?></strong> ·
			<a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak Invoice</a>
		</p>
		<?php if ( isset( $_GET['published'] ) ) : ?><div class="sb-notice sb-notice-success">Penjualan berhasil diterbitkan. Pembayaran dicatat lewat bagian Catat Pembayaran di bawah.</div><?php endif; ?>

		<?php // 0.17.54: draf bisa diterbitkan dari sini — dulu tidak
		// ada tombol Terbitkan di UI mana pun (wp-admin maupun
		// frontend). Capability sama dengan handler wp-admin
		// (sb_process_sale); gerbang shift ditegakkan service. ?>
		<?php if ( $sale['status'] === 'draft' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;">
				<p style="margin:0 0 10px;font-size:14px;">Penjualan ini masih <strong>draf</strong> — stok belum berkurang dan belum berjurnal. Terbitkan untuk mengunci dokumen; pembayaran dicatat sesudahnya.</p>
				<?php if ( $can_process ) : ?>
					<?php // 0.17.55: konfirmasi dua langkah inline (keputusan
					// pengguna), pola sama dengan daftar wp-admin — tanpa
					// confirm() native/modal. Progressive: tanpa JS tombol
					// submit langsung tampil; dengan JS langkah pertama
					// membuka "Yakin? [Ya, Terbitkan] [Batal]". ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-twostep>
						<input type="hidden" name="action" value="sb_fe_sale_publish">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_publish' ) ); ?>">
						<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
						<button type="button" class="sb-btn sb-btn-primary" data-sb-twostep-start hidden>Terbitkan Penjualan</button>
						<span data-sb-twostep-confirm hidden>Yakin terbitkan? Stok berkurang dan dokumen tidak bisa diubah lagi.
							<button type="submit" class="sb-btn sb-btn-primary">Ya, Terbitkan</button>
							<button type="button" class="sb-btn" data-sb-twostep-cancel>Batal</button>
						</span>
						<button type="submit" class="sb-btn sb-btn-primary" data-sb-twostep-direct>Terbitkan Penjualan</button>
					</form>
					<script>(function(){document.querySelectorAll("form[data-sb-twostep]").forEach(function(f){var start=f.querySelector("[data-sb-twostep-start]"),confirmBox=f.querySelector("[data-sb-twostep-confirm]"),direct=f.querySelector("[data-sb-twostep-direct]"),cancel=f.querySelector("[data-sb-twostep-cancel]");if(!start||!confirmBox||!direct){return;}direct.hidden=true;start.hidden=false;start.addEventListener("click",function(){start.hidden=true;confirmBox.hidden=false;});if(cancel){cancel.addEventListener("click",function(){confirmBox.hidden=true;start.hidden=false;});}});})();</script>
				<?php else : ?>
					<p style="margin:0;font-size:13px;color:#64748b;">Hanya kasir/Admin/Owner yang bisa menerbitkan draf ini.</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php
		// Stepper + satu aksi utama berikutnya (Fase 3.1), pola yang sama
		// seperti detail PO: terbit → surat jalan → pembayaran → lunas.
		if ( in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
			echo AppShell::stepper( [ 'Terbit', 'Surat Jalan', 'Pembayaran', 'Lunas' ], self::sale_stage( $sale, (bool) $active, $outstanding ) );
			if ( $can_process && $sale['status'] === 'terbit' && ! $active ) {
				echo AppShell::next_action(
					'Terbitkan surat jalan untuk pengiriman barang',
					'<a class="sb-btn sb-btn-primary" href="#sb-sale-sj">Terbitkan Surat Jalan</a>',
					$outstanding > 0 ? '<a class="sb-btn sb-btn-secondary" href="#sb-sale-pay">Catat Pembayaran</a>' : ''
				);
			} elseif ( $can_process && $sale['status'] === 'terbit' && $outstanding > 0 ) {
				echo AppShell::next_action(
					'Catat pembayaran — sisa tagihan Rp ' . number_format( $outstanding, 0, ',', '.' ),
					'<a class="sb-btn sb-btn-primary" href="#sb-sale-pay">Catat Pembayaran</a>'
				);
			} elseif ( $sale['status'] === 'lunas' ) {
				echo '<div class="sb-notice sb-notice-success"><strong>Penjualan lunas — pembayaran sudah selesai.</strong></div>';
			}
		}
		?>

		<div class="sb-table-wrap sb-section">
			<table>
				<thead><tr><th>Barang</th><th>Qty</th><th>Harga</th><th>Diskon</th><th>Jumlah</th></tr></thead>
				<tbody>
				<?php foreach ( $items as $it ) : ?>
					<tr>
						<td><?php echo esc_html( $it['product_name'] ?? ( '#' . $it['product_id'] ) ); ?><?php echo ! empty( $it['unit_name'] ) ? ' <span style="color:#64748b;">(' . esc_html( $it['unit_name'] ) . ')</span>' : ''; ?></td>
						<td><?php echo esc_html( rtrim( rtrim( number_format( (float) $it['qty'], 2, ',', '.' ), '0' ), ',' ) ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $it['unit_price'], 0, ',', '.' ) ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) ( $it['discount_amount'] ?? 0 ), 0, ',', '.' ) ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $it['line_total'], 0, ',', '.' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr style="border-top:2px solid #e2e8f0;"><td colspan="4" style="text-align:right;">Subtotal</td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $sale['subtotal'], 0, ',', '.' ) ); ?></td></tr>
					<tr><td colspan="4" style="text-align:right;">Diskon</td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $sale['discount_amount'], 0, ',', '.' ) ); ?></td></tr>
					<tr><td colspan="4" style="text-align:right;"><strong>Grand Total</strong></td><td class="sb-num"><strong>Rp <?php echo esc_html( number_format( (int) $sale['grand_total'], 0, ',', '.' ) ); ?></strong></td></tr>
					<tr><td colspan="4" style="text-align:right;">Terbayar</td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $sale['paid_amount'], 0, ',', '.' ) ); ?></td></tr>
				</tfoot>
			</table>
		</div>

		<?php if ( $payments ) : ?>
			<h3>Pembayaran</h3>
			<div class="sb-card sb-section" style="padding-top:6px;padding-bottom:6px;">
				<?php foreach ( $payments as $p ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( PaymentMethod::label( (string) $p['method'] ) ); ?></strong> — Rp <?php echo esc_html( number_format( (int) $p['amount'], 0, ',', '.' ) ); ?><?php echo $p['method'] === 'kasbon' ? ' <span style="color:#b45309;">(janji bayar — belum uang masuk)</span>' : ''; ?> <span style="color:#64748b;">(<?php echo esc_html( $p['created_at'] ?? '' ); ?>)</span></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php echo MoneyFormat::script(); ?>
		<?php if ( $can_process && $sale['status'] === 'terbit' && $outstanding > 0 ) : ?>
			<h3 id="sb-sale-pay">Catat Pembayaran (Piutang)</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:560px;">
				<input type="hidden" name="action" value="sb_fe_sale_payment">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_payment' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
				<label style="font-size:13px;display:block;margin-bottom:10px;">Jumlah Bayar (Rp) — sisa tagihan Rp <?php echo esc_html( number_format( $outstanding, 0, ',', '.' ) ); ?><br>
					<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" value="<?php echo esc_attr( MoneyFormat::rupiah( $outstanding ) ); ?>" required style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Dibayar pakai apa?<br>
					<select name="method" style="width:100%;"><option value="tunai">Tunai</option><option value="transfer">Transfer</option><option value="qris">QRIS</option><option value="kasbon">Kasbon / Tempo — catat janji bayar saja (bukan uang masuk, sisa tidak berkurang)</option></select></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Referensi<br>
					<input type="text" name="reference" style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:12px;">Catatan<br>
					<input type="text" name="notes" style="width:100%;"></label>
				<button type="submit" class="sb-btn">Simpan Pembayaran</button>
			</form>
		<?php endif; ?>

		<?php // B4 (uji staging 18 Des 2026): bagian Void selalu terlihat.
		// 'terbit' bisa di-void langsung; 'lunas' tidak (aturan lama:
		// koreksinya nota retur) — dijelaskan di sini. ?>
		<h3>Void Penjualan</h3>
		<?php if ( $sale['status'] === 'lunas' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;"><p style="margin:0;font-size:14px;">Penjualan ini sudah <strong>lunas</strong>, jadi tidak bisa di-void langsung. Bila barang kembali atau ada kesalahan, buat <strong>nota retur</strong> dari wp-admin → Retur Penjualan — stok dan uangnya terkoreksi lewat retur.</p></div>
		<?php elseif ( $sale['status'] === 'batal' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;"><p style="margin:0;font-size:14px;">Penjualan ini sudah dibatalkan (void)<?php echo ! empty( $sale['void_reason'] ) ? ' — alasan: ' . esc_html( $sale['void_reason'] ) : ''; ?>.</p></div>
		<?php elseif ( $sale['status'] === 'diretur' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;"><p style="margin:0;font-size:14px;">Penjualan ini sudah diretur penuh, jadi tidak bisa di-void. Bila returnya yang salah, batalkan nota returnya.</p></div>
		<?php endif; ?>
		<?php if ( $can_process && $sale['status'] === 'terbit' ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Batalkan (void) penjualan ini? Stok akan dikembalikan." class="sb-card sb-section" style="background:#fff7ed;border-color:#fed7aa;max-width:560px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
				<input type="hidden" name="action" value="sb_fe_sale_void">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_void' ) ); ?>">
				<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
				<label style="font-size:13px;flex:1;min-width:200px;">Alasan Void<br>
					<input type="text" name="reason" required style="width:100%;"></label>
				<button type="submit" class="sb-btn sb-btn-danger">Void Penjualan</button>
			</form>
		<?php endif; ?>

		<h3 id="sb-sale-sj">Surat Jalan</h3>
		<div class="sb-card">
			<?php // 0.17.11 Gel.4: satu penjualan boleh punya BANYAK SJ
			// aktif (pengiriman sebagian) — tampilkan semuanya.
			$sj_actives = $notes->listActiveBySale( $sale_id ); ?>
			<?php foreach ( $sj_actives as $sj_active ) : ?>
				<?php $sj_print = admin_url( 'admin-post.php?action=sb_fe_print_delivery_note&id=' . $sj_active['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $sj_active['id'] ) ); ?>
				<p style="margin:0 0 12px;">Surat jalan aktif: <strong><?php echo esc_html( $sj_active['doc_number'] ); ?></strong> — <a href="<?php echo esc_url( $sj_print ); ?>" target="_blank">Cetak</a></p>
				<?php if ( $can_process ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Void surat jalan ini?" style="display:flex;gap:8px;flex-wrap:wrap;">
						<input type="hidden" name="action" value="sb_fe_delivery_note_void">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_delivery_note_void' ) ); ?>">
						<input type="hidden" name="note_id" value="<?php echo esc_attr( $sj_active['id'] ); ?>">
						<input type="text" name="void_reason" required placeholder="Alasan pembatalan" style="flex:1;min-width:220px;">
						<button type="submit" class="sb-btn sb-btn-danger">Void Surat Jalan</button>
					</form>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php if ( in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) : ?>
				<?php $sj_remaining = $notes->remainingQtyBySaleItem( $sale_id ); ?>
				<?php if ( array_sum( $sj_remaining ) <= 0 ) : ?>
					<p style="margin:0;color:#166534;">Semua barang penjualan ini sudah terkirim.</p>
				<?php elseif ( $can_process ) : ?>
					<?php $dn_vehicles = ( new VehicleRepository() )->listActive(); $dn_drivers = ( new EmployeeRepository() )->listDrivers(); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:grid;gap:10px;max-width:520px;">
						<input type="hidden" name="action" value="sb_fe_delivery_note_create">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_delivery_note_create' ) ); ?>">
						<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
						<?php if ( $dn_vehicles ) : ?>
							<label style="font-size:13px;">Kendaraan<br><select name="vehicle_id" style="width:100%;"><option value="0">— Pilih Kendaraan —</option><?php foreach ( $dn_vehicles as $v ) : ?><option value="<?php echo esc_attr( (int) $v['id'] ); ?>"><?php echo esc_html( $v['name'] . ' — ' . $v['plate_no'] ); ?></option><?php endforeach; ?></select></label>
						<?php else : ?>
							<label style="font-size:13px;">No. Kendaraan<br><input type="text" name="vehicle_no" style="width:100%;"></label>
							<p style="margin:0;font-size:12px;color:#64748b;">Belum ada kendaraan terdaftar — daftarkan di /stok/ → Master Data → Kendaraan.</p>
						<?php endif; ?>
						<?php if ( $dn_drivers ) : ?>
							<label style="font-size:13px;">Driver<br><select name="driver_employee_id" style="width:100%;"><option value="0">— Pilih Driver —</option><?php foreach ( $dn_drivers as $d ) : ?><option value="<?php echo esc_attr( (int) $d['id'] ); ?>"><?php echo esc_html( $d['name'] ); ?></option><?php endforeach; ?></select></label>
						<?php else : ?>
							<label style="font-size:13px;">Nama Driver<br><input type="text" name="driver_name" style="width:100%;"></label>
							<p style="margin:0;font-size:12px;color:#64748b;">Belum ada karyawan berjabatan Driver — tambahkan karyawan dengan jabatan "Driver" di /karyawan/.</p>
						<?php endif; ?>
						<label style="font-size:13px;">Nama Penerima<br><input type="text" name="recipient_name" value="<?php echo esc_attr( $customer['name'] ?? '' ); ?>" style="width:100%;"></label>
						<label style="font-size:13px;">Alamat Pengiriman<br><textarea name="recipient_address" rows="2" style="width:100%;"><?php echo esc_textarea( $customer['address'] ?? '' ); ?></textarea></label>
						<label style="font-size:13px;">Telepon Penerima<br><input type="text" name="recipient_phone" value="<?php echo esc_attr( $customer['phone'] ?? '' ); ?>" style="width:100%;"></label>
						<label style="font-size:13px;">Keterangan<br><textarea name="notes" rows="2" style="width:100%;"></textarea></label>
						<?php // 0.17.11 Gel.4: pemilih item/qty pengiriman
						// sebagian — default = sisa yang belum terkirim.
						?>
						<fieldset style="border:1px solid #cbd5e1;border-radius:8px;padding:10px 12px;">
							<legend style="font-size:13px;"><strong>Barang yang dikirim</strong></legend>
							<p style="margin:0 0 8px;font-size:12px;color:#64748b;">Isi qty yang dikirim kali ini. Barang yang diisi 0 tidak ikut surat jalan ini dan bisa dibuat surat jalan berikutnya.</p>
							<?php foreach ( $items as $sj_item ) : ?>
								<?php $sj_left = (float) ( $sj_remaining[ (int) $sj_item['id'] ] ?? 0 ); ?>
								<?php if ( $sj_left > 0 ) : ?>
									<label style="font-size:13px;"><?php echo esc_html( ( $sj_item['product_name'] ?? ( 'Produk #' . $sj_item['product_id'] ) ) . ' — terjual ' . MoneyFormat::qty( (float) $sj_item['qty'] ) . ' ' . ( $sj_item['unit_name'] ?? '' ) . ', sudah terkirim ' . MoneyFormat::qty( (float) $sj_item['qty'] - $sj_left ) . ', sisa ' . MoneyFormat::qty( $sj_left ) ); ?><br><input type="number" name="items[<?php echo (int) $sj_item['id']; ?>][qty]" value="<?php echo esc_attr( (string) $sj_left ); ?>" min="0" max="<?php echo esc_attr( (string) $sj_left ); ?>" step="any" style="width:120px;"></label>
								<?php endif; ?>
							<?php endforeach; ?>
						</fieldset>
						<button type="submit" class="sb-btn">Terbitkan Surat Jalan</button>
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
		return (string) ob_get_clean();
	}

	// ── Master pelanggan (Fase 3) ────────────────────────────────────────────

	private static function render_customers_inner( int $edit_id, string $search = '' ): string {
		$can_manage = current_user_can( 'sb_process_sale' );
		// K4 (0.17.13): jenis Mitra/diskon hanya Owner/Admin — kasir
		// tidak melihat kolomnya dan tidak bisa pindah jenis.
		$can_special = current_user_can( Capabilities::MANAGE_SPECIAL_CUSTOMERS );
		$repo       = self::customers();
		// 0.17.2: dua tabel terpisah — Biasa dan Khusus (diskon otomatis).
		// 0.17.9: $search (nama/kode) diteruskan ke kedua tabel.
		$rows_regular = $repo->list( $search, 200, 0, 'regular' );
		$rows_special = $repo->list( $search, 200, 0, 'special' );
		$editing      = $edit_id > 0 ? $repo->find( $edit_id ) : null;
		$editing_special = $editing && ! empty( $editing['is_special'] );

		// Satu tabel pelanggan (dipakai dua kali: Biasa + Khusus).
		$table = static function ( array $rows, string $type ) use ( $can_manage, $can_special ): string {
			$is_special_table = $type === 'special';
			$target      = $is_special_table ? 'regular' : 'special';
			$move_label  = $is_special_table ? 'Pindah ke Biasa' : 'Pindah ke Mitra';
			$move_confirm = $is_special_table
				? 'Pindahkan pelanggan ini ke Pelanggan Biasa? Diskon mitranya dihapus.'
				: 'Pindahkan pelanggan ini ke Pelanggan Mitra?';
			$colspan = $is_special_table ? 7 : 6;
			ob_start();
			?>
			<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Telepon</th><th>Batas Kredit</th><?php if ( $is_special_table ) : ?><th>Diskon Mitra</th><?php endif; ?><th>Status</th><?php if ( $can_manage ) : ?><th>Aksi</th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $rows as $c ) : ?>
					<tr>
						<td><?php echo esc_html( $c['code'] ); ?></td>
						<td><?php echo esc_html( $c['name'] ); ?></td>
						<td><?php echo esc_html( (string) ( $c['phone'] ?? '' ) ); ?></td>
						<td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) ( $c['credit_limit'] ?? 0 ) ) ); ?></td>
						<?php if ( $is_special_table ) : ?><td class="sb-num"><?php echo esc_html( rtrim( rtrim( number_format( (float) ( $c['discount_pct'] ?? 0 ), 2, ',', '.' ), '0' ), ',' ) ); ?>%</td><?php endif; ?>
						<td><?php echo (int) ( $c['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif'; ?></td>
						<?php if ( $can_manage ) : ?>
							<td style="white-space:nowrap;">
								<a href="<?php echo esc_url( add_query_arg( [ 'view' => 'customers', 'customer_edit' => (int) $c['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'customers', 'sale_id' => 0, 'customer_edit' => (int) $c['id'] ] ); ?>>Ubah</a>
								<?php if ( $can_special ) : ?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="<?php echo esc_attr( $move_confirm ); ?>" style="display:inline;margin-left:8px;">
									<input type="hidden" name="action" value="sb_fe_customer_move">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_customer_move' ) ); ?>">
									<input type="hidden" name="customer_id" value="<?php echo esc_attr( (int) $c['id'] ); ?>">
									<input type="hidden" name="target" value="<?php echo esc_attr( $target ); ?>">
									<button type="submit" style="background:none;border:none;color:#0050f0;cursor:pointer;padding:0;font-size:14px;"><?php echo esc_html( $move_label ); ?></button>
								</form>
<?php endif; ?>
								<?php if ( (int) ( $c['is_active'] ?? 1 ) === 1 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Nonaktifkan pelanggan ini?" style="display:inline;margin-left:8px;">
										<input type="hidden" name="action" value="sb_fe_customer_deactivate">
										<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_customer_deactivate' ) ); ?>">
										<input type="hidden" name="customer_id" value="<?php echo esc_attr( (int) $c['id'] ); ?>">
										<button type="submit" style="background:none;border:none;color:#dc2626;cursor:pointer;padding:0;font-size:14px;">Nonaktifkan</button>
									</form>
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="<?php echo (int) $colspan; ?>" style="padding:20px;text-align:center;color:#64748b;">Belum ada pelanggan<?php echo $is_special_table ? ' mitra' : ''; ?>.</td></tr><?php endif; ?>
				</tbody>
			</table>
			</div>
			<?php
			return (string) ob_get_clean();
		};

		ob_start();
		echo MoneyFormat::script();
		echo AppShell::head( 'Penjualan', self::page_url(), 'Master Pelanggan' );
		?>
		<?php if ( $can_manage ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:640px;">
				<input type="hidden" name="action" value="sb_fe_customer_save">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_customer_save' ) ); ?>">
				<input type="hidden" name="customer_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">
				<h3 style="margin:0 0 12px;font-size:16px;"><?php echo $editing ? 'Ubah Pelanggan' : 'Tambah Pelanggan'; ?></h3>
				<div style="display:grid;gap:10px;">
					<label style="font-size:13px;">Kode<br><input type="text" name="code" value="<?php echo esc_attr( (string) ( $editing['code'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Nama<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Telepon<br><input type="text" name="phone" value="<?php echo esc_attr( (string) ( $editing['phone'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Alamat<br><textarea name="address" rows="2" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><?php echo esc_textarea( (string) ( $editing['address'] ?? '' ) ); ?></textarea></label>
					<?php if ( $can_special ) : ?>
					<label style="font-size:13px;">Batas Kredit (Rp) — hanya Owner/Admin<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="credit_limit" value="<?php echo esc_attr( $editing ? MoneyFormat::rupiah( (int) ( $editing['credit_limit'] ?? 0 ) ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php else : ?>
					<input type="hidden" name="credit_limit" value="<?php echo esc_attr( (string) ( $editing ? (int) ( $editing['credit_limit'] ?? 0 ) : 0 ) ); ?>">
					<p style="font-size:13px;margin:0;">Batas Kredit: <strong><?php echo esc_html( MoneyFormat::rupiah( (int) ( $editing['credit_limit'] ?? 0 ) ) ); ?></strong> <span style="color:#64748b;">(diubah hanya oleh Owner/Admin)</span></p>
					<?php endif; ?>
					<?php if ( $can_special ) : ?>
<label style="font-size:13px;">Jenis Pelanggan<br><select name="is_special" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="0"<?php echo $editing_special ? '' : ' selected'; ?>>Biasa</option>
						<option value="1"<?php echo $editing_special ? ' selected' : ''; ?>>Mitra (diskon otomatis)</option>
					</select></label>
					<label style="font-size:13px;">Diskon Mitra (%) — hanya berlaku bila jenis Mitra<br><input type="number" name="discount_pct" min="0" max="100" step="0.01" value="<?php echo esc_attr( (string) ( $editing ? (float) ( $editing['discount_pct'] ?? 0 ) : 0 ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php else : ?>
<input type="hidden" name="is_special" value="<?php echo $editing_special ? '1' : '0'; ?>">
<input type="hidden" name="discount_pct" value="<?php echo esc_attr( (string) ( $editing ? (float) ( $editing['discount_pct'] ?? 0 ) : 0 ) ); ?>">
<?php endif; ?>
<label style="font-size:13px;">Catatan<br><input type="text" name="notes" value="<?php echo esc_attr( (string) ( $editing['notes'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				</div>
				<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Simpan Pelanggan</button>
				<?php if ( $editing ) : ?><a href="<?php echo esc_url( add_query_arg( 'view', 'customers', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'customers', 'sale_id' => 0, 'customer_edit' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal ubah</a><?php endif; ?></p>
			</form>
		<?php endif; ?>
		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<input type="hidden" name="view" value="customers">
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Cari kode atau nama..." style="min-width:240px;">
			<button type="submit" class="sb-btn">Cari</button>
		</form>
		<h3 style="margin:22px 0 10px;font-size:15px;">Pelanggan Biasa</h3>
		<?php echo $table( $rows_regular, 'regular' ); ?>
		<h3 style="margin:22px 0 10px;font-size:15px;">Pelanggan Mitra <span style="font-weight:400;color:#64748b;font-size:13px;">— diskon otomatis saat dipilih di POS/penjualan</span></h3>
		<?php echo $table( $rows_special, 'special' ); ?>
		<?php
		return (string) ob_get_clean();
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

		$cashier_name = PdfInvoiceService::cashierNameForSale( $sale, $GLOBALS['wpdb'] );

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

		// 0.17.11 Gel.4 (S8): SJ dari penjualan batal tidak boleh
		// tercetak sebagai dokumen sah — SJ yang masih 'issued'
		// atas penjualan batal adalah data lama yang tidak konsisten
		// dan ditolak; SJ 'void' tetap bisa dicetak ulang sebagai
		// arsip karena cetakannya memuat penanda DIBATALKAN.
		if ( ( $sale['status'] ?? '' ) === 'batal' && ( $note['status'] ?? '' ) !== 'void' ) {
			wp_die( 'Penjualan asal sudah dibatalkan — surat jalan ini tidak sah dan tidak bisa dicetak.' );
		}

		// Baris SJ ini saja (Gel.4); SJ lama tanpa baris memakai
		// seluruh baris penjualan seperti sebelumnya.
		$items = $notes->getItems( (int) $note['id'] );
		if ( $items === [] ) {
			$items = $sales->getItems( (int) $note['sale_id'] );
		}
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;

		$issuer_name = ActorName::issuerNameForDeliveryNote( $note, $GLOBALS['wpdb'] );

		echo ( new DeliveryNotePrintService() )->render( $note, $sale, $items, $store, $customer, $issuer_name, $GLOBALS['wpdb'] );
		exit;
	}

	// ── Proses (dipakai jalur admin-post & AJAX) ─────────────────────────────

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processDeliveryNoteCreate( array $post ): array {
		$data = DeliveryNoteService::resolveTransport( [
			'vehicle_id'         => (int) ( $post['vehicle_id'] ?? 0 ),
			'driver_employee_id' => (int) ( $post['driver_employee_id'] ?? 0 ),
			'vehicle_no'         => sanitize_text_field( $post['vehicle_no'] ?? '' ),
			'driver_name'        => sanitize_text_field( $post['driver_name'] ?? '' ),
			'recipient_name'     => sanitize_text_field( $post['recipient_name'] ?? '' ),
			'recipient_address'  => sanitize_textarea_field( $post['recipient_address'] ?? '' ),
			'recipient_phone'    => sanitize_text_field( $post['recipient_phone'] ?? '' ),
			'notes'              => sanitize_textarea_field( $post['notes'] ?? '' ),
		], new VehicleRepository(), new EmployeeRepository() );
		// 0.17.11 Gel.4: qty per baris dari pemilih item (tanpa
		// isian = seluruh isi penjualan, perilaku lama).
		$items = DeliveryNoteService::parseItemsInput( $post['items'] ?? null );
		if ( $items !== null ) {
			$data['items'] = $items;
		}
		$data['idempotency_key'] = sanitize_text_field( $post['idempotency_key'] ?? '' ) ?: null;
		self::notes()->create( (int) ( $post['sale_id'] ?? 0 ), $data, get_current_user_id() );
		return [ 'message' => 'Surat jalan berhasil diterbitkan.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processDeliveryNoteVoid( array $post ): array {
		self::notes()->void(
			(int) ( $post['note_id'] ?? 0 ),
			sanitize_textarea_field( $post['void_reason'] ?? '' ),
			get_current_user_id()
		);
		return [ 'message' => 'Surat jalan berhasil dibatalkan (void).' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processSalePayment( array $post ): array {
		self::sales()->addPayment( (int) ( $post['sale_id'] ?? 0 ), [
			'amount'          => MoneyFormat::parse_post_money( $post['amount'] ?? 0 ),
			'method'          => sanitize_text_field( $post['method'] ?? 'tunai' ),
			'reference'       => sanitize_text_field( $post['reference'] ?? '' ),
			'notes'           => sanitize_textarea_field( $post['notes'] ?? '' ),
			'idempotency_key' => sanitize_text_field( $post['idempotency_key'] ?? '' ),
			'created_by'      => get_current_user_id(),
		] );
		return [ 'message' => 'Pembayaran penjualan berhasil dicatat.' ];
	}

	/**
	 * 0.17.54: terbitkan draf — cermin persis handler wp-admin
	 * (SalesAdmin::handleSalePublish): shift terbuka milik penerbit
	 * wajib, pemegang sb_edit_pos_price (Owner) dikecualikan, audit
	 * sale_publish. Tanpa pembayaran awal (handler lama memang
	 * tidak mendukungnya); pembayaran dicatat sesudah terbit.
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processSalePublish( array $post ): array {
		$sale_id = (int) ( $post['sale_id'] ?? 0 );
		self::sales()->publish( $sale_id, [
			'require_shift' => true,
			'actor_user_id' => get_current_user_id(),
			'shift_exempt'  => current_user_can( Capabilities::EDIT_POS_PRICE ) || current_user_can( 'manage_options' ),
		] );
		AuditLogger::log( 'sale_publish', 'sb_sales', (string) $sale_id, null, [] );
		return [ 'message' => 'Penjualan berhasil diterbitkan.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processSaleVoid( array $post ): array {
		// K4 (0.17.13): kasir hanya void penjualannya sendiri; void
		// milik kasir lain butuh sb_void_transaction (Owner/Admin).
		self::sales()->void(
			(int) ( $post['sale_id'] ?? 0 ),
			sanitize_textarea_field( $post['reason'] ?? '' ),
			get_current_user_id(),
			current_user_can( Capabilities::VOID_TRANSACTION )
		);
		return [ 'message' => 'Penjualan berhasil dibatalkan (void).' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processCustomerSave( array $post ): array {
		$customer_id = (int) ( $post['customer_id'] ?? 0 );
		$data = [
			'code'         => sanitize_text_field( $post['code'] ?? '' ),
			'name'         => sanitize_text_field( $post['name'] ?? '' ),
			'phone'        => sanitize_text_field( $post['phone'] ?? '' ),
			'address'      => sanitize_textarea_field( $post['address'] ?? '' ),
			'credit_limit' => MoneyFormat::parse_post_money( $post['credit_limit'] ?? 0 ),
			'notes'        => sanitize_textarea_field( $post['notes'] ?? '' ),
			// 0.17.2: jenis + diskon khusus (repository menormalisasi:
			// pelanggan biasa selalu 0%; di luar 0–100 ditolak).
			'is_special'   => ( ( $post['is_special'] ?? '' ) === '1' ) ? 1 : 0,
			'discount_pct' => (float) str_replace( ',', '.', (string) ( $post['discount_pct'] ?? 0 ) ),
		];
		$repo = self::customers();
		$current = $customer_id > 0 ? $repo->find( $customer_id ) : null;
		$can_special = current_user_can( Capabilities::MANAGE_SPECIAL_CUSTOMERS );
		// K4 (0.17.13): jenis Mitra/persen diskon hanya Owner/Admin.
		CustomerRepository::assertSpecialChangeAllowed(
			$current,
			(int) $data['is_special'],
			(float) $data['discount_pct'],
			$can_special
		);
		// T-02 (0.17.23): batas kredit hanya Owner/Admin.
		CustomerRepository::assertCreditLimitChangeAllowed(
			$current,
			(int) $data['credit_limit'],
			$can_special
		);
		if ( $customer_id > 0 ) {
			$repo->update( $customer_id, $data );
			$saved_id = $customer_id;
			$message = 'Pelanggan berhasil diubah.';
		} else {
			$saved_id = $repo->create( $data );
			$message = 'Pelanggan baru berhasil ditambahkan.';
		}
		// T-02 (0.17.23): perubahan batas kredit tercatat audit
		// nilai lama→baru (pelaku tercatat otomatis AuditLogger).
		$old_limit = max( 0, (int) ( $current['credit_limit'] ?? 0 ) );
		$new_limit = max( 0, (int) $data['credit_limit'] );
		if ( $new_limit !== $old_limit ) {
			\SagaraBaja\Core\Audit\AuditLogger::log(
				'customer_credit_limit_changed',
				'customer',
				(string) $saved_id,
				[ 'credit_limit' => $old_limit ],
				[ 'credit_limit' => $new_limit, 'customer_name' => (string) $data['name'] ]
			);
		}
		return [ 'message' => $message, 'frag_params' => [ 'view' => 'customers', 'customer_edit' => 0 ] ];
	}

	/**
	 * Pindah jenis pelanggan (0.17.2): Biasa ↔ Khusus. Pindah ke Khusus
	 * memakai persentase diskon yang sudah tersimpan (0 bila belum pernah
	 * diisi — ubah lewat form); pindah ke Biasa menghapus diskonnya.
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processCustomerMove( array $post ): array {
		$customer_id = (int) ( $post['customer_id'] ?? 0 );
		$to_special  = ( $post['target'] ?? '' ) === 'special';
		$repo        = self::customers();
		$current     = $repo->find( $customer_id );
		if ( ! $current ) {
			throw new \InvalidArgumentException( 'Pelanggan tidak ditemukan.' );
		}
		// K4 (0.17.13): pindah jenis hanya Owner/Admin.
		CustomerRepository::assertSpecialChangeAllowed(
			$current,
			$to_special ? 1 : 0,
			$to_special ? (float) ( $current['discount_pct'] ?? 0 ) : 0,
			current_user_can( Capabilities::MANAGE_SPECIAL_CUSTOMERS )
		);
		$repo->update( $customer_id, [
			'name'         => (string) $current['name'],
			'is_special'   => $to_special ? 1 : 0,
			'discount_pct' => $to_special ? (float) ( $current['discount_pct'] ?? 0 ) : 0,
		] );
		return [
			'message'     => $to_special ? 'Pelanggan dipindah ke Pelanggan Mitra.' : 'Pelanggan dipindah ke Pelanggan Biasa.',
			'frag_params' => [ 'view' => 'customers', 'customer_edit' => 0 ],
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processCustomerDeactivate( array $post ): array {
		self::customers()->deactivate( (int) ( $post['customer_id'] ?? 0 ) );
		return [ 'message' => 'Pelanggan dinonaktifkan.' ];
	}

	// ── Handler admin-post (front-end, fallback tanpa JavaScript) ────────────

	public static function handleDeliveryNoteCreate(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_delivery_note_create' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::processDeliveryNoteCreate( $_POST );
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
		try {
			$note = self::notes()->find( $note_id );
			self::processDeliveryNoteVoid( $_POST );
			$sale_id = $note ? (int) $note['sale_id'] : 0;
			wp_safe_redirect( self::detail_url( $sale_id ) . '&sj_voided=' . $note_id );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSalePayment(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_sale_payment' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::processSalePayment( $_POST );
			wp_safe_redirect( self::detail_url( $sale_id ) . '&paid=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSalePublish(): void {
		// Capability sama persis dengan handler wp-admin — tidak dilonggarkan.
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_sale_publish' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::processSalePublish( $_POST );
			wp_safe_redirect( self::detail_url( $sale_id ) . '&published=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal menerbitkan penjualan: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSaleVoid(): void {
		// 0.17.6 (F7) — sb_void_transaction disambungkan, gerbang OR
		// dengan sb_process_sale (kasir void lewat sb_process_sale;
		// mengganti ceknya akan mencabut akses void kasir).
		if ( ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'sb_void_transaction' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_sale_void' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::processSaleVoid( $_POST );
			wp_safe_redirect( self::detail_url( $sale_id ) . '&voided=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleCustomerSave(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_customer_save' );
		try {
			self::processCustomerSave( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'customers', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleCustomerDeactivate(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_customer_deactivate' );
		try {
			self::processCustomerDeactivate( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'customers', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleCustomerMove(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_customer_move' );
		try {
			self::processCustomerMove( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'customers', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	// ── Handler AJAX (tanpa reload, Fase 3) ──────────────────────────────────

	public static function ajaxDeliveryNoteCreate(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_delivery_note_create', static fn (): array => self::processDeliveryNoteCreate( $_POST ), 'sales' );
	}

	public static function ajaxDeliveryNoteVoid(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_delivery_note_void', static fn (): array => self::processDeliveryNoteVoid( $_POST ), 'sales' );
	}

	public static function ajaxSalePayment(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_sale_payment', static fn (): array => self::processSalePayment( $_POST ), 'sales' );
	}

	public static function ajaxSalePublish(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_sale_publish', static fn (): array => self::processSalePublish( $_POST ), 'sales' );
	}

	public static function ajaxSaleVoid(): void {
		// 0.17.6 (F7) — gerbang OR: sb_void_transaction ATAU
		// sb_process_sale (alasan sama seperti handleSaleVoid).
		SyncEngine::handle_ajax_any( [ 'sb_process_sale', 'sb_void_transaction' ], 'sb_sale_void', static fn (): array => self::processSaleVoid( $_POST ), 'sales' );
	}

	public static function ajaxCustomerSave(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_customer_save', static fn (): array => self::processCustomerSave( $_POST ), 'sales' );
	}

	public static function ajaxCustomerDeactivate(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_customer_deactivate', static fn (): array => self::processCustomerDeactivate( $_POST ), 'sales' );
	}

	public static function ajaxCustomerMove(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_customer_move', static fn (): array => self::processCustomerMove( $_POST ), 'sales' );
	}
}

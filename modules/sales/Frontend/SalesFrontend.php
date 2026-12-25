<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Core\Helpers\PaymentMethod;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Modules\Sales\Services\SaleReturnPrintService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\ReturnDocumentItems;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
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
		add_action( 'admin_post_sb_fe_print_sale_return',    [ self::class, 'handlePrintSaleReturn' ] );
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
		add_action( 'admin_post_sb_fe_kasbon_approve',  [ self::class, 'handleKasbonApprove' ] );
		add_action( 'wp_ajax_sb_fe_kasbon_approve',     [ self::class, 'ajaxKasbonApprove' ] );
		add_action( 'admin_post_sb_fe_sale_return_exchange', [ self::class, 'handleSaleReturnExchange' ] );
		add_action( 'wp_ajax_sb_fe_sale_return_exchange',    [ self::class, 'ajaxSaleReturnExchange' ] );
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

	public static function detail_url( int $sale_id ): string {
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
	/**
	 * 0.17.61: lingkup Marketing = bisa membuat penjualan tetapi
	 * tidak memproses uang (tanpa sb_process_sale). Marketing hanya
	 * melihat penjualan PUNYA SENDIRI; kasir/Admin/Owner semua.
	 */
	public static function is_marketing_scope(): bool {
		return current_user_can( Capabilities::CREATE_SALES )
			&& ! current_user_can( Capabilities::PROCESS_SALE )
			&& ! current_user_can( 'manage_options' );
	}

	/** Pembuat penjualan (fallback dokumen lama: kasir pembuat). */
	public static function sale_owner_id( array $sale ): int {
		$created = (int) ( $sale['created_by'] ?? 0 );
		return $created > 0 ? $created : (int) ( $sale['cashier_user_id'] ?? 0 );
	}

	public static function can_view_sale( array $sale ): bool {
		if ( ! self::is_marketing_scope() ) {
			return true;
		}
		return self::sale_owner_id( $sale ) === get_current_user_id();
	}

	public static function list_sales( int $limit = 100, bool $unpaid_queue = false, string $grade = '', int $offset = 0 ): array {
		global $wpdb;
		// Ambil lebih banyak lalu saring own-only/antrean di PHP
		// server-side di bawah (tidak bergantung COALESCE SQL).
		$where_sql = '';
		$offset    = max( 0, $offset );
		$args      = [ max( $offset + $limit, 500 ) ];
		$sales = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, doc_number, invoice_type, sale_date, customer_id, warehouse_id, shift_id, cashier_user_id, created_by, subtotal, discount_amount, tax_amount, grand_total, paid_amount, status, void_reason, notes, created_at, updated_at FROM {$wpdb->prefix}sb_sales{$where_sql} ORDER BY created_at DESC LIMIT %d", ...$args ),
			ARRAY_A
		);
		// Saring ulang di PHP (server-side) — own-only + antrean
		// tidak bergantung semata pada SQL di atas.
		$sales = array_values( array_filter( $sales, static function ( $sale ) use ( $unpaid_queue ) {
			if ( ! self::can_view_sale( $sale ) ) {
				return false;
			}
			return ! $unpaid_queue || ( $sale['status'] === 'terbit' && (int) $sale['grand_total'] > (int) $sale['paid_amount'] );
		} ) );
		// 0.17.81: filter grade — penjualan yang memuat barang ketebalan tsb.
		$grade = ThicknessColorService::valid_grade( $wpdb, $grade );
		if ( $grade !== '' ) {
			$cond = $grade === 'none' ? 'p.thickness_mm IS NULL' : $wpdb->prepare( 'p.thickness_mm = %f', (float) $grade );
			$ids = array_map( 'intval', array_column( (array) $wpdb->get_results(
				"SELECT DISTINCT i.sale_id FROM {$wpdb->prefix}sb_sale_items i INNER JOIN {$wpdb->prefix}sb_products p ON p.id = i.product_id WHERE {$cond}", ARRAY_A ), 'sale_id' ) );
			$sales = array_values( array_filter( $sales, static fn( $sale ) => in_array( (int) $sale['id'], $ids, true ) ) );
		}
		$sales = array_slice( $sales, $offset, $limit );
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
	 * Indeks tahap stepper penjualan (0.17.89):
	 * Nota/Invoice Terbit(0) → Antrean Kasir(1) → Lunas, Stok +
	 * Surat Jalan Keluar(2) → Kasir Cetak(3). Tahap semasa adalah
	 * pekerjaan berikutnya: terbit belum lunas menunggu kasir (1);
	 * LUNAS = 4, semua tercentang, kasir mencetak.
	 *
	 * @param array $sale
	 */
	public static function sale_stage( array $sale, bool $has_active_note, int $outstanding ): int {
		if ( ( $sale['status'] ?? '' ) === 'lunas' ) {
			return $has_active_note ? 4 : 3;
		}
		if ( ( $sale['status'] ?? '' ) !== 'terbit' ) {
			return 0;
		}
		// Data lama (sebelum 0.17.89) bisa punya surat jalan terbit
		// sebelum lunas: hitung tahapnya seperti dulu (2/4).
		if ( $has_active_note ) {
			return $outstanding > 0 ? 2 : 4;
		}
		if ( $outstanding > 0 && ! empty( $sale['stock_pending'] ) ) {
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
			'view'          => in_array( sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) ), [ 'customers', 'retur' ], true ) ? sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) ) : '',
			'sale_id'       => (int) ( $_GET['sale_id'] ?? 0 ),
			'customer_edit' => (int) ( $_GET['customer_edit'] ?? 0 ),
			's'             => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
			'antrean'       => ! empty( $_GET['antrean'] ) ? 1 : 0,
			'grade'         => sanitize_text_field( wp_unslash( $_GET['grade'] ?? '' ) ),
			'return_id'     => (int) ( $_GET['return_id'] ?? 0 ),
			'retur_dari'    => sanitize_text_field( wp_unslash( $_GET['retur_dari'] ?? '' ) ),
			'retur_sampai'  => sanitize_text_field( wp_unslash( $_GET['retur_sampai'] ?? '' ) ),
			'retur_status'  => sanitize_text_field( wp_unslash( $_GET['retur_status'] ?? '' ) ),
			'retur_cari'    => sanitize_text_field( wp_unslash( $_GET['retur_cari'] ?? '' ) ),
			'retur_halaman' => max( 1, (int) ( $_GET['retur_halaman'] ?? 1 ) ),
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
		if ( ( $params['view'] ?? '' ) === 'retur' ) {
			$role = self::is_marketing_scope() ? 'marketing'
				: ( current_user_can( Capabilities::MANAGE_COST_PRICE ) ? 'owner'
					: ( current_user_can( Capabilities::PROCESS_SALE ) && ! current_user_can( Capabilities::CREATE_SALES ) ? 'kasir' : 'admin' ) );
			return SaleReturnFrontend::render( $params, [
				'base_url' => self::page_url(),
				'fixed_params' => [ 'view' => 'retur' ],
				'role' => $role,
			] );
		}
		if ( ( $params['view'] ?? '' ) === 'customers' ) {
			// SEDANG Tema 6 (0.17.34): master pelanggan (telepon,
			// batas kredit, diskon Mitra) hanya sb_process_sale —
			// tombolnya memang sudah digerbangi cap itu, tetapi URL
			// langsung ?view=customers dulu terbuka untuk semua
			// pemegang sb_view_sales (termasuk Marketing).
			// 0.17.61: Marketing boleh tambah pelanggan baru.
			if ( ! current_user_can( 'sb_process_sale' ) && ! self::is_marketing_scope() ) {
				return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Master pelanggan hanya untuk Marketing/kasir/Admin/Owner.</p></div>';
			}
			return self::render_customers_inner( (int) ( $params['customer_edit'] ?? 0 ), (string) ( $params['s'] ?? '' ) );
		}
		$sale_id = (int) ( $params['sale_id'] ?? 0 );
		return $sale_id > 0 ? self::render_detail_inner( $sale_id ) : self::render_list_inner( ! empty( $params['antrean'] ), (string) ( $params['grade'] ?? '' ) );
	}

	private static function wrap( string $inner ): string {
		return '<div class="sb-app sb-container">'
			. '<p style="margin:0 0 14px;font-size:13px;"><a href="' . esc_url( \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::page_url() ) . '" style="color:#2563eb;text-decoration:none;">← Dashboard</a></p>'
			. $inner . '</div>';
	}

	private static function render_list(): string {
		return self::wrap( self::render_list_inner() );
	}

	private static function render_list_inner( bool $unpaid_queue = false, string $grade = '' ): string {
		global $wpdb; $grade = ThicknessColorService::valid_grade( $wpdb, $grade );
		$sales    = self::list_sales( 100, $unpaid_queue, $grade );
		$customer = [];
		foreach ( self::customers()->list( '', 200 ) as $c ) {
			$customer[ (int) $c['id'] ] = $c['name'];
		}

		ob_start();
		echo AppShell::head( $unpaid_queue ? 'Terima Uang — Antrean Belum Bayar' : ( self::is_marketing_scope() ? 'Penjualan Saya' : 'Riwayat Transaksi' ), self::page_url() );
		?>
		<?php if ( current_user_can( 'sb_process_sale' ) || self::is_marketing_scope() ) : ?>
			<p class="sb-actions" style="margin-bottom:14px;"><a class="sb-btn sb-btn-secondary" href="<?php echo esc_url( add_query_arg( 'view', 'customers', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'customers', 'sale_id' => 0, 'customer_edit' => 0 ] ); ?>><?php echo self::is_marketing_scope() ? 'Tambah Pelanggan' : 'Master Pelanggan'; ?></a> <a class="sb-btn sb-btn-secondary" href="<?php echo esc_url( add_query_arg( 'view', 'retur', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'retur', 'sale_id' => 0, 'return_id' => 0 ] ); ?>><?php echo self::is_marketing_scope() ? 'Retur Penjualan Saya' : 'Modul Retur'; ?></a></p>
		<?php endif; ?>
		<?php if ( isset( $_GET['sj_created'] ) ) : ?><div class="sb-notice sb-notice-success">Surat jalan berhasil diterbitkan.</div><?php endif; ?>
		<?php if ( isset( $_GET['sj_voided'] ) ) : ?><div class="sb-notice" style="background:#fff7ed;border:1px solid #fed7aa;">Surat jalan berhasil dibatalkan (void).</div><?php endif; ?>
		<?php if ( $unpaid_queue ) : $antrean_total = array_sum( array_map( static fn( $x ) => max( 0, (int) $x['grand_total'] - (int) ( $x['paid_amount'] ?? 0 ) ), $sales ) ); ?>
			<div class="sb-kasir-queue-head"><strong><?php echo count( $sales ); ?> pelanggan belum bayar</strong><span>Total yang harus diterima: <b>Rp <?php echo esc_html( number_format( (int) $antrean_total, 0, ',', '.' ) ); ?></b> — nota/invoice dari Marketing. Klik <b>Terima Uang</b>, terima lunas penuh, stok + surat jalan keluar, lalu cetak.</span></div>
		<?php endif; ?>
		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<?php if ( $unpaid_queue ) : ?><input type="hidden" name="antrean" value="1"><?php endif; ?>
			<?php global $wpdb; echo ThicknessColorService::grade_select_html( $wpdb, $grade ); ?>
		</form>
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
						<td><?php echo esc_html( StatusLabel::label( (string) $s['status'] ) . ( ! empty( $s['stock_pending'] ) ? ' — antrean kasir' : '' ) ); ?></td>
						<td class="sb-kasir-actions"><?php if ( $unpaid_queue ) : ?><a class="sb-btn sb-btn-primary sb-kasir-pay-btn" href="<?php echo esc_url( self::detail_url( (int) $s['id'] ) ); ?>#sb-sale-pay"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'sale_id' => (int) $s['id'], 'customer_edit' => 0 ] ); ?>>Terima Uang Rp <?php echo esc_html( number_format( max( 0, (int) $s['grand_total'] - (int) ( $s['paid_amount'] ?? 0 ) ), 0, ',', '.' ) ); ?></a> <?php else : ?><a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak</a><?php endif; ?>
						<?php if ( $s['status'] === 'lunas' ) : ?> | <a href="<?php echo esc_url( self::detail_url( (int) $s['id'] ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'sale_id' => (int) $s['id'], 'customer_edit' => 0 ] ); ?>>Surat Jalan</a><?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $sales ) : ?><tr><td colspan="8" style="padding:20px;text-align:center;color:#64748b;"><?php echo $unpaid_queue ? 'Antrean kosong — semua pelanggan sudah bayar. Kerja bagus!' : 'Belum ada penjualan di daftar ini.'; ?></td></tr><?php endif; ?>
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
		if ( ! $sale || ! self::can_view_sale( $sale ) ) {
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
			Pelanggan: <strong><?php echo esc_html( $customer['name'] ?? 'Umum' ); ?></strong> · Status: <strong><?php echo esc_html( StatusLabel::label( (string) $sale['status'] ) ); ?></strong> ·
			<a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak Invoice</a>
		</p>
		<?php if ( isset( $_GET['published'] ) ) : ?><div class="sb-notice sb-notice-success">Nota/invoice berhasil diterbitkan dan masuk antrean kasir. Stok + surat jalan keluar sesudah kasir menerima lunas, lalu kasir mencetak.</div><?php endif; ?>

		<?php // 0.17.54: draf bisa diterbitkan dari sini — dulu tidak
		// ada tombol Terbitkan di UI mana pun (wp-admin maupun
		// frontend). Capability sama dengan handler wp-admin
		// (sb_process_sale); gerbang shift ditegakkan service. ?>
		<?php if ( $sale['status'] === 'draft' && ( $sale['kasbon_approval_status'] ?? '' ) === 'menunggu_ramdan' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;">
				<p style="margin:0 0 10px;font-size:14px;">Penjualan <strong>kasbon/tempo</strong> ini menunggu persetujuan <strong>Ramdan (Owner)</strong> — belum terbit, stok belum berkurang, kasir belum bisa menerima uang.</p>
				<?php if ( current_user_can( Capabilities::APPROVE_KASBON ) || current_user_can( 'manage_options' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form>
						<input type="hidden" name="action" value="sb_fe_kasbon_approve">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_kasbon_approve' ) ); ?>">
						<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
						<button type="submit" class="sb-btn sb-btn-primary">Setujui Kasbon &amp; Terbitkan</button>
					</form>
				<?php endif; ?>
			</div>
		<?php elseif ( $sale['status'] === 'draft' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;">
				<p style="margin:0 0 10px;font-size:14px;">Penjualan ini masih <strong>draf</strong> — stok belum keluar. Terbitkan untuk mengirim nota/invoice ke antrean kasir; stok + surat jalan keluar sesudah kasir menerima lunas.</p>
				<?php if ( $can_process || self::is_marketing_scope() ) : ?>
					<?php // 0.17.55: konfirmasi dua langkah inline (keputusan
					// pengguna), pola sama dengan daftar wp-admin — tanpa
					// confirm() native/modal. Progressive: tanpa JS tombol
					// submit langsung tampil; dengan JS langkah pertama
					// membuka "Yakin? [Ya, Terbitkan] [Batal]". ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-twostep>
						<input type="hidden" name="action" value="sb_fe_sale_publish">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_publish' ) ); ?>">
						<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
						<button type="button" class="sb-btn sb-btn-primary" data-sb-twostep-start hidden style="display:none">Terbitkan Penjualan</button>
						<span data-sb-twostep-confirm hidden>Yakin terbitkan ke antrean kasir? Dokumen tidak bisa diubah lagi; stok keluar sesudah lunas.
							<button type="submit" class="sb-btn sb-btn-primary">Ya, Terbitkan</button>
							<button type="button" class="sb-btn" data-sb-twostep-cancel>Batal</button>
						</span>
						<button type="submit" class="sb-btn sb-btn-primary" data-sb-twostep-direct>Terbitkan Penjualan</button>
					</form>
					<script>(function(){document.querySelectorAll("form[data-sb-twostep]").forEach(function(f){var start=f.querySelector("[data-sb-twostep-start]"),confirmBox=f.querySelector("[data-sb-twostep-confirm]"),direct=f.querySelector("[data-sb-twostep-direct]"),cancel=f.querySelector("[data-sb-twostep-cancel]");if(!start||!confirmBox||!direct){return;}direct.hidden=true;direct.style.display="none";start.hidden=false;start.style.display="";start.addEventListener("click",function(){start.hidden=true;start.style.display="none";confirmBox.hidden=false;});if(cancel){cancel.addEventListener("click",function(){confirmBox.hidden=true;start.hidden=false;start.style.display="";});}});})();</script>
				<?php else : ?>
					<p style="margin:0;font-size:13px;color:#64748b;">Hanya pembuat draf, kasir, Admin, atau Owner yang bisa menerbitkan draf ini.</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php
		// Stepper + satu aksi utama berikutnya (0.17.89): nota/
		// invoice terbit → antrean kasir → lunas, stok + surat
		// jalan keluar → kasir cetak.
		if ( in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
			echo AppShell::stepper( [ 'Nota/Invoice Terbit', 'Antrean Kasir', 'Lunas — Stok + Surat Jalan Keluar', 'Kasir Cetak' ], self::sale_stage( $sale, (bool) $active, $outstanding ) );
			if ( $can_process && $sale['status'] === 'terbit' && $outstanding > 0 ) {
				echo AppShell::next_action(
					'Terima uang lunas di kasir — sisa tagihan Rp ' . number_format( $outstanding, 0, ',', '.' ) . '. Stok + surat jalan keluar sesudah lunas.',
					'<a class="sb-btn sb-btn-primary" href="#sb-sale-pay">Terima Uang — Lunas</a>'
				);
			} elseif ( $can_process && $sale['status'] === 'lunas' && ! $active ) {
				echo AppShell::next_action(
					'Penjualan lunas — terbitkan surat jalan untuk pengiriman barang',
					'<a class="sb-btn sb-btn-primary" href="#sb-sale-sj">Terbitkan Surat Jalan</a>'
				);
			} elseif ( $sale['status'] === 'lunas' ) {
				$sj_print_url = $active ? admin_url( 'admin-post.php?action=sb_fe_print_delivery_note&id=' . $active['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $active['id'] ) ) : '';
				echo '<div class="sb-notice sb-notice-success"><strong>Penjualan lunas — stok sudah keluar. Kasir cetak nota/invoice' . ( $active ? ' + surat jalan' : '' ) . '.</strong> '
					. '<a class="sb-btn sb-btn-primary" href="' . esc_url( $print_url ) . '" target="_blank">Cetak Nota/Invoice</a>'
					. ( $active ? ' <a class="sb-btn sb-btn-secondary" href="' . esc_url( $sj_print_url ) . '" target="_blank">Cetak Surat Jalan</a>' : '' )
					. '</div>';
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
						<td><?php echo esc_html( MoneyFormat::qty( (float) $it['qty'] ) ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $it['unit_price'], 0, ',', '.' ) ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) ( $it['discount_amount'] ?? 0 ), 0, ',', '.' ) ); ?></td>
						<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $it['line_total'], 0, ',', '.' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot>
					<?php $sb_line_disc = 0; foreach ( $items as $it ) { $sb_line_disc += (int) ( $it['discount_amount'] ?? 0 ); } ?>
					<tr style="border-top:2px solid #e2e8f0;"><td colspan="4" style="text-align:right;">Subtotal</td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $sale['subtotal'] + $sb_line_disc, 0, ',', '.' ) ); ?></td></tr>
					<?php if ( $sb_line_disc > 0 ) : ?><tr><td colspan="4" style="text-align:right;">Diskon Barang</td><td class="sb-num">- Rp <?php echo esc_html( number_format( $sb_line_disc, 0, ',', '.' ) ); ?></td></tr><?php endif; ?>
					<?php if ( (int) $sale['discount_amount'] > 0 ) : ?><tr><td colspan="4" style="text-align:right;">Diskon Dokumen</td><td class="sb-num">- Rp <?php echo esc_html( number_format( (int) $sale['discount_amount'], 0, ',', '.' ) ); ?></td></tr><?php endif; ?>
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
			<h3 id="sb-sale-pay">Terima Uang — Harus Lunas</h3><p style="font-size:13px;color:#475569;">Kasir menerima pembayaran lunas penuh. Sesudah lunas stok keluar, surat jalan terbit, lalu kasir mencetak nota/invoice + surat jalan. Tempo hanya kasbon yang sudah disetujui Ramdan (Owner).</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section sb-kasir-pay-card">
				<input type="hidden" name="action" value="sb_fe_sale_payment">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_payment' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
				<label style="font-size:13px;display:block;margin-bottom:10px;">Jumlah Bayar (Rp) — sisa tagihan Rp <?php echo esc_html( number_format( $outstanding, 0, ',', '.' ) ); ?><br>
					<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" value="<?php echo esc_attr( MoneyFormat::rupiah( $outstanding ) ); ?>" required style="width:100%;"></label>
				<fieldset class="sb-pay-methods"><legend>Dibayar pakai apa?</legend>
					<label><input type="radio" name="method" value="tunai" checked> Tunai</label>
					<label><input type="radio" name="method" value="transfer"> Transfer</label>
					<label><input type="radio" name="method" value="qris"> QRIS</label>
					<?php if ( current_user_can( Capabilities::MANAGE_COST_PRICE ) ) : ?><label><input type="radio" name="method" value="kasbon"> Kasbon / Tempo — catat janji bayar saja (bukan uang masuk, sisa tidak berkurang)</label><?php endif; ?>
				</fieldset>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Referensi<br>
					<input type="text" name="reference" style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:12px;">Catatan<br>
					<input type="text" name="notes" style="width:100%;"></label>
				<button type="submit" class="sb-btn sb-btn-primary sb-kasir-pay-submit">Terima Uang — Lunas Rp <?php echo esc_html( number_format( $outstanding, 0, ',', '.' ) ); ?></button>
			</form>
		<?php endif; ?>

		<?php // B4 (uji staging 18 Des 2026): bagian Void selalu terlihat.
		// 'terbit' bisa di-void langsung; 'lunas' tidak (aturan lama:
		// koreksinya nota retur) — dijelaskan di sini. ?>
		<?php
		// Audit sisa: riwayat retur penjualan ini + cetak dari
		// frontend (dulu cetak retur hanya wp-admin).
		global $wpdb;
		$rt_numbering = new NumberingService( $wpdb );
		$rt_service = new SaleReturnService( $wpdb, $rt_numbering, new StockService( $wpdb ), self::sales() );
		$sale_returns = $rt_service->listBySale( $sale_id );
		?>
		<?php if ( $sale_returns ) : ?>
			<h3>Riwayat Retur</h3>
			<div class="sb-card sb-section" style="max-width:640px;">
				<?php foreach ( $sale_returns as $rt ) : ?>
					<p style="margin:0 0 8px;font-size:14px;"><strong><?php echo esc_html( (string) $rt['doc_number'] ); ?></strong> — <?php echo esc_html( (string) $rt['return_date'] ); ?> · <?php echo esc_html( (string) $rt['status'] ); ?> · <a href="<?php echo esc_url( add_query_arg( [ 'view' => 'retur', 'return_id' => (int) $rt['id'] ], self::page_url() ) ); ?>">Lihat Barang Diretur</a> · <a href="<?php echo esc_url( admin_url( 'admin-post.php?action=sb_fe_print_sale_return&id=' . (int) $rt['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_rt_' . (int) $rt['id'] ) ) ); ?>" target="_blank">Cetak Ulang Retur</a></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( current_user_can( Capabilities::CREATE_SALE_RETURN ) && ! self::is_marketing_scope() && $sale['status'] === 'lunas' ) : ?>
			<?php
			$rt_list = new \SagaraBaja\Modules\Sales\Services\SaleReturnListService( $wpdb );
			$rt_remaining = $rt_list->remainingQtyBySaleItem( $sale_id, $items );
			$repl_products = $rt_list->replacementOptions( (int) $sale['warehouse_id'] );
			$repl_by_id = [];
			foreach ( $repl_products as $rp ) {
				$repl_by_id[ (int) $rp['id'] ] = $rp;
			}
			$rt_preserved = self::preservedReturnForm( $sale_id );
			$rt_old_items = [];
			foreach ( (array) ( $rt_preserved['post']['items'] ?? [] ) as $old_item ) {
				if ( is_array( $old_item ) && ! empty( $old_item['sale_item_id'] ) ) {
					$rt_old_items[ (int) $old_item['sale_item_id'] ] = $old_item;
				}
			}
			$rt_old_replacements = array_values( array_filter(
				(array) ( $rt_preserved['post']['replacements'] ?? [] ),
				'is_array'
			) );
			if ( $rt_old_replacements === [] ) {
				$rt_old_replacements = [ [ 'product_id' => 0, 'unit_id' => 0, 'qty' => 1 ] ];
			}
			$rt_units_json = str_replace(
				'</',
				'<\\/',
				(string) wp_json_encode( array_map(
					static fn( array $rp ): array => [ 'id' => (int) $rp['id'], 'units' => $rp['units'] ],
					$repl_products
				) )
			);
			?>
			<h3 id="sb-sale-retur">Retur Tukar Barang</h3>
			<div class="sb-card sb-section" style="max-width:760px;">
				<p style="margin:0 0 10px;font-size:14px;">Uang <strong>tidak kembali</strong>. Isi qty <strong>baik</strong> dan <strong>rusak</strong> secara terpisah. Barang baik masuk lagi ke stok; barang rusak tidak masuk stok jual dan alasannya wajib diisi. Nilai retur ditukar barang pengganti apa saja yang totalnya sama persis.</p>
				<?php if ( isset( $_GET['returned'] ) ) : ?><div class="sb-notice sb-notice-success">Retur tukar barang berhasil dicatat. Lihat barangnya di <a href="<?php echo esc_url( add_query_arg( 'view', 'retur', self::page_url() ) ); ?>">Modul Retur</a>.</div><?php endif; ?>
				<?php if ( ! empty( $rt_preserved['error'] ) ) : ?><div class="sb-notice sb-notice-error">Retur belum tercatat: <?php echo esc_html( (string) $rt_preserved['error'] ); ?> Isian Anda tetap dipertahankan di bawah — perbaiki lalu kirim lagi.</div><?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-retur-form style="display:grid;gap:12px;">
					<input type="hidden" name="action" value="sb_fe_sale_return_exchange">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_return_exchange' ) ); ?>">
					<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( (string) ( $rt_preserved['post']['idempotency_key'] ?? wp_generate_uuid4() ) ); ?>">
					<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
					<?php
					// Nilai bersih per satuan sesudah alokasi diskon
					// dokumen, sama seperti hitungan service.
					$rt_subtotal = max( 1, (int) $sale['subtotal'] );
					$rt_factor = 1 - min( 1, max( 0, (int) $sale['discount_amount'] ) / $rt_subtotal );
					foreach ( $items as $ri => $rit ) :
						$rt_unit_net = (float) $rit['qty'] > 0 ? ( (int) $rit['line_total'] / (float) $rit['qty'] ) * $rt_factor : 0;
						$rt_left = (float) ( $rt_remaining[ (int) $rit['id'] ] ?? 0 );
						$rt_already = max( 0.0, (float) $rit['qty'] - $rt_left );
						$rt_old = $rt_old_items[ (int) $rit['id'] ] ?? [];
						$rt_old_good = $rt_old['qty_good'] ?? ( ( $rt_old['condition'] ?? 'baik' ) === 'baik' ? ( $rt_old['qty'] ?? 0 ) : 0 );
						$rt_old_damaged = $rt_old['qty_damaged'] ?? ( ( $rt_old['condition'] ?? '' ) === 'rusak' ? ( $rt_old['qty'] ?? 0 ) : 0 );
					?>
						<fieldset data-sb-retur-item data-remaining="<?php echo esc_attr( (string) $rt_left ); ?>" style="border:1px solid #cbd5e1;border-radius:8px;padding:10px 12px;display:grid;gap:8px;">
							<legend style="font-size:13px;"><strong><?php echo esc_html( (string) ( $rit['product_name'] ?? ( 'Barang #' . $rit['product_id'] ) ) ); ?></strong></legend>
							<p style="margin:0;font-size:13px;color:#475569;">Terjual <?php echo esc_html( MoneyFormat::qty( (float) $rit['qty'] ) . ' ' . (string) ( $rit['unit_name'] ?? 'satuan' ) ); ?> × <?php echo esc_html( MoneyFormat::rupiah( (int) round( $rt_unit_net ) ) ); ?> · sudah diretur <?php echo esc_html( MoneyFormat::qty( $rt_already ) . ' ' . (string) ( $rit['unit_name'] ?? 'satuan' ) ); ?> · <strong>sisa bisa diretur <?php echo esc_html( MoneyFormat::qty( $rt_left ) . ' ' . (string) ( $rit['unit_name'] ?? 'satuan' ) ); ?></strong></p>
							<input type="hidden" name="items[<?php echo (int) $ri; ?>][sale_item_id]" value="<?php echo esc_attr( (int) $rit['id'] ); ?>">
							<div style="display:flex;gap:12px;flex-wrap:wrap;">
								<label style="font-size:13px;">Qty baik (masuk stok lagi)<br>
									<input type="number" name="items[<?php echo (int) $ri; ?>][qty_good]" value="<?php echo esc_attr( (string) $rt_old_good ); ?>" min="0" max="<?php echo esc_attr( (string) $rt_left ); ?>" step="any" data-sb-retur-qty data-sb-retur-good data-unit-net="<?php echo esc_attr( (string) $rt_unit_net ); ?>" style="width:140px;"> <?php echo esc_html( (string) ( $rit['unit_name'] ?? '' ) ); ?></label>
								<label style="font-size:13px;">Qty rusak (tidak masuk stok)<br>
									<input type="number" name="items[<?php echo (int) $ri; ?>][qty_damaged]" value="<?php echo esc_attr( (string) $rt_old_damaged ); ?>" min="0" max="<?php echo esc_attr( (string) $rt_left ); ?>" step="any" data-sb-retur-qty data-sb-retur-damaged data-unit-net="<?php echo esc_attr( (string) $rt_unit_net ); ?>" style="width:140px;"> <?php echo esc_html( (string) ( $rit['unit_name'] ?? '' ) ); ?></label>
							</div>
							<label style="font-size:13px;">Alasan rusak <span data-sb-damaged-required style="color:#b91c1c;">(wajib bila qty rusak diisi)</span><br>
								<input type="text" name="items[<?php echo (int) $ri; ?>][damaged_reason]" value="<?php echo esc_attr( (string) ( $rt_old['damaged_reason'] ?? '' ) ); ?>" data-sb-damaged-reason placeholder="Contoh: retak, pecah, penyok, kemasan bocor" style="width:100%;"></label>
							<p data-sb-retur-item-error style="margin:0;font-size:13px;color:#b91c1c;" hidden></p>
						</fieldset>
					<?php endforeach; ?>
					<p style="margin:0;font-size:15px;">Nilai retur: <strong data-sb-retur-total>Rp 0</strong></p>
					<div data-sb-repl-rows style="display:grid;gap:10px;">
						<?php foreach ( $rt_old_replacements as $rpi => $old_repl ) : ?>
							<?php
							$old_product_id = (int) ( $old_repl['product_id'] ?? 0 );
							$old_product = $repl_by_id[ $old_product_id ] ?? null;
							$old_unit_id = (int) ( $old_repl['unit_id'] ?? 0 );
							?>
							<div data-sb-repl-row style="display:grid;gap:6px;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;">
								<label style="font-size:13px;">Barang pengganti (semua barang aktif boleh)<br>
									<select name="replacements[<?php echo (int) $rpi; ?>][product_id]" data-sb-repl-product style="width:100%;"><option value="0">— Pilih barang pengganti —</option>
									<?php foreach ( $repl_products as $rp ) : ?>
										<option value="<?php echo esc_attr( (int) $rp['id'] ); ?>"<?php echo (int) $rp['id'] === $old_product_id ? ' selected' : ''; ?>><?php echo esc_html( $rp['name'] . ' — ' . MoneyFormat::rupiah( (int) $rp['sell_price_retail'] ) . '/' . $rp['base_unit_name'] . ' · stok tersedia ' . MoneyFormat::qty( (float) $rp['available_qty'] ) . ' ' . $rp['base_unit_name'] . ( (float) $rp['reserved_qty'] > 0 ? ' (gudang ' . MoneyFormat::qty( (float) $rp['physical_qty'] ) . ', ter-reservasi antrean kasir ' . MoneyFormat::qty( (float) $rp['reserved_qty'] ) . ')' : '' ) ); ?></option>
									<?php endforeach; ?>
									</select></label>
								<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
									<label style="font-size:13px;">Satuan pengganti<br>
										<select name="replacements[<?php echo (int) $rpi; ?>][unit_id]" data-sb-repl-unit style="min-width:220px;">
											<?php if ( $old_product !== null ) : ?>
												<?php foreach ( $old_product['units'] as $unit_option ) : ?>
													<option value="<?php echo esc_attr( (int) $unit_option['unit_id'] ); ?>" data-price="<?php echo esc_attr( (int) $unit_option['price'] ); ?>" data-available="<?php echo esc_attr( (string) $unit_option['available_qty'] ); ?>"<?php echo (int) $unit_option['unit_id'] === $old_unit_id ? ' selected' : ''; ?>><?php echo esc_html( $unit_option['unit_name'] . ' — ' . MoneyFormat::rupiah( (int) $unit_option['price'] ) . ' · tersedia ' . MoneyFormat::qty( (float) $unit_option['available_qty'] ) . ' ' . $unit_option['unit_name'] ); ?></option>
												<?php endforeach; ?>
											<?php else : ?>
												<option value="0" data-price="0" data-available="0">Pilih barang dulu</option>
											<?php endif; ?>
										</select></label>
									<label style="font-size:13px;">Qty pengganti<br><input type="number" name="replacements[<?php echo (int) $rpi; ?>][qty]" value="<?php echo esc_attr( (string) ( $old_repl['qty'] ?? 1 ) ); ?>" min="0" step="any" data-sb-repl-qty style="width:140px;"></label>
								</div>
								<p data-sb-repl-stock style="margin:0;font-size:13px;color:#475569;"></p>
							</div>
						<?php endforeach; ?>
					</div>
					<button type="button" class="sb-btn" data-sb-repl-add>+ Tambah Barang Pengganti</button>
					<p style="margin:0;font-size:15px;">Total pengganti: <strong data-sb-repl-total>Rp 0</strong><br><span data-sb-retur-sisa>Sisa nilai retur yang belum terpakai: <strong>Rp 0</strong></span></p>
					<label style="font-size:13px;">Alasan retur<br><input type="text" name="reason" value="<?php echo esc_attr( (string) ( $rt_preserved['post']['reason'] ?? '' ) ); ?>" style="width:100%;"></label>
					<button type="submit" class="sb-btn sb-btn-primary">Catat Retur Tukar Barang</button>
				</form>
				<script type="application/json" data-sb-repl-units><?php echo $rt_units_json; // phpcs:ignore -- JSON opsi satuan, </ sudah di-escape. ?></script>
				<script>(function(){var f=document.querySelector("form[data-sb-retur-form]");if(!f){return;}var catalog={};try{JSON.parse(document.querySelector("[data-sb-repl-units]").textContent).forEach(function(p){catalog[String(p.id)]=p.units||[];});}catch(e){}function rp(n){return "Rp "+Math.round(n).toLocaleString("id-ID");}function num(v){var n=parseFloat(String(v||"0").replace(",","."));return isNaN(n)?0:n;}function qtyFmt(n){return Number(n).toLocaleString("id-ID",{maximumFractionDigits:4});}function fillUnits(row,keep){var product=row.querySelector("[data-sb-repl-product]"),unit=row.querySelector("[data-sb-repl-unit]"),old=keep?unit.value:"",units=catalog[product.value]||[];unit.innerHTML="";if(!units.length){var o=document.createElement("option");o.value="0";o.textContent="Pilih barang dulu";o.setAttribute("data-price","0");o.setAttribute("data-available","0");unit.appendChild(o);return;}units.forEach(function(u){var o=document.createElement("option");o.value=String(u.unit_id);o.textContent=u.unit_name+" — "+rp(u.price)+" · tersedia "+qtyFmt(u.available_qty)+" "+u.unit_name;o.setAttribute("data-price",String(u.price));o.setAttribute("data-available",String(u.available_qty));if(String(u.unit_id)===old){o.selected=true;}unit.appendChild(o);});}function hitung(){var retur=0;f.querySelectorAll("[data-sb-retur-item]").forEach(function(box){var good=box.querySelector("[data-sb-retur-good]"),damaged=box.querySelector("[data-sb-retur-damaged]"),reason=box.querySelector("[data-sb-damaged-reason]"),error=box.querySelector("[data-sb-retur-item-error]"),remaining=num(box.getAttribute("data-remaining")),total=num(good.value)+num(damaged.value);retur+=total*num(good.getAttribute("data-unit-net"));reason.required=num(damaged.value)>0;reason.setAttribute("aria-required",reason.required?"true":"false");var msg="";if(total>remaining+0.00005){msg="Qty baik + rusak melebihi sisa bisa diretur ("+qtyFmt(remaining)+").";}else if(num(damaged.value)>0&&!reason.value.trim()){msg="Alasan rusak wajib diisi.";}error.textContent=msg;error.hidden=!msg;good.setCustomValidity(total>remaining+0.00005?msg:"");damaged.setCustomValidity(msg);reason.setCustomValidity(num(damaged.value)>0&&!reason.value.trim()?"Alasan rusak wajib diisi.":"");});var ganti=0;f.querySelectorAll("[data-sb-repl-row]").forEach(function(row){var unit=row.querySelector("[data-sb-repl-unit]"),qty=row.querySelector("[data-sb-repl-qty]"),stock=row.querySelector("[data-sb-repl-stock]"),opt=unit.options[unit.selectedIndex],price=opt?num(opt.getAttribute("data-price")):0,available=opt?num(opt.getAttribute("data-available")):0;ganti+=num(qty.value)*price;if(opt&&Number(opt.value)>0){stock.textContent="Stok tersedia sesudah reservasi antrean kasir: "+qtyFmt(available)+" "+opt.textContent.split(" — ")[0]+(num(qty.value)>available?" — qty melebihi stok tersedia saat ini; barang baik yang kembali bisa menambah stok sebelum pengganti keluar, server memeriksa ulang.":"");stock.style.color=num(qty.value)>available?"#b45309":"#475569";}else{stock.textContent="";}});f.querySelector("[data-sb-retur-total]").textContent=rp(retur);f.querySelector("[data-sb-repl-total]").textContent=rp(ganti);var sisa=Math.round(retur)-Math.round(ganti);f.querySelector("[data-sb-retur-sisa]").innerHTML=sisa===0?"<strong style=\"color:#166534;\">Pas — total pengganti sama dengan nilai retur.</strong>":(sisa>0?"Sisa nilai retur yang belum terpakai: <strong>"+rp(sisa)+"</strong>":"Pengganti kelebihan: <strong>"+rp(-sisa)+"</strong> — kurangi barang penggantinya.");}f.addEventListener("input",hitung);f.addEventListener("change",function(e){if(e.target.hasAttribute("data-sb-repl-product")){fillUnits(e.target.closest("[data-sb-repl-row]"),false);}hitung();});var idx=f.querySelectorAll("[data-sb-repl-row]").length;f.querySelector("[data-sb-repl-add]").addEventListener("click",function(){var rows=f.querySelector("[data-sb-repl-rows]"),clone=rows.querySelector("[data-sb-repl-row]").cloneNode(true);var product=clone.querySelector("[data-sb-repl-product]"),unit=clone.querySelector("[data-sb-repl-unit]"),qty=clone.querySelector("[data-sb-repl-qty]");product.name="replacements["+idx+"][product_id]";product.selectedIndex=0;unit.name="replacements["+idx+"][unit_id]";qty.name="replacements["+idx+"][qty]";qty.value="1";idx++;rows.appendChild(clone);fillUnits(clone,false);hitung();});f.querySelectorAll("[data-sb-repl-row]").forEach(function(row){if(row.querySelector("[data-sb-repl-product]").value!=="0"&&row.querySelector("[data-sb-repl-unit]").options.length<=1){fillUnits(row,true);}});hitung();})();</script>
			</div>
		<?php endif; ?>
		<h3>Void Penjualan</h3>
		<?php if ( $sale['status'] === 'lunas' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;"><p style="margin:0;font-size:14px;">Penjualan ini sudah <strong>lunas</strong>, jadi tidak bisa di-void langsung. Bila barang kembali, kasir memproses <strong>retur tukar barang</strong> di Meja Kasir/Dokumen — uang tidak kembali, diganti barang sejenis/nilai sama.</p></div>
		<?php elseif ( $sale['status'] === 'batal' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;"><p style="margin:0;font-size:14px;">Penjualan ini sudah dibatalkan (void)<?php echo ! empty( $sale['void_reason'] ) ? ' — alasan: ' . esc_html( $sale['void_reason'] ) : ''; ?>.</p></div>
		<?php elseif ( $sale['status'] === 'diretur' ) : ?>
			<div class="sb-card sb-section" style="max-width:560px;"><p style="margin:0;font-size:14px;">Penjualan ini sudah diretur penuh, jadi tidak bisa di-void. Bila returnya yang salah, batalkan nota returnya.</p></div>
		<?php endif; ?>
		<?php if ( current_user_can( Capabilities::VOID_TRANSACTION ) && $sale['status'] === 'terbit' ) : ?>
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
			<?php // 0.17.89: surat jalan HANYA dari penjualan lunas —
			// ditahan kasir sampai uang diterima penuh.
			if ( $sale['status'] === 'lunas' ) : ?>
				<?php $sj_summary = $notes->deliveryStatusSummary( $sale_id ); $sj_remaining = $sj_summary['remaining']; ?>
				<?php if ( $sj_summary['remaining_total'] <= 0 ) : ?>
					<?php if ( $sj_summary['zero_due_to_return'] ) : ?>
						<p style="margin:0;color:#92400e;">Sisa kirim 0 — qty yang belum terkirim sudah diretur, bukan terkirim. Tidak ada barang pengganti retur tukar yang belum terkirim.</p>
					<?php else : ?>
						<p style="margin:0;color:#166534;">Semua barang penjualan ini sudah terkirim.</p>
					<?php endif; ?>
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
									<label style="font-size:13px;"><?php $sj_shipped = (float) ( $sj_summary['shipped'][ (int) $sj_item['id'] ] ?? 0 ); $sj_returned = (float) ( $sj_summary['returned'][ (int) $sj_item['id'] ] ?? 0 ); echo esc_html( ( $sj_item['product_name'] ?? ( 'Produk #' . $sj_item['product_id'] ) ) . ' — terjual ' . MoneyFormat::qty( (float) $sj_item['qty'] ) . ' ' . ( $sj_item['unit_name'] ?? '' ) . ', sudah terkirim ' . MoneyFormat::qty( $sj_shipped ) . ( $sj_returned > 0 ? ', sudah diretur ' . MoneyFormat::qty( $sj_returned ) : '' ) . ', sisa ' . MoneyFormat::qty( $sj_left ) ); ?><br><input type="number" name="items[<?php echo (int) $sj_item['id']; ?>][qty]" value="<?php echo esc_attr( (string) $sj_left ); ?>" min="0" max="<?php echo esc_attr( (string) $sj_left ); ?>" step="any" style="width:120px;"></label>
								<?php endif; ?>
							<?php endforeach; ?>
							<?php // T5: barang pengganti retur tukar belum terkirim. ?>
							<?php $sj_repl_i = 0; foreach ( $sj_summary['replacements'] as $sj_repl ) : ?>
								<label style="font-size:13px;"><?php echo esc_html( ( $sj_repl['product_name'] ?? ( 'Produk #' . $sj_repl['product_id'] ) ) . ' — barang pengganti retur tukar' . ( ! empty( $sj_repl['return_docs'] ) ? ' ' . implode( ', ', $sj_repl['return_docs'] ) : '' ) . ', sisa belum terkirim ' . MoneyFormat::qty( (float) $sj_repl['qty'] ) . ' ' . ( $sj_repl['unit_name'] ?? '' ) ); ?><br><input type="hidden" name="replacement_items[<?php echo $sj_repl_i; ?>][product_id]" value="<?php echo esc_attr( (string) $sj_repl['product_id'] ); ?>"><input type="hidden" name="replacement_items[<?php echo $sj_repl_i; ?>][unit_id]" value="<?php echo esc_attr( (string) $sj_repl['unit_id'] ); ?>"><input type="number" name="replacement_items[<?php echo $sj_repl_i; ?>][qty]" value="<?php echo esc_attr( (string) $sj_repl['qty'] ); ?>" min="0" max="<?php echo esc_attr( (string) $sj_repl['qty'] ); ?>" step="any" style="width:120px;"></label>
							<?php $sj_repl_i++; endforeach; ?>
						</fieldset>
						<button type="submit" class="sb-btn">Terbitkan Surat Jalan</button>
					</form>
				<?php else : ?>
					<p style="margin:0;color:#64748b;">Belum ada surat jalan aktif untuk penjualan ini.</p>
				<?php endif; ?>
			<?php else : ?>
				<p style="margin:0;color:#92400e;">Surat jalan ditahan sampai penjualan lunas — diterbitkan kasir sesudah terima uang.</p>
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
		$can_add = $can_manage || self::is_marketing_scope();
		if ( self::is_marketing_scope() ) { $edit_id = 0; }
		// K4 (0.17.13): jenis Mitra/diskon hanya Owner/Admin — kasir
		// tidak melihat kolomnya dan tidak bisa pindah jenis.
		// Batas kredit + persen diskon Mitra semua pelanggan juga
		// hanya pemegang cap ini (kolom + hidden input disembunyikan
		// dari Marketing/kasir; server mempertahankan nilai lama).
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
			$colspan = 4 + ( $can_special ? 1 : 0 ) + ( $is_special_table && $can_special ? 1 : 0 ) + ( $can_manage ? 1 : 0 );
			ob_start();
			?>
			<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Telepon</th><?php if ( $can_special ) : ?><th>Batas Kredit</th><?php endif; ?><?php if ( $is_special_table && $can_special ) : ?><th>Diskon Mitra</th><?php endif; ?><th>Status</th><?php if ( $can_manage ) : ?><th>Aksi</th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $rows as $c ) : ?>
					<tr>
						<td><?php echo esc_html( $c['code'] ); ?></td>
						<td><?php echo esc_html( $c['name'] ); ?></td>
						<td><?php echo esc_html( (string) ( $c['phone'] ?? '' ) ); ?></td>
						<?php if ( $can_special ) : ?><td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) ( $c['credit_limit'] ?? 0 ) ) ); ?></td><?php endif; ?>
						<?php if ( $is_special_table && $can_special ) : ?><td class="sb-num"><?php echo esc_html( rtrim( rtrim( number_format( (float) ( $c['discount_pct'] ?? 0 ), 2, ',', '.' ), '0' ), ',' ) ); ?>%</td><?php endif; ?>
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
		<?php if ( $can_add ) : ?>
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
					<p style="font-size:13px;margin:0;color:#64748b;">Batas kredit diatur hanya oleh Owner/Admin.</p>
					<?php endif; ?>
					<?php if ( $can_special ) : ?>
<label style="font-size:13px;">Jenis Pelanggan<br><select name="is_special" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="0"<?php echo $editing_special ? '' : ' selected'; ?>>Biasa</option>
						<option value="1"<?php echo $editing_special ? ' selected' : ''; ?>>Mitra (diskon otomatis)</option>
					</select></label>
					<label style="font-size:13px;">Diskon Mitra (%) — hanya berlaku bila jenis Mitra<br><input type="number" name="discount_pct" min="0" max="100" step="0.01" value="<?php echo esc_attr( (string) ( $editing ? (float) ( $editing['discount_pct'] ?? 0 ) : 0 ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php else : ?>
<p style="font-size:13px;margin:0;color:#64748b;">Jenis Mitra &amp; diskonnya diatur hanya oleh Owner/Admin.</p>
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
		if ( ! $sale || ! self::can_view_sale( $sale ) ) wp_die( 'Dokumen tidak ditemukan.' );

		$items    = $sales->getItems( $id );
		$payments = $sales->getPayments( $id );
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;

		$cashier_name = PdfInvoiceService::cashierNameForSale( $sale, $GLOBALS['wpdb'] );

		$returns = ReturnDocumentItems::returnsForSale( $GLOBALS['wpdb'], $id );
		echo ( new PdfInvoiceService() )->render( $sale, $items, $payments, $store, $customer, $cashier_name, $returns );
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
		if ( ! $sale || ! self::can_view_sale( $sale ) ) wp_die( 'Dokumen penjualan asal tidak ditemukan.' );

		// 0.17.11 Gel.4 (S8): SJ dari penjualan batal tidak boleh
		// tercetak sebagai dokumen sah — SJ yang masih 'issued'
		// atas penjualan batal adalah data lama yang tidak konsisten
		// dan ditolak; SJ 'void' tetap bisa dicetak ulang sebagai
		// arsip karena cetakannya memuat penanda DIBATALKAN.
		if ( ( $sale['status'] ?? '' ) === 'batal' && ( $note['status'] ?? '' ) !== 'void' ) {
			wp_die( 'Penjualan asal sudah dibatalkan — surat jalan ini tidak sah dan tidak bisa dicetak.' );
		}

		// 0.17.89: surat jalan dicetak hanya bila penjualan lunas
		// (SJ lama yang terbit sebelum lunas tidak bisa dicetak
		// lagi sebagai dokumen sah; SJ 'void' tetap arsip).
		if ( ( $sale['status'] ?? '' ) !== 'lunas' && ( $note['status'] ?? '' ) !== 'void' ) {
			wp_die( 'Surat jalan ditahan sampai penjualan lunas — belum bisa dicetak.' );
		}

		// Cetak ulang qty bersih sesudah retur (T5).
		$items = $notes->printItems( $note );
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;

		$issuer_name = ActorName::issuerNameForDeliveryNote( $note, $GLOBALS['wpdb'] );

		echo ( new DeliveryNotePrintService() )->render( $note, $sale, $items, $store, $customer, $issuer_name, $GLOBALS['wpdb'] );
		exit;
	}

	/** Cetak retur dari frontend (audit sisa: dulu hanya wp-admin). */
	public static function handlePrintSaleReturn(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_rt_' . $id );

		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		$returns = new SaleReturnService( $wpdb, $numbering, new StockService( $wpdb ), self::sales(), new JournalService( $wpdb, $numbering ) );
		$retur = $returns->find( $id );
		if ( ! $retur ) wp_die( 'Dokumen retur tidak ditemukan.' );

		$sale = self::sales()->find( (int) $retur['sale_id'] );
		if ( ! $sale || ! self::can_view_sale( $sale ) ) wp_die( 'Dokumen penjualan asal tidak ditemukan.' );

		$items    = $returns->getItems( $id );
		$store    = ( new SettingsRepository( $wpdb ) )->all();
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;
		$issuer_name = SaleReturnPrintService::issuerNameForReturn( $retur, $wpdb );

		$replacements = ReturnDocumentItems::replacementsForReturn( $retur, $wpdb );
		echo ( new SaleReturnPrintService() )->render( $retur, $sale, $items, $store, $customer, $issuer_name, $replacements, $wpdb );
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
		$replacement_items = DeliveryNoteService::parseReplacementItemsInput( $post['replacement_items'] ?? null );
		if ( $replacement_items !== null ) {
			$data['replacement_items'] = $replacement_items;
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
		// Audit sisa: retry pembayaran yang sudah commit adalah
		// sukses idempoten, bukan error "harus lunas tepat sisa
		// Rp0" — kunci yang sama mengembalikan hasil asal.
		$idem_key = sanitize_text_field( $post['idempotency_key'] ?? '' );
		if ( $idem_key !== '' && self::sales()->findByIdempotencyKey( (int) ( $post['sale_id'] ?? 0 ), $idem_key ) !== null ) {
			return [ 'message' => 'Pembayaran sudah tercatat sebelumnya — tidak dicatat dobel.' ];
		}
		// 0.17.61 + T1 audit sisa: terima uang harus LUNAS untuk
		// semua non-Owner (kasir maupun Admin; Admin bukan
		// Owner) — tidak ada bayar sebagian, tempo hanya kasbon
		// yang sudah di-approve Ramdan. Owner tetap boleh
		// sebagian/kasbon.
		$is_kasir = ! current_user_can( Capabilities::MANAGE_COST_PRICE );
		if ( $is_kasir ) {
			$method_kasir = sanitize_text_field( $post['method'] ?? 'tunai' );
			if ( $method_kasir === 'kasbon' ) {
				throw new \RuntimeException( 'Kasir/Admin tidak mencatat kasbon/tempo di sini — tempo hanya kasbon yang sudah disetujui Ramdan (Owner), atau diproses Owner sendiri.' );
			}
			$sale_kasir = self::sales()->find( (int) ( $post['sale_id'] ?? 0 ) );
			if ( ! $sale_kasir ) {
				throw new \RuntimeException( 'Dokumen penjualan tidak ditemukan.' );
			}
			$sisa = (int) $sale_kasir['grand_total'] - (int) $sale_kasir['paid_amount'];
			$bayar = MoneyFormat::parse_post_money( $post['amount'] ?? 0 );
			if ( $bayar !== $sisa ) {
				throw new \RuntimeException( 'Pembayaran di kasir harus lunas: bayar tepat sisa tagihan Rp ' . number_format( $sisa, 0, ',', '.' ) . ' (tidak bisa sebagian).' );
			}
		}
		// 0.17.62: kasir LANGSUNG terima uang tanpa buka/tutup
		// shift — fitur shift tetap ada tapi tidak menghalangi
		// terima uang kasir (keputusan user 22 Des 2026).
		self::sales()->addPayment( (int) ( $post['sale_id'] ?? 0 ), [
			'amount'          => MoneyFormat::parse_post_money( $post['amount'] ?? 0 ),
			'method'          => sanitize_text_field( $post['method'] ?? 'tunai' ),
			'reference'       => sanitize_text_field( $post['reference'] ?? '' ),
			'notes'           => sanitize_textarea_field( $post['notes'] ?? '' ),
			'idempotency_key' => sanitize_text_field( $post['idempotency_key'] ?? '' ),
			'created_by'      => get_current_user_id(),
		] );
		$sale_after = self::sales()->find( (int) ( $post['sale_id'] ?? 0 ) );
		return [ 'message' => ( $sale_after['status'] ?? '' ) === 'lunas'
			? 'Pembayaran lunas diterima — stok keluar, surat jalan terbit. Cetak nota/invoice + surat jalan.'
			: 'Pembayaran penjualan berhasil dicatat.' ];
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
		if ( self::is_marketing_scope() ) {
			$cek = self::sales()->find( $sale_id );
			if ( $cek && ( $cek['kasbon_approval_status'] ?? '' ) === 'menunggu_ramdan' ) {
				throw new \RuntimeException( 'Kasbon ini menunggu persetujuan Ramdan (Owner) — belum bisa diterbitkan.' );
			}
			// Marketing menerbitkan penjualan sendiri tanpa shift
			// (uang diterima kasir); surat jalan TIDAK ikut terbit —
			// ditahan kasir sampai lunas (0.17.89).
			$sale = self::sales()->find( $sale_id );
			if ( ! $sale || ! self::can_view_sale( $sale ) ) {
				throw new \RuntimeException( 'Dokumen penjualan tidak ditemukan.' );
			}
			self::sales()->assertNotBelowCost(
				self::sales()->getItems( $sale_id ),
				max( 0, (int) $sale['discount_amount'] - (int) ( $sale['special_discount_amount'] ?? 0 ) ),
				(int) ( $sale['special_discount_amount'] ?? 0 )
			);
			self::sales()->publish( $sale_id, [
				'actor_user_id'      => get_current_user_id(),
				'enforce_cost_floor' => ! current_user_can( Capabilities::MANAGE_COST_PRICE ),
			] );
			AuditLogger::log( 'sale_publish', 'sb_sales', (string) $sale_id, null, [] );
			return [ 'message' => 'Nota/invoice masuk antrean kasir. Stok + surat jalan keluar sesudah kasir menerima lunas, lalu kasir mencetak.' ];
		}
		// K1 (0.17.95): jalur non-Marketing ikut lantai modal +
		// gerbang kasbon menunggu (di service publish). Hanya
		// Owner (sb_manage_cost_price) boleh di bawah modal.
		self::sales()->publish( $sale_id, [
			'require_shift' => true,
			'actor_user_id'      => get_current_user_id(),
			'shift_exempt'       => true, // 0.17.62: shift tidak menghalangi kasir
			'enforce_cost_floor' => ! current_user_can( Capabilities::MANAGE_COST_PRICE ),
		] );
		AuditLogger::log( 'sale_publish', 'sb_sales', (string) $sale_id, null, [] );
		return [ 'message' => 'Nota/invoice masuk antrean kasir. Stok + surat jalan keluar sesudah lunas di kasir.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	/**
	 * 0.17.61: Ramdan menyetujui kasbon Marketing — penjualan
	 * diterbitkan, janji kasbon tercatat. Surat jalan tetap
	 * ditahan sampai lunas (0.17.89). Sesudah ini kasir boleh
	 * menerima uang pelunasannya.
	 */
	public static function processKasbonApprove( array $post ): array {
		if ( ! current_user_can( Capabilities::APPROVE_KASBON ) && ! current_user_can( 'manage_options' ) ) {
			throw new \RuntimeException( 'Hanya Ramdan (Owner) atau kasir (approve sementara) yang bisa menyetujui kasbon.' );
		}
		$sale_id = (int) ( $post['sale_id'] ?? 0 );
		global $wpdb;
		// T5 audit sisa: publish + status approve + catat janji
		// kasbon dalam SATU transaksi, dan retry aman
		// (idempoten): approve yang sudah commit / separuh jalan
		// (data lama) dilanjutkan/dikembalikan sukses, bukan
		// error dan bukan kasbon dobel. Kunci pembayaran kasbon
		// deterministik per penjualan.
		Transaction::begin( $wpdb );
		try {
			$sale = self::sales()->find( $sale_id );
			if ( ! $sale ) {
				throw new \RuntimeException( 'Penjualan kasbon yang menunggu persetujuan tidak ditemukan.' );
			}
			$approval = (string) ( $sale['kasbon_approval_status'] ?? '' );
			$status   = (string) ( $sale['status'] ?? '' );
			// Pembuat penjualan tidak boleh approve kasbon sendiri
			// — pengecualian hanya Owner (Ramdan); Admin pembuat
			// tidak bisa menyetujui kasbonnya sendiri.
			if ( $approval === 'menunggu_ramdan'
				&& ! current_user_can( Capabilities::MANAGE_COST_PRICE )
				&& (int) ( $sale['created_by'] ?? 0 ) > 0
				&& (int) $sale['created_by'] === get_current_user_id() ) {
				throw new \RuntimeException( 'Pembuat penjualan tidak boleh menyetujui kasbon buatannya sendiri.' );
			}
			// 0.17.62: approve kasir = sementara, tercatat audit.
			$temporary = ! current_user_can( Capabilities::MANAGE_SETTINGS ) && ! current_user_can( 'manage_options' );
			$total = (int) $sale['grand_total'];
			$sisa  = max( 0, $total - (int) $sale['paid_amount'] );
			$kasbon_key = 'kasbon-approve-' . $sale_id;
			$kasbon_tercatat = self::sales()->findByIdempotencyKey( $sale_id, $kasbon_key ) !== null;
			if ( ! $kasbon_tercatat ) {
				foreach ( self::sales()->getPayments( $sale_id ) as $pay_row ) {
					if ( ( $pay_row['method'] ?? '' ) === 'kasbon' ) {
						$kasbon_tercatat = true;
						break;
					}
				}
			}
			if ( $approval === 'disetujui' ) {
				// Retry sesudah commit: pastikan janji kasbon ada
				// (perbaikan data separuh jalan), lalu sukses.
				if ( $status === 'terbit' && $sisa > 0 && ! $kasbon_tercatat ) {
					self::sales()->addPayment( $sale_id, [
						'method' => 'kasbon', 'amount' => $sisa,
						'notes' => 'Kasbon disetujui — janji bayar dicatat ulang (retry approve)',
						'idempotency_key' => $kasbon_key,
						'created_by' => get_current_user_id(),
					] );
				}
				Transaction::commit( $wpdb );
				return [ 'message' => 'Kasbon sudah disetujui sebelumnya — tidak dicatat dobel.' ];
			}
			if ( $approval !== 'menunggu_ramdan' || ! in_array( $status, [ 'draft', 'terbit', 'lunas' ], true ) ) {
				throw new \RuntimeException( 'Penjualan kasbon yang menunggu persetujuan tidak ditemukan.' );
			}
			// Batas kredit ditegakkan ulang saat approve.
			if ( $status !== 'lunas' ) {
				self::sales()->assertCreditLimit( (int) ( $sale['customer_id'] ?? 0 ), $sisa, $sale_id );
			}
			if ( $status === 'draft' ) {
				self::sales()->publish( $sale_id, [
					'actor_user_id'      => get_current_user_id(),
					// K1 (0.17.95): satu-satunya jalur yang boleh
					// menerbitkan kasbon menunggu; lantai modal
					// tetap berlaku kecuali approver Owner.
					// T5: flag SJ otomatis agar surat jalan terbit
					// sesudah kasbon dilunasi di kasir.
					'kasbon_approved'    => true,
					'auto_delivery_note' => true,
					'enforce_cost_floor' => ! current_user_can( Capabilities::MANAGE_COST_PRICE ),
				] );
			}
			$updated = $wpdb->update( $wpdb->prefix . 'sb_sales', [
				'kasbon_approval_status' => 'disetujui',
				'kasbon_approved_by'     => get_current_user_id(),
				'kasbon_approved_at'     => SbTime::now(),
				'auto_delivery_note'     => 1,
			], [ 'id' => $sale_id ] );
			if ( $updated === false ) {
				throw new \RuntimeException( 'Gagal mencatat persetujuan kasbon. Coba lagi.' );
			}
			$sale_after = self::sales()->find( $sale_id );
			if ( ( $sale_after['status'] ?? '' ) === 'terbit' && $sisa > 0 && ! $kasbon_tercatat ) {
				self::sales()->addPayment( $sale_id, [
					'method' => 'kasbon', 'amount' => $sisa,
					'notes' => $temporary ? 'Kasbon disetujui sementara oleh kasir (Ramdan tidak di tempat)' : 'Kasbon disetujui Ramdan (Owner)',
					'idempotency_key' => $kasbon_key,
					'created_by' => get_current_user_id(),
				] );
			}
			AuditLogger::log( $temporary ? 'kasbon_approve_sementara_kasir' : 'kasbon_approve', 'sb_sales', (string) $sale_id, null, [ 'temporary_by_kasir' => $temporary ] );
			Transaction::commit( $wpdb );
		} catch ( \Throwable $e ) {
			Transaction::rollback( $wpdb );
			throw $e;
		}
		return [ 'message' => $temporary ? 'Kasbon disetujui sementara oleh kasir dan penjualan diterbitkan.' : 'Kasbon disetujui dan penjualan diterbitkan.' ];
	}

	/**
	 * 0.17.98 (keputusan user 25 Des 2026): retur tukar barang
	 * diproses KASIR (barang fisik kembali di meja kasir) untuk
	 * penjualan lunas siapa pun; Admin operasional dan Ramdan
	 * (Owner) juga boleh. Marketing TIDAK memproses — hanya
	 * melihat riwayat retur penjualan miliknya. Uang tidak kembali.
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */

	private static function preservedReturnFormKey( int $sale_id ): string {
		return 'sb_retur_form_' . get_current_user_id() . '_' . $sale_id;
	}

	/** @return array{error?:string,post?:array<string,mixed>} */
	private static function preservedReturnForm( int $sale_id ): array {
		if ( ! isset( $_GET['retur_error'] ) ) {
			return [];
		}
		$stored = get_transient( self::preservedReturnFormKey( $sale_id ) );
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * Simpan hanya isian form retur yang dibutuhkan untuk tampil
	 * lagi sesudah error fallback non-JS. Tidak ada data di URL.
	 *
	 * @param array<string,mixed> $post
	 * @return array<string,mixed>
	 */
	private static function sanitizedReturnFormInput( array $post ): array {
		$items = [];
		foreach ( (array) ( $post['items'] ?? [] ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$items[] = [
				'sale_item_id'   => (int) ( $item['sale_item_id'] ?? 0 ),
				'qty'            => sanitize_text_field( (string) ( $item['qty'] ?? '' ) ),
				'qty_good'       => sanitize_text_field( (string) ( $item['qty_good'] ?? '' ) ),
				'qty_damaged'    => sanitize_text_field( (string) ( $item['qty_damaged'] ?? '' ) ),
				'condition'      => sanitize_text_field( (string) ( $item['condition'] ?? 'baik' ) ),
				'damaged_reason' => sanitize_text_field( (string) ( $item['damaged_reason'] ?? '' ) ),
			];
		}
		$replacements = [];
		foreach ( (array) ( $post['replacements'] ?? [] ) as $replacement ) {
			if ( ! is_array( $replacement ) ) {
				continue;
			}
			$replacements[] = [
				'product_id' => (int) ( $replacement['product_id'] ?? 0 ),
				'unit_id'    => (int) ( $replacement['unit_id'] ?? 0 ),
				'qty'        => sanitize_text_field( (string) ( $replacement['qty'] ?? '' ) ),
			];
		}
		if ( $replacements === [] && ! empty( $post['replacement_product_id'] ) ) {
			$replacements[] = [
				'product_id' => (int) $post['replacement_product_id'],
				'unit_id'    => (int) ( $post['replacement_unit_id'] ?? 0 ),
				'qty'        => sanitize_text_field( (string) ( $post['replacement_qty'] ?? '' ) ),
			];
		}
		return [
			'items'           => $items,
			'replacements'    => $replacements,
			'reason'          => sanitize_text_field( (string) ( $post['reason'] ?? '' ) ),
			'idempotency_key' => sanitize_text_field( (string) ( $post['idempotency_key'] ?? '' ) ),
		];
	}

	public static function processSaleReturnExchange( array $post ): array {
		if ( self::is_marketing_scope() || ! current_user_can( Capabilities::CREATE_SALE_RETURN ) ) {
			throw new \RuntimeException( 'Retur diproses kasir (atau Admin/Ramdan) di meja kasir — Marketing hanya melihat riwayat retur penjualan miliknya.' );
		}
		$sale_id = (int) ( $post['sale_id'] ?? 0 );
		$sale = self::sales()->find( $sale_id );
		if ( ! $sale ) {
			throw new \RuntimeException( 'Dokumen penjualan tidak ditemukan.' );
		}
		if ( $sale['status'] !== 'lunas' ) {
			throw new \RuntimeException( 'Retur tukar hanya untuk penjualan yang sudah lunas. Penjualan ini belum lunas — selesaikan pembayaran di kasir dulu, atau void nota/invoice-nya bila batal.' );
		}
		$sale_items_by_id = [];
		foreach ( self::sales()->getItems( $sale_id ) as $sale_item ) {
			$sale_items_by_id[ (int) $sale_item['id'] ] = $sale_item;
		}
		$items = [];
		$damaged_reasons = [];
		foreach ( (array) ( $post['items'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$sale_item_id = (int) ( $row['sale_item_id'] ?? 0 );
			$has_split = array_key_exists( 'qty_good', $row ) || array_key_exists( 'qty_damaged', $row );
			if ( $has_split ) {
				$qty_good = MoneyFormat::parse_post_decimal( $row['qty_good'] ?? 0 );
				$qty_damaged = MoneyFormat::parse_post_decimal( $row['qty_damaged'] ?? 0 );
				if ( $qty_good < 0 || $qty_damaged < 0 ) {
					throw new \InvalidArgumentException( 'Qty baik dan qty rusak tidak boleh negatif.' );
				}
				if ( $qty_damaged > 0 ) {
					$damaged_reason = trim( sanitize_text_field( (string) ( $row['damaged_reason'] ?? '' ) ) );
					if ( $damaged_reason === '' ) {
						$product_name = (string) ( $sale_items_by_id[ $sale_item_id ]['product_name'] ?? 'barang tersebut' );
						throw new \InvalidArgumentException( 'Alasan rusak wajib diisi untuk ' . $product_name . '.' );
					}
					$damaged_reasons[] = (string) ( $sale_items_by_id[ $sale_item_id ]['product_name'] ?? ( 'Barang #' . ( $sale_items_by_id[ $sale_item_id ]['product_id'] ?? $sale_item_id ) ) ) . ': ' . $damaged_reason;
				}
				if ( $qty_good > 0 ) {
					$items[] = [ 'sale_item_id' => $sale_item_id, 'qty' => $qty_good, 'condition' => 'baik' ];
				}
				if ( $qty_damaged > 0 ) {
					$items[] = [ 'sale_item_id' => $sale_item_id, 'qty' => $qty_damaged, 'condition' => 'rusak' ];
				}
				continue;
			}
			$qty = MoneyFormat::parse_post_decimal( $row['qty'] ?? 0 );
			if ( $qty <= 0 ) {
				continue;
			}
			$condition = sanitize_text_field( (string) ( $row['condition'] ?? 'baik' ) );
			if ( $condition === 'rusak' ) {
				$damaged_reason = trim( sanitize_text_field( (string) ( $row['damaged_reason'] ?? '' ) ) );
				if ( $damaged_reason === '' ) {
					throw new \InvalidArgumentException( 'Alasan rusak wajib diisi bila ada barang rusak.' );
				}
				$damaged_reasons[] = $damaged_reason;
			}
			$items[] = [
				'sale_item_id' => $sale_item_id,
				'qty' => $qty,
				'condition' => $condition,
			];
		}
		// 0.17.97: pengganti boleh BANYAK baris, semua barang,
		// totalnya sama persis total nilai retur. Format lama
		// satu pengganti tetap diterima (tes/self-test lama).
		$replacements = [];
		foreach ( (array) ( $post['replacements'] ?? [] ) as $row ) {
			$qty = MoneyFormat::parse_post_decimal( $row['qty'] ?? 0 );
			if ( (int) ( $row['product_id'] ?? 0 ) <= 0 || $qty <= 0 ) {
				continue;
			}
			$replacements[] = [ 'product_id' => (int) $row['product_id'], 'qty' => $qty, 'unit_id' => (int) ( $row['unit_id'] ?? 0 ) ];
		}
		if ( ! $replacements && (int) ( $post['replacement_product_id'] ?? 0 ) > 0 ) {
			$replacements[] = [
				'product_id' => (int) $post['replacement_product_id'],
				'qty' => MoneyFormat::parse_post_decimal( $post['replacement_qty'] ?? 0 ),
				'unit_id' => (int) ( $post['replacement_unit_id'] ?? 0 ),
			];
		}
		$reason_parts = [];
		$general_reason = trim( sanitize_textarea_field( (string) ( $post['reason'] ?? '' ) ) );
		if ( $general_reason !== '' ) {
			$reason_parts[] = 'Alasan retur: ' . $general_reason;
		}
		foreach ( $damaged_reasons as $damaged_reason ) {
			$reason_parts[] = 'Alasan rusak: ' . $damaged_reason;
		}
		$reason = implode( ' | ', $reason_parts );
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		$service = new SaleReturnService( $wpdb, $numbering, new StockService( $wpdb ), self::sales(), new JournalService( $wpdb, $numbering ) );
		$return_id = $service->createExchange( [
			'sale_id' => $sale_id,
			'return_date' => sanitize_text_field( $post['return_date'] ?? SbTime::today() ),
			'created_by' => get_current_user_id(),
			'reason' => $reason,
			'idempotency_key' => sanitize_text_field( $post['idempotency_key'] ?? '' ),
			'items' => $items,
			'replacements' => $replacements,
		] );
		// S2: replay persis tidak menulis audit palsu baru.
		if ( ! $service->wasLastCreateReplay() ) {
			AuditLogger::log( 'sale_return_exchange', 'sb_sale_returns', (string) $return_id, null, [ 'sale_id' => $sale_id, 'processed_by' => get_current_user_id(), 'sale_owner_id' => self::sale_owner_id( $sale ) ] );
		}
		return [ 'message' => 'Retur tukar barang berhasil dicatat. Uang tidak kembali.' ];
	}

	public static function processSaleVoid( array $post ): array {
		// T2 (0.17.95): kasir hanya void penjualannya sendiri.
		// sb_void_transaction dipegang kasir juga, jadi cap itu
		// BUKAN izin void milik orang lain — hanya Owner
		// (sb_manage_cost_price) / Administrator yang boleh.
		self::sales()->void(
			(int) ( $post['sale_id'] ?? 0 ),
			sanitize_textarea_field( $post['reason'] ?? '' ),
			get_current_user_id(),
			current_user_can( Capabilities::MANAGE_COST_PRICE ) || current_user_can( 'manage_options' )
		);
		return [ 'message' => 'Penjualan berhasil dibatalkan (void).' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processCustomerSave( array $post ): array {
		$customer_id = (int) ( $post['customer_id'] ?? 0 );
		// 0.17.61: Marketing boleh TAMBAH pelanggan baru saja —
		// ubah/nonaktifkan pelanggan lama bukan haknya.
		if ( self::is_marketing_scope() && $customer_id > 0 ) {
			throw new \RuntimeException( 'Marketing hanya bisa menambah pelanggan baru, tidak mengubah pelanggan lama.' );
		}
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
		if ( ! $can_special ) {
			// Form non-pemegang cap tidak lagi mengirim field
			// sensitif (tanpa hidden input): field yang TIDAK ada
			// di POST mempertahankan nilai lama di DB (pelanggan
			// baru: biasa, tanpa kredit/diskon) supaya simpan data
			// dasar tidak menghapusnya. Field yang SENGAJA dikirim
			// dengan nilai berbeda tetap ditolak assert di bawah
			// (T-02/K4) — bukan diam-diam diabaikan.
			if ( ! array_key_exists( 'credit_limit', $post ) ) {
				$data['credit_limit'] = $current ? (int) ( $current['credit_limit'] ?? 0 ) : 0;
			}
			if ( ! array_key_exists( 'is_special', $post ) ) {
				$data['is_special'] = $current ? (int) ( $current['is_special'] ?? 0 ) : 0;
			}
			if ( ! array_key_exists( 'discount_pct', $post ) ) {
				$data['discount_pct'] = $current ? (float) ( $current['discount_pct'] ?? 0 ) : 0.0;
			}
		}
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
			// 0.17.89: form meja kasir (/kasir/) kembali ke sana.
			$return_to = isset( $_POST['return_to'] ) ? sanitize_text_field( wp_unslash( $_POST['return_to'] ) ) : '';
			if ( $return_to !== '' ) {
				wp_safe_redirect( $return_to . ( str_contains( $return_to, '?' ) ? '&' : '?' ) . 'sj_created=1' );
			} else {
				wp_safe_redirect( self::detail_url( $sale_id ) . '&sj_created=1' );
			}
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
			// 0.17.89: form meja kasir (/kasir/) kembali ke sana.
			$return_to = isset( $_POST['return_to'] ) ? sanitize_text_field( wp_unslash( $_POST['return_to'] ) ) : '';
			if ( $return_to !== '' ) {
				wp_safe_redirect( $return_to . ( str_contains( $return_to, '?' ) ? '&' : '?' ) . 'paid=1' );
			} else {
				wp_safe_redirect( self::detail_url( $sale_id ) . '&paid=1' );
			}
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSalePublish(): void {
		// Kasir/Admin/Owner (sb_process_sale) atau Marketing
		// menerbitkan drafnya sendiri (dicek own-only di proses).
		if ( ! current_user_can( 'sb_process_sale' ) && ! self::is_marketing_scope() ) wp_die( 'Akses ditolak.' );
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

	public static function handleKasbonApprove(): void {
		if ( ! current_user_can( Capabilities::APPROVE_KASBON ) && ! current_user_can( 'manage_options' ) ) wp_die( 'Akses ditolak. Hanya Ramdan (Owner) atau kasir (approve sementara) yang bisa menyetujui kasbon.' );
		check_admin_referer( 'sb_kasbon_approve' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::processKasbonApprove( $_POST );
			wp_safe_redirect( self::detail_url( $sale_id ) . '&published=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal menyetujui kasbon: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSaleReturnExchange(): void {
		if ( ! current_user_can( Capabilities::CREATE_SALE_RETURN ) ) wp_die( 'Akses ditolak. Retur diproses kasir/Admin/Ramdan.' );
		check_admin_referer( 'sb_sale_return_exchange' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			self::processSaleReturnExchange( $_POST );
			delete_transient( self::preservedReturnFormKey( $sale_id ) );
			wp_safe_redirect( self::detail_url( $sale_id ) . '&returned=1#sb-sale-retur' );
		} catch ( \Throwable $e ) {
			set_transient( self::preservedReturnFormKey( $sale_id ), [
				'error' => $e->getMessage(),
				'post'  => self::sanitizedReturnFormInput( $_POST ),
			], 10 * MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'retur_error', '1', self::detail_url( $sale_id ) ) . '#sb-sale-retur' );
		}
		exit;
	}

	public static function handleSaleVoid(): void {
		// 0.17.61: batalkan penjualan hanya Ramdan + kasir
		// (sb_void_transaction kini hanya Owner + Kasir).
		if ( ! current_user_can( 'sb_void_transaction' ) && ! current_user_can( 'manage_options' ) ) wp_die( 'Akses ditolak. Batalkan penjualan hanya Ramdan dan kasir.' );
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
		if ( ! current_user_can( 'sb_process_sale' ) && ! self::is_marketing_scope() ) wp_die( 'Akses ditolak.' );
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
		SyncEngine::handle_ajax_any( [ 'sb_process_sale', Capabilities::CREATE_SALES ], 'sb_sale_publish', static fn (): array => self::processSalePublish( $_POST ), 'sales' );
	}

	public static function ajaxKasbonApprove(): void {
		SyncEngine::handle_ajax_any( [ Capabilities::APPROVE_KASBON, 'manage_options' ], 'sb_kasbon_approve', static fn (): array => self::processKasbonApprove( $_POST ), 'sales' );
	}

	public static function ajaxSaleReturnExchange(): void {
		SyncEngine::handle_ajax( Capabilities::CREATE_SALE_RETURN, 'sb_sale_return_exchange', static fn (): array => self::processSaleReturnExchange( $_POST ), 'sales' );
	}

	public static function ajaxSaleVoid(): void {
		// 0.17.6 (F7) — gerbang OR: sb_void_transaction ATAU
		// sb_process_sale (alasan sama seperti handleSaleVoid).
		SyncEngine::handle_ajax_any( [ 'sb_void_transaction', 'manage_options' ], 'sb_sale_void', static fn (): array => self::processSaleVoid( $_POST ), 'sales' );
	}

	public static function ajaxCustomerSave(): void {
		SyncEngine::handle_ajax_any( [ 'sb_process_sale', Capabilities::CREATE_SALES ], 'sb_customer_save', static fn (): array => self::processCustomerSave( $_POST ), 'sales' );
	}

	public static function ajaxCustomerDeactivate(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_customer_deactivate', static fn (): array => self::processCustomerDeactivate( $_POST ), 'sales' );
	}

	public static function ajaxCustomerMove(): void {
		SyncEngine::handle_ajax( 'sb_process_sale', 'sb_customer_move', static fn (): array => self::processCustomerMove( $_POST ), 'sales' );
	}
}

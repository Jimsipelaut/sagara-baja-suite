<?php
namespace SagaraBaja\Modules\Purchasing\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PoPrintService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PurchasingFrontend — halaman Pembelian front-end (Fase 2 + Fase 3
 * Dashboard Depan, pola E-Knowledge).
 *
 * Shortcode: [sb_purchasing]
 * Halaman otomatis: /pembelian/ (id tersimpan di option
 * 'sb_purchasing_page_id', dibuat idempoten via PageManager).
 *
 * Isi: daftar PO (filter status) + detail PO (baris barang, tanda terima,
 * riwayat pembayaran, sisa hutang). Aksi tulis memakai service yang sama
 * dengan back office:
 *   - penerimaan barang → GoodsReceiptService (cap sb_manage_purchasing),
 *   - pembayaran hutang → SupplierPaymentService (cap sb_manage_purchasing,
 *     nonce + kunci idempotensi sama seperti back office).
 *
 * Fase 3 menambahkan (semua dari halaman ini, tanpa wp-admin):
 *   - form BUAT + UBAH Purchase Order (PurchaseOrderService::createDraft /
 *     updateDraft) + setujui / batalkan PO,
 *   - master supplier (CRUD + nonaktifkan) memakai SupplierRepository.
 * Semua form tersimpan via AJAX tanpa reload (wp_ajax_sb_fe_* dengan nama
 * aksi yang sama seperti pasangan admin_post_sb_fe_*); tanpa JavaScript,
 * fallback admin-post tetap bekerja dan kembali ke /pembelian/.
 * Isi halaman adalah fragmen modul 'purchasing' untuk mesin sinkron.
 */
class PurchasingFrontend {

	public const PAGE_SLUG   = 'pembelian';
	public const PAGE_OPTION = 'sb_purchasing_page_id';
	public const PAGE_TITLE  = 'Pembelian';

	public static function register(): void {
		add_shortcode( 'sb_purchasing', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_goods_receipt',    [ self::class, 'handleGoodsReceipt' ] );
		add_action( 'admin_post_sb_fe_supplier_payment', [ self::class, 'handleRecordPayment' ] );
		add_action( 'wp_ajax_sb_fe_goods_receipt',       [ self::class, 'ajaxGoodsReceipt' ] );
		add_action( 'wp_ajax_sb_fe_supplier_payment',    [ self::class, 'ajaxRecordPayment' ] );
		// Fase 3: PO penuh + master supplier.
		add_action( 'admin_post_sb_fe_po_save',        [ self::class, 'handlePoSave' ] );
		add_action( 'wp_ajax_sb_fe_po_save',           [ self::class, 'ajaxPoSave' ] );
		add_action( 'admin_post_sb_fe_po_approve',     [ self::class, 'handlePoApprove' ] );
		add_action( 'wp_ajax_sb_fe_po_approve',        [ self::class, 'ajaxPoApprove' ] );
		add_action( 'admin_post_sb_fe_po_cancel',      [ self::class, 'handlePoCancel' ] );
		add_action( 'wp_ajax_sb_fe_po_cancel',         [ self::class, 'ajaxPoCancel' ] );
		add_action( 'admin_post_sb_fe_supplier_save',  [ self::class, 'handleSupplierSave' ] );
		add_action( 'wp_ajax_sb_fe_supplier_save',     [ self::class, 'ajaxSupplierSave' ] );
		add_action( 'admin_post_sb_fe_supplier_deactivate', [ self::class, 'handleSupplierDeactivate' ] );
		add_action( 'wp_ajax_sb_fe_supplier_deactivate',    [ self::class, 'ajaxSupplierDeactivate' ] );
		// 0.17.2: cetak PO (admin-post saja — membuka tab baru).
		add_action( 'admin_post_sb_fe_print_po', [ self::class, 'handlePrintPo' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_purchasing]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	private static function detail_url( int $po_id ): string {
		return add_query_arg( 'po_id', $po_id, self::page_url() );
	}

	// ── Layanan (boot sama dengan PurchasingAdmin) ───────────────────────────

	private static function po_service(): PurchaseOrderService {
		global $wpdb;
		return new PurchaseOrderService( $wpdb, new NumberingService( $wpdb ), new SupplierRepository( $wpdb ) );
	}

	private static function gr_service(): GoodsReceiptService {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		return new GoodsReceiptService( $wpdb, $numbering, new StockService( $wpdb ), self::po_service(), new JournalService( $wpdb, $numbering ) );
	}

	private static function payment_service(): SupplierPaymentService {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		return new SupplierPaymentService( $wpdb, $numbering, self::po_service(), new SupplierRepository( $wpdb ), new JournalService( $wpdb, $numbering ) );
	}

	private static function suppliers(): SupplierRepository {
		global $wpdb;
		return new SupplierRepository( $wpdb );
	}

	// ── Data ─────────────────────────────────────────────────────────────────

	/**
	 * Daftar PO terbaru (query sama dengan PurchasingAdmin).
	 *
	 * @return array<int, array>
	 */
	/**
	 * 0.17.61: lingkup Marketing di pembelian = buat PO saja
	 * (tanpa approve/terima/bayar). PO-nya hanya punya sendiri;
	 * approve hanya Ramdan/Owner (sb_approve_po), terima barang +
	 * bayar supplier pindah ke Owner.
	 */
	public static function is_marketing_scope(): bool {
		return current_user_can( Capabilities::MANAGE_PURCHASING )
			&& ! current_user_can( Capabilities::APPROVE_PO )
			&& ! current_user_can( Capabilities::RECEIVE_GOODS )
			&& ! current_user_can( Capabilities::PAY_SUPPLIER )
			&& ! current_user_can( 'manage_options' );
	}

	public static function can_view_po( array $po ): bool {
		if ( ! self::is_marketing_scope() ) {
			return true;
		}
		return (int) ( $po['created_by'] ?? 0 ) === get_current_user_id();
	}

	public static function list_pos( string $status_filter = '', string $grade = '' ): array {
		global $wpdb;
		$where = ''; // own-only marketing disaring server-side di PHP di bawah.
		$rows = (array) $wpdb->get_results(
			"SELECT id, doc_number, supplier_id, warehouse_id, po_date, expected_date, subtotal, discount_amount, tax_amount, grand_total, paid_amount, status, cancel_reason, notes, created_by, approved_by, updated_by, created_at, updated_at FROM {$wpdb->prefix}sb_purchase_orders{$where} ORDER BY po_date DESC, id DESC LIMIT 500",
			ARRAY_A
		);
		if ( self::is_marketing_scope() ) {
			$rows = array_values( array_filter( $rows, static fn( $po ) => self::can_view_po( (array) $po ) ) );
		}
		if ( $status_filter !== '' ) {
			$rows = array_values( array_filter( $rows, static fn( $po ) => (string) $po['status'] === $status_filter ) );
		}
		// 0.17.81: filter grade — PO yang memuat barang ketebalan tsb.
		$grade = ThicknessColorService::valid_grade( $wpdb, $grade );
		if ( $grade !== '' ) {
			$cond = $grade === 'none' ? 'p.thickness_mm IS NULL' : $wpdb->prepare( 'p.thickness_mm = %f', (float) $grade );
			$ids = array_map( 'intval', array_column( (array) $wpdb->get_results(
				"SELECT DISTINCT i.po_id FROM {$wpdb->prefix}sb_purchase_items i INNER JOIN {$wpdb->prefix}sb_products p ON p.id = i.product_id WHERE {$cond}", ARRAY_A ), 'po_id' ) );
			$rows = array_values( array_filter( $rows, static fn( $po ) => in_array( (int) $po['id'], $ids, true ) ) );
		}
		return array_slice( $rows, 0, 100 );
	}

	public static function status_label( string $status ): string {
		return [
			'draft'            => 'Draf (belum dikirim)',
			'disetujui'        => 'Disetujui',
			'diterima_sebagian' => 'Diterima Sebagian',
			'diterima'         => 'Diterima',
			'batal'            => 'Batal',
		][ $status ] ?? $status;
	}

	/** @return array<int, array> Gudang aktif untuk pilihan form PO. */
	private static function active_warehouses(): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			"SELECT id, code, name, address, is_active, created_at FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1 ORDER BY id ASC",
			ARRAY_A
		);
	}

	/** @return array<int, array> Satuan untuk pilihan baris PO. */
	private static function units(): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			"SELECT id, code, name, created_at FROM {$wpdb->prefix}sb_units ORDER BY code ASC",
			ARRAY_A
		);
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_purchasing' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat pembelian.' );
		}
		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'pembelian', 'purchasing', $params, self::render_fragment( $params ) );
	}

	/**
	 * Tab modul Pembelian (Fase 3.1): Daftar PO | Supplier — berpindah
	 * via fragmen AJAX, master supplier bukan lagi tombol terpisah.
	 */
	private static function render_tabs( string $active ): string {
		return AppShell::tabs(
			[
				[
					'key'    => 'po',
					'label'  => 'Daftar PO',
					'url'    => self::page_url(),
					'params' => [ 'view' => '', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ],
				],
				[
					'key'    => 'suppliers',
					'label'  => 'Supplier',
					'url'    => add_query_arg( 'view', 'suppliers', self::page_url() ),
					'params' => [ 'view' => 'suppliers', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ],
				],
			],
			$active
		);
	}

	/**
	 * Indeks tahap stepper PO (Fase 3.1, dikoreksi 0.17.1): Draft(0) →
	 * Disetujui(1) → Penerimaan Barang(2) → Pembayaran(3) → Selesai(4).
	 * Tahap semasa adalah pekerjaan berikutnya yang menunggu: PO
	 * disetujui menunggu penerimaan (2), diterima penuh dengan sisa
	 * hutang menunggu pembayaran (3). Bila PO sudah diterima PENUH dan
	 * hutang LUNAS, kembalikan 5 (= jumlah tahap): AppShell::stepper()
	 * menandai SEMUA tahap tercentang — tahap Selesai tidak pernah
	 * "semasa", ia selesai. Nilai 4 lama untuk keadaan ini adalah bug
	 * (Selesai hanya ter-highlight, tidak tercentang).
	 *
	 * @param array $po
	 * @param array $out Ringkasan hutang dari SupplierPaymentService::getOutstanding().
	 */
	public static function po_stage( array $po, array $out ): int {
		switch ( (string) ( $po['status'] ?? '' ) ) {
			case 'disetujui':
			case 'diterima_sebagian':
				return 2;
			case 'diterima':
				return (int) ( $out['outstanding'] ?? 0 ) <= 0 ? 5 : 3;
			default: // draft, batal, dan status tak dikenal mulai dari Draft.
				return 0;
		}
	}

	/**
	 * Konteks halaman saat ini dari query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_params(): array {
		$view = sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) );
		return [
			'view'          => in_array( $view, [ 'new', 'edit', 'suppliers' ], true ) ? $view : '',
			'po_id'         => (int) ( $_GET['po_id'] ?? 0 ),
			'status'        => sanitize_text_field( wp_unslash( $_GET['status'] ?? '' ) ),
			'grade'         => sanitize_text_field( wp_unslash( $_GET['grade'] ?? '' ) ),
			'supplier_edit' => (int) ( $_GET['supplier_edit'] ?? 0 ),
		];
	}

	/**
	 * Fragmen modul 'purchasing' untuk mesin sinkron (Fase 3).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_purchasing' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat pembelian.' );
		}
		$view  = (string) ( $params['view'] ?? '' );
		$po_id = (int) ( $params['po_id'] ?? 0 );
		if ( $view === 'suppliers' ) {
			return self::render_suppliers( (int) ( $params['supplier_edit'] ?? 0 ) );
		}
		if ( $view === 'new' ) {
			return self::render_po_form( null, null );
		}
		if ( $view === 'edit' && $po_id > 0 ) {
			$po = self::po_service()->find( $po_id );
			if ( $po && self::can_view_po( $po ) ) {
				return self::render_po_form( $po, self::po_service()->getItems( $po_id ) );
			}
		}
		if ( $po_id > 0 ) {
			return self::render_detail_inner( $po_id );
		}
		return self::render_list_inner( (string) ( $params['status'] ?? '' ), (string) ( $params['grade'] ?? '' ) );
	}

	private static function render_list(): string {
		$cp = self::current_params(); return self::wrap( self::render_list_inner( (string) ( $cp['status'] ?? '' ), (string) ( $cp['grade'] ?? '' ) ) );
	}

	private static function render_list_inner( string $status_filter, string $grade = '' ): string {
		$allowed_status = [ '', 'draft', 'disetujui', 'diterima_sebagian', 'diterima', 'batal' ];
		if ( ! in_array( $status_filter, $allowed_status, true ) ) {
			$status_filter = '';
		}
		global $wpdb; $grade = ThicknessColorService::valid_grade( $wpdb, $grade ); $pos = self::list_pos( $status_filter, $grade );
		$suppliers  = self::suppliers();
		// T11 (0.17.17): tombol Buat PO hanya pemegang cap PO.
		$can_manage = current_user_can( 'sb_manage_purchasing' );
		// SEDANG Tema 6 (0.17.34): angka harga beli hanya
		// sb_view_purchase_price (Gudang melihat qty/status saja).
		$can_price = current_user_can( Capabilities::VIEW_PURCHASE_PRICE );

		ob_start();
		echo AppShell::head( self::is_marketing_scope() ? 'PO Saya' : 'Pembelian', self::page_url() );
		echo self::render_tabs( 'po' );
		?>
		<?php if ( isset( $_GET['created'] ) ) : ?><div class="sb-notice sb-notice-success">Draf PO berhasil dibuat — periksa isinya, lalu minta persetujuan Owner sebelum barang dipesan.</div><?php endif; ?>
		<?php if ( $can_manage ) : ?>
			<p class="sb-actions" style="margin-bottom:14px;">
				<a class="sb-btn sb-btn-primary" href="<?php echo esc_url( add_query_arg( 'view', 'new', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'new', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ] ); ?>>+ Buat PO Baru</a>
			</p>
		<?php endif; ?>
		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<label>Status:
				<select name="status" onchange="this.form.submit()">
					<?php foreach ( [ '' => '— Semua —', 'draft' => 'Draf (belum dikirim)', 'disetujui' => 'Disetujui', 'diterima_sebagian' => 'Diterima Sebagian', 'diterima' => 'Diterima', 'batal' => 'Batal' ] as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php echo $status_filter === $value ? 'selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php global $wpdb; echo ThicknessColorService::grade_select_html( $wpdb, $grade ); ?>
		</form>
		<div class="sb-table-wrap">
			<table>
				<thead><tr>
					<th>No. PO</th><th>Tanggal</th><th>Supplier</th><th>Total</th><th>Dibayar</th><th>Sisa Hutang</th><th>Status PO</th><th>Status Bayar</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pos as $po ) : ?>
					<?php
					$supplier    = $suppliers->find( (int) $po['supplier_id'] );
					$outstanding = (int) $po['grand_total'] - (int) $po['paid_amount'];
					$pay_status  = $outstanding === 0 ? 'Lunas' : ( (int) $po['paid_amount'] > 0 ? 'Sebagian' : 'Belum Bayar' );
					?>
					<tr>
						<td><a href="<?php echo esc_url( self::detail_url( (int) $po['id'] ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'po_id' => (int) $po['id'], 'status' => '', 'supplier_edit' => 0 ] ); ?>><strong><?php echo esc_html( $po['doc_number'] ); ?></strong></a></td>
						<td><?php echo esc_html( $po['po_date'] ); ?></td>
						<td><?php echo esc_html( $supplier['name'] ?? ( 'ID#' . (int) $po['supplier_id'] ) ); ?></td>
						<td class="sb-num"><?php echo $can_price ? 'Rp ' . esc_html( number_format( (int) $po['grand_total'], 0, ',', '.' ) ) : '—'; ?></td>
						<td class="sb-num"><?php echo $can_price ? 'Rp ' . esc_html( number_format( (int) $po['paid_amount'], 0, ',', '.' ) ) : '—'; ?></td>
						<td class="sb-num"><?php echo $can_price ? '<strong>Rp ' . esc_html( number_format( $outstanding, 0, ',', '.' ) ) . '</strong>' : '—'; ?></td>
						<td><?php echo esc_html( self::status_label( (string) $po['status'] ) ); ?></td>
						<td><?php echo esc_html( $pay_status ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $pos ) : ?><tr><td colspan="8" style="padding:20px;text-align:center;color:#64748b;">Belum ada pesanan pembelian. Buat PO baru untuk memesan barang ke supplier.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_detail( int $po_id ): string {
		return self::wrap( self::render_detail_inner( $po_id ) );
	}

	private static function render_detail_inner( int $po_id ): string {
		$po_service = self::po_service();
		$po         = $po_service->find( $po_id );
		if ( ! $po || ! self::can_view_po( $po ) ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">PO tidak ditemukan. <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>';
		}

		$supplier  = self::suppliers()->find( (int) $po['supplier_id'] );
		$items     = $po_service->getItems( $po_id );
		$receipts  = $po_service->getReceipts( $po_id );
		$payments  = self::payment_service()->getPaymentsByPo( $po_id );
		$out       = self::payment_service()->getOutstanding( $po_id );
		// T11 (0.17.17): segregasi tugas — PO, terima barang, dan
		// bayar hutang cap terpisah; tombol hanya tampil untuk
		// pemegang cap tahap itu.
		$can_manage  = current_user_can( 'sb_manage_purchasing' );
		$can_price   = current_user_can( Capabilities::VIEW_PURCHASE_PRICE );
		$can_receive_cap = current_user_can( 'sb_receive_goods' );
		$can_pay_cap     = current_user_can( 'sb_pay_supplier' );
		$is_draft   = $po['status'] === 'draft';
		$can_receive = $can_receive_cap && in_array( $po['status'], [ 'disetujui', 'diterima_sebagian' ], true );
		// Nilai awal form = max_payable (batas barang diterima), bukan
		// sisa hutang penuh yang pasti ditolak server pada PO diterima
		// sebagian. Bila barang diterima sudah terbayar penuh
		// (max_payable 0) form tidak ditampilkan sama sekali.
		$can_pay     = $can_pay_cap
			&& in_array( $po['status'], [ 'disetujui', 'diterima_sebagian', 'diterima' ], true )
			&& count( $receipts ) > 0
			&& (int) $out['max_payable'] > 0;
		$pay_label = $out['status'] === 'lunas' ? 'Lunas' : ( $out['status'] === 'sebagian' ? 'Sebagian' : 'Belum Bayar' );

		ob_start();
		echo MoneyFormat::script();
		echo AppShell::head( 'Pembelian', self::page_url(), 'Detail ' . (string) $po['doc_number'] );
		?>
		<p class="sb-card-sub" style="margin-bottom:16px;">
			Supplier: <strong><?php echo esc_html( $supplier['name'] ?? ( 'ID#' . (int) $po['supplier_id'] ) ); ?></strong> ·
			Tanggal: <?php echo esc_html( $po['po_date'] ); ?> · Status: <strong><?php echo esc_html( self::status_label( (string) $po['status'] ) ); ?></strong>
			<?php if ( $can_price ) : ?>· <a href="<?php echo esc_url( admin_url( 'admin-post.php?action=sb_fe_print_po&id=' . $po_id . '&_wpnonce=' . wp_create_nonce( 'sb_print_po_' . $po_id ) ) ); ?>" target="_blank">Cetak PO</a><?php endif; ?>
		</p>
		<?php if ( isset( $_GET['paid'] ) ) : ?><div class="sb-notice sb-notice-success">Pembayaran hutang berhasil dicatat.</div><?php endif; ?>
		<?php if ( isset( $_GET['received'] ) ) : ?><div class="sb-notice sb-notice-success">Penerimaan barang berhasil dicatat.</div><?php endif; ?>
		<?php if ( isset( $_GET['updated'] ) ) : ?><div class="sb-notice sb-notice-success">Draf PO berhasil diubah.</div><?php endif; ?>
		<?php if ( isset( $_GET['approved'] ) ) : ?><div class="sb-notice sb-notice-success">PO berhasil disetujui.</div><?php endif; ?>
		<?php if ( isset( $_GET['cancelled'] ) ) : ?><div class="sb-notice sb-notice-error">PO dibatalkan.</div><?php endif; ?>

		<?php
		// Stepper tahapan + satu aksi utama berikutnya (Fase 3.1): alur PO
		// dibaca dari atas ke bawah — tahap semasa ter-highlight, dan hanya
		// aksi lanjutan yang relevan yang tampil menonjol.
		if ( $po['status'] !== 'batal' ) {
			echo AppShell::stepper( [ 'Draft', 'Disetujui', 'Penerimaan Barang', 'Pembayaran', 'Selesai' ], self::po_stage( $po, $out ) );
			// Formulir batal dipakai draft DAN PO disetujui yang belum
			// ada penerimaan (T9, 0.17.16 — dulu tombolnya hanya tampil
			// di draft, padahal service mengizinkan batal dari
			// 'disetujui'; PO disetujui yang bermasalah terjebak).
			$cancel_form = '';
			if ( $can_manage && ( $is_draft || ( $po['status'] === 'disetujui' && count( $receipts ) === 0 ) ) ) {
				ob_start();
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Batalkan PO ini?" style="display:flex;gap:8px;">
					<input type="hidden" name="action" value="sb_fe_po_cancel">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_po_cancel' ) ); ?>">
					<input type="hidden" name="po_id" value="<?php echo esc_attr( $po_id ); ?>">
					<input type="text" name="reason" placeholder="Alasan batal" required>
					<button type="submit" class="sb-btn sb-btn-danger">Batalkan</button>
				</form>
				<?php
				$cancel_form = (string) ob_get_clean();
			}
			if ( $is_draft && ( $can_manage || current_user_can( Capabilities::APPROVE_PO ) ) ) {
				ob_start();
				?>
				<?php if ( current_user_can( Capabilities::APPROVE_PO ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form>
					<input type="hidden" name="action" value="sb_fe_po_approve">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_po_approve' ) ); ?>">
					<input type="hidden" name="po_id" value="<?php echo esc_attr( $po_id ); ?>">
					<button type="submit" class="sb-btn sb-btn-primary">Setujui PO</button>
				</form>
				<?php else : ?>
				<p style="margin:0;font-size:14px;">Menunggu persetujuan Ramdan (Owner).</p>
				<?php endif; ?>
				<?php
				$primary = (string) ob_get_clean();
				ob_start();
				?>
				<a class="sb-btn sb-btn-secondary" href="<?php echo esc_url( add_query_arg( [ 'view' => 'edit', 'po_id' => $po_id ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'edit', 'po_id' => $po_id, 'status' => '', 'supplier_edit' => 0 ] ); ?>>Ubah PO</a>
				<?php echo $cancel_form; ?>
				<?php
				$secondary = (string) ob_get_clean();
				echo AppShell::next_action( current_user_can( Capabilities::APPROVE_PO ) ? 'Setujui PO ini, atau ubah dulu bila ada yang keliru' : 'PO menunggu persetujuan Ramdan (Owner)', $primary, $secondary );
			} elseif ( $can_receive ) {
				$primary = '<a class="sb-btn sb-btn-primary" href="#sb-po-receive">' . ( $po['status'] === 'diterima_sebagian' ? 'Terima Lanjutan' : 'Terima Barang' ) . '</a>';
				$secondary = ( $can_pay ? '<a class="sb-btn sb-btn-secondary" href="#sb-po-pay">Catat Pembayaran</a>' : '' ) . $cancel_form;
				echo AppShell::next_action(
					$po['status'] === 'diterima_sebagian' ? 'Terima sisa barang, atau catat pembayaran untuk yang sudah diterima' : 'Terima barang dari supplier lewat formulir penerimaan di bawah',
					$primary,
					$secondary
				);
			} elseif ( $can_pay ) {
				echo AppShell::next_action(
					'Catat pembayaran hutang ke supplier — bisa dibayar sekarang Rp ' . number_format( (int) $out['max_payable'], 0, ',', '.' ) . ( (int) $out['max_payable'] < (int) $out['outstanding'] ? ' (sisa hutang Rp ' . number_format( (int) $out['outstanding'], 0, ',', '.' ) . ', sisanya menunggu barang diterima)' : '' ),
					'<a class="sb-btn sb-btn-primary" href="#sb-po-pay">Catat Pembayaran</a>'
				);
			} elseif ( self::po_stage( $po, $out ) === 5 ) {
				// PO selesai (diterima penuh + lunas): tidak ada lagi aksi
				// berikutnya — tampilkan pemberitahuan selesai (0.17.1).
				echo '<div class="sb-notice sb-notice-success"><strong>PO selesai — barang diterima penuh dan hutang sudah lunas.</strong></div>';
			}
		}
		?>

		<div class="sb-card sb-section" style="font-size:14px;">
			<p style="margin:0 0 6px;">Total PO: <?php echo $can_price ? '<strong>Rp ' . esc_html( number_format( (int) $out['grand_total'], 0, ',', '.' ) ) . '</strong>' : '—'; ?></p>
			<p style="margin:0 0 6px;">Sudah Dibayar: <?php echo $can_price ? 'Rp ' . esc_html( number_format( (int) $out['paid_amount'], 0, ',', '.' ) ) : '—'; ?></p>
			<p style="margin:0;">Sisa Hutang: <?php echo $can_price ? '<strong>Rp ' . esc_html( number_format( (int) $out['outstanding'], 0, ',', '.' ) ) . '</strong>' : '—'; ?> · Status Bayar: <?php echo esc_html( $pay_label ); ?></p>
			<?php if ( $po['status'] === 'batal' && ! empty( $po['cancel_reason'] ) ) : ?><p style="margin:6px 0 0;">Alasan Batal: <?php echo esc_html( $po['cancel_reason'] ); ?></p><?php endif; ?>
		</div>

		<h3>Baris Barang</h3>
		<div class="sb-table-wrap sb-section">
			<table>
				<thead><tr><th>Produk</th><th>Qty Dipesan</th><th>Qty Diterima</th><th>Harga Satuan</th><th>Total Baris</th></tr></thead>
				<tbody>
				<?php foreach ( $items as $item ) : ?>
					<tr>
						<td><?php echo esc_html( ( $item['product_sku'] ?? '' ) . ' — ' . ( $item['product_name'] ?? ( 'ID#' . (int) $item['product_id'] ) ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::qty( (float) $item['qty_ordered'] ) . ' ' . ( $item['unit_name'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::qty( (float) $item['qty_received'] ) ); ?></td>
						<td class="sb-num"><?php echo $can_price ? 'Rp ' . esc_html( number_format( (int) $item['unit_cost'], 0, ',', '.' ) ) : '—'; ?></td>
						<td class="sb-num"><?php echo $can_price ? 'Rp ' . esc_html( number_format( (int) $item['line_total'], 0, ',', '.' ) ) : '—'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php if ( $can_receive ) : ?>
			<h3 id="sb-po-receive">Penerimaan Barang</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section">
				<input type="hidden" name="action" value="sb_fe_goods_receipt">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_goods_receipt' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="po_id" value="<?php echo esc_attr( $po_id ); ?>">
				<table style="margin-bottom:12px;">
					<thead><tr><th>Produk</th><th>Sisa Belum Diterima</th><th>Qty Diterima Sekarang</th></tr></thead>
					<tbody>
					<?php foreach ( $items as $item ) : ?>
						<?php $remaining = (float) $item['qty_ordered'] - (float) $item['qty_received']; ?>
						<tr>
							<td><?php echo esc_html( ( $item['product_sku'] ?? '' ) . ' — ' . ( $item['product_name'] ?? ( 'ID#' . (int) $item['product_id'] ) ) ); ?></td>
							<td><?php echo esc_html( rtrim( rtrim( number_format( $remaining, 2, ',', '.' ), '0' ), ',' ) ); ?></td>
							<td><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="qty[<?php echo esc_attr( (int) $item['id'] ); ?>]" value="0" style="width:130px;"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<label style="font-size:13px;">Catatan<br><input type="text" name="notes" style="width:100%;margin-bottom:12px;"></label>
				<button type="submit" class="sb-btn">Catat Penerimaan</button>
			</form>
		<?php endif; ?>

		<h3>Tanda Terima</h3>
		<div class="sb-card sb-section" style="padding-top:6px;padding-bottom:6px;">
			<?php if ( ! $receipts ) : ?>
				<p style="font-size:14px;color:#64748b;">Barang belum diterima. Saat barang datang, catat penerimaannya di formulir di bawah.</p>
			<?php else : ?>
				<?php foreach ( $receipts as $r ) : ?>
					<?php
					$r_items = self::gr_service()->getReceiptItems( (int) $r['id'] );
					$lines   = [];
					foreach ( $r_items as $ri ) {
						$lines[] = ( $ri['product_sku'] ?? '' ) . ' — ' . ( $ri['product_name'] ?? ( 'ID#' . (int) $ri['product_id'] ) ) . ': ' . MoneyFormat::qty( (float) $ri['qty_received'] );
					}
					?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( $r['receipt_number'] ); ?></strong> — <?php echo esc_html( $r['receipt_date'] ); ?><br><span style="color:#64748b;"><?php echo esc_html( implode( '; ', $lines ) ); ?></span></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<h3>Riwayat Pembayaran Hutang</h3>
		<div class="sb-card sb-section" style="padding-top:6px;padding-bottom:6px;">
			<?php if ( ! $payments ) : ?>
				<p style="font-size:14px;color:#64748b;">Belum ada pembayaran ke supplier untuk PO ini.</p>
			<?php else : ?>
				<?php foreach ( $payments as $pay ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( $pay['payment_number'] ); ?></strong> — <?php echo esc_html( $pay['payment_date'] ); ?> · <?php echo esc_html( $pay['method'] === 'transfer' ? 'Transfer' : 'Tunai' ); ?> <?php echo $can_price ? '· Rp ' . esc_html( number_format( (int) $pay['amount'], 0, ',', '.' ) ) : ''; ?><?php echo ! empty( $pay['reference'] ) ? ' · Ref: ' . esc_html( $pay['reference'] ) : ''; ?></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<?php if ( $can_pay ) : ?>
			<h3 id="sb-po-pay">Catat Pembayaran Hutang</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card" style="max-width:560px;">
				<input type="hidden" name="action" value="sb_fe_supplier_payment">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_supplier_payment' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="po_id" value="<?php echo esc_attr( $po_id ); ?>">
				<label style="font-size:13px;display:block;margin-bottom:10px;">Jumlah Bayar (Rp) — sisa hutang Rp <?php echo esc_html( number_format( (int) $out['outstanding'], 0, ',', '.' ) ); ?><?php if ( (int) $out['max_payable'] < (int) $out['outstanding'] ) : ?>, yang bisa dibayar sekarang maks. Rp <?php echo esc_html( number_format( (int) $out['max_payable'], 0, ',', '.' ) ); ?> (nilai barang yang sudah diterima dan belum dibayar; sisanya dibayar setelah barang diterima)<?php endif; ?><br>
					<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) $out['max_payable'] ) ); ?>" required style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Metode<br>
					<select name="method" style="width:100%;"><option value="tunai">Tunai</option><option value="transfer">Transfer</option></select></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Tanggal Bayar<br>
					<input type="date" name="payment_date" value="<?php echo esc_attr( SbTime::today() ); ?>" required style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Referensi (no. bukti transfer / kuitansi)<br>
					<input type="text" name="reference" style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:12px;">Catatan<br>
					<input type="text" name="notes" style="width:100%;"></label>
				<button type="submit" class="sb-btn">Simpan Pembayaran</button>
			</form>
		<?php elseif ( $out['outstanding'] <= 0 ) : ?>
			<div class="sb-notice sb-notice-success"><strong><?php echo $po['status'] === 'diterima' ? 'PO selesai — barang diterima penuh dan hutang sudah lunas.' : 'PO ini sudah lunas.'; ?></strong></div>
		<?php elseif ( ! $can_pay_cap ) : ?>
			<p style="font-size:14px;color:#64748b;">Anda hanya bisa melihat — pencatatan pembayaran hutang supplier adalah tugas Keuangan.</p>
		<?php elseif ( ! $receipts ) : ?>
			<p style="font-size:14px;color:#64748b;">Pembayaran baru bisa dicatat setelah ada penerimaan barang.</p>
		<?php elseif ( (int) $out['outstanding'] > 0 ) : ?>
			<p style="font-size:14px;color:#64748b;">Nilai barang yang sudah diterima sudah terbayar penuh — sisa hutang<?php echo $can_price ? ' Rp ' . esc_html( number_format( (int) $out['outstanding'], 0, ',', '.' ) ) : ''; ?> baru bisa dibayar setelah sisa barang diterima.</p>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	// ── Form PO (buat / ubah) ────────────────────────────────────────────────

	/**
	 * Form PO. $po null = buat baru; $items baris yang sudah ada (mode ubah).
	 *
	 * @param array|null $po
	 * @param array|null $items
	 */
	private static function render_po_form( ?array $po, ?array $items ): string {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Anda tidak memiliki hak kelola pembelian untuk membuat/mengubah PO. <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>';
		}
		$is_edit   = $po !== null;
		if ( $is_edit && $po['status'] !== 'draft' ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Hanya draft PO yang bisa diubah. <a href="' . esc_url( self::detail_url( (int) $po['id'] ) ) . '">Kembali ke detail</a></div>';
		}
		$suppliers  = array_filter( self::suppliers()->list( '', 200 ), static fn( $s ) => (int) ( $s['is_active'] ?? 1 ) === 1 || ( $po && (int) $s['id'] === (int) $po['supplier_id'] ) );
		$warehouses = self::active_warehouses();
		$products   = ( new ProductRepository() )->all();
		$units      = self::units();
		$rows       = $items ?: [ null ];

		ob_start();
		echo MoneyFormat::script();
		echo AppShell::head( 'Pembelian', self::page_url(), $is_edit ? 'Ubah PO ' . (string) $po['doc_number'] : 'Buat PO Baru' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card">
			<input type="hidden" name="action" value="sb_fe_po_save">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_po_save' ) ); ?>">
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<input type="hidden" name="po_id" value="<?php echo esc_attr( $is_edit ? (int) $po['id'] : 0 ); ?>">
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-bottom:14px;">
				<label style="font-size:13px;">Supplier<br>
					<select name="supplier_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="">— Pilih supplier —</option>
						<?php foreach ( $suppliers as $s ) : ?>
							<option value="<?php echo esc_attr( (int) $s['id'] ); ?>" <?php echo $po && (int) $po['supplier_id'] === (int) $s['id'] ? 'selected' : ''; ?>><?php echo esc_html( $s['name'] ); ?></option>
						<?php endforeach; ?>
					</select></label>
				<label style="font-size:13px;">Gudang Tujuan<br>
					<select name="warehouse_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
						<option value="">— Pilih gudang —</option>
						<?php foreach ( $warehouses as $w ) : ?>
							<option value="<?php echo esc_attr( (int) $w['id'] ); ?>" <?php echo $po && (int) $po['warehouse_id'] === (int) $w['id'] ? 'selected' : ''; ?>><?php echo esc_html( $w['name'] ); ?></option>
						<?php endforeach; ?>
					</select></label>
				<label style="font-size:13px;">Tanggal PO<br>
					<input type="date" name="po_date" value="<?php echo esc_attr( $po['po_date'] ?? SbTime::today() ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Perkiraan Datang<br>
					<input type="date" name="expected_date" value="<?php echo esc_attr( (string) ( $po['expected_date'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			</div>
			<h3 style="margin:0 0 10px;font-size:16px;">Baris Barang</h3>
			<div style="overflow-x:auto;margin-bottom:12px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="text-align:left;"><th style="padding:8px;">Produk</th><th style="padding:8px;">Satuan</th><th style="padding:8px;">Qty</th><th style="padding:8px;">Harga Beli (Rp)</th><th style="padding:8px;">Diskon Baris (Rp)</th><th style="padding:8px;"></th></tr></thead>
				<tbody id="sb-po-items">
				<?php foreach ( $rows as $i => $item ) : ?>
					<tr>
						<td style="padding:6px;"><select name="items[<?php echo (int) $i; ?>][product_id]" required style="min-width:200px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
							<option value="">— Pilih produk —</option>
							<?php foreach ( $products as $p ) : ?>
								<option value="<?php echo esc_attr( (int) $p['id'] ); ?>" <?php echo $item && (int) $item['product_id'] === (int) $p['id'] ? 'selected' : ''; ?>><?php echo esc_html( ( $p['sku'] ?? '' ) . ' — ' . ( $p['name'] ?? '' ) ); ?></option>
							<?php endforeach; ?>
						</select></td>
						<td style="padding:6px;"><select name="items[<?php echo (int) $i; ?>][unit_id]" required style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $units as $u ) : ?>
								<option value="<?php echo esc_attr( (int) $u['id'] ); ?>" <?php echo $item && (int) $item['unit_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?php echo esc_html( $u['code'] ); ?></option>
							<?php endforeach; ?>
						</select></td>
						<td style="padding:6px;"><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="items[<?php echo (int) $i; ?>][qty_ordered]" value="<?php echo esc_attr( $item ? MoneyFormat::qty( (float) $item['qty_ordered'] ) : '' ); ?>" required style="width:90px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
						<td style="padding:6px;"><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="items[<?php echo (int) $i; ?>][unit_cost]" value="<?php echo esc_attr( $item ? MoneyFormat::rupiah( (int) $item['unit_cost'] ) : '' ); ?>" required style="width:130px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
						<td style="padding:6px;"><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="items[<?php echo (int) $i; ?>][discount_amount]" value="<?php echo esc_attr( $item ? MoneyFormat::rupiah( (int) $item['discount_amount'] ) : '' ); ?>" style="width:120px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
						<td style="padding:6px;"><button type="button" data-sb-remove-item style="background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:6px;padding:7px 10px;cursor:pointer;">✕</button></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p style="margin:0 0 14px;"><button type="button" data-sb-add-item="#sb-po-items" style="background:#f1f5f9;border:1px solid #cbd5e1;border-radius:8px;padding:9px 14px;cursor:pointer;font-weight:600;">+ Tambah Baris</button></p>
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:14px;">
				<label style="font-size:13px;">Diskon Total (Rp)<br>
					<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="discount_amount" value="<?php echo esc_attr( $po ? MoneyFormat::rupiah( (int) $po['discount_amount'] ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;">Catatan / Syarat<br>
					<input type="text" name="notes" value="<?php echo esc_attr( (string) ( $po['notes'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
			</div>
			<button type="submit" class="sb-btn sb-btn-primary"><?php echo $is_edit ? 'Simpan Perubahan PO' : 'Simpan Draf PO'; ?></button>
			<?php if ( $is_edit ) : ?>
				<a href="<?php echo esc_url( self::detail_url( (int) $po['id'] ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'po_id' => (int) $po['id'], 'status' => '', 'supplier_edit' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal</a>
			<?php else : ?>
				<a href="<?php echo esc_url( self::page_url() ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => '', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal</a>
			<?php endif; ?>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	// ── Master supplier ──────────────────────────────────────────────────────

	private static function render_suppliers( int $edit_id ): string {
		$can_manage = current_user_can( 'sb_manage_purchasing' );
		$repo       = self::suppliers();
		$rows       = $repo->list( '', 200 );
		$editing    = $edit_id > 0 ? $repo->find( $edit_id ) : null;

		ob_start();
		echo AppShell::head( 'Pembelian', self::page_url(), 'Supplier' );
		echo self::render_tabs( 'suppliers' );
		?>
		<?php if ( $can_manage ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:640px;">
				<input type="hidden" name="action" value="sb_fe_supplier_save">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_supplier_save' ) ); ?>">
				<input type="hidden" name="supplier_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">
				<h3 style="margin:0 0 12px;font-size:16px;"><?php echo $editing ? 'Ubah Supplier' : 'Tambah Supplier'; ?></h3>
				<div style="display:grid;gap:10px;">
					<label style="font-size:13px;">Kode<br><input type="text" name="code" value="<?php echo esc_attr( (string) ( $editing['code'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Nama<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Telepon<br><input type="text" name="phone" value="<?php echo esc_attr( (string) ( $editing['phone'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Alamat<br><textarea name="address" rows="2" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><?php echo esc_textarea( (string) ( $editing['address'] ?? '' ) ); ?></textarea></label>
					<label style="font-size:13px;">Catatan<br><input type="text" name="notes" value="<?php echo esc_attr( (string) ( $editing['notes'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				</div>
				<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Simpan Supplier</button>
				<?php if ( $editing ) : ?><a href="<?php echo esc_url( add_query_arg( 'view', 'suppliers', self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'suppliers', 'po_id' => 0, 'status' => '', 'supplier_edit' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal ubah</a><?php endif; ?></p>
			</form>
		<?php endif; ?>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>Kode</th><th>Nama</th><th>Telepon</th><th>Alamat</th><th>Status</th><?php if ( $can_manage ) : ?><th>Aksi</th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $rows as $s ) : ?>
					<tr>
						<td><?php echo esc_html( $s['code'] ); ?></td>
						<td><?php echo esc_html( $s['name'] ); ?></td>
						<td><?php echo esc_html( (string) ( $s['phone'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $s['address'] ?? '' ) ); ?></td>
						<td><?php echo (int) ( $s['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif'; ?></td>
						<?php if ( $can_manage ) : ?>
							<td style="white-space:nowrap;">
								<a href="<?php echo esc_url( add_query_arg( [ 'view' => 'suppliers', 'supplier_edit' => (int) $s['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'suppliers', 'po_id' => 0, 'status' => '', 'supplier_edit' => (int) $s['id'] ] ); ?>>Ubah</a>
								<?php if ( (int) ( $s['is_active'] ?? 1 ) === 1 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Nonaktifkan supplier ini?" style="display:inline;margin-left:8px;">
										<input type="hidden" name="action" value="sb_fe_supplier_deactivate">
										<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_supplier_deactivate' ) ); ?>">
										<input type="hidden" name="supplier_id" value="<?php echo esc_attr( (int) $s['id'] ); ?>">
										<button type="submit" style="background:none;border:none;color:#dc2626;cursor:pointer;padding:0;font-size:14px;">Nonaktifkan</button>
									</form>
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada supplier. Tambahkan supplier dulu sebelum membuat PO.</td></tr><?php endif; ?>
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
			<div style="font-size:40px;margin-bottom:12px;">🚚</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Pembelian — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat PO, mencatat penerimaan barang, dan membayar hutang supplier.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── Proses (dipakai jalur admin-post & AJAX) ─────────────────────────────

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processGoodsReceipt( array $post ): array {
		$po_id = (int) ( $post['po_id'] ?? 0 );
		$items = [];
		foreach ( (array) ( $post['qty'] ?? [] ) as $po_item_id => $qty ) {
			$qty = MoneyFormat::parse_post_decimal( $qty );
			if ( $qty > 0 ) {
				$items[] = [ 'po_item_id' => (int) $po_item_id, 'qty_received' => $qty ];
			}
		}
		self::gr_service()->receive( $po_id, $items, get_current_user_id(), sanitize_text_field( $post['notes'] ?? '' ) ?: null, sanitize_text_field( $post['idempotency_key'] ?? '' ) ?: null );
		return [ 'message' => 'Penerimaan barang berhasil dicatat.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processRecordPayment( array $post ): array {
		$po_id = (int) ( $post['po_id'] ?? 0 );
		self::payment_service()->recordPayment( $po_id, [
			'amount'          => MoneyFormat::parse_post_money( $post['amount'] ?? 0 ),
			'method'          => sanitize_text_field( $post['method'] ?? 'tunai' ),
			'payment_date'    => sanitize_text_field( $post['payment_date'] ?? '' ),
			'reference'       => sanitize_text_field( $post['reference'] ?? '' ),
			'notes'           => sanitize_textarea_field( $post['notes'] ?? '' ),
			'idempotency_key' => sanitize_text_field( $post['idempotency_key'] ?? '' ),
			'created_by'      => get_current_user_id(),
		] );
		// Audit log sudah dicatat di dalam SupplierPaymentService — tidak diulang di sini.
		return [ 'message' => 'Pembayaran hutang berhasil dicatat.' ];
	}

	/**
	 * Bangun data PO dari kiriman form (buat/ubah).
	 *
	 * @param array<string,mixed> $post
	 * @return array<string,mixed>
	 */
	public static function po_data_from_post( array $post ): array {
		$items = [];
		foreach ( (array) ( $post['items'] ?? [] ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['product_id'] ) ) {
				continue;
			}
			$items[] = [
				'product_id'      => (int) $row['product_id'],
				'unit_id'         => (int) ( $row['unit_id'] ?? 0 ),
				'qty_ordered'     => MoneyFormat::parse_post_decimal( $row['qty_ordered'] ?? 0 ),
				'unit_cost'       => MoneyFormat::parse_post_money( $row['unit_cost'] ?? 0 ),
				'discount_amount' => MoneyFormat::parse_post_money( $row['discount_amount'] ?? 0 ),
			];
		}
		return [
			'supplier_id'     => (int) ( $post['supplier_id'] ?? 0 ),
			'warehouse_id'    => (int) ( $post['warehouse_id'] ?? 0 ),
			'po_date'         => sanitize_text_field( $post['po_date'] ?? '' ),
			'expected_date'   => sanitize_text_field( $post['expected_date'] ?? '' ) ?: null,
			'discount_amount' => MoneyFormat::parse_post_money( $post['discount_amount'] ?? 0 ),
			'notes'           => sanitize_textarea_field( $post['notes'] ?? '' ) ?: null,
			'items'           => $items,
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processPoSave( array $post ): array {
		$po_id = (int) ( $post['po_id'] ?? 0 );
		$data  = self::po_data_from_post( $post );
		if ( $po_id > 0 ) {
			$existing = self::po_service()->find( $po_id );
			if ( ! $existing || ! self::can_view_po( $existing ) ) {
				throw new \RuntimeException( 'PO tidak ditemukan.' );
			}
			// T-04 (0.17.24): pengedit terakhir dicatat untuk
			// segregasi persetujuan PO.
			$data['updated_by'] = get_current_user_id();
			self::po_service()->updateDraft( $po_id, $data );
			return [
				'message'     => 'Draf PO berhasil diubah.',
				'frag_params' => [ 'view' => '', 'po_id' => $po_id ],
			];
		}
		// 0.17.3: pembuat dicatat (kolom created_by, Migration_021).
		$data['created_by'] = get_current_user_id();
		$data['idempotency_key'] = sanitize_text_field( $post['idempotency_key'] ?? '' ) ?: null;
		$new_id = self::po_service()->createDraft( $data );
		return [
			'message'     => 'Draf PO berhasil dibuat — periksa isinya, lalu minta persetujuan Owner sebelum barang dipesan.',
			'frag_params' => [ 'view' => '', 'po_id' => $new_id ],
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processPoApprove( array $post ): array {
		if ( ! current_user_can( Capabilities::APPROVE_PO ) && ! current_user_can( 'manage_options' ) ) {
			throw new \RuntimeException( 'Hanya Ramdan (Owner) atau kasir (approve sementara) yang bisa menyetujui PO.' );
		}
		// 0.17.62: approve kasir = sementara (Ramdan tidak di
		// tempat), tercatat audit; pembuat/pengedit terakhir tetap
		// tidak bisa approve sendiri (segregasi di service).
		$temporary = ! current_user_can( Capabilities::MANAGE_SETTINGS ) && ! current_user_can( 'manage_options' );
		self::po_service()->approve( (int) ( $post['po_id'] ?? 0 ), get_current_user_id(), $temporary );
		return [ 'message' => $temporary ? 'PO disetujui sementara oleh kasir.' : 'PO berhasil disetujui.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processPoCancel( array $post ): array {
		$existing = self::po_service()->find( (int) ( $post['po_id'] ?? 0 ) );
		if ( ! $existing || ! self::can_view_po( $existing ) ) {
			throw new \RuntimeException( 'PO tidak ditemukan.' );
		}
		self::po_service()->cancel( (int) ( $post['po_id'] ?? 0 ), sanitize_text_field( $post['reason'] ?? '' ) );
		return [ 'message' => 'PO dibatalkan.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processSupplierSave( array $post ): array {
		$supplier_id = (int) ( $post['supplier_id'] ?? 0 );
		$data = [
			'code'    => sanitize_text_field( $post['code'] ?? '' ),
			'name'    => sanitize_text_field( $post['name'] ?? '' ),
			'phone'   => sanitize_text_field( $post['phone'] ?? '' ),
			'address' => sanitize_textarea_field( $post['address'] ?? '' ),
			'notes'   => sanitize_textarea_field( $post['notes'] ?? '' ),
		];
		$repo = self::suppliers();
		if ( $supplier_id > 0 ) {
			$repo->update( $supplier_id, $data );
			$message = 'Supplier berhasil diubah.';
		} else {
			$repo->create( $data );
			$message = 'Supplier baru berhasil ditambahkan.';
		}
		return [ 'message' => $message, 'frag_params' => [ 'view' => 'suppliers', 'supplier_edit' => 0 ] ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processSupplierDeactivate( array $post ): array {
		self::suppliers()->deactivate( (int) ( $post['supplier_id'] ?? 0 ) );
		return [ 'message' => 'Supplier dinonaktifkan.' ];
	}

	// ── Handler admin-post (front-end, fallback tanpa JavaScript) ────────────

	public static function handleGoodsReceipt(): void {
		if ( ! current_user_can( 'sb_receive_goods' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_goods_receipt' );
		$po_id = (int) ( $_POST['po_id'] ?? 0 );
		try {
			self::processGoodsReceipt( $_POST );
			wp_safe_redirect( self::detail_url( $po_id ) . '&received=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal mencatat penerimaan: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleRecordPayment(): void {
		if ( ! current_user_can( 'sb_pay_supplier' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_supplier_payment' );
		$po_id = (int) ( $_POST['po_id'] ?? 0 );
		try {
			self::processRecordPayment( $_POST );
			wp_safe_redirect( self::detail_url( $po_id ) . '&paid=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handlePoSave(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_po_save' );
		try {
			$result = self::processPoSave( $_POST );
			$po_id  = (int) ( $result['frag_params']['po_id'] ?? 0 );
			wp_safe_redirect( self::detail_url( $po_id ) . ( (int) ( $_POST['po_id'] ?? 0 ) > 0 ? '&updated=1' : '&created=1' ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handlePoApprove(): void {
		if ( ! current_user_can( Capabilities::APPROVE_PO ) && ! current_user_can( 'manage_options' ) ) wp_die( 'Akses ditolak. Hanya Ramdan (Owner) atau kasir (approve sementara) yang bisa menyetujui PO.' );
		check_admin_referer( 'sb_po_approve' );
		$po_id = (int) ( $_POST['po_id'] ?? 0 );
		try {
			self::processPoApprove( $_POST );
			wp_safe_redirect( self::detail_url( $po_id ) . '&approved=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handlePoCancel(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_po_cancel' );
		$po_id = (int) ( $_POST['po_id'] ?? 0 );
		try {
			self::processPoCancel( $_POST );
			wp_safe_redirect( self::detail_url( $po_id ) . '&cancelled=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSupplierSave(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_supplier_save' );
		try {
			self::processSupplierSave( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'suppliers', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleSupplierDeactivate(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_supplier_deactivate' );
		try {
			self::processSupplierDeactivate( $_POST );
			wp_safe_redirect( add_query_arg( 'view', 'suppliers', self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	/**
	 * Cetak PO (0.17.2) — membuka tab baru dengan HTML siap cetak.
	 * Pola yang sama dengan handlePrintInvoice di SalesFrontend.
	 */
	public static function handlePrintPo(): void {
		// SEDANG Tema 6: cetakan PO memuat harga beli — wajib
		// sb_view_purchase_price, bukan sekadar sb_view_purchasing.
		if ( ! current_user_can( Capabilities::VIEW_PURCHASE_PRICE ) ) wp_die( 'Akses ditolak.' );
		$po_id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_po_' . $po_id );

		$po = self::po_service()->find( $po_id );
		if ( ! $po || ! self::can_view_po( $po ) ) wp_die( 'PO tidak ditemukan.' );

		$items    = self::po_service()->getItems( $po_id );
		$supplier = self::suppliers()->find( (int) $po['supplier_id'] );
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();

		// 0.17.3: blok Marketing terisi dari data (penyetuju/pembuat
		// Marketing, lalu user sb_marketing yang ditunjuk; null = garis
		// kosong bila belum ada user Marketing sama sekali).
		$marketing_name = PoPrintService::marketingNameForPo( $po, $GLOBALS['wpdb'] );

		echo ( new PoPrintService() )->render( $po, $items, $supplier, $store, $marketing_name );
		exit;
	}

	// ── Handler AJAX (tanpa reload, Fase 3) ──────────────────────────────────

	public static function ajaxGoodsReceipt(): void {
		SyncEngine::handle_ajax( 'sb_receive_goods', 'sb_goods_receipt', static fn (): array => self::processGoodsReceipt( $_POST ), 'purchasing' );
	}

	public static function ajaxRecordPayment(): void {
		SyncEngine::handle_ajax( 'sb_pay_supplier', 'sb_supplier_payment', static fn (): array => self::processRecordPayment( $_POST ), 'purchasing' );
	}

	public static function ajaxPoSave(): void {
		SyncEngine::handle_ajax( 'sb_manage_purchasing', 'sb_po_save', static fn (): array => self::processPoSave( $_POST ), 'purchasing' );
	}

	public static function ajaxPoApprove(): void {
		SyncEngine::handle_ajax_any( [ Capabilities::APPROVE_PO, 'manage_options' ], 'sb_po_approve', static fn (): array => self::processPoApprove( $_POST ), 'purchasing' );
	}

	public static function ajaxPoCancel(): void {
		SyncEngine::handle_ajax( 'sb_manage_purchasing', 'sb_po_cancel', static fn (): array => self::processPoCancel( $_POST ), 'purchasing' );
	}

	public static function ajaxSupplierSave(): void {
		SyncEngine::handle_ajax( 'sb_manage_purchasing', 'sb_supplier_save', static fn (): array => self::processSupplierSave( $_POST ), 'purchasing' );
	}

	public static function ajaxSupplierDeactivate(): void {
		SyncEngine::handle_ajax( 'sb_manage_purchasing', 'sb_supplier_deactivate', static fn (): array => self::processSupplierDeactivate( $_POST ), 'purchasing' );
	}
}

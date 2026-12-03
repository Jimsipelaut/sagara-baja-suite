<?php
namespace SagaraBaja\Modules\Purchasing\Frontend;

use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Purchasing\Services\GoodsReceiptService;
use SagaraBaja\Modules\Purchasing\Services\PurchaseOrderService;
use SagaraBaja\Modules\Purchasing\Services\SupplierPaymentService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PurchasingFrontend — halaman Pembelian front-end (Fase 2 Dashboard
 * Depan, pola E-Knowledge).
 *
 * Shortcode: [sb_purchasing]
 * Halaman otomatis: /pembelian/ (id tersimpan di option
 * 'sb_purchasing_page_id', dibuat idempoten via PageManager).
 *
 * Cakupan sama dengan PurchasingAdmin: daftar PO (filter status) +
 * detail PO (baris barang, tanda terima, riwayat pembayaran, sisa
 * hutang). Aksi tulis memakai service yang sama dengan back office:
 *   - penerimaan barang → GoodsReceiptService (cap sb_manage_purchasing),
 *   - pembayaran hutang → SupplierPaymentService (cap sb_manage_purchasing,
 *     nonce + kunci idempotensi sama seperti back office).
 *
 * Handler berjalan lewat admin-post.php dengan action berawalan sb_fe_
 * dan redirect kembali ke /pembelian/ (BUKAN wp-admin).
 */
class PurchasingFrontend {

	public const PAGE_SLUG   = 'pembelian';
	public const PAGE_OPTION = 'sb_purchasing_page_id';
	public const PAGE_TITLE  = 'Pembelian — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_purchasing', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_goods_receipt',    [ self::class, 'handleGoodsReceipt' ] );
		add_action( 'admin_post_sb_fe_supplier_payment', [ self::class, 'handleRecordPayment' ] );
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
	public static function list_pos( string $status_filter = '' ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}sb_purchase_orders ORDER BY po_date DESC, id DESC LIMIT 100",
			ARRAY_A
		);
		if ( $status_filter !== '' ) {
			$rows = array_values( array_filter( $rows, static fn( $po ) => (string) $po['status'] === $status_filter ) );
		}
		return $rows;
	}

	public static function status_label( string $status ): string {
		return [
			'draft'            => 'Draft',
			'disetujui'        => 'Disetujui',
			'diterima_sebagian' => 'Diterima Sebagian',
			'diterima'         => 'Diterima',
			'batal'            => 'Batal',
		][ $status ] ?? $status;
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_purchasing' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat pembelian.' );
		}

		$po_id = (int) ( $_GET['po_id'] ?? 0 );
		return $po_id > 0 ? self::render_detail( $po_id ) : self::render_list();
	}

	private static function render_list(): string {
		$status_filter = sanitize_text_field( $_GET['status'] ?? '' );
		$allowed_status = [ '', 'draft', 'disetujui', 'diterima_sebagian', 'diterima', 'batal' ];
		if ( ! in_array( $status_filter, $allowed_status, true ) ) {
			$status_filter = '';
		}
		$pos       = self::list_pos( $status_filter );
		$suppliers = self::suppliers();

		ob_start();
		?>
		<h2 style="margin:0 0 16px;font-size:24px;">Pembelian — Daftar PO</h2>
		<form method="get" style="margin-bottom:14px;font-size:14px;">
			<label>Status:
				<select name="status" onchange="this.form.submit()" style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
					<?php foreach ( [ '' => '— Semua —', 'draft' => 'Draft', 'disetujui' => 'Disetujui', 'diterima_sebagian' => 'Diterima Sebagian', 'diterima' => 'Diterima', 'batal' => 'Batal' ] as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php echo $status_filter === $value ? 'selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</form>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;">
					<th style="padding:12px;">No. PO</th><th style="padding:12px;">Tanggal</th><th style="padding:12px;">Supplier</th><th style="padding:12px;">Total</th><th style="padding:12px;">Dibayar</th><th style="padding:12px;">Sisa Hutang</th><th style="padding:12px;">Status PO</th><th style="padding:12px;">Status Bayar</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $pos as $po ) : ?>
					<?php
					$supplier    = $suppliers->find( (int) $po['supplier_id'] );
					$outstanding = (int) $po['grand_total'] - (int) $po['paid_amount'];
					$pay_status  = $outstanding === 0 ? 'Lunas' : ( (int) $po['paid_amount'] > 0 ? 'Sebagian' : 'Belum Bayar' );
					?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><a href="<?php echo esc_url( self::detail_url( (int) $po['id'] ) ); ?>" style="color:#2563eb;font-weight:600;text-decoration:none;"><?php echo esc_html( $po['doc_number'] ); ?></a></td>
						<td style="padding:12px;"><?php echo esc_html( $po['po_date'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $supplier['name'] ?? ( 'ID#' . (int) $po['supplier_id'] ) ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $po['grand_total'], 0, ',', '.' ) ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $po['paid_amount'], 0, ',', '.' ) ); ?></td>
						<td style="padding:12px;"><strong>Rp <?php echo esc_html( number_format( $outstanding, 0, ',', '.' ) ); ?></strong></td>
						<td style="padding:12px;"><?php echo esc_html( self::status_label( (string) $po['status'] ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $pay_status ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $pos ) : ?><tr><td colspan="8" style="padding:20px;text-align:center;color:#64748b;">Belum ada PO.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	private static function render_detail( int $po_id ): string {
		$po_service = self::po_service();
		$po         = $po_service->find( $po_id );
		if ( ! $po ) {
			return self::wrap( '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">PO tidak ditemukan. <a href="' . esc_url( self::page_url() ) . '">Kembali ke daftar</a></div>' );
		}

		$supplier  = self::suppliers()->find( (int) $po['supplier_id'] );
		$items     = $po_service->getItems( $po_id );
		$receipts  = $po_service->getReceipts( $po_id );
		$payments  = self::payment_service()->getPaymentsByPo( $po_id );
		$out       = self::payment_service()->getOutstanding( $po_id );
		$can_manage = current_user_can( 'sb_manage_purchasing' );
		$can_receive = $can_manage && in_array( $po['status'], [ 'disetujui', 'diterima_sebagian' ], true );
		$can_pay     = $can_manage
			&& in_array( $po['status'], [ 'disetujui', 'diterima_sebagian', 'diterima' ], true )
			&& count( $receipts ) > 0
			&& $out['outstanding'] > 0;
		$pay_label = $out['status'] === 'lunas' ? 'Lunas' : ( $out['status'] === 'sebagian' ? 'Sebagian' : 'Belum Bayar' );

		ob_start();
		?>
		<?php echo MoneyFormat::script(); ?>
		<h2 style="margin:0 0 4px;font-size:24px;">Detail PO <?php echo esc_html( $po['doc_number'] ); ?></h2>
		<p style="margin:0 0 16px;color:#64748b;font-size:14px;">
			Supplier: <strong><?php echo esc_html( $supplier['name'] ?? ( 'ID#' . (int) $po['supplier_id'] ) ); ?></strong> ·
			Tanggal: <?php echo esc_html( $po['po_date'] ); ?> · Status: <strong><?php echo esc_html( self::status_label( (string) $po['status'] ) ); ?></strong> ·
			<a href="<?php echo esc_url( self::page_url() ); ?>">Semua PO</a>
		</p>
		<?php if ( isset( $_GET['paid'] ) ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Pembayaran hutang berhasil dicatat.</div><?php endif; ?>
		<?php if ( isset( $_GET['received'] ) ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Penerimaan barang berhasil dicatat.</div><?php endif; ?>

		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin-bottom:18px;font-size:14px;">
			<p style="margin:0 0 6px;">Total PO: <strong>Rp <?php echo esc_html( number_format( (int) $out['grand_total'], 0, ',', '.' ) ); ?></strong></p>
			<p style="margin:0 0 6px;">Sudah Dibayar: Rp <?php echo esc_html( number_format( (int) $out['paid_amount'], 0, ',', '.' ) ); ?></p>
			<p style="margin:0;">Sisa Hutang: <strong>Rp <?php echo esc_html( number_format( (int) $out['outstanding'], 0, ',', '.' ) ); ?></strong> · Status Bayar: <?php echo esc_html( $pay_label ); ?></p>
			<?php if ( $po['status'] === 'batal' && ! empty( $po['cancel_reason'] ) ) : ?><p style="margin:6px 0 0;">Alasan Batal: <?php echo esc_html( $po['cancel_reason'] ); ?></p><?php endif; ?>
		</div>

		<h3 style="margin:0 0 10px;">Baris Barang</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;margin-bottom:18px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;"><th style="padding:12px;">Produk</th><th style="padding:12px;">Qty Dipesan</th><th style="padding:12px;">Qty Diterima</th><th style="padding:12px;">Harga Satuan</th><th style="padding:12px;">Total Baris</th></tr></thead>
				<tbody>
				<?php foreach ( $items as $item ) : ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><?php echo esc_html( ( $item['product_sku'] ?? '' ) . ' — ' . ( $item['product_name'] ?? ( 'ID#' . (int) $item['product_id'] ) ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( (string) $item['qty_ordered'] . ' ' . ( $item['unit_name'] ?? '' ) ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( (string) $item['qty_received'] ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $item['unit_cost'], 0, ',', '.' ) ); ?></td>
						<td style="padding:12px;">Rp <?php echo esc_html( number_format( (int) $item['line_total'], 0, ',', '.' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php if ( $can_receive ) : ?>
			<h3 style="margin:0 0 10px;">Penerimaan Barang</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin-bottom:18px;">
				<input type="hidden" name="action" value="sb_fe_goods_receipt">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_goods_receipt' ) ); ?>">
				<input type="hidden" name="po_id" value="<?php echo esc_attr( $po_id ); ?>">
				<table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:12px;">
					<thead><tr style="text-align:left;"><th style="padding:8px;">Produk</th><th style="padding:8px;">Sisa Belum Diterima</th><th style="padding:8px;">Qty Diterima Sekarang</th></tr></thead>
					<tbody>
					<?php foreach ( $items as $item ) : ?>
						<?php $remaining = (float) $item['qty_ordered'] - (float) $item['qty_received']; ?>
						<tr style="border-top:1px solid #e2e8f0;">
							<td style="padding:8px;"><?php echo esc_html( ( $item['product_sku'] ?? '' ) . ' — ' . ( $item['product_name'] ?? ( 'ID#' . (int) $item['product_id'] ) ) ); ?></td>
							<td style="padding:8px;"><?php echo esc_html( rtrim( rtrim( number_format( $remaining, 2, ',', '.' ), '0' ), ',' ) ); ?></td>
							<td style="padding:8px;"><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="qty[<?php echo esc_attr( (int) $item['id'] ); ?>]" value="0" style="width:130px;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<label style="font-size:13px;">Catatan<br><input type="text" name="notes" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;margin-bottom:12px;"></label>
				<button type="submit" style="padding:11px 18px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Catat Penerimaan</button>
			</form>
		<?php endif; ?>

		<h3 style="margin:0 0 10px;">Tanda Terima</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;margin-bottom:18px;">
			<?php if ( ! $receipts ) : ?>
				<p style="font-size:14px;color:#64748b;">Belum ada penerimaan barang untuk PO ini.</p>
			<?php else : ?>
				<?php foreach ( $receipts as $r ) : ?>
					<?php
					$r_items = self::gr_service()->getReceiptItems( (int) $r['id'] );
					$lines   = [];
					foreach ( $r_items as $ri ) {
						$lines[] = ( $ri['product_sku'] ?? '' ) . ' — ' . ( $ri['product_name'] ?? ( 'ID#' . (int) $ri['product_id'] ) ) . ': ' . (string) $ri['qty_received'];
					}
					?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( $r['receipt_number'] ); ?></strong> — <?php echo esc_html( $r['receipt_date'] ); ?><br><span style="color:#64748b;"><?php echo esc_html( implode( '; ', $lines ) ); ?></span></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<h3 style="margin:0 0 10px;">Riwayat Pembayaran Hutang</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;margin-bottom:18px;">
			<?php if ( ! $payments ) : ?>
				<p style="font-size:14px;color:#64748b;">Belum ada pembayaran untuk PO ini.</p>
			<?php else : ?>
				<?php foreach ( $payments as $pay ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( $pay['payment_number'] ); ?></strong> — <?php echo esc_html( $pay['payment_date'] ); ?> · <?php echo esc_html( $pay['method'] === 'transfer' ? 'Transfer' : 'Tunai' ); ?> · Rp <?php echo esc_html( number_format( (int) $pay['amount'], 0, ',', '.' ) ); ?><?php echo ! empty( $pay['reference'] ) ? ' · Ref: ' . esc_html( $pay['reference'] ) : ''; ?></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<?php if ( $can_pay ) : ?>
			<h3 style="margin:0 0 10px;">Catat Pembayaran Hutang</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;max-width:560px;">
				<input type="hidden" name="action" value="sb_fe_supplier_payment">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_supplier_payment' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="po_id" value="<?php echo esc_attr( $po_id ); ?>">
				<label style="font-size:13px;display:block;margin-bottom:10px;">Jumlah Bayar (Rp) — sisa hutang Rp <?php echo esc_html( number_format( (int) $out['outstanding'], 0, ',', '.' ) ); ?><br>
					<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" value="<?php echo esc_attr( MoneyFormat::rupiah( (int) $out['outstanding'] ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Metode<br>
					<select name="method" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><option value="tunai">Tunai</option><option value="transfer">Transfer</option></select></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Tanggal Bayar<br>
					<input type="date" name="payment_date" value="<?php echo esc_attr( date( 'Y-m-d' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Referensi (no. bukti transfer / kuitansi)<br>
					<input type="text" name="reference" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<label style="font-size:13px;display:block;margin-bottom:12px;">Catatan<br>
					<input type="text" name="notes" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				<button type="submit" style="padding:11px 18px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Simpan Pembayaran</button>
			</form>
		<?php elseif ( $out['outstanding'] <= 0 ) : ?>
			<p style="font-size:14px;"><strong>PO ini sudah lunas.</strong></p>
		<?php elseif ( ! $can_manage ) : ?>
			<p style="font-size:14px;color:#64748b;">Anda hanya bisa melihat — pencatatan pembayaran butuh hak kelola pembelian.</p>
		<?php elseif ( ! $receipts ) : ?>
			<p style="font-size:14px;color:#64748b;">Pembayaran baru bisa dicatat setelah ada penerimaan barang.</p>
		<?php endif; ?>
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
			<div style="font-size:40px;margin-bottom:12px;">🚚</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Pembelian — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat PO, mencatat penerimaan barang, dan membayar hutang supplier.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Handler admin-post (front-end) ───────────────────────────────────────

	public static function handleGoodsReceipt(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_goods_receipt' );
		$po_id = (int) ( $_POST['po_id'] ?? 0 );
		$items = [];
		foreach ( (array) ( $_POST['qty'] ?? [] ) as $po_item_id => $qty ) {
			$qty = MoneyFormat::parse_post_decimal( $qty );
			if ( $qty > 0 ) {
				$items[] = [ 'po_item_id' => (int) $po_item_id, 'qty_received' => $qty ];
			}
		}
		try {
			self::gr_service()->receive( $po_id, $items, get_current_user_id(), sanitize_text_field( $_POST['notes'] ?? '' ) ?: null );
			wp_safe_redirect( self::detail_url( $po_id ) . '&received=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal mencatat penerimaan: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleRecordPayment(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_supplier_payment' );
		$po_id = (int) ( $_POST['po_id'] ?? 0 );
		try {
			$result = self::payment_service()->recordPayment( $po_id, [
				'amount'          => MoneyFormat::parse_post_money( $_POST['amount'] ?? 0 ),
				'method'          => sanitize_text_field( $_POST['method'] ?? 'tunai' ),
				'payment_date'    => sanitize_text_field( $_POST['payment_date'] ?? '' ),
				'reference'       => sanitize_text_field( $_POST['reference'] ?? '' ),
				'notes'           => sanitize_textarea_field( $_POST['notes'] ?? '' ),
				'idempotency_key' => sanitize_text_field( $_POST['idempotency_key'] ?? '' ),
				'created_by'      => get_current_user_id(),
			] );
			// Audit log sudah dicatat di dalam SupplierPaymentService — tidak diulang di sini.
			wp_safe_redirect( self::detail_url( $po_id ) . '&paid=1&payment=' . (int) $result['payment_id'] );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}
}

<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Core\Helpers\PaymentMethod;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Services\CashierDailyRecapService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * CashierWorkspaceFrontend — Meja Kasir (0.17.89).
 *
 * Keputusan user 25 Des 2026: kasir TIDAK lagi berjualan di POS.
 * Meja kasir adalah ruang kerja terpisah yang isinya tepat 4 hal:
 *  1. Antrean tagihan + Terima Uang (lunas penuh saja),
 *  2. Kumpulan dokumen (invoice, surat jalan, bukti bayar resmi
 *     bernomor, retur),
 *  3. Laba rugi rekap harian saja (total saja, tanpa harga modal
 *     per barang; kasbon/retur terpisah),
 *  4. Absensi (tautan ke scan absensi — wajib semua peran kecuali
 *     Admin).
 *
 * Tanpa katalog/keranjang/stok/PO, tanpa shift, tanpa modal laci.
 * Marketing tetap memegang POS penjualan; surat jalan baru
 * diterbitkan kasir dari sini sesudah penjualan lunas.
 *
 * Shortcode: [sb_kasir]
 * Halaman otomatis: /kasir/ (id tersimpan di option
 * 'sb_cashier_workspace_page_id').
 */
class CashierWorkspaceFrontend {

	public const PAGE_SLUG   = 'kasir';
	public const PAGE_OPTION = 'sb_cashier_workspace_page_id';
	public const PAGE_TITLE  = 'Meja Kasir';

	public static function register(): void {
		add_shortcode( 'sb_kasir', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_print_receipt', [ self::class, 'handlePrintReceipt' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_kasir]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	/** Kasir (dan Owner/Admin yang memegang sb_process_sale). Marketing tidak punya cap ini. */
	public static function is_cashier_scope(): bool {
		return current_user_can( 'sb_process_sale' );
	}

	/** Kasir murni: terima uang, tanpa hak buat penjualan (0.17.89). */
	public static function is_cashier_only_scope(): bool {
		return current_user_can( 'sb_process_sale' )
			&& ! current_user_can( 'sb_create_sales' )
			&& ! current_user_can( 'manage_options' );
	}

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

	private static function returns(): SaleReturnService {
		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		return new SaleReturnService( $wpdb, $numbering, $stock, self::sales() );
	}

	public static function user_label( int $user_id, string $fallback ): string {
		if ( $user_id <= 0 ) {
			return $fallback;
		}
		if ( function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $user_id );
			if ( $user && ! empty( $user->display_name ) ) {
				return (string) $user->display_name;
			}
		}
		$name = ActorName::forUserId( $user_id, '', $GLOBALS['wpdb'] ?? null );
		if ( is_string( $name ) && trim( $name ) !== '' ) {
			return $name;
		}
		return $fallback . ' #' . $user_id;
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! self::is_cashier_scope() ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Meja Kasir hanya untuk kasir (dan Owner/Admin). Marketing memakai POS penjualan.</p></div>';
		}
		// 0.17.92: jaring pengaman CSS — sama seperti SalesFrontend /
		// DashboardFrontend. Tanpa ini, bila deteksi halaman di
		// wp_enqueue_scripts gagal, /kasir/ tampil tanpa CSS sama
		// sekali (logo raksasa, menu teks polos; regresi staging
		// 25 Des 2026) karena shortcode ini sebelumnya tidak pernah
		// memanggil SyncEngine::enqueue().
		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'kasir', 'kasir', $params, self::render_fragment( $params ) );
	}

	/** @param array<string,mixed> $params */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! self::is_cashier_scope() ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Meja Kasir hanya untuk kasir (dan Owner/Admin).</p></div>';
		}
		$tab     = (string) ( $params['tab'] ?? 'antrean' );
		$sale_id = (int) ( $params['sale_id'] ?? 0 );
		$date    = (string) ( $params['tanggal'] ?? '' );
		ob_start();
		echo AppShell::head( 'Meja Kasir', self::page_url() );
		echo self::render_tabs( $tab );
		if ( $tab === 'retur' ) {
			echo SaleReturnFrontend::render( $params, [
				'base_url' => self::page_url(),
				'fixed_params' => [ 'tab' => 'retur' ],
				'role' => 'kasir',
			] );
		} elseif ( $sale_id > 0 ) {
			echo self::render_detail_inner( $sale_id );
		} elseif ( $tab === 'dokumen' ) {
			echo self::render_documents_inner( max( 1, (int) ( $params['halaman'] ?? 1 ) ) );
		} elseif ( $tab === 'laba' ) {
			echo self::render_laba_inner( $date );
		} elseif ( $tab === 'absensi' ) {
			echo self::render_absensi_inner();
		} else {
			echo self::render_queue_inner();
		}
		return (string) ob_get_clean();
	}

	/** @return array<string,mixed> */
	private static function current_params(): array {
		$tab = sanitize_text_field( wp_unslash( $_GET['tab'] ?? 'antrean' ) );
		if ( ! in_array( $tab, [ 'antrean', 'dokumen', 'retur', 'laba', 'absensi' ], true ) ) {
			$tab = 'antrean';
		}
		return [
			'tab'     => $tab,
			'sale_id' => (int) ( $_GET['sale_id'] ?? 0 ),
			'tanggal' => sanitize_text_field( wp_unslash( $_GET['tanggal'] ?? '' ) ),
			'halaman' => max( 1, (int) ( $_GET['halaman'] ?? 1 ) ),
			'return_id' => (int) ( $_GET['return_id'] ?? 0 ),
			'retur_dari' => sanitize_text_field( wp_unslash( $_GET['retur_dari'] ?? '' ) ),
			'retur_sampai' => sanitize_text_field( wp_unslash( $_GET['retur_sampai'] ?? '' ) ),
			'retur_status' => sanitize_text_field( wp_unslash( $_GET['retur_status'] ?? '' ) ),
			'retur_cari' => sanitize_text_field( wp_unslash( $_GET['retur_cari'] ?? '' ) ),
			'retur_halaman' => max( 1, (int) ( $_GET['retur_halaman'] ?? 1 ) ),
		];
	}

	private static function render_tabs( string $active ): string {
		$tabs = [
			'antrean' => 'Antrean Tagihan',
			'dokumen' => 'Dokumen',
			'retur'   => 'Retur',
			'laba'    => 'Laba Harian',
			'absensi' => 'Absensi',
		];
		$out = '<p class="sb-actions" style="margin-bottom:14px;">';
		foreach ( $tabs as $key => $label ) {
			$url = esc_url( add_query_arg( 'tab', $key, self::page_url() ) );
			$out .= $key === $active
				? '<strong style="margin-right:14px;">' . esc_html( $label ) . '</strong>'
				: '<a href="' . $url . '" style="margin-right:14px;">' . esc_html( $label ) . '</a>';
		}
		$out .= '</p>';
		return $out;
	}

	private static function render_login_view(): string {
		$login_url = wp_login_url( self::page_url() );
		return '<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;"><h2 style="margin:0 0 8px;font-size:22px;">Meja Kasir — Sagara Baja</h2><p style="margin:0 0 22px;color:#64748b;font-size:14px;">Masuk dengan akun kasir untuk menerima uang, melihat dokumen, dan rekap laba harian.</p><a href="' . esc_url( $login_url ) . '" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a></div>';
	}

	// ── 1. Antrean tagihan + terima uang ─────────────────────────────────────

	private static function render_queue_inner(): string {
		$sales    = SalesFrontend::list_sales( 100, true );
		$customer = [];
		foreach ( self::customers()->list( '', 200 ) as $c ) {
			$customer[ (int) $c['id'] ] = $c['name'];
		}
		$total = array_sum( array_map( static fn( $x ) => max( 0, (int) $x['grand_total'] - (int) ( $x['paid_amount'] ?? 0 ) ), $sales ) );
		ob_start();
		?>
		<div class="sb-kasir-queue-head"><strong><?php echo count( $sales ); ?> pelanggan belum bayar</strong><span>Total yang harus diterima: <b>Rp <?php echo esc_html( number_format( (int) $total, 0, ',', '.' ) ); ?></b> — klik <b>Terima Uang</b>, pilih cara bayar, selesai. Harus lunas penuh.</span></div>
		<div class="sb-table-wrap"><table>
			<thead><tr><th>No. Dokumen</th><th>Tanggal</th><th>Pelanggan</th><th>Marketing</th><th>Total</th><th>Sisa</th><th>Aksi</th></tr></thead>
			<tbody>
			<?php foreach ( $sales as $s ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $s['doc_number'] ); ?></strong></td>
					<td><?php echo esc_html( $s['sale_date'] ); ?></td>
					<td><?php echo esc_html( $s['customer_id'] ? ( $customer[ (int) $s['customer_id'] ] ?? ( 'ID#' . $s['customer_id'] ) ) : 'Umum' ); ?></td>
					<td><?php echo esc_html( self::user_label( SalesFrontend::sale_owner_id( $s ), 'Marketing' ) ); ?></td>
					<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $s['grand_total'], 0, ',', '.' ) ); ?></td>
					<td class="sb-num">Rp <?php echo esc_html( number_format( max( 0, (int) $s['grand_total'] - (int) ( $s['paid_amount'] ?? 0 ) ), 0, ',', '.' ) ); ?></td>
					<td><a class="sb-btn sb-btn-primary sb-kasir-pay-btn" href="<?php echo esc_url( add_query_arg( [ 'tab' => 'antrean', 'sale_id' => (int) $s['id'] ], self::page_url() ) ); ?>">Terima Uang Rp <?php echo esc_html( number_format( max( 0, (int) $s['grand_total'] - (int) ( $s['paid_amount'] ?? 0 ) ), 0, ',', '.' ) ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $sales ) : ?><tr><td colspan="7" style="padding:20px;text-align:center;color:#64748b;">Antrean kosong — semua pelanggan sudah bayar. Kerja bagus!</td></tr><?php endif; ?>
			</tbody>
		</table></div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_detail_inner( int $sale_id ): string {
		$sales    = self::sales();
		$sale     = $sales->find( $sale_id );
		if ( ! $sale ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Dokumen penjualan tidak ditemukan. <a href="' . esc_url( self::page_url() ) . '">Kembali ke antrean</a></div>';
		}
		$items      = $sales->getItems( $sale_id );
		$payments   = $sales->getPayments( $sale_id );
		$customer   = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;
		$receipt    = $sales->receiptForSale( $sale_id );
		$active     = self::notes()->findActiveBySale( $sale_id );
		$outstanding = (int) $sale['grand_total'] - (int) $sale['paid_amount'];
		$back_url   = esc_url( self::page_url() );
		$detail_url = esc_url( add_query_arg( [ 'tab' => 'antrean', 'sale_id' => $sale_id ], self::page_url() ) );

		ob_start();
		?>
		<p style="margin:0 0 14px;font-size:13px;"><a href="<?php echo $back_url; ?>" style="color:#2563eb;text-decoration:none;">← Antrean Tagihan</a></p>
		<h3 style="margin:0 0 6px;"><?php echo esc_html( $sale['doc_number'] ); ?> — <?php echo esc_html( $sale['invoice_type'] === 'resmi' ? 'Invoice Resmi' : 'Nota Non-Resmi' ); ?></h3>
		<p class="sb-card-sub" style="margin-bottom:16px;"><?php echo esc_html( $sale['sale_date'] ); ?> · Pelanggan: <strong><?php echo esc_html( $customer['name'] ?? 'Umum' ); ?></strong> · Marketing: <strong><?php echo esc_html( self::user_label( SalesFrontend::sale_owner_id( $sale ), 'Marketing' ) ); ?></strong> · Status: <strong><?php echo esc_html( StatusLabel::label( (string) $sale['status'] ) ); ?></strong></p>
		<?php if ( isset( $_GET['paid'] ) ) : ?><div class="sb-notice sb-notice-success">Pembayaran lunas diterima. <?php echo $receipt ? 'Bukti bayar resmi: <strong>' . esc_html( (string) $receipt['receipt_number'] ) . '</strong>.' : ''; ?> Surat jalan kini bisa diterbitkan di bawah.</div><?php endif; ?>
		<?php if ( isset( $_GET['sj_created'] ) ) : ?><div class="sb-notice sb-notice-success">Surat jalan berhasil diterbitkan.</div><?php endif; ?>

		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>Barang</th><th>Qty</th><th>Harga</th><th>Diskon</th><th>Jumlah</th></tr></thead>
			<tbody>
			<?php foreach ( $items as $it ) : ?>
				<tr>
					<td><?php echo esc_html( $it['product_name'] ?? ( '#' . $it['product_id'] ) ); ?></td>
					<td><?php echo esc_html( MoneyFormat::qty( (float) $it['qty'] ) ); ?></td>
					<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $it['unit_price'], 0, ',', '.' ) ); ?></td>
					<td class="sb-num">Rp <?php echo esc_html( number_format( (int) ( $it['discount_amount'] ?? 0 ), 0, ',', '.' ) ); ?></td>
					<td class="sb-num">Rp <?php echo esc_html( number_format( (int) $it['line_total'], 0, ',', '.' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr style="border-top:2px solid #e2e8f0;"><td colspan="4" style="text-align:right;"><strong>Grand Total</strong></td><td class="sb-num"><strong>Rp <?php echo esc_html( number_format( (int) $sale['grand_total'], 0, ',', '.' ) ); ?></strong></td></tr>
				<tr><td colspan="4" style="text-align:right;">Terbayar</td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $sale['paid_amount'], 0, ',', '.' ) ); ?></td></tr>
				<tr><td colspan="4" style="text-align:right;">Sisa</td><td class="sb-num">Rp <?php echo esc_html( number_format( max( 0, $outstanding ), 0, ',', '.' ) ); ?></td></tr>
			</tfoot>
		</table></div>

		<?php if ( $payments ) : ?>
			<h3>Pembayaran</h3>
			<div class="sb-card sb-section" style="padding-top:6px;padding-bottom:6px;">
				<?php foreach ( $payments as $p ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( PaymentMethod::label( (string) $p['method'] ) ); ?></strong> — Rp <?php echo esc_html( number_format( (int) $p['amount'], 0, ',', '.' ) ); ?><?php echo ( $p['method'] ?? '' ) === 'kasbon' ? ' <span style="color:#b45309;">(janji bayar — belum uang masuk)</span>' : ''; ?><?php echo ! empty( $p['receipt_number'] ) ? ' · Bukti bayar: <strong>' . esc_html( (string) $p['receipt_number'] ) . '</strong>' : ''; ?> <span style="color:#64748b;">(<?php echo esc_html( $p['created_at'] ?? $p['payment_date'] ?? '' ); ?>)</span></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( $sale['status'] === 'terbit' && $outstanding > 0 ) : ?>
			<?php echo MoneyFormat::script(); ?>
			<h3 id="sb-sale-pay">Terima Uang — Harus Lunas</h3><p style="font-size:13px;color:#475569;">Kasir menerima pembayaran lunas penuh. Bayar sebagian ditolak. Tempo hanya kasbon yang sudah disetujui Ramdan (Owner).</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section sb-kasir-pay-card">
				<input type="hidden" name="action" value="sb_fe_sale_payment">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_sale_payment' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
				<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
				<input type="hidden" name="return_to" value="<?php echo esc_attr( $detail_url ); ?>">
				<label style="font-size:13px;display:block;margin-bottom:10px;">Jumlah Bayar (Rp) — sisa tagihan Rp <?php echo esc_html( number_format( $outstanding, 0, ',', '.' ) ); ?><br>
					<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="amount" value="<?php echo esc_attr( MoneyFormat::rupiah( $outstanding ) ); ?>" required style="width:100%;"></label>
				<fieldset class="sb-pay-methods"><legend>Dibayar pakai apa?</legend>
					<label><input type="radio" name="method" value="tunai" checked> Tunai</label>
					<label><input type="radio" name="method" value="transfer"> Transfer</label>
					<label><input type="radio" name="method" value="qris"> QRIS</label>
				</fieldset>
				<label style="font-size:13px;display:block;margin-bottom:10px;">Referensi<br>
					<input type="text" name="reference" style="width:100%;"></label>
				<label style="font-size:13px;display:block;margin-bottom:12px;">Catatan<br>
					<input type="text" name="notes" style="width:100%;"></label>
				<button type="submit" class="sb-btn sb-btn-primary sb-kasir-pay-submit">Terima Uang — Lunas Rp <?php echo esc_html( number_format( $outstanding, 0, ',', '.' ) ); ?></button>
			</form>
		<?php endif; ?>

		<?php if ( $receipt ) : ?>
			<h3>Bukti Bayar Resmi</h3>
			<div class="sb-card sb-section" style="max-width:560px;">
				<p style="margin:0 0 8px;font-size:14px;">Nomor: <strong><?php echo esc_html( (string) $receipt['receipt_number'] ); ?></strong> · <?php echo esc_html( PaymentMethod::label( (string) $receipt['method'] ) ); ?> · Rp <?php echo esc_html( number_format( (int) $receipt['amount'], 0, ',', '.' ) ); ?></p>
				<p style="margin:0 0 10px;font-size:13px;color:#475569;">Diterima kasir: <strong><?php echo esc_html( self::user_label( (int) ( $receipt['created_by'] ?? 0 ), 'Kasir' ) ); ?></strong> · Marketing pembuat: <strong><?php echo esc_html( self::user_label( SalesFrontend::sale_owner_id( $sale ), 'Marketing' ) ); ?></strong> · <?php echo esc_html( (string) ( $receipt['payment_date'] ?? '' ) ); ?></p>
				<p style="margin:0;"><a class="sb-btn sb-btn-secondary" href="<?php echo esc_url( admin_url( 'admin-post.php?action=sb_fe_print_receipt&id=' . (int) $receipt['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_receipt_' . (int) $receipt['id'] ) ) ); ?>" target="_blank">Cetak Bukti Bayar</a></p>
			</div>
		<?php endif; ?>

		<h3 id="sb-sale-sj">Surat Jalan</h3>
		<div class="sb-card">
			<?php if ( $active ) : ?>
				<?php $sj_print = admin_url( 'admin-post.php?action=sb_fe_print_delivery_note&id=' . $active['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $active['id'] ) ); ?>
				<p style="margin:0 0 12px;">Surat jalan aktif: <strong><?php echo esc_html( $active['doc_number'] ); ?></strong> — <a href="<?php echo esc_url( $sj_print ); ?>" target="_blank">Cetak</a></p>
			<?php endif; ?>
			<?php // T5: SJ pengganti retur tukar tetap bisa terbit walau
			// SJ asal aktif/sisa barang asal 0. ?>
			<?php if ( $sale['status'] === 'lunas' ) : ?>
				<?php $sj_summary = self::notes()->deliveryStatusSummary( $sale_id ); $sj_remaining = $sj_summary['remaining']; ?>
				<?php if ( $sj_summary['remaining_total'] <= 0 ) : ?>
					<?php if ( $sj_summary['zero_due_to_return'] ) : ?>
						<p style="margin:0;color:#92400e;">Sisa kirim 0 — qty yang belum terkirim sudah diretur, bukan terkirim. Tidak ada barang pengganti retur tukar yang belum terkirim.</p>
					<?php elseif ( ! $active ) : ?>
						<p style="margin:0;color:#166534;">Semua barang penjualan ini sudah terkirim.</p>
					<?php endif; ?>
				<?php else : ?>
					<?php $dn_vehicles = ( new VehicleRepository() )->listActive(); $dn_drivers = ( new EmployeeRepository() )->listDrivers(); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:grid;gap:10px;max-width:520px;">
						<input type="hidden" name="action" value="sb_fe_delivery_note_create">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_delivery_note_create' ) ); ?>">
						<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<input type="hidden" name="sale_id" value="<?php echo esc_attr( $sale_id ); ?>">
						<input type="hidden" name="return_to" value="<?php echo esc_attr( $detail_url ); ?>">
						<?php if ( $dn_vehicles ) : ?>
							<label style="font-size:13px;">Kendaraan<br><select name="vehicle_id" style="width:100%;"><option value="0">— Pilih Kendaraan —</option><?php foreach ( $dn_vehicles as $v ) : ?><option value="<?php echo esc_attr( (int) $v['id'] ); ?>"><?php echo esc_html( $v['name'] . ' — ' . $v['plate_no'] ); ?></option><?php endforeach; ?></select></label>
						<?php else : ?>
							<label style="font-size:13px;">No. Kendaraan<br><input type="text" name="vehicle_no" style="width:100%;"></label>
						<?php endif; ?>
						<?php if ( $dn_drivers ) : ?>
							<label style="font-size:13px;">Driver<br><select name="driver_employee_id" style="width:100%;"><option value="0">— Pilih Driver —</option><?php foreach ( $dn_drivers as $d ) : ?><option value="<?php echo esc_attr( (int) $d['id'] ); ?>"><?php echo esc_html( $d['name'] ); ?></option><?php endforeach; ?></select></label>
						<?php else : ?>
							<label style="font-size:13px;">Nama Driver<br><input type="text" name="driver_name" style="width:100%;"></label>
						<?php endif; ?>
						<label style="font-size:13px;">Nama Penerima<br><input type="text" name="recipient_name" value="<?php echo esc_attr( $customer['name'] ?? '' ); ?>" style="width:100%;"></label>
						<label style="font-size:13px;">Alamat Pengiriman<br><textarea name="recipient_address" rows="2" style="width:100%;"><?php echo esc_textarea( $customer['address'] ?? '' ); ?></textarea></label>
						<label style="font-size:13px;">Telepon Penerima<br><input type="text" name="recipient_phone" value="<?php echo esc_attr( $customer['phone'] ?? '' ); ?>" style="width:100%;"></label>
						<fieldset style="border:1px solid #cbd5e1;border-radius:8px;padding:10px 12px;">
							<legend style="font-size:13px;"><strong>Barang yang dikirim</strong></legend>
							<?php foreach ( $items as $sj_item ) : ?>
								<?php $sj_left = (float) ( $sj_remaining[ (int) $sj_item['id'] ] ?? 0 ); ?>
								<?php if ( $sj_left > 0 ) : ?>
									<label style="font-size:13px;"><?php echo esc_html( ( $sj_item['product_name'] ?? ( 'Produk #' . $sj_item['product_id'] ) ) . ' — sisa ' . MoneyFormat::qty( $sj_left ) ); ?><br><input type="number" name="items[<?php echo (int) $sj_item['id']; ?>][qty]" value="<?php echo esc_attr( (string) $sj_left ); ?>" min="0" max="<?php echo esc_attr( (string) $sj_left ); ?>" step="any" style="width:120px;"></label>
								<?php endif; ?>
							<?php endforeach; ?>
							<?php // T5: barang pengganti retur tukar belum terkirim. ?>
							<?php $sj_repl_i = 0; foreach ( $sj_summary['replacements'] as $sj_repl ) : ?>
								<label style="font-size:13px;"><?php echo esc_html( ( $sj_repl['product_name'] ?? ( 'Produk #' . $sj_repl['product_id'] ) ) . ' — barang pengganti retur tukar' . ( ! empty( $sj_repl['return_docs'] ) ? ' ' . implode( ', ', $sj_repl['return_docs'] ) : '' ) . ', sisa belum terkirim ' . MoneyFormat::qty( (float) $sj_repl['qty'] ) . ' ' . ( $sj_repl['unit_name'] ?? '' ) ); ?><br><input type="hidden" name="replacement_items[<?php echo $sj_repl_i; ?>][product_id]" value="<?php echo esc_attr( (string) $sj_repl['product_id'] ); ?>"><input type="hidden" name="replacement_items[<?php echo $sj_repl_i; ?>][unit_id]" value="<?php echo esc_attr( (string) $sj_repl['unit_id'] ); ?>"><input type="number" name="replacement_items[<?php echo $sj_repl_i; ?>][qty]" value="<?php echo esc_attr( (string) $sj_repl['qty'] ); ?>" min="0" max="<?php echo esc_attr( (string) $sj_repl['qty'] ); ?>" step="any" style="width:120px;"></label>
							<?php $sj_repl_i++; endforeach; ?>
						</fieldset>
						<button type="submit" class="sb-btn sb-btn-primary">Terbitkan &amp; Cetak Surat Jalan</button>
					</form>
				<?php endif; ?>
			<?php elseif ( ! $active ) : ?>
				<p style="margin:0;color:#92400e;">Surat jalan ditahan — diterbitkan kasir di sini sesudah penjualan lunas.</p>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── 2. Kumpulan dokumen ─────────────────────────────────────────────────

	private static function render_documents_inner( int $page = 1 ): string {
		// Audit sisa: daftar dokumen tidak lagi mentok 100 —
		// halaman 50 dokumen, ambil 51 untuk tahu ada berikutnya.
		$per_page = 50;
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;
		$sales    = SalesFrontend::list_sales( $per_page + 1, false, '', $offset );
		$has_next = count( $sales ) > $per_page;
		$sales    = array_slice( $sales, 0, $per_page );
		$notes    = self::notes()->list( $per_page, $offset );
		$customer = [];
		foreach ( self::customers()->list( '', 200 ) as $c ) {
			$customer[ (int) $c['id'] ] = $c['name'];
		}
		$receipts = [];
		$returns  = [];
		foreach ( $sales as $s ) {
			foreach ( self::sales()->getPayments( (int) $s['id'] ) as $p ) {
				if ( ! empty( $p['receipt_number'] ) ) {
					$receipts[] = [ 'payment' => $p, 'sale' => $s ];
				}
			}
			foreach ( self::returns()->listBySale( (int) $s['id'] ) as $r ) {
				$returns[] = [ 'return' => $r, 'sale' => $s ];
			}
		}
		ob_start();
		?>
		<h3 style="margin:0 0 10px;">Invoice / Nota</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>No. Dokumen</th><th>Jenis Dokumen</th><th>Tanggal</th><th>Pelanggan</th><th>Total</th><th>Status</th><th>Aksi</th></tr></thead>
			<tbody>
			<?php foreach ( $sales as $s ) : ?>
				<?php $print_url = admin_url( 'admin-post.php?action=sb_fe_print_invoice&id=' . $s['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_' . $s['id'] ) ); ?>
				<tr><td><strong><?php echo esc_html( $s['doc_number'] ); ?></strong></td><td><?php echo esc_html( ( $s['invoice_type'] ?? '' ) === 'resmi' ? 'Invoice Resmi' : 'Nota Non-Resmi' ); ?></td><td><?php echo esc_html( $s['sale_date'] ); ?></td><td><?php echo esc_html( $s['customer_id'] ? ( $customer[ (int) $s['customer_id'] ] ?? ( 'ID#' . $s['customer_id'] ) ) : 'Umum' ); ?></td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $s['grand_total'], 0, ',', '.' ) ); ?></td><td><?php echo esc_html( StatusLabel::label( (string) $s['status'] ) ); ?></td><td><a href="<?php echo esc_url( $print_url ); ?>" target="_blank">Cetak</a><?php if ( $s['status'] === 'lunas' && current_user_can( \SagaraBaja\Core\Auth\Capabilities::CREATE_SALE_RETURN ) ) : ?> · <a href="<?php echo esc_url( SalesFrontend::detail_url( (int) $s['id'] ) ); ?>">Proses Retur</a><?php endif; ?></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $sales ) : ?><tr><td colspan="7" style="padding:20px;text-align:center;color:#64748b;">Belum ada dokumen penjualan.</td></tr><?php endif; ?>
			</tbody>
		</table></div>

		<p style="margin:0 0 18px;font-size:13px;">
			Halaman <?php echo (int) $page; ?>
			<?php if ( $page > 1 ) : ?>· <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'dokumen', 'halaman' => $page - 1 ], self::page_url() ) ); ?>">← Sebelumnya</a><?php endif; ?>
			<?php if ( $has_next ) : ?>· <a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'dokumen', 'halaman' => $page + 1 ], self::page_url() ) ); ?>">Berikutnya →</a><?php endif; ?>
		</p>

		<h3 style="margin:0 0 10px;">Surat Jalan</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>No. Surat Jalan</th><th>Penjualan</th><th>Tanggal Terbit</th><th>Status</th><th>Aksi</th></tr></thead>
			<tbody>
			<?php foreach ( $notes as $n ) : ?>
				<?php $n_print = admin_url( 'admin-post.php?action=sb_fe_print_delivery_note&id=' . $n['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $n['id'] ) ); ?>
				<tr><td><strong><?php echo esc_html( $n['doc_number'] ); ?></strong></td><td><?php echo esc_html( (string) ( $n['sale_id'] ?? '' ) ); ?></td><td><?php echo esc_html( (string) ( $n['issued_at'] ?? '' ) ); ?></td><td><?php echo esc_html( $n['status'] === 'issued' ? 'Aktif' : 'Void' ); ?></td><td><a href="<?php echo esc_url( $n_print ); ?>" target="_blank">Cetak</a></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $notes ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada surat jalan — surat jalan baru terbit sesudah penjualan lunas.</td></tr><?php endif; ?>
			</tbody>
		</table></div>

		<h3 style="margin:0 0 10px;">Bukti Bayar Resmi</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>No. Bukti Bayar</th><th>Penjualan</th><th>Cara Bayar</th><th>Jumlah</th><th>Kasir</th><th>Aksi</th></tr></thead>
			<tbody>
			<?php foreach ( $receipts as $row ) : ?>
				<?php $p = $row['payment']; $r_print = admin_url( 'admin-post.php?action=sb_fe_print_receipt&id=' . (int) $p['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_receipt_' . (int) $p['id'] ) ); ?>
				<tr><td><strong><?php echo esc_html( (string) $p['receipt_number'] ); ?></strong></td><td><?php echo esc_html( $row['sale']['doc_number'] ); ?></td><td><?php echo esc_html( PaymentMethod::label( (string) $p['method'] ) ); ?></td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) $p['amount'], 0, ',', '.' ) ); ?></td><td><?php echo esc_html( self::user_label( (int) ( $p['created_by'] ?? 0 ), 'Kasir' ) ); ?></td><td><a href="<?php echo esc_url( $r_print ); ?>" target="_blank">Cetak</a></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $receipts ) : ?><tr><td colspan="6" style="padding:20px;text-align:center;color:#64748b;">Belum ada bukti bayar.</td></tr><?php endif; ?>
			</tbody>
		</table></div>

		<h3 style="margin:0 0 10px;">Retur Tukar Barang</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>No. Retur</th><th>Penjualan</th><th>Tanggal</th><th>Status</th><th>Aksi</th></tr></thead>
			<tbody>
			<?php foreach ( $returns as $row ) : ?>
				<?php $r = $row['return']; $rt_print = admin_url( 'admin-post.php?action=sb_fe_print_sale_return&id=' . (int) $r['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_rt_' . (int) $r['id'] ) ); ?>
				<tr><td><strong><?php echo esc_html( (string) ( $r['doc_number'] ?? ( '#' . $r['id'] ) ) ); ?></strong></td><td><?php echo esc_html( $row['sale']['doc_number'] ); ?></td><td><?php echo esc_html( (string) ( $r['return_date'] ?? $r['created_at'] ?? '' ) ); ?></td><td><?php echo esc_html( StatusLabel::label( (string) ( $r['status'] ?? '' ) ) ); ?></td><td><a href="<?php echo esc_url( add_query_arg( [ 'tab' => 'retur', 'return_id' => (int) $r['id'] ], self::page_url() ) ); ?>">Lihat Barang</a> · <a href="<?php echo esc_url( $rt_print ); ?>" target="_blank">Cetak Ulang</a></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $returns ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada retur.</td></tr><?php endif; ?>
			</tbody>
		</table></div>
		<?php
		return (string) ob_get_clean();
	}

	// ── 3. Laba rugi rekap harian ────────────────────────────────────────────

	/** @return array{date:string,total_received:int,revenue:int,cogs:int,gross_profit:int} */
	public static function daily_recap( string $date ): array {
		global $wpdb;
		$recap = ( new CashierDailyRecapService( $wpdb ) )->dailyRecap( $date );
		return $recap;
	}

	private static function render_laba_inner( string $date ): string {
		if ( ! current_user_can( 'sb_view_profit' ) ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Laba hanya bisa dilihat kasir (dan Owner/Admin).</p></div>';
		}
		$date = $date !== '' && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : SbTime::today();
		$recap = self::daily_recap( $date );
		$labels = [ 'tunai' => 'Tunai', 'transfer' => 'Transfer', 'qris' => 'QRIS' ];
		ob_start();
		?>
		<p style="font-size:13px;color:#475569;">Rekap harian saja — angka hari yang dipilih, total saja, tanpa harga modal per barang. Kasbon tampil terpisah; penyesuaian laba retur diakui pada tanggal retur (tukar: selisih HPP pengganti vs barang kembali).</p>
		<form method="get" class="sb-filterbar" style="margin-bottom:14px;">
			<input type="hidden" name="tab" value="laba">
			<label style="font-size:13px;">Tanggal <input type="date" name="tanggal" value="<?php echo esc_attr( $date ); ?>"></label>
			<button type="submit" class="sb-btn">Lihat Rekap</button>
		</form>
		<div class="sb-table-wrap sb-section"><table>
			<tbody>
				<tr><td>Tanggal</td><td><strong><?php echo esc_html( $recap['date'] ); ?></strong></td></tr>
				<tr><td>Penjualan lunas hari ini</td><td><strong><?php echo (int) $recap['lunas_count']; ?> dokumen — Rp <?php echo esc_html( number_format( (int) $recap['revenue'], 0, ',', '.' ) ); ?></strong></td></tr>
				<tr><td>Harga pokok penjualan (HPP)</td><td>Rp <?php echo esc_html( number_format( (int) $recap['cogs'], 0, ',', '.' ) ); ?></td></tr>
				<?php if ( (int) ( $recap['return_profit_adjustment'] ?? 0 ) !== 0 ) : ?><tr><td>Termasuk penyesuaian laba retur hari ini</td><td>Rp <?php echo esc_html( number_format( (int) $recap['return_profit_adjustment'], 0, ',', '.' ) ); ?></td></tr><?php endif; ?>
				<tr><td><strong>Laba kotor hari ini</strong></td><td><strong>Rp <?php echo esc_html( number_format( (int) $recap['gross_profit'], 0, ',', '.' ) ); ?></strong></td></tr>
			</tbody>
		</table></div>
		<h3 style="margin:0 0 10px;">Uang Masuk Hari Ini (per cara bayar)</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>Cara Bayar</th><th>Jumlah</th></tr></thead>
			<tbody>
				<?php foreach ( $labels as $method => $label ) : ?>
					<tr><td><?php echo esc_html( $label ); ?></td><td class="sb-num">Rp <?php echo esc_html( number_format( (int) ( $recap['received_by_method'][ $method ] ?? 0 ), 0, ',', '.' ) ); ?></td></tr>
				<?php endforeach; ?>
				<tr style="border-top:2px solid #e2e8f0;"><td><strong>Total uang masuk</strong></td><td class="sb-num"><strong>Rp <?php echo esc_html( number_format( (int) $recap['total_received'], 0, ',', '.' ) ); ?></strong></td></tr>
			</tbody>
		</table></div>
		<h3 style="margin:0 0 10px;">Terpisah (bukan uang masuk)</h3>
		<div class="sb-table-wrap sb-section"><table>
			<tbody>
				<tr><td>Kasbon tercatat hari ini</td><td><?php echo (int) $recap['kasbon_count']; ?> janji bayar — Rp <?php echo esc_html( number_format( (int) $recap['kasbon_recorded'], 0, ',', '.' ) ); ?></td></tr>
				<tr><td>Retur tukar barang hari ini</td><td><?php echo (int) $recap['returns_count']; ?> retur (uang tidak kembali)</td></tr>
			</tbody>
		</table></div>
		<?php
		return (string) ob_get_clean();
	}

	// ── 4. Absensi ───────────────────────────────────────────────────────────

	private static function render_absensi_inner(): string {
		$scan_url = ScanFrontend::page_url();
		ob_start();
		?>
		<div class="sb-card sb-section" style="max-width:640px;">
			<p style="margin:0 0 10px;font-size:14px;">Absensi wajib untuk <strong>semua peran kecuali Admin</strong> — kasir, Marketing, karyawan, Driver, Kenek, Gudang, dan Keuangan. Scan QR/barcode tetap seperti biasa.</p>
			<p style="margin:0 0 14px;"><a class="sb-btn sb-btn-primary" href="<?php echo esc_url( $scan_url ); ?>">Buka Scan Absensi</a> <a class="sb-btn" href="<?php echo esc_url( add_query_arg( 'mode', 'self', $scan_url ) ); ?>">Absen Diri Sendiri</a></p>
			<p style="margin:0;font-size:13px;color:#64748b;">Setiap karyawan punya QR absensi sendiri — kasir men-scan QR karyawan itu untuk catat masuk/pulang.</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── Cetak bukti bayar ────────────────────────────────────────────────────

	public static function handlePrintReceipt(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_receipt_' . $id );

		$sales   = self::sales();
		$payment = $sales->findPayment( $id );
		if ( ! $payment || empty( $payment['receipt_number'] ) ) wp_die( 'Bukti bayar tidak ditemukan.' );
		$sale = $sales->find( (int) $payment['sale_id'] );
		if ( ! $sale ) wp_die( 'Dokumen penjualan asal tidak ditemukan.' );
		$customer = $sale['customer_id'] ? self::customers()->find( (int) $sale['customer_id'] ) : null;
		$store    = ( new SettingsRepository( $GLOBALS['wpdb'] ) )->all();

		echo self::render_receipt_html( $payment, $sale, $customer, $store );
		exit;
	}

	/** @param array<string,mixed> $payment @param array<string,mixed> $sale @param array<string,mixed>|null $customer @param array<string,mixed> $store */
	public static function render_receipt_html( array $payment, array $sale, ?array $customer, array $store ): string {
		$marketing = self::user_label( SalesFrontend::sale_owner_id( $sale ), 'Marketing' );
		$cashier   = self::user_label( (int) ( $payment['created_by'] ?? 0 ), 'Kasir' );
		$amount    = (int) $payment['amount'];
		$date      = (string) ( $payment['payment_date'] ?? '' );
		// Audit sisa: bukti bayar penjualan yang sudah di-void
		// tidak tampil lunas bersih — cap BATAL + alasan.
		$is_void   = ( $sale['status'] ?? '' ) === 'batal';
		ob_start();
		?>
		<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>Bukti Bayar <?php echo esc_html( (string) $payment['receipt_number'] ); ?></title>
		<style>body{font-family:sans-serif;color:#0f172a;max-width:640px;margin:40px auto;padding:0 20px;}h1{font-size:20px;}table{width:100%;border-collapse:collapse;margin:16px 0;}td{padding:6px 0;border-bottom:1px solid #e2e8f0;vertical-align:top;}td:first-child{color:#64748b;width:180px;}</style></head>
		<body>
			<h1>Bukti Terima Uang — <?php echo esc_html( (string) ( $store['store_name'] ?? 'Sagara Baja' ) ); ?></h1>
			<?php if ( $is_void ) : ?>
			<div style="display:inline-block;padding:6px 22px;border:3px double #b91c1c;border-radius:6px;font-size:26px;font-weight:bold;letter-spacing:4px;color:#b91c1c;margin:10px 0 4px">BATAL</div>
			<p style="margin:4px 0;color:#b91c1c"><strong>Penjualan asal sudah dibatalkan<?php echo trim( (string) ( $sale['void_reason'] ?? '' ) ) !== '' ? ' — ' . esc_html( (string) $sale['void_reason'] ) : ''; ?>. Bukti bayar ini tidak berlaku.</strong></p>
			<?php endif; ?>
			<table>
				<tr><td>Nomor bukti bayar</td><td><strong><?php echo esc_html( (string) $payment['receipt_number'] ); ?></strong></td></tr>
				<tr><td>Tanggal</td><td><?php echo esc_html( $date ); ?></td></tr>
				<tr><td>Penjualan</td><td><?php echo esc_html( $sale['doc_number'] ); ?> (<?php echo esc_html( $sale['sale_date'] ); ?>)</td></tr>
				<tr><td>Pelanggan</td><td><?php echo esc_html( $customer['name'] ?? 'Umum' ); ?></td></tr>
				<tr><td>Marketing pembuat</td><td><?php echo esc_html( $marketing ); ?></td></tr>
				<tr><td>Kasir penerima</td><td><?php echo esc_html( $cashier ); ?></td></tr>
				<tr><td>Cara bayar</td><td><?php echo esc_html( PaymentMethod::label( (string) $payment['method'] ) ); ?><?php echo ! empty( $payment['reference'] ) ? ' — ref: ' . esc_html( (string) $payment['reference'] ) : ''; ?></td></tr>
				<tr><td>Jumlah diterima</td><td><strong>Rp <?php echo esc_html( number_format( $amount, 0, ',', '.' ) ); ?></strong> <?php echo $is_void ? '(penjualan dibatalkan)' : '(lunas)'; ?></td></tr>
			</table>
			<p style="font-size:13px;color:#475569;">Dokumen ini diterbitkan kasir saat pembayaran melunasi penjualan. Surat jalan diterbitkan sesudah bukti ini.</p>
			<script>window.print();</script>
		</body></html>
		<?php
		return (string) ob_get_clean();
	}
}

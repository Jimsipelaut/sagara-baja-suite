<?php
namespace SagaraBaja\Modules\Inventory\Frontend;

use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * StockFrontend — halaman Stok & Gudang front-end (Fase 2 Dashboard
 * Depan, pola E-Knowledge).
 *
 * Shortcode: [sb_stock]
 * Halaman otomatis: /stok/ (id tersimpan di option 'sb_stock_page_id',
 * dibuat idempoten via PageManager).
 *
 * Isi (cap lihat: sb_view_inventory — sama seperti InventoryAdmin):
 *   - daftar stok per gudang (nama + ukuran/ketebalan + warna kategori
 *     ketebalan pola ThicknessColorService + qty per gudang),
 *   - daftar stok menipis (vs min_stock, sumber sama dengan Dashboard),
 *   - kartu stok / mutasi terbaru (query sama dengan InventoryAdmin),
 *   - aksi tulis untuk pemegang sb_manage_inventory (cap yang sama
 *     dengan aksi tulis back office): transfer antar-gudang dan
 *     penyesuaian stok — keduanya memakai StockService yang sudah ada,
 *     tanpa service baru.
 *
 * Aksi tulis berjalan lewat admin-post.php dengan action berawalan
 * sb_fe_ dan redirect kembali ke /stok/ (BUKAN wp-admin).
 */
class StockFrontend {

	public const PAGE_SLUG   = 'stok';
	public const PAGE_OPTION = 'sb_stock_page_id';
	public const PAGE_TITLE  = 'Stok & Gudang — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_stock', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_stock_transfer', [ self::class, 'handleTransfer' ] );
		add_action( 'admin_post_sb_fe_stock_adjust',   [ self::class, 'handleAdjust' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_stock]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	// ── Data ─────────────────────────────────────────────────────────────────

	/**
	 * Gudang aktif (query sama dengan PosFrontend).
	 *
	 * @return array<int, array>
	 */
	public static function warehouses(): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1 ORDER BY id ASC",
			ARRAY_A
		);
	}

	/**
	 * Saldo stok per gudang, digabung nama barang + ketebalan + satuan
	 * + nama gudang. $warehouse_id = 0 berarti semua gudang.
	 *
	 * @return array<int, array>
	 */
	public static function stock_balances( int $warehouse_id = 0 ): array {
		global $wpdb;
		$sql = "SELECT b.product_id, b.warehouse_id, b.qty, p.sku, p.name AS product_name, p.thickness_mm, p.min_stock, u.code AS unit_code, w.name AS warehouse_name
				FROM {$wpdb->prefix}sb_stock_balances b
				LEFT JOIN {$wpdb->prefix}sb_products p ON p.id = b.product_id
				LEFT JOIN {$wpdb->prefix}sb_units u ON u.id = p.base_unit_id
				LEFT JOIN {$wpdb->prefix}sb_warehouses w ON w.id = b.warehouse_id";
		if ( $warehouse_id > 0 ) {
			$sql = $wpdb->prepare( $sql . ' WHERE b.warehouse_id = %d', $warehouse_id );
		}
		$sql .= ' ORDER BY w.name ASC, p.name ASC';
		return (array) $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Mutasi stok terbaru (query sama dengan kartu stok InventoryAdmin).
	 *
	 * @return array<int, array>
	 */
	public static function recent_moves( int $limit = 50 ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.*, p.sku, p.name AS product_name, w.name AS warehouse_name
				 FROM {$wpdb->prefix}sb_stock_moves m
				 LEFT JOIN {$wpdb->prefix}sb_products p ON m.product_id = p.id
				 LEFT JOIN {$wpdb->prefix}sb_warehouses w ON m.warehouse_id = w.id
				 ORDER BY m.id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Produk stok menipis — sumber yang sama dengan kartu Dashboard.
	 *
	 * @return array<int, array>
	 */
	public static function low_stock(): array {
		return DashboardFrontend::low_stock_products();
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_inventory' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat stok & gudang.' );
		}

		$warehouse_id = (int) ( $_GET['warehouse_id'] ?? 0 );
		$warehouses   = self::warehouses();
		$balances     = self::stock_balances( $warehouse_id );
		$low          = self::low_stock();
		$moves        = self::recent_moves();
		$can_manage   = current_user_can( 'sb_manage_inventory' );

		ob_start();
		?>
		<h2 style="margin:0 0 16px;font-size:24px;">Stok &amp; Gudang</h2>
		<?php if ( isset( $_GET['transferred'] ) ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Transfer stok berhasil dicatat.</div><?php endif; ?>
		<?php if ( isset( $_GET['adjusted'] ) ) : ?><div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 16px;margin-bottom:14px;">Penyesuaian stok berhasil dicatat.</div><?php endif; ?>

		<form method="get" style="margin-bottom:14px;font-size:14px;">
			<label>Gudang:
				<select name="warehouse_id" onchange="this.form.submit()" style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
					<option value="0">— Semua Gudang —</option>
					<?php foreach ( $warehouses as $w ) : ?>
						<option value="<?php echo esc_attr( (int) $w['id'] ); ?>" <?php echo $warehouse_id === (int) $w['id'] ? 'selected' : ''; ?>><?php echo esc_html( $w['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</form>

		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;margin-bottom:18px;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;">
					<th style="padding:12px;">SKU</th><th style="padding:12px;">Barang &amp; Ukuran</th><th style="padding:12px;">Ketebalan</th><th style="padding:12px;">Gudang</th><th style="padding:12px;">Stok</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $balances as $b ) : ?>
					<?php $tcolor = ThicknessColorService::for_thickness( $b['thickness_mm'] ?? null ); ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><strong><?php echo esc_html( $b['sku'] ?? '-' ); ?></strong></td>
						<td style="padding:12px;"><?php echo esc_html( $b['product_name'] ?? ( '#' . (int) $b['product_id'] ) ); ?></td>
						<td style="padding:12px;">
							<?php if ( isset( $b['thickness_mm'] ) && $b['thickness_mm'] !== null ) : ?>
								<?php echo esc_html( number_format( (float) $b['thickness_mm'], 1, ',', '.' ) ); ?> mm
								<?php if ( $tcolor ) : ?><span style="<?php echo esc_attr( ThicknessColorService::badge_style( $tcolor ) ); ?>"><?php echo esc_html( $tcolor['name'] ); ?></span><?php endif; ?>
							<?php else : ?>-<?php endif; ?>
						</td>
						<td style="padding:12px;"><?php echo esc_html( $b['warehouse_name'] ?? ( 'Gudang #' . (int) $b['warehouse_id'] ) ); ?></td>
						<td style="padding:12px;"><strong><?php echo esc_html( number_format( (float) $b['qty'], 2, ',', '.' ) ); ?></strong> <?php echo esc_html( $b['unit_code'] ?? '' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $balances ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada saldo stok.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>

		<h3 style="margin:0 0 10px;">Stok Menipis</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:6px 16px;margin-bottom:18px;">
			<?php if ( ! $low ) : ?>
				<p style="font-size:14px;color:#64748b;">Semua stok di atas batas minimum.</p>
			<?php else : ?>
				<?php foreach ( $low as $p ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( $p['name'] ); ?></strong> (<?php echo esc_html( $p['sku'] ); ?>) — sisa <?php echo esc_html( number_format( (float) $p['total_stock'], 2, ',', '.' ) ); ?> dari minimum <?php echo esc_html( number_format( (float) $p['min_stock'], 2, ',', '.' ) ); ?></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<?php if ( $can_manage ) : ?>
			<?php echo self::render_write_forms( $warehouses ); ?>
		<?php endif; ?>

		<h3 style="margin:0 0 10px;">Kartu Stok — Mutasi Terbaru</h3>
		<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow-x:auto;">
			<table style="width:100%;border-collapse:collapse;font-size:14px;">
				<thead><tr style="background:#f8fafc;text-align:left;">
					<th style="padding:12px;">Tanggal</th><th style="padding:12px;">Gudang</th><th style="padding:12px;">Barang</th><th style="padding:12px;">Tipe</th><th style="padding:12px;">Mutasi</th><th style="padding:12px;">Saldo Akhir</th><th style="padding:12px;">Keterangan</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $moves as $m ) : ?>
					<?php $delta = (float) $m['qty_change']; ?>
					<tr style="border-top:1px solid #e2e8f0;">
						<td style="padding:12px;"><?php echo esc_html( $m['move_date'] ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( $m['warehouse_name'] ?? '-' ); ?></td>
						<td style="padding:12px;"><?php echo esc_html( ( $m['sku'] ?? '' ) . ' — ' . ( $m['product_name'] ?? '-' ) ); ?></td>
						<td style="padding:12px;"><code><?php echo esc_html( $m['ref_type'] ); ?></code></td>
						<td style="padding:12px;color:<?php echo $delta >= 0 ? '#059669' : '#dc2626'; ?>;font-weight:600;"><?php echo esc_html( ( $delta > 0 ? '+' : '' ) . number_format( $delta, 2, ',', '.' ) ); ?></td>
						<td style="padding:12px;"><strong><?php echo esc_html( number_format( (float) $m['balance_after'], 2, ',', '.' ) ); ?></strong></td>
						<td style="padding:12px;"><?php echo esc_html( $m['notes'] ?? '-' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $moves ) : ?><tr><td colspan="7" style="padding:20px;text-align:center;color:#64748b;">Belum ada mutasi stok.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return self::wrap( ob_get_clean() );
	}

	/**
	 * Formulir transfer antar-gudang + penyesuaian stok.
	 * Hanya dirender untuk pemegang sb_manage_inventory.
	 *
	 * @param array<int, array> $warehouses
	 */
	private static function render_write_forms( array $warehouses ): string {
		$products = ( new ProductRepository() )->all();
		ob_start();
		echo MoneyFormat::script();
		?>
		<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;margin-bottom:18px;">
			<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">
				<h3 style="margin:0 0 12px;">Transfer Antar-Gudang</h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:grid;gap:10px;">
					<input type="hidden" name="action" value="sb_fe_stock_transfer">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_stock_transfer' ) ); ?>">
					<label style="font-size:13px;">Barang<br>
						<select name="product_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $products as $p ) : ?><option value="<?php echo esc_attr( (int) $p['id'] ); ?>"><?php echo esc_html( $p['sku'] . ' — ' . $p['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Dari Gudang<br>
						<select name="from_warehouse_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $warehouses as $w ) : ?><option value="<?php echo esc_attr( (int) $w['id'] ); ?>"><?php echo esc_html( $w['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Ke Gudang<br>
						<select name="to_warehouse_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $warehouses as $w ) : ?><option value="<?php echo esc_attr( (int) $w['id'] ); ?>"><?php echo esc_html( $w['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Qty<br><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="qty" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Keterangan<br><input type="text" name="notes" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<button type="submit" style="padding:11px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-weight:600;cursor:pointer;">Transfer Stok</button>
				</form>
			</div>
			<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">
				<h3 style="margin:0 0 12px;">Penyesuaian Stok</h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:grid;gap:10px;">
					<input type="hidden" name="action" value="sb_fe_stock_adjust">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_stock_adjust' ) ); ?>">
					<label style="font-size:13px;">Barang<br>
						<select name="product_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $products as $p ) : ?><option value="<?php echo esc_attr( (int) $p['id'] ); ?>"><?php echo esc_html( $p['sku'] . ' — ' . $p['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Gudang<br>
						<select name="warehouse_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $warehouses as $w ) : ?><option value="<?php echo esc_attr( (int) $w['id'] ); ?>"><?php echo esc_html( $w['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Arah<br>
						<select name="direction" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<option value="in">Masuk (+)</option>
							<option value="out">Keluar (−)</option>
						</select></label>
					<label style="font-size:13px;">Qty<br><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="qty" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Keterangan (wajib)<br><input type="text" name="notes" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<button type="submit" style="padding:11px;background:#fff;border:1px solid #2563eb;color:#2563eb;border-radius:6px;font-weight:600;cursor:pointer;">Simpan Penyesuaian</button>
				</form>
			</div>
		</div>
		<?php
		return ob_get_clean();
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
			<div style="font-size:40px;margin-bottom:12px;">📦</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Stok &amp; Gudang — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat stok per gudang, kartu stok, dan stok menipis.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Handler admin-post (front-end) ───────────────────────────────────────

	public static function handleTransfer(): void {
		if ( ! current_user_can( 'sb_manage_inventory' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_stock_transfer' );
		try {
			( new StockService( $GLOBALS['wpdb'] ) )->transfer_stock(
				(int) ( $_POST['product_id'] ?? 0 ),
				(int) ( $_POST['from_warehouse_id'] ?? 0 ),
				(int) ( $_POST['to_warehouse_id'] ?? 0 ),
				MoneyFormat::parse_post_decimal( $_POST['qty'] ?? 0 ),
				null,
				sanitize_text_field( $_POST['notes'] ?? '' ) ?: null,
				get_current_user_id()
			);
			wp_safe_redirect( self::page_url() . '?transferred=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal transfer stok: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleAdjust(): void {
		if ( ! current_user_can( 'sb_manage_inventory' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_stock_adjust' );
		$product_id   = (int) ( $_POST['product_id'] ?? 0 );
		$warehouse_id = (int) ( $_POST['warehouse_id'] ?? 0 );
		$qty          = MoneyFormat::parse_post_decimal( $_POST['qty'] ?? 0 );
		$direction    = sanitize_text_field( $_POST['direction'] ?? 'in' );
		$notes        = sanitize_text_field( $_POST['notes'] ?? '' );
		try {
			$stock = new StockService( $GLOBALS['wpdb'] );
			if ( $direction === 'out' ) {
				$stock->deduct_stock( $product_id, $warehouse_id, $qty, 'manual_adjustment', null, null, 0, $notes, get_current_user_id() );
			} else {
				$stock->add_stock( $product_id, $warehouse_id, $qty, 'manual_adjustment', null, null, 0, $notes, get_current_user_id() );
			}
			wp_safe_redirect( self::page_url() . '?adjusted=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal penyesuaian stok: ' . $e->getMessage() ) );
		}
		exit;
	}
}

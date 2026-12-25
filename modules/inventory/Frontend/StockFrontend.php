<?php
namespace SagaraBaja\Modules\Inventory\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Inventory\Repositories\MasterDataRepository;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Inventory\Services\StockOpnameService;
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
 *     tanpa service baru,
 *   - tab Stock Opname (0.17.52): pemegang sb_manage_inventory
 *     (Gudang/Owner/Admin) membuat draf hitung fisik; persetujuan
 *     hanya pemegang sb_approve_stock_opname (Owner/Admin) dan
 *     memposting selisih lewat StockOpnameService::approve().
 *
 * Aksi tulis berjalan lewat admin-post.php dengan action berawalan
 * sb_fe_ dan redirect kembali ke /stok/ (BUKAN wp-admin).
 */
class StockFrontend {

	public const PAGE_SLUG   = 'stok';
	public const PAGE_OPTION = 'sb_stock_page_id';
	public const PAGE_TITLE  = 'Stok & Gudang';

	public static function register(): void {
		add_shortcode( 'sb_stock', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_fe_stock_transfer', [ self::class, 'handleTransfer' ] );
		add_action( 'admin_post_sb_fe_stock_adjust',   [ self::class, 'handleAdjust' ] );
		add_action( 'wp_ajax_sb_fe_stock_transfer',    [ self::class, 'ajaxTransfer' ] );
		add_action( 'wp_ajax_sb_fe_stock_adjust',      [ self::class, 'ajaxAdjust' ] );
		// Fase 3: master data (produk, kategori, satuan, konversi, gudang).
		add_action( 'admin_post_sb_fe_product_save',   [ self::class, 'handleProductSave' ] );
		add_action( 'wp_ajax_sb_fe_product_save',      [ self::class, 'ajaxProductSave' ] );
		add_action( 'admin_post_sb_fe_product_delete', [ self::class, 'handleProductDelete' ] );
		add_action( 'wp_ajax_sb_fe_product_delete',    [ self::class, 'ajaxProductDelete' ] );
		add_action( 'admin_post_sb_fe_master_save',    [ self::class, 'handleMasterSave' ] );
		add_action( 'wp_ajax_sb_fe_master_save',       [ self::class, 'ajaxMasterSave' ] );
		add_action( 'admin_post_sb_fe_master_delete',  [ self::class, 'handleMasterDelete' ] );
		add_action( 'wp_ajax_sb_fe_master_delete',     [ self::class, 'ajaxMasterDelete' ] );
		// 0.17.52: stock opname (draf + persetujuan).
		add_action( 'admin_post_sb_fe_opname_create',  [ self::class, 'handleOpnameCreate' ] );
		add_action( 'wp_ajax_sb_fe_opname_create',     [ self::class, 'ajaxOpnameCreate' ] );
		add_action( 'admin_post_sb_fe_opname_approve', [ self::class, 'handleOpnameApprove' ] );
		add_action( 'wp_ajax_sb_fe_opname_approve',    [ self::class, 'ajaxOpnameApprove' ] );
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
			"SELECT id, code, name, address, is_active, created_at FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1 ORDER BY id ASC",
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
		SyncEngine::enqueue();
		$params = self::current_params();
		return AppShell::page( 'stok', 'stock', $params, self::render_fragment( $params ) );
	}

	/**
	 * Konteks halaman saat ini dari query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function current_params(): array {
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'stok' ) );
		return [
			'view'         => sanitize_text_field( wp_unslash( $_GET['view'] ?? '' ) ) === 'master' ? 'master' : '',
			'tab'          => in_array( $tab, [ 'stok', 'mutasi', 'opname' ], true ) ? $tab : 'stok',
			'master_tab'   => sanitize_key( wp_unslash( $_GET['master_tab'] ?? 'products' ) ),
			'product_edit' => (int) ( $_GET['product_edit'] ?? 0 ),
			'master_edit'  => (int) ( $_GET['master_edit'] ?? 0 ),
			'warehouse_id' => (int) ( $_GET['warehouse_id'] ?? 0 ),
			'grade' => sanitize_text_field( wp_unslash( $_GET['grade'] ?? '' ) ),
		];
	}

	/**
	 * Tab modul Stok (Fase 3.1): Stok | Mutasi | Master Data — master
	 * data bukan lagi tombol terpisah di halaman operasional.
	 */
	private static function render_tabs( string $active, int $warehouse_id = 0 ): string {
		$base = [ 'view' => '', 'tab' => 'stok', 'master_tab' => 'products', 'product_edit' => 0, 'master_edit' => 0, 'warehouse_id' => $warehouse_id ];
		return AppShell::tabs(
			[
				[
					'key'    => 'stok',
					'label'  => 'Stok',
					'url'    => $warehouse_id > 0 ? add_query_arg( 'warehouse_id', $warehouse_id, self::page_url() ) : self::page_url(),
					'params' => $base,
				],
				[
					'key'    => 'mutasi',
					'label'  => 'Mutasi',
					'url'    => add_query_arg( 'tab', 'mutasi', self::page_url() ),
					'params' => array_merge( $base, [ 'tab' => 'mutasi' ] ),
				],
				[
					'key'    => 'opname',
					'label'  => 'Hitung Stok (Opname)',
					'url'    => add_query_arg( 'tab', 'opname', self::page_url() ),
					'params' => array_merge( $base, [ 'tab' => 'opname' ] ),
				],
				[
					'key'    => 'master',
					'label'  => 'Master Data',
					'url'    => add_query_arg( 'view', 'master', self::page_url() ),
					'params' => array_merge( $base, [ 'view' => 'master' ] ),
				],
			],
			$active
		);
	}

	/**
	 * Fragmen modul 'stock' untuk mesin sinkron (Fase 3).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( 'sb_view_inventory' ) ) {
			return self::render_denied_view( 'Akun Anda tidak memiliki wewenang melihat stok & gudang.' );
		}
		if ( ( $params['view'] ?? '' ) === 'master' ) {
			return self::render_master_inner( $params );
		}
		return self::render_main_inner( $params );
	}

	/**
	 * Isi utama halaman stok (Fase 3.1): kepala halaman + tab, lalu isi
	 * tab aktif — Stok (saldo, stok menipis, form tulis) atau Mutasi
	 * (kartu stok). Master data adalah tab ketiga (render_master_inner).
	 *
	 * @param array<string,mixed> $params
	 */
	private static function render_main_inner( array $params ): string {
		$warehouse_id = (int) ( $params['warehouse_id'] ?? 0 );
		$tab          = (string) ( $params['tab'] ?? 'stok' );
		$head         = AppShell::head( 'Stok & Gudang', self::page_url() )
			. self::render_tabs( in_array( $tab, [ 'mutasi', 'opname' ], true ) ? $tab : 'stok', $warehouse_id );
		if ( $tab === 'mutasi' ) {
			return $head . self::render_moves_section();
		}
		if ( $tab === 'opname' ) {
			return $head . self::render_opname_section();
		}
		return $head . self::render_stock_section( $params );
	}

	/**
	 * Tab Stok: filter gudang, saldo per gudang, stok menipis, form tulis.
	 *
	 * @param array<string,mixed> $params
	 */
	private static function render_stock_section( array $params ): string {
		$warehouse_id = (int) ( $params['warehouse_id'] ?? 0 );
		$warehouses   = self::warehouses();
		global $wpdb; $grade = ThicknessColorService::valid_grade( $wpdb, (string) ( $params['grade'] ?? '' ) );
		$balances = array_values( array_filter( self::stock_balances( $warehouse_id ), static function ( $b ) use ( $grade ) {
			if ( $grade === '' ) return true;
			if ( $grade === 'none' ) return ! isset( $b['thickness_mm'] ) || $b['thickness_mm'] === null;
			return isset( $b['thickness_mm'] ) && $b['thickness_mm'] !== null && abs( (float) $b['thickness_mm'] - (float) $grade ) < 0.001;
		} ) );
		$low          = self::low_stock();
		$can_manage   = current_user_can( 'sb_manage_inventory' );

		ob_start();
		?>
		<?php if ( isset( $_GET['transferred'] ) ) : ?><div class="sb-notice sb-notice-success">Transfer stok berhasil dicatat.</div><?php endif; ?>
		<?php if ( isset( $_GET['adjusted'] ) ) : ?><div class="sb-notice sb-notice-success">Penyesuaian stok berhasil dicatat.</div><?php endif; ?>

		<form method="get" class="sb-filterbar" data-sb-nav-form>
			<input type="hidden" name="tab" value="stok">
			<label>Gudang:
				<select name="warehouse_id" onchange="this.form.submit()">
					<option value="0">— Semua Gudang —</option>
					<?php foreach ( $warehouses as $w ) : ?>
						<option value="<?php echo esc_attr( (int) $w['id'] ); ?>" <?php echo $warehouse_id === (int) $w['id'] ? 'selected' : ''; ?>><?php echo esc_html( $w['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php global $wpdb; echo ThicknessColorService::grade_select_html( $wpdb, $grade ); ?>
		</form>

		<div class="sb-table-wrap sb-section">
			<table>
				<thead><tr>
					<th>SKU</th><th>Barang &amp; Ukuran</th><th>Ketebalan</th><th>Gudang</th><th>Stok</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $balances as $b ) : ?>
					<?php $tcolor = ThicknessColorService::for_thickness( $b['thickness_mm'] ?? null ); ?>
					<tr>
						<td><strong><?php echo esc_html( $b['sku'] ?? '-' ); ?></strong></td>
						<td><?php echo esc_html( $b['product_name'] ?? ( '#' . (int) $b['product_id'] ) ); ?></td>
						<td>
							<?php if ( isset( $b['thickness_mm'] ) && $b['thickness_mm'] !== null ) : ?>
								<?php echo esc_html( number_format( (float) $b['thickness_mm'], 1, ',', '.' ) ); ?> mm
								<?php if ( $tcolor ) : ?><span style="<?php echo esc_attr( ThicknessColorService::badge_style( $tcolor ) ); ?>"><?php echo esc_html( $tcolor['name'] ); ?></span><?php endif; ?>
							<?php else : ?>-<?php endif; ?>
						</td>
						<td><?php echo esc_html( $b['warehouse_name'] ?? ( 'Gudang #' . (int) $b['warehouse_id'] ) ); ?></td>
						<td><strong><?php echo esc_html( MoneyFormat::qty( (float) $b['qty'] ) ); ?></strong> <?php echo esc_html( $b['unit_code'] ?? '' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $balances ) : ?><tr><td colspan="5" style="padding:20px;text-align:center;color:#64748b;">Belum ada stok tercatat. Barang dan stok awal ditambah lewat Master Data → Barang, atau impor CSV.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>

		<h3>Stok Menipis</h3>
		<div class="sb-card sb-section" style="padding-top:6px;padding-bottom:6px;">
			<?php if ( ! $low ) : ?>
				<p style="font-size:14px;color:#64748b;">Semua stok di atas batas minimum.</p>
			<?php else : ?>
				<?php foreach ( $low as $p ) : ?>
					<p style="font-size:14px;border-bottom:1px dashed #e2e8f0;padding:8px 0;margin:0;"><strong><?php echo esc_html( $p['name'] ); ?></strong> (<?php echo esc_html( $p['sku'] ); ?>) — sisa <?php echo esc_html( MoneyFormat::qty( (float) $p['total_stock'] ) ); ?> dari minimum <?php echo esc_html( MoneyFormat::qty( (float) $p['min_stock'] ) ); ?></p>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<?php if ( $can_manage ) : ?>
			<?php echo self::render_write_forms( $warehouses ); ?>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Tab Mutasi: kartu stok — mutasi terbaru semua gudang.
	 */
	private static function render_moves_section(): string {
		$moves = self::recent_moves();
		// T-01 (0.17.23): kolom nilai kartu stok = qty × Harga
		// Pokok — hanya pemegang sb_view_stock_value (Owner/
		// Admin/Keuangan). Untuk peran lain datanya dibuang di
		// server sebelum render, bukan sekadar disembunyikan.
		$can_value = current_user_can( Capabilities::VIEW_STOCK_VALUE );
		if ( ! $can_value ) {
			foreach ( $moves as &$m ) {
				unset( $m['value_change'], $m['balance_value_after'] );
			}
			unset( $m );
		}

		ob_start();
		?>
		<h3>Kartu Stok — Mutasi Terbaru</h3>
		<div class="sb-table-wrap">
			<table>
				<thead><tr>
					<th>Tanggal</th><th>Gudang</th><th>Barang</th><th>Tipe</th><th>Mutasi</th><th>Saldo Akhir</th><?php if ( $can_value ) : ?><th>Nilai Mutasi</th><th>Saldo Nilai</th><?php endif; ?><th>Keterangan</th>
				</tr></thead>
				<tbody>
				<?php foreach ( $moves as $m ) : ?>
					<?php $delta = (float) $m['qty_change']; ?>
					<tr>
						<td><?php echo esc_html( $m['move_date'] ); ?></td>
						<td><?php echo esc_html( $m['warehouse_name'] ?? '-' ); ?></td>
						<td><?php echo esc_html( ( $m['sku'] ?? '' ) . ' — ' . ( $m['product_name'] ?? '-' ) ); ?></td>
						<td><code><?php echo esc_html( $m['ref_type'] ); ?></code></td>
						<td style="color:<?php echo $delta >= 0 ? '#059669' : '#dc2626'; ?>;font-weight:600;"><?php echo esc_html( ( $delta > 0 ? '+' : '' ) . MoneyFormat::qty( $delta ) ); ?></td>
						<td><strong><?php echo esc_html( MoneyFormat::qty( (float) $m['balance_after'] ) ); ?></strong></td>
						<?php if ( $can_value ) : ?>
						<td><?php echo isset( $m['value_change'] ) && $m['value_change'] !== null && $m['value_change'] !== '' ? esc_html( MoneyFormat::rupiah( (int) $m['value_change'] ) ) : '—'; ?></td>
						<td><?php echo isset( $m['balance_value_after'] ) && $m['balance_value_after'] !== null && $m['balance_value_after'] !== '' ? esc_html( MoneyFormat::rupiah( (int) $m['balance_value_after'] ) ) : '—'; ?></td>
						<?php endif; ?>
						<td><?php echo esc_html( $m['notes'] ?? '-' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $moves ) : ?><tr><td colspan="<?php echo $can_value ? 9 : 7; ?>" style="padding:20px;text-align:center;color:#64748b;">Belum ada barang masuk/keluar. Mutasi muncul otomatis setiap ada penjualan, pembelian, atau penyesuaian stok.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}


	/**
	 * Tab Stock Opname (0.17.52): daftar draf/disetujui + form
	 * draf hitung fisik (sb_manage_inventory) + tombol persetujuan
	 * (sb_approve_stock_opname, Owner/Admin). Qty sistem TIDAK
	 * dikirim form — dihitung server saat draf dibuat
	 * (processOpnameCreate), jadi tidak bisa dimanipulasi dari POST.
	 */
	private static function render_opname_section(): string {
		$can_create  = current_user_can( Capabilities::MANAGE_INVENTORY );
		$can_approve = current_user_can( Capabilities::APPROVE_STOCK_OPNAME );
		$service     = new StockOpnameService( $GLOBALS['wpdb'] );
		$opnames     = $service->list_opnames();
		$warehouses  = self::warehouses();
		$products    = ( new ProductRepository() )->all();
		ob_start();
		echo MoneyFormat::script();
		?>
		<h3>Hitung Stok Fisik (Opname)</h3>
		<p style="color:#475569;font-size:14px;margin:0 0 12px;">Hitung barang di rak, isi jumlah aslinya, sistem mencatat selisihnya. Selisih baru mengubah stok setelah disetujui Owner/Admin.</p>
		<p style="font-size:14px;color:#64748b;">Hitung fisik barang di satu gudang, simpan sebagai draf, lalu Owner/Admin menyetujui — selisihnya baru menyesuaikan stok (berjurnal) sesudah disetujui. Draf belum mengubah stok apa pun.</p>
		<?php if ( isset( $_GET['opname_created'] ) ) : ?><div class="sb-notice sb-notice-success">Draf hitung stok berhasil dibuat — menunggu persetujuan Owner/Admin.</div><?php endif; ?>
		<?php if ( isset( $_GET['opname_approved'] ) ) : ?><div class="sb-notice sb-notice-success">Hitung stok disetujui — selisih sudah menyesuaikan stok.</div><?php endif; ?>

		<?php if ( $can_create ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="display:grid;gap:10px;">
			<input type="hidden" name="action" value="sb_fe_opname_create">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_opname_create' ) ); ?>">
			<h3 style="margin:0;">Mulai Hitung Stok</h3>
			<label style="font-size:13px;">Gudang<br>
				<select name="warehouse_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
					<?php foreach ( $warehouses as $w ) : ?><option value="<?php echo esc_attr( (int) $w['id'] ); ?>"><?php echo esc_html( $w['name'] ); ?></option><?php endforeach; ?>
				</select></label>
			<div class="sb-table-wrap"><table>
				<thead><tr><th>Barang</th><th>Qty Fisik Terhitung</th><th>Catatan Baris</th></tr></thead>
				<tbody>
				<?php for ( $i = 0; $i < 10; $i++ ) : ?>
					<tr>
						<td><select name="product_id[]" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:6px;">
							<option value="0">— kosong —</option>
							<?php foreach ( $products as $p ) : ?><option value="<?php echo esc_attr( (int) $p['id'] ); ?>"><?php echo esc_html( $p['sku'] . ' — ' . $p['name'] ); ?></option><?php endforeach; ?>
						</select></td>
						<td><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="physical_qty[]" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
						<td><input type="text" name="item_notes[]" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:6px;"></td>
					</tr>
				<?php endfor; ?>
				</tbody>
			</table></div>
			<label style="font-size:13px;">Catatan Opname<br><input type="text" name="notes" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;" placeholder="mis. Opname akhir bulan"></label>
			<button type="submit" class="sb-btn">Simpan Hasil Hitungan</button>
		</form>
		<?php endif; ?>

		<h3>Riwayat Hitung Stok</h3>
		<div class="sb-table-wrap"><table>
			<thead><tr><th>No. Opname</th><th>Gudang</th><th>Status</th><th>Baris</th><th>Total Selisih</th><th>Rincian Selisih</th><?php if ( $can_approve ) : ?><th>Persetujuan</th><?php endif; ?></tr></thead>
			<tbody>
			<?php foreach ( $opnames as $o ) : ?>
				<?php $detail = $service->get_opname( (int) $o['id'] ); ?>
				<tr>
					<td><strong><?php echo esc_html( $o['opname_number'] ); ?></strong><?php if ( ! empty( $o['notes'] ) ) : ?><br><span style="color:#64748b;font-size:12px;"><?php echo esc_html( $o['notes'] ); ?></span><?php endif; ?></td>
					<td><?php echo esc_html( $o['warehouse_name'] ?? ( 'Gudang #' . (int) $o['warehouse_id'] ) ); ?></td>
					<td><?php echo esc_html( $o['status'] === 'approved' ? 'Disetujui' : 'Draf — menunggu persetujuan' ); ?></td>
					<td><?php echo esc_html( (string) (int) $o['item_count'] ); ?></td>
					<td><?php echo esc_html( MoneyFormat::qty( (float) $o['total_diff'] ) ); ?></td>
					<td><?php foreach ( (array) ( $detail['items'] ?? [] ) as $it ) : ?><?php if ( (float) $it['diff_qty'] !== 0.0 ) : ?><div style="font-size:13px;"><?php echo esc_html( ( $it['sku'] ?? '' ) . ' — ' . ( $it['product_name'] ?? '' ) . ': sistem ' . MoneyFormat::qty( (float) $it['system_qty'] ) . ', fisik ' . MoneyFormat::qty( (float) $it['physical_qty'] ) . ' (selisih ' . ( (float) $it['diff_qty'] > 0 ? '+' : '' ) . MoneyFormat::qty( (float) $it['diff_qty'] ) . ')' ); ?></div><?php endif; ?><?php endforeach; ?></td>
					<?php if ( $can_approve ) : ?><td>
						<?php if ( $o['status'] === 'draft' ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Setujui opname <?php echo esc_attr( $o['opname_number'] ); ?>? Selisih akan menyesuaikan stok dan berjurnal.">
							<input type="hidden" name="action" value="sb_fe_opname_approve">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_opname_approve' ) ); ?>">
							<input type="hidden" name="opname_id" value="<?php echo esc_attr( (int) $o['id'] ); ?>">
							<button type="submit" class="sb-btn">Setujui</button>
						</form>
						<?php else : ?><span style="color:#64748b;font-size:12px;">sudah disetujui</span><?php endif; ?>
					</td><?php endif; ?>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $opnames ) : ?><tr><td colspan="<?php echo $can_approve ? 7 : 6; ?>" style="padding:20px;text-align:center;color:#64748b;">Belum pernah hitung stok. Mulai dari formulir di atas: pilih gudang, isi jumlah fisik tiap barang, lalu simpan.</td></tr><?php endif; ?>
			</tbody>
		</table></div>
		<?php
		return (string) ob_get_clean();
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
			<div class="sb-card">
				<h3>Transfer Antar-Gudang</h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:grid;gap:10px;">
					<input type="hidden" name="action" value="sb_fe_stock_transfer">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_stock_transfer' ) ); ?>">
					<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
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
					<button type="submit" class="sb-btn">Transfer Stok</button>
				</form>
			</div>
			<div class="sb-card">
				<h3>Penyesuaian Stok</h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form style="display:grid;gap:10px;">
					<input type="hidden" name="action" value="sb_fe_stock_adjust">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_stock_adjust' ) ); ?>">
					<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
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
					<label style="font-size:13px;">Alasan Penyesuaian (wajib, tercatat audit + jurnal selisih)<br><input type="text" name="notes" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<button type="submit" class="sb-btn sb-btn-secondary">Simpan Penyesuaian</button>
				</form>
			</div>
		</div>
		<?php
		return ob_get_clean();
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
			<div style="font-size:40px;margin-bottom:12px;">📦</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Stok &amp; Gudang — <?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun staf Anda untuk melihat stok per gudang, kartu stok, dan stok menipis.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── Proses (dipakai jalur admin-post & AJAX) ─────────────────────────────

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processTransfer( array $post ): array {
		( new StockService( $GLOBALS['wpdb'] ) )->transfer_stock(
			(int) ( $post['product_id'] ?? 0 ),
			(int) ( $post['from_warehouse_id'] ?? 0 ),
			(int) ( $post['to_warehouse_id'] ?? 0 ),
			MoneyFormat::parse_post_decimal( $post['qty'] ?? 0 ),
			null,
			sanitize_text_field( $post['notes'] ?? '' ) ?: null,
			get_current_user_id(),
			sanitize_text_field( $post['idempotency_key'] ?? '' ) ?: null
		);
		return [ 'message' => 'Transfer stok berhasil dicatat.' ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processAdjust( array $post ): array {
		$product_id   = (int) ( $post['product_id'] ?? 0 );
		$warehouse_id = (int) ( $post['warehouse_id'] ?? 0 );
		$qty          = MoneyFormat::parse_post_decimal( $post['qty'] ?? 0 );
		$direction    = sanitize_text_field( $post['direction'] ?? 'in' );
		// T7 (0.17.17): alasan penyesuaian WAJIB dan penyesuaian
		// berjurnal selisih terhadap Persediaan — ditegakkan di
		// StockService::adjust_stock() untuk semua jalur.
		$reason       = sanitize_text_field( $post['notes'] ?? '' );
		$stock        = new StockService( $GLOBALS['wpdb'] );
		$stock->adjust_stock( $product_id, $warehouse_id, $direction === 'out' ? 'out' : 'in', $qty, $reason, get_current_user_id(), null, false, 'manual_adjustment', null, sanitize_text_field( $post['idempotency_key'] ?? '' ) ?: null );
		return [ 'message' => 'Penyesuaian stok berhasil dicatat.' ];
	}


	/**
	 * Buat draf opname dari form tab Opname (0.17.52). Qty sistem
	 * dibaca server dari saldo gudang terpilih — nilai sistem dari
	 * POST (bila ada) sengaja diabaikan.
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processOpnameCreate( array $post ): array {
		$warehouse_id = (int) ( $post['warehouse_id'] ?? 0 );
		$product_ids  = (array) ( $post['product_id'] ?? [] );
		$physical     = (array) ( $post['physical_qty'] ?? [] );
		$item_notes   = (array) ( $post['item_notes'] ?? [] );
		$balances     = [];
		foreach ( self::stock_balances( $warehouse_id ) as $b ) {
			$balances[ (int) $b['product_id'] ] = (float) $b['qty'];
		}
		$items = [];
		foreach ( $product_ids as $i => $pid ) {
			$pid = (int) $pid;
			if ( $pid <= 0 ) {
				continue;
			}
			$raw = $physical[ $i ] ?? '';
			if ( $raw === '' || $raw === null ) {
				throw new \InvalidArgumentException( 'Qty fisik wajib diisi untuk setiap barang opname yang dipilih.' );
			}
			$items[] = [
				'product_id'   => $pid,
				'system_qty'   => $balances[ $pid ] ?? 0.0,
				'physical_qty' => MoneyFormat::parse_post_decimal( $raw ),
				'notes'        => sanitize_text_field( $item_notes[ $i ] ?? '' ) ?: null,
			];
		}
		$id = ( new StockOpnameService( $GLOBALS['wpdb'] ) )->create_draft(
			$warehouse_id,
			$items,
			sanitize_text_field( $post['notes'] ?? '' ) ?: null,
			get_current_user_id()
		);
		return [ 'message' => 'Draf hitung stok berhasil dibuat — menunggu persetujuan Owner/Admin.', 'opname_id' => $id, 'frag_params' => [ 'tab' => 'opname' ] ];
	}

	/**
	 * Setujui draf opname (0.17.52) — gerbang cap
	 * sb_approve_stock_opname dijaga handler; service memposting
	 * selisih + menolak persetujuan kedua.
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processOpnameApprove( array $post ): array {
		( new StockOpnameService( $GLOBALS['wpdb'] ) )->approve( (int) ( $post['opname_id'] ?? 0 ), get_current_user_id() );
		return [ 'message' => 'Hitung stok disetujui — selisih sudah menyesuaikan stok.', 'frag_params' => [ 'tab' => 'opname' ] ];
	}

	/**
	 * Data produk dari kiriman form master barang.
	 *
	 * @param array<string,mixed> $post
	 * @return array<string,mixed>
	 */
	public static function product_data_from_post( array $post ): array {
		return [
			'sku'                  => sanitize_text_field( $post['sku'] ?? '' ),
			'barcode'              => sanitize_text_field( $post['barcode'] ?? '' ),
			'name'                 => sanitize_text_field( $post['name'] ?? '' ),
			'category_id'          => (int) ( $post['category_id'] ?? 0 ),
			'base_unit_id'         => (int) ( $post['base_unit_id'] ?? 0 ),
			'thickness_mm'         => sanitize_text_field( $post['thickness_mm'] ?? '' ),
			'cost_price'           => MoneyFormat::parse_post_money( $post['cost_price'] ?? 0 ),
			'sell_price_retail'    => MoneyFormat::parse_post_money( $post['sell_price_retail'] ?? 0 ),
			'sell_price_wholesale' => MoneyFormat::parse_post_money( $post['sell_price_wholesale'] ?? 0 ),
			'sell_price_project'   => MoneyFormat::parse_post_money( $post['sell_price_project'] ?? 0 ),
			'min_stock'            => MoneyFormat::parse_post_decimal( $post['min_stock'] ?? 0 ),
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processProductSave( array $post ): array {
		$product_id = (int) ( $post['product_id'] ?? 0 );
		$data       = self::product_data_from_post( $post );
		$repo       = new ProductRepository();
		// 0.17.61/0.17.90: harga modal hanya Ramdan (Owner) isi/ubah.
		// Peran lain: kunci cost_price DIBUANG (bukan dikirim nilai
		// lama) agar repository tidak mengira modal diubah.
		if ( ! current_user_can( Capabilities::MANAGE_COST_PRICE ) ) {
			if ( $product_id > 0 ) {
				unset( $data['cost_price'] );
			} else {
				$data['cost_price'] = 0;
			}
		}
		if ( $product_id > 0 ) {
			unset( $data['sku'] ); // SKU tidak bisa diubah (sama seperti wp-admin).
			$repo->update( $product_id, $data );
			$message = 'Barang berhasil diubah.';
		} else {
			$repo->create( $data );
			$message = 'Barang baru berhasil ditambahkan.';
		}
		return [ 'message' => $message, 'frag_params' => [ 'view' => 'master', 'master_tab' => 'products', 'product_edit' => 0 ] ];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processProductDelete( array $post ): array {
		( new ProductRepository() )->delete( (int) ( $post['product_id'] ?? 0 ) );
		return [ 'message' => 'Barang berhasil dihapus permanen.' ];
	}

	/**
	 * Simpan master data generik (kategori/satuan/konversi/gudang).
	 *
	 * @param array<string,mixed> $post
	 * @return array{message:string, frag_params:array<string,mixed>}
	 */
	public static function processMasterSave( array $post ): array {
		$entity = sanitize_key( $post['entity'] ?? '' );
		$id     = (int) ( $post['master_id'] ?? 0 );
		$repo   = new MasterDataRepository();
		switch ( $entity ) {
			case 'category':
				$name      = sanitize_text_field( $post['name'] ?? '' );
				$parent_id = (int) ( $post['parent_id'] ?? 0 );
				if ( $id > 0 ) {
					$repo->update_category( $id, $name, $parent_id );
				} else {
					$repo->create_category( $name, $parent_id );
				}
				$tab = 'categories';
				break;
			case 'unit':
				$code = sanitize_text_field( $post['code'] ?? '' );
				$name = sanitize_text_field( $post['name'] ?? '' );
				if ( $id > 0 ) {
					$repo->update_unit( $id, $code, $name );
				} else {
					$repo->create_unit( $code, $name );
				}
				$tab = 'units';
				break;
			case 'conversion':
				$repo->save_conversion(
					$id,
					(int) ( $post['product_id'] ?? 0 ),
					(int) ( $post['from_unit_id'] ?? 0 ),
					(int) ( $post['to_unit_id'] ?? 0 ),
					MoneyFormat::parse_post_decimal( $post['multiplier'] ?? 0 )
				);
				$tab = 'conversions';
				break;
			case 'warehouse':
				$code    = sanitize_text_field( $post['code'] ?? '' );
				$name    = sanitize_text_field( $post['name'] ?? '' );
				$address = sanitize_textarea_field( $post['address'] ?? '' );
				if ( $id > 0 ) {
					$repo->update_warehouse( $id, $code, $name, $address, ! empty( $post['is_active'] ) );
				} else {
					$repo->create_warehouse( $code, $name, $address );
				}
				$tab = 'warehouses';
				break;
			case 'vehicle':
				$v_repo = new VehicleRepository();
				$name   = sanitize_text_field( $post['name'] ?? '' );
				$type   = sanitize_text_field( $post['type'] ?? '' );
				$plate  = sanitize_text_field( $post['plate_no'] ?? '' );
				if ( $id > 0 ) {
					$v_repo->update( $id, $name, $type, $plate, ! empty( $post['is_active'] ) );
				} else {
					$v_repo->create( $name, $type, $plate );
				}
				$tab = 'vehicles';
				break;
			default:
				throw new \InvalidArgumentException( 'Jenis master data tidak dikenal.' );
		}
		return [
			'message'     => 'Master data berhasil disimpan.',
			'frag_params' => [ 'view' => 'master', 'master_tab' => $tab, 'master_edit' => 0 ],
		];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{message:string}
	 */
	public static function processMasterDelete( array $post ): array {
		$entity = sanitize_key( $post['entity'] ?? '' );
		$id     = (int) ( $post['master_id'] ?? 0 );
		$repo   = new MasterDataRepository();
		switch ( $entity ) {
			case 'category':
				$repo->delete_category( $id );
				break;
			case 'unit':
				$repo->delete_unit( $id );
				break;
			case 'conversion':
				$repo->delete_conversion( $id );
				break;
			case 'warehouse':
				$repo->delete_warehouse( $id );
				break;
			case 'vehicle':
				( new VehicleRepository() )->delete( $id );
				break;
			default:
				throw new \InvalidArgumentException( 'Jenis master data tidak dikenal.' );
		}
		return [ 'message' => 'Master data berhasil dihapus.' ];
	}

	// ── Render master data ───────────────────────────────────────────────────

	/**
	 * @param array<string,mixed> $params
	 */
	private static function render_master_inner( array $params ): string {
		$tab = (string) ( $params['master_tab'] ?? 'products' );
		if ( ! in_array( $tab, [ 'products', 'categories', 'units', 'conversions', 'warehouses', 'vehicles' ], true ) ) {
			$tab = 'products';
		}
		$can_products = current_user_can( Capabilities::MANAGE_PRODUCTS );
		$can_master   = current_user_can( Capabilities::MANAGE_INVENTORY );
		$tabs = [
			'products'    => 'Barang',
			'categories'  => 'Kategori',
			'units'       => 'Satuan',
			'conversions' => 'Konversi Satuan',
			'warehouses'  => 'Gudang',
			'vehicles'    => 'Kendaraan',
		];

		ob_start();
		echo MoneyFormat::script();
		echo AppShell::head( 'Stok & Gudang', self::page_url(), 'Master Data' );
		echo self::render_tabs( 'master' );
		?>
		<div class="sb-pills">
			<?php foreach ( $tabs as $key => $label ) : ?>
				<a class="sb-pill<?php echo $tab === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => $key ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'master', 'tab' => 'stok', 'master_tab' => $key, 'product_edit' => 0, 'master_edit' => 0, 'warehouse_id' => 0 ] ); ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</div>
		<?php
		if ( $tab === 'products' ) {
			echo self::render_master_products( (int) ( $params['product_edit'] ?? 0 ), $can_products );
		} else {
			echo self::render_master_generic( $tab, (int) ( $params['master_edit'] ?? 0 ), $can_master );
		}
		return (string) ob_get_clean();
	}

	private static function render_master_products( int $edit_id, bool $can_manage ): string {
		$repo       = new ProductRepository();
		$products   = $repo->all();
		$editing    = $edit_id > 0 ? $repo->find_by_id( $edit_id ) : null;
		$master     = new MasterDataRepository();
		$categories = $master->list_categories();
		$units      = $master->list_units();

		ob_start();
		?>
		<?php if ( $can_manage ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section">
				<input type="hidden" name="action" value="sb_fe_product_save">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_product_save' ) ); ?>">
				<input type="hidden" name="product_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">
				<h3 style="margin:0 0 12px;font-size:16px;"><?php echo $editing ? 'Ubah Barang' : 'Tambah Barang'; ?></h3>
				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;">
					<label style="font-size:13px;">SKU<br><input type="text" name="sku" value="<?php echo esc_attr( (string) ( $editing['sku'] ?? '' ) ); ?>" <?php echo $editing ? 'readonly' : 'required'; ?> style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;<?php echo $editing ? 'background:#f8fafc;' : ''; ?>"></label>
					<label style="font-size:13px;">Barcode<br><input type="text" name="barcode" value="<?php echo esc_attr( (string) ( $editing['barcode'] ?? '' ) ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Nama Barang<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Kategori<br>
						<select name="category_id" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<option value="0">— Tanpa kategori —</option>
							<?php foreach ( $categories as $c ) : ?><option value="<?php echo esc_attr( (int) $c['id'] ); ?>" <?php echo $editing && (int) ( $editing['category_id'] ?? 0 ) === (int) $c['id'] ? 'selected' : ''; ?>><?php echo esc_html( $c['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<label style="font-size:13px;">Satuan Dasar<br>
						<select name="base_unit_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
							<?php foreach ( $units as $u ) : ?><option value="<?php echo esc_attr( (int) $u['id'] ); ?>" <?php echo $editing && (int) $editing['base_unit_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?php echo esc_html( $u['code'] . ' — ' . $u['name'] ); ?></option><?php endforeach; ?>
						</select></label>
					<div style="grid-column:1/-1;font-size:12px;color:#64748b;">Barang langsung bisa dijual di POS dalam satuan dasar ini tanpa konversi. Untuk menjual dalam satuan lain (mis. ikat), simpan barang dulu lalu atur pengalinya di <a href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => 'conversions' ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'master', 'tab' => 'stok', 'master_tab' => 'conversions', 'product_edit' => 0, 'master_edit' => 0, 'warehouse_id' => 0 ] ); ?>>Konversi Satuan</a>.</div>
					<label style="font-size:13px;">Ketebalan (mm)<br><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="thickness_mm" value="<?php echo esc_attr( $editing && $editing['thickness_mm'] !== null ? MoneyFormat::decimal( (float) $editing['thickness_mm'], 1 ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php if ( current_user_can( Capabilities::MANAGE_COST_PRICE ) ) : ?><label style="font-size:13px;">Harga Modal (Rp) — hanya Ramdan, satu-satunya modal/HPP barang ini; mengubahnya menjurnal selisih nilai stok<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="cost_price" value="<?php echo esc_attr( $editing ? MoneyFormat::rupiah( (int) round( ProductRepository::effectiveCost( $editing ) ) ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label><?php endif; ?>
					<label style="font-size:13px;">Harga Retail (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="sell_price_retail" value="<?php echo esc_attr( $editing ? MoneyFormat::rupiah( (int) $editing['sell_price_retail'] ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Harga Grosir (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="sell_price_wholesale" value="<?php echo esc_attr( $editing ? MoneyFormat::rupiah( (int) $editing['sell_price_wholesale'] ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Harga Proyek (Rp)<br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="sell_price_project" value="<?php echo esc_attr( $editing ? MoneyFormat::rupiah( (int) $editing['sell_price_project'] ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<label style="font-size:13px;">Stok Minimum<br><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="min_stock" value="<?php echo esc_attr( $editing ? MoneyFormat::qty( (float) $editing['min_stock'] ) : '' ); ?>" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
				</div>
				<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Simpan Barang</button>
				<?php if ( $editing ) : ?><a href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => 'products' ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'master', 'tab' => 'stok', 'master_tab' => 'products', 'product_edit' => 0, 'master_edit' => 0, 'warehouse_id' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal ubah</a><?php endif; ?></p>
			</form>
		<?php endif; ?>
		<div class="sb-table-wrap">
			<table>
				<thead><tr><th>SKU</th><th>Nama</th><th>Kategori</th><th>Satuan</th><th>Harga Retail</th><th>Stok Total</th><?php if ( $can_manage ) : ?><th>Aksi</th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $products as $p ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $p['sku'] ); ?></strong></td>
						<td><?php echo esc_html( $p['name'] ); ?></td>
						<td><?php echo esc_html( (string) ( $p['category_name'] ?? '-' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $p['unit_code'] ?? '' ) ); ?></td>
						<td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) $p['sell_price_retail'] ) ); ?></td>
						<td><?php echo esc_html( MoneyFormat::qty( (float) ( $p['total_stock'] ?? 0 ) ) ); ?></td>
						<?php if ( $can_manage ) : ?>
							<td style="white-space:nowrap;">
								<a href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => 'products', 'product_edit' => (int) $p['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'master', 'tab' => 'stok', 'master_tab' => 'products', 'product_edit' => (int) $p['id'], 'master_edit' => 0, 'warehouse_id' => 0 ] ); ?>>Ubah</a>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Hapus permanen barang ini? Hanya bisa bila belum ada riwayat stok/penjualan/pembelian." style="display:inline;margin-left:8px;">
									<input type="hidden" name="action" value="sb_fe_product_delete">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_product_delete' ) ); ?>">
									<input type="hidden" name="product_id" value="<?php echo esc_attr( (int) $p['id'] ); ?>">
									<button type="submit" style="background:none;border:none;color:#dc2626;cursor:pointer;padding:0;font-size:14px;">Hapus</button>
								</form>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $products ) : ?><tr><td colspan="7" style="padding:20px;text-align:center;color:#64748b;">Belum ada barang. Tambahkan barang pertama lewat formulir di atas, atau impor daftar barang dari CSV.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_master_generic( string $tab, int $edit_id, bool $can_manage ): string {
		$repo       = new MasterDataRepository();
		$units      = $repo->list_units();
		$unit_names = [];
		foreach ( $units as $u ) {
			$unit_names[ (int) $u['id'] ] = $u['code'];
		}
		$entity = [ 'categories' => 'category', 'units' => 'unit', 'conversions' => 'conversion', 'warehouses' => 'warehouse', 'vehicles' => 'vehicle' ][ $tab ];
		$editing = null;
		$rows = [];
		if ( $tab === 'categories' ) {
			$rows    = $repo->list_categories();
			$editing = $edit_id > 0 ? $repo->find_category( $edit_id ) : null;
		} elseif ( $tab === 'units' ) {
			$rows    = $units;
			$editing = $edit_id > 0 ? $repo->find_unit( $edit_id ) : null;
		} elseif ( $tab === 'conversions' ) {
			$rows    = $repo->list_conversions();
			$editing = $edit_id > 0 ? $repo->find_conversion( $edit_id ) : null;
		} elseif ( $tab === 'warehouses' ) {
			$rows    = $repo->list_warehouses();
			$editing = $edit_id > 0 ? $repo->find_warehouse( $edit_id ) : null;
		} else { // vehicles
			$vehicles = new VehicleRepository();
			$rows     = $vehicles->list();
			$editing  = $edit_id > 0 ? $vehicles->find( $edit_id ) : null;
		}
		$products = $tab === 'conversions' ? ( new ProductRepository() )->all() : [];

		ob_start();
		?>
		<?php if ( $can_manage ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form class="sb-card sb-section" style="max-width:640px;">
				<input type="hidden" name="action" value="sb_fe_master_save">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_master_save' ) ); ?>">
				<input type="hidden" name="entity" value="<?php echo esc_attr( $entity ); ?>">
				<input type="hidden" name="master_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">
				<h3 style="margin:0 0 12px;font-size:16px;"><?php echo $editing ? 'Ubah' : 'Tambah'; ?> <?php echo esc_html( [ 'categories' => 'Kategori', 'units' => 'Satuan', 'conversions' => 'Konversi', 'warehouses' => 'Gudang', 'vehicles' => 'Kendaraan' ][ $tab ] ); ?></h3>
				<div style="display:grid;gap:10px;">
					<?php if ( $tab === 'categories' ) : ?>
						<label style="font-size:13px;">Nama Kategori<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Kategori Induk<br>
							<select name="parent_id" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
								<option value="0">— Tanpa induk —</option>
								<?php foreach ( $rows as $c ) : ?><?php if ( ! $editing || (int) $c['id'] !== (int) $editing['id'] ) : ?><option value="<?php echo esc_attr( (int) $c['id'] ); ?>" <?php echo $editing && (int) ( $editing['parent_id'] ?? 0 ) === (int) $c['id'] ? 'selected' : ''; ?>><?php echo esc_html( $c['name'] ); ?></option><?php endif; ?><?php endforeach; ?>
							</select></label>
					<?php elseif ( $tab === 'units' ) : ?>
						<label style="font-size:13px;">Kode Satuan<br><input type="text" name="code" value="<?php echo esc_attr( (string) ( $editing['code'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Nama Satuan<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php elseif ( $tab === 'conversions' ) : ?>
						<label style="font-size:13px;">Berlaku untuk Produk (kosong = semua produk)<br>
							<select name="product_id" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
								<option value="0">— Global (semua produk) —</option>
								<?php foreach ( $products as $p ) : ?><option value="<?php echo esc_attr( (int) $p['id'] ); ?>" <?php echo $editing && (int) ( $editing['product_id'] ?? 0 ) === (int) $p['id'] ? 'selected' : ''; ?>><?php echo esc_html( $p['sku'] . ' — ' . $p['name'] ); ?></option><?php endforeach; ?>
							</select></label>
						<label style="font-size:13px;">Dari Satuan<br>
							<select name="from_unit_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
								<?php foreach ( $units as $u ) : ?><option value="<?php echo esc_attr( (int) $u['id'] ); ?>" <?php echo $editing && (int) $editing['from_unit_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?php echo esc_html( $u['code'] . ' — ' . $u['name'] ); ?></option><?php endforeach; ?>
							</select></label>
						<label style="font-size:13px;">Ke Satuan<br>
							<select name="to_unit_id" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;">
								<?php foreach ( $units as $u ) : ?><option value="<?php echo esc_attr( (int) $u['id'] ); ?>" <?php echo $editing && (int) $editing['to_unit_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?php echo esc_html( $u['code'] . ' — ' . $u['name'] ); ?></option><?php endforeach; ?>
							</select></label>
						<label style="font-size:13px;">Pengali (1 satuan asal = sekian satuan tujuan)<br><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="multiplier" value="<?php echo esc_attr( $editing ? MoneyFormat::qty( (float) $editing['multiplier'] ) : '' ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
					<?php elseif ( $tab === 'warehouses' ) : ?>
						<label style="font-size:13px;">Kode Gudang<br><input type="text" name="code" value="<?php echo esc_attr( (string) ( $editing['code'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Nama Gudang<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Alamat<br><textarea name="address" rows="2" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"><?php echo esc_textarea( (string) ( $editing['address'] ?? '' ) ); ?></textarea></label>
						<?php if ( $editing ) : ?><label style="font-size:13px;"><input type="checkbox" name="is_active" value="1" <?php echo (int) ( $editing['is_active'] ?? 1 ) === 1 ? 'checked' : ''; ?>> Gudang aktif</label><?php endif; ?>
					<?php else : // vehicles ?>
						<label style="font-size:13px;">Nama Kendaraan<br><input type="text" name="name" value="<?php echo esc_attr( (string) ( $editing['name'] ?? '' ) ); ?>" required style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Jenis Kendaraan<br><input type="text" name="type" value="<?php echo esc_attr( (string) ( $editing['type'] ?? '' ) ); ?>" placeholder="mis. Truk, Pickup" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<label style="font-size:13px;">Nomor Plat<br><input type="text" name="plate_no" value="<?php echo esc_attr( (string) ( $editing['plate_no'] ?? '' ) ); ?>" required placeholder="mis. B 9413 FUD" style="width:100%;padding:9px;border:1px solid #cbd5e1;border-radius:6px;"></label>
						<?php if ( $editing ) : ?><label style="font-size:13px;"><input type="checkbox" name="is_active" value="1" <?php echo (int) ( $editing['is_active'] ?? 1 ) === 1 ? 'checked' : ''; ?>> Kendaraan aktif</label><?php endif; ?>
					<?php endif; ?>
				</div>
				<p style="margin:14px 0 0;"><button type="submit" class="sb-btn">Simpan</button>
				<?php if ( $editing ) : ?><a href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => $tab ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'master', 'tab' => 'stok', 'master_tab' => $tab, 'product_edit' => 0, 'master_edit' => 0, 'warehouse_id' => 0 ] ); ?> style="margin-left:10px;font-size:14px;">Batal ubah</a><?php endif; ?></p>
			</form>
		<?php endif; ?>
		<div class="sb-table-wrap">
			<table>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td>
							<?php if ( $tab === 'categories' ) : ?>
								<strong><?php echo esc_html( $r['name'] ); ?></strong> <span style="color:#64748b;">(<?php echo esc_html( $r['slug'] ); ?>)</span>
							<?php elseif ( $tab === 'units' ) : ?>
								<strong><?php echo esc_html( $r['code'] ); ?></strong> — <?php echo esc_html( $r['name'] ); ?>
							<?php elseif ( $tab === 'conversions' ) : ?>
								1 <?php echo esc_html( $unit_names[ (int) $r['from_unit_id'] ] ?? ( '#' . (int) $r['from_unit_id'] ) ); ?> = <?php echo esc_html( MoneyFormat::qty( (float) $r['multiplier'] ) ); ?> <?php echo esc_html( $unit_names[ (int) $r['to_unit_id'] ] ?? ( '#' . (int) $r['to_unit_id'] ) ); ?>
								<span style="color:#64748b;"><?php echo $r['product_id'] ? '· khusus produk #' . (int) $r['product_id'] : '· global'; ?></span>
							<?php elseif ( $tab === 'warehouses' ) : ?>
								<strong><?php echo esc_html( $r['code'] ); ?></strong> — <?php echo esc_html( $r['name'] ); ?> <span style="color:#64748b;"><?php echo esc_html( (string) ( $r['address'] ?? '' ) ); ?> · <?php echo (int) ( $r['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif'; ?></span>
							<?php else : // vehicles ?>
								<strong><?php echo esc_html( $r['name'] ); ?></strong> — <?php echo esc_html( $r['plate_no'] ); ?> <span style="color:#64748b;"><?php echo esc_html( (string) ( $r['type'] ?? '' ) ); ?> · <?php echo (int) ( $r['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif'; ?></span>
							<?php endif; ?>
						</td>
						<?php if ( $can_manage ) : ?>
							<td style="white-space:nowrap;text-align:right;">
								<a href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => $tab, 'master_edit' => (int) $r['id'] ], self::page_url() ) ); ?>"<?php echo SyncEngine::nav_attrs( [ 'view' => 'master', 'tab' => 'stok', 'master_tab' => $tab, 'product_edit' => 0, 'master_edit' => (int) $r['id'], 'warehouse_id' => 0 ] ); ?>>Ubah</a>
								<?php if ( current_user_can( Capabilities::DELETE_MASTER ) ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-sb-form data-sb-confirm="Hapus data ini?" style="display:inline;margin-left:8px;">
									<input type="hidden" name="action" value="sb_fe_master_delete">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'sb_master_delete' ) ); ?>">
									<input type="hidden" name="entity" value="<?php echo esc_attr( $entity ); ?>">
									<input type="hidden" name="master_id" value="<?php echo esc_attr( (int) $r['id'] ); ?>">
									<button type="submit" style="background:none;border:none;color:#dc2626;cursor:pointer;padding:0;font-size:14px;">Hapus</button>
								</form>
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="2" style="padding:20px;text-align:center;color:#64748b;">Belum ada data.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── Handler admin-post (front-end, fallback tanpa JavaScript) ────────────

	public static function handleTransfer(): void {
		if ( ! current_user_can( 'sb_manage_inventory' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_stock_transfer' );
		try {
			self::processTransfer( $_POST );
			wp_safe_redirect( self::page_url() . '?transferred=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal transfer stok: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleAdjust(): void {
		if ( ! current_user_can( 'sb_manage_inventory' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_stock_adjust' );
		try {
			self::processAdjust( $_POST );
			wp_safe_redirect( self::page_url() . '?adjusted=1' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal penyesuaian stok: ' . $e->getMessage() ) );
		}
		exit;
	}

	public static function handleProductSave(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PRODUCTS ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_product_save' );
		try {
			self::processProductSave( $_POST );
			wp_safe_redirect( add_query_arg( [ 'view' => 'master', 'master_tab' => 'products' ], self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleProductDelete(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PRODUCTS ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_product_delete' );
		try {
			self::processProductDelete( $_POST );
			wp_safe_redirect( add_query_arg( [ 'view' => 'master', 'master_tab' => 'products' ], self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleMasterSave(): void {
		if ( ! current_user_can( Capabilities::MANAGE_INVENTORY ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_master_save' );
		try {
			$result = self::processMasterSave( $_POST );
			wp_safe_redirect( add_query_arg( [ 'view' => 'master', 'master_tab' => $result['frag_params']['master_tab'] ?? 'products' ], self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public static function handleMasterDelete(): void {
		// SEDANG Tema 6 (0.17.34): hapus master hanya Owner/Admin
		// (sb_delete_master), bukan Gudang.
		if ( ! current_user_can( Capabilities::DELETE_MASTER ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_master_delete' );
		try {
			self::processMasterDelete( $_POST );
			wp_safe_redirect( add_query_arg( [ 'view' => 'master' ], self::page_url() ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}


	public static function handleOpnameCreate(): void {
		if ( ! current_user_can( Capabilities::MANAGE_INVENTORY ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_opname_create' );
		try {
			self::processOpnameCreate( $_POST );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal membuat draf opname: ' . $e->getMessage() ) );
		}
		wp_safe_redirect( add_query_arg( [ 'tab' => 'opname', 'opname_created' => '1' ], self::page_url() ) );
		exit;
	}

	public static function handleOpnameApprove(): void {
		if ( ! current_user_can( Capabilities::APPROVE_STOCK_OPNAME ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_opname_approve' );
		try {
			self::processOpnameApprove( $_POST );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal menyetujui opname: ' . $e->getMessage() ) );
		}
		wp_safe_redirect( add_query_arg( [ 'tab' => 'opname', 'opname_approved' => '1' ], self::page_url() ) );
		exit;
	}

	// ── Handler AJAX (tanpa reload, Fase 3) ──────────────────────────────────

	public static function ajaxTransfer(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_INVENTORY, 'sb_stock_transfer', static fn (): array => self::processTransfer( $_POST ), 'stock' );
	}

	public static function ajaxAdjust(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_INVENTORY, 'sb_stock_adjust', static fn (): array => self::processAdjust( $_POST ), 'stock' );
	}

	public static function ajaxProductSave(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_PRODUCTS, 'sb_product_save', static fn (): array => self::processProductSave( $_POST ), 'stock' );
	}

	public static function ajaxProductDelete(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_PRODUCTS, 'sb_product_delete', static fn (): array => self::processProductDelete( $_POST ), 'stock' );
	}

	public static function ajaxMasterSave(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_INVENTORY, 'sb_master_save', static fn (): array => self::processMasterSave( $_POST ), 'stock' );
	}

	public static function ajaxMasterDelete(): void {
		SyncEngine::handle_ajax( Capabilities::DELETE_MASTER, 'sb_master_delete', static fn (): array => self::processMasterDelete( $_POST ), 'stock' );
	}

	public static function ajaxOpnameCreate(): void {
		SyncEngine::handle_ajax( Capabilities::MANAGE_INVENTORY, 'sb_opname_create', static fn (): array => self::processOpnameCreate( $_POST ), 'stock' );
	}

	public static function ajaxOpnameApprove(): void {
		SyncEngine::handle_ajax( Capabilities::APPROVE_STOCK_OPNAME, 'sb_opname_approve', static fn (): array => self::processOpnameApprove( $_POST ), 'stock' );
	}
}

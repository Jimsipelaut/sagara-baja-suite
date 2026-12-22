<?php
namespace SagaraBaja\Modules\Dashboard\Frontend;

use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Modules\Accounting\Services\PeriodService;
use SagaraBaja\Modules\Accounting\Services\ReportService;
use SagaraBaja\Core\Frontend\SelfTestFrontend;
use SagaraBaja\Core\Frontend\FlowMapFrontend;
use SagaraBaja\Modules\Sales\Services\SalesTargetService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * DashboardFrontend — Dashboard Depan (Fase 1, pola E-Knowledge).
 *
 * Shortcode: [sb_dashboard]
 * Halaman otomatis: /dashboard/ (id tersimpan di option
 * 'sb_dashboard_page_id', dibuat idempoten via PageManager).
 *
 * Isi: sapaan + nama toko, tile jalan pintas per peran/capability
 * user — Kasir (POS), Marketing (Penjualan/Pembelian/Katalog),
 * Owner/Admin (semua modul + Pengaturan), Katalog Produk, dan
 * Stock Opname untuk pengelola/persetuju stok (tile modul
 * yang halaman front-end-nya belum ada tampil nonaktif "Segera"), dan
 * ringkasan sesuai peran:
 *   - penjualan hari ini (sb_view_sales / sb_access_dashboard),
 *   - stok menipis vs min_stock (sb_view_inventory),
 *   - shift kasir aktif milik user (sb_manage_shifts).
 *
 * Tamu (belum login) hanya melihat ajakan login — pola PosFrontend.
 */
class DashboardFrontend {

	public const PAGE_SLUG   = 'dashboard';
	public const PAGE_OPTION = 'sb_dashboard_page_id';
	public const PAGE_TITLE  = 'Dashboard';

	public static function register(): void {
		add_shortcode( 'sb_dashboard', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
		add_action( 'admin_post_sb_sales_target_save', [ self::class, 'handleTargetSave' ] );
	}

	/**
	 * Simpan target Marketing (hanya Ramdan, sb_manage_sales_target).
	 *
	 * @param array<string,mixed> $post
	 * @return array progres target tersimpan
	 */
	public static function processTargetSave( array $post ): array {
		if ( ! current_user_can( Capabilities::MANAGE_SALES_TARGET ) ) {
			throw new \RuntimeException( 'Hanya Ramdan (Owner) yang mengatur target penjualan Marketing.' );
		}
		$user_id = (int) ( $post['marketing_user_id'] ?? 0 );
		$period  = isset( $post['period'] ) ? sanitize_text_field( wp_unslash( $post['period'] ) ) : date( 'Y-m' );
		return ( new SalesTargetService() )->setTarget(
			$user_id,
			$period,
			max( 0, MoneyFormat::parse_post_money( $post['target_amount'] ?? 0 ) ),
			max( 0.0, min( 100.0, (float) str_replace( ',', '.', (string) ( $post['bonus_percent'] ?? 0 ) ) ) ),
			get_current_user_id()
		);
	}

	public static function handleTargetSave(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SALES_TARGET ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}
		check_admin_referer( 'sb_sales_target_save_action', 'sb_sales_target_nonce' );
		try {
			self::processTargetSave( $_POST );
			$args = [ 'target_saved' => '1' ];
		} catch ( \Throwable $e ) {
			$args = [ 'target_error' => $e->getMessage() ];
		}
		wp_safe_redirect( add_query_arg( $args, self::page_url() ) );
		exit;
	}

	/**
	 * Blok target penjualan (0.17.62): Marketing melihat progres
	 * punya sendiri; Ramdan melihat semua Marketing + form atur
	 * target/bonus per bulan.
	 */
	public static function render_sales_target_section( ?string $period = null ): string {
		$period   = $period !== null && preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $period ) ? $period : date( 'Y-m' );
		$service  = new SalesTargetService();
		$is_ramdan = current_user_can( Capabilities::MANAGE_SALES_TARGET );
		$marketing = current_user_can( Capabilities::CREATE_SALES ) && ! current_user_can( Capabilities::PROCESS_SALE ) && ! current_user_can( 'manage_options' );
		if ( ! $is_ramdan && ! $marketing ) {
			return '';
		}
		$rows = [];
		if ( $is_ramdan ) {
			$users = function_exists( 'get_users' ) ? get_users( [ 'role' => 'sb_marketing', 'orderby' => 'display_name', 'order' => 'ASC' ] ) : [];
			foreach ( (array) $users as $u ) {
				$rows[] = [ 'name' => (string) ( $u->display_name ?? $u->user_login ?? ( '#' . (int) $u->ID ) ), 'progress' => $service->progress( (int) $u->ID, $period ) ];
			}
		} else {
			$rows[] = [ 'name' => 'Target Saya', 'progress' => $service->progress( get_current_user_id(), $period ) ];
		}
		ob_start();
		?>
		<div class="sb-card" style="margin:20px 0;">
			<h3 style="margin:0 0 6px;font-size:18px;">🎯 Target Penjualan <?php echo esc_html( $period ); ?></h3>
			<p style="margin:0 0 14px;color:#64748b;font-size:14px;">Marketing tidak dapat komisi — gaji + target. Bonus = persen dari kelebihan penjualan LUNAS di atas target, masuk gaji bulan ini.</p>
			<?php if ( isset( $_GET['target_saved'] ) ) : ?><div class="sb-notice sb-notice-success">Target tersimpan.</div><?php endif; ?>
			<?php if ( isset( $_GET['target_error'] ) ) : ?><div class="sb-notice sb-notice-error"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['target_error'] ) ) ); ?></div><?php endif; ?>
			<?php if ( ! $rows ) : ?>
				<p style="margin:0;color:#64748b;font-size:14px;">Belum ada akun Marketing.</p>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : $pr = $row['progress']; ?>
				<div style="border-top:1px solid #e2e8f0;padding:12px 0;">
					<div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;font-size:15px;">
						<strong><?php echo esc_html( $row['name'] ); ?></strong>
						<span><?php echo esc_html( MoneyFormat::rupiah( $pr['achieved'] ) ); ?> / <?php echo esc_html( $pr['target'] > 0 ? MoneyFormat::rupiah( $pr['target'] ) : 'target belum diatur' ); ?><?php echo $pr['target'] > 0 ? ' (' . esc_html( number_format( $pr['percent'], 1, ',', '.' ) ) . '%)' : ''; ?></span>
					</div>
					<?php if ( $pr['target'] > 0 ) : ?>
						<div style="height:10px;background:#e2e8f0;border-radius:6px;margin:8px 0;overflow:hidden;"><div style="height:100%;width:<?php echo esc_attr( (string) min( 100, $pr['percent'] ) ); ?>%;background:<?php echo $pr['exceeded'] ? '#059669' : '#2563eb'; ?>;"></div></div>
						<div style="font-size:14px;color:#475569;"><?php echo $pr['exceeded']
							? esc_html( 'Target terlampaui ' . MoneyFormat::rupiah( $pr['excess'] ) . ' — bonus ' . MoneyFormat::rupiah( $pr['bonus_due'] ) . ' masuk gaji bulan ini.' )
							: esc_html( 'Kurang ' . MoneyFormat::rupiah( $pr['remaining'] ) . ' lagi (penjualan lunas). Bonus bila terlampaui: ' . rtrim( rtrim( number_format( $pr['bonus_percent'], 2, ',', '.' ), '0' ), ',' ) . '% dari kelebihan.' ); ?></div>
					<?php endif; ?>
					<?php if ( $is_ramdan ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:end;">
							<input type="hidden" name="action" value="sb_sales_target_save">
							<?php wp_nonce_field( 'sb_sales_target_save_action', 'sb_sales_target_nonce' ); ?>
							<input type="hidden" name="marketing_user_id" value="<?php echo esc_attr( (string) $pr['user_id'] ); ?>">
							<label style="font-size:13px;display:grid;gap:4px;">Bulan
								<input type="month" name="period" value="<?php echo esc_attr( $period ); ?>" required style="padding:9px;border:1px solid #cbd5e1;border-radius:8px;min-height:44px;">
							</label>
							<label style="font-size:13px;display:grid;gap:4px;">Target (Rp)
								<input type="text" inputmode="numeric" data-sb-money name="target_amount" value="<?php echo esc_attr( 'Rp ' . number_format( $pr['target'], 0, ',', '.' ) ); ?>" style="padding:9px;border:1px solid #cbd5e1;border-radius:8px;min-height:44px;">
							</label>
							<label style="font-size:13px;display:grid;gap:4px;">Bonus dari kelebihan (%)
								<input type="text" inputmode="decimal" name="bonus_percent" value="<?php echo esc_attr( rtrim( rtrim( number_format( $pr['bonus_percent'], 2, ',', '.' ), '0' ), ',' ) ); ?>" style="padding:9px;border:1px solid #cbd5e1;border-radius:8px;min-height:44px;">
							</label>
							<button type="submit" class="sb-btn sb-btn-primary" style="min-height:44px;">Simpan Target</button>
						</form>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public static function ensure_page(): int {
		$page_id = PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_dashboard]', self::PAGE_OPTION );
		if ( $page_id > 0 ) {
			self::ensure_front_page( $page_id );
		}
		return $page_id;
	}

	/**
	 * Halaman depan situs = Dashboard (instruksi user, 0.15.1).
	 *
	 * Root situs sebelumnya tertuju ke Kasir POS (ensure_pos_page lama
	 * memasang POS sebagai beranda). Kini beranda adalah Dashboard:
	 * atur `show_on_front` = 'page' dan `page_on_front` = halaman
	 * Dashboard ini — idempoten, hanya menulis bila belum menunjuk ke
	 * halaman Dashboard ini.
	 */
	public static function ensure_front_page( int $page_id ): void {
		if ( (int) get_option( 'page_on_front', 0 ) !== $page_id ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $page_id );
		}
	}

	/**
	 * Jaring pengaman instalasi yang sudah aktif sebelum 0.9.0:
	 * buat halaman sekali saat option belum terisi.
	 */
	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	// ── Definisi tile ────────────────────────────────────────────────────────

	/**
	 * Tile menu untuk user saat ini. Setiap tile:
	 * {key, label, icon, desc, url|null} — url null berarti halaman
	 * front-end modul itu belum ada (fase berikutnya), tile nonaktif.
	 * Tile hanya muncul bila user memegang salah satu capability-nya.
	 *
	 * @return array<int, array{key:string,label:string,icon:string,desc:string,url:?string}>
	 */
	public static function tiles_for_current_user(): array {
		$all = [
			[
				'key'   => 'pos',
				'label' => 'Kasir (POS)',
				'icon'  => '🧾',
				'desc'  => 'Jual barang, terima pembayaran, cetak nota',
				'caps'  => [ 'sb_access_pos', 'sb_process_sale', 'sb_create_sales' ],
				'url'   => home_url( '/pos/' ),
			],
			[
				'key'   => 'terima-uang',
				'label' => 'Terima Uang',
				'icon'  => '💵',
				'desc'  => 'Antrean penjualan belum bayar — terima uang & cetak nota/invoice',
				'caps'  => [ 'sb_process_sale' ],
				'url'   => add_query_arg( 'antrean', '1', PageManager::page_url( 'sb_sales_page_id', 'penjualan' ) ),
			],
			[
				'key'   => 'penjualan',
				'label' => 'Penjualan',
				'icon'  => '🛒',
				'desc'  => 'Daftar penjualan, cetak invoice & surat jalan',
				'caps'  => [ 'sb_view_sales' ],
				'url'   => PageManager::page_url( 'sb_sales_page_id', 'penjualan' ),
			],
			[
				'key'   => 'stok',
				'label' => 'Stok & Gudang',
				'icon'  => '📦',
				'desc'  => 'Sisa stok, hitung fisik, pindah antar gudang',
				'caps'  => [ 'sb_view_inventory' ],
				'url'   => PageManager::page_url( 'sb_stock_page_id', 'stok' ),
			],
			[
				'key'   => 'katalog',
				'label' => 'Katalog Produk',
				'icon'  => '🏷️',
				'desc'  => 'Daftar barang, SKU, ketebalan & harga bertingkat',
				'caps'  => [ 'sb_view_inventory' ],
				'url'   => add_query_arg( [ 'view' => 'master', 'master_tab' => 'products' ], PageManager::page_url( 'sb_stock_page_id', 'stok' ) ),
			],
			[
				'key'   => 'opname',
				'label' => 'Hitung Stok (Opname)',
				'icon'  => '🔍',
				'desc'  => 'Cocokkan stok di rak dengan catatan sistem',
				'caps'  => [ 'sb_manage_inventory', 'sb_approve_stock_opname' ],
				'url'   => add_query_arg( 'tab', 'opname', PageManager::page_url( 'sb_stock_page_id', 'stok' ) ),
			],
			[
				'key'   => 'pembelian',
				'label' => 'Pembelian',
				'icon'  => '🚚',
				'desc'  => 'Pesan barang ke supplier & terima barang datang',
				'caps'  => [ 'sb_view_purchasing' ],
				'url'   => PageManager::page_url( 'sb_purchasing_page_id', 'pembelian' ),
			],
			[
				'key'   => 'laba',
				'label' => 'Laba Kotor & Bersih',
				'icon'  => '📈',
				'desc'  => 'Laba bulan ini (hanya kasir & Owner)',
				'caps'  => [ 'sb_view_profit' ],
				'url'   => add_query_arg( 'report', 'labarugi', PageManager::page_url( 'sb_reports_page_id', 'laporan' ) ),
			],
			[
				'key'   => 'pembukuan',
				'label' => 'Pembukuan & Laporan',
				'icon'  => '📊',
				'desc'  => 'Jurnal, kas & bank, laporan keuangan',
				'caps'  => [ 'sb_view_accounting', 'sb_view_financial_reports' ],
				'url'   => PageManager::page_url( 'sb_reports_page_id', 'laporan' ),
			],
			[
				'key'   => 'karyawan',
				'label' => 'Karyawan & Absensi',
				'icon'  => '👥',
				'desc'  => 'Data karyawan, absensi, izin & cuti',
				'caps'  => [ 'sb_view_employees', 'sb_record_attendance' ],
				'url'   => PageManager::page_url( 'sb_hr_page_id', 'karyawan' ),
			],
			[
				'key'   => 'scan',
				'label' => 'Scan Absensi',
				'icon'  => '📱',
				'desc'  => 'Absen masuk & pulang dari HP',
				'caps'  => [ 'sb_record_attendance' ],
				'url'   => PageManager::page_url( 'sb_scan_page_id', 'scan-absensi' ),
			],
			[
				'key'   => 'penggajian',
				'label' => 'Penggajian',
				'icon'  => '💰',
				'desc'  => 'Lembur, kasbon, proses & slip gaji',
				'caps'  => [ 'sb_view_payroll' ],
				'url'   => PageManager::page_url( 'sb_payroll_page_id', 'penggajian' ),
			],
			[
				'key'   => 'pengaturan',
				'label' => 'Pengaturan',
				'icon'  => '⚙️',
				'desc'  => 'Nama, alamat, telepon & aturan toko',
				'caps'  => [ 'sb_manage_settings' ],
				'url'   => PageManager::page_url( 'sb_settings_page_id', 'pengaturan' ),
			],
			[
				// 0.17.63: Uji Otomatis hanya Owner/Admin
				// (sb_run_self_test) — halaman depan /uji-otomatis/
				// (Admin terkunci dari wp-admin).
				'key'   => 'uji-otomatis',
				'label' => 'Uji Otomatis',
				'icon'  => '✅',
				'desc'  => 'Sekali klik uji alur Marketing, kasir & Ramdan — data uji dibersihkan otomatis',
				'caps'  => [ 'sb_run_self_test' ],
				'url'   => SelfTestFrontend::page_url(),
			],
			[
				// 0.17.64: Peta Alur gaya n8n hanya Owner/Admin
				// (sb_view_flow_map) — halaman depan /peta-alur/.
				'key'   => 'peta-alur',
				'label' => 'Peta Alur',
				'icon'  => '🗺️',
				'desc'  => 'Gambar aliran data antar akun — klik kotak untuk sorot pipanya',
				'caps'  => [ 'sb_view_flow_map' ],
				'url'   => FlowMapFrontend::page_url(),
			],
		];

		// 0.17.61: label sederhana per peran.
		$marketing = current_user_can( 'sb_create_sales' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'manage_options' );
		$kasir     = current_user_can( 'sb_process_sale' ) && ! current_user_can( 'sb_manage_settings' ) && ! current_user_can( 'manage_options' ); // kasir kini ikut approve sementara
		foreach ( $all as &$tile ) {
			if ( $marketing ) {
				if ( $tile['key'] === 'pos' ) { $tile['label'] = 'Buat Penjualan'; $tile['desc'] = 'Buat nota/invoice untuk pelanggan — uang diterima kasir'; }
				if ( $tile['key'] === 'penjualan' ) { $tile['label'] = 'Penjualan Saya'; $tile['desc'] = 'Penjualan yang saya buat saja'; }
				if ( $tile['key'] === 'pembelian' ) { $tile['label'] = 'PO Saya'; $tile['desc'] = 'PO yang saya buat — disetujui Ramdan'; }
				if ( $tile['key'] === 'stok' ) { $tile['label'] = 'Lihat Stok'; $tile['desc'] = 'Jumlah stok barang (tanpa harga modal)'; }
			}
			if ( $kasir && $tile['key'] === 'scan' ) { $tile['label'] = 'Scan QR Karyawan'; $tile['desc'] = 'Scan QR absensi karyawan (masuk/pulang)'; }
			if ( $kasir && $tile['key'] === 'pembelian' ) { $tile['label'] = 'Approve PO (Sementara)'; $tile['desc'] = 'Setujui PO Marketing bila Ramdan tidak di tempat'; }
			if ( $kasir && $tile['key'] === 'penjualan' ) {
				$tile['label'] = 'Riwayat Transaksi';
				$tile['desc']  = 'Semua transaksi, cetak nota/invoice & surat jalan';
			}
		}
		unset( $tile );

		$tiles = [];
		foreach ( $all as $tile ) {
			foreach ( $tile['caps'] as $cap ) {
				if ( current_user_can( $cap ) ) {
					unset( $tile['caps'] );
					$tiles[] = $tile;
					break;
				}
			}
		}
		return $tiles;
	}

	// ── Ringkasan ────────────────────────────────────────────────────────────

	/**
	 * Penjualan hari ini (status terbit/lunas): jumlah dokumen + total.
	 *
	 * @return array{count:int,total:int}
	 */
	public static function sales_today_summary(): array {
		global $wpdb;
		$marketing = current_user_can( 'sb_create_sales' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'manage_options' );
		$own = $marketing ? ' AND COALESCE(created_by, cashier_user_id) = ' . (int) get_current_user_id() : '';
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS cnt, COALESCE(SUM(grand_total), 0) AS total FROM {$wpdb->prefix}sb_sales WHERE sale_date = %s AND status IN ('terbit', 'lunas'){$own}",
				date( 'Y-m-d' )
			),
			ARRAY_A
		);
		return [
			'count' => (int) ( $row['cnt'] ?? 0 ),
			'total' => (int) ( $row['total'] ?? 0 ),
		];
	}

	/**
	 * Produk yang total stoknya (semua gudang) sudah di bawah / sama
	 * dengan min_stock. Hanya produk dengan min_stock > 0 yang dinilai.
	 *
	 * @return array<int, array> baris {id, sku, name, min_stock, total_stock}
	 */
	public static function low_stock_products( int $limit = 100 ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.sku, p.name, p.min_stock, COALESCE(SUM(b.qty), 0) AS total_stock
				 FROM {$wpdb->prefix}sb_products p
				 LEFT JOIN {$wpdb->prefix}sb_stock_balances b ON b.product_id = p.id
				 WHERE p.is_active = 1 AND p.min_stock > 0
				 GROUP BY p.id, p.sku, p.name, p.min_stock
				 HAVING total_stock <= p.min_stock
				 ORDER BY p.name ASC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Shift kasir yang sedang terbuka milik user (gudang mana pun).
	 */
	public static function open_shift_for( int $user_id ): ?array {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*, w.name AS warehouse_name FROM {$wpdb->prefix}sb_cashier_shifts s LEFT JOIN {$wpdb->prefix}sb_warehouses w ON w.id = s.warehouse_id WHERE s.cashier_user_id = %d AND s.status = 'open' ORDER BY s.opened_at DESC LIMIT 1",
				$user_id
			),
			ARRAY_A
		) ?: null;
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}

		SyncEngine::enqueue();
		$user     = wp_get_current_user();
		$settings = SettingsRepository::get_all();
		$tiles    = self::tiles_for_current_user();

		ob_start();
		?>
		<div class="sb-app sb-container">
			<?php echo AppShell::bar( 'dashboard' ); ?>
			<div class="sb-hero">
				<p style="margin:0 0 4px;font-size:13px;letter-spacing:1px;text-transform:uppercase;opacity:.85;"><?php echo esc_html( $settings['store_name'] ); ?></p>
				<h2 style="margin:0 0 6px;font-size:26px;">Halo, <?php echo esc_html( $user->display_name ); ?> 👋</h2>
				<p style="margin:0;font-size:14px;opacity:.9;"><?php echo esc_html( $settings['store_tagline'] ); ?> — pilih modul untuk mulai bekerja. Operasional harian berjalan dari sini, tanpa perlu masuk wp-admin.</p>
			</div>

			<div<?php echo SyncEngine::fragment_attrs( 'dashboard' ); ?>><?php echo self::render_summaries( (int) $user->ID ); ?></div>
			<?php echo MoneyFormat::script(); ?>
			<?php echo self::render_sales_target_section( isset( $_GET['target_period'] ) ? sanitize_text_field( wp_unslash( $_GET['target_period'] ) ) : null ); ?>

			<div class="sb-tile-grid">
				<?php foreach ( $tiles as $tile ) : ?>
					<?php if ( $tile['url'] ) : ?>
						<a class="sb-tile" href="<?php echo esc_url( $tile['url'] ); ?>">
							<div style="font-size:30px;margin-bottom:10px;"><?php echo esc_html( $tile['icon'] ); ?></div>
							<div style="font-size:16px;font-weight:700;margin-bottom:4px;"><?php echo esc_html( $tile['label'] ); ?></div>
							<div style="font-size:13px;color:#64748b;"><?php echo esc_html( $tile['desc'] ); ?></div>
						</a>
					<?php else : ?>
						<div class="sb-tile-disabled">
							<div style="font-size:30px;margin-bottom:10px;opacity:.55;"><?php echo esc_html( $tile['icon'] ); ?></div>
							<div style="font-size:16px;font-weight:700;margin-bottom:4px;"><?php echo esc_html( $tile['label'] ); ?> <span class="sb-badge">Segera</span></div>
							<div style="font-size:13px;"><?php echo esc_html( $tile['desc'] ); ?> — halaman front-end-nya menyusul fase berikutnya.</div>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

			<?php if ( ! $tiles ) : ?>
				<div class="sb-notice sb-notice-error" style="margin-top:20px;">
					Akun Anda belum memiliki akses ke modul apa pun. Hubungi Super Admin toko.
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Fragmen modul 'dashboard' untuk mesin sinkron (Fase 3): blok
	 * ringkasan saja, dirender ulang saat versi data modul mana pun
	 * berubah.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		return self::render_summaries( get_current_user_id() );
	}

	private static function render_summaries( int $user_id ): string {
		global $wpdb;
		$cards = '';

		if ( current_user_can( 'sb_view_sales' ) || current_user_can( 'sb_access_dashboard' ) ) {
			$sum = self::sales_today_summary();
			$cards .= '<div class="sb-card">'
				. '<div class="sb-card-label">Penjualan Hari Ini</div>'
				. '<div class="sb-card-value">' . esc_html( MoneyFormat::rupiah( $sum['total'] ) ) . '</div>'
				. '<div class="sb-card-sub">' . esc_html( MoneyFormat::decimal( (float) $sum['count'], 0 ) ) . ' dokumen terbit/lunas</div></div>';
		}

		// 0.17.61: laba hanya kasir + Owner (sb_view_profit).
		if ( current_user_can( 'sb_view_profit' ) ) {
			try {
				// 0.17.63: ReportService butuh PeriodService —
				// tanpa argumen ketiga kartu laba selalu gagal
				// diam-diam di catch di bawah (temuan Uji Otomatis).
				$journal = new JournalService( $wpdb, new NumberingService( $wpdb ) );
				$report = new ReportService( $wpdb, $journal, new PeriodService( $wpdb, $journal ) );
				$pl = $report->incomeStatement( date( 'Y-m-01' ), date( 'Y-m-d' ) );
				$cards .= '<div class="sb-card">'
					. '<div class="sb-card-label">Laba Kotor Bulan Ini</div>'
					. '<div class="sb-card-value">' . esc_html( MoneyFormat::rupiah( (int) $pl['gross_profit'] ) ) . '</div>'
					. '<div class="sb-card-sub">Laba bersih: ' . esc_html( MoneyFormat::rupiah( (int) $pl['net_profit'] ) ) . '</div></div>';
			} catch ( \Throwable $e ) {
				// Kartu laba tidak boleh menjatuhkan dashboard.
			}
		}

		if ( current_user_can( 'sb_view_inventory' ) ) {
			$low = self::low_stock_products();
			$names = array_slice( array_map( static fn( $r ) => $r['name'], $low ), 0, 5 );
			$cards .= '<div class="sb-card">'
				. '<div class="sb-card-label">Stok Menipis</div>'
				. '<div class="sb-card-value">' . esc_html( MoneyFormat::decimal( (float) count( $low ), 0 ) ) . ' produk</div>'
				. '<div class="sb-card-sub">' . ( $names ? esc_html( implode( ', ', $names ) ) : 'Semua stok di atas batas minimum.' ) . '</div></div>';
		}

		if ( current_user_can( 'sb_manage_shifts' ) ) {
			$shift = self::open_shift_for( $user_id );
			$cards .= '<div class="sb-card">'
				. '<div class="sb-card-label">Shift Kasir Saya</div>'
				. ( $shift
					? '<div class="sb-card-value" style="color:#059669;">Terbuka</div><div class="sb-card-sub">' . esc_html( (string) ( $shift['warehouse_name'] ?? '' ) ) . ' — sejak ' . esc_html( date( 'H:i', strtotime( (string) $shift['opened_at'] ) ) ) . '</div>'
					: '<div class="sb-card-value" style="color:#94a3b8;">Tanpa Shift</div><div class="sb-card-sub">Kasir langsung terima uang — shift tidak wajib.</div>' )
				. '</div>';
		}

		if ( $cards === '' ) {
			return '';
		}
		return '<div class="sb-summary-grid">' . $cards . '</div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<?php if ( ! empty( $settings['store_logo'] ) ) : ?>
				<img src="<?php echo esc_url( $settings['store_logo'] ); ?>" alt="Logo Sagara Baja" style="max-height:64px;max-width:200px;object-fit:contain;margin-bottom:12px;">
			<?php else : ?>
				<div style="font-size:40px;margin-bottom:12px;">🏗️</div>
			<?php endif; ?>
			<h2 style="margin:0 0 8px;font-size:22px;"><?php echo esc_html( $settings['store_name'] ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Dashboard operasional toko. Silakan masuk dengan akun staf Anda — setelah masuk Anda langsung diarahkan ke sini, tanpa perlu membuka wp-admin.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return ob_get_clean();
	}
}

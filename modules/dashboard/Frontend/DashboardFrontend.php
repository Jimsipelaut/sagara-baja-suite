<?php
namespace SagaraBaja\Modules\Dashboard\Frontend;

use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Settings\SettingsRepository;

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
 * Isi: sapaan + nama toko, tile menu per capability user (tile modul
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
	public const PAGE_TITLE  = 'Dashboard — Sagara Baja';

	public static function register(): void {
		add_shortcode( 'sb_dashboard', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_dashboard]', self::PAGE_OPTION );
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
				'label' => 'POS Kasir',
				'icon'  => '🧾',
				'desc'  => 'Terminal kasir & transaksi penjualan',
				'caps'  => [ 'sb_access_pos', 'sb_process_sale' ],
				'url'   => home_url( '/pos/' ),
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
				'desc'  => 'Stok barang, opname, transfer gudang',
				'caps'  => [ 'sb_view_inventory' ],
				'url'   => PageManager::page_url( 'sb_stock_page_id', 'stok' ),
			],
			[
				'key'   => 'pembelian',
				'label' => 'Pembelian',
				'icon'  => '🚚',
				'desc'  => 'Purchase order & penerimaan barang',
				'caps'  => [ 'sb_view_purchasing' ],
				'url'   => PageManager::page_url( 'sb_purchasing_page_id', 'pembelian' ),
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
				'desc'  => 'Profil toko & konfigurasi sistem',
				'caps'  => [ 'sb_manage_settings' ],
				'url'   => PageManager::page_url( 'sb_settings_page_id', 'pengaturan' ),
			],
		];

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
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS cnt, COALESCE(SUM(grand_total), 0) AS total FROM {$wpdb->prefix}sb_sales WHERE sale_date = %s AND status IN ('terbit', 'lunas')",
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
		<div class="sb-app sb-container" style="max-width:1100px;margin:0 auto;padding:24px 16px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
			<div class="sb-hero" style="background:linear-gradient(135deg,#003fa8,#0050e6);border-radius:16px;padding:28px;color:#fff;margin-bottom:20px;">
				<?php if ( ! empty( $settings['store_logo'] ) ) : ?>
					<img src="<?php echo esc_url( $settings['store_logo'] ); ?>" alt="Logo Sagara Baja" style="height:56px;max-width:180px;object-fit:contain;background:#fff;border-radius:10px;padding:6px;margin-bottom:12px;">
				<?php endif; ?>
				<p style="margin:0 0 4px;font-size:13px;letter-spacing:1px;text-transform:uppercase;opacity:.85;"><?php echo esc_html( $settings['store_name'] ); ?></p>
				<h2 style="margin:0 0 6px;font-size:26px;">Halo, <?php echo esc_html( $user->display_name ); ?> 👋</h2>
				<p style="margin:0;font-size:14px;opacity:.9;"><?php echo esc_html( $settings['store_tagline'] ); ?> — pilih modul untuk mulai bekerja. Operasional harian berjalan dari sini, tanpa perlu masuk wp-admin.</p>
			</div>

			<div<?php echo SyncEngine::fragment_attrs( 'dashboard' ); ?>><?php echo self::render_summaries( (int) $user->ID ); ?></div>

			<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px;">
				<?php foreach ( $tiles as $tile ) : ?>
					<?php if ( $tile['url'] ) : ?>
						<a class="sb-tile" href="<?php echo esc_url( $tile['url'] ); ?>" style="display:block;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:20px;text-decoration:none;color:#0f172a;box-shadow:0 1px 3px rgba(15,23,42,.06);">
							<div style="font-size:30px;margin-bottom:10px;"><?php echo esc_html( $tile['icon'] ); ?></div>
							<div style="font-size:16px;font-weight:700;margin-bottom:4px;"><?php echo esc_html( $tile['label'] ); ?></div>
							<div style="font-size:13px;color:#64748b;"><?php echo esc_html( $tile['desc'] ); ?></div>
						</a>
					<?php else : ?>
						<div class="sb-tile-disabled" style="background:#f8fafc;border:1px dashed #cbd5e1;border-radius:12px;padding:20px;color:#94a3b8;">
							<div style="font-size:30px;margin-bottom:10px;opacity:.55;"><?php echo esc_html( $tile['icon'] ); ?></div>
							<div style="font-size:16px;font-weight:700;margin-bottom:4px;"><?php echo esc_html( $tile['label'] ); ?> <span style="font-size:11px;background:#e2e8f0;color:#475569;border-radius:10px;padding:2px 8px;vertical-align:middle;">Segera</span></div>
							<div style="font-size:13px;"><?php echo esc_html( $tile['desc'] ); ?> — halaman front-end-nya menyusul fase berikutnya.</div>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

			<?php if ( ! $tiles ) : ?>
				<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:12px;padding:20px;color:#991b1b;">
					Akun Anda belum memiliki akses ke modul apa pun. Hubungi Super Admin toko.
				</div>
			<?php endif; ?>

			<p style="margin-top:20px;font-size:13px;color:#64748b;"><a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" style="color:#2563eb;">Keluar (Logout)</a></p>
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
			$cards .= '<div class="sb-card" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">'
				. '<div style="font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:.5px;">Penjualan Hari Ini</div>'
				. '<div style="font-size:22px;font-weight:700;margin-top:6px;">' . esc_html( MoneyFormat::rupiah( $sum['total'] ) ) . '</div>'
				. '<div style="font-size:13px;color:#64748b;">' . esc_html( MoneyFormat::decimal( (float) $sum['count'], 0 ) ) . ' dokumen terbit/lunas</div></div>';
		}

		if ( current_user_can( 'sb_view_inventory' ) ) {
			$low = self::low_stock_products();
			$names = array_slice( array_map( static fn( $r ) => $r['name'], $low ), 0, 5 );
			$cards .= '<div class="sb-card" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">'
				. '<div style="font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:.5px;">Stok Menipis</div>'
				. '<div style="font-size:22px;font-weight:700;margin-top:6px;">' . esc_html( MoneyFormat::decimal( (float) count( $low ), 0 ) ) . ' produk</div>'
				. '<div style="font-size:13px;color:#64748b;">' . ( $names ? esc_html( implode( ', ', $names ) ) : 'Semua stok di atas batas minimum.' ) . '</div></div>';
		}

		if ( current_user_can( 'sb_manage_shifts' ) ) {
			$shift = self::open_shift_for( $user_id );
			$cards .= '<div class="sb-card" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">'
				. '<div style="font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:.5px;">Shift Kasir Saya</div>'
				. ( $shift
					? '<div style="font-size:22px;font-weight:700;margin-top:6px;color:#059669;">Terbuka</div><div style="font-size:13px;color:#64748b;">' . esc_html( (string) ( $shift['warehouse_name'] ?? '' ) ) . ' — sejak ' . esc_html( date( 'H:i', strtotime( (string) $shift['opened_at'] ) ) ) . '</div>'
					: '<div style="font-size:22px;font-weight:700;margin-top:6px;color:#94a3b8;">Belum Dibuka</div><div style="font-size:13px;color:#64748b;">Buka shift dari terminal POS sebelum bertransaksi.</div>' )
				. '</div>';
		}

		if ( $cards === '' ) {
			return '';
		}
		return '<div class="sb-summary-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px;margin-bottom:20px;">' . $cards . '</div>';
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

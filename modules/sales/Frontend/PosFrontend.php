<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\ReturnDocumentItems;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\AppShell;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Modules\Accounting\Services\JournalService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * PosFrontend
 *
 * Mengelola antarmuka layar penuh Kasir / POS di frontend WordPress:
 * - Shortcode: [sb_pos]
 * - Laman otomatis: /pos/
 * - Terproteksi otorisasi peran kasir (sb_access_pos / sb_process_sale / admin)
 * - Alur shift terintegrasi (wajib buka shift sebelum transaksi)
 * - Transaksi langsung potong stok atomik & cetak struk/nota
 */
class PosFrontend {

	public static function register(): void {
		add_shortcode( 'sb_pos', [ self::class, 'render_shortcode' ] );
		add_action( 'template_include', [ self::class, 'override_pos_template' ] );

		// AJAX Endpoints untuk Kasir Frontend
		add_action( 'wp_ajax_sb_pos_open_shift',   [ self::class, 'ajaxOpenShift' ] );
		add_action( 'wp_ajax_sb_pos_close_shift',  [ self::class, 'ajaxCloseShift' ] );
		add_action( 'wp_ajax_sb_pos_checkout',     [ self::class, 'ajaxCheckout' ] );
		add_action( 'wp_ajax_sb_pos_customer_quick', [ self::class, 'ajaxCustomerQuick' ] );
		add_action( 'wp_ajax_sb_pos_customer_terms', [ self::class, 'ajaxCustomerTerms' ] );
		add_action( 'wp_ajax_sb_pos_print',        [ self::class, 'ajaxPrint' ] );
	}

	/**
	 * Pastikan laman /pos/ telah dibuat di tabel wp_posts dan diset sebagai Beranda jika dikehendaki.
	 */
	public static function ensure_pos_page( bool $set_as_front = true ): int {
		// Audit B: lewat PageManager — halaman asing berslug 'pos'
		// tanpa [sb_pos] tidak diadopsi/ditimpa judulnya; halaman
		// POS draft/trash dipulihkan ke publish.
		$page_id = \SagaraBaja\Core\Frontend\PageManager::ensure_page( 'pos', 'Kasir POS', '[sb_pos]', 'sb_pos_page_id' );

		if ( $set_as_front && $page_id > 0 ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $page_id );
		}

		return $page_id;
	}

	/**
	 * Template fullscreen untuk halaman kasir agar bebas dari gangguan header/footer tema blog.
	 */
	public static function override_pos_template( string $template ): string {
		if ( ! is_admin() && ( is_page( 'pos' ) || is_page( get_option( 'page_on_front' ) ) ) ) {
			global $post;
			if ( $post && has_shortcode( $post->post_content, 'sb_pos' ) ) {
				// Render langsung via buffer fullscreen
				self::render_fullscreen_wrapper();
				exit;
			}
		}
		return $template;
	}

	/**
	 * Wrapper fullscreen mandiri.
	 */
	public static function render_fullscreen_wrapper(): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
		<!DOCTYPE html>
		<html lang="id">
		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title>Terminal Kasir POS — Sagara Baja</title>
			<?php wp_head(); ?>
			<style>
				* { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
				body { background: #f4f6f8; color: #17202b; min-height: 100dvh; overflow-x: hidden; overflow-y: auto; } /* 0.17.81: bisa scroll, tidak kepotong */
				#wpadminbar { display: none !important; }
				html { margin-top: 0 !important; }
				/* 0.17.87: gerbang login/shift POS tidak memakai .sb-app,
				   jadi CSS tema/Elementor dari wp_head() bisa menimpa
				   ukuran logo inline dan logo tampil raksasa. Aturan
				   !important di sini dicetak sesudah wp_head() dan
				   mengunci logo gerbang tetap kecil proporsional. */
				.sb-pos-gate, .sb-pos-gate * { box-sizing: border-box !important; }
				.sb-pos-gate { width: 100% !important; max-width: 100% !important; overflow-x: hidden !important; }
				.sb-pos-gate-card { width: 100% !important; box-sizing: border-box !important; overflow: hidden !important; }
				.sb-pos-gate--login .sb-pos-gate-card { max-width: 420px !important; }
				.sb-pos-gate--shift .sb-pos-gate-card { max-width: 480px !important; }
				.sb-pos-gate img, .sb-pos-gate img.sb-pos-gate-logo { width: auto !important; height: auto !important; max-width: 64px !important; max-height: 64px !important; object-fit: contain !important; }
				.sb-pos-gate input, .sb-pos-gate select, .sb-pos-gate textarea, .sb-pos-gate button { max-width: 100% !important; box-sizing: border-box !important; }
			</style>
		</head>
		<body>
			<?php echo self::render_shortcode(); ?>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
	}

	/**
	 * Render Shortcode [sb_pos].
	 */
	/** 0.17.61: Marketing membuat penjualan, kasir terima uang. */
	public static function is_marketing_scope(): bool {
		return current_user_can( Capabilities::CREATE_SALES )
			&& ! current_user_can( Capabilities::PROCESS_SALE )
			&& ! current_user_can( 'manage_options' );
	}

	/** Kasir alur baru: langsung terima uang, shift tidak wajib. */
	public static function is_kasir_scope(): bool {
		return current_user_can( Capabilities::PROCESS_SALE )
			&& ! current_user_can( Capabilities::EDIT_POS_PRICE )
			&& ! current_user_can( 'manage_options' );
	}

	/** Shift terbuka milik user login sendiri; shift user lain diabaikan. */
	public static function open_shift_for_user( int $user_id ): ?array {
		global $wpdb;
		return ( new ShiftService( $wpdb ) )->getOpenShiftForUser( $user_id );
	}

	public static function render_shortcode(): string {
		// Audit B (RENDAH): POS ikut jaring pengaman CSS/sync
		// seperti shortcode lain (tercetak di footer bila head
		// fullscreen sudah lewat).
		\SagaraBaja\Core\Frontend\SyncEngine::enqueue();
		// Gerbang shift bergantung user + data terbaru: jangan sajikan
		// halaman POS dari cache (shift baru dibuka harus langsung
		// dikenali, bukan tertahan tampilan "buka shift" lama).
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}

		$user = wp_get_current_user();
		// 0.17.89: kasir murni TIDAK lagi berjualan di POS — meja
		// kasirnya di /kasir/ (antrean tagihan, terima uang,
		// dokumen, laba harian). Owner/Admin tetap boleh POS.
		if ( CashierWorkspaceFrontend::is_cashier_only_scope() ) {
			return '<div class="sb-pos-gate sb-pos-gate--shift" style="max-width:520px;margin:100px auto;background:#1e293b;padding:30px;border-radius:12px;text-align:center;color:#f8fafc;border:1px solid #334155;"><h3>Kasir tidak berjualan di POS</h3><p style="margin-top:10px;color:#cbd5e1;">Meja kasir Anda sekarang di <strong>/kasir/</strong>: antrean tagihan, terima uang lunas, dokumen, dan laba harian. Penjualan dibuat Marketing di POS ini.</p><p style="margin-top:20px;"><a href="' . esc_url( CashierWorkspaceFrontend::page_url() ) . '" style="color:#38bdf8;">Buka Meja Kasir →</a></p></div>';
		}
		// 0.17.6 (F7): sb_create_sales ikut membuka POS — sama seperti
		// gerbang checkout di ajaxCheckout().
		$can_pos = current_user_can( 'sb_access_pos' ) || current_user_can( 'sb_process_sale' ) || current_user_can( 'sb_create_sales' ) || current_user_can( 'manage_options' );
		if ( ! $can_pos ) {
			return '<div class="sb-pos-gate sb-pos-gate--shift" style="max-width:500px;margin:100px auto;background:#1e293b;padding:30px;border-radius:12px;text-align:center;color:#ef4444;border:1px solid #ef4444;"><h3>Akses Ditolak</h3><p style="margin-top:10px;color:#cbd5e1;">Akun Anda tidak memiliki wewenang untuk membuka Terminal Kasir POS.</p><p style="margin-top:20px;"><a href="' . esc_url( AppShell::logout_url() ) . '" style="color:#38bdf8;">Keluar (Logout)</a></p></div>';
		}

		global $wpdb;
		$user_id = (int) $user->ID;

		// Cek shift aktif milik user login sendiri (Administrator/
		// Owner/Admin/Kasir sama): shift terbuka user lain tidak
		// menggantikan dan tidak memblokir shift sendiri.
		$shift = self::open_shift_for_user( $user_id );

		if ( ! $shift && ( self::is_marketing_scope() || self::is_kasir_scope() ) ) { // 0.17.62: kasir tanpa shift langsung masuk
			$wh = $wpdb->get_row( "SELECT id, name FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1 ORDER BY id ASC LIMIT 1", ARRAY_A );
			$shift = [ 'id' => 0, 'warehouse_id' => (int) ( $wh['id'] ?? 1 ), 'warehouse_name' => (string) ( $wh['name'] ?? 'Gudang Utama' ), 'opened_at' => SbTime::now(), 'opening_cash' => 0 ];
		}
		if ( ! $shift ) {
			return self::render_open_shift_view( $user );
		}

		return self::render_pos_app( $user, $shift );
	}

	// ── 1. Tampilan Login Kasir ──────────────────────────────────────────────

	/**
	 * 0.18.5: satuan tampil barang POS. Impor lama semua 'btg';
	 * barang yang namanya jelas kg/pcs/lembar/roll/liter/set/meter
	 * ditampilkan satuan itu, bukan Batang. (0.18.3 closure-nya
	 * salah taruh di render_login_view sehingga grid POS fatal
	 * "eror serius" di kartu pertama dan CSS modern sesudah grid
	 * tidak pernah termuat — POS tampil gelap sempit.)
	 */
	private static function unit_label( array $prod ): string {
		$unit = trim( (string) ( $prod['unit_name'] ?? '' ) );
		if ( '' !== $unit && ! in_array( strtolower( $unit ), array( 'btg', 'batang' ), true ) ) { return $unit; }
		$name = strtoupper( (string) ( $prod['name'] ?? '' ) );
		foreach ( array( 'KG' => 'kg', 'PCS' => 'pcs', 'LEMBAR' => 'lembar', 'ROLL' => 'roll', 'LITER' => 'liter', 'METER' => 'meter', 'PASANG' => 'pasang', 'SET' => 'set', 'DUS' => 'dus', 'PAK' => 'pak' ) as $kw => $label ) {
			if ( preg_match( '/\\b' . $kw . '\\b/', $name ) ) { return $label; }
		}
		return '' !== $unit ? $unit : 'btg';
	}

	private static function render_login_view(): string {
		$store     = SettingsRepository::get_all();
		$login_url = wp_login_url( home_url( '/pos/' ) );

		ob_start();
		?>
		<div class="sb-pos-gate sb-pos-gate--login" style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#090d16;padding:20px;">
			<div class="sb-pos-gate-card" style="width:100%;max-width:420px;background:#131c2e;padding:40px;border-radius:16px;border:1px solid #1e293b;box-shadow:0 25px 50px -12px rgba(0,0,0,0.5);text-align:center;">
				<?php if ( ! empty( $store['store_logo'] ) ) : ?>
					<img class="sb-pos-gate-logo" width="64" height="64" src="<?php echo esc_url( $store['store_logo'] ); ?>" alt="Logo Sagara Baja" style="width:64px;height:64px;max-width:64px;max-height:64px;object-fit:contain;background:#fff;border-radius:16px;padding:8px;margin:0 auto 16px;display:block;">
				<?php else : ?>
					<div style="width:64px;height:64px;margin:0 auto 16px;background:linear-gradient(135deg, #2563eb, #1d4ed8);border-radius:16px;display:flex;align-items:center;justify-content:center;font-size:28px;">SB</div>
				<?php endif; ?>
				<h2 style="font-size:24px;font-weight:700;color:#f8fafc;margin-bottom:8px;">SAGARA BAJA</h2>
				<p style="color:#94a3b8;font-size:14px;margin-bottom:28px;">Sistem Kasir & Toko Material Bangunan</p>

				<form method="post" action="<?php echo esc_url( site_url( 'wp-login.php', 'login_post' ) ); ?>" style="text-align:left;">
					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Username / Email</label>
						<input type="text" name="log" required style="width:100%;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:15px;outline:none;">
					</div>
					<div style="margin-bottom:24px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Kata Sandi</label>
						<input type="password" name="pwd" required style="width:100%;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:15px;outline:none;">
					</div>
					<input type="hidden" name="redirect_to" value="<?php echo esc_url( home_url( '/pos/' ) ); ?>">
					<button type="submit" style="width:100%;padding:14px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:600;cursor:pointer;transition:background 0.2s;">Masuk ke Kasir</button>
				</form>
				<p style="margin-top:20px;font-size:12px;color:#64748b;">Gunakan akun staf kasir atau admin toko Sagara Baja.</p>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	// ── 2. Tampilan Buka Shift ──────────────────────────────────────────────

	private static function render_open_shift_view( \WP_User $user ): string {
		global $wpdb;
		$warehouses = $wpdb->get_results( "SELECT id, code, name, address, is_active, created_at FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1 ORDER BY id ASC", ARRAY_A );
		$nonce = wp_create_nonce( 'sb_pos_shift_nonce' );
		// 0.17.43/0.17.44: modal kas awal tetap dari Pengaturan
		// (Owner). Kasir cukup mengisi JUMLAH TOTAL uang di laci —
		// hitung pecahan 0.17.43 dibatalkan user 14 Des 2026
		// sesudah melihat tampilannya ("cukup jumlah total").
		$fixed_cash = max( 0, (int) SettingsRepository::get( 'sb_fixed_opening_cash', 0 ) );

		ob_start();
		echo MoneyFormat::script();
		?>
		<div class="sb-pos-gate sb-pos-gate--shift" style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#090d16;padding:20px;">
			<div class="sb-pos-gate-card" style="width:100%;max-width:480px;background:#131c2e;padding:36px;border-radius:16px;border:1px solid #1e293b;box-shadow:0 25px 50px -12px rgba(0,0,0,0.5);">
				<div style="display:flex;align-items:center;gap:14px;margin-bottom:20px;">
					<div class="sb-pos-gate-icon" style="width:48px;height:48px;max-width:48px;max-height:48px;flex:0 0 auto;background:#0284c7;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:24px;">🔑</div>
					<div>
						<h2 style="font-size:20px;font-weight:700;color:#f8fafc;">Buka Shift Kasir Baru</h2>
						<p style="color:#94a3b8;font-size:13px;">Kasir: <strong><?php echo esc_html( $user->display_name ); ?></strong></p>
					</div>
				</div>

				<p style="font-size:13px;color:#cbd5e1;margin-bottom:20px;background:#1e293b;padding:12px;border-radius:8px;border-left:4px solid #0284c7;">
					Shift wajib dibuka sebelum memproses transaksi toko untuk menjaga akurasi kas fisik dan rekonsiliasi uang laci.
				</p>

				<form id="form-open-shift" style="text-align:left;">
					<input type="hidden" name="action" value="sb_pos_open_shift">
					<input type="hidden" name="_nonce" value="<?php echo esc_attr( $nonce ); ?>">

					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Lokasi Gudang / Toko</label>
						<select name="warehouse_id" required style="width:100%;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:14px;">
							<?php foreach ( $warehouses as $w ): ?>
								<option value="<?php echo esc_attr( $w['id'] ); ?>"><?php echo esc_html( $w['name'] . ' (' . $w['code'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>

					<?php if ( $fixed_cash > 0 ) : ?>
					<p style="font-size:13px;color:#e2e8f0;margin:0 0 16px;background:#1e293b;padding:12px;border-radius:8px;border-left:4px solid #10b981;">Modal tetap toko: <strong>Rp <?php echo esc_html( number_format( $fixed_cash, 0, ',', '.' ) ); ?></strong> — hitung isi laci dan cocokkan.</p>
					<?php endif; ?>

					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Modal Kas Awal di Laci (Rp)</label>
						<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="opening_cash" value="<?php echo esc_attr( 'Rp ' . number_format( $fixed_cash, 0, ',', '.' ) ); ?>" required style="width:100%;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:16px;font-weight:600;">
						<p class="sb-fixed-cash-warning" style="display:none;font-size:12px;color:#fbbf24;margin:8px 0 0;"></p>
					</div>

					<div style="margin-bottom:24px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Catatan (Opsional)</label>
						<textarea name="notes" placeholder="Contoh: Pecahan kecil 5rb dan 2rb" rows="2" style="width:100%;padding:10px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:13px;"></textarea>
					</div>

					<button type="submit" id="btn-open-shift" style="width:100%;padding:14px;background:#10b981;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:600;cursor:pointer;">Buka Shift & Masuk Kasir</button>
				</form>
				<p style="margin-top:20px;text-align:center;"><a href="<?php echo esc_url( AppShell::logout_url() ); ?>" style="color:#64748b;font-size:13px;text-decoration:none;">Keluar Akun</a></p>
			</div>
		</div>

		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-notify.css?ver=' . SB_VERSION ); ?>">
		<script src="<?php echo esc_url( SB_PLUGIN_URL . 'assets/js/sb-notify.js?ver=' . SB_VERSION ); ?>"></script>

		<script>
		// 0.17.44: peringatan selisih terhadap modal kas tetap
		// (live, tidak memblokir — kasir tetap bisa membuka shift
		// dengan total berbeda bila isi laci memang berbeda).
		(function () {
			var fixedCash = <?php echo (int) $fixed_cash; ?>;
			if (fixedCash <= 0) { return; }
			var form = document.getElementById('form-open-shift');
			var input = form.querySelector('[name="opening_cash"]');
			var warning = form.querySelector('.sb-fixed-cash-warning');
			function fmt(n) { return 'Rp ' + n.toLocaleString('id-ID'); }
			function check() {
				var total = parseRupiah(input.value);
				if (total !== fixedCash) {
					var diff = total - fixedCash;
					warning.textContent = 'Perhatian: total ' + fmt(total) + ' berbeda ' + fmt(Math.abs(diff)) + (diff > 0 ? ' lebih banyak' : ' lebih sedikit') + ' dari modal tetap toko ' + fmt(fixedCash) + '. Pastikan hitungan laci sudah benar.';
					warning.style.display = 'block';
				} else {
					warning.style.display = 'none';
				}
			}
			input.addEventListener('input', check);
			check();
		})();
		document.getElementById('form-open-shift').addEventListener('submit', function(e) {
			e.preventDefault();
			// SEDANG Tema 9 (0.17.37): kas awal negatif ditolak di UI
			// (server juga menolak).
			if (parseRupiah(this.querySelector('[name="opening_cash"]').value) < 0) {
				SbNotify.show('Modal kas awal tidak boleh negatif.', { variant: 'error', title: 'Kas Awal Tidak Valid' });
				return;
			}
			const btn = document.getElementById('btn-open-shift');
			btn.disabled = true;
			btn.textContent = 'Membuka shift...';

			const formData = new FormData(this);
			fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
				method: 'POST',
				body: formData
			})
			.then(r => r.json())
			.then(res => {
				if (res.success) {
					window.location.reload();
				} else {
					SbNotify.show(res.data?.message || 'Gagal membuka shift', { variant: 'error', title: 'Gagal Membuka Shift' });
					btn.disabled = false;
					btn.textContent = 'Buka Shift & Masuk Kasir';
				}
			})
			.catch(err => {
				SbNotify.show('Terjadi kesalahan jaringan', { variant: 'error', title: 'Kesalahan Jaringan' });
				btn.disabled = false;
				btn.textContent = 'Buka Shift & Masuk Kasir';
			});
		});
		</script>
		<?php
		return ob_get_clean();
	}

	// ── 3. Tampilan Aplikasi Kasir POS Utama ──────────────────────────────────

	private static function render_pos_app( \WP_User $user, array $shift ): string {
		global $wpdb;

		$store = SettingsRepository::get_all();

		$warehouse_id = (int) $shift['warehouse_id'];

		// Ambil Produk aktif & Stok di gudang shift ini
		$products = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.sku, p.name, p.category_id, p.base_unit_id,
				        p.sell_price_retail, p.sell_price_wholesale, p.sell_price_project,
				        p.thickness_mm,
				        u.name as unit_name,
				        c.name as category_name,
				        COALESCE(b.qty, 0) as stock_qty,
				        COALESCE(r.reserved_qty, 0) as reserved_qty
				 FROM {$wpdb->prefix}sb_products p
				 LEFT JOIN {$wpdb->prefix}sb_units u ON u.id = p.base_unit_id
				 LEFT JOIN {$wpdb->prefix}sb_categories c ON c.id = p.category_id
				 LEFT JOIN {$wpdb->prefix}sb_stock_balances b ON b.product_id = p.id AND b.warehouse_id = %d
				 LEFT JOIN (
					SELECT baris.product_id, SUM(baris.qty) as reserved_qty
					FROM {$wpdb->prefix}sb_sales antrean
					INNER JOIN {$wpdb->prefix}sb_sale_items baris ON baris.sale_id = antrean.id
					WHERE antrean.status = 'terbit' AND antrean.stock_pending = 1 AND antrean.warehouse_id = %d
					GROUP BY baris.product_id
				 ) r ON r.product_id = p.id
				 WHERE p.is_active = 1
				 ORDER BY p.name ASC",
				$warehouse_id,
				$warehouse_id
			),
			ARRAY_A
		);

		// Ambil Pelanggan: HANYA id/kode/nama + penanda Mitra.
		// credit_limit tidak pernah dipakai JS dan tidak boleh
		// bocor ke HTML; persen diskon Mitra semua pelanggan juga
		// tidak di-dump ke data-attribute — persen pelanggan yang
		// TERPILIH diambil per pelanggan lewat sb_pos_customer_terms
		// agar total layar tetap sama dengan server.
		$customers = $wpdb->get_results( "SELECT id, code, name, is_special FROM {$wpdb->prefix}sb_customers WHERE is_active = 1 ORDER BY name ASC", ARRAY_A );

		// Kategori 0.18.3: hanya yang berisi produk aktif, buang
		// kategori sampah (nama <3 huruf / kategori uji) dan gabung
		// ejaan mirip (Cin-Cin/Cincin, Meteran/Meterran) jadi satu
		// pilihan — chip ±110 dari impor tidak lagi memenuhi POS.
		$cat_counts = array();
		foreach ( (array) $products as $prod ) { $cid = (int) $prod['category_id']; if ( $cid > 0 ) { $cat_counts[ $cid ] = ( $cat_counts[ $cid ] ?? 0 ) + 1; } }
		$categories = array();
		$seen_cat = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}sb_categories ORDER BY name ASC", ARRAY_A ) as $cat ) {
			$name = trim( (string) $cat['name'] );
			if ( ! isset( $cat_counts[ (int) $cat['id'] ] ) || mb_strlen( $name ) < 3 || stripos( $name, 'kategori uji' ) === 0 ) { continue; }
			$key = preg_replace( '/[^a-z0-9]/', '', strtolower( $name ) );
			$key = str_replace( array( 'meterran', 'expanda', 'silen' ), array( 'meteran', 'expand', 'silent' ), $key );
			if ( isset( $seen_cat[ $key ] ) ) { $categories[ $seen_cat[ $key ] ]['ids'][] = (int) $cat['id']; continue; }
			$seen_cat[ $key ] = count( $categories );
			$categories[] = array( 'id' => (int) $cat['id'], 'ids' => array( (int) $cat['id'] ), 'name' => $name );
		}

		// 0.18.5: dropdown kategori ringkas — kategori berisi
		// >=5 barang tampil sendiri urut terbanyak (dengan jumlah),
		// sisanya digabung satu pilihan "Kategori lain" agar
		// puluhan label satu kata hasil impor tidak menyulitkan.
		foreach ( $categories as $i => $cat ) {
			$count = 0;
			foreach ( $cat['ids'] as $cid ) { $count += (int) ( $cat_counts[ $cid ] ?? 0 ); }
			$categories[ $i ]['count'] = $count;
		}
		usort( $categories, static fn( $a, $b ) => $b['count'] <=> $a['count'] );
		$main_cats = array();
		$other_ids = array();
		$other_count = 0;
		foreach ( $categories as $cat ) {
			if ( $cat['count'] >= 5 ) { $cat['name'] .= ' (' . $cat['count'] . ')'; $main_cats[] = $cat; }
			else { $other_ids = array_merge( $other_ids, $cat['ids'] ); $other_count += $cat['count']; }
		}
		if ( $other_ids ) { $main_cats[] = array( 'id' => $other_ids[0], 'ids' => $other_ids, 'name' => 'Kategori lain (' . $other_count . ')', 'count' => $other_count ); }
		$categories = $main_cats;

		$grades = array();
		foreach ( (array) $products as $prod ) { if ( isset($prod['thickness_mm']) && ThicknessColorService::is_grade( $prod['thickness_mm'] ) ) { $g = ThicknessColorService::normalize( $prod['thickness_mm'] ); $grades[(string)$g] = $g; } }
		sort( $grades );
		$nonce_checkout = wp_create_nonce( 'sb_pos_checkout_nonce' );
		$nonce_shift    = wp_create_nonce( 'sb_pos_shift_nonce' );
		$nonce_customer = wp_create_nonce( 'sb_pos_customer_nonce' );

		// Edit harga satuan di POS hanya untuk pemegang cap khusus
		// (Super Admin `sb_owner`; administrator lewat manage_options).
		// Kasir biasa melihat harga terkunci dan server menolak override.
		$can_edit_price = current_user_can( Capabilities::EDIT_POS_PRICE ) || current_user_can( 'manage_options' );

		ob_start();
		?>
		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-pos-modern.css?ver=' . SB_VERSION ); ?>">
		<div id="sb-pos-app" class="sb-app sb-pos-app" style="display:flex;flex-direction:column;height:100dvh;width:100%;max-width:none;margin:0;background:#f4f6f8;">
			<!-- Header Atas -->
			<header class="sb-pos-header" style="background:#131c2e;border-bottom:1px solid #1e293b;padding:12px 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;">
				<div style="display:flex;align-items:center;gap:12px;">
					<?php if ( ! empty( $store['store_logo'] ) ) : ?>
						<img src="<?php echo esc_url( $store['store_logo'] ); ?>" alt="Logo Sagara Baja" style="width:36px;height:36px;object-fit:contain;background:#fff;border-radius:8px;padding:3px;">
					<?php else : ?>
						<div style="width:36px;height:36px;background:#2563eb;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:18px;">SB</div>
					<?php endif; ?>
					<div>
						<h1 style="font-size:16px;font-weight:700;color:#f8fafc;letter-spacing:0.5px;">SAGARA BAJA POS</h1>
						<p style="font-size:12px;color:#94a3b8;">Gudang: <strong style="color:#38bdf8;"><?php echo esc_html( $shift['warehouse_name'] ); ?></strong> | Kasir: <strong><?php echo esc_html( $user->display_name ); ?></strong></p>
					</div>
				</div>

				<div style="display:flex;align-items:center;gap:16px;">
					<?php if ( self::is_marketing_scope() ) : ?>
					<div style="background:#0b1120;padding:6px 14px;border-radius:20px;border:1px solid #334155;font-size:12px;color:#cbd5e1;">Mode Marketing — buat nota/invoice, kasir terima lunas + cetak</div>
					<?php elseif ( (int) $shift['id'] === 0 ) : ?>
					<div style="background:#0b1120;padding:6px 14px;border-radius:20px;border:1px solid #334155;font-size:12px;color:#cbd5e1;">Kasir — langsung terima uang (tanpa shift)</div>
					<?php else : ?>
					<div style="background:#0b1120;padding:6px 14px;border-radius:20px;border:1px solid #334155;font-size:12px;color:#cbd5e1;">
						Shift #<?php echo esc_html( $shift['id'] ); ?> (Buka: <?php echo esc_html( substr( (string) $shift['opened_at'], 11, 5 ) ); ?> | Kas Awal: Rp <?php echo number_format( (int) $shift['opening_cash'], 0, ',', '.' ); ?>)
					</div>

					<button onclick="openCloseShiftModal()" style="background:#dc2626;color:#fff;border:none;padding:8px 14px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">Tutup Shift</button>
					<?php endif; ?>

					<?php if ( current_user_can( 'manage_options' ) || current_user_can( 'sb_access_dashboard' ) ): ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=sagara-baja' ) ); ?>" target="_blank" style="color:#94a3b8;font-size:12px;text-decoration:none;border:1px solid #334155;padding:7px 12px;border-radius:6px;">Dashboard Admin ↗</a>
					<?php endif; ?>

					<a href="<?php echo esc_url( AppShell::logout_url() ); ?>" style="color:#ef4444;font-size:12px;text-decoration:none;">Keluar</a>
				</div>
			</header>

			<div class="sb-pos-steps" aria-label="Langkah kasir"><span><b>1</b> Pilih barang</span><span aria-hidden="true">→</span><span><b>2</b> Pilih pelanggan</span><span aria-hidden="true">→</span><span><b>3</b> <?php echo self::is_marketing_scope() ? 'Buat penjualan, kirim ke kasir' : 'Terima uang lunas, lalu cetak'; ?></span></div>
			<!-- Konten Utama 2 Kolom -->
			<div class="sb-pos-main" style="display:flex;flex:1;min-height:0;overflow:hidden;">

				<!-- Kolom Kiri: Katalog & Pencarian Material (60%) -->
				<section class="sb-pos-catalog" style="flex:6;display:flex;flex-direction:column;min-height:0;min-width:0;border-right:1px solid #1e293b;background:#090d16;overflow:hidden;">
					<!-- Search Bar & Kategori -->
					<div style="padding:16px 20px;background:#0f172a;border-bottom:1px solid #1e293b;">
						<div style="display:flex;gap:12px;margin-bottom:12px;">
							<input type="text" id="pos-search" placeholder="Cari nama barang atau SKU" style="flex:1;padding:12px 16px;background:#1e293b;border:1px solid #334155;border-radius:8px;color:#fff;font-size:14px;outline:none;">
						</div>
						<div class="sb-pos-catrow">
							<label for="pos-category">Kategori</label>
							<select id="pos-category" onchange="filterCategory(this.value)">
								<option value="0">Semua Barang</option>
								<?php foreach ( $categories as $cat ): ?>
								<option value="<?php echo esc_attr( implode( ',', $cat['ids'] ) ); ?>"><?php echo esc_html( $cat['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>

					<div class="sb-pos-grades" role="group" aria-label="Pilih grade ketebalan">
						<span class="sb-pos-grades-label">Grade:</span>
						<button type="button" class="grade-pill active" data-grade="" onclick="filterGrade('')">Semua Grade</button>
						<?php foreach ( $grades as $grade ) : $gc = ThicknessColorService::for_thickness( $grade ); ?>
						<button type="button" class="grade-pill" data-grade="<?php echo esc_attr( (string) $grade ); ?>" onclick="filterGrade('<?php echo esc_attr( (string) $grade ); ?>')"><?php if ( $gc ) : ?><span class="sb-grade-dot" style="background:<?php echo esc_attr( $gc['hex'] ); ?>"></span><?php endif; ?><?php echo esc_html( number_format( $grade, 1, ',', '.' ) ); ?> mm<?php echo $gc ? ' · ' . esc_html( $gc['name'] ) : ''; ?></button>
						<?php endforeach; ?>
					</div>
					<!-- Grid Produk -->
					<div id="products-grid" style="flex:1;min-height:0;overflow-y:auto;padding:20px;display:grid;grid-template-columns:repeat(auto-fill, minmax(200px, 1fr));gap:16px;align-content:start;">
						<?php foreach ( $products as $prod ): ?>
							<div class="product-card"
							     data-id="<?php echo esc_attr( $prod['id'] ); ?>"
							     data-sku="<?php echo esc_attr( strtolower( $prod['sku'] ) ); ?>"
							     data-name="<?php echo esc_attr( strtolower( $prod['name'] ) ); ?>"
							     data-cat="<?php echo esc_attr( $prod['category_id'] ); ?>"
							     data-retail="<?php echo esc_attr( $prod['sell_price_retail'] ); ?>"
							     data-wholesale="<?php echo esc_attr( $prod['sell_price_wholesale'] ); ?>"
							     data-project="<?php echo esc_attr( $prod['sell_price_project'] ); ?>"
							     data-unit="<?php echo esc_attr( self::unit_label( $prod ) ); ?>"
							     data-unit-id="<?php echo esc_attr( $prod['base_unit_id'] ); ?>"
							     data-stock="<?php echo esc_attr( max( 0.0, (float) $prod['stock_qty'] - (float) ( $prod['reserved_qty'] ?? 0 ) ) ); ?>"
							     data-grade="<?php echo esc_attr( isset($prod['thickness_mm']) && ThicknessColorService::is_grade( $prod['thickness_mm'] ) ? (string) ThicknessColorService::normalize( $prod['thickness_mm'] ) : '' ); ?>"
							     data-grade-label="<?php echo esc_attr( isset($prod['thickness_mm']) && ThicknessColorService::is_grade( $prod['thickness_mm'] ) ? 'Grade ' . number_format(ThicknessColorService::normalize($prod['thickness_mm']),1,',','.') . ' mm' : 'Tanpa grade' ); ?>"
							     data-disabled="<?php echo ( max( 0.0, (float) $prod['stock_qty'] - (float) ( $prod['reserved_qty'] ?? 0 ) ) <= 0 || (int) $prod['sell_price_retail'] <= 0 ) ? '1' : '0'; ?>"
							     onclick="addToCart(this)"
							     style="background:#fff;border:1px solid #dde3ea;border-radius:12px;padding:16px;cursor:pointer;transition:transform 0.1s, border-color 0.1s;display:flex;flex-direction:column;justify-content:space-between;">
								<div>
									<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
										<span style="font-size:11px;color:#94a3b8;font-family:monospace;"><?php echo esc_html( $prod['sku'] ); ?></span>
										<?php // 0.17.94: tampilkan stok TERSEDIA (fisik − reservasi antrean kasir) agar sama dengan validasi server. ?>
										<?php $sb_available = max( 0.0, (float) $prod['stock_qty'] - (float) ( $prod['reserved_qty'] ?? 0 ) ); ?>
										<span style="font-size:11px;padding:2px 8px;border-radius:10px;background:<?php echo $sb_available > 0 ? '#064e3b' : '#7f1d1d'; ?>;color:<?php echo $sb_available > 0 ? '#34d399' : '#f87171'; ?>;">
											Tersedia: <?php echo esc_html( MoneyFormat::qty( $sb_available ) ); ?> <?php echo esc_html( self::unit_label( $prod ) ); ?><?php if ( (float) ( $prod['reserved_qty'] ?? 0 ) > 0 ) : ?> (gudang <?php echo esc_html( MoneyFormat::qty( (float) $prod['stock_qty'] ) ); ?>)<?php endif; ?>
										</span>
									</div>
									<h4 style="font-size:14px;color:#f8fafc;font-weight:600;line-height:1.3;margin-bottom:6px;"><?php echo esc_html( $prod['name'] ); ?></h4>
									<?php $tcolor = ThicknessColorService::for_thickness( $prod['thickness_mm'] ?? null ); ?>
									<?php if ( isset( $prod['thickness_mm'] ) && ThicknessColorService::is_grade( $prod['thickness_mm'] ) ) : ?>
										<div style="margin-bottom:2px;">
											<span style="<?php echo esc_attr( ThicknessColorService::badge_style( $tcolor ) ); ?>">
												Grade <?php echo esc_html( number_format( (float) $prod['thickness_mm'], 1, ',', '.' ) ); ?> mm<?php echo $tcolor ? ' · ' . esc_html( $tcolor['name'] ) : ''; ?>
											</span>
										</div>
									<?php endif; ?>
								</div>
								<div style="margin-top:14px;display:flex;align-items:center;justify-content:space-between;border-top:1px dashed #1e293b;padding-top:10px;">
									<?php if ( (int) $prod['sell_price_retail'] > 0 ) : ?>
									<span class="sb-pos-price">Rp <?php echo number_format( (int) $prod['sell_price_retail'], 0, ',', '.' ); ?></span>
									<?php else : ?><span class="sb-pos-noprice">Harga belum diisi</span><?php endif; ?>
									<?php if ( $sb_available > 0 && (int) $prod['sell_price_retail'] > 0 ) : ?>
									<span class="sb-pos-add" aria-hidden="true">+</span>
									<?php else : ?><span class="sb-pos-add is-off" aria-hidden="true"><?php echo $sb_available > 0 ? '—' : 'Habis'; ?></span><?php endif; ?>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</section>

				<!-- Kolom Kanan: Keranjang Kasir & Pembayaran (40%) -->
				<section id="pos-right-panel" style="flex:4;display:flex;flex-direction:column;min-height:0;min-width:0;background:#0f172a;overflow-y:auto;overflow-x:hidden;">
					<!-- Opsi Transaksi (Nota vs Resmi & Pelanggan) -->
					<div class="sb-pos-options" style="padding:16px 20px;border-bottom:1px solid #1e293b;background:#131c2e;">
						<div class="sb-pos-options-grid">
							<div style="flex:1;">
								<label style="font-size:11px;color:#94a3b8;display:block;margin-bottom:4px;">Jenis Dokumen</label>
								<select id="pos-invoice-type" style="width:100%;padding:8px 12px;background:#0b1120;border:1px solid #334155;border-radius:6px;color:#fff;font-size:13px;font-weight:600;">
									<option value="non_resmi">Nota Toko (Non-Resmi)</option>
									<option value="resmi">Invoice Resmi</option>
								</select>
							</div>
							<div style="flex:1;">
								<label style="font-size:11px;color:#94a3b8;display:block;margin-bottom:4px;">Pelanggan (wajib)</label>
								<div class="sb-pos-customer-row">
									<div id="pos-customer-picker" style="position:relative;flex:1;min-width:0;">
										<input type="text" id="pos-customer-search" placeholder="Ketik nama / kode pelanggan…" autocomplete="off" style="width:100%;padding:8px 12px;background:#0b1120;border:1px solid #334155;border-radius:6px;color:#fff;font-size:13px;">
										<div id="pos-customer-list" style="display:none;position:absolute;left:0;right:0;top:calc(100% + 4px);max-height:260px;overflow-y:auto;background:#131c2e;border:1px solid #334155;border-radius:8px;z-index:50;box-shadow:0 12px 30px rgba(0,0,0,0.5);"></div>
										<select id="pos-customer" onchange="onCustomerChange()" style="display:none;">
										<option value="">— Pilih Pelanggan —</option>
										<?php
										$special_customers = array_values( array_filter( $customers, static fn( $c ) => ! empty( $c['is_special'] ) ) );
										$regular_customers = array_values( array_filter( $customers, static fn( $c ) => empty( $c['is_special'] ) ) );
										?>
										<?php if ( $special_customers ) : ?>
										<optgroup label="Pelanggan Mitra — diskon otomatis" id="pos-group-special">
											<?php foreach ( $special_customers as $c ) : ?>
											<option value="<?php echo esc_attr( $c['id'] ); ?>" data-special="1">
												<?php echo esc_html( $c['name'] ); ?> (<?php echo esc_html( $c['code'] ); ?>) — Mitra, diskon otomatis
											</option>
											<?php endforeach; ?>
										</optgroup>
										<?php endif; ?>
										<optgroup label="Pelanggan Biasa" id="pos-group-regular">
											<?php foreach ( $regular_customers as $c ) : ?>
											<option value="<?php echo esc_attr( $c['id'] ); ?>" data-special="0">
												<?php echo esc_html( $c['name'] ); ?> (<?php echo esc_html( $c['code'] ); ?>)
											</option>
											<?php endforeach; ?>
										</optgroup>
									</select>
									</div>
									<button type="button" onclick="openCustomerModal()" title="Daftarkan pelanggan baru (nama + alamat + telepon)" style="padding:8px 10px;background:#2563eb;color:#fff;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;white-space:nowrap;">+ Pelanggan Baru</button>
								</div>
								<p id="pos-special-note" style="display:none;margin:6px 0 0;font-size:12px;color:#f59e0b;"></p>
							</div>
						</div>
					</div>

					<!-- Daftar Item Keranjang -->
					<div id="cart-list" style="flex:1 0 auto;min-height:160px;overflow-y:auto;padding:12px 20px;">
						<div id="cart-empty" style="text-align:center;padding:60px 20px;color:#64748b;">
							<div style="font-size:48px;margin-bottom:12px;"></div>
							<p style="font-size:14px;">Keranjang transaksi masih kosong.</p>
							<p style="font-size:12px;margin-top:4px;">Klik barang di sebelah kiri untuk menambahkan.</p>
						</div>
						<div id="cart-items" style="display:none;display:flex;flex-direction:column;gap:10px;"></div>
					</div>

					<!-- Ringkasan & Pembayaran -->
					<div class="sb-pos-pay" style="background:#131c2e;border-top:1px solid #1e293b;padding:16px 20px;">
						<!-- Subtotal, Diskon, Grand Total -->
						<div style="display:flex;justify-content:space-between;font-size:13px;color:#94a3b8;margin-bottom:6px;">
							<span>Subtotal</span>
							<span id="txt-subtotal" style="color:#17202b;font-weight:700;">Rp 0</span>
						</div>
						<div id="row-special-discount" style="display:none;justify-content:space-between;font-size:13px;color:#b45309;margin-bottom:10px;">
							<span>Diskon Pelanggan Mitra</span>
							<span id="txt-special-discount">- Rp 0</span>
						</div>
						<div style="display:flex;justify-content:space-between;align-items:center;font-size:13px;color:#43536a;margin-bottom:10px;">
							<span>Diskon Nota (Rp)</span>
							<input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="inp-discount" value="Rp 0" oninput="formatMoneyInput(this); recalcTotals()" style="width:140px;padding:4px 8px;background:#0b1120;border:1px solid #334155;border-radius:6px;color:#fff;text-align:right;font-size:13px;">
						</div>
						<div style="display:flex;justify-content:space-between;font-size:18px;font-weight:700;color:#17202b;padding-top:10px;border-top:1px dashed #334155;margin-bottom:16px;">
							<span>Grand Total</span>
							<span id="txt-grandtotal" style="color:#1d4ed8;">Rp 0</span>
						</div>

						<!-- 0.17.41: cara bayar = 4 tombol besar, satu pilihan.
						     Non-tunai cukup dicatat metodenya (tanpa payment
						     gateway): kasir memastikan uang masuk, lalu selesai. -->
						<div style="font-size:13px;color:#94a3b8;margin-bottom:8px;">Pelanggan bayar pakai apa?</div>
						<input type="hidden" id="pos-payment-method" value="tunai">
						<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px;">
							<button type="button" class="pos-method-btn" data-method="tunai" onclick="setPaymentMethod('tunai')" style="padding:14px 8px;background:#0b1120;border:2px solid #10b981;border-radius:10px;color:#fff;font-size:16px;font-weight:700;cursor:pointer;">Tunai</button>
							<button type="button" class="pos-method-btn" data-method="transfer" onclick="setPaymentMethod('transfer')" style="padding:14px 8px;background:#0b1120;border:2px solid #334155;border-radius:10px;color:#cbd5e1;font-size:16px;font-weight:700;cursor:pointer;">Transfer</button>
							<button type="button" class="pos-method-btn" data-method="qris" onclick="setPaymentMethod('qris')" style="padding:14px 8px;background:#0b1120;border:2px solid #334155;border-radius:10px;color:#cbd5e1;font-size:16px;font-weight:700;cursor:pointer;">QRIS</button>
							<?php if ( ! self::is_marketing_scope() || SettingsRepository::kasbonEnabled() ) : // 0.17.62: kasbon disembunyikan dari Marketing secara bawaan. ?>
							<button type="button" class="pos-method-btn" data-method="kasbon" onclick="setPaymentMethod('kasbon')" style="padding:14px 8px;background:#0b1120;border:2px solid #334155;border-radius:10px;color:#cbd5e1;font-size:16px;font-weight:700;cursor:pointer;">Kasbon / Tempo</button>
							<?php endif; ?>
						</div>
						<div id="payment-hint" style="font-size:13px;color:#94a3b8;margin-bottom:12px;">Terima uang tunai dari pelanggan, lalu ketik jumlahnya di bawah.</div>
						<div style="margin-bottom:12px;">
							<label id="lbl-cash-paid" for="inp-cash-paid" style="display:block;font-size:13px;color:#94a3b8;margin-bottom:6px;">Uang diterima dari pelanggan</label>
							<input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="inp-cash-paid" placeholder="Rp 0" oninput="formatMoneyInput(this); recalcTotals()" style="width:100%;box-sizing:border-box;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:18px;font-weight:700;text-align:right;">
						</div>

						<!-- Quick Cash Buttons -->
						<div id="quick-cash-row" style="display:flex;gap:6px;margin-bottom:12px;">
							<button type="button" onclick="setQuickCash('pas')" style="flex:1;padding:6px;background:#1e293b;color:#cbd5e1;border:none;border-radius:4px;font-size:11px;cursor:pointer;">Uang Pas</button>
							<button type="button" onclick="setQuickCash(50000)" style="flex:1;padding:6px;background:#1e293b;color:#cbd5e1;border:none;border-radius:4px;font-size:11px;cursor:pointer;">50rb</button>
							<button type="button" onclick="setQuickCash(100000)" style="flex:1;padding:6px;background:#1e293b;color:#cbd5e1;border:none;border-radius:4px;font-size:11px;cursor:pointer;">100rb</button>
							<button type="button" onclick="setQuickCash(200000)" style="flex:1;padding:6px;background:#1e293b;color:#cbd5e1;border:none;border-radius:4px;font-size:11px;cursor:pointer;">200rb</button>
							<button type="button" onclick="setQuickCash(500000)" style="flex:1;padding:6px;background:#1e293b;color:#cbd5e1;border:none;border-radius:4px;font-size:11px;cursor:pointer;">500rb</button>
						</div>

						<!-- Kembalian / sisa piutang / lunas pas, sesuai metode -->
						<div style="display:flex;justify-content:space-between;align-items:center;font-size:15px;color:#94a3b8;margin-bottom:16px;">
							<span id="lbl-change">Kembalian</span>
							<span id="txt-change" style="color:#10b981;font-weight:800;font-size:22px;">Rp 0</span>
						</div>

						<!-- Tombol Bayar & Proses -->
						<button id="btn-submit-sale" onclick="submitSale()" style="width:100%;padding:14px;background:#10b981;color:#fff;border:none;border-radius:8px;font-size:16px;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;">
							
							<span id="btn-submit-text">SELESAI — CETAK NOTA</span>
						</button>
					</div>
				</section>
			</div>
		</div>

		<!-- Modal Tutup Shift -->
		<div id="modal-close-shift" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);align-items:center;justify-content:center;z-index:9999;">
			<div style="background:#131c2e;padding:30px;border-radius:16px;width:100%;max-width:400px;border:1px solid #334155;">
				<h3 style="color:#f8fafc;font-size:18px;margin-bottom:12px;">Tutup Shift Kasir #<?php echo esc_html( $shift['id'] ); ?></h3>
				<p style="font-size:13px;color:#94a3b8;margin-bottom:16px;">Hitung total fisik uang tunai di laci kasir saat ini.</p>
				<form id="form-close-shift">
					<input type="hidden" name="action" value="sb_pos_close_shift">
					<input type="hidden" name="shift_id" value="<?php echo esc_attr( $shift['id'] ); ?>">
					<input type="hidden" name="_nonce" value="<?php echo esc_attr( $nonce_shift ); ?>">

					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px;">Uang Tunai Fisik di Laci (Rp)</label>
						<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="closing_cash" required placeholder="Rp 0" style="width:100%;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:16px;font-weight:bold;">
					</div>

					<div style="margin-bottom:20px;">
						<label style="display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px;">Catatan Penutupan</label>
						<textarea name="notes" placeholder="Catatan selisih kas bila ada..." rows="2" style="width:100%;padding:10px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:13px;"></textarea>
					</div>

					<div style="display:flex;gap:10px;">
						<button type="button" onclick="closeCloseShiftModal()" style="flex:1;padding:12px;background:#334155;color:#fff;border:none;border-radius:8px;cursor:pointer;">Batal</button>
						<button type="submit" style="flex:1;padding:12px;background:#dc2626;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Tutup Shift</button>
					</div>
				</form>
			</div>
		</div>

		<!-- Modal Daftar Cepat Pelanggan Baru (0.17.0) -->
		<div id="modal-quick-customer" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);align-items:center;justify-content:center;z-index:9999;">
			<div style="background:#131c2e;padding:30px;border-radius:16px;width:100%;max-width:420px;border:1px solid #334155;">
				<h3 style="color:#f8fafc;font-size:18px;margin-bottom:8px;">Pelanggan Baru</h3>
				<p style="font-size:13px;color:#94a3b8;margin-bottom:16px;">Semua pembeli harus terdaftar — isi nama, alamat lengkap, dan telepon. Kode pelanggan dibuat otomatis dan pelanggan langsung terpilih untuk transaksi ini.</p>
				<form id="form-quick-customer">
					<div style="margin-bottom:12px;">
						<label style="display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px;">Nama Pelanggan *</label>
						<input type="text" id="qc-name" required placeholder="Nama pembeli / nama toko" style="width:100%;padding:10px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:14px;">
					</div>
					<div style="margin-bottom:12px;">
						<label style="display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px;">Alamat Lengkap *</label>
						<textarea id="qc-address" required placeholder="Jalan, nomor, RT/RW, kelurahan, kecamatan, kota" rows="2" style="width:100%;padding:10px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:13px;"></textarea>
					</div>
					<div style="margin-bottom:20px;">
						<label style="display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px;">Telepon / WhatsApp *</label>
						<input type="text" id="qc-phone" required placeholder="08xxxxxxxxxx" style="width:100%;padding:10px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:14px;">
					</div>
					<div style="display:flex;gap:10px;">
						<button type="button" onclick="closeCustomerModal()" style="flex:1;padding:12px;background:#334155;color:#fff;border:none;border-radius:8px;cursor:pointer;">Batal</button>
						<button type="submit" id="btn-qc-submit" style="flex:1;padding:12px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer;">Simpan &amp; Pilih</button>
					</div>
				</form>
			</div>
		</div>

		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-confirm.css' ); ?>">
		<script src="<?php echo esc_url( SB_PLUGIN_URL . 'assets/js/sb-confirm.js' ); ?>"></script>
		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-notify.css?ver=' . SB_VERSION ); ?>">
		<script src="<?php echo esc_url( SB_PLUGIN_URL . 'assets/js/sb-notify.js?ver=' . SB_VERSION ); ?>"></script>

		<?php echo MoneyFormat::script(); ?>

		<script>
		let cart = [];
		// K5 (0.17.15): satu kunci idempotensi per transaksi/keranjang.
		// Dibuat saat percobaan kirim pertama dan dipakai ulang pada
		// setiap retry transaksi yang sama (mis. sesudah error
		// jaringan padahal server sudah commit) — server
		// mengembalikan dokumen asal, bukan membuat penjualan kedua.
		// Kunci baru hanya dibuat sesudah kasir menekan OK pada
		// pop-up sukses (keranjang baru).
		let checkoutKey = null;
		const warehouseId = <?php echo (int) $warehouse_id; ?>;
		const shiftId = <?php echo (int) $shift['id']; ?>;
		const cashierId = <?php echo (int) $user->ID; ?>;
		const ajaxUrl = '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>';
		const checkoutNonce = '<?php echo esc_attr( $nonce_checkout ); ?>';
		window.SB_MARKETING_MODE = <?php echo self::is_marketing_scope() ? 'true' : 'false'; ?>;
		if (window.SB_MARKETING_MODE) { document.querySelectorAll('#quick-cash-row').forEach(function(el){el.style.display='none';}); var inp=document.getElementById('inp-cash-paid'); if(inp){inp.closest('div').style.display='none';} var bt=document.getElementById('btn-submit-text'); if(bt){bt.textContent='BUAT PENJUALAN — KIRIM KE KASIR';} var hint=document.getElementById('payment-hint'); if(hint){hint.textContent='Pilih cara bayar pelanggan. Uang diterima kasir dan harus lunas.';} }
		const customerNonce = '<?php echo esc_attr( $nonce_customer ); ?>';
		const canEditPrice = <?php echo $can_edit_price ? 'true' : 'false'; ?>;

		// SEDANG Tema 9 (0.17.37): escape semua nilai teks yang masuk
		// innerHTML keranjang (nama/SKU/satuan produk) — sink ini
		// dulu mengandalkan sanitasi input saja.
		function escapeHtml(value) {
			return String(value ?? '').replace(/[&<>"']/g, function (c) {
				return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
			});
		}

		// SEDANG Tema 9 (0.17.37): total baris dihitung integer
		// berskala 4 desimal persis seperti server
		// (Decimal::qtyTimesMoney, bulat setengah ke atas) — total
		// layar tidak lagi selisih Rp1 dari dokumen server untuk
		// qty pecahan seperti 2,675.
		function lineGross(item) {
			return Math.floor((Math.round(item.qty * 10000) * item.unit_price + 5000) / 10000);
		}
		function lineTotal(item) {
			const gross = lineGross(item);
			return gross - Math.max(0, Math.min(item.discount || 0, gross));
		}
		function cartSubtotal() {
			let subtotal = 0;
			cart.forEach(i => subtotal += lineTotal(i));
			return subtotal;
		}

		// ── Filter Produk & Kategori ─────────────────────────────────────────
		let selectedGrade=''; let selectedCat='0';
		function filterGrade(g){ selectedGrade=g; document.querySelectorAll('.grade-pill').forEach(p=>p.classList.toggle('active',p.dataset.grade===g)); applyFilter(selectedCat, document.getElementById('pos-search').value.toLowerCase().trim()); }
		function filterCategory(catId) { selectedCat = String(catId || '0'); applyFilter(selectedCat, document.getElementById('pos-search').value.toLowerCase().trim()); }

		document.getElementById('pos-search').addEventListener('input', function(e) {
			const search = e.target.value.toLowerCase().trim();
			applyFilter(selectedCat, search);
		});

		function applyFilter(catId, search) {
			document.querySelectorAll('.product-card').forEach(card => {
				const cardCat = parseInt(card.dataset.cat);
				const cardName = card.dataset.name;
				const cardSku = card.dataset.sku;

				let matchCat = (!catId || catId === '0' || String(catId).split(',').map(Number).includes(cardCat));
				let matchSearch = (!search || cardName.includes(search) || cardSku.includes(search));
				let matchGrade = (!selectedGrade || card.dataset.grade === selectedGrade);

				card.style.display = (matchCat && matchSearch && matchGrade) ? 'flex' : 'none';
			});
		}

		// ── Keranjang Transaksi ──────────────────────────────────────────────
		function addToCart(el) {
			if (el.dataset.disabled === '1') { return; }
			const id = parseInt(el.dataset.id);
			const sku = el.dataset.sku.toUpperCase();
			const name = el.querySelector('h4').textContent;
			const unit = el.dataset.unit;
			const unitId = parseInt(el.dataset.unitId);
			const retailPrice = parseInt(el.dataset.retail);
			const wholesalePrice = parseInt(el.dataset.wholesale);
			const projectPrice = parseInt(el.dataset.project);
			const stock = parseFloat(el.dataset.stock);
			const gradeLabel = el.dataset.gradeLabel || 'Tanpa grade';

			const existing = cart.find(i => i.id === id);
			if (existing) {
				existing.qty += 1;
			} else {
				cart.push({
					id: id,
					sku: sku,
					name: name,
					unit: unit,
					unit_id: unitId,
					price_tier: 'retail',
					price_retail: retailPrice,
					price_wholesale: wholesalePrice,
					price_project: projectPrice,
					unit_price: retailPrice,
					price_edited: false,
					qty: 1,
					discount: 0,
					stock: stock,
					grade: gradeLabel
				});
			}
			renderCart();
		}

		function renderCart() {
			const emptyBox = document.getElementById('cart-empty');
			const itemsBox = document.getElementById('cart-items');

			if (cart.length === 0) {
				emptyBox.style.display = 'block';
				itemsBox.style.display = 'none';
				itemsBox.innerHTML = '';
				recalcTotals();
				return;
			}

			emptyBox.style.display = 'none';
			itemsBox.style.display = 'flex';
			itemsBox.innerHTML = '';

			cart.forEach((item, index) => {
				const totalBaris = lineTotal(item);
				const div = document.createElement('div');
				div.style.cssText = 'background:#fff;border:1px solid #dde3ea;border-radius:8px;padding:12px;display:flex;flex-direction:column;gap:8px;';

				div.innerHTML = `
					<div style="display:flex;justify-content:space-between;align-items:start;">
						<div>
							<div style="font-size:13px;font-weight:600;color:#17202b;">${escapeHtml(item.name)}</div>
							<div style="font-size:11px;color:#5b6b7d;">${escapeHtml(item.sku)} — <strong style="color:#92400e;">${escapeHtml(item.grade || 'Tanpa grade')}</strong> — Satuan: ${escapeHtml(item.unit)}</div>
						</div>
						<button onclick="removeFromCart(${index})" aria-label="Hapus barang dari keranjang" style="background:transparent;border:none;color:#ef4444;cursor:pointer;font-size:18px;width:44px;height:44px;flex:0 0 44px;">✕</button>
					</div>

					<div class="sb-cart-controls" style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
						<!-- Tier Harga -->
						<select onchange="changeTier(${index}, this.value)" style="flex:1 1 150px;min-width:0;min-height:44px;padding:4px 8px;background:#fff;border:1px solid #c3cedb;border-radius:4px;color:#26364c;font-size:13px;">
							<option value="retail" ${item.price_tier === 'retail' ? 'selected' : ''}>Retail (Rp ${item.price_retail.toLocaleString('id-ID')})</option>
							<option value="wholesale" ${item.price_tier === 'wholesale' ? 'selected' : ''}>Grosir (Rp ${item.price_wholesale.toLocaleString('id-ID')})</option>
							<option value="project" ${item.price_tier === 'project' ? 'selected' : ''}>Proyek (Rp ${item.price_project.toLocaleString('id-ID')})</option>
						</select>

						<!-- Harga Satuan: input hanya untuk Super Admin (cap sb_edit_pos_price), kasir melihat teks terkunci -->
						${canEditPrice ? `
							<div style="display:flex;flex-direction:column;gap:2px;">
								<input type="number" min="1" step="any" value="${item.unit_price}" onchange="setUnitPrice(${index}, this.value)" title="Harga satuan — dapat diedit Super Admin" style="width:110px;padding:4px 8px;background:#fffbeb;border:1px solid #b45309;border-radius:4px;color:#92400e;font-size:12px;font-weight:600;text-align:right;">
								${item.price_edited
									? '<span style="font-size:10px;color:#f59e0b;">✎ diubah dari harga master</span>'
									: '<span style="font-size:10px;color:#64748b;">✎ harga satuan (Super Admin)</span>'}
							</div>
						` : `
							<div style="font-size:12px;color:#26364c;white-space:nowrap;">Rp ${item.unit_price.toLocaleString('id-ID')} <span style="color:#64748b;">/ ${escapeHtml(item.unit)}</span></div>
						`}

						<!-- Qty Stepper -->
						<div style="display:flex;align-items:center;gap:4px;">
							<button onclick="changeQty(${index}, -1)" style="width:44px;height:44px;flex:0 0 44px;font-size:18px;background:#eef2f6;border:1px solid #c3cedb;color:#17202b;border-radius:4px;cursor:pointer;">-</button>
							<input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal value="${formatDecimal(item.qty)}" oninput="formatDecimalInput(this)" onchange="setQty(${index}, parseDecimal(this.value))" style="width:64px;min-height:44px;text-align:center;padding:2px 4px;background:#fff;border:1px solid #c3cedb;border-radius:4px;color:#17202b;font-size:12px;">
							<button onclick="changeQty(${index}, 1)" style="width:44px;height:44px;flex:0 0 44px;font-size:18px;background:#eef2f6;border:1px solid #c3cedb;color:#17202b;border-radius:4px;cursor:pointer;">+</button>
						</div>

						<!-- Subtotal baris -->
						<div style="font-size:13px;font-weight:700;color:#1d4ed8;text-align:right;">
							Rp ${totalBaris.toLocaleString('id-ID')}
						</div>
					</div>
				`;
				itemsBox.appendChild(div);
			});

			recalcTotals();
		}

		function changeQty(index, delta) {
			cart[index].qty = Math.max(1, cart[index].qty + delta);
			renderCart();
		}

		function setQty(index, val) {
			const n = parseDecimal(val);
			cart[index].qty = (isNaN(n) || n <= 0) ? 1 : n;
			renderCart();
		}

		function changeTier(index, tier) {
			cart[index].price_tier = tier;
			if (tier === 'retail') cart[index].unit_price = cart[index].price_retail;
			if (tier === 'wholesale') cart[index].unit_price = cart[index].price_wholesale;
			if (tier === 'project') cart[index].unit_price = cart[index].price_project;
			cart[index].price_edited = false;
			renderCart();
		}

		// Edit harga satuan (UI hanya dirender untuk Super Admin; server
		// tetap memvalidasi capability di checkout — tampilan bukan penjaga).
		function setUnitPrice(index, val) {
			const item = cart[index];
			const tierPrice = item.price_tier === 'wholesale' ? item.price_wholesale
				: (item.price_tier === 'project' ? item.price_project : item.price_retail);
			const n = parseInt(val);
			if (isNaN(n) || n <= 0) {
				item.unit_price = tierPrice;
				item.price_edited = false;
			} else {
				item.unit_price = n;
				item.price_edited = (n !== tierPrice);
			}
			renderCart();
		}

		function removeFromCart(index) {
			cart.splice(index, 1);
			renderCart();
		}

		// ── Pelanggan Mitra (0.17.2) ──────────────────────────────────────
		// Persentase diskon pelanggan Mitra yang sedang terpilih.
		// Persen TIDAK lagi di-dump untuk semua pelanggan di HTML:
		// diambil per pelanggan terpilih lewat sb_pos_customer_terms
		// lalu di-cache selama halaman terbuka. Server menghitung
		// ulang nilai yang sama — tampilan di sini hanya cermin agar
		// total di layar sama dengan total yang disimpan.
		const posCustomerTerms = {};
		let posTermsRequestSeq = 0;
		function selectedCustomerOption() {
			const sel = document.getElementById('pos-customer');
			if (!sel || sel.selectedIndex < 0) { return null; }
			return sel.options[sel.selectedIndex] || null;
		}
		function selectedSpecialPct() {
			const opt = selectedCustomerOption();
			if (!opt || opt.getAttribute('data-special') !== '1') { return 0; }
			const pct = posCustomerTerms[opt.value];
			return typeof pct === 'number' ? pct : 0;
		}
		function selectedSpecialTermsLoaded() {
			const opt = selectedCustomerOption();
			if (!opt || opt.getAttribute('data-special') !== '1') { return true; }
			return typeof posCustomerTerms[opt.value] === 'number';
		}
		function loadSelectedCustomerTerms() {
			const opt = selectedCustomerOption();
			const note = document.getElementById('pos-special-note');
			if (!opt || opt.getAttribute('data-special') !== '1' || typeof posCustomerTerms[opt.value] === 'number') {
				return;
			}
			const customerId = opt.value;
			const seq = ++posTermsRequestSeq;
			note.textContent = 'Pelanggan Mitra — memuat diskon otomatis…';
			note.style.display = 'block';
			const form = new FormData();
			form.append('action', 'sb_pos_customer_terms');
			form.append('_nonce', customerNonce);
			form.append('customer_id', customerId);
			fetch(ajaxUrl, { method: 'POST', body: form })
				.then(r => r.json())
				.then(res => {
					if (res && res.success) {
						posCustomerTerms[customerId] = parseFloat(res.data.discount_pct) || 0;
					} else if (seq === posTermsRequestSeq) {
						note.textContent = 'Diskon Mitra gagal dimuat. Pilih ulang pelanggan ini sebelum transaksi.';
						note.style.display = 'block';
					}
					// Hanya segarkan layar bila pelanggan ini masih terpilih.
					const current = selectedCustomerOption();
					if (current && current.value === customerId) { onCustomerChange(); }
				})
				.catch(() => {
					if (seq === posTermsRequestSeq) {
						note.textContent = 'Diskon Mitra gagal dimuat (jaringan). Pilih ulang pelanggan ini sebelum transaksi.';
						note.style.display = 'block';
					}
				});
		}

		function specialDiscountFor(subtotal) {
			const pct = selectedSpecialPct();
			if (pct <= 0 || subtotal <= 0) { return 0; }
			// Berskala persis server (Decimal::percentOf).
			return Math.floor((subtotal * Math.round(pct * 10000) + 500000) / 1000000);
		}

		function onCustomerChange() {
			loadSelectedCustomerTerms();
			const pct = selectedSpecialPct();
			const note = document.getElementById('pos-special-note');
			if (!selectedSpecialTermsLoaded()) {
				// Catatan "memuat/gagal" dari loadSelectedCustomerTerms
				// jangan ditimpa; total belum final sampai persen tiba.
				if (!note.textContent) {
					note.textContent = 'Pelanggan Mitra — memuat diskon otomatis…';
					note.style.display = 'block';
				}
			} else if (pct > 0) {
				note.textContent = 'Pelanggan Mitra — diskon otomatis ' + pct.toLocaleString('id-ID') + '% dari subtotal.';
				note.style.display = 'block';
			} else {
				note.style.display = 'none';
			}
			recalcTotals();
		}

		// ── Pemilih Pelanggan Bisa Dicari (0.17.9) ───────────────────────────
		// Daftar turun dibangun dari opsi <select id="pos-customer"> yang
		// sudah dirender server (filter client-side atas nama/kode, tanpa
		// endpoint baru). Select asli disembunyikan tapi tetap menyimpan
		// nilai terpilih, jadi selectedSpecialPct(), submitSale(), dan
		// checkout membaca pelanggan seperti semula.
		function buildCustomerPicker() {
			const sel = document.getElementById('pos-customer');
			const list = document.getElementById('pos-customer-list');
			if (!sel || !list) { return; }
			list.innerHTML = '';
			sel.querySelectorAll('optgroup').forEach(function (group) {
				const head = document.createElement('div');
				head.className = 'pos-customer-group';
				head.dataset.group = group.id || '';
				head.textContent = group.label;
				head.style.cssText = 'padding:8px 12px 4px;font-size:11px;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:0.5px;';
				list.appendChild(head);
				group.querySelectorAll('option').forEach(function (opt) {
					const item = document.createElement('div');
					item.className = 'pos-customer-item';
					item.dataset.value = opt.value;
					item.dataset.group = group.id || '';
					item.dataset.search = opt.textContent.toLowerCase();
					item.textContent = opt.textContent.trim();
					item.style.cssText = 'padding:8px 12px;font-size:13px;color:#f8fafc;cursor:pointer;';
					item.addEventListener('mouseenter', function () { item.style.background = '#1e293b'; });
					item.addEventListener('mouseleave', function () { item.style.background = ''; });
					item.addEventListener('click', function () { selectCustomer(opt.value); });
					list.appendChild(item);
				});
			});
			const empty = document.createElement('div');
			empty.className = 'pos-customer-empty';
			empty.textContent = 'Tidak ada pelanggan yang cocok.';
			empty.style.cssText = 'display:none;padding:12px;font-size:13px;color:#94a3b8;text-align:center;';
			list.appendChild(empty);
		}

		function filterCustomerPicker() {
			const input = document.getElementById('pos-customer-search');
			const list = document.getElementById('pos-customer-list');
			if (!input || !list) { return; }
			const q = input.value.toLowerCase().trim();
			if (q === '') {
				// Kolom dikosongkan = batal memilih pelanggan.
				document.getElementById('pos-customer').value = '';
				onCustomerChange();
			}
			let anyVisible = false;
			list.querySelectorAll('.pos-customer-item').forEach(function (item) {
				const show = !q || item.dataset.search.indexOf(q) !== -1;
				item.style.display = show ? 'block' : 'none';
				if (show) { anyVisible = true; }
			});
			list.querySelectorAll('.pos-customer-group').forEach(function (head) {
				const hasVisible = Array.from(list.querySelectorAll('.pos-customer-item[data-group="' + head.dataset.group + '"]')).some(function (it) { return it.style.display !== 'none'; });
				head.style.display = hasVisible ? 'block' : 'none';
			});
			const empty = list.querySelector('.pos-customer-empty');
			if (empty) { empty.style.display = (q !== '' && !anyVisible) ? 'block' : 'none'; }
			list.style.display = 'block';
		}

		function selectCustomer(value) {
			const sel = document.getElementById('pos-customer');
			const input = document.getElementById('pos-customer-search');
			const list = document.getElementById('pos-customer-list');
			if (!sel) { return; }
			sel.value = String(value);
			const opt = sel.options[sel.selectedIndex];
			if (input && opt) { input.value = opt.textContent.trim(); }
			if (list) { list.style.display = 'none'; }
			onCustomerChange();
		}

		// Wiring pemilih pelanggan (dijalankan sekali saat POS dimuat).
		(function initCustomerPicker() {
			const input = document.getElementById('pos-customer-search');
			const list = document.getElementById('pos-customer-list');
			if (!input || !list) { return; }
			buildCustomerPicker();
			input.addEventListener('input', filterCustomerPicker);
			input.addEventListener('focus', filterCustomerPicker);
			input.addEventListener('keydown', function (e) {
				if (e.key === 'Escape') { list.style.display = 'none'; }
			});
			document.addEventListener('click', function (e) {
				const picker = document.getElementById('pos-customer-picker');
				if (picker && !picker.contains(e.target)) { list.style.display = 'none'; }
			});
		})();

		function recalcTotals() {
			const subtotal = cartSubtotal();

			const discInp = parseRupiah(document.getElementById('inp-discount').value) || 0;
			// 0.17.2: diskon pelanggan khusus di atas diskon kasir.
			const specialDisc = specialDiscountFor(subtotal);
			const grandTotal = Math.max(0, subtotal - discInp - specialDisc);

			document.getElementById('txt-subtotal').textContent = 'Rp ' + subtotal.toLocaleString('id-ID');
			document.getElementById('txt-grandtotal').textContent = 'Rp ' + grandTotal.toLocaleString('id-ID');

			const specialRow = document.getElementById('row-special-discount');
			if (specialDisc > 0) {
				specialRow.style.display = 'flex';
				document.getElementById('txt-special-discount').textContent = '- Rp ' + specialDisc.toLocaleString('id-ID');
			} else {
				specialRow.style.display = 'none';
			}

			const method = document.getElementById('pos-payment-method').value;
			const inp = document.getElementById('inp-cash-paid');
			const changeTxt = document.getElementById('txt-change');
			const changeLbl = document.getElementById('lbl-change');

			// 0.17.41: transfer/QRIS nominalnya otomatis pas sebesar
			// total — kasir tidak mengetik apa pun, cukup pastikan
			// uangnya sudah masuk. Kotak nominal dikunci (readonly).
			if (method === 'transfer' || method === 'qris') {
				setMoneyInput(inp, grandTotal);
				changeLbl.textContent = 'Status';
				changeTxt.textContent = 'Lunas pas';
				changeTxt.style.color = '#38bdf8';
				return;
			}

			const cashPaid = parseRupiah(inp.value) || 0;
			if (method === 'kasbon') {
				// Kasbon: yang tampil sisa piutang, bukan kembalian.
				changeLbl.textContent = 'Sisa piutang (tempo)';
				changeTxt.textContent = 'Rp ' + Math.max(0, grandTotal - cashPaid).toLocaleString('id-ID');
				changeTxt.style.color = '#f59e0b';
				return;
			}

			changeLbl.textContent = 'Kembalian';
			const change = cashPaid - grandTotal;
			if (cashPaid === 0) {
				changeTxt.textContent = 'Rp 0';
				changeTxt.style.color = '#94a3b8';
			} else if (change >= 0) {
				changeTxt.textContent = 'Rp ' + change.toLocaleString('id-ID');
				changeTxt.style.color = '#10b981';
			} else {
				changeTxt.textContent = 'Kurang Rp ' + Math.abs(change).toLocaleString('id-ID');
				changeTxt.style.color = '#ef4444';
			}
		}

		// 0.17.41: satu tombol metode = satu pilihan jelas. Teks
		// petunjuk, label nominal, dan tombol selesai mengikuti
		// metode supaya kasir tidak menebak langkah berikutnya.
		function setPaymentMethod(method) {
			document.getElementById('pos-payment-method').value = method;
			document.querySelectorAll('.pos-method-btn').forEach(function (btn) {
				const active = btn.getAttribute('data-method') === method;
				btn.style.borderColor = active ? '#10b981' : '#334155';
				btn.style.color = active ? '#fff' : '#cbd5e1';
				btn.style.background = active ? '#064e3b' : '#0b1120';
			});
			const inp = document.getElementById('inp-cash-paid');
			const hint = document.getElementById('payment-hint');
			const lbl = document.getElementById('lbl-cash-paid');
			const quick = document.getElementById('quick-cash-row');
			const submitTxt = document.getElementById('btn-submit-text');
			if (method === 'transfer') {
				hint.textContent = 'Minta pelanggan transfer sebesar total belanja. Sesudah uang masuk (cek mutasi), tekan tombol selesai di bawah — nominal sudah terisi pas, tidak perlu diketik.';
				lbl.textContent = 'Jumlah dibayar (otomatis pas)';
				inp.readOnly = true;
				quick.style.display = 'none';
				submitTxt.textContent = 'UANG SUDAH MASUK — SELESAI & CETAK NOTA';
			} else if (method === 'qris') {
				hint.textContent = 'Minta pelanggan scan QRIS sebesar total belanja. Sesudah pembayaran berhasil, tekan tombol selesai di bawah — nominal sudah terisi pas, tidak perlu diketik.';
				lbl.textContent = 'Jumlah dibayar (otomatis pas)';
				inp.readOnly = true;
				quick.style.display = 'none';
				submitTxt.textContent = 'QRIS SUDAH DIBAYAR — SELESAI & CETAK NOTA';
			} else if (method === 'kasbon') {
				hint.textContent = 'Pelanggan belum bayar penuh — sisanya jadi piutang/tempo dan ditagih kemudian. Bila ada uang muka, ketik jumlahnya; bila tidak ada, kosongkan saja.';
				lbl.textContent = 'Uang muka sekarang (boleh kosong)';
				inp.readOnly = false;
				inp.value = '';
				quick.style.display = 'none';
				submitTxt.textContent = 'SIMPAN KASBON & CETAK NOTA';
			} else {
				hint.textContent = 'Terima uang tunai dari pelanggan, lalu ketik jumlahnya di bawah.';
				lbl.textContent = 'Uang diterima dari pelanggan';
				inp.readOnly = false;
				inp.value = '';
				quick.style.display = 'flex';
				submitTxt.textContent = 'SELESAI — CETAK NOTA';
			}
			recalcTotals();
		}

		function setQuickCash(val) {
			const subtotal = cartSubtotal();
			const disc = parseRupiah(document.getElementById('inp-discount').value) || 0;
			const grand = Math.max(0, subtotal - disc - specialDiscountFor(subtotal));

			if (val === 'pas') {
				setMoneyInput(document.getElementById('inp-cash-paid'), grand);
			} else {
				setMoneyInput(document.getElementById('inp-cash-paid'), val);
			}
			recalcTotals();
		}

		// ── Daftar Cepat Pelanggan Baru (0.17.0) ────────────────────────────
		function openCustomerModal() {
			document.getElementById('modal-quick-customer').style.display = 'flex';
			document.getElementById('qc-name').focus();
		}
		function closeCustomerModal() {
			document.getElementById('modal-quick-customer').style.display = 'none';
		}

		document.getElementById('form-quick-customer').addEventListener('submit', function(e) {
			e.preventDefault();
			const btn = document.getElementById('btn-qc-submit');
			btn.disabled = true;
			btn.textContent = 'Menyimpan...';

			const form = new FormData();
			form.append('action', 'sb_pos_customer_quick');
			form.append('_nonce', customerNonce);
			form.append('name', document.getElementById('qc-name').value);
			form.append('address', document.getElementById('qc-address').value);
			form.append('phone', document.getElementById('qc-phone').value);

			fetch(ajaxUrl, { method: 'POST', body: form })
			.then(r => r.json())
			.then(res => {
				btn.disabled = false;
				btn.textContent = 'Simpan & Pilih';
				if (res && res.success) {
					const sel = document.getElementById('pos-customer');
					const opt = document.createElement('option');
					opt.value = res.data.id;
					opt.textContent = res.data.name + ' (' + res.data.code + ')';
					// 0.17.2: daftar cepat SELALU pelanggan biasa — opsi baru
					// masuk grup Biasa, tidak pernah ke suggestion khusus.
					opt.setAttribute('data-special', '0');
					const regularGroup = document.getElementById('pos-group-regular');
					if (regularGroup) { regularGroup.appendChild(opt); } else { sel.appendChild(opt); }
					// Masukkan pelanggan baru ke daftar picker lalu pilih:
					// selectCustomer() mengisi kolom ketik + memanggil
					// onCustomerChange() (hitung ulang diskon khusus).
					buildCustomerPicker();
					selectCustomer(res.data.id);
					closeCustomerModal();
					document.getElementById('form-quick-customer').reset();
					SbNotify.show('Pelanggan "' + res.data.name + '" (' + res.data.code + ') terdaftar dan sudah terpilih.', { variant: 'success', title: 'Pelanggan Terdaftar' });
				} else {
					SbNotify.show('Gagal mendaftarkan pelanggan: ' + (res?.data?.message || 'Terjadi kesalahan sistem.'), { variant: 'error', title: 'Gagal Mendaftarkan Pelanggan' });
				}
			})
			.catch(err => {
				btn.disabled = false;
				btn.textContent = 'Simpan & Pilih';
				SbNotify.show('Terjadi kesalahan jaringan saat mendaftarkan pelanggan.', { variant: 'error', title: 'Kesalahan Jaringan' });
			});
		});

		// ── Submit Transaksi Kasir ──────────────────────────────────────────
		function submitSale() {
			if (cart.length === 0) {
				SbNotify.show('Keranjang belanja kosong! Pilih barang terlebih dahulu.', { variant: 'error', title: 'Keranjang Kosong' });
				return;
			}

			// 0.17.0: pelanggan WAJIB — tidak ada penjualan umum.
			if (!document.getElementById('pos-customer').value) {
				SbNotify.show('Pilih pelanggan dulu, atau daftarkan pelanggan baru lewat tombol "+ Pelanggan Baru" — penjualan umum tidak tersedia.', { variant: 'error', title: 'Pelanggan Belum Dipilih' });
				return;
			}

			if (!selectedSpecialTermsLoaded()) {
				SbNotify.show('Diskon Mitra pelanggan terpilih belum termuat. Tunggu sebentar atau pilih ulang pelanggan, supaya total tidak salah.', { variant: 'error', title: 'Diskon Mitra Belum Siap' });
				loadSelectedCustomerTerms();
				return;
			}

			const subtotal = cartSubtotal();
			const disc = parseRupiah(document.getElementById('inp-discount').value) || 0;
			// 0.17.2: grand total layar sudah termasuk diskon pelanggan khusus.
			const grand = Math.max(0, subtotal - disc - specialDiscountFor(subtotal));

			const method = document.getElementById('pos-payment-method').value;
			let paid = parseRupiah(document.getElementById('inp-cash-paid').value) || 0;
		if (window.SB_MARKETING_MODE) { proceedSale(disc, method, 0); return; }

			// 0.17.41: transfer/QRIS selalu pas sebesar total (kotak
			// nominal terkunci) — kasir tidak bisa salah ketik dan
			// tidak ada lagi pesan error nominal sebagian. Aturan
			// server 0.17.32 tetap sama persis.
			if (method === 'transfer' || method === 'qris') {
				paid = grand;
			}

			// Kasbon dengan uang muka menutup total itu bukan kasbon
			// — arahkan ke Tunai supaya uangnya tercatat masuk kas.
			if (method === 'kasbon' && grand > 0 && paid >= grand) {
				SbNotify.show('Uang muka sudah menutup total belanja. Pakai cara bayar Tunai saja supaya uangnya tercatat masuk kas.', { variant: 'error', title: 'Ini Bukan Kasbon' });
				return;
			}

			if (method === 'tunai' && paid < grand) {
				const sisa = grand - paid;
				const pesan = paid === 0
					? 'Uang diterima masih kosong. Simpan sebagai piutang/tempo sebesar Rp ' + sisa.toLocaleString('id-ID') + '?'
					: 'Uang diterima kurang Rp ' + sisa.toLocaleString('id-ID') + ' dari total. Kekurangannya dicatat sebagai piutang/tempo. Lanjutkan?';
				if (window.SbConfirm && window.SbConfirm.show) {
					window.SbConfirm.show(pesan).then(function (ok) {
						if (ok) { proceedSale(disc, method, paid); }
					});
				} else {
					proceedSale(disc, method, paid);
				}
				return;
			}
			proceedSale(disc, method, paid);
		}

		function proceedSale(disc, method, paid) {
			const btn = document.getElementById('btn-submit-sale');
			const txt = document.getElementById('btn-submit-text');
			btn.disabled = true;
			txt.textContent = 'Memproses Transaksi & Mutasi Stok...';

			// K5 (0.17.15): token idempotensi per TRANSAKSI, bukan per
			// percobaan. Token yang sama dipakai ulang pada retry
			// (error jaringan / klik ulang) — server menyimpan token
			// di dokumen penjualan (checkout_idempotency_key) dan
			// mengembalikan dokumen asal tanpa penjualan kedua; token
			// yang sama juga menjadi kunci pembayaran C-13. Token
			// baru dibuat hanya sesudah kasir menekan OK (lihat
			// resetAfterSale).
			if (!checkoutKey) {
				checkoutKey = (window.crypto && crypto.randomUUID)
					? crypto.randomUUID()
					: ('pos-' + Date.now() + '-' + Math.random().toString(36).slice(2));
			}
			const idemKey = checkoutKey;

			const payload = {
				action: 'sb_pos_checkout',
				_nonce: checkoutNonce,
				invoice_type: document.getElementById('pos-invoice-type').value,
				customer_id: document.getElementById('pos-customer').value || null,
				warehouse_id: warehouseId,
				shift_id: shiftId,
				discount_amount: disc,
				payment_method: method,
				paid_amount: paid,
				idempotency_key: idemKey,
				items: cart.map(i => ({
					product_id: i.id,
					unit_id: i.unit_id,
					qty: i.qty,
					unit_price: i.unit_price,
					price_tier: i.price_tier,
					discount_amount: i.discount
				}))
			};

			fetch(ajaxUrl + '?action=sb_pos_checkout', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(payload)
			})
			.then(r => r.json())
			.then(res => {
				btn.disabled = false;
				txt.textContent = 'BAYAR & CETAK STRUK';

				if (res && res.success) {
					// B3 (uji staging 18 Des 2026): keranjang dibersihkan
					// LANGSUNG begitu transaksi berhasil — dulu reset
					// menunggu OK dialog, dan bila dialog cetak/modal
					// macet keranjang lama tertinggal sampai muat ulang
					// (risiko transaksi dobel). Cetak nota otomatis
					// sesudah reset, dialog sukses terakhir.
					const resetAfterSale = function () {
						cart = [];
						// K5: transaksi diakui kasir (OK) — keranjang
						// berikutnya adalah transaksi baru, kunci baru.
						checkoutKey = null;
						document.getElementById('inp-discount').value = 'Rp 0';
						document.getElementById('inp-cash-paid').value = '';
						// 0.17.41: pelanggan berikutnya mulai lagi dari
						// Tunai — jangan sampai kasbon/transfer pelanggan
						// sebelumnya terbawa tanpa disadari kasir.
						setPaymentMethod('tunai');
						renderCart();
					};
					resetAfterSale();
					// B3 lanjutan (uji ulang staging 0.17.49): JANGAN
					// cetak otomatis lewat iframe tersembunyi —
					// print() iframe memanggil pratinjau cetak modal
					// Chrome yang memblokir halaman: dialog sukses
					// terlihat tapi OK/Enter tidak sampai, nota tidak
					// tampil, kasir harus muat ulang. Nota dibuka dari
					// tombol Cetak Nota di dialog (gestur pengguna,
					// tab baru berisi nota + tombol cetaknya).
					if (window.SbNotify && window.SbNotify.show) {
						if (window.SB_MARKETING_MODE) {
							// 0.17.89: nota/invoice Marketing masuk
							// antrean kasir — Marketing tidak mencetak
							// dan tidak menerima uang. Stok + surat
							// jalan keluar sesudah kasir lunas, lalu
							// kasir yang mencetak.
							window.SbNotify.show('Nota/invoice masuk antrean kasir. Arahkan pelanggan bayar lunas di kasir.', {
								variant: 'success',
								title: 'Terkirim ke Kasir',
								lines: [
									'No. Dokumen: ' + res.data.doc_number,
									'Total: Rp ' + Number(res.data.grand_total).toLocaleString('id-ID'),
									'Stok + surat jalan keluar sesudah kasir menerima lunas, lalu kasir mencetak.'
								]
							});
						} else {
							window.SbNotify.show('Transaksi berhasil diterbitkan.', {
								variant: 'success',
								title: 'Transaksi Berhasil Terbit',
								printUrl: ajaxUrl + '?action=sb_pos_print&id=' + res.data.sale_id + '&_nonce=' + checkoutNonce,
								printLabel: '🖨 Cetak Nota',
								lines: [
									'No. Dokumen: ' + res.data.doc_number,
									'Total: Rp ' + Number(res.data.grand_total).toLocaleString('id-ID')
								]
							});
						}
					}
				} else {
					SbNotify.show('Transaksi Gagal: ' + (res?.data?.message || 'Terjadi kesalahan sistem.'), { variant: 'error', title: 'Transaksi Gagal' });
				}
			})
			.catch(err => {
				btn.disabled = false;
				txt.textContent = 'BAYAR & CETAK STRUK';
				SbNotify.show('Terjadi kesalahan jaringan saat checkout.', { variant: 'error', title: 'Kesalahan Jaringan' });
			});
		}


		// ── Modal Tutup Shift ────────────────────────────────────────────────
		function openCloseShiftModal() {
			document.getElementById('modal-close-shift').style.display = 'flex';
		}
		function closeCloseShiftModal() {
			document.getElementById('modal-close-shift').style.display = 'none';
		}

		document.getElementById('form-close-shift').addEventListener('submit', function(e) {
			e.preventDefault();
			// SEDANG Tema 9 (0.17.37): kas akhir negatif ditolak di UI
			// (server juga menolak).
			if (parseRupiah(this.querySelector('[name="closing_cash"]').value) < 0) {
				SbNotify.show('Uang tunai fisik akhir shift tidak boleh negatif.', { variant: 'error', title: 'Kas Akhir Tidak Valid' });
				return;
			}
			const form = new FormData(this);
			fetch(ajaxUrl, {
				method: 'POST',
				body: form
			})
			.then(r => r.json())
			.then(res => {
				if (res.success) {
					// B5: tampilkan ringkasan kas + selisih sebelum muat ulang.
					const sm = res.data && res.data.summary ? res.data.summary : null;
					const rp = function (n) { return 'Rp ' + Number(n || 0).toLocaleString('id-ID'); };
					const lines = sm ? [
						'Modal awal: ' + rp(sm.opening_cash),
						'Tunai masuk: ' + rp(sm.cash_sales),
						'Refund tunai: ' + rp(sm.cash_refunds),
						'Kas seharusnya: ' + rp(sm.expected_cash),
						'Kas fisik akhir: ' + rp(sm.closing_cash),
						'Selisih: ' + (sm.difference === 0 ? 'Rp 0 (pas)' : (sm.difference < 0 ? 'kurang ' + rp(-sm.difference) : 'lebih ' + rp(sm.difference)))
					] : [];
					if (window.SbNotify && window.SbNotify.show) {
						window.SbNotify.show('Shift berhasil ditutup.', { variant: 'success', title: 'Shift Ditutup', lines: lines }).then(function () { window.location.reload(); });
					} else {
						window.location.reload();
					}
				} else {
					SbNotify.show(res.data?.message || 'Gagal menutup shift', { variant: 'error', title: 'Gagal Menutup Shift' });
				}
			})
			.catch(err => SbNotify.show('Kesalahan jaringan', { variant: 'error', title: 'Kesalahan Jaringan' }));
		});
		</script>
		<?php
		return ob_get_clean();
	}

	// ── AJAX Handlers ────────────────────────────────────────────────────────

	public static function ajaxOpenShift(): void {
		check_ajax_referer( 'sb_pos_shift_nonce', '_nonce' );

		if ( ! current_user_can( 'sb_access_pos' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Akses ditolak.' ] );
		}

		global $wpdb;
		$user_id      = get_current_user_id();
		$warehouse_id = (int) ( $_POST['warehouse_id'] ?? 1 );
		$opening_cash = MoneyFormat::parse_post_money( $_POST['opening_cash'] ?? 0 );
		$notes        = sanitize_text_field( $_POST['notes'] ?? '' );

		$shift_service = new ShiftService( $wpdb );

		// Respons sukses dikirim SETELAH try/catch: wp_send_json_* di
		// WordPress nyata langsung exit, tapi di harness tes ia melempar
		// SB_Test_Json_Exception — bila dikirim di dalam try, catch
		// menangkapnya dan membungkus lagi jadi respons error.
		// 0.17.78: shift terbuka dilanjutkan (resume), bukan error buntu.
		$result = [ 'shift_id' => 0, 'resumed' => false ];
		try {
			$result = $shift_service->open_or_resume( $user_id, $warehouse_id, $opening_cash, $notes );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}

		wp_send_json_success( $result );
	}

	public static function ajaxCloseShift(): void {
		check_ajax_referer( 'sb_pos_shift_nonce', '_nonce' );

		if ( ! current_user_can( 'sb_access_pos' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Akses ditolak.' ] );
		}

		global $wpdb;
		$shift_id     = (int) ( $_POST['shift_id'] ?? 0 );
		$closing_cash = MoneyFormat::parse_post_money( $_POST['closing_cash'] ?? 0 );
		$notes        = sanitize_text_field( $_POST['notes'] ?? '' );

		$shift_service = new ShiftService( $wpdb );

		// Respons sukses dikirim SETELAH try/catch (lihat ajaxOpenShift):
		// wp_send_json_success() di dalam try akan ditangkap catch dan
		// dibungkus lagi jadi respons error di harness tes.
		$summary = null;
		try {
			$summary = $shift_service->close(
				$shift_id,
				$closing_cash,
				$notes,
				get_current_user_id(),
				current_user_can( 'manage_options' ) || current_user_can( 'sb_edit_pos_price' )
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}

		wp_send_json_success( [ 'summary' => $summary ] );
	}

	/**
	 * Daftar cepat pelanggan baru dari POS (0.17.0).
	 *
	 * Kasir (pemegang cap akses POS / proses penjualan) boleh
	 * mendaftarkan pelanggan walk-in tanpa meninggalkan layar kasir;
	 * CRUD master pelanggan penuh tetap lewat halaman master dengan
	 * cap yang sama seperti sebelumnya. Nama + alamat + telepon wajib,
	 * kode dibuat otomatis oleh CustomerRepository::createQuick().
	 * Pelanggan yang baru dibuat dikembalikan agar langsung terpilih.
	 */
	public static function ajaxCustomerQuick(): void {
		check_ajax_referer( 'sb_pos_customer_nonce', '_nonce' );

		if ( ! current_user_can( 'sb_access_pos' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( Capabilities::CREATE_SALES ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Akses ditolak.' ] );
		}

		global $wpdb;
		$customers = new CustomerRepository( $wpdb );

		// Respons sukses dikirim SETELAH try/catch (lihat ajaxOpenShift):
		// wp_send_json_success() di dalam try akan ditangkap catch dan
		// dibungkus lagi jadi respons error di harness tes.
		try {
			$customer_id = $customers->createQuick( [
				'name'    => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
				'address' => sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) ),
				'phone'   => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
			] );
			$customer = $customers->find( $customer_id );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}

		wp_send_json_success( [
			'id'   => $customer_id,
			'code' => (string) ( $customer['code'] ?? '' ),
			'name' => (string) ( $customer['name'] ?? '' ),
		] );
	}

	/**
	 * Syarat pelanggan TERPILIH untuk POS: hanya persen diskon
	 * Mitra satu pelanggan itu (tanpa credit_limit, tanpa daftar
	 * semua pelanggan). User POS sah memang perlu persen ini agar
	 * total layar sama dengan server/dokumen; yang dibatasi
	 * adalah dump massal di HTML.
	 *
	 * @param array<string,mixed> $post
	 * @return array{customer_id:int,is_special:bool,discount_pct:float}
	 */
	public static function processCustomerTerms( array $post ): array {
		if ( ! current_user_can( 'sb_access_pos' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( Capabilities::CREATE_SALES ) && ! current_user_can( 'manage_options' ) ) {
			throw new \RuntimeException( 'Akses ditolak.' );
		}
		global $wpdb;
		$customer_id = (int) ( $post['customer_id'] ?? 0 );
		$row = $customer_id > 0 ? $wpdb->get_row(
			$wpdb->prepare( "SELECT is_special, discount_pct, is_active FROM {$wpdb->prefix}sb_customers WHERE id = %d", $customer_id ),
			ARRAY_A
		) : null;
		if ( ! $row || (int) ( $row['is_active'] ?? 1 ) !== 1 ) {
			throw new \RuntimeException( 'Pelanggan tidak ditemukan.' );
		}
		$is_special = ! empty( $row['is_special'] );
		return [
			'customer_id'  => $customer_id,
			'is_special'   => $is_special,
			'discount_pct' => $is_special ? (float) ( $row['discount_pct'] ?? 0 ) : 0.0,
		];
	}

	public static function ajaxCustomerTerms(): void {
		check_ajax_referer( 'sb_pos_customer_nonce', '_nonce' );
		try {
			$terms = self::processCustomerTerms( $_POST );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}
		wp_send_json_success( $terms );
	}

	public static function ajaxCheckout(): void {
		$raw  = file_get_contents( 'php://input' );
		$data = json_decode( $raw, true );
		if ( ! $data && ! empty( $_POST ) ) {
			$data = $_POST;
			if ( isset( $data['items'] ) && is_string( $data['items'] ) ) {
				$data['items'] = json_decode( stripslashes( $data['items'] ), true );
			}
		}

		if ( ! $data || ! wp_verify_nonce( $data['_nonce'] ?? '', 'sb_pos_checkout_nonce' ) ) {
			wp_send_json_error( [ 'message' => 'Token keamanan (nonce) tidak valid.' ] );
		}

		// 0.17.6 (F7) — sb_create_sales disambungkan: pemegang cap itu
		// boleh checkout walau tanpa sb_process_sale. Tidak ada peran
		// yang kehilangan akses (pemegang sb_create_sales hari ini —
		// Owner, SB Admin, kasir — juga memegang sb_process_sale).
		if ( ! current_user_can( 'sb_access_pos' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( Capabilities::CREATE_SALES ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Akses ditolak.' ] );
		}

		// 0.17.89: kasir murni tidak bisa checkout POS — penjualan
		// dibuat Marketing; kasir hanya terima uang di /kasir/.
		if ( CashierWorkspaceFrontend::is_cashier_only_scope() ) {
			wp_send_json_error( [ 'message' => 'Kasir tidak berjualan di POS. Terima uang lewat Meja Kasir (/kasir/).' ] );
		}

		// 0.17.6 (F7) — jenis dokumen yang diterbitkan dijaga
		// capability spesifiknya: invoice resmi wajib
		// sb_create_invoice_resmi, nota non-resmi wajib
		// sb_create_nota_nonresmi. Gerbang OR dengan sb_process_sale:
		// kasir/SB Admin hari ini memegang kedua cap jenis itu, jadi
		// tidak ada yang kehilangan akses; cap spesifik kini sungguh
		// dicek di titik keputusan, bukan hanya didefinisikan.
		$invoice_type_req = (string) ( $data['invoice_type'] ?? 'non_resmi' );
		$type_caps        = [
			'resmi'     => Capabilities::CREATE_INVOICE_RESMI,
			'non_resmi' => Capabilities::CREATE_NOTA_NONRESMI,
		];
		if ( isset( $type_caps[ $invoice_type_req ] ) && ! current_user_can( $type_caps[ $invoice_type_req ] ) && ! current_user_can( Capabilities::PROCESS_SALE ) ) {
			wp_send_json_error( [ 'message' => 'Akses ditolak.' ] );
		}

		global $wpdb;
		$user_id = get_current_user_id();

		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$sales     = new SaleService( $wpdb, $numbering, $stock, $journal );

		try {
			// Validasi harga server-side: harga satuan yang menyimpang
			// dari harga master (tier produk) adalah override — hanya
			// boleh oleh pemegang cap EDIT_POS_PRICE (Super Admin).
			// Tanpa cap, checkout DITOLAK sebelum dokumen dibuat.
			$can_edit_price  = current_user_can( Capabilities::EDIT_POS_PRICE ) || current_user_can( 'manage_options' );
			$price_overrides = self::validateCheckoutPrices( $wpdb, $data['items'] ?? [], $can_edit_price );

			$sale_data = [
				'invoice_type'    => $data['invoice_type'] ?? 'non_resmi',
				'sale_date'       => SbTime::today(),
				'warehouse_id'    => (int) ( $data['warehouse_id'] ?? 1 ),
				'shift_id'        => (int) ( $data['shift_id'] ?? 0 ) > 0 ? (int) $data['shift_id'] : null,
				'customer_id'     => ! empty( $data['customer_id'] ) ? (int) $data['customer_id'] : null,
				'cashier_user_id' => $user_id,
				'created_by'      => $user_id,
				'marketing_checkout' => self::is_marketing_scope(),
				'discount_amount' => MoneyFormat::parse_post_money( $data['discount_amount'] ?? 0 ),
				'notes'           => self::is_marketing_scope() ? 'Penjualan Marketing — pembayaran di kasir' : 'Kasir POS Frontend',
				'items'           => $data['items'] ?? [],
				// K5 (0.17.15): token yang sama menjadi kunci
				// idempotensi level checkout di dokumen penjualan —
				// retry transaksi yang sama mengembalikan dokumen
				// asal, bukan membuat penjualan kedua.
				'checkout_idempotency_key' => sanitize_text_field( $data['idempotency_key'] ?? '' ),
				// Gerbang shift hanya bila shift memang dibuka;
				// kasir tanpa shift langsung transaksi (0.17.62).
				'pos_checkout'    => (int) ( $data['shift_id'] ?? 0 ) > 0,
			];

			// 0.17.11 (M2): draft → terbit → bayar dalam SATU transaksi
			// (SaleService::checkout). Gagal di langkah mana pun =
			// rollback total, tanpa draft yatim/stok/jurnal. Nominal 0
			// berarti tanpa pembayaran (mis. kasbon penuh — dokumen
			// terbit sebagai 'terbit' dengan sisa penuh). Tunai berlebih
			// dipotong ke sisa di addPayment (kelebihan = kembalian).
			$paid_amount = MoneyFormat::parse_post_money( $data['paid_amount'] ?? 0 );
			$sale_id = $sales->checkout( $sale_data, [
				'method'          => $data['payment_method'] ?? 'tunai',
				'amount'          => $paid_amount,
				'created_by'      => $user_id,
				'idempotency_key' => sanitize_text_field( $data['idempotency_key'] ?? '' ),
				'notes'           => 'Pembayaran Kasir POS',
			] );

			$sale = $sales->find( $sale_id );

			// Audit override harga Super Admin (bila ada) — tercatat
			// setelah penjualan terbit agar terikat ke dokumennya.
			if ( ! empty( $price_overrides ) ) {
				self::recordPriceOverrides( $wpdb, $sale_id, (string) ( $sale['doc_number'] ?? '' ), $price_overrides );
			}

		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}

		// Respons sukses dikirim SETELAH try/catch (lihat ajaxOpenShift):
		// wp_send_json_success() di dalam try akan ditangkap catch dan
		// dibungkus lagi jadi respons error di harness tes. Di WordPress
		// nyata perilaku tidak berubah — wp_send_json_* langsung exit.
		wp_send_json_success( [
			'sale_id'     => $sale_id,
			'doc_number'  => $sale['doc_number'],
			'grand_total' => (int) $sale['grand_total'],
			'status'      => $sale['status'],
		] );
	}

	/**
	 * Validasi harga satuan kiriman checkout terhadap harga master.
	 * Logikanya di SaleService::validateItemPrices() (0.17.13, T3 —
	 * jalur wp-admin memakai aturan yang sama); wrapper ini menjaga
	 * pemanggil + tes lama.
	 *
	 * @param array<int,array<string,mixed>> $items Item mentah dari klien.
	 * @return array<int,array{product_id:int,sku:string,name:string,price_tier:?string,master_price:int,edited_price:int}>
	 * @throws \InvalidArgumentException bila ada override tanpa capability.
	 */
	public static function validateCheckoutPrices( \wpdb $wpdb, array $items, bool $can_edit_price ): array {
		$sales = new SaleService( $wpdb, new NumberingService( $wpdb ), new StockService( $wpdb ) );
		return $sales->validateItemPrices( $items, $can_edit_price );
	}

	/**
	 * Catat override harga ke audit log — delegasi ke
	 * SaleService::recordPriceOverrides() (0.17.13).
	 *
	 * @param array<int,array{product_id:int,sku:string,name:string,price_tier:?string,master_price:int,edited_price:int}> $overrides
	 */
	public static function recordPriceOverrides( \wpdb $wpdb, int $sale_id, string $doc_number, array $overrides ): void {
		$sales = new SaleService( $wpdb, new NumberingService( $wpdb ), new StockService( $wpdb ) );
		$sales->recordPriceOverrides( $sale_id, $doc_number, $overrides );
	}

	public static function ajaxPrint(): void {
		if ( ! current_user_can( Capabilities::VIEW_SALES ) ) {
			wp_die( 'Akses ditolak.' );
		}

		$sale_id = (int) ( $_GET['id'] ?? 0 );
		$nonce   = $_GET['_nonce'] ?? '';

		if ( ! wp_verify_nonce( $nonce, 'sb_pos_checkout_nonce' ) ) {
			wp_die( 'Akses ditolak (nonce invalid).' );
		}

		global $wpdb;
		$numbering = new NumberingService( $wpdb );
		$stock     = new StockService( $wpdb );
		$journal   = new JournalService( $wpdb, $numbering );
		$sales     = new SaleService( $wpdb, $numbering, $stock, $journal );
		$settings  = new SettingsRepository( $wpdb );
		$customers = new CustomerRepository( $wpdb );
		$pdf       = new PdfInvoiceService();

		$sale = $sales->find( $sale_id );
		if ( ! $sale || ( self::is_marketing_scope() && (int) ( $sale['created_by'] ?? $sale['cashier_user_id'] ?? 0 ) !== get_current_user_id() ) ) {
			wp_die( 'Transaksi tidak ditemukan.' );
		}

		$items    = $sales->getItems( $sale_id );
		$payments = $sales->getPayments( $sale_id );
		$store    = $settings->all();
		$customer = $sale['customer_id'] ? $customers->find( (int) $sale['customer_id'] ) : null;

		$cashier_name = PdfInvoiceService::cashierNameForSale( $sale, $wpdb );

		$returns = ReturnDocumentItems::returnsForSale( $wpdb, $sale_id );
		echo $pdf->render( $sale, $items, $payments, $store, $customer, $cashier_name, $returns );
		exit;
	}
}

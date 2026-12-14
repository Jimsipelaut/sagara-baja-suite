<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\ShiftService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\MoneyFormat;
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
		add_action( 'wp_ajax_sb_pos_print',        [ self::class, 'ajaxPrint' ] );
	}

	/**
	 * Pastikan laman /pos/ telah dibuat di tabel wp_posts dan diset sebagai Beranda jika dikehendaki.
	 */
	public static function ensure_pos_page( bool $set_as_front = true ): int {
		global $wpdb;

		$page_id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'page' AND post_status != 'trash' LIMIT 1", 'pos' )
		);

		if ( ! $page_id ) {
			$page_id = wp_insert_post( [
				'post_title'     => 'Kasir POS',
				'post_name'      => 'pos',
				'post_content'    => '[sb_pos]',
				'post_status'    => 'publish',
				'post_type'      => 'page',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			] );
		} elseif ( function_exists( 'wp_update_post' ) ) {
			// Migrasi judul idempoten (0.15.1): halaman lama yang masih
			// berjudul "Kasir POS — Sagara Baja" dibersihkan.
			$current_title = $wpdb->get_var(
				$wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d", $page_id )
			);
			if ( is_string( $current_title ) && $current_title !== 'Kasir POS' ) {
				wp_update_post( [ 'ID' => (int) $page_id, 'post_title' => 'Kasir POS' ] );
			}
		}

		if ( $set_as_front && $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $page_id );
		}

		return (int) $page_id;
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
				body { background: #0f172a; color: #f8fafc; height: 100vh; overflow: hidden; }
				#wpadminbar { display: none !important; }
				html { margin-top: 0 !important; }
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
	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}

		$user = wp_get_current_user();
		// 0.17.6 (F7): sb_create_sales ikut membuka POS — sama seperti
		// gerbang checkout di ajaxCheckout().
		$can_pos = current_user_can( 'sb_access_pos' ) || current_user_can( 'sb_process_sale' ) || current_user_can( 'sb_create_sales' ) || current_user_can( 'manage_options' );
		if ( ! $can_pos ) {
			return '<div style="max-width:500px;margin:100px auto;background:#1e293b;padding:30px;border-radius:12px;text-align:center;color:#ef4444;border:1px solid #ef4444;"><h3>Akses Ditolak</h3><p style="margin-top:10px;color:#cbd5e1;">Akun Anda tidak memiliki wewenang untuk membuka Terminal Kasir POS.</p><p style="margin-top:20px;"><a href="' . esc_url( wp_logout_url( home_url() ) ) . '" style="color:#38bdf8;">Keluar (Logout)</a></p></div>';
		}

		global $wpdb;
		$user_id = (int) $user->ID;

		// Cek Shift Aktif
		$shift = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.*, w.name as warehouse_name FROM {$wpdb->prefix}sb_cashier_shifts s LEFT JOIN {$wpdb->prefix}sb_warehouses w ON w.id = s.warehouse_id WHERE s.cashier_user_id = %d AND s.status = 'open' ORDER BY s.opened_at DESC LIMIT 1",
				$user_id
			),
			ARRAY_A
		);

		if ( ! $shift ) {
			return self::render_open_shift_view( $user );
		}

		return self::render_pos_app( $user, $shift );
	}

	// ── 1. Tampilan Login Kasir ──────────────────────────────────────────────

	private static function render_login_view(): string {
		$store     = SettingsRepository::get_all();
		$login_url = wp_login_url( home_url( '/pos/' ) );
		ob_start();
		?>
		<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#090d16;padding:20px;">
			<div style="width:100%;max-width:420px;background:#131c2e;padding:40px;border-radius:16px;border:1px solid #1e293b;box-shadow:0 25px 50px -12px rgba(0,0,0,0.5);text-align:center;">
				<?php if ( ! empty( $store['store_logo'] ) ) : ?>
					<img src="<?php echo esc_url( $store['store_logo'] ); ?>" alt="Logo Sagara Baja" style="width:64px;height:64px;object-fit:contain;background:#fff;border-radius:16px;padding:8px;margin:0 auto 16px;display:block;">
				<?php else : ?>
					<div style="width:64px;height:64px;margin:0 auto 16px;background:linear-gradient(135deg, #2563eb, #1d4ed8);border-radius:16px;display:flex;align-items:center;justify-content:center;font-size:28px;">🏗️</div>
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

	// ── Hitung pecahan (0.17.43) ────────────────────────────────────────────

	/**
	 * Baris hitung pecahan untuk form Buka/Tutup Shift: kasir isi
	 * jumlah lembar/keping tiap pecahan, subtotal + total terhitung
	 * otomatis (JS sbDenomInit). Boleh dikosongkan semua bila total
	 * diisi manual. Nama input: {prefix}_denominations[pecahan].
	 */
	private static function render_denomination_fields( string $prefix ): string {
		ob_start();
		?>
		<div style="margin-bottom:16px;background:#0b1120;border:1px solid #1e293b;border-radius:8px;padding:12px;">
			<p style="font-size:13px;color:#e2e8f0;font-weight:600;margin:0 0 4px;">Hitung uang di laci per pecahan</p>
			<p style="font-size:12px;color:#94a3b8;margin:0 0 10px;">Isi jumlah lembar/keping tiap pecahan — total di bawah terhitung otomatis. Boleh dikosongkan bila total diisi manual.</p>
			<?php foreach ( ShiftService::DENOMINATIONS as $denomination ) : ?>
			<div style="display:grid;grid-template-columns:96px 1fr 110px;gap:8px;align-items:center;margin-bottom:6px;">
				<label style="font-size:13px;color:#cbd5e1;">Rp <?php echo esc_html( number_format( $denomination, 0, ',', '.' ) ); ?></label>
				<input type="number" inputmode="numeric" min="0" step="1" name="<?php echo esc_attr( $prefix ); ?>_denominations[<?php echo esc_attr( $denomination ); ?>]" class="sb-denom-input" data-denom="<?php echo esc_attr( $denomination ); ?>" placeholder="0" style="width:100%;padding:8px;background:#131c2e;border:1px solid #334155;border-radius:6px;color:#fff;font-size:14px;">
				<span class="sb-denom-subtotal" data-denom="<?php echo esc_attr( $denomination ); ?>" style="font-size:12px;color:#94a3b8;text-align:right;">Rp 0</span>
			</div>
			<?php endforeach; ?>
			<p class="sb-denom-warning" style="display:none;font-size:12px;color:#fbbf24;margin:8px 0 0;"></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * JS hitung pecahan: subtotal per baris, total mengikuti jumlah
	 * pecahan begitu ada yang diisi, peringatan live bila total
	 * manual tidak sama dengan jumlah pecahan, dan peringatan
	 * selisih terhadap modal kas tetap (buka shift; tidak memblokir).
	 */
	private static function denomination_script(): string {
		return <<<'JS'
		<script>
		function sbDenomInit(formId, totalName, fixedCash) {
			var form = document.getElementById(formId);
			if (!form) { return; }
			var totalInput = form.querySelector('[name="' + totalName + '"]');
			var warning = form.querySelector('.sb-denom-warning');
			var fixedWarning = form.querySelector('.sb-fixed-cash-warning');
			function fmt(n) { return 'Rp ' + n.toLocaleString('id-ID'); }
			function recalc(fromDenom) {
				var sum = 0, any = false;
				form.querySelectorAll('.sb-denom-input').forEach(function (input) {
					var count = parseInt(input.value, 10);
					if (isNaN(count) || count < 0) { count = 0; }
					var subtotal = count * parseInt(input.getAttribute('data-denom'), 10);
					sum += subtotal;
					if (count > 0) { any = true; }
					var span = form.querySelector('.sb-denom-subtotal[data-denom="' + input.getAttribute('data-denom') + '"]');
					if (span) { span.textContent = fmt(subtotal); }
				});
				if (fromDenom && any) { totalInput.value = fmt(sum); }
				var total = parseRupiah(totalInput.value);
				if (warning) {
					if (any && sum !== total) {
						warning.textContent = 'Jumlah pecahan ' + fmt(sum) + ' belum sama dengan total ' + fmt(total) + '. Samakan dulu sebelum lanjut.';
						warning.style.display = 'block';
					} else {
						warning.style.display = 'none';
					}
				}
				if (fixedWarning && fixedCash > 0) {
					if (total !== fixedCash) {
						var diff = total - fixedCash;
						fixedWarning.textContent = 'Perhatian: total ' + fmt(total) + ' berbeda ' + fmt(Math.abs(diff)) + (diff > 0 ? ' lebih banyak' : ' lebih sedikit') + ' dari modal tetap toko ' + fmt(fixedCash) + '. Pastikan hitungan laci sudah benar.';
						fixedWarning.style.display = 'block';
					} else {
						fixedWarning.style.display = 'none';
					}
				}
				return { sum: sum, any: any, total: total };
			}
			form.querySelectorAll('.sb-denom-input').forEach(function (input) {
				input.addEventListener('input', function () { recalc(true); });
			});
			totalInput.addEventListener('input', function () { recalc(false); });
			recalc(false);
			return recalc;
		}
		</script>
		JS;
	}

	// ── 2. Tampilan Buka Shift ──────────────────────────────────────────────

	private static function render_open_shift_view( \WP_User $user ): string {
		global $wpdb;
		$warehouses = $wpdb->get_results( "SELECT id, code, name, address, is_active, created_at FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1 ORDER BY id ASC", ARRAY_A );
		$nonce = wp_create_nonce( 'sb_pos_shift_nonce' );
		// 0.17.43: modal kas awal tetap dari Pengaturan (Owner).
		$fixed_cash = max( 0, (int) SettingsRepository::get( 'sb_fixed_opening_cash', 0 ) );

		ob_start();
		echo MoneyFormat::script();
		?>
		<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#090d16;padding:20px;">
			<div style="width:100%;max-width:480px;background:#131c2e;padding:36px;border-radius:16px;border:1px solid #1e293b;box-shadow:0 25px 50px -12px rgba(0,0,0,0.5);">
				<div style="display:flex;align-items:center;gap:14px;margin-bottom:20px;">
					<div style="width:48px;height:48px;background:#0284c7;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:24px;">🔑</div>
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

					<?php echo self::render_denomination_fields( 'opening' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup internal, nilai ter-escape di dalam. ?>

					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Total Modal Kas Awal di Laci (Rp)</label>
						<input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="opening_cash" value="<?php echo esc_attr( 'Rp ' . number_format( $fixed_cash, 0, ',', '.' ) ); ?>" required style="width:100%;padding:12px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:16px;font-weight:600;">
						<p class="sb-fixed-cash-warning" style="display:none;font-size:12px;color:#fbbf24;margin:8px 0 0;"></p>
					</div>

					<div style="margin-bottom:24px;">
						<label style="display:block;font-size:13px;color:#cbd5e1;margin-bottom:6px;">Catatan (Opsional)</label>
						<textarea name="notes" placeholder="Contoh: Pecahan kecil 5rb dan 2rb" rows="2" style="width:100%;padding:10px;background:#0b1120;border:1px solid #334155;border-radius:8px;color:#fff;font-size:13px;"></textarea>
					</div>

					<button type="submit" id="btn-open-shift" style="width:100%;padding:14px;background:#10b981;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:600;cursor:pointer;">Buka Shift & Masuk Kasir</button>
				</form>
				<p style="margin-top:20px;text-align:center;"><a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" style="color:#64748b;font-size:13px;text-decoration:none;">Keluar Akun</a></p>
			</div>
		</div>

		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-notify.css' ); ?>">
		<script src="<?php echo esc_url( SB_PLUGIN_URL . 'assets/js/sb-notify.js' ); ?>"></script>
		<?php echo self::denomination_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- script internal statis. ?>

		<script>
		var sbOpenDenomRecalc = sbDenomInit('form-open-shift', 'opening_cash', <?php echo (int) $fixed_cash; ?>);
		document.getElementById('form-open-shift').addEventListener('submit', function(e) {
			e.preventDefault();
			// SEDANG Tema 9 (0.17.37): kas awal negatif ditolak di UI
			// (server juga menolak).
			if (parseRupiah(this.querySelector('[name="opening_cash"]').value) < 0) {
				SbNotify.show('Modal kas awal tidak boleh negatif.', { variant: 'error', title: 'Kas Awal Tidak Valid' });
				return;
			}
			// 0.17.43: rincian pecahan yang diisi harus menjumlah
			// persis ke total (server juga menolak yang tidak sama).
			var denom = sbOpenDenomRecalc(false);
			if (denom.any && denom.sum !== denom.total) {
				SbNotify.show('Jumlah pecahan belum sama dengan total modal kas. Hitung ulang isi laci.', { variant: 'error', title: 'Hitungan Pecahan Belum Sama' });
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
				        COALESCE(b.qty, 0) as stock_qty
				 FROM {$wpdb->prefix}sb_products p
				 LEFT JOIN {$wpdb->prefix}sb_units u ON u.id = p.base_unit_id
				 LEFT JOIN {$wpdb->prefix}sb_categories c ON c.id = p.category_id
				 LEFT JOIN {$wpdb->prefix}sb_stock_balances b ON b.product_id = p.id AND b.warehouse_id = %d
				 WHERE p.is_active = 1
				 ORDER BY p.name ASC",
				$warehouse_id
			),
			ARRAY_A
		);

		// Ambil Pelanggan (0.17.2: is_special + discount_pct untuk
		// pemilih pelanggan khusus — opsi khusus dikelompokkan terpisah
		// dan diskonnya diterapkan otomatis di JS + server).
		$customers = $wpdb->get_results( "SELECT id, code, name, credit_limit, is_special, discount_pct FROM {$wpdb->prefix}sb_customers WHERE is_active = 1 ORDER BY name ASC", ARRAY_A );

		// Kategori
		$categories = $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}sb_categories ORDER BY name ASC", ARRAY_A );

		$nonce_checkout = wp_create_nonce( 'sb_pos_checkout_nonce' );
		$nonce_shift    = wp_create_nonce( 'sb_pos_shift_nonce' );
		$nonce_customer = wp_create_nonce( 'sb_pos_customer_nonce' );

		// Edit harga satuan di POS hanya untuk pemegang cap khusus
		// (Super Admin `sb_owner`; administrator lewat manage_options).
		// Kasir biasa melihat harga terkunci dan server menolak override.
		$can_edit_price = current_user_can( Capabilities::EDIT_POS_PRICE ) || current_user_can( 'manage_options' );

		ob_start();
		?>
		<div id="sb-pos-app" class="sb-app sb-pos-app" style="display:flex;flex-direction:column;height:100vh;background:#090d16;">
			<!-- Header Atas -->
			<header style="background:#131c2e;border-bottom:1px solid #1e293b;padding:12px 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;">
				<div style="display:flex;align-items:center;gap:12px;">
					<?php if ( ! empty( $store['store_logo'] ) ) : ?>
						<img src="<?php echo esc_url( $store['store_logo'] ); ?>" alt="Logo Sagara Baja" style="width:36px;height:36px;object-fit:contain;background:#fff;border-radius:8px;padding:3px;">
					<?php else : ?>
						<div style="width:36px;height:36px;background:#2563eb;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:18px;">🏗️</div>
					<?php endif; ?>
					<div>
						<h1 style="font-size:16px;font-weight:700;color:#f8fafc;letter-spacing:0.5px;">SAGARA BAJA POS</h1>
						<p style="font-size:12px;color:#94a3b8;">Gudang: <strong style="color:#38bdf8;"><?php echo esc_html( $shift['warehouse_name'] ); ?></strong> | Kasir: <strong><?php echo esc_html( $user->display_name ); ?></strong></p>
					</div>
				</div>

				<div style="display:flex;align-items:center;gap:16px;">
					<div style="background:#0b1120;padding:6px 14px;border-radius:20px;border:1px solid #334155;font-size:12px;color:#cbd5e1;">
						Shift #<?php echo esc_html( $shift['id'] ); ?> (Buka: <?php echo esc_html( date( 'H:i', strtotime( $shift['opened_at'] ) ) ); ?> | Kas Awal: Rp <?php echo number_format( (int) $shift['opening_cash'], 0, ',', '.' ); ?>)
					</div>

					<button onclick="openCloseShiftModal()" style="background:#dc2626;color:#fff;border:none;padding:8px 14px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">Tutup Shift</button>

					<?php if ( current_user_can( 'manage_options' ) || current_user_can( 'sb_access_dashboard' ) ): ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=sagara-baja' ) ); ?>" target="_blank" style="color:#94a3b8;font-size:12px;text-decoration:none;border:1px solid #334155;padding:7px 12px;border-radius:6px;">Dashboard Admin ↗</a>
					<?php endif; ?>

					<a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" style="color:#ef4444;font-size:12px;text-decoration:none;">Keluar</a>
				</div>
			</header>

			<!-- Konten Utama 2 Kolom -->
			<div style="display:flex;flex:1;overflow:hidden;">

				<!-- Kolom Kiri: Katalog & Pencarian Material (60%) -->
				<section style="flex:6;display:flex;flex-direction:column;border-right:1px solid #1e293b;background:#090d16;overflow:hidden;">
					<!-- Search Bar & Kategori -->
					<div style="padding:16px 20px;background:#0f172a;border-bottom:1px solid #1e293b;">
						<div style="display:flex;gap:12px;margin-bottom:12px;">
							<input type="text" id="pos-search" placeholder="🔍 Cari nama barang / SKU material (Besi beton, spandek, hollow, semen...)" style="flex:1;padding:12px 16px;background:#1e293b;border:1px solid #334155;border-radius:8px;color:#fff;font-size:14px;outline:none;">
						</div>
						<div id="category-pills" style="display:flex;gap:8px;overflow-x:auto;padding-bottom:4px;">
							<button class="cat-pill active" onclick="filterCategory(0)" style="background:#2563eb;color:#fff;border:none;padding:6px 14px;border-radius:20px;font-size:12px;cursor:pointer;white-space:nowrap;">Semua Material</button>
							<?php foreach ( $categories as $cat ): ?>
								<button class="cat-pill" data-id="<?php echo esc_attr( $cat['id'] ); ?>" onclick="filterCategory(<?php echo esc_attr( $cat['id'] ); ?>)" style="background:#1e293b;color:#cbd5e1;border:none;padding:6px 14px;border-radius:20px;font-size:12px;cursor:pointer;white-space:nowrap;"><?php echo esc_html( $cat['name'] ); ?></button>
							<?php endforeach; ?>
						</div>
					</div>

					<!-- Grid Produk -->
					<div id="products-grid" style="flex:1;overflow-y:auto;padding:20px;display:grid;grid-template-columns:repeat(auto-fill, minmax(200px, 1fr));gap:16px;align-content:start;">
						<?php foreach ( $products as $prod ): ?>
							<div class="product-card"
							     data-id="<?php echo esc_attr( $prod['id'] ); ?>"
							     data-sku="<?php echo esc_attr( strtolower( $prod['sku'] ) ); ?>"
							     data-name="<?php echo esc_attr( strtolower( $prod['name'] ) ); ?>"
							     data-cat="<?php echo esc_attr( $prod['category_id'] ); ?>"
							     data-retail="<?php echo esc_attr( $prod['sell_price_retail'] ); ?>"
							     data-wholesale="<?php echo esc_attr( $prod['sell_price_wholesale'] ); ?>"
							     data-project="<?php echo esc_attr( $prod['sell_price_project'] ); ?>"
							     data-unit="<?php echo esc_attr( $prod['unit_name'] ); ?>"
							     data-unit-id="<?php echo esc_attr( $prod['base_unit_id'] ); ?>"
							     data-stock="<?php echo esc_attr( (float) $prod['stock_qty'] ); ?>"
							     onclick="addToCart(this)"
							     style="background:#131c2e;border:1px solid #1e293b;border-radius:12px;padding:16px;cursor:pointer;transition:transform 0.1s, border-color 0.1s;display:flex;flex-direction:column;justify-content:space-between;">
								<div>
									<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
										<span style="font-size:11px;color:#94a3b8;font-family:monospace;"><?php echo esc_html( $prod['sku'] ); ?></span>
										<span style="font-size:11px;padding:2px 8px;border-radius:10px;background:<?php echo (float)$prod['stock_qty'] > 0 ? '#064e3b' : '#7f1d1d'; ?>;color:<?php echo (float)$prod['stock_qty'] > 0 ? '#34d399' : '#f87171'; ?>;">
											Stok: <?php echo number_format( (float) $prod['stock_qty'], 0 ); ?> <?php echo esc_html( $prod['unit_name'] ); ?>
										</span>
									</div>
									<h4 style="font-size:14px;color:#f8fafc;font-weight:600;line-height:1.3;margin-bottom:6px;"><?php echo esc_html( $prod['name'] ); ?></h4>
									<?php $tcolor = ThicknessColorService::for_thickness( $prod['thickness_mm'] ?? null ); ?>
									<?php if ( isset( $prod['thickness_mm'] ) && $prod['thickness_mm'] !== null ) : ?>
										<div style="margin-bottom:2px;">
											<span style="<?php echo esc_attr( ThicknessColorService::badge_style( $tcolor ) ); ?>">
												Tebal <?php echo esc_html( number_format( (float) $prod['thickness_mm'], 1, ',', '.' ) ); ?> mm<?php echo $tcolor ? ' · ' . esc_html( $tcolor['name'] ) : ''; ?>
											</span>
										</div>
									<?php endif; ?>
								</div>
								<div style="margin-top:14px;display:flex;align-items:center;justify-content:space-between;border-top:1px dashed #1e293b;padding-top:10px;">
									<span style="font-size:15px;font-weight:700;color:#38bdf8;">Rp <?php echo number_format( (int) $prod['sell_price_retail'], 0, ',', '.' ); ?></span>
									<span style="background:#2563eb;color:#fff;width:28px;height:28px;border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:bold;">+</span>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</section>

				<!-- Kolom Kanan: Keranjang Kasir & Pembayaran (40%) -->
				<section style="flex:4;display:flex;flex-direction:column;background:#0f172a;overflow:hidden;">
					<!-- Opsi Transaksi (Nota vs Resmi & Pelanggan) -->
					<div style="padding:16px 20px;border-bottom:1px solid #1e293b;background:#131c2e;">
						<div style="display:flex;gap:12px;margin-bottom:12px;">
							<div style="flex:1;">
								<label style="font-size:11px;color:#94a3b8;display:block;margin-bottom:4px;">Jenis Dokumen</label>
								<select id="pos-invoice-type" style="width:100%;padding:8px 12px;background:#0b1120;border:1px solid #334155;border-radius:6px;color:#fff;font-size:13px;font-weight:600;">
									<option value="non_resmi">Nota Toko (Non-Resmi)</option>
									<option value="resmi">Invoice Resmi</option>
								</select>
							</div>
							<div style="flex:1;">
								<label style="font-size:11px;color:#94a3b8;display:block;margin-bottom:4px;">Pelanggan (wajib)</label>
								<div style="display:flex;gap:6px;">
									<div id="pos-customer-picker" style="position:relative;flex:1;min-width:0;">
										<input type="text" id="pos-customer-search" placeholder="🔍 Ketik nama / kode pelanggan…" autocomplete="off" style="width:100%;padding:8px 12px;background:#0b1120;border:1px solid #334155;border-radius:6px;color:#fff;font-size:13px;">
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
											<?php $pct_label = rtrim( rtrim( number_format( (float) ( $c['discount_pct'] ?? 0 ), 2, ',', '.' ), '0' ), ',' ); ?>
											<option value="<?php echo esc_attr( $c['id'] ); ?>" data-limit="<?php echo esc_attr( $c['credit_limit'] ); ?>" data-special="1" data-discount-pct="<?php echo esc_attr( (string) ( $c['discount_pct'] ?? 0 ) ); ?>">
												<?php echo esc_html( $c['name'] ); ?> (<?php echo esc_html( $c['code'] ); ?>) — Mitra, diskon <?php echo esc_html( $pct_label ); ?>%
											</option>
											<?php endforeach; ?>
										</optgroup>
										<?php endif; ?>
										<optgroup label="Pelanggan Biasa" id="pos-group-regular">
											<?php foreach ( $regular_customers as $c ) : ?>
											<option value="<?php echo esc_attr( $c['id'] ); ?>" data-limit="<?php echo esc_attr( $c['credit_limit'] ); ?>" data-special="0" data-discount-pct="0">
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
					<div id="cart-list" style="flex:1;overflow-y:auto;padding:12px 20px;">
						<div id="cart-empty" style="text-align:center;padding:60px 20px;color:#64748b;">
							<div style="font-size:48px;margin-bottom:12px;">🛒</div>
							<p style="font-size:14px;">Keranjang transaksi masih kosong.</p>
							<p style="font-size:12px;margin-top:4px;">Klik salah satu material di sebelah kiri untuk menambahkan.</p>
						</div>
						<div id="cart-items" style="display:none;display:flex;flex-direction:column;gap:10px;"></div>
					</div>

					<!-- Ringkasan & Pembayaran -->
					<div style="background:#131c2e;border-top:1px solid #1e293b;padding:16px 20px;">
						<!-- Subtotal, Diskon, Grand Total -->
						<div style="display:flex;justify-content:space-between;font-size:13px;color:#94a3b8;margin-bottom:6px;">
							<span>Subtotal</span>
							<span id="txt-subtotal" style="color:#f8fafc;font-weight:600;">Rp 0</span>
						</div>
						<div style="display:flex;justify-content:space-between;align-items:center;font-size:13px;color:#94a3b8;margin-bottom:10px;">
							<span>Diskon Nota (Rp)</span>
						<div id="row-special-discount" style="display:none;justify-content:space-between;font-size:13px;color:#f59e0b;margin-bottom:10px;">
							<span>Diskon Pelanggan Mitra</span>
							<span id="txt-special-discount">- Rp 0</span>
						</div>
							<input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="inp-discount" value="Rp 0" oninput="formatMoneyInput(this); recalcTotals()" style="width:140px;padding:4px 8px;background:#0b1120;border:1px solid #334155;border-radius:6px;color:#fff;text-align:right;font-size:13px;">
						</div>
						<div style="display:flex;justify-content:space-between;font-size:18px;font-weight:700;color:#f8fafc;padding-top:10px;border-top:1px dashed #334155;margin-bottom:16px;">
							<span>Grand Total</span>
							<span id="txt-grandtotal" style="color:#38bdf8;">Rp 0</span>
						</div>

						<!-- 0.17.41: cara bayar = 4 tombol besar, satu pilihan.
						     Non-tunai cukup dicatat metodenya (tanpa payment
						     gateway): kasir memastikan uang masuk, lalu selesai. -->
						<div style="font-size:13px;color:#94a3b8;margin-bottom:8px;">Pelanggan bayar pakai apa?</div>
						<input type="hidden" id="pos-payment-method" value="tunai">
						<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px;">
							<button type="button" class="pos-method-btn" data-method="tunai" onclick="setPaymentMethod('tunai')" style="padding:14px 8px;background:#0b1120;border:2px solid #10b981;border-radius:10px;color:#fff;font-size:16px;font-weight:700;cursor:pointer;">💵 Tunai</button>
							<button type="button" class="pos-method-btn" data-method="transfer" onclick="setPaymentMethod('transfer')" style="padding:14px 8px;background:#0b1120;border:2px solid #334155;border-radius:10px;color:#cbd5e1;font-size:16px;font-weight:700;cursor:pointer;">🏦 Transfer</button>
							<button type="button" class="pos-method-btn" data-method="qris" onclick="setPaymentMethod('qris')" style="padding:14px 8px;background:#0b1120;border:2px solid #334155;border-radius:10px;color:#cbd5e1;font-size:16px;font-weight:700;cursor:pointer;">📱 QRIS</button>
							<button type="button" class="pos-method-btn" data-method="kasbon" onclick="setPaymentMethod('kasbon')" style="padding:14px 8px;background:#0b1120;border:2px solid #334155;border-radius:10px;color:#cbd5e1;font-size:16px;font-weight:700;cursor:pointer;">📝 Kasbon / Tempo</button>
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
							<span>⚡</span>
							<span id="btn-submit-text">SELESAI — CETAK NOTA</span>
						</button>
					</div>
				</section>
			</div>
		</div>

		<!-- Modal Tutup Shift -->
		<div id="modal-close-shift" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);align-items:center;justify-content:center;z-index:9999;">
			<div style="background:#131c2e;padding:30px;border-radius:16px;width:100%;max-width:480px;max-height:92vh;overflow-y:auto;border:1px solid #334155;">
				<h3 style="color:#f8fafc;font-size:18px;margin-bottom:12px;">Tutup Shift Kasir #<?php echo esc_html( $shift['id'] ); ?></h3>
				<p style="font-size:13px;color:#94a3b8;margin-bottom:16px;">Hitung uang tunai fisik di laci kasir saat ini, per pecahan.</p>
				<form id="form-close-shift">
					<input type="hidden" name="action" value="sb_pos_close_shift">
					<input type="hidden" name="shift_id" value="<?php echo esc_attr( $shift['id'] ); ?>">
					<input type="hidden" name="_nonce" value="<?php echo esc_attr( $nonce_shift ); ?>">

					<?php echo self::render_denomination_fields( 'closing' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup internal, nilai ter-escape di dalam. ?>

					<div style="margin-bottom:16px;">
						<label style="display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px;">Total Uang Tunai Fisik di Laci (Rp)</label>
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

		<!-- Struk Iframe untuk Silent Print -->
		<iframe id="receipt-frame" style="display:none;width:0;height:0;"></iframe>

		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-confirm.css' ); ?>">
		<script src="<?php echo esc_url( SB_PLUGIN_URL . 'assets/js/sb-confirm.js' ); ?>"></script>
		<link rel="stylesheet" href="<?php echo esc_url( SB_PLUGIN_URL . 'assets/css/sb-notify.css' ); ?>">
		<script src="<?php echo esc_url( SB_PLUGIN_URL . 'assets/js/sb-notify.js' ); ?>"></script>

		<?php echo MoneyFormat::script(); ?>
		<?php echo self::denomination_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- script internal statis. ?>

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
		function filterCategory(catId) {
			document.querySelectorAll('.cat-pill').forEach(p => {
				p.style.background = '#1e293b';
				p.style.color = '#cbd5e1';
			});
			const btn = event.target;
			btn.style.background = '#2563eb';
			btn.style.color = '#fff';

			const search = document.getElementById('pos-search').value.toLowerCase().trim();
			applyFilter(catId, search);
		}

		document.getElementById('pos-search').addEventListener('input', function(e) {
			const search = e.target.value.toLowerCase().trim();
			applyFilter(null, search);
		});

		function applyFilter(catId, search) {
			document.querySelectorAll('.product-card').forEach(card => {
				const cardCat = parseInt(card.dataset.cat);
				const cardName = card.dataset.name;
				const cardSku = card.dataset.sku;

				let matchCat = (catId === null || catId === 0 || cardCat === catId);
				let matchSearch = (!search || cardName.includes(search) || cardSku.includes(search));

				card.style.display = (matchCat && matchSearch) ? 'flex' : 'none';
			});
		}

		// ── Keranjang Transaksi ──────────────────────────────────────────────
		function addToCart(el) {
			const id = parseInt(el.dataset.id);
			const sku = el.dataset.sku.toUpperCase();
			const name = el.querySelector('h4').textContent;
			const unit = el.dataset.unit;
			const unitId = parseInt(el.dataset.unitId);
			const retailPrice = parseInt(el.dataset.retail);
			const wholesalePrice = parseInt(el.dataset.wholesale);
			const projectPrice = parseInt(el.dataset.project);
			const stock = parseFloat(el.dataset.stock);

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
					stock: stock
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
				div.style.cssText = 'background:#131c2e;border:1px solid #1e293b;border-radius:8px;padding:12px;display:flex;flex-direction:column;gap:8px;';

				div.innerHTML = `
					<div style="display:flex;justify-content:space-between;align-items:start;">
						<div>
							<div style="font-size:13px;font-weight:600;color:#f8fafc;">${escapeHtml(item.name)}</div>
							<div style="font-size:11px;color:#94a3b8;">${escapeHtml(item.sku)} — Satuan: ${escapeHtml(item.unit)}</div>
						</div>
						<button onclick="removeFromCart(${index})" style="background:transparent;border:none;color:#ef4444;cursor:pointer;font-size:16px;">✕</button>
					</div>

					<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
						<!-- Tier Harga -->
						<select onchange="changeTier(${index}, this.value)" style="padding:4px 8px;background:#0b1120;border:1px solid #334155;border-radius:4px;color:#cbd5e1;font-size:11px;">
							<option value="retail" ${item.price_tier === 'retail' ? 'selected' : ''}>Retail (Rp ${item.price_retail.toLocaleString('id-ID')})</option>
							<option value="wholesale" ${item.price_tier === 'wholesale' ? 'selected' : ''}>Grosir (Rp ${item.price_wholesale.toLocaleString('id-ID')})</option>
							<option value="project" ${item.price_tier === 'project' ? 'selected' : ''}>Proyek (Rp ${item.price_project.toLocaleString('id-ID')})</option>
						</select>

						<!-- Harga Satuan: input hanya untuk Super Admin (cap sb_edit_pos_price), kasir melihat teks terkunci -->
						${canEditPrice ? `
							<div style="display:flex;flex-direction:column;gap:2px;">
								<input type="number" min="1" step="any" value="${item.unit_price}" onchange="setUnitPrice(${index}, this.value)" title="Harga satuan — dapat diedit Super Admin" style="width:110px;padding:4px 8px;background:#0b1120;border:1px solid #b45309;border-radius:4px;color:#fbbf24;font-size:12px;font-weight:600;text-align:right;">
								${item.price_edited
									? '<span style="font-size:10px;color:#f59e0b;">✎ diubah dari harga master</span>'
									: '<span style="font-size:10px;color:#64748b;">✎ harga satuan (Super Admin)</span>'}
							</div>
						` : `
							<div style="font-size:12px;color:#94a3b8;white-space:nowrap;">Rp ${item.unit_price.toLocaleString('id-ID')} <span style="color:#64748b;">/ ${escapeHtml(item.unit)}</span></div>
						`}

						<!-- Qty Stepper -->
						<div style="display:flex;align-items:center;gap:4px;">
							<button onclick="changeQty(${index}, -1)" style="width:24px;height:24px;background:#1e293b;border:1px solid #334155;color:#fff;border-radius:4px;cursor:pointer;">-</button>
							<input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal value="${formatDecimal(item.qty)}" oninput="formatDecimalInput(this)" onchange="setQty(${index}, parseDecimal(this.value))" style="width:70px;text-align:center;padding:2px 4px;background:#0b1120;border:1px solid #334155;border-radius:4px;color:#fff;font-size:12px;">
							<button onclick="changeQty(${index}, 1)" style="width:24px;height:24px;background:#1e293b;border:1px solid #334155;color:#fff;border-radius:4px;cursor:pointer;">+</button>
						</div>

						<!-- Subtotal baris -->
						<div style="font-size:13px;font-weight:700;color:#38bdf8;text-align:right;">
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
		// Persentase diskon pelanggan khusus yang sedang terpilih (0 bila
		// pelanggan biasa / belum pilih). Server menghitung ulang nilai
		// yang sama — tampilan di sini hanya cermin agar total di layar
		// sama dengan total yang disimpan.
		function selectedSpecialPct() {
			const sel = document.getElementById('pos-customer');
			if (!sel || sel.selectedIndex < 0) { return 0; }
			const opt = sel.options[sel.selectedIndex];
			if (!opt || opt.getAttribute('data-special') !== '1') { return 0; }
			return parseFloat(opt.getAttribute('data-discount-pct')) || 0;
		}

		function specialDiscountFor(subtotal) {
			const pct = selectedSpecialPct();
			if (pct <= 0 || subtotal <= 0) { return 0; }
			// Berskala persis server (Decimal::percentOf).
			return Math.floor((subtotal * Math.round(pct * 10000) + 500000) / 1000000);
		}

		function onCustomerChange() {
			const pct = selectedSpecialPct();
			const note = document.getElementById('pos-special-note');
			if (pct > 0) {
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
					opt.setAttribute('data-limit', '0');
					// 0.17.2: daftar cepat SELALU pelanggan biasa — opsi baru
					// masuk grup Biasa, tidak pernah ke suggestion khusus.
					opt.setAttribute('data-special', '0');
					opt.setAttribute('data-discount-pct', '0');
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

			const subtotal = cartSubtotal();
			const disc = parseRupiah(document.getElementById('inp-discount').value) || 0;
			// 0.17.2: grand total layar sudah termasuk diskon pelanggan khusus.
			const grand = Math.max(0, subtotal - disc - specialDiscountFor(subtotal));

			const method = document.getElementById('pos-payment-method').value;
			let paid = parseRupiah(document.getElementById('inp-cash-paid').value) || 0;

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
					// Cetak struk otomatis — dipanggil DULU sebelum pop-up
					// agar modal SbNotify tidak memblokir dialog cetak.
					printReceipt(res.data.sale_id);

					// Reset keranjang setelah kasir menekan OK (dialog lama
					// lama memblokir sampai OK ditekan; .then() menjaga
					// urutan yang sama).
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
					if (window.SbNotify && window.SbNotify.show) {
						window.SbNotify.show('Transaksi berhasil diterbitkan.', {
							variant: 'success',
							title: 'Transaksi Berhasil Terbit',
							lines: [
								'No. Dokumen: ' + res.data.doc_number,
								'Total: Rp ' + Number(res.data.grand_total).toLocaleString('id-ID')
							]
						}).then(resetAfterSale);
					} else {
						resetAfterSale();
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

		function printReceipt(saleId) {
			const frame = document.getElementById('receipt-frame');
			const url = ajaxUrl + '?action=sb_pos_print&id=' + saleId + '&_nonce=' + checkoutNonce;
			frame.src = url;
			frame.onload = function() {
				frame.contentWindow.focus();
				frame.contentWindow.print();
			};
		}

		// ── Modal Tutup Shift ────────────────────────────────────────────────
		function openCloseShiftModal() {
			document.getElementById('modal-close-shift').style.display = 'flex';
		}
		function closeCloseShiftModal() {
			document.getElementById('modal-close-shift').style.display = 'none';
		}

		var sbCloseDenomRecalc = sbDenomInit('form-close-shift', 'closing_cash', 0);
		document.getElementById('form-close-shift').addEventListener('submit', function(e) {
			e.preventDefault();
			// SEDANG Tema 9 (0.17.37): kas akhir negatif ditolak di UI
			// (server juga menolak).
			if (parseRupiah(this.querySelector('[name="closing_cash"]').value) < 0) {
				SbNotify.show('Uang tunai fisik akhir shift tidak boleh negatif.', { variant: 'error', title: 'Kas Akhir Tidak Valid' });
				return;
			}
			// 0.17.43: rincian pecahan yang diisi harus menjumlah
			// persis ke total (server juga menolak yang tidak sama).
			var denom = sbCloseDenomRecalc(false);
			if (denom.any && denom.sum !== denom.total) {
				SbNotify.show('Jumlah pecahan belum sama dengan total uang di laci. Hitung ulang isi laci.', { variant: 'error', title: 'Hitungan Pecahan Belum Sama' });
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
					// Muat ulang setelah kasir menekan OK (dialog lama
					// memblokir sampai OK ditekan; .then() menjaga urutan).
					if (window.SbNotify && window.SbNotify.show) {
						window.SbNotify.show('Shift berhasil ditutup.', { variant: 'success', title: 'Shift Ditutup' }).then(function () { window.location.reload(); });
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
		// 0.17.43: rincian pecahan (opsional; divalidasi ShiftService
		// menjumlah persis ke opening_cash).
		$opening_denominations = isset( $_POST['opening_denominations'] ) && is_array( $_POST['opening_denominations'] )
			? wp_unslash( $_POST['opening_denominations'] ) : null;

		$shift_service = new ShiftService( $wpdb );

		// Respons sukses dikirim SETELAH try/catch: wp_send_json_* di
		// WordPress nyata langsung exit, tapi di harness tes ia melempar
		// SB_Test_Json_Exception — bila dikirim di dalam try, catch
		// menangkapnya dan membungkus lagi jadi respons error.
		try {
			$shift_id = $shift_service->open( $user_id, $warehouse_id, $opening_cash, $notes, $opening_denominations );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}

		wp_send_json_success( [ 'shift_id' => $shift_id ] );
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
		// 0.17.43: rincian pecahan (opsional; divalidasi ShiftService
		// menjumlah persis ke closing_cash).
		$closing_denominations = isset( $_POST['closing_denominations'] ) && is_array( $_POST['closing_denominations'] )
			? wp_unslash( $_POST['closing_denominations'] ) : null;

		$shift_service = new ShiftService( $wpdb );

		// Respons sukses dikirim SETELAH try/catch (lihat ajaxOpenShift):
		// wp_send_json_success() di dalam try akan ditangkap catch dan
		// dibungkus lagi jadi respons error di harness tes.
		try {
			$shift_service->close(
				$shift_id,
				$closing_cash,
				$notes,
				get_current_user_id(),
				current_user_can( 'manage_options' ) || current_user_can( 'sb_edit_pos_price' ),
				$closing_denominations
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}

		wp_send_json_success();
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

		if ( ! current_user_can( 'sb_access_pos' ) && ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'manage_options' ) ) {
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
				'sale_date'       => date( 'Y-m-d' ),
				'warehouse_id'    => (int) ( $data['warehouse_id'] ?? 1 ),
				'shift_id'        => (int) ( $data['shift_id'] ?? 0 ),
				'customer_id'     => ! empty( $data['customer_id'] ) ? (int) $data['customer_id'] : null,
				'cashier_user_id' => $user_id,
				'discount_amount' => MoneyFormat::parse_post_money( $data['discount_amount'] ?? 0 ),
				'notes'           => 'Kasir POS Frontend',
				'items'           => $data['items'] ?? [],
				// K5 (0.17.15): token yang sama menjadi kunci
				// idempotensi level checkout di dokumen penjualan —
				// retry transaksi yang sama mengembalikan dokumen
				// asal, bukan membuat penjualan kedua.
				'checkout_idempotency_key' => sanitize_text_field( $data['idempotency_key'] ?? '' ),
				// 0.17.11 (S2): gerbang shift server — hanya jalur POS.
				'pos_checkout'    => true,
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
		if ( ! $sale ) {
			wp_die( 'Transaksi tidak ditemukan.' );
		}

		$items    = $sales->getItems( $sale_id );
		$payments = $sales->getPayments( $sale_id );
		$store    = $settings->all();
		$customer = $sale['customer_id'] ? $customers->find( (int) $sale['customer_id'] ) : null;

		$cashier_name = PdfInvoiceService::cashierNameForSale( $sale, $wpdb );

		echo $pdf->render( $sale, $items, $payments, $store, $customer, $cashier_name );
		exit;
	}
}

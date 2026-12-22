<?php
namespace SagaraBaja\Core\Admin;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\SelfTestFrontend;
use SagaraBaja\Core\SelfTest\SelfTestRunner;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Halaman "Uji Otomatis" (0.17.63) — hanya Owner/Admin
 * (sb_run_self_test). Sekali klik menjalankan alur nyata
 * Marketing → Kasir → Ramdan memakai data uji berlabel jelas yang
 * dibersihkan otomatis; hasil tampil hijau/merah per fitur.
 * Mesinnya di SagaraBaja\Core\SelfTest\SelfTestRunner.
 *
 * Permukaan utama adalah halaman depan /uji-otomatis/
 * (SelfTestFrontend) karena peran Admin terkunci dari wp-admin;
 * submenu wp-admin ini jalur cadangan Owner/administrator.
 * Keduanya memakai render_body() + handler yang sama.
 */
class SelfTestAdmin {

	public const PAGE_SLUG = 'sb-uji-otomatis';

	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menu' ] );
		add_action( 'admin_post_sb_run_self_test', [ self::class, 'handle_run' ] );
	}

	public static function add_menu(): void {
		add_submenu_page(
			'sagara-baja',
			__( 'Uji Otomatis Sagara Baja', 'sagara-baja-suite' ),
			__( 'Uji Otomatis', 'sagara-baja-suite' ),
			Capabilities::RUN_SELF_TEST,
			self::PAGE_SLUG,
			[ self::class, 'render_page' ]
		);
	}

	private static function result_transient_key(): string {
		return 'sb_self_test_result_' . get_current_user_id();
	}

	public static function handle_run(): void {
		if ( ! current_user_can( Capabilities::RUN_SELF_TEST ) ) {
			wp_die( esc_html__( 'Akses ditolak. Uji Otomatis hanya untuk Owner/Admin.', 'sagara-baja-suite' ), 403 );
		}
		check_admin_referer( 'sb_run_self_test_nonce', '_sb_nonce' );

		try {
			$result = ( new SelfTestRunner() )->run();
			set_transient( self::result_transient_key(), $result, HOUR_IN_SECONDS );
			$status = 'selesai';
		} catch ( \Throwable $e ) {
			set_transient( self::result_transient_key(), [ 'error' => $e->getMessage() ], HOUR_IN_SECONDS );
			$status = 'gagal';
		}

		// Kembali ke permukaan asal (daftar putih, bukan URL bebas):
		// halaman depan untuk Admin/Owner, wp-admin untuk cadangan.
		$return_to = isset( $_POST['sb_return'] ) ? sanitize_text_field( wp_unslash( $_POST['sb_return'] ) ) : 'admin';
		if ( $return_to === 'frontend' ) {
			wp_safe_redirect( add_query_arg( 'uji', $status, SelfTestFrontend::page_url() ) );
		} else {
			wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE_SLUG, 'uji' => $status ], admin_url( 'admin.php' ) ) );
		}
		exit;
	}

	public static function render_page(): void {
		if ( ! current_user_can( Capabilities::RUN_SELF_TEST ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki hak akses ke halaman ini. Uji Otomatis hanya untuk Owner/Admin.', 'sagara-baja-suite' ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Uji Otomatis', 'sagara-baja-suite' ) . '</h1>'
			. self::render_body( 'admin' ) . '</div>'; // phpcs:ignore -- render_body meng-escape semua nilai.
	}

	/**
	 * Isi halaman bersama (halaman depan + wp-admin): penjelasan,
	 * tombol sekali klik, dan hasil terakhir hijau/merah per fitur.
	 */
	public static function render_body( string $return_to ): string {
		$result = get_transient( self::result_transient_key() );
		ob_start();
		?>
		<p style="max-width:760px;color:#475569;">
			<?php esc_html_e( 'Sekali klik, sistem menjalankan sendiri alur nyata toko: Marketing membuat penjualan, kasir menerima uang, Ramdan menyetujui PO, retur tukar barang, target dan bonus Marketing, scan QR absensi, surat jalan, dan laba kasir. Hasilnya tampil hijau (lulus) atau merah (gagal) per fitur.', 'sagara-baja-suite' ); ?>
		</p>
		<div style="max-width:760px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:12px 16px;margin:14px 0;">
			<p style="margin:0;">
				<strong><?php esc_html_e( 'Aman untuk data asli.', 'sagara-baja-suite' ); ?></strong>
				<?php esc_html_e( 'Uji memakai barang, pelanggan, supplier, dan karyawan uji berlabel "UJI OTOMATIS" yang dibuat khusus, lalu dibersihkan otomatis sesudah uji selesai. Stok barang asli tidak berubah dan tidak ada dokumen uji yang tersimpan. Aman dijalankan berulang; sebaiknya jalankan saat toko tidak sedang ramai transaksi.', 'sagara-baja-suite' ); ?>
			</p>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:20px 0;">
			<input type="hidden" name="action" value="sb_run_self_test">
			<input type="hidden" name="sb_return" value="<?php echo esc_attr( $return_to === 'frontend' ? 'frontend' : 'admin' ); ?>">
			<?php wp_nonce_field( 'sb_run_self_test_nonce', '_sb_nonce' ); ?>
			<button type="submit" class="sb-btn sb-btn-primary" style="font-size:16px;padding:12px 26px;min-height:48px;">
				<?php esc_html_e( '▶ Jalankan Uji Otomatis', 'sagara-baja-suite' ); ?>
			</button>
		</form>

		<?php if ( is_array( $result ) && ! empty( $result['error'] ) ) : ?>
			<div style="max-width:760px;background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:12px 16px;">
				<p style="margin:0;"><strong><?php esc_html_e( 'Uji Otomatis tidak bisa dijalankan:', 'sagara-baja-suite' ); ?></strong>
				<?php echo esc_html( (string) $result['error'] ); ?></p>
			</div>
		<?php elseif ( is_array( $result ) && isset( $result['checks'] ) ) : ?>
			<?php
			$passed = (int) ( $result['passed'] ?? 0 );
			$total  = (int) ( $result['total'] ?? 0 );
			$all_ok = $total > 0 && $passed === $total;
			?>
			<h2 style="margin:18px 0 6px;">
				<?php echo $all_ok ? '🟢' : '🔴'; ?>
				<?php echo esc_html( sprintf( __( 'Hasil: %d/%d lulus', 'sagara-baja-suite' ), $passed, $total ) ); ?>
			</h2>
			<p style="color:#64748b;margin:0 0 12px;">
				<?php
				echo esc_html( sprintf(
					__( 'Dijalankan %s, selesai %s (%.1f detik), label uji %s.', 'sagara-baja-suite' ),
					(string) ( $result['started_at'] ?? '' ),
					(string) ( $result['finished_at'] ?? '' ),
					( (int) ( $result['duration_ms'] ?? 0 ) ) / 1000,
					(string) ( $result['run_label'] ?? '' )
				) );
				?>
			</p>
			<div style="overflow-x:auto;">
			<table style="border-collapse:collapse;width:100%;max-width:960px;background:#fff;">
				<thead>
					<tr style="text-align:left;border-bottom:2px solid #e2e8f0;">
						<th style="padding:10px;width:90px;"><?php esc_html_e( 'Hasil', 'sagara-baja-suite' ); ?></th>
						<th style="padding:10px;width:300px;"><?php esc_html_e( 'Fitur yang diuji', 'sagara-baja-suite' ); ?></th>
						<th style="padding:10px;"><?php esc_html_e( 'Keterangan', 'sagara-baja-suite' ); ?></th>
						<th style="padding:10px;width:80px;"><?php esc_html_e( 'Waktu', 'sagara-baja-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( (array) $result['checks'] as $check ) : ?>
						<tr style="border-bottom:1px solid #e2e8f0;<?php echo empty( $check['ok'] ) ? 'background:#fef2f2;' : ''; ?>">
							<td style="padding:10px;">
								<?php if ( ! empty( $check['ok'] ) ) : ?>
									<span style="color:#15803d;font-weight:700;">🟢 <?php esc_html_e( 'Lulus', 'sagara-baja-suite' ); ?></span>
								<?php else : ?>
									<span style="color:#b91c1c;font-weight:700;">🔴 <?php esc_html_e( 'Gagal', 'sagara-baja-suite' ); ?></span>
								<?php endif; ?>
							</td>
							<td style="padding:10px;"><strong><?php echo esc_html( (string) ( $check['label'] ?? '' ) ); ?></strong></td>
							<td style="padding:10px;"><?php echo esc_html( (string) ( $check['detail'] ?? '' ) ); ?></td>
							<td style="padding:10px;"><?php echo esc_html( number_format( ( (int) ( $check['duration_ms'] ?? 0 ) ) / 1000, 2, ',', '.' ) ); ?> dtk</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php if ( ! $all_ok ) : ?>
				<p style="max-width:760px;color:#475569;">
					<?php esc_html_e( 'Ada fitur yang gagal. Catat baris merah di atas (fitur + keterangan) dan laporkan — data asli tetap aman karena data uji dibersihkan otomatis.', 'sagara-baja-suite' ); ?>
				</p>
			<?php endif; ?>
		<?php else : ?>
			<p style="color:#64748b;"><?php esc_html_e( 'Belum ada hasil uji. Klik tombol di atas untuk menjalankan.', 'sagara-baja-suite' ); ?></p>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}
}

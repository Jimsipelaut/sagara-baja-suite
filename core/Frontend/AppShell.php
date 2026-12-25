<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Kerangka aplikasi halaman depan (Fase 3.1 — alur & tampilan).
 *
 * Setiap shortcode front-end membungkus outputnya dengan kerangka yang
 * sama, dirender plugin sendiri agar konsisten di tema apa pun:
 *
 *  - Bar atas bermerek: logo + nama toko (dari Pengaturan), navigasi
 *    utama berisi halaman-halaman yang user berhak akses (capability
 *    yang sama seperti tile Dashboard) dengan status aktif pada halaman
 *    semasa, lalu nama user + tautan keluar.
 *  - Kepala halaman: breadcrumb sederhana (Dashboard / Modul /
 *    Sub-halaman) + judul halaman — dirender DI DALAM fragmen, jadi ikut
 *    berubah saat navigasi fragmen AJAX berpindah view.
 *
 * Sakelar header ganda: bila header bermerek dari snippet WPCode
 * (snippets/wpcode-header-sagara-baja.php) aktif di situs, matikan bar
 * bawaan plugin agar tidak tampil dua header — definisikan konstanta
 * SB_APP_SHELL=false di wp-config.php, atau kembalikan false dari
 * filter 'sb_app_shell_enabled'. Breadcrumb + judul halaman tetap
 * dirender (itu bagian isi halaman, bukan header situs).
 */
class AppShell {

	/**
	 * Bar bawaan aktif? Konstanta menang atas filter; default aktif.
	 */
	public static function enabled(): bool {
		if ( defined( 'SB_APP_SHELL' ) && ! SB_APP_SHELL ) {
			return false;
		}
		if ( function_exists( 'apply_filters' ) ) {
			return (bool) apply_filters( 'sb_app_shell_enabled', true );
		}
		return true;
	}

	/**
	 * Item navigasi utama untuk user saat ini: Dashboard selalu pertama,
	 * sisanya mengikuti tile Dashboard (capability + URL yang sama) agar
	 * nav dan tile tidak pernah berbeda hak akses.
	 *
	 * @return array<int, array{key:string,label:string,url:string}>
	 */
	public static function nav_items(): array {
		return RoleExperience::nav_items_for( RoleExperience::current_experience() );
	}

	/**
	 * URL Keluar: sesudah logout mendarat di halaman login
	 * (wp-login.php), BUKAN beranda company profile. Login berikutnya
	 * kembali ke Dashboard lewat redirect_to.
	 */
	public static function logout_url(): string {
		if ( ! function_exists( 'wp_logout_url' ) ) {
			return '';
		}
		$login = function_exists( 'wp_login_url' )
			? wp_login_url( home_url( '/dashboard/' ) )
			: home_url( '/wp-login.php' );
		return wp_logout_url( $login );
	}

	/**
	 * Bar atas bermerek. Kosong bila sakelar mati atau user belum login.
	 */
	public static function bar( string $current_key ): string {
		if ( ! self::enabled() || ! is_user_logged_in() ) {
			return '';
		}
		$settings = SettingsRepository::get_all();
		$user     = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$name     = $user && ! empty( $user->display_name ) ? (string) $user->display_name : '';
		$logout   = self::logout_url();
		$notif    = self::notif_bell();
		$experience = RoleExperience::current_experience();
		$role_style = '--sb-role-accent:' . $experience['accent']
			. ';--sb-role-accent-dark:' . $experience['accent_dark']
			. ';--sb-role-accent-soft:' . $experience['accent_soft'] . ';';

		ob_start();
		?>
		<header class="sb-appbar sb-role-<?php echo esc_attr( $experience['primary_role'] ); ?>" style="<?php echo esc_attr( $role_style ); ?>">
			<div class="sb-appbar-top">
				<a class="sb-brand" href="<?php echo esc_url( DashboardFrontend::page_url() ); ?>">
					<?php if ( ! empty( $settings['store_logo'] ) ) : ?>
						<img class="sb-brand-logo" src="<?php echo esc_url( (string) $settings['store_logo'] ); ?>" alt="">
					<?php endif; ?>
					<span class="sb-brand-text">
						<span class="sb-brand-name"><?php echo esc_html( (string) ( $settings['store_name'] ?? 'Sagara Baja' ) ); ?></span>
						<?php if ( ! empty( $settings['store_tagline'] ) ) : ?>
							<span class="sb-brand-tag"><?php echo esc_html( (string) $settings['store_tagline'] ); ?></span>
						<?php endif; ?>
					</span>
				</a>
				<div class="sb-userbox">
					<?php echo $notif; // phpcs:ignore -- markup lonceng dirender notif_bell() dengan escaping internal. ?>
					<?php if ( $name !== '' ) : ?>
						<span class="sb-user-name"><?php echo esc_html( $name ); ?></span>
					<?php endif; ?>
					<span class="sb-appbar-role"><?php echo esc_html( implode( ' + ', $experience['role_labels'] ) ); ?></span>
					<?php if ( $logout !== '' ) : ?>
						<a class="sb-user-logout" href="<?php echo esc_url( $logout ); ?>">Keluar</a>
					<?php endif; ?>
				</div>
			</div>
			<nav class="sb-mainnav" aria-label="Navigasi utama">
				<?php
				$active_aliases = [
					'pembelian' => [ 'pembelian', 'buat-po', 'persetujuan-po', 'persetujuan-sementara' ],
					'penjualan' => [ 'penjualan', 'terima-uang', 'persetujuan-kasbon' ],
					'stok' => [ 'stok', 'katalog', 'opname' ],
					'karyawan' => [ 'karyawan', 'absensi-admin', 'riwayat-izin', 'profil-saya' ],
					'scan' => [ 'scan', 'scan-qr' ],
					'pembukuan' => [ 'pembukuan', 'laporan', 'laba', 'kas-jurnal', 'bayar-supplier' ],
					'penggajian' => [ 'penggajian', 'kasbon-lembur' ],
					'pengaturan' => [ 'pengaturan' ],
				];
				$active_keys = $active_aliases[ $current_key ] ?? [ $current_key ];
				?>
				<?php foreach ( self::nav_items() as $item ) : ?>
					<a href="<?php echo esc_url( $item['url'] ); ?>"<?php echo in_array( $item['key'], $active_keys, true ) ? ' class="is-active" aria-current="page"' : ''; ?>><?php echo esc_html( $item['label'] ); ?></a>
				<?php endforeach; ?>
			</nav>
		</header>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Lonceng notifikasi perubahan (0.16.0): badge jumlah belum dibaca +
	 * panel daftar peristiwa terakhir yang boleh diterima user semasa
	 * (ChangeLog, tersaring capability). Peristiwa baru selama sesi
	 * berjalan ditambahkan sb-sync.js ke daftar yang sama; membuka panel
	 * mengosongkan badge (endpoint sb_notif_mark_read). Waktu dirender
	 * sebagai data-ts agar JS bisa menampilkannya relatif.
	 */
	public static function notif_bell(): string {
		if ( ! is_user_logged_in() || ! function_exists( 'get_current_user_id' ) ) {
			return '';
		}
		$user_id = (int) get_current_user_id();
		$unread  = ChangeLog::unread_count( $user_id );
		$events  = ChangeLog::recent_visible( 20 );
		ob_start();
		?>
		<div class="sb-notif" data-sb-notif>
			<button type="button" class="sb-notif-bell" data-sb-notif-toggle aria-label="Notifikasi perubahan" aria-haspopup="true" aria-expanded="false">
				<span class="sb-notif-icon" aria-hidden="true">🔔</span>
				<span class="sb-notif-badge" data-sb-notif-badge<?php echo $unread > 0 ? '' : ' hidden'; ?>><?php echo esc_html( (string) $unread ); ?></span>
			</button>
			<div class="sb-notif-panel" data-sb-notif-panel hidden>
				<div class="sb-notif-head">Perubahan Terbaru</div>
				<ul class="sb-notif-list" data-sb-notif-list>
					<?php foreach ( $events as $event ) : ?>
						<li class="sb-notif-item" data-event-id="<?php echo esc_attr( (string) (int) ( $event['id'] ?? 0 ) ); ?>">
							<span class="sb-notif-module"><?php echo esc_html( ChangeLog::module_label( (string) ( $event['module'] ?? '' ) ) ); ?></span>
							<span class="sb-notif-text"><?php echo esc_html( (string) ( $event['message'] ?? '' ) ); ?></span>
							<time class="sb-notif-time" data-ts="<?php echo esc_attr( (string) (int) ( $event['ts'] ?? 0 ) ); ?>" datetime="<?php echo esc_attr( (string) ( $event['time'] ?? '' ) ); ?>"><?php echo esc_html( self::notif_time_label( $event ) ); ?></time>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="sb-notif-empty" data-sb-notif-empty<?php echo $events === [] ? '' : ' hidden'; ?>>Belum ada perubahan tercatat.</p>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/** Label waktu awal untuk item panel (JS memperbaruinya jadi relatif). */
	private static function notif_time_label( array $event ): string {
		$time = (string) ( $event['time'] ?? '' );
		if ( function_exists( 'human_time_diff' ) && ! empty( $event['ts'] ) ) {
			return human_time_diff( (int) $event['ts'], time() ) . ' lalu';
		}
		return strlen( $time ) >= 16 ? substr( $time, 0, 16 ) : $time;
	}

	/**
	 * Kepala halaman di dalam fragmen: breadcrumb + judul. Judul adalah
	 * sub-halaman bila ada (mis. "Detail PO-…"), selain itu nama modul.
	 */
	/** Penjelasan satu kalimat per modul (0.17.58 UX): halaman ini untuk apa. */
	private const MODULE_INTRO = [
		'Penjualan'           => 'Lihat semua penjualan, cetak nota/invoice dan surat jalan, catat pembayaran pelanggan.',
		'Stok & Gudang'       => 'Cek sisa stok tiap gudang, hitung stok fisik (opname), dan kelola daftar barang.',
		'Pembelian'           => 'Buat pesanan ke supplier (PO), terima barang datang, lalu catat pembayarannya.',
		'Karyawan & Absensi'  => 'Data karyawan, rekap absensi, dan pengajuan izin/cuti dalam satu tempat.',
		'Scan Absensi'        => 'Absen masuk dan pulang dengan memindai QR karyawan.',
		'Scan QR Karyawan'    => 'Arahkan kamera ke QR karyawan: pindai pertama = masuk, pindai kedua = pulang.',
		'Penggajian'          => 'Hitung gaji, lembur, dan kasbon, lalu cetak slip gaji karyawan.',
		'Pembukuan & Laporan' => 'Lihat uang masuk-keluar, laba, piutang, dan jurnal — semua otomatis dari transaksi.',
		'Pengaturan Toko'     => 'Nama, alamat, telepon, dan aturan toko yang tampil di nota/invoice.',
		'Uji Otomatis'        => 'Sekali klik memeriksa alur Marketing, kasir, dan Ramdan — data uji dibersihkan otomatis.',
		'Peta Alur'           => 'Gambar aliran data antar akun: siapa mengerjakan apa, data mengalir ke mana.',
	];

	public static function head( string $module_label, string $module_url, ?string $sub_label = null ): string {
		$dashboard_url = DashboardFrontend::page_url();
		$title         = $sub_label !== null && $sub_label !== '' ? $sub_label : $module_label;
		$intro         = self::MODULE_INTRO[ $module_label ] ?? '';
		ob_start();
		?>
		<div class="sb-pagehead">
			<nav class="sb-breadcrumb" aria-label="Breadcrumb">
				<a href="<?php echo esc_url( $dashboard_url ); ?>">Beranda</a>
				<span class="sb-crumb-sep" aria-hidden="true">›</span>
				<?php if ( $sub_label !== null && $sub_label !== '' ) : ?>
					<a href="<?php echo esc_url( $module_url ); ?>"><?php echo esc_html( $module_label ); ?></a>
					<span class="sb-crumb-sep" aria-hidden="true">›</span>
					<span class="sb-crumb-current" aria-current="page"><?php echo esc_html( $sub_label ); ?></span>
				<?php else : ?>
					<span class="sb-crumb-current" aria-current="page"><?php echo esc_html( $module_label ); ?></span>
				<?php endif; ?>
			</nav>
			<h2 class="sb-pagetitle"><?php echo esc_html( $title ); ?></h2>
			<?php if ( $intro !== '' ) : ?><p class="sb-pageintro"><?php echo esc_html( $intro ); ?></p><?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Bungkus halaman shortcode: container + bar atas + pembungkus
	 * fragmen SyncEngine. Bar berada DI LUAR fragmen (status aktifnya
	 * per halaman, tidak berubah antar-view); kepala halaman berada DI
	 * DALAM fragmen (lihat render_fragment tiap modul).
	 *
	 * @param array<string,mixed> $params
	 */
	public static function page( string $current_key, string $module, array $params, string $fragment_html, string $container_class = 'sb-app sb-container' ): string {
		return '<div class="' . esc_attr( $container_class ) . '">'
			. self::bar( $current_key )
			. '<div' . SyncEngine::fragment_attrs( $module, $params ) . '>'
			. $fragment_html
			. '</div></div>';
	}

	/**
	 * Stepper tahapan proses: tahap yang sudah lewat tercentang, tahap
	 * semasa ter-highlight, tahap berikutnya redup. Bila $current sama
	 * dengan (atau lebih dari) jumlah tahap, SEMUA tahap tercentang —
	 * itu keadaan dokumen selesai (0.17.1: PO diterima penuh + lunas
	 * dan penjualan lunas mengembalikan nilai ini).
	 *
	 * @param string[] $stages Label tahapan berurutan.
	 * @param int      $current Indeks tahap semasa (0-based), atau jumlah tahap bila selesai.
	 */
	public static function stepper( array $stages, int $current ): string {
		ob_start();
		?>
		<ol class="sb-stepper">
			<?php foreach ( array_values( $stages ) as $i => $label ) : ?>
				<?php
				$state = $i < $current ? 'is-done' : ( $i === $current ? 'is-current' : 'is-todo' );
				?>
				<li class="sb-step <?php echo esc_attr( $state ); ?>"<?php echo $i === $current ? ' aria-current="step"' : ''; ?>>
					<span class="sb-step-dot"><?php echo $state === 'is-done' ? '✓' : esc_html( (string) ( $i + 1 ) ); ?></span>
					<span class="sb-step-label"><?php echo esc_html( (string) $label ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Bilah tab di dalam fragmen. Setiap tab adalah tautan halaman yang
	 * sama dengan parameternya — dimuat ulang sebagai fragmen AJAX oleh
	 * sb-sync.js (data-sb-nav), dan tetap bekerja sebagai tautan biasa
	 * bila JavaScript mati.
	 *
	 * @param array<int, array{key:string,label:string,url:string,params:array<string,mixed>}> $items
	 */
	public static function tabs( array $items, string $active_key ): string {
		ob_start();
		?>
		<div class="sb-tabs" role="tablist">
			<?php foreach ( $items as $item ) : ?>
				<a class="sb-tab<?php echo $item['key'] === $active_key ? ' is-active' : ''; ?>" role="tab"<?php echo $item['key'] === $active_key ? ' aria-selected="true"' : ''; ?> href="<?php echo esc_url( $item['url'] ); ?>"<?php echo SyncEngine::nav_attrs( $item['params'] ); ?>><?php echo esc_html( $item['label'] ); ?></a>
			<?php endforeach; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Kartu "langkah berikutnya": satu aksi utama yang menonjol sesuai
	 * status dokumen, aksi lain tampil sekunder di sebelahnya.
	 */
	public static function next_action( string $label, string $action_html, string $secondary_html = '' ): string {
		ob_start();
		?>
		<div class="sb-next-action">
			<div class="sb-next-action-text">
				<span class="sb-next-action-label">Langkah berikutnya</span>
				<strong><?php echo esc_html( $label ); ?></strong>
			</div>
			<div class="sb-next-action-btns">
				<?php echo $action_html; // phpcs:ignore -- HTML aksi dirender pemanggil (form/tautan ber-nonce). ?>
				<?php echo $secondary_html; // phpcs:ignore -- idem. ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

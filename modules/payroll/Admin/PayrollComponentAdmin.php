<?php
namespace SagaraBaja\Modules\Payroll\Admin;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Modules\Payroll\Services\PayrollComponentService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Halaman admin WordPress untuk master komponen gaji: daftar + tambah /
 * ubah / nonaktifkan / hapus komponen potongan dan jenis lembur.
 *
 * Halaman ini adalah "halaman pengaturan" — SEMUA aksi (menu, render,
 * handler admin-post) dijaga Capabilities::MANAGE_SETTINGS
 * (sb_manage_settings, hanya Super Admin / sb_owner) + nonce +
 * audit log. Peran lain tidak bisa melihat maupun mengubahnya.
 *
 * Submenu khusus (bukan menumpang form Pengaturan toko): CRUD tabel
 * penuh dengan daftar + form tidak cocok di form profil toko; halaman
 * ini tetap dijaga capability pengaturan yang sama.
 */
class PayrollComponentAdmin {
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menus' ], 20 );
		add_action( 'admin_post_sb_payroll_component_save', [ self::class, 'handle_save' ] );
		add_action( 'admin_post_sb_payroll_component_delete', [ self::class, 'handle_delete' ] );
		add_action( 'admin_post_sb_payroll_component_toggle', [ self::class, 'handle_toggle' ] );
	}

	public static function add_menus(): void {
		add_submenu_page(
			'sagara-baja',
			__( 'Komponen Gaji', 'sagara-baja-suite' ),
			__( 'Komponen Gaji', 'sagara-baja-suite' ),
			Capabilities::MANAGE_SETTINGS,
			'sb-payroll-components',
			[ self::class, 'render_page' ]
		);
	}

	public static function handle_save(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_component_save_action', 'sb_payroll_component_save_nonce' );

		$component_id = isset( $_POST['component_id'] ) ? (int) $_POST['component_id'] : 0;
		$kind         = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$calc_type    = isset( $_POST['calc_type'] ) ? sanitize_key( wp_unslash( $_POST['calc_type'] ) ) : '';
		$calc_value   = isset( $_POST['calc_value'] ) ? sanitize_text_field( wp_unslash( $_POST['calc_value'] ) ) : '';
		$service      = new PayrollComponentService();

		$data = [
			'name'      => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'kind'      => $kind,
			'calc_type' => $calc_type,
			'calc_value' => $calc_value === '' ? null : $calc_value,
		];
		if ( $component_id === 0 ) {
			$data['code'] = isset( $_POST['code'] ) ? sanitize_key( wp_unslash( $_POST['code'] ) ) : '';
		} else {
			$data['is_active'] = isset( $_POST['is_active'] ) ? 1 : 0;
		}

		try {
			if ( $component_id === 0 ) {
				$id = $service->createComponent( $data );
			} else {
				$service->updateComponent( $component_id, $data );
				$id = $component_id;
			}
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), $component_id > 0 ? [ 'edit' => $component_id ] : [] );
		}

		AuditLogger::log( 'payroll_component_save', 'payroll_component', (string) $id, null, $data );

		self::redirect_with_notice( 'componentsaved', [] );
	}

	public static function handle_delete(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_component_delete_action', 'sb_payroll_component_delete_nonce' );

		$component_id = isset( $_POST['component_id'] ) ? (int) $_POST['component_id'] : 0;
		$service      = new PayrollComponentService();

		try {
			$service->deleteComponent( $component_id );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [] );
		}

		AuditLogger::log( 'payroll_component_delete', 'payroll_component', (string) $component_id, null, null );

		self::redirect_with_notice( 'componentdeleted', [] );
	}

	public static function handle_toggle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_payroll_component_toggle_action', 'sb_payroll_component_toggle_nonce' );

		$component_id = isset( $_POST['component_id'] ) ? (int) $_POST['component_id'] : 0;
		$active       = isset( $_POST['active'] ) && (int) $_POST['active'] === 1;
		$service      = new PayrollComponentService();

		try {
			$service->setActive( $component_id, $active );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [] );
		}

		AuditLogger::log( 'payroll_component_toggle', 'payroll_component', (string) $component_id, null, [ 'is_active' => $active ? 1 : 0 ] );

		self::redirect_with_notice( 'componenttoggled', [] );
	}

	public static function render_page(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$service  = new PayrollComponentService();
		$edit_id  = isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0;
		$editing  = $edit_id > 0 ? $service->getComponent( $edit_id ) : null;
		$list     = $service->listComponents();
		$notice   = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error    = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Komponen Gaji', 'sagara-baja-suite' ); ?></h1>

			<?php if ( $notice === 'componentsaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Komponen gaji berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'componentdeleted' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Komponen gaji berhasil dihapus.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'componenttoggled' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Status komponen gaji berhasil diubah.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $error !== '' ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<p><?php esc_html_e( 'Komponen potongan (mis. kasbon tidak termasuk — kasbon tetap modul sendiri) dan jenis lembur. Perubahan hanya memengaruhi proses gaji periode berikutnya; periode gaji yang sudah dikunci tidak berubah. Komponen yang sudah dipakai di gaji tidak dapat dihapus — nonaktifkan saja.', 'sagara-baja-suite' ); ?></p>

			<h2 style="margin-top:15px;"><?php echo $editing ? esc_html__( 'Ubah Komponen', 'sagara-baja-suite' ) : esc_html__( 'Tambah Komponen', 'sagara-baja-suite' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sb_payroll_component_save">
				<?php wp_nonce_field( 'sb_payroll_component_save_action', 'sb_payroll_component_save_nonce' ); ?>
				<input type="hidden" name="component_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">
				<table class="form-table">
					<tr>
						<th scope="row"><label for="sb-pc-code"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<?php if ( $editing ) : ?>
								<input type="text" id="sb-pc-code" value="<?php echo esc_attr( (string) $editing['code'] ); ?>" disabled>
								<p class="description"><?php esc_html_e( 'Kode tidak dapat diubah setelah komponen dibuat.', 'sagara-baja-suite' ); ?></p>
							<?php else : ?>
								<input type="text" id="sb-pc-code" name="code" required pattern="[a-z0-9_]{2,50}" title="<?php esc_attr_e( '2–50 karakter huruf kecil, angka, atau garis bawah.', 'sagara-baja-suite' ); ?>">
								<p class="description"><?php esc_html_e( '2–50 karakter huruf kecil, angka, atau garis bawah. Contoh: iuran_koperasi.', 'sagara-baja-suite' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-pc-name"><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-pc-name" name="name" value="<?php echo esc_attr( $editing ? (string) $editing['name'] : '' ); ?>" maxlength="100" required class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-pc-kind"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-pc-kind" name="kind" required>
								<option value="potongan" <?php selected( $editing ? (string) $editing['kind'] : 'potongan', 'potongan' ); ?>><?php esc_html_e( 'Potongan', 'sagara-baja-suite' ); ?></option>
								<option value="lembur" <?php selected( $editing ? (string) $editing['kind'] : '', 'lembur' ); ?>><?php esc_html_e( 'Lembur', 'sagara-baja-suite' ); ?></option>
							</select>
							<?php if ( $editing ) : ?>
								<p class="description"><?php esc_html_e( 'Jenis tidak dapat diubah bila komponen sudah dipakai di gaji.', 'sagara-baja-suite' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-pc-calc-type"><?php esc_html_e( 'Cara Hitung', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-pc-calc-type" name="calc_type" required>
								<optgroup label="<?php esc_attr_e( 'Potongan', 'sagara-baja-suite' ); ?>">
									<option value="manual" <?php selected( $editing ? (string) $editing['calc_type'] : 'manual', 'manual' ); ?>><?php esc_html_e( 'Manual — nilai diisi per item gaji (draft)', 'sagara-baja-suite' ); ?></option>
									<option value="tetap" <?php selected( $editing ? (string) $editing['calc_type'] : '', 'tetap' ); ?>><?php esc_html_e( 'Tetap — Rp tetap per periode', 'sagara-baja-suite' ); ?></option>
									<option value="persen_gaji" <?php selected( $editing ? (string) $editing['calc_type'] : '', 'persen_gaji' ); ?>><?php esc_html_e( 'Persen gaji — % dari gaji pokok', 'sagara-baja-suite' ); ?></option>
								</optgroup>
								<optgroup label="<?php esc_attr_e( 'Lembur', 'sagara-baja-suite' ); ?>">
									<option value="pengali" <?php selected( $editing ? (string) $editing['calc_type'] : '', 'pengali' ); ?>><?php esc_html_e( 'Pengali — pengali atas tarif lembur per jam', 'sagara-baja-suite' ); ?></option>
								</optgroup>
							</select>
							<?php if ( $editing ) : ?>
								<p class="description"><?php esc_html_e( 'Cara hitung tidak dapat diubah bila komponen sudah dipakai di gaji.', 'sagara-baja-suite' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-pc-calc-value"><?php esc_html_e( 'Nilai', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<input type="number" id="sb-pc-calc-value" name="calc_value" step="any" value="<?php echo esc_attr( $editing && $editing['calc_value'] !== null ? (string) $editing['calc_value'] : '' ); ?>">
							<p class="description"><?php esc_html_e( 'Tetap: rupiah (bilangan bulat). Persen gaji: 0–100. Pengali: contoh 1,5 atau 2. Manual: kosongkan.', 'sagara-baja-suite' ); ?></p>
						</td>
					</tr>
					<?php if ( $editing ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Aktif', 'sagara-baja-suite' ); ?></th>
							<td><label><input type="checkbox" name="is_active" value="1" <?php checked( (int) ( $editing['is_active'] ?? 0 ), 1 ); ?>> <?php esc_html_e( 'Komponen aktif (dipakai proses periode baru)', 'sagara-baja-suite' ); ?></label></td>
						</tr>
					<?php endif; ?>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Komponen', 'sagara-baja-suite' ); ?></button>
					<?php if ( $editing ) : ?>
						<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll-components' ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Batal', 'sagara-baja-suite' ); ?></a>
					<?php endif; ?>
				</p>
			</form>

			<h2><?php esc_html_e( 'Daftar Komponen', 'sagara-baja-suite' ); ?></h2>
			<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
				<thead>
					<tr>
						<th style="width: 140px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
						<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
						<th style="width: 100px;"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></th>
						<th style="width: 220px;"><?php esc_html_e( 'Cara Hitung', 'sagara-baja-suite' ); ?></th>
						<th style="width: 140px;"><?php esc_html_e( 'Nilai', 'sagara-baja-suite' ); ?></th>
						<th style="width: 90px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
						<th style="width: 230px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $list ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'Belum ada komponen gaji.', 'sagara-baja-suite' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $list as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $row['code'] ); ?></strong></td>
								<td><?php echo esc_html( (string) $row['name'] ); ?></td>
								<td><?php echo esc_html( (string) $row['kind'] ); ?></td>
								<td><?php echo esc_html( self::calc_type_label( (string) $row['calc_type'] ) ); ?></td>
								<td><?php echo esc_html( self::calc_value_label( $row ) ); ?></td>
								<td><?php echo (int) ( $row['is_active'] ?? 0 ) === 1 ? esc_html__( 'Aktif', 'sagara-baja-suite' ) : esc_html__( 'Nonaktif', 'sagara-baja-suite' ); ?></td>
								<td>
									<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-payroll-components', 'edit' => (int) $row['id'] ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Ubah', 'sagara-baja-suite' ); ?></a>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_payroll_component_toggle">
										<?php wp_nonce_field( 'sb_payroll_component_toggle_action', 'sb_payroll_component_toggle_nonce' ); ?>
										<input type="hidden" name="component_id" value="<?php echo esc_attr( (int) $row['id'] ); ?>">
										<input type="hidden" name="active" value="<?php echo esc_attr( (int) ( $row['is_active'] ?? 0 ) === 1 ? 0 : 1 ); ?>">
										<button type="submit" class="button"><?php echo (int) ( $row['is_active'] ?? 0 ) === 1 ? esc_html__( 'Nonaktifkan', 'sagara-baja-suite' ) : esc_html__( 'Aktifkan', 'sagara-baja-suite' ); ?></button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Hapus komponen ini? Komponen yang sudah dipakai di gaji tidak dapat dihapus.', 'sagara-baja-suite' ) ); ?>');">
										<input type="hidden" name="action" value="sb_payroll_component_delete">
										<?php wp_nonce_field( 'sb_payroll_component_delete_action', 'sb_payroll_component_delete_nonce' ); ?>
										<input type="hidden" name="component_id" value="<?php echo esc_attr( (int) $row['id'] ); ?>">
										<button type="submit" class="button"><?php esc_html_e( 'Hapus', 'sagara-baja-suite' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function calc_type_label( string $calc_type ): string {
		$labels = [
			'manual'     => __( 'Manual (per item)', 'sagara-baja-suite' ),
			'tetap'       => __( 'Tetap (Rp per periode)', 'sagara-baja-suite' ),
			'persen_gaji' => __( 'Persen gaji pokok', 'sagara-baja-suite' ),
			'pengali'     => __( 'Pengali tarif lembur', 'sagara-baja-suite' ),
		];
		return $labels[ $calc_type ] ?? $calc_type;
	}

	private static function calc_value_label( array $row ): string {
		$calc_type = (string) ( $row['calc_type'] ?? '' );
		if ( $calc_type === 'manual' || $row['calc_value'] === null ) {
			return '—';
		}
		$value = (float) $row['calc_value'];
		if ( $calc_type === 'tetap' ) {
			return 'Rp ' . number_format( (int) $value, 0, ',', '.' );
		}
		if ( $calc_type === 'persen_gaji' ) {
			return rtrim( rtrim( number_format( $value, 2, ',', '.' ), '0' ), ',' ) . ' %';
		}
		return '× ' . rtrim( rtrim( number_format( $value, 2, ',', '.' ), '0' ), ',' );
	}

	private static function redirect_with_notice( string $notice, array $extra = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sb-payroll-components', 'notice' => $notice ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function redirect_with_error( string $message, array $extra = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sb-payroll-components', 'error' => $message ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}
}

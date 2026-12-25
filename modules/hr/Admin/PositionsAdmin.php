<?php
namespace SagaraBaja\Modules\Hr\Admin;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Modules\Hr\Repositories\PositionRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Halaman admin WordPress untuk master jabatan: daftar + tambah /
 * ubah / hapus jabatan, sekaligus peran login yang ditautkan.
 *
 * Halaman ini adalah "halaman pengaturan" — SEMUA aksi (menu, render,
 * handler admin-post) dijaga Capabilities::MANAGE_SETTINGS
 * (sb_manage_settings, hanya Owner / sb_owner) + nonce +
 * audit log. Peran lain tidak bisa melihat maupun mengubahnya.
 *
 * Aturan peran yang dibuat dari jabatan:
 * - Slug jabatan ('sb_' + slug nama) dipakai juga sebagai slug peran
 *   WP yang dibuat dari jabatan itu; slug tidak pernah berubah.
 * - Mode 'salin': peran baru mendapat salinan capability peran yang
 *   dipilih; Owner (sb_owner) tidak boleh disalin.
 * - Mode 'kustom': peran baru mendapat read + capability yang
 *   dicentang; capability khusus Owner (pengaturan, modal,
 *   target, penggajian, retur) tidak pernah ditawarkan dan
 *   dipaksa keluar bila ikut terkirim (audit B).
 * - Mode 'tanpa peran': jabatan hanya label posisi (role_key NULL).
 * - Jabatan bawaan (is_builtin = 1: Kasir, Marketing, Driver, Kenek)
 *   tidak bisa diubah/dihapus.
 * - Peran WP yang sudah dibuat dari jabatan TIDAK pernah dihapus
 *   lewat halaman ini (akun yang memegangnya tidak boleh kehilangan
 *   akses diam-diam); bila jabatan diubah ke 'tanpa peran', peran
 *   lamanya dibiarkan apa adanya di WordPress.
 */
class PositionsAdmin {
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menus' ], 20 );
		add_action( 'admin_post_sb_save_position', [ self::class, 'handle_save_position' ] );
		add_action( 'admin_post_sb_delete_position', [ self::class, 'handle_delete_position' ] );
	}

	public static function add_menus(): void {
		add_submenu_page(
			'sagara-baja',
			__( 'Jabatan', 'sagara-baja-suite' ),
			__( 'Jabatan', 'sagara-baja-suite' ),
			Capabilities::MANAGE_SETTINGS,
			'sb-positions',
			[ self::class, 'render_page' ]
		);
	}

	public static function handle_save_position(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_position_save_action', 'sb_position_save_nonce' );

		$repo = new PositionRepository();

		$position_id = isset( $_POST['position_id'] ) ? (int) $_POST['position_id'] : 0;
		$name        = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$mode        = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'none';

		try {
			if ( $name === '' ) {
				throw new \InvalidArgumentException( 'Nama jabatan wajib diisi.' );
			}

			if ( $position_id === 0 ) {
				$slug = PositionRepository::build_slug( $name );

				foreach ( $repo->list() as $row ) {
					if ( strtolower( (string) ( $row['name'] ?? '' ) ) === strtolower( $name ) ) {
						throw new \InvalidArgumentException( "Nama jabatan '{$name}' sudah digunakan." );
					}
				}

				if ( $repo->find_by_slug( $slug ) ) {
					throw new \InvalidArgumentException( "Slug jabatan '{$slug}' sudah digunakan." );
				}

				if ( function_exists( 'get_role' ) && get_role( $slug ) ) {
					throw new \InvalidArgumentException( "Slug jabatan '{$slug}' bentrok dengan peran WordPress yang sudah ada." );
				}

				$plan = self::resolve_role_plan( $mode, $slug );

				if ( $plan['role_key'] !== null ) {
					$created = function_exists( 'add_role' ) ? add_role( $plan['role_key'], $name, $plan['caps'] ) : null;

					if ( ! $created ) {
						throw new \RuntimeException( 'Gagal membuat peran WordPress untuk jabatan ini.' );
					}
					// Peran WP baru benar-benar terbuat: bump settings
					// sekarang (bump 'hr' menyusul dari repository).
					ChangeLog::note( 'settings', "Peran jabatan '{$name}' dibuat." );
					DataVersion::bump( 'settings' );
				}

				$new_id = $repo->create( $name, $plan['role_key'], false );

				AuditLogger::log( 'create_position', 'position', (string) $new_id, null, [ 'name' => $name, 'role_key' => $plan['role_key'] ] );
			} else {
				$existing = $repo->find_by_id( $position_id );

				if ( ! $existing ) {
					throw new \InvalidArgumentException( 'Jabatan tidak ditemukan.' );
				}

				if ( (int) ( $existing['is_builtin'] ?? 0 ) === 1 ) {
					throw new \InvalidArgumentException( 'Jabatan bawaan tidak dapat diubah.' );
				}

				$slug       = (string) $existing['slug'];
				$old_name   = (string) ( $existing['name'] ?? '' );
				$old_role   = $existing['role_key'] !== null && trim( (string) $existing['role_key'] ) !== '' ? (string) $existing['role_key'] : null;
				$plan       = self::resolve_role_plan( $mode, $slug );

				if ( $plan['role_key'] !== null ) {
					if ( $old_role === null && function_exists( 'get_role' ) && get_role( $slug ) ) {
						throw new \InvalidArgumentException( "Slug jabatan '{$slug}' bentrok dengan peran WordPress yang sudah ada." );
					}

					self::sync_position_role( $slug, $name, $plan['caps'] );
					// Capability peran jabatan sudah tersinkron:
					// bump settings (bump 'hr' dari repository).
					ChangeLog::note( 'settings', "Hak akses peran jabatan '{$name}' diubah." );
					DataVersion::bump( 'settings' );
				}

				$repo->update( $position_id, $name, $plan['role_key'] );

				AuditLogger::log( 'update_position', 'position', (string) $position_id, [ 'name' => $old_name, 'role_key' => $old_role ], [ 'name' => $name, 'role_key' => $plan['role_key'] ] );
			}
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), $position_id > 0 ? [ 'edit' => $position_id ] : [] );
		}

		self::redirect_with_notice( 'positionsaved', [] );
	}

	public static function handle_delete_position(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_delete_position_action', 'sb_delete_position_nonce' );

		$repo = new PositionRepository();

		$position_id = isset( $_POST['position_id'] ) ? (int) $_POST['position_id'] : 0;

		try {
			$existing = $repo->find_by_id( $position_id );

			if ( ! $existing ) {
				throw new \InvalidArgumentException( 'Jabatan tidak ditemukan.' );
			}

			if ( (int) ( $existing['is_builtin'] ?? 0 ) === 1 ) {
				throw new \InvalidArgumentException( 'Jabatan bawaan tidak dapat dihapus.' );
			}

			$name     = (string) ( $existing['name'] ?? '' );
			$role_key = $existing['role_key'] !== null && trim( (string) $existing['role_key'] ) !== '' ? (string) $existing['role_key'] : null;

			if ( $repo->is_used_by_employee( $name ) ) {
				throw new \InvalidArgumentException( "Jabatan '{$name}' masih dipakai oleh karyawan, jadi tidak dapat dihapus." );
			}

			if ( $repo->is_used_by_account( $role_key ) ) {
				throw new \InvalidArgumentException( "Jabatan '{$name}' masih dipakai oleh akun login (peran '{$role_key}'), jadi tidak dapat dihapus." );
			}

			$repo->delete( $position_id );

			AuditLogger::log( 'delete_position', 'position', (string) $position_id, [ 'name' => $name, 'role_key' => $role_key ], null );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			self::redirect_with_error( $e->getMessage(), [] );
		}

		self::redirect_with_notice( 'positiondeleted', [] );
	}

	public static function render_page(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$repo    = new PositionRepository();
		$edit_id = isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0;
		$editing = $edit_id > 0 ? $repo->find_by_id( $edit_id ) : null;
		$list    = $repo->list();
		$notice  = isset( $_GET['notice'] ) ? sanitize_text_field( wp_unslash( $_GET['notice'] ) ) : '';
		$error   = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';

		$definitions = Roles::get_role_definitions();
		$assignable  = Roles::assignable_role_keys();

		$editing_mode = 'none';
		$editing_caps = [];

		if ( $editing && $editing['role_key'] !== null && trim( (string) $editing['role_key'] ) !== '' ) {
			$editing_mode = 'custom';
			$role         = function_exists( 'get_role' ) ? get_role( (string) $editing['role_key'] ) : null;
			$editing_caps = $role ? array_keys( array_filter( (array) $role->capabilities ) ) : [];
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Jabatan', 'sagara-baja-suite' ); ?></h1>

			<?php if ( $notice === 'positionsaved' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Jabatan berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
			<?php elseif ( $notice === 'positiondeleted' ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Jabatan berhasil dihapus.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $error !== '' ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<p><?php esc_html_e( 'Jabatan adalah daftar posisi karyawan yang boleh dipilih di form karyawan. Jabatan bawaan (Kasir, Marketing, Driver, Kenek) tidak dapat diubah atau dihapus. Jabatan yang masih dipakai karyawan atau akun login tidak dapat dihapus.', 'sagara-baja-suite' ); ?></p>

			<h2 style="margin-top:15px;"><?php echo $editing ? esc_html__( 'Ubah Jabatan', 'sagara-baja-suite' ) : esc_html__( 'Tambah Jabatan', 'sagara-baja-suite' ); ?></h2>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sb_save_position">
				<?php wp_nonce_field( 'sb_position_save_action', 'sb_position_save_nonce' ); ?>
				<input type="hidden" name="position_id" value="<?php echo esc_attr( $editing ? (int) $editing['id'] : 0 ); ?>">

				<table class="form-table">
					<tr>
						<th scope="row"><label for="sb-pos-name"><?php esc_html_e( 'Nama Jabatan', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-pos-name" name="name" value="<?php echo esc_attr( $editing ? (string) $editing['name'] : '' ); ?>" maxlength="100" required class="regular-text"></td>
					</tr>
					<?php if ( $editing ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Slug', 'sagara-baja-suite' ); ?></th>
							<td><code><?php echo esc_html( (string) $editing['slug'] ); ?></code>
								<p class="description"><?php esc_html_e( 'Slug tidak dapat diubah setelah jabatan dibuat.', 'sagara-baja-suite' ); ?></p></td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Hak Akses', 'sagara-baja-suite' ); ?></th>
						<td>
							<label><input type="radio" name="mode" value="copy" <?php checked( $editing_mode, 'copy' ); ?>> <?php esc_html_e( 'Salin dari peran yang sudah ada', 'sagara-baja-suite' ); ?></label><br>
							<select name="copy_role_key">
								<?php foreach ( $assignable as $role_key ) : ?>
									<option value="<?php echo esc_attr( $role_key ); ?>"><?php echo esc_html( (string) ( $definitions[ $role_key ]['label'] ?? $role_key ) ); ?> (<?php echo esc_html( $role_key ); ?>)</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Peran baru mendapat salinan hak akses peran yang dipilih. Peran Owner tidak boleh disalin.', 'sagara-baja-suite' ); ?></p>
							<label><input type="radio" name="mode" value="custom" <?php checked( $editing_mode, 'custom' ); ?>> <?php esc_html_e( 'Atur sendiri hak aksesnya', 'sagara-baja-suite' ); ?></label><br>
							<?php foreach ( self::custom_cap_choices() as $cap ) : ?>
								<label style="display:inline-block;margin-right:12px;"><input type="checkbox" name="caps[]" value="<?php echo esc_attr( $cap ); ?>" <?php checked( in_array( $cap, $editing_caps, true ) ); ?>> <?php echo esc_html( $cap ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Hak akses khusus Owner (pengaturan, harga modal, target, penggajian, retur) tidak pernah diberikan lewat halaman ini — hanya Ramdan (Owner) yang memegangnya.', 'sagara-baja-suite' ); ?></p>
							<label><input type="radio" name="mode" value="none" <?php checked( $editing_mode, 'none' ); ?>> <?php esc_html_e( 'Tanpa peran (hanya label jabatan)', 'sagara-baja-suite' ); ?></label>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Jabatan', 'sagara-baja-suite' ); ?></button>
					<?php if ( $editing ) : ?>
						<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-positions' ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Batal', 'sagara-baja-suite' ); ?></a>
					<?php endif; ?>
				</p>
			</form>

			<h2><?php esc_html_e( 'Daftar Jabatan', 'sagara-baja-suite' ); ?></h2>

			<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
						<th style="width: 160px;"><?php esc_html_e( 'Slug', 'sagara-baja-suite' ); ?></th>
						<th style="width: 160px;"><?php esc_html_e( 'Peran Tertaut', 'sagara-baja-suite' ); ?></th>
						<th style="width: 110px;"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></th>
						<th style="width: 180px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $list ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'Belum ada jabatan. Jabatan bawaan dibuat otomatis saat plugin diaktifkan.', 'sagara-baja-suite' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $list as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $row['name'] ); ?></strong></td>
								<td><code><?php echo esc_html( (string) $row['slug'] ); ?></code></td>
								<td><?php echo $row['role_key'] !== null && trim( (string) $row['role_key'] ) !== '' ? esc_html( (string) $row['role_key'] ) : esc_html__( '— tanpa peran —', 'sagara-baja-suite' ); ?></td>
								<td><?php echo (int) ( $row['is_builtin'] ?? 0 ) === 1 ? esc_html__( 'Bawaan', 'sagara-baja-suite' ) : esc_html__( 'Kustom', 'sagara-baja-suite' ); ?></td>
								<td>
									<?php if ( (int) ( $row['is_builtin'] ?? 0 ) !== 1 ) : ?>
										<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-positions', 'edit' => (int) $row['id'] ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Ubah', 'sagara-baja-suite' ); ?></a>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" data-sb-confirm="<?php echo esc_attr( __( 'Hapus jabatan ini?', 'sagara-baja-suite' ) ); ?>">
											<input type="hidden" name="action" value="sb_delete_position">
											<?php wp_nonce_field( 'sb_delete_position_action', 'sb_delete_position_nonce' ); ?>
											<input type="hidden" name="position_id" value="<?php echo esc_attr( (int) $row['id'] ); ?>">
											<button type="submit" class="button"><?php esc_html_e( 'Hapus', 'sagara-baja-suite' ); ?></button>
										</form>
									<?php else : ?>
										<span style="color:#64748b;"><?php esc_html_e( 'Tidak dapat diubah/dihapus', 'sagara-baja-suite' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Daftar capability yang boleh dipilih di mode kustom: semua cap
	 * sb_* kecuali capability khusus Owner.
	 *
	 * @return array<int, string>
	 */
	public static function custom_cap_choices(): array {
		$choices = [];

		foreach ( Roles::get_all_capabilities() as $cap ) {
			if ( str_starts_with( (string) $cap, 'sb_' )
				&& ! in_array( (string) $cap, Roles::owner_only_capabilities(), true ) ) {
				$choices[] = (string) $cap;
			}
		}

		return $choices;
	}

	/**
	 * Terjemahkan mode hak akses dari POST menjadi rencana peran.
	 *
	 * @return array{role_key: string|null, caps: array<string, bool>}
	 * @throws \InvalidArgumentException Mode tidak dikenal / peran
	 * salinan tidak valid (termasuk sb_owner).
	 */
	private static function resolve_role_plan( string $mode, string $slug ): array {
		if ( $mode === 'copy' ) {
			$copy_key = isset( $_POST['copy_role_key'] ) ? sanitize_key( wp_unslash( $_POST['copy_role_key'] ) ) : '';

			if ( ! in_array( $copy_key, Roles::assignable_role_keys(), true ) ) {
				throw new \InvalidArgumentException( 'Pilih peran yang akan disalin.' );
			}

			if ( $copy_key === Roles::ROLE_OWNER ) {
				throw new \InvalidArgumentException( 'Peran Owner tidak boleh disalin.' );
			}

			$definitions = Roles::get_role_definitions();

			if ( ! isset( $definitions[ $copy_key ] ) ) {
				throw new \InvalidArgumentException( 'Peran yang disalin tidak ditemukan.' );
			}

			$caps = [];

			foreach ( (array) ( $definitions[ $copy_key ]['caps'] ?? [] ) as $cap => $grant ) {
				if ( $grant ) {
					$caps[ (string) $cap ] = true;
				}
			}

			foreach ( Roles::owner_only_capabilities() as $owner_cap ) { unset( $caps[ $owner_cap ] ); }

			return [ 'role_key' => $slug, 'caps' => $caps ];
		}

		if ( $mode === 'custom' ) {
			$picked  = isset( $_POST['caps'] ) && is_array( $_POST['caps'] ) ? $_POST['caps'] : [];
			$allowed = self::custom_cap_choices();
			$caps    = [ 'read' => true ];

			foreach ( $picked as $cap ) {
				$cap = sanitize_key( wp_unslash( (string) $cap ) );

				if ( in_array( $cap, $allowed, true ) ) {
					$caps[ $cap ] = true;
				}
			}

			foreach ( Roles::owner_only_capabilities() as $owner_cap ) { unset( $caps[ $owner_cap ] ); }

			return [ 'role_key' => $slug, 'caps' => $caps ];
		}

		if ( $mode === 'none' ) {
			return [ 'role_key' => null, 'caps' => [] ];
		}

		throw new \InvalidArgumentException( 'Mode hak akses tidak dikenal.' );
	}

	/**
	 * Buat peran jabatan bila belum ada, atau sinkronkan nama tampil
	 * + capability peran yang sudah ada. sb_manage_settings tidak
	 * pernah ditambah atau dicabut lewat sini; capability inti
	 * WordPress tidak disentuh.
	 *
	 * @param array<string, bool> $target_caps
	 * @throws \RuntimeException Peran gagal dibuat.
	 */
	private static function sync_position_role( string $role_key, string $display_name, array $target_caps ): void {
		foreach ( Roles::owner_only_capabilities() as $owner_cap ) { unset( $target_caps[ $owner_cap ] ); }

		$role = function_exists( 'get_role' ) ? get_role( $role_key ) : null;

		if ( ! $role ) {
			$created = function_exists( 'add_role' ) ? add_role( $role_key, $display_name, $target_caps ) : null;

			if ( ! $created ) {
				throw new \RuntimeException( 'Gagal membuat peran WordPress untuk jabatan ini.' );
			}

			return;
		}

		foreach ( $target_caps as $cap => $grant ) {
			if ( $grant && empty( $role->capabilities[ $cap ] ) ) {
				$role->add_cap( $cap );
			}
		}

		foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
			// Cap khusus Owner terlanjur di peran jabatan lama ikut dicabut.
			if ( str_starts_with( (string) $cap, 'sb_' ) && empty( $target_caps[ $cap ] ) ) {
				$role->remove_cap( $cap );
			}
		}

		if ( isset( $GLOBALS['wp_roles'] ) && is_object( $GLOBALS['wp_roles'] )
			&& isset( $GLOBALS['wp_roles']->roles ) && is_array( $GLOBALS['wp_roles']->roles )
			&& isset( $GLOBALS['wp_roles']->roles[ $role_key ] )
			&& ( (string) ( $GLOBALS['wp_roles']->roles[ $role_key ]['name'] ?? '' ) ) !== $display_name
		) {
			$GLOBALS['wp_roles']->roles[ $role_key ]['name'] = $display_name;

			if ( isset( $GLOBALS['wp_roles']->role_key ) && is_string( $GLOBALS['wp_roles']->role_key ) ) {
				update_option( $GLOBALS['wp_roles']->role_key, $GLOBALS['wp_roles']->roles );
			}
		}
	}

	private static function redirect_with_notice( string $notice, array $extra = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sb-positions', 'notice' => $notice ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function redirect_with_error( string $message, array $extra = [] ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => 'sb-positions', 'error' => $message ], $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}
}

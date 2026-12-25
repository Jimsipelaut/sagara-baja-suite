<?php
namespace SagaraBaja\Modules\Hr\Admin;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Helpers\ProtectedUpload;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Modules\Attendance\Frontend\ScanFrontend;
use SagaraBaja\Modules\Attendance\Services\ScanService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeDocumentRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeHistoryRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Hr\Repositories\PositionRepository;
use SagaraBaja\Modules\Hr\Services\EmployeeAccountProvisioning;
use SagaraBaja\Modules\Hr\Services\OrgChart;
use SagaraBaja\Modules\Hr\Seeders\EmployeeSeeder;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Halaman admin WordPress untuk master data karyawan:
 * daftar + cari, tambah/ubah, nonaktifkan, dan seed data contoh.
 * Halaman detail per karyawan memakai tab Data / Dokumen / Riwayat:
 * dokumen diunggah ke uploads/sb-employee-docs (maks 5 MB, pdf/jpg/png)
 * dan riwayat perubahan tercatat otomatis oleh repository.
 * NIK lengkap hanya tampil di formulir tambah/ubah, tidak di tabel daftar.
 */
class HrAdmin {
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'add_menus' ], 20 );
		add_action( 'admin_post_sb_seed_employees', [ self::class, 'handle_seed_employees' ] );
		add_action( 'admin_post_sb_save_employee', [ self::class, 'handle_save_employee' ] );
		add_action( 'admin_post_sb_deactivate_employee', [ self::class, 'handle_deactivate_employee' ] );
		add_action( 'admin_post_sb_reset_employee_device', [ self::class, 'handle_reset_employee_device' ] );
		add_action( 'admin_post_sb_upload_employee_document', [ self::class, 'handle_upload_employee_document' ] );
		add_action( 'admin_post_sb_delete_employee_document', [ self::class, 'handle_delete_employee_document' ] );
		add_action( 'admin_post_sb_download_employee_document', [ self::class, 'handle_download_employee_document' ] );
	}

	public static function add_menus(): void {
		add_submenu_page(
			'sagara-baja',
			__( 'Karyawan', 'sagara-baja-suite' ),
			__( 'Karyawan', 'sagara-baja-suite' ),
			Capabilities::VIEW_EMPLOYEES,
			'sb-employees',
			[ self::class, 'render_employees_page' ]
		);
	}

	public static function handle_seed_employees(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_seed_employees_action', 'sb_seed_employees_nonce' );

		// Kegagalan seeder (termasuk TypeError) tidak boleh menjadi
		// halaman error WordPress: kembali ke daftar dengan pesan
		// bersih, detail teknisnya ke error_log (batch error mentah).
		try {
			$result = ( new EmployeeSeeder() )->run();
		} catch ( \Throwable $e ) {
			SafeError::logThrowable( $e, 'Gagal memuat data contoh karyawan' );
			wp_safe_redirect( add_query_arg(
				[ 'page' => 'sb-employees', 'error' => SafeError::publicMessage( $e, 'Gagal memuat data contoh karyawan. Coba lagi; bila berulang, hubungi pengelola.' ) ],
				admin_url( 'admin.php' )
			) );
			exit;
		}

		AuditLogger::log(
			'seed_employees',
			'employee',
			null,
			null,
			[ 'created' => $result['created'], 'skipped' => $result['skipped'] ]
		);

		wp_safe_redirect( add_query_arg(
			[ 'page' => 'sb-employees', 'seeded' => '1', 'created' => $result['created'], 'skipped' => $result['skipped'] ],
			admin_url( 'admin.php' )
		) );
		exit;
	}

	/**
	 * Kunci transient error form karyawan per pengguna admin.
	 */
	private static function employee_form_error_key(): string {
		return 'sb_emp_form_error_' . get_current_user_id();
	}

	/**
	 * Query args halaman form karyawan untuk satu karyawan (0 = tambah).
	 *
	 * @return array<string,string|int>
	 */
	public static function employee_form_query_args( int $employee_id ): array {
		if ( $employee_id > 0 ) {
			return [ 'page' => 'sb-employees', 'action' => 'edit', 'id' => $employee_id ];
		}
		return [ 'page' => 'sb-employees', 'action' => 'new' ];
	}

	/**
	 * Error validasi simpan karyawan (0.17.51): simpan pesan + isian
	 * ke transient lalu redirect kembali ke halaman form di dalam
	 * wp-admin. Sebelumnya form digambar ulang langsung dari handler
	 * admin-post.php sehingga tampil polos tanpa kerangka wp-admin.
	 * Tidak pernah kembali (redirect + exit).
	 */
	private static function redirect_employee_form_error( int $employee_id, string $error, array $values ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::employee_form_error_key(),
				[ 'employee_id' => $employee_id, 'error' => $error, 'values' => $values ],
				120
			);
		}
		wp_safe_redirect( add_query_arg( self::employee_form_query_args( $employee_id ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Ambil (sekali pakai) error form karyawan dari transient, hanya
	 * bila cocok dengan karyawan yang sedang dibuka.
	 *
	 * @return array{error:string,values:array}|null
	 */
	public static function take_employee_form_error( int $employee_id ): ?array {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$stored = get_transient( self::employee_form_error_key() );
		if ( ! is_array( $stored ) || (int) ( $stored['employee_id'] ?? -1 ) !== $employee_id ) {
			return null;
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::employee_form_error_key() );
		}
		return [
			'error'  => (string) ( $stored['error'] ?? '' ),
			'values' => is_array( $stored['values'] ?? null ) ? $stored['values'] : [],
		];
	}

	public static function handle_save_employee(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_employee_save_action', 'sb_employee_save_nonce' );

		$repo = new EmployeeRepository();
		$id   = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;

		$data = [
			'name'        => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'position'    => isset( $_POST['position'] ) ? sanitize_text_field( wp_unslash( $_POST['position'] ) ) : '',
			'birth_place' => isset( $_POST['birth_place'] ) ? sanitize_text_field( wp_unslash( $_POST['birth_place'] ) ) : '',
			'birth_date'  => isset( $_POST['birth_date'] ) ? sanitize_text_field( wp_unslash( $_POST['birth_date'] ) ) : '',
			'gender'      => isset( $_POST['gender'] ) ? sanitize_text_field( wp_unslash( $_POST['gender'] ) ) : '',
			'religion'    => isset( $_POST['religion'] ) ? sanitize_text_field( wp_unslash( $_POST['religion'] ) ) : '',
			'address'     => isset( $_POST['address'] ) ? sanitize_textarea_field( wp_unslash( $_POST['address'] ) ) : '',
			'nik'         => isset( $_POST['nik'] ) ? sanitize_text_field( wp_unslash( $_POST['nik'] ) ) : '',
			'phone'       => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			// 0 = tidak ditautkan (repository menormalkannya jadi NULL).
			'user_id'     => isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0,
		];

		// Kolom kosong dari formulir berarti tidak diisi (NULL), bukan string kosong.
		if ( $data['birth_date'] === '' ) {
			$data['birth_date'] = null;
		}
		if ( $data['gender'] === '' ) {
			$data['gender'] = null;
		}
		if ( $data['nik'] === '' ) {
			$data['nik'] = null;
		}

		// Jabatan wajib dipilih dari master Jabatan (0.17.7) — nilai di
		// luar daftar (mis. kiriman POST langsung) ditolak di sini.
		$master_names = array_map(
			static fn( array $row ): string => (string) ( $row['name'] ?? '' ),
			( new PositionRepository() )->list()
		);

		if ( ! in_array( $data['position'], $master_names, true ) ) {
			self::redirect_employee_form_error( $id, 'Jabatan wajib dipilih dari daftar master Jabatan.', $data );
		}

		// 0.17.60: "Buat akun login sekalian" hanya untuk karyawan
		// baru dan hanya Owner/administrator (pemberian peran hanya
		// Owner) — dicek server-side, bukan hanya disembunyikan UI.
		$create_account = $id === 0 && ! empty( $_POST['create_account'] );
		$account_input  = [
			'create_account'   => $create_account ? '1' : '',
			'account_username' => isset( $_POST['account_username'] ) ? sanitize_text_field( wp_unslash( $_POST['account_username'] ) ) : '',
			'account_email'    => isset( $_POST['account_email'] ) ? sanitize_email( wp_unslash( $_POST['account_email'] ) ) : '',
			'account_password' => isset( $_POST['account_password'] ) ? (string) wp_unslash( $_POST['account_password'] ) : '',
			'account_roles'    => isset( $_POST['account_roles'] ) && is_array( $_POST['account_roles'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['account_roles'] ) )
				: [],
		];
		$form_values = array_merge( $data, $account_input ); unset( $form_values['account_password'] ); // sandi tidak pernah dipantulkan
		$new_account = null;

		if ( $create_account ) {
			$actor       = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
			$actor_roles = $actor ? (array) ( $actor->roles ?? [] ) : [];
			if ( ! EmployeeAccountProvisioning::can_provision( $actor_roles ) ) {
				self::redirect_employee_form_error( $id, 'Hanya Owner yang boleh membuatkan akun login dan memberi peran dari form karyawan.', $form_values );
			}
			if ( $data['user_id'] > 0 ) {
				self::redirect_employee_form_error( $id, 'Pilih salah satu: tautkan akun yang sudah ada, atau buat akun login baru — bukan keduanya.', $form_values );
			}
			// Validasi karyawan dulu (nama + NIK dobel) sebelum akun
			// dibuat, agar kegagalan simpan tidak meninggalkan akun
			// yatim. Repository tetap memvalidasi ulang saat create.
			if ( trim( $data['name'] ) === '' ) {
				self::redirect_employee_form_error( $id, 'Nama karyawan wajib diisi.', $form_values );
			}
			if ( $data['nik'] !== null && $repo->findByNik( $data['nik'] ) ) {
				self::redirect_employee_form_error( $id, 'NIK sudah terdaftar untuk karyawan lain.', $form_values );
			}
			$account_error = EmployeeAccountProvisioning::validate_new_account(
				$account_input['account_username'],
				$account_input['account_email'],
				$account_input['account_roles'],
				EmployeeAccountProvisioning::allowed_roles_for( $actor_roles, Roles::assignable_role_keys() ),
				function_exists( 'username_exists' ) && (bool) username_exists( EmployeeAccountProvisioning::normalize_username( $account_input['account_username'] ) ),
				function_exists( 'email_exists' ) && (bool) email_exists( $account_input['account_email'] ),
				$account_input['account_password']
			);
			if ( $account_error !== null ) {
				self::redirect_employee_form_error( $id, $account_error, $form_values );
			}
			$created_account = EmployeeAccountProvisioning::create_account(
				$account_input['account_username'],
				$account_input['account_email'],
				$data['name'],
				$account_input['account_roles'],
				$account_input['account_password']
			);
			if ( is_string( $created_account ) ) {
				self::redirect_employee_form_error( $id, $created_account, $form_values );
			}
			$new_account    = $created_account;
			$data['user_id'] = $new_account['user_id'];
		}

		try {
			if ( $id > 0 ) {
				$existing = $repo->find( $id );
				if ( ! $existing ) {
					wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
				}
				$repo->update( $id, $data );
				AuditLogger::log( 'update_employee', 'employee', (string) $existing['employee_code'], null, [ 'name' => $data['name'] ] );
			} else {
				$new_id  = $repo->create( $data );
				$created = $repo->find( $new_id );
				AuditLogger::log( 'create_employee', 'employee', (string) ( $created['employee_code'] ?? $new_id ), null, [ 'name' => $data['name'] ] );
				if ( $new_account !== null ) {
					// Audit tanpa kata sandi: cukup username + peran.
					AuditLogger::log( 'create_employee_account', 'employee', (string) ( $created['employee_code'] ?? $new_id ), null, [
						'username' => EmployeeAccountProvisioning::normalize_username( $account_input['account_username'] ),
						'roles'    => array_values( $account_input['account_roles'] ),
					] );
				}
			}
		} catch ( \InvalidArgumentException $e ) {
			if ( $new_account !== null ) {
				EmployeeAccountProvisioning::delete_account( $new_account['user_id'] );
			}
			self::redirect_employee_form_error( $id, $e->getMessage(), $form_values );
		}

		// Pemberitahuan sekali tampil di daftar karyawan: kata sandi
		// akun baru (hanya untuk Owner pembuatnya, lewat transient
		// per pengguna) dan/atau peringatan jabatan-peran.
		$held_roles = $new_account !== null
			? array_values( $account_input['account_roles'] )
			: self::held_roles_of( $data['user_id'] );
		$notice = [
			'username' => $new_account !== null ? EmployeeAccountProvisioning::normalize_username( $account_input['account_username'] ) : '',
			'password' => $new_account !== null ? $new_account['password'] : '',
			'warning'  => $data['user_id'] > 0
				? ( EmployeeAccountProvisioning::position_role_warning( $data['position'], $held_roles ) ?? '' )
				: '',
		];
		if ( ( $notice['password'] !== '' || $notice['warning'] !== '' ) && function_exists( 'set_transient' ) ) {
			set_transient( 'sb_emp_save_notice_' . get_current_user_id(), $notice, 300 );
		}

		wp_safe_redirect( add_query_arg( [ 'page' => 'sb-employees', 'saved' => '1' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Peran yang dipegang satu akun login, [] bila tidak ada.
	 *
	 * @return string[]
	 */
	private static function held_roles_of( int $user_id ): array {
		if ( $user_id <= 0 || ! function_exists( 'get_user_by' ) ) {
			return [];
		}
		$user = get_user_by( 'id', $user_id );
		return $user ? array_values( (array) ( $user->roles ?? [] ) ) : [];
	}

	/**
	 * Ambil (sekali pakai) pemberitahuan sesudah simpan karyawan
	 * milik pengguna yang sedang login.
	 *
	 * @return array{username:string,password:string,warning:string}|null
	 */
	public static function take_employee_save_notice(): ?array {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$stored = get_transient( 'sb_emp_save_notice_' . get_current_user_id() );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'sb_emp_save_notice_' . get_current_user_id() );
		}
		return [
			'username' => (string) ( $stored['username'] ?? '' ),
			'password' => (string) ( $stored['password'] ?? '' ),
			'warning'  => (string) ( $stored['warning'] ?? '' ),
		];
	}

	public static function handle_deactivate_employee(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_deactivate_employee_action', 'sb_deactivate_employee_nonce' );

		$id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		if ( $id <= 0 ) {
			wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		$repo     = new EmployeeRepository();
		$employee = $repo->find( $id );
		if ( ! $employee ) {
			wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		$repo->deactivate( $id );
		AuditLogger::log( 'deactivate_employee', 'employee', (string) $employee['employee_code'], [ 'is_active' => 1 ], [ 'is_active' => 0 ] );

		wp_safe_redirect( add_query_arg( [ 'page' => 'sb-employees', 'deactivated' => '1' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_reset_employee_device(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_reset_employee_device_action', 'sb_reset_employee_device_nonce' );

		$id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		if ( $id <= 0 ) {
			wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		$repo     = new EmployeeRepository();
		$employee = $repo->find( $id );
		if ( ! $employee ) {
			wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		( new ScanService() )->resetDevice( $id );
		AuditLogger::log( 'reset_employee_device', 'employee', (string) $employee['employee_code'] );

		wp_safe_redirect( add_query_arg( [ 'page' => 'sb-employees', 'devicereset' => '1' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_upload_employee_document(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_upload_employee_document_action', 'sb_upload_employee_document_nonce' );

		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;
		$repo        = new EmployeeRepository();
		$employee    = $repo->find( $employee_id );
		if ( ! $employee ) {
			wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		$doc_type = isset( $_POST['doc_type'] ) ? sanitize_text_field( wp_unslash( $_POST['doc_type'] ) ) : '';
		$label    = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		if ( $label === '' ) {
			$label = $doc_type;
		}

		try {
			$moved = self::handle_employee_document_upload();
			( new EmployeeDocumentRepository() )->create( $employee_id, [
				'doc_type'    => $doc_type,
				'label'       => $label,
				'file_path'   => $moved['file_path'],
				'file_size'   => $moved['file_size'],
				'mime_type'   => $moved['mime_type'],
				'uploaded_by' => get_current_user_id(),
			] );
			AuditLogger::log( 'upload_employee_document', 'employee_document', (string) $employee['employee_code'], null, [ 'doc_type' => $doc_type, 'label' => $label ] );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			wp_safe_redirect( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => $employee_id, 'tab' => 'dokumen', 'docerror' => rawurlencode( $e->getMessage() ) ], admin_url( 'admin.php' ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => $employee_id, 'tab' => 'dokumen', 'uploaded' => '1' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_delete_employee_document(): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_delete_employee_document_action', 'sb_delete_employee_document_nonce' );

		$document_id = isset( $_POST['document_id'] ) ? (int) $_POST['document_id'] : 0;
		$employee_id = isset( $_POST['employee_id'] ) ? (int) $_POST['employee_id'] : 0;

		$deleted = ( new EmployeeDocumentRepository() )->delete( $document_id );
		if ( ! $deleted ) {
			wp_die( esc_html__( 'Dokumen tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		// Hapus berkas fisiknya; kegagalan di sini tidak membatalkan
		// penghapusan catatan (yang sudah tercatat di riwayat).
		$uploads = wp_upload_dir();
		$path    = rtrim( (string) $uploads['basedir'], '/' ) . '/' . ltrim( (string) $deleted['file_path'], '/' );
		$real    = realpath( $path );
		$base    = realpath( rtrim( (string) $uploads['basedir'], '/' ) );
		if ( $real !== false && $base !== false && strpos( $real, $base ) === 0 && is_file( $real ) ) {
			unlink( $real );
		}

		$employee = ( new EmployeeRepository() )->find( $employee_id );
		AuditLogger::log( 'delete_employee_document', 'employee_document', $employee ? (string) $employee['employee_code'] : null, [ 'label' => (string) $deleted['label'] ], null );

		wp_safe_redirect( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => $employee_id, 'tab' => 'dokumen', 'deleted' => '1' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_download_employee_document(): void {
		if ( ! current_user_can( Capabilities::VIEW_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		check_admin_referer( 'sb_download_employee_document_action', 'sb_download_employee_document_nonce' );

		$document_id = isset( $_GET['document_id'] ) ? (int) $_GET['document_id'] : 0;
		$doc         = ( new EmployeeDocumentRepository() )->find( $document_id );
		if ( ! $doc ) {
			wp_die( esc_html__( 'Dokumen tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		$uploads  = wp_upload_dir();
		$relative = ltrim( (string) $doc['file_path'], '/' );
		$real     = str_starts_with( $relative, 'sb-employee-docs/' )
			? ProtectedUpload::resolve_inside( (string) $uploads['basedir'], $relative )
			: null;
		if ( $real === null ) {
			wp_die( esc_html__( 'Berkas dokumen tidak ditemukan.', 'sagara-baja-suite' ) );
		}

		nocache_headers();
		header( 'Content-Type: ' . (string) $doc['mime_type'] );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( basename( (string) $doc['file_path'] ) ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $real ) );
		readfile( $real );
		exit;
	}

	/**
	 * Unggah dokumen karyawan ke subdirektori uploads/sb-employee-docs.
	 * Pola sama seperti lampiran izin (AttendanceAdmin): wp_handle_upload
	 * + filter upload_dir sementara + validasi tipe dan ukuran (maks 5 MB).
	 *
	 * @return array{file_path:string, file_size:int, mime_type:string}
	 */
	private static function handle_employee_document_upload(): array {
		if ( empty( $_FILES['document_file'] ) || ! is_array( $_FILES['document_file'] ) ) {
			throw new \InvalidArgumentException( 'Pilih berkas dokumen yang akan diunggah.' );
		}
		$file = $_FILES['document_file'];
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) {
			throw new \InvalidArgumentException( 'Pilih berkas dokumen yang akan diunggah.' );
		}
		if ( (int) $file['error'] !== UPLOAD_ERR_OK ) {
			throw new \RuntimeException( 'Gagal mengunggah dokumen.' );
		}
		if ( (int) $file['size'] > EmployeeDocumentRepository::MAX_SIZE ) {
			throw new \InvalidArgumentException( 'Dokumen maksimal 5 MB.' );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png', 'pdf' ], true ) ) {
			throw new \InvalidArgumentException( 'Dokumen harus berupa file pdf, jpg, jpeg, atau png.' );
		}
		// SEDANG Tema 2 (0.17.30): nama berkas acak, bukan nama asli
		// (KTP/KK tidak bisa ditebak URL-nya).
		$file['name'] = ProtectedUpload::random_file_name( $ext );
		add_filter( 'upload_dir', [ self::class, 'employee_document_upload_dir' ] );
		$moved = wp_handle_upload( $file, [
			'test_form' => false,
			'mimes'     => [ 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ],
		] );
		remove_filter( 'upload_dir', [ self::class, 'employee_document_upload_dir' ] );
		if ( ! empty( $moved['error'] ) ) {
			throw new \RuntimeException( (string) $moved['error'] );
		}
		self::ensure_employee_docs_protection();
		$uploads = wp_upload_dir();
		$base    = rtrim( (string) $uploads['basedir'], '/' ) . '/';
		return [
			'file_path' => ltrim( str_replace( $base, '', (string) $moved['file'] ), '/' ),
			'file_size' => (int) $file['size'],
			'mime_type' => (string) ( $moved['type'] ?? '' ),
		];
	}

	public static function employee_document_upload_dir( array $dirs ): array {
		$dirs['subdir'] = '/sb-employee-docs';
		$dirs['path']   = $dirs['basedir'] . '/sb-employee-docs';
		$dirs['url']    = $dirs['baseurl'] . '/sb-employee-docs';
		return $dirs;
	}

	/**
	 * Dokumen karyawan (KTP/KK/NPWP) sensitif: nama berkas acak
	 * (0.17.30) + folder dilindungi index.php/.htaccess/web.config.
	 * Unduhan tetap lewat handler capability + nonce. Di Nginx
	 * .htaccess tidak dibaca — nama acak + handler adalah
	 * pertahanan sisi plugin (lihat ProtectedUpload).
	 */
	private static function ensure_employee_docs_protection(): void {
		$uploads = wp_upload_dir();
		ProtectedUpload::protect_directory( rtrim( (string) $uploads['basedir'], '/' ) . '/sb-employee-docs' );
	}

	private static function render_employee_detail( array $employee ): void {
		if ( ! current_user_can( Capabilities::VIEW_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'data';
		if ( ! in_array( $tab, [ 'data', 'dokumen', 'riwayat' ], true ) ) {
			$tab = 'data';
		}
		$employee_id = (int) $employee['id'];
		$can_manage  = current_user_can( Capabilities::MANAGE_EMPLOYEES );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $employee['name'] ); ?> <span style="color:#666; font-size:16px;">(<?php echo esc_html( $employee['employee_code'] ); ?>)</span></h1>
			<p><a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees' ], admin_url( 'admin.php' ) ) ); ?>">&larr; <?php esc_html_e( 'Kembali ke daftar karyawan', 'sagara-baja-suite' ); ?></a></p>

			<h2 class="nav-tab-wrapper">
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => $employee_id, 'tab' => 'data' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab<?php echo $tab === 'data' ? ' nav-tab-active' : ''; ?>"><?php esc_html_e( 'Data', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => $employee_id, 'tab' => 'dokumen' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab<?php echo $tab === 'dokumen' ? ' nav-tab-active' : ''; ?>"><?php esc_html_e( 'Dokumen', 'sagara-baja-suite' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => $employee_id, 'tab' => 'riwayat' ], admin_url( 'admin.php' ) ) ); ?>" class="nav-tab<?php echo $tab === 'riwayat' ? ' nav-tab-active' : ''; ?>"><?php esc_html_e( 'Riwayat', 'sagara-baja-suite' ); ?></a>
			</h2>

			<?php if ( $tab === 'data' ) : ?>
				<?php self::render_employee_detail_data( $employee, $can_manage ); ?>
			<?php elseif ( $tab === 'dokumen' ) : ?>
				<?php self::render_employee_detail_documents( $employee, $can_manage ); ?>
			<?php else : ?>
				<?php self::render_employee_detail_history( $employee ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_employee_detail_data( array $employee, bool $can_manage ): void {
		$nik = (string) ( $employee['nik'] ?? '' );
		?>
		<table class="form-table">
			<tr><th scope="row"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['employee_code'] ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['name'] ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Jabatan', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['position'] ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Tempat Lahir', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['birth_place'] ?? '-' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Tanggal Lahir', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['birth_date'] ?? '-' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Jenis Kelamin', 'sagara-baja-suite' ); ?></th><td><?php echo ( $employee['gender'] ?? '' ) === 'L' ? esc_html__( 'Laki-laki', 'sagara-baja-suite' ) : ( ( $employee['gender'] ?? '' ) === 'P' ? esc_html__( 'Perempuan', 'sagara-baja-suite' ) : '-' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Agama', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['religion'] ?? '-' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Alamat', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['address'] ?? '-' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'NIK', 'sagara-baja-suite' ); ?></th><td><?php echo $nik !== '' ? esc_html( str_repeat( '*', 12 ) . substr( $nik, -4 ) ) : '-'; ?> <span style="color:#666;">(<?php esc_html_e( 'NIK lengkap hanya terlihat di form Ubah', 'sagara-baja-suite' ); ?>)</span></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'No. Telepon', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( $employee['phone'] ?? '-' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Akun Login', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( self::linked_account_label( $employee ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Gaji Pokok', 'sagara-baja-suite' ); ?></th><td><?php echo esc_html( 'Rp' . number_format( (int) ( $employee['base_salary'] ?? 0 ), 0, ',', '.' ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th><td><?php echo (int) ( $employee['is_active'] ?? 1 ) === 1 ? esc_html__( 'Aktif', 'sagara-baja-suite' ) : esc_html__( 'Nonaktif', 'sagara-baja-suite' ); ?></td></tr>
		</table>
		<?php if ( $can_manage && (int) ( $employee['user_id'] ?? 0 ) <= 0 ) : ?>
			<div class="notice notice-warning inline" style="margin:12px 0;"><p><strong><?php esc_html_e( 'Akun login belum ditautkan.', 'sagara-baja-suite' ); ?></strong> <?php esc_html_e( 'Karyawan ini belum bisa scan absensi. Tautkan akunnya lewat tombol "Ubah Data" di bawah (kolom Akun Login).', 'sagara-baja-suite' ); ?></p></div>
		<?php endif; ?>
		<?php echo ScanFrontend::render_qr_card( $employee, $can_manage ); // 0.18.7 QR pribadi tiap karyawan, di-scan kasir. ?>
		<?php if ( $can_manage ) : ?>
			<p><a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'edit', 'id' => (int) $employee['id'] ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Ubah Data', 'sagara-baja-suite' ); ?></a></p>
		<?php endif; ?>
		<?php
	}

	private static function render_employee_detail_documents( array $employee, bool $can_manage ): void {
		$employee_id = (int) $employee['id'];
		$documents   = ( new EmployeeDocumentRepository() )->listByEmployee( $employee_id );
		?>
		<?php if ( isset( $_GET['uploaded'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Dokumen berhasil diunggah.', 'sagara-baja-suite' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['deleted'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Dokumen berhasil dihapus.', 'sagara-baja-suite' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['docerror'] ) ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['docerror'] ) ) ); ?></p></div>
		<?php endif; ?>

		<?php if ( $can_manage ) : ?>
			<h2><?php esc_html_e( 'Unggah Dokumen', 'sagara-baja-suite' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="sb_upload_employee_document">
				<input type="hidden" name="employee_id" value="<?php echo esc_attr( $employee_id ); ?>">
				<?php wp_nonce_field( 'sb_upload_employee_document_action', 'sb_upload_employee_document_nonce' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="sb-doc-type"><?php esc_html_e( 'Jenis Dokumen', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-doc-type" name="doc_type" required>
								<?php foreach ( EmployeeDocumentRepository::DOC_TYPES as $type ) : ?>
									<option value="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $type ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-doc-label"><?php esc_html_e( 'Judul', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-doc-label" name="label" class="regular-text" placeholder="<?php esc_attr_e( 'Kosongkan untuk memakai jenis dokumen', 'sagara-baja-suite' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-doc-file"><?php esc_html_e( 'Berkas (pdf/jpg/png, maks 5 MB)', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="file" id="sb-doc-file" name="document_file" accept=".pdf,.jpg,.jpeg,.png" required></td>
					</tr>
				</table>
				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Unggah', 'sagara-baja-suite' ); ?></button></p>
			</form>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Daftar Dokumen', 'sagara-baja-suite' ); ?></h2>
		<table class="wp-list-table widefat fixed striped table-view-list">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Judul', 'sagara-baja-suite' ); ?></th>
					<th style="width:130px;"><?php esc_html_e( 'Jenis', 'sagara-baja-suite' ); ?></th>
					<th style="width:100px;"><?php esc_html_e( 'Ukuran', 'sagara-baja-suite' ); ?></th>
					<th style="width:150px;"><?php esc_html_e( 'Diunggah', 'sagara-baja-suite' ); ?></th>
					<th style="width:150px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $documents ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'Belum ada dokumen untuk karyawan ini.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $documents as $doc ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $doc['label'] ); ?></strong></td>
							<td><?php echo esc_html( $doc['doc_type'] ); ?></td>
							<td><?php echo esc_html( size_format( (int) $doc['file_size'] ) ); ?></td>
							<td><?php echo esc_html( $doc['created_at'] ); ?></td>
							<td>
								<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'action' => 'sb_download_employee_document', 'document_id' => (int) $doc['id'] ], admin_url( 'admin-post.php' ) ), 'sb_download_employee_document_action', 'sb_download_employee_document_nonce' ) ); ?>"><?php esc_html_e( 'Unduh', 'sagara-baja-suite' ); ?></a>
								<?php if ( $can_manage ) : ?>
									|
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<input type="hidden" name="action" value="sb_delete_employee_document">
										<input type="hidden" name="document_id" value="<?php echo esc_attr( (int) $doc['id'] ); ?>">
										<input type="hidden" name="employee_id" value="<?php echo esc_attr( $employee_id ); ?>">
										<?php wp_nonce_field( 'sb_delete_employee_document_action', 'sb_delete_employee_document_nonce' ); ?>
										<button type="submit" class="button-link" data-sb-confirm="<?php echo esc_attr( __( 'Hapus dokumen ini beserta berkasnya?', 'sagara-baja-suite' ) ); ?>"><?php esc_html_e( 'Hapus', 'sagara-baja-suite' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	private static function render_employee_detail_history( array $employee ): void {
		$rows = ( new EmployeeHistoryRepository() )->listByEmployee( (int) $employee['id'] );
		?>
		<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
			<thead>
				<tr>
					<th style="width:160px;"><?php esc_html_e( 'Waktu', 'sagara-baja-suite' ); ?></th>
					<th style="width:170px;"><?php esc_html_e( 'Peristiwa', 'sagara-baja-suite' ); ?></th>
					<th><?php esc_html_e( 'Perubahan', 'sagara-baja-suite' ); ?></th>
					<th style="width:140px;"><?php esc_html_e( 'Oleh', 'sagara-baja-suite' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'Belum ada riwayat untuk karyawan ini.', 'sagara-baja-suite' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$by  = (int) ( $row['changed_by'] ?? 0 );
						$who = '-';
						if ( $by > 0 ) {
							$user = function_exists( 'get_userdata' ) ? get_userdata( $by ) : null;
							$who  = $user ? (string) $user->display_name : ( 'Pengguna #' . $by );
						}
						$change = '-';
						if ( $row['old_value'] !== null && $row['new_value'] !== null ) {
							$change = (string) $row['old_value'] . ' → ' . (string) $row['new_value'];
						} elseif ( $row['new_value'] !== null ) {
							$change = (string) $row['new_value'];
						} elseif ( $row['old_value'] !== null ) {
							$change = (string) $row['old_value'];
						}
						?>
						<tr>
							<td><?php echo esc_html( $row['created_at'] ); ?></td>
							<td><?php echo esc_html( EmployeeHistoryRepository::eventLabel( (string) $row['event'] ) ); ?></td>
							<td><?php echo esc_html( $change ); ?><?php echo ! empty( $row['note'] ) ? ' <span style="color:#666;">(' . esc_html( $row['note'] ) . ')</span>' : ''; ?></td>
							<td><?php echo esc_html( $who ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Halaman bagan struktur organisasi di wp-admin (0.17.4, Fase D) —
	 * bagian yang sama dengan tab "Struktur Organisasi" di /karyawan/.
	 */
	public static function render_orgchart_page(): void {
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Struktur Organisasi', 'sagara-baja-suite' ); ?></h1>
			<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees' ], admin_url( 'admin.php' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Kembali ke Daftar Karyawan', 'sagara-baja-suite' ); ?></a>
			<div class="sb-app" style="margin-top:16px;">
				<p style="color:#64748b;margin:0 0 16px;">Ramdan sebagai Owner sekaligus Admin Sagara Baja di puncak bagan; karyawan di bawahnya dikelompokkan per jabatan.</p>
				<?php echo OrgChart::render( OrgChart::load() ); ?>
			</div>
		</div>
		<?php
	}

	public static function render_employees_page(): void {
		if ( ! current_user_can( Capabilities::VIEW_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
		}

		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';
		if ( $action === 'orgchart' ) {
			self::render_orgchart_page();
			return;
		}
		if ( $action === 'view' ) {
			$repo     = new EmployeeRepository();
			$employee = $repo->find( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 );
			if ( ! $employee ) {
				wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
			}
			self::render_employee_detail( $employee );
			return;
		}
		if ( $action === 'new' || $action === 'edit' ) {
			$employee = null;
			if ( $action === 'edit' ) {
				$repo     = new EmployeeRepository();
				$employee = $repo->find( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 );
				if ( ! $employee ) {
					wp_die( esc_html__( 'Karyawan tidak ditemukan.', 'sagara-baja-suite' ) );
				}
			}
			$form_error = self::take_employee_form_error( $employee ? (int) $employee['id'] : 0 );
			self::render_employee_form(
				$employee,
				$form_error['error'] ?? '',
				$form_error['values'] ?? []
			);
			return;
		}

		$repo   = new EmployeeRepository();
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$employees = $repo->list( $search );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Karyawan', 'sagara-baja-suite' ); ?></h1>
			<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'orgchart' ], admin_url( 'admin.php' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Struktur Organisasi', 'sagara-baja-suite' ); ?></a>

			<?php if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) : ?>
				<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'new' ], admin_url( 'admin.php' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Tambah Karyawan', 'sagara-baja-suite' ); ?></a>
			<?php endif; ?>

			<?php if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) && empty( $employees ) && $search === '' ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block; margin-left:15px;">
					<input type="hidden" name="action" value="sb_seed_employees">
					<?php wp_nonce_field( 'sb_seed_employees_action', 'sb_seed_employees_nonce' ); ?>
					<button type="submit" class="button button-primary">
						<?php esc_html_e( 'Muat Data Contoh', 'sagara-baja-suite' ); ?>
					</button>
				</form>
			<?php endif; ?>

			<?php if ( isset( $_GET['seeded'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( __( 'Data karyawan berhasil dimuat: %d baru, %d sudah ada.', 'sagara-baja-suite' ), (int) ( $_GET['created'] ?? 0 ), (int) ( $_GET['skipped'] ?? 0 ) ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['error'] ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Data karyawan berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
				<?php $save_notice = self::take_employee_save_notice(); ?>
				<?php if ( $save_notice !== null && $save_notice['password'] !== '' ) : ?>
					<div class="notice notice-success"><p>
						<?php echo esc_html( sprintf( __( 'Akun login baru dibuat dan langsung tertaut ke karyawan ini. Username: %s — Kata sandi awal: %s', 'sagara-baja-suite' ), $save_notice['username'], $save_notice['password'] ) ); ?><br>
						<strong><?php esc_html_e( 'Catat kata sandi ini sekarang dan serahkan ke karyawan — kata sandi hanya ditampilkan sekali ini dan tidak dikirim lewat email. Minta karyawan menggantinya sesudah login pertama.', 'sagara-baja-suite' ); ?></strong>
					</p></div>
				<?php endif; ?>
				<?php if ( $save_notice !== null && $save_notice['warning'] !== '' ) : ?>
					<div class="notice notice-warning is-dismissible"><p><?php echo esc_html( $save_notice['warning'] ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( isset( $_GET['deactivated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Karyawan berhasil dinonaktifkan.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['devicereset'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Ikatan perangkat karyawan berhasil dilepas. Scan berikutnya dari HP baru akan mengikat perangkat baru.', 'sagara-baja-suite' ); ?></p></div>
			<?php endif; ?>

			<form method="get" style="margin-top: 15px;">
				<input type="hidden" name="page" value="sb-employees">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Cari kode atau nama...', 'sagara-baja-suite' ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Cari', 'sagara-baja-suite' ); ?></button>
			</form>

			<table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
				<thead>
					<tr>
						<th style="width: 100px;"><?php esc_html_e( 'Kode', 'sagara-baja-suite' ); ?></th>
						<th><?php esc_html_e( 'Nama', 'sagara-baja-suite' ); ?></th>
						<th style="width: 160px;"><?php esc_html_e( 'Jabatan', 'sagara-baja-suite' ); ?></th>
						<th style="width: 150px;"><?php esc_html_e( 'Telepon', 'sagara-baja-suite' ); ?></th>
						<th style="width: 170px;"><?php esc_html_e( 'Akun Login', 'sagara-baja-suite' ); ?></th>
						<th style="width: 80px;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
						<th style="width: 170px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $employees ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'Belum ada karyawan terdaftar. Silakan klik tombol "Muat Data Contoh" di atas.', 'sagara-baja-suite' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $employees as $emp ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $emp['employee_code'] ); ?></strong></td>
								<td><?php echo esc_html( $emp['name'] ); ?></td>
								<td><?php echo esc_html( $emp['position'] ); ?></td>
								<td><?php echo esc_html( $emp['phone'] ?? '-' ); ?></td>
								<td>
									<?php if ( (int) ( $emp['user_id'] ?? 0 ) > 0 ) : ?>
										<?php echo esc_html( self::linked_account_label( $emp ) ); ?>
									<?php elseif ( EmployeeAccountProvisioning::needs_unlinked_badge( $emp ) ) : ?>
										<span style="color:#b91c1c;font-weight:600;"><?php esc_html_e( 'Belum tertaut akun', 'sagara-baja-suite' ); ?></span><br>
										<span style="color:#64748b;font-size:12px;"><?php esc_html_e( 'tidak bisa scan absensi', 'sagara-baja-suite' ); ?></span>
									<?php else : ?>
										<span style="color:#64748b;">—</span>
									<?php endif; ?>
								</td>
								<td><?php echo (int) ( $emp['is_active'] ?? 1 ) === 1 ? esc_html__( 'Aktif', 'sagara-baja-suite' ) : esc_html__( 'Nonaktif', 'sagara-baja-suite' ); ?></td>
								<td>
									<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'view', 'id' => (int) $emp['id'] ], admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Lihat', 'sagara-baja-suite' ); ?></a>
									<?php if ( current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) : ?>
										|
										<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees', 'action' => 'edit', 'id' => (int) $emp['id'] ], admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Ubah', 'sagara-baja-suite' ); ?></a>
										|
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
											<input type="hidden" name="action" value="sb_deactivate_employee">
											<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
											<?php wp_nonce_field( 'sb_deactivate_employee_action', 'sb_deactivate_employee_nonce' ); ?>
											<button type="submit" class="button-link" data-sb-confirm="<?php echo esc_attr( __( 'Nonaktifkan karyawan ini?', 'sagara-baja-suite' ) ); ?>"><?php esc_html_e( 'Nonaktifkan', 'sagara-baja-suite' ); ?></button>
										</form>
										<?php if ( ( new ScanService() )->hasDevice( (int) $emp['id'] ) ) : ?>
											|
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
												<input type="hidden" name="action" value="sb_reset_employee_device">
												<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $emp['id'] ); ?>">
												<?php wp_nonce_field( 'sb_reset_employee_device_action', 'sb_reset_employee_device_nonce' ); ?>
												<button type="submit" class="button-link" data-sb-confirm="<?php echo esc_attr( __( 'Lepas ikatan perangkat karyawan ini? Scan berikutnya dari HP baru akan mengikat perangkat baru.', 'sagara-baja-suite' ) ); ?>"><?php esc_html_e( 'Reset Perangkat', 'sagara-baja-suite' ); ?></button>
											</form>
										<?php endif; ?>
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
	 * Akun login yang boleh ditautkan ke karyawan (0.17.51): semua
	 * pemegang peran Sagara (Roles::linkable_role_keys), kecuali akun
	 * yang sudah tertaut ke karyawan lain. Akun yang sedang tertaut
	 * ke karyawan ini ($linked_id) selalu ikut agar pilihan saat ini
	 * tidak hilang dari dropdown.
	 *
	 * @return array<int,object> Daftar objek pengguna (ID, display_name, user_login, roles).
	 */
	public static function employee_login_users( int $linked_id = 0 ): array {
		if ( ! function_exists( 'get_users' ) ) {
			return [];
		}

		$by_id = [];
		foreach ( Roles::linkable_role_keys() as $role_key ) {
			$users = get_users( [ 'role' => $role_key, 'orderby' => 'display_name', 'order' => 'ASC' ] );
			foreach ( is_array( $users ) ? $users : [] as $u ) {
				if ( (int) $u->ID > 0 ) {
					$by_id[ (int) $u->ID ] = $u;
				}
			}
		}

		$linked_elsewhere = array_diff( ( new EmployeeRepository() )->linkedUserIds(), [ $linked_id ] );
		foreach ( $linked_elsewhere as $taken_id ) {
			unset( $by_id[ (int) $taken_id ] );
		}

		if ( $linked_id > 0 && ! isset( $by_id[ $linked_id ] ) && function_exists( 'get_user_by' ) ) {
			$linked = get_user_by( 'id', $linked_id );
			if ( $linked ) {
				$by_id[ $linked_id ] = $linked;
			}
		}

		$users = array_values( $by_id );
		usort( $users, static fn( $a, $b ): int => strcasecmp( (string) $a->display_name, (string) $b->display_name ) );
		return $users;
	}

	/**
	 * Label opsi dropdown Akun Login: "Nama - Peran, Peran" (tanpa
	 * username/tanda kurung, keputusan user 19 Des 2026). Peran di
	 * luar definisi Sagara (mis. administrator) tidak ditampilkan;
	 * urutan peran mengikuti definisi Roles agar stabil.
	 */
	public static function login_user_option_label( object $user ): string {
		$held = (array) ( $user->roles ?? [] );
		$role_labels = [];
		foreach ( Roles::get_role_definitions() as $role_key => $definition ) {
			if ( in_array( $role_key, $held, true ) ) {
				$role_labels[] = (string) $definition['label'];
			}
		}
		if ( $role_labels === [] ) {
			return (string) $user->display_name;
		}
		return $user->display_name . ' - ' . implode( ', ', $role_labels );
	}

	/**
	 * Label akun login yang tertaut ke satu karyawan untuk tab Data.
	 */
	private static function linked_account_label( array $employee ): string {
		$user_id = (int) ( $employee['user_id'] ?? 0 );
		if ( $user_id <= 0 ) {
			return __( 'Belum ditautkan', 'sagara-baja-suite' );
		}
		if ( function_exists( 'get_user_by' ) ) {
			$user = get_user_by( 'id', $user_id );
			if ( $user ) {
				return $user->display_name . ' (' . $user->user_login . ')';
			}
		}
		return __( 'Akun tidak ditemukan', 'sagara-baja-suite' ) . ' (#' . $user_id . ')';
	}

	/**
	 * @param array|null $employee Baris karyawan untuk mode ubah, null untuk tambah.
	 * @param string $error Pesan error validasi untuk ditampilkan.
	 * @param array $values Nilai isian yang sudah disubmit (dipakai saat validasi gagal).
	 */
	private static function render_employee_form( ?array $employee, string $error = '', array $values = [] ): void {
		if ( ! current_user_can( Capabilities::MANAGE_EMPLOYEES ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
		}

		$val = function ( string $key ) use ( $employee, $values ): string {
			if ( array_key_exists( $key, $values ) ) {
				return (string) $values[ $key ];
			}
			return (string) ( $employee[ $key ] ?? '' );
		};

		$is_edit = $employee !== null;
		$linked_id   = (int) $val( 'user_id' );
		$login_users = self::employee_login_users( $linked_id );

		// Jabatan dari master (0.17.7) — bukan teks bebas lagi. Bila
		// posisi karyawan saat ini tidak ada di master (data lama),
		// tampilkan sebagai opsi terpilih tambahan agar nilainya
		// tidak hilang saat form dibuka.
		$positions        = ( new PositionRepository() )->list();
		$current_position = $val( 'position' );
		$position_in_master = false;

		foreach ( $positions as $position_row ) {
			if ( (string) ( $position_row['name'] ?? '' ) === $current_position ) {
				$position_in_master = true;
				break;
			}
		}
		?>
		<div class="wrap">
			<h1><?php echo $is_edit ? esc_html__( 'Ubah Karyawan', 'sagara-baja-suite' ) : esc_html__( 'Tambah Karyawan', 'sagara-baja-suite' ); ?></h1>

			<?php if ( $error !== '' ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<?php if ( $is_edit ) : ?>
				<p><strong><?php esc_html_e( 'Kode:', 'sagara-baja-suite' ); ?></strong> <?php echo esc_html( $employee['employee_code'] ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sb_save_employee">
				<?php wp_nonce_field( 'sb_employee_save_action', 'sb_employee_save_nonce' ); ?>
				<?php if ( $is_edit ) : ?>
					<input type="hidden" name="employee_id" value="<?php echo esc_attr( (int) $employee['id'] ); ?>">
				<?php endif; ?>

				<table class="form-table">
					<tr>
						<th scope="row"><label for="sb-emp-name"><?php esc_html_e( 'Nama Lengkap', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-emp-name" name="name" value="<?php echo esc_attr( $val( 'name' ) ); ?>" class="regular-text" required></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-position"><?php esc_html_e( 'Jabatan', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-emp-position" name="position" required>
								<option value=""><?php esc_html_e( '— Pilih Jabatan —', 'sagara-baja-suite' ); ?></option>
								<?php foreach ( $positions as $position_row ) : ?>
									<option value="<?php echo esc_attr( (string) $position_row['name'] ); ?>" <?php selected( $current_position, (string) $position_row['name'] ); ?>><?php echo esc_html( (string) $position_row['name'] ); ?></option>
								<?php endforeach; ?>
								<?php if ( $current_position !== '' && ! $position_in_master ) : ?>
									<option value="<?php echo esc_attr( $current_position ); ?>" selected><?php echo esc_html( $current_position ); ?> (<?php esc_html_e( 'tidak ada di master', 'sagara-baja-suite' ); ?>)</option>
								<?php endif; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-birth-place"><?php esc_html_e( 'Tempat Lahir', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-emp-birth-place" name="birth_place" value="<?php echo esc_attr( $val( 'birth_place' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-birth-date"><?php esc_html_e( 'Tanggal Lahir', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="date" id="sb-emp-birth-date" name="birth_date" value="<?php echo esc_attr( $val( 'birth_date' ) ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-gender"><?php esc_html_e( 'Jenis Kelamin', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-emp-gender" name="gender">
								<option value=""><?php esc_html_e( '— Pilih —', 'sagara-baja-suite' ); ?></option>
								<option value="L" <?php selected( $val( 'gender' ), 'L' ); ?>><?php esc_html_e( 'Laki-laki', 'sagara-baja-suite' ); ?></option>
								<option value="P" <?php selected( $val( 'gender' ), 'P' ); ?>><?php esc_html_e( 'Perempuan', 'sagara-baja-suite' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-religion"><?php esc_html_e( 'Agama', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-emp-religion" name="religion" value="<?php echo esc_attr( $val( 'religion' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-address"><?php esc_html_e( 'Alamat', 'sagara-baja-suite' ); ?></label></th>
						<td><textarea id="sb-emp-address" name="address" rows="3" class="large-text"><?php echo esc_textarea( $val( 'address' ) ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-nik"><?php esc_html_e( 'NIK', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-emp-nik" name="nik" value="<?php echo esc_attr( $val( 'nik' ) ); ?>" class="regular-text" maxlength="16" inputmode="numeric"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-phone"><?php esc_html_e( 'No. Telepon', 'sagara-baja-suite' ); ?></label></th>
						<td><input type="text" id="sb-emp-phone" name="phone" value="<?php echo esc_attr( $val( 'phone' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="sb-emp-user"><?php esc_html_e( 'Akun Login (WordPress)', 'sagara-baja-suite' ); ?></label></th>
						<td>
							<select id="sb-emp-user" name="user_id">
								<option value="0"><?php esc_html_e( '— Tidak ditautkan —', 'sagara-baja-suite' ); ?></option>
								<?php foreach ( $login_users as $u ) : ?>
									<option value="<?php echo esc_attr( (int) $u->ID ); ?>" <?php selected( $linked_id, (int) $u->ID ); ?>><?php echo esc_html( self::login_user_option_label( $u ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Akun ini dipakai karyawan untuk scan absensi dari HP di halaman /scan-absensi/. Satu akun hanya untuk satu karyawan.', 'sagara-baja-suite' ); ?></p>
						</td>
					</tr>
					<?php
					// 0.17.60: jalan pintas buat akun sekalian, hanya
					// karyawan baru + Owner/administrator. Server
					// memeriksa ulang; ini hanya tampilan.
					$actor        = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
					$can_create   = ! $is_edit && EmployeeAccountProvisioning::can_provision( $actor ? (array) ( $actor->roles ?? [] ) : [] );
					$create_checked = $val( 'create_account' ) === '1';
					$checked_roles  = isset( $values['account_roles'] ) && is_array( $values['account_roles'] ) ? $values['account_roles'] : [];
					?>
					<?php if ( $can_create ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Akun Login Baru', 'sagara-baja-suite' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="sb-emp-create-account" name="create_account" value="1" <?php checked( $create_checked ); ?>>
								<strong><?php esc_html_e( 'Buat akun login sekalian', 'sagara-baja-suite' ); ?></strong>
							</label>
							<p class="description"><?php esc_html_e( 'Untuk karyawan yang belum punya akun: akun dibuatkan sistem, langsung tertaut ke karyawan ini, dan kata sandi awalnya ditampilkan sekali sesudah simpan untuk Anda serahkan. Kosongkan pilihan Akun Login di atas bila memakai opsi ini.', 'sagara-baja-suite' ); ?></p>
							<div id="sb-emp-account-fields" style="margin-top:10px;<?php echo $create_checked ? '' : 'display:none;'; ?>">
								<p>
									<label for="sb-emp-account-username"><?php esc_html_e( 'Username', 'sagara-baja-suite' ); ?></label><br>
									<input type="text" id="sb-emp-account-username" name="account_username" value="<?php echo esc_attr( $val( 'account_username' ) ); ?>" class="regular-text" autocomplete="off">
								</p>
								<p>
									<label for="sb-emp-account-email"><?php esc_html_e( 'Email', 'sagara-baja-suite' ); ?></label><br>
									<input type="email" id="sb-emp-account-email" name="account_email" value="<?php echo esc_attr( $val( 'account_email' ) ); ?>" class="regular-text" autocomplete="off">
								</p>
								<p>
									<label for="sb-emp-account-password"><?php esc_html_e( 'Kata Sandi Awal (opsional)', 'sagara-baja-suite' ); ?></label><br>
									<input type="password" id="sb-emp-account-password" name="account_password" value="" class="regular-text" autocomplete="new-password">
									<span class="description"><?php esc_html_e( 'Kosong = dibuatkan acak tampil sekali. Isi = pakai ini, minimal 8 karakter.', 'sagara-baja-suite' ); ?></span>
								</p>
								<p style="margin-bottom:4px;"><?php esc_html_e( 'Peran Sagara (boleh lebih dari satu):', 'sagara-baja-suite' ); ?></p>
								<?php foreach ( EmployeeAccountProvisioning::allowed_roles_for( $actor ? (array) ( $actor->roles ?? [] ) : [], Roles::assignable_role_keys() ) as $role_key ) : ?>
									<label style="display:inline-block;margin:0 14px 6px 0;">
										<input type="checkbox" name="account_roles[]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, $checked_roles, true ) ); ?>>
										<?php echo esc_html( Roles::role_label( $role_key ) ); ?>
									</label>
								<?php endforeach; ?>
							</div>
							<script>
							(function(){var c=document.getElementById('sb-emp-create-account'),f=document.getElementById('sb-emp-account-fields');if(c&&f){c.addEventListener('change',function(){f.style.display=c.checked?'':'none';});}})();
							</script>
						</td>
					</tr>
					<?php endif; ?>
				</table>

				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan', 'sagara-baja-suite' ); ?></button>
					<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-employees' ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Batal', 'sagara-baja-suite' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}
}

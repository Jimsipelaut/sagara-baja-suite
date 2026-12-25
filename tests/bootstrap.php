<?php
/**
 * Test Bootstrap & WordPress Lightweight Test Doubles.
 */
define( 'SB_TEST_SUITE', true );
define( 'SB_VERSION', '0.18.13' );
define( 'SB_CORE_VERSION', '0.18.13' );
define( 'SB_CORE_API_VERSION', 1 );
define( 'SB_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'SB_PLUGIN_URL', 'http://example.test/wp-content/plugins/sagara-baja-suite/' );
define( 'SB_TABLE_PREFIX', 'sb_' );

if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
    define( 'OBJECT', 'OBJECT' );
}

// Mock WordPress functions if not loaded
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
    }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $str ) {
        return trim( strip_tags( (string) $str ) );
    }
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
    function sanitize_textarea_field( $str ) {
        return trim( strip_tags( (string) $str ) );
    }
}

if ( ! function_exists( 'sanitize_title' ) ) {
    function sanitize_title( $title ) {
        // Meniru WordPress (sanitize_title): huruf kecil, spasi jadi '-',
        // karakter tak valid DIBUANG (bukan diganti '-'), dash beruntun
        // diciutkan, dash di ujung dipangkas. Mock lama mengganti tiap
        // karakter tak valid dengan '-' sehingga 'Supervisor!' jadi
        // 'supervisor-' dan cek tabrakan slug di PositionRepository
        // meleset (slug 'sb_supervisor-' != 'sb_supervisor').
        $title = strtolower( trim( (string) $title ) );
        $title = preg_replace( '/\s+/', '-', $title );
        $title = preg_replace( '/[^a-z0-9_\-]/', '', $title );
        $title = preg_replace( '/-+/', '-', $title );

        return trim( $title, '-' );
    }
}

if ( ! function_exists( 'sanitize_email' ) ) {
    function sanitize_email( $email ) {
        return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
    }
}

if ( ! function_exists( 'wp_unslash' ) ) {
    function wp_unslash( $val ) {
        return is_string( $val ) ? stripslashes( $val ) : $val;
    }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data ) {
        return json_encode( $data, JSON_UNESCAPED_UNICODE );
    }
}

if ( ! function_exists( 'esc_html' ) ) {
    function esc_html( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type, $gmt = false ) {
        return gmdate( 'Y-m-d H:i:s' );
    }
}

if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        // 0.17.21: tes bisa mengganti aktor lewat global ini
        // (mis. Admin yang mencoba mengubah gaji pokoknya sendiri).
        return (int) ( $GLOBALS['_mock_current_user_id'] ?? 1 );
    }
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
    function wp_get_current_user() {
        $id = (int) ( $GLOBALS['_mock_current_user_id'] ?? 1 );
        $mock = $GLOBALS['_mock_users'][ $id ] ?? [];
        return (object) [
            'ID' => $id,
            'display_name' => $mock['display_name'] ?? 'Owner Sagara',
            'user_login' => $mock['user_login'] ?? 'owner',
            'roles' => $GLOBALS['_mock_current_roles'] ?? ( $mock['roles'] ?? [] ),
        ];
    }
}

// Mock get_userdata (0.17.2 — resolver kasir per shift di cetakan):
// ID 1 = Owner Sagara (konsisten dengan wp_get_current_user), ID lain
// = "Kasir #N" agar tes bisa membedakan kasir shift vs kasir dokumen.
// 0.17.3 — tes boleh mendaftarkan user di $GLOBALS['_mock_users']
// (id => ['display_name' => ..., 'roles' => [...]]) agar resolver
// Marketing bisa membedakan pemegang peran sb_marketing; ID yang
// tidak terdaftar tetap memakai perilaku lama di atas.
if ( ! function_exists( 'get_userdata' ) ) {
    function get_userdata( $user_id ) {
        $id = (int) $user_id;
        if ( $id <= 0 ) {
            return false;
        }
        if ( isset( $GLOBALS['_mock_users'][ $id ] ) && is_array( $GLOBALS['_mock_users'][ $id ] ) ) {
            $mock = $GLOBALS['_mock_users'][ $id ];
            // 0.17.21: 'exists' => false mensimulasikan akun yang
            // tidak ada (get_userdata WP mengembalikan false).
            if ( isset( $mock['exists'] ) && $mock['exists'] === false ) {
                return false;
            }
            return (object) [
                'ID' => $id,
                'display_name' => $mock['display_name'] ?? ( 'User #' . $id ),
                'user_login' => $mock['user_login'] ?? ( 'user' . $id ),
                'roles' => $mock['roles'] ?? [],
            ];
        }
        return (object) [
            'ID' => $id,
            'display_name' => $id === 1 ? 'Owner Sagara' : 'Kasir #' . $id,
            'user_login' => 'user' . $id,
            'roles' => [],
        ];
    }
}

// Mock get_users (0.17.3 — resolver Marketing di cetakan PO): hanya
// membaca $GLOBALS['_mock_users']; mendukung argumen 'role', 'orderby'
// ID, 'order' ASC/DESC, dan 'number'. Tanpa registry, hasilnya kosong.
// Rekonsiliasi 0.17.4: OrgChartTest mendaftarkan pemilik lewat
// $GLOBALS['_mock_owner_users'] (daftar objek display_name); entri itu
// ikut dikembalikan bila peran yang diminta 'sb_owner' (atau tanpa
// filter peran), agar stub get_users() di OrgChartTest yang tertimpa
// definisi mock ini tetap berfungsi.
if ( ! function_exists( 'get_users' ) ) {
    function get_users( $args = [] ) {
        $registry = $GLOBALS['_mock_users'] ?? [];
        if ( ! is_array( $registry ) ) {
            $registry = [];
        }
        $role   = is_array( $args ) ? ( $args['role'] ?? '' ) : '';
        $number = is_array( $args ) ? (int) ( $args['number'] ?? 0 ) : 0;
        $order  = is_array( $args ) ? strtoupper( (string) ( $args['order'] ?? 'ASC' ) ) : 'ASC';
        $ids    = array_keys( $registry );
        sort( $ids, SORT_NUMERIC );
        if ( $order === 'DESC' ) {
            $ids = array_reverse( $ids );
        }
        $out = [];
        foreach ( $ids as $id ) {
            $mock = is_array( $registry[ $id ] ) ? $registry[ $id ] : [];
            $roles = $mock['roles'] ?? [];
            if ( $role !== '' && ( ! is_array( $roles ) || ! in_array( $role, $roles, true ) ) ) {
                continue;
            }
            $out[] = (object) [
                'ID' => (int) $id,
                'display_name' => $mock['display_name'] ?? ( 'User #' . $id ),
                'user_login' => $mock['user_login'] ?? ( 'user' . $id ),
                'roles' => is_array( $roles ) ? $roles : [],
            ];
            if ( $number > 0 && count( $out ) >= $number ) {
                break;
            }
        }
        if ( ( $role === '' || $role === 'sb_owner' ) && ( $number <= 0 || count( $out ) < $number ) ) {
            foreach ( (array) ( $GLOBALS['_mock_owner_users'] ?? [] ) as $owner ) {
                $name = is_object( $owner ) ? (string) ( $owner->display_name ?? '' ) : '';
                if ( trim( $name ) === '' ) {
                    continue;
                }
                $out[] = (object) [
                    'ID' => 0,
                    'display_name' => $name,
                    'user_login' => '',
                    'roles' => [ 'sb_owner' ],
                ];
                if ( $number > 0 && count( $out ) >= $number ) {
                    break;
                }
            }
        }
        return $out;
    }
}

// Mock transient (0.17.51 — error form karyawan): array-backed,
// sekali pakai dibaca lewat delete_transient oleh pemanggil.
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $expiration = 0 ) {
        $GLOBALS['_mock_transients'][ (string) $key ] = $value;
        return true;
    }
}
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) {
        return $GLOBALS['_mock_transients'][ (string) $key ] ?? false;
    }
}
if ( ! function_exists( 'delete_transient' ) ) {
    function delete_transient( $key ) {
        unset( $GLOBALS['_mock_transients'][ (string) $key ] );
        return true;
    }
}

// Mock WP_User (0.17.7 — Grup 2, UserRolesAdmin): peran dibaca dari
// registry $GLOBALS['_mock_users'] yang sama seperti get_userdata /
// get_users, dan setiap perubahan peran ditulis kembali ke sana
// supaya tes bisa membaca hasil akhirnya. set_role() meniru inti
// WordPress (dipakai simulasi interferensi dropdown peran inti).
if ( ! class_exists( 'WP_User' ) ) {
    class WP_User {

        public int $ID = 0;

        public array $roles = [];

        public function __construct( $id = 0 ) {
            $id       = (int) $id;
            $this->ID = $id;

            if ( $id > 0 && isset( $GLOBALS['_mock_users'][ $id ] ) && is_array( $GLOBALS['_mock_users'][ $id ] ) ) {
                $this->roles = array_values( (array) ( $GLOBALS['_mock_users'][ $id ]['roles'] ?? [] ) );
            }
        }

        public function exists(): bool {
            return $this->ID > 0;
        }

        public function add_role( $role ): void {
            $role = (string) $role;

            if ( ! in_array( $role, $this->roles, true ) ) {
                $this->roles[] = $role;
            }

            $this->sync_roles();
        }

        public function remove_role( $role ): void {
            $this->roles = array_values( array_diff( $this->roles, [ (string) $role ] ) );
            $this->sync_roles();
        }

        public function set_role( $role ): void {
            $this->roles = $role === '' ? [] : [ (string) $role ];
            $this->sync_roles();
        }

        private function sync_roles(): void {
            if ( $this->ID <= 0 ) {
                return;
            }

            if ( ! isset( $GLOBALS['_mock_users'][ $this->ID ] ) || ! is_array( $GLOBALS['_mock_users'][ $this->ID ] ) ) {
                $GLOBALS['_mock_users'][ $this->ID ] = [];
            }

            $GLOBALS['_mock_users'][ $this->ID ]['roles'] = $this->roles;
        }
    }
}


$GLOBALS['_mock_options'] = [];
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $name, $default = false ) {
        return $GLOBALS['_mock_options'][ $name ] ?? $default;
    }
}

if ( ! function_exists( 'update_option' ) ) {
    function update_option( $name, $value ) {
        // 0.17.21: option BARU di WP adalah INSERT ke wp_options,
        // yang menimpa $wpdb->insert_id — mock meniru itu agar bug
        // insert_id tertimpa ChangeLog/DataVersion terdeteksi tes.
        if ( ! array_key_exists( $name, $GLOBALS['_mock_options'] ) && isset( $GLOBALS['wpdb'] ) ) {
            $GLOBALS['wpdb']->insert_id = (int) $GLOBALS['wpdb']->insert_id + 100000;
        }
        $GLOBALS['_mock_options'][ $name ] = $value;
        return true;
    }
}

// Mock user_meta (Notifikasi Perubahan 0.16.0 — penanda baca lonceng).
$GLOBALS['_mock_user_meta'] = [];
if ( ! function_exists( 'get_user_meta' ) ) {
    function get_user_meta( $user_id, $key = '', $single = false ) {
        $value = $GLOBALS['_mock_user_meta'][ (int) $user_id ][ $key ] ?? '';
        return $single ? $value : [ $value ];
    }
}

if ( ! function_exists( 'update_user_meta' ) ) {
    function update_user_meta( $user_id, $key, $value ) {
        $GLOBALS['_mock_user_meta'][ (int) $user_id ][ $key ] = $value;
        return true;
    }
}

if ( ! function_exists( 'wp_parse_args' ) ) {
    function wp_parse_args( $args, $defaults = [] ) {
        if ( is_object( $args ) ) {
            $r = get_object_vars( $args );
        } elseif ( is_array( $args ) ) {
            $r =& $args;
        } else {
            $r = [];
        }
        return array_merge( $defaults, $r );
    }
}

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = 'default' ) {
        return $text;
    }
}

// ── Mock hook & konteks user untuk front-end (Fase 1 Dashboard Depan) ──
// Dipakai AccessControl / DashboardFrontend / SalesFrontend. Keadaan
// diatur per tes lewat $GLOBALS['_mock_caps'], $GLOBALS['_mock_logged_in'],
// $GLOBALS['_mock_filters'], $GLOBALS['_mock_posts'].
$GLOBALS['_mock_hooks']   = [];
$GLOBALS['_mock_caps']    = [];
$GLOBALS['_mock_filters'] = [];
$GLOBALS['_mock_posts']   = [];
$GLOBALS['_mock_post_seq'] = 100;
$GLOBALS['_mock_redirect_url'] = null;

if ( ! function_exists( 'add_action' ) ) {
    function add_action( $tag, $callback = null, $priority = 10, $args = 1 ) {
        $GLOBALS['_mock_hooks'][] = [ 'action', $tag, $callback ];
        return true;
    }
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $tag, $callback = null, $priority = 10, $args = 1 ) {
        $GLOBALS['_mock_hooks'][] = [ 'filter', $tag, $callback ];
        // 0.17.30: simpan callback per tag agar mock wp_handle_upload
        // bisa menerapkan filter upload_dir seperti WordPress nyata.
        if ( $callback !== null ) {
            $GLOBALS['_mock_filter_callbacks'][ $tag ][] = $callback;
        }
        return true;
    }
}

if ( ! function_exists( 'remove_filter' ) ) {
    function remove_filter( $tag, $callback = null, $priority = 10 ) {
        if ( isset( $GLOBALS['_mock_filter_callbacks'][ $tag ] ) ) {
            $GLOBALS['_mock_filter_callbacks'][ $tag ] = array_values( array_filter(
                $GLOBALS['_mock_filter_callbacks'][ $tag ],
                static fn( $cb ) => $cb !== $callback
            ) );
        }
        return true;
    }
}

// Mock unggahan (0.17.30, SEDANG Tema 2): folder uploads di temp
// yang bisa diatur tes lewat $GLOBALS['_mock_upload_basedir'].
if ( ! function_exists( 'wp_upload_dir' ) ) {
    function wp_upload_dir() {
        $base = $GLOBALS['_mock_upload_basedir'] ?? ( sys_get_temp_dir() . '/sb-test-uploads' );
        return [
            'basedir' => $base,
            'baseurl' => 'http://example.test/wp-content/uploads',
            'path'    => $base,
            'url'     => 'http://example.test/wp-content/uploads',
            'subdir'  => '',
        ];
    }
}

if ( ! function_exists( 'wp_handle_upload' ) ) {
    function wp_handle_upload( $file, $overrides = [] ) {
        $dirs = wp_upload_dir();
        foreach ( (array) ( $GLOBALS['_mock_filter_callbacks']['upload_dir'] ?? [] ) as $cb ) {
            $dirs = $cb( $dirs );
        }
        if ( ! is_dir( $dirs['path'] ) ) {
            mkdir( $dirs['path'], 0777, true );
        }
        $name = basename( (string) ( $file['name'] ?? 'file' ) );
        $dest = rtrim( (string) $dirs['path'], '/' ) . '/' . $name;
        if ( ! copy( (string) $file['tmp_name'], $dest ) ) {
            return [ 'error' => 'Gagal memindahkan berkas unggahan (mock).' ];
        }
        $ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        $mime = [ 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ][ $ext ] ?? 'application/octet-stream';
        return [
            'file' => $dest,
            'url'  => rtrim( (string) $dirs['url'], '/' ) . '/' . $name,
            'type' => $mime,
        ];
    }
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
    function sanitize_file_name( $name ) {
        return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $name );
    }
}

if ( ! function_exists( 'nocache_headers' ) ) {
    function nocache_headers() {
        return true;
    }
}

if ( ! function_exists( 'add_shortcode' ) ) {
    function add_shortcode( $tag, $callback = null ) {
        $GLOBALS['_mock_hooks'][] = [ 'shortcode', $tag, $callback ];
        return true;
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $tag, $value = null, ...$args ) {
        if ( isset( $GLOBALS['_mock_filters'][ $tag ] ) && is_callable( $GLOBALS['_mock_filters'][ $tag ] ) ) {
            $value = ( $GLOBALS['_mock_filters'][ $tag ] )( $value, ...$args );
        }
        // 0.17.63: callback yang didaftarkan lewat add_filter ikut
        // diterapkan berantai seperti WordPress nyata (dipakai
        // simulasi cap peran Uji Otomatis lewat user_has_cap).
        foreach ( (array) ( $GLOBALS['_mock_filter_callbacks'][ $tag ] ?? [] ) as $cb ) {
            $value = $cb( $value, ...$args );
        }
        return $value;
    }
}

if ( ! function_exists( 'remove_submenu_page' ) ) {
    function remove_submenu_page( $parent, $slug ) {
        $GLOBALS['_mock_removed_submenus'][] = [ (string) $parent, (string) $slug ];
        return true;
    }
}

if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $cap ) {
        $caps = $GLOBALS['_mock_caps'];
        // 0.17.63: cermin WordPress — filter user_has_cap menerima
        // seluruh cap user dan boleh menggantinya (simulasi peran
        // Uji Otomatis). Tanpa filter terdaftar perilaku lama sama.
        foreach ( (array) ( $GLOBALS['_mock_filter_callbacks']['user_has_cap'] ?? [] ) as $cb ) {
            $caps = $cb( $caps, [ $cap ], [], (object) [ 'ID' => get_current_user_id() ] );
        }
        return ! empty( $caps[ $cap ] );
    }
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
    function is_user_logged_in() {
        return ! empty( $GLOBALS['_mock_logged_in'] );
    }
}

if ( ! function_exists( 'home_url' ) ) {
    function home_url( $path = '' ) {
        return 'http://example.test' . ( $path ? '/' . ltrim( $path, '/' ) : '' );
    }
}

if ( ! function_exists( 'admin_url' ) ) {
    function admin_url( $path = '' ) {
        return 'http://example.test/wp-admin/' . ltrim( (string) $path, '/' );
    }
}

if ( ! function_exists( 'site_url' ) ) {
    function site_url( $path = '' ) {
        return 'http://example.test' . ( $path ? '/' . ltrim( $path, '/' ) : '' );
    }
}

if ( ! function_exists( 'wp_login_url' ) ) {
    function wp_login_url( $redirect = '' ) {
        return 'http://example.test/wp-login.php' . ( $redirect ? '?redirect_to=' . urlencode( $redirect ) : '' );
    }
}

if ( ! function_exists( 'wp_logout_url' ) ) {
    function wp_logout_url( $redirect = '' ) {
        return 'http://example.test/wp-login.php?action=logout' . ( $redirect ? '&redirect_to=' . urlencode( $redirect ) : '' );
    }
}

if ( ! function_exists( 'esc_url' ) ) {
    function esc_url( $url ) {
        return (string) $url;
    }
}

if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $url ) {
        return (string) $url;
    }
}

if ( ! function_exists( 'esc_attr' ) ) {
    function esc_attr( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'esc_textarea' ) ) {
    function esc_textarea( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
    function wp_create_nonce( $action ) {
        return 'nonce-' . $action;
    }
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
    function wp_verify_nonce( $nonce, $action ) {
        return $nonce === 'nonce-' . $action;
    }
}

// ── Pengecualian alur kontrol untuk tes handler admin-post ──
// Di WordPress nyata, check_admin_referer/wp_die menghentikan request
// dan wp_safe_redirect + exit mengakhiri handler. Di harness, ketiganya
// melempar agar tes bisa mengasersi penolakan/redirect tanpa mematikan
// runner (exit di dalam tes akan membunuh seluruh suite).
if ( ! class_exists( 'SB_Test_Redirect_Exception' ) ) {
    class SB_Test_Redirect_Exception extends \Exception {
        public string $url = '';
        public function __construct( string $url ) {
            $this->url = $url;
            parent::__construct( 'redirect: ' . $url );
        }
    }
}
if ( ! class_exists( 'SB_Test_Wp_Die_Exception' ) ) {
    class SB_Test_Wp_Die_Exception extends \Exception {
    }
}

if ( ! function_exists( 'check_admin_referer' ) ) {
    function check_admin_referer( $action, $query_arg = '_wpnonce' ) {
        $nonce = $_REQUEST[ $query_arg ] ?? '';
        if ( ! wp_verify_nonce( $nonce, $action ) ) {
            throw new SB_Test_Wp_Die_Exception( 'Nonce tidak valid.' );
        }
        return true;
    }
}

if ( ! function_exists( 'wp_die' ) ) {
    function wp_die( $message = '', $title = '', $args = [] ) {
        throw new SB_Test_Wp_Die_Exception( (string) $message );
    }
}

// ── Mock AJAX (Fase 3): wp_send_json_* mencatat payload lalu melempar
// SB_Test_Json_Exception agar tes bisa mengasersi respons tanpa exit;
// check_ajax_referer berperilaku sama seperti check_admin_referer.
if ( ! class_exists( 'SB_Test_Json_Exception' ) ) {
    class SB_Test_Json_Exception extends \Exception {
        public array $payload = [];
        public function __construct( array $payload ) {
            $this->payload = $payload;
            parent::__construct( 'json: ' . (string) wp_json_encode( $payload ) );
        }
    }
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
    function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
        $nonce = '';
        if ( $query_arg && isset( $_REQUEST[ $query_arg ] ) ) {
            $nonce = $_REQUEST[ $query_arg ];
        } elseif ( isset( $_REQUEST['_ajax_nonce'] ) ) {
            $nonce = $_REQUEST['_ajax_nonce'];
        } elseif ( isset( $_REQUEST['_wpnonce'] ) ) {
            $nonce = $_REQUEST['_wpnonce'];
        }
        if ( ! wp_verify_nonce( $nonce, $action ) ) {
            throw new SB_Test_Wp_Die_Exception( 'Nonce AJAX tidak valid.' );
        }
        return true;
    }
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
    function wp_send_json_success( $data = null, $status_code = null, $flags = 0 ) {
        $payload = [ 'success' => true, 'data' => $data ];
        $GLOBALS['_mock_json_response'] = $payload;
        throw new SB_Test_Json_Exception( $payload );
    }
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
    function wp_send_json_error( $data = null, $status_code = null, $flags = 0 ) {
        $payload = [ 'success' => false, 'data' => $data ];
        $GLOBALS['_mock_json_response'] = $payload;
        throw new SB_Test_Json_Exception( $payload );
    }
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
    function wp_safe_redirect( $url, $status = 302, $x_redirect_by = 'WordPress' ) {
        $GLOBALS['_mock_redirect_url'] = (string) $url;
        throw new SB_Test_Redirect_Exception( (string) $url );
    }
}

if ( ! function_exists( 'wp_redirect' ) ) {
    function wp_redirect( $url, $status = 302, $x_redirect_by = 'WordPress' ) {
        $GLOBALS['_mock_redirect_url'] = (string) $url;
        throw new SB_Test_Redirect_Exception( (string) $url );
    }
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
    function wp_nonce_field( $action, $name = '_wpnonce', $referer = true, $display = true ) {
        $field = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
        if ( $display ) {
            echo $field;
        }
        return $field;
    }
}

if ( ! function_exists( 'wp_nonce_url' ) ) {
    function wp_nonce_url( $url, $action = -1, $name = '_wpnonce' ) {
        return add_query_arg( [ $name => wp_create_nonce( $action ) ], $url );
    }
}

if ( ! function_exists( 'esc_html__' ) ) {
    function esc_html__( $text, $domain = 'default' ) {
        return esc_html( $text );
    }
}

if ( ! function_exists( 'esc_attr__' ) ) {
    function esc_attr__( $text, $domain = 'default' ) {
        return esc_attr( $text );
    }
}

if ( ! function_exists( 'esc_html_e' ) ) {
    function esc_html_e( $text, $domain = 'default' ) {
        echo esc_html( $text );
    }
}

if ( ! function_exists( 'esc_attr_e' ) ) {
    function esc_attr_e( $text, $domain = 'default' ) {
        echo esc_attr( $text );
    }
}

if ( ! function_exists( 'esc_js' ) ) {
    function esc_js( $text ) {
        return addslashes( (string) $text );
    }
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
    function wp_generate_uuid4() {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ),
            mt_rand( 0, 0xffff ),
            mt_rand( 0, 0x0fff ) | 0x4000,
            mt_rand( 0, 0x3fff ) | 0x8000,
            mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff )
        );
    }
}

if ( ! function_exists( 'add_query_arg' ) ) {
    // Bentuk array: add_query_arg( [ 'k' => 'v', ... ], $url ) — sama
    // seperti WordPress nyata. Bentuk lama (kunci, nilai, url) tetap sama.
    function add_query_arg( $key, $value = '', $url = '' ) {
        if ( is_array( $key ) ) {
            $args = $key;
            $url  = (string) $value;
        } else {
            $args = [ (string) $key => $value ];
            $url  = (string) $url;
        }
        $parts = [];
        foreach ( $args as $k => $v ) {
            $parts[] = urlencode( (string) $k ) . '=' . urlencode( (string) $v );
        }
        return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . implode( '&', $parts );
    }
}

if ( ! function_exists( 'get_permalink' ) ) {
    function get_permalink( $id ) {
        return isset( $GLOBALS['_mock_posts'][ (int) $id ] )
            ? 'http://example.test/' . $GLOBALS['_mock_posts'][ (int) $id ]['post_name'] . '/'
            : 'http://example.test/?page_id=' . (int) $id;
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) {
        return false;
    }
}

if ( ! function_exists( 'wp_insert_post' ) ) {
    function wp_insert_post( $data ) {
        $id = ++$GLOBALS['_mock_post_seq'];
        $GLOBALS['_mock_posts'][ $id ] = [
            'ID'          => $id,
            'post_title'  => $data['post_title'] ?? '',
            'post_name'   => $data['post_name'] ?? '',
            'post_content' => $data['post_content'] ?? '',
            'post_status' => $data['post_status'] ?? 'publish',
            'post_type'   => $data['post_type'] ?? 'page',
        ];
        return $id;
    }
}

if ( ! function_exists( 'wp_update_post' ) ) {
    function wp_update_post( $data ) {
        $id = (int) ( $data['ID'] ?? 0 );
        if ( $id > 0 && isset( $GLOBALS['_mock_posts'][ $id ] ) ) {
            foreach ( [ 'post_title', 'post_name', 'post_content', 'post_status', 'post_type' ] as $key ) {
                if ( isset( $data[ $key ] ) ) {
                    $GLOBALS['_mock_posts'][ $id ][ $key ] = $data[ $key ];
                }
            }
            $GLOBALS['_mock_post_updates'][] = $data;
        }
        return $id;
    }
}

// In-Memory wpdb Mock
if ( ! class_exists( 'wpdb' ) ) {
    class wpdb {
        public string $prefix = 'wp_';
        public int $insert_id = 0;
        public string $last_error = '';
    }
}

class MockWPDB extends wpdb {
    public string $posts = 'wp_posts';
    public array $tables = [];
    public array $queries = [];
    public array $inserted_rows = [];
    public array $updated_rows = [];
    public array $sequences = [];
    /** Tumpukan snapshot transaksi (C-01): satu entri per START TRANSACTION. */
    private array $tx_stack = [];

    public function __construct() {
        $this->reset();
    }

    public function reset(): void {
        $this->tx_stack = [];
        if ( class_exists( 'SagaraBaja\\Core\\Database\\Transaction' ) ) {
            \SagaraBaja\Core\Database\Transaction::resetAll();
        }
        $this->tables = [
            'wp_sb_document_sequences' => [
                'invoice_resmi' => [
                    'id' => 1,
                    'doc_type' => 'invoice_resmi',
                    'prefix' => 'INV-RES/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                'nota_non_resmi' => [
                    'id' => 2,
                    'doc_type' => 'nota_non_resmi',
                    'prefix' => 'NOT-NR/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                'stock_opname' => [
                    'id' => 3,
                    'doc_type' => 'stock_opname',
                    'prefix' => 'OPN/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'monthly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_001 (purchase_order) dan Migration_004 (goods_receipt).
                'purchase_order' => [
                    'id' => 4,
                    'doc_type' => 'purchase_order',
                    'prefix' => 'PO-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                'goods_receipt' => [
                    'id' => 5,
                    'doc_type' => 'goods_receipt',
                    'prefix' => 'GR-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_005 (supplier_payment).
                'supplier_payment' => [
                    'id' => 6,
                    'doc_type' => 'supplier_payment',
                    'prefix' => 'BYR-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_008 (journal).
                'journal' => [
                    'id' => 7,
                    'doc_type' => 'journal',
                    'prefix' => 'JUR-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_010 (employee).
                'employee' => [
                    'id' => 8,
                    'doc_type' => 'employee',
                    'prefix' => 'KRY-',
                    'current_number' => 0,
                    'pad_length' => 3,
                    'reset_period' => 'never',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_016 (delivery_note).
                'delivery_note' => [
                    'id' => 9,
                    'doc_type' => 'delivery_note',
                    'prefix' => 'SJ-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_025 (sale_return, 0.17.11 Gel.3).
                'sale_return' => [
                    'id' => 10,
                    'doc_type' => 'sale_return',
                    'prefix' => 'RT-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_030 (ref_id jurnal manual, 0.17.18).
                'manual_expense' => [
                    'id' => 11,
                    'doc_type' => 'manual_expense',
                    'prefix' => 'EXP-',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'never',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                'payable_payment' => [
                    'id' => 12,
                    'doc_type' => 'payable_payment',
                    'prefix' => 'PAY-',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'never',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
                // Sesuai seed Migration_043 (bukti bayar resmi kasir).
                'bukti_bayar' => [
                    'id' => 13,
                    'doc_type' => 'bukti_bayar',
                    'prefix' => 'BB-SB/',
                    'current_number' => 0,
                    'pad_length' => 5,
                    'reset_period' => 'yearly',
                    'last_period' => null,
                    'updated_at' => '2026-01-01 00:00:00',
                ],
            ],
            'wp_sb_categories' => [],
            'wp_sb_units' => [],
            // SEDANG Tema 5 (0.17.33): gudang 1+2 aktif selalu ada —
            // fixture lama memakai warehouse_id 1/2 tanpa menyemai
            // barisnya; guard gudang kini mewajibkan baris aktif.
            // Tes yang menyemai id sama menimpa baris ini.
            'wp_sb_warehouses' => [
                1 => [ 'id' => 1, 'code' => 'GDG-1', 'name' => 'Gudang Utama', 'is_active' => 1 ],
                2 => [ 'id' => 2, 'code' => 'GDG-2', 'name' => 'Gudang Toko', 'is_active' => 1 ],
            ],
            'wp_sb_vehicles' => [],
            'wp_sb_products' => [],
            'wp_sb_unit_conversions' => [],
            'wp_sb_stock_balances' => [],
            'wp_sb_stock_moves' => [],
            'wp_sb_stock_opnames' => [],
            'wp_sb_stock_opname_items' => [],
            'wp_sb_audit_logs' => [],
            'wp_sb_customers' => [],
            'wp_sb_suppliers' => [],
            'wp_sb_cashier_shifts' => [],
            'wp_sb_sales' => [],
            'wp_sb_sale_items' => [],
            'wp_sb_payments' => [],
            'wp_sb_purchase_orders' => [],
            'wp_sb_purchase_items' => [],
            'wp_sb_goods_receipts' => [],
            'wp_sb_goods_receipt_items' => [],
            'wp_sb_supplier_payments' => [],
            'wp_sb_accounts' => [],
            'wp_sb_journals' => [],
            'wp_sb_journal_lines' => [],
            'wp_sb_period_closes' => [],
            'wp_sb_employees' => [],
            'wp_sb_attendances' => [],
            'wp_sb_leaves' => [],
            'wp_sb_barcodes' => [],
            'wp_sb_employee_devices' => [],
            'wp_sb_payroll_periods' => [],
            'wp_sb_payroll_items' => [],
            'wp_sb_payroll_item_advances' => [],
            'wp_sb_cash_advances' => [],
            'wp_sb_overtime_requests' => [],
            'wp_sb_payroll_components' => [],
            'wp_sb_payroll_item_components' => [],
            'wp_sb_employee_documents' => [],
            'wp_sb_employee_history' => [],
            'wp_sb_delivery_notes' => [],
            'wp_sb_delivery_note_items' => [],
            'wp_sb_sale_returns' => [],
            'wp_sb_sale_return_items' => [],
            'wp_sb_positions' => [],
            // 0.17.69: target Marketing (Migration_040) ikut tabel mock
            // agar Kosongkan Data Uji bisa membuktikan target ikut 0.
            'wp_sb_sales_targets' => [],
            'wp_sb_schema_versions' => [],
            'wp_sb_idempotency_keys' => [],
        ];
        $this->sequences =& $this->tables['wp_sb_document_sequences'];
        $this->insert_id = 12;
        $this->queries = [];
        $this->inserted_rows = [];
        $this->updated_rows = [];
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function get_charset_collate(): string {
        return '';
    }

    // Mengembalikan jumlah baris terdampak seperti wpdb asli
    // (int|false), bukan bool: pemanggil membedakan gagal lewat
    // === false (WriteGuard::mustSucceed), dan 0 adalah hasil sah
    // (transaksi/DDL, upsert duplicate tanpa perubahan nilai).
    public function query( string $query ): int|false {
        $this->queries[] = $query;
        $affected = 0;
        // C-01: simulasikan semantik transaksi MySQL agar tes regresi
        // rollback bermakna — sebelumnya START/COMMIT/ROLLBACK di sini
        // tidak berbuat apa-apa sehingga kegagalan di tengah transaksi
        // tetap meninggalkan tulisan parsial di tabel mock.
        $q = strtoupper( trim( $query ) );
        if ( $q === 'START TRANSACTION' ) {
            $this->tx_stack[] = [
                'tables'    => unserialize( serialize( $this->tables ) ),
                'insert_id' => $this->insert_id,
            ];
        } elseif ( $q === 'COMMIT' ) {
            array_pop( $this->tx_stack );
        } elseif ( preg_match( "/INSERT INTO `wp_sb_stock_balances` \(product_id, warehouse_id, qty, updated_at\) VALUES \((\d+), (\d+), ([0-9.]+), '([^']+)'\) ON DUPLICATE KEY UPDATE/i", $query, $m ) ) {
            // 0.17.18: upsert baris saldo pertama (StockService::lock_balance).
            $found = false;
            foreach ( $this->tables['wp_sb_stock_balances'] as $row ) {
                if ( (int) $row['product_id'] === (int) $m[1] && (int) $row['warehouse_id'] === (int) $m[2] ) { $found = true; break; }
            }
            if ( ! $found ) {
                $this->insert_id++;
                $this->tables['wp_sb_stock_balances'][ $this->insert_id ] = [
                    'id' => $this->insert_id, 'product_id' => (int) $m[1], 'warehouse_id' => (int) $m[2],
                    'qty' => (float) $m[3], 'updated_at' => $m[4],
                ];
                $affected = 1;
            }
        } elseif ( preg_match( "/INSERT INTO [`]?wp_sb_idempotency_keys[`]? \(scope, idem_key, result_id, actor_user_id, created_at, updated_at\) VALUES \('([^']+)', '([^']+)', NULL, (NULL|\d+), '([^']+)', '([^']+)'\) ON DUPLICATE KEY UPDATE result_id = IF\(result_id IS NULL, 0, result_id\)/i", $query, $m ) ) {
            // 0.17.22: upsert sentinel klaim idempotensi
            // (IdempotencyRegistry::claim). Baris baru result_id NULL
            // (affected 1); duplicate NULL -> 0 (affected 2, semantik
            // MySQL untuk update baris lama); duplicate 0/>0 tidak
            // berubah (affected 0). Kolom lain baris lama tidak
            // disentuh, sama seperti SQL aslinya.
            $found_key = null;
            foreach ( $this->tables['wp_sb_idempotency_keys'] as $row_key => $row ) {
                if ( ( $row['scope'] ?? '' ) === $m[1] && ( $row['idem_key'] ?? '' ) === $m[2] ) { $found_key = $row_key; break; }
            }
            if ( $found_key === null ) {
                $this->insert_id++;
                $this->tables['wp_sb_idempotency_keys'][ $this->insert_id ] = [
                    'id' => $this->insert_id, 'scope' => $m[1], 'idem_key' => $m[2],
                    'result_id' => null,
                    'actor_user_id' => strtoupper( $m[3] ) === 'NULL' ? null : (int) $m[3],
                    'created_at' => $m[4], 'updated_at' => $m[5],
                ];
                $affected = 1;
            } elseif ( ( $this->tables['wp_sb_idempotency_keys'][ $found_key ]['result_id'] ?? null ) === null ) {
                $this->tables['wp_sb_idempotency_keys'][ $found_key ]['result_id'] = 0;
                $affected = 2;
            }
        } elseif ( preg_match( "/DELETE FROM [`]?wp_sb_idempotency_keys[`]? WHERE result_id IS NOT NULL AND result_id > 0 AND created_at < '([^']+)'/i", $query, $m ) ) {
            // 0.17.40: retensi kunci idempotensi — hanya klaim
            // selesai (result_id > 0) yang lebih tua dari cutoff.
            foreach ( $this->tables['wp_sb_idempotency_keys'] as $row_key => $row ) {
                if ( (int) ( $row['result_id'] ?? 0 ) > 0 && (string) ( $row['created_at'] ?? '' ) < $m[1] ) {
                    unset( $this->tables['wp_sb_idempotency_keys'][ $row_key ] );
                    $affected++;
                }
            }
        } elseif ( preg_match( "/^DELETE FROM [`]?(wp_sb_[a-z_]+)[`]?$/i", trim( $query ), $m ) ) {
            // 0.17.69: DELETE seluruh isi tabel tanpa WHERE (Kosongkan
            // Data Uji khusus staging) — kosongkan tabel mock dan
            // kembalikan jumlah baris terhapus seperti wpdb asli.
            $affected = count( $this->tables[ $m[1] ] ?? [] );
            if ( isset( $this->tables[ $m[1] ] ) ) {
                $this->tables[ $m[1] ] = [];
                if ( $m[1] === 'wp_sb_document_sequences' ) {
                    $this->sequences =& $this->tables['wp_sb_document_sequences'];
                }
            }
        } elseif ( preg_match( "/^UPDATE [`]?wp_sb_document_sequences[`]? SET current_number = 0, last_period = NULL$/i", trim( $query ) ) ) {
            // 0.17.69: reset penomoran dokumen (Kosongkan Data Uji) —
            // affected = baris yang benar-benar berubah, semantik MySQL.
            foreach ( $this->tables['wp_sb_document_sequences'] as $row_key => $row ) {
                if ( (int) ( $row['current_number'] ?? 0 ) !== 0 || ( $row['last_period'] ?? null ) !== null ) {
                    $this->tables['wp_sb_document_sequences'][ $row_key ]['current_number'] = 0;
                    $this->tables['wp_sb_document_sequences'][ $row_key ]['last_period'] = null;
                    $affected++;
                }
            }
            $this->sequences =& $this->tables['wp_sb_document_sequences'];
        } elseif ( str_contains( $query, 'Migration_042' ) || ( str_starts_with( $q, 'UPDATE `WP_SB_PRODUCTS` SET COST_PRICE = CASE' ) ) ) {
            // 0.17.91 Migration_042: satu modal per barang — modal
            // Ramdan (cost_price > 0) menang dan avg_cost disamakan;
            // modal kosong mengambil avg/harga beli terakhir.
            foreach ( $this->tables['wp_sb_products'] ?? [] as $key => $row ) {
                $cost = (float) ( $row['cost_price'] ?? 0 );
                if ( $cost > 0 ) {
                    $new_cost = (int) $cost;
                    $new_avg  = $cost;
                } else {
                    $basis = $row['avg_cost'] ?? $row['last_purchase_cost'] ?? null;
                    $new_cost = $basis === null || $basis === '' ? 0 : (int) round( (float) $basis );
                    $new_avg  = $new_cost > 0 ? (float) $new_cost : ( $row['avg_cost'] ?? null );
                }
                if ( (int) ( $row['cost_price'] ?? 0 ) !== $new_cost || ( $row['avg_cost'] ?? null ) !== $new_avg ) {
                    $this->tables['wp_sb_products'][ $key ]['cost_price'] = $new_cost;
                    $this->tables['wp_sb_products'][ $key ]['avg_cost']   = $new_avg;
                    $affected++;
                }
            }
        } elseif ( $q === 'ROLLBACK' ) {
            $snap = array_pop( $this->tx_stack );
            if ( $snap !== null ) {
                $this->tables    = $snap['tables'];
                $this->insert_id = $snap['insert_id'];
                $this->sequences =& $this->tables['wp_sb_document_sequences'];
            }
        }
        return $affected;
    }

    public function prepare( string $query, ...$args ): string {
        if ( isset( $args[0] ) && is_array( $args[0] ) && count( $args ) === 1 ) {
            $args = $args[0];
        }
        $query = str_replace( '%s', "'%s'", $query );
        $query = str_replace( '%d', '%d', $query );
        $query = str_replace( '%f', '%f', $query );
        return vsprintf( $query, $args );
    }

    public function insert( string $table, array $data, ?array $format = null ): int|false {
        if ( isset( $data['id'] ) ) {
            $this->insert_id = max( $this->insert_id, (int) $data['id'] );
        } else {
            $this->insert_id++;
            $data['id'] = $this->insert_id;
        }
        if ( ! isset( $this->tables[ $table ] ) ) {
            $this->tables[ $table ] = [];
        }

        // Support specific key indexing
        if ( $table === 'wp_sb_document_sequences' && isset( $data['doc_type'] ) ) {
            $this->tables[ $table ][ $data['doc_type'] ] = $data;
        } else {
            $this->tables[ $table ][ $data['id'] ] = $data;
        }

        $this->inserted_rows[] = [ 'table' => $table, 'data' => $data ];
        return 1;
    }

    public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
        $this->updated_rows[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        if ( ! isset( $this->tables[ $table ] ) ) {
            return 0;
        }

        $count = 0;
        foreach ( $this->tables[ $table ] as $key => $row ) {
            $matches = true;
            foreach ( $where as $w_k => $w_v ) {
                if ( ! isset( $row[ $w_k ] ) || (string)$row[ $w_k ] !== (string)$w_v ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches ) {
                $this->tables[ $table ][ $key ] = array_merge( $row, $data );
                $count++;
            }
        }
        return $count;
    }

    public function delete( string $table, array $where, ?array $where_format = null ): int|false {
        if ( ! isset( $this->tables[ $table ] ) ) {
            return 0;
        }

        $count = 0;
        foreach ( $this->tables[ $table ] as $key => $row ) {
            $matches = true;
            foreach ( $where as $w_k => $w_v ) {
                if ( ! isset( $row[ $w_k ] ) || (string)$row[ $w_k ] !== (string)$w_v ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches ) {
                unset( $this->tables[ $table ][ $key ] );
                $count++;
            }
        }
        return $count;
    }

    public function get_row( string $query, string $output = 'OBJECT' ) {
        $this->queries[] = $query;

        // Halaman by ID (PageManager audit B: cek isi/status sebelum adopsi)
        if ( preg_match( "/FROM [`]?wp_posts[`]? WHERE ID = (\d+)/i", $query, $m ) ) {
            $post = $GLOBALS['_mock_posts'][ (int) $m[1] ] ?? null;
            if ( $post === null ) { return null; }
            return $output === 'ARRAY_A' ? $post : (object) $post;
        }

        // Sequence lookup
        if ( preg_match( "/WHERE doc_type = '([^']+)'/i", $query, $m ) ) {
            return $this->tables['wp_sb_document_sequences'][ $m[1] ] ?? null;
        }

        // Klaim idempotensi generik (IdempotencyRegistry, 0.17.18)
        if ( preg_match( "/FROM [`]?wp_sb_idempotency_keys[`]? WHERE scope = '([^']+)' AND idem_key = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_idempotency_keys'] as $row ) {
                if ( ( $row['scope'] ?? '' ) === $m[1] && ( $row['idem_key'] ?? '' ) === $m[2] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Akun bagan akun by code (JournalService::getAccountByCode)
        if ( preg_match( "/FROM [`]?wp_sb_accounts[`]? WHERE code = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_accounts'] as $acc ) {
                if ( ( $acc['code'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $acc : (object) $acc;
                }
            }
            return null;
        }

        // Jurnal by ref_type + ref_id (JournalService::findByRef) — harus
        // sebelum handler generik by-ID karena 'ref_id = N' ikut terbaca
        // sebagai pola id oleh handler generik.
        if ( preg_match( "/FROM [`]?wp_sb_journals[`]? WHERE ref_type = '([^']+)' AND ref_id = (\d+)/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_journals'] as $j ) {
                if ( ( $j['ref_type'] ?? '' ) === $m[1] && (int) ( $j['ref_id'] ?? 0 ) === (int) $m[2] ) {
                    return $output === 'ARRAY_A' ? $j : (object) $j;
                }
            }
            return null;
        }

        // Jurnal pembalik by reversal_of (JournalService::findReversalOf)
        if ( preg_match( "/FROM [`]?wp_sb_journals[`]? WHERE reversal_of = (\d+)/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_journals'] as $j ) {
                if ( (int) ( $j['reversal_of'] ?? 0 ) === (int) $m[1] ) {
                    return $output === 'ARRAY_A' ? $j : (object) $j;
                }
            }
            return null;
        }

        // Product by SKU
        if ( preg_match( "/FROM `wp_sb_products` WHERE sku = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_products'] as $p ) {
                if ( isset( $p['sku'] ) && $p['sku'] === $m[1] ) {
                    return $output === 'ARRAY_A' ? $p : (object) $p;
                }
            }
            return null;
        }

        // Product by ID
        if ( preg_match( "/FROM [`]?wp_sb_products[`]? p.*WHERE p\.id = (\d+)/is", $query, $m ) ) {
            $id = (int) $m[1];
            $p = $this->tables['wp_sb_products'][ $id ] ?? null;
            if ( $p ) {
                $p['category_name'] = $this->tables['wp_sb_categories'][ $p['category_id'] ]['name'] ?? null;
                $p['unit_code'] = $this->tables['wp_sb_units'][ $p['base_unit_id'] ]['code'] ?? null;
                $p['unit_name'] = $this->tables['wp_sb_units'][ $p['base_unit_id'] ]['name'] ?? null;
                return $output === 'ARRAY_A' ? $p : (object) $p;
            }
            return null;
        }

        // Mutasi kartu stok terakhir per produk+gudang (0.17.21:
        // saldo nilai berjalan StockService::move_value/reconcile)
        if ( preg_match( "/FROM [`]?wp_sb_stock_moves[`]? WHERE product_id = (\d+) AND warehouse_id = (\d+) ORDER BY id DESC/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $wid = (int) $m[2];
            $last = null;
            foreach ( $this->tables['wp_sb_stock_moves'] as $row ) {
                if ( (int) $row['product_id'] === $pid && (int) $row['warehouse_id'] === $wid ) {
                    if ( $last === null || (int) $row['id'] > (int) $last['id'] ) {
                        $last = $row;
                    }
                }
            }
            if ( $last === null ) {
                return null;
            }
            return $output === 'ARRAY_A' ? $last : (object) $last;
        }

        // Stock Balance by product_id and warehouse_id
        if ( preg_match( "/FROM `wp_sb_stock_balances` WHERE product_id = (\d+) AND warehouse_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $wid = (int) $m[2];
            foreach ( $this->tables['wp_sb_stock_balances'] as $row ) {
                if ( (int)$row['product_id'] === $pid && (int)$row['warehouse_id'] === $wid ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Stock Opname + nama gudang by ID (UI opname 0.17.52:
        // StockOpnameService::get_opname)
        if ( preg_match( "/FROM [`]?wp_sb_stock_opnames[`]? o\b.*?WHERE o\.id = (\d+)/is", $query, $m ) ) {
            $id = (int) $m[1];
            $row = $this->tables['wp_sb_stock_opnames'][ $id ] ?? null;
            if ( $row ) {
                $row['warehouse_name'] = $this->tables['wp_sb_warehouses'][ $row['warehouse_id'] ]['name'] ?? null;
                return $output === 'ARRAY_A' ? $row : (object) $row;
            }
            return null;
        }

        // Stock Opname by ID
        if ( preg_match( "/FROM `wp_sb_stock_opnames` WHERE id = (\d+)/i", $query, $m ) ) {
            $id = (int) $m[1];
            $row = $this->tables['wp_sb_stock_opnames'][ $id ] ?? null;
            return $row ? ( $output === 'ARRAY_A' ? $row : (object) $row ) : null;
        }

        // Employee by qr_code (EmployeeQrService) — sebelum generik.
        if ( preg_match( "/FROM [`]?wp_sb_employees[`]? WHERE qr_code = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( ( $row['qr_code'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Employee by nik (EmployeeRepository::findByNik) — harus sebelum
        // handler generik by-ID.
        if ( preg_match( "/FROM [`]?wp_sb_employees[`]? WHERE nik = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( ( $row['nik'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Employee by employee_code (EmployeeRepository::findByCode)
        if ( preg_match( "/FROM [`]?wp_sb_employees[`]? WHERE employee_code = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( ( $row['employee_code'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Employee by user_id (EmployeeRepository::findByUserId) — harus
        // sebelum handler generik by-ID.
        if ( preg_match( "/FROM [`]?wp_sb_employees[`]? WHERE user_id = (\\d+)/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( (int) ( $row['user_id'] ?? 0 ) === (int) $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Absensi satu karyawan pada satu tanggal (AttendanceService::getDay)
        // — harus sebelum handler generik by-ID: 'employee_id = N' ikut
        // terbaca sebagai pola 'id = N' oleh handler generik.
        if ( preg_match( "/FROM [`]?wp_sb_attendances[`]? WHERE employee_id = (\d+) AND work_date = '([^']+)'/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $date = $m[2];
            foreach ( $this->tables['wp_sb_attendances'] as $row ) {
                if ( (int) $row['employee_id'] === $eid && (string) $row['work_date'] === $date ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Periode gaji by period YYYY-MM (PayrollService::findPeriod) —
        // harus sebelum handler generik by-ID.
        if ( preg_match( "/FROM [`]?wp_sb_payroll_periods[`]? WHERE period = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_payroll_periods'] as $row ) {
                if ( (string) $row['period'] === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Barcode by value (BarcodeService::findByValue) — harus sebelum
        // handler generik by-ID.
        if ( preg_match( "/FROM [`]?wp_sb_barcodes[`]? WHERE value = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_barcodes'] as $row ) {
                if ( ( $row['value'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Ikatan perangkat berdasarkan hash token
        // (ScanService::findDeviceByHash: satu perangkat satu
        // karyawan) — harus sebelum handler generik by-ID.
        if ( preg_match( "/FROM [`]?wp_sb_employee_devices[`]? WHERE device_token_hash = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employee_devices'] as $row ) {
                if ( (string) ( $row['device_token_hash'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Perangkat terikat satu karyawan (ScanService::findDevice) —
        // harus sebelum handler generik by-ID: 'employee_id = N' ikut
        // terbaca sebagai pola 'id = N' oleh handler generik.
        if ( preg_match( "/FROM [`]?wp_sb_employee_devices[`]? WHERE employee_id = (\d+)/i", $query, $m ) ) {
            $eid = (int) $m[1];
            foreach ( $this->tables['wp_sb_employee_devices'] as $row ) {
                if ( (int) $row['employee_id'] === $eid ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Surat jalan aktif satu penjualan (DeliveryNoteService::findActiveBySale)
        // — harus sebelum handler generik by-ID: 'sale_id = N' ikut terbaca
        // sebagai pola 'id = N' oleh handler generik.
        if ( preg_match( "/FROM [`]?wp_sb_delivery_notes[`]? WHERE sale_id = (\d+) AND status = '([^']+)'/i", $query, $m ) ) {
            $sid    = (int) $m[1];
            $status = $m[2];
            foreach ( $this->tables['wp_sb_delivery_notes'] as $row ) {
                if ( (int) $row['sale_id'] === $sid && ( $row['status'] ?? '' ) === $status ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Agregat penjualan hari ini (DashboardFrontend::sales_today_summary)
        // — harus sebelum handler generik by-ID.
        if ( preg_match( "/SELECT COUNT\(\*\) AS cnt.*FROM [`]?wp_sb_sales[`]? WHERE sale_date = '([^']+)'/is", $query, $m ) ) {
            $cnt   = 0;
            $total = 0;
            // Filter milik sendiri (Marketing): COALESCE(created_by,
            // cashier_user_id) = N pada query harus dihormati mock.
            $own = null;
            if ( preg_match( "/COALESCE\(created_by, cashier_user_id\) = (\d+)/i", $query, $om ) ) {
                $own = (int) $om[1];
            }
            foreach ( $this->tables['wp_sb_sales'] as $sale ) {
                if ( $own !== null && (int) ( $sale['created_by'] ?? $sale['cashier_user_id'] ?? 0 ) !== $own ) {
                    continue;
                }
                if ( (string) ( $sale['sale_date'] ?? '' ) === $m[1] && in_array( $sale['status'] ?? '', [ 'terbit', 'lunas' ], true ) ) {
                    $cnt++;
                    $total += (int) ( $sale['grand_total'] ?? 0 );
                }
            }
            $row = [ 'cnt' => $cnt, 'total' => $total ];
            return $output === 'ARRAY_A' ? $row : (object) $row;
        }

        // Shift terbuka milik kasir, gudang mana pun
        // (DashboardFrontend::open_shift_for) — harus sebelum handler
        // generik by-ID: 'cashier_user_id = N' ikut terbaca sebagai 'id = N'.
        if ( preg_match( "/FROM [`]?wp_sb_cashier_shifts[`]? s\\b.*WHERE s\\.cashier_user_id = (\\d+) AND s\\.status = 'open'/is", $query, $m ) ) {
            $uid = (int) $m[1];
            $found = null;
            foreach ( $this->tables['wp_sb_cashier_shifts'] as $row ) {
                if ( (int) $row['cashier_user_id'] === $uid && ( $row['status'] ?? '' ) === 'open' ) {
                    $row['warehouse_name'] = $this->tables['wp_sb_warehouses'][ (int) ( $row['warehouse_id'] ?? 0 ) ]['name'] ?? null;
                    if ( $found === null || (string) ( $row['opened_at'] ?? '' ) > (string) ( $found['opened_at'] ?? '' ) || ( (string) ( $row['opened_at'] ?? '' ) === (string) ( $found['opened_at'] ?? '' ) && (int) $row['id'] > (int) $found['id'] ) ) {
                        $found = $row;
                    }
                }
            }
            return $found ? ( $output === 'ARRAY_A' ? $found : (object) $found ) : null;
        }

        // Jabatan by slug (PositionRepository::find_by_slug).
        if ( preg_match( "/FROM [`]?wp_sb_positions[`]? WHERE slug = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_positions'] ?? [] as $row ) {
                if ( ( $row['slug'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Jabatan by name (PositionRepository::find_by_name).
        if ( preg_match( "/FROM [`]?wp_sb_positions[`]? WHERE name = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_positions'] ?? [] as $row ) {
                if ( ( $row['name'] ?? '' ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Generic lookup by code: sb_suppliers, sb_customers (Fase 3 — findByCode)
        if ( preg_match( "/FROM [`]?wp_(sb_[a-z_]+)[`]?.*WHERE code = '([^']+)'/is", $query, $m ) ) {
            $tbl  = 'wp_' . $m[1];
            $code = $m[2];
            foreach ( $this->tables[ $tbl ] ?? [] as $row ) {
                if ( ( $row['code'] ?? '' ) === $code ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Shift by cashier_user_id and warehouse_id
        // (ShiftService::getOpenShift) — harus sebelum handler generik
        // by-ID: 'cashier_user_id = N' ikut terbaca sebagai pola 'id = N'
        // oleh handler generik, sehingga shift terbuka tidak pernah
        // ditemukan (0.17.11: gerbang shift checkout memakai getOpenShift).
        if ( preg_match( "/FROM [`]?wp_sb_cashier_shifts[`]?.*WHERE cashier_user_id = (\d+) AND warehouse_id = (\d+)/is", $query, $m ) ) {
            $cid = (int) $m[1];
            $wid = (int) $m[2];
            foreach ( $this->tables['wp_sb_cashier_shifts'] as $row ) {
                if ( (int) $row['cashier_user_id'] === $cid && (int) $row['warehouse_id'] === $wid && ( $row['status'] ?? '' ) === 'open' ) {
                    return $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            return null;
        }

        // Penjualan by kunci idempotensi checkout (K5, 0.17.15 —
        // SaleService::findByCheckoutKey).
        if ( preg_match( "/FROM [`]?wp_sb_sales[`]? WHERE checkout_idempotency_key = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_sales'] as $sale ) {
                if ( ( $sale['checkout_idempotency_key'] ?? null ) === $m[1] ) {
                    return $output === 'ARRAY_A' ? $sale : (object) $sale;
                }
            }
            return null;
        }

        // Generic lookup by ID: sb_customers, sb_suppliers, sb_cashier_shifts, sb_sales
        if ( preg_match( "/FROM [`]?wp_(sb_[a-z_]+)[`]?.*WHERE.*(?:id|\.id) = (\d+)/is", $query, $m ) ) {
            $tbl = 'wp_' . $m[1];
            $id  = (int) $m[2];
            $row = $this->tables[ $tbl ][ $id ] ?? null;
            return $row ? ( $output === 'ARRAY_A' ? $row : (object) $row ) : null;
        }

        return null;
    }

    public function get_var( string $query ) {
        $this->queries[] = $query;

        // Advisory lock (ShiftService::open, 0.17.18): selalu berhasil di mock.
        if ( preg_match( "/SELECT (GET_LOCK|RELEASE_LOCK)\(/i", $query ) ) {
            return 1;
        }

        // SHOW TABLES LIKE '...' (Migrator/AccessControl 0.17.14):
        // nama tabel bila ada di mock, null bila tidak.
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $query, $m ) ) {
            return isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
        }

        // COUNT(*) seluruh tabel tanpa WHERE (T-14, 0.17.28:
        // penjaga seeder dummy di instalasi bertransaksi).
        if ( preg_match( "/^SELECT COUNT\\(\\*\\) FROM [`]?wp_(sb_[a-z_]+)[`]?$/i", trim( $query ), $m ) ) {
            return count( $this->tables[ 'wp_' . $m[1] ] ?? [] );
        }

        // COUNT(*) generik dengan syarat kesetaraan sederhana (Fase 3 —
        // pagar MasterDataRepository: produk per satuan, konversi per satuan).
        if ( preg_match( "/SELECT COUNT\\(\\*\\) FROM [`]?wp_(sb_[a-z_]+)[`]? WHERE (.+)$/i", trim( $query ), $m ) ) {
            $tbl   = 'wp_' . $m[1];
            $where = trim( $m[2] );
            $is_or = stripos( $where, ' OR ' ) !== false;
            $parts = preg_split( $is_or ? '/\\s+OR\\s+/i' : '/\\s+AND\\s+/i', $where );
            $conds = [];
            $ok    = true;
            foreach ( $parts as $part ) {
                if ( preg_match( "/^([a-z_]+) = (\\d+)$/", trim( $part ), $cm ) ) {
                    $conds[] = [ $cm[1], (int) $cm[2] ];
                } elseif ( preg_match( "/^([a-z_]+) = '([^']*)'$/", trim( $part ), $cm ) ) {
                    $conds[] = [ $cm[1], $cm[2] ];
                } else {
                    $ok = false;
                    break;
                }
            }
            if ( $ok && $conds ) {
                $count = 0;
                foreach ( $this->tables[ $tbl ] ?? [] as $row ) {
                    $hits = 0;
                    foreach ( $conds as [ $col, $val ] ) {
                        if ( ( $row[ $col ] ?? null ) == $val ) {
                            $hits++;
                        }
                    }
                    if ( $is_or ? $hits > 0 : $hits === count( $conds ) ) {
                        $count++;
                    }
                }
                return $count;
            }
        }

        // Tanggal tutup terbesar versi mengunci (T-08, 0.17.25):
        // SELECT period_end ... ORDER BY period_end DESC LIMIT 1 FOR UPDATE
        if ( preg_match( "/SELECT period_end FROM [`]?wp_sb_period_closes[`]? WHERE period_end >= '1970-01-01' ORDER BY period_end DESC LIMIT 1 FOR UPDATE/i", $query, $m ) ) {
            $max = null;
            foreach ( $this->tables['wp_sb_period_closes'] as $close ) {
                if ( $max === null || (string) $close['period_end'] > $max ) {
                    $max = (string) $close['period_end'];
                }
            }
            return $max;
        }

        // Tanggal tutup terbesar: MAX(period_end) penutupan periode (PeriodService/JournalService Slice C)
        if ( preg_match( "/SELECT MAX\(period_end\) FROM [`]?wp_sb_period_closes[`]?/i", $query, $m ) ) {
            $max = null;
            foreach ( $this->tables['wp_sb_period_closes'] as $close ) {
                if ( $max === null || (string) $close['period_end'] > $max ) {
                    $max = (string) $close['period_end'];
                }
            }
            return $max;
        }

        // Saldo periode akun: SUM(debit) − SUM(credit) JOIN header jurnal per rentang tanggal (PeriodService::accountPeriodBalance)
        if ( preg_match( "/FROM [`]?wp_sb_journal_lines[`]? l\b.*JOIN [`]?wp_sb_journals[`]?.*l\.account_id = (\d+).*j\.journal_date <= '([^']+)'/is", $query, $m ) ) {
            $aid  = (int) $m[1];
            $to   = $m[2];
            $from = null;
            if ( preg_match( "/j\.journal_date > '([^']+)'/", $query, $fm ) ) {
                $from = $fm[1];
            }
            $sum = 0;
            foreach ( $this->tables['wp_sb_journal_lines'] as $line ) {
                if ( (int) $line['account_id'] !== $aid ) {
                    continue;
                }
                $j = $this->tables['wp_sb_journals'][ (int) $line['journal_id'] ] ?? null;
                if ( $j === null ) {
                    continue;
                }
                if ( (string) $j['journal_date'] > $to ) {
                    continue;
                }
                if ( $from !== null && (string) $j['journal_date'] <= $from ) {
                    continue;
                }
                $sum += (int) $line['debit'] - (int) $line['credit'];
            }
            return $sum;
        }

        // Saldo akun: SUM(debit) − SUM(credit) per account_id (JournalService::accountBalance)
        if ( preg_match( "/SELECT COALESCE\(SUM\(debit\), 0\) - COALESCE\(SUM\(credit\), 0\) FROM [`]?wp_sb_journal_lines[`]? WHERE account_id = (\d+)/i", $query, $m ) ) {
            $aid = (int) $m[1];
            $sum = 0;
            foreach ( $this->tables['wp_sb_journal_lines'] as $line ) {
                if ( (int) $line['account_id'] === $aid ) {
                    $sum += (int) $line['debit'] - (int) $line['credit'];
                }
            }
            return $sum;
        }

        // Alokasi ref_id jurnal manual: MAX(ref_id) per ref_type (ExpenseService::recordExpense)
        if ( preg_match( "/SELECT COALESCE\(MAX\(ref_id\), 0\) FROM [`]?wp_sb_journals[`]? WHERE ref_type = '([^']+)'/i", $query, $m ) ) {
            $max = 0;
            foreach ( $this->tables['wp_sb_journals'] as $j ) {
                if ( ( $j['ref_type'] ?? '' ) === $m[1] ) {
                    $max = max( $max, (int) ( $j['ref_id'] ?? 0 ) );
                }
            }
            return $max;
        }

        // Jumlah absensi yang memakai satu barcode
        // (BarcodeService::delete — tolak hapus bila masih dipakai).
        if ( preg_match( "/SELECT COUNT\(\*\) FROM [`]?wp_sb_attendances[`]? WHERE barcode_id = (\d+)/i", $query, $m ) ) {
            $bid   = (int) $m[1];
            $count = 0;
            foreach ( $this->tables['wp_sb_attendances'] as $row ) {
                if ( (int) ( $row['barcode_id'] ?? 0 ) === $bid ) {
                    $count++;
                }
            }
            return $count;
        }

        // Jumlah baris riwayat yang memakai satu produk
        // (ProductRepository::delete — tolak hapus bila masih dipakai).
        if ( preg_match( "/SELECT COUNT\(\*\) FROM [`]?wp_sb_stock_moves[`]? WHERE product_id = (\d+)/i", $query, $m ) ) {
            $pid   = (int) $m[1];
            $count = 0;
            foreach ( $this->tables['wp_sb_stock_moves'] as $row ) {
                if ( (int) ( $row['product_id'] ?? 0 ) === $pid ) {
                    $count++;
                }
            }
            return $count;
        }

        if ( preg_match( "/SELECT COUNT\(\*\) FROM [`]?wp_sb_sale_items[`]? WHERE product_id = (\d+)/i", $query, $m ) ) {
            $pid   = (int) $m[1];
            $count = 0;
            foreach ( $this->tables['wp_sb_sale_items'] as $row ) {
                if ( (int) ( $row['product_id'] ?? 0 ) === $pid ) {
                    $count++;
                }
            }
            return $count;
        }

        if ( preg_match( "/SELECT COUNT\(\*\) FROM [`]?wp_sb_purchase_items[`]? WHERE product_id = (\d+)/i", $query, $m ) ) {
            $pid   = (int) $m[1];
            $count = 0;
            foreach ( $this->tables['wp_sb_purchase_items'] as $row ) {
                if ( (int) ( $row['product_id'] ?? 0 ) === $pid ) {
                    $count++;
                }
            }
            return $count;
        }

        // Halaman front-end by slug (PageManager::ensure_page)
        if ( preg_match( "/SELECT ID FROM [`]?wp_posts[`]? WHERE post_name = '([^']+)' AND post_type = 'page'/i", $query, $m ) ) {
            foreach ( $GLOBALS['_mock_posts'] ?? [] as $post ) {
                if ( $post['post_name'] === $m[1] && $post['post_status'] !== 'trash' ) {
                    return $post['ID'];
                }
            }
            return null;
        }

        // Status halaman by ID (PageManager::ensure_page)
        if ( preg_match( "/SELECT post_status FROM [`]?wp_posts[`]? WHERE ID = (\d+)/i", $query, $m ) ) {
            return $GLOBALS['_mock_posts'][ (int) $m[1] ]['post_status'] ?? null;
        }

        // Judul halaman by ID (PageManager::sync_title / migrasi judul 0.15.1)
        if ( preg_match( "/SELECT post_title FROM [`]?wp_posts[`]? WHERE ID = (\d+)/i", $query, $m ) ) {
            return $GLOBALS['_mock_posts'][ (int) $m[1] ]['post_title'] ?? null;
        }

        // Sequence number
        if ( preg_match( "/SELECT current_number FROM `[^`]+` WHERE doc_type = '([^']+)'/i", $query, $m ) ) {
            return $this->tables['wp_sb_document_sequences'][ $m[1] ]['current_number'] ?? null;
        }

        // Pemilik barcode produk (ProductRepository::assert_barcode_available, Tema 8)
        if ( preg_match( "/SELECT id FROM [`]?wp_sb_products[`]? WHERE barcode = '([^']+)' AND id <> (\d+)/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_products'] as $p ) {
                if ( ( $p['barcode'] ?? null ) === $m[1] && (int) ( $p['id'] ?? 0 ) !== (int) $m[2] ) {
                    return $p['id'];
                }
            }
            return null;
        }

        // Product base_unit_id
        if ( preg_match( "/SELECT base_unit_id FROM [`]?wp_sb_products[`]? WHERE id = (\d+)/i", $query, $m ) ) {
            $id = (int) $m[1];
            foreach ( $this->tables['wp_sb_products'] as $p ) {
                if ( (int) ( $p['id'] ?? 0 ) === $id ) {
                    return $p['base_unit_id'] ?? null;
                }
            }
            return $this->tables['wp_sb_products'][ $id ]['base_unit_id'] ?? null;
        }

        // Product SKU
        if ( preg_match( "/SELECT sku FROM [`]?wp_sb_products[`]? WHERE id = (\d+)/i", $query, $m ) ) {
            $id = (int) $m[1];
            foreach ( $this->tables['wp_sb_products'] as $p ) {
                if ( (int) ( $p['id'] ?? 0 ) === $id ) {
                    return $p['sku'] ?? null;
                }
            }
            return $this->tables['wp_sb_products'][ $id ]['sku'] ?? null;
        }

        // Employee by employee_code (EmployeeRepository::create) — harus
        // sebelum handler generik code karena kolomnya employee_code.
        if ( preg_match( "/SELECT id FROM [`]?wp_sb_employees[`]? WHERE employee_code = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( ( $row['employee_code'] ?? '' ) === $m[1] ) {
                    return $row['id'];
                }
            }
            return null;
        }

        // Employee by nik (EmployeeRepository::create/update)
        if ( preg_match( "/SELECT id FROM [`]?wp_sb_employees[`]? WHERE nik = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( ( $row['nik'] ?? '' ) === $m[1] ) {
                    return $row['id'];
                }
            }
            return null;
        }

        // Customer / Supplier code uniqueness check
        if ( preg_match( "/SELECT id FROM [`]?wp_(sb_[a-z_]+)[`]? WHERE code = '([^']+)'/is", $query, $m ) ) {
            $tbl  = 'wp_' . $m[1];
            $code = $m[2];
            foreach ( $this->tables[ $tbl ] ?? [] as $row ) {
                if ( ( $row['code'] ?? '' ) === $code ) {
                    return $row['id'];
                }
            }
            return null;
        }

        // Shift open uniqueness check
        if ( preg_match( "/SELECT id FROM [`]?wp_sb_cashier_shifts[`]?.*cashier_user_id = (\d+) AND warehouse_id = (\d+) AND status = 'open'/is", $query, $m ) ) {
            $cid = (int) $m[1];
            $wid = (int) $m[2];
            foreach ( $this->tables['wp_sb_cashier_shifts'] as $row ) {
                if ( (int) $row['cashier_user_id'] === $cid && (int) $row['warehouse_id'] === $wid && ( $row['status'] ?? '' ) === 'open' ) {
                    return $row['id'];
                }
            }
            return null;
        }

        // Unit ID by code
        if ( preg_match( "/SELECT id FROM `wp_sb_units` WHERE code = '([^']+)'/i", $query, $m ) ) {
            $code = $m[1];
            foreach ( $this->tables['wp_sb_units'] as $u ) {
                if ( ( $u['code'] ?? '' ) === $code ) {
                    return $u['id'];
                }
            }
            return null;
        }

        // Category ID by slug
        if ( preg_match( "/SELECT id FROM `wp_sb_categories` WHERE slug = '([^']+)'/i", $query, $m ) ) {
            $slug = $m[1];
            foreach ( $this->tables['wp_sb_categories'] as $c ) {
                if ( ( $c['slug'] ?? '' ) === $slug ) {
                    return $c['id'];
                }
            }
            return null;
        }

        // Warehouse ID by code
        if ( preg_match( "/SELECT id FROM `wp_sb_warehouses` WHERE code = '([^']+)'/i", $query, $m ) ) {
            $code = $m[1];
            foreach ( $this->tables['wp_sb_warehouses'] as $w ) {
                if ( ( $w['code'] ?? '' ) === $code ) {
                    return $w['id'];
                }
            }
            return null;
        }

        // Kendaraan by plat (VehicleRepository::create/update — duplikat plat)
        if ( preg_match( "/SELECT id FROM [`]?wp_sb_vehicles[`]? WHERE plate_no = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->tables['wp_sb_vehicles'] as $v ) {
                if ( ( $v['plate_no'] ?? '' ) === $m[1] ) {
                    return $v['id'];
                }
            }
            return null;
        }

        // Conversion ratio (multiplier)
        if ( preg_match( "/SELECT multiplier FROM [`]?wp_sb_unit_conversions[`]?.*from_unit_id = (\d+) AND to_unit_id = (\d+)/is", $query, $m ) ) {
            $from = (int) $m[1];
            $to   = (int) $m[2];
            foreach ( $this->tables['wp_sb_unit_conversions'] as $conv ) {
                if ( (int)$conv['from_unit_id'] === $from && (int)$conv['to_unit_id'] === $to ) {
                    return $conv['multiplier'];
                }
            }
            return null;
        }

        // Conversion existing check
        if ( preg_match( "/SELECT id FROM [`]?wp_sb_unit_conversions[`]?.*from_unit_id = (\d+) AND to_unit_id = (\d+)/is", $query, $m ) ) {
            $from = (int) $m[1];
            $to   = (int) $m[2];
            foreach ( $this->tables['wp_sb_unit_conversions'] as $conv ) {
                if ( (int)$conv['from_unit_id'] === $from && (int)$conv['to_unit_id'] === $to ) {
                    return $conv['id'];
                }
            }
            return null;
        }

        // Stock Balance qty
        if ( preg_match( "/SELECT qty FROM `wp_sb_stock_balances` WHERE product_id = (\d+) AND warehouse_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $wid = (int) $m[2];
            foreach ( $this->tables['wp_sb_stock_balances'] as $row ) {
                if ( (int)$row['product_id'] === $pid && (int)$row['warehouse_id'] === $wid ) {
                    return $row['qty'];
                }
            }
            return 0;
        }

        // Total stok satu produk di semua gudang (ProductRepository::
        // applyReceiptCost — bobot rata-rata bergerak, 0.17.11 Gel.2).
        if ( preg_match( "/SELECT COALESCE\(SUM\(qty\), 0\) FROM [`]?wp_sb_stock_balances[`]? WHERE product_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $sum = 0.0;
            foreach ( $this->tables['wp_sb_stock_balances'] as $row ) {
                if ( (int) $row['product_id'] === $pid ) {
                    $sum += (float) $row['qty'];
                }
            }
            return $sum;
        }

        // Stock moves value sum (0.17.21: rekonsiliasi nilai kartu)
        if ( preg_match( "/SELECT COALESCE\(SUM\(value_change\), 0\) FROM `wp_sb_stock_moves` WHERE product_id = (\d+) AND warehouse_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $wid = (int) $m[2];
            $sum = 0;
            foreach ( $this->tables['wp_sb_stock_moves'] as $row ) {
                if ( (int) $row['product_id'] === $pid && (int) $row['warehouse_id'] === $wid ) {
                    $sum += (int) ( $row['value_change'] ?? 0 );
                }
            }
            return $sum;
        }

        // Stock moves sum
        if ( preg_match( "/SELECT COALESCE\(SUM\(qty_change\), 0\) FROM `wp_sb_stock_moves` WHERE product_id = (\d+) AND warehouse_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $wid = (int) $m[2];
            $sum = 0.0;
            foreach ( $this->tables['wp_sb_stock_moves'] as $row ) {
                if ( (int)$row['product_id'] === $pid && (int)$row['warehouse_id'] === $wid ) {
                    $sum += (float) $row['qty_change'];
                }
            }
            return $sum;
        }

        return null;
    }

    public function get_col( string $query ): array {
        $this->queries[] = $query;

        // Satu kolom DISTINCT (Migration_023_Positions: nilai position
        // lama di sb_employees).
        if ( preg_match( "/SELECT DISTINCT ([a-z_]+) FROM [`]?wp_(sb_[a-z_]+)[`]?/i", $query, $m ) ) {
            $col  = $m[1];
            $tbl  = 'wp_' . $m[2];
            $vals = [];

            foreach ( $this->tables[ $tbl ] ?? [] as $row ) {
                $v = $row[ $col ] ?? null;

                if ( $v !== null && $v !== '' && ! in_array( $v, $vals, true ) ) {
                    $vals[] = $v;
                }
            }

            return $vals;
        }

        // Satu kolom dengan syarat kesetaraan sederhana
        // (Migration_023_Positions: user_id karyawan 'Marketing & Admin').
        if ( preg_match( "/SELECT ([a-z_]+) FROM [`]?wp_(sb_[a-z_]+)[`]? WHERE ([a-z_]+) = ('([^']*)'|(\\d+))/i", $query, $m ) ) {
            $col  = $m[1];
            $tbl  = 'wp_' . $m[2];
            $wcol = $m[3];
            $wval = ( $m[5] ?? '' ) !== '' ? $m[5] : ( $m[6] ?? '' );
            $vals = [];

            foreach ( $this->tables[ $tbl ] ?? [] as $row ) {
                if ( (string) ( $row[ $wcol ] ?? '' ) === (string) $wval ) {
                    $vals[] = $row[ $col ] ?? null;
                }
            }

            return $vals;
        }

        // Total stok produk (semua gudang): SUM(qty) saldo
        // (ProductRepository::applyReceiptCost — harga pokok rata-rata,
        // 0.17.11 Gel.2).
        if ( preg_match( "/SELECT COALESCE\(SUM\(qty\), 0\) FROM [`]?wp_sb_stock_balances[`]? WHERE product_id = (\\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $sum = 0.0;
            foreach ( $this->tables['wp_sb_stock_balances'] as $row ) {
                if ( (int) ( $row['product_id'] ?? 0 ) === $pid ) {
                    $sum += (float) ( $row['qty'] ?? 0 );
                }
            }
            return $sum;
        }

        // Satu kolom tanpa syarat (Migrator: SELECT version FROM
        // wp_sb_schema_versions ORDER BY id ASC, 0.17.14).
        if ( preg_match( "/SELECT ([a-z_]+) FROM [`]?wp_(sb_[a-z_]+)[`]?/i", $query, $m ) ) {
            $col = $m[1];
            $tbl = 'wp_' . $m[2];
            $vals = [];
            foreach ( $this->tables[ $tbl ] ?? [] as $row ) {
                $vals[] = $row[ $col ] ?? null;
            }
            return $vals;
        }

        return [];
    }

    public function get_results( string $query, string $output = 'OBJECT' ): array {
        $this->queries[] = $query;

        // Kandidat halaman by slug (PageManager audit B, termasuk trash)
        if ( preg_match( "/FROM [`]?wp_posts[`]? WHERE post_name = '([^']+)' AND post_type = 'page'/i", $query, $m ) ) {
            $rows = [];
            foreach ( $GLOBALS['_mock_posts'] ?? [] as $post ) {
                if ( ( $post['post_name'] ?? '' ) === $m[1] && ( $post['post_type'] ?? 'page' ) === 'page' ) {
                    $rows[] = $output === 'ARRAY_A' ? $post : (object) $post;
                }
            }
            return $rows;
        }

        // Cek duplikat Migration_036 (unique baru): GROUP BY ... HAVING COUNT(*) > 1
        if ( str_contains( $query, 'AS dup_key' ) ) {
            $specs = [
                'wp_sb_products' => [ 'barcode' ],
                'wp_sb_unit_conversions' => [ 'product_id', 'from_unit_id', 'to_unit_id' ],
                'wp_sb_stock_opname_items' => [ 'opname_id', 'product_id' ],
                'wp_sb_delivery_note_items' => [ 'delivery_note_id', 'sale_item_id' ],
            ];
            foreach ( $specs as $table => $cols ) {
                if ( ! str_contains( $query, $table ) ) { continue; }
                $counts = [];
                foreach ( $this->tables[ $table ] ?? [] as $row ) {
                    $parts = [];
                    $skip = false;
                    foreach ( $cols as $col ) {
                        if ( ( $row[ $col ] ?? null ) === null ) { $skip = true; break; }
                        $parts[] = (string) $row[ $col ];
                    }
                    if ( $skip ) { continue; }
                    $key = implode( ':', $parts );
                    $counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
                }
                $rows = [];
                foreach ( $counts as $key => $count ) {
                    if ( $count > 1 ) { $rows[] = [ 'dup_key' => $key, 'dup_count' => $count ]; }
                }
                return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
            }
            return [];
        }

        // Agregasi laporan keuangan di SQL (ReportService, Tema 8
        // 0.17.36): GROUP BY account_id (saldo mentah) dan GROUP BY
        // ref_type untuk arus kas Kas/Bank.
        if ( str_contains( $query, 'wp_sb_journal_lines' ) && str_contains( $query, 'GROUP BY l.account_id' ) ) {
            $from = preg_match( "/j\.journal_date >= '([^']+)'/", $query, $fm ) ? $fm[1] : null;
            $to   = preg_match( "/j\.journal_date <= '([^']+)'/", $query, $tm ) ? $tm[1] : null;
            preg_match_all( "/j\.ref_type <> '([^']+)'/", $query, $excl );
            $agg = [];
            foreach ( $this->tables['wp_sb_journal_lines'] as $line ) {
                $j = $this->tables['wp_sb_journals'][ (int) $line['journal_id'] ] ?? null;
                if ( $j === null ) { continue; }
                if ( $from !== null && (string) $j['journal_date'] < $from ) { continue; }
                if ( $to !== null && (string) $j['journal_date'] > $to ) { continue; }
                if ( in_array( (string) $j['ref_type'], $excl[1], true ) ) { continue; }
                $aid = (int) $line['account_id'];
                $agg[ $aid ] = ( $agg[ $aid ] ?? 0 ) + (int) $line['debit'] - (int) $line['credit'];
            }
            $rows = [];
            foreach ( $agg as $aid => $balance ) {
                $rows[] = [ 'account_id' => $aid, 'balance' => $balance ];
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }
        if ( str_contains( $query, 'wp_sb_journal_lines' ) && str_contains( $query, 'GROUP BY j.ref_type' ) ) {
            $from = preg_match( "/j\.journal_date >= '([^']+)'/", $query, $fm ) ? $fm[1] : null;
            $to   = preg_match( "/j\.journal_date <= '([^']+)'/", $query, $tm ) ? $tm[1] : null;
            $ids  = [];
            if ( preg_match( '/l\.account_id IN \(([0-9,]+)\)/', $query, $im ) ) {
                $ids = array_map( 'intval', explode( ',', $im[1] ) );
            }
            $groups = [];
            foreach ( $this->tables['wp_sb_journal_lines'] as $line ) {
                if ( ! in_array( (int) $line['account_id'], $ids, true ) ) { continue; }
                $j = $this->tables['wp_sb_journals'][ (int) $line['journal_id'] ] ?? null;
                if ( $j === null ) { continue; }
                if ( $from !== null && (string) $j['journal_date'] < $from ) { continue; }
                if ( $to !== null && (string) $j['journal_date'] > $to ) { continue; }
                $rt = (string) $j['ref_type'];
                if ( ! isset( $groups[ $rt ] ) ) { $groups[ $rt ] = [ 'ref_type' => $rt, 'inflow' => 0, 'outflow' => 0 ]; }
                $groups[ $rt ]['inflow']  += (int) $line['debit'];
                $groups[ $rt ]['outflow'] += (int) $line['credit'];
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, array_values( $groups ) );
        }

        // Buku besar akun: baris jurnal JOIN header jurnal (CashBankService::getLedger)
        if ( preg_match( "/FROM [`]?wp_sb_journal_lines[`]? l\b.*JOIN [`]?wp_sb_journals[`]?.*l\.account_id = (\d+)/is", $query, $m ) ) {
            $aid  = (int) $m[1];
            $from = null;
            $to   = null;
            if ( preg_match( "/j\.journal_date >= '([^']+)'/", $query, $fm ) ) {
                $from = $fm[1];
            }
            if ( preg_match( "/j\.journal_date <= '([^']+)'/", $query, $tm ) ) {
                $to = $tm[1];
            }
            $rows = [];
            foreach ( $this->tables['wp_sb_journal_lines'] as $line ) {
                if ( (int) $line['account_id'] !== $aid ) {
                    continue;
                }
                $j = $this->tables['wp_sb_journals'][ (int) $line['journal_id'] ] ?? null;
                if ( $j === null ) {
                    continue;
                }
                if ( $from !== null && (string) $j['journal_date'] < $from ) {
                    continue;
                }
                if ( $to !== null && (string) $j['journal_date'] > $to ) {
                    continue;
                }
                $rows[] = [
                    'line_id'     => $line['id'],
                    'journal_id'  => $line['journal_id'],
                    'account_id'  => $line['account_id'],
                    'debit'       => $line['debit'],
                    'credit'      => $line['credit'],
                    'journal_date' => $j['journal_date'],
                    'journal_no'  => $j['journal_no'],
                    'description' => $j['description'] ?? null,
                    'ref_type'    => $j['ref_type'],
                ];
            }
            usort( $rows, fn( $a, $b ) => [ $a['journal_date'], (int) $a['journal_id'], (int) $a['line_id'] ] <=> [ $b['journal_date'], (int) $b['journal_id'], (int) $b['line_id'] ] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar jurnal biaya operasional by ref_type (ExpenseService::listExpenses)
        if ( preg_match( "/FROM [`]?wp_sb_journals[`]? WHERE ref_type = '([^']+)' ORDER BY journal_date DESC/i", $query, $m ) ) {
            $rows = array_values( array_filter( $this->tables['wp_sb_journals'], fn( $j ) => ( $j['ref_type'] ?? '' ) === $m[1] ) );
            usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, 0, (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Baris jurnal by journal_id (JournalService::getLines)
        if ( preg_match( "/FROM [`]?wp_sb_journal_lines[`]? WHERE journal_id = (\d+)/i", $query, $m ) ) {
            $jid = (int) $m[1];
            $lines = [];
            foreach ( $this->tables['wp_sb_journal_lines'] as $line ) {
                if ( (int) $line['journal_id'] === $jid ) {
                    $lines[] = $output === 'ARRAY_A' ? $line : (object) $line;
                }
            }
            usort( $lines, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $lines;
        }

        // Daftar jurnal terbaru dulu (JournalService::listJournals)
        if ( preg_match( "/FROM [`]?wp_sb_journals[`]? ORDER BY journal_date DESC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_journals'] );
            usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, 0, (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar penutupan periode urut period_end (PeriodService::getCloses)
        if ( preg_match( "/FROM [`]?wp_sb_period_closes[`]? ORDER BY period_end ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_period_closes'] );
            usort( $rows, fn( $a, $b ) => strcmp( (string) $a['period_end'], (string) $b['period_end'] ) );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar akun bagan akun urut code (JournalService::listAccounts)
        if ( preg_match( "/FROM [`]?wp_sb_accounts[`]?/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_accounts'] );
            if ( str_contains( $query, 'is_active = 1' ) ) {
                $rows = array_values( array_filter( $rows, fn( $r ) => (int) ( $r['is_active'] ?? 1 ) === 1 ) );
            }
            if ( str_contains( $query, "type IN ('revenue', 'expense')" ) ) {
                $rows = array_values( array_filter( $rows, fn( $r ) => in_array( $r['type'] ?? '', [ 'revenue', 'expense' ], true ) ) );
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) $a['code'], (string) $b['code'] ) );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar stock opname + nama gudang (UI opname 0.17.52:
        // StockOpnameService::list_opnames)
        if ( preg_match( "/FROM [`]?wp_sb_stock_opnames[`]? o\b.*?ORDER BY o\.id DESC/is", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_stock_opnames'] );
            foreach ( $rows as &$row ) {
                $row['warehouse_name'] = $this->tables['wp_sb_warehouses'][ $row['warehouse_id'] ]['name'] ?? null;
            }
            unset( $row );
            usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, 0, (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Baris opname + SKU/nama barang (UI opname 0.17.52:
        // StockOpnameService::items_for)
        if ( preg_match( "/FROM [`]?wp_sb_stock_opname_items[`]? i\b.*?WHERE i\.opname_id = (\d+)/is", $query, $m ) ) {
            $op_id = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_stock_opname_items'] as $item ) {
                if ( (int) $item['opname_id'] === $op_id ) {
                    $prod = $this->tables['wp_sb_products'][ $item['product_id'] ] ?? [];
                    $item['sku'] = $prod['sku'] ?? null;
                    $item['product_name'] = $prod['name'] ?? null;
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            usort( $items, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $items;
        }

        // Stock Opname Items
        if ( preg_match( "/FROM `wp_sb_stock_opname_items` WHERE opname_id = (\d+)/i", $query, $m ) ) {
            $op_id = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_stock_opname_items'] as $item ) {
                if ( (int)$item['opname_id'] === $op_id ) {
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            return $items;
        }

        // Sale Items (JOIN produk & satuan, seperti SaleService::getItems)
        if ( preg_match( "/FROM [`]?wp_sb_sale_items[`]? i\\b.*?WHERE i\\.sale_id = (\\d+)/is", $query, $m ) ) {
            $sid = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_sale_items'] as $item ) {
                if ( (int) $item['sale_id'] === $sid ) {
                    $p = $this->tables['wp_sb_products'][ $item['product_id'] ] ?? [];
                    $u = $this->tables['wp_sb_units'][ $item['unit_id'] ] ?? [];
                    $item['product_name']         = $p['name'] ?? null;
                    $item['product_sku']          = $p['sku'] ?? null;
                    $item['product_thickness_mm'] = $p['thickness_mm'] ?? null;
                    $item['unit_name']            = $u['name'] ?? null;
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            return $items;
        }

        // Delivery Note Items (JOIN produk & satuan, seperti SaleService::getItems)
        // — dipakai DeliveryNoteService::getItems (0.17.11 Gel.4).
        if ( preg_match( "/FROM [`]?wp_sb_delivery_note_items[`]? i\\b.*?WHERE i\\.delivery_note_id = (\\d+)/is", $query, $m ) ) {
            $nid = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_delivery_note_items'] as $item ) {
                if ( (int) $item['delivery_note_id'] === $nid ) {
                    $p = $this->tables['wp_sb_products'][ $item['product_id'] ] ?? [];
                    $u = $this->tables['wp_sb_units'][ $item['unit_id'] ] ?? [];
                    $item['product_name']         = $p['name'] ?? null;
                    $item['product_sku']          = $p['sku'] ?? null;
                    $item['product_thickness_mm'] = $p['thickness_mm'] ?? null;
                    $item['unit_name']            = $u['name'] ?? null;
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            usort( $items, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $items;
        }

        // Sale Return Items (JOIN produk & satuan, seperti SaleService::getItems)
        if ( preg_match( "/FROM [`]?wp_sb_sale_return_items[`]? i\\b.*?WHERE i\\.return_id = (\\d+)/is", $query, $m ) ) {
            $rid = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_sale_return_items'] as $item ) {
                if ( (int) $item['return_id'] === $rid ) {
                    $p = $this->tables['wp_sb_products'][ $item['product_id'] ] ?? [];
                    $u = $this->tables['wp_sb_units'][ $item['unit_id'] ] ?? [];
                    $item['product_name']         = $p['name'] ?? null;
                    $item['product_sku']          = $p['sku'] ?? null;
                    $item['product_thickness_mm'] = $p['thickness_mm'] ?? null;
                    $item['unit_name']            = $u['name'] ?? null;
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            return $items;
        }

        // Daftar retur satu penjualan, terbaru dulu (SaleReturnService::listBySale)
        if ( preg_match( "/FROM [`]?wp_sb_sale_returns[`]? WHERE sale_id = (\\d+) ORDER BY id DESC/i", $query, $m ) ) {
            $sid = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_sale_returns'] as $row ) {
                if ( (int) $row['sale_id'] === $sid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $b )['id'] <=> (int) ( (array) $a )['id'] );
            return $rows;
        }

        // Purchase Order Items (JOIN produk & satuan, seperti SaleService::getItems)
        if ( preg_match( "/FROM [`]?wp_sb_purchase_items[`]? i\b.*?WHERE i\.po_id = (\d+)/is", $query, $m ) ) {
            $pid = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_purchase_items'] as $item ) {
                if ( (int) $item['po_id'] === $pid ) {
                    $p = $this->tables['wp_sb_products'][ $item['product_id'] ] ?? [];
                    $u = $this->tables['wp_sb_units'][ $item['unit_id'] ] ?? [];
                    $item['product_name'] = $p['name'] ?? null;
                    $item['product_sku']  = $p['sku'] ?? null;
                    $item['unit_name']    = $u['name'] ?? null;
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            return $items;
        }

        // Goods Receipts by PO
        if ( preg_match( "/FROM [`]?wp_sb_goods_receipts[`]? WHERE po_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $receipts = [];
            foreach ( $this->tables['wp_sb_goods_receipts'] as $r ) {
                if ( (int) $r['po_id'] === $pid ) {
                    $receipts[] = $output === 'ARRAY_A' ? $r : (object) $r;
                }
            }
            return $receipts;
        }

        // Goods Receipt Items (JOIN produk)
        if ( preg_match( "/FROM [`]?wp_sb_goods_receipt_items[`]? i\b.*?WHERE i\.receipt_id = (\d+)/is", $query, $m ) ) {
            $rid = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_goods_receipt_items'] as $item ) {
                if ( (int) $item['receipt_id'] === $rid ) {
                    $p = $this->tables['wp_sb_products'][ $item['product_id'] ] ?? [];
                    $item['product_name'] = $p['name'] ?? null;
                    $item['product_sku']  = $p['sku'] ?? null;
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            return $items;
        }

        // Baris tanda terima per baris PO (GoodsReceiptService::
        // receivedNetForLine — nilai bersih yang sudah diterima,
        // 0.17.11 Gel.2).
        if ( preg_match( "/FROM [`]?wp_sb_goods_receipt_items[`]? WHERE po_item_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $items = [];
            foreach ( $this->tables['wp_sb_goods_receipt_items'] as $item ) {
                if ( (int) $item['po_item_id'] === $pid ) {
                    $items[] = $output === 'ARRAY_A' ? $item : (object) $item;
                }
            }
            return $items;
        }

        // Supplier Payments by PO
        if ( preg_match( "/FROM [`]?wp_sb_supplier_payments[`]? WHERE purchase_order_id = (\d+)/i", $query, $m ) ) {
            $pid = (int) $m[1];
            $payments = [];
            foreach ( $this->tables['wp_sb_supplier_payments'] as $p ) {
                if ( (int) $p['purchase_order_id'] === $pid ) {
                    $payments[] = $output === 'ARRAY_A' ? $p : (object) $p;
                }
            }
            return $payments;
        }

        // All Supplier Payments (terbaru dulu)
        if ( preg_match( "/FROM [`]?wp_sb_supplier_payments[`]? ORDER BY payment_date DESC/i", $query, $m ) ) {
            $payments = array_values( $this->tables['wp_sb_supplier_payments'] );
            usort( $payments, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            return array_map( fn( $p ) => $output === 'ARRAY_A' ? $p : (object) $p, $payments );
        }

        // All Purchase Orders (untuk daftar hutang)
        if ( preg_match( "/FROM [`]?wp_sb_purchase_orders[`]? ORDER BY po_date ASC/i", $query, $m ) ) {
            $list = array_values( $this->tables['wp_sb_purchase_orders'] );
            return array_map( fn( $p ) => $output === 'ARRAY_A' ? $p : (object) $p, $list );
        }

        // Daftar PO terbaru dulu (PurchasingFrontend::list_pos / PurchasingAdmin)
        if ( preg_match( "/FROM [`]?wp_sb_purchase_orders[`]? ORDER BY po_date DESC/i", $query, $m ) ) {
            $list = array_values( $this->tables['wp_sb_purchase_orders'] );
            usort( $list, fn( $a, $b ) => [ (string) $b['po_date'], (int) $b['id'] ] <=> [ (string) $a['po_date'], (int) $a['id'] ] );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $list = array_slice( $list, 0, (int) $lm[1] );
            }
            return array_map( fn( $p ) => $output === 'ARRAY_A' ? $p : (object) $p, $list );
        }

        // Daftar gudang aktif (StockFrontend::warehouses / PosFrontend)
        if ( preg_match( "/FROM [`]?wp_sb_warehouses[`]? WHERE is_active = 1 ORDER BY id ASC/i", $query, $m ) ) {
            $list = [];
            foreach ( $this->tables['wp_sb_warehouses'] as $w ) {
                if ( (int) ( $w['is_active'] ?? 1 ) === 1 ) {
                    $list[] = $w;
                }
            }
            usort( $list, fn( $a, $b ) => (int) $a['id'] <=> (int) $b['id'] );
            return array_map( fn( $w ) => $output === 'ARRAY_A' ? $w : (object) $w, $list );
        }

        // Plat semua kendaraan (0.17.21: cek duplikat ternormalisasi)
        if ( preg_match( "/SELECT id, plate_no FROM [`]?wp_sb_vehicles[`]?$/i", trim( $query ) ) ) {
            $rows = array_values( $this->tables['wp_sb_vehicles'] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar kendaraan, urut nama (VehicleRepository::list)
        if ( preg_match( "/FROM [`]?wp_sb_vehicles[`]? ORDER BY name ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_vehicles'] );
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Saldo stok per gudang gabungan produk/satuan/gudang (StockFrontend::stock_balances)
        if ( preg_match( "/FROM [`]?wp_sb_stock_balances[`]? b\\b/is", $query, $m ) ) {
            $warehouse_id = 0;
            if ( preg_match( "/b\\.warehouse_id = (\\d+)/", $query, $wm ) ) {
                $warehouse_id = (int) $wm[1];
            }
            $rows = [];
            foreach ( $this->tables['wp_sb_stock_balances'] as $b ) {
                if ( $warehouse_id > 0 && (int) $b['warehouse_id'] !== $warehouse_id ) {
                    continue;
                }
                $p = $this->tables['wp_sb_products'][ (int) $b['product_id'] ] ?? null;
                $w = $this->tables['wp_sb_warehouses'][ (int) $b['warehouse_id'] ] ?? null;
                $rows[] = [
                    'product_id'     => $b['product_id'],
                    'warehouse_id'   => $b['warehouse_id'],
                    'qty'            => $b['qty'],
                    'sku'            => $p['sku'] ?? null,
                    'product_name'   => $p['name'] ?? null,
                    'thickness_mm'   => $p['thickness_mm'] ?? null,
                    'min_stock'      => $p['min_stock'] ?? null,
                    'unit_code'      => isset( $p['base_unit_id'] ) ? ( $this->tables['wp_sb_units'][ (int) $p['base_unit_id'] ]['code'] ?? null ) : null,
                    'warehouse_name' => $w['name'] ?? null,
                ];
            }
            usort( $rows, fn( $a, $b ) => [ (string) $a['warehouse_name'], (string) $a['product_name'] ] <=> [ (string) $b['warehouse_name'], (string) $b['product_name'] ] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Kartu stok gabungan produk/gudang (StockFrontend::recent_moves / InventoryAdmin)
        if ( preg_match( "/FROM [`]?wp_sb_stock_moves[`]? m\\b/is", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_stock_moves'] as $mv ) {
                $p   = $this->tables['wp_sb_products'][ (int) $mv['product_id'] ] ?? null;
                $w   = $this->tables['wp_sb_warehouses'][ (int) $mv['warehouse_id'] ] ?? null;
                $row = $mv;
                $row['sku']            = $p['sku'] ?? null;
                $row['product_name']   = $p['name'] ?? null;
                $row['warehouse_name'] = $w['name'] ?? null;
                $rows[] = $row;
            }
            usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, 0, (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Surat jalan aktif satu penjualan, tertua dulu (DeliveryNoteService::listActiveBySale)
        // — dipakai findActiveBySale (0.17.11 Gel.4: bisa lebih dari satu SJ aktif).
        if ( preg_match( "/FROM [`]?wp_sb_delivery_notes[`]? WHERE sale_id = (\\d+) AND status = '([^']+)' ORDER BY id ASC/i", $query, $m ) ) {
            $sid    = (int) $m[1];
            $status = $m[2];
            $rows = [];
            foreach ( $this->tables['wp_sb_delivery_notes'] as $row ) {
                if ( (int) $row['sale_id'] === $sid && ( $row['status'] ?? '' ) === $status ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $rows;
        }

        // Surat jalan satu penjualan, terbaru dulu (DeliveryNoteService::listBySale)
        if ( preg_match( "/FROM [`]?wp_sb_delivery_notes[`]? WHERE sale_id = (\d+) ORDER BY id DESC/i", $query, $m ) ) {
            $sid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_delivery_notes'] as $row ) {
                if ( (int) $row['sale_id'] === $sid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $b )['id'] <=> (int) ( (array) $a )['id'] );
            return $rows;
        }

        // Daftar surat jalan terbaru dulu (DeliveryNoteService::list)
        if ( preg_match( "/FROM [`]?wp_sb_delivery_notes[`]? ORDER BY id DESC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_delivery_notes'] );
            usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            $offset = 0;
            if ( preg_match( "/OFFSET (\d+)/i", $query, $om ) ) {
                $offset = (int) $om[1];
            }
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, $offset, (int) $lm[1] );
            } elseif ( $offset > 0 ) {
                $rows = array_slice( $rows, $offset );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Payments
        if ( preg_match( "/FROM [`]?wp_sb_payments[`]? WHERE sale_id = (\d+)/i", $query, $m ) ) {
            $sid = (int) $m[1];
            $payments = [];
            foreach ( $this->tables['wp_sb_payments'] as $p ) {
                if ( (int) $p['sale_id'] === $sid ) {
                    $payments[] = $output === 'ARRAY_A' ? $p : (object) $p;
                }
            }
            return $payments;
        }

        // Paparan piutang pelanggan (DeliveryNoteService::otherOpenExposure, T-02 0.17.23)
        if ( preg_match( "/SELECT id, grand_total, paid_amount FROM [`]?wp_sb_sales[`]? WHERE customer_id = (\d+) AND status = 'terbit'/i", $query, $m ) ) {
            $cid = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_sales'] as $sale ) {
                if ( (int) ( $sale['customer_id'] ?? 0 ) === $cid && ( $sale['status'] ?? '' ) === 'terbit' ) {
                    $rows[] = $output === 'ARRAY_A' ? $sale : (object) $sale;
                }
            }
            return $rows;
        }

        // Umur Piutang: penjualan terbit yang belum lunas (JOIN pelanggan).
        if ( preg_match( "/FROM [`]?wp_sb_sales[`]? s\\b.*?WHERE s\\.status = 'terbit'/is", $query, $m ) ) {
            $customer_id = null;
            if ( preg_match( "/s\\.customer_id = (\\d+)/", $query, $cm ) ) {
                $customer_id = (int) $cm[1];
            }
            $rows = [];
            foreach ( $this->tables['wp_sb_sales'] as $sale ) {
                if ( ( $sale['status'] ?? '' ) !== 'terbit' ) {
                    continue;
                }
                if ( (int) ( $sale['paid_amount'] ?? 0 ) >= (int) ( $sale['grand_total'] ?? 0 ) ) {
                    continue;
                }
                if ( $customer_id !== null && (int) ( $sale['customer_id'] ?? 0 ) !== $customer_id ) {
                    continue;
                }
                $sale['customer_name'] = $this->tables['wp_sb_customers'][ $sale['customer_id'] ]['name'] ?? null;
                $rows[] = $output === 'ARRAY_A' ? $sale : (object) $sale;
            }
            usort( $rows, static function ( $a, $b ) {
                $a = (array) $a;
                $b = (array) $b;
                return [ $a['sale_date'], $a['id'] ] <=> [ $b['sale_date'], $b['id'] ];
            } );
            return $rows;
        }

        // Daftar karyawan aktif, urut nama (EmployeeRepository::list)
        if ( preg_match( "/FROM [`]?wp_sb_employees[`]?\s+WHERE\s+is_active\s*=\s*1/is", $query, $m ) ) {
            $search = null;
            if ( preg_match( "/LIKE '%([^%]*)%'/", $query, $lm ) ) {
                $search = $lm[1];
            }
            $rows = [];
            foreach ( $this->tables['wp_sb_employees'] as $row ) {
                if ( (int) ( $row['is_active'] ?? 1 ) !== 1 ) {
                    continue;
                }
                if ( $search !== null && $search !== '' ) {
                    $hay_name = stripos( (string) ( $row['name'] ?? '' ), $search ) !== false;
                    $hay_code = stripos( (string) ( $row['employee_code'] ?? '' ), $search ) !== false;
                    if ( ! $hay_name && ! $hay_code ) {
                        continue;
                    }
                }
                $rows[] = $row;
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
            $limit  = null;
            $offset = 0;
            if ( preg_match( "/LIMIT (\d+) OFFSET (\d+)/i", $query, $lm ) ) {
                $limit  = (int) $lm[1];
                $offset = (int) $lm[2];
            } elseif ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $limit = (int) $lm[1];
            }
            if ( $limit !== null ) {
                $rows = array_slice( $rows, $offset, $limit );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Stok menipis: produk aktif min_stock > 0 dengan total saldo
        // semua gudang <= min_stock (DashboardFrontend::low_stock_products)
        if ( preg_match( "/FROM [`]?wp_sb_products[`]? p\\s+LEFT JOIN [`]?wp_sb_stock_balances/i", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_products'] as $p ) {
                if ( (int) ( $p['is_active'] ?? 1 ) !== 1 || (float) ( $p['min_stock'] ?? 0 ) <= 0 ) {
                    continue;
                }
                $tot = 0.0;
                foreach ( $this->tables['wp_sb_stock_balances'] as $b ) {
                    if ( (int) $b['product_id'] === (int) $p['id'] ) {
                        $tot += (float) $b['qty'];
                    }
                }
                if ( $tot > (float) $p['min_stock'] ) {
                    continue;
                }
                $rows[] = [
                    'id'          => $p['id'],
                    'sku'         => $p['sku'] ?? null,
                    'name'        => $p['name'] ?? null,
                    'min_stock'   => $p['min_stock'],
                    'total_stock' => $tot,
                ];
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) $a['name'], (string) $b['name'] ) );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, 0, (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Penjualan per shift (ShiftService::summaryFor, B5 0.17.48)
        if ( preg_match( "/FROM [`]?wp_sb_sales[`]? WHERE shift_id = (\d+)/i", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_sales'] as $sale ) {
                if ( (int) ( $sale['shift_id'] ?? 0 ) === (int) $m[1] ) { $rows[] = $sale; }
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Penjualan meja kasir shift_id NULL (ShiftService audit B)
        if ( preg_match( "/FROM [`]?wp_sb_sales[`]? WHERE shift_id IS NULL/i", $query ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_sales'] as $sale ) {
                if ( ! isset( $sale['shift_id'] ) || $sale['shift_id'] === null ) { $rows[] = $sale; }
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar penjualan terbaru dulu (SalesFrontend::list_sales /
        // pola SalesAdmin::pageSaleList)
        if ( preg_match( "/FROM [`]?wp_sb_sales[`]? ORDER BY created_at DESC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_sales'] );
            usort( $rows, fn( $a, $b ) => (int) $b['id'] <=> (int) $a['id'] );
            if ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, 0, (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // All Products
        if ( str_contains( $query, 'FROM `wp_sb_products` p' ) ) {
            $list = [];
            foreach ( $this->tables['wp_sb_products'] as $p ) {
                $p['category_name'] = $this->tables['wp_sb_categories'][ $p['category_id'] ]['name'] ?? null;
                $p['unit_code'] = $this->tables['wp_sb_units'][ $p['base_unit_id'] ]['code'] ?? null;
                $p['unit_name'] = $this->tables['wp_sb_units'][ $p['base_unit_id'] ]['name'] ?? null;
                $tot = 0.0;
                foreach ( $this->tables['wp_sb_stock_balances'] as $b ) {
                    if ( (int)$b['product_id'] === (int)$p['id'] ) {
                        $tot += (float) $b['qty'];
                    }
                }
                $p['total_stock'] = $tot;
                $list[] = $output === 'ARRAY_A' ? $p : (object) $p;
            }
            return $list;
        }

        // Absensi satu karyawan dalam rentang tanggal
        // (AttendanceService::listMonthAttendances / decideLeave).
        if ( preg_match( "/FROM [`]?wp_sb_attendances[`]? WHERE employee_id = (\d+) AND work_date >= '([^']+)' AND work_date <= '([^']+)'/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $from = $m[2];
            $to   = $m[3];
            $rows = [];
            foreach ( $this->tables['wp_sb_attendances'] as $row ) {
                if ( (int) $row['employee_id'] === $eid && (string) $row['work_date'] >= $from && (string) $row['work_date'] <= $to ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( (array) $a )['work_date'], (string) ( (array) $b )['work_date'] ) );
            return $rows;
        }

        // Daftar absensi semua karyawan pada satu tanggal (AttendanceService::listDay).
        if ( preg_match( "/FROM [`]?wp_sb_attendances[`]? WHERE work_date = '([^']+)'/i", $query, $m ) ) {
            $date = $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_attendances'] as $row ) {
                if ( (string) $row['work_date'] === $date ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['employee_id'] <=> (int) ( (array) $b )['employee_id'] );
            return $rows;
        }

        // Cuti yang disetujui untuk satu karyawan yang bersinggungan dengan
        // rentang tanggal (AttendanceService::listApprovedLeavesForMonth).
        if ( preg_match( "/FROM [`]?wp_sb_leaves[`]? WHERE employee_id = (\d+) AND status = 'disetujui' AND start_date <= '([^']+)' AND end_date >= '([^']+)'/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $to   = $m[2];
            $from = $m[3];
            $rows = [];
            foreach ( $this->tables['wp_sb_leaves'] as $row ) {
                if ( (int) $row['employee_id'] === $eid && ( $row['status'] ?? '' ) === 'disetujui' && (string) $row['start_date'] <= $to && (string) $row['end_date'] >= $from ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( (array) $a )['start_date'], (string) ( (array) $b )['start_date'] ) );
            return $rows;
        }

        // Daftar pengajuan izin/cuti per status (AttendanceService::listLeaves).
        if ( preg_match( "/FROM [`]?wp_sb_leaves[`]? WHERE status = '([^']+)'/i", $query, $m ) ) {
            $status = $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_leaves'] as $row ) {
                if ( ( $row['status'] ?? '' ) === $status ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $a )['start_date'], (int) ( (array) $a )['id'] ] <=> [ (string) ( (array) $b )['start_date'], (int) ( (array) $b )['id'] ] );
            return $rows;
        }

        // Daftar semua pengajuan izin/cuti (AttendanceService::listLeaves).
        if ( preg_match( "/FROM [`]?wp_sb_leaves[`]? ORDER BY start_date ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_leaves'] );
            usort( $rows, fn( $a, $b ) => [ (string) $a['start_date'], (int) $a['id'] ] <=> [ (string) $b['start_date'], (int) $b['id'] ] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar barcode urut nama (BarcodeService::list).
        if ( preg_match( "/FROM [`]?wp_sb_barcodes[`]? ORDER BY name ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_barcodes'] );
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Laporan absensi dengan filter (AttendanceService::listReport).
        if ( str_contains( $query, 'wp_sb_attendances' ) && str_contains( $query, 'ORDER BY work_date DESC' ) ) {
            $from = null;
            $to   = null;
            $eid  = null;
            if ( preg_match( "/work_date >= '([^']+)'/", $query, $fm ) ) {
                $from = $fm[1];
            }
            if ( preg_match( "/work_date <= '([^']+)'/", $query, $tm ) ) {
                $to = $tm[1];
            }
            if ( preg_match( "/employee_id = (\d+)/", $query, $em ) ) {
                $eid = (int) $em[1];
            }
            $rows = [];
            foreach ( $this->tables['wp_sb_attendances'] as $row ) {
                if ( $from !== null && (string) $row['work_date'] < $from ) {
                    continue;
                }
                if ( $to !== null && (string) $row['work_date'] > $to ) {
                    continue;
                }
                if ( $eid !== null && (int) $row['employee_id'] !== $eid ) {
                    continue;
                }
                $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $b )['work_date'], (int) ( (array) $a )['employee_id'] ] <=> [ (string) ( (array) $a )['work_date'], (int) ( (array) $b )['employee_id'] ] );
            return $rows;
        }

        // ── Payroll (Sprint 6 Fase 3) ──────────────────────────────────────

        // Daftar periode gaji, terbaru dulu (PayrollService::listPeriods).
        if ( preg_match( "/FROM [`]?wp_sb_payroll_periods[`]? ORDER BY period DESC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_payroll_periods'] );
            usort( $rows, fn( $a, $b ) => strcmp( (string) $b['period'], (string) $a['period'] ) );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Item gaji satu periode (PayrollService::listItems).
        if ( preg_match( "/FROM [`]?wp_sb_payroll_items[`]? WHERE period_id = (\d+)/i", $query, $m ) ) {
            $pid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_payroll_items'] as $row ) {
                if ( (int) $row['period_id'] === $pid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( (array) $a )['name'], (string) ( (array) $b )['name'] ) );
            return $rows;
        }

        // Jejak kasbon yang dipotong pada satu item gaji
        // (PayrollService::reverseItemAdvances / finalizeItemTotals).
        if ( preg_match( "/FROM [`]?wp_sb_payroll_item_advances[`]? WHERE item_id = (\d+)/i", $query, $m ) ) {
            $iid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_payroll_item_advances'] as $row ) {
                if ( (int) $row['item_id'] === $iid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $rows;
        }

        // Kasbon yang bisa dipotong untuk satu karyawan: status disetujui
        // atau dipotong, urut pengajuan tertua dulu
        // (PayrollService::deductCashAdvances / simulateCashAdvanceDeduction).
        if ( preg_match( "/FROM [`]?wp_sb_cash_advances[`]? WHERE employee_id = (\d+) AND status IN \('disetujui','dipotong'\)/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_cash_advances'] as $row ) {
                if ( (int) $row['employee_id'] === $eid && in_array( ( $row['status'] ?? '' ), [ 'disetujui', 'dipotong' ], true ) ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $a )['request_date'], (int) ( (array) $a )['id'] ] <=> [ (string) ( (array) $b )['request_date'], (int) ( (array) $b )['id'] ] );
            return $rows;
        }

        // Daftar kasbon per status (PayrollService::listCashAdvances).
        if ( preg_match( "/FROM [`]?wp_sb_cash_advances[`]? WHERE status = '([^']+)'/i", $query, $m ) ) {
            $status = $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_cash_advances'] as $row ) {
                if ( ( $row['status'] ?? '' ) === $status ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $a )['request_date'], (int) ( (array) $a )['id'] ] <=> [ (string) ( (array) $b )['request_date'], (int) ( (array) $b )['id'] ] );
            return $rows;
        }

        // Daftar semua kasbon (PayrollService::listCashAdvances).
        if ( preg_match( "/FROM [`]?wp_sb_cash_advances[`]? ORDER BY request_date ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_cash_advances'] );
            usort( $rows, fn( $a, $b ) => [ (string) $a['request_date'], (int) $a['id'] ] <=> [ (string) $b['request_date'], (int) $b['id'] ] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Lembur yang disetujui satu karyawan dalam rentang tanggal
        // (PayrollService::approvedOvertimeMinutes).
        if ( preg_match( "/FROM [`]?wp_sb_overtime_requests[`]? WHERE employee_id = (\d+) AND status = 'disetujui' AND work_date >= '([^']+)' AND work_date <= '([^']+)'/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $from = $m[2];
            $to   = $m[3];
            $rows = [];
            foreach ( $this->tables['wp_sb_overtime_requests'] as $row ) {
                if ( (int) $row['employee_id'] === $eid && ( $row['status'] ?? '' ) === 'disetujui' && (string) $row['work_date'] >= $from && (string) $row['work_date'] <= $to ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( (array) $a )['work_date'], (string) ( (array) $b )['work_date'] ) );
            return $rows;
        }

        // Lembur satu karyawan pada satu tanggal, semua status
        // (PayrollService::overtimeMinutesForDay, batas kumulatif
        // harian 0.17.19 — filter status dilakukan di PHP).
        if ( preg_match( "/FROM [`]?wp_sb_overtime_requests[`]? WHERE employee_id = (\d+) AND work_date = '([^']+)'/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $date = $m[2];
            $rows = [];
            foreach ( $this->tables['wp_sb_overtime_requests'] as $row ) {
                if ( (int) $row['employee_id'] === $eid && (string) $row['work_date'] === $date ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $rows;
        }

        // Daftar pengajuan lembur per status (PayrollService::listOvertimeRequests).
        if ( preg_match( "/FROM [`]?wp_sb_overtime_requests[`]? WHERE status = '([^']+)'/i", $query, $m ) ) {
            $status = $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_overtime_requests'] as $row ) {
                if ( ( $row['status'] ?? '' ) === $status ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $a )['work_date'], (int) ( (array) $a )['id'] ] <=> [ (string) ( (array) $b )['work_date'], (int) ( (array) $b )['id'] ] );
            return $rows;
        }

        // Daftar semua pengajuan lembur (PayrollService::listOvertimeRequests).
        if ( preg_match( "/FROM [`]?wp_sb_overtime_requests[`]? ORDER BY work_date ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_overtime_requests'] );
            usort( $rows, fn( $a, $b ) => [ (string) $a['work_date'], (int) $a['id'] ] <=> [ (string) $b['work_date'], (int) $b['id'] ] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar master komponen gaji, urut jenis lalu nama
        // (PayrollComponentService::listComponents — filter jenis dan
        // status aktif dilakukan di PHP karena tabel master kecil).
        if ( preg_match( "/FROM [`]?wp_sb_payroll_components[`]? ORDER BY kind ASC, name ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_payroll_components'] );
            usort( $rows, fn( $a, $b ) => [ (string) $a['kind'], (string) $a['name'] ] <=> [ (string) $b['kind'], (string) $b['name'] ] );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Nilai komponen yang dipakai satu item gaji
        // (PayrollComponentService::listItemComponents).
        if ( preg_match( "/FROM [`]?wp_sb_payroll_item_components[`]? WHERE item_id = (\\d+)/i", $query, $m ) ) {
            $iid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_payroll_item_components'] as $row ) {
                if ( (int) $row['item_id'] === $iid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $rows;
        }

        // Pemakaian satu komponen di semua item gaji
        // (PayrollComponentService::isComponentUsed — penahan hapus).
        if ( preg_match( "/FROM [`]?wp_sb_payroll_item_components[`]? WHERE component_id = (\\d+)/i", $query, $m ) ) {
            $cid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_payroll_item_components'] as $row ) {
                if ( (int) $row['component_id'] === $cid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $rows;
        }

        // Pengajuan lembur yang memakai satu jenis lembur
        // (PayrollComponentService::isComponentUsed — penahan hapus).
        if ( preg_match( "/FROM [`]?wp_sb_overtime_requests[`]? WHERE component_id = (\\d+)/i", $query, $m ) ) {
            $cid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_overtime_requests'] as $row ) {
                if ( isset( $row['component_id'] ) && (int) $row['component_id'] === $cid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => (int) ( (array) $a )['id'] <=> (int) ( (array) $b )['id'] );
            return $rows;
        }

        // Daftar dokumen satu karyawan, terbaru dulu
        // (EmployeeDocumentRepository::listByEmployee).
        if ( preg_match( "/FROM [`]?wp_sb_employee_documents[`]? WHERE employee_id = (\\d+) ORDER BY created_at DESC, id DESC/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_employee_documents'] as $row ) {
                if ( (int) $row['employee_id'] === $eid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $b )['created_at'], (int) ( (array) $b )['id'] ] <=> [ (string) ( (array) $a )['created_at'], (int) ( (array) $a )['id'] ] );
            $limit  = null;
            $offset = 0;
            if ( preg_match( "/LIMIT (\d+) OFFSET (\d+)/i", $query, $lm ) ) {
                $limit  = (int) $lm[1];
                $offset = (int) $lm[2];
            } elseif ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $limit = (int) $lm[1];
            }
            if ( $limit !== null ) {
                $rows = array_slice( $rows, $offset, $limit );
            }
            return $rows;
        }

        // Riwayat satu karyawan, terbaru dulu
        // (EmployeeHistoryRepository::listByEmployee).
        if ( preg_match( "/FROM [`]?wp_sb_employee_history[`]? WHERE employee_id = (\\d+) ORDER BY created_at DESC, id DESC/i", $query, $m ) ) {
            $eid  = (int) $m[1];
            $rows = [];
            foreach ( $this->tables['wp_sb_employee_history'] as $row ) {
                if ( (int) $row['employee_id'] === $eid ) {
                    $rows[] = $output === 'ARRAY_A' ? $row : (object) $row;
                }
            }
            usort( $rows, fn( $a, $b ) => [ (string) ( (array) $b )['created_at'], (int) ( (array) $b )['id'] ] <=> [ (string) ( (array) $a )['created_at'], (int) ( (array) $a )['id'] ] );
            $limit  = null;
            $offset = 0;
            if ( preg_match( "/LIMIT (\d+) OFFSET (\d+)/i", $query, $lm ) ) {
                $limit  = (int) $lm[1];
                $offset = (int) $lm[2];
            } elseif ( preg_match( "/LIMIT (\d+)/i", $query, $lm ) ) {
                $limit = (int) $lm[1];
            }
            if ( $limit !== null ) {
                $rows = array_slice( $rows, $offset, $limit );
            }
            return $rows;
        }

        // Kode pelanggan PLG-% (CustomerRepository::generateCode, 0.17.0)
        if ( preg_match( "/SELECT code FROM [`]?wp_sb_customers[`]? WHERE code LIKE 'PLG-%'/i", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_customers'] as $row ) {
                if ( str_starts_with( (string) ( $row['code'] ?? '' ), 'PLG-' ) ) {
                    $rows[] = [ 'code' => $row['code'] ];
                }
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar pelanggan aktif urut nama (CustomerRepository::list).
        // 0.17.2: filter jenis opsional "AND is_special = N" (tabel
        // Pelanggan Khusus / pemilih khusus).
        // 0.17.9: pencarian nama/kode opsional "AND (name LIKE '%...%'
        // OR code LIKE '%...%')" (kotak search master pelanggan).
        if ( preg_match( "/FROM [`]?wp_sb_customers[`]?\s+WHERE\s+is_active\s*=\s*1(?:\s+AND\s+is_special\s*=\s*(\d+))?(?:\s+AND\s+\(name LIKE '%([^%]*)%' OR code LIKE '%[^%]*%'\))?\s+ORDER BY name ASC/i", $query, $m ) ) {
            $special = isset( $m[1] ) && $m[1] !== '' ? (int) $m[1] : null;
            $search  = isset( $m[2] ) && $m[2] !== '' ? $m[2] : null;
            $rows = [];
            foreach ( $this->tables['wp_sb_customers'] as $row ) {
                if ( (int) ( $row['is_active'] ?? 1 ) !== 1 ) {
                    continue;
                }
                if ( $special !== null && (int) ( $row['is_special'] ?? 0 ) !== $special ) {
                    continue;
                }
                if ( $search !== null ) {
                    $hay_name = stripos( (string) ( $row['name'] ?? '' ), $search ) !== false;
                    $hay_code = stripos( (string) ( $row['code'] ?? '' ), $search ) !== false;
                    if ( ! $hay_name && ! $hay_code ) {
                        continue;
                    }
                }
                $rows[] = $row;
            }
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
            if ( preg_match( "/LIMIT (\d+) OFFSET (\d+)/i", $query, $lm ) ) {
                $rows = array_slice( $rows, (int) $lm[2], (int) $lm[1] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Daftar jabatan urut nama (PositionRepository::list).
        if ( preg_match( "/FROM [`]?wp_sb_positions[`]? ORDER BY name ASC/i", $query, $m ) ) {
            $rows = array_values( $this->tables['wp_sb_positions'] ?? [] );
            usort( $rows, fn( $a, $b ) => strcmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Reservasi antrean kasir (0.17.91, SaleService::
        // assertStockAvailable): baris item penjualan terbit yang
        // stoknya belum keluar (stock_pending=1) di gudang sama.
        if ( preg_match( "/FROM [`]?wp_sb_sales[`]? antrean\\s+INNER JOIN [`]?wp_sb_sale_items[`]? baris ON baris\\.sale_id = antrean\\.id WHERE antrean\\.status = 'terbit' AND antrean\\.stock_pending = 1 AND antrean\\.id <> (\\d+) AND antrean\\.warehouse_id = (\\d+)/i", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_sales'] ?? [] as $sale ) {
                if ( ( $sale['status'] ?? '' ) !== 'terbit' || empty( $sale['stock_pending'] ) ) { continue; }
                if ( (int) $sale['id'] === (int) $m[1] || (int) ( $sale['warehouse_id'] ?? 0 ) !== (int) $m[2] ) { continue; }
                foreach ( $this->tables['wp_sb_sale_items'] ?? [] as $item ) {
                    if ( (int) ( $item['sale_id'] ?? 0 ) !== (int) $sale['id'] ) { continue; }
                    $rows[] = [
                        'product_id' => $item['product_id'],
                        'unit_id'    => $item['unit_id'],
                        'qty'        => $item['qty'],
                    ];
                }
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Laba per barang (ReportService::productProfit 0.17.97):
        // baris item penjualan LUNAS saja pada rentang tanggal +
        // subtotal/diskon dokumen; agregasi dilakukan service di PHP.
        if ( preg_match( "/FROM [`]?wp_sb_sale_items[`]? i\\s+INNER JOIN [`]?wp_sb_sales[`]? s ON s\\.id = i\\.sale_id\\s+INNER JOIN [`]?wp_sb_products[`]? p ON p\\.id = i\\.product_id WHERE s\\.status IN \\('lunas', 'diretur'\\) AND s\\.sale_date >= '([0-9-]+)' AND s\\.sale_date <= '([0-9-]+)'/i", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_sale_items'] ?? [] as $item ) {
                $sale = null;
                foreach ( $this->tables['wp_sb_sales'] ?? [] as $candidate ) {
                    if ( (int) ( $candidate['id'] ?? 0 ) === (int) ( $item['sale_id'] ?? 0 ) ) { $sale = $candidate; break; }
                }
                if ( $sale === null || ! in_array( $sale['status'] ?? '', [ 'lunas', 'diretur' ], true ) ) { continue; }
                $sale_date = substr( (string) ( $sale['sale_date'] ?? '' ), 0, 10 );
                if ( $sale_date < $m[1] || $sale_date > $m[2] ) { continue; }
                $product = null;
                foreach ( $this->tables['wp_sb_products'] ?? [] as $candidate ) {
                    if ( (int) ( $candidate['id'] ?? 0 ) === (int) ( $item['product_id'] ?? 0 ) ) { $product = $candidate; break; }
                }
                if ( $product === null ) { continue; }
                if ( preg_match( "/p\\.thickness_mm IS NULL/i", $query ) && ( $product['thickness_mm'] ?? null ) !== null ) { continue; }
                if ( preg_match( "/p\\.thickness_mm = ([0-9.]+)/i", $query, $g ) && abs( (float) ( $product['thickness_mm'] ?? -1 ) - (float) $g[1] ) > 0.001 ) { continue; }
                $unit_cost = ! empty( $product['cost_price'] ) ? (float) $product['cost_price']
                    : (float) ( $product['avg_cost'] ?? $product['last_purchase_cost'] ?? 0 );
                $rows[] = [
                    'sale_id'      => $sale['id'],
                    'doc_subtotal' => $sale['subtotal'] ?? 0,
                    'doc_discount' => $sale['discount_amount'] ?? 0,
                    'doc_grand'    => $sale['grand_total'] ?? 0,
                    'doc_tax'      => $sale['tax_amount'] ?? 0,
                    'refund_total' => array_sum( array_map(
                        static fn( $r ) => ( ( $r['status'] ?? '' ) === 'selesai' && ( $r['return_type'] ?? 'refund' ) !== 'tukar' && (int) ( $r['sale_id'] ?? 0 ) === (int) $sale['id'] ) ? (int) ( $r['total_amount'] ?? 0 ) : 0,
                        $this->tables['wp_sb_sale_returns'] ?? []
                    ) ),
                    'full_line_sum' => array_sum( array_map(
                        static fn( $i2 ) => (int) ( $i2['sale_id'] ?? 0 ) === (int) $sale['id'] ? (int) ( $i2['line_total'] ?? 0 ) : 0,
                        $this->tables['wp_sb_sale_items'] ?? []
                    ) ),
                    'product_id'   => $product['id'],
                    'name'         => $product['name'] ?? '',
                    'sku'          => $product['sku'] ?? '',
                    'thickness_mm' => $product['thickness_mm'] ?? null,
                    'base_unit_id' => $product['base_unit_id'] ?? 0,
                    'unit_id'      => $item['unit_id'] ?? 0,
                    'qty'          => $item['qty'] ?? 0,
                    'revenue'      => $item['line_total'] ?? 0,
                    'unit_cost'    => $unit_cost,
                ];
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Laba per barang: baris retur selesai diakui tanggal
        // retur (ReportService::productProfit, S10); filter grade
        // dinilai service per barang/pengganti (S9).
        if ( preg_match( "/FROM [`]?wp_sb_sale_return_items[`]? ri\\s+INNER JOIN [`]?wp_sb_sale_returns[`]? r ON r\\.id = ri\\.return_id\\s+INNER JOIN [`]?wp_sb_sales[`]? s ON s\\.id = r\\.sale_id\\s+INNER JOIN [`]?wp_sb_products[`]? p ON p\\.id = ri\\.product_id WHERE r\\.status = 'selesai' AND s\\.status IN \\('lunas', 'diretur'\\) AND r\\.return_date >= '([0-9-]+)' AND r\\.return_date <= '([0-9-]+)'/i", $query, $m ) ) {
            $rows = [];
            foreach ( $this->tables['wp_sb_sale_return_items'] ?? [] as $item ) {
                $retur = null;
                foreach ( $this->tables['wp_sb_sale_returns'] ?? [] as $candidate ) {
                    if ( (int) ( $candidate['id'] ?? 0 ) === (int) ( $item['return_id'] ?? 0 ) ) { $retur = $candidate; break; }
                }
                if ( $retur === null || ( $retur['status'] ?? '' ) !== 'selesai' ) { continue; }
                $sale = null;
                foreach ( $this->tables['wp_sb_sales'] ?? [] as $candidate ) {
                    if ( (int) ( $candidate['id'] ?? 0 ) === (int) ( $retur['sale_id'] ?? 0 ) ) { $sale = $candidate; break; }
                }
                if ( $sale === null || ! in_array( $sale['status'] ?? '', [ 'lunas', 'diretur' ], true ) ) { continue; }
                $return_date = substr( (string) ( $retur['return_date'] ?? '' ), 0, 10 );
                if ( $return_date < $m[1] || $return_date > $m[2] ) { continue; }
                $product = null;
                foreach ( $this->tables['wp_sb_products'] ?? [] as $candidate ) {
                    if ( (int) ( $candidate['id'] ?? 0 ) === (int) ( $item['product_id'] ?? 0 ) ) { $product = $candidate; break; }
                }
                if ( $product === null ) { continue; }
                if ( preg_match( "/p\\.thickness_mm IS NULL/i", $query ) && ( $product['thickness_mm'] ?? null ) !== null ) { continue; }
                if ( preg_match( "/p\\.thickness_mm = ([0-9.]+)/i", $query, $g ) && abs( (float) ( $product['thickness_mm'] ?? -1 ) - (float) $g[1] ) > 0.001 ) { continue; }
                $unit_cost = ! empty( $product['cost_price'] ) ? (float) $product['cost_price']
                    : (float) ( $product['avg_cost'] ?? $product['last_purchase_cost'] ?? 0 );
                $rows[] = [
                    'return_id'        => $retur['id'],
                    'return_type'      => $retur['return_type'] ?? 'refund',
                    'replacement_json' => $retur['replacement_json'] ?? null,
                    'return_date'      => $retur['return_date'] ?? null,
                    'product_id'       => $product['id'],
                    'name'             => $product['name'] ?? '',
                    'sku'              => $product['sku'] ?? '',
                    'thickness_mm'     => $product['thickness_mm'] ?? null,
                    'base_unit_id'     => $product['base_unit_id'] ?? 0,
                    'unit_id'          => $item['unit_id'] ?? 0,
                    'qty'              => $item['qty'] ?? 0,
                    'revenue'          => $item['line_total'] ?? 0,
                    'condition'        => $item['condition'] ?? 'baik',
                    'unit_cost'        => $unit_cost,
                ];
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        // Fallback generik Fase 3: SELECT * polos dari satu tabel sb_
        // (tanpa WHERE/JOIN) — mis. MasterDataRepository::list_categories/
        // list_units/list_conversions. Handler spesifik di atas tetap
        // didahulukan; ini hanya penangkap terakhir sebelum [].
        if ( preg_match( "/^SELECT \\* FROM [`]?wp_(sb_[a-z_]+)[`]?(\\s+ORDER BY [a-z_\\.]+ (ASC|DESC))?(\\s+LIMIT (\\d+))?\\s*$/i", trim( $query ), $m ) ) {
            $tbl  = 'wp_' . $m[1];
            $rows = array_values( $this->tables[ $tbl ] ?? [] );
            if ( ! empty( $m[5] ) ) {
                $rows = array_slice( $rows, 0, (int) $m[5] );
            }
            return array_map( fn( $r ) => $output === 'ARRAY_A' ? $r : (object) $r, $rows );
        }

        return [];
    }
}

// Inisialisasi Mock WPDB global
$GLOBALS['wpdb'] = new MockWPDB();

// Register autoloader
require_once SB_PLUGIN_DIR . 'core/Autoloader.php';
\SagaraBaja\Core\Autoloader::register();

// ── Mock peran & pengguna WordPress (0.17.7 — master Jabatan) ──
// add_role/get_role/remove_role/get_user_by belum ada di harness;
// stub minimal ini menyimpan peran di $GLOBALS['wp_roles']->roles
// (satu sumber kebenaran, cermin WP_Roles) agar PositionsAdmin dan
// Migration_023 bisa dites. Reset per tes lewat
// $GLOBALS['wp_roles']->roles = [] dan $GLOBALS['_mock_users'] = [].
if ( ! class_exists( 'SB_Test_Role' ) ) {
    class SB_Test_Role {
        public string $name = '';
        public array $capabilities = [];
        private string $key = '';

        public function __construct( string $key, string $name, array $caps ) {
            $this->key          = $key;
            $this->name         = $name;
            $this->capabilities = $caps;
        }

        public function add_cap( $cap, $grant = true ) {
            $this->capabilities[ $cap ] = (bool) $grant;

            if ( isset( $GLOBALS['wp_roles']->roles[ $this->key ] ) ) {
                $GLOBALS['wp_roles']->roles[ $this->key ]['capabilities'] = $this->capabilities;
            }
        }

        public function remove_cap( $cap ) {
            unset( $this->capabilities[ $cap ] );

            if ( isset( $GLOBALS['wp_roles']->roles[ $this->key ] ) ) {
                $GLOBALS['wp_roles']->roles[ $this->key ]['capabilities'] = $this->capabilities;
            }
        }
    }
}

if ( ! class_exists( 'SB_Test_User' ) ) {
    class SB_Test_User {
        public int $ID = 0;
        public string $display_name = '';
        public string $user_login = '';
        public array $roles = [];

        public function __construct( int $id, array $mock ) {
            $this->ID           = $id;
            $this->display_name = $mock['display_name'] ?? ( 'User #' . $id );
            $this->user_login   = $mock['user_login'] ?? ( 'user' . $id );
            $this->roles        = $mock['roles'] ?? [];
        }

        public function add_role( $role ) {
            if ( ! in_array( $role, $this->roles, true ) ) {
                $this->roles[] = $role;
            }

            if ( isset( $GLOBALS['_mock_users'][ $this->ID ] ) && is_array( $GLOBALS['_mock_users'][ $this->ID ] ) ) {
                $GLOBALS['_mock_users'][ $this->ID ]['roles'] = $this->roles;
            }
        }
    }
}

if ( ! isset( $GLOBALS['wp_roles'] ) || ! is_object( $GLOBALS['wp_roles'] ) ) {
    $GLOBALS['wp_roles'] = (object) [ 'roles' => [], 'role_key' => 'wp_user_roles' ];
}

if ( ! function_exists( 'add_role' ) ) {
    function add_role( $role, $display_name, $capabilities = [] ) {
        if ( ! isset( $GLOBALS['wp_roles'] ) || ! is_object( $GLOBALS['wp_roles'] ) ) {
            $GLOBALS['wp_roles'] = (object) [ 'roles' => [], 'role_key' => 'wp_user_roles' ];
        }

        if ( isset( $GLOBALS['wp_roles']->roles[ $role ] ) ) {
            return null;
        }

        $GLOBALS['wp_roles']->roles[ $role ] = [ 'name' => $display_name, 'capabilities' => $capabilities ];

        return get_role( $role );
    }
}

if ( ! function_exists( 'get_role' ) ) {
    function get_role( $role ) {
        if ( ! isset( $GLOBALS['wp_roles']->roles[ $role ] ) ) {
            return null;
        }

        $data = $GLOBALS['wp_roles']->roles[ $role ];

        return new SB_Test_Role( $role, (string) ( $data['name'] ?? '' ), (array) ( $data['capabilities'] ?? [] ) );
    }
}

if ( ! function_exists( 'remove_role' ) ) {
    function remove_role( $role ) {
        unset( $GLOBALS['wp_roles']->roles[ $role ] );
    }
}

if ( ! function_exists( 'get_user_by' ) ) {
    function get_user_by( $field, $value ) {
        if ( $field !== 'id' ) {
            return false;
        }

        $id = (int) $value;

        if ( $id <= 0 || ! isset( $GLOBALS['_mock_users'][ $id ] ) || ! is_array( $GLOBALS['_mock_users'][ $id ] ) ) {
            return false;
        }

        return new SB_Test_User( $id, $GLOBALS['_mock_users'][ $id ] );
    }
}

// ── Mock helper form wp-admin (0.17.7 — render form Jabatan/karyawan) ──
if ( ! function_exists( 'selected' ) ) {
    function selected( $selected, $current = true, $echo = true ) {
        $out = (string) $selected === (string) $current ? ' selected="selected"' : '';

        if ( $echo ) {
            echo $out;
        }

        return $out;
    }
}

if ( ! function_exists( 'checked' ) ) {
    function checked( $checked, $current = true, $echo = true ) {
        $out = (string) $checked === (string) $current ? ' checked="checked"' : '';

        if ( $echo ) {
            echo $out;
        }

        return $out;
    }
}

if ( ! function_exists( 'add_submenu_page' ) ) {
    function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
        $GLOBALS['_mock_submenu_pages'][] = [ 'parent' => $parent_slug, 'slug' => $menu_slug, 'capability' => $capability, 'callback' => $callback ];

        return $menu_slug;
    }
}

if ( ! function_exists( 'add_menu_page' ) ) {
    function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null ) {
        $GLOBALS['_mock_menu_pages'][] = [ 'slug' => $menu_slug, 'capability' => $capability, 'callback' => $callback ];

        return $menu_slug;
    }
}

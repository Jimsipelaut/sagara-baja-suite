<?php
namespace SagaraBaja\Core;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Migrator;
use SagaraBaja\Core\Admin\AdminMenu;
use SagaraBaja\Core\Auth\UserRolesAdmin;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Singleton Kontainer Utama Sagara Baja Suite.
 */
class Plugin {
    /** Hook cron harian pembersih kunci idempotensi lama (0.17.40). */
    public const PRUNE_IDEMPOTENCY_HOOK = 'sb_prune_idempotency_keys';

    private static ?Plugin $instance = null;

    public static function instance(): Plugin {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
     * Inisialisasi plugin saat WordPress dimuat.
     */
    public function init(): void {
        $this->load_textdomain();

        if ( is_admin() ) {
            // Parent menu saja milik Core; submenu dan handler role
            // didaftarkan plugin Owner/Admin/Marketing/Kasir/Karyawan.
            AdminMenu::register_parent();
            UserRolesAdmin::register_guards();
            add_action( 'admin_notices', [ self::class, 'schema_guard_notice' ] );
            add_action( 'admin_enqueue_scripts', function() {
                wp_enqueue_script( 'sb-confirm', SB_PLUGIN_URL . 'assets/js/sb-confirm.js', [], SB_VERSION, true );
                wp_enqueue_style( 'sb-confirm', SB_PLUGIN_URL . 'assets/css/sb-confirm.css', [], SB_VERSION );
                wp_enqueue_style( 'sb-frontend', SB_PLUGIN_URL . 'assets/css/sb-frontend.css', [], SB_VERSION );
            } );
        }

        // Infrastruktur bersama Core. Permukaan bisnis per role
        // dideklarasikan plugin role pada plugins_loaded prioritas 10
        // dan didaftarkan Core pada prioritas 20
        // melalui SurfaceCatalog, dengan anti-duplikasi registry.
        \SagaraBaja\Core\Frontend\FrontendAssets::register();
        \SagaraBaja\Core\Frontend\AppCanvas::register();
        self::maybe_purge_cache_on_version_change();
        \SagaraBaja\Core\Auth\AccessControl::register();
        \SagaraBaja\Core\Frontend\SyncEngine::register();

        // Retensi kunci idempotensi (RENDAH Batch C, 0.17.40):
        // pembersihan harian klaim selesai > 90 hari. Jadwal
        // dipastikan di sini juga (bukan hanya aktivasi) supaya
        // instalasi lama yang naik versi tanpa reaktivasi tetap
        // terjadwal; audit log TIDAK ikut dibersihkan (retensinya
        // kebijakan Owner, dicatat di PROGRESS).
        add_action( self::PRUNE_IDEMPOTENCY_HOOK, [ self::class, 'prune_idempotency_keys' ] );
        if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' )
            && ! wp_next_scheduled( self::PRUNE_IDEMPOTENCY_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_IDEMPOTENCY_HOOK );
        }

        do_action( 'sb_core_loaded' );
    }

    /**
     * 0.17.95: peringatan (bukan perubahan diam-diam) bila
     * halaman depan situs menunjuk halaman aplikasi Sagara Baja
     * (warisan 0.15.1 Dashboard/POS jadi front page). Akibatnya
     * slug aplikasi (mis. /dashboard/) ter-redirect kanonis ke
     * '/' dan beranda publik bukan company profile. Plugin
     * tidak mengubah Pengaturan > Membaca sendiri — itu
     * keputusan situs; admin diarahkan memperbaikinya.
     */
    public static function front_page_app_notice(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( get_option( 'show_on_front' ) !== 'page' ) {
            return;
        }
        $front_id = (int) get_option( 'page_on_front', 0 );
        if ( $front_id <= 0 || ! function_exists( 'get_post_field' ) ) {
            return;
        }
        $slug = (string) get_post_field( 'post_name', $front_id );
        if ( ! in_array( $slug, \SagaraBaja\Core\Frontend\FrontendAssets::page_slugs(), true ) ) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>Sagara Baja:</strong> halaman depan situs saat ini adalah halaman aplikasi <code>/' . esc_html( $slug ) . '/</code>. '
            . 'Ini membuat akses langsung ke <code>/' . esc_html( $slug ) . '/</code> ter-redirect ke beranda dan beranda publik bukan company profile. '
            . 'Perbaiki di <strong>Pengaturan &gt; Membaca</strong>: pilih halaman Beranda company profile sebagai halaman depan. Plugin tidak mengubah pengaturan ini otomatis.</p></div>';
    }

    /**
     * Banner penjaga versi skema (0.17.14, T10 audit logika 8 Des 2026).
     *
     * Migrasi hanya jalan saat plugin diaktifkan. Bila file plugin
     * diperbarui tanpa aktivasi ulang, skema DB tertinggal dan modul
     * gagal tidak seragam (mis. "Unknown column 'created_by'").
     * Banner ini membuat keadaan itu terlihat oleh pengelola situs
     * (pemegang activate_plugins / sb_manage_settings) beserta
     * daftar migrasi yang tertunda. Hilang sendiri sesudah plugin
     * dinonaktifkan lalu diaktifkan lagi.
     */
    public static function schema_guard_notice(): void {
        self::front_page_app_notice();
        if ( ! function_exists( 'current_user_can' )
            || ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'sb_manage_settings' ) ) ) {
            return;
        }

        try {
            $pending = ( new Migrator() )->pending_migrations();
        } catch ( \Throwable $e ) {
            // Penjaga tidak boleh menjatuhkan wp-admin; kegagalan
            // membaca skema justru alasan banner ditampilkan. Detail
            // error mentah ke log saja, bukan ke banner (error mentah).
            SafeError::logThrowable( $e, 'Gagal membaca status migrasi untuk banner penjaga skema' );
            $pending = [ '(gagal membaca status migrasi — detail di log server)' ];
        }

        if ( $pending === [] ) {
            return;
        }

        echo '<div class="notice notice-error"><p><strong>'
            . esc_html__( 'Sagara Baja: skema database tertinggal.', 'sagara-baja-suite' )
            . '</strong> '
            . esc_html__( 'Nonaktifkan lalu aktifkan lagi plugin Sagara Baja Core agar migrasi berjalan. Migrasi tertunda:', 'sagara-baja-suite' )
            . ' <code>' . esc_html( implode( ', ', $pending ) ) . '</code></p></div>';
    }

    /**
     * Prosedur saat plugin diaktifkan di WordPress.
     */
    public static function register_declared_surfaces(): void {
        if ( SurfaceRegistry::is_finalized() ) {
            return;
        }
        SurfaceCatalog::register_components( SurfaceRegistry::declared_components() );
        SurfaceRegistry::mark_finalized();
        do_action( 'sb_suite_loaded' );
    }

    /**
     * 0.17.94 (UAT 25 Des): purge cache halaman sekali setiap versi
     * berubah. Update lewat ZIP replace TIDAK menjalankan hook
     * aktivasi, jadi purge di activate() saja tidak cukup: LiteSpeed
     * terus menyajikan redirect basi /dashboard/ -> beranda dari
     * cache (PHP tidak pernah jalan pada cache hit, penanda
     * no-cache AppCanvas tidak sempat dipasang). Versi terakhir
     * yang sudah di-purge disimpan di option; beda versi = purge
     * sekali lalu catat.
     */
    public static function maybe_purge_cache_on_version_change(): void {
        if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' )
            || ! defined( 'SB_VERSION' ) ) {
            return;
        }
        if ( (string) get_option( 'sb_cache_purged_version', '' ) === SB_VERSION ) {
            return;
        }
        if ( function_exists( 'do_action' ) ) {
            do_action( 'litespeed_purge_all' );
        }
        update_option( 'sb_cache_purged_version', SB_VERSION, false );
    }

    public static function activate(): void {
        Roles::register_roles();
        $legacy_migration = Roles::migrate_legacy_employee_roles();

        $migrator = new Migrator();
        $executed = $migrator->run();

        AuditLogger::log(
            'activate_plugin',
            'core',
            SB_VERSION,
            null,
            [
                'executed_migrations' => $executed,
                'legacy_employee_role_migration' => $legacy_migration,
            ]
        );

        // Plugin role yang sudah aktif memastikan halamannya sendiri;
        // plugin role yang diaktifkan sesudah Core melakukannya pada
        // hook aktivasi masing-masing. Core tidak lagi membuat semua
        // halaman permukaan secara sepihak.
        do_action( 'sb_core_activated' );
        flush_rewrite_rules();
        // 0.17.70/0.17.78: bersihkan cache halaman agar redirect basi
        // per-peran halaman aplikasi tidak terus disajikan.
        if ( function_exists( 'do_action' ) ) {
            do_action( 'litespeed_purge_all' );
        }
    }

    /**
     * Prosedur saat plugin dideaktivasi.
     */
    public static function deactivate(): void {
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
            wp_clear_scheduled_hook( self::PRUNE_IDEMPOTENCY_HOOK );
        }
        AuditLogger::log( 'deactivate_plugin', 'core', SB_VERSION );
        flush_rewrite_rules();
    }

    /**
     * Cron harian: hapus kunci idempotensi selesai > 90 hari.
     * Kegagalan dicatat ke log server, tidak menjatuhkan cron.
     */
    public static function prune_idempotency_keys(): void {
        global $wpdb;
        try {
            ( new IdempotencyRegistry( $wpdb ) )->pruneCompletedOlderThan( 90 );
        } catch ( \Throwable $e ) {
            SafeError::logThrowable( $e, 'Gagal membersihkan kunci idempotensi lama' );
        }
    }

    /**
     * Muat terjemahan bahasa.
     */
    private function load_textdomain(): void {
        load_plugin_textdomain(
            'sagara-baja-suite',
            false,
            dirname( plugin_basename( SB_PLUGIN_FILE ) ) . '/languages'
        );
    }
}

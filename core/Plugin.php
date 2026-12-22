<?php
namespace SagaraBaja\Core;

use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\Auth\UserRolesAdmin;
use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Migrator;
use SagaraBaja\Core\Admin\AdminMenu;
use SagaraBaja\Core\Admin\SelfTestAdmin;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Modules\Inventory\Admin\InventoryAdmin;
use SagaraBaja\Modules\Purchasing\Admin\PurchasingAdmin;
use SagaraBaja\Modules\Accounting\Admin\AccountingAdmin;
use SagaraBaja\Modules\Hr\Admin\HrAdmin;
use SagaraBaja\Modules\Hr\Admin\PositionsAdmin;
use SagaraBaja\Modules\Attendance\Admin\AttendanceAdmin;
use SagaraBaja\Modules\Payroll\Admin\PayrollAdmin;
use SagaraBaja\Modules\Payroll\Admin\PayrollComponentAdmin;
use SagaraBaja\Modules\Sales\Admin\SalesAdmin;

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

        // Registrasi menu dan antarmuka admin
        if ( is_admin() ) {
            AdminMenu::register();
            // 0.17.63: halaman Uji Otomatis (Owner/Admin saja).
            SelfTestAdmin::register();

            // Penjaga versi skema (0.17.14, T10 audit logika): kode
            // lebih baru dari skema DB (migrasi tertunda karena plugin
            // belum diaktifkan ulang) menampilkan banner admin yang
            // jelas, bukan gagal tidak seragam/senyap di tiap modul.
            add_action( 'admin_notices', [ self::class, 'schema_guard_notice' ] );

            // Manajemen peran pengguna wp-admin (0.17.7): daftar
            // centang multi-peran + filter editable_roles.
            UserRolesAdmin::register();
            // Modal konfirmasi terpusat (0.17.2): ganti confirm() bawaan
            // browser di semua halaman wp-admin (form data-sb-confirm).
            add_action( 'admin_enqueue_scripts', function() {
                wp_enqueue_script( 'sb-confirm', SB_PLUGIN_URL . 'assets/js/sb-confirm.js', [], SB_VERSION, true );
                wp_enqueue_style( 'sb-confirm', SB_PLUGIN_URL . 'assets/css/sb-confirm.css', [], SB_VERSION );
                // Stylesheet front-end bersama — dipakai bagan struktur
                // organisasi di wp-admin (0.17.4); semua aturannya
                // tercakup .sb-app sehingga tidak bocor ke layar admin lain.
                wp_enqueue_style( 'sb-frontend', SB_PLUGIN_URL . 'assets/css/sb-frontend.css', [], SB_VERSION );
            } );
            InventoryAdmin::register();
            SalesAdmin::register();
            PurchasingAdmin::register();
            AccountingAdmin::register();
            HrAdmin::register();
            PositionsAdmin::register();
            AttendanceAdmin::register();
            PayrollAdmin::register();
            PayrollComponentAdmin::register();
        }

        // Stylesheet front-end bersama (biru–putih) — hanya dimuat di
        // halaman yang memuat shortcode plugin (0.13.1).
        \SagaraBaja\Core\Frontend\FrontendAssets::register();

        // Kanvas aplikasi (0.15.1): halaman plugin dirender sebagai
        // aplikasi polos tanpa header/judul/menu tema + admin bar
        // disembunyikan khusus di halaman aplikasi.
        \SagaraBaja\Core\Frontend\AppCanvas::register();

        // Registrasi antarmuka Kasir POS Frontend & Shortcode [sb_pos]
        \SagaraBaja\Modules\Sales\Frontend\PosFrontend::register();

        // Fase 1 Dashboard Depan (pola E-Knowledge): kunci wp-admin
        // untuk peran operasional + halaman Dashboard & Penjualan.
        \SagaraBaja\Core\Auth\AccessControl::register();
        \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::register();
        \SagaraBaja\Modules\Sales\Frontend\SalesFrontend::register();

        // Fase 2 Dashboard Depan: lima halaman modul sisanya —
        // Stok & Gudang, Pembelian, Pembukuan & Laporan,
        // Karyawan & Absensi, Penggajian.
        \SagaraBaja\Modules\Inventory\Frontend\StockFrontend::register();
        \SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend::register();
        \SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend::register();
        \SagaraBaja\Modules\Hr\Frontend\HrFrontend::register();
        \SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend::register();

        // Halaman Scan Absensi front-end untuk pegawai (0.13.0).
        \SagaraBaja\Modules\Attendance\Frontend\ScanFrontend::register();

        // Fase 3 Dashboard Depan: mesin sinkron tanpa refresh (endpoint
        // versi data + fragmen) dan halaman Pengaturan Toko front-end.
        \SagaraBaja\Core\Frontend\SyncEngine::register();
        \SagaraBaja\Core\Frontend\SettingsFrontend::register();

        // 0.17.63: halaman depan Uji Otomatis (Owner/Admin; Admin
        // terkunci dari wp-admin jadi permukaan utamanya di sini).
        \SagaraBaja\Core\Frontend\SelfTestFrontend::register();

        // 0.17.64: halaman depan Peta Alur gaya n8n (Owner/Admin).
        \SagaraBaja\Core\Frontend\FlowMapFrontend::register();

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

        // Jalankan hook modul-modul
        do_action( 'sb_suite_loaded' );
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
            . esc_html__( 'Nonaktifkan lalu aktifkan lagi plugin Sagara Baja Suite agar migrasi berjalan. Migrasi tertunda:', 'sagara-baja-suite' )
            . ' <code>' . esc_html( implode( ', ', $pending ) ) . '</code></p></div>';
    }

    /**
     * Prosedur saat plugin diaktifkan di WordPress.
     */
    public static function activate(): void {
        // 1. Daftarkan Peran dan Capability
        Roles::register_roles();

        // 2. Jalankan Migrasi Database
        $migrator = new Migrator();
        $executed = $migrator->run();

        // 3. Catat di Audit Log
        AuditLogger::log(
            'activate_plugin',
            'core',
            SB_VERSION,
            null,
            [ 'executed_migrations' => $executed ]
        );

        // 4. Pastikan laman Kasir POS terpasang. Sejak 0.15.1 POS TIDAK
        //    lagi dipasang sebagai beranda — halaman depan situs adalah
        //    Dashboard (instruksi user), diatur oleh DashboardFrontend.
        \SagaraBaja\Modules\Sales\Frontend\PosFrontend::ensure_pos_page( false );

        // 5. Pastikan laman Dashboard Depan & Penjualan terpasang
        //    (idempoten — page id disimpan di option oleh PageManager)
        \SagaraBaja\Modules\Dashboard\Frontend\DashboardFrontend::ensure_page();
        \SagaraBaja\Modules\Sales\Frontend\SalesFrontend::ensure_page();

        // 6. Pastikan lima laman modul Fase 2 terpasang (idempoten)
        \SagaraBaja\Modules\Inventory\Frontend\StockFrontend::ensure_page();
        \SagaraBaja\Modules\Purchasing\Frontend\PurchasingFrontend::ensure_page();
        \SagaraBaja\Modules\Accounting\Frontend\ReportsFrontend::ensure_page();
        \SagaraBaja\Modules\Hr\Frontend\HrFrontend::ensure_page();
        \SagaraBaja\Modules\Payroll\Frontend\PayrollFrontend::ensure_page();

        // 7. Pastikan laman Scan Absensi front-end terpasang (idempoten)
        \SagaraBaja\Modules\Attendance\Frontend\ScanFrontend::ensure_page();

        // 8. Pastikan laman Pengaturan Toko front-end terpasang (Fase 3, idempoten)
        \SagaraBaja\Core\Frontend\SettingsFrontend::ensure_page();

        // 9. Pastikan laman Uji Otomatis terpasang (0.17.63, idempoten)
        \SagaraBaja\Core\Frontend\SelfTestFrontend::ensure_page();

        // 10. Pastikan laman Peta Alur terpasang (0.17.64, idempoten)
        \SagaraBaja\Core\Frontend\FlowMapFrontend::ensure_page();

        flush_rewrite_rules();

        // 0.17.70: bersihkan cache halaman (LiteSpeed Cache bila ada)
        // agar redirect/respons basi halaman aplikasi per-peran yang
        // tersimpan sebelum halaman aplikasi ditandai no-cache tidak
        // terus disajikan. Tanpa plugin cache, aksi ini tidak berefek.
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

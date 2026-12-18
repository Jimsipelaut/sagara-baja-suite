<?php
namespace SagaraBaja\Core\Database;

use SagaraBaja\Core\Helpers\SafeError;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Migration runner otomatis untuk tabel-tabel Sagara Baja Suite berawalan prefix `sb_`.
 *
 * 0.17.14 (T10 audit logika 8 Des 2026): migrasi yang gagal SQL kini
 * GAGAL KERAS — sesudah tiap up() last_error diperiksa; bila ada error,
 * migrasi TIDAK dicatat terpasang dan run() berhenti dengan
 * RuntimeException (nama migrasi; pesan SQL mentah hanya ke
 * error_log, bukan ke pesan yang tampil — batch error mentah),
 * sehingga aktivasi berikutnya mencoba lagi. Sebelumnya migrasi gagal tetap dicatat
 * sukses dan tidak pernah dicoba lagi (akar kelas error
 * "Unknown column 'created_by'").
 *
 * pending_migrations() dipakai penjaga versi skema runtime
 * (Plugin::schema_guard_notice): kode lebih baru dari skema DB
 * menampilkan banner admin, bukan gagal senyap.
 */
class Migrator {
    private \wpdb $wpdb;
    private string $prefix;
    private string $migrations_dir;

    /**
     * @param string|null $migrations_dir Direktori file migrasi
     *        (bawaan: core/Database/Migrations di plugin). Parameter
     *        ini ada agar tes bisa memakai direktori sementara.
     */
    public function __construct( ?\wpdb $wpdb = null, ?string $migrations_dir = null ) {
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $this->prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->migrations_dir = $migrations_dir !== null
            ? rtrim( $migrations_dir, '/' ) . '/'
            : SB_PLUGIN_DIR . 'core/Database/Migrations/';
    }

    /**
     * Nama kelas semua file migrasi yang ada, terurut.
     *
     * @return string[]
     */
    public function available_migrations(): array {
        $files = glob( $this->migrations_dir . '*.php' );
        if ( ! is_array( $files ) ) {
            return [];
        }
        sort( $files );
        return array_map(
            static fn( string $file ): string => pathinfo( $file, PATHINFO_FILENAME ),
            $files
        );
    }

    /**
     * Migrasi yang ada di kode tapi belum tercatat terpasang di DB.
     * Tidak membuat tabel apa pun — aman dipanggil di runtime untuk
     * penjaga versi skema. Bila tabel pelacak belum ada, semua
     * migrasi dianggap tertunda.
     *
     * @return string[]
     */
    public function pending_migrations(): array {
        $applied = $this->get_applied_migrations();
        return array_values( array_diff( $this->available_migrations(), $applied ) );
    }

    /**
     * Jalankan migrasi yang belum terpasang.
     *
     * @return string[] Nama migrasi yang baru dijalankan.
     * @throws \RuntimeException Bila satu migrasi gagal SQL — migrasi
     *         itu tidak dicatat terpasang dan migrasi berikutnya
     *         tidak dijalankan.
     */
    public function run(): array {
        // T-11 (0.17.27): kunci migrasi — dua aktivasi bersamaan
        // tidak menjalankan migrasi yang sama berbarengan.
        $lock_name = 'sb_migrations_' . preg_replace( '/[^A-Za-z0-9_]/', '_', $this->prefix );
        $locked = $this->wpdb->get_var(
            $this->wpdb->prepare( 'SELECT GET_LOCK(%s, 30)', $lock_name )
        );
        if ( (int) $locked !== 1 ) {
            throw new \RuntimeException(
                'Migrasi database sedang berjalan di proses lain dan kunci tidak didapat dalam 30 detik. '
                . 'Tunggu sebentar lalu nonaktifkan dan aktifkan lagi plugin.'
            );
        }

        try {
            return $this->runLocked();
        } finally {
            $this->wpdb->get_var(
                $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name )
            );
        }
    }

    /**
     * Isi run() di dalam kunci migrasi (T-11).
     *
     * @return string[] Nama migrasi yang baru dijalankan.
     */
    private function runLocked(): array {
        $this->ensure_versions_table();

        $executed = [];

        foreach ( $this->pending_migrations() as $class_name ) {
            require_once $this->migrations_dir . $class_name . '.php';
            $full_class = "SagaraBaja\\Core\\Database\\Migrations\\{$class_name}";
            if ( ! class_exists( $full_class ) ) {
                throw new \RuntimeException(
                    "Migrasi {$class_name} gagal: kelas {$full_class} tidak ditemukan di file migrasi."
                );
            }

            // T-11 (0.17.27): migrasi berjalan di atas MigrationWpdb
            // yang memeriksa error TIAP statement — kegagalan di
            // statement awal migrasi multi-statement tidak lagi
            // tertelan statement sukses sesudahnya. Exception dari
            // pembungkus menghentikan up() dan migrasi tidak
            // dicatat terpasang. Pemeriksaan last_error terakhir
            // (T10) dipertahankan sebagai jaring pengaman.
            $migration_wpdb = new MigrationWpdb( $this->wpdb );
            $migration = new $full_class( $migration_wpdb, $this->prefix );
            try {
                $migration->up();
            } catch ( \RuntimeException $e ) {
                throw new \RuntimeException(
                    "Migrasi {$class_name} gagal dan TIDAK dicatat terpasang. "
                    . 'Perbaiki penyebabnya (detail di log server) lalu nonaktifkan dan aktifkan lagi plugin untuk mencoba ulang.',
                    0,
                    $e
                );
            }

            $error = trim( (string) ( $migration_wpdb->last_error ?? '' ) );
            if ( $error === '' ) {
                $error = trim( (string) ( $this->wpdb->last_error ?? '' ) );
            }
            if ( $error !== '' ) {
                $this->wpdb->last_error = $error;
                SafeError::logDbError( $this->wpdb, "Migrasi {$class_name} gagal dan TIDAK dicatat terpasang" );
                throw new \RuntimeException(
                    "Migrasi {$class_name} gagal dan TIDAK dicatat terpasang. "
                    . 'Perbaiki penyebabnya (detail di log server) lalu nonaktifkan dan aktifkan lagi plugin untuk mencoba ulang.'
                );
            }

            $this->record_applied( $class_name );
            $executed[] = $class_name;
        }

        return $executed;
    }

    /**
     * Pastikan tabel pelacak versi schema ada.
     *
     * @throws \RuntimeException Bila tabel pelacak gagal dibuat.
     */
    private function ensure_versions_table(): void {
        $table_name = $this->prefix . 'schema_versions';
        $charset_collate = $this->wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS `{$table_name}` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `version` VARCHAR(100) NOT NULL,
            `applied_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_version` (`version`)
        ) {$charset_collate};";

        if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        if ( function_exists( 'dbDelta' ) ) {
            dbDelta( $sql );
        } else {
            // Di luar WordPress (suite tes): CREATE TABLE IF NOT
            // EXISTS yang sama lewat query langsung.
            $this->wpdb->query( $sql );
        }

        $error = trim( (string) ( $this->wpdb->last_error ?? '' ) );
        if ( $error !== '' ) {
            throw SafeError::dbException( $this->wpdb, 'Gagal membuat tabel pelacak migrasi.' );
        }
    }

    /**
     * Ambil daftar versi migrasi yang sudah pernah dijalankan.
     */
    public function get_applied_migrations(): array {
        $table_name = $this->prefix . 'schema_versions';
        // Periksa apakah tabel sudah ada
        $check = $this->wpdb->get_var( $this->wpdb->prepare( "SHOW TABLES LIKE %s", $table_name ) );
        if ( ! $check ) {
            return [];
        }

        $results = $this->wpdb->get_col( "SELECT version FROM `{$table_name}` ORDER BY id ASC" );
        return is_array( $results ) ? $results : [];
    }

    /**
     * Catat migrasi yang sukses dijalankan.
     *
     * @throws \RuntimeException Bila pencatatan gagal — migrasi yang
     *         sudah jalan tapi tidak tercatat akan dicoba lagi pada
     *         aktivasi berikutnya (migrasi idempoten), tapi kegagalan
     *         pencatatan tidak boleh senyap.
     */
    private function record_applied( string $version ): void {
        $table_name = $this->prefix . 'schema_versions';
        $result = $this->wpdb->insert(
            $table_name,
            [
                'version'    => $version,
                'applied_at' => current_time( 'mysql', true ),
            ],
            [ '%s', '%s' ]
        );
        if ( $result === false ) {
            throw SafeError::dbException(
                $this->wpdb,
                "Migrasi {$version} sudah dijalankan tetapi gagal dicatat terpasang."
            );
        }
    }
}

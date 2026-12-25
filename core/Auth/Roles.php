<?php
namespace SagaraBaja\Core\Auth;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Pengelola pendaftaran Peran (Roles) dan Hak Akses (Capabilities).
 */
class Roles {
    public const CAPS_HASH_OPTION = 'sb_roles_caps_hash';
    public const ROLE_OWNER     = 'sb_owner';
    public const ROLE_ADMIN     = 'sb_admin';
    public const ROLE_CASHIER   = 'sb_cashier';
    public const ROLE_WAREHOUSE = 'sb_warehouse';
    public const ROLE_FINANCE   = 'sb_finance';
    public const ROLE_EMPLOYEE  = 'sb_employee';
    public const ROLE_MARKETING = 'sb_marketing';
    public const ROLE_DRIVER    = 'sb_driver';
    public const ROLE_KENEK     = 'sb_kenek';

    /**
     * Daftarkan seluruh peran dan mapping capabilities.
     */
    public static function register_roles(): void {
        $definitions = self::get_role_definitions();

        foreach ( $definitions as $role_key => $data ) {
            add_role( $role_key, $data['label'], $data['caps'] );
        }

        // add_role() tidak mengubah peran yang sudah ada: sinkronkan
        // capability + nama tampilan peran lama ke definisi saat ini.
        self::sync_existing_roles( $definitions );

        // Berikan semua capability ke administrator bawaan WordPress
        $admin_role = get_role( 'administrator' );
        if ( $admin_role ) {
            foreach ( self::get_all_capabilities() as $cap ) {
                // 0.17.61: harga modal hanya Ramdan (Owner) —
                // administrator WP bawaan tidak ikut menerima cap
                // ini. 0.17.98: retur diproses kasir (keputusan
                // user 25 Des 2026), administrator ikut menerima
                // cap retur operasional tanpa modal.
                // 0.17.62: target/bonus Marketing + penggajian
                // hanya Ramdan — administrator WP tidak menerima
                // cap target dan cap penggajian.
                if ( in_array( $cap, self::owner_only_capabilities(), true ) ) {
                    $admin_role->remove_cap( $cap );
                    continue;
                }
                $admin_role->add_cap( $cap );
            }
        }
        if ( function_exists( 'update_option' ) && self::roles_caps_synced() ) {
            update_option( self::CAPS_HASH_OPTION, self::definitions_hash(), false );
        }
    }

    /**
     * Sidik jari definisi capability peran saat ini (S5). Berubah
     * bila definisi peran, daftar semua cap, atau cap khusus Owner
     * berubah pada update plugin.
     */
    public static function definitions_hash(): string {
        $payload = [
            'definitions' => self::get_role_definitions(),
            'all_caps' => self::get_all_capabilities(),
            'owner_only' => self::owner_only_capabilities(),
        ];
        return hash( 'sha256', (string) json_encode( $payload ) );
    }

    /**
     * Apakah peran tersimpan sudah sama dengan definisi saat ini?
     * Diperiksa dari peran nyata, bukan hanya option hash, agar
     * cap yang hilang manual juga terdeteksi.
     */
    public static function roles_caps_synced(): bool {
        if ( ! function_exists( 'get_role' ) ) {
            return false;
        }
        foreach ( self::get_role_definitions() as $role_key => $data ) {
            $role = get_role( $role_key );
            if ( ! $role ) {
                return false;
            }
            $caps = (array) ( $role->capabilities ?? [] );
            foreach ( $data['caps'] as $cap => $grant ) {
                if ( $grant && empty( $caps[ $cap ] ) ) {
                    return false;
                }
            }
            foreach ( array_keys( $caps ) as $cap ) {
                if ( str_starts_with( (string) $cap, 'sb_' ) && empty( $data['caps'][ $cap ] ) ) {
                    return false;
                }
            }
        }
        $admin_role = get_role( 'administrator' );
        if ( $admin_role ) {
            $caps = (array) ( $admin_role->capabilities ?? [] );
            foreach ( self::get_all_capabilities() as $cap ) {
                if ( in_array( $cap, self::owner_only_capabilities(), true ) ) {
                    if ( ! empty( $caps[ $cap ] ) ) {
                        return false;
                    }
                } elseif ( empty( $caps[ $cap ] ) ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * S5: sinkronkan capability peran sesudah update file/ZIP
     * tanpa menunggu deaktivasi-aktivasi manual. Tidak menulis
     * apa pun bila hash dan peran tersimpan sudah sama. Mengembalikan
     * true bila sesudah usaha ini peran benar-benar tersinkron.
     */
    public static function maybe_sync_roles(): bool {
        if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
            return self::roles_caps_synced();
        }
        $hash = self::definitions_hash();
        if ( (string) get_option( self::CAPS_HASH_OPTION, '' ) === $hash
            && self::roles_caps_synced() ) {
            return true;
        }
        self::register_roles();
        if ( ! self::roles_caps_synced() ) {
            return false;
        }
        update_option( self::CAPS_HASH_OPTION, $hash, false );
        return true;
    }

    /**
     * Capability khusus Ramdan (sb_owner): modal, target,
     * penggajian, dan pengaturan toko. Administrator WordPress
     * TIDAK menerimanya (audit B — dulu sb_manage_settings ikut
     * diberikan sehingga administrator bisa membuka Pengaturan,
     * membuat jabatan bercap modal, dan mencentang dirinya
     * menjadi sb_owner), dan jabatan kustom tidak boleh
     * menerimanya lewat PositionsAdmin.
     *
     * @return string[]
     */
    public static function owner_only_capabilities(): array {
        return [
            Capabilities::MANAGE_SETTINGS,
            Capabilities::MANAGE_COST_PRICE,
            Capabilities::MANAGE_SALES_TARGET,
            Capabilities::VIEW_PAYROLL,
            Capabilities::PROCESS_PAYROLL,
            Capabilities::LOCK_PAYROLL,
        ];
    }

    /**
     * Hapus peran kustom saat uninstall jika diperlukan.
     */
    public static function remove_roles(): void {
        $roles = [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_CASHIER,
            self::ROLE_WAREHOUSE,
            self::ROLE_FINANCE,
            self::ROLE_EMPLOYEE,
            self::ROLE_MARKETING,
            self::ROLE_DRIVER,
            self::ROLE_KENEK,
        ];

        foreach ( $roles as $role ) {
            remove_role( $role );
        }
    }

    /**
     * Sinkronkan peran yang sudah tersimpan dengan definisi saat ini.
     * Hanya berjalan bila global $wp_roles tersedia (aktivasi plugin
     * di WordPress nyata); di luar itu diam dan tidak berbuat apa-apa.
     * Untuk tiap peran: tambah cap definisi yang belum dimiliki, hapus
     * cap berawalan 'sb_' yang dimiliki tapi tidak ada di definisi
     * (mis. sb_manage_settings yang dicabut dari sb_admin), dan
     * perbarui nama tampilan bila berbeda (mis. 'SB Owner' lama
     * menjadi 'Owner'). Cap inti WordPress tidak disentuh, dan
     * peran administrator bawaan tidak disentuh di sini.
     */
    private static function sync_existing_roles( array $definitions ): void {
        if ( ! isset( $GLOBALS['wp_roles'] ) || ! is_object( $GLOBALS['wp_roles'] ) ) {
            return;
        }
        $wp_roles = $GLOBALS['wp_roles'];
        if ( ! isset( $wp_roles->roles ) || ! is_array( $wp_roles->roles ) ) {
            return;
        }
        $names_changed = false;
        foreach ( $definitions as $role_key => $data ) {
            $role = get_role( $role_key );
            if ( ! $role ) {
                continue;
            }
            foreach ( $data['caps'] as $cap => $grant ) {
                if ( $grant && empty( $role->capabilities[ $cap ] ) ) {
                    $role->add_cap( $cap );
                }
            }
            foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
                if ( str_starts_with( (string) $cap, 'sb_' ) && empty( $data['caps'][ $cap ] ) ) {
                    $role->remove_cap( $cap );
                }
            }
            if ( ( $wp_roles->roles[ $role_key ]['name'] ?? '' ) !== $data['label'] ) {
                $wp_roles->roles[ $role_key ]['name'] = $data['label'];
                $names_changed = true;
            }
        }
        if ( $names_changed && isset( $wp_roles->role_key ) && is_string( $wp_roles->role_key ) ) {
            update_option( $wp_roles->role_key, $wp_roles->roles );
        }
    }

    /**
     * Definisi lengkap peran dan capability.
     */
    public static function get_role_definitions(): array {
        $read_cap = [ 'read' => true ];

        return [
            self::ROLE_OWNER => [
                'label' => __( 'Owner', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, array_fill_keys( self::get_all_capabilities(), true ), [
                    // 0.17.7 — cap inti WordPress untuk kelola pengguna:
                    // hanya Owner yang boleh memberi peran (dipakai Grup 2/3).
                    'create_users'  => true,
                    'edit_users'    => true,
                    'list_users'    => true,
                    'promote_users' => true,
                    'delete_users'  => true,
                    'remove_users'  => true,
                ] ),
            ],
            self::ROLE_ADMIN => [
                'label' => __( 'Admin', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::ACCESS_DASHBOARD       => true,
                    Capabilities::VIEW_AUDIT_LOGS        => true,
                    // 0.17.63: Uji Otomatis hanya Owner/Admin.
                    Capabilities::RUN_SELF_TEST          => true,
                    // 0.17.64: Peta Alur hanya Owner/Admin.
                    Capabilities::VIEW_FLOW_MAP          => true,
                    // 0.17.69: Kosongkan Data Uji khusus staging
                    // hanya Owner/Admin (server tetap menolak di
                    // luar staging walau cap ini dimiliki).
                    Capabilities::WIPE_TEST_DATA         => true,
                    Capabilities::VIEW_INVENTORY         => true,
                    Capabilities::VIEW_STOCK_VALUE       => true,
                    Capabilities::MANAGE_INVENTORY       => true,
                    Capabilities::DELETE_MASTER          => true,
                    Capabilities::APPROVE_STOCK_OPNAME   => true,
                    Capabilities::ACCESS_POS             => true,
                    Capabilities::VIEW_SALES             => true,
                    Capabilities::PROCESS_SALE           => true,
                    Capabilities::MANAGE_SHIFTS          => true,
                    Capabilities::CREATE_SALES           => true,
                    // 0.17.98: Admin memproses retur operasional
                    // (tanpa modal — modal tetap hanya Ramdan).
                    Capabilities::CREATE_SALE_RETURN     => true,
                    Capabilities::CREATE_INVOICE_RESMI   => true,
                    Capabilities::CREATE_NOTA_NONRESMI   => true,
                    Capabilities::MANAGE_SPECIAL_CUSTOMERS => true,
                    Capabilities::VIEW_PURCHASING        => true,
                    Capabilities::VIEW_PURCHASE_PRICE    => true,
                    Capabilities::MANAGE_PURCHASING      => true,
                    Capabilities::RECEIVE_GOODS          => true,
                    Capabilities::PAY_SUPPLIER           => true,
                    // 0.17.21 (RENDAH): Admin ikut memegang jurnal
                    // agar koreksi jurnal (pembalik) bisa dilakukan
                    // Owner/Admin/Keuangan, bukan Owner saja saat
                    // Keuangan tidak ada orangnya.
                    Capabilities::VIEW_ACCOUNTING        => true,
                    Capabilities::MANAGE_JOURNAL         => true,
                    Capabilities::VIEW_EMPLOYEES         => true,
                    Capabilities::MANAGE_EMPLOYEES       => true,
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::APPROVE_LEAVE          => true,
                    Capabilities::APPROVE_OVERTIME       => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            self::ROLE_CASHIER => [
                'label' => __( 'Kasir', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    // 0.17.89 (keputusan user 25 Des 2026 — meja kasir
                    // baru): kasir TIDAK berjualan — tanpa CREATE_SALES,
                    // tanpa ACCESS_POS, tanpa MANAGE_SHIFTS. Kasir
                    // menerima uang penjualan Marketing di /kasir/,
                    // melihat dokumen + laba harian, dan absensi.
                    Capabilities::VIEW_SALES             => true,
                    Capabilities::PROCESS_SALE           => true,
                    Capabilities::VIEW_INVENTORY         => true,
                    // 0.17.61: kasir menerima uang penjualan marketing,
                    // riwayat transaksi, administrasi + laba.
                    Capabilities::ACCESS_DASHBOARD       => true,
                    Capabilities::VIEW_PROFIT            => true,
                    // 0.17.61: batalkan penjualan hanya Ramdan + kasir.
                    Capabilities::VOID_TRANSACTION       => true,
                    // 0.17.98 (keputusan user 25 Des 2026): retur
                    // diproses KASIR — barang fisik kembali di meja
                    // kasir. Marketing hanya melihat riwayat retur
                    // penjualan miliknya.
                    Capabilities::CREATE_SALE_RETURN     => true,
                    // 0.17.62: kasir men-scan QR absensi karyawan.
                    Capabilities::SCAN_EMPLOYEE_QR       => true,
                    // 0.17.62: Ramdan tidak di tempat — kasir boleh
                    // approve SEMENTARA PO + kasbon (teraudit
                    // "approve sementara kasir"); Ramdan approve utama.
                    Capabilities::APPROVE_PO             => true,
                    Capabilities::APPROVE_KASBON         => true,
                    Capabilities::VIEW_PURCHASING        => true,
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            self::ROLE_WAREHOUSE => [
                'label' => __( 'Gudang', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::VIEW_INVENTORY         => true,
                    Capabilities::MANAGE_INVENTORY       => true,
                    Capabilities::VIEW_PURCHASING        => true,
                    // 0.17.17 (T11): Gudang menerima barang (GR) —
                    // tanpa cap PO dan tanpa cap bayar hutang.
                    Capabilities::RECEIVE_GOODS          => true,
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            self::ROLE_FINANCE => [
                'label' => __( 'Keuangan', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::ACCESS_DASHBOARD       => true,
                    // Audit B: sb_finance legacy TIDAK lagi melihat
                    // nilai stok/HPP (VIEW_STOCK_VALUE dicabut) —
                    // modal hanya Ramdan. Halaman Stok tetap bisa
                    // dibuka baca-saja untuk jumlah saja.
                    Capabilities::VIEW_INVENTORY         => true,
                    Capabilities::VIEW_AUDIT_LOGS        => true,
                    Capabilities::VIEW_ACCOUNTING        => true,
                    Capabilities::MANAGE_JOURNAL         => true,
                    Capabilities::CLOSE_PERIOD           => true,
                    // Audit B: tanpa VIEW_FINANCIAL_REPORTS —
                    // laba rugi/neraca/HPP bukan hak Keuangan
                    // legacy (laba hanya Kasir + Owner). Kas &
                    // jurnal operasional tetap lewat
                    // VIEW_ACCOUNTING di atas.
                    Capabilities::CREATE_INVOICE_RESMI   => true,
                    Capabilities::CREATE_NOTA_NONRESMI   => true,
                    Capabilities::VIEW_PURCHASING        => true,
                    Capabilities::VIEW_PURCHASE_PRICE    => true,
                    // 0.17.17 (T11): Keuangan membayar hutang supplier —
                    // tanpa cap PO dan tanpa cap terima barang.
                    Capabilities::PAY_SUPPLIER           => true,
                    // 0.17.62: penggajian hanya Ramdan (Owner) —
                    // Keuangan tidak lagi memegang cap penggajian.
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            self::ROLE_EMPLOYEE => [
                'label' => __( 'Karyawan', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            // 0.17.3 — Marketing (keputusan user 6 Des 2026: peran baru
            // sb_marketing; menutup pertanyaan terbuka §4 PROGRESS).
            // Pekerjaannya: Penjualan (lihat) + Pembelian (buat/setujui
            // PO — PO adalah dokumen yang ia tandatangani di cetakan).
            // 0.17.17 (T11): Marketing HANYA PO — menerima barang
            // (sb_receive_goods, Gudang) dan membayar hutang supplier
            // (sb_pay_supplier, Keuangan) bukan haknya.
            // 0.17.20: Marketing mendapat VIEW_INVENTORY (lihat stok
            // saja, pola yang sama seperti Kasir) agar PO tidak dibuat
            // "buta" tanpa tahu sisa stok — skenario live 2 Marketing
            // + 1 Kasir + Owner. Mutasi stok tetap MANAGE_INVENTORY.
            // TANPA cap admin/super-admin: tanpa sb_manage_settings,
            // tanpa sb_edit_pos_price, tanpa POS/kasir, tanpa kelola
            // inventory, akuntansi, payroll, dan kelola karyawan.
            self::ROLE_MARKETING => [
                'label' => __( 'Marketing', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::ACCESS_DASHBOARD       => true,
                    Capabilities::VIEW_SALES             => true,
                    // 0.17.61: konsumen beli ke Marketing — ia membuat
                    // penjualan sampai nota/invoice terbit (tanpa
                    // terima uang: tanpa PROCESS_SALE/shift), dicetak
                    // + dibayar di kasir. Daftar penjualan/PO hanya
                    // punya sendiri (filter server-side).
                    Capabilities::CREATE_SALES           => true,
                    Capabilities::CREATE_INVOICE_RESMI   => true,
                    Capabilities::CREATE_NOTA_NONRESMI   => true,
                    Capabilities::VIEW_INVENTORY         => true,
                    Capabilities::VIEW_PURCHASING        => true,
                    Capabilities::VIEW_PURCHASE_PRICE    => true,
                    Capabilities::MANAGE_PURCHASING      => true,
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            // 0.17.7 — Driver & Kenek (keputusan user 7 Des 2026: peran
            // login sendiri untuk jabatan Driver/Kenek di master
            // karyawan). Haknya sama persis seperti Karyawan: hanya
            // absensi + data diri sendiri.
            self::ROLE_DRIVER => [
                'label' => __( 'Driver', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
            self::ROLE_KENEK => [
                'label' => __( 'Kenek', 'sagara-baja-suite' ),
                'caps'  => array_merge( $read_cap, [
                    Capabilities::RECORD_ATTENDANCE      => true,
                    Capabilities::VIEW_OWN_DATA          => true,
                ] ),
            ],
        ];
    }

    /**
     * Peran yang bisa diberikan ke pengguna (dipakai Grup 2/3).
     * Urutan tampil: Owner, Admin, Kasir, Marketing, Gudang,
     * Keuangan, Driver, Kenek.
     * 0.17.20: Gudang + Keuangan ikut bisa diberikan lewat UI —
     * sebelumnya terima barang (GR) dan bayar supplier praktis
     * hanya bisa Owner/Admin karena dua peran ini tidak muncul
     * di pemilih peran (skenario live 2 Marketing + 1 Kasir +
     * Owner: peran ini ditempelkan ke akun yang ada seperlunya).
     */
    public static function legacy_role_keys(): array {
        return [
            self::ROLE_WAREHOUSE,
            self::ROLE_FINANCE,
            self::ROLE_DRIVER,
            self::ROLE_KENEK,
        ];
    }

    /**
     * Peran yang bisa diberikan sesudah pemecahan plugin 0.17.61.
     * Gudang/Keuangan/Driver/Kenek tidak lagi ditawarkan. Definisi
     * lama tetap dipertahankan satu tahap agar akun lama tidak
     * kehilangan capability sebelum ditinjau; Driver/Kenek
     * dimigrasikan ke Karyawan, sedangkan Gudang/Keuangan TIDAK
     * otomatis dinaikkan ke Admin.
     */
    public static function assignable_role_keys(): array {
        $keys = [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_CASHIER,
            self::ROLE_MARKETING,
            self::ROLE_EMPLOYEE,
        ];

        foreach ( self::position_role_keys() as $key ) {
            if ( ! in_array( $key, $keys, true ) ) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * Migrasi aman role lama Driver/Kenek ke Karyawan.
     * Capability kedua role lama sama persis dengan Karyawan.
     * Gudang/Keuangan sengaja tidak disentuh karena Admin adalah
     * kenaikan hak besar dan wajib ditinjau per akun.
     *
     * @return array{migrated_users:int,updated_positions:int,legacy_roles_pending_review:string[]}
     */
    public static function migrate_legacy_employee_roles(): array {
        $migrated = 0;
        if ( function_exists( 'get_users' ) ) {
            foreach ( [ self::ROLE_DRIVER, self::ROLE_KENEK ] as $legacy_role ) {
                $users = get_users( [ 'role' => $legacy_role ] );
                if ( ! is_array( $users ) ) {
                    continue;
                }
                foreach ( $users as $user ) {
                    $user_id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : (int) $user;
                    if ( $user_id <= 0 ) {
                        continue;
                    }
                    $wp_user = $user;
                    if ( ! is_object( $wp_user ) || ! method_exists( $wp_user, 'add_role' ) ) {
                        $wp_user = class_exists( 'WP_User' ) ? new \WP_User( $user_id ) : null;
                    }
                    if ( $wp_user && method_exists( $wp_user, 'add_role' ) && method_exists( $wp_user, 'remove_role' ) ) {
                        $wp_user->add_role( self::ROLE_EMPLOYEE );
                        $wp_user->remove_role( $legacy_role );
                        $migrated++;
                    }
                }
            }
        }

        $updated_positions = 0;
        if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
            $wpdb = $GLOBALS['wpdb'];
            $table = $wpdb->prefix . 'sb_positions';
            try {
                $check = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
                if ( $check ) {
                    foreach ( [ self::ROLE_DRIVER, self::ROLE_KENEK ] as $legacy_role ) {
                        $result = $wpdb->update(
                            $table,
                            [ 'role_key' => self::ROLE_EMPLOYEE ],
                            [ 'role_key' => $legacy_role ]
                        );
                        if ( is_int( $result ) ) {
                            $updated_positions += $result;
                        }
                    }
                }
            } catch ( \Throwable $e ) {
                // Tabel jabatan belum ada sebelum migrasi 023; aktivasi
                // Core tetap lanjut dan migrasi database berjalan sesudahnya.
            }
        }

        return [
            'migrated_users' => $migrated,
            'updated_positions' => $updated_positions,
            'legacy_roles_pending_review' => [ self::ROLE_WAREHOUSE, self::ROLE_FINANCE ],
        ];
    }

    /**
     * Peran yang akunnya boleh ditautkan ke data karyawan (0.17.51):
     * semua peran yang bisa diberikan + SB Karyawan. Sebelumnya form
     * karyawan hanya menawarkan pemegang sb_employee, padahal akun
     * operasional (Kasir/Admin/dll.) tidak pernah diberi peran itu —
     * dropdown Akun Login selalu kosong dan nama pelaku di cetakan
     * jatuh ke label jabatan.
     *
     * @return string[]
     */
    public static function linkable_role_keys(): array {
        // Akun legacy yang belum ditinjau tetap bisa ditautkan agar
        // data karyawan tidak terputus selama migrasi bertahap.
        return array_values( array_unique( array_merge(
            self::assignable_role_keys(),
            self::legacy_role_keys()
        ) ) );
    }

    /**
     * role_key jabatan kustom dari master Jabatan (tanpa peran
     * istimewa administrator/Owner). Tabel belum ada (migrasi
     * 023 belum jalan) = daftar kosong, bukan error.
     *
     * @return string[]
     */
    public static function position_role_keys(): array {
        if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
            return [];
        }
        $wpdb  = $GLOBALS['wpdb'];
        $table = $wpdb->prefix . 'sb_positions';
        try {
            $check = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( ! $check ) {
                return [];
            }
            $keys = $wpdb->get_col(
                "SELECT DISTINCT role_key FROM `{$table}` WHERE role_key IS NOT NULL AND role_key <> ''"
            );
        } catch ( \Throwable $e ) {
            return [];
        }
        if ( ! is_array( $keys ) ) {
            return [];
        }
        return array_values( array_filter(
            array_map( static fn( $k ): string => trim( (string) $k ), $keys ),
            static fn( string $k ): bool => $k !== '' && $k !== 'administrator' && ! in_array( $k, [ self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_CASHIER, self::ROLE_MARKETING, self::ROLE_EMPLOYEE, self::ROLE_WAREHOUSE, self::ROLE_FINANCE, self::ROLE_DRIVER, self::ROLE_KENEK ], true )
        ) );
    }

    /**
     * Label tampilan satu peran assignable: definisi bawaan,
     * atau nama peran WP untuk jabatan kustom, atau kuncinya.
     */
    public static function role_label( string $key ): string {
        $definitions = self::get_role_definitions();
        if ( isset( $definitions[ $key ] ) ) {
            return (string) $definitions[ $key ]['label'];
        }
        if ( function_exists( 'get_role' ) ) {
            $role = get_role( $key );
            if ( $role && isset( $role->name ) && (string) $role->name !== '' ) {
                return (string) $role->name;
            }
        }
        return $key;
    }

    /**
     * Ambil seluruh daftar capability yang ada.
     */
    public static function get_all_capabilities(): array {
        $reflection = new \ReflectionClass( Capabilities::class );
        return array_values( $reflection->getConstants() );
    }
}

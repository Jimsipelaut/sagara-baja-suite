<?php
namespace SagaraBaja\Modules\Inventory\Admin;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Frontend\PageManager;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Modules\Inventory\Frontend\StockFrontend;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\CsvImportService;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;
use SagaraBaja\Modules\Inventory\Seeders\DummyDataSeeder;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Antarmuka Back-Office Admin untuk Modul Inventory & Master Data.
 */
class InventoryAdmin {
    public static function register(): void {
        add_action( 'admin_menu', [ self::class, 'add_menus' ], 20 );
        add_action( 'admin_post_sb_seed_dummy_products', [ self::class, 'handle_seed_dummy' ] );
        add_action( 'admin_post_sb_save_product', [ self::class, 'handle_save_product' ] );
        add_action( 'admin_post_sb_delete_product', [ self::class, 'handle_delete_product' ] );
        add_action( 'admin_post_sb_import_products_preview', [ self::class, 'handle_import_preview' ] );
        add_action( 'admin_post_sb_import_products_run', [ self::class, 'handle_import_run' ] );
        add_action( 'admin_post_sb_import_products_sample', [ self::class, 'handle_import_sample' ] );
    }

    /**
     * CRUD produk hanya untuk Super Admin (sb_manage_products).
     * Akun administrator bawaan WordPress ikut boleh, mengikuti pola
     * edit harga POS (EDIT_POS_PRICE).
     */
    private static function can_manage_products(): bool {
        return current_user_can( Capabilities::MANAGE_PRODUCTS ) || current_user_can( 'manage_options' );
    }

    public static function add_menus(): void {
        // Submenu: Master Barang
        add_submenu_page(
            'sagara-baja',
            __( 'Master Barang & Harga', 'sagara-baja-suite' ),
            __( 'Master Barang', 'sagara-baja-suite' ),
            Capabilities::VIEW_INVENTORY,
            'sb-products',
            [ self::class, 'render_products_page' ]
        );

        // Submenu: Impor Barang (0.17.59) — hanya pengelola master
        // barang (Owner/Admin), sama seperti CRUD produk.
        add_submenu_page(
            'sagara-baja',
            __( 'Impor Barang dari CSV', 'sagara-baja-suite' ),
            __( 'Impor Barang', 'sagara-baja-suite' ),
            Capabilities::MANAGE_PRODUCTS,
            'sb-import-products',
            [ self::class, 'render_import_page' ]
        );

        // Submenu jalan pintas ke permukaan frontend yang sudah ada.
        // Capability sama dengan gerbang halamannya: kendaraan dan
        // opname dikelola pemegang MANAGE_INVENTORY (Owner/Admin).
        add_submenu_page(
            'sagara-baja',
            __( 'Kendaraan', 'sagara-baja-suite' ),
            __( 'Kendaraan', 'sagara-baja-suite' ),
            Capabilities::MANAGE_INVENTORY,
            'sb-vehicles',
            [ self::class, 'render_vehicles_redirect' ]
        );
        add_submenu_page(
            'sagara-baja',
            __( 'Stock Opname', 'sagara-baja-suite' ),
            __( 'Stock Opname', 'sagara-baja-suite' ),
            Capabilities::MANAGE_INVENTORY,
            'sb-stock-opname',
            [ self::class, 'render_opname_redirect' ]
        );

        // Submenu: Kartu Stok
        add_submenu_page(
            'sagara-baja',
            __( 'Kartu Stok Material', 'sagara-baja-suite' ),
            __( 'Kartu Stok', 'sagara-baja-suite' ),
            Capabilities::VIEW_INVENTORY,
            'sb-stock-moves',
            [ self::class, 'render_stock_moves_page' ]
        );
    }

    public static function render_vehicles_redirect(): void {
        wp_safe_redirect( add_query_arg(
            [ 'view' => 'master', 'master_tab' => 'vehicles' ],
            PageManager::page_url( 'sb_stock_page_id', 'stok' )
        ) );
        exit;
    }

    public static function render_opname_redirect(): void {
        wp_safe_redirect( add_query_arg(
            'tab',
            'opname',
            PageManager::page_url( 'sb_stock_page_id', 'stok' )
        ) );
        exit;
    }

    /**
     * Handler untuk inisialisasi data dummy barang material.
     * Hanya Super Admin (sb_manage_products, pola yang sama seperti
     * handler produk) — petugas gudang (sb_manage_inventory) tidak
     * boleh memuat data dummy ke database produksi.
     */
    public static function handle_seed_dummy(): void {
        if ( ! self::can_manage_products() ) {
            wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
        }

        check_admin_referer( 'sb_seed_dummy_action', 'sb_seed_dummy_nonce' );

        // Kegagalan seeder (termasuk TypeError) tidak boleh menjadi
        // halaman error WordPress: kembali ke daftar dengan pesan
        // bersih (notice ?error= sudah dirender halaman ini), detail
        // teknisnya ke error_log (batch error mentah).
        try {
            ( new DummyDataSeeder() )->run();
        } catch ( \Throwable $e ) {
            SafeError::logThrowable( $e, 'Gagal memuat data dummy material bangunan' );
            wp_safe_redirect( add_query_arg(
                [ 'page' => 'sb-products', 'error' => SafeError::publicMessage( $e, 'Gagal memuat data dummy material bangunan. Coba lagi; bila berulang, hubungi pengelola.' ) ],
                admin_url( 'admin.php' )
            ) );
            exit;
        }

        wp_safe_redirect( add_query_arg( [ 'page' => 'sb-products', 'seeded' => '1' ], admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Handler simpan produk (tambah baru bila product_id kosong,
     * ubah bila terisi). SKU tidak bisa diubah lewat sini.
     */
    public static function handle_save_product(): void {
        if ( ! self::can_manage_products() ) {
            wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
        }

        check_admin_referer( 'sb_save_product_action', 'sb_save_product_nonce' );

        $product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
        $back = add_query_arg( [ 'page' => 'sb-products' ], admin_url( 'admin.php' ) );
        if ( $product_id > 0 ) {
            $back = add_query_arg( [ 'action' => 'edit', 'id' => $product_id ], $back );
        } else {
            $back = add_query_arg( [ 'action' => 'add' ], $back );
        }

        $data = [
            'barcode'              => isset( $_POST['barcode'] ) ? sanitize_text_field( wp_unslash( $_POST['barcode'] ) ) : '',
            'name'                 => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
            'category_id'          => isset( $_POST['category_id'] ) ? (int) $_POST['category_id'] : 0,
            'base_unit_id'         => isset( $_POST['base_unit_id'] ) ? (int) $_POST['base_unit_id'] : 0,
            'thickness_mm'         => isset( $_POST['thickness_mm'] ) ? sanitize_text_field( wp_unslash( $_POST['thickness_mm'] ) ) : '',
            'cost_price'           => isset( $_POST['cost_price'] ) ? MoneyFormat::parse_post_money( $_POST['cost_price'] ) : 0,
            'sell_price_retail'    => isset( $_POST['sell_price_retail'] ) ? MoneyFormat::parse_post_money( $_POST['sell_price_retail'] ) : 0,
            'sell_price_wholesale' => isset( $_POST['sell_price_wholesale'] ) ? MoneyFormat::parse_post_money( $_POST['sell_price_wholesale'] ) : 0,
            'sell_price_project'   => isset( $_POST['sell_price_project'] ) ? MoneyFormat::parse_post_money( $_POST['sell_price_project'] ) : 0,
            'min_stock'            => isset( $_POST['min_stock'] ) ? MoneyFormat::parse_post_decimal( $_POST['min_stock'] ) : 0,
        ];

        $repo = new ProductRepository();
        // 0.17.61/0.17.90: harga modal hanya Ramdan (Owner) isi/ubah.
        // Peran lain: kunci cost_price DIBUANG agar repository tidak
        // mengira modal diubah (jurnal selisih hanya dari Ramdan).
        if ( ! current_user_can( Capabilities::MANAGE_COST_PRICE ) ) {
            if ( $product_id > 0 ) {
                unset( $data['cost_price'] );
            } else {
                $data['cost_price'] = 0;
            }
        }
        try {
            if ( $product_id > 0 ) {
                $repo->update( $product_id, $data );
            } else {
                $data['sku'] = isset( $_POST['sku'] ) ? sanitize_text_field( wp_unslash( $_POST['sku'] ) ) : '';
                $repo->create( $data );
            }
        } catch ( \InvalidArgumentException | \RuntimeException $e ) {
            // Nilai yang sudah diketik ikut dibawa lewat parameter f_*
            // supaya form kembali terisi (bukan kosong) beserta pesan
            // errornya. add_query_arg sudah meng-encode nilai sekali —
            // jangan rawurlencode lagi (akan tampil sebagai %20/%27).
            $args = [ 'error' => $e->getMessage() ];
            foreach ( array_keys( $data ) as $key ) {
                $args[ 'f_' . $key ] = (string) $data[ $key ];
            }
            wp_safe_redirect( add_query_arg( $args, $back ) );
            exit;
        }

        wp_safe_redirect( add_query_arg( [ 'page' => 'sb-products', 'saved' => '1' ], admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Handler hapus permanen produk. Hanya Super Admin.
     * Ditolak (dengan pesan) bila produk sudah punya riwayat
     * stok/penjualan/pembelian — penjaganya di ProductRepository::delete().
     */
    public static function handle_delete_product(): void {
        if ( ! self::can_manage_products() ) {
            wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini.', 'sagara-baja-suite' ) );
        }

        check_admin_referer( 'sb_delete_product_action', 'sb_delete_product_nonce' );

        $product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;

        $repo = new ProductRepository();
        try {
            $repo->delete( $product_id );
        } catch ( \InvalidArgumentException | \RuntimeException $e ) {
            wp_safe_redirect( add_query_arg( [ 'page' => 'sb-products', 'error' => $e->getMessage() ], admin_url( 'admin.php' ) ) );
            exit;
        }

        wp_safe_redirect( add_query_arg( [ 'page' => 'sb-products', 'deleted' => '1' ], admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Render Halaman Master Barang & Harga Bertingkat.
     */
    public static function render_products_page(): void {
        if ( ! current_user_can( Capabilities::VIEW_INVENTORY ) ) {
            wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
        }

        $can_manage = self::can_manage_products();
        $action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';
        if ( $can_manage && ( $action === 'add' || $action === 'edit' ) ) {
            self::render_product_form( $action === 'edit' ? (int) ( $_GET['id'] ?? 0 ) : 0 );
            return;
        }

        $repo = new ProductRepository();
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $products = $repo->all( [ 'search' => $search ] );
        $colspan = $can_manage ? 12 : 11;
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'Master Barang & Harga Bertingkat', 'sagara-baja-suite' ); ?></h1>

            <?php if ( $can_manage ) : ?>
                <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-products', 'action' => 'add' ], admin_url( 'admin.php' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Tambah Barang', 'sagara-baja-suite' ); ?></a>
                <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-import-products' ], admin_url( 'admin.php' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Impor dari CSV', 'sagara-baja-suite' ); ?></a>
            <?php endif; ?>

            <?php if ( current_user_can( Capabilities::MANAGE_INVENTORY ) && empty( $products ) ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block; margin-left:15px;">
                    <input type="hidden" name="action" value="sb_seed_dummy_products">
                    <?php wp_nonce_field( 'sb_seed_dummy_action', 'sb_seed_dummy_nonce' ); ?>
                    <button type="submit" class="button button-primary">
                        <?php esc_html_e( 'Muat Data Dummy Material Bangunan', 'sagara-baja-suite' ); ?>
                    </button>
                </form>
            <?php endif; ?>

            <?php if ( isset( $_GET['seeded'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Master data dummy material bangunan dan stok awal berhasil dimuat!', 'sagara-baja-suite' ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['saved'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Data barang berhasil disimpan.', 'sagara-baja-suite' ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['deleted'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Barang berhasil dihapus.', 'sagara-baja-suite' ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['error'] ) ) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ); ?></p></div>
            <?php endif; ?>

            <form method="get" style="margin-top: 15px;">
                <input type="hidden" name="page" value="sb-products">
                <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Cari SKU, Barcode, atau Nama...', 'sagara-baja-suite' ); ?>">
                <button type="submit" class="button"><?php esc_html_e( 'Cari', 'sagara-baja-suite' ); ?></button>
            </form>

            <div style="overflow-x:auto;">
            <table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
                <thead>
                    <tr>
                        <th style="width: 100px; white-space:nowrap;"><?php esc_html_e( 'SKU', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 200px;"><?php esc_html_e( 'Nama Barang Material', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 110px;"><?php esc_html_e( 'Kategori', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 60px; white-space:nowrap;"><?php esc_html_e( 'Satuan', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 100px;"><?php esc_html_e( 'Ketebalan', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 90px;"><?php esc_html_e( 'Harga Pokok', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 90px;"><?php esc_html_e( 'Retail', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 90px;"><?php esc_html_e( 'Grosir', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 90px;"><?php esc_html_e( 'Proyek', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 90px;"><?php esc_html_e( 'Total Stok', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 70px; white-space:nowrap;"><?php esc_html_e( 'Status', 'sagara-baja-suite' ); ?></th>
                        <?php if ( $can_manage ) : ?>
                            <th style="width: 110px;"><?php esc_html_e( 'Aksi', 'sagara-baja-suite' ); ?></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( empty( $products ) ) : ?>
                        <tr><td colspan="<?php echo esc_attr( (string) $colspan ); ?>"><?php esc_html_e( 'Belum ada barang terdaftar. Silakan klik tombol "Muat Data Dummy Material Bangunan" di atas.', 'sagara-baja-suite' ); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ( $products as $p ) : ?>
                            <?php $is_active = (int) ( $p['is_active'] ?? 1 ) === 1; ?>
                            <tr<?php echo $is_active ? '' : ' style="opacity:0.6;"'; ?>>
                                <td><strong><?php echo esc_html( $p['sku'] ); ?></strong></td>
                                <td><?php echo esc_html( $p['name'] ); ?></td>
                                <td><?php echo esc_html( $p['category_name'] ?? '-' ); ?></td>
                                <td><?php echo esc_html( $p['unit_code'] ?? '-' ); ?></td>
                                <td>
                                    <?php $tcolor = ThicknessColorService::for_thickness( $p['thickness_mm'] ?? null ); ?>
                                    <?php if ( isset( $p['thickness_mm'] ) && $p['thickness_mm'] !== null ) : ?>
                                        <?php echo esc_html( number_format( (float) $p['thickness_mm'], 1, ',', '.' ) ); ?> mm
                                        <?php if ( $tcolor ) : ?>
                                            <span style="<?php echo esc_attr( ThicknessColorService::badge_style( $tcolor ) ); ?>"><?php echo esc_html( $tcolor['name'] ); ?></span>
                                        <?php endif; ?>
                                    <?php else : ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?php echo current_user_can( Capabilities::MANAGE_COST_PRICE ) ? 'Rp ' . number_format( ProductRepository::effectiveCost( $p ), 0, ',', '.' ) : '—'; ?></td>
                                <td><strong>Rp <?php echo number_format( (float) $p['sell_price_retail'], 0, ',', '.' ); ?></strong></td>
                                <td>Rp <?php echo number_format( (float) $p['sell_price_wholesale'], 0, ',', '.' ); ?></td>
                                <td>Rp <?php echo number_format( (float) $p['sell_price_project'], 0, ',', '.' ); ?></td>
                                <td>
                                    <strong><?php echo MoneyFormat::qty( (float) $p['total_stock'] ); ?></strong>
                                    <?php echo esc_html( $p['unit_code'] ?? '' ); ?>
                                </td>
                                <td>
                                    <?php if ( $is_active ) : ?>
                                        <span style="color:#15803d; font-weight:600;"><?php esc_html_e( 'Aktif', 'sagara-baja-suite' ); ?></span>
                                    <?php else : ?>
                                        <span style="color:#b91c1c; font-weight:600;"><?php esc_html_e( 'Nonaktif', 'sagara-baja-suite' ); ?></span>
                                    <?php endif; ?>
                                </td>
                                <?php if ( $can_manage ) : ?>
                                    <td>
                                        <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-products', 'action' => 'edit', 'id' => (int) $p['id'] ], admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Ubah', 'sagara-baja-suite' ); ?></a>
                                        |
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" data-sb-confirm="<?php echo esc_attr( __( 'Hapus barang ini secara permanen? Tindakan ini tidak bisa dibatalkan.', 'sagara-baja-suite' ) ); ?>">
                                            <input type="hidden" name="action" value="sb_delete_product">
                                            <input type="hidden" name="product_id" value="<?php echo esc_attr( (string) (int) $p['id'] ); ?>">
                                            <?php wp_nonce_field( 'sb_delete_product_action', 'sb_delete_product_nonce' ); ?>
                                            <button type="submit" class="button-link" style="color:#b91c1c; cursor:pointer;"><?php esc_html_e( 'Hapus', 'sagara-baja-suite' ); ?></button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
    }

    /**
     * Render form tambah/ubah produk. SKU hanya bisa diisi saat tambah
     * baru; saat ubah, SKU tampil read-only dan tidak dikirim.
     */
    private static function render_product_form( int $product_id ): void {
        $repo = new ProductRepository();
        $product = null;
        if ( $product_id > 0 ) {
            $product = $repo->find_by_id( $product_id );
            if ( ! $product ) {
                wp_die( esc_html__( 'Produk tidak ditemukan.', 'sagara-baja-suite' ) );
            }
        }

        global $wpdb;
        $prefix = $wpdb->prefix . SB_TABLE_PREFIX;
        $categories = $wpdb->get_results( "SELECT id, name FROM `{$prefix}categories` ORDER BY name ASC", \ARRAY_A );
        $units = $wpdb->get_results( "SELECT id, code, name FROM `{$prefix}units` ORDER BY name ASC", \ARRAY_A );

        $is_edit = $product !== null;
        // Nilai kiriman yang gagal validasi (parameter f_*) didahulukan
        // supaya form kembali terisi; bila tidak ada, pakai data produk
        // dari database (form ubah) atau nilai default (form tambah).
        $v = static function ( string $key, $default = '' ) use ( $product ) {
            if ( isset( $_GET[ 'f_' . $key ] ) ) {
                return sanitize_text_field( wp_unslash( $_GET[ 'f_' . $key ] ) );
            }
            if ( $product === null ) {
                return $default;
            }
            $value = $product[ $key ] ?? $default;
            return $value === null ? $default : $value;
        };
        ?>
        <div class="wrap">
            <h1><?php echo $is_edit ? esc_html__( 'Ubah Barang', 'sagara-baja-suite' ) : esc_html__( 'Tambah Barang', 'sagara-baja-suite' ); ?></h1>

            <?php if ( isset( $_GET['error'] ) ) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ); ?></p></div>
            <?php endif; ?>

            <?php echo MoneyFormat::script(); ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="sb_save_product">
                <input type="hidden" name="product_id" value="<?php echo esc_attr( (string) (int) $product_id ); ?>">
                <?php wp_nonce_field( 'sb_save_product_action', 'sb_save_product_nonce' ); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="sb-sku"><?php esc_html_e( 'SKU', 'sagara-baja-suite' ); ?></label></th>
                        <td>
                            <?php if ( $is_edit ) : ?>
                                <input type="text" id="sb-sku" value="<?php echo esc_attr( (string) $v( 'sku' ) ); ?>" readonly class="regular-text">
                                <p class="description"><?php esc_html_e( 'SKU tidak bisa diubah karena dipakai penomoran dan riwayat stok.', 'sagara-baja-suite' ); ?></p>
                            <?php else : ?>
                                <input type="text" id="sb-sku" name="sku" value="<?php echo esc_attr( (string) $v( 'sku' ) ); ?>" required class="regular-text" placeholder="contoh: SB-BESI-10">
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-barcode"><?php esc_html_e( 'Barcode', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" id="sb-barcode" name="barcode" value="<?php echo esc_attr( (string) $v( 'barcode' ) ); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-name"><?php esc_html_e( 'Nama Barang', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" id="sb-name" name="name" value="<?php echo esc_attr( (string) $v( 'name' ) ); ?>" required class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-category"><?php esc_html_e( 'Kategori', 'sagara-baja-suite' ); ?></label></th>
                        <td>
                            <select id="sb-category" name="category_id">
                                <option value="0"><?php esc_html_e( '— Tanpa Kategori —', 'sagara-baja-suite' ); ?></option>
                                <?php foreach ( (array) $categories as $c ) : ?>
                                    <option value="<?php echo esc_attr( (string) (int) $c['id'] ); ?>"<?php echo ( (int) ( $v( 'category_id', 0 ) ) === (int) $c['id'] ) ? ' selected' : ''; ?>><?php echo esc_html( $c['name'] ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-unit"><?php esc_html_e( 'Satuan Dasar', 'sagara-baja-suite' ); ?></label></th>
                        <td>
                            <select id="sb-unit" name="base_unit_id" required>
                                <option value="0"><?php esc_html_e( '— Pilih Satuan —', 'sagara-baja-suite' ); ?></option>
                                <?php foreach ( (array) $units as $u ) : ?>
                                    <option value="<?php echo esc_attr( (string) (int) $u['id'] ); ?>"<?php echo ( (int) ( $v( 'base_unit_id', 0 ) ) === (int) $u['id'] ) ? ' selected' : ''; ?>><?php echo esc_html( $u['name'] . ' (' . $u['code'] . ')' ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php esc_html_e( 'Barang langsung bisa dijual di POS dalam satuan dasar ini tanpa konversi. Untuk menjual dalam satuan lain (mis. ikat), simpan barang dulu lalu atur pengalinya di', 'sagara-baja-suite' ); ?> <a href="<?php echo esc_url( add_query_arg( [ 'view' => 'master', 'master_tab' => 'conversions' ], StockFrontend::page_url() ) ); ?>"><?php esc_html_e( 'Konversi Satuan', 'sagara-baja-suite' ); ?></a>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-thickness"><?php esc_html_e( 'Ketebalan (mm)', 'sagara-baja-suite' ); ?></label></th>
                        <td>
                            <input type="text" id="sb-thickness" name="thickness_mm" value="<?php echo esc_attr( (string) $v( 'thickness_mm' ) ); ?>" class="regular-text" placeholder="contoh: 1,2">
                            <p class="description"><?php esc_html_e( 'Opsional. Boleh dikosongkan; bila diisi harus angka ≥ 0. Mengosongkan pada form ubah berarti ketebalan lama dipertahankan.', 'sagara-baja-suite' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-cost"><?php esc_html_e( 'Harga Modal / HPP (Rp) — satu-satunya modal, hanya Ramdan; mengubahnya menjurnal selisih nilai stok', 'sagara-baja-suite' ); ?></label></th>
                        <td><?php if ( current_user_can( Capabilities::MANAGE_COST_PRICE ) ) : ?><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-cost" name="cost_price" value="<?php echo esc_attr( MoneyFormat::rupiah( isset( $_GET['f_cost_price'] ) ? MoneyFormat::parse_post_money( $v( 'cost_price', 0 ) ) : ( $product ? (int) round( ProductRepository::effectiveCost( $product ) ) : 0 ) ) ); ?>" class="regular-text"><?php else : ?>— <span class="description">hanya Ramdan (Owner)</span><?php endif; ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-retail"><?php esc_html_e( 'Harga Retail (Rp)', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-retail" name="sell_price_retail" value="<?php echo esc_attr( MoneyFormat::rupiah( MoneyFormat::parse_post_money( $v( 'sell_price_retail', 0 ) ) ) ); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-wholesale"><?php esc_html_e( 'Harga Grosir (Rp)', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-wholesale" name="sell_price_wholesale" value="<?php echo esc_attr( MoneyFormat::rupiah( MoneyFormat::parse_post_money( $v( 'sell_price_wholesale', 0 ) ) ) ); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-project"><?php esc_html_e( 'Harga Proyek (Rp)', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-project" name="sell_price_project" value="<?php echo esc_attr( MoneyFormat::rupiah( MoneyFormat::parse_post_money( $v( 'sell_price_project', 0 ) ) ) ); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sb-min-stock"><?php esc_html_e( 'Stok Minimum', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal id="sb-min-stock" name="min_stock" value="<?php echo esc_attr( MoneyFormat::qty( MoneyFormat::parse_post_decimal( $v( 'min_stock', 0 ) ) ) ); ?>" class="regular-text"></td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'Simpan Barang', 'sagara-baja-suite' ); ?></button>
                    <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-products' ], admin_url( 'admin.php' ) ) ); ?>" class="button"><?php esc_html_e( 'Batal', 'sagara-baja-suite' ); ?></a>
                </p>
            </form>
        </div>
        <?php
    }

    // ── Impor Barang dari CSV (0.17.59) ──────────────────────────────
    // Alur aman dua langkah: upload → pratinjau ringkasan → konfirmasi
    // dua langkah inline → hasil per baris. Baris hasil parsing disimpan
    // di transient 15 menit (token sekali pakai), file tidak disimpan.

    private static function import_guard(): void {
        if ( ! self::can_manage_products() ) {
            wp_die( esc_html__( 'Anda tidak memiliki wewenang untuk tindakan ini. Impor barang hanya untuk Owner/Admin.', 'sagara-baja-suite' ) );
        }
    }

    public static function render_import_page(): void {
        self::import_guard();
        $sample_url = wp_nonce_url(
            add_query_arg( [ 'action' => 'sb_import_products_sample' ], admin_url( 'admin-post.php' ) ),
            'sb_import_products_sample_action',
            'sb_import_sample_nonce'
        );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Impor Barang dari CSV', 'sagara-baja-suite' ); ?></h1>
            <p style="max-width:760px;"><?php esc_html_e( 'Masukkan banyak barang sekaligus dari file CSV (bisa dibuat dari Excel: Simpan Sebagai → CSV). Langkahnya: 1) pilih file, 2) cek pratinjaunya, 3) klik Impor Sekarang. Barang yang SKU-nya sudah ada akan dilewati — data lama tidak ditimpa.', 'sagara-baja-suite' ); ?></p>

            <?php if ( isset( $_GET['error'] ) ) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ); ?></p></div>
            <?php endif; ?>

            <div class="card" style="max-width:760px; padding:16px 20px;">
                <h2 style="margin-top:0;"><?php esc_html_e( 'Langkah 1 — Pilih file CSV', 'sagara-baja-suite' ); ?></h2>
                <p><?php esc_html_e( 'Baris pertama file harus berisi judul kolom seperti ini (kolom sku dan name wajib, sisanya boleh kosong):', 'sagara-baja-suite' ); ?></p>
                <p><code style="word-break:break-all;"><?php echo esc_html( implode( ',', CsvImportService::COLUMNS ) ); ?></code></p>
                <p><a href="<?php echo esc_url( $sample_url ); ?>" class="button"><?php esc_html_e( 'Unduh Contoh CSV', 'sagara-baja-suite' ); ?></a></p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="sb_import_products_preview">
                    <?php wp_nonce_field( 'sb_import_products_action', 'sb_import_products_nonce' ); ?>
                    <p>
                        <label for="sb-import-file"><strong><?php esc_html_e( 'File CSV', 'sagara-baja-suite' ); ?></strong></label><br>
                        <input type="file" id="sb-import-file" name="csv_file" accept=".csv,.txt" required>
                    </p>
                    <p class="description"><?php esc_html_e( 'Ukuran maksimal 2 MB. Pemisah koma atau titik-koma sama-sama bisa. Belum ada yang disimpan pada langkah ini — Anda melihat pratinjau dulu.', 'sagara-baja-suite' ); ?></p>
                    <p><button type="submit" class="button button-primary button-hero" style="background:#1d4ed8;border-color:#1d4ed8;color:#fff;padding:8px 22px;font-weight:700;"><?php esc_html_e( 'Lihat Pratinjau', 'sagara-baja-suite' ); ?></button></p>
                </form>
            </div>
        </div>
        <?php
    }

    public static function handle_import_sample(): void {
        self::import_guard();
        check_admin_referer( 'sb_import_products_sample_action', 'sb_import_sample_nonce' );
        $csv = implode( ',', CsvImportService::COLUMNS ) . "\n"
            . "HOLLO-HITAM-20X20-0-8,,\"HOLLO HITAM 20X20 0,8 mm\",Hollo Hitam,btg,32600,35860,35860,35860,0,16,GD-UTAMA,0.8\n"
            . "BESI-BETON-10,,BESI BETON 10 mm,Besi Beton,btg,65000,72000,70000,68000,5,100,GD-UTAMA,\n";
        if ( ! headers_sent() ) {
            header( 'Content-Type: text/csv; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="contoh-impor-barang.csv"' );
        }
        echo $csv; // phpcs:ignore -- unduhan CSV contoh statis.
        exit;
    }

    public static function handle_import_preview(): void {
        self::import_guard();
        check_admin_referer( 'sb_import_products_action', 'sb_import_products_nonce' );
        $back = add_query_arg( [ 'page' => 'sb-import-products' ], admin_url( 'admin.php' ) );

        $file = $_FILES['csv_file'] ?? null;
        if ( ! is_array( $file ) || (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || empty( $file['tmp_name'] ) ) {
            wp_safe_redirect( add_query_arg( [ 'error' => __( 'File belum terpilih atau gagal diunggah. Pilih file CSV lalu coba lagi.', 'sagara-baja-suite' ) ], $back ) );
            exit;
        }
        if ( (int) ( $file['size'] ?? 0 ) > 2 * 1024 * 1024 ) {
            wp_safe_redirect( add_query_arg( [ 'error' => __( 'File terlalu besar (maksimal 2 MB). Pecah file menjadi beberapa bagian.', 'sagara-baja-suite' ) ], $back ) );
            exit;
        }
        $ext = strtolower( pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, [ 'csv', 'txt' ], true ) ) {
            wp_safe_redirect( add_query_arg( [ 'error' => __( 'File harus berformat CSV. Dari Excel: Simpan Sebagai → CSV UTF-8.', 'sagara-baja-suite' ) ], $back ) );
            exit;
        }
        $tmp = (string) $file['tmp_name'];
        if ( ! is_uploaded_file( $tmp ) && ! ( defined( 'SB_TEST_SUITE' ) && is_file( $tmp ) ) ) {
            wp_safe_redirect( add_query_arg( [ 'error' => __( 'File unggahan tidak valid. Coba unggah ulang.', 'sagara-baja-suite' ) ], $back ) );
            exit;
        }
        $text = (string) file_get_contents( $tmp );

        try {
            $parsed = CsvImportService::parse_csv( $text );
        } catch ( \InvalidArgumentException $e ) {
            wp_safe_redirect( add_query_arg( [ 'error' => $e->getMessage() ], $back ) );
            exit;
        }

        $repo = new ProductRepository();
        $summary = CsvImportService::summarize( $parsed['rows'], static fn( string $sku ) => (bool) $repo->find_by_sku( $sku ) );

        $token = wp_generate_uuid4();
        set_transient( 'sb_import_' . $token, [
            'user_id'  => get_current_user_id(),
            'filename' => sanitize_file_name( (string) ( $file['name'] ?? 'impor.csv' ) ),
            'rows'     => $parsed['rows'],
        ], 900 );

        self::render_import_preview( $token, $parsed, $summary );
    }


    /** 0.18.2: pratinjau/hasil dirender dari admin-post.php (tanpa CSS wp-admin),
     *  jadi halaman mandiri ber-CSS inline rapi, no AI slop. */
    private static function import_page_open( string $title ): void {
        if ( ! headers_sent() ) { header( 'Content-Type: text/html; charset=utf-8' ); }
        ?>
<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo esc_html( $title ); ?> — Sagara Baja</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f5f8;color:#17202b;font:15px/1.55 -apple-system,"Segoe UI",Roboto,Arial,sans-serif}
.sb-imp{max-width:1080px;margin:0 auto;padding:28px 20px 48px}
.sb-imp h1{font-size:26px;margin:0 0 6px}.sb-imp h2{font-size:18px;margin:26px 0 10px}
.sb-imp .lead{color:#46536a;max-width:760px;margin:0 0 18px}
.sb-steps{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 18px}
.sb-steps span{background:#fff;border:1px solid #d7dee8;border-radius:999px;padding:5px 14px;font-size:13px;color:#46536a}
.sb-steps span.on{background:#0b4ea2;border-color:#0b4ea2;color:#fff;font-weight:600}
.sb-card{background:#fff;border:1px solid #d7dee8;border-radius:10px;padding:18px 20px;margin:0 0 16px}
.sb-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:0 0 16px}
.sb-stat{background:#fff;border:1px solid #d7dee8;border-radius:10px;padding:14px 16px}
.sb-stat b{display:block;font-size:22px;line-height:1.2}.sb-stat small{color:#5b6b82}
.sb-tablewrap{overflow-x:auto;background:#fff;border:1px solid #d7dee8;border-radius:10px}
table.sb-t{width:100%;border-collapse:collapse;font-size:14px}
table.sb-t th{background:#eef2f7;text-align:left;padding:10px 12px;border-bottom:1px solid #d7dee8;white-space:nowrap}
table.sb-t td{padding:9px 12px;border-bottom:1px solid #e6ebf2;vertical-align:top}
table.sb-t tr:last-child td{border-bottom:0}
table.sb-t .num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.sb-notice{border-radius:8px;padding:12px 16px;margin:0 0 12px;border:1px solid}
.sb-notice.warn{background:#fff8e6;border-color:#e8cf8a}.sb-notice.ok{background:#eaf7ee;border-color:#9fd3ae}
.sb-notice.err{background:#fdecec;border-color:#eda9a9}
.sb-list{margin:0;padding-left:20px}.sb-list li{margin:3px 0}
.sb-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:20px}
.sb-btn{display:inline-block;border:1px solid #b9c6d6;background:#fff;color:#17202b;border-radius:8px;
 padding:11px 20px;font-size:15px;font-weight:600;cursor:pointer;text-decoration:none}
.sb-btn.primary{background:#0b4ea2;border-color:#0b4ea2;color:#fff}
.sb-btn:hover{filter:brightness(.96)}
code{background:#eef2f7;border-radius:4px;padding:2px 6px;word-break:break-all}
</style></head><body><main class="sb-imp">
        <?php
    }
    private static function import_steps( int $active ): void {
        $labels = [ 1 => '1 · Pilih file', 2 => '2 · Pratinjau', 3 => '3 · Hasil' ];
        echo '<div class="sb-steps">';
        foreach ( $labels as $n => $label ) {
            echo '<span' . ( $n === $active ? ' class="on"' : '' ) . '>' . esc_html( $label ) . '</span>';
        }
        echo '</div>';
    }
    private static function import_page_close(): void { echo '</main></body></html>'; }

    private static function render_import_preview( string $token, array $parsed, array $summary ): void {
        $rows = $parsed['rows'];
        self::import_page_open( __( 'Pratinjau Impor Barang', 'sagara-baja-suite' ) );
        ?>
            <h1><?php esc_html_e( 'Pratinjau Impor Barang', 'sagara-baja-suite' ); ?></h1>
            <?php self::import_steps( 2 ); ?>
            <p class="lead"><?php esc_html_e( 'Langkah 2 — periksa ringkasannya. Belum ada yang disimpan. Bila angkanya sudah cocok, klik Impor Sekarang di bawah.', 'sagara-baja-suite' ); ?></p>

            <div class="sb-stats">
                <div class="sb-stat"><b><?php echo esc_html( number_format( (float) $summary['total_rows'], 0, ',', '.' ) ); ?></b><small><?php esc_html_e( 'Total baris barang', 'sagara-baja-suite' ); ?></small></div>
                <div class="sb-stat"><b><?php echo esc_html( number_format( (float) $summary['ready_rows'], 0, ',', '.' ) ); ?></b><small><?php esc_html_e( 'Siap diimpor', 'sagara-baja-suite' ); ?></small></div>
                <div class="sb-stat"><b><?php echo esc_html( number_format( (float) count( $summary['problems'] ), 0, ',', '.' ) ); ?></b><small><?php esc_html_e( 'Akan dilewati (bermasalah/sudah ada)', 'sagara-baja-suite' ); ?></small></div>
                <div class="sb-stat"><b><?php echo esc_html( MoneyFormat::qty( (float) $summary['total_qty'] ) ); ?></b><small><?php esc_html_e( 'Total stok awal (qty)', 'sagara-baja-suite' ); ?></small></div>
                <div class="sb-stat"><b>Rp <?php echo esc_html( number_format( (float) $summary['total_value'], 0, ',', '.' ) ); ?></b><small><?php esc_html_e( 'Nilai modal stok awal', 'sagara-baja-suite' ); ?></small></div>
            </div>

            <?php foreach ( $parsed['warnings'] as $warning ) : ?>
                <div class="sb-notice warn"><p style="margin:0"><?php echo esc_html( $warning ); ?></p></div>
            <?php endforeach; ?>

            <?php if ( $summary['problems'] ) : ?>
                <h2><?php esc_html_e( 'Baris yang akan dilewati', 'sagara-baja-suite' ); ?></h2>
                <div class="sb-card"><ul class="sb-list">
                    <?php foreach ( array_slice( $summary['problems'], 0, 50 ) as $problem ) : ?>
                        <li><?php echo esc_html( $problem ); ?></li>
                    <?php endforeach; ?>
                    <?php if ( count( $summary['problems'] ) > 50 ) : ?>
                        <li><?php echo esc_html( sprintf( __( '…dan %d baris lainnya.', 'sagara-baja-suite' ), count( $summary['problems'] ) - 50 ) ); ?></li>
                    <?php endif; ?>
                </ul></div>
            <?php endif; ?>

            <h2><?php esc_html_e( 'Contoh 5 baris pertama', 'sagara-baja-suite' ); ?></h2>
            <div class="sb-tablewrap">
            <table class="sb-t">
                <thead><tr>
                    <th>SKU</th><th><?php esc_html_e( 'Nama Barang', 'sagara-baja-suite' ); ?></th>
                    <th><?php esc_html_e( 'Kategori', 'sagara-baja-suite' ); ?></th><th><?php esc_html_e( 'Satuan', 'sagara-baja-suite' ); ?></th>
                    <th><?php esc_html_e( 'Harga Pokok', 'sagara-baja-suite' ); ?></th><th><?php esc_html_e( 'Harga Jual', 'sagara-baja-suite' ); ?></th>
                    <th><?php esc_html_e( 'Stok Awal', 'sagara-baja-suite' ); ?></th><th><?php esc_html_e( 'Ketebalan', 'sagara-baja-suite' ); ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ( array_slice( $rows, 0, 5 ) as $row ) : ?>
                        <tr>
                            <td><strong><?php echo esc_html( (string) ( $row['sku'] ?? '' ) ); ?></strong></td>
                            <td><?php echo esc_html( (string) ( $row['name'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $row['category'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $row['unit'] ?? '' ) ); ?></td>
                            <td class="num">Rp <?php echo esc_html( number_format( (float) ( $row['cost_price'] ?? 0 ), 0, ',', '.' ) ); ?></td>
                            <td class="num">Rp <?php echo esc_html( number_format( (float) ( $row['sell_price_retail'] ?? 0 ), 0, ',', '.' ) ); ?></td>
                            <td class="num"><?php echo esc_html( MoneyFormat::qty( (float) ( $row['initial_stock'] ?? 0 ) ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $row['thickness_mm'] ?? '' ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sb-actions">
                <input type="hidden" name="action" value="sb_import_products_run">
                <input type="hidden" name="import_token" value="<?php echo esc_attr( $token ); ?>">
                <?php wp_nonce_field( 'sb_import_products_run_action', 'sb_import_products_run_nonce' ); ?>
                <span data-sb-import-step1>
                    <button type="submit" class="sb-btn primary"><?php echo esc_html( sprintf( __( 'Impor Sekarang (%d barang)', 'sagara-baja-suite' ), $summary['ready_rows'] ) ); ?></button>
                </span>
                <span data-sb-import-step2 hidden>
                    <strong><?php esc_html_e( 'Yakin? Barang + stok awal akan langsung masuk dan tercatat di Kartu Stok.', 'sagara-baja-suite' ); ?></strong>
                    <button type="submit" class="sb-btn primary"><?php esc_html_e( 'Ya, Impor Sekarang', 'sagara-baja-suite' ); ?></button>
                    <button type="button" class="sb-btn" data-sb-import-cancel><?php esc_html_e( 'Batal', 'sagara-baja-suite' ); ?></button>
                </span>
                <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-import-products' ], admin_url( 'admin.php' ) ) ); ?>" class="sb-btn"><?php esc_html_e( 'Ganti File', 'sagara-baja-suite' ); ?></a>
            </form>
            <script>
            (function(){
                var form=document.currentScript.previousElementSibling;
                var step1=form.querySelector('[data-sb-import-step1]');
                var step2=form.querySelector('[data-sb-import-step2]');
                var first=step1.querySelector('button');
                first.type='button';
                first.addEventListener('click',function(){step1.hidden=true;step2.hidden=false;});
                form.querySelector('[data-sb-import-cancel]').addEventListener('click',function(){step2.hidden=true;step1.hidden=false;});
            })();
            </script>
        <?php
        self::import_page_close();
    }

    public static function handle_import_run(): void {
        self::import_guard();
        check_admin_referer( 'sb_import_products_run_action', 'sb_import_products_run_nonce' );
        $back = add_query_arg( [ 'page' => 'sb-import-products' ], admin_url( 'admin.php' ) );

        $token = isset( $_POST['import_token'] ) ? sanitize_text_field( wp_unslash( $_POST['import_token'] ) ) : '';
        $data = $token !== '' ? get_transient( 'sb_import_' . $token ) : false;
        if ( ! is_array( $data ) || empty( $data['rows'] ) || (int) ( $data['user_id'] ?? 0 ) !== get_current_user_id() ) {
            wp_safe_redirect( add_query_arg( [ 'error' => __( 'Pratinjau sudah kedaluwarsa (lebih dari 15 menit) atau bukan milik Anda. Unggah file lagi.', 'sagara-baja-suite' ) ], $back ) );
            exit;
        }
        delete_transient( 'sb_import_' . $token ); // token sekali pakai

        try {
            $rows = $data['rows'];
            if ( ! current_user_can( Capabilities::MANAGE_COST_PRICE ) ) {
                foreach ( $rows as &$row ) { $row['cost_price'] = 0; }
                unset( $row );
            }
            $result = ( new CsvImportService() )->import_rows( $rows );
        } catch ( \Throwable $e ) {
            SafeError::logThrowable( $e, 'Impor barang CSV gagal' );
            wp_safe_redirect( add_query_arg( [ 'error' => SafeError::publicMessage( $e, 'Impor gagal. Tidak ada barang yang masuk; coba lagi, bila berulang hubungi pengelola.' ) ], $back ) );
            exit;
        }

        $imported = (int) ( $result['imported'] ?? 0 );
        $errors = (array) ( $result['errors'] ?? [] );
        self::import_page_open( __( 'Hasil Impor Barang', 'sagara-baja-suite' ) );
        ?>
            <h1><?php esc_html_e( 'Hasil Impor Barang', 'sagara-baja-suite' ); ?></h1>
            <?php self::import_steps( 3 ); ?>
            <?php if ( $imported > 0 ) : ?>
                <div class="sb-notice ok"><p style="margin:0"><strong><?php echo esc_html( sprintf( __( 'Berhasil: %d barang masuk beserta stok awalnya.', 'sagara-baja-suite' ), $imported ) ); ?></strong></p></div>
            <?php else : ?>
                <div class="sb-notice err"><p style="margin:0"><strong><?php esc_html_e( 'Tidak ada barang yang masuk.', 'sagara-baja-suite' ); ?></strong></p></div>
            <?php endif; ?>
            <?php if ( $errors ) : ?>
                <h2><?php echo esc_html( sprintf( __( 'Dilewati: %d baris', 'sagara-baja-suite' ), count( $errors ) ) ); ?></h2>
                <div class="sb-card"><ul class="sb-list">
                    <?php foreach ( array_slice( $errors, 0, 100 ) as $error ) : ?>
                        <li><?php echo esc_html( (string) $error ); ?></li>
                    <?php endforeach; ?>
                    <?php if ( count( $errors ) > 100 ) : ?>
                        <li><?php echo esc_html( sprintf( __( '…dan %d baris lainnya.', 'sagara-baja-suite' ), count( $errors ) - 100 ) ); ?></li>
                    <?php endif; ?>
                </ul></div>
            <?php endif; ?>
            <p>
                <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'sb-products' ], admin_url( 'admin.php' ) ) ); ?>" class="sb-btn primary"><?php esc_html_e( 'Lihat Master Barang', 'sagara-baja-suite' ); ?></a>
                <a href="<?php echo esc_url( $back ); ?>" class="sb-btn"><?php esc_html_e( 'Impor File Lain', 'sagara-baja-suite' ); ?></a>
            </p>
        <?php
        self::import_page_close();
    }

    /**
     * Render Halaman Kartu Stok (Mutasi).
     */
    public static function render_stock_moves_page(): void {
        if ( ! current_user_can( Capabilities::VIEW_INVENTORY ) ) {
            wp_die( esc_html__( 'Akses ditolak.', 'sagara-baja-suite' ) );
        }

        global $wpdb;
        $prefix = $wpdb->prefix . SB_TABLE_PREFIX;
        $table_moves = $prefix . 'stock_moves';
        $table_prod  = $prefix . 'products';
        $table_wh    = $prefix . 'warehouses';

        $moves = $wpdb->get_results(
            "SELECT m.*, p.sku, p.name AS product_name, w.name AS warehouse_name
             FROM `{$table_moves}` m
             LEFT JOIN `{$table_prod}` p ON m.product_id = p.id
             LEFT JOIN `{$table_wh}` w ON m.warehouse_id = w.id
             ORDER BY m.id DESC LIMIT 100",
            \ARRAY_A
        );
        // T-01 (0.17.23): kolom nilai = Harga Pokok — hanya
        // pemegang sb_view_stock_value (Owner/Admin/Keuangan);
        // datanya dibuang di server untuk peran lain.
        $can_value = current_user_can( Capabilities::VIEW_STOCK_VALUE );
        if ( ! $can_value ) {
            foreach ( (array) $moves as &$m ) {
                unset( $m['value_change'], $m['balance_value_after'] );
            }
            unset( $m );
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Kartu Stok Material (Riwayat Mutasi)', 'sagara-baja-suite' ); ?></h1>
            <p><?php esc_html_e( 'Setiap perubahan kuantitas fisik (masuk, keluar, transfer, opname) dicatat secara kekal untuk rekonsiliasi.', 'sagara-baja-suite' ); ?></p>

            <div style="overflow-x:auto;">
            <table class="wp-list-table widefat fixed striped table-view-list" style="margin-top:15px;">
                <thead>
                    <tr>
                        <th style="width: 140px;"><?php esc_html_e( 'Tanggal & Waktu', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 120px;"><?php esc_html_e( 'Gudang', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 120px;"><?php esc_html_e( 'SKU', 'sagara-baja-suite' ); ?></th>
                        <th><?php esc_html_e( 'Barang', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 120px;"><?php esc_html_e( 'Tipe Transaksi', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 100px;"><?php esc_html_e( 'Mutasi', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 110px;"><?php esc_html_e( 'Saldo Akhir', 'sagara-baja-suite' ); ?></th>
                        <?php if ( $can_value ) : ?>
                        <th style="width: 130px;"><?php esc_html_e( 'Nilai Mutasi', 'sagara-baja-suite' ); ?></th>
                        <th style="width: 130px;"><?php esc_html_e( 'Saldo Nilai', 'sagara-baja-suite' ); ?></th>
                        <?php endif; ?>
                        <th><?php esc_html_e( 'Keterangan', 'sagara-baja-suite' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( empty( $moves ) ) : ?>
                        <tr><td colspan="<?php echo $can_value ? 10 : 8; ?>"><?php esc_html_e( 'Belum ada transaksi mutasi stok.', 'sagara-baja-suite' ); ?></td></tr>
                    <?php else : ?>
                        <?php foreach ( $moves as $m ) : ?>
                            <?php $delta = (float) $m['qty_change']; ?>
                            <tr>
                                <td><?php echo esc_html( $m['move_date'] ); ?></td>
                                <td><?php echo esc_html( $m['warehouse_name'] ?? '-' ); ?></td>
                                <td><strong><?php echo esc_html( $m['sku'] ?? '-' ); ?></strong></td>
                                <td><?php echo esc_html( $m['product_name'] ?? '-' ); ?></td>
                                <td><code><?php echo esc_html( $m['ref_type'] ); ?></code></td>
                                <td style="color: <?php echo $delta >= 0 ? '#10b981' : '#ef4444'; ?>; font-weight: bold;">
                                    <?php echo ( $delta > 0 ? '+' : '' ) . MoneyFormat::qty( $delta ); ?>
                                </td>
                                <td><strong><?php echo MoneyFormat::qty( (float) $m['balance_after'] ); ?></strong></td>
                                <?php if ( $can_value ) : ?>
                                <td><?php echo isset( $m['value_change'] ) && $m['value_change'] !== null && $m['value_change'] !== '' ? esc_html( MoneyFormat::rupiah( (int) $m['value_change'] ) ) : '—'; ?></td>
                                <td><?php echo isset( $m['balance_value_after'] ) && $m['balance_value_after'] !== null && $m['balance_value_after'] !== '' ? esc_html( MoneyFormat::rupiah( (int) $m['balance_value_after'] ) ) : '—'; ?></td>
                                <?php endif; ?>
                                <td><?php echo esc_html( $m['notes'] ?? '-' ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php
    }
}

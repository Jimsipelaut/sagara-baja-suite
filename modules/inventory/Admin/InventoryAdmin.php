<?php
namespace SagaraBaja\Modules\Inventory\Admin;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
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
                                <td>Rp <?php echo number_format( (float) $p['cost_price'], 0, ',', '.' ); ?></td>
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
                        <th scope="row"><label for="sb-cost"><?php esc_html_e( 'Harga Pokok (Rp)', 'sagara-baja-suite' ); ?></label></th>
                        <td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-cost" name="cost_price" value="<?php echo esc_attr( MoneyFormat::rupiah( MoneyFormat::parse_post_money( $v( 'cost_price', 0 ) ) ) ); ?>" class="regular-text"></td>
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

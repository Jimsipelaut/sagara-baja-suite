<?php
namespace SagaraBaja\Modules\Inventory\Repositories;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Modules\Inventory\Services\ThicknessColorService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Repository Pengelolaan Master Barang (Produk) Toko Material.
 */
class ProductRepository {
    private \wpdb $wpdb;
    private string $table_products;
    private string $table_categories;
    private string $table_units;
    private string $table_balances;
    private string $table_stock_moves;
    private string $table_sale_items;
    private string $table_purchase_items;
    private string $table_conversions;

    public function __construct( ?\wpdb $wpdb = null ) {
        global $wpdb;
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->table_products   = $prefix . 'products';
        $this->table_categories = $prefix . 'categories';
        $this->table_units      = $prefix . 'units';
        $this->table_balances   = $prefix . 'stock_balances';
        $this->table_stock_moves    = $prefix . 'stock_moves';
        $this->table_sale_items     = $prefix . 'sale_items';
        $this->table_purchase_items = $prefix . 'purchase_items';
        $this->table_conversions    = $prefix . 'unit_conversions';
    }

    /**
     * Buat produk baru dengan 3 tingkat harga.
     */
    public function create( array $data ): int {
        $sku = strtoupper( sanitize_text_field( $data['sku'] ?? '' ) );
        if ( empty( $sku ) ) {
            throw new \InvalidArgumentException( "SKU barang wajib diisi." );
        }

        // SEDANG Tema 8 (0.17.36): barcode unik (unique DB
        // Migration_036) — cek di aplikasi agar pesannya jelas.
        $barcode = ! empty( $data['barcode'] ) ? sanitize_text_field( $data['barcode'] ) : null;
        if ( $barcode !== null ) {
            $this->assert_barcode_available( $barcode, 0 );
        }

        // Cek SKU unik
        $existing = $this->find_by_sku( $sku );
        if ( $existing ) {
            throw new \InvalidArgumentException( sprintf( "Barang dengan SKU '%s' sudah terdaftar.", esc_html( $sku ) ) );
        }

        $name = sanitize_text_field( $data['name'] ?? '' );
        if ( empty( $name ) ) {
            throw new \InvalidArgumentException( "Nama barang wajib diisi." );
        }

        $base_unit_id = (int) ( $data['base_unit_id'] ?? 0 );
        if ( $base_unit_id <= 0 ) {
            throw new \InvalidArgumentException( "Satuan dasar barang wajib dipilih." );
        }

        // Ketebalan bahan (mm): angka ≥ 0, atau NULL bila tidak ada.
        // Non-angka ('ok', 'besar') dan negatif ditolak — bukan ditebak.
        $thickness = null;
        if ( array_key_exists( 'thickness_mm', $data ) && $data['thickness_mm'] !== null && $data['thickness_mm'] !== '' ) {
            $thickness = ThicknessColorService::normalize( $data['thickness_mm'] );
            if ( $thickness === null ) {
                throw new \InvalidArgumentException( "Ketebalan bahan harus angka ≥ 0 (mm) atau kosong." );
            }
        }

        $record = [
            'sku'                  => $sku,
            'barcode'              => $barcode,
            'name'                 => $name,
            'category_id'          => ! empty( $data['category_id'] ) ? (int) $data['category_id'] : null,
            'base_unit_id'         => $base_unit_id,
            'cost_price'           => max( 0, (int) ( $data['cost_price'] ?? 0 ) ),
            'sell_price_retail'    => max( 0, (int) ( $data['sell_price_retail'] ?? 0 ) ),
            'sell_price_wholesale' => max( 0, (int) ( $data['sell_price_wholesale'] ?? 0 ) ),
            'sell_price_project'   => max( 0, (int) ( $data['sell_price_project'] ?? 0 ) ),
            'min_stock'            => max( 0.0, (float) ( $data['min_stock'] ?? 0 ) ),
            'is_active'            => isset( $data['is_active'] ) ? (int) (bool) $data['is_active'] : 1,
            'created_at'           => current_time( 'mysql', true ),
            'updated_at'           => current_time( 'mysql', true ),
        ];

        // Kolom thickness_mm hanya ditulis bila ada nilainya: wpdb::prepare
        // dengan %f akan mengubah NULL menjadi 0.0, jadi NULL dijaga dengan
        // tidak menyertakan kolomnya sama sekali (default kolom = NULL).
        $formats = [ '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%d', '%s', '%s' ];
        if ( $thickness !== null ) {
            $pos = array_search( 'min_stock', array_keys( $record ), true ) + 1;
            $record = array_slice( $record, 0, $pos, true )
                + [ 'thickness_mm' => $thickness ]
                + array_slice( $record, $pos, null, true );
            array_splice( $formats, $pos, 0, [ '%f' ] );
        }

        $inserted = $this->wpdb->insert(
            $this->table_products,
            $record,
            $formats
        );

        if ( ! $inserted ) {
            throw new \RuntimeException( "Gagal menyimpan data barang ke database." );
        }

        $product_id = (int) $this->wpdb->insert_id;

        AuditLogger::log(
            'create_product',
            'product',
            $sku,
            null,
            $record
        );

        ChangeLog::note( 'stock', "Barang baru ditambahkan: {$name} ({$sku})." );
        DataVersion::bump( 'stock' );
        return $product_id;
    }

    /**
     * Ubah data produk yang sudah ada. SKU tidak bisa diubah lewat sini.
     * Hanya field yang disertakan di $data yang diubah; harga di-clamp
     * >= 0 seperti saat create. Ketebalan kosong berarti dipertahankan
     * (kolom thickness_mm tidak ditulis bila nilainya kosong).
     */
    public function update( int $id, array $data ): void {
        $existing = $this->find_by_id( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( sprintf( "Produk #%d tidak ditemukan.", $id ) );
        }

        $changes = [];
        $formats = [];

        if ( array_key_exists( 'name', $data ) ) {
            $name = sanitize_text_field( $data['name'] ?? '' );
            if ( empty( $name ) ) {
                throw new \InvalidArgumentException( "Nama barang wajib diisi." );
            }
            $changes['name'] = $name;
            $formats[] = '%s';
        }

        if ( array_key_exists( 'barcode', $data ) ) {
            $changes['barcode'] = ! empty( $data['barcode'] ) ? sanitize_text_field( $data['barcode'] ) : null;
            if ( $changes['barcode'] !== null ) {
                $this->assert_barcode_available( $changes['barcode'], $id );
            }
            $formats[] = '%s';
        }

        if ( array_key_exists( 'category_id', $data ) ) {
            $changes['category_id'] = ! empty( $data['category_id'] ) ? (int) $data['category_id'] : null;
            $formats[] = '%d';
        }

        if ( array_key_exists( 'base_unit_id', $data ) ) {
            $base_unit_id = (int) ( $data['base_unit_id'] ?? 0 );
            if ( $base_unit_id <= 0 ) {
                throw new \InvalidArgumentException( "Satuan dasar barang wajib dipilih." );
            }
            // Satuan dasar adalah acuan SEMUA qty tersimpan (saldo,
            // mutasi, baris penjualan/pembelian, konversi produk,
            // avg_cost per satuan dasar). Menggantinya pada produk
            // berstok/berriwayat membuat seluruh angka lama terbaca
            // dalam satuan lain — ditolak; buat produk baru bila
            // satuan dasarnya memang salah sejak awal berriwayat.
            if ( $base_unit_id !== (int) ( $existing['base_unit_id'] ?? 0 ) ) {
                $history = [];
                foreach ( [
                    [ $this->table_balances, 'saldo stok' ],
                    [ $this->table_stock_moves, 'pergerakan stok' ],
                    [ $this->table_sale_items, 'penjualan' ],
                    [ $this->table_purchase_items, 'pembelian' ],
                    [ $this->table_conversions, 'konversi satuan produk' ],
                ] as [ $table, $label ] ) {
                    $used = (int) $this->wpdb->get_var(
                        $this->wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE product_id = %d", $id )
                    );
                    if ( $used > 0 ) {
                        $history[] = "{$used} baris {$label}";
                    }
                }
                if ( ( $existing['avg_cost'] ?? null ) !== null && ( $existing['avg_cost'] ?? '' ) !== '' ) {
                    $history[] = 'harga pokok rata-rata tercatat';
                }
                if ( $history !== [] ) {
                    throw new \RuntimeException(
                        "Satuan dasar '{$existing['sku']}' tidak bisa diganti — produk sudah berstok/berriwayat ("
                        . implode( ', ', $history )
                        . '). Qty dan harga pokok lama tercatat per satuan dasar saat ini.'
                    );
                }
            }
            $changes['base_unit_id'] = $base_unit_id;
            $formats[] = '%d';
        }

        // Ketebalan bahan (mm): angka >= 0, atau kosong (= dipertahankan).
        // Non-angka ('ok', 'besar') dan negatif ditolak — bukan ditebak.
        if ( array_key_exists( 'thickness_mm', $data ) && $data['thickness_mm'] !== null && $data['thickness_mm'] !== '' ) {
            $thickness = ThicknessColorService::normalize( $data['thickness_mm'] );
            if ( $thickness === null ) {
                throw new \InvalidArgumentException( "Ketebalan bahan harus angka ≥ 0 (mm) atau kosong." );
            }
            $changes['thickness_mm'] = $thickness;
            $formats[] = '%f';
        }

        foreach ( [ 'cost_price', 'sell_price_retail', 'sell_price_wholesale', 'sell_price_project' ] as $price_field ) {
            if ( array_key_exists( $price_field, $data ) ) {
                $changes[ $price_field ] = max( 0, (int) ( $data[ $price_field ] ?? 0 ) );
                $formats[] = '%d';
            }
        }

        if ( array_key_exists( 'min_stock', $data ) ) {
            $changes['min_stock'] = max( 0.0, (float) ( $data['min_stock'] ?? 0 ) );
            $formats[] = '%f';
        }

        if ( empty( $changes ) ) {
            return;
        }

        $changes['updated_at'] = current_time( 'mysql', true );
        $formats[] = '%s';

        $updated = $this->wpdb->update( $this->table_products, $changes, [ 'id' => $id ], $formats, [ '%d' ] );
        if ( $updated === false ) {
            throw new \RuntimeException( "Gagal menyimpan perubahan barang ke database." );
        }

        AuditLogger::log(
            'update_product',
            'product',
            (string) $existing['sku'],
            $existing,
            $changes
        );
        ChangeLog::note( 'stock', 'Barang ' . (string) ( $changes['name'] ?? $existing['name'] ?? $existing['sku'] ) . ' (' . (string) $existing['sku'] . ') diubah.' );
        DataVersion::bump( 'stock' );
    }

    /**
     * Hapus permanen produk. Hanya diizinkan bila produk belum punya
     * riwayat apa pun: tidak ada baris pergerakan stok, item penjualan,
     * maupun item pembelian yang merujuk ke produk ini. Riwayat itu
     * sendiri tidak pernah dihapus — bila ada, hapus ditolak dengan
     * pesan yang menyebut jenis riwayatnya. Hanya baris produknya
     * yang dihapus; kolom is_active tetap ada di database (tanpa
     * migrasi baru) dan filter is_active = 1 di query kasir tetap
     * dipertahankan.
     */
    public function delete( int $id ): void {
        $existing = $this->find_by_id( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( sprintf( "Produk #%d tidak ditemukan.", $id ) );
        }

        $checks = [
            [ $this->table_stock_moves, 'pergerakan stok' ],
            [ $this->table_sale_items, 'penjualan' ],
            [ $this->table_purchase_items, 'pembelian' ],
        ];
        foreach ( $checks as [ $table, $label ] ) {
            $used = (int) $this->wpdb->get_var(
                $this->wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE product_id = %d", $id )
            );
            if ( $used > 0 ) {
                throw new \RuntimeException( sprintf( "Produk masih dipakai %d baris %s dan tidak dapat dihapus.", $used, $label ) );
            }
        }

        $deleted = $this->wpdb->delete( $this->table_products, [ 'id' => $id ], [ '%d' ] );
        if ( $deleted === false ) {
            throw new \RuntimeException( "Gagal menghapus barang dari database." );
        }

        AuditLogger::log(
            'delete_product',
            'product',
            (string) $existing['sku'],
            $existing,
            null
        );
        ChangeLog::note( 'stock', 'Barang ' . (string) ( $existing['name'] ?? $existing['sku'] ) . ' (' . (string) $existing['sku'] . ') dihapus permanen.' );
        DataVersion::bump( 'stock' );
    }

    /**
     * Dapatkan harga satuan berdasarkan tingkatan harga pembeli.
     * Tier yang didukung: 'retail' (eceran), 'wholesale' (grosir), 'project' (proyek/kontraktor).
     */
    public function get_price_for_tier( int $product_id, string $tier = 'retail' ): int {
        $product = $this->find_by_id( $product_id );
        if ( ! $product ) {
            throw new \InvalidArgumentException( sprintf( "Produk #%d tidak ditemukan.", $product_id ) );
        }

        return match ( strtolower( $tier ) ) {
            'wholesale', 'grosir'   => (int) $product['sell_price_wholesale'],
            'project', 'proyek'     => (int) $product['sell_price_project'],
            default                 => (int) $product['sell_price_retail'],
        };
    }

    /**
     * Harga pokok per satuan dasar untuk jurnal HPP (0.17.11 Gel.2,
     * S4/C-07). Urutan cadangan — yang pertama tersedia dipakai:
     *   1. avg_cost (harga pokok rata-rata bergerak, dari penerimaan),
     *   2. last_purchase_cost (harga beli bersih terakhir),
     *   3. cost_price (harga pokok master yang diisi manual di form
     *      produk; 0 bila tidak diisi),
     *   4. 0 — tidak ada dasar biaya sama sekali, HPP baris itu 0.
     * Nilai NULL dibedakan dari 0: barang yang pernah diterima gratis
     * (avg_cost 0) tetap ber-HPP 0, bukan jatuh ke cadangan.
     *
     * $for_update: baca dengan FOR UPDATE — WAJIB dipakai jalur yang
     * memposting jurnal HPP di dalam transaksi (penjualan, retur,
     * penyesuaian stok) agar avg_cost yang dipakai tidak berubah di
     * tengah transaksi oleh penerimaan barang bersamaan
     * (applyReceiptCost mengunci baris produk yang sama). Urutan kunci
     * konsisten dengan jalur stok: saldo gudang dulu, baru produk.
     * Di luar transaksi kunci langsung lepas, jadi jangan pakai di sana.
     */
    public function unitCostForCogs( int $product_id, bool $for_update = false ): float {
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare(
                "SELECT avg_cost, last_purchase_cost, cost_price FROM `{$this->table_products}` WHERE id = %d" . ( $for_update ? ' FOR UPDATE' : '' ),
                $product_id
            ),
            \ARRAY_A
        );
        if ( ! $row ) {
            throw new \InvalidArgumentException( sprintf( "Produk #%d tidak ditemukan.", $product_id ) );
        }
        $avg_cost = $row['avg_cost'] ?? null;
        if ( $avg_cost !== null && $avg_cost !== '' ) {
            return max( 0.0, (float) $avg_cost );
        }
        $last_cost = $row['last_purchase_cost'] ?? null;
        if ( $last_cost !== null && $last_cost !== '' ) {
            return max( 0.0, (float) $last_cost );
        }
        return max( 0.0, (float) ( $row['cost_price'] ?? 0 ) );
    }

    /**
     * Perbarui harga pokok rata-rata bergerak setelah satu baris
     * penerimaan barang (0.17.11 Gel.2, S4/C-07). Dipanggil dari
     * GoodsReceiptService sesudah stok bertambah, di dalam transaksi
     * penerimaan yang sama — gagal di sini membatalkan penerimaan.
     *
     * @param int   $net_amount nilai bersih baris penerimaan (Rupiah,
     *                          setelah diskon baris + diskon header)
     * @param float $base_qty   kuantitas baris itu dalam satuan dasar
     *                          (dari StockService::add_stock)
     * @return array{avg_cost: float, last_purchase_cost: float}
     *
     * Aturan rata-rata: total stok SEMUA gudang dipakai sebagai bobot
     * (avg_cost berlaku per produk, bukan per gudang). Bila avg_cost
     * masih NULL (belum pernah ada penerimaan — termasuk bila ada stok
     * lama dari stok awal/opname yang tidak punya biaya tercatat),
     * avg_cost baru = harga bersih satuan penerimaan ini; stok lama
     * itu ikut dinilai ulang pada biaya tersebut (dicatat di PROGRESS
     * sebagai batasan, bukan dihitung mundur).
     */
    public function applyReceiptCost( int $product_id, int $net_amount, float $base_qty ): array {
        if ( $base_qty <= 0 ) {
            throw new \InvalidArgumentException( "Kuantitas penerimaan harus lebih dari nol." );
        }
        // Kunci baris produk agar dua penerimaan bersamaan tidak
        // menghitung rata-rata dari angka yang sama.
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare(
                "SELECT * FROM `{$this->table_products}` WHERE id = %d FOR UPDATE",
                $product_id
            ),
            \ARRAY_A
        );
        if ( ! $row ) {
            throw new \InvalidArgumentException( sprintf( "Produk #%d tidak ditemukan.", $product_id ) );
        }

        $unit_cost = $net_amount / $base_qty;

        $total_qty = (float) $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT COALESCE(SUM(qty), 0) FROM `{$this->table_balances}` WHERE product_id = %d",
                $product_id
            )
        );

        $old_avg = ( ( $row['avg_cost'] ?? null ) === null || ( $row['avg_cost'] ?? null ) === '' ) ? null : (float) $row['avg_cost'];
        if ( $old_avg === null ) {
            $new_avg = $unit_cost;
        } else {
            $old_qty = $total_qty - $base_qty;
            $new_avg = $old_qty <= 0
                ? $unit_cost
                : ( $old_qty * $old_avg + $net_amount ) / $total_qty;
        }

        $new_avg       = round( max( 0.0, $new_avg ), 4 );
        $unit_cost     = round( max( 0.0, $unit_cost ), 4 );

        WriteGuard::mustSucceed(
            $this->wpdb->update(
                $this->table_products,
                [
                    'avg_cost'           => $new_avg,
                    'last_purchase_cost' => $unit_cost,
                    'updated_at'         => current_time( 'mysql', true ),
                ],
                [ 'id' => $product_id ]
            ),
            $this->wpdb,
            'Gagal memperbarui harga pokok rata-rata produk'
        );

        return [ 'avg_cost' => $new_avg, 'last_purchase_cost' => $unit_cost ];
    }

    /**
     * SEDANG Tema 8 (0.17.36): satu barcode satu produk.
     *
     * @throws \InvalidArgumentException
     */
    private function assert_barcode_available( string $barcode, int $exclude_id ): void {
        $owner = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT id FROM `{$this->table_products}` WHERE barcode = %s AND id <> %d LIMIT 1",
                $barcode,
                $exclude_id
            )
        );
        if ( $owner ) {
            throw new \InvalidArgumentException( sprintf( "Barcode '%s' sudah dipakai barang lain (#%d).", esc_html( $barcode ), (int) $owner ) );
        }
    }

    public function find_by_id( int $id ): ?array {
        $row = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT p.*, c.name AS category_name, u.code AS unit_code, u.name AS unit_name
             FROM `{$this->table_products}` p
             LEFT JOIN `{$this->table_categories}` c ON p.category_id = c.id
             LEFT JOIN `{$this->table_units}` u ON p.base_unit_id = u.id
             WHERE p.id = %d",
            $id
        ), \ARRAY_A );

        return $row ? self::with_thickness_color( $row ) : null;
    }

    public function find_by_sku( string $sku ): ?array {
        $row = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT * FROM `{$this->table_products}` WHERE sku = %s",
            $sku
        ), \ARRAY_A );

        return $row ? self::with_thickness_color( $row ) : null;
    }

    /**
     * Tambahkan warna kategori ketebalan pada baris produk:
     * thickness_color (nama Indonesia, mis. 'biru') dan
     * thickness_color_hex (mis. '#3B82F6'); keduanya null bila ketebalan
     * tidak ada atau tidak terpetakan.
     */
    private static function with_thickness_color( array $row ): array {
        $color = ThicknessColorService::for_thickness( $row['thickness_mm'] ?? null );
        $row['thickness_color']     = $color['name'] ?? null;
        $row['thickness_color_hex'] = $color['hex'] ?? null;
        return $row;
    }

    /**
     * Ambil daftar produk dengan filter dan informasi total stok.
     */
    public function all( array $filters = [] ): array {
        $where = [ '1=1' ];
        $args  = [];

        if ( ! empty( $filters['search'] ) ) {
            $like = '%' . $this->wpdb->esc_like( sanitize_text_field( $filters['search'] ) ) . '%';
            $where[] = '(p.sku LIKE %s OR p.name LIKE %s OR p.barcode LIKE %s)';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }

        if ( ! empty( $filters['category_id'] ) ) {
            $where[] = 'p.category_id = %d';
            $args[] = (int) $filters['category_id'];
        }

        if ( isset( $filters['is_active'] ) ) {
            $where[] = 'p.is_active = %d';
            $args[] = (int) (bool) $filters['is_active'];
        }

        $where_sql = implode( ' AND ', $where );
        $query = "SELECT p.*, c.name AS category_name, u.code AS unit_code,
                         COALESCE(SUM(b.qty), 0) AS total_stock
                  FROM `{$this->table_products}` p
                  LEFT JOIN `{$this->table_categories}` c ON p.category_id = c.id
                  LEFT JOIN `{$this->table_units}` u ON p.base_unit_id = u.id
                  LEFT JOIN `{$this->table_balances}` b ON p.id = b.product_id
                  WHERE {$where_sql}
                  GROUP BY p.id
                  ORDER BY p.name ASC";

        if ( ! empty( $args ) ) {
            $query = $this->wpdb->prepare( $query, ...$args );
        }

        $results = $this->wpdb->get_results( $query, \ARRAY_A );
        if ( ! is_array( $results ) ) {
            return [];
        }
        return array_map( [ self::class, 'with_thickness_color' ], $results );
    }
}

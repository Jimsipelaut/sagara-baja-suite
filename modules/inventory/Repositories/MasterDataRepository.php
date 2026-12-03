<?php
namespace SagaraBaja\Modules\Inventory\Repositories;

use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Repository Master Data Inventori (Fase 3): kategori, satuan, konversi
 * satuan, dan gudang.
 *
 * Sebelum Fase 3 data ini hanya ada sebagai data semai (seed) tanpa UI
 * sama sekali; sekarang CRUD-nya hidup di seksi Master Data halaman
 * /stok/. Pola validasi + audit mengikuti ProductRepository.
 */
class MasterDataRepository {
    private \wpdb $wpdb;
    private string $table_categories;
    private string $table_units;
    private string $table_conversions;
    private string $table_warehouses;
    private string $table_products;
    private string $table_balances;
    private string $table_stock_moves;

    public function __construct( ?\wpdb $wpdb = null ) {
        global $wpdb;
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->table_categories  = $prefix . 'categories';
        $this->table_units       = $prefix . 'units';
        $this->table_conversions = $prefix . 'unit_conversions';
        $this->table_warehouses  = $prefix . 'warehouses';
        $this->table_products    = $prefix . 'products';
        $this->table_balances    = $prefix . 'stock_balances';
        $this->table_stock_moves = $prefix . 'stock_moves';
    }

    // ── Kategori ────────────────────────────────────────────────────────────

    public function list_categories(): array {
        return $this->wpdb->get_results( "SELECT * FROM {$this->table_categories} ORDER BY name ASC", ARRAY_A ) ?: [];
    }

    public function find_category( int $id ): ?array {
        $row = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$this->table_categories} WHERE id = %d", $id ), ARRAY_A );
        return $row ?: null;
    }

    public function create_category( string $name, ?int $parent_id = null ): int {
        $name = trim( $name );
        if ( $name === '' ) {
            throw new \InvalidArgumentException( 'Nama kategori wajib diisi.' );
        }
        if ( $parent_id !== null && $parent_id > 0 && ! $this->find_category( $parent_id ) ) {
            throw new \InvalidArgumentException( 'Kategori induk tidak ditemukan.' );
        }
        $slug = $this->unique_category_slug( sanitize_title( $name ), 0 );
        $ok = $this->wpdb->insert( $this->table_categories, [
            'name'      => $name,
            'slug'      => $slug,
            'parent_id' => $parent_id !== null && $parent_id > 0 ? $parent_id : null,
        ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal menyimpan kategori: ' . $this->wpdb->last_error );
        }
        $id = (int) $this->wpdb->insert_id;
        AuditLogger::log( 'create_category', 'category', (string) $id, null, [ 'name' => $name, 'slug' => $slug ] );
        ChangeLog::note( 'stock', "Kategori barang '{$name}' ditambahkan." );
        DataVersion::bump( 'stock' );
        return $id;
    }

    public function update_category( int $id, string $name, ?int $parent_id = null ): void {
        $existing = $this->find_category( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Kategori tidak ditemukan.' );
        }
        $name = trim( $name );
        if ( $name === '' ) {
            throw new \InvalidArgumentException( 'Nama kategori wajib diisi.' );
        }
        if ( $parent_id !== null && $parent_id === $id ) {
            throw new \InvalidArgumentException( 'Kategori tidak bisa menjadi induk bagi dirinya sendiri.' );
        }
        if ( $parent_id !== null && $parent_id > 0 && ! $this->find_category( $parent_id ) ) {
            throw new \InvalidArgumentException( 'Kategori induk tidak ditemukan.' );
        }
        $ok = $this->wpdb->update( $this->table_categories, [
            'name'      => $name,
            'slug'      => $this->unique_category_slug( sanitize_title( $name ), $id ),
            'parent_id' => $parent_id !== null && $parent_id > 0 ? $parent_id : null,
        ], [ 'id' => $id ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal mengubah kategori: ' . $this->wpdb->last_error );
        }
        AuditLogger::log( 'update_category', 'category', (string) $id, [ 'name' => $existing['name'] ], [ 'name' => $name ] );
        ChangeLog::note( 'stock', "Kategori barang '{$name}' diubah." );
        DataVersion::bump( 'stock' );
    }

    public function delete_category( int $id ): void {
        $existing = $this->find_category( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Kategori tidak ditemukan.' );
        }
        $used = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_products} WHERE category_id = %d", $id ) );
        if ( $used > 0 ) {
            throw new \RuntimeException( "Kategori masih dipakai {$used} produk — pindahkan produknya dulu." );
        }
        $children = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_categories} WHERE parent_id = %d", $id ) );
        if ( $children > 0 ) {
            throw new \RuntimeException( 'Kategori masih memiliki sub-kategori — hapus atau pindahkan sub-kategorinya dulu.' );
        }
        $this->wpdb->delete( $this->table_categories, [ 'id' => $id ] );
        AuditLogger::log( 'delete_category', 'category', (string) $id, [ 'name' => $existing['name'] ], null );
        ChangeLog::note( 'stock', "Kategori barang '{$existing['name']}' dihapus." );
        DataVersion::bump( 'stock' );
    }

    private function unique_category_slug( string $slug, int $exclude_id ): string {
        if ( $slug === '' ) {
            $slug = 'kategori';
        }
        $base = $slug;
        $n = 2;
        while ( true ) {
            $found = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT id FROM {$this->table_categories} WHERE slug = %s", $slug ) );
            if ( ! $found || (int) $found === $exclude_id ) {
                return $slug;
            }
            $slug = $base . '-' . $n;
            $n++;
        }
    }

    // ── Satuan ──────────────────────────────────────────────────────────────

    public function list_units(): array {
        return $this->wpdb->get_results( "SELECT * FROM {$this->table_units} ORDER BY code ASC", ARRAY_A ) ?: [];
    }

    public function find_unit( int $id ): ?array {
        $row = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$this->table_units} WHERE id = %d", $id ), ARRAY_A );
        return $row ?: null;
    }

    public function create_unit( string $code, string $name ): int {
        $code = sanitize_key( $code );
        $name = trim( $name );
        if ( $code === '' || $name === '' ) {
            throw new \InvalidArgumentException( 'Kode dan nama satuan wajib diisi.' );
        }
        $dupe = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT id FROM {$this->table_units} WHERE code = %s", $code ) );
        if ( $dupe ) {
            throw new \InvalidArgumentException( "Kode satuan '{$code}' sudah dipakai." );
        }
        $ok = $this->wpdb->insert( $this->table_units, [ 'code' => $code, 'name' => $name ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal menyimpan satuan: ' . $this->wpdb->last_error );
        }
        $id = (int) $this->wpdb->insert_id;
        AuditLogger::log( 'create_unit', 'unit', (string) $id, null, [ 'code' => $code, 'name' => $name ] );
        ChangeLog::note( 'stock', "Satuan '{$name}' ({$code}) ditambahkan." );
        DataVersion::bump( 'stock' );
        return $id;
    }

    public function update_unit( int $id, string $code, string $name ): void {
        $existing = $this->find_unit( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Satuan tidak ditemukan.' );
        }
        $code = sanitize_key( $code );
        $name = trim( $name );
        if ( $code === '' || $name === '' ) {
            throw new \InvalidArgumentException( 'Kode dan nama satuan wajib diisi.' );
        }
        $dupe = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT id FROM {$this->table_units} WHERE code = %s", $code ) );
        if ( $dupe && (int) $dupe !== $id ) {
            throw new \InvalidArgumentException( "Kode satuan '{$code}' sudah dipakai satuan lain." );
        }
        $ok = $this->wpdb->update( $this->table_units, [ 'code' => $code, 'name' => $name ], [ 'id' => $id ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal mengubah satuan: ' . $this->wpdb->last_error );
        }
        AuditLogger::log( 'update_unit', 'unit', (string) $id, [ 'code' => $existing['code'] ], [ 'code' => $code, 'name' => $name ] );
        ChangeLog::note( 'stock', "Satuan '{$name}' ({$code}) diubah." );
        DataVersion::bump( 'stock' );
    }

    public function delete_unit( int $id ): void {
        $existing = $this->find_unit( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Satuan tidak ditemukan.' );
        }
        $used_products = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_products} WHERE base_unit_id = %d", $id ) );
        if ( $used_products > 0 ) {
            throw new \RuntimeException( "Satuan masih menjadi satuan dasar {$used_products} produk — tidak bisa dihapus." );
        }
        $used_conv = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_conversions} WHERE from_unit_id = %d OR to_unit_id = %d", $id, $id ) );
        if ( $used_conv > 0 ) {
            throw new \RuntimeException( 'Satuan masih dipakai aturan konversi — hapus konversinya dulu.' );
        }
        $this->wpdb->delete( $this->table_units, [ 'id' => $id ] );
        AuditLogger::log( 'delete_unit', 'unit', (string) $id, [ 'code' => $existing['code'] ], null );
        ChangeLog::note( 'stock', "Satuan '{$existing['code']}' dihapus." );
        DataVersion::bump( 'stock' );
    }

    // ── Konversi satuan ─────────────────────────────────────────────────────

    public function list_conversions(): array {
        return $this->wpdb->get_results( "SELECT * FROM {$this->table_conversions} ORDER BY id ASC", ARRAY_A ) ?: [];
    }

    public function find_conversion( int $id ): ?array {
        $row = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$this->table_conversions} WHERE id = %d", $id ), ARRAY_A );
        return $row ?: null;
    }

    /**
     * Simpan aturan konversi (baru atau ubah bila id > 0).
     * 1 satuan asal = $multiplier satuan tujuan.
     */
    public function save_conversion( int $id, ?int $product_id, int $from_unit_id, int $to_unit_id, float $multiplier ): int {
        if ( ! $this->find_unit( $from_unit_id ) || ! $this->find_unit( $to_unit_id ) ) {
            throw new \InvalidArgumentException( 'Satuan asal dan tujuan wajib dipilih dari daftar satuan.' );
        }
        if ( $from_unit_id === $to_unit_id ) {
            throw new \InvalidArgumentException( 'Satuan asal dan tujuan tidak boleh sama.' );
        }
        if ( $multiplier <= 0 ) {
            throw new \InvalidArgumentException( 'Pengali konversi harus lebih dari nol.' );
        }
        $product_id = $product_id !== null && $product_id > 0 ? $product_id : null;
        if ( $id > 0 ) {
            if ( ! $this->find_conversion( $id ) ) {
                throw new \InvalidArgumentException( 'Aturan konversi tidak ditemukan.' );
            }
            $ok = $this->wpdb->update( $this->table_conversions, [
                'product_id'   => $product_id,
                'from_unit_id' => $from_unit_id,
                'to_unit_id'   => $to_unit_id,
                'multiplier'   => $multiplier,
            ], [ 'id' => $id ] );
            if ( $ok === false ) {
                throw new \RuntimeException( 'Gagal mengubah konversi: ' . $this->wpdb->last_error );
            }
            AuditLogger::log( 'update_conversion', 'unit_conversion', (string) $id, null, [ 'multiplier' => $multiplier ] );
            ChangeLog::note( 'stock', 'Aturan konversi satuan diubah.' );
            DataVersion::bump( 'stock' );
            return $id;
        }
        $ok = $this->wpdb->insert( $this->table_conversions, [
            'product_id'   => $product_id,
            'from_unit_id' => $from_unit_id,
            'to_unit_id'   => $to_unit_id,
            'multiplier'   => $multiplier,
        ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal menyimpan konversi: ' . $this->wpdb->last_error );
        }
        $new_id = (int) $this->wpdb->insert_id;
        AuditLogger::log( 'create_conversion', 'unit_conversion', (string) $new_id, null, [ 'from' => $from_unit_id, 'to' => $to_unit_id, 'multiplier' => $multiplier ] );
        ChangeLog::note( 'stock', 'Aturan konversi satuan ditambahkan.' );
        DataVersion::bump( 'stock' );
        return $new_id;
    }

    public function delete_conversion( int $id ): void {
        if ( ! $this->find_conversion( $id ) ) {
            throw new \InvalidArgumentException( 'Aturan konversi tidak ditemukan.' );
        }
        $this->wpdb->delete( $this->table_conversions, [ 'id' => $id ] );
        AuditLogger::log( 'delete_conversion', 'unit_conversion', (string) $id, null, null );
        ChangeLog::note( 'stock', 'Aturan konversi satuan dihapus.' );
        DataVersion::bump( 'stock' );
    }

    // ── Gudang ──────────────────────────────────────────────────────────────

    public function list_warehouses( bool $active_only = false ): array {
        $rows = $this->wpdb->get_results( "SELECT * FROM {$this->table_warehouses} ORDER BY name ASC", ARRAY_A ) ?: [];
        if ( $active_only ) {
            $rows = array_values( array_filter( $rows, static fn ( $r ) => (int) ( $r['is_active'] ?? 1 ) === 1 ) );
        }
        return $rows;
    }

    public function find_warehouse( int $id ): ?array {
        $row = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT * FROM {$this->table_warehouses} WHERE id = %d", $id ), ARRAY_A );
        return $row ?: null;
    }

    public function create_warehouse( string $code, string $name, string $address = '' ): int {
        $code = sanitize_key( $code );
        $name = trim( $name );
        if ( $code === '' || $name === '' ) {
            throw new \InvalidArgumentException( 'Kode dan nama gudang wajib diisi.' );
        }
        $dupe = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT id FROM {$this->table_warehouses} WHERE code = %s", $code ) );
        if ( $dupe ) {
            throw new \InvalidArgumentException( "Kode gudang '{$code}' sudah dipakai." );
        }
        $ok = $this->wpdb->insert( $this->table_warehouses, [
            'code'      => $code,
            'name'      => $name,
            'address'   => trim( $address ),
            'is_active' => 1,
        ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal menyimpan gudang: ' . $this->wpdb->last_error );
        }
        $id = (int) $this->wpdb->insert_id;
        AuditLogger::log( 'create_warehouse', 'warehouse', (string) $id, null, [ 'code' => $code, 'name' => $name ] );
        ChangeLog::note( 'stock', "Gudang '{$name}' ({$code}) ditambahkan." );
        DataVersion::bump( 'stock' );
        return $id;
    }

    public function update_warehouse( int $id, string $code, string $name, string $address, bool $is_active ): void {
        $existing = $this->find_warehouse( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Gudang tidak ditemukan.' );
        }
        $code = sanitize_key( $code );
        $name = trim( $name );
        if ( $code === '' || $name === '' ) {
            throw new \InvalidArgumentException( 'Kode dan nama gudang wajib diisi.' );
        }
        $dupe = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT id FROM {$this->table_warehouses} WHERE code = %s", $code ) );
        if ( $dupe && (int) $dupe !== $id ) {
            throw new \InvalidArgumentException( "Kode gudang '{$code}' sudah dipakai gudang lain." );
        }
        $ok = $this->wpdb->update( $this->table_warehouses, [
            'code'      => $code,
            'name'      => $name,
            'address'   => trim( $address ),
            'is_active' => $is_active ? 1 : 0,
        ], [ 'id' => $id ] );
        if ( $ok === false ) {
            throw new \RuntimeException( 'Gagal mengubah gudang: ' . $this->wpdb->last_error );
        }
        AuditLogger::log( 'update_warehouse', 'warehouse', (string) $id, [ 'code' => $existing['code'] ], [ 'code' => $code, 'name' => $name, 'is_active' => $is_active ? 1 : 0 ] );
        ChangeLog::note( 'stock', "Gudang '{$name}' ({$code}) diubah." );
        DataVersion::bump( 'stock' );
    }

    public function delete_warehouse( int $id ): void {
        $existing = $this->find_warehouse( $id );
        if ( ! $existing ) {
            throw new \InvalidArgumentException( 'Gudang tidak ditemukan.' );
        }
        $balances = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_balances} WHERE warehouse_id = %d", $id ) );
        $moves    = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_stock_moves} WHERE warehouse_id = %d", $id ) );
        if ( $balances > 0 || $moves > 0 ) {
            throw new \RuntimeException( 'Gudang sudah memiliki saldo/mutasi stok — nonaktifkan saja, jangan dihapus.' );
        }
        $this->wpdb->delete( $this->table_warehouses, [ 'id' => $id ] );
        AuditLogger::log( 'delete_warehouse', 'warehouse', (string) $id, [ 'code' => $existing['code'] ], null );
        ChangeLog::note( 'stock', "Gudang '{$existing['code']}' dihapus." );
        DataVersion::bump( 'stock' );
    }
}

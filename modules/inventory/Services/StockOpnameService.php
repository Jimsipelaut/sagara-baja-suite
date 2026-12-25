<?php
namespace SagaraBaja\Modules\Inventory\Services;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Helpers\WarehouseGuard;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Layanan Stock Opname (Penghitungan Fisik & Penyesuaian Selisih Stok).
 */
class StockOpnameService {
    private \wpdb $wpdb;
    private string $table_opnames;
    private string $table_items;
    private StockService $stock_service;
    private NumberingService $numbering_service;

    public function __construct(
        ?\wpdb $wpdb = null,
        ?StockService $stock_service = null,
        ?NumberingService $numbering_service = null
    ) {
        global $wpdb;
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->table_opnames    = $prefix . 'stock_opnames';
        $this->table_items      = $prefix . 'stock_opname_items';
        $this->stock_service    = $stock_service ?? new StockService( $this->wpdb );
        $this->numbering_service = $numbering_service ?? new NumberingService( $this->wpdb );
    }

    /**
     * Buat draf stock opname baru.
     * $items: [ ['product_id' => 1, 'system_qty' => 10, 'physical_qty' => 8, 'notes' => 'patah'], ... ]
     */
    public function create_draft( int $warehouse_id, array $items, ?string $notes = null, ?int $user_id = null ): int {
        if ( empty( $items ) ) {
            throw new \InvalidArgumentException( "Daftar barang opname tidak boleh kosong." );
        }
        // 0.17.52 (UI opname): satu barang satu baris per draf
        // (unique index Migration_036) dan qty fisik tidak negatif —
        // ditolak di service agar semua jalur sama, bukan gagal DB.
        $seen = [];
        foreach ( $items as $item ) {
            $pid = (int) ( $item['product_id'] ?? 0 );
            if ( $pid <= 0 ) {
                throw new \InvalidArgumentException( "Barang opname tidak valid." );
            }
            if ( isset( $seen[ $pid ] ) ) {
                throw new \InvalidArgumentException( "Barang yang sama tidak boleh muncul dua kali dalam satu opname." );
            }
            $seen[ $pid ] = true;
            if ( (float) ( $item['physical_qty'] ?? -1 ) < 0 ) {
                throw new \InvalidArgumentException( "Qty fisik opname tidak boleh negatif." );
            }
        }
        // SEDANG Tema 5 (0.17.33): opname hanya untuk gudang aktif.
        WarehouseGuard::assertWarehouse( $this->wpdb, $warehouse_id );

        $opname_number = $this->numbering_service->generate( 'stock_opname' );
        $user_id = $user_id ?? get_current_user_id();

        Transaction::begin( $this->wpdb );

        try {
            WriteGuard::mustSucceed( $this->wpdb->insert(
                $this->table_opnames,
                [
                    'opname_number' => $opname_number,
                    'warehouse_id'  => $warehouse_id,
                    'status'        => 'draft',
                    'notes'         => $notes,
                    'created_by'    => $user_id,
                    'created_at'    => current_time( 'mysql', true ),
                ],
                [ '%s', '%d', '%s', '%s', '%d', '%s' ]
            ), $this->wpdb, 'Gagal menyimpan draf opname' );

            $opname_id = (int) $this->wpdb->insert_id;

            foreach ( $items as $item ) {
                $product_id   = (int) $item['product_id'];
                $system_qty   = (float) $item['system_qty'];
                $physical_qty = (float) $item['physical_qty'];
                $diff_qty     = round( $physical_qty - $system_qty, 4 );

                WriteGuard::mustSucceed( $this->wpdb->insert(
                    $this->table_items,
                    [
                        'opname_id'    => $opname_id,
                        'product_id'   => $product_id,
                        'system_qty'   => $system_qty,
                        'physical_qty' => $physical_qty,
                        'diff_qty'     => $diff_qty,
                        'notes'        => $item['notes'] ?? null,
                    ],
                    [ '%d', '%d', '%f', '%f', '%f', '%s' ]
                ), $this->wpdb, 'Gagal menyimpan baris opname' );
            }

            AuditLogger::log(
                'create_opname_draft',
                'stock_opname',
                $opname_number,
                null,
                [ 'items_count' => count( $items ), 'warehouse_id' => $warehouse_id ]
            );

            ChangeLog::note( 'stock', "Draf stock opname {$opname_number} dibuat — " . count( $items ) . ' jenis barang.' );
            DataVersion::bump( 'stock' );
            Transaction::commit( $this->wpdb );

            return $opname_id;
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /**
     * Daftar opname terbaru + nama gudang + jumlah baris/selisih
     * (0.17.52, untuk UI tab Opname).
     *
     * @return array<int, array>
     */
    public function list_opnames( int $limit = 50 ): array {
        $limit = max( 1, min( 200, $limit ) );
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $rows = (array) $this->wpdb->get_results( $this->wpdb->prepare(
            "SELECT o.id, o.opname_number, o.warehouse_id, o.status, o.notes, o.created_by, o.approved_by, o.created_at, o.approved_at, w.name AS warehouse_name FROM {$this->table_opnames} o LEFT JOIN {$prefix}warehouses w ON w.id = o.warehouse_id ORDER BY o.id DESC LIMIT %d",
            $limit
        ), \ARRAY_A );
        foreach ( $rows as &$row ) {
            $items = $this->items_for( (int) $row['id'] );
            $row['item_count'] = count( $items );
            $row['total_diff'] = 0.0;
            foreach ( $items as $item ) {
                $row['total_diff'] += abs( (float) $item['diff_qty'] );
            }
        }
        unset( $row );
        return $rows;
    }

    /**
     * Satu opname + barisnya (nama/SKU barang ikut terbawa).
     */
    public function get_opname( int $opname_id ): ?array {
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $opname = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT o.id, o.opname_number, o.warehouse_id, o.status, o.notes, o.created_by, o.approved_by, o.created_at, o.approved_at, w.name AS warehouse_name FROM {$this->table_opnames} o LEFT JOIN {$prefix}warehouses w ON w.id = o.warehouse_id WHERE o.id = %d",
            $opname_id
        ), \ARRAY_A );
        if ( ! $opname ) {
            return null;
        }
        $opname['items'] = $this->items_for( $opname_id );
        return $opname;
    }

    /** @return array<int, array> */
    private function items_for( int $opname_id ): array {
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        return (array) $this->wpdb->get_results( $this->wpdb->prepare(
            "SELECT i.id, i.opname_id, i.product_id, i.system_qty, i.physical_qty, i.diff_qty, i.notes, p.sku, p.name AS product_name FROM {$this->table_items} i LEFT JOIN {$prefix}products p ON p.id = i.product_id WHERE i.opname_id = %d ORDER BY i.id ASC",
            $opname_id
        ), \ARRAY_A );
    }

    /**
     * Setujui opname dan posting penyesuaian selisih ke kartu stok.
     */
    public function approve( int $opname_id, ?int $approver_id = null ): bool {
        $opname = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT * FROM `{$this->table_opnames}` WHERE id = %d",
            $opname_id
        ), \ARRAY_A );

        if ( ! $opname ) {
            throw new \InvalidArgumentException( sprintf( "Opname #%d tidak ditemukan.", $opname_id ) );
        }

        if ( $opname['status'] !== 'draft' ) {
            throw new \LogicException( sprintf( "Opname #%d sudah berstatus '%s', tidak dapat disetujui lagi.", $opname_id, $opname['status'] ) );
        }

        $items = $this->wpdb->get_results( $this->wpdb->prepare(
            "SELECT * FROM `{$this->table_items}` WHERE opname_id = %d",
            $opname_id
        ), \ARRAY_A );

        $approver_id = $approver_id ?? get_current_user_id();

        // T4 audit 25 Des 2026 (0.17.95): segregasi opname —
        // pembuat draf tidak boleh menyetujui opnamenya sendiri
        // (Admin memegang buat+approve sekaligus). Pengecualian
        // hanya Owner (sb_manage_cost_price), konsisten aturan
        // approve PO sendiri Ramdan.
        $is_owner = function_exists( 'current_user_can' )
            && current_user_can( Capabilities::MANAGE_COST_PRICE );
        if ( ! $is_owner && $approver_id > 0 && (int) ( $opname['created_by'] ?? 0 ) === $approver_id ) {
            throw new \RuntimeException( 'Pembuat opname tidak boleh menyetujui opnamenya sendiri — minta Owner/Admin lain menyetujui.' );
        }

        Transaction::begin( $this->wpdb );

        try {
            // SEDANG Tema 5: persetujuan opname di gudang yang kini
            // nonaktif ditolak juga bila semua selisih 0 (tanpa
            // adjust_stock yang akan menjaga gudangnya).
            WarehouseGuard::assertWarehouse( $this->wpdb, (int) $opname['warehouse_id'] );
            // T4 (0.17.95): kunci saldo kanonis lalu hitung ULANG
            // selisih terhadap saldo KINI. Draf basi (stok berubah
            // sesudah hitung fisik) dulu menerapkan diff lama
            // dengan allow_negative sehingga saldo bisa negatif
            // (sistem 10 fisik 0, lalu 10 terjual, approve -> -10).
            // Kini hasil akhir selalu = qty fisik (>= 0); baris
            // opname diperbarui ke angka yang benar-benar diposting.
            $this->stock_service->lockBalancesCanonical( array_map(
                static fn( $item ) => [ (int) $item['product_id'], (int) $opname['warehouse_id'] ],
                $items
            ) );
            foreach ( $items as $item ) {
                $product_id = (int) $item['product_id'];
                $warehouse_id = (int) $opname['warehouse_id'];
                $physical = max( 0.0, (float) $item['physical_qty'] );
                $current  = $this->stock_service->get_balance( $product_id, $warehouse_id );
                $diff     = round( $physical - $current, 4 );
                if ( abs( $diff - (float) $item['diff_qty'] ) > 0.00005 || abs( $current - (float) $item['system_qty'] ) > 0.00005 ) {
                    WriteGuard::mustSucceed( $this->wpdb->update(
                        $this->table_items,
                        [ 'system_qty' => $current, 'diff_qty' => $diff ],
                        [ 'id' => (int) $item['id'] ],
                        [ '%f', '%f' ],
                        [ '%d' ]
                    ), $this->wpdb, 'Gagal memperbarui selisih opname terhadap saldo kini' );
                }

                // T7 (0.17.17): selisih opname adalah penyesuaian
                // stok — lewat adjust_stock() agar berjurnal selisih
                // terhadap Persediaan (5107 vs 1104) dan alasannya
                // tercatat audit, sama seperti penyesuaian manual.
                if ( $diff > 0 ) {
                    // Selisih fisik lebih banyak -> tambah stok
                    $this->stock_service->adjust_stock(
                        $product_id,
                        $warehouse_id,
                        'in',
                        $diff,
                        "Penyesuaian lebih hasil opname " . $opname['opname_number'],
                        $approver_id,
                        null,
                        false,
                        'opname_adjustment',
                        (string) $opname['opname_number'],
                        'opname-' . $opname_id . '-' . $product_id
                    );
                } elseif ( $diff < 0 ) {
                    // Selisih fisik kurang -> kurangi stok
                    $this->stock_service->adjust_stock(
                        $product_id,
                        $warehouse_id,
                        'out',
                        abs( $diff ),
                        "Penyesuaian kurang hasil opname " . $opname['opname_number'],
                        $approver_id,
                        null,
                        false, // T4 (0.17.95): tidak ada lagi allow_negative — diff dihitung ulang ke fisik
                        'opname_adjustment',
                        (string) $opname['opname_number'],
                        'opname-' . $opname_id . '-' . $product_id
                    );
                }
            }

            // Update status opname menjadi approved — guard status
            // agar approve kedua tidak memposting selisih lagi.
            WriteGuard::mustAffect( $this->wpdb->update(
                $this->table_opnames,
                [
                    'status'      => 'approved',
                    'approved_by' => $approver_id,
                    'approved_at' => current_time( 'mysql', true ),
                ],
                [ 'id' => $opname_id, 'status' => 'draft' ],
                [ '%s', '%d', '%s' ],
                [ '%d', '%s' ]
            ), $this->wpdb, 'Gagal menyetujui opname — statusnya mungkin sudah berubah' );

            AuditLogger::log(
                'approve_opname',
                'stock_opname',
                $opname['opname_number'],
                [ 'status' => 'draft' ],
                [ 'status' => 'approved', 'approved_by' => $approver_id ]
            );

            // Bump stock juga bila semua selisih 0 (tidak ada
            // adjust_stock): status opname tetap berubah.
            ChangeLog::note( 'stock', "Stock opname {$opname['opname_number']} disetujui." );
            DataVersion::bump( 'stock' );
            Transaction::commit( $this->wpdb );

            return true;
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }
}

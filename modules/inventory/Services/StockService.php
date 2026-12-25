<?php
namespace SagaraBaja\Modules\Inventory\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\WarehouseGuard;

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Layanan Mutasi dan Saldo Stok Toko Material Sagara Baja.
 * Mengimplementasikan proteksi row lock (FOR UPDATE), pencegahan stok negatif,
 * dan rekonsiliasi kartu stok sesuai SOUL.md.
 */
class StockService {
    /** Akun Persediaan Barang (COA Migration_008). */
    public const INVENTORY_ACCOUNT = '1104';
    /** Akun Beban Selisih Stok (COA Migration_029, T7). */
    public const ADJUSTMENT_ACCOUNT = '5107';

    private \wpdb $wpdb;
    private string $table_balances;
    private string $table_moves;
    private string $table_products;
    private string $table_warehouses;
    private UnitConversionService $conversion_service;
    private ?JournalService $journal;

    public function __construct( ?\wpdb $wpdb = null, ?UnitConversionService $conversion_service = null, ?JournalService $journal = null ) {
        global $wpdb;
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->table_balances   = $prefix . 'stock_balances';
        $this->table_moves      = $prefix . 'stock_moves';
        $this->table_products   = $prefix . 'products';
        $this->table_warehouses = $prefix . 'warehouses';
        $this->conversion_service = $conversion_service ?? new UnitConversionService( $this->wpdb );
        $this->journal = $journal;
    }

    private function journal(): JournalService {
        return $this->journal ??= new JournalService( $this->wpdb, new NumberingService( $this->wpdb ) );
    }

    /**
     * Tambah stok masuk (Pembelian, Penerimaan Barang, Retur Penjualan, Penyesuaian Positif).
     */
    public function add_stock(
        int $product_id,
        int $warehouse_id,
        float $qty,
        string $ref_type,
        ?string $ref_id = null,
        ?int $unit_id = null,
        int $unit_cost = 0,
        ?string $notes = null,
        ?int $user_id = null,
        ?int $value_override = null
    ): array {
        if ( $qty <= 0 ) {
            throw new \InvalidArgumentException( "Kuantitas masuk harus lebih besar dari 0." );
        }
        // SEDANG Tema 5 (0.17.33): gudang fiktif/nonaktif ditolak.
        // Pembalik dokumen lama (void/retur) cukup gudang ada agar
        // penonaktifan gudang tidak mengunci pembatalan.
        WarehouseGuard::assertWarehouse( $this->wpdb, $warehouse_id, ! in_array( $ref_type, [ 'void_reversal', 'sale_return' ], true ) );

        $base_unit_id = $this->get_product_base_unit( $product_id );
        $unit_id = $unit_id ?? $base_unit_id;

        // Konversi kuantitas ke satuan dasar produk
        $base_qty = $this->conversion_service->convert( $qty, $unit_id, $base_unit_id, $product_id );

        Transaction::begin( $this->wpdb );

        try {
            // Kunci baris saldo untuk gudang dan produk tersebut
            $current_balance = $this->lock_balance( $product_id, $warehouse_id );
            $new_balance = round( $current_balance + $base_qty, 4 );

            // Update atau insert saldo
            $this->save_balance( $product_id, $warehouse_id, $new_balance );

            // Catat kartu stok (sb_stock_moves)
            $move_id = $this->record_move(
                $product_id,
                $warehouse_id,
                $base_qty,
                $new_balance,
                $ref_type,
                $ref_id,
                $unit_id,
                $unit_cost,
                $notes,
                $user_id,
                $value_override
            );

            // Catat audit log untuk penelusuran akuntansi
            AuditLogger::log(
                'stock_in',
                'stock',
                "PROD-{$product_id}-WH-{$warehouse_id}",
                [ 'qty' => $current_balance ],
                [ 'qty' => $new_balance, 'delta' => $base_qty, 'ref_type' => $ref_type, 'ref_id' => $ref_id ]
            );

            ChangeLog::note( 'stock', 'Stok bertambah: ' . $this->get_product_label( $product_id ) . ' +' . self::fmt_qty( $base_qty ) . ' di ' . $this->get_warehouse_label( $warehouse_id ) . ( $ref_id ? ' — ' . $ref_id : '' ) . ' (sisa ' . self::fmt_qty( $new_balance ) . ').' );
            DataVersion::bump( 'stock' );
            Transaction::commit( $this->wpdb );

            return [
                'success'         => true,
                'move_id'         => $move_id,
                'product_id'      => $product_id,
                'warehouse_id'    => $warehouse_id,
                'qty_added'       => $base_qty,
                'balance_before'  => $current_balance,
                'balance_after'   => $new_balance,
            ];
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /**
     * Jejak barang retur RUSAK (audit retur S7): barang fisik
     * diterima tetapi TIDAK masuk stok jual. Kartu stok diberi
     * baris qty_change=0 agar rekonsiliasi qty/nilai tidak
     * berubah, sedangkan qty rusak, alasan, dan status tinjauan
     * Ramdan tercatat di notes/ref. Pemanggil multi-item wajib
     * mengunci saldo kanonis lebih dulu (lockBalancesCanonical).
     */
    public function record_damaged_trace(
        int $product_id,
        int $warehouse_id,
        float $qty,
        ?string $ref_id,
        ?int $unit_id,
        ?string $notes,
        ?int $user_id,
        bool $void = false
    ): array {
        if ( $qty <= 0 ) {
            throw new \InvalidArgumentException( "Kuantitas rusak harus lebih besar dari 0." );
        }
        WarehouseGuard::assertWarehouse( $this->wpdb, $warehouse_id, false );
        $base_unit_id = $this->get_product_base_unit( $product_id );
        $unit_id = $unit_id ?: $base_unit_id;
        $base_qty = $this->conversion_service->convert( $qty, $unit_id, $base_unit_id, $product_id );
        Transaction::begin( $this->wpdb );
        try {
            $balance = $this->lock_balance( $product_id, $warehouse_id );
            $prev = $this->wpdb->get_row( $this->wpdb->prepare(
                "SELECT balance_after, balance_value_after FROM `{$this->table_moves}` WHERE product_id = %d AND warehouse_id = %d ORDER BY id DESC LIMIT 1",
                $product_id, $warehouse_id
            ), \ARRAY_A );
            $balance_value = ( $prev && isset( $prev['balance_value_after'] ) && $prev['balance_value_after'] !== null && $prev['balance_value_after'] !== '' )
                ? (int) $prev['balance_value_after'] : null;
            $trace_notes = trim( 'Barang rusak retur: ' . self::fmt_qty( (float) $qty ) . ' satuan terpilih (' . self::fmt_qty( (float) $base_qty ) . ' satuan dasar), tidak masuk stok jual. ' . (string) $notes );
            WriteGuard::mustSucceed( $this->wpdb->insert(
                $this->table_moves,
                [
                    'move_date' => current_time( 'mysql', true ),
                    'ref_type' => $void ? 'sale_return_damaged_void' : 'sale_return_damaged',
                    'ref_id' => $ref_id,
                    'product_id' => $product_id,
                    'warehouse_id' => $warehouse_id,
                    'qty_change' => 0,
                    'unit_id' => $unit_id,
                    'unit_cost' => 0,
                    'balance_after' => $balance,
                    'value_change' => 0,
                    'balance_value_after' => $balance_value,
                    'notes' => $trace_notes,
                    'user_id' => $user_id ?? get_current_user_id(),
                    'created_at' => current_time( 'mysql', true ),
                ],
                [ '%s', '%s', '%s', '%d', '%d', '%f', '%d', '%d', '%f', '%d', '%d', '%s', '%d', '%s' ]
            ), $this->wpdb, 'Gagal mencatat jejak barang rusak retur' );
            $move_id = (int) $this->wpdb->insert_id;
            AuditLogger::log(
                $void ? 'stock_damaged_return_void' : 'stock_damaged_return',
                'stock',
                "PROD-{$product_id}-WH-{$warehouse_id}",
                [ 'qty' => $balance ],
                [ 'qty' => $balance, 'damaged_qty' => $base_qty, 'ref_id' => $ref_id, 'notes' => $trace_notes ]
            );
            DataVersion::bump( 'stock' );
            Transaction::commit( $this->wpdb );
            return [ 'success' => true, 'move_id' => $move_id, 'qty_damaged_base' => $base_qty, 'balance_after' => $balance ];
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /**
     * Kurangi stok keluar (Penjualan POS, Invoice, Retur Pembelian, Penyesuaian Negatif).
     * Menerapkan row lock dan tolak stok negatif secara mutlak (kecuali allow_negative disetel eksplisit).
     */
    public function deduct_stock(
        int $product_id,
        int $warehouse_id,
        float $qty,
        string $ref_type,
        ?string $ref_id = null,
        ?int $unit_id = null,
        int $unit_cost = 0,
        ?string $notes = null,
        ?int $user_id = null,
        bool $allow_negative = false,
        ?int $value_override = null
    ): array {
        if ( $qty <= 0 ) {
            throw new \InvalidArgumentException( "Kuantitas keluar harus lebih besar dari 0." );
        }
        WarehouseGuard::assertWarehouse( $this->wpdb, $warehouse_id, $ref_type !== 'sale_return_void' );

        $base_unit_id = $this->get_product_base_unit( $product_id );
        $unit_id = $unit_id ?? $base_unit_id;

        // Konversi kuantitas ke satuan dasar
        $base_qty = $this->conversion_service->convert( $qty, $unit_id, $base_unit_id, $product_id );

        Transaction::begin( $this->wpdb );

        try {
            // Kunci baris saldo untuk mencegah race condition penjualan bersamaan
            $current_balance = $this->lock_balance( $product_id, $warehouse_id );

            if ( ! $allow_negative && ( $current_balance < $base_qty ) ) {
                $sku = $this->get_product_sku( $product_id );
                throw new \UnderflowException( sprintf(
                    "Stok tidak mencukupi untuk barang '%s' di gudang ini. Sisa stok: %s, diminta: %s.",
                    esc_html( $sku ),
                    MoneyFormat::qty( (float) $current_balance ),
                    MoneyFormat::qty( (float) $base_qty )
                ) );
            }

            // T3 audit 25 Des 2026 (0.17.95): reservasi antrean
            // kasir (penjualan terbit, stok belum keluar) tidak
            // boleh dimakan jalur stok keluar lain — transfer,
            // penyesuaian manual/opname, barang pengganti retur
            // tukar. Dulu reservasi hanya dihormati antar-
            // penjualan, sehingga stok bisa dipindah/disesuaikan
            // habis lalu pelepasan stok saat pelanggan lunas
            // gagal padahal uang sudah diterima kasir.
            // Pengecualian: pos_sale adalah pelepasan reservasi
            // penjualan itu sendiri; sale_return_void adalah
            // pembalikan retur (koreksi dokumen lama, tidak boleh
            // terkunci reservasi). allow_negative eksplisit tetap
            // override sadar pemanggil.
            if ( ! $allow_negative && ! in_array( $ref_type, [ 'pos_sale', 'sale_return_void' ], true ) ) {
                $reserved  = $this->reserved_qty( $product_id, $warehouse_id );
                $available = $current_balance - $reserved;
                if ( $reserved > 0.00005 && $available + 0.00005 < $base_qty ) {
                    $sku = $this->get_product_sku( $product_id );
                    throw new \UnderflowException( sprintf(
                        "Stok barang '%s' ter-reservasi antrean kasir. Stok tersedia: %s (stok gudang %s, ter-reservasi antrean kasir %s), diminta: %s. Selesaikan atau batalkan antrean kasirnya dulu.",
                        esc_html( $sku ),
                        MoneyFormat::qty( max( 0.0, (float) $available ) ),
                        MoneyFormat::qty( (float) $current_balance ),
                        MoneyFormat::qty( (float) $reserved ),
                        MoneyFormat::qty( (float) $base_qty )
                    ) );
                }
            }

            $new_balance = round( $current_balance - $base_qty, 4 );

            // Update saldo
            $this->save_balance( $product_id, $warehouse_id, $new_balance );

            // Catat kartu stok (nilai qty_change negatif)
            $move_id = $this->record_move(
                $product_id,
                $warehouse_id,
                -$base_qty,
                $new_balance,
                $ref_type,
                $ref_id,
                $unit_id,
                $unit_cost,
                $notes,
                $user_id,
                $value_override
            );

            // Audit log
            AuditLogger::log(
                'stock_out',
                'stock',
                "PROD-{$product_id}-WH-{$warehouse_id}",
                [ 'qty' => $current_balance ],
                [ 'qty' => $new_balance, 'delta' => -$base_qty, 'ref_type' => $ref_type, 'ref_id' => $ref_id ]
            );

            ChangeLog::note( 'stock', 'Stok berkurang: ' . $this->get_product_label( $product_id ) . ' -' . self::fmt_qty( $base_qty ) . ' di ' . $this->get_warehouse_label( $warehouse_id ) . ( $ref_id ? ' — ' . $ref_id : '' ) . ' (sisa ' . self::fmt_qty( $new_balance ) . ').' );
            DataVersion::bump( 'stock' );
            Transaction::commit( $this->wpdb );

            return [
                'success'         => true,
                'move_id'         => $move_id,
                'product_id'      => $product_id,
                'warehouse_id'    => $warehouse_id,
                'qty_deducted'    => $base_qty,
                'balance_before'  => $current_balance,
                'balance_after'   => $new_balance,
            ];
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /**
     * Transfer stok antar-gudang (misal dari Gudang Utama ke Toko).
     */
    public function transfer_stock(
        int $product_id,
        int $from_warehouse_id,
        int $to_warehouse_id,
        float $qty,
        ?int $unit_id = null,
        ?string $notes = null,
        ?int $user_id = null,
        ?string $idempotency_key = null
    ): array {
        $idem_key = IdempotencyRegistry::normalizeKey( $idempotency_key );
        if ( $from_warehouse_id === $to_warehouse_id ) {
            throw new \InvalidArgumentException( "Gudang asal dan tujuan tidak boleh sama." );
        }

        Transaction::begin( $this->wpdb );

        try {
            // 0.17.18: submit dobel transfer tidak memindahkan stok
            // dua kali; transaksi bertanggal periode tertutup ditolak
            // walau transfer tidak berjurnal.
            $registry = new IdempotencyRegistry( $this->wpdb );
            if ( $idem_key !== null ) {
                $existing_move = $registry->claim( 'stock_transfer', $idem_key, (int) $user_id );
                if ( $existing_move !== null ) {
                    Transaction::commit( $this->wpdb );
                    return [ 'success' => true, 'duplicate' => true, 'move_id' => $existing_move ];
                }
            }
            $this->journal()->assertPeriodOpen( substr( (string) SbTime::now(), 0, 10 ) );
            // SEDANG Tema 5: kedua gudang wajib ada + aktif (sesudah
            // klaim idempotensi agar replay transfer lama tetap
            // mengembalikan hasil asal walau gudang kini nonaktif).
            WarehouseGuard::assertWarehouse( $this->wpdb, $from_warehouse_id );
            WarehouseGuard::assertWarehouse( $this->wpdb, $to_warehouse_id );

            $transfer_ref = 'TRF-' . uniqid();

            // T-13 (0.17.25): kunci kedua gudang urutan kanonis —
            // transfer A→B vs B→A bersamaan tidak deadlock.
            $this->lockBalancesCanonical( [
                [ $product_id, $from_warehouse_id ],
                [ $product_id, $to_warehouse_id ],
            ] );

            // 1. Kurangi dari gudang asal
            $out = $this->deduct_stock(
                $product_id,
                $from_warehouse_id,
                $qty,
                'transfer_out',
                $transfer_ref,
                $unit_id,
                0,
                $notes ?? "Transfer keluar ke gudang #{$to_warehouse_id}",
                $user_id
            );

            // 2. Tambah ke gudang tujuan
            $in = $this->add_stock(
                $product_id,
                $to_warehouse_id,
                $qty,
                'transfer_in',
                $transfer_ref,
                $unit_id,
                0,
                $notes ?? "Transfer masuk dari gudang #{$from_warehouse_id}",
                $user_id
            );

            if ( $idem_key !== null ) {
                $registry->complete( 'stock_transfer', $idem_key, (int) $out['move_id'] );
            }
            // Bump 'stock' sudah dari deduct_stock + add_stock di atas
            // (digabung DataVersion menjadi satu kenaikan per transaksi).
            Transaction::commit( $this->wpdb );

            return [
                'success'      => true,
                'transfer_ref' => $transfer_ref,
                'out'          => $out,
                'in'           => $in,
            ];
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /**
     * Penyesuaian stok manual berjurnal (T7 audit logika 8 Des 2026).
     *
     * Sebelumnya adjust mengubah saldo tanpa jurnal selisih, sehingga
     * akun 1104 Persediaan tidak pernah sama dengan valuasi stok
     * sesudah satu penyesuaian, dan stok awal lewat adjust-in tidak
     * masuk GL lalu dinilai ulang penuh pada harga GR pertama.
     *
     * Aturan kini:
     * - Alasan WAJIB diisi (form + service) dan tercatat di audit
     *   log + catatan kartu stok.
     * - Nilai penyesuaian = qty satuan dasar × modal per satuan
     *   dasar yang berlaku (ProductRepository::unitCostForCogs —
     *   satu modal per barang, 0.17.90). Dasar nilai yang sama
     *   dengan jurnal HPP penjualan/retur.
     * - Jurnal selisih seimbang terhadap 1104 dengan akun lawan
     *   5107 Beban Selisih Stok (Migration_029): keluar
     *   Dr 5107 / Cr 1104, masuk Dr 1104 / Cr 5107. Satu jurnal
     *   per mutasi stok (ref 'stock_adjustment', ref_id = move_id),
     *   di transaksi yang sama — jurnal gagal membatalkan mutasi.
     * - Produk tanpa dasar biaya sama sekali (nilai 0): jurnal
     *   dilewati (JournalService menolak jurnal 0), mutasi tetap
     *   tercatat dan audit menyebut nilainya 0.
     * - Adjust-in saat avg_cost masih NULL (stok awal): avg_cost
     *   diisi harga pokok yang dipakai, supaya penerimaan pertama
     *   sesudahnya merata-rata dengan benar dan stok awal tidak
     *   dinilai ulang penuh pada harga GR pertama.
     *
     * Capability pemanggil dijaga handler (sb_manage_inventory —
     * Gudang/Admin/Owner); service ini menegakkan alasan + jurnal
     * untuk semua jalur (front-end, opname, langsung).
     *
     * @param string $direction 'in' (masuk) atau 'out' (keluar)
     * @return array Hasil add/deduct ditambah 'journal_id',
     *               'adjustment_value', 'unit_cost'.
     */
    public function adjust_stock(
        int $product_id,
        int $warehouse_id,
        string $direction,
        float $qty,
        string $reason,
        ?int $user_id = null,
        ?int $unit_id = null,
        bool $allow_negative = false,
        string $ref_type = 'manual_adjustment',
        ?string $ref_id = null,
        ?string $idempotency_key = null
    ): array {
        $idem_key = IdempotencyRegistry::normalizeKey( $idempotency_key );
        $reason = trim( $reason );
        if ( $reason === '' ) {
            throw new \InvalidArgumentException( 'Alasan penyesuaian stok wajib diisi.' );
        }
        if ( $direction !== 'in' && $direction !== 'out' ) {
            throw new \InvalidArgumentException( "Arah penyesuaian stok harus 'in' atau 'out'." );
        }
        if ( $qty <= 0 ) {
            throw new \InvalidArgumentException( 'Kuantitas penyesuaian harus lebih besar dari 0.' );
        }

        $products = new ProductRepository( $this->wpdb );

        Transaction::begin( $this->wpdb );
        try {
            // 0.17.18: submit dobel penyesuaian tidak mengubah stok/
            // jurnal dua kali; penyesuaian bernilai Rp0 (tanpa jurnal)
            // tetap ditolak di periode tertutup.
            $registry = new IdempotencyRegistry( $this->wpdb );
            if ( $idem_key !== null ) {
                $existing_move = $registry->claim( 'stock_adjustment', $idem_key, (int) $user_id );
                if ( $existing_move !== null ) {
                    $unit_cost = $products->unitCostForCogs( $product_id, true );
                    Transaction::commit( $this->wpdb );
                    return [
                        'success'          => true,
                        'duplicate'        => true,
                        'move_id'          => $existing_move,
                        'journal_id'       => null,
                        'adjustment_value' => 0,
                        'unit_cost'        => $unit_cost,
                    ];
                }
            }
            $this->journal()->assertPeriodOpen( substr( (string) SbTime::now(), 0, 10 ) );

            if ( $direction === 'out' ) {
                $result = $this->deduct_stock(
                    $product_id,
                    $warehouse_id,
                    $qty,
                    $ref_type,
                    $ref_id,
                    $unit_id,
                    0,
                    $reason,
                    $user_id,
                    $allow_negative
                );
                $base_qty = (float) $result['qty_deducted'];
            } else {
                $result = $this->add_stock(
                    $product_id,
                    $warehouse_id,
                    $qty,
                    $ref_type,
                    $ref_id,
                    $unit_id,
                    0,
                    $reason,
                    $user_id
                );
                $base_qty = (float) $result['qty_added'];
            }

            // Harga pokok dibaca FOR UPDATE di dalam transaksi,
            // SESUDAH mutasi stok mengunci saldo gudang — urutan kunci
            // saldo→produk yang sama dengan penjualan/retur/penerimaan,
            // jadi avg_cost tidak bisa berubah di tengah penyesuaian
            // oleh GR bersamaan. Kartu stok yang tadi dicatat dengan
            // unit_cost 0 kini dicap nilai terkunci yang sama dengan
            // dasar jurnalnya.
            $unit_cost = $products->unitCostForCogs( $product_id, true );
            WriteGuard::mustSucceed(
                $this->wpdb->update(
                    $this->table_moves,
                    [ 'unit_cost' => (int) round( $unit_cost ) ],
                    [ 'id' => (int) $result['move_id'] ]
                ),
                $this->wpdb,
                'Gagal mencatat harga pokok pada kartu stok penyesuaian'
            );
            if ( $direction === 'in' ) {
                $this->seed_average_cost_if_missing( $product_id, $unit_cost );
            }

            $value      = (int) round( $base_qty * $unit_cost );
            $journal_id = null;
            if ( $value > 0 ) {
                $lines = $direction === 'out'
                    ? [
                        [ 'account_code' => self::ADJUSTMENT_ACCOUNT, 'debit' => $value, 'credit' => 0 ],
                        [ 'account_code' => self::INVENTORY_ACCOUNT, 'debit' => 0, 'credit' => $value ],
                    ]
                    : [
                        [ 'account_code' => self::INVENTORY_ACCOUNT, 'debit' => $value, 'credit' => 0 ],
                        [ 'account_code' => self::ADJUSTMENT_ACCOUNT, 'debit' => 0, 'credit' => $value ],
                    ];
                $journal = $this->journal()->post(
                    'stock_adjustment',
                    (int) $result['move_id'],
                    substr( (string) SbTime::now(), 0, 10 ),
                    $lines,
                    'Penyesuaian stok ' . ( $direction === 'out' ? 'keluar' : 'masuk' ) . ' '
                        . $this->get_product_label( $product_id ) . ' — ' . $reason,
                    $user_id ?? get_current_user_id()
                );
                $journal_id = (int) $journal['id'];
                // Bump 'accounting' dari JournalService::post() di atas.
            }

            AuditLogger::log(
                'stock_adjustment',
                'stock',
                "PROD-{$product_id}-WH-{$warehouse_id}",
                [ 'qty' => $result['balance_before'] ],
                [
                    'qty'              => $result['balance_after'],
                    'direction'        => $direction,
                    'delta'            => $direction === 'out' ? -$base_qty : $base_qty,
                    'reason'           => $reason,
                    'unit_cost'        => $unit_cost,
                    'adjustment_value' => $value,
                    'journal_id'       => $journal_id,
                    'move_id'          => (int) $result['move_id'],
                    'ref_type'         => $ref_type,
                    'ref_id'           => $ref_id,
                ]
            );

            if ( $idem_key !== null ) {
                $registry->complete( 'stock_adjustment', $idem_key, (int) $result['move_id'] );
            }
            Transaction::commit( $this->wpdb );

            $result['journal_id']       = $journal_id;
            $result['adjustment_value'] = $value;
            $result['unit_cost']        = $unit_cost;
            return $result;
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /**
     * Stok awal lewat adjust-in: bila avg_cost belum pernah terisi
     * (belum ada penerimaan) dan ada dasar biaya, jadikan harga
     * pokok yang dipakai sebagai avg_cost awal — penerimaan pertama
     * sesudahnya merata-rata terhadap stok awal ini, bukan menilai
     * ulang seluruhnya pada harga GR pertama (T7).
     */
    private function seed_average_cost_if_missing( int $product_id, float $unit_cost ): void {
        if ( $unit_cost <= 0 ) {
            return;
        }
        // FOR UPDATE: keputusan "avg_cost masih kosong" dan tulisannya
        // harus atomik terhadap applyReceiptCost GR bersamaan yang
        // mengunci baris produk yang sama. Dipanggil di dalam transaksi
        // adjust_stock, sesudah kunci saldo + produk.
        $avg = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT avg_cost FROM `{$this->table_products}` WHERE id = %d FOR UPDATE",
            $product_id
        ) );
        if ( $avg !== null && $avg !== '' ) {
            return;
        }
        WriteGuard::mustSucceed(
            $this->wpdb->update(
                $this->table_products,
                [
                    // 0.17.90 satu modal: stok awal menanam modal
                    // sekaligus HPP yang sama.
                    'cost_price' => (int) round( $unit_cost ),
                    'avg_cost'   => round( $unit_cost, 4 ),
                    'updated_at' => current_time( 'mysql', true ),
                ],
                [ 'id' => $product_id ]
            ),
            $this->wpdb,
            'Gagal menyimpan harga pokok awal produk'
        );
    }

    /**
     * Periksa rekonsiliasi: Saldo tabel sb_stock_balances wajib sama persis
     * dengan total akumulasi mutasi di sb_stock_moves.
     */
    public function reconcile( int $product_id, int $warehouse_id ): array {
        $balance = (float) $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT qty FROM `{$this->table_balances}` WHERE product_id = %d AND warehouse_id = %d",
            $product_id, $warehouse_id
        ) );

        $total_moves = (float) $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT COALESCE(SUM(qty_change), 0) FROM `{$this->table_moves}` WHERE product_id = %d AND warehouse_id = %d",
            $product_id, $warehouse_id
        ) );

        $diff = round( abs( $balance - $total_moves ), 4 );
        $is_balanced = ( $diff === 0.0 );

        // 0.17.21: rekonsiliasi nilai dari kartu (Migration_033).
        // moves_value_sum hanya menjumlah baris yang bernilai;
        // balance_value adalah saldo nilai mutasi terakhir (null
        // bila belum ada mutasi bernilai, mis. data lama).
        $moves_value_sum = (int) $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT COALESCE(SUM(value_change), 0) FROM `{$this->table_moves}` WHERE product_id = %d AND warehouse_id = %d",
            $product_id,
            $warehouse_id
        ) );
        $last = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT balance_value_after FROM `{$this->table_moves}` WHERE product_id = %d AND warehouse_id = %d ORDER BY id DESC LIMIT 1",
            $product_id,
            $warehouse_id
        ), \ARRAY_A );
        $balance_value = ( $last && $last['balance_value_after'] !== null && $last['balance_value_after'] !== '' )
            ? (int) $last['balance_value_after']
            : null;

        return [
            'product_id'      => $product_id,
            'warehouse_id'    => $warehouse_id,
            'balance_qty'     => $balance,
            'moves_sum'       => $total_moves,
            'difference'      => $diff,
            'is_balanced'     => $is_balanced,
            'moves_value_sum' => $moves_value_sum,
            'balance_value'   => $balance_value,
        ];
    }

    /**
     * T3 (0.17.95): qty satuan dasar yang ter-reservasi antrean
     * kasir (penjualan 'terbit' stock_pending=1) untuk satu
     * barang+gudang. Pola query sama dengan
     * SaleService::assertStockAvailable agar konsisten.
     */
    public function reserved_qty( int $product_id, int $warehouse_id ): float {
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $rows = (array) $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT baris.product_id, baris.unit_id, baris.qty FROM {$prefix}sales antrean"
                . " INNER JOIN {$prefix}sale_items baris ON baris.sale_id = antrean.id"
                . " WHERE antrean.status = 'terbit' AND antrean.stock_pending = 1 AND antrean.id <> %d AND antrean.warehouse_id = %d",
                0,
                $warehouse_id
            ),
            \ARRAY_A
        );
        $base_unit_id = $this->get_product_base_unit( $product_id );
        $reserved = 0.0;
        foreach ( $rows as $row ) {
            if ( (int) $row['product_id'] !== $product_id ) {
                continue;
            }
            $unit_id = (int) ( $row['unit_id'] ?? 0 );
            $qty = (float) $row['qty'];
            if ( $qty <= 0 ) {
                continue;
            }
            $reserved += ( $unit_id > 0 && $base_unit_id > 0 && $unit_id !== $base_unit_id )
                ? $this->conversion_service->convert( $qty, $unit_id, $base_unit_id, $product_id )
                : $qty;
        }
        return round( $reserved, 4 );
    }

    /**
     * Dapatkan saldo stok saat ini untuk produk dan gudang tertentu.
     */
    public function get_balance( int $product_id, int $warehouse_id ): float {
        $qty = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT qty FROM `{$this->table_balances}` WHERE product_id = %d AND warehouse_id = %d",
            $product_id, $warehouse_id
        ) );
        return $qty !== null ? (float) $qty : 0.0;
    }

    /**
     * Kunci beberapa baris saldo dalam urutan KANONIS
     * (product_id, warehouse_id) menaik — T-13 audit menyeluruh
     * Naufal (0.17.25). Mutasi multi-item yang mengunci saldo
     * mengikuti urutan baris dokumen bisa deadlock antar-dokumen
     * (dokumen A item [1,2] vs dokumen B item [2,1]; transfer
     * A→B vs B→A). Pemanggil multi-item mengunci semua pasangan
     * lewat sini SEBELUM mutasi pertama; add/deduct sesudahnya
     * mengunci ulang baris yang sudah dipegang transaksi ini.
     * Wajib di dalam transaksi pemanggil.
     *
     * @param array<int, array{0:int,1:int}> $pairs [product_id, warehouse_id]
     */
    public function lockBalancesCanonical( array $pairs ): void {
        $unique = [];
        foreach ( $pairs as $pair ) {
            $unique[ (int) $pair[0] . ':' . (int) $pair[1] ] = [ (int) $pair[0], (int) $pair[1] ];
        }
        $pairs = array_values( $unique );
        usort( $pairs, static fn( $a, $b ) => $a <=> $b );
        foreach ( $pairs as [ $product_id, $warehouse_id ] ) {
            $this->lock_balance( $product_id, $warehouse_id );
        }
    }

    /**
     * Kunci baris saldo dengan SELECT ... FOR UPDATE.
     */
    private function lock_balance( int $product_id, int $warehouse_id ): float {
        // 0.17.18: baris saldo pertama dibuat dengan upsert atomik
        // SEBELUM dibaca FOR UPDATE. Pola lama (SELECT, lalu INSERT
        // 0 bila kosong, hasil insert diabaikan) balapan: dua
        // transaksi bersamaan sama-sama melihat kosong, satu insert
        // kena UNIQUE (product_id, warehouse_id) dan ditelan, lalu
        // keduanya menyimpan saldo absolut dari basis 0 — stok
        // transaksi pertama hilang. Upsert membuat tepat satu baris;
        // transaksi kedua menunggu lock baris itu dan membaca saldo
        // terbaru sesudah transaksi pertama commit.
        $upsert = $this->wpdb->query( $this->wpdb->prepare(
            "INSERT INTO `{$this->table_balances}` (product_id, warehouse_id, qty, updated_at) VALUES (%d, %d, %f, %s) ON DUPLICATE KEY UPDATE id = id",
            $product_id,
            $warehouse_id,
            0,
            current_time( 'mysql', true )
        ) );
        WriteGuard::mustSucceed( $upsert, $this->wpdb, 'Gagal menyiapkan baris saldo stok' );

        $row = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT id, qty FROM `{$this->table_balances}` WHERE product_id = %d AND warehouse_id = %d FOR UPDATE",
            $product_id, $warehouse_id
        ), \ARRAY_A );
        if ( ! $row ) {
            throw new \RuntimeException( 'Baris saldo stok tidak ditemukan sesudah disiapkan.' );
        }
        return (float) $row['qty'];
    }

    /**
     * Simpan saldo baru ke tabel sb_stock_balances.
     */
    private function save_balance( int $product_id, int $warehouse_id, float $new_balance ): void {
        WriteGuard::mustSucceed( $this->wpdb->update(
            $this->table_balances,
            [
                'qty'        => $new_balance,
                'updated_at' => current_time( 'mysql', true ),
            ],
            [
                'product_id'   => $product_id,
                'warehouse_id' => $warehouse_id,
            ],
            [ '%f', '%s' ],
            [ '%d', '%d' ]
        ), $this->wpdb, 'Gagal menyimpan saldo stok' );
    }

    /**
     * Catat histori kartu stok di sb_stock_moves.
     *
     * 0.17.21 (RENDAH audit 8 Des 2026): kartu membawa NILAI
     * (Migration_033) — value_change bertanda + balance_value_after
     * saldo nilai berjalan per produk+gudang, agar valuasi bisa
     * direkonsiliasi dari kartu terhadap akun 1104. Dasar nilai:
     * - $value_override (nilai bersih baris penerimaan GR, sesudah
     *   diskon) bila pemanggil memberikannya;
     * - unit_cost pemanggil (per satuan terpilih) dikonversi ke
     *   per satuan dasar;
     * - selain itu harga pokok rata-rata bergerak yang berlaku
     *   (ProductRepository::unitCostForCogs, dibaca FOR UPDATE —
     *   urutan kunci saldo→produk yang sama dengan penjualan/
     *   retur/adjust, dan dasar yang sama dengan jurnal HPP).
     * Saldo nilai sebelumnya diambil dari mutasi terakhir produk+
     * gudang ini; baris lama tanpa nilai (NULL, sebelum migrasi)
     * menyemai saldo awal = saldo qty sebelum mutasi × harga
     * pokok berlaku — nilai historis tidak ditebak per baris.
     */
    private function record_move(
        int $product_id,
        int $warehouse_id,
        float $qty_change,
        float $balance_after,
        string $ref_type,
        ?string $ref_id,
        int $unit_id,
        int $unit_cost,
        ?string $notes,
        ?int $user_id,
        ?int $value_override = null
    ): int {
        [ $value_change, $balance_value_after ] = $this->move_value(
            $product_id,
            $warehouse_id,
            $qty_change,
            $balance_after,
            $unit_id,
            $unit_cost,
            $value_override
        );

        WriteGuard::mustSucceed( $this->wpdb->insert(
            $this->table_moves,
            [
                'move_date'           => current_time( 'mysql', true ),
                'ref_type'            => $ref_type,
                'ref_id'              => $ref_id,
                'product_id'          => $product_id,
                'warehouse_id'        => $warehouse_id,
                'qty_change'          => $qty_change,
                'unit_id'             => $unit_id,
                'unit_cost'           => $unit_cost,
                'balance_after'       => $balance_after,
                'value_change'        => $value_change,
                'balance_value_after' => $balance_value_after,
                'notes'               => $notes,
                'user_id'             => $user_id ?? get_current_user_id(),
                'created_at'          => current_time( 'mysql', true ),
            ],
            [ '%s', '%s', '%s', '%d', '%d', '%f', '%d', '%d', '%f', '%d', '%d', '%s', '%d', '%s' ]
        ), $this->wpdb, 'Gagal mencatat kartu stok' );

        return (int) $this->wpdb->insert_id;
    }

    /**
     * Nilai satu mutasi + saldo nilai sesudahnya (lihat record_move).
     *
     * @return array{0:int, 1:int} [value_change, balance_value_after]
     */
    private function move_value(
        int $product_id,
        int $warehouse_id,
        float $qty_change,
        float $balance_after,
        int $unit_id,
        int $unit_cost,
        ?int $value_override
    ): array {
        $base_unit_id = $this->get_product_base_unit( $product_id );

        if ( $value_override !== null ) {
            $value_change  = ( $qty_change < 0 ? -1 : 1 ) * abs( $value_override );
            $cost_per_base = abs( $qty_change ) > 0 ? abs( $value_override ) / abs( $qty_change ) : 0.0;
        } elseif ( $unit_cost > 0 ) {
            $factor        = $unit_id === $base_unit_id
                ? 1.0
                : $this->conversion_service->convert( 1, $unit_id, $base_unit_id, $product_id );
            $cost_per_base = $factor > 0 ? $unit_cost / $factor : (float) $unit_cost;
            $value_change  = (int) round( $qty_change * $cost_per_base );
        } else {
            $cost_per_base = ( new ProductRepository( $this->wpdb ) )->unitCostForCogs( $product_id, true );
            $value_change  = (int) round( $qty_change * $cost_per_base );
        }

        $prev = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT balance_after, balance_value_after FROM `{$this->table_moves}` WHERE product_id = %d AND warehouse_id = %d ORDER BY id DESC LIMIT 1",
            $product_id,
            $warehouse_id
        ), \ARRAY_A );

        // Harga pokok rata-rata bisa 0 (stok awal manual belum
        // membentuk rata-rata) — pakai biaya tersirat saldo kartu
        // terakhir agar mutasi keluar tidak bernilai 0.
        if ( $cost_per_base <= 0 && $value_override === null
            && $prev && $prev['balance_value_after'] !== null && $prev['balance_value_after'] !== ''
            && (float) ( $prev['balance_after'] ?? 0 ) > 0
        ) {
            $cost_per_base = (int) $prev['balance_value_after'] / (float) $prev['balance_after'];
            $value_change  = (int) round( $qty_change * $cost_per_base );
        }

        if ( $prev && $prev['balance_value_after'] !== null && $prev['balance_value_after'] !== '' ) {
            $balance_value_after = (int) $prev['balance_value_after'] + $value_change;
        } else {
            // Mutasi pertama / baris lama tanpa nilai: semai dari
            // saldo qty sebelum mutasi ini pada harga pokok berlaku.
            $balance_before      = $balance_after - $qty_change;
            $balance_value_after = (int) round( $balance_before * $cost_per_base ) + $value_change;
        }

        return [ $value_change, $balance_value_after ];
    }

    private function get_product_base_unit( int $product_id ): int {
        $base_unit = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT base_unit_id FROM `{$this->table_products}` WHERE id = %d",
            $product_id
        ) );

        if ( ! $base_unit ) {
            throw new \InvalidArgumentException( sprintf( "Produk dengan ID %d tidak ditemukan.", $product_id ) );
        }

        return (int) $base_unit;
    }

    private function get_product_sku( int $product_id ): string {
        $sku = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT sku FROM `{$this->table_products}` WHERE id = %d",
            $product_id
        ) );
        return (string) ( $sku ?? "ID-{$product_id}" );
    }

    /** Label barang untuk pesan notifikasi: nama barang, fallback SKU. */
    private function get_product_label( int $product_id ): string {
        $row = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT name, sku FROM `{$this->table_products}` WHERE id = %d",
            $product_id
        ), ARRAY_A );
        if ( is_array( $row ) && ! empty( $row['name'] ) ) {
            return (string) $row['name'];
        }
        return $this->get_product_sku( $product_id );
    }

    /** Label gudang untuk pesan notifikasi: nama gudang, fallback nomor. */
    private function get_warehouse_label( int $warehouse_id ): string {
        $row = $this->wpdb->get_row( $this->wpdb->prepare(
            "SELECT name FROM `{$this->table_warehouses}` WHERE id = %d",
            $warehouse_id
        ), ARRAY_A );
        if ( is_array( $row ) && ! empty( $row['name'] ) ) {
            return (string) $row['name'];
        }
        return 'Gudang #' . $warehouse_id;
    }

    /** Format kuantitas ringkas: 5,00 → "5"; 2,50 → "2,5". */
    private static function fmt_qty( float $qty ): string {
        // Sama persis layar/cetak: 2,5 dan 2,755 tidak dibulatkan.
        return MoneyFormat::qty( $qty );
    }
}

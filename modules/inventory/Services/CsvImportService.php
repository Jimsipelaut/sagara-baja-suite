<?php
namespace SagaraBaja\Modules\Inventory\Services;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * Layanan Impor Master Data Barang dari CSV/Excel dengan Validasi Ketat.
 */
class CsvImportService {
    private \wpdb $wpdb;
    private ProductRepository $product_repo;
    private StockService $stock_service;
    private string $table_categories;
    private string $table_units;
    private string $table_warehouses;

    public function __construct(
        ?\wpdb $wpdb = null,
        ?ProductRepository $product_repo = null,
        ?StockService $stock_service = null
    ) {
        global $wpdb;
        $this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
        $prefix = $this->wpdb->prefix . SB_TABLE_PREFIX;
        $this->table_categories = $prefix . 'categories';
        $this->table_units      = $prefix . 'units';
        $this->table_warehouses = $prefix . 'warehouses';
        $this->product_repo     = $product_repo ?? new ProductRepository( $this->wpdb );
        $this->stock_service    = $stock_service ?? new StockService( $this->wpdb );
    }

    /**
     * Impor dari baris array atau parsing stream CSV.
     * Format header yang diharapkan:
     * sku, barcode, name, category, unit, cost_price, sell_price_retail, sell_price_wholesale, sell_price_project, min_stock, initial_stock, warehouse_code, thickness_mm (opsional)
     */
    public function import_rows( array $rows ): array {
        if ( empty( $rows ) ) {
            throw new \InvalidArgumentException( "Data impor kosong." );
        }

        $imported = 0;
        $errors   = [];

        Transaction::begin( $this->wpdb );

        try {
            foreach ( $rows as $index => $row ) {
                $line = $index + 1;
                $sku  = strtoupper( trim( $row['sku'] ?? '' ) );
                $name = trim( $row['name'] ?? '' );
                $unit_code = strtolower( trim( $row['unit'] ?? 'btg' ) );

                if ( empty( $sku ) || empty( $name ) ) {
                    $errors[] = "Baris {$line}: SKU dan nama barang wajib diisi.";
                    continue;
                }

                // Cek apakah SKU sudah ada
                if ( $this->product_repo->find_by_sku( $sku ) ) {
                    $errors[] = "Baris {$line}: SKU '{$sku}' sudah terdaftar.";
                    continue;
                }

                // Ketebalan opsional (0.17.57): dinormalisasi seperti form
                // produk ('1,5 mm' → 1.5). Non-angka/negatif = error baris
                // ini saja, baris lain tetap diimpor.
                $thickness_raw = $row['thickness_mm'] ?? null;
                $thickness = null;
                if ( $thickness_raw !== null && trim( (string) $thickness_raw ) !== '' ) {
                    $thickness = ThicknessColorService::normalize( $thickness_raw );
                    if ( $thickness === null ) {
                        $errors[] = "Baris {$line}: ketebalan '{$thickness_raw}' tidak valid (harus angka ≥ 0 mm atau kosong).";
                        continue;
                    }
                }

                // Audit B: kode gudang stok awal yang tidak dikenal
                // DITOLAK (baris dilewati), bukan diam-diam membuat
                // gudang baru dari typo. Divalidasi sebelum produk
                // dibuat agar baris gagal tidak meninggalkan master.
                $initial_stock = (float) ( $row['initial_stock'] ?? 0 );
                $warehouse_id  = null;
                if ( $initial_stock > 0 ) {
                    $warehouse_code = ! empty( $row['warehouse_code'] ) ? trim( (string) $row['warehouse_code'] ) : 'GD-UTAMA';
                    $warehouse_id = $this->find_warehouse_id( $warehouse_code );
                    if ( $warehouse_id === null ) {
                        $errors[] = "Baris {$line}: kode gudang '{$warehouse_code}' tidak dikenal — buat gudangnya dulu di master Gudang, lalu impor ulang baris ini.";
                        continue;
                    }
                }

                // Dapatkan atau buat unit
                $unit_id = $this->resolve_or_create_unit( $unit_code );

                // Dapatkan atau buat kategori
                $category_id = null;
                if ( ! empty( $row['category'] ) ) {
                    $category_id = $this->resolve_or_create_category( trim( $row['category'] ) );
                }

                $product_id = $this->product_repo->create( [
                    'sku'                  => $sku,
                    'barcode'              => ! empty( $row['barcode'] ) ? trim( $row['barcode'] ) : null,
                    'name'                 => $name,
                    'category_id'          => $category_id,
                    'base_unit_id'         => $unit_id,
                    'cost_price'           => (int) ( $row['cost_price'] ?? 0 ),
                    'sell_price_retail'    => (int) ( $row['sell_price_retail'] ?? 0 ),
                    'sell_price_wholesale' => (int) ( $row['sell_price_wholesale'] ?? 0 ),
                    'sell_price_project'   => (int) ( $row['sell_price_project'] ?? 0 ),
                    'min_stock'            => (float) ( $row['min_stock'] ?? 0 ),
                    'thickness_mm'         => $thickness,
                ] );

                // Inisialisasi stok awal jika ada
                if ( $initial_stock > 0 && $warehouse_id !== null ) {
                    $this->stock_service->add_stock(
                        $product_id,
                        $warehouse_id,
                        $initial_stock,
                        'initial',
                        'INIT-' . $sku,
                        $unit_id,
                        (int) ( $row['cost_price'] ?? 0 ),
                        "Saldo stok awal impor master data",
                        get_current_user_id()
                    );

                    // Audit B: stok awal berjurnal seimbang —
                    // Dr 1104 Persediaan / Cr 3101 Modal Owner
                    // sebesar qty × modal. Tanpa ini valuasi stok
                    // tidak pernah sama dengan GL 1104 dan HPP
                    // penjualan pertama mengkredit persediaan yang
                    // tidak pernah didebit. Modal Rp0 = tanpa jurnal.
                    $initial_value = (int) round( $initial_stock * (int) ( $row['cost_price'] ?? 0 ) );
                    if ( $initial_value > 0 ) {
                        $journal = new JournalService( $this->wpdb, new NumberingService( $this->wpdb ) );
                        $journal->assertPeriodOpen( substr( SbTime::now(), 0, 10 ) );
                        $journal->post(
                            'initial_stock_import',
                            $product_id,
                            substr( SbTime::now(), 0, 10 ),
                            [
                                [ 'account_code' => '1104', 'debit' => $initial_value, 'credit' => 0 ],
                                [ 'account_code' => '3101', 'debit' => 0, 'credit' => $initial_value ],
                            ],
                            'Saldo stok awal impor ' . $sku . ' (' . $name . ')',
                            (int) get_current_user_id()
                        );
                    }
                }

                $imported++;
            }

            if ( ! empty( $errors ) && $imported === 0 ) {
                Transaction::rollback( $this->wpdb );
                return [ 'success' => false, 'imported' => 0, 'errors' => $errors ];
            }

            Transaction::commit( $this->wpdb );

            AuditLogger::log(
                'import_csv_products',
                'inventory',
                'batch',
                null,
                [ 'imported_count' => $imported, 'errors_count' => count( $errors ) ]
            );

            return [
                'success'  => true,
                'imported' => $imported,
                'errors'   => $errors,
            ];
        } catch ( \Throwable $e ) {
            Transaction::rollback( $this->wpdb );
            throw $e;
        }
    }

    /** Kolom CSV yang dikenal (urutan contoh unduhan). */
    public const COLUMNS = [ 'sku', 'barcode', 'name', 'category', 'unit', 'cost_price', 'sell_price_retail', 'sell_price_wholesale', 'sell_price_project', 'min_stock', 'initial_stock', 'warehouse_code', 'thickness_mm' ];

    /**
     * Parsing teks CSV jadi baris assoc siap import_rows() (0.17.59,
     * dipakai UI Impor Barang). Tahan banting: BOM dibuang, delimiter
     * koma/titik-koma terdeteksi dari baris header, kutip standar CSV,
     * baris kosong dilewati, angka format Indonesia dibersihkan
     * ('32.600' → 32600, '1,5' qty → 1.5). Header wajib memuat sku +
     * name; kolom tak dikenal diabaikan dan dilaporkan di 'warnings'.
     *
     * @return array{rows: array<int,array<string,mixed>>, warnings: string[]}
     * @throws \InvalidArgumentException pesan bahasa awam bila header salah/kosong.
     */
    public static function parse_csv( string $text ): array {
        if ( str_starts_with( $text, "\xEF\xBB\xBF" ) ) {
            $text = substr( $text, 3 );
        }
        $lines = preg_split( '/\r\n|\r|\n/', $text );
        $header_line = null;
        foreach ( (array) $lines as $line ) {
            if ( trim( (string) $line ) !== '' ) {
                $header_line = (string) $line;
                break;
            }
        }
        if ( $header_line === null ) {
            throw new \InvalidArgumentException( 'File CSV kosong. Isi file dengan baris judul kolom lalu baris barang, contohnya bisa diunduh di halaman Impor Barang.' );
        }
        $delimiter = substr_count( $header_line, ';' ) > substr_count( $header_line, ',' ) ? ';' : ',';

        $stream = fopen( 'php://temp', 'r+' );
        fwrite( $stream, $text );
        rewind( $stream );

        $header = null;
        $rows = [];
        $warnings = [];
        while ( ( $cells = fgetcsv( $stream, 0, $delimiter, '"', '\\' ) ) !== false ) {
            if ( $cells === [ null ] || trim( implode( '', array_map( static fn( $c ) => (string) $c, $cells ) ) ) === '' ) {
                continue;
            }
            if ( $header === null ) {
                $header = array_map( static fn( $c ) => strtolower( trim( (string) $c ) ), $cells );
                $missing = array_diff( [ 'sku', 'name' ], $header );
                if ( $missing ) {
                    fclose( $stream );
                    throw new \InvalidArgumentException(
                        'Judul kolom CSV tidak cocok: kolom wajib ' . implode( ' dan ', $missing ) . ' tidak ditemukan. Baris pertama harus berisi judul kolom, contoh: ' . implode( ',', self::COLUMNS ) . '.'
                    );
                }
                foreach ( $header as $col ) {
                    if ( $col !== '' && ! in_array( $col, self::COLUMNS, true ) ) {
                        $warnings[] = "Kolom '{$col}' tidak dikenal dan diabaikan.";
                    }
                }
                continue;
            }
            $row = [];
            foreach ( $header as $i => $col ) {
                if ( $col === '' || ! in_array( $col, self::COLUMNS, true ) ) {
                    continue;
                }
                $row[ $col ] = trim( (string) ( $cells[ $i ] ?? '' ) );
            }
            foreach ( [ 'cost_price', 'sell_price_retail', 'sell_price_wholesale', 'sell_price_project' ] as $money ) {
                if ( isset( $row[ $money ] ) ) {
                    $row[ $money ] = (int) round( self::parse_id_number( $row[ $money ] ) );
                }
            }
            foreach ( [ 'min_stock', 'initial_stock' ] as $qty ) {
                if ( isset( $row[ $qty ] ) ) {
                    $row[ $qty ] = self::parse_id_number( $row[ $qty ] );
                }
            }
            $rows[] = $row;
        }
        fclose( $stream );

        if ( empty( $rows ) ) {
            throw new \InvalidArgumentException( 'File CSV hanya berisi judul kolom, belum ada baris barangnya.' );
        }
        return [ 'rows' => $rows, 'warnings' => $warnings ];
    }

    /** Angka Indonesia: '32.600'→32600, '1,5'→1.5, 'Rp 15.000'→15000, ''→0. */
    public static function parse_id_number( $value ): float {
        if ( is_int( $value ) || is_float( $value ) ) {
            return (float) $value;
        }
        $s = trim( str_ireplace( [ 'rp', ' ' ], '', (string) $value ) );
        if ( $s === '' || $s === '-' ) {
            return 0.0;
        }
        if ( str_contains( $s, '.' ) && str_contains( $s, ',' ) ) {
            $s = str_replace( [ '.', ',' ], [ '', '.' ], $s );
        } elseif ( str_contains( $s, ',' ) ) {
            $s = str_replace( ',', '.', $s );
        } elseif ( preg_match( '/^-?\d{1,3}(\.\d{3})+$/', $s ) ) {
            $s = str_replace( '.', '', $s );
        }
        return is_numeric( $s ) ? (float) $s : 0.0;
    }

    /**
     * Ringkasan pratinjau sebelum impor (0.17.59): total baris, total
     * qty stok awal, nilai modal (qty × harga pokok), dan baris
     * bermasalah. $sku_exists: callable(string):bool untuk cek SKU
     * yang sudah terdaftar (akan dilewati, tidak ditimpa).
     */
    public static function summarize( array $rows, callable $sku_exists ): array {
        $problems = [];
        $seen = [];
        $total_qty = 0.0;
        $total_value = 0;
        foreach ( $rows as $index => $row ) {
            $line = $index + 2; // baris 1 = header
            $sku = strtoupper( trim( (string) ( $row['sku'] ?? '' ) ) );
            $name = trim( (string) ( $row['name'] ?? '' ) );
            if ( $sku === '' || $name === '' ) {
                $problems[] = "Baris {$line}: SKU dan nama barang wajib diisi — baris ini akan dilewati.";
                continue;
            }
            if ( isset( $seen[ $sku ] ) ) {
                $problems[] = "Baris {$line}: SKU '{$sku}' dobel di dalam file (pertama di baris {$seen[$sku]}) — yang dobel akan dilewati.";
                continue;
            }
            $seen[ $sku ] = $line;
            if ( $sku_exists( $sku ) ) {
                $problems[] = "Baris {$line}: SKU '{$sku}' sudah terdaftar — dilewati, data lama tidak ditimpa.";
                continue;
            }
            $thickness = trim( (string) ( $row['thickness_mm'] ?? '' ) );
            if ( $thickness !== '' && ThicknessColorService::normalize( $thickness ) === null ) {
                $problems[] = "Baris {$line}: ketebalan '{$thickness}' tidak valid — baris ini akan dilewati.";
                continue;
            }
            $qty = (float) ( $row['initial_stock'] ?? 0 );
            $total_qty += $qty;
            $total_value += (int) round( $qty * (int) ( $row['cost_price'] ?? 0 ) );
        }
        return [
            'total_rows'  => count( $rows ),
            'ready_rows'  => count( $rows ) - count( $problems ),
            'total_qty'   => $total_qty,
            'total_value' => $total_value,
            'problems'    => $problems,
        ];
    }

    private function resolve_or_create_unit( string $code ): int {
        $id = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT id FROM `{$this->table_units}` WHERE code = %s",
            $code
        ) );

        if ( $id ) {
            return (int) $id;
        }

        $this->wpdb->insert(
            $this->table_units,
            [
                'code'       => $code,
                'name'       => ucfirst( $code ),
                'created_at' => current_time( 'mysql', true ),
            ],
            [ '%s', '%s', '%s' ]
        );

        return (int) $this->wpdb->insert_id;
    }

    private function resolve_or_create_category( string $name ): int {
        $slug = sanitize_title( $name );
        $id = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT id FROM `{$this->table_categories}` WHERE slug = %s",
            $slug
        ) );

        if ( $id ) {
            return (int) $id;
        }

        $this->wpdb->insert(
            $this->table_categories,
            [
                'name'       => $name,
                'slug'       => $slug,
                'created_at' => current_time( 'mysql', true ),
            ],
            [ '%s', '%s', '%s' ]
        );

        return (int) $this->wpdb->insert_id;
    }

    /** ID gudang by kode, atau null bila tidak dikenal (tidak membuat baru). */
    private function find_warehouse_id( string $code ): ?int {
        $id = $this->wpdb->get_var( $this->wpdb->prepare(
            "SELECT id FROM `{$this->table_warehouses}` WHERE code = %s",
            $code
        ) );

        return $id ? (int) $id : null;
    }
}

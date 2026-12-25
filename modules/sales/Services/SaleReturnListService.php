<?php
namespace SagaraBaja\Modules\Sales\Services;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SaleReturnListService — query baca khusus modul Retur.
 *
 * Sengaja terpisah dari SaleReturnService (service inti tulis/stok/
 * jurnal) agar daftar/detail retur bisa dilacak tanpa mengubah
 * aturan transaksi retur. Nama barang/satuan memakai snapshot pada
 * baris retur/pengganti bila tersedia; data lama yang belum punya
 * snapshot jatuh kembali ke master produk/satuan.
 */
class SaleReturnListService {

	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb   = $wpdb ?? $GLOBALS['wpdb'];
		$this->prefix = $this->wpdb->prefix . 'sb_';
	}

	/**
	 * Daftar retur dengan filter tanggal/status/cari dan pagination.
	 * $owner_id null = semua penjualan (kasir/Admin/Ramdan); angka =
	 * hanya penjualan milik Marketing itu.
	 *
	 * @param array{from?:string,to?:string,status?:string,search?:string,page?:int,per_page?:int} $filters
	 * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
	 */
	public function listReturns( array $filters = [], ?int $owner_id = null ): array {
		$from    = self::validDate( (string) ( $filters['from'] ?? '' ) );
		$to      = self::validDate( (string) ( $filters['to'] ?? '' ) );
		$status  = in_array( (string) ( $filters['status'] ?? '' ), [ 'selesai', 'batal' ], true )
			? (string) $filters['status'] : '';
		$search  = trim( (string) ( $filters['search'] ?? '' ) );
		$page    = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$perPage = max( 1, min( 100, (int) ( $filters['per_page'] ?? 20 ) ) );

		$sales     = self::indexById( $this->rows( 'sales' ) );
		$customers = self::indexById( $this->rows( 'customers' ) );
		$products  = self::indexById( $this->rows( 'products' ) );
		$itemsByReturn = [];
		foreach ( $this->rows( 'sale_return_items' ) as $item ) {
			$itemsByReturn[ (int) ( $item['return_id'] ?? 0 ) ][] = $item;
		}

		$rows = [];
		foreach ( $this->rows( 'sale_returns' ) as $retur ) {
			$sale = $sales[ (int) ( $retur['sale_id'] ?? 0 ) ] ?? null;
			if ( $sale === null ) {
				continue;
			}
			$saleOwner = self::saleOwnerId( $sale );
			if ( $owner_id !== null && $saleOwner !== $owner_id ) {
				continue;
			}
			$date = substr( (string) ( $retur['return_date'] ?? $retur['created_at'] ?? '' ), 0, 10 );
			if ( $from !== '' && $date < $from ) {
				continue;
			}
			if ( $to !== '' && $date > $to ) {
				continue;
			}
			if ( $status !== '' && (string) ( $retur['status'] ?? '' ) !== $status ) {
				continue;
			}
			$customer = ! empty( $sale['customer_id'] )
				? ( $customers[ (int) $sale['customer_id'] ] ?? null ) : null;
			$row = array_merge( $retur, [
				'sale_doc_number' => (string) ( $sale['doc_number'] ?? ( '#' . (int) $sale['id'] ) ),
				'sale_date'       => (string) ( $sale['sale_date'] ?? '' ),
				'customer_id'     => (int) ( $sale['customer_id'] ?? 0 ),
				'customer_name'   => self::firstText( [
					$sale['customer_name_snapshot'] ?? null,
					$sale['customer_name'] ?? null,
					$customer['name'] ?? null,
				], 'Umum' ),
				'sale_owner_id'   => $saleOwner,
				'processed_by'    => (int) ( $retur['created_by'] ?? 0 ),
			] );
			if ( $search !== '' && ! self::matchesSearch(
				$search,
				$row,
				$itemsByReturn[ (int) $retur['id'] ] ?? [],
				$products
			) ) {
				continue;
			}
			$rows[] = $row;
		}

		usort( $rows, static function ( array $a, array $b ): int {
			$byDate = strcmp(
				substr( (string) ( $b['return_date'] ?? $b['created_at'] ?? '' ), 0, 10 ),
				substr( (string) ( $a['return_date'] ?? $a['created_at'] ?? '' ), 0, 10 )
			);
			return $byDate !== 0 ? $byDate : ( (int) $b['id'] <=> (int) $a['id'] );
		} );

		$total = count( $rows );
		$pages = max( 1, (int) ceil( $total / $perPage ) );
		$page  = min( $page, $pages );
		return [
			'rows'     => array_slice( $rows, ( $page - 1 ) * $perPage, $perPage ),
			'total'    => $total,
			'page'     => $page,
			'pages'    => $pages,
			'per_page' => $perPage,
		];
	}

	/**
	 * Detail satu retur: header, barang diretur, barang pengganti,
	 * dan mutasi stok masuk/keluar yang tercatat untuk dokumen itu.
	 * Mengembalikan null bila retur tidak ada atau bukan milik
	 * Marketing pada lingkup $owner_id.
	 *
	 * @return array<string,mixed>|null
	 */
	public function detail( int $return_id, ?int $owner_id = null ): ?array {
		if ( $return_id <= 0 ) {
			return null;
		}
		$retur = $this->rowById( 'sale_returns', $return_id );
		if ( $retur === null ) {
			return null;
		}
		$sale = $this->rowById( 'sales', (int) ( $retur['sale_id'] ?? 0 ) );
		if ( $sale === null ) {
			return null;
		}
		$saleOwner = self::saleOwnerId( $sale );
		if ( $owner_id !== null && $saleOwner !== $owner_id ) {
			return null;
		}

		$products   = self::indexById( $this->rows( 'products' ) );
		$units      = self::indexById( $this->rows( 'units' ) );
		$warehouses = self::indexById( $this->rows( 'warehouses' ) );
		$customer   = ! empty( $sale['customer_id'] )
			? $this->rowById( 'customers', (int) $sale['customer_id'] ) : null;

		$items = [];
		foreach ( $this->rows( 'sale_return_items' ) as $item ) {
			if ( (int) ( $item['return_id'] ?? 0 ) !== $return_id ) {
				continue;
			}
			$items[] = self::enrichLine( $item, $products, $units );
		}
		usort( $items, static fn( array $a, array $b ): int => (int) $a['id'] <=> (int) $b['id'] );

		$replacements = [];
		foreach ( self::decodeReplacements( $retur['replacement_json'] ?? null ) as $line ) {
			$replacements[] = self::enrichLine( $line, $products, $units );
		}

		$docNumber = (string) ( $retur['doc_number'] ?? '' );
		$moves = [];
		foreach ( $this->rows( 'stock_moves' ) as $move ) {
			$refId = (string) ( $move['ref_id'] ?? '' );
			if ( $docNumber === '' || ( $refId !== $docNumber && $refId !== $docNumber . '/VOID' ) ) {
				continue;
			}
			if ( ! in_array( (string) ( $move['ref_type'] ?? '' ), [
				'sale_return', 'sale_exchange', 'sale_return_void', 'sale_exchange_void',
			], true ) ) {
				continue;
			}
			$product = $products[ (int) ( $move['product_id'] ?? 0 ) ] ?? null;
			// qty_change kartu stok selalu dalam satuan dasar produk,
			// walau unit_id mutasi adalah satuan yang dipilih kasir.
			$baseUnit = $product !== null
				? ( $units[ (int) ( $product['base_unit_id'] ?? 0 ) ] ?? null ) : null;
			$moves[] = array_merge( $move, [
				'product_name'   => self::firstText( [ $product['name'] ?? null ], 'Barang #' . (int) ( $move['product_id'] ?? 0 ) ),
				'unit_name'      => self::firstText( [ $baseUnit['name'] ?? null, $baseUnit['code'] ?? null ], 'satuan dasar' ),
				'warehouse_name' => self::firstText( [
					$warehouses[ (int) ( $move['warehouse_id'] ?? 0 ) ]['name'] ?? null,
				], 'Gudang #' . (int) ( $move['warehouse_id'] ?? 0 ) ),
				'direction'      => (float) ( $move['qty_change'] ?? 0 ) >= 0 ? 'masuk' : 'keluar',
			] );
		}
		usort( $moves, static fn( array $a, array $b ): int => (int) $a['id'] <=> (int) $b['id'] );

		$returnTotal      = (int) ( $retur['total_amount'] ?? 0 );
		$replacementTotal = array_sum( array_map(
			static fn( array $line ): int => (int) $line['line_total'],
			$replacements
		) );

		return [
			'return' => array_merge( $retur, [
				'sale_doc_number' => (string) ( $sale['doc_number'] ?? ( '#' . (int) $sale['id'] ) ),
				'sale_date'       => (string) ( $sale['sale_date'] ?? '' ),
				'customer_name'   => self::firstText( [
					$sale['customer_name_snapshot'] ?? null,
					$sale['customer_name'] ?? null,
					$customer['name'] ?? null,
				], 'Umum' ),
				'sale_owner_id'   => $saleOwner,
				'processed_by'    => (int) ( $retur['created_by'] ?? 0 ),
				'warehouse_id'    => (int) ( $sale['warehouse_id'] ?? 0 ),
			] ),
			'sale'              => $sale,
			'items'             => $items,
			'replacements'      => $replacements,
			'stock_moves'       => $moves,
			'return_total'      => $returnTotal,
			'replacement_total' => $replacementTotal,
			'total_difference'  => $replacementTotal - $returnTotal,
		];
	}

	/** Sisa qty yang masih bisa diretur per baris penjualan. @return array<int,float> */
	public function remainingQtyBySaleItem( int $sale_id, array $sale_items ): array {
		$returned = [];
		$returnIds = [];
		foreach ( $this->rows( 'sale_returns' ) as $retur ) {
			if ( (int) ( $retur['sale_id'] ?? 0 ) === $sale_id
				&& (string) ( $retur['status'] ?? '' ) === 'selesai' ) {
				$returnIds[ (int) $retur['id'] ] = true;
			}
		}
		foreach ( $this->rows( 'sale_return_items' ) as $item ) {
			if ( ! isset( $returnIds[ (int) ( $item['return_id'] ?? 0 ) ] ) ) {
				continue;
			}
			$key = (int) ( $item['sale_item_id'] ?? 0 );
			$returned[ $key ] = round( ( $returned[ $key ] ?? 0.0 ) + (float) ( $item['qty'] ?? 0 ), 4 );
		}
		$out = [];
		foreach ( $sale_items as $item ) {
			$id = (int) ( $item['id'] ?? 0 );
			$out[ $id ] = max( 0.0, round( (float) ( $item['qty'] ?? 0 ) - ( $returned[ $id ] ?? 0.0 ), 4 ) );
		}
		return $out;
	}

	/**
	 * Semua produk aktif sebagai barang pengganti (tanpa LIMIT),
	 * lengkap pilihan satuan yang punya konversi ke satuan dasar,
	 * harga per satuan terpilih, dan stok tersedia sesudah reservasi
	 * antrean kasir pada gudang penjualan asal.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function replacementOptions( int $warehouse_id ): array {
		$units       = self::indexById( $this->rows( 'units' ) );
		$conversions = $this->rows( 'unit_conversions' );
		$balances    = [];
		foreach ( $this->rows( 'stock_balances' ) as $balance ) {
			if ( (int) ( $balance['warehouse_id'] ?? 0 ) === $warehouse_id ) {
				$balances[ (int) ( $balance['product_id'] ?? 0 ) ] = (float) ( $balance['qty'] ?? 0 );
			}
		}

		$products = [];
		foreach ( $this->rows( 'products' ) as $product ) {
			if ( (int) ( $product['is_active'] ?? 1 ) === 1 ) {
				$products[ (int) $product['id'] ] = $product;
			}
		}

		$reserved = $this->reservedByProduct( $warehouse_id, $products, $conversions );

		$options = [];
		foreach ( $products as $product ) {
			$productId = (int) $product['id'];
			$baseUnitId = (int) ( $product['base_unit_id'] ?? 0 );
			$physical = (float) ( $balances[ $productId ] ?? 0.0 );
			$reservedQty = (float) ( $reserved[ $productId ] ?? 0.0 );
			$availableBase = max( 0.0, round( $physical - $reservedQty, 4 ) );
			$unitOptions = [];
			foreach ( self::unitFactors( $product, $conversions ) as $unitId => $factor ) {
				if ( $factor <= 0 ) {
					continue;
				}
				$unit = $units[ $unitId ] ?? null;
				$unitOptions[] = [
					'unit_id'        => $unitId,
					'unit_name'      => self::firstText( [ $unit['name'] ?? null, $unit['code'] ?? null ], 'Satuan #' . $unitId ),
					'factor'         => $factor,
					'price'          => (int) round( (int) ( $product['sell_price_retail'] ?? 0 ) * $factor ),
					'available_qty'  => round( $availableBase / $factor, 4 ),
					'is_base'        => $unitId === $baseUnitId,
				];
			}
			usort( $unitOptions, static function ( array $a, array $b ): int {
				if ( $a['is_base'] !== $b['is_base'] ) {
					return $a['is_base'] ? -1 : 1;
				}
				return strcmp( (string) $a['unit_name'], (string) $b['unit_name'] );
			} );
			$baseUnit = $units[ $baseUnitId ] ?? null;
			$options[] = [
				'id'                 => $productId,
				'name'               => (string) ( $product['name'] ?? ( 'Barang #' . $productId ) ),
				'sku'                => (string) ( $product['sku'] ?? '' ),
				'base_unit_id'       => $baseUnitId,
				'base_unit_name'     => self::firstText( [ $baseUnit['name'] ?? null, $baseUnit['code'] ?? null ], 'satuan dasar' ),
				'sell_price_retail'  => (int) ( $product['sell_price_retail'] ?? 0 ),
				'physical_qty'       => $physical,
				'reserved_qty'       => $reservedQty,
				'available_qty'      => $availableBase,
				'units'              => $unitOptions,
			];
		}
		usort( $options, static fn( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] ) );
		return $options;
	}

	/** @param array<int,array<string,mixed>> $products @param array<int,array<string,mixed>> $conversions @return array<int,float> */
	private function reservedByProduct( int $warehouse_id, array $products, array $conversions ): array {
		$pendingSaleIds = [];
		foreach ( $this->rows( 'sales' ) as $sale ) {
			if ( (string) ( $sale['status'] ?? '' ) === 'terbit'
				&& ! empty( $sale['stock_pending'] )
				&& (int) ( $sale['warehouse_id'] ?? 0 ) === $warehouse_id ) {
				$pendingSaleIds[ (int) $sale['id'] ] = true;
			}
		}
		$reserved = [];
		if ( $pendingSaleIds === [] ) {
			return $reserved;
		}
		foreach ( $this->rows( 'sale_items' ) as $item ) {
			if ( ! isset( $pendingSaleIds[ (int) ( $item['sale_id'] ?? 0 ) ] ) ) {
				continue;
			}
			$productId = (int) ( $item['product_id'] ?? 0 );
			$product = $products[ $productId ] ?? null;
			if ( $product === null ) {
				continue;
			}
			$factor = self::factorToBase(
				$product,
				(int) ( $item['unit_id'] ?? 0 ),
				$conversions
			);
			$reserved[ $productId ] = round(
				( $reserved[ $productId ] ?? 0.0 ) + ( (float) ( $item['qty'] ?? 0 ) * ( $factor ?? 1.0 ) ),
				4
			);
		}
		return $reserved;
	}

	/**
	 * Faktor isi tiap satuan yang bisa dipilih untuk produk ini:
	 * 1 satuan terpilih = faktor × satuan dasar. Konversi spesifik
	 * produk menang atas konversi global.
	 *
	 * @param array<string,mixed> $product
	 * @param array<int,array<string,mixed>> $conversions
	 * @return array<int,float>
	 */
	private static function unitFactors( array $product, array $conversions ): array {
		$baseUnitId = (int) ( $product['base_unit_id'] ?? 0 );
		$factors = $baseUnitId > 0 ? [ $baseUnitId => 1.0 ] : [];
		// Global dulu, spesifik produk menimpa sesudahnya.
		foreach ( [ false, true ] as $specificOnly ) {
			foreach ( $conversions as $conversion ) {
				$conversionProduct = ! empty( $conversion['product_id'] )
					? (int) $conversion['product_id'] : 0;
				if ( $specificOnly !== ( $conversionProduct === (int) $product['id'] ) ) {
					continue;
				}
				if ( ! $specificOnly && $conversionProduct !== 0 ) {
					continue;
				}
				$from = (int) ( $conversion['from_unit_id'] ?? 0 );
				$to = (int) ( $conversion['to_unit_id'] ?? 0 );
				$multiplier = (float) ( $conversion['multiplier'] ?? 0 );
				if ( $multiplier <= 0 || $from <= 0 || $to <= 0 ) {
					continue;
				}
				if ( $to === $baseUnitId && $from !== $baseUnitId ) {
					$factors[ $from ] = $multiplier;
				} elseif ( $from === $baseUnitId && $to !== $baseUnitId ) {
					$factors[ $to ] = 1.0 / $multiplier;
				}
			}
		}
		return $factors;
	}

	/** @param array<string,mixed> $product @param array<int,array<string,mixed>> $conversions */
	private static function factorToBase( array $product, int $unit_id, array $conversions ): ?float {
		if ( $unit_id <= 0 || $unit_id === (int) ( $product['base_unit_id'] ?? 0 ) ) {
			return 1.0;
		}
		$factors = self::unitFactors( $product, $conversions );
		return $factors[ $unit_id ] ?? null;
	}

	/**
	 * @param array<string,mixed> $line
	 * @param array<int,array<string,mixed>> $products
	 * @param array<int,array<string,mixed>> $units
	 * @return array<string,mixed>
	 */
	private static function enrichLine( array $line, array $products, array $units ): array {
		$productId = (int) ( $line['product_id'] ?? 0 );
		$unitId = (int) ( $line['unit_id'] ?? 0 );
		$product = $products[ $productId ] ?? null;
		$unit = $units[ $unitId ] ?? null;
		$qty = (float) ( $line['qty'] ?? 0 );
		$unitPrice = (int) ( $line['unit_price'] ?? 0 );
		$lineTotal = isset( $line['line_total'] )
			? (int) $line['line_total'] : (int) round( $qty * $unitPrice );
		return array_merge( $line, [
			'product_id'   => $productId,
			'unit_id'      => $unitId,
			'qty'          => $qty,
			'unit_price'   => $unitPrice,
			'line_total'   => $lineTotal,
			'product_name' => self::firstText( [
				$line['product_name_snapshot'] ?? null,
				$line['snapshot_product_name'] ?? null,
				$line['product_name'] ?? null,
				$product['name'] ?? null,
			], 'Barang #' . $productId ),
			'unit_name'    => self::firstText( [
				$line['unit_name_snapshot'] ?? null,
				$line['snapshot_unit_name'] ?? null,
				$line['unit_name'] ?? null,
				$unit['name'] ?? null,
				$unit['code'] ?? null,
			], 'satuan' ),
		] );
	}

	/** @return array<int,array<string,mixed>> */
	private static function decodeReplacements( mixed $json ): array {
		if ( is_array( $json ) ) {
			return array_values( array_filter( $json, 'is_array' ) );
		}
		$decoded = json_decode( (string) ( $json ?? '' ), true );
		return is_array( $decoded )
			? array_values( array_filter( $decoded, 'is_array' ) ) : [];
	}

	/**
	 * @param array<string,mixed> $row
	 * @param array<int,array<string,mixed>> $items
	 * @param array<int,array<string,mixed>> $products
	 */
	private static function matchesSearch( string $search, array $row, array $items, array $products ): bool {
		$haystacks = [
			(string) ( $row['doc_number'] ?? '' ),
			(string) ( $row['sale_doc_number'] ?? '' ),
			(string) ( $row['customer_name'] ?? '' ),
			(string) ( $row['reason'] ?? '' ),
		];
		foreach ( $items as $item ) {
			$product = $products[ (int) ( $item['product_id'] ?? 0 ) ] ?? null;
			$haystacks[] = self::firstText( [
				$item['product_name_snapshot'] ?? null,
				$item['snapshot_product_name'] ?? null,
				$item['product_name'] ?? null,
				$product['name'] ?? null,
				$product['sku'] ?? null,
			], '' );
		}
		foreach ( self::decodeReplacements( $row['replacement_json'] ?? null ) as $line ) {
			$product = $products[ (int) ( $line['product_id'] ?? 0 ) ] ?? null;
			$haystacks[] = self::firstText( [
				$line['product_name_snapshot'] ?? null,
				$line['snapshot_product_name'] ?? null,
				$line['product_name'] ?? null,
				$product['name'] ?? null,
				$product['sku'] ?? null,
			], '' );
		}
		foreach ( $haystacks as $haystack ) {
			if ( $haystack !== '' && stripos( $haystack, $search ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<int,array<string,mixed>> */
	private function rows( string $table ): array {
		return array_values( array_filter(
			(array) $this->wpdb->get_results(
				"SELECT * FROM {$this->prefix}{$table} ORDER BY id ASC",
				ARRAY_A
			),
			'is_array'
		) );
	}

	/** @return array<string,mixed>|null */
	private function rowById( string $table, int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->prefix}{$table} WHERE id = %d", $id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/** @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>> */
	private static function indexById( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$out[ (int) ( $row['id'] ?? 0 ) ] = $row;
		}
		return $out;
	}

	/** @param array<string,mixed> $sale */
	private static function saleOwnerId( array $sale ): int {
		$created = (int) ( $sale['created_by'] ?? 0 );
		return $created > 0 ? $created : (int) ( $sale['cashier_user_id'] ?? 0 );
	}

	private static function validDate( string $date ): string {
		$date = substr( trim( $date ), 0, 10 );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '';
	}

	/** @param array<int,mixed> $values */
	private static function firstText( array $values, string $fallback ): string {
		foreach ( $values as $value ) {
			$text = trim( (string) ( $value ?? '' ) );
			if ( $text !== '' ) {
				return $text;
			}
		}
		return $fallback;
	}
}

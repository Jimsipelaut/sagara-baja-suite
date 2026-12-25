<?php
namespace SagaraBaja\Modules\Sales\Services;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ReturnDocumentItems — pembaca dokumen retur untuk cetakan/laporan.
 *
 * Kelompok B audit retur (T4–T7, S9, S10): replacement_json adalah
 * satu-satunya catatan barang pengganti retur tukar. Formatnya
 * berubah antar versi dan snapshot nama/satuan/grade mungkin ada
 * (snapshot menang — dokumen lama tidak berubah nama hanya karena
 * master diganti) atau tidak ada sama sekali (data lama: hanya
 * product_id/qty/unit_id/unit_price/line_total), sehingga pembaca
 * di sini toleran:
 * - JSON daftar baris, objek tunggal, atau terbungkus
 *   {replacements:[...]} / {items:[...]};
 * - kunci alias lama (id/quantity/jumlah/price/harga/total/nilai/
 *   name/nama/satuan/grade_mm, dst);
 * - line_total hilang → qty × unit_price; unit_price hilang →
 *   line_total / qty;
 * - nama/satuan/sku/grade/modal hilang → fallback master barang
 *   dan master satuan (enrichReplacements).
 *
 * Kelas ini hanya MEMBACA: tidak mengubah stok, jurnal, atau
 * dokumen penjualan. Penyesuaian qty bersih cetakan nota/invoice
 * (T6) juga dihitung di sini dari retur 'selesai' saja — retur
 * batal tidak mengurangi apa pun.
 */
class ReturnDocumentItems {

	/**
	 * Normalisasi replacement_json (string JSON, array baris, atau
	 * objek tunggal) menjadi daftar baris pengganti yang seragam.
	 *
	 * @param mixed $raw replacement_json mentah.
	 * @return array<int,array{product_id:int,qty:float,unit_id:int,unit_price:int,line_total:int,product_name:?string,unit_name:?string,product_sku:?string,product_thickness_mm:?float,base_unit_id:int,cost_price:?float}>
	 */
	public static function parseReplacements( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = trim( $raw );
			if ( $raw === '' ) {
				return [];
			}
			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				return [];
			}
			$raw = $decoded;
		}
		if ( ! is_array( $raw ) || $raw === [] ) {
			return [];
		}
		// Bungkus {replacements:[...]} / {items:[...]}.
		foreach ( [ 'replacements', 'items', 'pengganti' ] as $wrap ) {
			if ( isset( $raw[ $wrap ] ) && is_array( $raw[ $wrap ] ) ) {
				$raw = $raw[ $wrap ];
				break;
			}
		}
		// Objek tunggal (bukan daftar): kunci produk langsung di atas.
		if ( self::firstValue( $raw, [ 'product_id', 'id', 'product' ] ) !== null
			&& self::firstValue( $raw, [ 'qty', 'quantity', 'jumlah' ] ) !== null ) {
			$raw = [ $raw ];
		}
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$product_id = (int) ( self::firstValue( $row, [ 'product_id', 'id', 'product' ] ) ?? 0 );
			$qty        = (float) ( self::firstValue( $row, [ 'qty', 'quantity', 'jumlah' ] ) ?? 0 );
			if ( $product_id <= 0 || $qty <= 0 ) {
				continue;
			}
			$unit_price = self::firstValue( $row, [ 'unit_price', 'price', 'harga', 'harga_satuan' ] );
			$line_total = self::firstValue( $row, [ 'line_total', 'total', 'amount', 'nilai', 'subtotal' ] );
			$unit_price = $unit_price === null ? null : (int) round( (float) $unit_price );
			$line_total = $line_total === null ? null : (int) round( (float) $line_total );
			if ( $line_total === null && $unit_price !== null ) {
				$line_total = (int) round( $qty * $unit_price );
			}
			if ( $unit_price === null && $line_total !== null && $qty > 0 ) {
				$unit_price = (int) round( $line_total / $qty );
			}
			$thickness = self::firstValue( $row, [ 'product_thickness_mm', 'thickness_mm', 'grade_mm', 'grade' ] );
			$cost      = self::firstValue( $row, [ 'cost_price', 'unit_cost', 'modal' ] );
			$name      = self::firstValue( $row, [ 'product_name', 'name', 'nama' ] );
			$unit_name = self::firstValue( $row, [ 'unit_name', 'satuan' ] );
			$sku       = self::firstValue( $row, [ 'product_sku', 'sku' ] );
			$out[] = [
				'product_id'           => $product_id,
				'qty'                  => round( $qty, 4 ),
				'unit_id'              => (int) ( self::firstValue( $row, [ 'unit_id', 'satuan_id', 'unit' ] ) ?? 0 ),
				'unit_price'           => $unit_price ?? 0,
				'line_total'           => $line_total ?? 0,
				'product_name'         => $name !== null && trim( (string) $name ) !== '' ? trim( (string) $name ) : null,
				'unit_name'            => $unit_name !== null && trim( (string) $unit_name ) !== '' ? trim( (string) $unit_name ) : null,
				'product_sku'          => $sku !== null && trim( (string) $sku ) !== '' ? trim( (string) $sku ) : null,
				'product_thickness_mm' => $thickness === null || $thickness === '' ? null : (float) $thickness,
				'base_unit_id'         => (int) ( self::firstValue( $row, [ 'base_unit_id' ] ) ?? 0 ),
				'cost_price'           => $cost === null ? null : (float) $cost,
			];
		}
		return $out;
	}

	/**
	 * Lengkapi baris pengganti dari master barang/satuan untuk
	 * field yang tidak ada di snapshot. Snapshot yang sudah ada
	 * TIDAK ditimpa master (nama/grade dokumen lama tetap).
	 * Harga satuan/nilai yang masih 0 diisi dari harga retail
	 * master (data sangat lama tanpa harga) — hanya untuk
	 * tampilan; nilai tukar resmi tetap total_amount retur.
	 */
	public static function enrichReplacements( array $replacements, ?\wpdb $wpdb ): array {
		if ( $wpdb === null ) {
			return $replacements;
		}
		foreach ( $replacements as &$repl ) {
			$product = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_products WHERE id = %d", (int) $repl['product_id'] ),
				ARRAY_A
			);
			if ( $product ) {
				if ( empty( $repl['product_name'] ) ) {
					$repl['product_name'] = (string) ( $product['name'] ?? '' ) ?: null;
				}
				if ( empty( $repl['product_sku'] ) ) {
					$repl['product_sku'] = (string) ( $product['sku'] ?? '' ) ?: null;
				}
				if ( ( $repl['product_thickness_mm'] ?? null ) === null
					&& isset( $product['thickness_mm'] ) && $product['thickness_mm'] !== null && $product['thickness_mm'] !== '' ) {
					$repl['product_thickness_mm'] = (float) $product['thickness_mm'];
				}
				if ( empty( $repl['base_unit_id'] ) ) {
					$repl['base_unit_id'] = (int) ( $product['base_unit_id'] ?? 0 );
				}
				if ( empty( $repl['unit_id'] ) ) {
					$repl['unit_id'] = (int) ( $product['base_unit_id'] ?? 0 );
				}
				if ( ( $repl['cost_price'] ?? null ) === null ) {
					$repl['cost_price'] = ! empty( $product['cost_price'] )
						? (float) $product['cost_price']
						: (float) ( $product['avg_cost'] ?? $product['last_purchase_cost'] ?? 0 );
				}
				if ( empty( $repl['unit_price'] ) && ! empty( $product['sell_price_retail'] ) ) {
					$repl['unit_price'] = (int) $product['sell_price_retail'];
					if ( empty( $repl['line_total'] ) ) {
						$repl['line_total'] = (int) round( (float) $repl['qty'] * $repl['unit_price'] );
					}
				}
			}
			if ( empty( $repl['unit_name'] ) && ! empty( $repl['unit_id'] ) ) {
				$unit = $wpdb->get_row(
					$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_units WHERE id = %d", (int) $repl['unit_id'] ),
					ARRAY_A
				);
				if ( $unit ) {
					$repl['unit_name'] = (string) ( $unit['name'] ?? '' ) ?: null;
				}
			}
		}
		unset( $repl );
		return $replacements;
	}

	/** Baris pengganti satu retur, sudah dilengkapi master. */
	public static function replacementsForReturn( array $retur, ?\wpdb $wpdb ): array {
		if ( isset( $retur['replacements'] ) && is_array( $retur['replacements'] ) ) {
			return self::enrichReplacements( self::parseReplacements( $retur['replacements'] ), $wpdb );
		}
		return self::enrichReplacements( self::parseReplacements( $retur['replacement_json'] ?? null ), $wpdb );
	}

	/**
	 * Semua retur satu penjualan lengkap dengan baris retur dan
	 * baris pengganti ter-enrich. Bentuk tiap elemen: baris
	 * sb_sale_returns + 'items' + 'replacements'.
	 */
	public static function returnsForSale( \wpdb $wpdb, int $sale_id, bool $only_completed = true ): array {
		$returns = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sb_sale_returns WHERE sale_id = %d ORDER BY id DESC", $sale_id ),
			ARRAY_A
		);
		$out = [];
		foreach ( $returns as $retur ) {
			if ( $only_completed && ( $retur['status'] ?? '' ) !== 'selesai' ) {
				continue;
			}
			$retur['items'] = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.*, p.name AS product_name, p.sku AS product_sku, p.thickness_mm AS product_thickness_mm, u.name AS unit_name
					 FROM {$wpdb->prefix}sb_sale_return_items i
					 LEFT JOIN {$wpdb->prefix}sb_products p ON p.id = i.product_id
					 LEFT JOIN {$wpdb->prefix}sb_units u ON u.id = i.unit_id
					 WHERE i.return_id = %d",
					(int) $retur['id']
				),
				ARRAY_A
			);
			$retur['replacements'] = self::replacementsForReturn( $retur, $wpdb );
			$out[] = $retur;
		}
		// Kronologis untuk penanda/alokasi yang deterministik.
		usort( $out, static fn( $a, $b ) => (int) $a['id'] <=> (int) $b['id'] );
		return $out;
	}

	public static function isExchange( array $retur ): bool {
		return ( $retur['return_type'] ?? 'refund' ) === 'tukar';
	}

	/**
	 * Label penyelesaian retur yang benar (T4): retur tukar bukan
	 * "Kurangi piutang" dan bukan Rp0 — uang tidak kembali,
	 * diganti barang senilai total retur. Refund campuran
	 * (piutang + uang) menyebut keduanya.
	 */
	public static function settlementLabel( array $retur ): string {
		$total = (int) ( $retur['total_amount'] ?? 0 );
		if ( self::isExchange( $retur ) ) {
			return 'Tukar barang (uang tidak kembali) senilai ' . \SagaraBaja\Core\Helpers\MoneyFormat::rupiah( $total );
		}
		$receivable = (int) ( $retur['refund_receivable_amount'] ?? 0 );
		$cash       = (int) ( $retur['refund_cash_amount'] ?? 0 );
		$method     = ( $retur['refund_method'] ?? 'tunai' ) === 'transfer' ? 'transfer' : 'tunai';
		$parts = [];
		if ( $receivable > 0 ) {
			$parts[] = 'Kurangi piutang ' . \SagaraBaja\Core\Helpers\MoneyFormat::rupiah( $receivable );
		}
		if ( $cash > 0 ) {
			$parts[] = 'Refund ' . ucfirst( $method ) . ' ' . \SagaraBaja\Core\Helpers\MoneyFormat::rupiah( $cash );
		}
		if ( $parts === [] ) {
			return 'Tidak ada pengembalian uang (nilai retur Rp 0)';
		}
		return implode( ' + ', $parts );
	}

	/**
	 * Qty bersih nota/invoice cetak ulang (T6).
	 *
	 * Baris asal dikurangi qty retur 'selesai' (refund maupun
	 * tukar) beserta nilai proporsionalnya, diberi penanda
	 * 'return_marker'; barang pengganti retur tukar ditambah
	 * sebagai baris sendiri berpenanda pengganti. Header
	 * disesuaikan supaya baris konsisten dengan ringkasan:
	 * - refund: header penjualan SUDAH dikurangi service retur,
	 *   jadi subtotal/diskon header tidak diubah lagi;
	 * - tukar: header belum berubah. Nilai pengganti = nilai
	 *   bersih retur (sesudah jatah diskon header), sedangkan
	 *   baris asal berkurang sebesar nilai kotornya — selisih
	 *   jatah diskon header bagian yang ditukar dikurangkan dari
	 *   discount_amount cetakan, dan subtotal cetakan = jumlah
	 *   line_total baris bersih. Grand total tidak berubah.
	 *
	 * @param array $sale    Baris sb_sales.
	 * @param array $items   Baris sb_sale_items (+ nama/satuan).
	 * @param array $returns Hasil returnsForSale() (selesai saja).
	 * @return array{0:array,1:array} [sale cetakan, items cetakan]
	 */
	public static function netInvoice( array $sale, array $items, array $returns ): array {
		$completed = array_values( array_filter(
			$returns,
			static fn( $r ) => ( $r['status'] ?? 'selesai' ) === 'selesai'
		) );
		if ( $completed === [] ) {
			return [ $sale, $items ];
		}
		$by_id = [];
		foreach ( $items as $idx => $item ) {
			$by_id[ (int) ( $item['id'] ?? 0 ) ] = $idx;
			$items[ $idx ]['qty']             = (float) ( $item['qty'] ?? 0 );
			$items[ $idx ]['line_total']      = (int) ( $item['line_total'] ?? 0 );
			$items[ $idx ]['discount_amount'] = (int) ( $item['discount_amount'] ?? 0 );
		}
		$exchange_share_total = 0;
		$replacement_rows = [];
		foreach ( $completed as $retur ) {
			$doc = (string) ( $retur['doc_number'] ?? ( '#' . (int) ( $retur['id'] ?? 0 ) ) );
			foreach ( (array) ( $retur['items'] ?? [] ) as $line ) {
				$sale_item_id = (int) ( $line['sale_item_id'] ?? 0 );
				if ( ! isset( $by_id[ $sale_item_id ] ) ) {
					continue;
				}
				$idx    = $by_id[ $sale_item_id ];
				$origin = $items[ $idx ];
				// Nilai kotor bagian diretur: proporsi line_total
				// asal (sama seperti hitungan service retur),
				// dihitung dari qty asal sebelum pengurangan
				// cetakan ini — simpan qty/nilai asal di kunci _.
				$sold_qty = (float) ( $origin['_sold_qty'] ?? $origin['qty'] );
				$sold_total = (int) ( $origin['_sold_line_total'] ?? $origin['line_total'] );
				$sold_disc = (int) ( $origin['_sold_discount'] ?? $origin['discount_amount'] );
				$items[ $idx ]['_sold_qty']        = $sold_qty;
				$items[ $idx ]['_sold_line_total'] = $sold_total;
				$items[ $idx ]['_sold_discount']   = $sold_disc;
				$ret_qty = min( (float) ( $line['qty'] ?? 0 ), max( 0.0, (float) $items[ $idx ]['qty'] ) );
				if ( $ret_qty <= 0 ) {
					continue;
				}
				$gross = $sold_qty > 0 ? (int) round( $sold_total * $ret_qty / $sold_qty ) : 0;
				$disc  = $sold_qty > 0 ? (int) round( $sold_disc * $ret_qty / $sold_qty ) : 0;
				$items[ $idx ]['qty']             = round( (float) $items[ $idx ]['qty'] - $ret_qty, 4 );
				$items[ $idx ]['line_total']      = max( 0, (int) $items[ $idx ]['line_total'] - $gross );
				$items[ $idx ]['discount_amount'] = max( 0, (int) $items[ $idx ]['discount_amount'] - $disc );
				if ( self::isExchange( $retur ) ) {
					// Jatah diskon header bagian ditukar = nilai
					// kotor − nilai bersih retur baris ini.
					$exchange_share_total += max( 0, $gross - (int) ( $line['line_total'] ?? 0 ) );
				}
				$unit = trim( (string) ( $origin['unit_name'] ?? '' ) );
				$marker = 'diretur ' . \SagaraBaja\Core\Helpers\MoneyFormat::qty( $ret_qty )
					. ( $unit !== '' ? ' ' . $unit : '' )
					. ( self::isExchange( $retur ) ? ' (tukar barang)' : '' )
					. ' — ' . $doc . '; qty bersih';
				$items[ $idx ]['return_marker'] = isset( $items[ $idx ]['return_marker'] )
					? $items[ $idx ]['return_marker'] . '; ' . $marker
					: $marker;
			}
			if ( self::isExchange( $retur ) ) {
				foreach ( self::parseReplacements( $retur['replacements'] ?? $retur['replacement_json'] ?? null ) as $repl ) {
					$replacement_rows[] = [
						'id'                   => 0,
						'product_id'           => $repl['product_id'],
						'product_name'         => $repl['product_name'],
						'product_sku'          => $repl['product_sku'],
						'product_thickness_mm' => $repl['product_thickness_mm'],
						'unit_id'              => $repl['unit_id'],
						'unit_name'            => $repl['unit_name'],
						'qty'                  => $repl['qty'],
						'unit_price'           => $repl['unit_price'],
						'discount_amount'      => 0,
						'line_total'           => $repl['line_total'],
						'return_marker'        => 'barang pengganti retur tukar — ' . $doc,
					];
				}
			}
		}
		foreach ( $items as &$item ) {
			unset( $item['_sold_qty'], $item['_sold_line_total'], $item['_sold_discount'] );
		}
		unset( $item );
		$items = array_merge( array_values( $items ), $replacement_rows );
		// Subtotal cetakan selalu = jumlah line_total baris bersih
		// (konsisten baris ↔ ringkasan, T6).
		$net_subtotal = 0;
		foreach ( $items as $item ) {
			$net_subtotal += (int) $item['line_total'];
		}
		$sale['subtotal'] = $net_subtotal;
		if ( $exchange_share_total > 0 ) {
			$doc_disc = (int) ( $sale['discount_amount'] ?? 0 );
			$cut = min( $exchange_share_total, $doc_disc );
			$sale['discount_amount'] = $doc_disc - $cut;
			// Komponen Mitra tidak boleh melebihi diskon cetakan.
			if ( isset( $sale['special_discount_amount'] ) ) {
				$special = (int) $sale['special_discount_amount'];
				$special_cut = $doc_disc > 0 ? (int) round( $cut * $special / $doc_disc ) : 0;
				$sale['special_discount_amount'] = max( 0, min( $special - $special_cut, (int) $sale['discount_amount'] ) );
			}
		}
		return [ $sale, $items ];
	}

	/** @param array<string,mixed> $row @param string[] $keys */
	private static function firstValue( array $row, array $keys ) {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $row ) && $row[ $key ] !== null && $row[ $key ] !== '' ) {
				return $row[ $key ];
			}
		}
		return null;
	}
}

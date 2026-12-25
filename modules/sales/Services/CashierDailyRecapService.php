<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;
use SagaraBaja\Modules\Inventory\Services\UnitConversionService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * CashierDailyRecapService — rekap harian meja kasir (0.17.89).
 *
 * Keputusan user 25 Des 2026: kasir melihat laba rugi sebagai
 * REKAP HARIAN saja (bukan real-time), TOTAL saja (tanpa harga
 * modal per barang), dipisah per cara bayar; kasbon tampil terpisah,
 * penyesuaian laba retur diakui pada tanggal retur.
 *
 * Definisi angka (satu tanggal, default hari ini):
 * - Uang masuk: baris pembayaran uang nyata (tunai/transfer/QRIS)
 *   bertanggal pembayaran hari itu, per cara bayar.
 * - Penjualan lunas hari itu: penjualan yang PELUNASANNYA terjadi
 *   hari itu (uang nyata kumulatif mencapai grand_total ASAL pada
 *   tanggal itu — grand asal direkonstruksi dari grand kini +
 *   retur refund selesai, karena refund sesudah lunas mengurangi
 *   grand dokumen) — bukan penjualan yang terbit hari itu.
 *   Revenue = grand_total asal penjualan-penjualan itu.
 * - HPP: Σ qty baris (dikonversi ke satuan dasar) × harga pokok
 *   produk saat ini (unitCostForCogs, sama seperti jurnal HPP)
 *   atas penjualan lunas hari itu.
 * - Retur diakui pada TANGGAL RETUR (S10, sama seperti jurnal):
 *   refund mengurangi revenue sebesar nilai retur dan HPP
 *   sebesar HPP barang baik yang kembali; retur tukar revenue
 *   bersih nol (nilai retur = nilai pengganti) dan HPP berubah
 *   sebesar HPP pengganti − HPP barang baik yang kembali (T7,
 *   qty keduanya dikonversi ke satuan dasar). Laba kotor =
 *   revenue − HPP sesudah penyesuaian retur hari itu.
 * - Kasbon tercatat hari itu dihitung terpisah (janji bayar,
 *   bukan uang). returns_count hanya retur TUKAR berstatus
 *   'selesai' bertanggal retur hari itu (label UI-nya memang
 *   "retur tukar barang hari ini").
 *
 * @return array{
 *     date:string, received_by_method:array<string,int>, total_received:int,
 *     lunas_count:int, revenue:int, cogs:int, gross_profit:int,
 *     kasbon_recorded:int, kasbon_count:int, returns_count:int,
 *     return_revenue_adjustment:int, return_cogs_adjustment:int,
 *     return_profit_adjustment:int
 * }
 */
class CashierDailyRecapService {

	private \wpdb $wpdb;
	private SaleService $sales;

	public function __construct( \wpdb $wpdb, ?SaleService $sales = null ) {
		$this->wpdb  = $wpdb;
		$this->sales = $sales ?? new SaleService(
			$wpdb,
			new \SagaraBaja\Core\Document\NumberingService( $wpdb ),
			new \SagaraBaja\Modules\Inventory\Services\StockService( $wpdb )
		);
	}

	public function dailyRecap( string $date ): array {
		$date = substr( $date, 0, 10 );
		$sales = (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->wpdb->prefix}sb_sales ORDER BY created_at DESC LIMIT %d",
				500
			),
			ARRAY_A
		);

		$received = [ 'tunai' => 0, 'transfer' => 0, 'qris' => 0 ];
		$kasbon_recorded = 0;
		$kasbon_count = 0;
		$revenue = 0;
		$cogs = 0;
		$lunas_count = 0;
		$products = new ProductRepository( $this->wpdb );

		$returns_by_sale = [];
		foreach ( $sales as $sale ) {
			$sale_id = (int) $sale['id'];
			$sale_returns = ReturnDocumentItems::returnsForSale( $this->wpdb, $sale_id );
			$returns_by_sale[ $sale_id ] = $sale_returns;
			// Grand asal sebelum refund selesai mengurangi dokumen
			// (S10): pelunasan/revenue diakui sebesar grand asal,
			// refundnya diakui terpisah pada tanggal retur.
			$refund_total = 0;
			foreach ( $sale_returns as $ret ) {
				if ( ! ReturnDocumentItems::isExchange( $ret ) ) {
					$refund_total += (int) ( $ret['total_amount'] ?? 0 );
				}
			}
			$original_grand = (int) $sale['grand_total'] + $refund_total;
			$payments = $this->sales->getPayments( $sale_id );
			$real_before = 0;
			$real_upto = 0;
			$completed_today = false;
			foreach ( $payments as $p ) {
				$day = substr( (string) ( $p['payment_date'] ?? '' ), 0, 10 );
				$method = (string) ( $p['method'] ?? '' );
				$amount = (int) ( $p['amount'] ?? 0 );
				if ( $method === 'kasbon' ) {
					if ( $day === $date ) {
						$kasbon_recorded += $amount;
						$kasbon_count++;
					}
					continue;
				}
				if ( $day < $date ) {
					$real_before += $amount;
				}
				if ( $day <= $date ) {
					$real_upto += $amount;
				}
				if ( $day === $date ) {
					$received[ $method ] = ( $received[ $method ] ?? 0 ) + $amount;
				}
			}
			// Pelunasan terjadi hari ini bila uang nyata kumulatif
			// s.d. kemarin belum menutup total, s.d. hari ini sudah.
			if ( $original_grand > 0
				&& $real_before < $original_grand
				&& $real_upto >= $original_grand
			) {
				$completed_today = true;
			}
			if ( $completed_today ) {
				$lunas_count++;
				$revenue += $original_grand;
				foreach ( $this->sales->getItems( $sale_id ) as $item ) {
					$cogs += $this->cogsFor( $products, (int) $item['product_id'], (float) ( $item['qty'] ?? 0 ), (int) ( $item['unit_id'] ?? 0 ) );
				}
			}
		}

		// Penyesuaian retur tanggal retur (T7/S10) + hitungan label
		// retur tukar selesai. Hanya penjualan yang revenue-nya
		// sudah diakui (lunas/diretur) yang disesuaikan.
		$returns_count = 0;
		$return_revenue_adj = 0;
		$return_cogs_adj = 0;
		foreach ( $sales as $sale ) {
			if ( ! in_array( $sale['status'] ?? '', [ 'lunas', 'diretur' ], true ) ) {
				continue;
			}
			foreach ( $returns_by_sale[ (int) $sale['id'] ] ?? [] as $ret ) {
				if ( substr( (string) ( $ret['return_date'] ?? '' ), 0, 10 ) !== $date ) {
					continue;
				}
				$cogs_returned = 0;
				foreach ( (array) ( $ret['items'] ?? [] ) as $line ) {
					if ( ( $line['condition'] ?? 'baik' ) !== 'baik' ) {
						continue;
					}
					$cogs_returned += $this->cogsFor( $products, (int) $line['product_id'], (float) $line['qty'], (int) $line['unit_id'] );
				}
				if ( ReturnDocumentItems::isExchange( $ret ) ) {
					$returns_count++;
					$cogs_replacement = 0;
					foreach ( (array) ( $ret['replacements'] ?? [] ) as $repl ) {
						$cogs_replacement += $this->cogsFor( $products, (int) $repl['product_id'], (float) $repl['qty'], (int) $repl['unit_id'], $repl );
					}
					// Revenue tukar bersih nol; HPP = pengganti − kembali.
					$return_cogs_adj += $cogs_replacement - $cogs_returned;
				} else {
					$return_revenue_adj -= (int) ( $ret['total_amount'] ?? 0 );
					$return_cogs_adj -= $cogs_returned;
				}
			}
		}
		$revenue += $return_revenue_adj;
		$cogs += $return_cogs_adj;

		return [
			'date'               => $date,
			'received_by_method' => $received,
			'total_received'     => array_sum( $received ),
			'lunas_count'        => $lunas_count,
			'revenue'            => $revenue,
			'cogs'               => $cogs,
			'gross_profit'       => $revenue - $cogs,
			'kasbon_recorded'    => $kasbon_recorded,
			'kasbon_count'       => $kasbon_count,
			'returns_count'      => $returns_count,
			'return_revenue_adjustment' => $return_revenue_adj,
			'return_cogs_adjustment'    => $return_cogs_adj,
			'return_profit_adjustment'  => $return_revenue_adj - $return_cogs_adj,
		];
	}

	/**
	 * HPP satu baris: qty dikonversi ke satuan dasar produk dulu
	 * (1 ikat 25 batang = 25 × modal batang, T7), modal dari
	 * unitCostForCogs; produk terhapus memakai snapshot modal
	 * pengganti bila ada. Konversi tidak terdaftar → qty apa
	 * adanya (sama seperti laba per barang).
	 */
	private function cogsFor( ProductRepository $products, int $product_id, float $qty, int $unit_id, ?array $snapshot = null ): int {
		if ( $qty <= 0 || $product_id <= 0 ) {
			return 0;
		}
		$product = $products->find_by_id( $product_id );
		$base_id = (int) ( $snapshot['base_unit_id'] ?? 0 ) ?: (int) ( $product['base_unit_id'] ?? 0 );
		$base_qty = $qty;
		if ( $unit_id > 0 && $base_id > 0 && $unit_id !== $base_id ) {
			try {
				$base_qty = ( new UnitConversionService( $this->wpdb ) )->convert( $qty, $unit_id, $base_id, $product_id );
			} catch ( \InvalidArgumentException $e ) {
				$base_qty = $qty;
			}
		}
		$cost = $product !== null
			? $products->unitCostForCogs( $product_id )
			: (float) ( $snapshot['cost_price'] ?? 0 );
		return (int) round( $base_qty * $cost );
	}
}

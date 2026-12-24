<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Modules\Inventory\Repositories\ProductRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * CashierDailyRecapService — rekap harian meja kasir (0.17.89).
 *
 * Keputusan user 25 Des 2026: kasir melihat laba rugi sebagai
 * REKAP HARIAN saja (bukan real-time), TOTAL saja (tanpa harga
 * modal per barang), dipisah per cara bayar; kasbon dan retur
 * tampil terpisah, tidak nyampur ke laba.
 *
 * Definisi angka (satu tanggal, default hari ini):
 * - Uang masuk: baris pembayaran uang nyata (tunai/transfer/QRIS)
 *   bertanggal pembayaran hari itu, per cara bayar.
 * - Penjualan lunas hari itu: penjualan yang PELUNASANNYA terjadi
 *   hari itu (uang nyata kumulatif mencapai grand_total pada
 *   tanggal itu) — bukan penjualan yang terbit hari itu. Revenue =
 *   grand_total penjualan-penjualan itu.
 * - HPP: Σ qty baris × harga pokok rata-rata produk saat ini
 *   (unitCostForCogs, sama seperti jurnal HPP) atas penjualan
 *   lunas hari itu. Laba kotor = revenue − HPP.
 * - Kasbon tercatat hari itu dan retur tukar hari itu hanya
 *   dihitung terpisah (janji bayar / tukar barang, bukan uang).
 *
 * @return array{
 *     date:string, received_by_method:array<string,int>, total_received:int,
 *     lunas_count:int, revenue:int, cogs:int, gross_profit:int,
 *     kasbon_recorded:int, kasbon_count:int, returns_count:int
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

		foreach ( $sales as $sale ) {
			$sale_id = (int) $sale['id'];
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
			if ( (int) $sale['grand_total'] > 0
				&& $real_before < (int) $sale['grand_total']
				&& $real_upto >= (int) $sale['grand_total']
			) {
				$completed_today = true;
			}
			if ( $completed_today ) {
				$lunas_count++;
				$revenue += (int) $sale['grand_total'];
				foreach ( $this->sales->getItems( $sale_id ) as $item ) {
					$cogs += (int) round(
						(float) ( $item['qty'] ?? 0 )
						* $products->unitCostForCogs( (int) $item['product_id'] )
					);
				}
			}
		}

		$returns_svc = new SaleReturnService(
			$this->wpdb,
			new \SagaraBaja\Core\Document\NumberingService( $this->wpdb ),
			new \SagaraBaja\Modules\Inventory\Services\StockService( $this->wpdb ),
			$this->sales
		);
		$returns_count = 0;
		foreach ( $sales as $sale ) {
			foreach ( $returns_svc->listBySale( (int) $sale['id'] ) as $ret ) {
				if ( substr( (string) ( $ret['created_at'] ?? '' ), 0, 10 ) === $date ) {
					$returns_count++;
				}
			}
		}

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
		];
	}
}

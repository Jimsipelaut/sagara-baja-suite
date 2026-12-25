<?php
namespace SagaraBaja\Modules\Sales\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Frontend\SyncEngine;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Modules\Sales\Services\SaleReturnListService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SaleReturnFrontend — modul tampilan Retur yang dipakai bersama
 * Meja Kasir, dashboard Ramdan/Admin, dan riwayat Marketing.
 *
 * Kasir/Admin/Ramdan melihat semua retur. Marketing hanya retur
 * atas penjualan miliknya sendiri. Renderer ini hanya membaca;
 * proses retur tetap lewat form penjualan lunas yang sudah ada.
 */
class SaleReturnFrontend {

	/**
	 * Lingkup akses user semasa: null = semua retur, angka = hanya
	 * penjualan milik user itu, false = tidak boleh membuka modul.
	 */
	public static function scopeOwnerId(): int|null|false {
		if ( SalesFrontend::is_marketing_scope() ) {
			return get_current_user_id();
		}
		if ( current_user_can( Capabilities::CREATE_SALE_RETURN )
			|| current_user_can( Capabilities::PROCESS_SALE )
			|| current_user_can( Capabilities::MANAGE_COST_PRICE )
			|| current_user_can( 'manage_options' ) ) {
			return null;
		}
		return false;
	}

	public static function canView(): bool {
		return self::scopeOwnerId() !== false;
	}

	/**
	 * @param array<string,mixed> $params return_id + filter retur_*
	 * @param array{base_url:string,fixed_params?:array<string,mixed>,role?:string} $context
	 */
	public static function render( array $params, array $context ): string {
		$scope = self::scopeOwnerId();
		if ( $scope === false ) {
			return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">Modul Retur hanya untuk kasir, Admin, Ramdan, dan Marketing pemilik penjualan.</p></div>';
		}
		$returnId = (int) ( $params['return_id'] ?? 0 );
		if ( $returnId > 0 ) {
			return self::renderDetail( $returnId, $params, $context, $scope );
		}
		return self::renderList( $params, $context, $scope );
	}

	/** @param array<string,mixed> $params @param array<string,mixed> $context */
	private static function renderList( array $params, array $context, ?int $scope ): string {
		$filters = self::filtersFromParams( $params );
		$result = ( new SaleReturnListService() )->listReturns( $filters, $scope );
		$role = (string) ( $context['role'] ?? '' );
		$title = $scope !== null ? 'Retur Penjualan Saya' : 'Retur Tukar Barang';
		$subtitle = match ( $role ) {
			'kasir' => 'Barang yang kembali ke meja kasir dan barang penggantinya tercatat di sini. Klik nomor retur untuk melihat barang, stok masuk/keluar, dan cetak ulang nota.',
			'marketing' => 'Retur atas penjualan Anda saja. Kasir yang memproses barang kembali dan penggantinya; Anda bisa melacak barang serta nilainya di sini.',
			'owner' => 'Semua retur toko: penjualan asal, pelanggan, Marketing pemilik, kasir pemroses, barang kembali, dan barang pengganti.',
			'admin' => 'Semua retur operasional toko. Klik nomor retur untuk memeriksa barang kembali, pengganti, dan mutasi stoknya.',
			default => $scope !== null
				? 'Retur atas penjualan Anda saja.'
				: 'Semua retur tercatat di sini. Klik nomor retur untuk melihat detail barang dan stoknya.',
		};

		ob_start();
		?>
		<h3 style="margin:0 0 6px;"><?php echo esc_html( $title ); ?></h3>
		<p style="margin:0 0 14px;font-size:13px;color:#475569;"><?php echo esc_html( $subtitle ); ?> Uang tidak kembali pada retur tukar — nilai barang kembali ditukar barang pengganti senilai sama.</p>
		<form method="get" class="sb-filterbar" data-sb-nav-form style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-bottom:14px;">
			<?php foreach ( self::fixedParams( $context ) as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( (string) $key ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<label style="font-size:13px;">Dari tanggal<br><input type="date" name="retur_dari" value="<?php echo esc_attr( $filters['from'] ); ?>"></label>
			<label style="font-size:13px;">Sampai tanggal<br><input type="date" name="retur_sampai" value="<?php echo esc_attr( $filters['to'] ); ?>"></label>
			<label style="font-size:13px;">Status<br>
				<select name="retur_status">
					<option value="">Semua status</option>
					<option value="selesai"<?php echo $filters['status'] === 'selesai' ? ' selected' : ''; ?>>Selesai</option>
					<option value="batal"<?php echo $filters['status'] === 'batal' ? ' selected' : ''; ?>>Batal</option>
				</select></label>
			<label style="font-size:13px;flex:1;min-width:220px;">Cari barang / pelanggan / nomor<br>
				<input type="search" name="retur_cari" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="Nama barang, pelanggan, no. retur, atau no. penjualan" style="width:100%;"></label>
			<button type="submit" class="sb-btn sb-btn-primary">Tampilkan</button>
			<a class="sb-btn" href="<?php echo esc_url( self::url( $context, [] ) ); ?>"<?php echo SyncEngine::nav_attrs( self::navParams( $context, [] ) ); ?>>Reset</a>
		</form>

		<p style="margin:0 0 10px;font-size:13px;color:#475569;"><?php echo (int) $result['total']; ?> retur ditemukan · halaman <?php echo (int) $result['page']; ?> dari <?php echo (int) $result['pages']; ?></p>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr>
				<th>No. Retur</th><th>Tanggal</th><th>Penjualan Asal</th><th>Pelanggan</th>
				<th>Marketing Pemilik</th><th>Kasir Pemroses</th><th>Nilai Retur</th><th>Status</th><th>Aksi</th>
			</tr></thead>
			<tbody>
			<?php foreach ( $result['rows'] as $row ) : ?>
				<?php $detailParams = array_merge( self::filterParams( $filters ), [ 'return_id' => (int) $row['id'] ] ); ?>
				<tr>
					<td><a href="<?php echo esc_url( self::url( $context, $detailParams ) ); ?>"<?php echo SyncEngine::nav_attrs( self::navParams( $context, $detailParams ) ); ?>><strong><?php echo esc_html( (string) ( $row['doc_number'] ?? ( '#' . $row['id'] ) ) ); ?></strong></a></td>
					<td><?php echo esc_html( substr( (string) ( $row['return_date'] ?? $row['created_at'] ?? '' ), 0, 10 ) ); ?></td>
					<td><?php echo esc_html( (string) $row['sale_doc_number'] ); ?><?php echo ! empty( $row['sale_date'] ) ? '<br><span style="color:#64748b;font-size:12px;">' . esc_html( (string) $row['sale_date'] ) . '</span>' : ''; ?></td>
					<td><?php echo esc_html( (string) $row['customer_name'] ); ?></td>
					<td><?php echo esc_html( CashierWorkspaceFrontend::user_label( (int) $row['sale_owner_id'], 'Marketing' ) ); ?></td>
					<td><?php echo esc_html( CashierWorkspaceFrontend::user_label( (int) $row['processed_by'], 'Kasir' ) ); ?></td>
					<td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) ( $row['total_amount'] ?? 0 ) ) ); ?></td>
					<td><?php echo esc_html( self::statusLabel( (string) ( $row['status'] ?? '' ) ) ); ?></td>
					<td><a href="<?php echo esc_url( self::url( $context, $detailParams ) ); ?>"<?php echo SyncEngine::nav_attrs( self::navParams( $context, $detailParams ) ); ?>>Lihat Barang</a> · <a href="<?php echo esc_url( self::printUrl( (int) $row['id'] ) ); ?>" target="_blank">Cetak Ulang</a></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( $result['rows'] === [] ) : ?>
				<tr><td colspan="9" style="padding:20px;text-align:center;color:#64748b;"><?php echo $scope !== null ? 'Belum ada retur atas penjualan Anda pada filter ini.' : 'Belum ada retur pada filter ini.'; ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table></div>
		<?php echo self::pagination( $context, $filters, (int) $result['page'], (int) $result['pages'] ); ?>
		<?php
		return (string) ob_get_clean();
	}

	/** @param array<string,mixed> $params @param array<string,mixed> $context */
	private static function renderDetail( int $return_id, array $params, array $context, ?int $scope ): string {
		$detail = ( new SaleReturnListService() )->detail( $return_id, $scope );
		$filters = self::filtersFromParams( $params );
		$backParams = self::filterParams( $filters );
		if ( $detail === null ) {
			return '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:16px;">Retur tidak ditemukan'
				. ( $scope !== null ? ' atau bukan retur atas penjualan Anda' : '' )
				. '. <a href="' . esc_url( self::url( $context, $backParams ) ) . '">Kembali ke daftar retur</a></div>';
		}
		$retur = $detail['return'];
		$role = (string) ( $context['role'] ?? '' );
		$intro = match ( $role ) {
			'kasir' => 'Periksa barang yang kembali, kondisi, pengganti, dan stoknya. Nota bisa dicetak ulang dari sini.',
			'marketing' => 'Ini retur atas penjualan Anda yang diproses kasir. Barang kembali dan penggantinya tercatat lengkap di bawah.',
			'owner' => 'Jejak lengkap retur toko: siapa pemilik penjualannya, siapa memproses, barang apa yang kembali, dan stok apa yang bergerak.',
			'admin' => 'Jejak lengkap retur operasional: barang kembali, pengganti, nilai, dan mutasi stok.',
			default => 'Detail barang diretur, barang pengganti, nilai, dan mutasi stok.',
		};
		$canProcess = current_user_can( Capabilities::CREATE_SALE_RETURN )
			&& ! SalesFrontend::is_marketing_scope();
		$saleStatus = (string) ( $detail['sale']['status'] ?? '' );

		ob_start();
		?>
		<p style="margin:0 0 12px;font-size:13px;"><a href="<?php echo esc_url( self::url( $context, $backParams ) ); ?>"<?php echo SyncEngine::nav_attrs( self::navParams( $context, $backParams ) ); ?>>← Daftar Retur</a></p>
		<h3 style="margin:0 0 6px;">Retur <?php echo esc_html( (string) ( $retur['doc_number'] ?? ( '#' . $return_id ) ) ); ?> — <?php echo esc_html( self::statusLabel( (string) ( $retur['status'] ?? '' ) ) ); ?></h3>
		<p style="margin:0 0 14px;font-size:13px;color:#475569;"><?php echo esc_html( $intro ); ?></p>
		<div class="sb-card sb-section">
			<p style="margin:0 0 8px;font-size:14px;">
				Tanggal retur: <strong><?php echo esc_html( substr( (string) ( $retur['return_date'] ?? $retur['created_at'] ?? '' ), 0, 10 ) ); ?></strong> ·
				Penjualan asal: <strong><?php echo esc_html( (string) $retur['sale_doc_number'] ); ?></strong><?php echo ! empty( $retur['sale_date'] ) ? ' (' . esc_html( (string) $retur['sale_date'] ) . ')' : ''; ?> ·
				Pelanggan: <strong><?php echo esc_html( (string) $retur['customer_name'] ); ?></strong>
			</p>
			<p style="margin:0 0 8px;font-size:14px;">
				Marketing pemilik: <strong><?php echo esc_html( CashierWorkspaceFrontend::user_label( (int) $retur['sale_owner_id'], 'Marketing' ) ); ?></strong> ·
				Kasir pemroses: <strong><?php echo esc_html( CashierWorkspaceFrontend::user_label( (int) $retur['processed_by'], 'Kasir' ) ); ?></strong>
			</p>
			<?php if ( trim( (string) ( $retur['reason'] ?? '' ) ) !== '' ) : ?>
				<p style="margin:0 0 8px;font-size:14px;">Alasan: <?php echo esc_html( (string) $retur['reason'] ); ?></p>
			<?php endif; ?>
			<?php if ( (string) ( $retur['status'] ?? '' ) === 'batal' && trim( (string) ( $retur['void_reason'] ?? '' ) ) !== '' ) : ?>
				<p style="margin:0 0 8px;font-size:14px;color:#b91c1c;">Alasan batal: <?php echo esc_html( (string) $retur['void_reason'] ); ?></p>
			<?php endif; ?>
			<p style="margin:0;">
				<a class="sb-btn sb-btn-primary" href="<?php echo esc_url( self::printUrl( $return_id ) ); ?>" target="_blank">Cetak Ulang Nota Retur</a>
				<?php if ( $canProcess && $saleStatus === 'lunas' ) : ?>
					<a class="sb-btn" href="<?php echo esc_url( SalesFrontend::detail_url( (int) $retur['sale_id'] ) ); ?>">Proses Retur Lain dari Penjualan Ini</a>
				<?php endif; ?>
			</p>
		</div>

		<h3>Barang yang Diretur (Kembali dari Pelanggan)</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>Barang</th><th>Qty</th><th>Satuan</th><th>Kondisi</th><th>Nilai</th><th>Stok</th></tr></thead>
			<tbody>
			<?php foreach ( $detail['items'] as $item ) : ?>
				<tr>
					<td><strong><?php echo esc_html( (string) $item['product_name'] ); ?></strong></td>
					<td><?php echo esc_html( MoneyFormat::qty( (float) $item['qty'] ) ); ?></td>
					<td><?php echo esc_html( (string) $item['unit_name'] ); ?></td>
					<td><?php echo esc_html( (string) ( $item['condition'] ?? '' ) === 'rusak' ? 'Rusak' : 'Baik' ); ?></td>
					<td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) $item['line_total'] ) ); ?></td>
					<td><?php echo esc_html( (string) ( $item['condition'] ?? '' ) === 'rusak' ? 'Tidak masuk stok jual' : 'Masuk stok' ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( $detail['items'] === [] ) : ?><tr><td colspan="6" style="padding:16px;text-align:center;color:#64748b;">Baris barang retur tidak tercatat pada dokumen lama ini.</td></tr><?php endif; ?>
			</tbody>
			<tfoot><tr style="border-top:2px solid #e2e8f0;"><td colspan="4" style="text-align:right;"><strong>Total nilai retur</strong></td><td class="sb-num"><strong><?php echo esc_html( MoneyFormat::rupiah( (int) $detail['return_total'] ) ); ?></strong></td><td></td></tr></tfoot>
		</table></div>

		<h3>Barang Pengganti (Keluar ke Pelanggan)</h3>
		<?php if ( $detail['replacements'] !== [] ) : ?>
			<div class="sb-table-wrap sb-section"><table>
				<thead><tr><th>Barang Pengganti</th><th>Qty</th><th>Satuan</th><th>Harga Satuan</th><th>Nilai</th><th>Stok</th></tr></thead>
				<tbody>
				<?php foreach ( $detail['replacements'] as $line ) : ?>
					<tr>
						<td><strong><?php echo esc_html( (string) $line['product_name'] ); ?></strong></td>
						<td><?php echo esc_html( MoneyFormat::qty( (float) $line['qty'] ) ); ?></td>
						<td><?php echo esc_html( (string) $line['unit_name'] ); ?></td>
						<td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) $line['unit_price'] ) ); ?></td>
						<td class="sb-num"><?php echo esc_html( MoneyFormat::rupiah( (int) $line['line_total'] ) ); ?></td>
						<td>Keluar stok</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<tfoot><tr style="border-top:2px solid #e2e8f0;"><td colspan="4" style="text-align:right;"><strong>Total nilai pengganti</strong></td><td class="sb-num"><strong><?php echo esc_html( MoneyFormat::rupiah( (int) $detail['replacement_total'] ) ); ?></strong></td><td></td></tr></tfoot>
			</table></div>
			<p class="sb-notice <?php echo (int) $detail['total_difference'] === 0 ? 'sb-notice-success' : 'sb-notice-error'; ?>">
				<?php echo (int) $detail['total_difference'] === 0
					? 'Total pengganti sama persis dengan total nilai retur — uang tidak kembali.'
					: 'Total pengganti berbeda ' . esc_html( MoneyFormat::rupiah( abs( (int) $detail['total_difference'] ) ) ) . ' dari total nilai retur. Periksa dokumen lama ini.'; ?>
			</p>
		<?php else : ?>
			<div class="sb-card sb-section">
				<p style="margin:0;font-size:14px;">Tidak ada barang pengganti pada dokumen ini.
				<?php if ( (int) ( $retur['refund_receivable_amount'] ?? 0 ) > 0 ) : ?>Mengurangi piutang <?php echo esc_html( MoneyFormat::rupiah( (int) $retur['refund_receivable_amount'] ) ); ?>.<?php endif; ?>
				<?php if ( (int) ( $retur['refund_cash_amount'] ?? 0 ) > 0 ) : ?>Refund <?php echo esc_html( MoneyFormat::rupiah( (int) $retur['refund_cash_amount'] ) ); ?>.<?php endif; ?>
				</p>
			</div>
		<?php endif; ?>

		<h3>Stok Masuk / Keluar</h3>
		<div class="sb-table-wrap sb-section"><table>
			<thead><tr><th>Arah</th><th>Barang</th><th>Qty Stok</th><th>Satuan Dasar</th><th>Gudang</th><th>Waktu</th><th>Keterangan</th></tr></thead>
			<tbody>
			<?php foreach ( $detail['stock_moves'] as $move ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $move['direction'] === 'masuk' ? 'Masuk' : 'Keluar' ); ?></strong></td>
					<td><?php echo esc_html( (string) $move['product_name'] ); ?></td>
					<td><?php echo esc_html( MoneyFormat::qty( abs( (float) $move['qty_change'] ) ) ); ?></td>
					<td><?php echo esc_html( (string) $move['unit_name'] ); ?></td>
					<td><?php echo esc_html( (string) $move['warehouse_name'] ); ?></td>
					<td><?php echo esc_html( (string) ( $move['created_at'] ?? $move['move_date'] ?? '' ) ); ?></td>
					<td><?php echo esc_html( self::moveLabel( (string) ( $move['ref_type'] ?? '' ) ) ); ?><?php echo trim( (string) ( $move['notes'] ?? '' ) ) !== '' ? ' — ' . esc_html( (string) $move['notes'] ) : ''; ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( $detail['stock_moves'] === [] ) : ?>
				<tr><td colspan="7" style="padding:16px;text-align:center;color:#64748b;">Tidak ada mutasi stok tercatat untuk nomor retur ini. Barang rusak memang tidak masuk stok jual.</td></tr>
			<?php endif; ?>
			</tbody>
		</table></div>
		<?php
		return (string) ob_get_clean();
	}

	/** @param array<string,mixed> $params @return array{from:string,to:string,status:string,search:string,page:int,per_page:int} */
	public static function filtersFromParams( array $params ): array {
		return [
			'from'     => self::validDate( (string) ( $params['retur_dari'] ?? '' ) ),
			'to'       => self::validDate( (string) ( $params['retur_sampai'] ?? '' ) ),
			'status'   => in_array( (string) ( $params['retur_status'] ?? '' ), [ 'selesai', 'batal' ], true )
				? (string) $params['retur_status'] : '',
			'search'   => trim( (string) ( $params['retur_cari'] ?? '' ) ),
			'page'     => max( 1, (int) ( $params['retur_halaman'] ?? 1 ) ),
			'per_page' => 20,
		];
	}

	/** @param array{from:string,to:string,status:string,search:string,page:int} $filters @return array<string,mixed> */
	private static function filterParams( array $filters ): array {
		$params = [];
		if ( $filters['from'] !== '' ) {
			$params['retur_dari'] = $filters['from'];
		}
		if ( $filters['to'] !== '' ) {
			$params['retur_sampai'] = $filters['to'];
		}
		if ( $filters['status'] !== '' ) {
			$params['retur_status'] = $filters['status'];
		}
		if ( $filters['search'] !== '' ) {
			$params['retur_cari'] = $filters['search'];
		}
		if ( (int) $filters['page'] > 1 ) {
			$params['retur_halaman'] = (int) $filters['page'];
		}
		return $params;
	}

	/** @param array<string,mixed> $context @param array<string,mixed> $filters */
	private static function pagination( array $context, array $filters, int $page, int $pages ): string {
		if ( $pages <= 1 ) {
			return '';
		}
		$links = [];
		$window = array_unique( array_filter(
			[ 1, $page - 1, $page, $page + 1, $pages ],
			static fn( int $candidate ): bool => $candidate >= 1 && $candidate <= $pages
		) );
		sort( $window );
		if ( $page > 1 ) {
			$params = array_merge( self::filterParams( $filters ), [ 'retur_halaman' => $page - 1 ] );
			$links[] = '<a href="' . esc_url( self::url( $context, $params ) ) . '"' . SyncEngine::nav_attrs( self::navParams( $context, $params ) ) . '>← Sebelumnya</a>';
		}
		$previous = 0;
		foreach ( $window as $candidate ) {
			if ( $previous > 0 && $candidate > $previous + 1 ) {
				$links[] = '<span>…</span>';
			}
			if ( $candidate === $page ) {
				$links[] = '<strong>' . $candidate . '</strong>';
			} else {
				$params = array_merge( self::filterParams( $filters ), [ 'retur_halaman' => $candidate ] );
				$links[] = '<a href="' . esc_url( self::url( $context, $params ) ) . '"' . SyncEngine::nav_attrs( self::navParams( $context, $params ) ) . '>' . $candidate . '</a>';
			}
			$previous = $candidate;
		}
		if ( $page < $pages ) {
			$params = array_merge( self::filterParams( $filters ), [ 'retur_halaman' => $page + 1 ] );
			$links[] = '<a href="' . esc_url( self::url( $context, $params ) ) . '"' . SyncEngine::nav_attrs( self::navParams( $context, $params ) ) . '>Berikutnya →</a>';
		}
		return '<p style="margin:0;font-size:13px;display:flex;gap:12px;flex-wrap:wrap;">' . implode( '', $links ) . '</p>';
	}

	/** @param array<string,mixed> $context @return array<string,mixed> */
	private static function fixedParams( array $context ): array {
		return is_array( $context['fixed_params'] ?? null ) ? $context['fixed_params'] : [];
	}

	/** @param array<string,mixed> $context @param array<string,mixed> $params @return array<string,mixed> */
	private static function navParams( array $context, array $params ): array {
		return array_merge( self::fixedParams( $context ), $params, [ 'return_id' => (int) ( $params['return_id'] ?? 0 ), 'sale_id' => 0 ] );
	}

	/** @param array<string,mixed> $context @param array<string,mixed> $params */
	private static function url( array $context, array $params ): string {
		$args = array_merge( self::fixedParams( $context ), $params );
		$base = (string) ( $context['base_url'] ?? SalesFrontend::page_url() );
		return $args === [] ? $base : add_query_arg( $args, $base );
	}

	private static function printUrl( int $return_id ): string {
		return admin_url( 'admin-post.php?action=sb_fe_print_sale_return&id=' . $return_id
			. '&_wpnonce=' . wp_create_nonce( 'sb_print_rt_' . $return_id ) );
	}

	private static function statusLabel( string $status ): string {
		return match ( $status ) {
			'selesai' => 'Selesai',
			'batal' => 'Batal',
			default => $status !== '' ? ucfirst( $status ) : '—',
		};
	}

	private static function moveLabel( string $ref_type ): string {
		return match ( $ref_type ) {
			'sale_return' => 'Barang retur baik masuk stok',
			'sale_exchange' => 'Barang pengganti keluar stok',
			'sale_return_void' => 'Pembatalan retur: stok barang kembali dikurangi',
			'sale_exchange_void' => 'Pembatalan retur: stok pengganti dikembalikan',
			default => 'Mutasi stok retur',
		};
	}

	private static function validDate( string $date ): string {
		$date = substr( trim( $date ), 0, 10 );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '';
	}
}

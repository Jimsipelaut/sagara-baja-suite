<?php
namespace SagaraBaja\Modules\Purchasing\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;
use SagaraBaja\Core\Helpers\DateValidator;
use SagaraBaja\Core\Helpers\MoneyFormat;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Database\WriteGuard;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;
use SagaraBaja\Core\Helpers\SafeError;
use SagaraBaja\Core\Helpers\SbTime;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * SupplierPaymentService
 *
 * Mencatat pembayaran hutang usaha atas PO yang sudah ada penerimaan barang:
 *   PO diterima (sebagian/penuh) → bayar sebagian → ... → lunas
 *
 * Invariant yang dijaga:
 * 1. Hutang hanya ada setelah penerimaan barang. PO draft, PO batal, dan PO
 *    tanpa satu pun tanda terima tidak bisa dibayar.
 * 2. Semua nilai uang integer Rupiah. Jumlah bayar harus > 0 dan tidak boleh
 *    melebihi sisa hutang (grand_total − paid_amount). (0.17.11 Gel.2,
 *    S3/M7: jumlah bayar JUGA tidak boleh melebihi nilai barang yang
 *    sudah diterima bersih − paid_amount — hutang atas barang yang
 *    belum datang belum boleh dibayar, dan PO hanya boleh lunas bila
 *    barang sudah diterima penuh.)
 * 3. Metode bayar hanya 'tunai' atau 'transfer' (lingkup slice ini).
 * 4. Nomor pembayaran memakai sequence 'supplier_payment' (BYR-SB/), diambil
 *    lewat NumberingService di dalam transaksi, urutan sendiri.
 * 5. paid_amount di sb_purchase_orders diperbarui secara atomik: baris PO
 *    dikunci FOR UPDATE dan sisa hutang dihitung ulang di dalam transaksi,
 *    sehingga dua pembayaran bersamaan tidak bisa sama-sama lolos dan
 *    membayar melebihi sisa hutang.
 * 6. PO tidak punya status 'lunas' di state machine-nya. Status lunas
 *    diturunkan dari paid_amount == grand_total dan dikembalikan ke pemanggil,
 *    bukan disimpan sebagai status PO.
 * 7. Pembayaran dicatat di audit log. Pembayaran tidak bisa dihapus atau
 *    diedit — koreksi lewat pembayaran lawan / pembatalan beralasan di
 *    pekerjaan berikutnya (di luar slice ini).
 * 8. Jurnal otomatis (Slice A akuntansi): bila JournalService diteruskan
 *    ke konstruktor, pembayaran juga diposting sebagai jurnal
 *    Dr Hutang Usaha (2101) / Cr Kas (1101, tunai) atau Cr Bank (1102,
 *    transfer) di dalam transaksi yang sama — saldo kas/bank dengan itu
 *    bergerak mengikuti jurnal. Tanpa JournalService, perilaku lama
 *    berlaku (hanya baris pembayaran + paid_amount, tanpa jurnal).
 * 9. Idempotensi (C-13): pemanggil boleh menyertakan 'idempotency_key'
 *    (satu token per pengiriman formulir). Pengiriman ulang dengan kunci
 *    yang sama mengembalikan pembayaran yang sudah tercatat, bukan
 *    mencatat yang baru — klik ganda tidak menggandakan pembayaran.
 *    Kunci disimpan di kolom idempotency_key dengan UNIQUE KEY sebagai
 *    pengaman terakhir di database; tanpa kunci, perilaku lama berlaku.
 *
 * Catatan transaksi (C-01, diperbaiki 27 Nov 2026): semua batas transaksi
 * di sini dan di NumberingService memakai Core\Database\Transaction
 * (penghitung kedalaman). COMMIT di dalam NumberingService TIDAK LAGI
 * meng-commit transaksi luar: bila pencatatan gagal setelah nomor
 * diterbitkan, ROLLBACK membatalkan nomor dan baris pembayaran sekaligus.
 * Validasi seluruh aturan sebelum menulis baris pertama tetap
 * dipertahankan sebagai pertahanan kedua.
 */
class SupplierPaymentService {

	private \wpdb $wpdb;
	private NumberingService $numbering;
	private PurchaseOrderService $po_service;
	private SupplierRepository $suppliers;
	private ?JournalService $journal;

	private string $t_payments;
	private string $t_pos;

	public function __construct(
		\wpdb $wpdb,
		NumberingService $numbering,
		PurchaseOrderService $po_service,
		SupplierRepository $suppliers,
		?JournalService $journal = null
	) {
		$this->wpdb        = $wpdb;
		$this->numbering   = $numbering;
		$this->po_service  = $po_service;
		$this->suppliers   = $suppliers;
		$this->journal     = $journal;
		$this->t_payments  = $wpdb->prefix . 'sb_supplier_payments';
		$this->t_pos       = $wpdb->prefix . 'sb_purchase_orders';
	}

	// ── Catat Pembayaran ─────────────────────────────────────────────────────

	/**
	 * Catat satu pembayaran hutang atas PO.
	 *
	 * @param array{
	 *   amount:int,
	 *   method?:string,
	 *   payment_date?:string,
	 *   reference?:string,
	 *   notes?:string,
	 *   idempotency_key?:string,
	 *   created_by:int
	 * } $payment
	 * @return array{
	 *   payment_id:int,
	 *   payment_number:string,
	 *   amount:int,
	 *   paid_amount:int,
	 *   outstanding:int,
	 *   status:string
	 * } status 'lunas' bila paid_amount == grand_total, jika tidak 'sebagian'.
	 * Bila 'idempotency_key' sudah pernah tercatat untuk PO ini, yang
	 * dikembalikan adalah pembayaran lama tersebut (tanpa baris baru dan
	 * tanpa audit log baru).
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function recordPayment( int $po_id, array $payment ): array {
		$amount = (int) ( $payment['amount'] ?? 0 );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Jumlah bayar harus lebih dari nol.' );
		}

		$idem_key = self::normalizeIdempotencyKey( $payment['idempotency_key'] ?? null );

		$method = $payment['method'] ?? 'tunai';
		if ( ! in_array( $method, [ 'tunai', 'transfer' ], true ) ) {
			throw new \InvalidArgumentException( "Metode bayar '{$method}' tidak dikenali. Pilih 'tunai' atau 'transfer'." );
		}

		if ( (int) ( $payment['created_by'] ?? 0 ) <= 0 ) {
			throw new \InvalidArgumentException( 'Pencatat pembayaran wajib diisi.' );
		}

		$payment_date = $payment['payment_date'] ?? '';
		if ( trim( (string) $payment_date ) === '' ) {
			$payment_date = SbTime::now();
		}
		// 0.17.21 (RENDAH audit 8 Des 2026): tanggal pembayaran
		// harus valid dan tidak di masa depan — jurnal pembayaran
		// memakai tanggal ini.
		$payment_date = DateValidator::normalizeDateTime( (string) $payment_date, 'Tanggal pembayaran' );
		DateValidator::assertNotFuture( $payment_date, 'Tanggal pembayaran' );

		// Cek cepat sebelum transaksi (PO harus ada dan punya penerimaan).
		$po = $this->po_service->find( $po_id );
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		$this->assertPayableStatus( $po );

		Transaction::begin( $this->wpdb );
		try {
			// Kunci baris PO dan validasi ulang terhadap data terbaru di dalam
			// transaksi — dua pembayaran bersamaan tidak boleh sama-sama lolos
			// cek sisa hutang.
			$po = $this->lockPo( $po_id );
			$this->assertPayableStatus( $po );

			// C-13: replay dicek SEBELUM cek sisa hutang — pembayaran
			// pertama bisa saja sudah membuat sisa hutang lebih kecil dari
			// jumlahnya sendiri (mis. PO dilunasi pembayaran lain sesudah
			// itu), dan pengiriman ulang dengan kunci yang sama tetap harus
			// mengembalikan pembayaran lama, bukan ditolak overpayment.
			if ( $idem_key !== null ) {
				$existing = $this->findByIdempotencyKey( $po_id, $idem_key );
				if ( $existing !== null ) {
					// Replay: tidak ada tulisan baru, tidak ada bump.
					Transaction::commit( $this->wpdb );
					return $this->buildResultFromRow( $existing, $po );
				}
			}

			if ( count( $this->po_service->getReceipts( $po_id ) ) === 0 ) {
				throw new \RuntimeException( 'PO ini belum ada penerimaan barang, jadi belum ada hutang yang bisa dibayar.' );
			}

			$outstanding = (int) $po['grand_total'] - (int) $po['paid_amount'];
			if ( $outstanding <= 0 ) {
				throw new \RuntimeException( 'PO ini sudah lunas. Tidak ada sisa hutang yang bisa dibayar.' );
			}
			if ( $amount > $outstanding ) {
				throw new \InvalidArgumentException(
					"Jumlah bayar (Rp " . number_format( $amount, 0, ',', '.' ) . ") melebihi sisa hutang (Rp " . number_format( $outstanding, 0, ',', '.' ) . ")."
				);
			}

			// 0.17.11 Gel.2 (S3/M7): bayar hutang dibatasi nilai barang
			// yang SUDAH DITERIMA bersih — hutang atas barang yang belum
			// datang belum boleh dibayar. Akibatnya PO hanya bisa lunas
			// bila barang sudah diterima penuh (nilai terima = grand_total).
			$received_cap = $this->po_service->getReceivedNetValue( $po_id ) - (int) $po['paid_amount'];
			if ( $amount > $received_cap ) {
				throw new \InvalidArgumentException(
					"Jumlah bayar (Rp " . number_format( $amount, 0, ',', '.' ) . ") melebihi nilai barang yang sudah diterima (Rp " . number_format( max( 0, $received_cap ), 0, ',', '.' ) . "). Terima barang dulu sebelum membayar sisanya."
				);
			}

			$payment_no = $this->numbering->generate( 'supplier_payment' );

			$ok = $this->wpdb->insert( $this->t_payments, [
				'supplier_id'       => (int) $po['supplier_id'],
				'purchase_order_id' => $po_id,
				'payment_number'    => $payment_no,
				'payment_date'      => $payment_date,
				'method'            => $method,
				'amount'            => $amount,
				'reference'         => $payment['reference'] ?? null,
				'idempotency_key'   => $idem_key,
				'notes'             => $payment['notes'] ?? null,
				'created_by'        => (int) $payment['created_by'],
			] );
			if ( $ok === false ) {
				// C-13: pengaman terakhir — bila dua pengiriman bersamaan
				// sama-sama lolos cek di atas, UNIQUE KEY menolak yang kedua.
				// Kembalikan pembayaran pertama, bukan error.
				if ( $idem_key !== null && stripos( (string) $this->wpdb->last_error, 'Duplicate' ) !== false ) {
					$existing = $this->findByIdempotencyKey( $po_id, $idem_key );
					if ( $existing !== null ) {
						Transaction::commit( $this->wpdb );
						return $this->buildResultFromRow( $existing, $po );
					}
				}
				throw SafeError::dbException( $this->wpdb, 'Gagal mencatat pembayaran hutang.' );
			}
			$payment_id = (int) $this->wpdb->insert_id;

			$new_paid = (int) $po['paid_amount'] + $amount;
			WriteGuard::mustAffect(
				$this->wpdb->update( $this->t_pos, [
					'paid_amount' => $new_paid,
				], [ 'id' => $po_id ] ),
				$this->wpdb,
				'Gagal memperbarui jumlah terbayar PO'
			);

			// Jurnal otomatis: hutang berkurang, kas/bank berkurang.
			// Kegagalan jurnal sengaja dibiarkan meledak — transaksi
			// pembayaran ikut rollback (catch di bawah). Jalur replay
			// idempotensi di atas sudah return lebih awal, jadi tidak
			// sampai ke sini dan tidak membuat jurnal ganda.
			if ( $this->journal !== null ) {
				$this->journal->post(
					'supplier_payment',
					$payment_id,
					substr( (string) $payment_date, 0, 10 ),
					[
						[ 'account_code' => '2101', 'debit' => $amount, 'credit' => 0 ],
						[ 'account_code' => $method === 'tunai' ? '1101' : '1102', 'debit' => 0, 'credit' => $amount ],
					],
					'Pembayaran hutang ' . $payment_no,
					(int) $payment['created_by']
				);
			}

			$new_outstanding = (int) $po['grand_total'] - $new_paid;
			$status = $new_outstanding === 0 ? 'lunas' : 'sebagian';

			AuditLogger::log(
				'supplier_payment',
				'sb_supplier_payments',
				(string) $payment_id,
				[ 'po_id' => $po_id, 'paid_amount' => (int) $po['paid_amount'], 'outstanding' => $outstanding ],
				[ 'payment_number' => $payment_no, 'amount' => $amount, 'method' => $method, 'paid_amount' => $new_paid, 'outstanding' => $new_outstanding, 'status' => $status ]
			);

			// 0.17.45: tanpa nominal di modul purchasing (terlihat Gudang); nominal tetap ada di catatan accounting.
			ChangeLog::note( 'purchasing', "Pembayaran hutang untuk PO {$po['doc_number']} ({$payment_no})" . ( $new_outstanding === 0 ? ' — PO LUNAS.' : ' — masih ada sisa hutang.' ) );
			ChangeLog::note( 'accounting', "Pembayaran hutang {$payment_no} sebesar " . MoneyFormat::rupiah( $amount ) . " dicatat untuk PO {$po['doc_number']}." );
			DataVersion::bump( 'purchasing', 'accounting' );
			Transaction::commit( $this->wpdb );

			return [
				'payment_id'     => $payment_id,
				'payment_number' => $payment_no,
				'amount'         => $amount,
				'paid_amount'    => $new_paid,
				'outstanding'    => $new_outstanding,
				'status'         => $status,
			];

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function findPayment( int $payment_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_payments} WHERE id = %d", $payment_id ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Cari pembayaran hutang atas PO ini berdasarkan kunci idempotensi.
	 * Dipakai C-13 (pengiriman ulang) dan handler admin (hindari audit
	 * ganda). Mengembalikan null bila kunci tidak pernah tercatat.
	 */
	public function findByIdempotencyKey( int $po_id, string $key ): ?array {
		$key = self::normalizeIdempotencyKey( $key );
		if ( $key === null ) {
			return null;
		}
		foreach ( $this->getPaymentsByPo( $po_id ) as $row ) {
			if ( ( $row['idempotency_key'] ?? null ) === $key ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Normalisasi kunci idempotensi: kosong → null (tanpa kunci, perilaku
	 * lama); maks. 64 karakter [A-Za-z0-9_-]; selain itu ditolak.
	 */
	public static function normalizeIdempotencyKey( $key ): ?string {
		if ( $key === null ) {
			return null;
		}
		$key = trim( (string) $key );
		if ( $key === '' ) {
			return null;
		}
		if ( strlen( $key ) > 64 || ! preg_match( '/^[A-Za-z0-9_-]+$/', $key ) ) {
			throw new \InvalidArgumentException( 'Kunci idempotensi tidak valid (maks. 64 karakter, huruf/angka/-/_).' );
		}
		return $key;
	}

	/**
	 * Susun hasil recordPayment dari baris pembayaran yang sudah ada
	 * (jalur replay C-13). paid_amount/outstanding/status dibaca dari
	 * keadaan PO saat ini — pembayaran lama sudah termasuk di dalamnya.
	 */
	private function buildResultFromRow( array $row, array $po ): array {
		$paid_amount    = (int) $po['paid_amount'];
		$new_outstanding = (int) $po['grand_total'] - $paid_amount;
		return [
			'payment_id'     => (int) $row['id'],
			'payment_number' => (string) $row['payment_number'],
			'amount'         => (int) $row['amount'],
			'paid_amount'    => $paid_amount,
			'outstanding'    => $new_outstanding,
			'status'         => $new_outstanding === 0 ? 'lunas' : 'sebagian',
		];
	}

	public function getPaymentsByPo( int $po_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->t_payments} WHERE purchase_order_id = %d ORDER BY payment_date ASC, id ASC",
				$po_id
			),
			ARRAY_A
		);
	}

	public function listPayments( int $limit = 100 ): array {
		$limit = max( 1, min( 500, $limit ) );
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->t_payments} ORDER BY payment_date DESC, id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Sisa hutang atas satu PO beserta status bayarnya.
	 * Status: 'lunas' bila sisa 0, 'sebagian' bila sudah ada pembayaran,
	 * 'belum_bayar' bila belum ada pembayaran sama sekali.
	 *
	 * max_payable adalah nominal terbesar yang BENAR-BENAR bisa dibayar
	 * sekarang: min(sisa hutang, nilai barang diterima bersih yang belum
	 * dibayar) — batas yang sama yang ditegakkan recordPayment (S3/M7).
	 * Form pembayaran memakai ini sebagai nilai awal; menyodorkan sisa
	 * hutang penuh pada PO diterima sebagian pasti ditolak server.
	 *
	 * @return array{po:array, grand_total:int, paid_amount:int, outstanding:int, received_net_value:int, received_unpaid:int, max_payable:int, status:string}
	 */
	public function getOutstanding( int $po_id ): array {
		$po = $this->po_service->find( $po_id );
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		$grand_total = (int) $po['grand_total'];
		$paid_amount = (int) $po['paid_amount'];
		$outstanding = $grand_total - $paid_amount;
		$status = $outstanding === 0 ? 'lunas' : ( $paid_amount > 0 ? 'sebagian' : 'belum_bayar' );
		$received_net_value = $this->po_service->getReceivedNetValue( $po_id );
		$received_unpaid    = max( 0, $received_net_value - $paid_amount );
		return [
			'po'                 => $po,
			'grand_total'        => $grand_total,
			'paid_amount'        => $paid_amount,
			'outstanding'        => $outstanding,
			'received_net_value' => $received_net_value,
			'received_unpaid'    => $received_unpaid,
			'max_payable'        => max( 0, min( $outstanding, $received_unpaid ) ),
			'status'             => $status,
		];
	}

	/**
	 * Daftar PO yang masih punya sisa hutang (sudah ada penerimaan, belum lunas),
	 * diurutkan dari PO terlama. Dipakai halaman Daftar Hutang di admin.
	 *
	 * @return array<int, array{po:array, supplier_name:string|null, grand_total:int, paid_amount:int, outstanding:int, status:string}>
	 */
	public function listPayables(): array {
		$rows = (array) $this->wpdb->get_results(
			"SELECT * FROM {$this->t_pos} ORDER BY po_date ASC, id ASC",
			ARRAY_A
		);
		$list = [];
		foreach ( $rows as $po ) {
			if ( ! in_array( $po['status'], [ 'disetujui', 'diterima_sebagian', 'diterima' ], true ) ) {
				continue;
			}
			$outstanding = (int) $po['grand_total'] - (int) $po['paid_amount'];
			if ( $outstanding <= 0 ) {
				continue;
			}
			if ( count( $this->po_service->getReceipts( (int) $po['id'] ) ) === 0 ) {
				continue;
			}
			$supplier = $this->suppliers->find( (int) $po['supplier_id'] );
			$received_unpaid = max( 0, $this->po_service->getReceivedNetValue( (int) $po['id'] ) - (int) $po['paid_amount'] );
			$list[] = [
				'po'              => $po,
				'supplier_name'   => $supplier['name'] ?? null,
				'grand_total'     => (int) $po['grand_total'],
				'paid_amount'     => (int) $po['paid_amount'],
				'outstanding'     => $outstanding,
				'received_unpaid' => $received_unpaid,
				'max_payable'     => max( 0, min( $outstanding, $received_unpaid ) ),
				'status'          => (int) $po['paid_amount'] > 0 ? 'sebagian' : 'belum_bayar',
			];
		}
		return $list;
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/**
	 * Ambil PO dengan row lock. Dipakai di dalam transaksi pembayaran.
	 */
	private function lockPo( int $po_id ): array {
		$po = $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_pos} WHERE id = %d FOR UPDATE", $po_id ),
			ARRAY_A
		);
		if ( ! $po ) {
			throw new \RuntimeException( "PO ID {$po_id} tidak ditemukan." );
		}
		return $po;
	}

	/**
	 * PO hanya bisa dibayar bila statusnya 'disetujui', 'diterima_sebagian',
	 * atau 'diterima'. Draft belum menimbulkan hutang yang bisa dibayar,
	 * PO batal tidak bisa dibayar.
	 */
	private function assertPayableStatus( array $po ): void {
		if ( $po['status'] === 'draft' ) {
			throw new \RuntimeException( 'PO masih draft — belum ada hutang yang bisa dibayar. Setujui dan terima barang dulu.' );
		}
		if ( $po['status'] === 'batal' ) {
			throw new \RuntimeException( 'PO sudah dibatalkan — tidak bisa dibayar.' );
		}
		if ( ! in_array( $po['status'], [ 'disetujui', 'diterima_sebagian', 'diterima' ], true ) ) {
			throw new \RuntimeException( "PO berstatus '{$po['status']}' tidak bisa dibayar." );
		}
	}
}

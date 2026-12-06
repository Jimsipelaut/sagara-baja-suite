<?php
namespace SagaraBaja\Modules\Sales\Services;

use SagaraBaja\Core\Frontend\ChangeLog;
use SagaraBaja\Core\Frontend\DataVersion;

use SagaraBaja\Core\Database\Transaction;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * DeliveryNoteService
 *
 * Mengelola surat jalan (dokumen pengiriman) atas penjualan:
 *   buat dari penjualan terbit → cetak → void bila batal kirim
 *
 * Invariant yang dijaga:
 * 1. Surat jalan hanya terbit atas penjualan yang SUDAH diterbitkan
 *    (status 'terbit' atau 'lunas' di sb_sales). Draft dan dokumen
 *    batal ditolak — barang belum resmi keluar untuk draft, dan
 *    dokumen batal tidak pernah dikirim.
 * 2. Satu penjualan punya MAKSIMAL satu surat jalan aktif (status
 *    'issued') pada satu waktu. Baris penjualan dikunci FOR UPDATE
 *    selama pembuatan agar dua pembuatan bersamaan tidak sama-sama
 *    lolos. Setelah surat jalan di-void, penjualan boleh punya surat
 *    jalan baru (nomor baru).
 * 3. Nomor memakai sequence sendiri 'delivery_note' (SJ-SB/) lewat
 *    NumberingService di dalam transaksi (SOUL 4.4).
 * 4. Void mengubah status + alasan, baris TIDAK pernah dihapus
 *    (pola void SaleService). Alasan wajib diisi.
 * 5. Surat jalan tidak menggerakkan stok dan tidak membuat jurnal —
 *    stok terpotong saat penjualan diterbitkan, jurnal mengikuti
 *    penjualan/pembayarannya.
 * 6. Pembuatan dan pembatalan tercatat di audit log.
 */
class DeliveryNoteService {

	private \wpdb $wpdb;
	private NumberingService $numbering;

	private string $t_notes;
	private string $t_sales;

	public function __construct( \wpdb $wpdb, NumberingService $numbering ) {
		$this->wpdb      = $wpdb;
		$this->numbering = $numbering;
		$this->t_notes   = $wpdb->prefix . 'sb_delivery_notes';
		$this->t_sales   = $wpdb->prefix . 'sb_sales';
	}

	// ── Buat Surat Jalan ─────────────────────────────────────────────────────

	/**
	 * Terbitkan surat jalan untuk satu penjualan.
	 *
	 * @param array{vehicle_no?:string, driver_name?:string, vehicle_id?:int, driver_employee_id?:int, notes?:string, recipient_name?:string, recipient_address?:string, recipient_phone?:string} $data
	 *        recipient_* adalah penerima di lokasi antar (0.16.1) —
	 *        diisi awal dari data pelanggan oleh form, dapat diubah;
	 *        kosong berarti renderer cetak memakai fallback pelanggan.
	 *        vehicle_id / driver_employee_id (0.17.3) adalah referensi
	 *        ke master kendaraan / karyawan driver; teks vehicle_no /
	 *        driver_name disimpan sebagai snapshot agar cetakan dan
	 *        riwayat tetap terbaca — isi keduanya lewat
	 *        resolveTransport() sebelum memanggil create().
	 * @return array Baris surat jalan yang baru dibuat.
	 * @throws \RuntimeException jika penjualan tidak ada, belum terbit,
	 *                           atau sudah punya surat jalan aktif.
	 */
	public function create( int $sale_id, array $data, int $created_by ): array {
		Transaction::begin( $this->wpdb );
		try {
			$sale = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_sales} WHERE id = %d FOR UPDATE", $sale_id ),
				ARRAY_A
			);
			if ( ! $sale ) {
				throw new \RuntimeException( "Dokumen penjualan ID {$sale_id} tidak ditemukan." );
			}
			if ( ! in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
				throw new \RuntimeException( "Surat jalan hanya bisa dibuat dari penjualan yang sudah terbit. Status penjualan saat ini: {$sale['status']}." );
			}

			$existing = $this->findActiveBySale( $sale_id );
			if ( $existing !== null ) {
				throw new \RuntimeException( "Penjualan {$sale['doc_number']} sudah punya surat jalan aktif {$existing['doc_number']}. Void surat jalan itu dulu bila ingin menerbitkan pengganti." );
			}

			// 0.17.5: validasi ulang referensi (port dari implementasi
			// alternatif Fase C) — tolak karyawan bukan Driver /
			// nonaktif dan kendaraan nonaktif / tidak ada, walau
			// pemanggil tidak lewat resolveTransport().
			self::validateTransportRefs( $data, new VehicleRepository( $this->wpdb ), new EmployeeRepository( $this->wpdb ) );

			$doc_no    = $this->numbering->generate( 'delivery_note' );
			$issued_at = current_time( 'mysql' );

			$ok = $this->wpdb->insert( $this->t_notes, [
				'doc_number'         => $doc_no,
				'sale_id'            => $sale_id,
				'issued_at'          => $issued_at,
				'vehicle_no'         => self::cleanText( $data['vehicle_no'] ?? null ),
				'driver_name'        => self::cleanText( $data['driver_name'] ?? null ),
				'vehicle_id'         => ! empty( $data['vehicle_id'] ) ? (int) $data['vehicle_id'] : null,
				'driver_employee_id' => ! empty( $data['driver_employee_id'] ) ? (int) $data['driver_employee_id'] : null,
				'recipient_name'     => self::cleanText( $data['recipient_name'] ?? null ),
				'recipient_address'  => self::cleanText( $data['recipient_address'] ?? null ),
				'recipient_phone'    => self::cleanText( $data['recipient_phone'] ?? null ),
				'notes'              => self::cleanText( $data['notes'] ?? null ),
				'status'             => 'issued',
				'created_by'         => $created_by,
				'created_at'         => $issued_at,
				'updated_at'         => $issued_at,
			] );
			if ( $ok === false ) {
				throw new \RuntimeException( 'Gagal menerbitkan surat jalan: ' . $this->wpdb->last_error );
			}
			$note_id = (int) $this->wpdb->insert_id;

			AuditLogger::log(
				'delivery_note_created',
				'delivery_note',
				$note_id,
				null,
				[
					'doc_number'      => $doc_no,
					'sale_id'         => $sale_id,
					'sale_doc'        => $sale['doc_number'],
					'vehicle_no'      => self::cleanText( $data['vehicle_no'] ?? null ),
					'vehicle_id'      => ! empty( $data['vehicle_id'] ) ? (int) $data['vehicle_id'] : null,
					'driver_name'     => self::cleanText( $data['driver_name'] ?? null ),
					'driver_employee_id' => ! empty( $data['driver_employee_id'] ) ? (int) $data['driver_employee_id'] : null,
					'recipient_name'  => self::cleanText( $data['recipient_name'] ?? null ),
					'recipient_phone' => self::cleanText( $data['recipient_phone'] ?? null ),
				]
			);

			ChangeLog::note( 'sales', "Surat jalan {$doc_no} diterbitkan untuk penjualan {$sale['doc_number']}." );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

			$note = $this->find( $note_id );
			if ( $note === null ) {
				throw new \RuntimeException( 'Surat jalan tersimpan tetapi tidak dapat dibaca kembali.' );
			}
			return $note;

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Pembatalan ────────────────────────────────────────────────────────────

	/**
	 * Batalkan surat jalan. Status → 'void', baris tidak dihapus.
	 *
	 * @throws \InvalidArgumentException jika alasan kosong.
	 * @throws \RuntimeException jika surat jalan tidak ada / sudah void.
	 */
	public function void( int $note_id, string $reason, int $voided_by ): void {
		if ( trim( $reason ) === '' ) {
			throw new \InvalidArgumentException( 'Alasan pembatalan wajib diisi.' );
		}

		Transaction::begin( $this->wpdb );
		try {
			$note = $this->wpdb->get_row(
				$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE id = %d FOR UPDATE", $note_id ),
				ARRAY_A
			);
			if ( ! $note ) {
				throw new \RuntimeException( "Surat jalan ID {$note_id} tidak ditemukan." );
			}
			if ( $note['status'] === 'void' ) {
				throw new \RuntimeException( 'Surat jalan sudah dibatalkan sebelumnya.' );
			}

			$now = current_time( 'mysql' );
			$this->wpdb->update( $this->t_notes, [
				'status'      => 'void',
				'void_reason' => trim( $reason ),
				'voided_by'   => $voided_by,
				'voided_at'   => $now,
				'updated_at'  => $now,
			], [ 'id' => $note_id ] );

			AuditLogger::log(
				'delivery_note_voided',
				'delivery_note',
				$note_id,
				[ 'status' => 'issued' ],
				[ 'status' => 'void', 'reason' => trim( $reason ), 'doc_number' => $note['doc_number'] ]
			);

			ChangeLog::note( 'sales', "Surat jalan {$note['doc_number']} dibatalkan — alasan: " . trim( $reason ) . '.' );
			DataVersion::bump( 'sales' );
			Transaction::commit( $this->wpdb );

		} catch ( \Throwable $e ) {
			Transaction::rollback( $this->wpdb );
			throw $e;
		}
	}

	// ── Baca ─────────────────────────────────────────────────────────────────

	public function find( int $note_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE id = %d", $note_id ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Surat jalan aktif (status 'issued') untuk satu penjualan, bila ada.
	 */
	public function findActiveBySale( int $sale_id ): ?array {
		return $this->wpdb->get_row(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE sale_id = %d AND status = 'issued'", $sale_id ),
			ARRAY_A
		) ?: null;
	}

	/**
	 * Semua surat jalan satu penjualan (termasuk yang void), terbaru dulu.
	 */
	public function listBySale( int $sale_id ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} WHERE sale_id = %d ORDER BY id DESC", $sale_id ),
			ARRAY_A
		);
	}

	/**
	 * Daftar surat jalan terbaru dulu (untuk halaman daftar admin).
	 */
	public function list( int $limit = 100 ): array {
		return (array) $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->t_notes} ORDER BY id DESC LIMIT %d", $limit ),
			ARRAY_A
		);
	}

	// ── Helper Privat ─────────────────────────────────────────────────────────

	/**
	 * Selesaikan pilihan driver + kendaraan dari form menjadi data siap
	 * simpan (0.17.3, Fase C; 0.17.5: jabatan supir bernama "Driver").
	 *
	 * Form mengirim ID master (vehicle_id / driver_employee_id) bila
	 * pemilih tersedia; bila ID diisi, nama/plat diambil dari master
	 * dan disimpan sebagai snapshot teks vehicle_no / driver_name.
	 * Bila ID kosong, teks bebas lama dipakai apa adanya (kompatibel
	 * dengan surat jalan lama dan bila master belum terdaftar).
	 *
	 * @param array $data Data mentah form (vehicle_id, driver_employee_id, vehicle_no, driver_name, ...).
	 * @return array Data yang sama dengan vehicle_id / driver_employee_id
	 *               ternormalisasi (int atau null) dan snapshot teks terisi.
	 * @throws \InvalidArgumentException bila ID kendaraan/driver tidak
	 *         ditemukan, karyawan yang dipilih bukan Driver atau sudah
	 *         nonaktif, atau kendaraan yang dipilih sudah nonaktif.
	 */
	public static function resolveTransport( array $data, VehicleRepository $vehicles, EmployeeRepository $employees ): array {
		$vehicle_id = (int) ( $data['vehicle_id'] ?? 0 );
		if ( $vehicle_id > 0 ) {
			$vehicle = $vehicles->find( $vehicle_id );
			if ( ! $vehicle ) {
				throw new \InvalidArgumentException( "Kendaraan ID {$vehicle_id} tidak ditemukan." );
			}
			if ( (int) ( $vehicle['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Kendaraan '{$vehicle['name']}' ({$vehicle['plate_no']}) sudah nonaktif — tidak bisa dipilih." );
			}
			$data['vehicle_id'] = $vehicle_id;
			$data['vehicle_no'] = (string) ( $vehicle['plate_no'] ?? '' );
		} else {
			$data['vehicle_id'] = null;
		}

		$driver_id = (int) ( $data['driver_employee_id'] ?? 0 );
		if ( $driver_id > 0 ) {
			$driver = $employees->find( $driver_id );
			if ( ! $driver ) {
				throw new \InvalidArgumentException( "Driver ID {$driver_id} tidak ditemukan." );
			}
			if ( (int) ( $driver['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' sudah nonaktif — tidak bisa dipilih sebagai driver." );
			}
			if ( strtolower( trim( (string) ( $driver['position'] ?? '' ) ) ) !== 'driver' ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' bukan driver (jabatan: {$driver['position']}) — pemilih driver hanya untuk jabatan Driver." );
			}
			$data['driver_employee_id'] = $driver_id;
			$data['driver_name']        = (string) ( $driver['name'] ?? '' );
		} else {
			$data['driver_employee_id'] = null;
		}

		return $data;
	}

	/**
	 * Validasi ulang referensi kendaraan/driver di create() (0.17.5,
	 * port validasi service dari implementasi alternatif Fase C).
	 *
	 * resolveTransport() sudah memvalidasi jalur form, tetapi create()
	 * adalah titik simpan — pemanggil langsung yang melewatkan ID tanpa
	 * lewat resolveTransport() tetap harus ditolak bila ID menunjuk ke
	 * karyawan bukan Driver / nonaktif atau kendaraan nonaktif / tidak
	 * ada. Hanya menolak; snapshot teks tetap urusan pemanggil
	 * (resolveTransport) — tanda tangan surat jalan tetap nama
	 * penerbit, bukan ikut driver.
	 *
	 * @throws \InvalidArgumentException bila referensi tidak valid.
	 */
	private static function validateTransportRefs( array $data, VehicleRepository $vehicles, EmployeeRepository $employees ): void {
		$vehicle_id = (int) ( $data['vehicle_id'] ?? 0 );
		if ( $vehicle_id > 0 ) {
			$vehicle = $vehicles->find( $vehicle_id );
			if ( ! $vehicle ) {
				throw new \InvalidArgumentException( "Kendaraan ID {$vehicle_id} tidak ditemukan." );
			}
			if ( (int) ( $vehicle['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Kendaraan '{$vehicle['name']}' ({$vehicle['plate_no']}) sudah nonaktif — tidak bisa dipilih." );
			}
		}

		$driver_id = (int) ( $data['driver_employee_id'] ?? 0 );
		if ( $driver_id > 0 ) {
			$driver = $employees->find( $driver_id );
			if ( ! $driver ) {
				throw new \InvalidArgumentException( "Driver ID {$driver_id} tidak ditemukan." );
			}
			if ( (int) ( $driver['is_active'] ?? 1 ) !== 1 ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' sudah nonaktif — tidak bisa dipilih sebagai driver." );
			}
			if ( strtolower( trim( (string) ( $driver['position'] ?? '' ) ) ) !== 'driver' ) {
				throw new \InvalidArgumentException( "Karyawan '{$driver['name']}' bukan driver (jabatan: {$driver['position']}) — pemilih driver hanya untuk jabatan Driver." );
			}
		}
	}

	private static function cleanText( $value ): ?string {
		if ( $value === null ) {
			return null;
		}
		$value = trim( (string) $value );
		return $value === '' ? null : $value;
	}
}

<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Auth\Roles;
use SagaraBaja\Core\SurfaceRegistry;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Sales\Frontend\CashierWorkspaceFrontend;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Pengalaman sederhana per role (0.17.73).
 *
 * Satu resolver untuk dashboard, navigasi AppShell, menu wp-admin,
 * dan halaman awal sesudah login. Resolver ini hanya memilih
 * permukaan yang ditampilkan; capability server, slug, URL, action,
 * nonce, tabel, dan aturan bisnis tidak berubah.
 *
 * Tile tampil hanya bila tiga syarat terpenuhi:
 *  1. role pengguna memang memakai tile itu,
 *  2. pengguna memegang capability tile itu,
 *  3. plugin role pemilik permukaan itu aktif.
 *
 * Multi-role menggabungkan tile role-role-nya tanpa duplikat.
 * Administrator WordPress memakai pengalaman Owner, tetapi tile
 * tetap disaring capability aslinya (mis. penggajian/target yang
 * memang hanya Owner tidak ikut tampil).
 */
class RoleExperience {

	public const OWNER     = 'owner';
	public const ADMIN     = 'admin';
	public const MARKETING = 'marketing';
	public const KASIR     = 'kasir';
	public const KARYAWAN  = 'karyawan';

	/** Urutan gabungan multi-role: tanggung jawab terbesar dulu. */
	private const ROLE_ORDER = [ self::OWNER, self::ADMIN, self::KASIR, self::MARKETING, self::KARYAWAN ];

	private const WP_ROLE_MAP = [
		Roles::ROLE_OWNER     => self::OWNER,
		'administrator'       => self::OWNER,
		Roles::ROLE_ADMIN     => self::ADMIN,
		Roles::ROLE_MARKETING => self::MARKETING,
		Roles::ROLE_CASHIER   => self::KASIR,
		Roles::ROLE_EMPLOYEE  => self::KARYAWAN,
		Roles::ROLE_DRIVER    => self::KARYAWAN,
		Roles::ROLE_KENEK     => self::KARYAWAN,
		// Role legacy yang belum ditinjau tidak dinaikkan menjadi
		// Admin. Mereka memakai kerangka Karyawan; tile operasional
		// lama tetap hanya tampil bila capability-nya memang ada
		// lewat definisi legacy di bawah.
		Roles::ROLE_WAREHOUSE => self::KARYAWAN,
		Roles::ROLE_FINANCE   => self::KARYAWAN,
	];

	private const PLUGIN_BY_ROLE = [
		self::OWNER     => 'sagara-baja-owner',
		self::ADMIN     => 'sagara-baja-admin',
		self::MARKETING => 'sagara-baja-marketing',
		self::KASIR     => 'sagara-baja-kasir',
		self::KARYAWAN  => 'sagara-baja-karyawan',
	];

	/**
	 * Definisi tampilan tiap role. Warna aksen sengaja berbeda tetapi
	 * tetap satu keluarga visual: Owner navy, Admin biru, Marketing
	 * teal, Kasir hijau, Karyawan oranye tanah.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function definitions(): array {
		return [
			self::OWNER => [
				'label'       => 'Owner',
				'title'       => 'Ringkasan Owner',
				'subtitle'    => 'Lihat keadaan toko, setujui yang menunggu, lalu cek laporan.',
				'icon'        => '◆',
				'accent'      => '#1e3a8a',
				'accent_dark' => '#172554',
				'accent_soft' => '#dbeafe',
				'primary'     => 'persetujuan-po',
				'landing'     => 'dashboard',
				'tiles'       => [ 'persetujuan-po', 'persetujuan-kasbon', 'retur', 'laporan', 'target-marketing', 'penggajian', 'kendaraan', 'opname', 'peta-alur', 'pengaturan', 'audit-log' ],
				'admin_menus' => [ 'sagara-baja', 'sb-settings', 'sb-audit-log', 'sb-uji-otomatis', 'sb-sales', 'sb-pos', 'sb-customers', 'sb-suppliers', 'sb-shifts', 'sb-delivery-notes', 'sb-sale-returns', 'sb-purchasing', 'sb-receipts', 'sb-supplier-payments', 'sb-cash-bank', 'sb-accounts', 'sb-journals', 'sb-reports', 'sb-products', 'sb-import-products', 'sb-stock-moves', 'sb-vehicles', 'sb-stock-opname', 'sb-employees', 'sb-positions', 'sb-attendance', 'sb-scan-absensi', 'sb-payroll', 'sb-payroll-components', 'sb-sales-targets', 'sb-flow-map' ],
			],
			self::ADMIN => [
				'label'       => 'Admin',
				'title'       => 'Operasional Admin',
				'subtitle'    => 'Urus karyawan, stok, pembelian, dan uang toko hari ini.',
				'icon'        => '▦',
				'accent'      => '#2563eb',
				'accent_dark' => '#1d4ed8',
				'accent_soft' => '#dbeafe',
				'primary'     => 'karyawan',
				'landing'     => 'dashboard',
				'tiles'       => [ 'karyawan', 'absensi-admin', 'stok', 'opname', 'kendaraan', 'pembelian', 'bayar-supplier', 'kas-jurnal', 'penjualan', 'retur', 'peta-alur' ],
				'admin_menus' => [ 'sagara-baja', 'sb-audit-log', 'sb-uji-otomatis', 'sb-sales', 'sb-pos', 'sb-customers', 'sb-suppliers', 'sb-shifts', 'sb-delivery-notes', 'sb-sale-returns', 'sb-purchasing', 'sb-receipts', 'sb-supplier-payments', 'sb-cash-bank', 'sb-accounts', 'sb-journals', 'sb-products', 'sb-import-products', 'sb-stock-moves', 'sb-vehicles', 'sb-stock-opname', 'sb-employees', 'sb-attendance', 'sb-scan-absensi', 'sb-flow-map' ],
			],
			self::MARKETING => [
				'label'       => 'Marketing',
				'title'       => 'Ruang Marketing',
				'subtitle'    => 'Buat PO dan penjualan, cek stok, lalu pantau target Anda.',
				'icon'        => '↗',
				'accent'      => '#0f766e',
				'accent_dark' => '#115e59',
				'accent_soft' => '#ccfbf1',
				'primary'     => 'buat-po',
				'landing'     => 'dashboard',
				'tiles'       => [ 'buat-po', 'pembelian', 'pos', 'penjualan', 'retur', 'stok', 'pelanggan', 'target-saya', 'scan' ],
				'admin_menus' => [ 'sagara-baja', 'sb-sales', 'sb-suppliers', 'sb-delivery-notes', 'sb-sale-returns', 'sb-purchasing', 'sb-attendance', 'sb-scan-absensi' ],
			],
			self::KASIR => [
				'label'       => 'Kasir',
				'title'       => 'Meja Kasir',
				'subtitle'    => 'Terima uang pelanggan sampai lunas, cetak nota, lalu lihat riwayat dan laba.',
				'icon'        => '▣',
				'accent'      => '#15803d',
				'accent_dark' => '#166534',
				'accent_soft' => '#dcfce7',
				'primary'     => 'meja-kasir',
				'landing'     => 'kasir',
				'tiles'       => [ 'meja-kasir', 'terima-uang', 'retur', 'penjualan', 'laba', 'persetujuan-sementara', 'scan-qr', 'scan' ],
				'admin_menus' => [ 'sagara-baja', 'sb-sales', 'sb-pos', 'sb-customers', 'sb-suppliers', 'sb-shifts', 'sb-delivery-notes', 'sb-sale-returns', 'sb-purchasing', 'sb-attendance', 'sb-scan-absensi' ],
			],
			self::KARYAWAN => [
				'label'       => 'Karyawan',
				'title'       => 'Ruang Karyawan',
				'subtitle'    => 'Absensi dulu, lalu riwayat dan pengajuan Anda.',
				'icon'        => '●',
				'accent'      => '#c2410c',
				'accent_dark' => '#9a3412',
				'accent_soft' => '#ffedd5',
				'primary'     => 'scan',
				'landing'     => 'dashboard',
				'tiles'       => [ 'scan', 'riwayat-izin', 'profil-saya', 'kasbon-lembur', 'tugas-pengiriman', 'stok', 'pembelian', 'kas-jurnal' ],
				'admin_menus' => [ 'sagara-baja', 'sb-attendance', 'sb-scan-absensi' ],
			],
		];
	}

	/**
	 * Katalog tile. `component` adalah komponen permukaan yang harus
	 * terdaftar dari plugin role aktif; `plugin_role` menentukan
	 * plugin yang wajib aktif untuk tile itu.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function tile_catalog(): array {
		$dashboard  = PageManager::page_url( 'sb_dashboard_page_id', 'dashboard' );
		$sales      = PageManager::page_url( 'sb_sales_page_id', 'penjualan' );
		$stock      = PageManager::page_url( 'sb_stock_page_id', 'stok' );
		$purchasing = PageManager::page_url( 'sb_purchasing_page_id', 'pembelian' );
		$reports    = PageManager::page_url( 'sb_reports_page_id', 'laporan' );
		$hr         = PageManager::page_url( 'sb_hr_page_id', 'karyawan' );
		$scan       = PageManager::page_url( 'sb_scan_page_id', 'scan-absensi' );
		$payroll    = PageManager::page_url( 'sb_payroll_page_id', 'penggajian' );
		$settings   = PageManager::page_url( 'sb_settings_page_id', 'pengaturan' );
		$pos        = home_url( '/pos/' );
		$kasir      = CashierWorkspaceFrontend::page_url();

		return [
			'persetujuan-po' => [
				'label' => 'Persetujuan PO', 'icon' => '✓',
				'desc' => 'PO Marketing yang menunggu keputusan Anda',
				'caps' => [ Capabilities::APPROVE_PO ], 'component' => 'purchasing_frontend', 'plugin_role' => self::OWNER,
				'url' => $purchasing,
			],
			'persetujuan-kasbon' => [
				'label' => 'Persetujuan Kasbon', 'icon' => '✓',
				'desc' => 'Penjualan kasbon/tempo yang menunggu persetujuan',
				'caps' => [ Capabilities::APPROVE_KASBON ], 'component' => 'sales_frontend', 'plugin_role' => self::OWNER,
				'url' => $sales,
			],
			'laporan' => [
				'label' => 'Laporan Toko', 'icon' => '▤',
				'desc' => 'Laba, kas, piutang, dan keadaan keuangan',
				'caps' => [ Capabilities::VIEW_FINANCIAL_REPORTS, Capabilities::VIEW_ACCOUNTING, Capabilities::VIEW_PROFIT ],
				'component' => 'reports_frontend', 'plugin_role' => self::OWNER,
				'url' => $reports,
			],
			'target-marketing' => [
				'label' => 'Target Marketing', 'icon' => '◎',
				'desc' => 'Atur target dan bonus Marketing bulan ini',
				'caps' => [ Capabilities::MANAGE_SALES_TARGET ], 'component' => 'dashboard_frontend', 'plugin_role' => self::OWNER,
				'url' => $dashboard . '#target-marketing',
			],
			'penggajian' => [
				'label' => 'Penggajian', 'icon' => '▧',
				'desc' => 'Gaji, lembur, kasbon, dan slip karyawan',
				'caps' => [ Capabilities::VIEW_PAYROLL ], 'component' => 'payroll_frontend', 'plugin_role' => self::OWNER,
				'url' => $payroll,
			],
			'pengaturan' => [
				'label' => 'Pengaturan Toko', 'icon' => '⚙',
				'desc' => 'Nama toko, aturan absensi, dan komponen gaji',
				'caps' => [ Capabilities::MANAGE_SETTINGS ], 'component' => 'settings_frontend', 'plugin_role' => self::OWNER,
				'url' => $settings,
			],
			'audit-log' => [
				'label' => 'Audit Log', 'icon' => '☰',
				'desc' => 'Jejak perubahan penting di sistem',
				'caps' => [ Capabilities::VIEW_AUDIT_LOGS ], 'component' => 'admin_audit_menu', 'plugin_role' => self::OWNER,
				'url' => admin_url( 'admin.php?page=sb-audit-log' ),
			],
			'karyawan' => [
				'label' => 'Karyawan', 'icon' => '👥',
				'desc' => 'Data karyawan dan tautan akun login',
				'caps' => [ Capabilities::VIEW_EMPLOYEES ], 'component' => 'hr_frontend', 'plugin_role' => self::ADMIN,
				'url' => $hr,
			],
			'absensi-admin' => [
				'label' => 'Absensi & Izin', 'icon' => '◷',
				'desc' => 'Rekap hadir, terlambat, izin, cuti, dan sakit',
				'caps' => [ Capabilities::RECORD_ATTENDANCE ], 'component' => 'hr_frontend', 'plugin_role' => self::ADMIN,
				'url' => add_query_arg( 'section', 'absensi', $hr ),
			],
			'stok' => [
				'label' => 'Stok & Gudang', 'icon' => '▦',
				'desc' => 'Sisa stok dan mutasi barang',
				'caps' => [ Capabilities::VIEW_INVENTORY ], 'component' => 'stock_frontend', 'plugin_role' => self::ADMIN,
				'url' => $stock,
			],
			'opname' => [
				'label' => 'Hitung Stok (Opname)', 'icon' => '⌕',
				'desc' => 'Cocokkan stok fisik dengan catatan sistem',
				'caps' => [ Capabilities::MANAGE_INVENTORY, Capabilities::APPROVE_STOCK_OPNAME ],
				'component' => 'stock_frontend', 'plugin_role' => self::ADMIN,
				'url' => add_query_arg( 'tab', 'opname', $stock ),
			],
			'kendaraan' => [
				'label' => 'Kendaraan', 'icon' => '▰',
				'desc' => 'Master kendaraan dan nomor plat untuk surat jalan',
				'caps' => [ Capabilities::MANAGE_INVENTORY ], 'component' => 'stock_frontend', 'plugin_role' => self::ADMIN,
				'url' => add_query_arg( [ 'view' => 'master', 'master_tab' => 'vehicles' ], $stock ),
			],
			'pembelian' => [
				'label' => 'Pembelian & Penerimaan', 'icon' => '⇥',
				'desc' => 'PO, barang datang, dan tanda terima',
				'caps' => [ Capabilities::VIEW_PURCHASING ], 'component' => 'purchasing_frontend', 'plugin_role' => self::ADMIN,
				'url' => $purchasing,
			],
			'bayar-supplier' => [
				'label' => 'Bayar Supplier', 'icon' => '⇤',
				'desc' => 'Hutang supplier dan pembayaran yang sudah diterima barangnya',
				'caps' => [ Capabilities::PAY_SUPPLIER ], 'component' => 'reports_frontend', 'plugin_role' => self::ADMIN,
				'url' => $reports,
			],
			'kas-jurnal' => [
				'label' => 'Kas & Jurnal', 'icon' => '▤',
				'desc' => 'Uang masuk-keluar dan jurnal otomatis transaksi',
				'caps' => [ Capabilities::VIEW_ACCOUNTING ], 'component' => 'reports_frontend', 'plugin_role' => self::ADMIN,
				'url' => add_query_arg( 'report', 'kas', $reports ),
			],
			'penjualan' => [
				'label' => 'Penjualan', 'icon' => '▣',
				'desc' => 'Daftar penjualan, invoice, nota, dan surat jalan',
				'caps' => [ Capabilities::VIEW_SALES ], 'component' => 'sales_frontend', 'plugin_role' => self::ADMIN,
				'url' => $sales,
			],
			'retur' => [
				'label' => 'Retur Tukar Barang', 'icon' => '↩',
				'desc' => 'Barang kembali, pengganti, stok masuk/keluar, dan cetak ulang nota',
				'caps' => [ Capabilities::CREATE_SALE_RETURN, Capabilities::VIEW_SALES ], 'component' => 'sales_frontend', 'plugin_role' => self::ADMIN,
				'url' => add_query_arg( 'view', 'retur', $sales ),
			],
			'buat-po' => [
				'label' => 'Buat PO', 'icon' => '+',
				'desc' => 'Pesan barang ke supplier untuk disetujui Owner',
				'caps' => [ Capabilities::MANAGE_PURCHASING ], 'component' => 'purchasing_frontend', 'plugin_role' => self::MARKETING,
				'url' => add_query_arg( 'view', 'new', $purchasing ),
			],
			'pos' => [
				'label' => 'Kasir (POS)', 'icon' => '▣',
				'desc' => 'Jual barang dan terima pembayaran',
				// 0.17.89: PROCESS_SALE saja (kasir) tidak cukup —
				// kasir tidak lagi berjualan di POS.
				'caps' => [ Capabilities::ACCESS_POS, Capabilities::CREATE_SALES ],
				'component' => 'pos_frontend', 'plugin_role' => self::KASIR,
				'url' => $pos,
			],
			// 0.17.89: meja kasir terpisah dari POS.
			'meja-kasir' => [
				'label' => 'Meja Kasir', 'icon' => '⇤',
				'desc' => 'Antrean tagihan, terima uang lunas, dokumen, laba harian',
				'caps' => [ Capabilities::PROCESS_SALE ], 'component' => 'cashier_workspace_frontend', 'plugin_role' => self::KASIR,
				'url' => $kasir,
			],
			'pelanggan' => [
				'label' => 'Pelanggan', 'icon' => '◎',
				'desc' => 'Tambah dan lihat pelanggan Anda',
				'caps' => [ Capabilities::CREATE_SALES, Capabilities::PROCESS_SALE ],
				'component' => 'sales_frontend', 'plugin_role' => self::MARKETING,
				'url' => add_query_arg( 'view', 'customers', $sales ),
			],
			'target-saya' => [
				'label' => 'Target Saya', 'icon' => '◎',
				'desc' => 'Progres penjualan lunas dan bonus Anda',
				'caps' => [ Capabilities::CREATE_SALES ], 'component' => 'dashboard_frontend', 'plugin_role' => self::MARKETING,
				'url' => $dashboard . '#target-marketing',
			],
			'terima-uang' => [
				'label' => 'Terima Uang', 'icon' => '⇤',
				'desc' => 'Penjualan Marketing yang belum dibayar',
				'caps' => [ Capabilities::PROCESS_SALE ], 'component' => 'cashier_workspace_frontend', 'plugin_role' => self::KASIR,
				'url' => $kasir,
			],
			'shift' => [
				'label' => 'Shift Kasir', 'icon' => '◷',
				'desc' => 'Buka/tutup shift dan modal laci dari POS',
				'caps' => [ Capabilities::MANAGE_SHIFTS ], 'component' => 'pos_frontend', 'plugin_role' => self::KASIR,
				'url' => $pos,
			],
			'persetujuan-sementara' => [
				'label' => 'Persetujuan Sementara', 'icon' => '✓',
				'desc' => 'Setujui PO/kasbon bila Owner tidak di tempat',
				'caps' => [ Capabilities::APPROVE_PO, Capabilities::APPROVE_KASBON ],
				'component' => 'purchasing_frontend', 'plugin_role' => self::KASIR,
				'url' => $purchasing,
			],
			'scan-qr' => [
				'label' => 'Scan QR Karyawan', 'icon' => '▦',
				'desc' => 'Catat masuk/pulang karyawan dari QR mereka',
				'caps' => [ Capabilities::SCAN_EMPLOYEE_QR ], 'component' => 'scan_frontend', 'plugin_role' => self::KASIR,
				'url' => $scan,
			],
			'scan' => [
				'label' => 'Absensi Saya', 'icon' => '◉',
				'desc' => 'Scan masuk dan pulang dari HP Anda',
				'caps' => [ Capabilities::RECORD_ATTENDANCE ], 'component' => 'scan_frontend', 'plugin_role' => self::KARYAWAN,
				'url' => add_query_arg( 'mode', 'self', $scan ),
			],
			'riwayat-izin' => [
				'label' => 'Riwayat & Izin/Sakit', 'icon' => '☰',
				'desc' => 'Lihat rekap absensi dan ajukan izin, cuti, atau sakit',
				'caps' => [ Capabilities::RECORD_ATTENDANCE ], 'component' => 'hr_frontend', 'plugin_role' => self::KARYAWAN,
				'url' => add_query_arg( 'section', 'absensi', $hr ),
			],
			'profil-saya' => [
				'label' => 'Profil Saya', 'icon' => '●',
				'desc' => 'Nama, jabatan, dan status absensi Anda',
				'caps' => [ Capabilities::VIEW_OWN_DATA, Capabilities::RECORD_ATTENDANCE ],
				'component' => 'hr_frontend', 'plugin_role' => self::KARYAWAN,
				'url' => add_query_arg( 'section', 'absensi', $hr ),
			],
			'kasbon-lembur' => [
				'label' => 'Kasbon & Lembur', 'icon' => '▧',
				'desc' => 'Pengajuan kasbon dan lembur yang tersedia untuk akun Anda',
				'caps' => [ Capabilities::VIEW_PAYROLL ], 'component' => 'payroll_frontend', 'plugin_role' => self::OWNER,
				'url' => add_query_arg( 'view', 'advances', $payroll ),
			],
			'tugas-pengiriman' => [
				'label' => 'Tugas Pengiriman', 'icon' => '⇥',
				'desc' => 'Surat jalan dan pengiriman yang bisa Anda lihat',
				'caps' => [ Capabilities::VIEW_SALES ], 'component' => 'cashier_workspace_frontend', 'plugin_role' => self::KASIR,
				'url' => add_query_arg( 'tab', 'dokumen', $kasir ),
			],
			// Tile lama yang masih dirujuk tes/self-test dan berguna
			// sebagai jalan pintas sekunder role tertentu.
			'katalog' => [
				'label' => 'Katalog Produk', 'icon' => '▦',
				'desc' => 'Daftar barang, SKU, ketebalan, dan harga',
				'caps' => [ Capabilities::VIEW_INVENTORY ], 'component' => 'stock_frontend', 'plugin_role' => self::ADMIN,
				'url' => add_query_arg( [ 'view' => 'master', 'master_tab' => 'products' ], $stock ),
			],
			'laba' => [
				'label' => 'Laba Kotor & Bersih', 'icon' => '↗',
				'desc' => 'Laba harian (rekap, total saja)',
				'caps' => [ Capabilities::VIEW_PROFIT ], 'component' => 'cashier_workspace_frontend', 'plugin_role' => self::KASIR,
				'url' => add_query_arg( 'tab', 'laba', $kasir ),
			],
			'pembukuan' => [
				'label' => 'Pembukuan & Laporan', 'icon' => '▤',
				'desc' => 'Jurnal, kas & bank, dan laporan keuangan',
				'caps' => [ Capabilities::VIEW_ACCOUNTING, Capabilities::VIEW_FINANCIAL_REPORTS ],
				'component' => 'reports_frontend', 'plugin_role' => self::ADMIN,
				'url' => $reports,
			],
			'uji-otomatis' => [
				'label' => 'Uji Otomatis', 'icon' => '✓',
				'desc' => 'Periksa alur Marketing, Kasir, dan Owner',
				'caps' => [ Capabilities::RUN_SELF_TEST ], 'component' => 'self_test_frontend', 'plugin_role' => self::OWNER,
				'url' => PageManager::page_url( 'sb_self_test_page_id', 'uji-otomatis' ),
			],
			'peta-alur' => [
				'label' => 'Peta Alur', 'icon' => '◇',
				'desc' => 'Siapa mengerjakan apa dan data mengalir ke mana',
				'caps' => [ Capabilities::VIEW_FLOW_MAP ], 'component' => 'flow_map_frontend', 'plugin_role' => self::OWNER,
				'url' => PageManager::page_url( 'sb_flow_map_page_id', 'peta-alur' ),
			],
		];
	}

	/** Label/deskripsi tile yang berbeda menurut role pemakainya. */
	private static function tile_overrides(): array {
		return [
			self::OWNER => [
				'laporan' => [ 'label' => 'Laporan Toko' ],
				'pos' => [ 'plugin_role' => self::OWNER ],
				'penjualan' => [ 'plugin_role' => self::OWNER ],
				'retur' => [ 'label' => 'Retur Tukar Barang', 'desc' => 'Semua retur: barang kembali, pengganti, stok, dan kasir pemroses', 'plugin_role' => self::OWNER ],
				'stok' => [ 'plugin_role' => self::OWNER ],
				'katalog' => [ 'plugin_role' => self::OWNER ],
				'opname' => [ 'plugin_role' => self::OWNER ],
				'kendaraan' => [ 'plugin_role' => self::OWNER ],
				'pembelian' => [ 'label' => 'Pembelian', 'plugin_role' => self::OWNER ],
				'karyawan' => [ 'plugin_role' => self::OWNER ],
				'scan' => [ 'plugin_role' => self::OWNER ],
				'pembukuan' => [ 'plugin_role' => self::OWNER ],
			],
			self::ADMIN => [
				'pos' => [ 'plugin_role' => self::ADMIN ],
				'scan' => [ 'label' => 'Scan QR Karyawan', 'desc' => 'Catat masuk/pulang karyawan dari QR mereka', 'plugin_role' => self::ADMIN ],
				'pembelian' => [ 'label' => 'Pembelian & Penerimaan' ],
				'penjualan' => [ 'label' => 'Penjualan', 'desc' => 'Pantau penjualan, invoice, dan surat jalan' ],
				'retur' => [ 'label' => 'Retur Tukar Barang', 'desc' => 'Pantau barang kembali, pengganti, dan mutasi stok retur' ],
				'peta-alur' => [ 'plugin_role' => self::ADMIN ],
				// Audit B: Admin mendeklarasikan self_test_frontend
				// sendiri — tile Uji tidak boleh menunggu plugin Owner.
				'uji-otomatis' => [ 'plugin_role' => self::ADMIN ],
			],
			self::MARKETING => [
				'pembelian' => [ 'label' => 'PO Saya', 'desc' => 'PO yang Anda buat dan status persetujuannya', 'plugin_role' => self::MARKETING ],
				'pos'       => [ 'label' => 'Buat Penjualan', 'desc' => 'Buat nota/invoice — pembayaran diterima Kasir', 'plugin_role' => self::MARKETING ],
				'penjualan' => [ 'label' => 'Penjualan Saya', 'desc' => 'Penjualan yang Anda buat', 'plugin_role' => self::MARKETING ],
				'retur' => [ 'label' => 'Retur Penjualan Saya', 'desc' => 'Retur atas penjualan Anda yang diproses kasir', 'plugin_role' => self::MARKETING ],
				'stok'      => [ 'label' => 'Lihat Stok', 'desc' => 'Jumlah stok barang, tanpa harga modal', 'plugin_role' => self::MARKETING ],
				'scan'      => [ 'plugin_role' => self::MARKETING ],
				'katalog'   => [ 'plugin_role' => self::MARKETING ],
			],
			self::KASIR => [
				// 0.17.89: kasir tidak lagi memakai POS; tile penjualan
				// mengarah ke dokumen meja kasir.
				'penjualan' => [ 'label' => 'Dokumen & Riwayat', 'desc' => 'Invoice, surat jalan, bukti bayar, dan retur', 'url' => add_query_arg( 'tab', 'dokumen', CashierWorkspaceFrontend::page_url() ), 'plugin_role' => self::KASIR ],
				'retur' => [ 'label' => 'Retur Tukar Barang', 'desc' => 'Proses dan lacak barang kembali serta penggantinya', 'url' => add_query_arg( 'tab', 'retur', CashierWorkspaceFrontend::page_url() ), 'component' => 'cashier_workspace_frontend', 'plugin_role' => self::KASIR ],
				'scan'      => [ 'plugin_role' => self::KASIR ],
				'katalog'   => [ 'plugin_role' => self::KASIR ],
			],
			self::KARYAWAN => [
				'stok'      => [ 'label' => 'Lihat Stok', 'desc' => 'Stok barang untuk pekerjaan gudang Anda', 'plugin_role' => self::ADMIN ],
				'pembelian' => [ 'label' => 'Penerimaan Barang', 'desc' => 'Barang datang yang perlu diterima', 'plugin_role' => self::ADMIN ],
				'kas-jurnal' => [ 'label' => 'Kas & Jurnal', 'desc' => 'Pembukuan yang memang menjadi hak akun Anda', 'plugin_role' => self::ADMIN ],
			],
		];
	}

	/**
	 * Role pengalaman dari role WordPress. Bila role Sagara tidak
	 * terbaca (mis. tes lama hanya memasang capability), role
	 * disimpulkan dari capability pembeda agar tampilan tetap benar.
	 *
	 * @param string[] $wp_roles
	 * @param array<int|string,bool|string> $caps Daftar cap atau peta cap=>bool.
	 * @return string[]
	 */
	public static function experience_roles( array $wp_roles, array $caps = [] ): array {
		$roles = [];
		foreach ( $wp_roles as $wp_role ) {
			$mapped = self::WP_ROLE_MAP[ (string) $wp_role ] ?? null;
			if ( $mapped !== null ) {
				$roles[] = $mapped;
			}
		}
		$roles = array_values( array_unique( $roles ) );
		if ( $roles !== [] ) {
			return self::sort_roles( $roles );
		}

		$cap_set = self::cap_set( $caps );
		if ( isset( $cap_set[ Capabilities::MANAGE_SETTINGS ] ) || isset( $cap_set[ Capabilities::MANAGE_SALES_TARGET ] ) ) {
			return [ self::OWNER ];
		}
		if ( isset( $cap_set[ Capabilities::MANAGE_EMPLOYEES ] ) || isset( $cap_set[ Capabilities::APPROVE_LEAVE ] ) ) {
			return [ self::ADMIN ];
		}
		if ( isset( $cap_set[ Capabilities::PROCESS_SALE ] ) ) {
			return [ self::KASIR ];
		}
		if ( isset( $cap_set[ Capabilities::CREATE_SALES ] ) && isset( $cap_set[ Capabilities::MANAGE_PURCHASING ] ) ) {
			return [ self::MARKETING ];
		}
		if ( isset( $cap_set[ Capabilities::RECORD_ATTENDANCE ] ) || isset( $cap_set[ Capabilities::VIEW_OWN_DATA ] ) ) {
			return [ self::KARYAWAN ];
		}
		if ( isset( $cap_set[ Capabilities::VIEW_INVENTORY ] ) || isset( $cap_set[ Capabilities::VIEW_PURCHASING ] ) ) {
			// Akun operasional lama tanpa role terbaca: kerangka
			// Admin hanya untuk tile stok/pembelian yang cap-nya ada.
			return [ self::ADMIN ];
		}
		return [];
	}

	/**
	 * Pengalaman lengkap untuk sekumpulan role/capability.
	 *
	 * @param string[] $wp_roles
	 * @param array<int|string,bool|string> $caps
	 * @param string[]|null $active_plugins Slug plugin role aktif; null = baca registry.
	 * @return array<string,mixed>
	 */
	public static function experience_for( array $wp_roles, array $caps = [], ?array $active_plugins = null, string $position = '' ): array {
		$roles       = self::experience_roles( $wp_roles, $caps );
		$cap_set     = self::cap_set( $caps );
		$active      = self::active_plugin_set( $active_plugins );
		$definitions = self::definitions();
		$catalog     = self::tile_catalog();
		$overrides   = self::tile_overrides();

		$primary_role = $roles[0] ?? self::KARYAWAN;
		$definition   = $definitions[ $primary_role ];
		$tiles        = [];
		$seen         = [];

		foreach ( $roles as $role ) {
			foreach ( $definitions[ $role ]['tiles'] as $key ) {
				if ( isset( $seen[ $key ] ) || ! isset( $catalog[ $key ] ) ) {
					continue;
				}
				$tile = array_merge( $catalog[ $key ], $overrides[ $role ][ $key ] ?? [] );
				if ( ! self::tile_is_visible( $tile, $cap_set, $active, $active_plugins === null ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$tiles[]      = [
					'key'     => $key,
					'label'   => (string) $tile['label'],
					'icon'    => (string) $tile['icon'],
					'desc'    => (string) $tile['desc'],
					'url'     => (string) $tile['url'],
					'role'    => $role,
					'primary' => $key === $definition['primary'] && $role === $primary_role,
				];
			}
		}

		// Tile sekunder lama yang memang menjadi hak role utama tetap
		// tersedia di navigasi Owner/Admin tanpa memenuhi dashboard:
		// katalog, pembukuan, uji otomatis, peta alur, dan laba Kasir.
		$nav_tiles = $tiles;
		$secondary = [
			self::OWNER => [ 'pos', 'penjualan', 'stok', 'katalog', 'opname', 'pembelian', 'karyawan', 'scan', 'pembukuan', 'uji-otomatis', 'peta-alur' ],
			self::ADMIN => [ 'pos', 'katalog', 'scan', 'pembukuan', 'uji-otomatis', 'peta-alur' ],
			self::MARKETING => [ 'katalog' ],
			// 0.17.89: kasir tidak mendapat jalan pintas katalog.
			self::KASIR => [],
		];
		foreach ( $roles as $role ) {
			foreach ( $secondary[ $role ] ?? [] as $key ) {
				if ( isset( $seen[ $key ] ) || ! isset( $catalog[ $key ] ) ) {
					continue;
				}
				$tile = array_merge( $catalog[ $key ], $overrides[ $role ][ $key ] ?? [] );
				if ( ! self::tile_is_visible( $tile, $cap_set, $active, $active_plugins === null ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$nav_tiles[]  = [
					'key' => $key, 'label' => (string) $tile['label'], 'icon' => (string) $tile['icon'],
					'desc' => (string) $tile['desc'], 'url' => (string) $tile['url'], 'role' => $role, 'primary' => false,
				];
			}
		}

		$role_labels = array_map( static fn( string $role ): string => (string) $definitions[ $role ]['label'], $roles );
		if ( $position !== '' && in_array( self::KARYAWAN, $roles, true ) ) {
			$role_labels[] = $position;
		}

		return [
			'roles'        => $roles,
			'primary_role' => $primary_role,
			'label'        => (string) $definition['label'],
			'role_labels'  => array_values( array_unique( $role_labels ) ),
			'title'        => (string) $definition['title'],
			'subtitle'     => (string) $definition['subtitle'],
			'icon'         => (string) $definition['icon'],
			'accent'       => (string) $definition['accent'],
			'accent_dark'  => (string) $definition['accent_dark'],
			'accent_soft'  => (string) $definition['accent_soft'],
			'position'     => $position,
			'tiles'        => $tiles,
			'nav_tiles'    => $nav_tiles,
			'landing'      => (string) $definition['landing'],
		];
	}

	/** @return array<string,mixed> */
	public static function current_experience(): array {
		$user  = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$roles = is_object( $user ) && isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : [];
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'sb_current_experience_roles', $roles );
			if ( is_array( $filtered ) ) {
				$roles = $filtered;
			}
		}
		$caps  = [];
		if ( function_exists( 'current_user_can' ) ) {
			foreach ( Roles::get_all_capabilities() as $cap ) {
				if ( current_user_can( $cap ) ) {
					$caps[] = $cap;
				}
			}
			if ( current_user_can( 'manage_options' ) ) {
				$caps[] = 'manage_options';
			}
		}
		return self::experience_for( $roles, $caps, null, self::current_position() );
	}

	/** @return array<int,array<string,mixed>> */
	public static function tiles_for_current_user(): array {
		return self::current_experience()['tiles'];
	}

	/**
	 * Navigasi AppShell: Beranda role + tile navigasi role itu saja.
	 *
	 * @return array<int,array{key:string,label:string,url:string}>
	 */
	public static function nav_items_for( array $experience ): array {
		$items = [ [
			'key'   => 'dashboard',
			'label' => 'Beranda ' . (string) $experience['label'],
			'url'   => PageManager::page_url( 'sb_dashboard_page_id', 'dashboard' ),
		] ];
		foreach ( $experience['nav_tiles'] as $tile ) {
			$items[] = [ 'key' => (string) $tile['key'], 'label' => (string) $tile['label'], 'url' => (string) $tile['url'] ];
		}
		return $items;
	}

	/**
	 * Halaman awal sesudah login. Kasir murni langsung ke meja
	 * kasir (/kasir/); role lain ke dashboard role-nya.
	 * Administrator WordPress tetap ke tujuan bawaan agar pekerjaan
	 * instalasi tidak berubah.
	 *
	 * @param string[] $wp_roles
	 * @param array<int|string,bool|string> $caps
	 * @param string[]|null $active_plugins
	 */
	public static function landing_url_for( array $wp_roles, array $caps, ?array $active_plugins, string $default ): string {
		if ( in_array( 'administrator', $wp_roles, true ) && ! in_array( Roles::ROLE_OWNER, $wp_roles, true ) ) {
			return $default;
		}
		$experience = self::experience_for( $wp_roles, $caps, $active_plugins );
		if ( $experience['roles'] === [] ) {
			return $default;
		}
		$active = self::active_plugin_set( $active_plugins );
		if ( $experience['landing'] === 'kasir'
			&& self::plugin_is_active( self::KASIR, $active )
			&& self::component_is_declared( 'cashier_workspace_frontend', $active_plugins ) ) {
			return CashierWorkspaceFrontend::page_url();
		}
		if ( $experience['landing'] === 'pos'
			&& self::plugin_is_active( self::KASIR, $active )
			&& self::component_is_declared( 'pos_frontend', $active_plugins ) ) {
			return home_url( '/pos/' );
		}
		if ( self::component_is_declared( 'dashboard_frontend', $active_plugins ) ) {
			return PageManager::page_url( 'sb_dashboard_page_id', 'dashboard' );
		}
		return home_url( '/' );
	}

	/** @return string[] Semua slug submenu Sagara yang dikenal. */
	public static function all_admin_menu_slugs(): array {
		return self::definitions()[ self::OWNER ]['admin_menus'];
	}

	/**
	 * Submenu wp-admin yang relevan untuk role ini. Ini hanya
	 * menyembunyikan menu; halaman dan capability tidak dihapus.
	 * Administrator/Owner tetap melihat seluruh menu yang haknya ada.
	 *
	 * @param string[] $wp_roles
	 * @param array<int|string,bool|string> $caps
	 * @param string[]|null $active_plugins
	 * @return string[]
	 */
	public static function admin_menu_slugs_for( array $wp_roles, array $caps = [], ?array $active_plugins = null ): array {
		$roles       = self::experience_roles( $wp_roles, $caps );
		$definitions = self::definitions();
		$active      = self::active_plugin_set( $active_plugins );
		$slugs       = [];
		foreach ( $roles as $role ) {
			if ( ! self::plugin_is_active( $role, $active ) && ! in_array( 'administrator', $wp_roles, true ) ) {
				continue;
			}
			foreach ( $definitions[ $role ]['admin_menus'] as $slug ) {
				$slugs[] = $slug;
			}
		}
		if ( $slugs === [] ) {
			return [ 'sagara-baja' ];
		}
		// Pertahankan urutan menu lama, bukan urutan role.
		$wanted = array_fill_keys( $slugs, true );
		return array_values( array_filter(
			self::all_admin_menu_slugs(),
			static fn( string $slug ): bool => isset( $wanted[ $slug ] )
		) );
	}

	/** Sembunyikan submenu Sagara yang tidak relevan untuk user ini. */
	public static function prune_admin_menus(): void {
		if ( ! function_exists( 'remove_submenu_page' ) || ! function_exists( 'wp_get_current_user' ) ) {
			return;
		}
		$user  = wp_get_current_user();
		$roles = is_object( $user ) && isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : [];
		$caps  = [];
		if ( function_exists( 'current_user_can' ) ) {
			foreach ( Roles::get_all_capabilities() as $cap ) {
				if ( current_user_can( $cap ) ) {
					$caps[] = $cap;
				}
			}
		}
		$visible = array_fill_keys( self::admin_menu_slugs_for( $roles, $caps ), true );
		foreach ( self::all_admin_menu_slugs() as $slug ) {
			if ( $slug !== 'sagara-baja' && ! isset( $visible[ $slug ] ) ) {
				remove_submenu_page( 'sagara-baja', $slug );
			}
		}
	}

	/** Jabatan karyawan tertaut akun login, bila ada. */
	private static function current_position(): string {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return '';
		}
		try {
			$employee = ( new EmployeeRepository() )->findByUserId( $user_id );
			return is_array( $employee ) ? trim( (string) ( $employee['position'] ?? '' ) ) : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** @param string[] $roles @return string[] */
	private static function sort_roles( array $roles ): array {
		$order = array_flip( self::ROLE_ORDER );
		usort( $roles, static fn( string $a, string $b ): int => ( $order[ $a ] ?? 99 ) <=> ( $order[ $b ] ?? 99 ) );
		return $roles;
	}

	/**
	 * @param array<int|string,bool|string> $caps
	 * @return array<string,bool>
	 */
	private static function cap_set( array $caps ): array {
		$set = [];
		foreach ( $caps as $key => $value ) {
			if ( is_string( $key ) && $value ) {
				$set[ $key ] = true;
			} elseif ( is_string( $value ) && $value !== '' ) {
				$set[ $value ] = true;
			}
		}
		return $set;
	}

	/**
	 * Plugin role aktif. Audit B: registry yang SUDAH difinalisasi
	 * (plugins_loaded selesai) tetapi kosong berarti TIDAK ADA
	 * plugin role aktif (Core aktif sendiri) — bukan semua aktif.
	 * Sebelum finalisasi (harness/self-test yang belum memuat
	 * plugin role) permukaan lama tetap dianggap aktif agar bisa
	 * diuji; di WordPress nyata render selalu sesudah finalisasi.
	 *
	 * @param string[]|null $active_plugins
	 * @return array<string,bool>
	 */
	private static function active_plugin_set( ?array $active_plugins ): array {
		if ( $active_plugins === null ) {
			$active_plugins = SurfaceRegistry::active_role_plugins();
			if ( $active_plugins === [] && ! SurfaceRegistry::is_finalized() ) {
				$active_plugins = array_values( self::PLUGIN_BY_ROLE );
			}
		}
		return array_fill_keys( $active_plugins, true );
	}

	/** @param array<string,bool> $active */
	private static function plugin_is_active( string $role, array $active ): bool {
		$slug = self::PLUGIN_BY_ROLE[ $role ] ?? '';
		return $slug !== '' && isset( $active[ $slug ] );
	}

	/** @param string[]|null $active_plugins */
	private static function component_is_declared( string $component, ?array $active_plugins ): bool {
		if ( $active_plugins !== null ) {
			// Tes matriks memberi daftar plugin eksplisit; komponen
			// dianggap ada bila plugin pemiliknya aktif. Pemetaan
			// komponen per plugin tetap dijaga SurfaceCatalog.
			return $active_plugins !== [];
		}
		if ( ! SurfaceRegistry::is_finalized() ) {
			return true;
		}
		// Finalisasi kosong = Core sendiri: komponen belum terdaftar.
		return SurfaceRegistry::is_declared( $component );
	}

	/**
	 * @param array<string,mixed> $tile
	 * @param array<string,bool> $cap_set
	 * @param array<string,bool> $active
	 */
	private static function tile_is_visible( array $tile, array $cap_set, array $active, bool $check_registry = true ): bool {
		if ( ! self::plugin_is_active( (string) $tile['plugin_role'], $active ) ) {
			return false;
		}
		if ( $check_registry && SurfaceRegistry::is_finalized()
			&& ! SurfaceRegistry::is_declared( (string) $tile['component'] ) ) {
			return false;
		}
		foreach ( (array) $tile['caps'] as $cap ) {
			if ( isset( $cap_set[ $cap ] ) ) {
				return true;
			}
		}
		return false;
	}
}

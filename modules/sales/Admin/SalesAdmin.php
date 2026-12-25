<?php
namespace SagaraBaja\Modules\Sales\Admin;

use SagaraBaja\Modules\Sales\Services\SaleService;
use SagaraBaja\Modules\Sales\Services\SaleReturnService;
use SagaraBaja\Modules\Sales\Services\SaleReturnPrintService;
use SagaraBaja\Modules\Sales\Services\ShiftService;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\DeliveryNoteService;
use SagaraBaja\Modules\Sales\Services\DeliveryNotePrintService;
use SagaraBaja\Modules\Sales\Services\ReturnDocumentItems;
use SagaraBaja\Modules\Sales\Repositories\CustomerRepository;
use SagaraBaja\Modules\Sales\Repositories\SupplierRepository;
use SagaraBaja\Core\Document\NumberingService;
use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Core\Helpers\MoneyFormat;
use SagaraBaja\Core\Helpers\StatusLabel;
use SagaraBaja\Core\Helpers\SbTime;
use SagaraBaja\Modules\Inventory\Services\StockService;
use SagaraBaja\Modules\Inventory\Repositories\VehicleRepository;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Core\Audit\AuditLogger;
use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Settings\SettingsRepository;
use SagaraBaja\Modules\Accounting\Services\JournalService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * SalesAdmin
 *
 * Halaman admin WordPress untuk modul Sales:
 *   - Master Pelanggan
 *   - Master Supplier
 *   - Daftar & Buat Penjualan (resmi & non-resmi)
 *   - Manajemen Shift Kasir
 *   - Cetak Invoice (HTML print)
 *
 * Setiap aksi POST diperiksa:
 *   1. current_user_can() dengan capability yang tepat.
 *   2. nonce WordPress.
 *   3. Validasi diserahkan ke Service layer.
 */
class SalesAdmin {

	private SaleService $sale_service;
	private SaleReturnService $return_service;
	private SaleReturnPrintService $return_print;
	private ShiftService $shift_service;
	private PdfInvoiceService $pdf_service;
	private DeliveryNoteService $delivery_notes;
	private DeliveryNotePrintService $delivery_print;
	private CustomerRepository $customers;
	private SupplierRepository $suppliers;
	private AuditLogger $audit;
	private SettingsRepository $settings;

	public function __construct(
		SaleService $sale_service,
		ShiftService $shift_service,
		PdfInvoiceService $pdf_service,
		CustomerRepository $customers,
		SupplierRepository $suppliers,
		AuditLogger $audit,
		SettingsRepository $settings,
		?DeliveryNoteService $delivery_notes = null,
		?DeliveryNotePrintService $delivery_print = null,
		?SaleReturnService $return_service = null,
		?SaleReturnPrintService $return_print = null
	) {
		$this->sale_service  = $sale_service;
		$this->shift_service = $shift_service;
		$this->pdf_service   = $pdf_service;
		$this->customers     = $customers;
		$this->suppliers     = $suppliers;
		$this->audit         = $audit;
		$this->settings      = $settings;
		$this->delivery_notes = $delivery_notes ?? new DeliveryNoteService( $GLOBALS['wpdb'], new NumberingService( $GLOBALS['wpdb'] ) );
		$this->delivery_print = $delivery_print ?? new DeliveryNotePrintService();
		// 0.17.11 Gel.3 (S10): retur penjualan. Bila tidak disuntikkan
		// (tes lama / pemanggil lama), dibangun dari service yang sama
		// dengan SaleService agar jurnal + stok tetap satu jalur.
		$this->return_service = $return_service ?? new SaleReturnService(
			$GLOBALS['wpdb'],
			new NumberingService( $GLOBALS['wpdb'] ),
			new StockService( $GLOBALS['wpdb'] ),
			$sale_service,
			new JournalService( $GLOBALS['wpdb'], new NumberingService( $GLOBALS['wpdb'] ) )
		);
		$this->return_print = $return_print ?? new SaleReturnPrintService();
	}

	public static function register(): void {
		$instance = self::boot();
		add_action( 'admin_menu', [ $instance, 'addMenus' ] );
		add_action( 'admin_post_sb_sale_draft',    [ $instance, 'handleSaleDraft' ] );
		add_action( 'admin_post_sb_sale_publish',  [ $instance, 'handleSalePublish' ] );
		add_action( 'admin_post_sb_sale_void',     [ $instance, 'handleSaleVoid' ] );
		add_action( 'admin_post_sb_add_payment',   [ $instance, 'handleAddPayment' ] );
		add_action( 'admin_post_sb_shift_open',    [ $instance, 'handleShiftOpen' ] );
		add_action( 'admin_post_sb_shift_close',   [ $instance, 'handleShiftClose' ] );
		add_action( 'admin_post_sb_save_customer', [ $instance, 'handleSaveCustomer' ] );
		add_action( 'admin_post_sb_deactivate_customer', [ $instance, 'handleDeactivateCustomer' ] );
		add_action( 'admin_post_sb_move_customer', [ $instance, 'handleMoveCustomer' ] );
		add_action( 'admin_post_sb_save_supplier', [ $instance, 'handleSaveSupplier' ] );
		// Cetak invoice: GET param action=sb_print_invoice
		add_action( 'admin_post_sb_print_invoice', [ $instance, 'handlePrintInvoice' ] );
		// Surat jalan: buat / void (POST) + cetak (GET via admin-post)
		add_action( 'admin_post_sb_delivery_note_create', [ $instance, 'handleDeliveryNoteCreate' ] );
		add_action( 'admin_post_sb_delivery_note_void',   [ $instance, 'handleDeliveryNoteVoid' ] );
		add_action( 'admin_post_sb_print_delivery_note',  [ $instance, 'handlePrintDeliveryNote' ] );
		// Retur penjualan (0.17.11 Gel.3, S10): buat / batal (POST) + cetak (GET via admin-post)
		add_action( 'admin_post_sb_sale_return_create', [ $instance, 'handleSaleReturnCreate' ] );
		add_action( 'admin_post_sb_sale_return_void',   [ $instance, 'handleSaleReturnVoid' ] );
		add_action( 'admin_post_sb_print_sale_return',  [ $instance, 'handlePrintSaleReturn' ] );
	}

	private static function boot(): self {
		global $wpdb;
		$numbering   = new NumberingService( $wpdb );
		$stock       = new StockService( $wpdb );
		$audit       = new AuditLogger( $wpdb );
		$settings    = new SettingsRepository( $wpdb );
		$journal     = new JournalService( $wpdb, $numbering );
		return new self(
			new SaleService( $wpdb, $numbering, $stock, $journal ),
			new ShiftService( $wpdb ),
			new PdfInvoiceService(),
			new CustomerRepository( $wpdb ),
			new SupplierRepository( $wpdb ),
			$audit,
			$settings,
			new DeliveryNoteService( $wpdb, $numbering ),
			new DeliveryNotePrintService()
		);
	}

	// ── Menu ─────────────────────────────────────────────────────────────────

	public function addMenus(): void {
		add_submenu_page( 'sagara-baja', 'Penjualan',  'Penjualan',  'sb_view_sales',     'sb-sales',     [ $this, 'pageSaleList' ] );
		add_submenu_page( 'sagara-baja', 'Kasir / POS', 'Kasir / POS', 'sb_process_sale', 'sb-pos',       [ $this, 'pagePOS' ] );
		add_submenu_page( 'sagara-baja', 'Pelanggan',  'Pelanggan',  'sb_process_sale',   'sb-customers', [ $this, 'pageCustomers' ] ); // SEDANG Tema 6: master pelanggan bukan untuk sb_view_sales saja (Marketing)
		add_submenu_page( 'sagara-baja', 'Supplier',   'Supplier',   'sb_view_sales',     'sb-suppliers', [ $this, 'pageSuppliers' ] );
		add_submenu_page( 'sagara-baja', 'Shift Kasir','Shift Kasir','sb_manage_shifts',  'sb-shifts',    [ $this, 'pageShifts' ] );
		add_submenu_page( 'sagara-baja', 'Surat Jalan','Surat Jalan','sb_view_sales',     'sb-delivery-notes', [ $this, 'pageDeliveryNotes' ] );
		add_submenu_page( 'sagara-baja', 'Retur Penjualan','Retur Penjualan','sb_view_sales', 'sb-sale-returns', [ $this, 'pageReturns' ] );
	}

	// ── Halaman: Daftar Penjualan ─────────────────────────────────────────────

	public function pageSaleList(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) {
			wp_die( 'Akses ditolak.' );
		}
		global $wpdb;
		$sales = $wpdb->get_results(
			"SELECT id, doc_number, invoice_type, sale_date, customer_id, warehouse_id, shift_id, cashier_user_id, subtotal, discount_amount, tax_amount, grand_total, paid_amount, status, void_reason, notes, created_at, updated_at FROM {$wpdb->prefix}sb_sales ORDER BY created_at DESC LIMIT 100",
			ARRAY_A
		);
		echo '<div class="wrap"><h1>Daftar Penjualan</h1>';
		if ( isset( $_GET['published'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Penjualan berhasil diterbitkan. Pembayaran dicatat sesudahnya (POS / detail penjualan).</p></div>';
		}
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=sb-pos' ) ) . '" class="button button-primary">+ Transaksi Baru</a>';
		echo '<table class="wp-list-table widefat fixed striped" style="margin-top:16px">';
		echo '<thead><tr><th>No. Dokumen</th><th>Jenis</th><th>Tanggal</th><th>Pelanggan</th><th>Total</th><th>Status</th><th>Aksi</th></tr></thead><tbody>';
		foreach ( $sales as $s ) {
			$print_url = esc_url( admin_url( 'admin-post.php?action=sb_print_invoice&id=' . $s['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_' . $s['id'] ) ) );
			echo '<tr>';
			echo '<td>' . esc_html( $s['doc_number'] ) . '</td>';
			echo '<td>' . esc_html( $s['invoice_type'] === 'resmi' ? 'Invoice Resmi' : 'Nota' ) . '</td>';
			echo '<td>' . esc_html( $s['sale_date'] ) . '</td>';
			echo '<td>' . esc_html( $s['customer_id'] ? "ID#{$s['customer_id']}" : 'Umum' ) . '</td>';
			echo '<td>Rp ' . esc_html( number_format( (int) $s['grand_total'], 0, ',', '.' ) ) . '</td>';
			echo '<td>' . esc_html( StatusLabel::label( (string) $s['status'] ) ) . '</td>';
			echo '<td><a href="' . $print_url . '" target="_blank">Cetak</a>';
			// 0.17.54: draf (dari Kasir/POS wp-admin "Simpan sebagai
			// Draft") dulu tidak bisa diterbitkan dari UI mana pun —
			// handler sb_sale_publish ada, tombolnya tidak pernah
			// dirender. Capability sama persis dengan handler
			// (sb_process_sale); handler tidak menerima pembayaran
			// awal, jadi tombol sederhana + konfirmasi. Gerbang
			// shift tetap ditegakkan handler/service.
			if ( $s['status'] === 'draft' && current_user_can( 'sb_process_sale' ) ) {
				// 0.17.55: konfirmasi dua langkah inline (keputusan
				// pengguna) menggantikan confirm() native yang
				// ter-dismiss otomatis oleh browser pengujian dan
				// kurang enak di HP. Progressive: tanpa JS tombol
				// submit langsung tampil; dengan JS langkah pertama
				// "Terbitkan" membuka "Yakin? [Ya, Terbitkan] [Batal]".
				echo ' | <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" data-sb-twostep>';
				echo '<input type="hidden" name="action" value="sb_sale_publish">';
				echo '<input type="hidden" name="sale_id" value="' . esc_attr( (int) $s['id'] ) . '">';
				echo wp_nonce_field( 'sb_sale_publish', '_wpnonce', true, false );
				echo '<button type="button" class="button button-small button-primary" data-sb-twostep-start hidden style="display:none">Terbitkan</button>';
				echo '<span data-sb-twostep-confirm hidden>Yakin terbitkan ke antrean kasir? Dokumen tidak bisa diubah lagi; stok keluar sesudah lunas. ';
				echo '<button type="submit" class="button button-small button-primary">Ya, Terbitkan</button> ';
				echo '<button type="button" class="button button-small" data-sb-twostep-cancel>Batal</button></span>';
				echo '<button type="submit" class="button button-small button-primary" data-sb-twostep-direct>Terbitkan</button>';
				echo '</form>';
			}
			if ( in_array( $s['status'], [ 'terbit', 'lunas' ], true ) ) {
				$sj_url = esc_url( admin_url( 'admin.php?page=sb-delivery-notes&sale_id=' . $s['id'] ) );
				echo ' | <a href="' . $sj_url . '">Surat Jalan</a>';
				// 0.17.11 Gel.3 (S10): retur adalah jalur koreksi penjualan
				// terbit/lunas — void langsung ditolak service untuk
				// dokumen lunas, jadi tautan retur ditampilkan di sini.
				if ( current_user_can( 'sb_process_sale' ) ) {
					$rt_url = esc_url( admin_url( 'admin.php?page=sb-sale-returns&sale_id=' . $s['id'] ) );
					echo ' | <a href="' . $rt_url . '">Retur</a>';
				}
			}
			echo '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		// 0.17.55: penggerak konfirmasi dua langkah tombol Terbitkan.
		echo '<script>(function(){document.querySelectorAll("form[data-sb-twostep]").forEach(function(f){var start=f.querySelector("[data-sb-twostep-start]"),confirmBox=f.querySelector("[data-sb-twostep-confirm]"),direct=f.querySelector("[data-sb-twostep-direct]"),cancel=f.querySelector("[data-sb-twostep-cancel]");if(!start||!confirmBox||!direct){return;}direct.hidden=true;direct.style.display="none";start.hidden=false;start.style.display="";start.addEventListener("click",function(){start.hidden=true;start.style.display="none";confirmBox.hidden=false;});if(cancel){cancel.addEventListener("click",function(){confirmBox.hidden=true;start.hidden=false;start.style.display="";});}});})();</script>';
		echo '</div>';
	}

	// ── Halaman: POS / Buat Penjualan ────────────────────────────────────────

	public function pagePOS(): void {
		// 0.17.6 (F7): pemegang sb_create_sales boleh membuka halaman
		// buat penjualan, sama seperti gerbang handleSaleDraft().
		if ( ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'sb_create_sales' ) ) {
			wp_die( 'Akses ditolak.' );
		}
		global $wpdb;
		$products  = $wpdb->get_results( "SELECT p.*, u.name as unit_name FROM `{$wpdb->prefix}sb_products` p LEFT JOIN `{$wpdb->prefix}sb_units` u ON u.id = p.base_unit_id WHERE p.is_active = 1 ORDER BY p.name", ARRAY_A );
		$customers = $this->customers->list();
		$warehouses= $wpdb->get_results( "SELECT id, code, name, address, is_active, created_at FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1", ARRAY_A );
		$nonce     = wp_create_nonce( 'sb_sale_draft' );

		echo '<div class="wrap"><h1>Kasir / POS — Transaksi Baru</h1>';
		echo MoneyFormat::script();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="sb_sale_draft">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		// K5 (0.17.15): satu token idempotensi per tampilan formulir —
		// kirim ulang formulir yang sama (klik dobel / retry jaringan)
		// mengembalikan draft asal, bukan membuat dokumen kedua.
		echo '<input type="hidden" name="checkout_idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';

		// Jenis invoice
		echo '<p><label><strong>Jenis Dokumen:</strong></label><br>';
		echo '<select name="invoice_type"><option value="non_resmi">Nota (Non-Resmi)</option><option value="resmi">Invoice Resmi</option></select></p>';

		// Tanggal & gudang
		echo '<p><label>Tanggal:</label><br><input type="date" name="sale_date" value="' . esc_attr( SbTime::today() ) . '" required></p>';
		echo '<p><label>Gudang:</label><br><select name="warehouse_id" required>';
		foreach ( $warehouses as $w ) {
			echo '<option value="' . esc_attr( $w['id'] ) . '">' . esc_html( $w['name'] ) . '</option>';
		}
		echo '</select></p>';

		// Pelanggan (wajib sejak 0.17.0 — tidak ada penjualan umum)
		// 0.17.2: pelanggan khusus ditandai + persentase diskonnya
		// (diskon diterapkan otomatis oleh server di atas diskon dokumen).
		echo '<p><label>Pelanggan (wajib):</label><br><select name="customer_id" required><option value="">— Pilih Pelanggan —</option>';
		foreach ( $customers as $c ) {
			$suffix = ! empty( $c['is_special'] )
				? ' — Mitra, diskon ' . rtrim( rtrim( number_format( (float) ( $c['discount_pct'] ?? 0 ), 2, ',', '.' ), '0' ), ',' ) . '%'
				: '';
			echo '<option value="' . esc_attr( $c['id'] ) . '">' . esc_html( $c['name'] . $suffix ) . '</option>';
		}
		echo '</select></p>';
		echo '<p style="margin-top:-8px;color:#666;font-size:12px;">Pembeli belum terdaftar? Daftarkan dulu di menu <strong>Pelanggan</strong> (nama + alamat + telepon) — penjualan umum tidak tersedia.</p>';

		// Diskon dokumen
		echo '<p><label>Diskon Dokumen (Rp):</label><br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="discount_amount" value="Rp 0"></p>';

		// Baris barang. B1 UAT: satuan + harga mengikuti produk
		// terpilih (satuan dasar + harga retail master) — dulu
		// hidden unit_id hardcoded 1 dan harga kosong tanpa JS
		// sinkron, sehingga produk baru yang satuan dasarnya bukan
		// unit id 1 terkirim sebagai satuan non-dasar dan ditolak
		// "tidak punya konversi ke satuan dasarnya", padahal jual
		// satuan dasar tidak butuh konversi. Nilai awal diisi dari
		// produk pertama (benar tanpa JS); JS di bawah menyinkronkan
		// ulang setiap produk diganti.
		$first_product = $products[0] ?? null;
		$first_unit_id = $first_product ? (int) $first_product['base_unit_id'] : 0;
		$first_price   = $first_product ? (int) $first_product['sell_price_retail'] : 0;
		echo '<h3>Baris Barang</h3>';
		echo '<p style="color:#666;font-size:12px;">Satuan mengikuti satuan dasar barang dan harga retail terisi otomatis dari Master Barang — penjualan satuan dasar tidak perlu konversi satuan.</p>';
		echo '<table class="wp-list-table widefat fixed">';
		echo '<thead><tr><th>Produk</th><th>Qty</th><th>Harga Satuan (Rp)</th><th>Diskon Baris (Rp)</th></tr></thead>';
		echo '<tbody id="pos-rows">';
		echo '<tr>';
		echo '<td><select id="sb-pos-product" name="items[0][product_id]" required>';
		foreach ( $products as $p ) {
			echo '<option value="' . esc_attr( $p['id'] ) . '" data-unit="' . esc_attr( $p['base_unit_id'] ) . '" data-price="' . esc_attr( $p['sell_price_retail'] ) . '">' . esc_html( $p['sku'] . ' — ' . $p['name'] ) . '</option>';
		}
		echo '</select><input type="hidden" id="sb-pos-unit-id" name="items[0][unit_id]" value="' . esc_attr( (string) $first_unit_id ) . '"></td>';
		echo '<td><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="items[0][qty]" value="1" required></td>';
		echo '<td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money id="sb-pos-unit-price" name="items[0][unit_price]" value="' . esc_attr( $first_price > 0 ? MoneyFormat::rupiah( $first_price ) : '' ) . '" placeholder="Harga" required></td>';
		echo '<td><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="items[0][discount_amount]" value="Rp 0"></td>';
		echo '</tr>';
		echo '</tbody></table>';
		echo '<script>(function(){var sel=document.getElementById("sb-pos-product"),unit=document.getElementById("sb-pos-unit-id"),price=document.getElementById("sb-pos-unit-price");if(!sel||!unit||!price){return;}function syncPosProduct(){var opt=sel.options[sel.selectedIndex];if(!opt){return;}unit.value=opt.dataset.unit||"";var n=parseInt(opt.dataset.price,10)||0;if(window.setMoneyInput){window.setMoneyInput(price,n);}else{price.value=n>0?"Rp "+n.toLocaleString("id-ID"):"";}}sel.addEventListener(\'change\',syncPosProduct);syncPosProduct();})();</script>';

		echo '<p><input type="hidden" name="cashier_user_id" value="' . esc_attr( get_current_user_id() ) . '">';
		echo '<button type="submit" class="button button-primary" style="margin-top:16px">Simpan sebagai Draft</button></p>';
		echo '</form></div>';
	}

	// ── Halaman: Pelanggan ────────────────────────────────────────────────────

	public function pageCustomers(): void {
		// SEDANG Tema 6 (0.17.34): sama seperti front-end — master
		// pelanggan sensitif hanya sb_process_sale.
		if ( ! current_user_can( 'sb_process_sale' ) ) {
			wp_die( 'Akses ditolak.' );
		}
		$search = sanitize_text_field( $_GET['s'] ?? '' );
		// 0.17.2: dua tabel terpisah — Biasa dan Khusus (diskon otomatis).
		$regular = $this->customers->list( $search, 200, 0, 'regular' );
		$special = $this->customers->list( $search, 200, 0, 'special' );
		$nonce   = wp_create_nonce( 'sb_save_customer' );
		$editing = (int) ( $_GET['customer_edit'] ?? 0 ) > 0
			? $this->customers->find( (int) $_GET['customer_edit'] )
			: null;
		$editing_special = $editing && ! empty( $editing['is_special'] );
		// K4 (0.17.13): jenis Mitra/diskon hanya Owner/Admin.
		$can_special = current_user_can( Capabilities::MANAGE_SPECIAL_CUSTOMERS );

		echo '<div class="wrap"><h1>Master Pelanggan</h1>';
		echo MoneyFormat::script();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;margin-bottom:20px;border:1px solid #ccd0d4">';
		echo '<h3 style="margin-top:0">' . ( $editing ? 'Ubah Pelanggan' : 'Tambah Pelanggan' ) . '</h3>';
		echo '<input type="hidden" name="action" value="sb_save_customer">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		echo '<input type="hidden" name="customer_id" value="' . esc_attr( $editing ? (int) $editing['id'] : 0 ) . '">';
		echo '<p><label>Kode:</label><br><input type="text" name="code" required value="' . esc_attr( (string) ( $editing['code'] ?? '' ) ) . '"></p>';
		echo '<p><label>Nama:</label><br><input type="text" name="name" required style="width:400px" value="' . esc_attr( (string) ( $editing['name'] ?? '' ) ) . '"></p>';
		echo '<p><label>Telepon:</label><br><input type="text" name="phone" value="' . esc_attr( (string) ( $editing['phone'] ?? '' ) ) . '"></p>';
		echo '<p><label>Alamat:</label><br><textarea name="address" rows="2" style="width:400px">' . esc_textarea( (string) ( $editing['address'] ?? '' ) ) . '</textarea></p>';
		// T-02 (0.17.23): batas kredit hanya diubah Owner/Admin;
		// peran lain melihat nilainya dan form mengembalikan
		// nilai yang sama (gerbang server menolak perubahan).
		if ( $can_special ) {
			echo '<p><label>Limit Kredit (Rp) — hanya Owner/Admin:</label><br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="credit_limit" value="' . esc_attr( $editing ? MoneyFormat::rupiah( (int) ( $editing['credit_limit'] ?? 0 ) ) : 'Rp 0' ) . '"></p>';
		} else {
			echo '<input type="hidden" name="credit_limit" value="' . esc_attr( (string) ( $editing ? (int) ( $editing['credit_limit'] ?? 0 ) : 0 ) ) . '">';
			echo '<p>Limit Kredit: <strong>' . esc_html( MoneyFormat::rupiah( (int) ( $editing['credit_limit'] ?? 0 ) ) ) . '</strong> (diubah hanya oleh Owner/Admin)</p>';
		}
		if ( $can_special ) {
		echo '<p><label>Jenis Pelanggan:</label><br><select name="is_special"><option value="0"' . ( $editing_special ? '' : ' selected' ) . '>Biasa</option><option value="1"' . ( $editing_special ? ' selected' : '' ) . '>Mitra (diskon otomatis)</option></select></p>';
		echo '<p><label>Diskon Mitra (%) — hanya berlaku bila jenis Mitra:</label><br><input type="number" name="discount_pct" min="0" max="100" step="0.01" value="' . esc_attr( (string) ( $editing ? (float) ( $editing['discount_pct'] ?? 0 ) : 0 ) ) . '"></p>';
		} else {
			echo '<input type="hidden" name="is_special" value="' . ( $editing_special ? '1' : '0' ) . '">';
			echo '<input type="hidden" name="discount_pct" value="' . esc_attr( (string) ( $editing ? (float) ( $editing['discount_pct'] ?? 0 ) : 0 ) ) . '">';
		}
		echo '<button type="submit" class="button button-primary">Simpan</button>';
		if ( $editing ) {
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=sb-customers' ) ) . '" class="button">Batal ubah</a>';
		}
		echo '</form>';

		// 0.17.9: kotak search (nama/kode) — $search sudah dibaca dari
		// $_GET['s'] di atas dan diteruskan ke list() kedua tabel.
		echo '<form method="get" style="margin-bottom:16px;">';
		echo '<input type="hidden" name="page" value="sb-customers">';
		echo '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Cari kode atau nama...">';
		echo ' <button type="submit" class="button">Cari</button>';
		echo '</form>';

		// Satu tabel pelanggan (dipakai dua kali: Biasa + Khusus).
		$render_table = function ( array $rows, string $type ) use ( $search, $can_special ): void {
			$is_special = $type === 'special';
			$title = $is_special ? 'Pelanggan Mitra — diskon otomatis saat dipilih di POS/penjualan' : 'Pelanggan Biasa';
			echo '<h2>' . esc_html( $title ) . '</h2>';
			echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Kode</th><th>Nama</th><th>Telepon</th><th>Limit Kredit</th>';
			if ( $is_special ) {
				echo '<th>Diskon Mitra</th>';
			}
			echo '<th>Status</th><th>Aksi</th></tr></thead><tbody>';
			foreach ( $rows as $c ) {
				$target      = $is_special ? 'regular' : 'special';
				$move_label  = $is_special ? 'Pindah ke Biasa' : 'Pindah ke Mitra';
				$move_confirm = $is_special
					? 'Pindahkan pelanggan ini ke Pelanggan Biasa? Diskon mitranya dihapus.'
					: 'Pindahkan pelanggan ini ke Pelanggan Mitra?';
				echo '<tr><td>' . esc_html( $c['code'] ) . '</td><td>' . esc_html( $c['name'] ) . '</td><td>' . esc_html( $c['phone'] ?? '-' ) . '</td><td>Rp ' . esc_html( number_format( (int) $c['credit_limit'], 0, ',', '.' ) ) . '</td>';
				if ( $is_special ) {
					echo '<td>' . esc_html( rtrim( rtrim( number_format( (float) ( $c['discount_pct'] ?? 0 ), 2, ',', '.' ), '0' ), ',' ) ) . '%</td>';
				}
				echo '<td>' . ( (int) ( $c['is_active'] ?? 1 ) === 1 ? 'Aktif' : 'Nonaktif' ) . '</td>';
				echo '<td style="white-space:nowrap">';
				echo '<a href="' . esc_url( add_query_arg( 'customer_edit', (int) $c['id'], admin_url( 'admin.php?page=sb-customers' ) ) ) . '">Ubah</a>';
				if ( $can_special ) {
				echo ' | <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" data-sb-confirm="' . esc_attr( $move_confirm ) . '">';
				echo '<input type="hidden" name="action" value="sb_move_customer">';
				echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'sb_move_customer' ) ) . '">';
				echo '<input type="hidden" name="customer_id" value="' . esc_attr( (int) $c['id'] ) . '">';
				echo '<input type="hidden" name="target" value="' . esc_attr( $target ) . '">';
				echo '<button type="submit" class="button-link">' . esc_html( $move_label ) . '</button></form>';
				}
				if ( (int) ( $c['is_active'] ?? 1 ) === 1 ) {
					echo ' | <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" data-sb-confirm="Nonaktifkan pelanggan ini?">';
					echo '<input type="hidden" name="action" value="sb_deactivate_customer">';
					echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'sb_deactivate_customer' ) ) . '">';
					echo '<input type="hidden" name="customer_id" value="' . esc_attr( (int) $c['id'] ) . '">';
					echo '<button type="submit" class="button-link" style="color:#b91c1c">' . esc_html__( 'Hapus', 'sagara-baja-suite' ) . '</button></form>';
				}
				echo '</td></tr>';
			}
			if ( ! $rows ) {
				echo '<tr><td colspan="7" style="text-align:center;color:#64748b">Belum ada pelanggan' . ( $is_special ? ' mitra' : '' ) . '.</td></tr>';
			}
			echo '</tbody></table>';
		};
		$render_table( $regular, 'regular' );
		$render_table( $special, 'special' );
		echo '</div>';
	}

	// ── Halaman: Supplier ─────────────────────────────────────────────────────

	public function pageSuppliers(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) {
			wp_die( 'Akses ditolak.' );
		}
		$list  = $this->suppliers->list( sanitize_text_field( $_GET['s'] ?? '' ) );
		$nonce = wp_create_nonce( 'sb_save_supplier' );

		echo '<div class="wrap"><h1>Master Supplier</h1>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;margin-bottom:20px;border:1px solid #ccd0d4">';
		echo '<h3 style="margin-top:0">Tambah Supplier</h3>';
		echo '<input type="hidden" name="action" value="sb_save_supplier">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		echo '<p><label>Kode:</label><br><input type="text" name="code" required></p>';
		echo '<p><label>Nama:</label><br><input type="text" name="name" required style="width:400px"></p>';
		echo '<p><label>Telepon:</label><br><input type="text" name="phone"></p>';
		echo '<p><label>Alamat:</label><br><textarea name="address" rows="2" style="width:400px"></textarea></p>';
		echo '<button type="submit" class="button button-primary">Simpan</button>';
		echo '</form>';

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Kode</th><th>Nama</th><th>Telepon</th></tr></thead><tbody>';
		foreach ( $list as $s ) {
			echo '<tr><td>' . esc_html( $s['code'] ) . '</td><td>' . esc_html( $s['name'] ) . '</td><td>' . esc_html( $s['phone'] ?? '-' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	// ── Halaman: Shift Kasir ──────────────────────────────────────────────────

	public function pageShifts(): void {
		if ( ! current_user_can( 'sb_manage_shifts' ) ) {
			wp_die( 'Akses ditolak.' );
		}
		global $wpdb;
		$open_nonce  = wp_create_nonce( 'sb_shift_open' );
		$close_nonce = wp_create_nonce( 'sb_shift_close' );
		$warehouses  = $wpdb->get_results( "SELECT id, code, name, address, is_active, created_at FROM {$wpdb->prefix}sb_warehouses WHERE is_active = 1", ARRAY_A );
		$uid         = get_current_user_id();
		$open_shift  = null;
		if ( ! empty( $warehouses ) ) {
			$open_shift = $this->shift_service->getOpenShift( $uid, (int) $warehouses[0]['id'] );
		}

		echo '<div class="wrap"><h1>Manajemen Shift Kasir</h1>';
		echo MoneyFormat::script();
		if ( $open_shift ) {
			echo '<div style="background:#e7f7e7;padding:12px;border-left:4px solid #46b450;margin-bottom:16px">';
			echo '<strong>Shift Aktif</strong> — Dibuka: ' . esc_html( $open_shift['opened_at'] ) . ' | Modal: Rp ' . esc_html( number_format( (int) $open_shift['opening_cash'], 0, ',', '.' ) );
			echo '</div>';
			// SEDANG Tema 9 (0.17.37): kas akhir negatif ditolak UI + server.
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="if (parseRupiah(this.closing_cash.value) < 0) { alert(\'Uang fisik akhir shift tidak boleh negatif.\'); return false; }">';
			echo '<input type="hidden" name="action" value="sb_shift_close">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $close_nonce ) . '">';
			echo '<input type="hidden" name="shift_id" value="' . esc_attr( $open_shift['id'] ) . '">';
			echo '<p><label>Uang Fisik Akhir Shift (Rp):</label><br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="closing_cash" value="Rp 0" required></p>';
			echo '<p><label>Catatan:</label><br><input type="text" name="notes" style="width:400px"></p>';
			echo '<button type="submit" class="button button-secondary">Tutup Shift</button>';
			echo '</form>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="if (parseRupiah(this.opening_cash.value) < 0) { alert(\'Modal awal tidak boleh negatif.\'); return false; }">';
			echo '<input type="hidden" name="action" value="sb_shift_open">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $open_nonce ) . '">';
			echo '<p><label>Gudang:</label><br><select name="warehouse_id" required>';
			foreach ( $warehouses as $w ) {
				echo '<option value="' . esc_attr( $w['id'] ) . '">' . esc_html( $w['name'] ) . '</option>';
			}
			echo '</select></p>';
			echo '<p><label>Modal Awal (Rp):</label><br><input type="text" inputmode="numeric" autocomplete="off" data-sb-money name="opening_cash" value="Rp 0"></p>';
			echo '<button type="submit" class="button button-primary">Buka Shift</button>';
			echo '</form>';
		}
		// B5: riwayat shift + selisih kas (dulu tidak ada sama sekali).
		echo '<h2 style="margin-top:32px">Riwayat Shift</h2>';
		$history = $this->shift_service->history( 50 );
		if ( ! $history ) {
			echo '<p>Belum ada shift.</p>';
		} else {
			echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Shift</th><th>Kasir</th><th>Dibuka</th><th>Ditutup</th><th>Modal Awal</th><th>Tunai Masuk Bersih</th><th>Kas Seharusnya</th><th>Kas Fisik</th><th>Selisih</th><th>Status</th></tr></thead><tbody>';
			foreach ( $history as $h ) {
				$sm = $h['summary'];
				$diff = $sm['difference'];
				$diff_label = $diff === null ? '—' : ( $diff === 0 ? 'Rp 0 (pas)' : ( $diff < 0 ? 'kurang ' . MoneyFormat::rupiah( -$diff ) : 'lebih ' . MoneyFormat::rupiah( $diff ) ) );
				echo '<tr><td>#' . esc_html( $h['id'] ) . '</td><td>' . esc_html( ActorName::forUserId( (int) $h['cashier_user_id'], 'Kasir #' . (int) $h['cashier_user_id'] ) ?? ( 'Kasir #' . (int) $h['cashier_user_id'] ) ) . '</td><td>' . esc_html( $h['opened_at'] ) . '</td><td>' . esc_html( $h['closed_at'] ?? '—' ) . '</td><td>' . esc_html( MoneyFormat::rupiah( $sm['opening_cash'] ) ) . '</td><td>' . esc_html( MoneyFormat::rupiah( $sm['cash_sales'] - $sm['cash_refunds'] ) ) . '</td><td>' . esc_html( MoneyFormat::rupiah( $sm['expected_cash'] ) ) . '</td><td>' . esc_html( $sm['closing_cash'] !== null ? MoneyFormat::rupiah( $sm['closing_cash'] ) : '—' ) . '</td><td>' . esc_html( $diff_label ) . '</td><td>' . esc_html( $h['status'] === 'open' ? 'Terbuka' : 'Ditutup' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	// ── Halaman: Surat Jalan ──────────────────────────────────────────────────

	public function pageDeliveryNotes(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) {
			wp_die( 'Akses ditolak.' );
		}
		$sale_id = (int) ( $_GET['sale_id'] ?? 0 );

		echo '<div class="wrap"><h1>Surat Jalan</h1>';

		if ( $sale_id > 0 ) {
			$sale = $this->sale_service->find( $sale_id );
			if ( ! $sale ) {
				echo '<div class="notice notice-error"><p>Dokumen penjualan tidak ditemukan.</p></div>';
			} else {
				echo '<h2>Penjualan ' . esc_html( $sale['doc_number'] ) . ' (status: ' . esc_html( StatusLabel::label( (string) $sale['status'] ) ) . ')</h2>';
				// 0.17.11 Gel.4: satu penjualan boleh punya BANYAK SJ
				// aktif (pengiriman sebagian) — tampilkan semuanya,
				// masing-masing dengan tautan cetak + form void.
				$actives = $this->delivery_notes->listActiveBySale( $sale_id );
				foreach ( $actives as $active ) {
					$print_url = esc_url( admin_url( 'admin-post.php?action=sb_print_delivery_note&id=' . $active['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $active['id'] ) ) );
					echo '<p>Surat jalan aktif: <strong>' . esc_html( $active['doc_number'] ) . '</strong> — <a href="' . $print_url . '" target="_blank">Cetak</a></p>';
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;border:1px solid #ccd0d4;max-width:520px">';
					echo '<h3 style="margin-top:0">Batalkan Surat Jalan ' . esc_html( $active['doc_number'] ) . '</h3>';
					echo '<input type="hidden" name="action" value="sb_delivery_note_void">';
					echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'sb_delivery_note_void' ) ) . '">';
					echo '<input type="hidden" name="note_id" value="' . esc_attr( $active['id'] ) . '">';
					echo '<p><label>Alasan pembatalan:</label><br><input type="text" name="void_reason" required style="width:100%"></p>';
					echo '<button type="submit" class="button">Void Surat Jalan</button>';
					echo '</form>';
				}
				if ( in_array( $sale['status'], [ 'terbit', 'lunas' ], true ) ) {
					$dn_summary = $this->delivery_notes->deliveryStatusSummary( $sale_id );
					$dn_remaining = $dn_summary['remaining'];
					$dn_sale_items = $this->sale_service->getItems( $sale_id );
					$dn_remaining_total = $dn_summary['remaining_total'];
					if ( $dn_remaining_total <= 0 ) {
						// T5: sisa 0 karena retur bukan "sudah terkirim".
						echo $dn_summary['zero_due_to_return']
							? '<div class="notice notice-warning"><p>Sisa kirim 0 — qty yang belum terkirim sudah diretur, bukan terkirim. Tidak ada barang pengganti retur tukar yang belum terkirim.</p></div>'
							: '<div class="notice notice-success"><p>Semua barang penjualan ini sudah terkirim.</p></div>';
					} else {
					$dn_customer = $sale['customer_id'] ? $this->customers->find( (int) $sale['customer_id'] ) : null;
					$dn_vehicles = ( new VehicleRepository() )->listActive();
					$dn_drivers  = ( new EmployeeRepository() )->listDrivers();
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;padding:16px;border:1px solid #ccd0d4;max-width:520px">';
					echo '<h3 style="margin-top:0">Buat Surat Jalan</h3>';
					echo '<input type="hidden" name="action" value="sb_delivery_note_create">';
					echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'sb_delivery_note_create' ) ) . '">';
					echo '<input type="hidden" name="idempotency_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
					echo '<input type="hidden" name="sale_id" value="' . esc_attr( $sale_id ) . '">';
					if ( $dn_vehicles ) {
						echo '<p><label>Kendaraan:</label><br><select name="vehicle_id" style="width:100%"><option value="0">— Pilih Kendaraan —</option>';
						foreach ( $dn_vehicles as $v ) {
							echo '<option value="' . esc_attr( (int) $v['id'] ) . '">' . esc_html( $v['name'] . ' — ' . $v['plate_no'] ) . '</option>';
						}
						echo '</select></p>';
					} else {
						echo '<p><label>No. Kendaraan:</label><br><input type="text" name="vehicle_no" style="width:100%"></p>';
						echo '<p style="color:#646970;font-size:13px;">Belum ada kendaraan terdaftar — daftarkan di /stok/ → Master Data → Kendaraan.</p>';
					}
					if ( $dn_drivers ) {
						echo '<p><label>Driver:</label><br><select name="driver_employee_id" style="width:100%"><option value="0">— Pilih Driver —</option>';
						foreach ( $dn_drivers as $d ) {
							echo '<option value="' . esc_attr( (int) $d['id'] ) . '">' . esc_html( $d['name'] ) . '</option>';
						}
						echo '</select></p>';
					} else {
						echo '<p><label>Nama Driver:</label><br><input type="text" name="driver_name" style="width:100%"></p>';
						echo '<p style="color:#646970;font-size:13px;">Belum ada karyawan berjabatan Driver — tambahkan karyawan dengan jabatan "Driver" di Karyawan.</p>';
					}
					echo '<p><label>Nama Penerima:</label><br><input type="text" name="recipient_name" value="' . esc_attr( $dn_customer['name'] ?? '' ) . '" style="width:100%"></p>';
					echo '<p><label>Alamat Pengiriman:</label><br><textarea name="recipient_address" rows="2" style="width:100%">' . esc_textarea( $dn_customer['address'] ?? '' ) . '</textarea></p>';
					echo '<p><label>Telepon Penerima:</label><br><input type="text" name="recipient_phone" value="' . esc_attr( $dn_customer['phone'] ?? '' ) . '" style="width:100%"></p>';
					echo '<p><label>Keterangan:</label><br><textarea name="notes" rows="2" style="width:100%"></textarea></p>';
					// 0.17.11 Gel.4: pemilih item/qty pengiriman sebagian
					// — default = sisa yang belum terkirim (tanpa diubah
					// berarti kirim semua sisa); 0 = tidak ikut SJ ini.
					echo '<fieldset style="border:1px solid #ccd0d4;padding:10px 12px"><legend><strong>Barang yang dikirim</strong></legend>';
					echo '<p style="color:#646970;font-size:13px;margin-top:0">Isi qty yang dikirim kali ini. Barang yang diisi 0 tidak ikut surat jalan ini dan bisa dibuat surat jalan berikutnya.</p>';
					foreach ( $dn_sale_items as $dn_item ) {
						$dn_left = (float) ( $dn_remaining[ (int) $dn_item['id'] ] ?? 0 );
						if ( $dn_left <= 0 ) {
							continue;
						}
						$dn_shipped = (float) ( $dn_summary['shipped'][ (int) $dn_item['id'] ] ?? 0 );
						$dn_returned = (float) ( $dn_summary['returned'][ (int) $dn_item['id'] ] ?? 0 );
						echo '<p><label>' . esc_html( ( $dn_item['product_name'] ?? ( 'Produk #' . $dn_item['product_id'] ) ) . ' — terjual ' . MoneyFormat::qty( (float) $dn_item['qty'] ) . ' ' . ( $dn_item['unit_name'] ?? '' ) . ', sudah terkirim ' . MoneyFormat::qty( $dn_shipped ) . ( $dn_returned > 0 ? ', sudah diretur ' . MoneyFormat::qty( $dn_returned ) : '' ) . ', sisa ' . MoneyFormat::qty( $dn_left ) ) . '</label><br><input type="number" name="items[' . (int) $dn_item['id'] . '][qty]" value="' . esc_attr( (string) $dn_left ) . '" min="0" max="' . esc_attr( (string) $dn_left ) . '" step="any" style="width:120px"></p>';
					}
					// T5: barang pengganti retur tukar yang belum terkirim.
					$dn_repl_i = 0;
					foreach ( $dn_summary['replacements'] as $dn_repl ) {
						echo '<p><label>' . esc_html( ( $dn_repl['product_name'] ?? ( 'Produk #' . $dn_repl['product_id'] ) ) . ' — barang pengganti retur tukar' . ( ! empty( $dn_repl['return_docs'] ) ? ' ' . implode( ', ', $dn_repl['return_docs'] ) : '' ) . ', sisa belum terkirim ' . MoneyFormat::qty( (float) $dn_repl['qty'] ) . ' ' . ( $dn_repl['unit_name'] ?? '' ) ) . '</label><br>'
							. '<input type="hidden" name="replacement_items[' . $dn_repl_i . '][product_id]" value="' . esc_attr( (string) $dn_repl['product_id'] ) . '">'
							. '<input type="hidden" name="replacement_items[' . $dn_repl_i . '][unit_id]" value="' . esc_attr( (string) $dn_repl['unit_id'] ) . '">'
							. '<input type="number" name="replacement_items[' . $dn_repl_i . '][qty]" value="' . esc_attr( (string) $dn_repl['qty'] ) . '" min="0" max="' . esc_attr( (string) $dn_repl['qty'] ) . '" step="any" style="width:120px"></p>';
						$dn_repl_i++;
					}
					echo '</fieldset>';
					echo '<button type="submit" class="button button-primary">Terbitkan Surat Jalan</button>';
					echo '</form>';
					}
				} else {
					echo '<div class="notice notice-warning"><p>Surat jalan hanya bisa dibuat dari penjualan yang sudah terbit.</p></div>';
				}

				$history = $this->delivery_notes->listBySale( $sale_id );
				if ( $history ) {
					echo '<h3>Riwayat Surat Jalan Penjualan Ini</h3>';
					echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>No. Surat Jalan</th><th>Diterbitkan</th><th>Kendaraan</th><th>Driver</th><th>Status</th><th>Aksi</th></tr></thead><tbody>';
					foreach ( $history as $n ) {
						$print_url = esc_url( admin_url( 'admin-post.php?action=sb_print_delivery_note&id=' . $n['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $n['id'] ) ) );
						echo '<tr>';
						echo '<td>' . esc_html( $n['doc_number'] ) . '</td>';
						echo '<td>' . esc_html( $n['issued_at'] ) . '</td>';
						echo '<td>' . esc_html( $n['vehicle_no'] ?? '-' ) . '</td>';
						echo '<td>' . esc_html( $n['driver_name'] ?? '-' ) . '</td>';
						echo '<td>' . esc_html( $n['status'] === 'issued' ? 'Aktif' : 'Void' ) . '</td>';
						echo '<td><a href="' . $print_url . '" target="_blank">Cetak</a></td>';
						echo '</tr>';
					}
					echo '</tbody></table>';
				}
			}
		}

		$notes = $this->delivery_notes->list( 100 );
		echo '<h2 style="margin-top:24px">Daftar Surat Jalan</h2>';
		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr><th>No. Surat Jalan</th><th>Penjualan</th><th>Diterbitkan</th><th>Kendaraan</th><th>Driver</th><th>Status</th><th>Aksi</th></tr></thead><tbody>';
		foreach ( $notes as $n ) {
			$sale      = $this->sale_service->find( (int) $n['sale_id'] );
			$print_url = esc_url( admin_url( 'admin-post.php?action=sb_print_delivery_note&id=' . $n['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_sj_' . $n['id'] ) ) );
			$view_url  = esc_url( admin_url( 'admin.php?page=sb-delivery-notes&sale_id=' . $n['sale_id'] ) );
			echo '<tr>';
			echo '<td>' . esc_html( $n['doc_number'] ) . '</td>';
			echo '<td><a href="' . $view_url . '">' . esc_html( $sale['doc_number'] ?? ( '#' . $n['sale_id'] ) ) . '</a></td>';
			echo '<td>' . esc_html( $n['issued_at'] ) . '</td>';
			echo '<td>' . esc_html( $n['vehicle_no'] ?? '-' ) . '</td>';
			echo '<td>' . esc_html( $n['driver_name'] ?? '-' ) . '</td>';
			echo '<td>' . esc_html( $n['status'] === 'issued' ? 'Aktif' : 'Void' ) . '</td>';
			echo '<td><a href="' . $print_url . '" target="_blank">Cetak</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Lingkup Marketing (cermin SalesFrontend): hanya dokumen sendiri. */
	private static function is_marketing_scope(): bool {
		return current_user_can( Capabilities::CREATE_SALES )
			&& ! current_user_can( Capabilities::PROCESS_SALE )
			&& ! current_user_can( 'manage_options' );
	}

	/** @param array<string,mixed> $sale */
	private static function can_view_sale( array $sale ): bool {
		if ( ! self::is_marketing_scope() ) {
			return true;
		}
		$owner = (int) ( $sale['created_by'] ?? 0 );
		if ( $owner <= 0 ) {
			$owner = (int) ( $sale['cashier_user_id'] ?? 0 );
		}
		return $owner === get_current_user_id();
	}

	// ── Handler POST ──────────────────────────────────────────────────────────

	public function handleSaleDraft(): void {
		// 0.17.6 (F7) — sb_create_sales disambungkan: pemegang cap itu
		// boleh membuat penjualan walau tanpa sb_process_sale.
		if ( ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'sb_create_sales' ) ) wp_die( 'Akses ditolak.' );
		// 0.17.6 (F7) — jenis dokumen dijaga capability spesifiknya:
		// invoice resmi wajib sb_create_invoice_resmi, nota non-resmi
		// wajib sb_create_nota_nonresmi; gerbang OR dengan
		// sb_process_sale supaya tidak ada peran yang kehilangan
		// akses (kasir/SB Admin hari ini memegang kedua cap itu).
		$invoice_type_req = sanitize_text_field( $_POST['invoice_type'] ?? 'non_resmi' );
		$type_caps        = [
			'resmi'     => 'sb_create_invoice_resmi',
			'non_resmi' => 'sb_create_nota_nonresmi',
		];
		if ( isset( $type_caps[ $invoice_type_req ] ) && ! current_user_can( $type_caps[ $invoice_type_req ] ) && ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_sale_draft' );

		$items_raw = $_POST['items'] ?? [];
		$items     = [];
		foreach ( $items_raw as $row ) {
			$items[] = [
				'product_id'      => (int) ( $row['product_id'] ?? 0 ),
				'unit_id'         => (int) ( $row['unit_id'] ?? 1 ),
				'qty'             => MoneyFormat::parse_post_decimal( $row['qty'] ?? 0 ),
				'unit_price'      => MoneyFormat::parse_post_money( $row['unit_price'] ?? 0 ),
				'discount_amount' => MoneyFormat::parse_post_money( $row['discount_amount'] ?? 0 ),
			];
		}

		try {
			// T3 (0.17.13, audit logika 8 Des 2026): jalur wp-admin
			// disamakan dengan POS — harga divalidasi ke harga master
			// (override hanya sb_edit_pos_price, tercatat audit),
			// atribusi kasir selalu user login (POST diabaikan), dan
			// tanggal tidak bisa di-backdate bebas (koreksi tanggal
			// hanya pemegang sb_edit_pos_price / Owner).
			$can_override = current_user_can( Capabilities::EDIT_POS_PRICE ) || current_user_can( 'manage_options' );
			$price_overrides = $this->sale_service->validateItemPrices( $items, $can_override );
			$sale_id = $this->sale_service->createDraft( [
				'invoice_type'    => sanitize_text_field( $_POST['invoice_type'] ?? 'non_resmi' ),
				'sale_date'       => $can_override
					? sanitize_text_field( $_POST['sale_date'] ?? SbTime::today() )
					: SbTime::today(),
				'warehouse_id'    => (int) ( $_POST['warehouse_id'] ?? 0 ),
				'cashier_user_id' => get_current_user_id(),
				'customer_id'     => (int) ( $_POST['customer_id'] ?? 0 ),
				'discount_amount' => MoneyFormat::parse_post_money( $_POST['discount_amount'] ?? 0 ),
				'notes'           => sanitize_textarea_field( $_POST['notes'] ?? '' ),
				// K5 (0.17.15): token per tampilan formulir — kirim
				// ulang mengembalikan draft asal.
				'checkout_idempotency_key' => sanitize_text_field( $_POST['checkout_idempotency_key'] ?? '' ),
				'items'           => $items,
			] );
			if ( ! empty( $price_overrides ) ) {
				$sale = $this->sale_service->find( $sale_id );
				$this->sale_service->recordPriceOverrides( $sale_id, (string) ( $sale['doc_number'] ?? '' ), $price_overrides );
			}
			$this->audit->log( 'sale_draft', 'sb_sales', $sale_id, null, [ 'created_by' => get_current_user_id() ] );
			wp_redirect( admin_url( 'admin.php?page=sb-sales&created=' . $sale_id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal membuat draft: ' . $e->getMessage() ) );
		}
		exit;
	}

	public function handleSalePublish(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_sale_publish' );
		$id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			// T3 (0.17.13): menerbitkan dari wp-admin wajib shift
			// terbuka milik penerbit, sama seperti POS. Pemegang
			// sb_edit_pos_price (Owner) dikecualikan.
			// K1 (0.17.95): publish wp-admin ikut lantai modal +
			// gerbang kasbon menunggu (service). Hanya Owner
			// (sb_manage_cost_price) boleh di bawah modal —
			// Administrator tanpa cap modal pun tertahan.
			$this->sale_service->publish( $id, [
				'require_shift' => true,
				'actor_user_id'      => get_current_user_id(),
				'shift_exempt'       => current_user_can( Capabilities::EDIT_POS_PRICE ) || current_user_can( 'manage_options' ),
				'enforce_cost_floor' => ! current_user_can( Capabilities::MANAGE_COST_PRICE ),
			] );
			$this->audit->log( 'sale_publish', 'sb_sales', $id, null, [] );
			wp_redirect( admin_url( 'admin.php?page=sb-sales&published=' . $id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handleSaleVoid(): void {
		// 0.17.61: batalkan penjualan hanya Ramdan + kasir
		// (sb_void_transaction hanya Owner + Kasir).
		if ( ! current_user_can( 'sb_void_transaction' ) && ! current_user_can( 'manage_options' ) ) wp_die( 'Akses ditolak. Batalkan penjualan hanya Ramdan dan kasir.' );
		check_admin_referer( 'sb_sale_void' );
		$id     = (int) ( $_POST['sale_id'] ?? 0 );
		$reason = sanitize_textarea_field( $_POST['void_reason'] ?? '' );
		try {
			// T2 (0.17.95): kasir hanya void miliknya sendiri;
			// sb_void_transaction (dipegang kasir) bukan izin void
			// milik orang lain — hanya Owner/Administrator.
			$this->sale_service->void( $id, $reason, get_current_user_id(), current_user_can( Capabilities::MANAGE_COST_PRICE ) || current_user_can( 'manage_options' ) );
			$this->audit->log( 'sale_void', 'sb_sales', $id, null, [ 'reason' => $reason ] );
			wp_redirect( admin_url( 'admin.php?page=sb-sales&voided=' . $id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handleAddPayment(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_add_payment' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		// C-13: bila pengiriman ini sudah pernah tercatat (klik ganda),
		// langsung kembali tanpa audit log baru — service mengembalikan
		// pembayaran lama, bukan mencatat yang baru.
		$idem_key = sanitize_text_field( $_POST['idempotency_key'] ?? '' );
		if ( $idem_key !== '' ) {
			$existing = $this->sale_service->findByIdempotencyKey( $sale_id, $idem_key );
			if ( $existing !== null ) {
				wp_redirect( admin_url( 'admin.php?page=sb-sales&paid=' . $sale_id ) );
				exit;
			}
		}
		try {
			// Audit sisa (handler laten): addPayment wp-admin
			// memakai aturan yang sama dengan kasir frontend —
			// non-Owner (termasuk Admin) lunas tepat sisa, tanpa
			// kasbon/sebagian. Owner tetap boleh sebagian/kasbon.
			if ( ! current_user_can( Capabilities::MANAGE_COST_PRICE ) ) {
				$method = sanitize_text_field( $_POST['method'] ?? 'tunai' );
				if ( $method === 'kasbon' ) {
					throw new \RuntimeException( 'Kasbon/tempo tidak dicatat di sini — tempo hanya kasbon yang sudah disetujui Ramdan (Owner), atau diproses Owner sendiri.' );
				}
				$sale = $this->sale_service->find( $sale_id );
				if ( ! $sale ) {
					throw new \RuntimeException( 'Dokumen penjualan tidak ditemukan.' );
				}
				$sisa = (int) $sale['grand_total'] - (int) $sale['paid_amount'];
				if ( MoneyFormat::parse_post_money( $_POST['amount'] ?? 0 ) !== $sisa ) {
					throw new \RuntimeException( 'Pembayaran harus lunas: bayar tepat sisa tagihan Rp ' . number_format( $sisa, 0, ',', '.' ) . ' (tidak bisa sebagian).' );
				}
			}
			$pid = $this->sale_service->addPayment( $sale_id, [
				'method'          => sanitize_text_field( $_POST['method'] ?? 'tunai' ),
				'amount'          => MoneyFormat::parse_post_money( $_POST['amount'] ?? 0 ),
				'reference'       => sanitize_text_field( $_POST['reference'] ?? '' ),
				'notes'           => sanitize_textarea_field( $_POST['notes'] ?? '' ),
				'idempotency_key' => $idem_key,
				'created_by'      => get_current_user_id(),
			] );
			$this->audit->log( 'payment_added', 'sb_payments', $pid, null, [] );
			wp_redirect( admin_url( 'admin.php?page=sb-sales&paid=' . $sale_id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handleShiftOpen(): void {
		if ( ! current_user_can( 'sb_manage_shifts' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_shift_open' );
		try {
			$sid = $this->shift_service->open(
				get_current_user_id(),
				(int) ( $_POST['warehouse_id'] ?? 0 ),
				MoneyFormat::parse_post_money( $_POST['opening_cash'] ?? 0 )
			);
			$this->audit->log( 'shift_open', 'sb_cashier_shifts', $sid, null, [] );
			wp_redirect( admin_url( 'admin.php?page=sb-shifts&opened=1' ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handleShiftClose(): void {
		if ( ! current_user_can( 'sb_manage_shifts' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_shift_close' );
		try {
			$this->shift_service->close(
				(int) ( $_POST['shift_id'] ?? 0 ),
				MoneyFormat::parse_post_money( $_POST['closing_cash'] ?? 0 ),
				sanitize_text_field( $_POST['notes'] ?? '' )
			);
			$this->audit->log( 'shift_close', 'sb_cashier_shifts', (int) $_POST['shift_id'], null, [] );
			wp_redirect( admin_url( 'admin.php?page=sb-shifts&closed=1' ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handleSaveCustomer(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_save_customer' );
		try {
			$customer_id = (int) ( $_POST['customer_id'] ?? 0 );
			$data = [
				'code'         => sanitize_text_field( $_POST['code'] ?? '' ),
				'name'         => sanitize_text_field( $_POST['name'] ?? '' ),
				'phone'        => sanitize_text_field( $_POST['phone'] ?? '' ),
				'address'      => sanitize_textarea_field( $_POST['address'] ?? '' ),
				'credit_limit' => MoneyFormat::parse_post_money( $_POST['credit_limit'] ?? 0 ),
				// 0.17.2: jenis + diskon khusus (repository menormalisasi).
				'is_special'   => ( ( $_POST['is_special'] ?? '' ) === '1' ) ? 1 : 0,
				'discount_pct' => (float) str_replace( ',', '.', (string) ( $_POST['discount_pct'] ?? 0 ) ),
			];
			$current = $customer_id > 0 ? $this->customers->find( $customer_id ) : null;
			$can_special = current_user_can( Capabilities::MANAGE_SPECIAL_CUSTOMERS );
			// K4 (0.17.13): jenis Mitra/persen diskon hanya Owner/Admin
			// (sb_manage_special_customers) — kasir tidak bisa
			// menjadikan pelanggan Mitra diskon 100% sendiri.
			CustomerRepository::assertSpecialChangeAllowed(
				$current,
				(int) $data['is_special'],
				(float) $data['discount_pct'],
				$can_special
			);
			// T-02 (0.17.23): batas kredit hanya Owner/Admin.
			CustomerRepository::assertCreditLimitChangeAllowed(
				$current,
				(int) $data['credit_limit'],
				$can_special
			);
			if ( $customer_id > 0 ) {
				$this->customers->update( $customer_id, $data );
				$saved_id = $customer_id;
				$this->audit->log( 'customer_updated', 'sb_customers', $customer_id, null, [] );
			} else {
				$saved_id = $this->customers->create( $data );
				$this->audit->log( 'customer_created', 'sb_customers', $saved_id, null, [] );
			}
			// T-02 (0.17.23): perubahan batas kredit tercatat audit
			// nilai lama→baru (pelaku tercatat otomatis AuditLogger).
			$old_limit = max( 0, (int) ( $current['credit_limit'] ?? 0 ) );
			$new_limit = max( 0, (int) $data['credit_limit'] );
			if ( $new_limit !== $old_limit ) {
				$this->audit->log(
					'customer_credit_limit_changed',
					'customer',
					(string) $saved_id,
					[ 'credit_limit' => $old_limit ],
					[ 'credit_limit' => $new_limit, 'customer_name' => (string) $data['name'] ]
				);
			}
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		wp_redirect( admin_url( 'admin.php?page=sb-customers&saved=1' ) );
		exit;
	}

	/**
	 * Hapus (nonaktifkan) pelanggan dari wp-admin (0.17.2).
	 */
	public function handleDeactivateCustomer(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_deactivate_customer' );
		$this->customers->deactivate( (int) ( $_POST['customer_id'] ?? 0 ) );
		wp_redirect( admin_url( 'admin.php?page=sb-customers&saved=1' ) );
		exit;
	}

	/**
	 * Pindah jenis pelanggan Biasa ↔ Khusus dari wp-admin (0.17.2).
	 * Pindah ke Khusus memakai persentase yang sudah tersimpan; pindah
	 * ke Biasa menghapus diskonnya.
	 */
	public function handleMoveCustomer(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_move_customer' );
		try {
			$customer_id = (int) ( $_POST['customer_id'] ?? 0 );
			$to_special  = ( $_POST['target'] ?? '' ) === 'special';
			$current     = $this->customers->find( $customer_id );
			if ( ! $current ) {
				throw new \InvalidArgumentException( 'Pelanggan tidak ditemukan.' );
			}
			// K4 (0.17.13): pindah jenis = mengubah jenis/diskon —
			// hanya Owner/Admin.
			CustomerRepository::assertSpecialChangeAllowed(
				$current,
				$to_special ? 1 : 0,
				$to_special ? (float) ( $current['discount_pct'] ?? 0 ) : 0,
				current_user_can( Capabilities::MANAGE_SPECIAL_CUSTOMERS )
			);
			$this->customers->update( $customer_id, [
				'name'         => (string) $current['name'],
				'is_special'   => $to_special ? 1 : 0,
				'discount_pct' => $to_special ? (float) ( $current['discount_pct'] ?? 0 ) : 0,
			] );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		wp_redirect( admin_url( 'admin.php?page=sb-customers&saved=1' ) );
		exit;
	}

	public function handleSaveSupplier(): void {
		if ( ! current_user_can( 'sb_manage_purchasing' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_save_supplier' );
		try {
			$id = $this->suppliers->create( [
				'code'    => sanitize_text_field( $_POST['code'] ?? '' ),
				'name'    => sanitize_text_field( $_POST['name'] ?? '' ),
				'phone'   => sanitize_text_field( $_POST['phone'] ?? '' ),
				'address' => sanitize_textarea_field( $_POST['address'] ?? '' ),
			] );
			$this->audit->log( 'supplier_created', 'sb_suppliers', $id, null, [] );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		wp_redirect( admin_url( 'admin.php?page=sb-suppliers&saved=1' ) );
		exit;
	}

	public function handlePrintInvoice(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_' . $id );

		$sale = $this->sale_service->find( $id );
		if ( ! $sale || ! self::can_view_sale( $sale ) ) wp_die( 'Dokumen tidak ditemukan.' );

		$items    = $this->sale_service->getItems( $id );
		$payments = $this->sale_service->getPayments( $id );
		$store    = $this->settings->all();
		$customer = $sale['customer_id'] ? $this->customers->find( (int) $sale['customer_id'] ) : null;

		$cashier_name = PdfInvoiceService::cashierNameForSale( $sale, $GLOBALS['wpdb'] );

		$returns = ReturnDocumentItems::returnsForSale( $GLOBALS['wpdb'], $id );
		echo $this->pdf_service->render( $sale, $items, $payments, $store, $customer, $cashier_name, $returns );
		exit;
	}

	public function handleDeliveryNoteCreate(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_delivery_note_create' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		try {
			$data = DeliveryNoteService::resolveTransport( [
				'vehicle_id'         => (int) ( $_POST['vehicle_id'] ?? 0 ),
				'driver_employee_id' => (int) ( $_POST['driver_employee_id'] ?? 0 ),
				'vehicle_no'         => sanitize_text_field( $_POST['vehicle_no'] ?? '' ),
				'driver_name'        => sanitize_text_field( $_POST['driver_name'] ?? '' ),
				'recipient_name'     => sanitize_text_field( $_POST['recipient_name'] ?? '' ),
				'recipient_address'  => sanitize_textarea_field( $_POST['recipient_address'] ?? '' ),
				'recipient_phone'    => sanitize_text_field( $_POST['recipient_phone'] ?? '' ),
				'notes'              => sanitize_textarea_field( $_POST['notes'] ?? '' ),
			], new VehicleRepository(), new EmployeeRepository() );
			// 0.17.11 Gel.4: qty per baris dari pemilih item (tanpa
			// isian = seluruh isi penjualan, perilaku lama).
			$items = DeliveryNoteService::parseItemsInput( $_POST['items'] ?? null );
			if ( $items !== null ) {
				$data['items'] = $items;
			}
			$replacement_items = DeliveryNoteService::parseReplacementItemsInput( $_POST['replacement_items'] ?? null );
			if ( $replacement_items !== null ) {
				$data['replacement_items'] = $replacement_items;
			}
			$data['idempotency_key'] = sanitize_text_field( $_POST['idempotency_key'] ?? '' ) ?: null;
			$note = $this->delivery_notes->create( $sale_id, $data, get_current_user_id() );
			wp_redirect( admin_url( 'admin.php?page=sb-delivery-notes&sale_id=' . $sale_id . '&sj_created=' . $note['id'] ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal membuat surat jalan: ' . $e->getMessage() ) );
		}
		exit;
	}

	public function handleDeliveryNoteVoid(): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_delivery_note_void' );
		$note_id = (int) ( $_POST['note_id'] ?? 0 );
		$reason  = sanitize_textarea_field( $_POST['void_reason'] ?? '' );
		try {
			$note = $this->delivery_notes->find( $note_id );
			$this->delivery_notes->void( $note_id, $reason, get_current_user_id() );
			$sale_id = $note ? (int) $note['sale_id'] : 0;
			wp_redirect( admin_url( 'admin.php?page=sb-delivery-notes' . ( $sale_id ? '&sale_id=' . $sale_id : '' ) . '&sj_voided=' . $note_id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handlePrintDeliveryNote(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_sj_' . $id );

		$note = $this->delivery_notes->find( $id );
		if ( ! $note ) wp_die( 'Surat jalan tidak ditemukan.' );

		$sale = $this->sale_service->find( (int) $note['sale_id'] );
		if ( ! $sale || ! self::can_view_sale( $sale ) ) wp_die( 'Dokumen penjualan asal tidak ditemukan.' );

		// 0.17.11 Gel.4 (S8): SJ dari penjualan batal tidak boleh
		// tercetak sebagai dokumen sah. SJ-nya sendiri sudah ikut
		// batal saat penjualan di-void (kaskade SaleService::void),
		// jadi yang masih 'issued' di sini adalah data lama yang
		// tidak konsisten — tolak. SJ yang sudah 'void' tetap bisa
		// dicetak ulang sebagai arsip: cetakannya sendiri memuat
		// penanda DIBATALKAN.
		if ( ( $sale['status'] ?? '' ) === 'batal' && ( $note['status'] ?? '' ) !== 'void' ) {
			wp_die( 'Penjualan asal sudah dibatalkan — surat jalan ini tidak sah dan tidak bisa dicetak.' );
		}

		// Audit sisa: cetak SJ wp-admin sama dengan frontend —
		// hanya penjualan lunas (SJ void tetap arsip bercap).
		// Nonce cetak yang sama namanya dulu bisa dipakai ulang
		// di endpoint wp-admin untuk melewati gerbang lunas.
		if ( ( $sale['status'] ?? '' ) !== 'lunas' && ( $note['status'] ?? '' ) !== 'void' ) {
			wp_die( 'Surat jalan ditahan sampai penjualan lunas — belum bisa dicetak.' );
		}

		// Cetak ulang qty bersih sesudah retur (T5); SJ lama tanpa
		// baris memakai seluruh baris penjualan sebagai basis.
		$items = $this->delivery_notes->printItems( $note );
		$store    = $this->settings->all();
		$customer = $sale['customer_id'] ? $this->customers->find( (int) $sale['customer_id'] ) : null;

		$issuer_name = ActorName::issuerNameForDeliveryNote( $note, $GLOBALS['wpdb'] );

		echo $this->delivery_print->render( $note, $sale, $items, $store, $customer, $issuer_name, $GLOBALS['wpdb'] );
		exit;
	}

	// ── Halaman: Retur Penjualan (0.17.11 Gel.3, S10) ───────────────────────

	public function pageReturns(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$sale_id = (int) ( $_GET['sale_id'] ?? 0 );
		if ( $sale_id > 0 ) {
			$this->pageReturnForm( $sale_id );
			return;
		}
		$returns = $this->return_service->listAll( 100 );
		echo '<div class="wrap"><h1>Retur Penjualan</h1>';
		echo '<p>Retur tukar barang dibuat dari penjualan yang sudah lunas; uang tidak kembali — buka daftar <a href="' . esc_url( admin_url( 'admin.php?page=sb-sales' ) ) . '">Penjualan</a> lalu klik <strong>Retur</strong> pada baris penjualannya.</p>';
		if ( isset( $_GET['created'] ) ) {
			echo '<div class="notice notice-success"><p>Retur berhasil dicatat.</p></div>';
		}
		if ( isset( $_GET['voided'] ) ) {
			echo '<div class="notice notice-success"><p>Retur berhasil dibatalkan.</p></div>';
		}
		echo '<table class="wp-list-table widefat fixed striped" style="margin-top:16px">';
		echo '<thead><tr><th>No. Retur</th><th>Tanggal</th><th>Penjualan Asal</th><th>Nilai Retur</th><th>Pengembalian</th><th>Status</th><th>Aksi</th></tr></thead><tbody>';
		foreach ( $returns as $r ) {
			$sale = $this->sale_service->find( (int) $r['sale_id'] );
			$print_url = esc_url( admin_url( 'admin-post.php?action=sb_print_sale_return&id=' . $r['id'] . '&_wpnonce=' . wp_create_nonce( 'sb_print_rt_' . $r['id'] ) ) );
			// T4: tukar bukan "Kurangi piutang"; campuran disebut dua-duanya.
			$refund_label = ReturnDocumentItems::settlementLabel( $r );
			echo '<tr>';
			echo '<td>' . esc_html( $r['doc_number'] ) . '</td>';
			echo '<td>' . esc_html( $r['return_date'] ) . '</td>';
			echo '<td>' . esc_html( $sale ? $sale['doc_number'] : 'ID#' . $r['sale_id'] ) . '</td>';
			echo '<td>Rp ' . esc_html( number_format( (int) $r['total_amount'], 0, ',', '.' ) ) . '</td>';
			echo '<td>' . esc_html( $refund_label ) . '</td>';
			echo '<td>' . esc_html( StatusLabel::label( (string) $r['status'] ) ) . '</td>';
			echo '<td><a href="' . $print_url . '" target="_blank">Cetak</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Formulir buat retur atas satu penjualan: tiap baris menampilkan
	 * sisa qty yang masih bisa diretur (terjual − sudah diretur).
	 * Qty 0 berarti baris itu tidak diretur.
	 */
	private function pageReturnForm( int $sale_id ): void {
		if ( ! current_user_can( 'sb_process_sale' ) ) wp_die( 'Akses ditolak.' );
		$sale = $this->sale_service->find( $sale_id );
		if ( ! $sale ) wp_die( 'Dokumen penjualan tidak ditemukan.' );
		if ( $sale['status'] !== 'lunas' || (int) $sale['paid_amount'] < (int) $sale['grand_total'] || ! empty( $sale['stock_pending'] ) ) {
			wp_die( 'Retur tukar hanya untuk penjualan yang sudah lunas. Penjualan ini belum lunas — selesaikan pembayaran di kasir dulu, atau void nota/invoice-nya bila batal. Uang tidak kembali.' );
		}
		$items     = $this->sale_service->getItems( $sale_id );
		$remaining = $this->return_service->remainingQtyBySaleItem( $sale_id );
		$customer  = $sale['customer_id'] ? $this->customers->find( (int) $sale['customer_id'] ) : null;
		$nonce     = wp_create_nonce( 'sb_sale_return_create' );
		$idem_key  = wp_generate_uuid4();

		echo '<div class="wrap"><h1>Buat Retur Tukar Barang — ' . esc_html( $sale['doc_number'] ) . '</h1>';
		echo '<p>Pelanggan: <strong>' . esc_html( $customer ? $customer['name'] : 'Umum' ) . '</strong> &nbsp;|&nbsp; Total penjualan: <strong>' . MoneyFormat::rupiah( (int) $sale['grand_total'] ) . '</strong> &nbsp;|&nbsp; Sudah dibayar: <strong>' . MoneyFormat::rupiah( (int) $sale['paid_amount'] ) . '</strong> &nbsp;|&nbsp; Status: <strong>' . esc_html( StatusLabel::label( (string) $sale['status'] ) ) . '</strong></p>';
		echo '<p style="color:#666">Isi qty retur per baris (0 = tidak diretur), pilih kondisi, lalu isi barang pengganti senilai total retur. <strong>Uang tidak kembali.</strong> Hanya barang kondisi <strong>Baik</strong> yang kembali ke stok jual; barang <strong>Rusak</strong> wajib alasan, tercatat di jejak stok rusak untuk tinjauan Ramdan, dan tidak menambah stok jual.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="sb_sale_return_create">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		echo '<input type="hidden" name="sale_id" value="' . esc_attr( $sale_id ) . '">';
		echo '<input type="hidden" name="idempotency_key" value="' . esc_attr( $idem_key ) . '">';
		$today_jakarta = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
		echo '<p><label>Tanggal Retur (dikunci hari ini Asia/Jakarta):</label><br><input type="date" name="return_date" value="' . esc_attr( $today_jakarta ) . '" readonly required></p>';
		echo '<p><label>Alasan Retur:</label><br><textarea name="reason" rows="2" cols="60" placeholder="Wajib bila ada barang rusak. Contoh: barang cacat / salah kirim"></textarea></p>';
		echo '<table class="wp-list-table widefat fixed" style="margin-top:16px">';
		echo '<thead><tr><th>Barang</th><th>Terjual</th><th>Sudah Diretur</th><th>Sisa Bisa Diretur</th><th>Qty Retur</th><th>Kondisi</th></tr></thead><tbody>';
		$i = 0;
		foreach ( $items as $item ) {
			$left = $remaining[ (int) $item['id'] ] ?? (float) $item['qty'];
			if ( $left <= 0 ) {
				continue;
			}
			$returned = round( (float) $item['qty'] - $left, 4 );
			echo '<tr>';
			echo '<td>' . esc_html( ( $item['product_name'] ?? "Produk #{$item['product_id']}" ) . ' — ' . MoneyFormat::rupiah( (int) $item['unit_price'] ) . '/' . ( $item['unit_name'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( MoneyFormat::qty( (float) $item['qty'] ) ) . '</td>';
			echo '<td>' . esc_html( MoneyFormat::qty( $returned ) ) . '</td>';
			echo '<td>' . esc_html( MoneyFormat::qty( $left ) ) . '</td>';
			echo '<td><input type="hidden" name="items[' . $i . '][sale_item_id]" value="' . esc_attr( $item['id'] ) . '"><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="items[' . $i . '][qty]" value="0" style="width:90px"></td>';
			echo '<td><select name="items[' . $i . '][condition]"><option value="baik">Baik — kembali ke stok</option><option value="rusak">Rusak — tidak kembali ke stok</option></select></td>';
			echo '</tr>';
			$i++;
		}
		echo '</tbody></table>';
		global $wpdb;
		$products = (array) $wpdb->get_results( "SELECT p.*, u.name AS unit_name FROM `{$wpdb->prefix}sb_products` p LEFT JOIN `{$wpdb->prefix}sb_units` u ON u.id = p.base_unit_id WHERE p.is_active = 1 ORDER BY p.name", ARRAY_A );
		echo '<h2 style="margin-top:24px">Barang Pengganti</h2>';
		echo '<p style="color:#666">Total harga retail barang pengganti harus sama persis dengan total nilai barang yang diretur. Baris kosong diabaikan; barang+satuan yang sama digabung server sebelum pembulatan.</p>';
		echo '<table class="wp-list-table widefat fixed"><thead><tr><th>Barang Pengganti</th><th>Qty</th></tr></thead><tbody>';
		for ( $r = 0; $r < 5; $r++ ) {
			echo '<tr><td><select name="replacements[' . $r . '][product_id]" style="width:100%"><option value="0">— Pilih barang pengganti —</option>';
			foreach ( $products as $product ) {
				echo '<option value="' . esc_attr( $product['id'] ) . '">' . esc_html( $product['sku'] . ' — ' . $product['name'] . ' — ' . MoneyFormat::rupiah( (int) $product['sell_price_retail'] ) . '/' . ( $product['unit_name'] ?? '' ) ) . '</option>';
			}
			echo '</select></td>';
			echo '<td><input type="text" inputmode="decimal" autocomplete="off" data-sb-decimal name="replacements[' . $r . '][qty]" value="0" style="width:90px"></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary" style="margin-top:16px">Catat Retur Tukar Barang</button> ';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=sb-sale-returns' ) ) . '" class="button">Batal</a></p>';
		echo '</form></div>';
	}

	// ── Handler Retur (0.17.11 Gel.3, S10) ───────────────────────────────────

	public function handleSaleReturnCreate(): void {
		// T1 audit retur: wp-admin sama dengan meja kasir —
		// tukar barang saja, penjualan lunas saja, uang tidak
		// kembali. Tidak ada jalur refund tunai/transfer di sini.
		if ( ! current_user_can( \SagaraBaja\Core\Auth\Capabilities::CREATE_SALE_RETURN ) ) wp_die( 'Akses ditolak. Retur diproses kasir/Admin/Ramdan.' );
		check_admin_referer( 'sb_sale_return_create' );
		$sale_id = (int) ( $_POST['sale_id'] ?? 0 );
		$idem_key = sanitize_text_field( $_POST['idempotency_key'] ?? '' );
		$items = [];
		foreach ( ( $_POST['items'] ?? [] ) as $row ) {
			$qty = MoneyFormat::parse_post_decimal( $row['qty'] ?? 0 );
			if ( $qty <= 0 ) {
				continue;
			}
			$items[] = [
				'sale_item_id' => (int) ( $row['sale_item_id'] ?? 0 ),
				'qty'          => $qty,
				'condition'    => sanitize_text_field( $row['condition'] ?? 'baik' ),
			];
		}
		$replacements = [];
		foreach ( ( $_POST['replacements'] ?? [] ) as $row ) {
			$qty = MoneyFormat::parse_post_decimal( $row['qty'] ?? 0 );
			if ( (int) ( $row['product_id'] ?? 0 ) <= 0 || $qty <= 0 ) {
				continue;
			}
			$replacements[] = [
				'product_id' => (int) $row['product_id'],
				'qty'        => $qty,
				'unit_id'    => (int) ( $row['unit_id'] ?? 0 ),
			];
		}
		try {
			$today_jakarta = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Jakarta' ) ) )->format( 'Y-m-d' );
			$return_id = $this->return_service->createExchange( [
				'sale_id'         => $sale_id,
				'return_date'     => $today_jakarta,
				'created_by'      => get_current_user_id(),
				'reason'          => sanitize_textarea_field( $_POST['reason'] ?? '' ),
				'notes'           => sanitize_textarea_field( $_POST['notes'] ?? '' ),
				'idempotency_key' => $idem_key,
				'items'           => $items,
				'replacements'    => $replacements,
			] );
			// S2: replay persis tidak menulis audit palsu baru.
			if ( ! $this->return_service->wasLastCreateReplay() ) {
				$this->audit->log( 'sale_return_exchange', 'sb_sale_returns', $return_id, null, [ 'sale_id' => $sale_id, 'created_by' => get_current_user_id() ] );
			}
			wp_redirect( admin_url( 'admin.php?page=sb-sale-returns&created=' . $return_id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Gagal mencatat retur tukar barang: ' . $e->getMessage() ) );
		}
		exit;
	}

	public function handleSaleReturnVoid(): void {
		// Gerbang OR seperti void penjualan (F7): kasir memegang
		// sb_process_sale, Owner/Admin memegang sb_void_transaction.
		if ( ! current_user_can( 'sb_process_sale' ) && ! current_user_can( 'sb_void_transaction' ) ) wp_die( 'Akses ditolak.' );
		check_admin_referer( 'sb_sale_return_void' );
		$id     = (int) ( $_POST['return_id'] ?? 0 );
		$reason = sanitize_textarea_field( $_POST['void_reason'] ?? '' );
		try {
			$this->return_service->void( $id, $reason, get_current_user_id(), current_user_can( Capabilities::MANAGE_COST_PRICE ) || current_user_can( 'manage_options' ) );
			$this->audit->log( 'sale_return_void', 'sb_sale_returns', $id, null, [ 'reason' => $reason ] );
			wp_redirect( admin_url( 'admin.php?page=sb-sale-returns&voided=' . $id ) );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		exit;
	}

	public function handlePrintSaleReturn(): void {
		if ( ! current_user_can( 'sb_view_sales' ) ) wp_die( 'Akses ditolak.' );
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'sb_print_rt_' . $id );

		$retur = $this->return_service->find( $id );
		if ( ! $retur ) wp_die( 'Dokumen retur tidak ditemukan.' );

		$sale = $this->sale_service->find( (int) $retur['sale_id'] );
		if ( ! $sale || ! self::can_view_sale( $sale ) ) wp_die( 'Dokumen penjualan asal tidak ditemukan.' );

		$items    = $this->return_service->getItems( $id );
		$store    = $this->settings->all();
		$customer = $sale['customer_id'] ? $this->customers->find( (int) $sale['customer_id'] ) : null;

		$issuer_name = SaleReturnPrintService::issuerNameForReturn( $retur, $GLOBALS['wpdb'] );

		$replacements = ReturnDocumentItems::replacementsForReturn( $retur, $GLOBALS['wpdb'] );
		echo $this->return_print->render( $retur, $sale, $items, $store, $customer, $issuer_name, $replacements, $GLOBALS['wpdb'] );
		exit;
	}
}

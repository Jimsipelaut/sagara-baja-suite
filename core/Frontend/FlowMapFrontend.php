<?php
namespace SagaraBaja\Core\Frontend;

use SagaraBaja\Core\Auth\Capabilities;
use SagaraBaja\Core\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * FlowMapFrontend — halaman "Peta Alur" gaya n8n (0.17.64).
 *
 * Shortcode: [sb_flow_map]
 * Halaman otomatis: /peta-alur/ (id tersimpan di option
 * 'sb_flow_map_page_id', dibuat idempoten via PageManager).
 *
 * Diagram node + pipa animasi aliran data antar akun/peran:
 * Konsumen → Marketing → Kasir → Ramdan → Supplier/Gudang →
 * Stok, Jurnal/Laporan/Laba, Penggajian. Klik node menyorot pipa
 * terkait + penjelasan singkat. Tanpa library berat: SVG + CSS +
 * sedikit JS inline. Hanya Owner/Admin (sb_view_flow_map).
 */
class FlowMapFrontend {

	public const PAGE_SLUG   = 'peta-alur';
	public const PAGE_OPTION = 'sb_flow_map_page_id';
	public const PAGE_TITLE  = 'Peta Alur';

	public static function register(): void {
		add_shortcode( 'sb_flow_map', [ self::class, 'render_shortcode' ] );
		add_action( 'init', [ self::class, 'maybe_ensure_page' ] );
	}

	public static function ensure_page(): int {
		return PageManager::ensure_page( self::PAGE_SLUG, self::PAGE_TITLE, '[sb_flow_map]', self::PAGE_OPTION );
	}

	public static function maybe_ensure_page(): void {
		if ( (int) get_option( self::PAGE_OPTION, 0 ) <= 0 ) {
			self::ensure_page();
		}
	}

	public static function page_url(): string {
		return PageManager::page_url( self::PAGE_OPTION, self::PAGE_SLUG );
	}

	/**
	 * Node diagram: peran/akun + tugas bahasa sederhana + posisi
	 * grid desktop (col 1-4, row 1-3) — node sejajar rapi, pipa digambar JS dari posisi node nyata.
	 *
	 * @return array<string,array{label:string,icon:string,col:int,row:int,tasks:string[],desc:string}>
	 */
	public static function nodes(): array {
		return [
			'konsumen'   => [
				'label' => 'Konsumen',
				'icon'  => '🧑',
				'col' => 1,
				'row' => 2,
				'tasks' => [ 'Pesan / beli barang', 'Bayar lunas di kasir', 'Terima barang + surat jalan' ],
				'desc'  => 'Konsumen beli lewat Marketing, bayar lunas ke Kasir, lalu terima barang dengan surat jalan (nama supir ditulis tangan).',
			],
			'marketing'  => [
				'label' => 'Marketing (2 orang)',
				'icon'  => '📣',
				'col' => 2,
				'row' => 1,
				'tasks' => [ 'Buat penjualan + nota/invoice', 'Buat PO ke supplier', 'Catat retur tukar barang', 'Tambah pelanggan baru' ],
				'desc'  => 'Marketing membuat nota/invoice yang masuk antrean kasir dan PO punya sendiri saja. Diskon bebas asal tidak di bawah modal. Tidak lihat laba, tidak terima uang, tidak mencetak.',
			],
			'kasir'      => [
				'label' => 'Kasir (1 orang)',
				'icon'  => '🧾',
				'col' => 3,
				'row' => 1,
				'tasks' => [ 'Terima uang — harus lunas', 'Cetak nota/invoice/surat jalan/bukti bayar', 'Laba harian + scan QR absensi', 'Approve sementara PO/kasbon' ],
				'desc'  => 'Kasir bekerja di meja kasir (/kasir/), bukan POS: menerima uang lunas penjualan Marketing (tunai/transfer/QRIS, harus lunas), sesudah lunas stok + surat jalan keluar lalu kasir mencetak nota/invoice, surat jalan, dan bukti bayar resmi bernomor. Laba hanya rekap harian total saja. Bila Ramdan tidak di tempat, kasir boleh approve sementara.',
			],
			'ramdan'     => [
				'label' => 'Ramdan (Owner)',
				'icon'  => '👑',
				'col' => 3,
				'row' => 2,
				'tasks' => [ 'Approve PO + kasbon', 'Atur harga modal + target/bonus', 'Terima barang, bayar supplier', 'Penggajian + semua laporan' ],
				'desc'  => 'Ramdan pegang semuanya: approve PO/kasbon, harga modal, target dan bonus Marketing, terima barang, bayar supplier, penggajian, dan dashboard lengkap.',
			],
			'supplier'   => [
				'label' => 'Supplier / Gudang',
				'icon'  => '🚚',
				'col' => 2,
				'row' => 3,
				'tasks' => [ 'Terima PO yang disetujui', 'Kirim barang ke gudang', 'Barang diterima Ramdan' ],
				'desc'  => 'Supplier mengirim barang sesuai PO yang sudah di-approve. Barang yang datang diterima dan dicatat Ramdan, lalu masuk stok.',
			],
			'stok'       => [
				'label' => 'Stok Barang',
				'icon'  => '📦',
				'col' => 4,
				'row' => 1,
				'tasks' => [ 'Ter-reservasi saat nota masuk antrean kasir', 'Keluar sesudah kasir menerima lunas', 'Bertambah saat barang datang', 'Retur tukar: lama masuk, pengganti keluar' ],
				'desc'  => 'Stok ter-reservasi saat nota/invoice masuk antrean kasir dan baru keluar sesudah kasir menerima lunas (atau kasbon sah). Penerimaan barang menambah, retur tukar menukar. Stok kurang membuat nota ditolak sistem.',
			],
			'jurnal'     => [
				'label' => 'Jurnal, Laporan & Laba',
				'icon'  => '📊',
				'col' => 4,
				'row' => 2,
				'tasks' => [ 'Uang masuk tercatat otomatis', 'Laba kotor & bersih', 'Piutang, kas & bank' ],
				'desc'  => 'Semua transaksi jadi jurnal otomatis. Laba kotor dan bersih hanya dilihat Kasir dan Ramdan.',
			],
			'penggajian' => [
				'label' => 'Penggajian',
				'icon'  => '💰',
				'col' => 4,
				'row' => 3,
				'tasks' => [ 'Gaji pokok + lembur', 'Bonus target Marketing', 'Slip gaji karyawan' ],
				'desc'  => 'Penggajian hanya dibuat Ramdan. Bonus Marketing dihitung dari persen kelebihan target, capaian dari penjualan lunas saja, lalu masuk gaji.',
			],
		];
	}

	/**
	 * Pipa aliran data antar node + label data yang mengalir.
	 *
	 * @return array<int,array{from:string,to:string,label:string,route:string}>
	 */
	public static function edges(): array {
		return [
			[ 'from' => 'konsumen', 'to' => 'marketing', 'label' => 'pesanan', 'route' => 'elbow' ],
			[ 'from' => 'marketing', 'to' => 'kasir', 'label' => 'antrean nota', 'route' => 'elbow' ],
			[ 'from' => 'konsumen', 'to' => 'kasir', 'label' => 'uang lunas', 'route' => 'top2' ],
			[ 'from' => 'marketing', 'to' => 'ramdan', 'label' => 'minta approve', 'route' => 'elbow' ],
			[ 'from' => 'ramdan', 'to' => 'supplier', 'label' => 'PO disetujui', 'route' => 'elbow' ],
			[ 'from' => 'supplier', 'to' => 'stok', 'label' => 'barang datang', 'route' => 'bottom' ],
			[ 'from' => 'kasir', 'to' => 'stok', 'label' => 'lunas: stok keluar', 'route' => 'top1' ],
			[ 'from' => 'kasir', 'to' => 'jurnal', 'label' => 'uang + laba', 'route' => 'elbow' ],
			[ 'from' => 'ramdan', 'to' => 'jurnal', 'label' => 'bayar supplier', 'route' => 'elbow' ],
			[ 'from' => 'stok', 'to' => 'jurnal', 'label' => 'stok & HPP', 'route' => 'elbow' ],
			[ 'from' => 'kasir', 'to' => 'ramdan', 'label' => 'absensi QR', 'route' => 'elbow' ],
			[ 'from' => 'ramdan', 'to' => 'penggajian', 'label' => 'gaji + bonus', 'route' => 'elbow' ],
		];
	}

	public static function render_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::VIEW_FLOW_MAP ) ) {
			return self::render_denied_view();
		}
		SyncEngine::enqueue();
		return AppShell::page( 'peta-alur', 'flowmap', [], self::render_fragment( [] ), 'sb-app sb-container' );
	}

	/**
	 * Fragmen modul 'flowmap' untuk mesin sinkron.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function render_fragment( array $params ): string {
		if ( ! is_user_logged_in() ) {
			return self::render_login_view();
		}
		if ( ! current_user_can( Capabilities::VIEW_FLOW_MAP ) ) {
			return self::render_denied_view();
		}
		return AppShell::head( 'Peta Alur', self::page_url() ) . self::render_body();
	}

	/** Isi diagram (node grid rapi + pipa digambar dari posisi node nyata). */
	public static function render_body(): string {
		$nodes = self::nodes();
		$edges = self::edges();

		ob_start();
		?>
		<div class="sb-flowmap" data-sb-flowmap>
			<p class="sb-flowmap-hint">Klik satu kotak untuk melihat data yang masuk dan keluar dari akun itu. Titik yang mengalir di pipa = data yang bergerak.</p>
			<div class="sb-flowmap-canvas" data-sb-flowmap-canvas>
				<svg class="sb-flowmap-pipes" data-sb-flowmap-pipes aria-hidden="true">
					<defs>
						<marker id="sb-flow-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
							<path d="M0,0 L10,5 L0,10 z" fill="#1256C4"></path>
						</marker>
					</defs>
				</svg>
				<?php foreach ( $nodes as $key => $node ) : ?>
					<button type="button" class="sb-flow-node" data-node="<?php echo esc_attr( $key ); ?>"
						data-desc="<?php echo esc_attr( $node['desc'] ); ?>"
						style="grid-column:<?php echo esc_attr( (string) $node['col'] ); ?>;grid-row:<?php echo esc_attr( (string) $node['row'] ); ?>;"
						aria-pressed="false">
						<span class="sb-flow-node-head"><span aria-hidden="true"><?php echo esc_html( $node['icon'] ); ?></span> <?php echo esc_html( $node['label'] ); ?></span>
						<?php foreach ( $node['tasks'] as $task ) : ?>
							<span class="sb-flow-node-task"><?php echo esc_html( $task ); ?></span>
						<?php endforeach; ?>
						<span class="sb-flow-port sb-flow-port-in" aria-hidden="true"></span>
						<span class="sb-flow-port sb-flow-port-out" aria-hidden="true"></span>
					</button>
				<?php endforeach; ?>
				<?php /* 0.17.68: lapisan label TERPISAH di atas node (z-index 3)
				         dengan latar pill solid — label tidak lagi tertutup kotak. */ ?>
				<svg class="sb-flowmap-labels" data-sb-flowmap-labels aria-hidden="true"></svg>
			</div>
			<script type="application/json" data-sb-flowmap-edges><?php echo wp_json_encode( $edges ); ?></script>
			<div class="sb-flowmap-info" data-sb-flowmap-info aria-live="polite">
				<strong>Peta Alur Sagara Baja</strong> — konsumen beli ke Marketing, uang diterima Kasir, PO di-approve Ramdan. Klik kotak mana pun untuk penjelasan dan sorotan pipanya.
			</div>
			<ul class="sb-flowmap-list">
				<?php foreach ( $edges as $edge ) : ?>
					<li data-from="<?php echo esc_attr( $edge['from'] ); ?>" data-to="<?php echo esc_attr( $edge['to'] ); ?>">
						<strong><?php echo esc_html( $nodes[ $edge['from'] ]['label'] ); ?></strong>
						<span aria-hidden="true">→</span>
						<strong><?php echo esc_html( $nodes[ $edge['to'] ]['label'] ); ?></strong>
						: <?php echo esc_html( $edge['label'] ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<style>
				.sb-flowmap{color:#0f172a;max-width:100%}
				.sb-flowmap-hint{color:#475569;font-size:14px;margin:0 0 14px}
				.sb-flowmap-canvas{position:relative;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));grid-template-rows:repeat(3,1fr);column-gap:88px;row-gap:56px;padding:72px 36px;min-height:680px;background:#f8fafc radial-gradient(#cbd5e1 1.2px,transparent 1.2px);background-size:22px 22px;border:1px solid #dbeafe;border-radius:16px}
				.sb-flowmap-pipes{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;overflow:visible;z-index:0}
				.sb-flowmap-labels{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;overflow:visible;z-index:3}
				.sb-flow-pipe{fill:none;stroke:#1256C4;stroke-width:2.5;stroke-dasharray:7 6;opacity:.5;animation:sb-flow-dash 1.2s linear infinite;transition:opacity .2s}
				.sb-flow-dot{fill:#FFC400;stroke:#1256C4;stroke-width:1.5;transition:opacity .2s}
				.sb-flow-pipe-label{font-size:13px;font-weight:700;fill:#0B3C8C}
				.sb-flow-pipe-label-bg{fill:#ffffff;stroke:#93c5fd;stroke-width:1.5}
				.sb-flow-pipe-label-wrap{transition:opacity .2s}
				@keyframes sb-flow-dash{to{stroke-dashoffset:-13}}
				.sb-flow-node{position:relative;z-index:1;width:100%;height:100%;min-width:0;text-align:left;background:#fff;border:2px solid #1256C4;border-radius:14px;padding:18px 20px;cursor:pointer;box-shadow:0 4px 14px rgba(11,60,140,.12);transition:opacity .2s,box-shadow .2s,border-color .2s;font:inherit;align-self:stretch}
				.sb-flow-node:hover,.sb-flow-node:focus-visible{box-shadow:0 6px 20px rgba(11,60,140,.25);outline:none}
				.sb-flow-node.is-active{border-color:#FFC400;box-shadow:0 0 0 3px #FFC400,0 8px 22px rgba(11,60,140,.3)}
				.sb-flow-node-head{display:block;font-weight:700;color:#0B3C8C;font-size:17px;line-height:1.35;margin-bottom:7px}
				.sb-flow-node-task{display:block;font-size:14.5px;color:#334155;line-height:1.5}
				.sb-flow-node-task::before{content:"• ";color:#1256C4;font-weight:700}
				.sb-flow-port{position:absolute;top:50%;width:12px;height:12px;margin-top:-6px;border-radius:50%;background:#fff;border:3px solid #1256C4}
				.sb-flow-port-in{left:-8px}.sb-flow-port-out{right:-8px;background:#FFC400}
				.sb-flowmap.has-selection .sb-flow-pipe,.sb-flowmap.has-selection .sb-flow-dot,.sb-flowmap.has-selection .sb-flow-pipe-label-wrap,.sb-flowmap.has-selection .sb-flow-node,.sb-flowmap.has-selection .sb-flowmap-list li{opacity:.15}
				.sb-flowmap.has-selection .is-related{opacity:1}
				.sb-flowmap.has-selection .sb-flow-pipe.is-related{stroke-width:4}
				.sb-flowmap-info{margin-top:16px;background:#eff6ff;border:1px solid #bfdbfe;border-left:5px solid #FFC400;border-radius:12px;padding:14px 16px;font-size:15px;line-height:1.55}
				.sb-flowmap-list{margin:16px 0 0;padding:0;list-style:none;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr));gap:10px}
				.sb-flowmap-list li{background:#fff;border:1px solid #dbeafe;border-radius:10px;padding:11px 13px;font-size:14px;line-height:1.5;transition:opacity .2s}
				@media (max-width:1024px){.sb-flowmap-canvas{column-gap:52px;padding:64px 22px}}
				@media (max-width:860px){
					.sb-flowmap-canvas{display:flex;flex-direction:column;gap:30px;padding:18px}
					.sb-flowmap-pipes,.sb-flowmap-labels{display:none}
					.sb-flow-node{height:auto}
					.sb-flow-node::after{content:"↓";position:absolute;left:50%;bottom:-27px;transform:translateX(-50%);color:#1256C4;font-weight:800;font-size:18px}
					.sb-flow-node:last-of-type::after{display:none}
					.sb-flow-port{display:none}
				}
				@media (prefers-reduced-motion:reduce){.sb-flow-pipe{animation:none}.sb-flow-dot{display:none}}
			</style>
			<script>
			(function(){
				var root=document.querySelector('[data-sb-flowmap]');
				if(!root||root.dataset.sbFlowReady){return;}
				root.dataset.sbFlowReady='1';
				var canvas=root.querySelector('[data-sb-flowmap-canvas]');
				var svg=root.querySelector('[data-sb-flowmap-pipes]');
				var labelSvg=root.querySelector('[data-sb-flowmap-labels]');
				var edges=[];
				try{edges=JSON.parse(root.querySelector('[data-sb-flowmap-edges]').textContent||'[]');}catch(e){}
				var NS='http://www.w3.org/2000/svg';
				function nodeEl(k){return root.querySelector('[data-node="'+k+'"]');}
				function draw(){
					if(window.innerWidth<=860){return;}
					var cr=canvas.getBoundingClientRect();
					svg.setAttribute('viewBox','0 0 '+cr.width+' '+cr.height);
					labelSvg.setAttribute('viewBox','0 0 '+cr.width+' '+cr.height);
					svg.querySelectorAll('.sb-flow-pipe,.sb-flow-dot').forEach(function(el){el.remove();});
					labelSvg.querySelectorAll('.sb-flow-pipe-label-wrap').forEach(function(el){el.remove();});
					var active=root.querySelector('.sb-flow-node.is-active');
					var activeKey=active?active.getAttribute('data-node'):null;
					edges.forEach(function(edge,i){
						var a=nodeEl(edge.from),b=nodeEl(edge.to);
						if(!a||!b){return;}
						var ar=a.getBoundingClientRect(),br=b.getBoundingClientRect();
						var ax=ar.left-cr.left,ay=ar.top-cr.top,aw=ar.width,ah=ar.height;
						var bx=br.left-cr.left,by=br.top-cr.top,bw=br.width,bh=br.height;
						var acx=ax+aw/2,acy=ay+ah/2,bcx=bx+bw/2,bcy=by+bh/2;
						/* 0.17.68 redesign: pipa ORTOGONAL siku rapi gaya n8n,
						   bukan kurva menyilang. Label di segmen lurus. */
						var d,lx,ly,route=edge.route||'elbow';
						if(route==='top1'||route==='top2'){
							var laneY=(route==='top1'?26:50);
							d='M'+acx+','+ay+' V'+laneY+' H'+bcx+' V'+by;
							lx=(acx+bcx)/2;ly=laneY;
						}else if(route==='bottom'){
							var laneB=cr.height-30,rx=cr.width-18;
							d='M'+acx+','+(ay+ah)+' V'+laneB+' H'+rx+' V'+bcy+' H'+(bx+bw);
							lx=(acx+rx)/2;ly=laneB;
						}else if(Math.abs(acx-bcx)<4){
							var vy1=bcy>acy?ay+ah:ay,vy2=bcy>acy?by:by+bh;
							d='M'+acx+','+vy1+' V'+vy2;
							lx=acx;ly=(vy1+vy2)/2;
						}else{
							var fwd=bcx>acx;
							var x1=fwd?ax+aw:ax,x2=fwd?bx:bx+bw,mx=(x1+x2)/2;
							d='M'+x1+','+acy+' H'+mx+' V'+bcy+' H'+x2;
							lx=mx;ly=(acy+bcy)/2;
						}
						var related=activeKey&&(edge.from===activeKey||edge.to===activeKey);
						var path=document.createElementNS(NS,'path');
						path.setAttribute('class','sb-flow-pipe'+(related?' is-related':''));
						path.setAttribute('d',d);path.setAttribute('marker-end','url(#sb-flow-arrow)');
						path.dataset.from=edge.from;path.dataset.to=edge.to;
						svg.appendChild(path);
						var dot=document.createElementNS(NS,'circle');
						dot.setAttribute('class','sb-flow-dot'+(related?' is-related':''));
						dot.setAttribute('r','5');dot.dataset.from=edge.from;dot.dataset.to=edge.to;
						var anim=document.createElementNS(NS,'animateMotion');
						anim.setAttribute('dur',(3+(i%4))+'s');anim.setAttribute('repeatCount','indefinite');anim.setAttribute('path',d);
						dot.appendChild(anim);svg.appendChild(dot);
						var wrap=document.createElementNS(NS,'g');
						wrap.setAttribute('class','sb-flow-pipe-label-wrap'+(related?' is-related':''));
						wrap.dataset.from=edge.from;wrap.dataset.to=edge.to;
						var bg=document.createElementNS(NS,'rect');
						bg.setAttribute('class','sb-flow-pipe-label-bg');bg.setAttribute('rx','10');
						var label=document.createElementNS(NS,'text');
						label.setAttribute('class','sb-flow-pipe-label');
						label.setAttribute('x',lx);label.setAttribute('y',ly+4.5);
						label.setAttribute('text-anchor','middle');
						label.textContent=edge.label;
						wrap.appendChild(bg);wrap.appendChild(label);
						labelSvg.appendChild(wrap);
						var tw=label.getComputedTextLength()+18;
						bg.setAttribute('x',lx-tw/2);bg.setAttribute('y',ly-11);
						bg.setAttribute('width',tw);bg.setAttribute('height','22');
					});
				}
				draw();
				var t;window.addEventListener('resize',function(){clearTimeout(t);t=setTimeout(draw,150);});
				var info=root.querySelector('[data-sb-flowmap-info]');
				var nodes=root.querySelectorAll('.sb-flow-node');
				nodes.forEach(function(node){
					node.addEventListener('click',function(){
						var key=node.getAttribute('data-node');
						var was=node.classList.contains('is-active');
						nodes.forEach(function(n){n.classList.remove('is-active','is-related');n.setAttribute('aria-pressed','false');});
						root.querySelectorAll('.sb-flowmap-list li.is-related').forEach(function(el){el.classList.remove('is-related');});
						if(was){root.classList.remove('has-selection');draw();return;}
						root.classList.add('has-selection');
						node.classList.add('is-active','is-related');
						node.setAttribute('aria-pressed','true');
						root.querySelectorAll('.sb-flowmap-list li').forEach(function(li){
							if(li.getAttribute('data-from')===key||li.getAttribute('data-to')===key){
								li.classList.add('is-related');
								[nodeEl(li.getAttribute('data-from')),nodeEl(li.getAttribute('data-to'))].forEach(function(n){if(n){n.classList.add('is-related');}});
							}
						});
						info.innerHTML='<strong></strong> — ';
						info.querySelector('strong').textContent=node.querySelector('.sb-flow-node-head').textContent.trim();
						info.appendChild(document.createTextNode(node.getAttribute('data-desc')||''));
						draw();
					});
				});
			})();
			</script>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_denied_view(): string {
		return '<div class="sb-app sb-denied-card" style="max-width:520px;margin:60px auto;background:#fff;padding:30px;border-radius:12px;text-align:center;color:#b91c1c;border:1px solid #fecaca;font-family:sans-serif;"><h3>Akses Ditolak</h3><p style="color:#475569;">'
			. esc_html__( 'Halaman Peta Alur hanya untuk Owner/Admin.', 'sagara-baja-suite' )
			. '</p><p><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Keluar (Logout)</a></p></div>';
	}

	private static function render_login_view(): string {
		$settings  = SettingsRepository::get_all();
		$login_url = wp_login_url( self::page_url() );
		ob_start();
		?>
		<div class="sb-app sb-auth-card" style="max-width:480px;margin:60px auto;padding:36px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;text-align:center;font-family:sans-serif;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.08);">
			<div style="font-size:40px;margin-bottom:12px;">🗺️</div>
			<h2 style="margin:0 0 8px;font-size:22px;">Peta Alur — <?php echo esc_html( (string) ( $settings['store_name'] ?? '' ) ); ?></h2>
			<p style="margin:0 0 22px;color:#64748b;font-size:14px;">Silakan masuk dengan akun Owner/Admin untuk melihat peta alur.</p>
			<a href="<?php echo esc_url( $login_url ); ?>" style="display:inline-block;background:#1256C4;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;">Masuk (Login)</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}

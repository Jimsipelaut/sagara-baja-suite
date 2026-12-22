document.addEventListener('DOMContentLoaded', () => {
  document.documentElement.classList.add('sb-js');
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const cfg = window.SB_COMPRO || {};

  // 2.10.8 preloader teks SAGARA BAJA dilambatkan: counter 0-100 (2 dtk)
  // + curtain wipe mulai 2,25 dtk, total ~2,85 dtk. Klik/tekan lewati.
  const txCount = document.querySelector('[data-tx-count]');
  if (txCount && document.documentElement.classList.contains('sb-preload')) {
    const t0 = performance.now();
    const tick = now => { const p = Math.min(1,(now-t0)/2000); const e = 1-Math.pow(1-p,3);
      txCount.textContent = Math.round(e*100); if (p<1) requestAnimationFrame(tick); };
    requestAnimationFrame(tick);
  }
  if (document.documentElement.classList.contains('sb-preload')) {
    let preDone = false;
    const preExit = () => {
      if (preDone) return; preDone = true;
      document.documentElement.classList.add('sb-preload-exit');
      setTimeout(() => document.documentElement.classList.remove('sb-preload', 'sb-preload-exit'), 650);
    };
    setTimeout(preExit, 2250);
    const pre = document.getElementById('sb-preloader');
    if (pre) pre.addEventListener('click', preExit);
    window.addEventListener('keydown', preExit, { once: true });
  }
  const grid = document.getElementById('product-grid');
  const count = document.getElementById('product-count');
  const tabs = document.querySelectorAll('.product-tab');
  const search = document.getElementById('product-search');
  let products = [];
  let filter = 'semua';

  // Menu mobile
  const menu = document.getElementById('mobilemenu');
  const openBtn = document.getElementById('open-button');
  const closeBtn = document.getElementById('close-button');
  const setMenu = open => {
    menu.classList.toggle('open', open);
    if (openBtn) openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  if (openBtn) openBtn.addEventListener('click', () => setMenu(true));
  if (closeBtn) closeBtn.addEventListener('click', () => setMenu(false));
  menu.querySelectorAll('a').forEach(a =>
    a.addEventListener('click', () => setMenu(false)));

  // 2.5.0 header pill: bayangan menguat sesudah scroll
  const topbar = document.querySelector('.topbar');
  if (topbar) {
    const onScrollBar = () => topbar.classList.toggle('is-scrolled', window.scrollY > 24);
    window.addEventListener('scroll', onScrollBar, { passive: true });
    onScrollBar();
  }

  // 2.5.0 progress tipis bawah hero: pesan keunggulan berganti
  // (teks keunggulan yang sudah ada; klik tombol memilih, hover/fokus
  // menjeda, reduced-motion tidak berputar otomatis).
  const heroProg = document.querySelector('[data-hero-progress]');
  if (heroProg) {
    const PESAN = [
      ['01', 'Produk Berkualitas (SNI)'],
      ['02', 'Harga Kompetitif'],
      ['03', 'Pengiriman Tepat Waktu']
    ];
    const msgEl = heroProg.querySelector('[data-hero-msg]');
    const barEl = heroProg.querySelector('[data-hero-bar]');
    const dots = [...heroProg.querySelectorAll('[data-hero-dot]')];
    const DUR = 4500;
    let cur = 0, timer = null, startedAt = 0, raf = null, paused = false;
    const paintBar = () => {
      if (!barEl) return;
      const t = paused ? 0 : Math.min(1, (performance.now() - startedAt) / DUR);
      barEl.style.width = (t * 100).toFixed(1) + '%';
      if (!paused && !reduceMotion) raf = requestAnimationFrame(paintBar);
    };
    const show = i => {
      cur = i;
      dots.forEach((d, di) => d.setAttribute('aria-selected', di === i ? 'true' : 'false'));
      if (!msgEl) return;
      if (reduceMotion) {
        msgEl.innerHTML = '<b>' + PESAN[i][0] + '</b><span>' + PESAN[i][1] + '</span>';
        return;
      }
      msgEl.classList.add('is-fading');
      setTimeout(() => {
        msgEl.innerHTML = '<b>' + PESAN[i][0] + '</b><span>' + PESAN[i][1] + '</span>';
        msgEl.classList.remove('is-fading');
      }, 220);
    };
    const schedule = () => {
      clearTimeout(timer);
      cancelAnimationFrame(raf);
      startedAt = performance.now();
      if (barEl) barEl.style.width = '0%';
      if (reduceMotion || paused) return;
      raf = requestAnimationFrame(paintBar);
      timer = setTimeout(() => { show((cur + 1) % PESAN.length); schedule(); }, DUR);
    };
    dots.forEach(d => d.addEventListener('click', () => {
      show(Number(d.getAttribute('data-hero-dot')));
      schedule();
    }));
    heroProg.addEventListener('mouseenter', () => { paused = true; schedule(); });
    heroProg.addEventListener('mouseleave', () => { paused = false; schedule(); });
    heroProg.addEventListener('focusin', () => { paused = true; schedule(); });
    heroProg.addEventListener('focusout', () => { paused = false; schedule(); });
    schedule();
  }

  function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c =>
      ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  const KAT_LABEL = {
    penulangan: 'Besi Beton & Penulangan', pipa: 'Pipa & Hollow',
    profil: 'Baja Profil', plat: 'Plat & Lantai Deck',
    atap: 'Atap & Rangka', aksesoris: 'Aksesoris'
  };
  // Animorio "Serum product card" diadaptasi: produk.json tidak punya
  // varian/harga, jadi segmennya jenis pertanyaan (bukan ukuran/harga
  // karangan); pill meluncur, foto membesar pegas, pesan WA mengikuti.
  const SEG = [
    ['Spesifikasi', 'spesifikasi dan ukuran yang tersedia untuk'],
    ['Harga', 'penawaran harga untuk'],
    ['Stok', 'ketersediaan stok untuk']
  ];
  const WA_ICON = '<svg class="wa-ico" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm5.2 14.2c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.4-.7-2.9-1.2-4.7-4.1-4.9-4.3-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.9 2.1c.1.2.1.4 0 .6l-.4.6-.4.5c-.1.1-.3.3-.1.6.2.3.8 1.4 1.8 2.2 1.2 1.1 2.3 1.5 2.6 1.6.3.1.5.1.7-.1l1-1.2c.2-.3.4-.2.7-.1l2.1 1c.3.2.5.3.6.4 0 .1 0 .7-.2 1.1z"/></svg>';

  function waLink(p, segIdx) {
    return 'https://wa.me/6282127920930?text=' + encodeURIComponent(
      'Halo Sagara Baja, saya ingin bertanya tentang ' + SEG[segIdx][1] + ' ' + p.nama + '.');
  }

  function card(p, i) {
    const num = String(i + 1).padStart(2, '0');
    const segs = SEG.map((s, si) =>
      '<button type="button" role="radio" data-seg="' + si + '" aria-checked="' +
      (si === 1 ? 'true' : 'false') + '" tabindex="' + (si === 1 ? '0' : '-1') + '">' +
      s[0] + '</button>').join('');
    return '<article class="card" style="--i:' + Math.min(i, 11) + '" data-nama="' + esc(p.nama) + '">' +
      '<div class="ph"><img src="' + esc(p.gambarUrl) + '" alt="' + esc(p.nama) + '" loading="lazy" decoding="async" width="480" height="360">' +
      '<span class="duo" aria-hidden="true"></span>' +
      '<span class="idx">' + num + '</span>' +
      '<span class="badge">' + esc(KAT_LABEL[p.kategori] || p.kategori) + '</span></div>' +
      '<div class="bd"><h4>' + esc(p.nama) + '</h4><p>' + esc(p.deskripsi) + '</p>' +
      '<div class="seg" role="radiogroup" aria-label="Jenis pertanyaan ' + esc(p.nama) + '">' +
      '<span class="seg-pill" aria-hidden="true" style="transform:translateX(100%)"></span>' + segs + '</div>' +
      '<a class="cek" href="' + waLink(p, 1) + '" target="_blank" rel="noopener" aria-label="Tanya ' + esc(p.nama) + ' via WhatsApp">' +
      WA_ICON + '<span data-cek-label>Tanya via WhatsApp</span>' +
      '<svg class="tick" viewBox="0 0 16 16" aria-hidden="true"><path pathLength="1" d="M3 8.6l3.4 3.4L13 5"/></svg>' +
      '<span aria-hidden="true">&#8599;</span></a></div></article>';
  }

  // Segmen kartu: delegasi klik + panah keyboard (radiogroup)
  if (grid) {
    const pickSeg = btn => {
      const cardEl = btn.closest('.card');
      const segEl = btn.closest('.seg');
      const si = Number(btn.getAttribute('data-seg'));
      segEl.querySelectorAll('button').forEach(b => {
        const on = b === btn;
        b.setAttribute('aria-checked', on ? 'true' : 'false');
        b.tabIndex = on ? 0 : -1;
      });
      segEl.querySelector('.seg-pill').style.transform = 'translateX(' + si * 100 + '%)';
      const img = cardEl.querySelector('.ph img');
      if (img && !reduceMotion) {
        img.style.transform = 'scale(' + [1.02, 1.1, 1.16][si] + ')';
      }
      const link = cardEl.querySelector('.cek');
      link.href = waLink({ nama: cardEl.getAttribute('data-nama') }, si);
      link.classList.remove('sent');
      link.querySelector('[data-cek-label]').textContent = 'Tanya via WhatsApp';
    };
    grid.addEventListener('click', e => {
      const btn = e.target.closest('.seg button');
      if (btn) { pickSeg(btn); return; }
      const link = e.target.closest('.cek');
      if (link) {
        link.classList.add('sent');
        link.querySelector('[data-cek-label]').textContent = 'Membuka WhatsApp…';
        setTimeout(() => {
          link.classList.remove('sent');
          link.querySelector('[data-cek-label]').textContent = 'Tanya via WhatsApp';
        }, 2600);
      }
    });
    grid.addEventListener('keydown', e => {
      const btn = e.target.closest('.seg button');
      if (!btn || !['ArrowRight', 'ArrowLeft'].includes(e.key)) return;
      e.preventDefault();
      const btns = [...btn.closest('.seg').querySelectorAll('button')];
      const next = btns[(btns.indexOf(btn) + (e.key === 'ArrowRight' ? 1 : btns.length - 1)) % btns.length];
      pickSeg(next);
      next.focus();
    });
  }

  function render() {
    const q = (search.value || '').trim().toLowerCase();
    const list = products.filter(p =>
      (filter === 'semua' || p.kategori === filter) &&
      (!q || (p.nama + ' ' + p.deskripsi).toLowerCase().includes(q)));
    grid.innerHTML = list.length
      ? list.map(card).join('')
      : '<div class="empty"><p>Produk tidak ditemukan' +
        (q ? ' untuk &ldquo;' + esc(search.value.trim()) + '&rdquo;' : '') +
        '. Coba kata kunci lain.</p>' +
        '<button type="button" class="empty-reset" data-reset-filter>Reset filter</button></div>';
    count.innerHTML = 'Menampilkan <b>' + list.length + '</b> dari ' + products.length + ' produk';
  }

  function setFilter(f) {
    filter = f;
    tabs.forEach(t => t.classList.toggle('active-tab', t.getAttribute('data-filter') === f));
    // Ubin kategori ikut sinkron dengan pill filter (satu sistem).
    const tilesBoxEl = document.querySelector('[data-tiles]');
    if (tilesBoxEl) {
      let any = false;
      tilesBoxEl.querySelectorAll('.tile').forEach(t => {
        const on = t.getAttribute('data-tile') === f;
        t.classList.toggle('is-active', on);
        if (on) any = true;
      });
      tilesBoxEl.classList.toggle('has-active', any);
    }
    grid.classList.remove('no-stagger'); // stagger replay sesudah filter
    render();
  }
  window.__sbSetFilter = setFilter;
  tabs.forEach(tab => tab.addEventListener('click', () =>
    setFilter(tab.getAttribute('data-filter'))));
  const searchClear = document.getElementById('product-search-clear');
  search.addEventListener('input', () => {
    grid.classList.add('no-stagger'); // mengetik: tanpa replay stagger
    if (searchClear) searchClear.hidden = !search.value;
    // Mencari = menembus semua kategori: filter aktif direset agar
    // produk yang ada tidak tampak tidak dijual.
    if (search.value.trim() && filter !== 'semua') setFilter('semua');
    else render();
  });
  if (searchClear) searchClear.addEventListener('click', () => {
    search.value = '';
    searchClear.hidden = true;
    render();
    search.focus();
  });
  if (grid) grid.addEventListener('click', e => {
    if (!e.target.closest('[data-reset-filter]')) return;
    search.value = '';
    if (searchClear) searchClear.hidden = true;
    setFilter('semua');
  });

  // 2.5.0 ubin kategori stagger saat pertama terlihat
  const tilesEl = document.querySelector('[data-tiles]');
  if (tilesEl && 'IntersectionObserver' in window && !reduceMotion) {
    const tio2 = new IntersectionObserver(entries => {
      if (entries.some(e => e.isIntersecting)) { tilesEl.classList.add('in'); tio2.disconnect(); }
    }, { threshold: 0.12 });
    tio2.observe(tilesEl);
  } else if (tilesEl) tilesEl.classList.add('in');

  // 2.5.0 CTA magnetik halus (pointer halus saja, maks 6px)
  if (!reduceMotion && window.matchMedia('(pointer: fine)').matches) {
    document.querySelectorAll('.hero-cta .btn, .topbar .btn-wa, .cta .btn, .dl-btn').forEach(el => {
      el.addEventListener('pointermove', e => {
        const r = el.getBoundingClientRect();
        const dx = (e.clientX - r.left - r.width / 2) / r.width;
        const dy = (e.clientY - r.top - r.height / 2) / r.height;
        el.style.transform = 'translate(' + (dx * 10).toFixed(1) + 'px,' + (dy * 7).toFixed(1) + 'px)';
      });
      el.addEventListener('pointerleave', () => { el.style.transform = ''; });
    });
  }

  fetch(cfg.produkUrl || 'produk.json')
    .then(r => r.json())
    .then(data => {
      data.forEach(p => {
        if (cfg.themeUrl && typeof p.gambarUrl === 'string') {
          if (p.gambarUrl.startsWith('/img/')) p.gambarUrl = cfg.themeUrl + p.gambarUrl;
          else if (p.gambarUrl.startsWith('img/')) p.gambarUrl = cfg.themeUrl + '/' + p.gambarUrl;
        }
      });
      products = data;
      render();
    })
    .catch(err => {
      console.error('Gagal memuat data produk:', err);
      grid.innerHTML = '<div class="empty">Katalog gagal dimuat. Hubungi kami via WhatsApp.</div>';
    });

  // Animasi muncul saat scroll (halus, tanpa library)
  const io = new IntersectionObserver(entries => {
    entries.forEach(e => {
      if (e.isIntersecting) { e.target.classList.add('is-visible'); io.unobserve(e.target); }
    });
  }, { threshold: 0.12 });
  document.querySelectorAll('.reveal').forEach(el => io.observe(el));

  // Grid katalog: stagger kartu mulai saat grid pertama terlihat
  if (grid && !('IntersectionObserver' in window)) grid.classList.add('in');
  else if (grid) {
    const gio = new IntersectionObserver(entries => {
      entries.forEach(e => {
        if (e.isIntersecting) { grid.classList.add('in'); gio.disconnect(); }
      });
    }, { threshold: 0.04 });
    gio.observe(grid);
  }

  // Judul hero muncul per huruf (sekali saat muat)
  const h1 = document.querySelector('.hero h1');
  if (h1 && !reduceMotion) {
    h1.setAttribute('aria-label', h1.textContent.trim().replace(/\s+/g, ' '));
    let idx = 0;
    const split = node => {
      [...node.childNodes].forEach(child => {
        if (child.nodeType === Node.TEXT_NODE) {
          const frag = document.createDocumentFragment();
          [...child.textContent].forEach(ch => {
            if (ch === ' ') { frag.appendChild(document.createTextNode(' ')); return; }
            const s = document.createElement('span');
            s.className = 'ch';
            s.style.setProperty('--i', idx++);
            s.setAttribute('aria-hidden', 'true');
            s.textContent = ch;
            frag.appendChild(s);
          });
          node.replaceChild(frag, child);
        } else if (child.nodeType === Node.ELEMENT_NODE && !child.classList.contains('dot')) {
          split(child);
        } else if (child.classList && child.classList.contains('dot')) {
          child.style.setProperty('--i', idx);
        }
      });
    };
    split(h1);
  }

  // Parallax halus foto hero (rAF; mati di reduced-motion & layar kecil)
  const heroImg = document.querySelector('.hero-img');
  const hero = document.querySelector('.hero');
  let hasGsap = false; // GSAP dimuat malas (lazy) di 2.3.0
  let animOk = false;
  if (heroImg && hero && !reduceMotion && window.innerWidth >= 768 && !hasGsap) {
    let ticking = false;
    const update = () => {
      ticking = false;
      const y = Math.min(window.scrollY, hero.offsetHeight);
      const sc = 1.09 - Math.min(1, y / hero.offsetHeight) * 0.07;
      heroImg.style.transform = 'translateY(' + (y * 0.16).toFixed(1) + 'px) scale(' + sc.toFixed(3) + ')';
    };
    window.addEventListener('scroll', () => {
      if (!ticking) { ticking = true; requestAnimationFrame(update); }
    }, { passive: true });
    update();
  }

  /* ===================================================================
     Animorio 2.1.0 — enam animasi (lisensi gratis situs klien).
     GSAP+ScrollTrigger+Lenis dari CDN; tanpa GSAP / reduced-motion
     semua konten tetap tampil dan berfungsi (fallback vanilla).
     =================================================================== */
  let gsap = null;
  function initAnim() {
    if (animOk || reduceMotion || typeof window.gsap === 'undefined' ||
        typeof window.ScrollTrigger === 'undefined') return;
    gsap = window.gsap;
    hasGsap = true;
    animOk = true;
    document.documentElement.classList.add('sb-anim');
    gsap.registerPlugin(window.ScrollTrigger);

    // Lenis hanya desktop pointer halus; sentuh/HP scroll native
    // (smooth-scroll di HP terasa berat & melawan momentum asli).
    if (typeof window.Lenis !== 'undefined' &&
        window.matchMedia('(pointer: fine)').matches && window.innerWidth >= 1024) {
      const lenis = new window.Lenis({ duration: 1.1, smoothWheel: true });
      lenis.on('scroll', window.ScrollTrigger.update);
      gsap.ticker.add(t => lenis.raf(t * 1000));
      gsap.ticker.lagSmoothing(0);
      document.querySelectorAll('a[href^="#"]').forEach(a =>
        a.addEventListener('click', e => {
          const el = document.querySelector(a.getAttribute('href'));
          if (el) { e.preventDefault(); lenis.scrollTo(el, { offset: -70 }); }
        }));
      window.__sbLenis = lenis;
    }

    // 1. Title behind the ridge: judul naik dari balik siluet,
    //    siluet & latar parallax beda kecepatan, kabut menebal.
    const ridge = document.querySelector('.hero-ridge');
    const title = document.querySelector('.hero-title');
    const haze = document.querySelector('.hero-haze');
    if (hero && ridge && title) {
      gsap.timeline({
        scrollTrigger: { trigger: hero, start: 'top top', end: 'bottom top', scrub: 0.6 }
      })
        .to(title, { y: -90, ease: 'power2.out' }, 0)
        .to(ridge, { yPercent: 26, ease: 'none' }, 0)
        .to(heroImg, { yPercent: 10, scale: 1.02, ease: 'none' }, 0)
        .to(haze, { opacity: 0.85, ease: 'none' }, 0);
    }

    // 3. Scroll highlighter: kata demi kata + sorot merah menyapu.
    const manifesto = document.querySelector('[data-manifesto]');
    if (manifesto) {
      const splitWords = node => {
        [...node.childNodes].forEach(child => {
          if (child.nodeType === Node.TEXT_NODE) {
            const frag = document.createDocumentFragment();
            child.textContent.split(/(\s+)/).forEach(part => {
              if (!part) return;
              if (/^\s+$/.test(part)) { frag.appendChild(document.createTextNode(' ')); return; }
              const w = document.createElement('span');
              w.className = 'w';
              w.textContent = part;
              frag.appendChild(w);
            });
            node.replaceChild(frag, child);
          } else if (child.nodeType === Node.ELEMENT_NODE) splitWords(child);
        });
      };
      splitWords(manifesto);
      const words = manifesto.querySelectorAll('.w');
      const frasa = manifesto.querySelectorAll('[data-frase]');
      const tl = gsap.timeline({
        scrollTrigger: {
          trigger: manifesto, start: 'top 82%', end: 'bottom 38%', scrub: 0.5
        }
      });
      tl.to(words, { opacity: 1, stagger: 0.06, ease: 'none', duration: 1 }, 0);
      frasa.forEach((f, i) => {
        const first = [...words].indexOf(f.querySelector('.w'));
        const at = words.length ? (first / words.length) : i * 0.3;
        tl.to(f, { backgroundSize: '100% 16%', ease: 'none', duration: 0.22 }, at);
      });
    }
    initBuildingScroll();
    if (window.__sbKtAnim) window.__sbKtAnim();
  }

  // 2. Duotone tiles: aktif via hover (mouse), tap/fokus (sentuh),
  //    tur otomatis saat terlihat & tak disentuh; klik = filter.
  const tilesBox = document.querySelector('[data-tiles]');
  if (tilesBox) {
    const tiles = [...tilesBox.querySelectorAll('.tile')];
    let tour = null, tourIdx = 0, touched = false;
    const activate = tile => {
      tiles.forEach(t => t.classList.toggle('is-active', t === tile));
      tilesBox.classList.toggle('has-active', !!tile);
    };
    const stopTour = () => { if (tour) { clearInterval(tour); tour = null; } };
    tiles.forEach(tile => {
      tile.addEventListener('pointerenter', e => {
        if (e.pointerType === 'mouse') { touched = true; stopTour(); activate(tile); }
      });
      tile.addEventListener('focus', () => { touched = true; stopTour(); activate(tile); });
      tile.addEventListener('click', () => {
        touched = true; stopTour(); activate(tile);
        setFilter(tile.getAttribute('data-tile'));
        const target = document.getElementById('product-grid');
        if (window.__sbLenis) window.__sbLenis.scrollTo(target, { offset: -160 });
        else target.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' });
      });
    });
    tilesBox.addEventListener('pointerleave', () => { if (!touched) return; activate(null); });
    if (!reduceMotion && 'IntersectionObserver' in window) {
      const tio = new IntersectionObserver(entries => {
        entries.forEach(e => {
          if (e.isIntersecting && !touched && !tour) {
            activate(tiles[tourIdx % tiles.length]);
            tour = setInterval(() => {
              if (touched) { stopTour(); return; }
              tourIdx++;
              activate(tiles[tourIdx % tiles.length]);
            }, 1800);
          } else if (!e.isIntersecting) stopTour();
        });
      }, { threshold: 0.25 });
      tio.observe(tilesBox);
    }
  }

  // 5. Key takeaways: akordeon pegas, poin berurutan, centang digambar.
  const kt = document.querySelector('[data-kt]');
  if (kt) {
    const btn = kt.querySelector('[data-kt-btn]');
    const fold = kt.querySelector('[data-kt-fold]');
    const points = kt.querySelectorAll('.kt-points li');
    const ticks = kt.querySelectorAll('.kt-points svg path');
    let open = true;
    const setOpen = (next, animate) => {
      open = next;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      fold.inert = !open;
      if (!animate || reduceMotion || !hasGsap) {
        fold.style.height = open ? 'auto' : '0px';
        fold.style.visibility = open ? '' : 'hidden';
        ticks.forEach(t => { t.style.strokeDashoffset = open ? '0' : '1'; });
        return;
      }
      fold.style.visibility = '';
      const target = open ? fold.scrollHeight : 0;
      gsap.to(fold, {
        height: target, duration: 0.55, ease: 'back.out(1.4)',
        onComplete: () => {
          if (open) fold.style.height = 'auto';
          else fold.style.visibility = 'hidden';
        }
      });
      if (open) {
        gsap.fromTo(points, { x: -18, opacity: 0 },
          { x: 0, opacity: 1, duration: 0.45, stagger: 0.12, ease: 'power3.out', delay: 0.08 });
        gsap.fromTo(ticks, { strokeDashoffset: 1 },
          { strokeDashoffset: 0, duration: 0.5, stagger: 0.12, ease: 'power2.out', delay: 0.2 });
      }
    };
    // Mulai tertutup hanya bila animasi jalan (konten sama sudah ada
    // di manifesto); tanpa JS/reduced-motion tetap terbuka.
    window.__sbKtAnim = () => {}; // 2.4.0: 3 kartu keunggulan langsung terbaca, tidak ditutup otomatis
    btn.addEventListener('click', () => { kt.dataset.touched = '1'; }, { once: true });
    btn.addEventListener('click', () => setOpen(!open, true));
  }

  // 6. Tombol progres katalog: isi menyapu + persen + centang,
  //    lalu gulir ke katalog (tidak ada berkas yang diunduh).
  document.querySelectorAll('[data-dl]').forEach(dlBtn => {
    const fill = dlBtn.querySelector('.dl-fill');
    const label = dlBtn.querySelector('[data-dl-label]');
    const meta = dlBtn.querySelector('[data-dl-meta]');
    const status = dlBtn.parentNode.querySelector('[data-dl-status]');
    const lines = dlBtn.querySelectorAll('.dl-line');
    const tick = dlBtn.querySelector('.dl-tick');
    const tickPath = tick.querySelector('path');
    let busy = false;
    dlBtn.addEventListener('click', () => {
      if (busy) return;
      busy = true;
      dlBtn.classList.add('busy');
      dlBtn.setAttribute('aria-busy', 'true');
      label.textContent = 'Menyiapkan Katalog…';
      if (status) status.textContent = 'Menyiapkan katalog produk';
      const go = () => {
        const el = document.querySelector(dlBtn.getAttribute('data-dl-target'));
        if (!el) return;
        if (window.__sbLenis) window.__sbLenis.scrollTo(el, { offset: -70 });
        else el.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth' });
      };
      const done = () => {
        dlBtn.classList.remove('busy');
        dlBtn.classList.add('done');
        dlBtn.removeAttribute('aria-busy');
        label.textContent = 'Katalog Siap';
        meta.textContent = '24 produk';
        if (status) status.textContent = 'Katalog siap, menggulir ke bagian produk';
        go();
        setTimeout(() => {
          dlBtn.classList.remove('done');
          label.textContent = 'Buka Katalog Produk';
          if (hasGsap && !reduceMotion) {
            gsap.to(fill, { scaleX: 0, duration: 0.4, ease: 'power2.inOut' });
            gsap.to(tick, { opacity: 0, duration: 0.3 });
            gsap.to(lines, { strokeDashoffset: 0, duration: 0.4, stagger: 0.08 });
          } else {
            fill.style.transform = 'scaleX(0)';
            tick.style.opacity = '0';
            lines.forEach(l => { l.style.strokeDashoffset = '0'; });
          }
          busy = false;
        }, 2400);
      };
      if (reduceMotion || !hasGsap) {
        fill.style.transform = 'scaleX(1)';
        tick.style.opacity = '1';
        tickPath.style.strokeDashoffset = '0';
        done();
        return;
      }
      const prog = { p: 0 };
      gsap.timeline({ onComplete: done })
        .to(lines, { strokeDashoffset: 1, duration: 0.25, stagger: 0.06 }, 0)
        .to(prog, {
          p: 1, duration: 1.5, ease: 'power1.inOut',
          onUpdate: () => {
            fill.style.transform = 'scaleX(' + prog.p.toFixed(3) + ')';
            meta.textContent = Math.round(prog.p * 100) + '%';
            lines.forEach((l, i) => {
              const local = Math.min(1, Math.max(0, prog.p * 3 - i));
              l.style.strokeDashoffset = String(1 - local);
            });
          }
        }, 0.1)
        .to(tick, { opacity: 1, duration: 0.15 }, '-=0.1')
        .fromTo(tickPath, { strokeDashoffset: 1 },
          { strokeDashoffset: 0, duration: 0.4, ease: 'power2.out' }, '<');
    });
  });

  // Bangunan dari katalog: komponen + label ter-highlight berurutan
  // saat scroll; klik/Enter komponen atau label = filter katalog.
  const bldParts = [...document.querySelectorAll('.bld-part')];
  const bldBtns = [...document.querySelectorAll('.bld-list button')];
  if (bldParts.length) {
    const goCat = cat => {
      if (window.__sbSetFilter) window.__sbSetFilter(cat);
      const el = document.getElementById('products');
      if (window.__sbLenis) window.__sbLenis.scrollTo(el, { offset: -60 });
      else if (el) el.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth' });
    };
    const bldOrder = ['penulangan', 'pipa', 'profil', 'plat', 'atap', 'aksesoris']; // sama dengan urutan katalog
    let bldAktif = null;
    const markOn = cat => {
      bldAktif = cat;
      if (window.__sbBld3D) window.__sbBld3D.setActive(cat);
      const aktif = bldOrder.indexOf(cat);
      const tandai = el => {
        const i = bldOrder.indexOf(el.getAttribute('data-cat'));
        el.classList.toggle('on', i === aktif);
        el.classList.toggle('done', aktif > -1 && i > -1 && i < aktif);
      };
      bldParts.forEach(tandai);
      bldBtns.forEach(tandai);
    };
    window.__sbBld = { goCat, markOn, getActive: () => bldAktif };
    bldParts.forEach(part => {
      const cat = part.getAttribute('data-cat');
      part.addEventListener('click', () => goCat(cat));
      part.addEventListener('keydown', e => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); goCat(cat); }
      });
      part.addEventListener('pointerenter', () => markOn(cat));
    });
    bldBtns.forEach(b => {
      b.addEventListener('click', () => goCat(b.getAttribute('data-cat')));
      b.addEventListener('pointerenter', () => markOn(b.getAttribute('data-cat')));
      b.addEventListener('focus', () => markOn(b.getAttribute('data-cat')));
    });
    window.__sbBldMark = markOn;
    window.__sbBldOrder = bldOrder;
  }
  function initBuildingScroll() {
    if (!animOk || !window.__sbBldMark) return;
    const markOn = window.__sbBldMark;
    const bldOrder = window.__sbBldOrder;
    {
      markOn(bldOrder[0]);
      window.ScrollTrigger.create({
        trigger: '.building', start: 'top 65%', end: 'bottom 55%',
        onUpdate: self => {
          const idx = Math.min(bldOrder.length - 1,
            Math.floor(self.progress * bldOrder.length));
          markOn(bldOrder[idx]);
        }
      });
    }
  }

  /* ===================================================================
     2.3.0 — muat malas pustaka berat + ulasan + peta klik-muat.
     Awal halaman hanya script.js ini; GSAP/ScrollTrigger (±46 KB
     gzip) dimuat saat bagian animasi mendekat / browser idle,
     Lenis (±5 KB) hanya desktop, Three.js (±167 KB gzip) +
     building3d.js hanya saat bagian 3D mendekat. Sebelumnya
     semuanya (±219 KB gzip) dimuat di awal.
     =================================================================== */
  const loadScript = src => new Promise((resolve, reject) => {
    const el = document.createElement('script');
    el.src = src; el.async = true;
    el.onload = resolve; el.onerror = reject;
    document.head.appendChild(el);
  });
  let animPromise = null;
  const loadAnim = () => {
    if (reduceMotion) return Promise.resolve();
    if (!animPromise) {
      const wantLenis = window.matchMedia('(pointer: fine)').matches &&
        window.innerWidth >= 1024 && cfg.lenisUrl;
      animPromise = loadScript(cfg.gsapUrl)
        .then(() => Promise.all([
          loadScript(cfg.scrollTriggerUrl),
          wantLenis ? loadScript(cfg.lenisUrl).catch(() => {}) : Promise.resolve()
        ]))
        .then(initAnim)
        .catch(() => {}); // CDN gagal: fallback vanilla tetap jalan
    }
    return animPromise;
  };
  let threePromise = null;
  const load3D = () => {
    if (reduceMotion) return;
    if (!threePromise) {
      threePromise = loadAnim()
        .then(() => loadScript(cfg.threeUrl))
        .then(() => loadScript(cfg.building3dUrl))
        .catch(() => {}); // gagal: SVG fallback tetap tampil
    }
  };
  if (!reduceMotion && 'IntersectionObserver' in window) {
    const near = (sel, rootMargin, fn) => {
      const el = document.querySelector(sel);
      if (!el) return;
      const ob = new IntersectionObserver(entries => {
        if (entries.some(e => e.isIntersecting)) { ob.disconnect(); fn(); }
      }, { rootMargin });
      ob.observe(el);
    };
    near('#features', '600px 0px', loadAnim);
    near('#building', '700px 0px', load3D);
    // Jaring pengaman: sesudah halaman tenang, muat animasi saat idle
    // agar hero scrub siap sebelum pengguna scroll jauh.
    window.addEventListener('load', () => {
      if ('requestIdleCallback' in window) requestIdleCallback(loadAnim, { timeout: 3500 });
      else setTimeout(loadAnim, 2500);
    }, { once: true });
  }

  // Peta: iframe Google Maps hanya dimuat sesudah klik.
  document.querySelectorAll('[data-map-btn]').forEach(btn => {
    btn.addEventListener('click', () => {
      const wrap = document.createElement('div');
      wrap.className = 'map-loading';
      wrap.setAttribute('role', 'status');
      wrap.innerHTML = '<span class="map-spinner" aria-hidden="true"></span>Memuat peta&hellip;';
      btn.replaceWith(wrap);
      const fr = document.createElement('iframe');
      fr.title = 'Peta Sagara Baja';
      fr.src = btn.getAttribute('data-map-src');
      fr.loading = 'lazy';
      fr.referrerPolicy = 'no-referrer-when-downgrade';
      fr.allowFullscreen = true;
      fr.style.display = 'none';
      wrap.after(fr);
      fr.addEventListener('load', () => { wrap.remove(); fr.style.display = ''; }, { once: true });
    }, { once: true });
  });

  // Form ulasan: kirim AJAX ke komentar WordPress (menunggu moderasi).
  const reviewForm = document.getElementById('review-form');
  if (reviewForm && cfg.ajaxUrl) {
    reviewForm.addEventListener('submit', e => {
      e.preventDefault();
      const btn = reviewForm.querySelector('.review-submit');
      const status = reviewForm.querySelector('.review-status');
      const data = new FormData(reviewForm);
      data.set('action', 'sb_kirim_ulasan');
      btn.disabled = true;
      status.className = 'review-status';
      status.textContent = 'Mengirim ulasan…';
      fetch(cfg.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
        .then(r => r.json().then(j => ({ ok: r.ok && j.ok, pesan: j.pesan })))
        .then(res => {
          status.className = 'review-status ' + (res.ok ? 'ok' : 'err');
          status.textContent = res.pesan || (res.ok ? 'Terima kasih!' : 'Gagal mengirim. Coba lagi.');
          if (res.ok) reviewForm.reset();
        })
        .catch(() => {
          status.className = 'review-status err';
          status.textContent = 'Gagal mengirim. Periksa koneksi lalu coba lagi.';
        })
        .finally(() => { btn.disabled = false; });
    });
  }
});

/* 2.10.9 Navbar advance: indikator meluncur + magnetik + aktif scrollspy */
(function(){
  var nav=document.querySelector('.topnav'); if(!nav) return;
  var links=[].slice.call(nav.querySelectorAll('a'));
  var ind=document.createElement('span'); ind.className='nav-indicator'; nav.appendChild(ind);
  function move(el){ if(!el) return; ind.style.left=el.offsetLeft+'px'; ind.style.width=el.offsetWidth+'px'; ind.style.opacity='1'; }
  links.forEach(function(a){ a.addEventListener('mouseenter',function(){move(a);}); });
  nav.addEventListener('mouseleave',function(){ move(nav.querySelector('a.is-active')); });
  var secs=links.map(function(a){return document.querySelector(a.getAttribute('href'));});
  function spy(){ var y=window.scrollY+innerHeight*.4, cur=links[0];
    secs.forEach(function(s,i){ if(s&&s.offsetTop<=y) cur=links[i]; });
    links.forEach(function(a){a.classList.toggle('is-active',a===cur);});
    if(!nav.matches(':hover')) move(cur); }
  addEventListener('scroll',spy,{passive:true}); addEventListener('resize',spy); spy();
  if(matchMedia('(hover:hover) and (prefers-reduced-motion:no-preference)').matches){
    document.querySelectorAll('.topnav a,.topbar .btn-wa').forEach(function(el){
      el.addEventListener('mousemove',function(e){ var r=el.getBoundingClientRect();
        el.style.transform='translate('+((e.clientX-r.left-r.width/2)*.18)+'px,'+((e.clientY-r.top-r.height/2)*.28)+'px)'; });
      el.addEventListener('mouseleave',function(){ el.style.transform=''; });
    });
  }
})();

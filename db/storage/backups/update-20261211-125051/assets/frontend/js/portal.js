(function () {
    'use strict';

    /* ============================================================
     * DEFAULT FALLBACK (saat dibuka langsung via index.html offline)
     * ============================================================ */
    const DEFAULT_PAY_CONFIG = {
        qris:     { label: 'QRIS Otomatis', icon: '📱', auto: true,  sub: 'Scan → lunas → voucher keluar sendiri' },
        transfer: { label: 'Transfer Bank', icon: '🏦', auto: false, sub: 'Manual, konfirmasi admin' },
        dana:     { label: 'DANA',          icon: '💳', auto: false, sub: 'Manual, konfirmasi admin' },
        gopay:    { label: 'GoPay',         icon: '💚', auto: false, sub: 'Manual, konfirmasi admin' },
        bri:      { label: 'BRI',           icon: '🏧', auto: false, sub: 'Manual, konfirmasi admin' }
    };

    const DEFAULT_PAY_TARGETS = {
        dana:     '0813-2896-9125 (a.n. SURATNA)',
        gopay:    '0813-2896-9125 (a.n. SURATNA)',
        bri:      '7061 01019771530 (a.n. SURATNA)',
        transfer: 'BRI 7061 01019771530 (a.n. SURATNA)'
    };

    const DEFAULT_PAKET = {
        hotspot: [
            { id: 1, type: 'hotspot', name: '1 Hari',  validity: '24 Jam',  amount: 2000,  icon: '⏱️' },
            { id: 2, type: 'hotspot', name: '6 Hari',  validity: '6 Hari',  amount: 7000,  icon: '📶', badge: 'Populer' },
            { id: 3, type: 'hotspot', name: '13 Hari', validity: '13 Hari', amount: 13000, icon: '🔥', badge: 'Hemat' },
            { id: 4, type: 'hotspot', name: '30 Hari', validity: '30 Hari', amount: 30000, icon: '👑', badge: 'Terbaik' }
        ],
        bulanan: [
            { id: 101, type: 'member', name: 'Hemat',   validity: '30 Hari', amount: 75000,  icon: '⏱️', badge: 'Hemat' },
            { id: 102, type: 'member', name: 'Silver',  validity: '30 Hari', amount: 100000, icon: '⚡' },
            { id: 103, type: 'member', name: 'Gold',    validity: '30 Hari', amount: 150000, icon: '🚀', badge: 'Populer' },
            { id: 104, type: 'member', name: 'Diamond', validity: '30 Hari', amount: 200000, icon: '💎', badge: 'Premium' }
        ]
    };

    /* ============================================================
     * STATE KONFIGURASI DINAMIS
     * ============================================================ */
    let CFG           = window.APP_CONFIG || {};
    let API_URL       = CFG.api_url || 'Tagihan/index.php';
    let QRIS_ON       = CFG.qris !== undefined ? !!CFG.qris : true;
    let POLL_MS       = CFG.poll_ms || 3000;
    let DUE_DAY       = CFG.due_day || 5;
    let ROUTER_NAME   = CFG.router_name || 'KWHotspot';
    let HOTSPOT_LOGIN = CFG.hotspot_login || (CFG.mt_dns ? ('http://' + String(CFG.mt_dns).replace(/^https?:\/\//i, '').replace(/\/+$/, '') + '/login') : 'http://hotspot.local/login');
    let PAY_TARGETS   = CFG.pay_targets || DEFAULT_PAY_TARGETS;
    let PAY_CONFIG    = CFG.pay_config  || DEFAULT_PAY_CONFIG;
    let ENTRY_ORDER   = CFG.entry_order || new URLSearchParams(location.search).get('order') || '';
    let PAKET         = { hotspot: [], bulanan: [] };

    const JENIS_TO_TYPE = { hotspot: 'hotspot', bulanan: 'member' };

    const BADGE_CLASS = {
        'Populer': 'p-populer',
        'Premium': 'p-premium',
        'Terbaik': 'p-terbaik',
        'Hemat':   'p-hemat'
    };

    const TAB_META = {
        dashboard: {
            title: 'Dashboard Layanan',
            sub:   'Internet untuk kebaikan · Kelola voucher & tagihan Wi-Fi Anda'
        },
        beli: {
            title: 'Beli Paket Internet',
            sub:   'Pilih paket Voucher Hotspot atau Member Bulanan dengan QRIS otomatis'
        },
        tagihan: {
            title: 'Cek Tagihan & Voucher',
            sub:   'Periksa rincian tagihan member, top up voucher, atau status kode hotspot'
        },
        topup: {
            title: 'Portal Mitra & Seller',
            sub:   'Kerjasama penjualan voucher Wi-Fi dan pemasangan jaringan KWHotspot'
        }
    };

    let popupTimer, pollTimer, cdTimer;
    let currentData = null;
    let currentBuy  = null;
    let jenisAktif  = 'hotspot';

    /* ============================================================
     * ELEMEN & MODAL
     * ============================================================ */
    const $ = (id) => document.getElementById(id);

    const orderFormModal = $('order-form-modal');
    const invoiceModal   = $('invoice-modal');
    const payModal       = $('pay-modal');
    const resultModal    = $('result-modal');
    const tokenModal     = $('token-modal');
    const voucherModal   = $('voucher-modal');
    const MODALS         = [orderFormModal, invoiceModal, payModal, resultModal, tokenModal, voucherModal].filter(Boolean);

    const openModal = (m) => {
        if (!m) return;
        m.classList.add('show');
        document.body.style.overflow = 'hidden';
    };

    const closeModal = (m) => {
        if (!m) return;
        m.classList.remove('show');
        if (!document.querySelector('.modal-overlay.show')) {
            document.body.style.overflow = '';
        }
    };

    const closeAllModals = () => {
        MODALS.forEach(closeModal);
        stopPolling();
    };

    /* ============================================================
     * HELPER UMUM
     * ============================================================ */
    function toRupiah(value) {
        if (typeof value === 'number') return Number.isFinite(value) ? Math.round(value) : 0;
        const digits = String(value ?? '').replace(/\D+/g, '');
        return digits ? Number(digits) : 0;
    }

    function formatRupiah(value) {
        const num = toRupiah(value);
        return num > 0 ? 'Rp ' + num.toLocaleString('id-ID') : '-';
    }

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }

    function setText(id, value) {
        const el = $(id);
        if (el) el.textContent = (value === null || value === undefined || value === '') ? '-' : String(value);
    }

    function show(el, visible) {
        if (el) el.hidden = !visible;
    }

    function showPopup(message, type = 'error') {
        const popup = $('popup');
        if (!popup) return;
        clearTimeout(popupTimer);
        popup.textContent = message;
        popup.className = `popup ${type} show`;
        popupTimer = setTimeout(() => popup.classList.remove('show'), 4000);
    }

    async function postJson(url, body) {
        const res = await fetch(url, {
            method: 'POST',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(body || {})
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data.message || 'Permintaan gagal.');
        return data;
    }

    async function getJson(url) {
        const res = await fetch(url, { cache: 'no-store', headers: { 'Accept': 'application/json' } });
        return res.json();
    }

    /* ============================================================
     * NORMALISASI PAKET & KONFIGURASI
     * ============================================================ */
    function paketIcon(p, jenis) {
        if (p.icon) return p.icon;
        const n = p.name.toLowerCase();
        if (/harian|1 ?hari|24 ?jam|day/i.test(n)) return '⏱️';
        if (/mingguan|6 ?hari|week/i.test(n)) return '📶';
        if (/hemat|13 ?hari/i.test(n)) return '🔥';
        if (/30 ?hari/i.test(n)) return '👑';
        if (p.amount >= 200000) return '💎';
        if (p.amount >= 150000) return '🚀';
        if (p.amount >= 100000) return '⚡';
        if (p.amount >= 75000)  return '⏱️';
        return jenis === 'hotspot' ? '🎫' : '📅';
    }

    function paketBadge(p, index, total, jenis) {
        if (p.badge) return p.badge;
        if (total >= 3 && index === 1) return 'Populer';
        if (p.amount >= 200000) return 'Premium';
        if (jenis === 'hotspot' && total >= 3 && index === total - 1) return 'Terbaik';
        return '';
    }

    function normPaket(row) {
        if (!row) return null;
        const id     = row.id ?? row.profile_id ?? null;
        const amount = toRupiah(row.amount ?? row.harga ?? row.price);
        const name   = String(row.name ?? row.nama ?? row.profile ?? '').trim();
        if (id === null || !name || amount <= 0) return null;
        return {
            id,
            type:     String(row.type ?? '').toLowerCase(),
            name,
            profile:  String(row.profile ?? ''),
            validity: String(row.validity ?? row.masa_aktif ?? '').trim(),
            amount,
            icon:     String(row.icon ?? '').trim(),
            badge:    String(row.badge ?? '').trim()
        };
    }

    function applyConfig(rawCfg, isFallback = false) {
        CFG           = rawCfg || {};
        API_URL       = CFG.api_url || 'Tagihan/index.php';
        QRIS_ON       = CFG.qris !== undefined ? !!CFG.qris : true;
        POLL_MS       = CFG.poll_ms || 3000;
        DUE_DAY       = CFG.due_day || 5;
        ROUTER_NAME   = CFG.router_name || 'KWHotspot';
        HOTSPOT_LOGIN = CFG.hotspot_login || (CFG.mt_dns ? ('http://' + String(CFG.mt_dns).replace(/^https?:\/\//i, '').replace(/\/+$/, '') + '/login') : 'http://hotspot.local/login');
        PAY_TARGETS   = CFG.pay_targets || DEFAULT_PAY_TARGETS;
        PAY_CONFIG    = CFG.pay_config  || DEFAULT_PAY_CONFIG;
        if (CFG.entry_order) ENTRY_ORDER = CFG.entry_order;

        const rawPaket = CFG.paket || {};
        const hsList   = (rawPaket.hotspot || []).map(normPaket).filter(Boolean);
        const blList   = (rawPaket.bulanan || rawPaket.member || []).map(normPaket).filter(Boolean);

        PAKET = {
            hotspot: hsList.length ? hsList : (isFallback ? DEFAULT_PAKET.hotspot : []),
            bulanan: blList.length ? blList : (isFallback ? DEFAULT_PAKET.bulanan : [])
        };

        updateDashboardStats();
        renderDashboardQuickPaket();
        renderPaket(jenisAktif);
        renderPayList();
    }

    async function bootstrapConfig() {
        // Jika Tagihan/index.php sudah menyuntikkan window.APP_CONFIG, langsung pakai.
        if (window.APP_CONFIG && window.APP_CONFIG.paket) {
            applyConfig(window.APP_CONFIG, false);
            return;
        }

        // Jika dibuka lewat index.html, coba ambil config live dari backend PHP.
        if (location.protocol === 'http:' || location.protocol === 'https:') {
            for (const url of ['Tagihan/index.php?action=config', 'shop/api.php?action=config']) {
                try {
                    const res = await fetch(url, { cache: 'no-store', headers: { 'Accept': 'application/json' } });
                    const ct  = res.headers.get('content-type') || '';
                    if (res.ok && ct.includes('application/json')) {
                        const data = await res.json();
                        if (data && data.paket) {
                            applyConfig(data, false);
                            return;
                        }
                    }
                } catch { /* lanjut ke fallback */ }
            }
        }

        // Fallback agar dashboard tetap rapi & interaktif saat dibuka secara lokal (file://)
        applyConfig({
            api_url: 'Tagihan/index.php',
            qris: true,
            due_day: 5,
            router_name: 'KWHotspot',
            pay_config: DEFAULT_PAY_CONFIG,
            pay_targets: DEFAULT_PAY_TARGETS,
            paket: DEFAULT_PAKET
        }, true);
    }

    /* ============================================================
     * DASHBOARD STATS, JAM LIVE, SIDEBAR & NAVIGASI TAB
     * ============================================================ */
    function updateDashboardStats() {
        const hs = PAKET.hotspot || [];
        const bl = PAKET.bulanan || [];

        const minHs = hs.length ? Math.min(...hs.map(p => p.amount)) : 0;
        const minBl = bl.length ? Math.min(...bl.map(p => p.amount)) : 0;

        setText('kpi-hotspot-count', `${hs.length} Paket`);
        setText('kpi-hotspot-min',   minHs > 0 ? `Mulai ${formatRupiah(minHs)}` : 'Belum tersedia');
        setText('kpi-bulanan-count', `${bl.length} Paket`);
        setText('kpi-bulanan-min',   minBl > 0 ? `Mulai ${formatRupiah(minBl)}/bln` : 'Berlangganan rumahan');
        setText('kpi-qris-status',   QRIS_ON ? 'QRIS Auto' : 'Manual');
        setText('kpi-qris-sub',      QRIS_ON ? 'Voucher terbit otomatis' : 'Konfirmasi admin');
        setText('kpi-due-day',       `Tgl ${DUE_DAY}`);
        setText('hero-due-day',      `Tgl ${DUE_DAY} / Bulan`);
        const safeRouterLabel = (!ROUTER_NAME || /\b\d{1,3}(?:\.\d{1,3}){3}\b/.test(ROUTER_NAME))
            ? 'KWHotspot · Online'
            : ROUTER_NAME;
        setText('hero-router-name',  safeRouterLabel);
        setText('hero-qris-mode',    QRIS_ON ? 'Otomatis 24 Jam' : 'Konfirmasi Manual');
        setText('nav-paket-count',   `${hs.length + bl.length}`);

        const chip = $('topbar-qris-chip');
        if (chip) {
            chip.textContent = QRIS_ON ? '⚡ QRIS Otomatis' : '🏦 Mode Manual';
            chip.className   = 'topbar-chip ' + (QRIS_ON ? 'qris-on' : 'qris-off');
        }
    }

    function renderDashboardQuickPaket() {
        const box = $('dash-quick-paket');
        if (!box) return;
        const list = (PAKET.hotspot || []).slice(0, 4);
        if (!list.length) {
            box.innerHTML = '<p class="section-desc" style="margin:0;">Belum ada paket hotspot tersedia.</p>';
            return;
        }
        box.innerHTML = list.map((p) => `
            <button type="button" class="quick-paket-item" data-quick-paket="${esc(p.id)}">
                <span class="qp-icon">${paketIcon(p, 'hotspot')}</span>
                <span class="qp-info">
                    <span class="qp-name">${esc(p.name)}</span>
                    <span class="qp-meta">${esc(p.validity || 'Voucher Hotspot')}</span>
                </span>
                <span class="qp-price">${formatRupiah(p.amount)}</span>
            </button>
        `).join('');

        box.querySelectorAll('[data-quick-paket]').forEach(btn => {
            btn.addEventListener('click', () => {
                const targetId = btn.dataset.quickPaket;
                const hsRadio = document.querySelector('input[name="jenis"][value="hotspot"]');
                if (hsRadio) hsRadio.checked = true;
                renderPaket('hotspot', targetId);
                openOrderFormModal();
            });
        });
    }

    function switchTab(tabName) {
        if (!tabName || !$('tab-' + tabName)) return;
        document.querySelectorAll('.tab').forEach(t =>
            t.classList.toggle('active', t.dataset.tab === tabName)
        );
        document.querySelectorAll('.tab-panel').forEach(p =>
            p.classList.toggle('active', p.id === 'tab-' + tabName)
        );

        const meta = TAB_META[tabName] || TAB_META.dashboard;
        setText('topbar-title', meta.title);
        setText('topbar-sub',   meta.sub);
        closeSidebar();
    }

    function openSidebar() {
        $('sidebar')?.classList.add('open');
        $('sidebar-backdrop')?.classList.add('show');
    }

    function closeSidebar() {
        $('sidebar')?.classList.remove('open');
        $('sidebar-backdrop')?.classList.remove('show');
    }

    function startLiveClock() {
        const el = $('live-clock');
        if (!el) return;
        const update = () => {
            const now = new Date();
            const hh  = String(now.getHours()).padStart(2, '0');
            const mm  = String(now.getMinutes()).padStart(2, '0');
            const dt  = now.toLocaleDateString('id-ID', { day: '2-digit', month: 'short' });
            el.textContent = `🕒 ${hh}:${mm} · ${dt}`;
        };
        update();
        setInterval(update, 15000);
    }

    /* ============================================================
     * BAGIAN A — BELI PAKET
     * ============================================================ */
    const grid           = $('paket-grid');
    const buyForm        = $('buy-form');
    const buyBtn         = $('buy-button');

    function openOrderFormModal() {
        updateBuyTotal();
        if (!getSelectedPaket()) return;

        // Isi otomatis nama & WA terakhir agar pembeli berulang lebih cepat
        const nameEl = $('buy-name');
        const waEl   = $('buy-wa');
        if (nameEl && !nameEl.value) {
            nameEl.value = localStorage.getItem('doit_buyer_name') || '';
        }
        if (waEl && !waEl.value) {
            waEl.value = localStorage.getItem('doit_buyer_wa') || '';
        }

        openModal(orderFormModal);
        setTimeout(() => {
            if (nameEl && !nameEl.value) nameEl.focus();
            else if (waEl && !waEl.value) waEl.focus();
        }, 140);
    }

    function renderPaket(jenis, preselectId = null) {
        jenisAktif = jenis;
        const list = PAKET[jenis] || [];
        if (!grid) return;

        grid.classList.toggle('cols-4', list.length === 4 || list.length === 2);

        if (!list.length) {
            grid.innerHTML = '<p class="section-desc">Belum ada paket tersedia untuk kategori ini.</p>';
            if (buyBtn) buyBtn.disabled = true;
            updateBuyTotal();
            return;
        }

        const selectedIndex = preselectId !== null
            ? Math.max(0, list.findIndex(p => String(p.id) === String(preselectId)))
            : 0;

        grid.innerHTML = list.map((p, i) => {
            const icon    = paketIcon(p, jenis);
            const badge   = paketBadge(p, i, list.length, jenis);
            const popular = badge === 'Populer' || badge === 'Terbaik';
            const checked = i === selectedIndex;
            return `
            <label class="paket-card${popular ? ' popular' : ''}${checked ? ' selected' : ''}">
                <input type="radio" name="paket" value="${esc(p.id)}" ${checked ? 'checked' : ''}>
                ${badge ? `<span class="paket-badge ${BADGE_CLASS[badge] || ''}">${esc(badge)}</span>` : ''}
                <span class="paket-icon">${icon}</span>
                <span class="paket-name">${esc(p.name)}</span>
                ${p.validity ? `<span class="paket-meta">Masa aktif: ${esc(p.validity)}</span>` : ''}
                <span class="paket-price">${formatRupiah(p.amount)}</span>
            </label>`;
        }).join('');

        grid.querySelectorAll('.paket-card').forEach(card => {
            card.addEventListener('click', (ev) => {
                const radio = card.querySelector('input[name="paket"]');
                if (radio) radio.checked = true;
                grid.querySelectorAll('.paket-card').forEach(c => c.classList.remove('selected'));
                card.classList.add('selected');
                updateBuyTotal();
                if (ev.target.tagName !== 'INPUT') {
                    openOrderFormModal();
                }
            });
        });
        updateBuyTotal();
    }

    function getSelectedPaket() {
        const checked = grid?.querySelector('input[name="paket"]:checked');
        if (!checked) return null;
        return (PAKET[jenisAktif] || []).find(p => String(p.id) === checked.value) || null;
    }

    function updateBuyTotal() {
        const item = getSelectedPaket();
        const hiddenInput = $('buy-paket-id');
        if (hiddenInput) hiddenInput.value = item ? String(item.id) : '';
        setText('buy-total', item ? formatRupiah(item.amount) : '-');
        setText('sum-label', item
            ? (jenisAktif === 'hotspot' ? 'Paket Hotspot' : 'Member Bulanan') + ' · ' + item.name
            : 'Paket dipilih');
        if (buyBtn) buyBtn.disabled = !item;
    }

    document.querySelectorAll('input[name="jenis"]').forEach(r =>
        r.addEventListener('change', () => { if (r.checked) renderPaket(r.value); })
    );

    buyForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        const item = getSelectedPaket();
        const nama = $('buy-name')?.value.trim() || '';
        const wa   = $('buy-wa')?.value.trim()   || '';

        if (!item) { showPopup('Pilih paket terlebih dahulu.', 'error'); return; }
        if (!nama || !wa) { showPopup('Lengkapi nama dan No. WA.', 'error'); return; }

        try {
            localStorage.setItem('doit_buyer_name', nama);
            localStorage.setItem('doit_buyer_wa', wa);
        } catch { /* abaikan mode privat */ }

        currentBuy = {
            nama,
            wa,
            jenis: JENIS_TO_TYPE[jenisAktif] || jenisAktif,
            paket: item.id,
            label: item.name,
            harga: item.amount
        };

        closeModal(orderFormModal);
        // Langsung ke QRIS agar nominal yang dilihat pelanggan hanya nominal unik QRIS
        startBuyQris(currentBuy);
    });

    async function startBuyQris(buy) {
        openModal(resultModal);
        setText('r-client', buy.wa);
        setText('r-total',  'Menghitung nominal unik...');
        setText('r-order',  '-');
        const statusEl = $('r-status');
        if (statusEl) {
            statusEl.textContent = 'MEMBUAT QRIS...';
            statusEl.className   = 'waiting';
        }
        if ($('retry-qr'))  $('retry-qr').style.display = 'none';
        if ($('qr-holder')) $('qr-holder').innerHTML    = '<span class="spinner"></span> Membuat QRIS…';

        try {
            const data = await postJson(`${API_URL}?action=buy`, buy);
            renderQr(data);
            startPolling(data.order_id);
        } catch (e) {
            if ($('qr-holder')) {
                $('qr-holder').innerHTML =
                    `<div style="color:#be123c;font-size:13px;padding:20px 8px;">${esc(e.message)}</div>`;
            }
            if ($('retry-qr')) {
                $('retry-qr').style.display = 'block';
                $('retry-qr').onclick = () => startBuyQris(buy);
            }
            showPopup('QRIS gagal dibuat. Pastikan server PHP & gateway aktif.', 'error');
        }
    }

    window.startQrisPayment = (payload) => startBuyQris(payload);

    /* ============================================================
     * BAGIAN B — CEK TAGIHAN / VOUCHER
     * ============================================================ */
    async function performSearch(query, triggerBtn = null) {
        const q = String(query || '').trim();
        if (!q) {
            showPopup('Masukkan No ID, No WA, atau kode voucher.', 'error');
            return;
        }

        const origText = triggerBtn ? triggerBtn.textContent : '';
        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.textContent = 'Mencari...';
        }

        try {
            const data = await getJson(`${API_URL}?action=search&q=${encodeURIComponent(q)}`);
            if (!data.found) {
                showPopup(data.message || 'Tagihan atau voucher tidak ditemukan.', 'error');
                return;
            }
            currentData = data;
            renderResult(data);
            openModal(invoiceModal);
        } catch (error) {
            console.error(error);
            showPopup('Tidak dapat terhubung ke server.', 'error');
        } finally {
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.textContent = origText;
            }
        }
    }

    $('search-form')?.addEventListener('submit', (event) => {
        event.preventDefault();
        performSearch($('search-input')?.value, $('search-button'));
    });

    $('dash-search-form')?.addEventListener('submit', (event) => {
        event.preventDefault();
        performSearch($('dash-search-input')?.value, $('dash-search-button'));
    });

    $('topbar-search-form')?.addEventListener('submit', (event) => {
        event.preventDefault();
        performSearch($('topbar-search-input')?.value);
    });

    function renderResult(data) {
        const isMember  = data.kind === 'member';
        const isVoucher = data.kind === 'voucher';

        show($('inv-member'),  isMember);
        show($('inv-voucher'), isVoucher);
        document.querySelectorAll('[data-kind-show="member"]').forEach(el => show(el, isMember));

        if (isMember)  renderMember(data);
        if (isVoucher) renderVoucher(data);
    }

    function renderMember(data) {
        setText('inv-title',   'Cek Tagihan');
        setText('inv-desc',    'Berikut rincian tagihan Wi-Fi Anda.');
        setText('client-ip',   data.id);
        setText('queue-name',  data.name);
        setText('client-wa',   data.nowa);
        setText('queue-price', data.paket_nilai ? `${data.paket} (${data.paket_nilai})` : data.paket);
        setText('queue-total', formatRupiah(data.tagihan_rp ?? data.total));
        setText('queue-data',  data.data);
        setText('due-date',    data.jatuh_tempo);

        const badge       = $('invoice-badge');
        const payButton   = $('pay-button');
        const tokenButton = $('show-token-button');
        const topupButton = $('invoice-topup-button');

        if (data.paid) {
            if (badge) { badge.textContent = 'LUNAS'; badge.className = 'invoice-badge paid'; }
            if (payButton)   payButton.style.display   = 'none';
            if (topupButton) topupButton.style.display = 'none';
            if (tokenButton) tokenButton.style.display = 'block';
        } else {
            if (badge) { badge.textContent = 'BELUM DIBAYAR'; badge.className = 'invoice-badge unpaid'; }
            if (payButton)   payButton.style.display   = 'block';
            if (topupButton) topupButton.style.display = 'block';
            if (tokenButton) tokenButton.style.display = 'none';
        }
    }

    function renderVoucher(data) {
        setText('inv-title', 'Status Voucher');
        setText('inv-desc',  'Berikut status voucher hotspot Anda.');
        setText('v-id',      data.id);
        setText('v-paket',   data.paket);
        setText('v-status',  data.status_label);
        setText('v-posisi',  data.posisi);
        setText('v-aktif',   data.aktif_at);

        const badge = $('voucher-badge');
        const aktif = data.status === 'Aktif';
        if (badge) {
            badge.textContent = aktif ? 'AKTIF' : (data.status === 'Belum terpakai' ? 'BELUM TERPAKAI' : 'STANDBY');
            badge.className   = 'invoice-badge ' + (aktif ? 'paid' : 'unpaid');
        }
    }

    /* ============================================================
     * BAGIAN C — BAYAR TAGIHAN MEMBER
     * ============================================================ */
    $('pay-button')?.addEventListener('click', () => {
        if (!currentData || currentData.kind !== 'member') {
            showPopup('Cek tagihan dulu ya.', 'error');
            return;
        }
        closeModal(invoiceModal);
        const detail = $('pay-detail');
        if (detail) {
            detail.classList.remove('show');
            detail.innerHTML = '';
        }
        setText('pay-desc', QRIS_ON
            ? 'QRIS otomatis akan melunasi tagihan & mencetak voucher seketika.'
            : 'Silakan pilih metode pembayaran tagihan Anda.');
        renderPayList();
        openModal(payModal);
    });

    $('show-token-button')?.addEventListener('click', () => {
        closeModal(invoiceModal);
        showToken(currentData?.voucher || '', true);
    });

    function renderPayList() {
        const list = $('pay-list');
        if (!list) return;
        list.innerHTML = Object.entries(PAY_CONFIG).map(([key, item]) => `
            <div class="pay-item${item.auto ? ' auto' : ''}" data-method="${esc(key)}">
                <span class="icon">${esc(item.icon)}</span>
                <span class="meta">
                    <span class="t">${esc(item.label)}${item.auto ? '<span class="pill-auto">AUTO</span>' : ''}</span>
                    <span class="s">${esc(item.sub || ('Bayar via ' + item.label))}</span>
                </span>
                <span class="arrow">›</span>
            </div>`).join('');

        list.querySelectorAll('.pay-item').forEach(item =>
            item.addEventListener('click', () => selectMethod(item.dataset.method))
        );
    }

    async function selectMethod(method) {
        if (method === 'qris' && QRIS_ON) {
            await startQris();
            return;
        }

        const detail = $('pay-detail');
        if (!detail) return;
        const total = formatRupiah(currentData?.tagihan_rp);

        const copyBtn = (num, label) =>
            `<button class="action-button secondary copy" type="button" data-copy="${esc(String(num || '').replace(/[^0-9]/g, ''))}">${label}</button>`;

        const templates = {
            qris: `
                <div>Scan QRIS berikut untuk membayar <strong>${total}</strong>:</div>
                <div style="margin-top:12px;text-align:center;">
                    <img src="img/qrdana.jpeg" alt="QRIS"
                         style="width:220px;max-width:100%;border-radius:12px;border:1px solid #cbd5e1;"
                         onerror="this.style.display='none';this.nextElementSibling.style.display='block';">
                    <div style="display:none;color:#be123c;font-size:12px;">Gambar QRIS belum tersedia. Hubungi admin.</div>
                </div>`,
            transfer: `<div>Transfer <strong>${total}</strong> ke rekening:</div>
                <div style="margin-top:10px;"><strong>${esc(PAY_TARGETS.transfer || '-')}</strong></div>
                ${copyBtn(PAY_TARGETS.transfer, 'Salin Nomor Rekening')}`,
            dana: `<div>Bayar <strong>${total}</strong> via DANA ke:</div>
                <div style="margin-top:10px;"><strong>${esc(PAY_TARGETS.dana || '-')}</strong></div>
                ${copyBtn(PAY_TARGETS.dana, 'Salin Nomor DANA')}`,
            gopay: `<div>Bayar <strong>${total}</strong> via GoPay ke:</div>
                <div style="margin-top:10px;"><strong>${esc(PAY_TARGETS.gopay || '-')}</strong></div>
                ${copyBtn(PAY_TARGETS.gopay, 'Salin Nomor GoPay')}`,
            bri: `<div>Transfer <strong>${total}</strong> ke rekening BRI:</div>
                <div style="margin-top:10px;"><strong>${esc(PAY_TARGETS.bri || '-')}</strong></div>
                ${copyBtn(PAY_TARGETS.bri, 'Salin No. Rekening BRI')}`
        };

        detail.innerHTML = (templates[method] || '') +
            `<div style="margin-top:12px;font-size:12px;color:#64748b;">
                Setelah membayar, kirim bukti transfer ke admin. Tekan <b>Cek Lunas</b> untuk memperbarui status.
             </div>
             <button class="action-button primary" id="manual-check" type="button" style="margin-top:10px;">Cek Lunas</button>`;
        detail.classList.add('show');

        detail.querySelectorAll('.copy').forEach(btn =>
            btn.addEventListener('click', async () => {
                try {
                    await navigator.clipboard.writeText(btn.dataset.copy || '');
                    showPopup('Berhasil disalin.', 'success');
                } catch {
                    showPopup('Gagal menyalin. Salin manual.', 'error');
                }
            })
        );
        $('manual-check')?.addEventListener('click', checkManualPaid);
    }

    async function checkManualPaid() {
        if (!currentData?.queue_id) { showPopup('Data tagihan hilang.', 'error'); return; }
        try {
            const d = await getJson(`${API_URL}?action=refresh&queue_id=${encodeURIComponent(currentData.queue_id)}`);
            if (d.paid) {
                currentData.paid    = true;
                currentData.voucher = d.voucher || '';
                closeModal(payModal);
                showToken(d.voucher || '', false, 'Tagihan Anda sudah LUNAS.');
            } else {
                showPopup('Belum terdeteksi lunas. Tunggu konfirmasi admin.', 'error');
            }
        } catch {
            showPopup('Gagal mengecek status.', 'error');
        }
    }

    async function startQris() {
        if (!currentData || currentData.kind !== 'member') {
            showPopup('Cek tagihan dulu ya.', 'error');
            return;
        }

        // Pastikan tidak tercampur dengan transaksi pembelian paket sebelumnya.
        currentBuy = null;

        closeModal(payModal);
        openModal(resultModal);

        setText('r-client', currentData.id);
        setText('r-total',  'Menghitung nominal unik...');
        setText('r-order',  '-');
        const statusEl = $('r-status');
        if (statusEl) {
            statusEl.textContent = 'MEMBUAT QRIS...';
            statusEl.className   = 'waiting';
        }
        if ($('retry-qr'))  $('retry-qr').style.display = 'none';
        if ($('qr-holder')) $('qr-holder').innerHTML    = '<span class="spinner"></span> Membuat QRIS…';

        try {
            const data = await postJson(`${API_URL}?action=pay`, {
                queue_id: currentData.queue_id,
                target:   currentData.target || currentData.ip || '',
                id:       currentData.id
            });
            renderQr(data);
            startPolling(data.order_id);
        } catch (e) {
            if ($('qr-holder')) {
                $('qr-holder').innerHTML =
                    `<div style="color:#be123c;font-size:13px;padding:20px 8px;">${esc(e.message)}</div>`;
            }
            if ($('retry-qr')) {
                $('retry-qr').style.display = 'block';
                $('retry-qr').onclick = startQris;
            }
            showPopup('QRIS gagal dibuat. Pilih metode lain.', 'error');
        }
    }

    /* ============================================================
     * BAGIAN D — RENDER QRIS, COUNTDOWN, POLLING
     * ============================================================ */
    function renderQr(data) {
        setText('r-order', data.order_id);
        setText('r-total', formatRupiah(data.total));
        const statusEl = $('r-status');
        if (statusEl) {
            statusEl.textContent = 'MENUNGGU PEMBAYARAN';
            statusEl.className   = 'waiting';
        }

        const holder = $('qr-holder');
        if (!holder) return;
        holder.innerHTML = '';

        if (data.qr_string && typeof QRCode !== 'undefined') {
            new QRCode(holder, {
                text: data.qr_string,
                width: 220,
                height: 220,
                correctLevel: QRCode.CorrectLevel.M
            });
        } else if (data.qr_image) {
            holder.innerHTML = `<img src="${esc(data.qr_image)}" alt="QRIS" style="width:220px;height:220px;object-fit:contain;">`;
        } else {
            holder.innerHTML = '<div style="color:#be123c;font-size:12px;">QRIS tidak tersedia dari gateway.</div>';
        }
        startCountDown(data.expired_at);
    }

    function startCountDown(iso) {
        clearInterval(cdTimer);
        const el = $('r-countdown');
        if (!el) return;
        if (!iso) { el.textContent = '± 15 menit'; return; }

        const end = new Date(iso).getTime();
        const tick = () => {
            const s = Math.floor((end - Date.now()) / 1000);
            if (s <= 0) {
                clearInterval(cdTimer);
                el.textContent = 'KEDALUWARSA';
                if ($('retry-qr')) $('retry-qr').style.display = 'block';
                return;
            }
            el.textContent = `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
        };
        tick();
        cdTimer = setInterval(tick, 1000);
    }

    function startPolling(orderId) {
        stopPolling();
        if (!orderId) return;
        pollTimer = setInterval(async () => {
            try {
                const d  = await getJson(`${API_URL}?action=status&order_id=${encodeURIComponent(orderId)}`);
                const st = $('r-status');

                if (d.paid) {
                    if (st) { st.textContent = 'LUNAS'; st.className = 'paid'; }
                    stopPolling();
                    showToken(d.voucher || '', false, currentBuy ? 'Pembelian berhasil. Ini voucher Anda:' : '');
                } else if (d.status === 'failed' || d.status === 'expired') {
                    if (st) { st.textContent = 'GAGAL / KEDALUWARSA'; st.className = 'waiting'; }
                    stopPolling();
                    if ($('retry-qr')) $('retry-qr').style.display = 'block';
                    showPopup('Transaksi berakhir. Silakan buat QRIS baru.', 'error');
                } else if (st) {
                    st.textContent = 'MENUNGGU PEMBAYARAN';
                    st.className   = 'waiting';
                }
            } catch { /* jaringan sesaat, lanjut polling */ }
        }, POLL_MS);
    }

    function stopPolling() {
        clearInterval(pollTimer); pollTimer = null;
        clearInterval(cdTimer);   cdTimer   = null;
    }

    $('check-now')?.addEventListener('click', async () => {
        const orderId = $('r-order')?.textContent.trim() || '';
        if (!orderId || orderId === '-') return;
        const btn = $('check-now');
        btn.disabled = true;
        btn.textContent = 'Mengecek...';
        try {
            const d = await getJson(`${API_URL}?action=status&order_id=${encodeURIComponent(orderId)}`);
            if (d.paid) {
                stopPolling();
                showToken(d.voucher || '', false);
            } else {
                showPopup('Belum terdeteksi. Tunggu sebentar lalu coba lagi.', 'info');
            }
        } catch {
            showPopup('Gagal mengecek.', 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = 'Saya Sudah Bayar — Cek Sekarang';
        }
    });

    /* ============================================================
     * BAGIAN E — TAMPILKAN VOUCHER
     * ============================================================ */
    function showToken(voucher, alreadyPaid = false, customDesc = '') {
        stopPolling();
        closeModal(resultModal);
        closeModal(invoiceModal);
        closeModal(payModal);

        const code = String(voucher || '').trim().toUpperCase() || '--------';
        setText('token-value', code);
        setText('token-title', alreadyPaid ? 'Tagihan Sudah Lunas' : 'Pembayaran Berhasil');
        setText('token-desc',  customDesc || (alreadyPaid
            ? 'Berikut voucher Wi-Fi Anda:'
            : 'Wi-Fi Anda sudah aktif kembali. Berikut voucher Anda:'));
        setText('token-active', code === '--------'
            ? 'Voucher belum terbit otomatis — hubungi admin.'
            : 'Gunakan kode ini sebagai username & password di halaman login hotspot.');
        openModal(tokenModal);

        if (!alreadyPaid) showPopup('Pembayaran berhasil — Wi-Fi aktif!', 'success');
    }

    $('copy-token')?.addEventListener('click', async () => {
        const v = $('token-value')?.textContent.trim() || '';
        try {
            await navigator.clipboard.writeText(`Username: ${v}\nPassword: ${v}`);
            showPopup('Voucher disalin.', 'success');
        } catch {
            showPopup('Salin manual ya.', 'error');
        }
    });

    $('goto-login')?.addEventListener('click', () => {
        window.location.href = HOTSPOT_LOGIN;
    });

    /* ============================================================
     * BAGIAN F — TOP UP VOUCHER MEMBER
     * ============================================================ */
    async function submitVoucher(inputEl, buttonEl, onSuccess) {
        if (!inputEl || !buttonEl) return;
        const voucher = inputEl.value.trim();
        if (!voucher) {
            showPopup('Masukkan kode voucher.', 'error');
            inputEl.focus();
            return;
        }

        const origLabel = buttonEl.textContent;
        buttonEl.disabled = true;
        buttonEl.textContent = 'Memproses...';
        try {
            const data = await postJson('config/vouchers.php', {
                voucher,
                queue_id: currentData?.queue_id ?? '',
                target:   currentData?.target   ?? currentData?.ip ?? '',
                id:       currentData?.id       ?? '',
                nowa:     currentData?.nowa     ?? ''
            });
            if (data.error || data.ok === false) {
                throw new Error(data.message || data.error || 'Voucher gagal digunakan.');
            }

            showPopup('Voucher berhasil digunakan!', 'success');
            inputEl.value = '';
            if (onSuccess) await onSuccess();
        } catch (error) {
            console.error(error);
            const map = {
                voucher_used:      'Voucher sudah dipakai.',
                voucher_not_found: 'Voucher tidak ditemukan.',
                queue_not_found:   'Queue klien tidak ditemukan.',
                client_not_found:  'Data klien tidak ditemukan.'
            };
            showPopup(map[error.message] || error.message || 'Voucher salah atau terjadi kesalahan.', 'error');
        } finally {
            buttonEl.disabled = false;
            buttonEl.textContent = origLabel;
        }
    }

    // Hanya pasang listener bila input #voucher benar-benar ada
    if ($('voucher') && $('voucher-form')) {
        $('voucher-form').addEventListener('submit', (e) => {
            e.preventDefault();
            submitVoucher($('voucher'), $('voucher-button'));
        });
    }

    $('invoice-topup-button')?.addEventListener('click', () => {
        closeModal(invoiceModal);
        openModal(voucherModal);
        setTimeout(() => $('voucher-modal-input')?.focus(), 100);
    });

    $('voucher-form-modal')?.addEventListener('submit', (e) => {
        e.preventDefault();
        submitVoucher($('voucher-modal-input'), $('voucher-button-modal'), async () => {
            closeModal(voucherModal);
            if (currentData?.queue_id) {
                const d = await getJson(`${API_URL}?action=refresh&queue_id=${encodeURIComponent(currentData.queue_id)}`);
                if (d.paid) showToken(d.voucher || currentData.voucher || '', true, 'Top Up berhasil. Ini voucher Anda:');
            }
        });
    });

    /* ============================================================
     * BAGIAN G — RESUME ORDER (return URL gateway)
     * ============================================================ */
    async function resumeOrder() {
        if (!ENTRY_ORDER) return;
        try {
            const d = await getJson(`${API_URL}?action=status&order_id=${encodeURIComponent(ENTRY_ORDER)}`);
            if (d.paid) { showToken(d.voucher || '', false); return; }
            showPopup('Pembayaran belum terverifikasi.', 'info');
        } catch { /* abaikan */ }
    }

    /* ============================================================
     * BAGIAN H — EVENT LISTENERS & INISIALISASI
     * ============================================================ */
    document.querySelectorAll('.modal-close').forEach(button =>
        button.addEventListener('click', () => closeModal($(button.dataset.close)))
    );

    MODALS.forEach(modal =>
        modal.addEventListener('click', (e) => { if (e.target === modal) closeModal(modal); })
    );

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeAllModals();
            closeSidebar();
        }
    });

    document.querySelectorAll('.tab').forEach(tab =>
        tab.addEventListener('click', () => switchTab(tab.dataset.tab))
    );

    document.querySelectorAll('[data-goto]').forEach(btn =>
        btn.addEventListener('click', () => switchTab(btn.dataset.goto))
    );

    $('menu-toggle')?.addEventListener('click', openSidebar);
    $('sidebar-close')?.addEventListener('click', closeSidebar);
    $('sidebar-backdrop')?.addEventListener('click', closeSidebar);

    startLiveClock();
    bootstrapConfig().then(resumeOrder);
})();

(function () {
    'use strict';

    let activeStatus = (window.MK_STATIC_CFG && window.MK_STATIC_CFG.initialFilter) || 'all';
    let autoTimer    = null;
    const searchEl   = document.getElementById('q');
    const rows       = Array.from(document.querySelectorAll('.nw-row'));
    const emptyRow   = document.getElementById('emptyRow');
    const infoEl     = document.getElementById('visibleInfo');

    function applyTheme(mode) {
        const dark = mode === 'dark';
        document.body.classList.toggle('light', !dark);
        const btn = document.getElementById('btn-theme');
        if (btn) btn.textContent = dark ? '☀️ Terang' : '🌙 Gelap';
    }
    window.toggleMkTheme = function () {
        const next = document.body.classList.contains('light') ? 'dark' : 'light';
        localStorage.setItem('theme', next);
        applyTheme(next);
    };

    function applyAutoState(enabled) {
        const btn = document.getElementById('btn-auto');
        if (autoTimer) { clearInterval(autoTimer); autoTimer = null; }
        if (enabled) {
            autoTimer = setInterval(() => location.reload(), 30000);
            if (btn) { btn.classList.add('auto-on'); btn.textContent = '⏱ Auto: ON'; }
        } else {
            if (btn) { btn.classList.remove('auto-on'); btn.textContent = '⏱ Auto 30s'; }
        }
    }
    window.toggleAutoRefresh = function () {
        const next = localStorage.getItem('nw_auto') !== '1';
        localStorage.setItem('nw_auto', next ? '1' : '0');
        applyAutoState(next);
    };
    applyAutoState(localStorage.getItem('nw_auto') === '1');

    window.copyText = function (txt, btn) {
        if (!navigator.clipboard) return;
        navigator.clipboard.writeText(txt).then(() => {
            const old = btn.textContent;
            btn.textContent = '✓';
            setTimeout(() => btn.textContent = old, 1200);
        });
    };

    window.setStatusFilter = function (st) {
        activeStatus = st;
        document.querySelectorAll('[data-st]').forEach(b =>
            b.classList.toggle('active', b.dataset.st === st)
        );
        applyFilters();
    };

    function applyFilters() {
        const q = (searchEl?.value || '').trim().toLowerCase();
        let visible = 0;

        rows.forEach(row => {
            let okS = true;
            if (activeStatus === 'up')     okS = row.dataset.status === 'up';
            if (activeStatus === 'down')   okS = row.dataset.status === 'down';
            if (activeStatus === 'isolir') okS = row.dataset.isolir === 'yes';
            const okQ = !q || (row.dataset.search || '').includes(q);
            const show = okS && okQ;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyRow) emptyRow.style.display = visible === 0 ? '' : 'none';
        if (infoEl) infoEl.textContent = `Menampilkan ${visible} dari ${rows.length} host`;
    }

    document.querySelectorAll('[data-st]').forEach(b =>
        b.addEventListener('click', () => window.setStatusFilter(b.dataset.st))
    );
    searchEl?.addEventListener('input', applyFilters);

    document.querySelectorAll('.act-form').forEach(form => {
        form.addEventListener('submit', e => {
            if (form.dataset.ok === '1') return;
            e.preventDefault();
            const title = form.dataset.title || 'Konfirmasi';
            const text  = form.dataset.text || 'Lanjutkan aksi ini?';
            const btn   = form.dataset.confirm || 'Ya';
            const color = form.dataset.color || '#2563eb';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title,
                    text,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: color,
                    confirmButtonText: btn,
                    cancelButtonText: 'Batal'
                }).then(r => {
                    if (r.isConfirmed) {
                        form.dataset.ok = '1';
                        form.submit();
                    }
                });
            } else if (confirm(text)) {
                form.dataset.ok = '1';
                form.submit();
            }
        });
    });

    // =========================================================================
    // CRUD Static / AP (Tambah / Edit / Hapus) + Sinkron Simple Queue / Tagihan
    // =========================================================================
    const cfg = window.MK_STATIC_CFG || {};
    const nextSeq = parseInt(cfg.nextSeq || '1', 10) || 1;

    window.toggleStaticSyncFields = function () {
        const mode = document.getElementById('st-sync-mode')?.value || 'none';
        const wrap = document.getElementById('st-sync-fields');
        if (wrap) wrap.style.display = mode === 'none' ? 'none' : '';
        document.querySelectorAll('.st-bill-only').forEach(el => {
            el.style.display = mode === 'billing' ? '' : 'none';
        });
        window.updateStaticQueuePreview();
    };

    window.updateStaticQueuePreview = function () {
        const prev = document.getElementById('st-q-preview');
        if (!prev) return;
        const mode = document.getElementById('st-sync-mode')?.value || 'none';
        const rawName = (document.getElementById('st-name')?.value || '').trim();
        const ip = (document.getElementById('st-host')?.value || '').trim();
        const clean = rawName.replace(/^\d+\s*\.\s*/, '') || 'NAMA';
        const action = document.getElementById('st-action')?.value || 'add_static';
        const label = action === 'edit_static' ? '(ikuti urutan lama / ' + nextSeq + ')' : String(nextSeq);
        if (mode === 'none') {
            prev.innerHTML = 'Tidak membuat atau mengubah Simple Queue.';
        } else {
            prev.innerHTML = `Preview Simple Queue: <b>${label}.${clean.replace(/</g, '&lt;')}</b> → Target: <b>${ip ? ip + '/32' : '-'}</b>`;
        }
    };

    window.openStaticModal = function (mode, btn) {
        const isEdit = mode === 'edit' && btn;
        const modalEl = document.getElementById('staticCrudModal');
        if (!modalEl) return;

        document.getElementById('st-action').value = isEdit ? 'edit_static' : 'add_static';
        document.getElementById('staticModalTitle').textContent = isEdit
            ? '✏️ Edit Static / AP & Sinkron Simple Queue'
            : '➕ Tambah Client Static / AP Baru';

        document.getElementById('st-id').value = isEdit ? (btn.dataset.id || '') : '';
        document.getElementById('st-name').value = isEdit ? (btn.dataset.name || '') : '';
        document.getElementById('st-old-name').value = isEdit ? (btn.dataset.name || '') : '';
        document.getElementById('st-host').value = isEdit ? (btn.dataset.host || '') : '';
        document.getElementById('st-old-host').value = isEdit ? (btn.dataset.host || '') : '';
        document.getElementById('st-interval').value = isEdit ? (btn.dataset.interval || '30s') : '30s';
        document.getElementById('st-comment').value = isEdit ? (btn.dataset.comment || '') : '';
        document.getElementById('st-sync-mode').value = isEdit ? 'none' : 'billing';

        window.toggleStaticSyncFields();
        if (typeof $ !== 'undefined' && typeof $.fn.modal === 'function') {
            $(modalEl).modal('show');
        } else {
            modalEl.style.display = 'block';
            modalEl.classList.add('show');
        }
    };

    document.querySelectorAll('.act-form-del').forEach(form => {
        form.addEventListener('submit', e => {
            if (form.dataset.ok === '1') return;
            e.preventDefault();
            const title = form.dataset.title || 'Hapus Host Static?';
            const text = form.dataset.text || 'Yakin hapus host ini?';
            const host = form.dataset.host || '';
            const delInput = form.querySelector('input[name="delete_simple"]');
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title,
                    html: `${text.replace(/</g, '&lt;')}<br><br>`
                        + `<label style="font-size:.86rem;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">`
                        + `<input type="checkbox" id="swalDelSimpleStatic" checked> `
                        + `Ikut hapus di Simple Queue / Tagihan Bulanan${host ? ' (' + host + ')' : ''}`
                        + `</label>`,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#e11d48',
                    confirmButtonText: 'Ya, Hapus',
                    cancelButtonText: 'Batal',
                    preConfirm: () => document.getElementById('swalDelSimpleStatic')?.checked ? '1' : '0'
                }).then(r => {
                    if (r.isConfirmed) {
                        if (delInput) delInput.value = r.value || '0';
                        form.dataset.ok = '1';
                        form.submit();
                    }
                });
            } else {
                const also = confirm(text + '\n\nKlik OK untuk ikut menghapus dari Simple Queue / Tagihan Bulanan.');
                if (delInput) delInput.value = also ? '1' : '0';
                form.dataset.ok = '1';
                form.submit();
            }
        });
    });

    applyFilters();
})();

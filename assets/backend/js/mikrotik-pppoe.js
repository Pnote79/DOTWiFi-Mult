(function () {
    'use strict';

    let activeStatus = (window.MK_PPPOE_CFG && window.MK_PPPOE_CFG.initialFilter) || 'all';
    const searchEl   = document.getElementById('q');
    const profileEl  = document.getElementById('profileFilter');
    const rows       = Array.from(document.querySelectorAll('.pppoe-row'));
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

    window.setStatusFilter = function (st) {
        activeStatus = st;
        document.querySelectorAll('[data-st]').forEach(b =>
            b.classList.toggle('active', b.dataset.st === st)
        );
        applyFilters();
    };

    function applyFilters() {
        const q  = (searchEl?.value || '').trim().toLowerCase();
        const pf = profileEl ? profileEl.value : '';
        let visible = 0;

        rows.forEach(row => {
            const okS = activeStatus === 'all' || row.dataset.status === activeStatus;
            const okP = !pf || row.dataset.profile === pf;
            const okQ = !q || (row.dataset.search || '').includes(q);
            const show = okS && okP && okQ;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyRow) emptyRow.style.display = visible === 0 ? '' : 'none';
        if (infoEl) infoEl.textContent = `Menampilkan ${visible} dari ${rows.length} akun`;
    }

    document.querySelectorAll('[data-st]').forEach(b =>
        b.addEventListener('click', () => window.setStatusFilter(b.dataset.st))
    );
    searchEl?.addEventListener('input', applyFilters);
    profileEl?.addEventListener('change', applyFilters);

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
    // CRUD PPPoE (Tambah / Edit / Hapus) + Sinkron Simple Queue / Tagihan
    // =========================================================================
    const cfg = window.MK_PPPOE_CFG || {};
    const nextSeq = parseInt(cfg.nextSeq || '1', 10) || 1;

    window.togglePppSyncFields = function () {
        const mode = document.getElementById('pp-sync-mode')?.value || 'none';
        const wrap = document.getElementById('pp-sync-fields');
        if (wrap) wrap.style.display = mode === 'none' ? 'none' : '';
        document.querySelectorAll('.pp-bill-only').forEach(el => {
            el.style.display = mode === 'billing' ? '' : 'none';
        });
        window.updatePppQueuePreview();
    };

    window.updatePppQueuePreview = function () {
        const prev = document.getElementById('pp-q-preview');
        if (!prev) return;
        const mode = document.getElementById('pp-sync-mode')?.value || 'none';
        const rawName = (document.getElementById('pp-name')?.value || '').trim();
        const ip = (document.getElementById('pp-remote')?.value || '').trim();
        const clean = rawName.replace(/^\d+\s*\.\s*/, '') || 'NAMA';
        const action = document.getElementById('pp-action')?.value || 'add_pppoe';
        const label = action === 'edit_pppoe' ? '(ikuti urutan lama / ' + nextSeq + ')' : String(nextSeq);
        if (mode === 'none') {
            prev.innerHTML = 'Tidak membuat atau mengubah Simple Queue.';
        } else {
            prev.innerHTML = `Preview Simple Queue: <b>${label}.${clean.replace(/</g, '&lt;')}</b> → Target: <b>${ip ? ip + '/32' : '-'}</b>`;
        }
    };

    window.openPppoeModal = function (mode, btn) {
        const isEdit = mode === 'edit' && btn;
        const modalEl = document.getElementById('pppoeCrudModal');
        if (!modalEl) return;

        document.getElementById('pp-action').value = isEdit ? 'edit_pppoe' : 'add_pppoe';
        document.getElementById('pppoeModalTitle').textContent = isEdit
            ? '✏️ Edit PPPoE & Sinkron Simple Queue'
            : '➕ Tambah PPPoE Secret Baru';
        document.getElementById('pp-pass-hint').textContent = isEdit ? '(kosongkan jika tetap)' : '(wajib)';
        document.getElementById('pp-pass').required = !isEdit;
        document.getElementById('pp-pass').value = '';

        document.getElementById('pp-id').value = isEdit ? (btn.dataset.id || '') : '';
        document.getElementById('pp-name').value = isEdit ? (btn.dataset.name || '') : '';
        document.getElementById('pp-old-name').value = isEdit ? (btn.dataset.name || '') : '';
        document.getElementById('pp-service').value = isEdit ? (btn.dataset.service || 'pppoe') : 'pppoe';
        document.getElementById('pp-profile').value = isEdit ? (btn.dataset.profile || 'default') : 'default';
        document.getElementById('pp-local').value = isEdit ? (btn.dataset.local || '') : '';
        document.getElementById('pp-remote').value = isEdit ? (btn.dataset.remote || '') : '';
        document.getElementById('pp-old-remote').value = isEdit ? (btn.dataset.remote || '') : '';
        document.getElementById('pp-comment').value = isEdit ? (btn.dataset.comment || '') : '';
        document.getElementById('pp-sync-mode').value = isEdit ? 'none' : 'billing';

        window.togglePppSyncFields();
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
            const title = form.dataset.title || 'Hapus Akun PPPoE?';
            const text = form.dataset.text || 'Yakin hapus akun ini?';
            const remote = form.dataset.remote || '';
            const delInput = form.querySelector('input[name="delete_simple"]');
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title,
                    html: `${text.replace(/</g, '&lt;')}<br><br>`
                        + `<label style="font-size:.86rem;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">`
                        + `<input type="checkbox" id="swalDelSimple" checked> `
                        + `Ikut hapus di Simple Queue / Tagihan Bulanan${remote ? ' (' + remote + ')' : ''}`
                        + `</label>`,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#e11d48',
                    confirmButtonText: 'Ya, Hapus',
                    cancelButtonText: 'Batal',
                    preConfirm: () => document.getElementById('swalDelSimple')?.checked ? '1' : '0'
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

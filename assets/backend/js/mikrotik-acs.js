(function () {
    'use strict';

    let activeFilter = (window.MK_ACS_CFG && window.MK_ACS_CFG.initialFilter) || 'all';
    const searchEl   = document.getElementById('q');
    const rows       = Array.from(document.querySelectorAll('.acs-row'));
    const emptyRow   = document.getElementById('emptyRow');
    const infoEl     = document.getElementById('visibleInfo');

    function showModalSafe(id) {
        if (typeof $ !== 'undefined' && $.fn && $.fn.modal) {
            $('#' + id).modal('show');
            return;
        }
        const el = document.getElementById(id);
        if (!el) return;
        el.style.display = 'block';
        el.classList.add('show');
        el.setAttribute('aria-hidden', 'false');
        el.querySelectorAll('[data-dismiss="modal"]').forEach(btn => {
            btn.onclick = function () {
                el.style.display = 'none';
                el.classList.remove('show');
                el.setAttribute('aria-hidden', 'true');
            };
        });
    }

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

    window.openWifiModal = function (id, serial, ssid) {
        document.getElementById('wfDeviceId').value = id;
        document.getElementById('wfDeviceLabel').textContent = serial || id;
        document.getElementById('wfSsid').value = ssid || '';
        document.getElementById('wfPass').value = '';
        showModalSafe('wifiModal');
    };

    window.resetAcsServerForm = function () {
        const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
        set('acsSrvId', '0');
        set('acsSrvType', 'genieacs');
        set('acsSrvName', '');
        set('acsSrvUrl', '');
        set('acsSrvUser', '');
        set('acsSrvPass', '');
        set('acsSrvToken', '');
        set('acsSrvNotes', '');
        const act = document.getElementById('acsSrvActive');
        if (act) act.checked = true;
        const hd = document.getElementById('acsFormHeading');
        if (hd) hd.textContent = '➕ Tambah Server ACS Baru';
        const tr = document.getElementById('acsTestResult');
        if (tr) tr.textContent = '';
    };

    window.openAcsServersModal = function (resetForm) {
        if (resetForm) window.resetAcsServerForm();
        showModalSafe('acsServersModal');
    };

    window.editAcsServer = function (id, name, url, user, notes, isActive, serverType) {
        const set = (elId, v) => { const el = document.getElementById(elId); if (el) el.value = v; };
        set('acsSrvId', String(id));
        set('acsSrvType', serverType || 'genieacs');
        set('acsSrvName', name || '');
        set('acsSrvUrl', url || '');
        set('acsSrvUser', user || '');
        set('acsSrvPass', '');
        set('acsSrvToken', '');
        set('acsSrvNotes', notes || '');
        const act = document.getElementById('acsSrvActive');
        if (act) act.checked = !!isActive;
        const hd = document.getElementById('acsFormHeading');
        if (hd) hd.textContent = '✏️ Edit Server ACS #' + id;
        const tr = document.getElementById('acsTestResult');
        if (tr) tr.textContent = '';
        document.getElementById('acsSrvName')?.focus();
    };

    async function runAcsTest(payload, btn) {
        const cfg = window.MK_ACS_CFG || {};
        const tr  = document.getElementById('acsTestResult');
        const oldTxt = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = '⏳...'; }
        if (tr)  { tr.style.color = '#64748b'; tr.textContent = 'Menguji koneksi server...'; }
        try {
            const fd = new FormData();
            fd.append('ajax', 'test_acs_server');
            fd.append('csrf_token', cfg.csrfToken || '');
            Object.entries(payload).forEach(([k, v]) => fd.append(k, String(v ?? '')));
            const res = await fetch(cfg.acsUrl || window.location.pathname, {
                method: 'POST',
                body: fd,
                cache: 'no-store',
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (tr) {
                tr.style.color = data.ok ? '#16a34a' : '#dc2626';
                tr.textContent = (data.ok ? '✅ ' : '❌ ') + (data.message || '');
            }
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: data.ok ? 'success' : 'error',
                    title: data.message || (data.ok ? 'Terhubung' : 'Gagal terhubung'),
                    showConfirmButton: false,
                    timer: 3200
                });
            }
        } catch (err) {
            if (tr) { tr.style.color = '#dc2626'; tr.textContent = '❌ Gagal menghubungi endpoint tes.'; }
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = oldTxt; }
        }
    }

    window.testAcsServer = function (id, btn) {
        runAcsTest({ server_id: id }, btn);
    };

    window.testAcsForm = function (btn) {
        runAcsTest({
            server_id:   document.getElementById('acsSrvId')?.value || '0',
            server_type: document.getElementById('acsSrvType')?.value || 'genieacs',
            url:         document.getElementById('acsSrvUrl')?.value || '',
            username:    document.getElementById('acsSrvUser')?.value || '',
            password:    document.getElementById('acsSrvPass')?.value || '',
            api_token:   document.getElementById('acsSrvToken')?.value || ''
        }, btn);
    };

    window.loadOltOntDetail = async function (btn, ontPath, serial) {
        const cfg = window.MK_ACS_CFG || {};
        const oldTxt = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = '⏳...'; }
        try {
            const fd = new FormData();
            fd.append('ajax', 'olt_ont_detail');
            fd.append('csrf_token', cfg.csrfToken || '');
            fd.append('ont_path', ontPath || '');
            const res = await fetch(cfg.acsUrl || window.location.pathname, {
                method: 'POST',
                body: fd,
                cache: 'no-store',
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!data.ok) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'error', title: 'Gagal Memuat Detail', text: data.error || data.message || 'Error' });
                } else {
                    alert(data.error || data.message || 'Gagal memuat detail ONT');
                }
                return;
            }
            const wanArr  = Array.isArray(data.wan) ? data.wan : [];
            const ssidArr = Array.isArray(data.ssids) ? data.ssids : [];
            const row = btn ? btn.closest('tr') : null;
            if (row) {
                const wanEl = row.querySelector('.olt-live-wan');
                if (wanEl) {
                    const wanTxt = wanArr.map(w => [w.mode, w.username ? ('👤 ' + w.username) : '', w.ip ? ('IP ' + w.ip) : ''].filter(Boolean).join(' · ')).filter(Boolean).join(' | ');
                    wanEl.textContent = wanTxt || 'WAN: tidak ada data';
                }
                const ssidEl = row.querySelector('.olt-live-ssid');
                if (ssidEl) {
                    const ssidTxt = ssidArr.map(s => '📶 ' + s.band + ': ' + s.name).join(' · ');
                    ssidEl.textContent = ssidTxt || 'SSID: tidak ada data';
                }
            }
            const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            const wanHtml = wanArr.length
                ? wanArr.map(w => `<div>• <b>${esc(w.mode)}</b>${w.vlan ? ' (VLAN ' + esc(w.vlan) + ')' : ''}: ${w.username ? 'PPPoE <code>' + esc(w.username) + '</code> ' : ''}${w.ip ? 'IP <code>' + esc(w.ip) + '</code>' : ''} ${w.status ? '[' + esc(w.status) + ']' : ''}</div>`).join('')
                : '<div>Tidak ada konfigurasi WAN terbaca.</div>';
            const ssidHtml = ssidArr.length
                ? ssidArr.map(s => `<div>• <b>${esc(s.band)}</b>: <code>${esc(s.name)}</code> (${s.enable ? 'Aktif' : 'Nonaktif'})</div>`).join('')
                : '<div>Tidak ada SSID terbaca.</div>';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Detail ONT ' + (serial || ontPath),
                    html: `<div style="text-align:left;font-size:.9rem;"><b>WAN / PPPoE / IP:</b>${wanHtml}<br><b>Wi-Fi SSID:</b>${ssidHtml}</div>`,
                    icon: 'info'
                });
            }
        } catch (err) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Gagal menghubungi endpoint detail ONT.' });
            }
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = oldTxt; }
        }
    };

    window.setAcsFilter = function (st) {
        activeFilter = st;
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
            if (activeFilter === 'online')  okS = row.dataset.online === 'yes';
            if (activeFilter === 'offline') okS = row.dataset.online === 'no';
            if (activeFilter === 'lowrx')   okS = row.dataset.lowrx === 'yes';
            const okQ = !q || (row.dataset.search || '').includes(q);
            const show = okS && okQ;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyRow) emptyRow.style.display = visible === 0 ? '' : 'none';
        if (infoEl) infoEl.textContent = `Menampilkan ${visible} dari ${rows.length} perangkat`;
    }

    document.querySelectorAll('[data-st]').forEach(b =>
        b.addEventListener('click', () => window.setAcsFilter(b.dataset.st))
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

    applyFilters();
})();

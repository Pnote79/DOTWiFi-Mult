/**
 * assets/backend/js/panel.js
 * Shared backend shell helpers (sidebar toggle, real-time clock, logout).
 */
(function (w, d) {
    'use strict';

    d.addEventListener('DOMContentLoaded', function () {
        var toggleBtn = d.getElementById('sidebarToggle');
        var sidebar   = d.getElementById('sidebar-wrapper');
        var mainEl    = d.getElementById('main-content');

        if (toggleBtn && sidebar && mainEl) {
            toggleBtn.addEventListener('click', function (e) {
                e.preventDefault();
                sidebar.classList.toggle('active');
                mainEl.classList.toggle('shift');
            });
        }

        var timeEl = d.getElementById('timeDiv');
        if (timeEl) {
            var updateClock = function () {
                var now = new Date();
                timeEl.textContent = now.toLocaleDateString('id-ID', {
                    timeZone: 'Asia/Jakarta',
                    weekday: 'long',
                    year: 'numeric',
                    month: 'long',
                    day: 'numeric',
                    hour: '2-digit',
                    minute: '2-digit'
                }) + ' WIB';
            };
            updateClock();
            w.setInterval(updateClock, 15000);
        }

        // Auto-check pembaruan GitHub di latar belakang (cache 30 menit, non-blocking)
        if (w.DOIT_UPDATE_URL) {
            var badgeEl = d.getElementById('sidebar-update-badge');
            var onUpdatePage = (w.location.pathname || '').indexOf('/admin/update') !== -1;

            var showUpdateToast = function (info) {
                if (onUpdatePage || !info || !info.has_update) return;
                var dismissKey = 'doit_upd_dismiss_' + (info.latest_short || '1');
                try {
                    if (w.sessionStorage && w.sessionStorage.getItem(dismissKey) === '1') return;
                } catch (e) {}

                var old = d.getElementById('doit-upd-toast');
                if (old) old.remove();

                var box = d.createElement('div');
                box.id = 'doit-upd-toast';
                box.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:9990;max-width:340px;width:calc(100% - 32px);background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;border-radius:14px;padding:13px 15px;box-shadow:0 16px 36px rgba(15,23,42,.38);border:1px solid rgba(147,197,253,.35);font-family:system-ui,-apple-system,sans-serif;';

                var locVer  = String(info.local_version || '').replace(/[<>&"]/g, '');
                var remVer  = String(info.remote_version || '').replace(/[<>&"]/g, '');
                var safeSha = String(info.latest_short || '').replace(/[<>&"]/g, '');
                var verLbl  = remVer ? (locVer && locVer !== remVer ? locVer + ' → ' + remVer : remVer) : safeSha;
                var safeMsg = String(info.latest_msg || 'Pembaruan sistem terbaru siap dipasang.').replace(/</g, '&lt;').replace(/>/g, '&gt;');

                box.innerHTML =
                    '<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:8px;">' +
                        '<div>' +
                            '<div style="font-size:12.5px;font-weight:800;letter-spacing:.2px;">🔔 Pembaruan Tersedia' + (verLbl ? ' (' + verLbl + ')' : '') + '</div>' +
                            '<div style="font-size:11.5px;color:#dbeafe;margin-top:3px;line-height:1.4;">' + safeMsg + '</div>' +
                        '</div>' +
                        '<button type="button" id="doit-upd-close" style="border:0;background:rgba(255,255,255,.15);color:#fff;width:24px;height:24px;border-radius:7px;cursor:pointer;font-weight:800;line-height:1;">×</button>' +
                    '</div>' +
                    '<div style="display:flex;gap:7px;margin-top:10px;">' +
                        '<a href="' + w.DOIT_UPDATE_URL + '" style="flex:1;text-align:center;background:#ffffff;color:#0f172a;text-decoration:none;font-size:12px;font-weight:800;padding:7px 10px;border-radius:8px;">🚀 Lihat &amp; Update</a>' +
                    '</div>';

                d.body.appendChild(box);
                var closeBtn = d.getElementById('doit-upd-close');
                if (closeBtn) {
                    closeBtn.addEventListener('click', function () {
                        box.remove();
                        try {
                            if (w.sessionStorage) w.sessionStorage.setItem(dismissKey, '1');
                        } catch (e) {}
                    });
                }
            };

            var runAutoCheck = function () {
                w.fetch(w.DOIT_UPDATE_URL + '?ajax=auto_check', { cache: 'no-store' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (!res || !res.ok) return;
                        if (badgeEl) {
                            if (res.has_update) {
                                badgeEl.textContent = res.changed_count > 0 ? String(res.changed_count) : 'NEW';
                                badgeEl.style.display = 'inline-block';
                            } else {
                                badgeEl.style.display = 'none';
                            }
                        }
                        if (res.has_update) {
                            showUpdateToast(res);
                        }
                    })
                    .catch(function () {});
            };

            w.setTimeout(runAutoCheck, 350);
            w.setInterval(runAutoCheck, 120000);
        }

        // Auto-backup harian cadangan (jika cron server belum dipasang, jalankan 1x per hari setelah jam jadwal 00:00 WIB)
        if (w.DOIT_BACKUP_URL) {
            var todayKey = 'doit_bkp_tick_' + (new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' }));
            var runBackupTick = function () {
                try {
                    if (w.localStorage && w.localStorage.getItem(todayKey) === '1') return;
                } catch (e) {}
                w.fetch(w.DOIT_BACKUP_URL + '?ajax=auto_tick', { cache: 'no-store' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (res && res.ok && (res.ran || res.reason === 'already_ran_today' || res.reason === 'disabled')) {
                            try { if (w.localStorage) w.localStorage.setItem(todayKey, '1'); } catch (e) {}
                        }
                    })
                    .catch(function () {});
            };
            w.setTimeout(runBackupTick, 2500);

            // Auto-sync privat isi storage/ di server jika terdeteksi perubahan (tiap 2 menit)
            var runStorageSyncTick = function () {
                w.fetch(w.DOIT_BACKUP_URL + '?ajax=sync_tick', { cache: 'no-store' }).catch(function () {});
            };
            w.setTimeout(runStorageSyncTick, 6000);
            w.setInterval(runStorageSyncTick, 120000);
        }
    });

    w.logOut = function () {
        var logoutUrl = w.DOIT_LOGOUT_URL || '/simple/logout';
        if (typeof w.Swal !== 'undefined') {
            var isLight = d.body.classList.contains('light');
            w.Swal.fire({
                title: 'Yakin ingin keluar?',
                text: 'Sesi Anda akan diakhiri.',
                icon: 'warning',
                background: isLight ? '#ffffff' : '#161b22',
                color: isLight ? '#0f172a' : '#c9d1d9',
                showCancelButton: true,
                confirmButtonColor: '#e11d48',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Logout',
                cancelButtonText: 'Batal'
            }).then(function (res) {
                if (res.isConfirmed) {
                    w.location.href = logoutUrl;
                }
            });
        } else if (w.confirm('Yakin ingin keluar?')) {
            w.location.href = logoutUrl;
        }
    };
})(window, document);

(function () {
    'use strict';

    let sellerFilter = 'all';
    let tpCurrentBal = 0;

    const searchEl = document.getElementById('q');
    const rows     = Array.from(document.querySelectorAll('.sl-row'));
    const emptyRow = document.getElementById('emptyRow');

    function rp(n) {
        return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
    }

    function applyTheme(mode) {
        const dark = mode === 'dark';
        document.body.classList.toggle('light', !dark);
        const btn = document.getElementById('btn-theme');
        if (btn) btn.textContent = dark ? '☀️ Terang' : '🌙 Gelap';
    }
    window.toggleSlTheme = function () {
        const next = document.body.classList.contains('light') ? 'dark' : 'light';
        localStorage.setItem('theme', next);
        applyTheme(next);
    };

    window.switchTab = function (tab) {
        const isSellers = tab === 'sellers';
        const isLogs    = tab === 'logs';
        const isChat    = tab === 'chat';
        document.getElementById('paneSellers').hidden = !isSellers;
        document.getElementById('paneLogs').hidden    = !isLogs;
        const paneChat = document.getElementById('paneChat');
        if (paneChat) paneChat.hidden = !isChat;
        document.getElementById('tabBtnSellers').classList.toggle('active', isSellers);
        document.getElementById('tabBtnLogs').classList.toggle('active', isLogs);
        const tabChat = document.getElementById('tabBtnChat');
        if (tabChat) tabChat.classList.toggle('active', isChat);
        if (isChat && typeof window.loadAdminInbox === 'function') {
            window.loadAdminInbox();
        }
    };

    window.openAddModal = function () {
        $('#modalAdd').modal('show');
    };

    window.openEditModal = function (s) {
        document.getElementById('edit-id').value       = s.id;
        document.getElementById('edit-username').value = s.username || '';
        document.getElementById('edit-phone').value    = s.phone || '';
        document.getElementById('edit-telegram').value = s.telegram || '';
        document.getElementById('edit-chatid').value   = s.chat_id || '';
        document.getElementById('edit-active').value   = String(s.is_active ?? 1);
        document.getElementById('edit-password').value = '';
        $('#modalEdit').modal('show');
    };

    window.openTopupModal = function (id, username, curBalance) {
        tpCurrentBal = Number(curBalance || 0);
        document.getElementById('tp-id').value          = id;
        document.getElementById('tp-name').textContent  = username;
        document.getElementById('tp-mode').value        = 'add';
        document.getElementById('tp-amount').value      = '50000';
        document.getElementById('tp-message').value     = '';
        updateTopupPreview();
        $('#modalTopup').modal('show');
    };

    window.setTopupAmt = function (val) {
        document.getElementById('tp-amount').value = val;
        updateTopupPreview();
    };

    window.updateTopupPreview = function () {
        const mode   = document.getElementById('tp-mode').value;
        const amt    = parseInt(document.getElementById('tp-amount').value || '0', 10) || 0;
        const after  = mode === 'deduct' ? (tpCurrentBal - amt) : (tpCurrentBal + amt);
        const box    = document.getElementById('tpPreview');
        document.getElementById('tpCur').textContent   = rp(tpCurrentBal);
        document.getElementById('tpAfter').textContent = rp(after);
        box.classList.toggle('deduct', mode === 'deduct' || after < 0);
    };

    window.setSellerFilter = function (sf) {
        sellerFilter = sf;
        document.querySelectorAll('[data-sf]').forEach(b =>
            b.classList.toggle('active', b.dataset.sf === sf)
        );
        applyFilters();
    };

    function applyFilters() {
        const q = (searchEl?.value || '').trim().toLowerCase();
        let visible = 0;

        rows.forEach(row => {
            let okS = true;
            if (sellerFilter === 'active')   okS = row.dataset.active === 'yes';
            if (sellerFilter === 'inactive') okS = row.dataset.active === 'no';
            if (sellerFilter === 'low')      okS = row.dataset.low === 'yes';
            const okQ = !q || (row.dataset.search || '').includes(q);
            const show = okS && okQ;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyRow) emptyRow.style.display = visible === 0 ? '' : 'none';
    }

    document.querySelectorAll('[data-sf]').forEach(b =>
        b.addEventListener('click', () => window.setSellerFilter(b.dataset.sf))
    );
    searchEl?.addEventListener('input', applyFilters);

    document.querySelectorAll('.act-form').forEach(form => {
        form.addEventListener('submit', e => {
            if (form.dataset.ok === '1') return;
            e.preventDefault();
            const title = form.dataset.title || 'Konfirmasi';
            const text  = form.dataset.text || 'Lanjutkan?';
            const btn   = form.dataset.confirm || 'Ya';
            const color = form.dataset.color || '#2563eb';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title, text, icon: 'question',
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

    window.openBroadcastModal = function () {
        const msg = document.getElementById('bc-message');
        if (msg) msg.value = '';
        $('#modalBroadcast').modal('show');
    };

    (function initAdminSellerChat() {
        const cfg = window.ADMIN_SELLER_CHAT_CFG;
        if (!cfg || !cfg.apiUrl) return;

        let activeSellerId = 0;
        let sellersCache = [];

        function esc(v) {
            return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
                return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
            });
        }

        function updateBadge(n) {
            const b = document.getElementById('adm-chat-badge');
            if (!b) return;
            const num = Number(n || 0);
            b.textContent = String(num);
            b.style.display = num > 0 ? '' : 'none';
        }

        function renderBroadcasts(list) {
            const el = document.getElementById('adm-broadcast-list');
            if (!el) return;
            if (!Array.isArray(list) || !list.length) {
                el.innerHTML = '<div class="text-muted small">Belum ada broadcast yang dikirim.</div>';
                return;
            }
            el.innerHTML = list.map(b => {
                const lbl = b.target_role === 'all' ? 'Semua (Seller & Teknisi)' : (b.target_role === 'teknisi' ? 'Teknisi' : 'Seller');
                return '<div class="p-2 rounded border" style="background:#f8fafc;">'
                     + '<div class="d-flex justify-content-between small text-muted mb-1"><span><b>📢 Target: ' + esc(lbl) + '</b></span><span>' + esc(b.created_at) + '</span></div>'
                     + '<div style="font-size:13px;white-space:pre-line;">' + esc(b.message) + '</div>'
                     + '</div>';
            }).join('');
        }

        function renderSellers() {
            const box = document.getElementById('adm-chat-sellers');
            if (!box) return;
            if (!sellersCache.length) {
                box.innerHTML = '<div class="p-3 text-muted small">Belum ada seller.</div>';
                return;
            }
            box.innerHTML = sellersCache.map(s => {
                const isSel = Number(s.id) === Number(activeSellerId);
                return '<button type="button" class="btn btn-block text-left border-bottom rounded-0 py-2 px-3 ' + (isSel ? 'bg-light' : 'bg-white') + '" onclick="openSellerChat(' + Number(s.id) + ')" style="margin:0;">'
                     + '<div class="d-flex justify-content-between align-items-center">'
                     + '<strong style="font-size:13.5px;">' + esc(s.username) + '</strong>'
                     + (Number(s.unread) > 0 ? '<span class="badge badge-danger">' + Number(s.unread) + '</span>' : '')
                     + '</div>'
                     + '<div class="text-muted text-truncate" style="font-size:11.5px;">' + esc(s.last_message || 'Belum ada pesan') + '</div>'
                     + '</button>';
            }).join('');
        }

        function renderMessages(msgs) {
            const box = document.getElementById('adm-chat-messages');
            if (!box) return;
            if (!Array.isArray(msgs) || !msgs.length) {
                box.innerHTML = '<div class="text-center text-muted small m-auto">Belum ada percakapan dengan seller ini.</div>';
                return;
            }
            box.innerHTML = msgs.map(m => {
                const isMe = m.sender_role === 'admin';
                return '<div style="display:flex;flex-direction:column;align-items:' + (isMe ? 'flex-end' : 'flex-start') + ';">'
                     + '<div style="max-width:80%;padding:8px 12px;border-radius:12px;font-size:13px;white-space:pre-line;' + (isMe ? 'background:#2563eb;color:#fff;' : 'background:#fff;color:#0f172a;border:1px solid #e2e8f0;') + '">' + esc(m.message) + '</div>'
                     + '<div class="text-muted" style="font-size:10.5px;margin-top:2px;">' + esc(isMe ? (m.sender_name || 'Admin') : 'Seller') + ' · ' + esc(m.created_at) + '</div>'
                     + '</div>';
            }).join('');
            box.scrollTop = box.scrollHeight;
        }

        window.loadAdminInbox = async function () {
            try {
                const res = await fetch(cfg.apiUrl + '?action=inbox', { cache: 'no-store' });
                const d = await res.json();
                if (!res.ok || !d.ok) return;
                sellersCache = d.sellers || [];
                updateBadge(d.total_unread || 0);
                renderSellers();
                renderBroadcasts(d.broadcasts || []);
            } catch {}
        };

        window.openSellerChat = async function (sellerId) {
            activeSellerId = Number(sellerId || 0);
            const pane = document.getElementById('paneChat');
            if (pane && pane.hidden) {
                window.switchTab('chat');
            }
            const sObj = sellersCache.find(x => Number(x.id) === activeSellerId);
            const titleEl = document.getElementById('adm-chat-title');
            if (titleEl) titleEl.textContent = '💬 Chat dengan ' + (sObj ? sObj.username : ('Seller #' + activeSellerId));

            const inp = document.getElementById('adm-chat-input');
            const btn = document.getElementById('adm-chat-send');
            if (inp) inp.disabled = false;
            if (btn) btn.disabled = false;

            renderSellers();
            try {
                const res = await fetch(cfg.apiUrl + '?action=thread&seller_id=' + encodeURIComponent(activeSellerId), { cache: 'no-store' });
                const d = await res.json();
                if (res.ok && d.ok) {
                    renderMessages(d.messages || []);
                    window.loadAdminInbox();
                }
            } catch {}
        };

        const chatForm = document.getElementById('adm-chat-form');
        if (chatForm) {
            chatForm.addEventListener('submit', async function (e) {
                e.preventDefault();
                if (!activeSellerId) return;
                const inp = document.getElementById('adm-chat-input');
                const btn = document.getElementById('adm-chat-send');
                const msg = (inp ? inp.value : '').trim();
                if (!msg) return;
                if (btn) btn.disabled = true;
                try {
                    const res = await fetch(cfg.apiUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf },
                        body: JSON.stringify({ action: 'reply', csrf_token: cfg.csrf, seller_id: activeSellerId, message: msg })
                    });
                    const d = await res.json();
                    if (!res.ok || !d.ok) throw new Error(d.message || 'Gagal mengirim.');
                    if (inp) inp.value = '';
                    renderMessages(d.messages || []);
                    window.loadAdminInbox();
                } catch (err) {
                    alert(err.message || 'Gagal mengirim pesan.');
                } finally {
                    if (btn) btn.disabled = false;
                }
            });
        }

        const bcForm = document.getElementById('adm-broadcast-form');
        if (bcForm) {
            bcForm.addEventListener('submit', async function (e) {
                e.preventDefault();
                const target = document.getElementById('bc-target').value;
                const msgEl  = document.getElementById('bc-message');
                const btn    = document.getElementById('bc-submit');
                const msg    = (msgEl ? msgEl.value : '').trim();
                if (!msg) return;
                if (btn) btn.disabled = true;
                try {
                    const res = await fetch(cfg.apiUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf },
                        body: JSON.stringify({ action: 'broadcast', csrf_token: cfg.csrf, target_role: target, message: msg })
                    });
                    const d = await res.json();
                    if (!res.ok || !d.ok) throw new Error(d.message || 'Gagal mengirim broadcast.');
                    $('#modalBroadcast').modal('hide');
                    renderBroadcasts(d.broadcasts || []);
                    if (window.Swal) {
                        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: d.message || 'Broadcast terkirim!', showConfirmButton: false, timer: 2500 });
                    }
                } catch (err) {
                    alert(err.message || 'Gagal mengirim broadcast.');
                } finally {
                    if (btn) btn.disabled = false;
                }
            });
        }

        window.loadAdminInbox();
        setInterval(function () {
            window.loadAdminInbox();
            if (activeSellerId && document.getElementById('paneChat') && !document.getElementById('paneChat').hidden) {
                fetch(cfg.apiUrl + '?action=thread&seller_id=' + encodeURIComponent(activeSellerId), { cache: 'no-store' })
                    .then(r => r.json())
                    .then(d => { if (d && d.ok) renderMessages(d.messages || []); })
                    .catch(() => {});
            }
        }, 15000);
    })();
})();

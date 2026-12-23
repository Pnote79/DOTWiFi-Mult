<?php
/**
 * ==========================================================================
 * floating_chat.php — Widget Chat Mengambang (Admin & Seller) + Download APK + Notifikasi
 * Path              : simple/partials/floating_chat.php
 * ==========================================================================
 */

declare(strict_types=1);

$fcRole = (string) ($_SESSION['role'] ?? '');
if (!in_array($fcRole, ['admin', 'seller'], true)) {
    return;
}

if ($fcRole === 'admin') {
    if (empty($_SESSION['seller_csrf'])) {
        $_SESSION['seller_csrf'] = bin2hex(random_bytes(32));
    }
    $fcCsrf   = (string) $_SESSION['seller_csrf'];
    $fcApiUrl = defined('URL_API_SELLER_CHAT') ? URL_API_SELLER_CHAT : (BASE_URL . '/rpc/seller-chat');
} else {
    $fcCsrf   = function_exists('sellerCsrfToken') ? sellerCsrfToken() : (string) ($_SESSION['seller_csrf'] ?? '');
    $fcApiUrl = defined('URL_VOUCHER_GENERATE') ? URL_VOUCHER_GENERATE : (BASE_URL . '/seller/api');
}

$fcApkUrl  = defined('URL_DOWNLOAD_APK') ? URL_DOWNLOAD_APK : (BASE_URL . '/download-apk');
$fcRootUrl = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
$fcSwUrl   = $fcRootUrl . '/sw-notif.js';
?>
<style>
#fc-fab {
    position: fixed;
    right: 18px;
    bottom: 18px;
    z-index: 9980;
    width: 54px;
    height: 54px;
    border-radius: 50%;
    border: 0;
    background: linear-gradient(135deg, #2563eb 0%, #0ea5e9 100%);
    color: #ffffff;
    font-size: 24px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    box-shadow: 0 10px 26px rgba(37, 99, 235, .42);
    transition: transform .15s ease, box-shadow .15s ease;
    -webkit-tap-highlight-color: transparent;
}
#fc-fab:hover { transform: translateY(-2px); box-shadow: 0 14px 30px rgba(37, 99, 235, .5); }
#fc-fab-badge {
    position: absolute;
    top: -4px;
    right: -4px;
    min-width: 21px;
    height: 21px;
    padding: 0 5px;
    border-radius: 999px;
    background: #ef4444;
    color: #ffffff;
    font-size: 11px;
    font-weight: 800;
    line-height: 21px;
    text-align: center;
    border: 2px solid #ffffff;
    display: none;
}

#fc-panel {
    position: fixed;
    right: 18px;
    bottom: 82px;
    z-index: 9985;
    width: 365px;
    max-width: calc(100vw - 24px);
    height: 500px;
    max-height: calc(100vh - 110px);
    background: var(--th-card, #ffffff);
    color: var(--th-text, #0f172a);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 16px;
    box-shadow: 0 22px 54px rgba(15, 23, 42, .32);
    display: none;
    flex-direction: column;
    overflow: hidden;
    font-family: 'Inter', system-ui, -apple-system, sans-serif;
}
#fc-panel.open { display: flex; }

.fc-hd {
    background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
    color: #ffffff;
    padding: 10px 12px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    flex-shrink: 0;
}
.fc-hd-title { font-size: 13.5px; font-weight: 800; line-height: 1.2; }
.fc-hd-sub   { font-size: 10.5px; color: #94a3b8; }
.fc-hd-acts  { display: flex; align-items: center; gap: 5px; }
.fc-hbtn {
    border: 1px solid rgba(255, 255, 255, .24);
    background: rgba(255, 255, 255, .1);
    color: #ffffff;
    border-radius: 8px;
    padding: 4px 8px;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none !important;
    display: inline-flex;
    align-items: center;
    gap: 3px;
    white-space: nowrap;
}
.fc-hbtn:hover { background: rgba(255, 255, 255, .22); color: #ffffff; }
.fc-hbtn.apk { background: rgba(16, 185, 129, .24); border-color: rgba(52, 211, 153, .45); color: #a7f3d0; }

.fc-subbar {
    padding: 8px 10px;
    background: var(--th-card2, #f8fafc);
    border-bottom: 1px solid var(--th-border, #e2e8f0);
    display: flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
}
.fc-select {
    flex: 1;
    min-width: 0;
    padding: 6px 8px;
    border-radius: 8px;
    border: 1px solid var(--th-border, #cbd5e1);
    background: var(--th-card, #ffffff);
    color: var(--th-text, #0f172a);
    font-size: 12.5px;
    font-weight: 700;
}
.fc-bc-box {
    padding: 8px 10px;
    background: rgba(37, 99, 235, .07);
    border-bottom: 1px solid rgba(37, 99, 235, .2);
    max-height: 125px;
    overflow-y: auto;
    flex-shrink: 0;
    display: none;
    flex-direction: column;
    gap: 6px;
}
.fc-bc-box.show { display: flex; }
.fc-bc-item {
    font-size: 11.5px;
    line-height: 1.4;
    background: var(--th-card, #ffffff);
    border-left: 3px solid #2563eb;
    padding: 5px 8px;
    border-radius: 6px;
}

.fc-msgs {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 10px;
    background: var(--th-bg, #f1f5f9);
    display: flex;
    flex-direction: column;
    gap: 7px;
}
.fc-msg-row { display: flex; flex-direction: column; }
.fc-msg-row.me   { align-items: flex-end; }
.fc-msg-row.them { align-items: flex-start; }
.fc-bubble {
    max-width: 82%;
    padding: 7px 11px;
    border-radius: 12px;
    font-size: 12.5px;
    line-height: 1.45;
    white-space: pre-line;
    word-break: break-word;
}
.fc-msg-row.me .fc-bubble   { background: #2563eb; color: #ffffff; border-bottom-right-radius: 3px; }
.fc-msg-row.them .fc-bubble { background: var(--th-card, #ffffff); color: var(--th-text, #0f172a); border: 1px solid var(--th-border, #e2e8f0); border-bottom-left-radius: 3px; }
.fc-msg-meta { font-size: 10px; color: var(--th-muted, #64748b); margin-top: 2px; }

.fc-form {
    padding: 8px 10px;
    background: var(--th-card, #ffffff);
    border-top: 1px solid var(--th-border, #e2e8f0);
    display: flex;
    gap: 6px;
    align-items: center;
    flex-shrink: 0;
}
.fc-input {
    flex: 1;
    min-width: 0;
    padding: 8px 10px;
    border-radius: 9px;
    border: 1px solid var(--th-border, #cbd5e1);
    background: var(--th-card2, #f8fafc);
    color: var(--th-text, #0f172a);
    font-size: 13.5px;
    outline: none;
}
.fc-send {
    border: 0;
    background: #2563eb;
    color: #ffffff;
    border-radius: 9px;
    padding: 8px 13px;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.fc-send:disabled { opacity: .55; cursor: not-allowed; }

.fc-bc-compose {
    padding: 9px 10px;
    background: var(--th-card2, #f8fafc);
    border-bottom: 1px solid var(--th-border, #e2e8f0);
    display: none;
    flex-direction: column;
    gap: 6px;
    flex-shrink: 0;
}
.fc-bc-compose.show { display: flex; }

@media (max-width: 760px) {
    body.seller-page #fc-fab,
    #fc-fab {
        right: 14px;
        bottom: 74px;
        width: 50px;
        height: 50px;
        font-size: 22px;
    }
    #fc-panel {
        right: 10px;
        left: 10px;
        width: auto;
        max-width: none;
        bottom: 132px;
        height: 62vh;
        max-height: calc(100vh - 150px);
    }
    .fc-input { font-size: 16px; }
}
</style>

<button type="button" id="fc-fab" title="Chat &amp; Download APK" aria-label="Buka Chat Mengambang">
    💬
    <span id="fc-fab-badge">0</span>
</button>

<section id="fc-panel" aria-label="Chat Mengambang">
    <div class="fc-hd">
        <div>
            <div class="fc-hd-title"><?= $fcRole === 'admin' ? '💬 Chat Seller &amp; Broadcast' : '💬 Chat Admin' ?></div>
            <div class="fc-hd-sub" id="fc-hd-sub"><?= $fcRole === 'admin' ? 'Balas cepat &amp; kirim pengumuman' : 'Tanya admin &amp; cek pengumuman' ?></div>
        </div>
        <div class="fc-hd-acts">
            <button type="button" class="fc-hbtn" id="fc-notif-btn" title="Aktifkan Notifikasi Perangkat">🔔</button>
            <a href="<?= htmlspecialchars($fcApkUrl, ENT_QUOTES, 'UTF-8') ?>" download="DOiTWiFi-Mobile.apk" class="fc-hbtn apk" title="Download Aplikasi Android (APK)">📱 APK</a>
            <button type="button" class="fc-hbtn" id="fc-close-btn" title="Tutup">✕</button>
        </div>
    </div>

    <?php if ($fcRole === 'admin'): ?>
        <div class="fc-subbar">
            <select id="fc-seller-select" class="fc-select">
                <option value="0">Memuat daftar seller...</option>
            </select>
            <button type="button" class="fc-hbtn" id="fc-bc-toggle" style="background:#2563eb;border-color:#2563eb;">📢 Broadcast</button>
        </div>
        <form id="fc-bc-compose" class="fc-bc-compose">
            <select id="fc-bc-target" class="fc-select">
                <option value="seller">🏪 Broadcast ke Semua Seller</option>
                <option value="teknisi">🛠️ Broadcast ke Semua Teknisi</option>
                <option value="all">🌐 Broadcast ke Seller &amp; Teknisi</option>
            </select>
            <textarea id="fc-bc-msg" class="fc-input" rows="2" placeholder="Tulis pengumuman broadcast..." required></textarea>
            <div style="display:flex;justify-content:flex-end;gap:6px;">
                <button type="button" class="fc-hbtn" id="fc-bc-cancel" style="color:#475569;border-color:#cbd5e1;background:#fff;">Batal</button>
                <button type="submit" class="fc-send" id="fc-bc-send">Kirim Broadcast</button>
            </div>
        </form>
    <?php else: ?>
        <div class="fc-bc-box" id="fc-bc-box"></div>
    <?php endif; ?>

    <div class="fc-msgs" id="fc-msgs">
        <div style="text-align:center;color:var(--th-muted,#64748b);font-size:12px;margin:auto;">Memuat pesan...</div>
    </div>

    <form class="fc-form" id="fc-form">
        <input type="text" class="fc-input" id="fc-input" placeholder="<?= $fcRole === 'admin' ? 'Pilih seller lalu balas...' : 'Tulis pesan ke Admin...' ?>" autocomplete="off">
        <button type="submit" class="fc-send" id="fc-send">Kirim ➤</button>
    </form>
</section>

<script>
(function () {
    const FC_ROLE   = <?= json_encode($fcRole) ?>;
    const FC_API    = <?= json_encode($fcApiUrl, JSON_UNESCAPED_SLASHES) ?>;
    const FC_CSRF   = <?= json_encode($fcCsrf) ?>;
    const FC_SW_URL = <?= json_encode($fcSwUrl, JSON_UNESCAPED_SLASHES) ?>;

    const fab       = document.getElementById('fc-fab');
    const fabBadge  = document.getElementById('fc-fab-badge');
    const panel     = document.getElementById('fc-panel');
    const closeBtn  = document.getElementById('fc-close-btn');
    const notifBtn  = document.getElementById('fc-notif-btn');
    const msgsBox   = document.getElementById('fc-msgs');
    const form      = document.getElementById('fc-form');
    const input     = document.getElementById('fc-input');
    const sendBtn   = document.getElementById('fc-send');

    let isOpen         = false;
    let activeSellerId = 0;
    let lastUnread     = -1;
    let lastMsgId      = 0;
    let lastBcId       = 0;

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
        });
    }

    function updateBadge(n) {
        const num = Number(n || 0);
        fabBadge.textContent = String(num);
        fabBadge.style.display = num > 0 ? 'inline-block' : 'none';
    }

    function refreshNotifIcon() {
        if (!('Notification' in window)) {
            notifBtn.style.display = 'none';
            return;
        }
        if (Notification.permission === 'granted') {
            notifBtn.textContent = '🔔';
            notifBtn.title = 'Notifikasi Aktif';
            notifBtn.style.opacity = '1';
        } else if (Notification.permission === 'denied') {
            notifBtn.textContent = '🔕';
            notifBtn.title = 'Notifikasi Diblokir Browser';
            notifBtn.style.opacity = '.65';
        } else {
            notifBtn.textContent = '🔔+';
            notifBtn.title = 'Klik untuk Aktifkan Notifikasi';
        }
    }

    async function requestNotifPermission() {
        if (!('Notification' in window)) return;
        try {
            if ('serviceWorker' in navigator && FC_SW_URL) {
                navigator.serviceWorker.register(FC_SW_URL).catch(function () {});
            }
            if (Notification.permission === 'default') {
                await Notification.requestPermission();
            }
        } catch (e) {}
        refreshNotifIcon();
    }

    async function pushDeviceNotif(title, body) {
        if (!('Notification' in window) || Notification.permission !== 'granted') return;
        try {
            if ('serviceWorker' in navigator) {
                const reg = await navigator.serviceWorker.getRegistration();
                if (reg && reg.showNotification) {
                    await reg.showNotification(title, {
                        body: body,
                        tag: 'doitwifi-chat',
                        renotify: true
                    });
                    return;
                }
            }
            new Notification(title, { body: body, tag: 'doitwifi-chat' });
        } catch (e) {}
    }

    function renderMsgs(list) {
        if (!Array.isArray(list) || !list.length) {
            msgsBox.innerHTML = '<div style="text-align:center;color:var(--th-muted,#64748b);font-size:12px;margin:auto;">Belum ada percakapan.</div>';
            return;
        }
        msgsBox.innerHTML = list.map(function (m) {
            const isMe = (FC_ROLE === 'admin') ? (m.sender_role === 'admin') : (m.sender_role !== 'admin');
            return '<div class="fc-msg-row ' + (isMe ? 'me' : 'them') + '">'
                 + '<div class="fc-bubble">' + esc(m.message) + '</div>'
                 + '<div class="fc-msg-meta">' + esc(isMe ? 'Anda' : (m.sender_name || (FC_ROLE === 'admin' ? 'Seller' : 'Admin'))) + ' · ' + esc(m.created_at) + '</div>'
                 + '</div>';
        }).join('');
        msgsBox.scrollTop = msgsBox.scrollHeight;
    }

    async function pollChat(fromOpen) {
        try {
            if (FC_ROLE === 'admin') {
                const res = await fetch(FC_API + '?action=inbox', { cache: 'no-store' });
                const d = await res.json();
                if (!res.ok || !d.ok) return;

                const sellers = d.sellers || [];
                const totalUnr = Number(d.total_unread || 0);
                updateBadge(totalUnr);

                if (lastUnread >= 0 && totalUnr > lastUnread) {
                    const topUnr = sellers.find(function (s) { return Number(s.unread) > 0; });
                    pushDeviceNotif(
                        '💬 Pesan Baru dari Seller' + (topUnr ? ' (' + topUnr.username + ')' : ''),
                        topUnr && topUnr.last_message ? topUnr.last_message : 'Ada pesan baru masuk.'
                    );
                }
                lastUnread = totalUnr;

                const sel = document.getElementById('fc-seller-select');
                if (sel) {
                    if (!activeSellerId && sellers.length) {
                        const firstUnr = sellers.find(function (s) { return Number(s.unread) > 0; });
                        activeSellerId = Number((firstUnr || sellers[0]).id);
                    }
                    sel.innerHTML = sellers.length
                        ? sellers.map(function (s) {
                            return '<option value="' + Number(s.id) + '"' + (Number(s.id) === activeSellerId ? ' selected' : '') + '>'
                                 + esc(s.username) + (Number(s.unread) > 0 ? ' (' + Number(s.unread) + ' baru)' : '')
                                 + '</option>';
                        }).join('')
                        : '<option value="0">Belum ada seller</option>';
                }

                if (isOpen && activeSellerId > 0) {
                    const tr = await fetch(FC_API + '?action=thread&seller_id=' + encodeURIComponent(activeSellerId), { cache: 'no-store' });
                    const td = await tr.json();
                    if (tr.ok && td.ok) renderMsgs(td.messages || []);
                }
            } else {
                const res = await fetch(FC_API + '?action=chat_list' + (isOpen ? '&mark_read=1' : ''), { cache: 'no-store' });
                const d = await res.json();
                if (!res.ok || !d.ok) return;

                const msgs = d.messages || [];
                const bcs  = d.broadcasts || [];
                const unr  = Number(d.unread_total || 0);
                updateBadge(isOpen ? 0 : unr);

                const topMsg = msgs.length ? msgs[msgs.length - 1] : null;
                const topBc  = bcs.length ? bcs[0] : null;

                if (lastMsgId > 0 && topMsg && Number(topMsg.id) > lastMsgId && topMsg.sender_role === 'admin') {
                    pushDeviceNotif('💬 Balasan dari Admin', topMsg.message || 'Pesan baru');
                }
                if (lastBcId > 0 && topBc && Number(topBc.id) > lastBcId) {
                    pushDeviceNotif('📢 Pengumuman Admin', topBc.message || 'Broadcast baru');
                }
                if (topMsg) lastMsgId = Math.max(lastMsgId, Number(topMsg.id));
                if (topBc)  lastBcId  = Math.max(lastBcId, Number(topBc.id));

                const bcBox = document.getElementById('fc-bc-box');
                if (bcBox) {
                    if (bcs.length) {
                        bcBox.classList.add('show');
                        bcBox.innerHTML = bcs.slice(0, 3).map(function (b) {
                            return '<div class="fc-bc-item"><b>📢 ' + esc(b.sender_name || 'Admin') + '</b> <span style="color:#64748b;">(' + esc(b.created_at) + ')</span><br>' + esc(b.message) + '</div>';
                        }).join('');
                    } else {
                        bcBox.classList.remove('show');
                    }
                }
                if (isOpen || fromOpen) {
                    renderMsgs(msgs);
                }
            }
        } catch (e) {}
    }

    fab.addEventListener('click', function () {
        isOpen = !isOpen;
        panel.classList.toggle('open', isOpen);
        if (isOpen) {
            requestNotifPermission();
            pollChat(true);
            setTimeout(function () { if (input) input.focus(); }, 120);
        }
    });

    closeBtn.addEventListener('click', function () {
        isOpen = false;
        panel.classList.remove('open');
    });

    notifBtn.addEventListener('click', function () {
        requestNotifPermission();
    });

    if (FC_ROLE === 'admin') {
        const sel = document.getElementById('fc-seller-select');
        if (sel) {
            sel.addEventListener('change', function () {
                activeSellerId = Number(sel.value || 0);
                pollChat(true);
            });
        }
        const bcToggle  = document.getElementById('fc-bc-toggle');
        const bcCompose = document.getElementById('fc-bc-compose');
        const bcCancel  = document.getElementById('fc-bc-cancel');
        if (bcToggle && bcCompose) {
            bcToggle.addEventListener('click', function () { bcCompose.classList.toggle('show'); });
        }
        if (bcCancel && bcCompose) {
            bcCancel.addEventListener('click', function () { bcCompose.classList.remove('show'); });
        }
        if (bcCompose) {
            bcCompose.addEventListener('submit', async function (e) {
                e.preventDefault();
                const target = document.getElementById('fc-bc-target').value;
                const msgEl  = document.getElementById('fc-bc-msg');
                const btn    = document.getElementById('fc-bc-send');
                const msg    = (msgEl ? msgEl.value : '').trim();
                if (!msg) return;
                btn.disabled = true;
                try {
                    const res = await fetch(FC_API, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': FC_CSRF },
                        body: JSON.stringify({ action: 'broadcast', csrf_token: FC_CSRF, target_role: target, message: msg })
                    });
                    const d = await res.json();
                    if (!res.ok || !d.ok) throw new Error(d.message || 'Gagal broadcast.');
                    msgEl.value = '';
                    bcCompose.classList.remove('show');
                    alert('Broadcast berhasil dikirim!');
                } catch (err) {
                    alert(err.message || 'Gagal mengirim broadcast.');
                } finally {
                    btn.disabled = false;
                }
            });
        }
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const msg = (input.value || '').trim();
        if (!msg) return;
        if (FC_ROLE === 'admin' && activeSellerId <= 0) {
            alert('Pilih seller terlebih dahulu.');
            return;
        }
        sendBtn.disabled = true;
        try {
            const payload = FC_ROLE === 'admin'
                ? { action: 'reply', csrf_token: FC_CSRF, seller_id: activeSellerId, message: msg }
                : { action: 'chat_send', csrf: FC_CSRF, message: msg };
            const res = await fetch(FC_API + (FC_ROLE === 'seller' ? '?action=chat_send' : ''), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': FC_CSRF },
                body: JSON.stringify(payload)
            });
            const d = await res.json();
            if (!res.ok || !d.ok) throw new Error(d.message || 'Gagal mengirim pesan.');
            input.value = '';
            renderMsgs(d.messages || []);
            if (FC_ROLE === 'admin') pollChat(false);
        } catch (err) {
            alert(err.message || 'Gagal mengirim pesan.');
        } finally {
            sendBtn.disabled = false;
        }
    });

    refreshNotifIcon();
    pollChat(false);
    setInterval(function () { pollChat(false); }, 10000);
})();
</script>

const CFG = window.ADMIN_SETTINGS_CFG || {};
const API_MT = CFG.apiMt || '';
const API_URL = CFG.apiUrl || '';
const isDark  = () => $('body').hasClass('dark');

/* ---------- THEME ---------- */
function toggleTheme() {
    const next = isDark() ? 'light' : 'dark';
    localStorage.setItem('theme', next);
    $('body').toggleClass('dark', next === 'dark');
}
if (localStorage.getItem('theme') === 'dark') $('body').addClass('dark');

/* ---------- SIDEBAR ---------- */
function openSidebar()  { $('#sidebar').addClass('open');    $('#backdrop').addClass('show'); }
function closeSidebar() { $('#sidebar').removeClass('open'); $('#backdrop').removeClass('show'); }
$(document).on('click', '.nav-item-walet', function () { if (window.innerWidth <= 992) closeSidebar(); });
$(window).on('resize', function () { if (window.innerWidth > 992) closeSidebar(); });

/* ---------- HELPERS ---------- */
function setConn(ok, extra = '') {
    $('#conn-dot').toggleClass('off', !ok);
    $('#conn-text').text(ok ? ('Terhubung' + (extra ? ' · ' + extra : '')) : ('Terputus' + (extra ? ' (' + extra + ')' : '')));
}
function mtAjax(action, data) {
    const payload = typeof data === 'string' ? data + '&action=' + action
                                             : Object.assign({ action }, data || {});
    return $.ajax({ url: API_MT, type: 'POST', dataType: 'json', timeout: 25000, data: payload });
}
function failAlert(name, xhr, status, err) {
    console.error(`${name} GAGAL:`, status, err, 'status=' + xhr.status, xhr.responseText);
    setConn(false);
    let detail = '';
    try {
        const j = xhr.responseJSON || JSON.parse(xhr.responseText || '{}');
        if (j && (j.msg || j.message)) detail = ': ' + (j.msg || j.message);
    } catch (e) {
        if (xhr.responseText) detail = ': ' + xhr.responseText.slice(0, 200);
    }
    Swal.fire('Error', 'Request ' + name + ' gagal (' + (xhr.status || status) + ')' + detail, 'error');
}

/* ---------- CLOCK ---------- */
setInterval(() => $('#clock').text(new Date().toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit' }) + ' WIB'), 1000);
$('#clock').text(new Date().toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit' }) + ' WIB');

/* ---------- PASSWORD TOGGLE ---------- */
function togglePass() {
    const p = $('#passmik');
    p.attr('type', p.attr('type') === 'password' ? 'text' : 'password');
}

/* ---------- PING ---------- */
$('#pingBtn').on('click', function () {
    const host = ($('#ipmik').val() || '').trim();
    const port = $('input[name="port"]').val() || 8728;
    if (!host) return Swal.fire('Error', 'Isi IP MikroTik dulu!', 'warning');

    Swal.fire({ title: 'Sedang Ping...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

    mtAjax('ping', { host, port })
        .done(res => {
            setConn(res.ok);
            Swal.fire({
                icon: res.ok ? 'success' : 'error',
                title: res.ok ? 'Ping OK' : 'Ping Gagal',
                text: res.msg + (res.latency_ms !== undefined ? ` (${res.latency_ms} ms)` : '')
            });
        })
        .fail((xhr, s, e) => failAlert('ping', xhr, s, e));
});

/* ---------- SIMPAN KONFIGURASI ---------- */
$('#formMikrotik').on('submit', function (e) {
    e.preventDefault();
    Swal.fire({ title: 'Menyimpan...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

    mtAjax('save', $(this).serialize())
        .done(res => {
            if (res.id) $('#formMikrotik').attr('data-id', res.id).find('input[name="id"]').val(res.id);
            Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Tersimpan' : 'Gagal', text: res.msg });
        })
        .fail((xhr, s, e) => failAlert('save', xhr, s, e));
});

/* ---------- TEST KIRIM (API) ---------- */
$('#testKirimBtn').on('click', function () {
    const id = $('#formMikrotik').attr('data-id');
    if (!id || id === '0') return Swal.fire('Info', 'Simpan konfigurasi dulu sebelum test kirim.', 'info');

    Swal.fire({ title: 'Mengirim perintah...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

    mtAjax('test_kirim', { id })
        .done(res => {
            setConn(res.ok);
            Swal.fire({
                icon: res.ok ? 'success' : 'error',
                title: res.ok ? 'Test Kirim OK' : 'Test Kirim Gagal',
                html: '<pre class="ping-out ' + (res.ok ? '' : 'err') + '"></pre>'
            });
            if (res.ok) {
                Swal.getHtmlContainer().querySelector('pre').textContent = JSON.stringify(res.data, null, 2);
            } else {
                Swal.getHtmlContainer().querySelector('pre').textContent = res.msg;
            }
        })
        .fail((xhr, s, e) => failAlert('test_kirim', xhr, s, e));
});

/* ---------- UPDATE ADMIN ---------- */
$('#formAdmin').on('submit', function (e) {
    e.preventDefault();
    Swal.fire({ title: 'Memperbarui akun...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('update_admin', $(this).serialize())
        .done(res => {
            if (res.ok) $('input[name="adminpass"]').val('');
            Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Berhasil' : 'Gagal', text: res.msg });
        })
        .fail((xhr, s, e) => failAlert('update_admin', xhr, s, e));
});

/* ---------- SIMPAN & TEST TELEGRAM ---------- */
$('#formTelegram').on('submit', function (e) {
    e.preventDefault();
    Swal.fire({ title: 'Menyimpan Telegram...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('save_telegram', $(this).serialize())
        .done(res => Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Tersimpan' : 'Gagal', text: res.msg }))
        .fail((xhr, s, e) => failAlert('save_telegram', xhr, s, e));
});

function testTelegram() {
    const teletoken        = ($('#teletoken').val() || '').trim();
    const chat_id          = ($('#telechatid').val() || '').trim();
    const telegram_api_url = ($('#teleapiurl').val() || '').trim();
    Swal.fire({ title: 'Mengirim pesan test...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('test_telegram', { teletoken, chat_id, telegram_api_url })
        .done(res => Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Telegram OK' : 'Telegram Gagal', text: res.msg }))
        .fail((xhr, s, e) => failAlert('test_telegram', xhr, s, e));
}

function updateBotModeBadge(mode) {
    const el = document.getElementById('botModeBadge');
    if (el) {
        el.textContent = mode === 'polling' ? 'Mode: Long-Polling' : 'Mode: Webhook';
    }
}

function setBotWebhook() {
    const teletoken        = ($('#teletoken').val() || '').trim();
    const telegram_api_url = ($('#teleapiurl').val() || '').trim();
    const webhook_url      = ($('#botWebhookUrl').val() || '').trim();
    Swal.fire({ title: 'Mengaktifkan Webhook...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('bot_set_webhook', { teletoken, telegram_api_url, webhook_url })
        .done(res => {
            if (res.ok) updateBotModeBadge('webhook');
            Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Webhook Aktif' : 'Gagal Set Webhook', text: res.msg });
        })
        .fail((xhr, s, e) => failAlert('bot_set_webhook', xhr, s, e));
}

function disableBotWebhook() {
    const teletoken        = ($('#teletoken').val() || '').trim();
    const telegram_api_url = ($('#teleapiurl').val() || '').trim();
    Swal.fire({ title: 'Menghapus Webhook...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('bot_delete_webhook', { teletoken, telegram_api_url })
        .done(res => {
            if (res.ok) updateBotModeBadge('polling');
            Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Mode Long-Polling Siap' : 'Gagal Hapus Webhook', text: res.msg });
        })
        .fail((xhr, s, e) => failAlert('bot_delete_webhook', xhr, s, e));
}

function checkBotStatus() {
    const teletoken        = ($('#teletoken').val() || '').trim();
    const telegram_api_url = ($('#teleapiurl').val() || '').trim();
    Swal.fire({ title: 'Memeriksa status bot...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('bot_webhook_info', { teletoken, telegram_api_url })
        .done(res => {
            if (res.ok && res.mode) updateBotModeBadge(res.mode);
            if (res.ok) {
                const html = `<div style="text-align:left;font-size:.86rem;line-height:1.7;">
                    <b>Bot:</b> ${res.bot || '-'}<br>
                    <b>Mode Aktif:</b> ${res.mode_label || '-'}<br>
                    <b>Webhook URL:</b> <code>${res.url || '(kosong / long-polling)'}</code><br>
                    <b>Pending Updates:</b> ${res.pending ?? 0}<br>
                    ${res.last_error ? `<b>Last Error:</b> <span style="color:#ef4444;">${res.last_error}</span>` : '<b>Error Terakhir:</b> Tidak ada ✅'}
                </div>`;
                Swal.fire({ icon: 'info', title: 'Status Bot Telegram', html });
            } else {
                Swal.fire({ icon: 'error', title: 'Gagal Cek Status', text: res.msg });
            }
        })
        .fail((xhr, s, e) => failAlert('bot_webhook_info', xhr, s, e));
}

/* ---------- SIMPAN & TEST WA BOT / EMAIL ---------- */
$('#formNotifChannel').on('submit', function (e) {
    e.preventDefault();
    Swal.fire({ title: 'Menyimpan WA Bot & Email...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('save_notif_channel', $(this).serialize())
        .done(res => Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Tersimpan' : 'Gagal', text: res.msg }))
        .fail((xhr, s, e) => failAlert('save_notif_channel', xhr, s, e));
});

function testWaBot() {
    const wa_bot_url   = ($('#notifWaUrl').val() || '').trim();
    const wa_bot_token = ($('#notifWaTok').val() || '').trim();
    const wa_admin     = ($('#notifWa').val() || '').trim();
    Swal.fire({ title: 'Mengirim test WA Bot...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('test_wa_bot', { wa_bot_url, wa_bot_token, wa_admin })
        .done(res => Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'WA Bot OK' : 'WA Bot Gagal', text: res.msg }))
        .fail((xhr, s, e) => failAlert('test_wa_bot', xhr, s, e));
}

function testEmailNotif() {
    const admin_email = ($('#notifEmail').val() || '').trim();
    Swal.fire({ title: 'Mengirim test Email...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    mtAjax('test_email', { admin_email })
        .done(res => Swal.fire({ icon: res.ok ? 'success' : 'error', title: res.ok ? 'Email OK' : 'Email Gagal', text: res.msg }))
        .fail((xhr, s, e) => failAlert('test_email', xhr, s, e));
}

/* ---------- DETEKSI IP LOKAL / PUBLIK / DOMAIN ---------- */
function updateIpScopeBadge() {
    const el = document.getElementById('ipScopeBadge');
    if (!el) return;
    let v = ($('#ipmik').val() || '').trim().replace(/^https?:\/\//i, '').split('/')[0].split(':')[0];
    if (!v) {
        el.className = 'badge badge-secondary';
        el.textContent = 'Belum diisi';
        return;
    }
    const ipv4 = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(v);
    if (ipv4) {
        const a = Number(ipv4[1]), b = Number(ipv4[2]);
        const isPriv = (a === 10) || (a === 127) || (a === 192 && b === 168) || (a === 172 && b >= 16 && b <= 31) || (a === 100 && b >= 64 && b <= 127);
        if (isPriv) {
            el.className = 'badge badge-info';
            el.textContent = '🏠 IP Lokal / VPN';
        } else {
            el.className = 'badge badge-success';
            el.textContent = '🌐 IP Publik';
        }
    } else {
        el.className = 'badge badge-primary';
        el.textContent = '🔗 Domain / DDNS';
    }
}
$('#ipmik').on('input change', updateIpScopeBadge);

/* ---------- MASUK DASHBOARD (KONEK HOME) ---------- */
function goHome() {
    Swal.fire({ title: 'Menghubungkan...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

    mtAjax('konek_home')
        .done(res => {
            if (res.ok) {
                setConn(true);
                window.location.href = CFG.homeUrl || '';
            } else {
                setConn(false);
                Swal.fire({ icon: 'error', title: 'Koneksi Gagal', text: res.msg });
            }
        })
        .fail((xhr, s, e) => failAlert('konek_home', xhr, s, e));
}
/* ---------- CEK STATUS KONEKSI OTOMATIS SAAT HALAMAN DIBUKA ---------- */
$(function () {
    updateIpScopeBadge();
    const host = ($('#ipmik').val() || '').trim();
    const port = $('input[name="port"]').val() || 8728;
    if (!host) {
        setConn(false, 'Host kosong');
        return;
    }
    mtAjax('ping', { host, port })
        .done(res => {
            if (res && res.ok) {
                setConn(true, res.latency_ms !== undefined ? `${res.latency_ms} ms` : '');
            } else {
                setConn(false, (res && res.msg) ? res.msg : 'Offline');
            }
        })
        .fail((xhr) => setConn(false, 'HTTP ' + (xhr.status || 'err')));
});

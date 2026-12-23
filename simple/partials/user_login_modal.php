<?php
/**
 * ==========================================================================
 * user_login_modal.php — Modal Info Perangkat (HP/PC), IP, Lokasi & Riwayat Login
 * Path                 : simple/partials/user_login_modal.php
 * ==========================================================================
 */

declare(strict_types=1);

$loginInfoApiUrl = defined('URL_API_USER_LOGIN') ? URL_API_USER_LOGIN : (defined('BASE_URL') ? BASE_URL . '/rpc/user-login-info' : '/simple/rpc/user-login-info');
?>
<div class="modal fade" id="userLoginInfoModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
        <div class="modal-content" style="border-radius:16px;overflow:hidden;border:0;box-shadow:0 20px 50px rgba(15,23,42,.3);">
            <div class="modal-header bg-dark text-white py-3">
                <h6 class="modal-title font-weight-bold mb-0" id="uliModalTitle">📱 Informasi Login &amp; Perangkat</h6>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Tutup"><span>&times;</span></button>
            </div>
            <div class="modal-body" id="uliModalBody" style="background:#f8fafc;">
                <div class="text-center py-4 text-muted">Memuat informasi...</div>
            </div>
            <div class="modal-footer bg-white py-2">
                <button type="button" class="btn btn-secondary btn-sm font-weight-bold" data-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const ULI_API = <?= json_encode($loginInfoApiUrl, JSON_UNESCAPED_SLASHES) ?>;

    function uliEsc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
        });
    }

    function uliRp(n) {
        return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
    }

    function roleBadge(u) {
        const r = String(u.role || '');
        if (r === 'admin') {
            const isSa = Number(u.is_superadmin || 0) === 1 || Number(u.router_id || 0) === 0;
            return isSa
                ? '<span class="badge badge-warning">👑 Super Admin</span>'
                : '<span class="badge badge-primary">🛡️ Admin Router</span>';
        }
        if (r === 'teknisi') return '<span class="badge badge-info">🛠️ Teknisi / User</span>';
        return '<span class="badge badge-success">🏪 Seller</span>';
    }

    window.openUserLoginInfo = async function (userId) {
        const modal = $('#userLoginInfoModal');
        const title = document.getElementById('uliModalTitle');
        const body  = document.getElementById('uliModalBody');

        title.textContent = '📱 Informasi Login & Perangkat';
        body.innerHTML = '<div class="text-center py-4 text-muted"><div class="spinner-border spinner-border-sm mr-2"></div>Memuat informasi...</div>';
        modal.modal('show');

        try {
            const res = await fetch(ULI_API + '?user_id=' + encodeURIComponent(userId), { cache: 'no-store' });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error((data && data.message) || 'Gagal memuat informasi user.');
            }

            const u = data.user || {};
            const latest = data.latest || null;
            const history = Array.isArray(data.history) ? data.history : [];
            const isActive = Number(u.is_active || 0) === 1;
            const routerLabel = (u.router_brand || u.router_name || '').replace(/@/g, '');

            title.textContent = '📱 Info Akun: ' + (u.username || '-');

            let html = '';

            // 1. Profil Akun
            html += '<div class="card border-0 shadow-sm mb-3" style="border-radius:12px;">';
            html += '<div class="card-body py-3">';
            html += '<div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:8px;">';
            html += '<div><h5 class="mb-0 font-weight-bold">' + uliEsc(u.username) + ' <small class="text-muted">#' + uliEsc(u.id) + '</small></h5></div>';
            html += '<div class="d-flex flex-wrap" style="gap:5px;">' + roleBadge(u) + ' ' + (isActive ? '<span class="badge badge-success">Aktif</span>' : '<span class="badge badge-secondary">Nonaktif</span>') + '</div>';
            html += '</div>';

            html += '<div class="row small">';
            html += '<div class="col-sm-6 mb-1"><b>📞 No. WA:</b> ' + uliEsc(u.phone || '-') + '</div>';
            html += '<div class="col-sm-6 mb-1"><b>✈️ Telegram:</b> ' + uliEsc(u.telegram || '-') + (u.chat_id ? ' (ID: <code>' + uliEsc(u.chat_id) + '</code>)' : '') + '</div>';
            html += '<div class="col-sm-6 mb-1"><b>🛰️ Router / Brand:</b> ' + (routerLabel ? uliEsc(routerLabel) + (u.router_host ? ' <span class="text-muted">(' + uliEsc(u.router_host) + ')</span>' : '') : 'Semua Router') + '</div>';
            html += '<div class="col-sm-6 mb-1"><b>📅 Terdaftar:</b> ' + uliEsc(u.created_at || '-') + '</div>';
            if (String(u.role) === 'seller') {
                html += '<div class="col-sm-6 mb-1"><b>💰 Saldo Seller:</b> <span class="font-weight-bold text-success">' + uliEsc(uliRp(u.balance)) + '</span></div>';
            }
            html += '<div class="col-sm-6 mb-1"><b>🔐 Total Login Tercatat:</b> <b>' + uliEsc(data.login_count || 0) + 'x</b></div>';
            html += '</div>';
            html += '</div></div>';

            // 2. Detail Login Terakhir
            html += '<div class="card border-0 shadow-sm mb-3" style="border-radius:12px;">';
            html += '<div class="card-header bg-white font-weight-bold py-2">📡 Detail Login Terakhir</div>';
            html += '<div class="card-body py-3">';
            if (!latest) {
                html += '<div class="text-muted small">Belum ada riwayat login tercatat untuk akun ini (akan otomatis tercatat saat akun login berikutnya).</div>';
            } else {
                const hasCoords = latest.latitude !== null && latest.longitude !== null && latest.latitude !== '' && latest.longitude !== '';
                const mapLink = hasCoords
                    ? 'https://www.google.com/maps?q=' + encodeURIComponent(latest.latitude + ',' + latest.longitude)
                    : '';

                html += '<div class="row small">';
                html += '<div class="col-md-6 mb-2"><div class="p-2 bg-light rounded border h-100">'
                     +  '<div class="text-muted font-weight-bold" style="font-size:11px;">📱 PERANGKAT / HP</div>'
                     +  '<div class="font-weight-bold" style="font-size:14px;">' + uliEsc(latest.device_name || '-') + '</div>'
                     +  '<div class="text-muted">' + uliEsc(latest.device_type || '-') + ' · ' + uliEsc(latest.os_name || '-') + '</div>'
                     +  '<div>Browser/App: <b>' + uliEsc(latest.browser || '-') + '</b></div>'
                     +  '</div></div>';

                html += '<div class="col-md-6 mb-2"><div class="p-2 bg-light rounded border h-100">'
                     +  '<div class="text-muted font-weight-bold" style="font-size:11px;">🌐 IP &amp; LOKASI</div>'
                     +  '<div class="font-weight-bold" style="font-size:14px;"><code>' + uliEsc(latest.ip_address || '-') + '</code></div>'
                     +  '<div>📍 ' + uliEsc(latest.location || '-') + '</div>'
                     +  '<div class="text-muted">ISP: ' + uliEsc(latest.isp || '-') + '</div>'
                     +  (mapLink ? '<div class="mt-1"><a href="' + mapLink + '" target="_blank" rel="noopener" class="btn btn-xs btn-outline-primary btn-sm py-0 px-2">🗺️ Buka Google Maps</a></div>' : '')
                     +  '</div></div>';
                html += '</div>';

                html += '<div class="d-flex flex-wrap justify-content-between align-items-center small text-muted mt-1" style="gap:6px;">';
                html += '<span>🕒 Login terakhir: <b class="text-dark">' + uliEsc(latest.logged_in_at || '-') + ' WIB</b></span>';
                html += '<span>Router saat login: <span class="badge badge-' + (latest.router_status === 'online' ? 'success' : 'secondary') + '">' + uliEsc(latest.router_status || '-') + '</span></span>';
                html += '</div>';

                if (latest.user_agent) {
                    html += '<div class="mt-2 p-2 bg-white border rounded" style="font-size:11px;word-break:break-all;color:#475569;"><b>User-Agent:</b> ' + uliEsc(latest.user_agent) + '</div>';
                }
            }
            html += '</div></div>';

            // 3. Riwayat 10 Login Terakhir
            if (history.length > 0) {
                html += '<div class="card border-0 shadow-sm" style="border-radius:12px;overflow:hidden;">';
                html += '<div class="card-header bg-white font-weight-bold py-2">🕒 Riwayat Login (' + history.length + ' Terakhir)</div>';
                html += '<div class="table-responsive"><table class="table table-sm table-hover mb-0 small">';
                html += '<thead class="thead-light"><tr><th>Waktu (WIB)</th><th>Perangkat / HP</th><th>IP</th><th>Lokasi</th></tr></thead><tbody>';
                history.forEach(function (h) {
                    html += '<tr>'
                         +  '<td class="text-nowrap">' + uliEsc(h.logged_in_at) + '</td>'
                         +  '<td><b>' + uliEsc(h.device_name || '-') + '</b><br><span class="text-muted">' + uliEsc(h.os_name || '') + (h.browser ? ' · ' + uliEsc(h.browser) : '') + '</span></td>'
                         +  '<td><code>' + uliEsc(h.ip_address || '-') + '</code></td>'
                         +  '<td>' + uliEsc(h.location || '-') + '</td>'
                         +  '</tr>';
                });
                html += '</tbody></table></div></div>';
            }

            body.innerHTML = html;
        } catch (err) {
            body.innerHTML = '<div class="alert alert-danger mb-0">' + uliEsc(err.message || 'Terjadi kesalahan.') + '</div>';
        }
    };
})();
</script>

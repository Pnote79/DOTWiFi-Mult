<?php
/**
 * Shared popup modal for PPPoE & Static device details (PPPoE user/pass, WiFi, ONT RX Power, Router Creds)
 */
$ddEndpoint = defined('URL_API_DEVICE_DETAIL') ? URL_API_DEVICE_DETAIL : (BASE_URL . '/rpc/device-detail');
$ddSocksUrl = defined('URL_API_SOCKS_PROXY')   ? URL_API_SOCKS_PROXY   : (BASE_URL . '/rpc/socks-proxy');
?>
<style>
.dd-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.55);backdrop-filter:blur(3px);z-index:9999;display:none;align-items:center;justify-content:center;padding:16px}
.dd-backdrop.open{display:flex}
.dd-modal{background:#fff;color:#0f172a;border-radius:16px;width:100%;max-width:560px;max-height:90vh;overflow-y:auto;box-shadow:0 24px 60px rgba(15,23,42,.3);border:1px solid #e2e8f0}
.dd-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:15px 18px;border-bottom:1px solid #e2e8f0;position:sticky;top:0;background:#fff;z-index:2}
.dd-title{margin:0;font-size:16.5px;font-weight:800;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.dd-sub{font-size:12px;color:#64748b;margin-top:2px}
.dd-close{background:#f1f5f9;border:none;border-radius:8px;width:30px;height:30px;font-size:18px;cursor:pointer;color:#475569}
.dd-body{padding:15px 18px;display:flex;flex-direction:column;gap:12px}
.dd-section{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px}
.dd-sec-title{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:#475569;margin-bottom:8px;display:flex;align-items:center;justify-content:space-between}
.dd-grid2{display:grid;grid-template-columns:1fr 1fr;gap:8px}
@media(max-width:480px){.dd-grid2{grid-template-columns:1fr}}
.dd-field label{display:block;font-size:10.5px;font-weight:700;color:#64748b;margin-bottom:3px}
.dd-input-row{display:flex;gap:5px}
.dd-input{width:100%;border:1px solid #cbd5e1;background:#fff;border-radius:8px;padding:6px 9px;font-size:12.5px;color:#0f172a}
.dd-mini-btn{border:1px solid #cbd5e1;background:#fff;border-radius:8px;padding:5px 8px;font-size:11.5px;cursor:pointer;white-space:nowrap}
.dd-mini-btn:hover{background:#eff6ff;border-color:#93c5fd}
.dd-badge{font-size:10px;padding:2px 7px;border-radius:999px;font-weight:700;background:#e2e8f0;color:#334155}
.dd-badge.ok{background:#dcfce7;color:#166534}
.dd-badge.warn{background:#fef3c7;color:#92400e}
.dd-badge.err{background:#fee2e2;color:#991b1b}
.dd-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:12px 18px;border-top:1px solid #e2e8f0;background:#f8fafc;border-radius:0 0 16px 16px;flex-wrap:wrap}
.dd-btn{border:1px solid #cbd5e1;background:#fff;color:#0f172a;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;text-decoration:none}
.dd-btn.primary{background:#2563eb;border-color:#2563eb;color:#fff}
.dd-msg{font-size:12px;padding:7px 10px;border-radius:8px;display:none}
.dd-msg.ok{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;display:block}
.dd-msg.err{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;display:block}
.u-name{cursor:pointer}
.u-name:hover{color:#2563eb;text-decoration:underline}
</style>

<div id="deviceDetailModal" class="dd-backdrop" role="dialog" aria-modal="true" onclick="if(event.target===this)closeDeviceDetailModal()">
    <div class="dd-modal">
        <div class="dd-head">
            <div>
                <h3 class="dd-title">
                    <span id="ddTitle">Detail Perangkat</span>
                    <span class="dd-badge" id="ddTypeBadge">PPPoE</span>
                </h3>
                <div class="dd-sub" id="ddSub">Memuat di background...</div>
            </div>
            <button type="button" class="dd-close" onclick="closeDeviceDetailModal()">&times;</button>
        </div>
        <div class="dd-body">
            <div class="dd-msg" id="ddMsg"></div>

            <!-- INFO PPPOE -->
            <div class="dd-section" id="ddPppoeSec">
                <div class="dd-sec-title"><span>🔐 Akun PPPoE (MikroTik)</span><span class="dd-badge" id="ddProfile">-</span></div>
                <div class="dd-grid2">
                    <div class="dd-field">
                        <label>PPPoE Username</label>
                        <div class="dd-input-row">
                            <input type="text" class="dd-input" id="ddPppoeUser" readonly>
                            <button type="button" class="dd-mini-btn" onclick="ddCopy('ddPppoeUser')">📋</button>
                        </div>
                    </div>
                    <div class="dd-field">
                        <label>PPPoE Password</label>
                        <div class="dd-input-row">
                            <input type="password" class="dd-input" id="ddPppoePass" readonly>
                            <button type="button" class="dd-mini-btn" onclick="ddTogglePwd('ddPppoePass')">👁</button>
                            <button type="button" class="dd-mini-btn" onclick="ddCopy('ddPppoePass')">📋</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- INFO ONT / RX POWER -->
            <div class="dd-section">
                <div class="dd-sec-title">
                    <span>📡 Info ONT &amp; Sinyal Optik</span>
                    <span class="dd-badge" id="ddOntBadge">Mengecek...</span>
                </div>
                <div class="dd-grid2" id="ddOntStats">
                    <div class="dd-field"><label>RX Power</label><div class="dd-input" id="ddRxPower">-</div></div>
                    <div class="dd-field"><label>TX Power</label><div class="dd-input" id="ddTxPower">-</div></div>
                    <div class="dd-field"><label>Model / Vendor</label><div class="dd-input" id="ddOntModel">-</div></div>
                    <div class="dd-field"><label>Serial Number</label><div class="dd-input" id="ddOntSerial">-</div></div>
                </div>
                <div id="ddAcsNote" style="font-size:11px;color:#64748b;margin-top:6px;"></div>
            </div>

            <!-- WIFI & KREDENSIAL ROUTER (MANUAL / DB, DEFAULT admin/admin) -->
            <div class="dd-section">
                <div class="dd-sec-title">
                    <span>📶 WiFi &amp; Kredensial Router</span>
                    <span class="dd-badge" id="ddCredSource">Default</span>
                </div>
                <div class="dd-grid2" style="margin-bottom:8px;">
                    <div class="dd-field">
                        <label>Nama Router / Perangkat</label>
                        <input type="text" class="dd-input" id="ddRouterName" placeholder="Mis. ZTE F609 / TP-Link">
                    </div>
                    <div class="dd-field">
                        <label>IP Address</label>
                        <div class="dd-input-row">
                            <input type="text" class="dd-input" id="ddIp" readonly>
                            <a class="dd-mini-btn" id="ddOpenRouter" href="#" target="_blank" rel="noopener noreferrer" title="Buka Web Router">↗</a>
                        </div>
                    </div>
                </div>
                <div class="dd-grid2" style="margin-bottom:8px;">
                    <div class="dd-field">
                        <label>SSID WiFi</label>
                        <div class="dd-input-row">
                            <input type="text" class="dd-input" id="ddSsid" placeholder="SSID WiFi">
                            <button type="button" class="dd-mini-btn" onclick="ddCopy('ddSsid')">📋</button>
                        </div>
                    </div>
                    <div class="dd-field">
                        <label>Password WiFi</label>
                        <div class="dd-input-row">
                            <input type="password" class="dd-input" id="ddWifiPass" placeholder="Password WiFi">
                            <button type="button" class="dd-mini-btn" onclick="ddTogglePwd('ddWifiPass')">👁</button>
                            <button type="button" class="dd-mini-btn" onclick="ddCopy('ddWifiPass')">📋</button>
                        </div>
                    </div>
                </div>
                <div class="dd-grid2">
                    <div class="dd-field">
                        <label>User Router (Default: admin)</label>
                        <input type="text" class="dd-input" id="ddRouterUser" value="admin">
                    </div>
                    <div class="dd-field">
                        <label>Pass Router (Default: admin)</label>
                        <div class="dd-input-row">
                            <input type="password" class="dd-input" id="ddRouterPass" value="admin">
                            <button type="button" class="dd-mini-btn" onclick="ddTogglePwd('ddRouterPass')">👁</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="dd-foot">
            <button type="button" class="dd-btn" onclick="ddReload()">🔄 Refresh</button>
            <div style="display:flex;gap:8px;">
                <button type="button" class="dd-btn primary" onclick="ddSaveCreds()">💾 Simpan ke DB</button>
                <button type="button" class="dd-btn" onclick="closeDeviceDetailModal()">Tutup</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const DD_URL    = <?= json_encode($ddEndpoint, JSON_UNESCAPED_SLASHES) ?>;
    const SOCKS_URL = <?= json_encode($ddSocksUrl, JSON_UNESCAPED_SLASHES) ?>;
    let ddCur = null;

    window.ddTogglePwd = function (id) {
        const el = document.getElementById(id);
        if (el) el.type = el.type === 'password' ? 'text' : 'password';
    };

    window.ddCopy = function (id) {
        const el = document.getElementById(id);
        if (!el || !el.value) return;
        navigator.clipboard?.writeText(el.value).catch(() => {});
        const msg = document.getElementById('ddMsg');
        msg.className = 'dd-msg ok';
        msg.textContent = '✔ Disalin ke clipboard.';
        setTimeout(() => { if (msg.textContent.includes('Disalin')) msg.className = 'dd-msg'; }, 1500);
    };

    function setRxBadge(rxRaw) {
        const el = document.getElementById('ddRxPower');
        const badge = document.getElementById('ddOntBadge');
        el.textContent = rxRaw ? (rxRaw + (String(rxRaw).includes('dBm') ? '' : ' dBm')) : '-';
        const num = parseFloat(String(rxRaw || '').replace(/[^\d.\-]/g, ''));
        if (!isNaN(num)) {
            if (num >= -24) { badge.className = 'dd-badge ok'; badge.textContent = 'ONT · Bagus'; }
            else if (num >= -27) { badge.className = 'dd-badge warn'; badge.textContent = 'ONT · Sedang'; }
            else { badge.className = 'dd-badge err'; badge.textContent = 'ONT · Lemah'; }
        }
    }

    async function loadDetail() {
        if (!ddCur) return;
        const msg = document.getElementById('ddMsg');
        msg.className = 'dd-msg';
        document.getElementById('ddSub').textContent = 'Mengambil data di background...';
        try {
            const qs = new URLSearchParams({ action: 'get', type: ddCur.type, name: ddCur.name, ip: ddCur.ip });
            const res = await fetch(DD_URL + '?' + qs.toString(), { cache: 'no-store' });
            const d = await res.json();
            if (!d.ok) {
                msg.className = 'dd-msg err';
                msg.textContent = '⚠️ ' + (d.msg || 'Gagal memuat detail.');
                return;
            }
            document.getElementById('ddTitle').textContent = d.router_name || d.name || 'Detail Perangkat';
            document.getElementById('ddTypeBadge').textContent = d.type.toUpperCase();
            document.getElementById('ddSub').textContent = d.name + (d.ip ? ' · ' + d.ip : '');
            document.getElementById('ddIp').value = d.ip || '-';
            const openBtn = document.getElementById('ddOpenRouter');
            if (d.ip && d.ip !== '-') {
                openBtn.href = SOCKS_URL + '?ip=' + encodeURIComponent(d.ip);
                openBtn.title = 'Remote Web Router via SOCKS5 Proxy MikroTik';
                openBtn.style.display = 'inline-block';
            } else {
                openBtn.style.display = 'none';
            }

            const isPppoe = d.type === 'pppoe';
            document.getElementById('ddPppoeSec').style.display = isPppoe ? 'block' : 'none';
            document.getElementById('ddPppoeUser').value = d.pppoe_user || '';
            document.getElementById('ddPppoePass').value = d.pppoe_pass || '';
            document.getElementById('ddProfile').textContent = d.profile || '-';

            document.getElementById('ddRouterName').value = d.router_name || '';
            document.getElementById('ddRouterUser').value = d.router_user || 'admin';
            document.getElementById('ddRouterPass').value = d.router_pass || 'admin';
            document.getElementById('ddCredSource').textContent = d.cred_source === 'database' ? 'Database' : 'Default admin/admin';

            const ont = d.ont || {};
            document.getElementById('ddSsid').value = ont.ssid || '';
            document.getElementById('ddWifiPass').value = ont.wifi_pass || '';
            document.getElementById('ddTxPower').textContent = ont.tx_power ? (ont.tx_power + (String(ont.tx_power).includes('dBm') ? '' : ' dBm')) : '-';
            document.getElementById('ddOntModel').textContent = [ont.vendor, ont.model].filter(Boolean).join(' ') || '-';
            document.getElementById('ddOntSerial').textContent = ont.serial || '-';
            document.getElementById('ddAcsNote').textContent = d.acs_msg || '';

            const badge = document.getElementById('ddOntBadge');
            if (d.is_ont) {
                badge.className = 'dd-badge ok';
                badge.textContent = 'ONT Terdeteksi';
                setRxBadge(ont.rx_power);
            } else {
                badge.className = 'dd-badge';
                badge.textContent = 'Non-ONT / Tidak di ACS';
                document.getElementById('ddRxPower').textContent = '-';
            }
        } catch (e) {
            msg.className = 'dd-msg err';
            msg.textContent = '⚠️ Gagal menghubungi server.';
        }
    }

    window.openDeviceDetailModal = function (el) {
        ddCur = {
            type: el.getAttribute('data-dev-type') || 'pppoe',
            name: el.getAttribute('data-dev-name') || '',
            ip:   el.getAttribute('data-dev-ip') || ''
        };
        document.getElementById('ddTitle').textContent = ddCur.name || 'Detail Perangkat';
        document.getElementById('deviceDetailModal').classList.add('open');
        loadDetail();
    };

    window.ddReload = function () { loadDetail(); };

    window.ddSaveCreds = async function () {
        if (!ddCur) return;
        const msg = document.getElementById('ddMsg');
        const fd = new FormData();
        fd.append('action', 'save_creds');
        fd.append('type', ddCur.type);
        fd.append('name', ddCur.name);
        fd.append('ip', ddCur.ip);
        fd.append('router_name', document.getElementById('ddRouterName').value);
        fd.append('router_user', document.getElementById('ddRouterUser').value || 'admin');
        fd.append('router_pass', document.getElementById('ddRouterPass').value || 'admin');
        fd.append('ssid', document.getElementById('ddSsid').value);
        fd.append('wifi_pass', document.getElementById('ddWifiPass').value);
        try {
            const res = await fetch(DD_URL, { method: 'POST', body: fd });
            const d = await res.json();
            if (d.ok) {
                msg.className = 'dd-msg ok';
                msg.textContent = '✔ ' + (d.msg || 'Tersimpan.');
                document.getElementById('ddCredSource').textContent = 'Database';
            } else {
                msg.className = 'dd-msg err';
                msg.textContent = '⚠️ ' + (d.msg || 'Gagal menyimpan.');
            }
        } catch (e) {
            msg.className = 'dd-msg err';
            msg.textContent = '⚠️ Gagal menghubungi server.';
        }
    };

    window.closeDeviceDetailModal = function () {
        document.getElementById('deviceDetailModal').classList.remove('open');
        ddCur = null;
    };

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && document.getElementById('deviceDetailModal').classList.contains('open')) {
            window.closeDeviceDetailModal();
        }
    });
})();
</script>

<?php
/**
 * ==========================================================================
 * iptv.php — Tab Hiburan IPTV Player (dengan Notifikasi Live PSB/Trouble/Deposit)
 * Path     : simple/app/admin/dashboard/iptv.php (Route: /simple/admin/iptv)
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$pageTitle = 'IPTV Hiburan';
$bodyClass = 'light';
include __DIR__ . '/../../../partials/layout.php';
?>

<style>
.iptv-wrap{padding:16px 20px 32px;max-width:1400px;margin:0 auto}
.iptv-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.iptv-head h1{font-size:20px;font-weight:800;margin:0;display:flex;align-items:center;gap:8px}
.iptv-live-pill{display:inline-flex;align-items:center;gap:6px;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;border-radius:999px;padding:4px 10px;font-size:11.5px;font-weight:700}
.iptv-live-dot{width:8px;height:8px;border-radius:50%;background:#10b981;animation:iptvPulse 1.6s infinite}
@keyframes iptvPulse{0%,100%{opacity:1}50%{opacity:.35}}
.iptv-grid{display:grid;grid-template-columns:1fr 340px;gap:16px}
@media(max-width:980px){.iptv-grid{grid-template-columns:1fr}}
.iptv-player-card{background:#0f172a;border-radius:16px;overflow:hidden;border:1px solid #1e293b;box-shadow:0 12px 30px rgba(15,23,42,.2)}
.iptv-video-box{position:relative;width:100%;aspect-ratio:16/9;background:#020617}
.iptv-video-box video{width:100%;height:100%;display:block;background:#020617}
.iptv-now{padding:12px 16px;color:#e2e8f0;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;border-top:1px solid #1e293b}
.iptv-now-title{font-weight:700;font-size:15px}
.iptv-now-sub{font-size:12px;color:#94a3b8}
.iptv-side{background:#fff;border:1px solid #e2e8f0;border-radius:16px;display:flex;flex-direction:column;overflow:hidden;max-height:680px}
.iptv-side-top{padding:12px;border-bottom:1px solid #e2e8f0;display:flex;flex-direction:column;gap:8px}
.iptv-list{overflow-y:auto;padding:8px;display:flex;flex-direction:column;gap:6px;flex:1}
.iptv-item{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:10px;border:1px solid #e2e8f0;background:#f8fafc;cursor:pointer;text-align:left;width:100%;transition:all .15s}
.iptv-item:hover{background:#eff6ff;border-color:#93c5fd}
.iptv-item.active{background:#1d4ed8;border-color:#1d4ed8;color:#fff}
.iptv-item.active .iptv-item-grp{color:#dbeafe}
.iptv-logo{width:34px;height:34px;border-radius:8px;object-fit:contain;background:#fff;border:1px solid #e2e8f0;flex-shrink:0}
.iptv-item-name{font-size:13px;font-weight:700;line-height:1.25}
.iptv-item-grp{font-size:11px;color:#64748b}
.iptv-toolbar{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:12px 14px;margin-bottom:14px;display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.iptv-input{flex:1;min-width:220px;border:1px solid #cbd5e1;border-radius:9px;padding:7px 11px;font-size:13px}
.iptv-btn{border:1px solid #cbd5e1;background:#fff;color:#0f172a;padding:7px 12px;border-radius:9px;font-size:12.5px;font-weight:700;cursor:pointer;white-space:nowrap}
.iptv-btn.primary{background:#2563eb;border-color:#2563eb;color:#fff}
.iptv-btn:hover{opacity:.92}
.iptv-empty{text-align:center;padding:24px 12px;color:#64748b;font-size:13px}
</style>

<div class="iptv-wrap">
    <div class="iptv-head">
        <h1>📺 IPTV Hiburan</h1>
        <span class="iptv-live-pill" title="Notifikasi PSB, Trouble & Deposit tetap berjalan otomatis saat menonton">
            <span class="iptv-live-dot"></span>
            Notif Live PSB · Error · Deposit Aktif
        </span>
    </div>

    <div class="iptv-toolbar">
        <input type="url" id="iptvM3uUrl" class="iptv-input" placeholder="Tempel URL playlist M3U / M3U8 (disimpan di browser)...">
        <button type="button" class="iptv-btn primary" onclick="iptvLoadUrl()">Muat Playlist</button>
        <label class="iptv-btn" style="margin:0;">
            📁 Upload .m3u
            <input type="file" id="iptvFile" accept=".m3u,.m3u8,.txt" style="display:none;" onchange="iptvLoadFile(this)">
        </label>
        <button type="button" class="iptv-btn" onclick="iptvAddChannelPrompt()">➕ Tambah Channel</button>
        <button type="button" class="iptv-btn" onclick="iptvResetDemo()">↺ Reset</button>
    </div>

    <div class="iptv-toolbar" style="padding:9px 14px;gap:6px;">
        <span style="font-size:12px;font-weight:700;color:#475569;margin-right:4px;">📡 Playlist Cepat:</span>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/countries/id.m3u','🇮🇩 TV Indonesia')">🇮🇩 TV Indonesia</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/languages/ind.m3u','Bahasa Indonesia')">Bahasa ID</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/categories/movies.m3u','Movies')">🎬 Movies</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/categories/news.m3u','News')">📰 News</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/categories/sports.m3u','Sports')">⚽ Sports</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/categories/entertainment.m3u','Entertainment')">🎭 Entertainment</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/categories/kids.m3u','Kids')">🧒 Kids</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/categories/music.m3u','Music')">🎵 Music</button>
        <button type="button" class="iptv-btn" onclick="iptvLoadPreset('https://iptv-org.github.io/iptv/index.m3u','Semua Internasional')">🌍 Semua Inter</button>
    </div>

    <div class="iptv-grid">
        <div class="iptv-player-card">
            <div class="iptv-video-box">
                <video id="iptvVideo" controls playsinline autoplay></video>
            </div>
            <div class="iptv-now">
                <div>
                    <div class="iptv-now-title" id="iptvNowTitle">Pilih channel di sebelah kanan</div>
                    <div class="iptv-now-sub" id="iptvNowSub">Mendukung HLS (.m3u8) dan MP4 · Notifikasi agenda tetap muncul</div>
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="iptv-btn" onclick="iptvTogglePiP()">⧉ PiP</button>
                    <button type="button" class="iptv-btn" onclick="iptvReloadStream()">🔄 Reload</button>
                </div>
            </div>
        </div>

        <aside class="iptv-side">
            <div class="iptv-side-top">
                <input type="search" id="iptvSearch" class="iptv-input" style="min-width:0;width:100%;" placeholder="🔍 Cari channel..." oninput="iptvRenderList()">
                <select id="iptvGroup" class="iptv-input" style="min-width:0;width:100%;" onchange="iptvRenderList()">
                    <option value="">Semua Kategori</option>
                </select>
            </div>
            <div class="iptv-list" id="iptvList"></div>
        </aside>
    </div>
</div>

</div><!-- /#main-content -->

<script src="https://cdn.jsdelivr.net/npm/hls.js@1"></script>
<script>
(function () {
    const STORE_KEY = 'doit_iptv_channels_v1';
    const URL_KEY   = 'doit_iptv_m3u_url_v1';
    const DEMO_CHANNELS = [
        { name: 'Big Buck Bunny (Demo HLS)', group: 'Demo', logo: '', url: 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8' },
        { name: 'Sintel (Demo HLS)', group: 'Demo', logo: '', url: 'https://bitdash-a.akamaihd.net/content/sintel/hls/playlist.m3u8' }
    ];

    let channels = [];
    let currentUrl = '';
    let hls = null;

    function loadStored() {
        try {
            const raw = localStorage.getItem(STORE_KEY);
            channels = raw ? JSON.parse(raw) : DEMO_CHANNELS.slice();
            if (!Array.isArray(channels) || !channels.length) channels = DEMO_CHANNELS.slice();
            const savedUrl = localStorage.getItem(URL_KEY) || '';
            document.getElementById('iptvM3uUrl').value = savedUrl;
        } catch (e) {
            channels = DEMO_CHANNELS.slice();
        }
    }

    function saveStored() {
        try { localStorage.setItem(STORE_KEY, JSON.stringify(channels.slice(0, 1500))); } catch (e) {}
    }

    function parseM3u(text) {
        const lines = String(text || '').split(/\r?\n/);
        const out = [];
        let meta = null;
        for (let i = 0; i < lines.length; i++) {
            const line = lines[i].trim();
            if (!line) continue;
            if (line.startsWith('#EXTINF:')) {
                const nameMatch = line.split(',').slice(1).join(',').trim();
                const grpMatch = line.match(/group-title="([^"]*)"/i);
                const logoMatch = line.match(/tvg-logo="([^"]*)"/i);
                meta = {
                    name: nameMatch || 'Channel',
                    group: grpMatch ? grpMatch[1] : 'Umum',
                    logo: logoMatch ? logoMatch[1] : ''
                };
            } else if (!line.startsWith('#') && /^https?:\/\//i.test(line)) {
                out.push({
                    name: (meta && meta.name) ? meta.name : ('Channel ' + (out.length + 1)),
                    group: (meta && meta.group) ? meta.group : 'Umum',
                    logo: (meta && meta.logo) ? meta.logo : '',
                    url: line
                });
                meta = null;
            }
        }
        return out;
    }

    function rebuildGroups() {
        const sel = document.getElementById('iptvGroup');
        const prev = sel.value;
        const groups = Array.from(new Set(channels.map(c => c.group || 'Umum'))).sort();
        sel.innerHTML = '<option value="">Semua Kategori (' + channels.length + ')</option>' +
            groups.map(g => '<option value="' + g.replace(/"/g, '&quot;') + '">' + g.replace(/</g, '&lt;') + '</option>').join('');
        if (groups.includes(prev)) sel.value = prev;
    }

    window.iptvRenderList = function () {
        const q = (document.getElementById('iptvSearch').value || '').trim().toLowerCase();
        const grp = document.getElementById('iptvGroup').value || '';
        const listEl = document.getElementById('iptvList');
        const filtered = channels.filter(c => {
            if (grp && (c.group || 'Umum') !== grp) return false;
            if (q && !(c.name || '').toLowerCase().includes(q) && !(c.group || '').toLowerCase().includes(q)) return false;
            return true;
        });
        if (!filtered.length) {
            listEl.innerHTML = '<div class="iptv-empty">Tidak ada channel cocok.</div>';
            return;
        }
        listEl.innerHTML = '';
        filtered.slice(0, 300).forEach(ch => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'iptv-item' + (ch.url === currentUrl ? ' active' : '');
            btn.onclick = () => playChannel(ch);
            const imgHtml = ch.logo ? '<img class="iptv-logo" src="' + ch.logo.replace(/"/g, '&quot;') + '" alt="" onerror="this.style.display=\'none\'">' : '<div class="iptv-logo" style="display:flex;align-items:center;justify-content:center;font-size:15px;">📺</div>';
            btn.innerHTML = imgHtml +
                '<div style="min-width:0;flex:1;">' +
                    '<div class="iptv-item-name">' + (ch.name || 'Channel').replace(/</g, '&lt;') + '</div>' +
                    '<div class="iptv-item-grp">' + (ch.group || 'Umum').replace(/</g, '&lt;') + '</div>' +
                '</div>';
            listEl.appendChild(btn);
        });
    };

    function playChannel(ch) {
        if (!ch || !ch.url) return;
        currentUrl = ch.url;
        const video = document.getElementById('iptvVideo');
        document.getElementById('iptvNowTitle').textContent = ch.name || 'Live Stream';
        document.getElementById('iptvNowSub').textContent = (ch.group || 'Umum') + ' · Notifikasi PSB/Error/Deposit tetap aktif';

        if (hls) { hls.destroy(); hls = null; }

        if (/\.m3u8(\?|$)/i.test(ch.url) && window.Hls && Hls.isSupported()) {
            hls = new Hls({ enableWorker: true });
            hls.loadSource(ch.url);
            hls.attachMedia(video);
            hls.on(Hls.Events.MANIFEST_PARSED, function () {
                video.play().catch(function () {});
            });
        } else {
            video.src = ch.url;
            video.play().catch(function () {});
        }
        window.iptvRenderList();
    }

    window.iptvReloadStream = function () {
        const ch = channels.find(c => c.url === currentUrl);
        if (ch) playChannel(ch);
    };

    window.iptvTogglePiP = async function () {
        const video = document.getElementById('iptvVideo');
        try {
            if (document.pictureInPictureElement) await document.exitPictureInPicture();
            else if (video.requestPictureInPicture) await video.requestPictureInPicture();
        } catch (e) {}
    };

    window.iptvLoadUrl = async function () {
        const url = (document.getElementById('iptvM3uUrl').value || '').trim();
        if (!url) return alert('Masukkan URL playlist M3U / M3U8 terlebih dahulu.');
        try {
            const res = await fetch(url);
            const text = await res.text();
            const parsed = parseM3u(text);
            if (!parsed.length) return alert('Playlist kosong atau format M3U tidak terbaca (pastikan URL mengizinkan CORS).');
            channels = parsed;
            localStorage.setItem(URL_KEY, url);
            saveStored();
            rebuildGroups();
            window.iptvRenderList();
            playChannel(channels[0]);
        } catch (e) {
            alert('Gagal memuat playlist dari URL (mungkin diblokir CORS). Anda bisa mengunduh file .m3u lalu gunakan tombol Upload .m3u.');
        }
    };

    window.iptvLoadFile = function (input) {
        const file = input && input.files && input.files[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = function () {
            const parsed = parseM3u(reader.result);
            if (!parsed.length) return alert('File tidak berisi daftar channel M3U yang valid.');
            channels = parsed;
            saveStored();
            rebuildGroups();
            window.iptvRenderList();
            playChannel(channels[0]);
        };
        reader.readAsText(file);
    };

    window.iptvAddChannelPrompt = function () {
        const name = prompt('Nama channel:');
        if (!name) return;
        const url = prompt('URL stream (.m3u8 atau .mp4):');
        if (!url) return;
        const group = prompt('Kategori (opsional):', 'Favorit') || 'Favorit';
        channels.unshift({ name: name.trim(), url: url.trim(), group: group.trim(), logo: '' });
        saveStored();
        rebuildGroups();
        window.iptvRenderList();
        playChannel(channels[0]);
    };

    window.iptvResetDemo = function () {
        if (!confirm('Reset daftar channel ke default?')) return;
        channels = DEMO_CHANNELS.slice();
        localStorage.removeItem(URL_KEY);
        document.getElementById('iptvM3uUrl').value = '';
        saveStored();
        rebuildGroups();
        window.iptvRenderList();
    };

    window.iptvLoadPreset = function (url, label) {
        document.getElementById('iptvM3uUrl').value = url;
        document.getElementById('iptvNowTitle').textContent = 'Memuat ' + (label || 'playlist') + '...';
        document.getElementById('iptvNowSub').textContent = url;
        window.iptvLoadUrl();
    };

    loadStored();
    rebuildGroups();
    window.iptvRenderList();
    if (!localStorage.getItem(STORE_KEY)) {
        window.iptvLoadPreset('https://iptv-org.github.io/iptv/countries/id.m3u', '🇮🇩 TV Indonesia');
    }
})();
</script>
</body>
</html>

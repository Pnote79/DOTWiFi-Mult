/* ============================================================
   app.js - Logika Dashboard KWHotspot
   Dependensi: jQuery, Chart.js, Bootstrap (collapse)
   Konfigurasi: window.APP_CONFIG.sessionsUrl (dari home.php)
   ============================================================ */
(function ($) {
    'use strict';

    const SESSIONS_URL = window.APP_CONFIG.sessionsUrl;

    /* ---------- STATE ---------- */
    let currentIface = 'vlan1-INTERNET';
    let allLogs      = [];
    let rxHistory    = [];
    let txHistory    = [];
    let peakBps      = 0;
    let trafficChart = null;

    /* ============================================================
       HELPERS
       ============================================================ */
    function formatRupiah(n) {
        return 'Rp ' + String(n || 0).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function formatBps(bps) {
        bps = Number(bps) || 0;
        if (bps >= 1e9) return (bps / 1e9).toFixed(2) + ' Gbps';
        if (bps >= 1e6) return (bps / 1e6).toFixed(2) + ' Mbps';
        if (bps >= 1e3) return (bps / 1e3).toFixed(2) + ' Kbps';
        return bps + ' bps';
    }

    function formatUptime(uptime) {
        if (!uptime || uptime === '-') return '-';
        const w = parseInt((uptime.match(/(\d+)w/) || [0, 0])[1], 10);
        const d = parseInt((uptime.match(/(\d+)d/) || [0, 0])[1], 10);
        const h = parseInt((uptime.match(/(\d+)h/) || [0, 0])[1], 10);
        return `${(w * 7) + d} hari ${h} jam`;
    }

    function escapeHtml(s) {
        return $('<div>').text(s).html();
    }

    function ringColor(pct, color) {
        return `conic-gradient(${color} ${pct}%, var(--border) ${pct}%)`;
    }

    function setConn(ok) {
        $('#conn-dot').toggleClass('off', !ok);
        $('#conn-text').text(ok ? 'Terhubung' : 'Terputus');
    }

    function logError(name, xhr, status, err) {
        console.error(`? ${name} GAGAL:`, status, err, 'status=' + xhr.status, xhr.responseText);
        setConn(false);
    }

    /* ============================================================
       THEME
       ============================================================ */
    function initTheme() {
        if (localStorage.getItem('theme') === 'dark') $('body').addClass('dark');
    }

    function toggleTheme() {
        const next = $('body').hasClass('dark') ? 'light' : 'dark';
        localStorage.setItem('theme', next);
        location.reload();
    }

    /* ============================================================
       SIDEBAR (mobile drawer)
       ============================================================ */
    function openSidebar() {
        $('#sidebar').addClass('open');
        $('#backdrop').addClass('show');
    }

    function closeSidebar() {
        $('#sidebar').removeClass('open');
        $('#backdrop').removeClass('show');
    }

    function initSidebar() {
        $('#btnHamburger').on('click', openSidebar);
        $('#backdrop').on('click', closeSidebar);

        $(document).on('click', '.nav-item-walet', function () {
            if (window.innerWidth <= 992) closeSidebar();
        });

        $(window).on('resize', function () {
            if (window.innerWidth > 992) closeSidebar();
        });
    }

    /* ============================================================
       CLOCK
       ============================================================ */
    function initClock() {
        setInterval(() => {
            $('#clock').text(new Date().toLocaleTimeString('id-ID'));
        }, 1000);
    }

    /* ============================================================
       CHART
       ============================================================ */
    function initChart() {
        const canvas = document.getElementById('trafficChart');
        if (!canvas || typeof Chart === 'undefined') return;

        const isDark  = $('body').hasClass('dark');
        const grid    = isDark ? '#2c2c2c' : '#e5e9ef';
        const tick    = isDark ? '#a0a0a0' : '#5f6b7a';
        const rxColor = isDark ? '#ef5350' : '#e53935';
        const txColor = isDark ? '#66bb6a' : '#43a047';

        trafficChart = new Chart(canvas.getContext('2d'), {
            type: 'line',
            data: {
                labels: [],
                datasets: [
                    { label: 'RX (Down)', data: [], borderColor: rxColor, backgroundColor: 'rgba(229,57,53,.12)', borderWidth: 2, fill: true, tension: .4 },
                    { label: 'TX (Up)',   data: [], borderColor: txColor, backgroundColor: 'rgba(67,160,71,.12)', borderWidth: 2, fill: true, tension: .4 }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                elements: { point: { radius: 0 } },
                interaction: { mode: 'index', intersect: false },
                scales: {
                    y: {
                        beginAtZero: true,
                        grid: { color: grid },
                        ticks: { color: tick, font: { size: 10 }, callback: v => formatBps(v) }
                    },
                    x: {
                        grid: { display: false },
                        ticks: { color: tick, font: { size: 10 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 6 }
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: c => `${c.dataset.label}: ${formatBps(c.parsed.y)}` } }
                }
            }
        });
    }

    function changeInterface() {
        currentIface = $('#interfaceSelect').val();
        rxHistory = [];
        txHistory = [];
        peakBps   = 0;

        if (trafficChart) {
            trafficChart.data.labels = [];
            trafficChart.data.datasets[0].data = [];
            trafficChart.data.datasets[1].data = [];
            trafficChart.update();
        }
        updateTrafficStats();
    }

    function updateTrafficStats() {
        const avg = arr => arr.length ? arr.reduce((a, b) => a + b, 0) / arr.length : 0;
        $('#avg-rx').text(formatBps(avg(rxHistory)));
        $('#avg-tx').text(formatBps(avg(txHistory)));
        $('#peak').text(formatBps(peakBps));
    }

    /* ============================================================
       API CALLS
       ============================================================ */
    function updateQuickStats() {
        $.getJSON(SESSIONS_URL, { type: 'quick' })
            .done(d => {
                setConn(true);
                $('#h-active').text(d.userActive || 0);
                $('#h-total').text(`${d.userCount || 0} Vouchers`);
                $('#p-active').text(d.ppoeActive || 0);
                $('#n-up').text(`${d.netwatchUp || 0} AP Online`);
                $('#i-month').text(formatRupiah(d.sumMonth));
                $('#i-today').text(`Hari ini: ${formatRupiah(d.sumDaily)}`);
            })
            .fail((xhr, s, e) => logError('quick', xhr, s, e));
    }

    function updateResources() {
        $.getJSON(SESSIONS_URL, { type: 'resource' })
            .done(d => {
                setConn(true);

                const cpu = d.cpu_load || 0;
                $('#cpu-ring').css('background', ringColor(cpu, 'var(--red)'));
                $('#cpu-text').text(cpu + '%');

                const total = d.ram_total || 1;
                const free  = d.ram_free  || 0;
                const mem   = Math.round(((total - free) / total) * 100);
                $('#mem-ring').css('background', ringColor(mem, 'var(--blue)'));
                $('#mem-text').text(mem + '%');

                $('#router-identity, #kpi-identity').text(d.identity || 'MikroTik');
                $('#uptime, #kpi-uptime').text(formatUptime(d.uptime));
                $('#board').text(d.board || '-');
                $('#version').text(d.version || '-');
            })
            .fail((xhr, s, e) => logError('resource', xhr, s, e));
    }

    function updateTraffic() {
        $.getJSON(SESSIONS_URL, { type: 'traffic', iface: currentIface })
            .done(d => {
                if (!trafficChart) return;

                const rx  = d.rx || 0;
                const tx  = d.tx || 0;
                const now = new Date().toLocaleTimeString('id-ID', {
                    hour: '2-digit', minute: '2-digit', second: '2-digit'
                });

                if (trafficChart.data.labels.length > 30) {
                    trafficChart.data.labels.shift();
                    trafficChart.data.datasets[0].data.shift();
                    trafficChart.data.datasets[1].data.shift();
                }
                trafficChart.data.labels.push(now);
                trafficChart.data.datasets[0].data.push(rx);
                trafficChart.data.datasets[1].data.push(tx);
                trafficChart.update('none');

                rxHistory.push(rx);
                txHistory.push(tx);
                if (rxHistory.length > 300) {
                    rxHistory.shift();
                    txHistory.shift();
                }
                peakBps = Math.max(peakBps, rx, tx);
                updateTrafficStats();
            })
            .fail((xhr, s, e) => logError('traffic', xhr, s, e));
    }

    function updateLogs() {
        $.getJSON(SESSIONS_URL, { type: 'logs' })
            .done(data => {
                allLogs = Array.isArray(data) ? data : [];
                renderLogs();
            })
            .fail((xhr, s, e) => logError('logs', xhr, s, e));
    }

    /* ============================================================
       LOGS RENDER
       ============================================================ */
    function logCategory(msg) {
        const l = msg.toLowerCase();
        if (l.includes('failed') || l.includes('error')) return 'err';
        if (l.includes('logged in'))  return 'in';
        if (l.includes('logged out')) return 'out';
        return 'other';
    }

    function renderLogs() {
        const q = ($('#logSearch').val() || '').toLowerCase();
        const f = $('#logFilter').val();

        const filtered = allLogs.filter(log => {
            const msg = (log.message || '').toLowerCase();
            const cat = logCategory(log.message || '');
            return (!q || msg.includes(q)) && (f === 'all' || cat === f);
        });

        $('#log-count').text(`${filtered.length} entri`);

        if (filtered.length === 0) {
            $('#logTableBody').html('<tr><td colspan="3" class="text-center muted py-3">Tidak ada log</td></tr>');
            return;
        }

        const badges = {
            in:    '<span class="badge-soft badge-in">LOGIN</span>',
            out:   '<span class="badge-soft badge-out">LOGOUT</span>',
            err:   '<span class="badge-soft badge-err">ERROR</span>',
            other: '<span class="badge-soft" style="background:var(--bg-card-2);color:var(--text-muted)">INFO</span>'
        };

        const rows = filtered.slice(0, 50).map(log => {
            const msg = log.message || '-';
            const cat = logCategory(msg);
            return `<tr>
                <td class="pl-3 text-nowrap muted">${escapeHtml(log.time || '-')}</td>
                <td>${badges[cat]}</td>
                <td class="pr-3">${escapeHtml(msg)}</td>
            </tr>`;
        }).join('');

        $('#logTableBody').html(rows);
    }

    function initLogFilters() {
        $('#logSearch').on('input', renderLogs);
        $('#logFilter').on('change', renderLogs);
        $('#interfaceSelect').on('change', changeInterface);
    }

    /* ============================================================
       INIT
       ============================================================ */
    $(function () {
        initTheme();
        $('#btnTheme').on('click', toggleTheme);
        initSidebar();
        initClock();
        initChart();
        initLogFilters();

        updateResources();
        updateTraffic();
        updateQuickStats();
        updateLogs();

        setInterval(updateResources,  5000);
        setInterval(updateTraffic,    2000);
        setInterval(updateQuickStats, 5000);
        setInterval(updateLogs,       5000);
    });

})(jQuery);
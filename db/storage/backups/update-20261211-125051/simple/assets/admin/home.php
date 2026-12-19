<?php
session_start();
include("../class/mt_resources.php");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Dashboard Hotspot</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
	 <link rel="stylesheet" href="../css/style.css" />
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .card-box {
            padding: 20px;
            color: white;
            border-radius: 10px;
            margin-bottom: 15px;
        }
        .bg-red { background-color: #e74c3c; }
        .bg-yellow { background-color: #f1c40f; }
        .bg-green { background-color: #1abc9c; }
        .log-box {
            height: 250px;
            overflow-y: auto;
            font-size: 0.9em;
        }
        .traffic-chart {
            width: 100%;
            height: 100px;
        }
        th, td {
            vertical-align: middle !important;
        }
    </style>
</head>
<body>

<?php include('navigation.php'); ?>

<div class="container-fluid px-3 mt-3">

    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h5 class="mb-0 font-weight-bold"><?= $sellername ?></h5>
        <h6 class="mb-0 text-muted"><?= date("H:i:s | F/d/Y") ?></h6>
    </div>

    <!-- Summary Boxes -->
    <div class="row">
        <div class="col-12 col-md-4">
            <div class="card-box bg-red text-center">
                <h2 class="mb-1"><?= $userActive ?></h2>
                <p class="mb-0">Active</p>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card-box bg-yellow text-center">
                <h2 class="mb-1"><?= $userCount ?></h2>
                <p class="mb-0">Users</p>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card-box bg-green text-center">
                <h6 class="mb-1">This Month</h6>
                <h5 class="mb-1">Rp <?= number_format(0, 0, ',', '.') ?></h5>
                <h6 class="mb-0">Today: Rp <?= number_format(0, 0, ',', '.') ?></h6>
            </div>
        </div>
    </div>

    <!-- System Info -->
    <div class="row mt-3">
        <div class="col-md-6 mb-3">
            <div class="card h-100 shadow-sm">
                <div class="card-header bg-light font-weight-bold">Resource - <?= $identity ?></div>
                <div class="card-body">
                    <p>CPU Load: <?= $cpu_load ?>% (<?= $cpu ?>)</p>
                    <p>Memory: <?= ($total_ram - $free_ram) ?> MiB / <?= $total_ram ?> MiB</p>
                </div>
            </div>
        </div>
        <div class="col-md-6 mb-3">
            <div class="card h-100 shadow-sm">
                <div class="card-header bg-light font-weight-bold">System Info</div>
                <div class="card-body">
                    <p>Uptime: <?= $formattedUptime ?></p>
                    <p>Board Name: <?= $board ?></p>
                    <p>Model: <?= $cpu ?></p>
                    <p>Router OS: <?= $mt_resources[0]['version'] ?? 'N/A' ?></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Traffic & Logs -->
    <div class="row mt-3">
        <div class="col-md-6 mb-3">
            <div class="card h-100 shadow-sm">
                <div class="card-header bg-light font-weight-bold">Traffic Monitor - <?= $iface ?></div>
                <div class="card-body">
                    <canvas id="trafficChart" class="traffic-chart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-md-6 mb-3">
            <div class="card h-100 shadow-sm">
                <div class="card-header bg-light font-weight-bold">Log Hotspot</div>
                <div class="card-body log-box p-0">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="thead-dark">
                            <tr>
                                <th scope="col" style="width: 5%;">#</th>
                                <th scope="col" style="width: 25%;">Time</th>
                                <th scope="col">Message</th>
                            </tr>
                        </thead>
                        <tbody id="failedLogTableBody">
                            <!-- Data log dimuat lewat JavaScript -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

<!-- Chart Traffic Script -->
<script>
const ctx = document.getElementById('trafficChart').getContext('2d');
const trafficChart = new Chart(ctx, {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            {
                label: 'Rx',
                data: [],
                borderColor: 'red',
                fill: true,
                tension: 0.3
            },
            {
                label: 'Tx',
                data: [],
                borderColor: 'blue',
                fill: true,
                tension: 0.3
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: { position: 'top' }
        },
        scales: {
            y: {
                beginAtZero: true,
                title: { display: true, text: 'Mbps' }
            }
        }
    }
});

setInterval(() => {
    fetch('get_traffic.php')
        .then(res => res.json())
        .then(data => {
            if (!data.tx || !data.rx) return;
            if (trafficChart.data.labels.length > 10) {
                trafficChart.data.labels.shift();
                trafficChart.data.datasets[0].data.shift();
                trafficChart.data.datasets[1].data.shift();
            }
            trafficChart.data.labels.push(data.time);
            trafficChart.data.datasets[0].data.push(data.rx);
            trafficChart.data.datasets[1].data.push(data.tx);
            trafficChart.update();
        });
}, 60000);
</script>

<!-- Fetch Log Script -->
<script>
function fetchFailedLog() {
    fetch('get_login_failed.php')
        .then(res => res.json())
        .then(data => {
            const logBody = document.getElementById('failedLogTableBody');
            logBody.innerHTML = '';
            data.forEach((log, index) => {
                logBody.innerHTML += `
                    <tr>
                        <th scope="row">${index + 1}</th>
                        <td>${log.time}</td>
                        <td class="text-truncate" title="${log.message}">${log.message}</td>
                    </tr>`;
            });
        });
}
setInterval(fetchFailedLog, 60000);
fetchFailedLog();
</script>
<script src="https://code.jquery.com/jquery-3.2.1.slim.min.js"></script> 
<script src="https://cdnjs.cloudflare.com/ajax/libs/popper.js/1.11.0/umd/popper.min.js"></script> 
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.0.0/dist/js/bootstrap.min.js"></script>
</body>
</html>

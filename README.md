# DOiTWiFi (v2.0.5 — Pro Edition)

Aplikasi manajemen jaringan ISP / RT-RW Net berbasis **PHP + SQLite + MikroTik RouterOS API** yang mencakup portal pembelian voucher & pembayaran tagihan mandiri dengan QRIS, panel Admin multi-router, dashboard Seller, dashboard Teknisi lapangan (mobile-friendly), peta jaringan FTTH/ODP interaktif, serta integrasi Bot Telegram.

---

## Ringkasan Fitur Utama

### 1. Portal Pelanggan, Voucher Online & Tagihan Mandiri
- **Pembelian Voucher Online (`shop/`, `views/`)**: Pelanggan dapat memilih paket hotspot dan melakukan pembayaran QRIS (`shop/qris_helper.php`, `shop/gateway.php`, `shop/webhook.php`, `shop/voucher.php`) tanpa perlu konfirmasi manual.
- **Cek & Bayar Tagihan Mandiri (`Tagihan/index.php`, `shop/ppp.php`, `shop/settle.php`)**: Pelanggan PPPoE/Static dapat mengecek tagihan bulanan dan membayar via QRIS.
- **Halaman Hotspot MikroTik (`hotspot/`)**: Template login, status, dan halaman info hotspot siap pakai.

### 2. Panel Admin (`simple/app/admin/`)
- **Dashboard & Monitoring Real-Time (`dashboard/home.php`, `simple/api/sessions.php`)**: Pemantauan CPU/RAM MikroTik, traffic interface, user Hotspot & PPPoE aktif, serta log router.
- **Manajemen Hotspot & Client (`hotspot/`, `mikrotik/`)**: Kelola Hotspot User, Profile Paket, Active User, Host, IP Binding, PPPoE Secrets, Static/AP, dan ACS Management.
- **Pendapatan, Tagihan & Invoice (`income/`)**: Laporan pemasukan, manajemen tagihan bulanan, kustomisasi tema invoice/voucher, dan tautan invoice publik bertanda-tangan HMAC (`simple/invoice`).
- **Payment & QRIS (`payment/`)**: Daftar order, pengaturan Payment Gateway, dan konverter QRIS.
- **Manajemen Seller (`seller/seller.php`)**: Kelola akun seller, saldo/top up, riwayat voucher, serta detail login perangkat & lokasi.
- **Manajemen Teknisi & Agenda (`teknisi/manage.php`, `agenda/index.php`)**: Kelola akun teknisi lapangan, tiket Pasang Baru (PSB), tiket gangguan, dan permintaan deposit.
- **Peta Jaringan & ODP (`map/index.php`, `db/netmap.php`)**: Peta interaktif berbasis Leaflet untuk memetakan Server, ODC, ODP, Tiang, AP, Pelanggan, dan jalur kabel fiber dengan status koneksi MikroTik secara live.
- **Multi-Router & Multi-Admin (`routers/index.php`, `db/routers.php`)**: Dukungan pengelolaan banyak router MikroTik dan pembatasan akses admin per router/brand.
- **Pelacakan Login Perangkat, IP & Lokasi (`db/login_tracker.php`, `simple/api/user_login_info.php`)**: Mencatat tipe/model HP atau PC, OS, browser/app, alamat IP, koordinat GPS (jika diizinkan di `simple/login.php`), atau geolokasi IP, lengkap dengan riwayat login saat mengklik akun Admin, Seller, atau Teknisi.
- **Bot Telegram, Backup & Update (`bot/`, `dashboard/backup.php`, `dashboard/update.php`, `cron_backup.php`)**: Notifikasi/kontrol via Telegram Bot, backup & restore database SQLite, serta pembaruan aplikasi dari GitHub.

### 3. Dashboard Seller (`simple/app/seller/`)
- **Generate Voucher Langsung (`dashboard.php`, `generate.php`)**: Pilih paket hotspot dan cetak 1–20 voucher langsung sesuai **harga jual** (tanpa pemotongan saldo), lengkap dengan info durasi, kuota data, cetak biasa, cetak thermal 58mm, dan kirim cepat via WhatsApp.
- **Cek & Bayar Tagihan Pelanggan**: Pencarian pelanggan Simple Queue dan penerbitan kwitansi pembayaran.
- **Statistik & Riwayat**: Ringkasan penjualan harian/bulanan, riwayat voucher live dari MikroTik, dan pengaturan akun seller.

### 4. Dashboard Teknisi Lapangan (`simple/app/teknisi/`)
- **Mobile-First UI (`dashboard.php`)**: Dioptimalkan untuk layar HP dengan navigasi bawah (*bottom bar*), filter geser horizontal, modal *bottom-sheet*, dan tombol aksi ukuran sentuh jari.
- **Manajemen Tiket Lapangan (`api.php`)**: Ambil dan perbarui status tiket PSB & gangguan beserta catatan redaman/ODP.
- **Peta Jaringan & ODP**: Pin lokasi pelanggan/ODP langsung dari lapangan.
- **Alat Troubleshooting**: Cek status pelanggan PPPoE / Simple Queue MikroTik secara real-time dan **Kalkulator Redaman Optik FTTH**.

### 5. Aplikasi Android (`android-mobile/`)
- Proyek Android Gradle (`android-mobile/`) untuk menjalankan portal/panel DOiTWiFi sebagai aplikasi mobile.

---

## Arsitektur & Teknologi

| Komponen | Teknologi |
| :--- | :--- |
| **Backend** | PHP 8+ (`declare(strict_types=1)`) |
| **Database** | SQLite (`db/storage/app.sqlite`, `order.sqlite`, `mikrotik.sqlite`) |
| **Integrasi Router** | MikroTik RouterOS API (`simple/includes/routeros_api.class.php`) |
| **Frontend & UI** | HTML5, CSS3 (Tema Light/Dark di `assets/backend/css/themes.css`), Bootstrap 4.6.2, jQuery, Chart.js, Leaflet.js |
| **Keamanan** | Session-based Auth + CSRF Token + Rate Limiting Login (`simple/includes/connect.php`), Route Guard (`simple/includes/route_guard.php`) |

---

## Struktur Direktori Utama

```text
DOiTWIFi - PHP/
├── android-mobile/          # Proyek aplikasi Android (Gradle)
├── assets/backend/          # CSS & JS panel admin, seller, teknisi, netmap, tema
├── config/                  # Konfigurasi router API, installer, dan versi aplikasi
├── db/                      # Koneksi SQLite, skema netmap, agenda, routers, login_tracker, backup
├── hotspot/                 # Halaman & aset hotspot MikroTik
├── shop/                    # Backend toko voucher online, QRIS, webhook, & cek tagihan PPPoE
├── simple/                  # Aplikasi utama panel (routing bersih via simple/includes/routes.php)
│   ├── api/                 # Endpoint JSON internal (sessions, mikrotik, user_login_info)
│   ├── app/
│   │   ├── admin/           # Modul Admin (dashboard, hotspot, income, map, payment, routers, seller, teknisi, bot)
│   │   ├── seller/          # Dashboard & API Seller
│   │   └── teknisi/         # Dashboard & API Teknisi Lapangan
│   ├── auth/                # Handler login & logout
│   ├── includes/            # Auth, helpers, RouterOS API, routes, route_guard
│   └── partials/            # Layout utama & modal bersama (user_login_modal)
├── Tagihan/                 # Halaman cek tagihan pelanggan
├── views/                   # Tampilan portal depan
├── install.php              # Wizard instalasi awal
├── cron_backup.php          # Cron backup otomatis
└── cron_tg_cleanup.php      # Cron pembersihan notifikasi Telegram
```

---

## Instalasi Singkat

1. Salin seluruh folder proyek ke web root server PHP (Apache/Nginx/Laragon/XAMPP) dengan ekstensi `pdo_sqlite`, `sockets`, dan `curl` aktif.
2. Pastikan folder `db/storage/` dan `storage/` memiliki izin tulis (*writable*) oleh web server.
3. Buka `http://domain-atau-ip/install.php` di browser untuk melakukan konfigurasi awal akun admin dan router MikroTik.
4. Setelah instalasi selesai, login melalui `/simple/login`.

---

## Cuplikan Tampilan

Pembayaran dan Cek Tagihan Mandiri dengan QRIS:
<img width="1293" height="1212" alt="Cek Tagihan QRIS" src="https://github.com/user-attachments/assets/141ad382-469f-4cf2-bd37-52b1d4b351c0" />

Pembelian Voucher Online dengan QRIS:
<img width="1293" height="763" alt="Voucher Online QRIS" src="https://github.com/user-attachments/assets/70855a80-989a-4906-a1cf-f435f35f3468" />

Manajemen Pembayaran:
<img width="1293" height="996" alt="Manajemen Pembayaran 1" src="https://github.com/user-attachments/assets/7d23127a-2372-46fc-8d46-bd2922b5a99e" />
<img width="1293" height="848" alt="Manajemen Pembayaran 2" src="https://github.com/user-attachments/assets/ca8057cb-6a22-4b2a-ab8f-72043c718777" />

Dashboard Reseller / Seller:
<img width="1293" height="1182" alt="Dashboard Reseller" src="https://github.com/user-attachments/assets/f7e49383-1755-4dc5-9ee9-137bcacf9369" />

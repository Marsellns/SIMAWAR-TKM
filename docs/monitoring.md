# Monitoring SIMAWAR dengan Prometheus + Grafana di Kali Linux

Panduan ini menjalankan salinan **lokal** SIMAWAR di Kali Linux dengan Docker, lalu memantaunya dengan Prometheus dan Grafana. Produksi tidak disentuh.

Yang dipantau:

| Komponen | Sumber metrik | Contoh yang terlihat |
|---|---|---|
| Aplikasi SIMAWAR | `/api/metrics` (endpoint aplikasi) | aplikasi/DB up, heartbeat scheduler, antrean & failed jobs, anomali tagihan, sewa lahan, site loss, Presales menunggu, upload gagal |
| Host Kali | node-exporter | CPU, RAM, disk, load |
| Container Docker | cAdvisor | CPU/RAM per container `laravel.test` dan `mysql` |
| MySQL | mysqld-exporter | koneksi, query/detik, buffer pool, slow query |

Semua service berjalan dalam satu project Docker Compose (`compose.yaml` + `compose.monitoring.yaml`) dan berbagi network `sail`. Prometheus (`127.0.0.1:9090`) dan Grafana (`127.0.0.1:3000`) hanya bisa dibuka dari Kali itu sendiri; exporter tidak dipublikasikan ke host.

File konfigurasi:

```text
compose.monitoring.yaml                         service monitoring
monitoring/prometheus/prometheus.yml            target scrape
monitoring/prometheus/alerts.yml                alert rule
monitoring/grafana/provisioning/                datasource + provider dashboard
monitoring/grafana/dashboards/simawar-app.json  dashboard "SIMAWAR Aplikasi"
monitoring/secrets/metrics_token                token scrape (dibuat sendiri, tidak di-commit)
```

## 1. Prasyarat

- Kali Linux (rolling) dengan akses `sudo` dan internet.
- RAM minimal 4 GB (disarankan 8 GB), disk kosong minimal 20 GB.
- Akses ke repository GitHub SIMAWAR.
- Data: backup SQL dari `php artisan simaster:backup` atau `mysqldump` (lihat [database.md](database.md) bagian 6), atau mulai dengan database kosong.

Semua perintah di bawah dijalankan di terminal Kali sebagai user biasa (bukan root).

## 2. Instal Docker di Kali

```bash
sudo apt update && sudo apt full-upgrade -y
sudo apt install -y docker.io docker-compose docker-buildx git curl openssl
sudo systemctl enable --now docker
sudo usermod -aG docker "$USER"
```

**Logout lalu login lagi** (atau reboot) supaya grup `docker` berlaku, kemudian uji:

```bash
docker run --rm hello-world
docker compose version
```

Bila `docker compose` tidak dikenal tetapi `docker-compose version` jalan, ganti setiap `docker compose` di panduan ini dengan `docker-compose`.

## 3. Jalankan SIMAWAR secara lokal

### 3.1 Clone dan siapkan `.env`

```bash
cd ~
git clone https://github.com/Marsellns/SIMAWAR-TKM.git simaster
cd ~/simaster
cp .env.example .env
```

Edit `.env` (`nano .env`) dan isi minimal:

```dotenv
APP_ENV=local
APP_URL=http://localhost
DB_HOST=mysql
DB_PASSWORD=<password-kuat-untuk-mysql>
# Dibutuhkan compose.yaml saat tidak memakai skrip sail
WWWUSER=1000
WWWGROUP=1000
```

Sesuaikan `WWWUSER`/`WWWGROUP` dengan hasil `id -u` dan `id -g`. Bila port 80 sudah dipakai program lain, tambahkan `APP_PORT=8080` dan buka aplikasi di `http://localhost:8080`.

### 3.2 Instal dependency PHP

Kali tidak perlu PHP. Composer dijalankan di dalam container:

```bash
docker run --rm -u "$(id -u):$(id -g)" \
  -v "$(pwd):/var/www/html" -w /var/www/html \
  laravelsail/php82-composer:latest \
  composer install --ignore-platform-reqs
```

### 3.3 Nyalakan aplikasi dan database

```bash
docker compose up -d --build
docker compose ps
```

Tunggu sampai `mysql` berstatus `healthy`. Build pertama butuh beberapa menit.

### 3.4 Inisialisasi aplikasi

```bash
docker compose exec laravel.test php artisan key:generate
docker compose exec laravel.test npm ci
docker compose exec laravel.test npm run build
```

Lalu isi database dengan **salah satu** cara:

- **Pakai data dari backup.** Restore ke database yang masih kosong (lihat [database.md](database.md) bagian 6), lalu jalankan migrasi yang belum ada di backup:

  ```bash
  docker compose exec -T mysql mysql -u<DB_USERNAME> -p<DB_PASSWORD> <DB_DATABASE> < /path/ke/database.sql
  docker compose exec laravel.test php artisan migrate --force
  ```

- **Database kosong dengan admin baru.** Isi `SIMASTER_INITIAL_ADMIN_NAME`, `SIMASTER_INITIAL_ADMIN_EMAIL`, `SIMASTER_INITIAL_ADMIN_PASSWORD` (minimal 12 karakter: huruf besar/kecil, angka, simbol) di `.env`, lalu:

  ```bash
  docker compose exec laravel.test php artisan config:clear
  docker compose exec laravel.test php artisan migrate --force
  docker compose exec laravel.test php artisan db:seed --class=RoleAndUserSeeder --force
  ```

  Setelah admin terbuat, kosongkan lagi ketiga nilai tersebut.

Buka `http://localhost/report/login` di browser Kali dan pastikan bisa login.

## 4. Aktifkan endpoint metrics aplikasi

`/api/metrics` hanya ada bila `METRICS_TOKEN` terisi. Buat token acak dan simpan di dua tempat: `.env` (dibaca aplikasi) dan `monitoring/secrets/metrics_token` (dibaca Prometheus).

```bash
TOKEN="$(openssl rand -hex 32)"
sed -i "s/^METRICS_TOKEN=.*/METRICS_TOKEN=${TOKEN}/" .env
grep -q '^METRICS_TOKEN=' .env || echo "METRICS_TOKEN=${TOKEN}" >> .env
printf '%s' "$TOKEN" > monitoring/secrets/metrics_token
chmod 644 monitoring/secrets/metrics_token
unset TOKEN
```

File token dibuat `644` karena Prometheus di dalam container berjalan sebagai user `nobody` dan harus bisa membacanya. Folder `monitoring/secrets/` sudah di-ignore git.

Muat ulang konfigurasi aplikasi supaya token dan heartbeat scheduler aktif:

```bash
docker compose exec laravel.test php artisan config:clear
docker compose restart laravel.test
```

Uji endpoint:

```bash
curl -s -H "Authorization: Bearer $(cat monitoring/secrets/metrics_token)" http://localhost/api/metrics
```

Hasilnya berupa teks seperti:

```text
# HELP simawar_database_up Whether the application can query its database (1 = yes).
# TYPE simawar_database_up gauge
simawar_database_up 1
...
simawar_attention_items{category="presales_waiting"} 3
```

Tanpa token jawabannya `403`; bila `METRICS_TOKEN` kosong jawabannya `404`. Metrik `simawar_scheduler_last_run_timestamp_seconds` muncul paling lambat 1 menit setelah restart, karena scheduler (`schedule:work` di container) menulis heartbeat setiap menit.

## 5. Buat user MySQL untuk exporter

Tentukan password exporter, lalu masuk ke MySQL sebagai root (password root = `DB_PASSWORD`):

```bash
docker compose exec mysql mysql -uroot -p
```

Di prompt `mysql>`:

```sql
CREATE USER 'exporter'@'%' IDENTIFIED BY 'GANTI-password-exporter' WITH MAX_USER_CONNECTIONS 3;
GRANT PROCESS, REPLICATION CLIENT, SELECT ON *.* TO 'exporter'@'%';
FLUSH PRIVILEGES;
EXIT;
```

Hak ini mengikuti dokumentasi resmi mysqld_exporter. User `exporter` hanya bisa diakses dari network Docker karena port MySQL di host terikat ke `127.0.0.1`.

Tambahkan ke `.env`:

```dotenv
MYSQLD_EXPORTER_PASSWORD=GANTI-password-exporter
GRAFANA_ADMIN_PASSWORD=<password-kuat-untuk-login-grafana>
```

## 6. Nyalakan stack monitoring

```bash
docker compose -f compose.yaml -f compose.monitoring.yaml up -d
docker compose -f compose.yaml -f compose.monitoring.yaml ps
```

Semua service (`laravel.test`, `mysql`, `prometheus`, `grafana`, `node-exporter`, `cadvisor`, `mysqld-exporter`) harus berstatus `running`/`Up`.

Supaya tidak perlu mengetik dua `-f` terus-menerus, tambahkan ke `.env`:

```dotenv
COMPOSE_FILE=compose.yaml:compose.monitoring.yaml
```

Setelah itu cukup `docker compose up -d`, `docker compose ps`, dan seterusnya. Sisa panduan ini memakai bentuk singkat tersebut.

## 7. Periksa Prometheus

Buka `http://localhost:9090/targets`. Kelima job harus **UP**:

| Job | Target |
|---|---|
| prometheus | localhost:9090 |
| node | node-exporter:9100 |
| cadvisor | cadvisor:8080 |
| mysql | mysqld-exporter:9104 |
| simawar | laravel.test:80/api/metrics |

Coba beberapa query di tab **Query** (`http://localhost:9090/query`):

```promql
simawar_database_up
time() - simawar_scheduler_last_run_timestamp_seconds
simawar_attention_items
mysql_up
1 - node_memory_MemAvailable_bytes / node_memory_MemTotal_bytes
```

Alert rule terlihat di `http://localhost:9090/alerts`. Setelah mengubah `prometheus.yml` atau `alerts.yml`, muat ulang tanpa restart:

```bash
curl -X POST http://localhost:9090/-/reload
```

## 8. Grafana

1. Buka `http://localhost:3000`, login `admin` dengan `GRAFANA_ADMIN_PASSWORD`.
2. **Connections → Data sources**: datasource `Prometheus` sudah ada (dibuat otomatis). Klik **Test**, hasilnya harus sukses.
3. **Dashboards → SIMAWAR → SIMAWAR Aplikasi**: dashboard aplikasi yang dibuat otomatis. Isinya status aplikasi/DB, umur heartbeat scheduler, antrean & failed jobs, upload gagal, item perlu perhatian per kategori beserta trennya, CPU/RAM container, dan durasi scrape.
4. Impor dashboard komunitas untuk host, container, dan MySQL: **Dashboards → New → Import**, masukkan ID, klik **Load**, pilih datasource `Prometheus`, lalu **Import**:

   | ID | Dashboard |
   |---|---|
   | 1860 | Node Exporter Full (host Kali) |
   | 14282 | cAdvisor exporter (container) |
   | 14057 | MySQL (mysqld-exporter) |

   Bila salah satu ID tidak menampilkan data, cari alternatif di [grafana.com/grafana/dashboards](https://grafana.com/grafana/dashboards/) dengan kata kunci exporter yang sama.

Dashboard `SIMAWAR Aplikasi` dikelola dari file dan tidak bisa disimpan dari UI. Untuk mengubahnya, simpan salinan (**Save as**) atau edit `monitoring/grafana/dashboards/simawar-app.json`.

### Arti kategori `simawar_attention_items`

Angkanya sama dengan ringkasan Telegram (`OperationalDigestService`) dan di-cache aplikasi selama 5 menit.

| Kategori | Arti |
|---|---|
| anomaly_centralized / anomaly_inbuilding | anomali tagihan listrik naik >50% |
| pattern_centralized / pattern_inbuilding | temuan Anomali Pola |
| sewa_warning, sewa_expired, sewa_within_90 | Sewa Lahan perlu perhatian, sudah berakhir, berakhir ≤90 hari |
| combat_warning | Combat perlu perhatian |
| site_loss | site rugi pada periode P&L terbaru |
| presales_waiting | dokumen Presales menunggu approval |
| failed_uploads | upload Excel gagal dalam 24 jam |

## 9. Alert

Alert rule di `monitoring/prometheus/alerts.yml`:

| Alert | Kondisi |
|---|---|
| SimawarDown | `/api/metrics` gagal di-scrape 2 menit |
| SimawarDatabaseDown | aplikasi tidak bisa query MySQL |
| SchedulerStale | heartbeat scheduler lebih tua dari 5 menit |
| SchedulerHeartbeatMissing | aplikasi hidup tetapi belum ada heartbeat selama 10 menit |
| FailedUploads | ada upload Excel gagal dalam 24 jam |
| FailedJobs | tabel `failed_jobs` tidak kosong |
| MySQLDown | mysqld-exporter tidak bisa terhubung ke MySQL |
| HostDiskAlmostFull | disk Kali terpakai >85% |
| HostMemoryHigh | RAM Kali >90% selama 10 menit |
| ContainerRestarting | container restart lebih dari 2 kali dalam 15 menit |

Statusnya bisa dilihat di Prometheus (`/alerts`) dan Grafana (**Alerting → Alert rules**, bagian data source-managed).

### Opsional: kirim alert ke Telegram lewat Grafana

Prometheus sendiri tidak mengirim notifikasi tanpa Alertmanager. Cara paling sederhana adalah alert yang dikelola Grafana:

1. **Alerting → Contact points → + Add contact point**, integrasi **Telegram**. Isi BOT API Token (dari @BotFather, boleh bot yang sama dengan `TELEGRAM_BOT_TOKEN`) dan Chat ID grup tujuan. Klik **Test**, lalu simpan.
2. **Alerting → Notification policies**: jadikan contact point tersebut default.
3. **Alerting → Alert rules → New alert rule**, contoh: query `up{job="simawar"}`, kondisi *IS BELOW 1*, evaluasi tiap 1m, pending 2m. Ulangi untuk query lain dari tabel di atas yang ingin dikirim ke Telegram.

Isi alert akan terlihat oleh semua anggota grup Telegram tersebut.

### Uji alert

```bash
docker compose stop mysql
```

Dalam 1–2 menit, `MySQLDown` dan `SimawarDatabaseDown` berubah menjadi **Firing** di `http://localhost:9090/alerts`. Nyalakan lagi:

```bash
docker compose start mysql
```

## 10. Operasional harian

```bash
docker compose up -d            # nyalakan semua (dengan COMPOSE_FILE di .env)
docker compose stop             # matikan tanpa menghapus data
docker compose logs -f prometheus grafana
docker compose pull prometheus grafana node-exporter cadvisor mysqld-exporter   # setelah versi image di compose.monitoring.yaml dinaikkan
docker compose up -d
```

- Semua service memakai `restart: unless-stopped`, jadi ikut menyala kembali setelah Kali reboot (selama service `docker` aktif).
- Data Prometheus (retensi 15 hari) ada di volume `prometheus-data`, data Grafana (user, dashboard impor, contact point) di volume `grafana-data`. Backup Grafana:

  ```bash
  docker run --rm -v "$(basename "$PWD")_grafana-data:/data:ro" -v "$PWD:/backup" alpine \
    tar czf /backup/grafana-data-$(date +%F).tgz -C /data .
  ```

  Nama volume berawalan nama folder project (`simaster_grafana-data` bila folder bernama `simaster`); cek dengan `docker volume ls`.
- `docker compose down -v` **menghapus** volume MySQL, Prometheus, dan Grafana. Jangan pakai `-v` kecuali memang ingin mulai dari nol.
- Akses dari laptop lain: jangan membuka port. Pakai SSH tunnel dari laptop tersebut:

  ```bash
  ssh -L 3000:localhost:3000 -L 9090:localhost:9090 <user>@<ip-kali>
  ```

  lalu buka `http://localhost:3000` di laptop itu. Kali perlu `sudo systemctl enable --now ssh`.

## 11. Troubleshooting

| Gejala | Penyebab & solusi |
|---|---|
| Target `simawar` DOWN, error `403` | Isi `monitoring/secrets/metrics_token` tidak sama dengan `METRICS_TOKEN` di `.env`, atau ada spasi/baris baru ekstra. Ulangi langkah 4, lalu `config:clear` dan restart `laravel.test`. |
| Target `simawar` DOWN, error `404` | `METRICS_TOKEN` kosong atau config masih ter-cache. Jalankan `docker compose exec laravel.test php artisan config:clear`. |
| Target `simawar` error `permission denied`/`no such file` | File `monitoring/secrets/metrics_token` belum dibuat atau tidak bisa dibaca (`chmod 644`). |
| `simawar_scheduler_last_run_timestamp_seconds` tidak pernah muncul | Scheduler membaca config saat start: restart `laravel.test` setelah mengisi token. Cek `docker compose exec laravel.test php artisan schedule:list`, harus ada `scheduler-heartbeat`. |
| Scrape `simawar` lambat/timeout | Perhitungan Anomali Pola berat pada data besar. Angka di-cache 5 menit; timeout scrape 30 detik. Lihat panel durasi scrape. |
| `mysqld-exporter` restart terus / `mysql_up 0` | Password di `MYSQLD_EXPORTER_PASSWORD` tidak sama dengan user `exporter`, atau user belum dibuat. Cek `docker compose logs mysqld-exporter`. |
| `docker compose up` gagal: `Isi GRAFANA_ADMIN_PASSWORD di .env` | Variabel wajib belum diisi di `.env`. |
| cAdvisor tidak menampilkan container | Pastikan service `cadvisor` jalan dengan `privileged`. Cek `docker compose logs cadvisor`. Kali modern memakai cgroup v2, yang didukung cAdvisor v0.60. |
| Panel CPU/RAM container kosong | Nama container berbeda dari pola `<project>-laravel.test-1` / `<project>-mysql-1`. Cek `docker ps --format '{{.Names}}'`. |
| `permission denied ... docker.sock` | User belum masuk grup `docker`: jalankan `sudo usermod -aG docker "$USER"` lalu login ulang. |
| Port 80/3000/9090 sudah dipakai | Isi `APP_PORT`, `GRAFANA_PORT`, atau `PROMETHEUS_PORT` di `.env`, lalu `docker compose up -d`. |

## 12. Catatan keamanan

- `METRICS_TOKEN` memberi akses ke angka operasional (anomali, site loss, Presales). Perlakukan seperti password, jangan commit, dan buat ulang bila bocor (ulangi langkah 4).
- Endpoint mati otomatis di environment mana pun selama `METRICS_TOKEN` kosong (`404`).
- Prometheus dan Grafana sengaja hanya di `127.0.0.1`. Jangan ubah port mapping menjadi `0.0.0.0`, terutama saat Kali tersambung ke jaringan bersama.
- Ganti password admin Grafana dari default dan jangan aktifkan sign-up.

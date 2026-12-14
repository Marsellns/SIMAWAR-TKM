# Monitoring SIMAWAR dengan Prometheus + Grafana (Kali Linux atau Windows)

Panduan ini menjalankan salinan **lokal** SIMAWAR dengan Docker, lalu memantaunya dengan Prometheus dan Grafana. Produksi tidak disentuh. Bagian 1–12 ditulis untuk Kali Linux; untuk Windows dengan Docker Desktop, ikuti [bagian 13](#13-windows-docker-desktop).

Yang dipantau:

| Komponen | Sumber metrik | Contoh yang terlihat |
|---|---|---|
| Aplikasi SIMAWAR | `/api/metrics` (endpoint aplikasi) | aplikasi/DB up, heartbeat scheduler, antrean & failed jobs, anomali tagihan, sewa lahan, site loss, Presales menunggu, upload gagal |
| Host Kali | node-exporter | CPU, RAM, disk, load |
| Container Docker | cAdvisor | CPU/RAM per container `laravel.test` dan `mysql` |
| MySQL | mysqld-exporter | koneksi, query/detik, buffer pool, slow query |

Semua service berjalan dalam satu project Docker Compose (`compose.yaml` + `compose.monitoring.yaml`) dan berbagi network `sail`. Prometheus (`127.0.0.1:9090`), Alertmanager (`127.0.0.1:9093`), dan Grafana (`127.0.0.1:3000`) hanya bisa dibuka dari Kali itu sendiri; exporter tidak dipublikasikan ke host. Alert dikirim ke Telegram lewat Alertmanager ([bagian 9](#9-alert)).

File konfigurasi:

```text
compose.monitoring.yaml                         service monitoring
compose.monitoring.windows.yaml                 penyesuaian Docker Desktop (bagian 13)
monitoring/prometheus/prometheus.yml            target scrape
monitoring/prometheus/scrape.d/                 target opsional (mis. windows_exporter)
monitoring/prometheus/alerts.yml                alert rule
monitoring/alertmanager/alertmanager.yml        pengiriman alert ke Telegram
monitoring/alertmanager/templates/              format pesan Telegram
monitoring/grafana/provisioning/                datasource + provider dashboard
monitoring/grafana/dashboards/simawar-app.json  dashboard "SIMAWAR Aplikasi"
monitoring/secrets/metrics_token                token scrape (dibuat sendiri, tidak di-commit)
monitoring/secrets/telegram_bot_token           token bot Telegram (opsional, tidak di-commit)
monitoring/secrets/telegram_chat_id             chat tujuan alert (opsional, tidak di-commit)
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

**Hati-hati dengan email sungguhan.** Container `laravel.test` menjalankan scheduler, jadi notifikasi 08.00/17.00 WIB, pengingat Presales, dan laporan eksekutif ikut berjalan di salinan lokal. Untuk uji coba, pakai `MAIL_MAILER=log` (email hanya ditulis ke `storage/logs/laravel.log`) dan biarkan `TELEGRAM_BOT_TOKEN` kosong.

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

Semua service (`laravel.test`, `mysql`, `prometheus`, `alertmanager`, `grafana`, `node-exporter`, `cadvisor`, `mysqld-exporter`) harus berstatus `running`/`Up`.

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

   Dashboard MySQL 14057 perlu tiga perbaikan setelah diimpor. Klik **Edit** pada panelnya, ubah query atau opsinya, lalu **Save dashboard**:

   - Panel *Uptime* menampilkan rata-rata (*Mean*) selama rentang waktu, sehingga angkanya terlalu kecil bila MySQL pernah restart. Ubah **Value options → Calculation** menjadi *Last \*.*

   - *MySQL Handlers* dan *MySQL Transaction Handlers* memakai variabel `$host` yang tidak ada di dashboard ini. Ganti `instance=~"$host"` menjadi `instance=~"$instance"`.
   - *Process States* dan *Top Process States Hourly* memakai nama metrik lama `mysql_info_schema_threads`. Sejak mysqld_exporter 0.15 namanya `mysql_info_schema_processlist_threads` dan ada label tambahan `command`. Pakai `sum by (state) (mysql_info_schema_processlist_threads{job=~"$job", instance=~"$instance"})` dan `topk(5, sum by (state) (avg_over_time(mysql_info_schema_processlist_threads{job=~"$job", instance=~"$instance"}[1h])))`. Metrik ini berasal dari flag `--collect.info_schema.processlist` yang sudah aktif di `compose.monitoring.yaml`.

   Panel Query Cache dan sebagian *Internal Memory Overview* (TokuDB, `additional_mem_pool`) memang tetap kosong, karena metrik itu tidak ada di MySQL 8.4.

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
| HostDiskAlmostFull | disk host terpakai >85% (per device, filesystem read-only diabaikan) |
| HostMemoryHigh | RAM host >90% selama 10 menit |
| ContainerRestarting | container restart lebih dari 2 kali dalam 15 menit |

Statusnya bisa dilihat di Prometheus (`/alerts`), Alertmanager (`http://localhost:9093`), dan Grafana (**Alerting → Alert rules**, bagian data source-managed; **Alerting → Alert groups** dengan datasource *Alertmanager*).

### Kirim alert ke Telegram

Prometheus meneruskan alert yang *firing* ke Alertmanager. Alertmanager mengirimkannya ke Telegram, satu pesan per jenis alert, dan mengirim pesan **PULIH** saat alert selesai. Alert yang masih aktif dikirim ulang tiap 4 jam. Saat MySQL mati, hanya `MySQLDown` yang dikirim, karena `SimawarDatabaseDown` pasti ikut.

Tanpa file token, alert tetap tercatat di Alertmanager dan Grafana, hanya tidak terkirim.

1. **Buat bot baru** lewat [@BotFather](https://t.me/BotFather): kirim `/newbot`, beri nama, lalu salin token yang diberikan.

   Jangan pakai bot produksi (`TELEGRAM_BOT_TOKEN` di server). Bot produksi memakai webhook, sehingga langkah 3 tidak bisa dipakai. Selain itu, alert dari salinan lokal sebaiknya tidak masuk ke grup produksi.
2. **Mulai chat dengan bot**: buka bot baru di Telegram dan kirim `/start`. Untuk grup, tambahkan bot ke grup lalu kirim pesan apa saja di grup.
3. **Simpan token dan chat ID** ke `monitoring/secrets/`. Token tidak ikut ter-commit dan tidak tersimpan di history shell.

   Kali (bash):

   ```bash
   read -rsp 'Token bot: ' TOKEN; echo
   printf '%s' "$TOKEN" > monitoring/secrets/telegram_bot_token
   curl -s "https://api.telegram.org/bot$TOKEN/getUpdates" | grep -o '"chat":{"id":-\?[0-9]*' | sort -u
   unset TOKEN
   printf '%s' '123456789' > monitoring/secrets/telegram_chat_id   # ganti dengan id dari baris di atas
   chmod 644 monitoring/secrets/telegram_*
   ```

   Windows (PowerShell):

   ```powershell
   $s = Read-Host 'Token bot' -AsSecureString
   $t = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))
   $enc = New-Object System.Text.UTF8Encoding $false
   [IO.File]::WriteAllText("$PWD\monitoring\secrets\telegram_bot_token", $t, $enc)
   (Invoke-RestMethod "https://api.telegram.org/bot$t/getUpdates").result.message.chat | Select-Object id, type, title, username -Unique
   Remove-Variable s, t
   [IO.File]::WriteAllText("$PWD\monitoring\secrets\telegram_chat_id", '123456789', $enc)   # ganti dengan id di atas
   ```

   Chat pribadi memakai id positif. Grup memakai id negatif, biasanya diawali `-100`. Bila `getUpdates` kosong, kirim pesan lagi ke bot lalu ulangi.
4. **Uji kirim**:

   ```bash
   docker compose exec alertmanager amtool alert add UjiTelegram severity=info \
     --annotation=summary="Uji notifikasi" --alertmanager.url=http://localhost:9093
   ```

   Pesan **ALERT · UjiTelegram** masuk dalam ±30 detik, dan pesan **PULIH** 5–10 menit kemudian. Bila tidak ada pesan, cek `docker compose logs alertmanager` (lihat tabel troubleshooting).

Isi pesan (ringkasan alert, nama disk, jumlah upload gagal) terlihat oleh semua anggota chat tujuan. Format pesan bisa diubah di `monitoring/alertmanager/templates/telegram.tmpl`, lalu jalankan `docker compose restart alertmanager`.

### Uji alert

```bash
docker compose stop mysql
```

Dalam 1–2 menit, `MySQLDown` dan `SimawarDatabaseDown` berubah menjadi **Firing** di `http://localhost:9090/alerts`. Bila Telegram sudah diatur, pesan `MySQLDown` masuk ±30 detik kemudian. Nyalakan lagi:

```bash
docker compose start mysql
```

## 10. Operasional harian

```bash
docker compose up -d            # nyalakan semua (dengan COMPOSE_FILE di .env)
docker compose stop             # matikan tanpa menghapus data
docker compose logs -f prometheus grafana
docker compose pull prometheus alertmanager grafana node-exporter cadvisor mysqld-exporter   # setelah versi image di compose.monitoring.yaml dinaikkan
docker compose up -d
```

- Semua service memakai `restart: unless-stopped`, jadi ikut menyala kembali setelah Kali reboot (selama service `docker` aktif). `compose.monitoring.yaml` juga memberi `laravel.test` dan `mysql` pengaturan ini; tanpa itu, keduanya tertinggal mati setelah Docker restart sementara monitoring sudah jalan, dan muncul alert `SimawarDown`/`MySQLDown`. Service yang dimatikan dengan `docker compose stop` tetap mati sampai dinyalakan lagi.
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
| `simawar_attention_items_error 1` | Penghitungan angka operasional gagal, biasanya karena migrasi belum dijalankan (mis. tabel `import_runs` belum ada). Cek `docker compose exec laravel.test php artisan migrate:status --pending` dan baris `ERROR` terakhir di `storage/logs/laravel.log`. Backup database dulu, lalu `migrate --force`. |
| `path / is mounted on / but it is not a shared or slave mount` | Docker Desktop (Windows/macOS) menolak mount `rslave` node-exporter. Tambahkan `-f compose.monitoring.windows.yaml` (bagian 13). |
| Scrape `simawar` lambat/timeout | Perhitungan Anomali Pola berat pada data besar. Angka di-cache 5 menit; timeout scrape 30 detik. Lihat panel durasi scrape. |
| `mysqld-exporter` restart terus / `mysql_up 0` | Password di `MYSQLD_EXPORTER_PASSWORD` tidak sama dengan user `exporter`, atau user belum dibuat. Cek `docker compose logs mysqld-exporter`. |
| `docker compose up` gagal: `Isi GRAFANA_ADMIN_PASSWORD di .env` | Variabel wajib belum diisi di `.env`. |
| cAdvisor tidak menampilkan container | Pastikan service `cadvisor` jalan dengan `privileged`. Cek `docker compose logs cadvisor`. Kali modern memakai cgroup v2, yang didukung cAdvisor v0.60. |
| Panel CPU/RAM container kosong | Nama container berbeda dari pola `<project>-laravel.test-1` / `<project>-mysql-1`. Cek `docker ps --format '{{.Names}}'`. |
| `permission denied ... docker.sock` | User belum masuk grup `docker`: jalankan `sudo usermod -aG docker "$USER"` lalu login ulang. |
| Port 80/3000/9090/9093 sudah dipakai | Isi `APP_PORT`, `GRAFANA_PORT`, `PROMETHEUS_PORT`, atau `ALERTMANAGER_PORT` di `.env`, lalu `docker compose up -d`. |
| Log Alertmanager: `could not read /etc/alertmanager/secrets/telegram_...` | File token atau chat ID belum dibuat (bagian 9, langkah 3). Tanpa Telegram, pesan ini wajar. |
| Log Alertmanager: `telegram: Unauthorized (401)` | Token bot salah atau sudah di-revoke. Tulis ulang `telegram_bot_token`. File dibaca setiap kali mengirim, jadi tidak perlu restart. |
| Log Alertmanager: `chat not found (400)` | Chat ID salah, atau bot belum pernah di-`/start` / belum ditambahkan ke grup. |
| Tidak ada pesan, log Alertmanager bersih | Cek `http://localhost:9090/api/v1/alertmanagers`, harus ada `alertmanager:9093`. Alert dengan `for:` baru dikirim setelah durasi itu lewat, lalu Alertmanager menunggu 30 detik. |

## 12. Catatan keamanan

- `METRICS_TOKEN` memberi akses ke angka operasional (anomali, site loss, Presales). Perlakukan seperti password, jangan commit, dan buat ulang bila bocor (ulangi langkah 4).
- Endpoint mati otomatis di environment mana pun selama `METRICS_TOKEN` kosong (`404`).
- Token bot Telegram memberi kendali penuh atas bot. Simpan hanya di `monitoring/secrets/telegram_bot_token`, dan bila bocor, revoke lewat @BotFather (`/revoke`).
- Prometheus, Alertmanager, dan Grafana sengaja hanya di `127.0.0.1`. Jangan ubah port mapping menjadi `0.0.0.0`, terutama saat Kali tersambung ke jaringan bersama.
- Ganti password admin Grafana dari default dan jangan aktifkan sign-up.

## 13. Windows (Docker Desktop)

Stack yang sama berjalan di Windows 10/11 dengan Docker Desktop (backend WSL2). Bedanya:

- Perintah memakai PowerShell. Tambahkan file ketiga, `compose.monitoring.windows.yaml`. File ini membuat node-exporter memakai mount read-only biasa, karena Docker Desktop menolak mount `rslave`.
- **node-exporter mengukur VM WSL2 tempat container berjalan, bukan Windows.** CPU dan RAM di dashboard Node Exporter Full adalah milik VM itu (sesuai batas resource Docker Desktop). Drive Windows tetap terbaca sebagai device `C:\134`, `D:\134` (filesystem `9p`), jadi alert `HostDiskAlmostFull` ikut menjaga drive Windows. Untuk CPU/RAM Windows yang sebenarnya, pasang windows_exporter (13.7).
- cAdvisor dan mysqld-exporter jalan tanpa perubahan.

### 13.1 Prasyarat

- Windows 10 22H2 atau Windows 11, virtualisasi aktif di BIOS.
- [Docker Desktop](https://docs.docker.com/desktop/setup/install/windows-install/) dengan backend WSL2. Buka Docker Desktop dan tunggu status **Engine running**.
- RAM minimal 8 GB. Di **Docker Desktop → Settings → Resources**, sisihkan minimal 4 GB untuk VM.
- Git for Windows.

Cek di PowerShell:

```powershell
docker version
docker compose version
```

### 13.2 Siapkan aplikasi

Ikuti bagian 3 dengan penyesuaian PowerShell berikut:

```powershell
git clone https://github.com/Marsellns/SIMAWAR-TKM.git simaster
cd simaster
Copy-Item .env.example .env
notepad .env    # isi DB_PASSWORD, APP_URL=http://localhost, WWWUSER=1000, WWWGROUP=1000, MAIL_MAILER=log
docker run --rm -v "${PWD}:/var/www/html" -w /var/www/html laravelsail/php82-composer:latest composer install --ignore-platform-reqs
docker compose up -d --build
```

Lanjutkan langkah 3.4 apa adanya (semua perintah `docker compose exec ...` sama).

Kode yang di-bind-mount dari drive Windows membuat aplikasi lebih lambat. Pada uji coba, `/api/metrics` butuh 5–7 detik (batas scrape 30 detik), dan itu masih wajar. Kalau ingin aplikasi lebih cepat, clone repo di dalam distro WSL (`wsl`, lalu `cd ~ && git clone ...`) dan ikuti bagian 3–9 versi Linux dari terminal WSL tersebut.

### 13.3 Token metrics (PowerShell)

Jangan menulis `.env` dengan `Set-Content`/`Out-File` di Windows PowerShell 5.1, karena keduanya menambahkan BOM atau mengubah encoding. Pakai .NET:

```powershell
$b = New-Object byte[] 24
[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
$token = -join ($b | ForEach-Object { $_.ToString('x2') })

$envFile = Join-Path $PWD '.env'
$lines = [IO.File]::ReadAllLines($envFile)
if ($lines -match '^METRICS_TOKEN=') { $lines = $lines -replace '^METRICS_TOKEN=.*', "METRICS_TOKEN=$token" } else { $lines += "METRICS_TOKEN=$token" }
[IO.File]::WriteAllLines($envFile, $lines)
[IO.File]::WriteAllText((Join-Path $PWD 'monitoring\secrets\metrics_token'), $token)
Remove-Variable token, b

docker compose exec laravel.test php artisan config:clear
docker compose restart laravel.test
```

Uji endpoint. Di PowerShell `curl` adalah alias `Invoke-WebRequest`, jadi pakai `curl.exe`:

```powershell
curl.exe -s -H "Authorization: Bearer $(Get-Content monitoring\secrets\metrics_token)" http://localhost/api/metrics
```

Isi `MYSQLD_EXPORTER_PASSWORD` dan `GRAFANA_ADMIN_PASSWORD` di `.env` dengan cara yang sama (atau lewat Notepad), lalu buat user `exporter` seperti di bagian 5.

### 13.4 Nyalakan stack

```powershell
docker compose -f compose.yaml -f compose.monitoring.yaml -f compose.monitoring.windows.yaml up -d
```

Agar cukup `docker compose up -d`, tambahkan ke `.env`. Di Windows pemisahnya `;`, bukan `:`:

```dotenv
COMPOSE_FILE=compose.yaml;compose.monitoring.yaml;compose.monitoring.windows.yaml
```

### 13.5 Verifikasi

Sama dengan bagian 7–9: `http://localhost:9090/targets` (lima target UP), Grafana `http://localhost:3000`, dashboard **SIMAWAR Aplikasi**, dan uji alert dengan `docker compose stop mysql` / `docker compose start mysql`. Reload Prometheus dari PowerShell:

```powershell
Invoke-RestMethod -Method Post http://localhost:9090/-/reload
```

### 13.6 Operasional

- Container dengan `restart: unless-stopped` ikut menyala saat Docker Desktop dibuka atau restart sendiri, termasuk `mysql` dan `laravel.test` beserta scheduler-nya. Jadi pastikan `MAIL_MAILER=log` selama uji coba. Container yang dimatikan dengan `docker compose stop` tidak ikut menyala.
- Matikan semuanya dengan `docker compose stop` (atau keluar dari Docker Desktop).
- Backup volume Grafana:

  ```powershell
  docker run --rm -v simaster_grafana-data:/data:ro -v "${PWD}:/backup" alpine tar czf /backup/grafana-data.tgz -C /data .
  ```

### 13.7 Opsional: metrik Windows dengan windows_exporter

Diuji dengan windows_exporter v0.32.2 di Windows 10 Pro dan Docker Desktop 29.7.

1. Unduh `windows_exporter-<versi>-amd64.msi` dan `sha256sums.txt` dari [windows_exporter releases](https://github.com/prometheus-community/windows_exporter/releases), lalu cocokkan checksum-nya:

   ```powershell
   (Get-FileHash .\windows_exporter-0.32.2-amd64.msi -Algorithm SHA256).Hash.ToLower()
   Select-String windows_exporter-0.32.2-amd64.msi .\sha256sums.txt
   ```

   MSI ditandatangani dengan sertifikat self-signed proyek, jadi UAC menampilkan *Unknown publisher*.
2. Instal dari PowerShell. Jendela UAC akan muncul, klik **Yes**:

   ```powershell
   Start-Process msiexec.exe -Verb RunAs -Wait -ArgumentList '/i "C:\path\ke\windows_exporter-0.32.2-amd64.msi" ADDLOCAL=DefaultFeature LISTEN_ADDR=127.0.0.1 /qn /norestart'
   Get-Service windows_exporter                     # Running, Automatic
   Get-NetTCPConnection -LocalPort 9182 -State Listen   # 127.0.0.1:9182
   ```

   - `LISTEN_ADDR=127.0.0.1`: exporter hanya bisa diakses dari laptop ini. Container Docker Desktop tetap bisa menjangkaunya lewat `host.docker.internal`.
   - `ADDLOCAL=DefaultFeature`: memasang exporter **tanpa** aturan Windows Firewall. Jangan memakai `REMOVE=FirewallException` pada instalasi baru: Windows Installer menganggapnya uninstall, sehingga tidak ada yang terpasang walaupun exit code 0.
   - Uninstall: **Settings → Apps → windows_exporter**.
3. Aktifkan target:

   ```powershell
   Copy-Item monitoring\prometheus\scrape.d\windows-exporter.yml.example monitoring\prometheus\scrape.d\windows-exporter.yml
   Invoke-RestMethod -Method Post http://localhost:9090/-/reload
   ```

   File `*.yml` di folder `scrape.d` di-ignore git, jadi tidak ikut ter-commit ke setup Kali.
4. Cek target `windows` UP di `/targets`, lalu impor dashboard **16523** (*Windows Server Status Dashboard - Prometheus*) dengan datasource `Prometheus`.

   Sejak windows_exporter 0.30 beberapa metrik berganti nama (collector `cs` dihapus), sehingga dashboard lama di grafana.com banyak yang kosong. Dashboard 16523 paling cocok, tetapi beberapa query perlu diganti lewat **Edit** panel:

   | Di dashboard | Ganti menjadi |
   |---|---|
   | `windows_cpu_time_total` | `windows_cpu_time_seconds_total` |
   | `windows_cpu_core_frequency_mhz{...}` | `(windows_cpu_core_frequency_hertz{...} / 1e6)` |
   | `windows_os_physical_memory_free_bytes` | `windows_memory_physical_free_bytes` |
   | `windows_os_virtual_memory_bytes` | `windows_memory_commit_limit_bytes` |
   | `windows_os_virtual_memory_free_bytes{...}` | `(windows_memory_commit_limit_bytes{...} - windows_memory_committed_bytes{...})` |

   Panel *CPU Load per Process* tetap kosong, karena collector `process` tidak aktif secara default (collector ini cukup berat).

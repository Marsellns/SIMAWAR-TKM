# Keamanan SIMAWAR

Ringkasan kontrol keamanan aplikasi, hasil audit 8 Desember 2026, dan hal yang perlu dijaga saat mengembangkan fitur baru.

## Kontrol yang berlaku

- **Akun dan role.** Pendaftaran publik hanya bisa meminta viewer, viewer per modul, atau manager Presales. Role **admin tidak bisa diminta**. Approve hanya memberi role yang boleh diminta; permintaan lain (termasuk permintaan lama "admin") disetujui sebagai viewer. Admin baru dibuat oleh admin lain lewat **Kelola Pengguna → Make admin**, dengan mengetik ulang email target. Admin pertama dibuat lewat seeder `SIMASTER_INITIAL_ADMIN_*` (lihat `docs/deploy-cpanel.md`).
- **Jejak perubahan role.** Approve, Make admin, dan ubah akses dashboard dicatat di **Activity Log** (`App\Support\RoleChangeLog`) dengan nilai role lama → baru dan pelakunya.
- **Login.** Password minimal 12 karakter dengan huruf besar/kecil, angka, dan simbol. `/login` dibatasi 10 permintaan per menit per IP, dan 5 percobaan gagal per menit per kombinasi email + IP. Sesi diperbarui setelah login. Panel Filament memakai pembatas bawaan Filament.
- **Otorisasi.** Setiap route yang mengubah data memakai `role:admin` atau pemeriksaan di controller (Equipment Relocation, Presales). Viewer per modul dibatasi `RestrictDashboardAccess`.
- **File.** Dokumen dan foto disimpan di disk `private` dan disajikan lewat controller yang mewajibkan login. Upload dibatasi PDF atau JPG/PNG/WebP dengan ukuran maksimum.
- **Ekspor Excel.** Teks berawalan `=` diekspor sebagai teks, bukan formula (`App\Support\LiteralFormulaValueBinder`, diatur di `config/excel.php`). Ini mencegah formula injection dari data upload. Ekspor CSV tetap menulis teks apa adanya.
- **Header.** HSTS, `X-Frame-Options`, `nosniff`, `Referrer-Policy`, dan CSP. `img-src` hanya mengizinkan host yang dipakai (tile OpenStreetMap, jsDelivr, DataTables, Highcharts, ui-avatars). `'unsafe-eval'` tetap diperlukan karena Alpine.js milik Filament; `'unsafe-inline'` tetap ada karena banyak script inline.
- **Metrics.** `/api/metrics` (Prometheus) tidak memakai sesi; aksesnya dengan bearer token `METRICS_TOKEN` (48 karakter hex) yang dibandingkan memakai `hash_equals`. Token kosong = endpoint `404`. Route ini sengaja tanpa `throttle`, karena rate limiter memakai cache database dan endpoint harus tetap menjawab `simawar_database_up 0` saat MySQL mati. Isinya angka operasional agregat, tanpa data per site. Stack monitoring lokal hanya membuka Prometheus/Grafana di `127.0.0.1` (lihat `docs/monitoring.md`).
- **Dependency.** Workflow **Tests** menjalankan `composer audit` dan `npm audit --omit=dev --audit-level=high` di setiap pull request. Dependabot (`.github/dependabot.yml`) membuka PR update minor/patch Composer dan npm setiap Senin, serta GitHub Actions setiap bulan; versi mayor tetap diputuskan manual.

## Aturan untuk kode baru

- Data dari upload Excel atau input manual **tidak tepercaya**. Saat menyusun HTML di JavaScript, escape setiap nilai: `escapeAttr()` di Dashboard Utama, `esc()` di modul Infrastruktur, atau `.text()` di jQuery. `$('<div>').text(v).html()` tidak meng-escape tanda kutip, jadi jangan dipakai di atribut.
- Raw SQL hanya boleh menyisipkan ekspresi konstan dari kode; nilai dari user selalu lewat binding `?`.
- Jangan commit `.env`, isi `DATASET/`, dump SQL, atau file Excel/CSV/PDF data asli. Repository ini pernah bersifat publik.

## Tindakan di luar kode

- Jadikan repository GitHub **private**. Dokumentasi memuat path server, nama akun cPanel, domain, dan angka operasional.
- Commit `52e671c`, `8461c89`, dan `7fa3bb6` (September 2026) berisi PDF BAPSS, CSV kontrak Tagihan IPAS, dan CSV Cost Tracy. Commit itu tidak ada di GitHub dan tidak ada di branch mana pun; yang tersisa hanya ref checkpoint lokal agen (`refs/agents/.../checkpoints`), yang tidak ikut ter-push oleh `git push`. Jangan membuat branch dari commit itu. Cek dengan `git branch -a --contains 7fa3bb6` (hasil harus kosong).
- Setelah deploy, tinjau daftar admin di beta/production dan cabut admin yang tidak dikenal.
- Pertimbangkan MFA untuk admin (Filament 4 mendukung MFA aplikasi).

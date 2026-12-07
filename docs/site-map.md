# Site Map (Infrastruktur)

Menu **Infrastruktur Management → Site Map** (`/infrastruktur/site-map`) menampilkan site Sewa Lahan dan Combat pada satu peta.

- **Sumber koordinat:** hanya `latitude`/`longitude` yang sudah tersimpan di `source_details` baris Sewa Lahan dan Combat (dari upload modul atau input manual). Ejaan kunci yang diterima sama dengan halaman detail: `latitude`/`lat` dan `longitude`/`longtitude`/`lng`/`lon`; koma desimal diterima. Titik (0, 0) dan nilai di luar rentang diabaikan. Tidak ada geocoding alamat, import workbook Tracy, atau tabel lokasi baru. Pendekatan tersebut (PR #27) sudah di-revert.
- **Satu titik per Site ID per kategori:** status sewa dan tanggal akhir diambil dari kontrak dengan tanggal akhir terbaru. Koordinat dari baris lain milik site yang sama tetap dipakai bila kontrak terbaru tidak memiliki koordinat.
- **Warna marker:** status sewa (`LeaseStatus`). Cincin gelap menandai site loss pada periode P&L terbaru (baris anomali tidak dihitung). Cincin ungu menandai Anomali Pola atau kenaikan >50% pada periode tagihan terbaru. Popup menautkan ke Site 360°.
- **Jumlah site tanpa koordinat** ditampilkan di bawah peta. Isi kolom Latitude/Longitude pada upload atau input manual modul untuk menambahkannya.
- **Aset eksternal:** Leaflet 1.9.4 dan Leaflet.markercluster 1.5.3 dari `cdn.jsdelivr.net` (sudah diizinkan CSP), serta tile peta dari `tile.openstreetmap.org` (diizinkan oleh `img-src https:`). Bila jaringan kantor memblokir salah satunya, peta tidak tampil, tetapi halaman lain tidak terpengaruh.
- **Akses:** admin dan viewer semua modul. Viewer khusus modul ditolak oleh `RestrictDashboardAccess`.
- Data peta di-cache 1 jam per versi data laporan dan dihitung ulang setelah upload/edit.

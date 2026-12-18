# Driver Performance Monitor – Bosowa Taksi

Dashboard PHP satu halaman. Data dibaca langsung dari Google Sheets (12 sheet bulanan, mis. "Januari 2026"),
dihitung di server, lalu digambar dengan Chart.js. Cocok untuk GitHub + Vercel.

## Kolom spreadsheet yang dipakai
`Tanggal`, `Unit`, `Nama`, `Retase`, `Terima Pendapatan aplikasi`, `Channel` (kolom lain diabaikan).
Baris pertama tiap sheet harus berisi judul kolom. Nama sheet: `<Nama bulan> <tahun>`.

## Cara deploy
1. **Spreadsheet**: Bagikan > Akses umum > "Siapa saja yang memiliki link" > **Pelihat**.
   Catatan: siapa pun yang memegang link spreadsheet dapat melihat datanya.
2. **GitHub**: buat repository (disarankan private), lalu upload seluruh isi folder ini.
3. **Vercel**: Add New > Project > pilih repository. Framework Preset: *Other*. Tanpa build command.
4. Di *Settings > Environment Variables* isi:
   - `SHEET_ID` = bagian URL spreadsheet di antara `/d/` dan `/edit`
   - (opsional) `SHEET_YEAR`, `CACHE_TTL`, `MIN_WORK_DAYS` (lihat `.env.example`)
5. Deploy. Data baru di spreadsheet muncul setelah maksimal beberapa menit (`CACHE_TTL`).

> Website di Vercel dapat dibuka siapa saja yang tahu alamatnya. Untuk data nyata, aktifkan Vercel
> Authentication / password protection atau pakai data samaran selama masih prototype.

## Menjalankan di komputer
```
SHEET_ID=xxxx php -S localhost:8000 -t . api/index.php
```
Untuk uji tanpa internet, simpan tiap sheet sebagai CSV bernama `Januari 2026.csv`, dst., lalu jalankan dengan
`LOCAL_CSV_DIR=/folder/csv`.

## Aturan perhitungan
- **Bulan berjalan** = bulan terakhir yang sudah berisi data; periode = tanggal 1 s.d. tanggal terakhir data.
- **Rata-rata per driver per hari** = total dibagi jumlah kombinasi (driver, tanggal) yang bekerja.
- **Perbandingan bulan lalu** memakai rentang tanggal yang sama (1 s.d. tanggal terakhir data); bila bulan lalu
  lebih pendek, seluruh hari bulan lalu dihitung.
- Driver dikenali dari **Nama** (huruf besar, spasi dirapikan). Unit = unit yang paling sering dipakai bulan ini;
  kode unit dirapikan (`0R 016`, `OR 14` menjadi `OR 016`, `OR 014`).
- **Bottom 10** dan **peta produktivitas** hanya memuat driver dengan minimal `MIN_WORK_DAYS` hari kerja
  (default 5) agar driver yang baru masuk atau jarang kerja tidak mendominasi.

## Mengganti logo
Timpa `assets/logo.svg` dengan logo perusahaan (jika berformat PNG, ubah satu baris `<img>` di `api/lib/view.php`).

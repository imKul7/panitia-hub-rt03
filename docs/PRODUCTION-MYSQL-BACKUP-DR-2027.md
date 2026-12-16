# PANITIA HUB RT 03 — Arsitektur Production MySQL, Penyimpanan Privat, Backup & Disaster Recovery (Menuju 1 Juni 2027)

## 1. Pemisahan Tegas Mode Demo vs Production

Container Docker (`Dockerfile` + `docker/render-start.sh`) kini mendukung dua mode yang terisolasi tegas melalui `RT03_RUNTIME_MODE`:

| Parameter | Mode Preview / Demo (`demo`, default) | Mode Staging / Production (`production`) |
|---|---|---|
| `RT03_RUNTIME_MODE` | `demo` (default) | `production` |
| `RT03_DEMO_MODE` | Wajib `ephemeral` | **Ditolak** bila bernilai `ephemeral` |
| `DB_CONNECTION` | Wajib `sqlite` di `/tmp/rt03-preview.sqlite` | Wajib persisten (`mysql`, `mariadb`, atau `pgsql`) — SQLite **ditolak** |
| Auto `db:seed` | Ya (data struktur sample) | **TIDAK PERNAH** berjalan otomatis |
| Auto `migrate` | Ya | Default `false` (`RT03_AUTO_MIGRATE=true` hanya jika diizinkan eksplisit) |
| Cache Laravel | Tidak dicache | `config:cache`, `route:cache`, `view:cache` |

## 2. Konfigurasi Railway MySQL (Rekomendasi Utama)

`Dockerfile` sudah menyertakan ekstensi `pdo_mysql`, dan seluruh test suite kini diuji otomatis di CI terhadap **MySQL 8.0 strict mode** (`mysql-integration` pada `.github/workflows/quality-gate.yml`).

Variabel environment yang dibutuhkan saat Railway MySQL aktif (nilai rahasia hanya disimpan di Railway Variables, **jangan di Git**):

```dotenv
APP_NAME="PANITIA HUB RT 03"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...
APP_URL=https://panitia-hub-rt03.up.railway.app
APP_LOCALE=id
APP_FALLBACK_LOCALE=id

RT03_RUNTIME_MODE=production
RT03_AUTO_MIGRATE=false
TRUSTED_PROXIES=*
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

DB_CONNECTION=mysql
DB_HOST=${{MySQL.MYSQLHOST}}
DB_PORT=${{MySQL.MYSQLPORT}}
DB_DATABASE=${{MySQL.MYSQLDATABASE}}
DB_USERNAME=${{MySQL.MYSQLUSER}}
DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}
```

## 3. Penyimpanan Permanen Berkas Privat

Seluruh upload privat (foto profil, galeri, dokumen sekretariat, bukti transaksi) menggunakan `App\Support\PrivateStorage` yang dikendalikan lewat `RT03_PRIVATE_DISK`:

- **Opsi A — Railway Volume (`RT03_PRIVATE_DISK=local`)**:
  - Mount volume khusus di `/data/rt03-private` (JANGAN mount di `/app/storage` karena akan menimpa `storage/framework/*` dan `storage/logs`).
  - Set `RT03_PRIVATE_STORAGE_ROOT=/data/rt03-private`.
  - Pastikan kepemilikan volume writable oleh user `www-data` (startup script akan gagal cepat bila direktori tidak writable).
- **Opsi B — Private S3-Compatible Object Storage (Cloudflare R2 / AWS S3, `RT03_PRIVATE_DISK=s3`)**:
  - Bucket **privat** (tidak public-read); seluruh akses tetap melewati controller & otorisasi Laravel (`ProfileController`, `DocumentController`, `FinanceController`, `GalleryController`).
  - Pasang `league/flysystem-aws-s3-v3` saat pemilik menyetujui aktivasi S3/R2, lalu isi `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT`.

## 4. Target RPO / RTO & Prosedur Backup / Restore

- **RPO (Batas Toleransi Kehilangan Data):** Maksimal **24 jam** (backup otomatis harian pukul 02.00 WIB + snapshot manual wajib sebelum setiap migrasi/rilis).
- **RTO (Target Waktu Pemulihan):** Maksimal **30 menit** untuk pemulihan database + berkas privat di Railway.
- **Retensi:** Simpan 14 snapshot harian + 4 snapshot mingguan di penyimpanan terpisah (eksternal dari container Railway).

### Perintah Backup & Restore Terverifikasi SHA-256

```bash
# 1. Buat snapshot terverifikasi (database + seluruh file privat + manifest SHA-256)
php artisan panitia:backup --path=/path/ke/backup/rt03-20270601

# 2. Verifikasi integritas checksum tanpa mengubah data
php artisan panitia:restore /path/ke/backup/rt03-20270601 --verify-only

# 3. Pulihkan data (HANYA pada staging atau saat insiden terkonfirmasi)
php artisan panitia:restore /path/ke/backup/rt03-20270601 --confirm=RESTORE-RT03-VERIFIED
```

## 5. Batasan Rollback & Strategi Pemulihan

- Rollback image Docker saja **tidak** mengembalikan perubahan skema/data database.
- Seluruh migrasi produksi wajib bersifat **additive** (menambah tabel/kolom/indeks, bukan menghapus kolom aktif dalam satu rilis).
- Sebelum menjalankan migrasi di produksi: (1) jalankan `php artisan panitia:backup`, (2) uji migrasi + rollback di staging, (3) baru jalankan `php artisan migrate --force` di production.

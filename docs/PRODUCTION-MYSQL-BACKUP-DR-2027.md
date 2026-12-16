# PANITIA HUB RT 03 — Arsitektur Production MySQL, Penyimpanan Privat, Backup Terenkripsi & Disaster Recovery (Menuju 1 Juni 2027)

## 1. Pemisahan Tegas Mode Demo vs Production (Fail-Closed)

Container Docker (`Dockerfile` + `docker/render-start.sh`) memisahkan mode demo dan mode production secara ketat melalui `RT03_RUNTIME_MODE`:

| Parameter | Mode Preview / Demo (`demo`, default) | Mode Staging / Production (`production`) |
|---|---|---|
| `RT03_RUNTIME_MODE` | `demo` (default) | `production` |
| `RT03_DEMO_MODE` | Wajib `ephemeral` | **Ditolak** bila bernilai `ephemeral` |
| `DB_CONNECTION` | Wajib `sqlite` di `/tmp/rt03-preview.sqlite` | Wajib persisten (`mysql`, `mariadb`, atau `pgsql`) — SQLite **ditolak** |
| Private Storage Preflight | Tidak diwajibkan | **WAJIB LULUS** `php artisan panitia:preflight-storage --require-mount` (fail closed!) |
| Auto `db:seed` | Ya (data struktur sample) | **TIDAK PERNAH** berjalan otomatis |
| Auto `migrate` | Ya | Default `false` (`RT03_AUTO_MIGRATE=true` hanya jika diizinkan eksplisit) |
| Cache Laravel | Tidak dicache | `config:cache`, `route:cache`, `view:cache` |

## 2. Fail-Closed Persistent Private Storage

Seluruh upload privat (foto profil, galeri, dokumen sekretariat, bukti transaksi) menggunakan `App\Support\PrivateStorage`. Pada mode `production`, container **menolak menyala** jika preflight gagal:

- **Opsi A — Railway Volume (`RT03_PRIVATE_DISK=local`)**:
  - `RT03_PRIVATE_STORAGE_ROOT` **wajib diisi eksplisit** (misal `/data/rt03-private`). Default `/app/storage/app/private`, `/app/...`, dan `/tmp/...` **ditolak keras**.
  - Mount volume khusus di `/data/rt03-private` (JANGAN mount di `/app/storage` agar `storage/framework/*` dan `storage/logs` tidak tertimpa).
  - Preflight memverifikasi `/proc/mounts` (`--require-mount`) bahwa direktori benar-benar berada pada volume ter-mount **dan** menjalankan probe tulis → baca → hapus sebagai user `www-data`.
- **Opsi B — Private S3-Compatible Object Storage (Cloudflare R2 / AWS S3, `RT03_PRIVATE_DISK=s3`)**:
  - Preflight memverifikasi adapter `league/flysystem-aws-s3-v3` terpasang, kredensial lengkap, visibility bukan `public`, dan probe tulis → baca → hapus berhasil.
  - Seluruh akses berkas tetap melewati controller & otorisasi Laravel.

## 3. Backup Terenkripsi (AES-256-GCM) & Terautentikasi (HMAC-SHA256)

Data pribadi peserta/wali anak dan transaksi keuangan **tidak boleh** disimpan dalam backup plaintext di container sementara.

- **Kerahasiaan & Autentikasi:** Seluruh payload database (`database.ndjson.enc`) dan berkas privat (`files/*.enc`) dienkripsi dengan **AES-256-GCM** (IV acak 12-byte + auth tag 16-byte), sedangkan `manifest.json` ditandatangani dengan **HMAC-SHA256** (`manifest.sig`) menggunakan kunci turunan HKDF dari `RT03_BACKUP_ENCRYPTION_KEY`.
- **Integritas (terpisah dari autentikasi):** SHA-256 checksum plaintext & ciphertext dicatat pada `manifest.json` dan diverifikasi sebelum restore.
- **Konsistensi Snapshot & Hemat Memori:** Ekspor database berjalan dalam satu transaksi `REPEATABLE READ` (pada MySQL/MariaDB) dan di-stream per 500 baris (`chunkById`) ke NDJSON, tidak menumpuk seluruh tabel di RAM sekaligus.
- **Penyimpanan Terpisah & Retensi:** Pada `production`, `panitia:backup` mewajibkan disk eksternal (`RT03_BACKUP_DISK`), menolak path di dalam `public/`, langsung menjalankan `verify()` pasca-backup, dan menerapkan retensi (`--keep=14`).
- **Restore Atomik & Guard Production:**
  - Sebelum menghapus data, `restore()` memverifikasi HMAC, dekripsi GCM, checksum, daftar migrasi (`schema_migrations`), dan seluruh tabel/kolom.
  - Seluruh penghapusan & penulisan tabel berjalan di dalam **satu `DB::transaction()`** — jika gagal di tengah tabel mana pun, seluruh transaksi di-rollback sehingga database **tidak pernah** kosong atau setengah pulih.
  - Pada `APP_ENV=production`, `panitia:restore` diblokir kecuali maintenance env `RT03_ALLOW_PRODUCTION_RESTORE=true` **dan** `--confirm=RESTORE-RT03-VERIFIED` diberikan secara eksplisit.

### Perintah Operasional

```bash
# 1. Buat backup terenkripsi & unggah ke disk eksternal (retensi 14 snapshot lokal)
php artisan panitia:backup --disk=s3 --keep=14

# 2. Verifikasi autentikasi HMAC, dekripsi GCM, checksum, dan skema (read-only)
php artisan panitia:restore rt03-20270601-020000 --from-disk=s3 --verify-only

# 3. Pulihkan dari disk eksternal pada staging atau maintenance window terotorisasi
php artisan panitia:restore rt03-20270601-020000 --from-disk=s3 --confirm=RESTORE-RT03-VERIFIED
```

## 4. Target RPO / RTO (Status: Target Operasional — Belum Terbukti Live)

- **Target RPO:** ≤ 24 jam (backup harian terjadwal ke storage eksternal + snapshot wajib sebelum migrasi).
- **Target RTO:** ≤ 30 menit.
- **Catatan Kejujuran Status:** Siklus **Backup → Wipe → Restore → Verify** (termasuk rollback saat kegagalan di tengah restore dan restore dari disk eksternal) telah **terbukti secara otomatis** di SQLite dan MySQL 8.0 CI, namun **target RPO/RTO operasional belum boleh dinyatakan terpenuhi** sebelum dibuktikan lewat simulasi nyata pada environment staging Railway dengan MySQL & storage persisten aktif.

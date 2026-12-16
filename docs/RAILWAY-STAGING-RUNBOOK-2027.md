# PANITIA HUB RT 03 — Runbook Railway Staging (Terisolasi, Persisten & Siap Uji)

> **Prinsip Mutlak:** Environment `staging` terpisah total dari `production` (`panitia-hub-rt03`). Jangan pernah menghubungkan database, volume, atau bucket `staging` dengan `production`. Jangan jalankan provisioning berbayar sebelum pemilik menyetujui estimasi biaya.

---

## 1. Arsitektur Environment Staging Terisolasi

Di dalam Railway project `lively-art`, buat environment baru bernama **`staging`** (terpisah dari `production`) berisi:

1. **Service Web:** `panitia-hub-rt03-staging` — **deploy langsung dari branch PR #27 (`feat/production-readiness-2027-rt03`)** tanpa melakukan merge ke `main` dan tanpa menyentuh service `panitia-hub-rt03` production. Nonaktifkan auto-deploy production sampai seluruh uji staging & UAT lulus.
2. **Database Service:** `MySQL-staging` (Railway MySQL 8.0 terkelola, terhubung lewat Railway Private Network `${{MySQL.MYSQLHOST}}`).
3. **Persistent Storage (Pilih Salah Satu):**
   - **Opsi A (Paling Sederhana — Railway Volume):** Mount Railway Volume pada **`/data/rt03-private`** di service `panitia-hub-rt03-staging`. Startup script (`docker/render-start.sh`) otomatis menginisialisasi `chown www-data:www-data` + `chmod 0750`, menurunkan hak akses via `setpriv`, lalu menjalankan `panitia:preflight-storage --require-mount` sebagai `www-data`.
   - **Opsi B (Paling Tahan Bencana — Cloudflare R2 / S3 Privat):** Pasang `league/flysystem-aws-s3-v3`, buat bucket privat terpisah `rt03-staging-private`, set `RT03_PRIVATE_DISK=s3`, **dan wajib** set `RT03_RECOVERY_STORAGE_ROOT=/data/rt03-recovery` (volume kecil persisten) atau `RT03_BACKUP_DISK=s3` agar metadata recovery tidak pernah jatuh ke filesystem ephemeral container.
4. **Backup Eksternal Terpisah:** Bucket privat Cloudflare R2 / S3 `rt03-staging-backups` (`RT03_BACKUP_DISK=s3`) + jadwal harian (Railway Cron / GitHub Actions terjadwal) menjalankan `php artisan panitia:backup --disk=s3 --keep=14`.

---

## 2. Daftar Environment Variables Staging (Tanpa Nilai Rahasia)

```dotenv
APP_NAME="PANITIA HUB RT 03 (STAGING)"
APP_ENV=staging
APP_DEBUG=false
APP_KEY=base64:<generate-unik-untuk-staging>
APP_URL=https://<domain-staging-railway>
APP_LOCALE=id
APP_FALLBACK_LOCALE=id

# Mode production-like persisten (fail-closed)
RT03_RUNTIME_MODE=production
RT03_AUTO_MIGRATE=false
TRUSTED_PROXIES=*

# Session, Cache & Maintenance Mode PERSISTEN di MySQL (bertahan saat container restart/diganti)
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database
APP_MAINTENANCE_DRIVER=cache
APP_MAINTENANCE_STORE=database

# Railway MySQL 8.0 Private Network
DB_CONNECTION=mysql
DB_HOST=${{MySQL.MYSQLHOST}}
DB_PORT=${{MySQL.MYSQLPORT}}
DB_DATABASE=${{MySQL.MYSQLDATABASE}}
DB_USERNAME=${{MySQL.MYSQLUSER}}
DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}

# Private Storage Persisten (Opsi A: Railway Volume)
RT03_PRIVATE_DISK=local
RT03_PRIVATE_STORAGE_ROOT=/data/rt03-private
RT03_REQUIRE_VOLUME_MOUNT=true

# Backup Terenkripsi AES-256-GCM + HMAC-SHA256
RT03_BACKUP_ENCRYPTION_KEY=base64:<openssl-rand-base64-32-simpan-di-password-manager>
RT03_BACKUP_DISK=s3
RT03_ALLOW_PRODUCTION_RESTORE=false
```

> **Catatan Keamanan Kunci:** Simpan salinan `RT03_BACKUP_ENCRYPTION_KEY` secara offline di password manager pengurus inti (terpisah dari Railway). Tanpa kunci ini, backup terenkripsi tidak dapat didekripsi.

---

## 3. Langkah Bootstrap Awal Staging (Setelah Disetujui Pemilik)

1. Deploy image Docker ke `panitia-hub-rt03-staging` dan pastikan healthcheck `GET /up` mengembalikan HTTP `200`.
2. Periksa log startup: pastikan muncul:
   - `Preflight private storage LULUS ... Volume Mount : TERVERIFIKASI`
   - `PANITIA HUB RT03 starting as www-data in persistent staging mode (DB=mysql, disk=local).`
3. Jalankan migrasi & seeder struktur dasar sekali saja (BUKAN `DemoRoleAccountsSeeder` di production):
   ```bash
   php artisan migrate --force
   php artisan db:seed --force
   php artisan panitia:admin
   ```

---

## 4. Protokol Verifikasi Wajib di Staging (Restart, Redeploy, Backup & Recovery)

1. **Uji Persistensi Restart & Redeploy:**
   - Login sebagai Super Admin staging → buat 1 akun panitia uji, 1 tugas, 1 lomba, 1 peserta uji, 1 transaksi + unggah bukti, 1 dokumen privat, dan 1 foto galeri.
   - Restart service `panitia-hub-rt03-staging` → verifikasi seluruh data DB, bukti transaksi, dokumen, dan foto masih terbuka normal.
   - Trigger redeploy commit yang sama → verifikasi seluruh data DB dan file tetap utuh 100%.
2. **Uji Backup Terenkripsi & Restore:**
   - Jalankan `php artisan panitia:backup --disk=s3 --maintenance`.
   - Verifikasi remote snapshot: `php artisan panitia:restore <prefix> --from-disk=s3 --verify-only`.
   - Uji drill restore pada staging: `php artisan panitia:restore <prefix> --from-disk=s3 --confirm=RESTORE-RT03-VERIFIED` dan catat waktu aktual (RTO aktual).
3. **Uji Prosedur Recovery Manual Pasca-Crash:**
   - Jika container mati di tengah `files_promoting`, container baru otomatis mendeteksi jurnal pada `/data/rt03-private/.rt03-recovery/journals/` dan memblokir seluruh POST/PATCH/DELETE dengan HTTP `503`.
   - Operator memeriksa jurnal, lalu menjalankan:
     ```bash
     php artisan panitia:restore /data/rt03-private/.rt03-recovery/pre-restore-snapshots/<nama-pre-snapshot> --confirm=RESTORE-RT03-VERIFIED
     php artisan up
     ```
   - Jurnal lama otomatis ditandai `resolved_by_manual_recovery` dan akses tulis kembali normal.

---

## 5. Estimasi Resource & Biaya Operasional (Skala Panitia RT 03)

Estimasi wajar untuk ~15–30 panitia aktif + ratusan warga pengunjung portal (berdasarkan tarif publik Railway Hobby & Cloudflare R2; verifikasi tarif terbaru di dashboard billing sebelum aktivasi):

| Komponen | Spesifikasi Perkiraan | Estimasi Biaya / Bulan |
|---|---|---|
| **Railway Hobby Plan** | Base subscription (termasuk \$5 usage credit) | ~\$5 / bulan |
| **Web Service (FrankenPHP + Caddy)** | 0.25–0.5 vCPU, 256–512 MB RAM | ~\$2–\$4 / bulan *(tertutup sebagian credit)* |
| **Railway MySQL 8.0** | 0.25 vCPU, 256–512 MB RAM, < 1 GB disk | ~\$2–\$4 / bulan |
| **Railway Volume (`/data/rt03-private`)** | 1–5 GB (dokumen, bukti kas, foto) | ~\$0.25–\$1.25 / bulan |
| **Backup Eksternal (Cloudflare R2 Privat)** | < 10 GB penyimpanan + enkripsi AES-256-GCM | \$0 (Free Tier R2 hingga 10 GB) |
| **Total Estimasi (1 environment)** | Production saja (atau Staging sementara 1–2 bulan) | **~\$5–\$10 / bulan** |

> **Saran Hemat Biaya:** Environment `staging` cukup diaktifkan selama fase pengujian (April–Mei 2027), lalu dapat di-pause/dihapus setelah go-live **1 Juni 2027** agar biaya tetap minimal.

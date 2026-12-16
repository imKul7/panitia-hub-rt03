# PANITIA HUB RT 03 — Arsitektur Production MySQL, Penyimpanan Privat, Backup Terenkripsi & Disaster Recovery (Menuju 1 Juni 2027)

## 1. Pemisahan Tegas Mode Demo vs Production (Fail-Closed)

Container Docker (`Dockerfile` + `docker/render-start.sh`) memisahkan mode demo dan mode production secara ketat melalui `RT03_RUNTIME_MODE`:

| Parameter | Mode Preview / Demo (`demo`, default) | Mode Staging / Production (`production`) |
|---|---|---|
| `RT03_RUNTIME_MODE` | `demo` (default) | `production` |
| `RT03_DEMO_MODE` | Wajib `ephemeral` | **Ditolak** bila bernilai `ephemeral` |
| `DB_CONNECTION` | Wajib `sqlite` di `/tmp/rt03-preview.sqlite` | Wajib persisten (`mysql`, `mariadb`, atau `pgsql`) — SQLite **ditolak** |
| Privilege Container | Privilege drop ke `www-data` via `setpriv` | Inisialisasi `0750 www-data:www-data` pada volume mount, lalu drop ke `www-data` via `setpriv` (PHP/FrankenPHP **tidak pernah** berjalan sebagai `root`) |
| Private Storage Preflight | Tidak diwajibkan | **WAJIB LULUS** `php artisan panitia:preflight-storage --require-mount` sebagai `www-data` (fail closed!) |
| Auto `db:seed` | Ya (data struktur sample) | **TIDAK PERNAH** berjalan otomatis |
| Auto `migrate` | Ya | Default `false` (`RT03_AUTO_MIGRATE=true` hanya jika diizinkan eksplisit) |

## 2. Fail-Closed Persistent Private Storage & Railway Volume

- **Opsi A — Railway Volume (`RT03_PRIVATE_DISK=local`)**:
  - `RT03_PRIVATE_STORAGE_ROOT` **wajib diisi eksplisit** (misal `/data/rt03-private`). Default `/app/storage/app/private`, `/app/...`, dan `/tmp/...` **ditolak keras**.
  - Railway Volume sering ter-mount sebagai `root:root`. Startup script menerapkan `chown www-data:www-data` + `chmod 0750` (bukan `777`) hanya pada direktori volume tersebut, lalu langsung menurunkan hak akses ke `www-data` via `setpriv` sebelum menjalankan Artisan atau FrankenPHP.
  - Preflight memverifikasi `/proc/mounts` (mengabaikan `tmpfs`, `overlay`, `ramfs`, dll. agar tidak ada false positive) **dan** menjalankan probe tulis → baca → hapus sebagai `www-data`.
  - **Status pengujian:** Teruji pada Docker volume nyata di GitHub Actions CI (`render-preview.yml`); **live Railway Volume pada cloud Railway masih berstatus NOT TESTED** sampai staging Railway diprovisioning.
- **Opsi B — Private S3-Compatible Object Storage (Cloudflare R2 / AWS S3, `RT03_PRIVATE_DISK=s3`)**:
  - Preflight memverifikasi adapter `league/flysystem-aws-s3-v3`, kredensial, visibility bukan `public`, dan probe tulis → baca → hapus.

## 3. Backup Terenkripsi Zero-Plaintext & Konsistensi DB + File

- **Zero Plaintext on Disk:** Ekspor database di-stream per 500 baris (`chunkById`) dalam transaksi `REPEATABLE READ` (MySQL/MariaDB) dan langsung dienkripsi per-frame **AES-256-GCM** ke `database.ndjson.enc`. Tidak ada file plaintext database sementara yang pernah ditulis ke disk.
- **Konsistensi DB ↔ File:** Hanya berkas privat yang direferensikan oleh snapshot DB (`users.avatar_path`, `documents.file_path`, `financial_transactions.proof_file`, `gallery_items.file_path`) yang dibackup. Upload baru setelah transaksi DB tidak merusak snapshot; jika berkas yang direferensikan terhapus saat backup berjalan, backup **gagal secara eksplisit (fail closed)**. Untuk quiescence penuh di production, gunakan `php artisan panitia:backup --maintenance`.
- **Integritas vs Autentikasi:** SHA-256 checksum mencatat integritas plaintext & ciphertext; **AES-256-GCM auth tag** + **HMAC-SHA256 (`manifest.sig`)** menjamin kerahasiaan & autentikasi kriptografis menggunakan kunci turunan HKDF dari `RT03_BACKUP_ENCRYPTION_KEY`.
- **External Disk Commit Marker & Re-Verification:** Saat unggah ke disk eksternal (`--disk=` / `RT03_BACKUP_DISK`), `manifest.sig` diunggah paling akhir sehingga unggahan parsial tidak pernah lolos verifikasi. Segera setelah unggah selesai, snapshot diunduh kembali ke direktori sementara (`0700`) dan diverifikasi ulang penuh.

## 4. Batasan Atomicity Lintas Database & Filesystem + Strategi Recovery Restore

Transaksi SQL (`DB::transaction`) **tidak dapat** membuat penulisan filesystem/object storage menjadi atomik bersama commit SQL. Karena itu, `BackupRestoreService::restore()` menerapkan **Two-Phase Restore dengan Pre-Restore Snapshot & Compensating Rollback**:

1. **Maintenance Mode & Exclusive Lock:** `panitia:restore` mengaktifkan `php artisan down` (memblokir akses tulis) dan mengambil lock eksklusif `rt03:restore-exclusive-lock`.
2. **Pre-Validation & Pre-Restore Snapshot:** Memverifikasi HMAC, dekripsi GCM, checksum, daftar migrasi, seluruh tabel/kolom, ruang disk bebas, dan izin tulis storage; kemudian mengambil snapshot terenkripsi kondisi saat ini (`storage/app/pre-restore-snapshots/rt03-pre-*`) serta mencatat status di jurnal audit (`storage/app/restore-journals/*.json`).
3. **Phase A (Atomic DB Transaction):** Menghapus & mengisi ulang seluruh tabel dalam satu `DB::transaction()`. Jika gagal di tengah tabel mana pun, transaksi SQL di-rollback otomatis dan data lama tetap utuh.
4. **Phase B (Controlled File Promotion + Compensating Rollback):** Jika penulisan file gagal *setelah* DB commit (disk penuh, storage terputus, dll.), sistem otomatis menjalankan **compensating rollback** (mengembalikan DB dan file privat dari snapshot pra-restore). Jika compensating rollback juga gagal, aplikasi **tetap dipertahankan dalam maintenance mode** dengan laporan eksplisit dan path snapshot pra-restore untuk pemulihan manual — tidak pernah mengklaim database tidak berubah secara palsu.

## 5. Target RPO / RTO (Belum Terbukti Live)

- **Target RPO:** ≤ 24 jam. **Target RTO:** ≤ 30 menit.
- Seluruh skenario kegagalan (kegagalan tengah DB restore, kegagalan file pasca-DB commit + compensating rollback, upload/hapus saat backup, unggahan eksternal parsial) telah teruji otomatis di SQLite & MySQL 8.0 CI, namun **target RPO/RTO operasional belum terpenuhi** sebelum dibuktikan pada staging Railway live.

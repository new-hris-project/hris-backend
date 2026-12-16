# Struktur database ESS dan Talent untuk full-api (16-12-2026)

Jawaban untuk laporan: Shift Setting gagal karena `ess_master_api.mst_shift_assignment` tidak ada, dan skrip `10-*.sql` sampai `70-*.sql` tidak ada di git.

## Penyebab

Skrip struktur hanya ada di komputer tim Evan. Semua `*.sql` diabaikan oleh `.gitignore`, jadi skrip itu tidak pernah ikut ter-commit. Sekarang sudah ada di `hris-backend/database/full-api/`.

| File | Database | Tabel |
|---|---|---|
| `10-ess_master.sql` | `ess_master_api` | 38 |
| `20-ess_transaction.sql` | `ess_transaction_api` | 51 + 2 fungsi |
| `30-hr_access.sql` | `hr_access_api` | 17 |
| `50-talent_recruitment.sql` | `talent_recruitment_api` | 79 |
| `60-talent_development.sql` | `talent_development_api` | 19 |
| `70-psikotes.sql` | `psikotes_api` | 13 |

- Diambil dari database full-api tim Evan yang berjalan pada 16-12-2026, jadi semua perubahan sampai tanggal itu sudah termasuk.
- Hanya struktur, tanpa data.
- Aman untuk database yang sudah berisi tabel: hanya tabel dan fungsi yang belum ada yang dibuat. Tabel dan data yang sudah ada tidak disentuh.
- `30` dan `70` tidak perlu dijalankan kalau login dan psikotes sudah jalan.

## Langkah

Jalankan dari folder `hris-backend`, setelah `git pull origin full-api`. Backup keempat database dulu.

1. Lihat apa yang kurang. Skrip ini hanya membaca:
   ```powershell
   $env:APP_ENV='hrisapi'
   ..\tools\php\php.exe database\full-api\check-structure.php
   ```
   Kalau database terbaca 0 tabel padahal ada isinya, akun `DB_USERNAME` belum punya akses ke database itu.
2. Buat tabel dan fungsi yang belum ada. Pakai klien MySQL dengan akun yang boleh membuat tabel:
   ```powershell
   mysql -u <akun> -p ess_master_api -e "source database/full-api/10-ess_master.sql"
   mysql -u <akun> -p ess_transaction_api -e "source database/full-api/20-ess_transaction.sql"
   mysql -u <akun> -p talent_recruitment_api -e "source database/full-api/50-talent_recruitment.sql"
   mysql -u <akun> -p talent_development_api -e "source database/full-api/60-talent_development.sql"
   ```
   `build-structure.ps1` tidak dipakai di sini, karena skrip itu berhenti kalau databasenya sudah ada. Jangan memakai `-Recreate`: databasenya akan dihapus.
3. Jalankan lagi `check-structure.php`.
   - **Missing columns:** jalankan perintah `ALTER TABLE` yang dicetak.
   - **Different types:** periksa dulu sebelum mengubah. Untuk `mst_template_medical_assignment.field`, pakai `hris-ess-recruitment/api-employee-self-service/database/sql/2026_12_12_template_medical_kewarganegaraan.sql`.
   - Ulangi sampai muncul "OK: the structure is complete."
4. Buka lagi Shift Setting dan layar ESS lainnya.

## Daftar tabel

Daftar lengkap keempat database ada di file SQL di atas, dan `check-structure.php` sudah membandingkannya. `SHOW CREATE TABLE` untuk `mst_shift_assignment` ada di `10-ess_master.sql`.

## MySQL 8.4 dan MariaDB

- Tim Evan memakai **MariaDB**. `ADD COLUMN IF NOT EXISTS` memang hanya ada di MariaDB.
- `2026_12_15_mst_hotel_email.sql` sudah diubah agar jalan di keduanya. Kolom `email` yang sudah ditambahkan manual tidak perlu diubah.
- File struktur di atas ditulis tanpa sintaks khusus MariaDB, dan aturan foreign key MySQL 8.4 sudah diperiksa. **Uji jalannya baru di MariaDB 13, belum di MySQL 8.4.** Kalau ada error, kirim nama file, nomor baris, dan pesannya.
- File SQL berikutnya harus jalan di MySQL dan MariaDB.

## Yang perlu diketahui

- **Data tidak ikut.** Tabel baru kosong, jadi layar bisa terbuka dengan daftar kosong. Isi master (misalnya shift) diisi dari layar HRIS atau diminta terpisah ke Evan.
- Nilai default `users.password` di `30-hr_access.sql` sengaja dihilangkan, karena berupa password terenkripsi.
- Koreksi: pesan sebelumnya menyebut `60-talent_development.sql` sudah ada di repo. Saat itu file tersebut belum ter-commit.

## Hasil uji (MariaDB, database sementara)

| Uji | Hasil |
|---|---|
| Database kosong, 6 file | Sama dengan database `_api` tim Evan, kecuali default password di atas |
| File yang sama dijalankan dua kali | Tanpa error |
| 3 tabel, 2 kolom, dan 1 fungsi dihilangkan, 1 enum dipersempit | Semuanya terdeteksi; sesudah langkah 2 dan 3: "OK" |
| Data di tabel yang sudah ada | Tetap |
| SQL kolom `email` hotel, kolom sudah ada dan belum ada | Keduanya benar |

## Perubahan field & kontrak data (untuk developer / AI)

Tidak ada perubahan tabel, field, atau API. Yang baru hanya file struktur, `check-structure.php`, dan pengecualian `.gitignore` untuk `database/full-api/*.sql`.

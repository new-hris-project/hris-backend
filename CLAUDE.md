# CLAUDE.md: full-api (branch `full-api`)

Dibaca oleh AI kedua tim (tim HRIS dan tim Evan). Diperbarui di **setiap langkah**.
Aturan commit dan changelog tetap di `AGENTS.md`.

Terakhir diperbarui: 12-12-2026 (modul tim Evan lepas dari DB lama; endpoint v1 untuk aplikasi publik; C&B portal lepas dari `payroll_2026`; opsi 2: aplikasi publik tanpa salinan data HRIS).

---

## 1. Ringkasan dan aturan

- **full-api:** aplikasi lain (login, ESS, portal, psikotes, web-career) membaca data HRIS lewat **API HRIS**. LegacySync dihapus; `hr_master_2026`, `hr_transaksi_2026` dan `payroll_2026` tidak dipakai lagi dan menjadi arsip.
- **WAJIB (keputusan user, 11-12-2026): tidak ada kode yang konek ke database lama.** Berlaku untuk kedua tim dan semua aplikasi (`hris-backend`, api-users-new, api-ess, portal, recruitment-login, psikotes). Yang dipakai hanya database baru berakhiran `_api` (`hris_api`, `hr_access_api`, `ess_master_api`, `ess_transaction_api`, `talent_development_api`, `talent_recruitment_api`, `psikotes_api`, `ess_hris_cache_api`) dan API HRIS. Database lama (`hr_master_2026`, `hr_transaksi_2026`, `payroll_2026`, `hr_access`, `ess_master`, `ess_transaction`, `talent_*`, `psikotes`, `prod_*`, `src_*`) **tidak boleh** dibaca atau ditulis, baik lewat koneksi, prefix `schema.table`, maupun env `DB_*_DATABASE`. Data yang belum ada di database baru dimintakan ke pemilik datanya (struktur/API), tidak dibaca dari database lama. Penjaga: `NoLegacyDatabases` (bagian 6.2).
- **Keputusan pengguna 11-12-2026: production lokal vs publik, pilihan 1.**
  - Web HRIS (hris-backend + frontend) = **lokal** (jaringan kantor). Mobile ESS, web-career, web psikotes = **publik**.
  - **API untuk aplikasi publik dibuat di API aplikasinya sendiri, bukan di hris-backend:** mobile ESS → api-employee-self-service; web-career → api-portal-recruitment + api-recruitment-login; psikotes → api-psikotes. Klien publik tidak pernah memanggil hris-backend.
  - hris-backend hanya menyediakan **data HRIS mentah yang umum** lewat API v1 (`/hris-api/v1`: karyawan, keluarga, atasan, master, SO, dll.), dipakai bersama semua aplikasi. Tidak ada endpoint baru yang khusus untuk satu layar mobile/web-career di hris-backend. Kalau jenis data HRIS belum ada di v1 (mis. slip gaji) dan dibutuhkan aplikasi publik, **tim Evan yang membuat** endpoint v1 umumnya (keputusan user 11-12-2026, bagian 8).
  - Logika khusus aplikasi (susunan layar, aturan ESS/portal) ada di API publiknya. Endpoint lama `hris-ess/*` yang khusus mobile (mis. `facecard`, `role-holders`) dipindah bertahap ke api-ess (tetap jalan sampai dipindah). Alur yang prosesnya milik HRIS (offboarding/clearance, personal data change, New Employee) tetap di HRIS; API publik punya endpoint sendiri yang meneruskan ke API HRIS.
  - Cara API publik mendapat data HRIS: **tanya API HRIS v1 saat dibutuhkan, tanpa salinan dan tanpa cache** (keputusan user 12-12-2026, "opsi 2"; menggantikan salinan api-ess `ess_hris_cache_api` + `hris:cache-sync`, yang sudah dihapus dari kode). api-ess membaca lewat koneksi `hrisv1` (`app/Hris/HrisLive`: tabel di memori per permintaan, diisi dari API v1); portal dan api-users-new tanpa cache. Data yang diubah di HRIS terlihat pada permintaan berikutnya; bila API HRIS tidak bisa dihubungi, aplikasi publik menjawab error (bukan data basi). API publik **tidak pernah** membaca database HRIS langsung. Detail: `hris-web-frontend/docs/QA-OPSI-2-TANPA-SALINAN-12-12-2026.md`.
  - **Jaringan (pilihan 1):** IT membuka akses HTTPS ke server HRIS **hanya** untuk path API (`/hris-api/v1`, `/hris-ess`, `/hris-bridge`) dan **hanya** dari IP server API publik (allowlist) atau lewat VPN antar-server; web HRIS + login HR tetap hanya dari kantor. Pengaman: service key per aplikasi, batas panggilan per menit, log panggilan. Database `_api` milik aplikasi publik (ESS, portal, psikotes, login) diletakkan di sisi publik.
  - Semua kode berikutnya (kedua tim) wajib mengikuti keputusan ini.
- **Satu pemilik per database.** Hanya pemiliknya yang membaca dan menulis tabelnya langsung.
- **UI/UX tidak berubah.** Folder `hris-web-frontend/prototype/` tidak diubah kecuali disetujui Evan. Bentuk respons API sama dengan `main`.
- **`main` = arsip/patokan.** Tidak ada commit ke `main`, tidak ada force-push, tidak ada merge ke `main` tanpa persetujuan kedua tim.
- **Rahasia:** hanya **nama** variabel `.env` yang ditulis. Tidak ada password, key, atau data karyawan asli di repo.
- **Data tidak boleh hilang.** Data yang tidak bisa dipindah dilaporkan, tidak dibuang.
- **Nama:** branch, folder dan proyek `full-api`; database berakhiran `_api`; port aplikasi 3388, MariaDB 3308. Nama, port dan file yang kita buat tidak memakai angka empat.
- **Pemisahan lokasi:** "3300" (UAT berjalan, `main`, MariaDB 3307) dan "3388" (full-api, MariaDB 3308) ada di drive yang berbeda. Tidak ada file di satu sisi yang merujuk path drive sisi lain. Perbaikan UAT masuk ke `full-api` hanya lewat merge `main` dari GitHub, tidak dengan menyalin file. Scan path drive sebelum setiap commit.
- ~~**Siap PostgreSQL**~~ **DIBATALKAN 11-12-2026 (user + Evan, lihat bagian 8):** full-api tetap di **MariaDB**. Kode baru tetap tidak boleh memakai join lintas database (aturan satu pemilik database), tetapi fungsi khusus MySQL (`GROUP_CONCAT`, `IFNULL`, `DATE_FORMAT`, `ON DUPLICATE KEY`, backtick) boleh dipakai.

### Pembagian tim

| | Tim HRIS | Tim Evan |
|---|---|---|
| Modul HRIS | Core HR, Payroll, System, struktur organisasi (SO) | Time & Benefits (Leave, Time, Medical, Business Trip), Talent (Recruitment, Development) |
| Aplikasi | API HRIS (`hris-backend`) | api-users-new, api-ess, portal, psikotes, web-career, mobile ESS |
| Database | **semua** perubahan struktur dan pemindahan data | menyesuaikan aplikasinya ke database baru dan ke API |

Kode tim Evan di repo ini **tidak diubah tim HRIS**: `BusinessTrip*`, `Medical*`, `Dinas*`, `ESS*`/`ESSInput*`, `Idp*`, `TalentDevelopment*`, `Development*`, `LeaveRequest*`, `TimeEss*`, `Recruitment*`, `EssOnBehalf`, `LegacyModule*`. Dampaknya dicatat di bagian 9.

---

## 2. Peta database

### 2.1 Database lama → baru

| Lama | Baru | Pemilik |
|---|---|---|
| `hris_full` (3300) | `hris_api` | HRIS |
| `ess_master` | `ess_master_api` | ESS (Evan) |
| `ess_transaction` | `ess_transaction_api` (+ `notification`, `notification_recipient`, `notification_target`, `approval_email_token` dari `hr_master_2026`) | ESS (Evan) |
| `hr_access` | `hr_access_api` (+ `users`, `personal_access_token`, `personal_access_token_details` dari `hr_master_2026`) | api-users-new (Evan) |
| `talent_recruitment` | `talent_recruitment_api` (tanpa `mst_talent_request_rule`) | portal (Evan) |
| `talent_development` | `talent_development_api` (tanpa sisa informance) | ESS (Evan) |
| `psikotes` | `psikotes_api` | psikotes (Evan) |
| `hr_master_2026`, `hr_transaksi_2026`, `payroll_2026` | tidak dibuat ulang; arsip | |
| `talent_acquisition`, `corpu` | tidak dipakai | |

Semua database `_api` diambil dari **saat snapshot yang sama**.

### 2.2 Per tabel (langkah 2, 11-12-2026)

| Database baru | Tabel | Dari |
|---|---:|---|
| `hris_api` | 56 (48 + 8) | semua tabel `hris_full` lewat migration Laravel (kolom sama persis: 684 kolom, dicek per tipe, null dan collation), ditambah struktur organisasi: `mst_struktur_organisasi`, `mst_struktur_organisasi_detail` (dari `hr_master_2026`), `trn_struktur_organisasi`, `trn_struktur_organisasi_coordinated`, `trn_so_change_request`, `trn_so_change_request_approval`, `trn_so_change_request_so_detail`, `trn_so_change_request_trn_people` (dari `hr_transaksi_2026`). Nama tabel dan kolom SO tetap seperti lama supaya id dan kode lama tetap cocok. |
| `ess_master_api` | 40 | semua `ess_master` |
| `ess_transaction_api` | 51 | semua `ess_transaction` + `notification`, `notification_recipient`, `notification_target`, `approval_email_token` |
| `hr_access_api` | 17 | semua `hr_access` + `users`, `personal_access_token`, `personal_access_token_details` |
| `talent_recruitment_api` | 80 | semua `talent_recruitment` kecuali `mst_talent_request_rule` (diganti master `ptk-rules`) |
| `talent_development_api` | 19 | tanpa sisa informance: `roles_00_*`, `trn_inspection_*`, `trn_knowledge_*`, `trn_memo_*`, `trn_notes_*` (tetap di arsip) |
| `psikotes_api` | 13 | semua `psikotes` |

Master kecil dari `hr_master_2026` (`mst_kop_surat`, `mst_tipe_ptkp`, `mst_terminasi`, dan lain-lain) tidak menjadi tabel: isinya dipindah ke koleksi `master_records` di langkah 3.

Semua database `_api`: InnoDB, `utf8mb4`. Collation `utf8mb4_general_ci`, kecuali kolom yang tadinya `*_bin` tetap biner (`utf8mb4_bin`, 17 kolom). Kolom `latin1`/`utf8mb3` (ess_master 2 tabel, talent_recruitment 2, psikotes 1, talent_development 7) ikut menjadi `utf8mb4`. `hris_api` tetap `utf8mb4_unicode_ci` seperti `hris_full`.

Function: `ess_master_api.generate_nik2`, `ess_transaction_api.generate_id_dinas_new`, `generate_id_medical`, dengan `DEFINER=CURRENT_USER`. Sudah dites: hasilnya sama dengan aslinya (`DNS/2026/12/00001`, `2026/12/RJ/000001`).

### 2.3 Foreign key yang dibuang

Aturan: FK dipertahankan **hanya** kalau tabel tujuannya ada di database `_api` yang sama. Semua FK lintas database dibuang, termasuk `ess_transaction` → `ess_master` (32 FK; pemilik sama, tetapi aturan full-api: tidak ada FK lintas database; alasan PostgreSQL sudah tidak berlaku karena migrasi dibatalkan 11-12). Kolomnya tetap; aplikasi pemilik mengecek nilainya (ke API HRIS untuk NIK dan kode master).

| Database | FK dipertahankan | FK dibuang |
|---|---:|---:|
| ess_master_api | 17 | 68 |
| ess_transaction_api | 39 | 172 |
| hr_access_api | 12 | 7 |
| talent_recruitment_api | 83 | 153 |
| talent_development_api | 15 | 43 |
| psikotes_api | 13 | 0 |
| hris_api (tabel SO) | 9 | 21 (ke `mst_biodata`, `mst_grup_tingkat_jabatan`, `trn_posisi`) |

Daftar lengkap (database, tabel, constraint, kolom, tujuan lama): `database/full-api/fk-dropped.tsv`. FK dari `talent_recruitment` ke `mst_struktur_organisasi_detail` (2) juga dibuang: portal memakai `GET /org/slots`.

### 2.4 Variabel `.env`

`hris-backend` (nama saja):
- `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`: `hris_api`
- `HRIS_DB_HOST`, `HRIS_DB_PORT`, `HRIS_DB_DATABASE`, `HRIS_DB_USERNAME`, `HRIS_DB_PASSWORD`: `hris_api`, akun aplikasi
- `HRIS_OWNER_USERNAME`, `HRIS_OWNER_PASSWORD`: akun pemilik, hanya untuk `hris:migrate`
- `HRIS_USERS_DB_*`: pindah dari `hr_master_2026` ke `hr_access_api` (langkah 4)
- `DB_ESS_MASTER_DATABASE`, `DB_ESS_TRN_DATABASE`, `HRIS_ESS_CONNECTION`, `HRIS_ESS_MASTER_CONNECTION`: hilang setelah HRIS memakai API ESS (12-12-2026: penarik `hris:ess-pull` sudah lewat API ESS; `HRIS_ESS_CONNECTION`, `HRIS_ESS_PREFIX`, `HRIS_ESS_MASTER_CONNECTION` tidak dipakai lagi)
- **`HRIS_BUSINESS_TRIP=on`: wajib di setiap server (lokal kedua tim dan production).** Namanya Business Trip, tetapi setting ini memuat rute lama `routes/api.php` yang dipakai **semua modul ESS di HRIS**: Business Trip, Medical, menu ESS di Time Management dan Leave (Shift Setting, Activity, Attendance Correction Setting, Leave Regulation, Mass Leave), dan Development. Kalau tidak ada atau mati, layar-layar itu menampilkan "Not found." (404 dari `LegacyModuleController`). Ini bukan bug kode. Pemanggil luar tetap ditolak (`LegacyInternalOnly`).
  - Modul yang sama juga masih membutuhkan: `DB_ESS_MASTER_DATABASE`, `DB_ESS_TRN_DATABASE`, `DB_TALENT_DEVELOPMENT_DATABASE`, `DB_TALENT_RECRUITMENT_DATABASE` (ke database `_api`), `HRIS_ESS_API_URL` (alamat api-ess), dan `HRIS_ESS_SERVICE_KEY` (sama dengan di `.env` api-ess).
  - Cek: `APP_ENV=hrisapi php artisan route:list --path=api/perusahaan`. "doesn't have any routes" = setting belum aktif.
  - File `.env` tidak ikut `git pull`. Setelah mengubahnya: `php artisan config:clear`, lalu **jalankan ulang server HRIS** (isi `.env` tidak dibaca ulang selama server menyala).
- `DB_HR_MASTER_DATABASE`, `DB_HR_TRANSAKSI_DATABASE`, `DB_PAYROLL_DATABASE`, `HRIS_LEGACY*`: hilang bersama LegacySync
- `APP_KEY`, `HRIS_DATA_KEY`, `HRIS_SALARY_KEY`, `HRIS_HASH_KEY`, `HRIS_AUDIT_KEY`: **harus sama dengan 3300** sebelum data dipindah (langkah 3), supaya data terenkripsi tetap terbaca. Di 3388 sekarang masih kunci baru (database masih kosong).

Aplikasi tim Evan: nama variabel database tiap aplikasi diisi tim Evan (api-users-new → `hr_access_api`, api-ess → `ess_master_api`/`ess_transaction_api`, portal → `talent_recruitment_api`, psikotes → `psikotes_api`).

---

## 3. Backup (langkah 1)

| Hal | Isi |
|---|---|
| Lokasi | `hris-tools\backup-before-full-api-20261211` di folder kerja 3300 (di luar repo) |
| Tanggal | 11-12-2026, sekitar 16:30 |
| Sumber | MariaDB 3300 (127.0.0.1:3307) |
| Isi | 13 dump `*.sql.gz`: `hris_full`, `hris_local`, `ess_master`, `ess_transaction`, `hr_access`, `hr_master_2026`, `hr_transaksi_2026`, `payroll_2026`, `psikotes`, `talent_acquisition`, `talent_development`, `talent_recruitment`, `bsc`; folder `code/` berisi git bundle dan salinan folder kerja setiap aplikasi; `README.md`; `SHA256SUMS` (36 file, dicek `sha256sum -c`: semua OK) |
| Perintah dump | Dump lokal: `mariadb-dump --databases <db>` dengan routine dan trigger, lalu `gzip` (setiap file berisi `CREATE DATABASE`, `USE` dan baris "Dump completed"). Untuk production dipakai: `mariadb-dump --single-transaction --routines --triggers --events --hex-blob --default-character-set=utf8mb4 --databases <db> \| gzip` |
| `corpu` | tidak ada di server lokal, jadi tidak ada dump-nya |

### 3.1 Uji restore (11-12-2026)

Script: `full-api\tools\restore-check.sh <folder_backup> <cnf_sumber> <port_sumber>`.
Setiap dump di-restore ke database sementara `restoretest_<db>` di MariaDB **3308** (MariaDB 10.11.20, sama dengan sumber), lalu dibandingkan dengan database aslinya di 3307 (hanya dibaca). Yang dibandingkan: jumlah tabel, view, jumlah baris **per tabel** (`COUNT(*)`), function/procedure, trigger, dan event. Database sementara dihapus sesudahnya.

| Database | Tabel | Baris | Routine | Trigger | Selisih | Waktu |
|---|---:|---:|---:|---:|---|---:|
| bsc | 1 | 0 | 0 | 0 | 0 | 6 s |
| ess_master | 40 | 42.308 | 1 | 0 | 0 | 9 s |
| ess_transaction | 47 | 54 | 2 | 0 | 0 | 7 s |
| hr_access | 14 | 2.164 | 0 | 0 | 0 | 6 s |
| hr_master_2026 | 50 | 4.256 | 0 | 0 | 0 | 6 s |
| hr_transaksi_2026 | 42 | 3.270 | 0 | 0 | 0 | 6 s |
| hris_full | 48 | 1.015.094 | 0 | 0 | 0 | 68 s |
| hris_local | 42 | 123.573 | 0 | 0 | 0 | 16 s |
| payroll_2026 | 89 | 30.647 | 0 | 0 | 0 | 11 s |
| psikotes | 13 | 7.204 | 0 | 0 | 0 | 8 s |
| talent_acquisition | 1 | 0 | 0 | 0 | 0 | 6 s |
| talent_development | 31 | 27 | 0 | 0 | 0 | 6 s |
| talent_recruitment | 81 | 904 | 0 | 0 | 0 | 9 s |

Hasil: **13 dari 13 cocok**, tanpa error restore. Tidak ada view dan event. Function yang ada: `ess_master.generate_nik2`, `ess_transaction.generate_id_dinas_new` dan `generate_id_medical`.

Catatan untuk langkah 2: function `ess_master` dan `ess_transaction` memakai `DEFINER` user tertentu (`Administrator`@`%`, `root`@`127.0.0.1`). Di database `_api` harus menjadi `SQL SECURITY INVOKER` / `DEFINER=CURRENT_USER`.

### 3.2 Cara restore

```
gzip -dc <db>.sql.gz | mariadb --defaults-extra-file=<cnf> -h127.0.0.1 -P<port>
```

Dump memuat `CREATE DATABASE` dan `USE` dengan nama aslinya. Untuk restore ke nama lain, ganti nama di kedua baris itu (lihat `restore-check.sh`).

---

## 4. Lingkungan 3388 dan cara membangun ulang

| Bagian | Isi |
|---|---|
| Folder | `full-api\` berisi `hris-backend`, `hris-web-frontend` (clone sendiri dari org `new-hris-project`, branch `full-api`), dan `tools\` |
| `tools\` | salinan PHP 8.3 dan MariaDB 10.11.20; `my.ini` (port 3308, hanya 127.0.0.1, utf8mb4); `data\` (data dir); `logs\`; `secret\root.cnf` (tidak pernah dibaca atau di-commit; hanya `--defaults-extra-file`); `start-db.ps1`; `restore-check.sh` |
| Menyalakan DB | `tools\start-db.ps1` |
| Port | aplikasi 3388 (proses PHP 3375–3380), MariaDB 3308 |
| Menyalakan 3388 | `hris-web-frontend\Mulai HRIS 3388.cmd` (atau `scripts\start-hris-api.ps1`): DB 3308, `hris:migrate`, build layar, lalu server. Pengaturan backend di `.env.hrisapi` (`APP_ENV=hrisapi`); file `.env` umum tidak boleh ada. Perintah artisan manual: set `APP_ENV=hrisapi` dulu. Proxy frontend meneruskan `X-Service-Key` dan `If-None-Match` hanya untuk `/hris-api/v1/`. |
| Cek 11-12-2026 | Halaman login tampil; API v1 dengan key uji sementara (`local-check`, lalu dihentikan): 3.151 karyawan aktif / 4.184 semua, satu karyawan 0,1 detik, cari 500 baris 0,14 detik, 30 master, 107 perusahaan, slot SO 0,2 detik, ETag 304. Login dengan user belum dicek (password user). |

### 4.1 Membuat struktur (langkah 2)

Semua file di `database/full-api/` dan `database/migrations/hris/`.

1. Database lain (urutan menurut nomor file `10-…` sampai `70-…`; nomor hanya urutan):
   ```
   database/full-api/build-structure.ps1 -Client <mariadb.exe> -Cnf <defaults-extra-file> -Port 3308 -HrisDatabase hris_api [-Recreate]
   ```
   Tanpa `-Recreate`, database yang sudah ada menghentikan proses. Nama database lama ditolak. Lama proses: sekitar 15 detik.
2. `hris_api`: buat akun pemilik dan akun aplikasi (nama di `.env`), lalu `php artisan hris:migrate`. Migration juga memberi hak akun aplikasi (audit hanya tambah dan baca). Lama proses: beberapa detik.
3. Script SQL dibuat dari struktur database lama oleh `database/full-api/generate-structure.php <mariadb-dump> <cnf> <port>` (hanya struktur, tanpa baris). Script hasilnya ikut di-commit; generator dijalankan lagi hanya bila struktur lama berubah.

### 4.2 Memindahkan data (langkah 3)

```
database/full-api/move-data.ps1 -Client <mariadb.exe> -Cnf <cnf> -Port 3308 [-SourcePrefix src_] [-HrisSource hris_full]
php database/full-api/check-sensitive.php 200
database/full-api/check-orphans.ps1 -Client <mariadb.exe> -Cnf <cnf> -Port 3308
```

- Sumber: `<SourcePrefix><nama lama>`.
  - **Lokal:** dump satu backup di-restore berdampingan sebagai `src_*` (`full-api\tools\stage-backup.sh <folder_backup> <db...>`). Semua database `_api` berasal dari **saat snapshot yang sama**, yaitu backup 11-12-2026 sekitar 16:30.
  - **Production:** `-SourcePrefix ''`, yang membaca database lama di server yang sama. Database lama hanya dibaca.
- Bisa diulang dari nol: `build-structure.ps1 -Recreate` + `hris:migrate`, lalu `move-data.ps1`. Tabel tujuan yang sudah berisi menghentikan proses, kecuali baris awal yang ditulis `hris:migrate` di `hris_api` (`settings`): baris itu diganti dengan baris lama.
- Id dan `AUTO_INCREMENT` sama dengan aslinya. Tabel `migrations` `hris_api` milik build sendiri; tabel `migrations` database lain ikut disalin.
- Akun dan token login (`users`, `personal_access_token*`) dipindah utuh, termasuk hash password, sehingga karyawan tidak perlu login ulang.
- Lama proses: sekitar 8 menit, termasuk checksum. Restore `src_*` sekitar 1 menit.

---

## 5. Hasil verifikasi data (langkah 3, 11-12-2026)

| Cek | Hasil |
|---|---|
| Jumlah baris per tabel, lama → baru | **sama di semua tabel**: 275 tabel, 1.069.119 baris (laporan per tabel: `move-data-report.tsv`, di luar repo) |
| Checksum isi per tabel (CRC32 semua kolom, teks dibandingkan sebagai utf8mb4, biner sebagai hex) | **sama di semua tabel** |
| Data terenkripsi dibuka dengan kunci `.env` 3388 (`check-sensitive.php`, 200 baris acak per cek) | NPWP (data key) 200/200, gaji pokok (salary key) 200/200 terbuka. Nilai tidak ditampilkan. |
| Function penomoran di `ess_transaction_api` | jalan, hasil sama dengan database lama |
| Rujukan yatim: NIK di database `_api` yang tidak ada di `hris_api.employees` (`check-orphans.ps1`, dari FK ke `mst_biodata` yang dibuang) | 6 kolom, 23 baris, semuanya `created_by`/`updated_by` di master rekrutmen dan `mst_activity`. Tidak dihapus; tim Evan memutuskan. |

Perbedaan yang disengaja: `hris_api.settings` memakai 2 baris lama (bukan baris awal `hris:migrate`); tabel `migrations` `hris_api` berisi migration build sendiri (27 baris).

### 5.1 Pemeriksaan lanjutan langkah 3 (11-12-2026)

**Master kecil `hr_master_2026`.** Ke-15 tabel (`mst_kop_surat`, `mst_tipe_ptkp`, `mst_terminasi`, `mst_pelanggaran`, `mst_tingkat_peringatan*`, `mst_penomoran`, `mst_unit_bisnis`, `mst_*_bpjs_map`, `mst_kecamatan`, `mst_logo_perusahaan`, `mst_tipe_akun_bank`) **kosong** di snapshot lokal. HRIS sudah punya koleksinya sendiri di `master_records` (misalnya `/pelanggaran` 68, `/tingkat_peringatan` 6, `/unit_bisnis` 7, `/ptkp` 3, `/__terminasi` 22). Tidak ada yang dipindah. Runbook production: cek isi tabel ini di production dulu; isi yang belum ada di koleksi HRIS dilaporkan, tidak dibuang.

**Isi `hr_master_2026` / `hr_transaksi_2026` yang tidak dipindah.** Semua tabel berisi lainnya adalah salinan LegacySync (sumbernya HRIS sendiri), kecuali `bak_20261205_mst_kota_is_kota_besar` (cadangan lama, tetap di arsip).

**Kolom yang hanya ada di tabel salinan**, diperiksa di backup production 02-12 (hanya jumlah, tanpa nilai):

| Kolom lama | Isi di production | Di HRIS | Usul |
|---|---:|---|---|
| `mst_biodata.nomor_npwp` | 11.733 | `employees.tax_number_*` (terisi 3.730 dari 4.184 karyawan) | sudah ada |
| `mst_biodata.alamat_npwp` | 12.320 | `employees.tax_address` (baru, keputusan user 11-12): terisi 3.606 dari 4.184; 578 tidak punya alamat di data lama | laporan PDC `npwp_address` dipindah ke kolom ini di langkah 4 |
| `trn_keluarga.nik_karyawan` | 59 | belum ada; detail keluarga HRIS tidak menyimpan id lama, jadi pencocokan otomatis tidak pasti | dilaporkan ke HR (menunggu keputusan user) |
| `trn_keluarga.tanggal_nikah`, `student_until`; `trn_pendidikan.nama_fakultas`; `trn_kartu_tanda_pengenal.file_path` | 0 | (`tgl_nikah`, `fakultas` sudah ada di form New Employee) | tidak ada data untuk dipindah |

**Slip 2018–2025** (keputusan user 11-12: arsip terpisah, semua orang termasuk yang resign). Tabel `payslip_archives` (hanya baca untuk aplikasi; nominal disegel dengan salary key; payroll, laporan dan pajak HRIS tidak membacanya), diisi `php artisan hris:legacy-archive` (sumber: koneksi `hris_archive_source`, akun hanya-baca). Hasil uji dengan backup production 02-12: 248.757 slip diarsip, sama dengan sumber, sampel 500 cocok. **Temuan:** di backup itu slip 2018–2025 **tidak punya nominal** (`total_*` NULL, tanpa baris `trn_gaji_final_detail`); rincian hanya ada untuk 2026. Backup Oktober (24-11) juga sama. **Keputusan user 11-12: slip lama ditunda (diabaikan dulu)** sampai ada sumber nominal; tabel dan perintah impor tetap ada.

---

## 6. Logika dan proses per modul

_Diisi di langkah 4_ (Core HR, Payroll, System, SO: alur, file dan fungsi utama, sumber data sebelum dan sesudah).

### 6.1 Struktur organisasi (SO), ditulis ulang di database HRIS (11-12-2026)

Keputusan user 11-12-2026: konsep sama dengan `SOController` lama, tetapi memakai database baru, dan tidak ada koneksi lagi ke database lama.

| Bagian | Isi |
|---|---|
| Alamat | `hris-api/organization/{path}` dengan path lama: `struktur_organisasi`, `list_department`, `so_history/{id}`, `change_request`, `submit_draft/{id}`, `approval_list`, `so_jabatan`, `approved_so/{id}`, `rejected_so/{id}`, `create_people`, `remove_people`. Input, pesan dan bentuk jawaban sama (`success`, `message`, `data`; ditolak = HTTP 400). |
| Kode | `OrganizationController::run()` → `App\Services\Hris\Organization\SoStructureService` (port dari `SOController`), model di `app/Models/Hris/So/*` (koneksi `hris`). Hak akses, audit dan 5xx → 502 tetap dari `LegacyModuleController` + `config/access_routes.php`. `SOController` lama tidak dipanggil lagi oleh HRIS. |
| Sumber data | biodata → `employees` (`employee_no`, `full_name`, `join_date`); `trn_posisi` → master `/trn_posisi` (id record = `id_trn_posisi` slot); `mst_posisi` → master `/posisi` (`name`, `level_start`/`level_end`); tingkat jabatan → `/tingkat_jabatan` (`kode_jl_group`), grup → `/jl_group`; grup user untuk approval = grup tingkat jabatan karyawan di HRIS. |
| Aturan sama | posisi wajib; grup harus ada di master dan masuk rentang level posisi; orang baru harus Active di HRIS; NIK tidak boleh dobel dalam satu SO; draft (uuid) digabung sebelum Submit; `allow_request_ptk` default 1 untuk grup E ke atas; budget lebih → peringatan; MPP per grup A–J. |
| Tambahan | `create_people` menolak slot yang tidak ada dan karyawan tidak aktif; pencarian nama SO tanpa beda huruf besar/kecil; `limit` 1–500. |
| Tes | `tests/Feature/Hris/OrganizationTest.php`: hak akses, alur draft → submit → tampil → keluarkan orang, penjaga database lama. |
| Cek data 3388 | 1 SO, 694 slot dalam 0,4 detik, semua slot punya nama posisi, 550 orang. MPP kosong karena slot UAT memakai grup `EXE/MGR/NS/STF`, bukan A–J dari master (lihat bagian 12). |

### 6.2 Tidak ada koneksi ke database lama

- Akun aplikasi `hris_api_app` hanya punya hak di tabel `hris_api`. Akun impor `hris_api_import` (baca `prod_*`) dihapus 11-12-2026 setelah impor arsip slip selesai; buat ulang hanya bila impor diulang.
- `App\Services\Hris\NoLegacyDatabases` (aktif di `APP_ENV=hrisapi`, dari `HrisServiceProvider::boot`): koneksi yang bukan database `*_api` di server HRIS dibuang dari config (`hris_users`, `hr_master_2026`, `hr_transaksi_2026`, `payroll_2026`, `ess_master`, `ess_transaction`, `hris_archive_source`, …), dan query yang menyebut database lama (`hr_master_2026.`, `prod_*.`, `ess_transaction.`, `hr_access.` …) ditolak sebelum jalan. Bridge lama (`hris_bridge.users_connection`) ikut dimatikan; `BridgeToken` punya jalur gagal yang aman. `DirectSuperior` dan `EssFaceCard` membaca atasan dari `employees.manager_employee_id` saja (16-12-2026), tidak lagi `mst_biodata`.
- Akibat untuk tim Evan: koneksi `ess_master` / `ess_transaction` di config masih menunjuk nama lama, jadi di 3388 tertolak. Modul Evan perlu menunjuk ke `ess_master_api` / `ess_transaction_api` (dan hak akun) di sisi mereka.

---

## 7. Kontrak API

- Kontrak: `docs/KONTRAK-API-FULL-API.md` (draf, menunggu persetujuan kedua tim).
- Endpoint lama yang sumbernya diganti (respons tetap): _diisi di langkah 4_ (lookup karyawan, kota, provinsi, perusahaan, lokasi di `HrMasterController` / `HRTransaksiController`).

### 7.1 API v1 yang sudah dibangun (langkah 4, 11-12-2026)

| Bagian | Isi |
|---|---|
| Alamat | `/hris-api/v1/...` (dari luar `/api/hris-api/v1/...` lewat proxy). Route di `routes/hris-api-v1.php`, didaftarkan sebelum route layar HRIS. |
| Key | Tabel `api_clients`: satu key per aplikasi, disimpan sebagai HMAC (`HRIS_HASH_KEY`). Aplikasi HRIS hanya boleh membaca tabel ini. Dibuat, diganti atau dihentikan dengan `php artisan hris:api-client <nama> [--rotate] [--disable] [--scopes=] [--rate=] [--list]`. Key hanya tampil sekali. |
| Izin | Per route (`ApiClientKey:<scope>`). Preset per aplikasi di `ApiClients::PRESETS` (kontrak bagian 9). `fields.personal` membuka tanggal lahir, alamat, telepon, email pribadi, alamat NPWP. |
| Batas | Per key per menit (`rate_per_minute`); lebih dari batas: 429 dengan `Retry-After`. |
| Log | `api_call_logs` (hanya tambah): aplikasi, method, pola route (tanpa NIK), status, lama proses. |
| Karyawan | `GET employees/{no}`, `POST employees/batch`, `GET employees` (q, filter, status, updated_since, paging), `status`, `superiors`, `subordinates?level=1\|2`, `family`, `education`, `work-experience`, `id-cards`. Nomor NPWP dan kartu tersamar. Atasan dari `employees.manager_employee_id` (1 = manager, 2 = manager dari manager). |
| Master | `GET masters`, `masters/{name}`, `masters/{name}/{code}`; nama ke koleksi di `ApiMasters::NAMES`. ETag dan `Cache-Control: max-age=300`. Field yang namanya berisi nominal/amount/upah/gaji/nilai tidak dikirim. |
| SO | `GET org/structure` (pohon, `company_code` = perusahaan pemegang slot), `org/slots` (filter kode, `vacant`, `under`, `allow_request_ptk`), `org/report-to?employee_no=` (pemegang slot terdekat di atas yang terisi), `org/role-holders?key=` (sama dengan `hris-ess/role-holders`). Slot = `mst_struktur_organisasi_detail`; `id_trn_posisi` = id master HRIS `/trn_posisi` (aturan LegacySync); pemegang = `trn_struktur_organisasi` yang berlaku hari ini. |
| Tulis | `GET/POST personal-data-changes`: controller yang sama dengan `hris-ess/personal-data-changes` (aturan, jawaban dan kode error sama; HR Approve dan Post). `new-employees` tetap di `hris-bridge/new_employee_form` (butuh token user HR, hak HR berlaku); offboarding tetap di `hris-ess/offboarding/*` (token karyawan). Service key tidak boleh bertindak atas nama user. |
| Webhook | `php artisan hris:api-webhook <aplikasi> --url= [--events=] [--rotate-secret] [--disable]` (secret tampil sekali, disimpan terenkripsi). `hris:webhooks` tiap menit (scheduler, bila `HRIS_WEBHOOKS=on`): cari event dengan membandingkan keadaan terakhir (`webhook_watch`), lalu kirim yang jatuh tempo dengan `X-HRIS-Signature` HMAC; ulang 1, 5, 30, 120, 720 menit, lalu `Failed`. Hanya ke host di `HRIS_WEBHOOK_HOSTS`. Event: `employee.created`, `employee.deactivated`/`reactivated` (status login berubah), `employee.changed`, `master.changed` (per nama master), `payslip.published` (payroll menjadi Posted/Paid). Scan pertama hanya mencatat keadaan. `employee.created`: karyawan baru muncul (New Employee di-Post), untuk akun login di api-users-new. |
| Tambahan tim Evan (12-12-2026) | `POST employees/by-id-card` (`employees.id-card`), `GET payroll/periods` (`payroll.periods`), master payroll dengan nominal (`masters.payroll`, hanya portal): `Hris/Api/PublicDataController`, `ApiMasters::PAYROLL`. Kontrak bagian 2.3, 3, 7.1. Lanjutan 12-12: `GET payroll/cutoff`, `POST payroll/criteria-amounts` (`payroll.criteria`, `Engine::criteriaOfJob`), pengaturan C&B = 9 koleksi `/cnb_setting/*` (layar Recruitment › Configuration › C&B Proposal Settings, isi awal `database/full-api/cnb-settings-from-payroll.sql`); portal tidak membaca `payroll_2026` lagi. Kontrak bagian 7.2–7.3. Lanjutan 12-12 (poin B): master `districts` (`/kecamatan`) dan `letterheads` (`/kop_surat`, dengan logo) + layar Recruitment › Configuration › Letterhead & District; isi awal `database/full-api/recruitment-letterhead-district-from-hr-master.sql`; portal tidak membaca `hr_master_2026` lagi. `org/slots` + `so_name`. Lanjutan 12-12 (Face Card pindah ke api-ess): `employees/{no}/visible`, `employees/job-history`, `employees/appraisals`, `employees/details`, `employees/ptkp`, `report-settings` (kontrak bagian 2.4); `hris-ess/facecard` tidak dipakai api-ess lagi (dibiarkan, boleh dihapus nanti). |
| Belum | `position_code` (HRIS belum menyimpan slot posisi per karyawan, dikirim `null`); `history` dan `emergency-contacts` (HRIS belum punya datanya); `payroll-cutoffs`; nomor lengkap untuk api-ess/portal; slip untuk ESS; `employee.created`; data atasan masih kosong (`manager_employee_id` 0 dari 4.184, juga kosong di backup production). |

---

## 8. Keputusan

| Tanggal | Siapa | Keputusan |
|---|---|---|
| 11-12-2026 | user + Evan | Pindah ke full-api (API penuh). LegacySync tetap mati; data tidak dihapus lalu diisi ulang. |
| 11-12-2026 | user | Nama: `full-api`, akhiran `_api`, port 3388/3308. Dibangun terpisah dari 3300. |
| 11-12-2026 | user + Evan | `hris_api` dari 3300 (`hris_full`); semua database `_api` dari saat snapshot yang sama. |
| 11-12-2026 | user + Evan | **Cuti, absensi, medical:** ESS sumber pengajuan dan approval. Pada cut-off HRIS mengambil hasil final lewat API ESS dan menyimpannya; setelah payroll diproses, data terkunci. Koreksi masuk periode berikutnya. |
| 11-12-2026 | user + Evan | **`talent_development`:** ESS satu-satunya penulis. Layar IDP/Talent Development tetap di HRIS, lewat API ESS (pekerjaan tim Evan). |
| 11-12-2026 | tim HRIS | **Master kecil** dari `hr_master_2026` menjadi koleksi `master_records`. |
| 11-12-2026 | user + Evan | **`payroll_2026`** diarsip. Slip 2018–2025 diimpor ke HRIS (hanya baca), bentuk respons slip tetap. |
| 11-12-2026 | user + Evan | Satu service key per aplikasi. Slip untuk ESS tetap memakai token karyawan. Batas per key; per NIK untuk endpoint satu karyawan. |
| 11-12-2026 | user | Lembur: salary item I51 "Lembur" (Editable) lewat Other Income & Deduction; tidak ada layar baru. |
| 11-12-2026 | user | Dinas tidak dibayar lewat payroll; HRIS mencatatnya (termasuk biaya tiket/hotel) untuk analisa Office Management. |
| 11-12-2026 | user | Login berakhir pukul 00:00 sehari setelah tanggal resign (resign 31-12 → tidak bisa akses 01-01). |
| 11-12-2026 | user | `CLAUDE.md` dan `docs/` boleh di-push: tanpa rahasia, tanpa data asli. |
| 11-12-2026 | user | ~~**PostgreSQL** masuk proyek full-api sebagai **langkah terakhir sebelum go-live** (tidak ada fase 2). full-api dibangun dan dibandingkan dengan 3300 di MariaDB dulu, lalu semua database `_api` pindah ke PostgreSQL dan dibandingkan lagi. Kode baru wajib siap PostgreSQL (bagian 1).~~ (dibatalkan, baris berikut) |
| 11-12-2026 | user + Evan | **Migrasi PostgreSQL DIBATALKAN.** full-api tetap MariaDB. Alasan: rilis production minggu depan; full-api sudah besar, PostgreSQL menambah risiko (SQL mentah ±240 bagian khusus MySQL, stored function penomoran, collation, pembulatan PPh) tanpa kebutuhan bisnis. Bagian 8.1 hanya arsip. |
| 11-12-2026 | Evan | `employee.created`: akun login dibuat saat karyawan di-Post (webhook `employee.created` ke api-users-new). Approver PTK tetap seperti sebelumnya: dihitung aplikasi rekrutmen dari `masters/ptk-rules` + `org/slots`; HRIS tidak punya `org/ptk-approvers`. |
| 11-12-2026 | user (Evan) | **Production lokal vs publik, pilihan 1:** web HRIS lokal; mobile ESS, web-career, psikotes publik. API aplikasi publik dibuat di API aplikasinya sendiri (api-ess, portal, recruitment-login, api-psikotes), bukan di hris-backend; hris-backend hanya API v1 data umum. IT membuka HTTPS ke API HRIS saja (`/hris-api/v1`, `/hris-ess`, `/hris-bridge`) hanya dari IP server API publik / VPN. Detail di bagian 1. |
| 11-12-2026 | user (Evan) | **Endpoint v1 untuk aplikasi publik dibuat tim Evan:** data HRIS yang dibutuhkan api-ess, portal, api-users-new, recruitment-login, psikotes dan belum ada di API v1 dibuat tim Evan sebagai endpoint v1 **umum** (bukan khusus satu layar) di hris-backend, mengikuti pola v1 yang ada (`routes/hris-api-v1.php`, scope `ApiClientKey`, `ApiClients::PRESETS`, kontrak `docs/KONTRAK-API-FULL-API.md`). Tim HRIS diberi tahu lewat `DISKUSI-FULL-API-REKAN.md`. |

### 8.1 Persiapan PostgreSQL (dicatat 11-12-2026) — ARSIP, migrasi dibatalkan 11-12-2026

Risiko utama (dari Evan dan tim HRIS): join lintas database (hilang dengan full-api), fungsi khusus MySQL, perbandingan huruf besar/kecil (`utf8mb4_general_ci`), stored function penomoran (`generate_id_dinas_new`, `generate_id_medical`, `generate_nik2`), tanggal nol, pembulatan payroll/PPh 21, dan tes ulang semua aplikasi.

Hitungan awal SQL mentah (11-12-2026, perkiraan dengan grep):

| Repo | File dengan SQL mentah | Bagian khusus MySQL |
|---|---:|---:|
| hris-backend | 55 | ±117 |
| api-employee-self-service | 42 | ±23 |
| api-hris-new | 62 | ±18 |
| api-portal-recruitment | 116 | ±83 |
| api-users-new / recruitment-login / psikotes | 9 / 3 / 1 | ±1 / 1 / 1 |

---

## 9. Dampak ke tim Evan

**AI rekan: sesudah `git pull`, baca `docs/PENAMBAHAN-FIELD-TIM-EVAN.md`.** Isinya daftar kolom baru, file SQL yang harus dijalankan, dan cara mengeceknya.

- Time Management (commit HRIS 11-12: `TimeManagementController`, `Services/Hris/TimeManagement/*`, tabel `daily_*`) ~~membaca `ess_transaction.trn_shift` langsung~~. **Selesai 12-12-2026 (tim Evan):** shift, aktivitas dan Change Shift lewat api-ess `hris/time_masters`, `hris/time_rows`, `hris/shift_change` (`EssTimeData`); respons sama persis.
- Semua FK lintas database di database tim Evan dibuang (bagian 2.3), termasuk `ess_transaction` → `ess_master`. Aplikasi harus mengecek NIK dan kode sendiri saat menyimpan.
- `ess_master_api.generate_nik2` membaca `mst_biodata`, yang tidak ada di `ess_master`. Function ini sudah tidak bisa jalan di database lama juga. Perlu dicek apakah masih dipakai.
- `generate_id_medical` menolak kode lebih dari 2 huruf (`v_prefix varchar(12)`, hasil `varchar(17)`): `MED` gagal, `RJ` jalan. Sama dengan database lama; tidak diubah tim HRIS.
- Akun dan token login (`users`, `personal_access_token*`) sekarang ada di `hr_access_api`.
- Notifikasi (`notification*`, `approval_email_token`) sekarang ada di `ess_transaction_api`.
- 12-12-2026 (tim Evan): modul tim Evan (BT, Medical, Time ESS, IDP/PDR/TD, Mass Leave) membaca HRIS lewat `app/Models/Compat/*` (view hanya-baca di koneksi `hris` dengan nama tabel/kolom lama) dan `LegacyMasterLists`; tidak ada lagi query ke DB lama. Gaji pokok Medical memakai `SalaryService`. Detail: `hris-web-frontend/docs/QA-FULL-API-MODUL-HRIS-11-12-2026.md`.
- 12-12-2026 (tim Evan): penarik ESS (`Bridge/Ess{Leave,Permit,Attendance,Medical}Pull`) membaca api-ess `hris/pull_final` / `hris/pull_gone` lewat `EssPullSource`, bukan DB ESS. Hasil yang ditulis ke HRIS (transaksi, `ess_links`, `/medical_claim_payroll`) tidak berubah.
- 12-12-2026 (tim Evan): folder upload dari `.env` (`App\Support\FileStorage`, `config/file_storage.php`: `FILE_STORAGE_PATH`, `ESS_STORAGE_PATH`); notifikasi Business Trip dari HRIS tanpa DB lama (email via `Compat\BiodataModel`, `approval_email_token` di `ess_transaction_api`, push lewat api-ess `POST hris/push`); `.env` `ESS_APPROVAL_LINK_BASE`.
- 12-12-2026 (tim Evan): Template Medical punya kriteria ke-6 `kewarganegaraan` (WNI/WNA, opsional). Butuh ENUM baru di `ess_master_api.mst_template_medical_assignment.field` (SQL di api-ess `database/sql/2026_12_12_template_medical_kewarganegaraan.sql`; mohon dijalankan tim HRIS di lokal dan production, DISKUSI 37). Reschedule Business Trip: alasan pemohon tidak ditimpa keputusan; field `reschedule_unavailable` baru.
- 12-12-2026 (tim Evan): id keluarga di `Compat\TrnKeluargaModel` = `employee_no × 100 + sequence` (sama dengan salinan api-ess), relasi/status nikah keluarga dipetakan dari master; simpan Template Medical berulang tidak gagal lagi re-generate; `tipe_karyawan_keluarga` kosong = semua tipe. Detail: `hris-web-frontend/docs/QA-MEDICAL-FULL-12-12-2026.md`.
- 12-12-2026 (tim Evan, uji semua menu): Annual Leave Posting (`TimeController`), grade group Leave Regulation (`TimeEssController`) dan simpan Attendance Correction Setting (`HRMasterInputController::update_perusahaan_backdate_absen`/`_maks_koreksi_absen`) memakai model `Compat`. `LegacyModuleController::DENY` baru; `time-ess` menolak `PUT perusahaan` (kuncinya sama dengan Attendance Correction, tetapi edit perusahaan milik Core HR). Detail: `hris-web-frontend/docs/QA-UJI-MENU-LENGKAP-12-12-2026.md`.
- 12-12-2026 (tim Evan, opsi 2): api-ess, portal dan api-users-new tidak menyimpan salinan/cache data HRIS lagi; semua bacaan lewat API v1 saat permintaan. API v1 tambahan: `GET employees?superior_1=&superior_2=` (bawahan langsung / tingkat 2, daftar nomor dipisah koma, maks 500) dan `POST employees/details` `all=1` (baris tidak aktif ikut, field `active`). `GET hris-api/leave/balances` mendapat paging (`page`, `per_page`, `search`) untuk Annual Leave Posting. Database `ess_hris_cache_api` tidak dipakai lagi. Detail: `hris-web-frontend/docs/QA-OPSI-2-TANPA-SALINAN-12-12-2026.md`.
- 13-12-2026 (tim Evan): cek perdin saat terminasi. `TerminationModule::laterRecord()` menanyakan trip ke api-ess `POST hris/trip_rows` lewat `EssTrips`: trip (tidak Canceled/Rejected) dengan hari terakhir setelah tanggal efektif menolak simpan; ESS gagal = ditolak; server tanpa ESS = tidak dicek. Detail: `hris-web-frontend/docs/QA-CEK-PERDIN-TERMINASI-13-12-2026.md`, DISKUSI 41.
- 15-12-2026 (tim Evan): **kolom baru `ess_master_api.mst_hotel.email`** varchar(255) NULL. Jalankan `hris-ess-recruitment/api-employee-self-service/database/sql/2026_12_15_mst_hotel_email.sql` (lokal rekan dan production) sebelum memakai kode ini, dan tambahkan ke `database/full-api/`. Dipakai Guarantee Letter hotel kerja sama (`DinasGlService`, `DinasGlController`). Detail: `hris-web-frontend/docs/QA-HOTEL-GL-VOUCHER-15-12-2026.md`, DISKUSI 49.
- 16-12-2026 (tim Evan): hasil UAT Medical. `GET ess_medical_type` mendapat `butuh_diagnosa`; `POST medical` mewajibkan diagnosa hanya untuk Rawat Jalan/Inap. Data: jalankan `hris-ess-recruitment/api-employee-self-service/database/sql/2026_12_16_hapus_expense_gigi_palsu.sql`. Skema tidak berubah. Detail: `hris-web-frontend/docs/QA-UAT-MEDICAL-CLAIM-16-12-2026.md`.
- 16-12-2026 (tim Evan): layar modul ESS di HRIS menampilkan "Not found." = `HRIS_BUSINESS_TRIP=on` belum ada di `.env.hrisapi`. Daftar setting dan cara ceknya di bagian 2.4, DISKUSI 52.
- 16-12-2026 (tim Evan): email dan push Business Trip dikirim sesudah jawaban ke layar lewat `App\Support\AfterResponse::run()` (tanpa queue worker, tanpa tabel; di console dan test langsung jalan). Boleh dipakai modul lain yang tombolnya menunggu email. `hris-web-frontend/scripts/serve-hris.mjs` ikut berubah: jalankan ulang server HRIS sesudah pull. Detail: `hris-web-frontend/docs/QA-KECEPATAN-TOMBOL-BT-MEDICAL-16-12-2026.md`, DISKUSI 53.
- 16-12-2026 (tim Evan): skrip struktur `database/full-api/10-*.sql` sampai `70-*.sql` sekarang ada di git (sebelumnya diabaikan `.gitignore`), diperbarui dari database `_api` yang berjalan, dan hanya membuat tabel yang belum ada. Cek tabel/kolom yang kurang: `database/full-api/check-structure.php` (hanya membaca). Panduan: `docs/PANDUAN-STRUKTUR-DATABASE-ESS-16-12-2026.md`, DISKUSI 54. File SQL harus jalan di MySQL 8.4 dan MariaDB.
- 16-12-2026 (tim Evan): email dan push api-ess dan portal dikirim sesudah jawaban (`App\Support\AfterResponse` di masing-masing aplikasi); tombol Leave/Recruitment di HRIS ikut cepat. Server lokal `artisan serve` pakai `PHP_CLI_SERVER_WORKERS=4 --no-reload`. Detail: `hris-web-frontend/docs/QA-KECEPATAN-TOMBOL-MODUL-LAIN-16-12-2026.md`, DISKUSI 55.
- 16-12-2026 (tim Evan): **7 kolom baru di `ess_transaction_api.trn_dinas_transport_passenger`**: 6 `rental_*` (data mobil dan driver, form Issue) dan `harga_tambahan` (Additional price). Jalankan `hris-ess-recruitment/api-employee-self-service/database/sql/2026_12_16_rental_car_driver.sql` (lokal rekan dan production) sebelum memakai kode ini. Detail: `hris-web-frontend/docs/QA-FORM-ISSUE-RENTAL-CAR-16-12-2026.md`, DISKUSI 57.
- 16-12-2026 (tim Evan): nomor Guarantee Letter = `<urut>/<kode perusahaan>-OM/<bulan romawi>/<tahun>`, bulan dan tahun dari tanggal trip diajukan. Skema tidak berubah. Detail: `hris-web-frontend/docs/QA-FORMAT-NOMOR-GL-16-12-2026.md`.
- 17-12-2026 (tim Evan): **5 kolom baru `verified_*` di `talent_recruitment_api.trn_talent_request`** (verifikasi PTK per lokasi sebelum OD). Jalankan `hris-ess-recruitment/api-employee-self-service/database/sql/2026_12_17_ptk_verifikasi.sql` sebelum memakai kode ini. Setting: master baru `/ptk_verification` (v1 `ptk-verifiers`). Detail: `hris-web-frontend/docs/QA-VERIFIKASI-PTK-17-12-2026.md`.
- 18-12-2026 (tim Evan): **Mobil Pool, 3 tabel baru**: `ess_master_api.mst_mobil_pool`, `ess_transaction_api.trn_mobil_pool`, `trn_mobil_pool_unit`. Jalankan `hris-ess-recruitment/api-employee-self-service/database/sql/2026_12_18_mobil_pool_master.sql` lalu `2026_12_18_mobil_pool.sql` sebelum memakai kode ini. User Group OM butuh Approve di `/ess_mobil_pool_request`. Detail: `hris-web-frontend/docs/QA-MOBIL-POOL-18-12-2026.md`, DISKUSI 72.
- 18-12-2026 (tim Evan): tombol **Take from ESS** (Schedule Leave & Absence hak Add, ESS Medical Claims hak Post) = `POST hris-api/ess-pull`, menjalankan `hris:ess-pull` saat itu juga lewat `Bridge\EssPullRunner` (dipakai juga oleh command; satu kunci cache `hris-ess-pull`, tidak ditarik dua kali). Logika penarik tidak berubah. **Tim HRIS tidak perlu membuat penarik baru (U-20).** Detail: `hris-web-frontend/docs/QA-TOMBOL-TAKE-FROM-ESS-18-12-2026.md`, DISKUSI 73.
- Aturan: setiap kolom/tabel baru tim Evan punya file SQL di `api-employee-self-service/database/sql/` dan dicatat di `docs/PENAMBAHAN-FIELD-TIM-EVAN.md` dan di bagian ini.
- _Ditambah setiap ada perubahan yang menyentuh modul tim Evan._

---

## 10. Runbook production

1. Backup semua database (perintah di bagian 3), `SHA256SUMS`, uji restore.
2. Hentikan penulisan (maintenance) di semua aplikasi.
3. Buat struktur database `_api`.
4. Pindahkan data.
5. Verifikasi: jumlah baris, checksum, rujukan yatim, function/trigger.
6. Ganti `.env` semua aplikasi ke database `_api` dan key per aplikasi.
7. Uji asap: login, slip, ESS, portal, payroll.
8. Gagal → arahkan `.env` kembali ke database lama (tidak diubah sama sekali).

_Detail perintah dilengkapi di langkah 2–4._

---

## 11. Test

Test backend memakai database uji sendiri `hris_test` di 3308 (akun `hris_test_owner`/`hris_test_app`, `.env.hristest` dibuat script dengan key uji sendiri), tidak memakai database 3300 atau 3200.

- Perintah: `../tools/php/php.exe vendor/bin/phpunit -c phpunit.hris.xml`.
- 11-12-2026, sebelum API v1: 276 test, 54 gagal (9 error, 45 failure). Sesudah API v1 (karyawan, master, SO, PDC, webhook): 289 test, 54 gagal yang sama persis; 13 test `ApiVersionOneTest` + `ApiWebhookTest` lolos.
- 54 yang gagal sudah ada di kode awal branch (bukan karena full-api): 422 saat simpan (New Employee, Salary, Employee), 502 (modul yang meneruskan ke aplikasi lain, mis. Business Trip, Development), `SalaryStore does not know daily_wage_results.rate_encrypted` (5). Perlu dicek apakah sama di `main`; perbaikan lewat `main`, lalu merge.

---

## 12. Sisa pekerjaan dan risiko

- Langkah 2 selesai 11-12-2026. Sisa: `hris_test` dengan struktur yang sama (dikerjakan bersama test di langkah 4).
- Langkah 3 bagian utama selesai 11-12-2026 (bagian 5). Kunci `.env` 3388 sudah sama dengan 3300 (dipasang user, tidak dibaca AI). Sisa: `master_records`, slip 2018–2025, kolom salinan.
- Kolom tabel salinan yang tidak diisi LegacySync, jadi belum jelas tempatnya di `hris_api` (dicek di langkah 3, sebelum tabel salinan dihapus): `mst_biodata.nomor_npwp`, `alamat_npwp`; `trn_keluarga.tanggal_nikah`, `nik_karyawan`, `student_until`; `trn_pendidikan.nama_fakultas`; `trn_kartu_tanda_pengenal.file_path`. Kolom `created_by`/`updated_by` tidak dipindah.
- `mst_struktur_organisasi_detail.id_trn_posisi` menyimpan id `hr_transaksi_2026.trn_posisi`. Di langkah 3, id ini dicocokkan dengan master posisi HRIS.
- Kontrak API menunggu persetujuan Evan dan inventaris field per aplikasi.
- **SO lokal tidak sesuai dengan master (temuan 11-12-2026):** SO di `hris_api` (693 slot) berasal dari UAT 3200 (`id_trn_posisi` = id master `hris_local`), sedangkan master posisi dari 3300. Hanya 5 slot yang cocok dengan departemen + posisi di master 3300. SO production di backup 02-12 kosong. Saat go-live, SO dan HRIS harus diambil dari sumber dan waktu yang sama; kalau tidak, id posisi harus dipetakan ulang. Grup slot UAT juga `EXE/MGR/NS/STF`, bukan A–J dari master `/jl_group`, sehingga MPP kosong dan perubahan slot di SO Setup ditolak sampai grupnya diganti.
- Risiko: ~~selisih diam-diam saat pindah ke PostgreSQL (bagian 8.1)~~ (PostgreSQL dibatalkan); `nomor_npwp` dan kolom lain yang hanya ada di tabel salinan harus mendapat tempat di `hris_api` dulu.

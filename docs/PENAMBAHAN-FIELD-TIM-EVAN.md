# Penambahan field database dari tim Evan

**Untuk AI rekan: baca file ini setiap selesai `git pull`.** Kode tim Evan memakai kolom di bawah. Kalau kolomnya belum ada di database Anda, layar yang memakainya gagal.

Diperbarui terakhir: 16-12-2026.

## Yang harus dilakukan

1. Backup database yang disebut di tabel.
2. Lihat yang kurang (hanya membaca), dari folder `hris-backend` dengan `APP_ENV=hrisapi`:
   ```
   php database/full-api/check-structure.php
   ```
3. Jalankan file SQL dari baris yang belum ada di database Anda, urut tanggal. Semua file aman diulang. Pakai akun yang boleh mengubah tabel:
   ```
   mysql -u <akun> -p <database> -e "source <path file SQL>"
   ```
4. Jalankan lagi `check-structure.php` sampai "OK: the structure is complete."
5. Laporkan ke pengguna file mana yang sudah dijalankan. Production juga wajib, sebelum kode baru dipasang.

Folder file SQL: `hris-ess-recruitment/api-employee-self-service/database/sql/`. File ditulis untuk MySQL 8.4 dan MariaDB, tetapi **baru diuji di MariaDB**. Kalau ada error, kirim nama file dan pesannya.

## Daftar field

| Tanggal | Database.tabel | Kolom | Tipe | Wajib diisi | Dipakai untuk | File SQL |
|---|---|---|---|---|---|---|
| 16-12-2026 | `ess_transaction_api.trn_dinas_transport_passenger` | `rental_tipe_mobil` | varchar(100) NULL | Ya, di form | Form Issue Rental Car: Car type | `2026_12_16_rental_car_driver.sql` |
| 16-12-2026 | sama | `rental_plat_nomor` | varchar(30) NULL | Ya, di form | Car plate no. | sama |
| 16-12-2026 | sama | `rental_nama_driver` | varchar(100) NULL | Ya, di form | Driver name | sama |
| 16-12-2026 | sama | `rental_hp_driver` | varchar(50) NULL | Ya, di form | Driver phone no. | sama |
| 16-12-2026 | sama | `rental_email` | varchar(100) NULL | Ya, di form | Rental email | sama |
| 16-12-2026 | sama | `rental_catatan` | varchar(500) NULL | Tidak | Notes | sama |
| 16-12-2026 | sama | `harga_tambahan` | int(11) NULL | Tidak | Additional Price; ikut total Purchase Report dan Dashboard | sama |
| 15-12-2026 | `ess_master_api.mst_hotel` | `email` | varchar(255) NULL | Tidak | Alamat tujuan Guarantee Letter | `2026_12_15_mst_hotel_email.sql` |
| 12-12-2026 | `ess_master_api.mst_template_medical_assignment` | `field` | nilai ENUM baru `kewarganegaraan` | - | Kriteria WNI/WNA di Template Medical | `2026_12_12_template_medical_kewarganegaraan.sql` |
| 11-12-2026 | `ess_transaction_api.trn_plafon_cuti` | `penyesuaian` | int(11) NOT NULL DEFAULT 0 | - | Adjust Leave Entitlement | Pakai `ALTER TABLE` yang dicetak `check-structure.php` |

"Wajib diisi" dicek oleh aplikasi. Di database semua kolom rental boleh kosong, karena transport selain rental tidak memakainya.

## Perubahan data (bukan field)

| Tanggal | Database.tabel | Perubahan | File SQL |
|---|---|---|---|
| 16-12-2026 | `ess_master_api.mst_expense` | Hapus "Pemasangan Gigi Palsu", hanya bila tidak dipakai klaim atau template | `2026_12_16_hapus_expense_gigi_palsu.sql` |
| 17-12-2026 | `talent_recruitment_api.mst_recruitment_form_field`, `trn_candidate_cnb_item` | `kode_komponen_gaji`: Makan I27, Transportasi I25, THR T01 | `2026_12_17_komponen_gaji_form_cnb.sql` (folder `api-portal-recruitment/database/sql/`) |

## Perubahan tanpa field baru

- 16-12-2026: format nomor Guarantee Letter. Kolom `no_gl` dan `no_gl_urut` tetap. Detail: `hris-web-frontend/docs/QA-FORMAT-NOMOR-GL-16-12-2026.md`.

## Aturan untuk tim Evan

Setiap kolom atau tabel baru: buat file SQL di folder di atas, perbarui `database/full-api/*.sql`, lalu tambahkan satu baris di file ini pada commit yang sama.

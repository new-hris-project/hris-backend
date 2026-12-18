-- full-api structure: 10-ess_master (structure only, no data). Database: ess_master_api
-- Taken from the running full-api databases of Evan's team, 16-12-2026. For MariaDB and MySQL 8.4.
-- Safe on a database that already has tables: only missing tables are created, existing ones are not touched.
-- Missing columns of existing tables: php database/full-api/check-structure.php
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `mst_activity` (
  `kode` varchar(10) NOT NULL,
  `nama` varchar(100) DEFAULT NULL,
  `kategori` enum('cuti','izin','kehadiran','dinas') NOT NULL,
  `max_day` int(11) DEFAULT 0,
  `jekel` enum('P','L','P/L') NOT NULL DEFAULT 'P/L',
  `kode_agama` varchar(5) DEFAULT NULL,
  `is_married` tinyint(4) NOT NULL DEFAULT 0,
  `is_plafon_cuti` tinyint(4) NOT NULL DEFAULT 0,
  `is_cuti_tidak_dibayar` tinyint(4) NOT NULL DEFAULT 0,
  `is_claim_dinas` tinyint(4) NOT NULL DEFAULT 0,
  `is_late` tinyint(4) NOT NULL DEFAULT 0,
  `is_izin_time` tinyint(4) DEFAULT 0 COMMENT 'ini untuk izin melihat waktu atau tidak',
  `is_present` tinyint(4) NOT NULL DEFAULT 0,
  `is_attachment` tinyint(4) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_activity_to_created_biodata` (`created_by`),
  KEY `FK_activity_to_updated_biodata` (`updated_by`),
  KEY `FK_activity_to_kode_agama` (`kode_agama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_approval_cuti_potong_gaji` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kode_perusahaan` varchar(5) NOT NULL,
  `kode_lokasi` varchar(15) DEFAULT NULL COMMENT 'NULL = berlaku untuk semua lokasi perusahaan yang tidak punya baris sendiri',
  `nik_approval` varchar(10) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UQ_approval_cuti_potong_gaji` (`kode_perusahaan`,`kode_lokasi`),
  KEY `FK_approval_cuti_pg_to_lokasi` (`kode_lokasi`),
  KEY `FK_approval_cuti_pg_to_approval_biodata` (`nik_approval`),
  KEY `FK_approval_cuti_pg_to_created_biodata` (`created_by`),
  KEY `FK_approval_cuti_pg_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_kelas_maskapai` (
  `kode` varchar(10) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_media` (
  `kode` varchar(10) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_metode_pembayaran` (
  `kode` varchar(10) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_request_type` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode tipe permintaan, diisi user (contoh: HOTEL, TICKET, BOTH)',
  `nama` varchar(100) NOT NULL COMMENT 'Nama tipe permintaan yang tampil di aplikasi',
  `allow_hotel` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1 = boleh ada baris hotel (trn_dinas_hotel); 0 = tidak boleh',
  `allow_ticket` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1 = boleh ada baris transport (trn_dinas_transport); 0 = tidak boleh',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (tipe yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_dinas_request_type_created_by` (`created_by`),
  KEY `FK_dinas_request_type_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_room_type` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode tipe kamar, diisi user (contoh: STD, DLX)',
  `nama` varchar(100) NOT NULL COMMENT 'Nama tipe kamar yang tampil di aplikasi',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih, 0 = nonaktif (tipe yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_dinas_room_type_created_by` (`created_by`),
  KEY `FK_dinas_room_type_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_route_type` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode tipe rute, diisi user (contoh: SINGLE, ROUND, MULTI)',
  `nama` varchar(100) NOT NULL COMMENT 'Nama tipe rute yang tampil di aplikasi',
  `is_round_trip` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1 = tiket pulang-pergi: tepat satu tujuan dengan return_date, transport antarkota wajib return_at, end_date = return_date',
  `end_date_estimable` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1 = end_date boleh perkiraan (end_date_estimated) dan tujuan boleh ditambah setelah approve',
  `min_legs` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Jumlah minimal tujuan (leg) dalam satu dinas',
  `must_return_to_origin` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1 = tujuan terakhir wajib kembali ke kota asal (dicek saat create)',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (tipe yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_dinas_route_type_created_by` (`created_by`),
  KEY `FK_dinas_route_type_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_special_access` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `requester_nik` varchar(10) NOT NULL,
  `target_nik` varchar(10) NOT NULL,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dinas_target_access` (`requester_nik`,`target_nik`),
  KEY `idx_dinas_target_access_active` (`requester_nik`,`active`),
  KEY `fk_dinas_target_access_target_nik` (`target_nik`),
  KEY `fk_dinas_target_access_created_by` (`created_by`),
  KEY `fk_dinas_target_access_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_dinas_trip_type` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode tipe perjalanan, diisi user (contoh: DOM, INT)',
  `nama` varchar(100) NOT NULL COMMENT 'Nama tipe perjalanan yang tampil di aplikasi',
  `is_international` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1 = minimal satu kota tujuan di luar Indonesia dan paspor tamu wajib; 0 = semua kota di Indonesia',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (tipe yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_dinas_trip_type_created_by` (`created_by`),
  KEY `FK_dinas_trip_type_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_expense` (
  `kode` varchar(10) NOT NULL,
  `kode_medical_type` varchar(5) NOT NULL,
  `nama` varchar(100) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_expense_to_created_biodata` (`created_by`),
  KEY `FK_expense_to_updated_biodata` (`updated_by`),
  KEY `FK_expense_to_medical_type` (`kode_medical_type`),
  CONSTRAINT `FK_expense_to_medical_type` FOREIGN KEY (`kode_medical_type`) REFERENCES `mst_medical_type` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_golden_ticket` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nik` varchar(10) NOT NULL,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `for_dinas` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `for_leave` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `for_medical` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_golden_ticket` (`nik`),
  KEY `idx_golden_ticket_active` (`nik`,`active`),
  KEY `fk_golden_ticket_created_by` (`created_by`),
  KEY `fk_golden_ticket_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_hotel` (
  `kode` varchar(10) NOT NULL,
  `nama` varchar(100) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `kode_kota` varchar(15) DEFAULT NULL,
  `kode_hotel_stars` varchar(5) DEFAULT NULL,
  `from_job_level` varchar(5) DEFAULT NULL,
  `to_job_level` varchar(5) DEFAULT NULL,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_level_hotel_from` (`from_job_level`),
  KEY `FK_level_hotel_to_jabatan` (`to_job_level`),
  KEY `FK_hotel_to_kota` (`kode_kota`),
  KEY `FK_hotel_to_created_biodata` (`created_by`),
  KEY `FK_hotel_to_updated_by` (`updated_by`),
  KEY `FK_hotel_to_hotel_stars` (`kode_hotel_stars`),
  CONSTRAINT `FK_hotel_to_hotel_stars` FOREIGN KEY (`kode_hotel_stars`) REFERENCES `mst_hotel_stars` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_hotel_room_type` (
  `kode_hotel` varchar(10) NOT NULL,
  `kode_room_type` varchar(10) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode_hotel`,`kode_room_type`),
  KEY `FK_hotel_room_type_to_room_type` (`kode_room_type`),
  CONSTRAINT `FK_hotel_room_type_to_hotel` FOREIGN KEY (`kode_hotel`) REFERENCES `mst_hotel` (`kode`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `FK_hotel_room_type_to_room_type` FOREIGN KEY (`kode_room_type`) REFERENCES `mst_dinas_room_type` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_hotel_stars` (
  `kode` varchar(5) NOT NULL,
  `nama` varchar(50) NOT NULL,
  `bintang` tinyint(1) unsigned NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  UNIQUE KEY `UQ_hotel_stars_bintang` (`bintang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_kelas_kamar` (
  `kode` varchar(5) NOT NULL,
  `nama` varchar(100) DEFAULT NULL,
  `rank` tinyint(1) unsigned NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  UNIQUE KEY `unique_ranking_kelas_kamar` (`rank`),
  KEY `FK_kelas_kamar_to_creatd_biodata` (`created_by`),
  KEY `FK_kelas_kamar_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_mass_leave` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nama` varchar(100) NOT NULL,
  `keterangan` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_mass_leave_detail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_mass_leave` bigint(20) unsigned NOT NULL,
  `kode_perusahaan` varchar(5) NOT NULL,
  `kode_lokasi` varchar(15) NOT NULL,
  `potong_cuti` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = record only, 0 = the dates are a holiday for this perusahaan + lokasi',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UQ_mst_mass_leave_detail` (`id_mass_leave`,`kode_perusahaan`,`kode_lokasi`),
  KEY `IDX_mst_mass_leave_detail_tempat` (`kode_perusahaan`,`kode_lokasi`),
  KEY `FK_mst_mass_leave_detail_to_lokasi` (`kode_lokasi`),
  CONSTRAINT `FK_mst_mass_leave_detail_to_mass_leave` FOREIGN KEY (`id_mass_leave`) REFERENCES `mst_mass_leave` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_mass_leave_exception` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_mass_leave_detail` bigint(20) unsigned NOT NULL,
  `nik` varchar(10) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UQ_mst_mass_leave_exception` (`id_mass_leave_detail`,`nik`),
  KEY `FK_mst_mass_leave_exception_to_biodata` (`nik`),
  CONSTRAINT `FK_mst_mass_leave_exception_to_detail` FOREIGN KEY (`id_mass_leave_detail`) REFERENCES `mst_mass_leave_detail` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_mass_leave_tanggal` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_mass_leave` bigint(20) unsigned NOT NULL,
  `tanggal` date NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `UQ_mst_mass_leave_tanggal` (`id_mass_leave`,`tanggal`),
  KEY `IDX_mst_mass_leave_tanggal_tanggal` (`tanggal`),
  CONSTRAINT `FK_mst_mass_leave_tanggal_to_mass_leave` FOREIGN KEY (`id_mass_leave`) REFERENCES `mst_mass_leave` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_medical_plafon` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kode_medical` varchar(5) NOT NULL,
  `level` varchar(4) NOT NULL,
  `plafon` double NOT NULL,
  `plafon_proporsional` double NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_plafon_medikal_to_medical_type` (`kode_medical`),
  KEY `FK_plafon_medikal_to_group_tingkat_jabatan` (`level`),
  KEY `FK_plafon_medikal_to_created_biodata` (`created_by`),
  KEY `FK_plafon_medikal_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_plafon_medikal_to_medikal` FOREIGN KEY (`kode_medical`) REFERENCES `mst_medical_type` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_medical_type` (
  `kode` varchar(5) NOT NULL,
  `medical_type` varchar(20) DEFAULT NULL,
  `kode_format` varchar(2) NOT NULL,
  `plafon_lifetime` int(11) DEFAULT 1,
  `gender` enum('P','L','P/L') NOT NULL DEFAULT 'P/L',
  `is_married` tinyint(4) NOT NULL DEFAULT 0,
  `is_propotional` tinyint(4) NOT NULL DEFAULT 0,
  `is_child` tinyint(11) NOT NULL DEFAULT 3 COMMENT 'untuk menentukan batas maksimum boleh klaim sampai anak ke berapa',
  `is_spouse` tinyint(4) NOT NULL DEFAULT 0 COMMENT 'Untuk pasangan, jika keluarga hanya boleh cowok',
  `is_trn_plafon` tinyint(4) NOT NULL DEFAULT 0,
  `limit_by_lifetime` tinyint(11) NOT NULL DEFAULT 0 COMMENT 'limit untuk pengambilan claim pada suatu plafon, bisa 1 atau lebih',
  `is_waiting` tinyint(4) NOT NULL DEFAULT 0 COMMENT 'acuan claim sesuai tanggal join',
  `is_many` tinyint(4) NOT NULL DEFAULT 0 COMMENT 'ini untuk ngecek apakah tipenya ada lebih dari 1',
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_medical_type_to_created_biodata` (`created_by`),
  KEY `FK_medical_type_to_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_mobil_pool` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode mobil pool, diisi user',
  `tipe_kendaraan` varchar(100) NOT NULL COMMENT 'Tipe kendaraan, contoh Fortuner',
  `plat_nomor` varchar(20) NOT NULL COMMENT 'Nomor plat, unik',
  `kode_lokasi` varchar(20) NOT NULL COMMENT 'Lokasi mobil (master HRIS /lokasi); pengajuan hanya bisa memilih lokasi yang punya mobil aktif',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih OM; 0 = nonaktif',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  UNIQUE KEY `UQ_mst_mobil_pool_plat` (`plat_nomor`),
  KEY `IDX_mst_mobil_pool_lokasi` (`kode_lokasi`, `active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_setting_attendance` (
  `kode_perusahaan` varchar(5) NOT NULL,
  `max_hari_mundur` int(11) NOT NULL DEFAULT 14 COMMENT 'Koreksi absen paling lama N hari kerja sebelum hari ini',
  `max_revisi` int(11) DEFAULT NULL COMMENT 'Jumlah hari yang boleh dikoreksi per bulan, NULL = tidak dibatasi',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode_perusahaan`),
  KEY `FK_setting_attendance_to_created_biodata` (`created_by`),
  KEY `FK_setting_attendance_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_setting_cuti` (
  `kode_perusahaan` varchar(5) NOT NULL,
  `max_pinjam_cuti` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode_perusahaan`),
  KEY `FK_setting_cuti_to_created_biodata` (`created_by`),
  KEY `FK_setting_cuti_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_shift` (
  `kode` varchar(3) NOT NULL,
  `nama` varchar(50) NOT NULL,
  `kode_lokasi` varchar(15) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_shift_to_lokasi` (`kode_lokasi`),
  KEY `FK_shift_to_created_biodata` (`created_by`),
  KEY `FK_shift_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_shift_assignment` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `kode_shift` varchar(3) NOT NULL,
  `kode_lokasi` varchar(15) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_shift_assignment_lokasi` (`kode_lokasi`),
  KEY `FK_shift_assignment_to_shift` (`kode_shift`),
  KEY `FK_shift_assignment_to_created_biodata` (`created_by`),
  KEY `FK_shift_assignment_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_shift_assignment_to_shift` FOREIGN KEY (`kode_shift`) REFERENCES `mst_shift` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_shift_detail` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `kode_shift` varchar(3) DEFAULT NULL,
  `hari` enum('Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday') NOT NULL COMMENT '1 = monday, 2 = tuesday , dst',
  `waktu_masuk` time DEFAULT NULL,
  `waktu_keluar` time DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_shift` (`kode_shift`,`hari`),
  KEY `id` (`id`),
  KEY `shift_day` (`hari`),
  KEY `FK_shift_detail_to_created_biodata` (`created_by`),
  KEY `FK_shift_detail_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_shift_detail_to_shift` FOREIGN KEY (`kode_shift`) REFERENCES `mst_shift` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_sop` (
  `kode` varchar(10) NOT NULL,
  `nama` varchar(255) NOT NULL,
  `file_url` varchar(500) NOT NULL,
  `aktif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `idx_mst_sop_aktif` (`aktif`),
  KEY `fk_mst_sop_created_by` (`created_by`),
  KEY `fk_mst_sop_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_template_medical` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kode` varchar(10) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `tanggal_efektif` date NOT NULL COMMENT 'always 1 Jan; a new version per edit',
  `aktif` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'per kode: the same value on every version',
  `masa_berlaku_tahun` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `regenerate_pcn` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'default of PCN re-generate, HR can override on the PCN form',
  `regenerate_keluarga` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'default of re-generate after a family change, HR can override per request',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_template_medical_versi` (`kode`,`tanggal_efektif`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_template_medical_assignment` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_template_medical` bigint(20) unsigned NOT NULL,
  `field` enum('lokasi','jenis_kelamin','status_pernikahan','grup_tingkat_jabatan','tipe_karyawan','kewarganegaraan') NOT NULL,
  `nilai` varchar(15) NOT NULL COMMENT 'a master kode, or * for all values (including ones added later)',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_template_medical_assignment` (`id_template_medical`,`field`,`nilai`),
  CONSTRAINT `FK_template_medical_assignment_to_template_medical` FOREIGN KEY (`id_template_medical`) REFERENCES `mst_template_medical` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_template_medical_detail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_template_medical` bigint(20) unsigned NOT NULL,
  `kode_medical` varchar(5) NOT NULL,
  `formula` varchar(255) NOT NULL COMMENT 'numbers, + - * / ( ) and {gaji_pokok} {masa_kerja_bulan} {jumlah_tanggungan}',
  `max_amount` double DEFAULT NULL COMMENT 'null = no cap',
  `batas_biaya_kamar` double DEFAULT NULL,
  `min_masa_kerja_bulan` smallint(5) unsigned NOT NULL DEFAULT 0,
  `prorate` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'prorate when the balance starts mid-period',
  `max_klaim` smallint(5) unsigned DEFAULT NULL COMMENT 'per balance period, null = unlimited (Part 2)',
  `interval_bulan` smallint(5) unsigned DEFAULT NULL COMMENT 'months since the last approved kwitansi, null = none (Part 2)',
  `mode_sharing` enum('pooled','per_person') NOT NULL DEFAULT 'pooled',
  `batas_hari_klaim` smallint(5) unsigned DEFAULT NULL COMMENT 'max days from kwitansi to submission, null = none (Part 2)',
  `allow_self` tinyint(1) NOT NULL DEFAULT 1,
  `allow_spouse` tinyint(1) NOT NULL DEFAULT 0,
  `allow_child` tinyint(1) NOT NULL DEFAULT 0,
  `klaim_keluarga_oleh` enum('laki_laki','perempuan','semua') NOT NULL DEFAULT 'laki_laki',
  `tipe_karyawan_keluarga` varchar(255) DEFAULT NULL,
  `pasangan_karyawan` enum('suami','istri','masing_masing') NOT NULL DEFAULT 'suami',
  `max_anak` tinyint(3) unsigned DEFAULT NULL COMMENT 'null = no limit',
  `max_umur_anak` tinyint(3) unsigned DEFAULT NULL COMMENT 'child must be younger than this, null = no limit',
  `anak_belum_menikah` tinyint(1) NOT NULL DEFAULT 0,
  `anak_tidak_bekerja` tinyint(1) NOT NULL DEFAULT 0,
  `anak_pelajar` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_template_medical_detail` (`id_template_medical`,`kode_medical`),
  KEY `FK_template_medical_detail_to_medical` (`kode_medical`),
  CONSTRAINT `FK_template_medical_detail_to_medical` FOREIGN KEY (`kode_medical`) REFERENCES `mst_medical_type` (`kode`) ON UPDATE CASCADE,
  CONSTRAINT `FK_template_medical_detail_to_template_medical` FOREIGN KEY (`id_template_medical`) REFERENCES `mst_template_medical` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_template_medical_expense` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_template_medical_detail` bigint(20) unsigned NOT NULL,
  `kode_expense` varchar(10) NOT NULL,
  `max_amount` double DEFAULT NULL COMMENT 'null = only the line amount applies',
  `tipe_cap` enum('per_claim','per_day') DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_template_medical_expense` (`id_template_medical_detail`,`kode_expense`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_template_medical_karyawan` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_template_medical` bigint(20) unsigned NOT NULL,
  `nik` varchar(10) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_template_medical_karyawan` (`id_template_medical`,`nik`),
  KEY `idx_template_medical_karyawan_nik` (`nik`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_transport_location` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode lokasi, diisi user',
  `nama` varchar(150) NOT NULL COMMENT 'Nama lokasi (contoh: Soekarno-Hatta International Airport)',
  `short_code` varchar(10) DEFAULT NULL COMMENT 'Kode singkat seperti IATA (contoh: CGK)',
  `kode_location_type` varchar(10) NOT NULL COMMENT 'Tipe lokasi (mst_transport_location_type.kode)',
  `kode_kota` varchar(15) NOT NULL COMMENT 'Kota lokasi (hr_master.mst_kota.kode); harus sama dengan kota asal/tujuan leg',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (lokasi yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `IDX_transport_location_kota_type` (`kode_kota`,`kode_location_type`),
  KEY `FK_transport_location_location_type` (`kode_location_type`),
  KEY `FK_transport_location_created_by` (`created_by`),
  KEY `FK_transport_location_updated_by` (`updated_by`),
  CONSTRAINT `FK_transport_location_location_type` FOREIGN KEY (`kode_location_type`) REFERENCES `mst_transport_location_type` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_transport_location_city` (
  `kode_location` varchar(10) NOT NULL COMMENT 'Lokasi transport (mst_transport_location.kode)',
  `kode_kota` varchar(15) NOT NULL COMMENT 'Kota lain yang dilayani lokasi ini (hr_master.mst_kota.kode), selain kota asalnya',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik); NULL = dibuat oleh seed SQL',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode_location`,`kode_kota`),
  KEY `IDX_transport_location_city_kota` (`kode_kota`),
  KEY `FK_transport_location_city_created_by` (`created_by`),
  KEY `FK_transport_location_city_updated_by` (`updated_by`),
  CONSTRAINT `FK_transport_location_city_location` FOREIGN KEY (`kode_location`) REFERENCES `mst_transport_location` (`kode`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_transport_location_type` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode tipe lokasi, diisi user (contoh: AIRPORT, STATION)',
  `nama` varchar(100) NOT NULL COMMENT 'Nama tipe lokasi (bandara, terminal bus, stasiun, pelabuhan, ...)',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (tipe yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_transport_location_type_created_by` (`created_by`),
  KEY `FK_transport_location_type_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_transport_operator` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode operator, diisi user',
  `nama` varchar(150) NOT NULL COMMENT 'Nama maskapai / penyedia (maskapai, PO bus, KAI, travel agent, perusahaan taksi, ...)',
  `kode_transport_type` varchar(10) DEFAULT NULL COMMENT 'Jenis transport yang dilayani (mst_transport_type.kode); NULL = semua jenis (contoh: travel agent)',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (operator yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_transport_operator_transport_type` (`kode_transport_type`),
  KEY `FK_transport_operator_created_by` (`created_by`),
  KEY `FK_transport_operator_updated_by` (`updated_by`),
  CONSTRAINT `FK_transport_operator_transport_type` FOREIGN KEY (`kode_transport_type`) REFERENCES `mst_transport_type` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_transport_type` (
  `kode` varchar(10) NOT NULL COMMENT 'Kode jenis transport, diisi user (contoh: AIRPLANE, TAXI)',
  `nama` varchar(100) NOT NULL COMMENT 'Nama jenis transport yang tampil di aplikasi',
  `is_intercity` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = antarkota (dari kota asal ke kota tujuan leg, maks. satu per penumpang per leg); 0 = lokal di kota tujuan leg (tidak dibatasi)',
  `kode_location_type` varchar(10) DEFAULT NULL COMMENT 'Tipe lokasi keberangkatan/kedatangan (mst_transport_location_type.kode); NULL = asal/tujuan diisi teks bebas',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1 = bisa dipilih; 0 = nonaktif (tipe yang sudah dipakai tidak dihapus, hanya dinonaktifkan)',
  `created_at` datetime DEFAULT NULL COMMENT 'Waktu dibuat',
  `updated_at` datetime DEFAULT NULL COMMENT 'Waktu terakhir diubah',
  `created_by` varchar(10) DEFAULT NULL COMMENT 'NIK pembuat (mst_biodata.nik)',
  `updated_by` varchar(10) DEFAULT NULL COMMENT 'NIK pengubah terakhir (mst_biodata.nik)',
  PRIMARY KEY (`kode`),
  KEY `FK_transport_type_location_type` (`kode_location_type`),
  KEY `FK_transport_type_created_by` (`created_by`),
  KEY `FK_transport_type_updated_by` (`updated_by`),
  CONSTRAINT `FK_transport_type_location_type` FOREIGN KEY (`kode_location_type`) REFERENCES `mst_transport_location_type` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;

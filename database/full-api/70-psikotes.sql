-- full-api structure: 70-psikotes (structure only, no data). Database: psikotes_api
-- Taken from the running full-api databases of Evan's team, 16-12-2026. For MariaDB and MySQL 8.4.
-- Safe on a database that already has tables: only missing tables are created, existing ones are not touched.
-- Missing columns of existing tables: php database/full-api/check-structure.php
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `mst_batch_peserta` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nama` varchar(100) NOT NULL,
  `deskripsi` text DEFAULT NULL,
  `is_cfit` tinyint(4) NOT NULL DEFAULT 1,
  `is_papi` tinyint(4) NOT NULL DEFAULT 1,
  `is_kraeplin` tinyint(4) NOT NULL DEFAULT 0,
  `is_ist_zr` tinyint(4) NOT NULL DEFAULT 0,
  `is_ist_ra` tinyint(4) NOT NULL DEFAULT 0,
  `tanggal_awal` datetime NOT NULL,
  `tanggal_akhir` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_opsi` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `jawaban` longtext NOT NULL,
  `type` enum('image','text') NOT NULL DEFAULT 'text',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `search_by_id` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_pengukuran` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kepribadian` varchar(4) DEFAULT NULL,
  `min_value` double DEFAULT NULL,
  `group` varchar(100) NOT NULL,
  `title` varchar(100) NOT NULL,
  `deskripsi` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `KEY_kepribadian_search` (`kepribadian`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_pertanyaan` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pertanyaan` longtext NOT NULL,
  `type` enum('image','text') DEFAULT 'text',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `search_by_id` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_peserta` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_batch_peserta` bigint(20) unsigned DEFAULT NULL,
  `kode_candidate` varchar(20) DEFAULT NULL,
  `is_cfit` tinyint(4) DEFAULT NULL,
  `is_papi` tinyint(4) DEFAULT NULL,
  `is_kraeplin` tinyint(4) DEFAULT NULL,
  `is_ist_ra` tinyint(4) DEFAULT NULL,
  `is_ist_zr` tinyint(4) DEFAULT NULL,
  `tanggal_awal` datetime DEFAULT NULL,
  `tanggal_akhir` datetime DEFAULT NULL,
  `email` varchar(100) NOT NULL,
  `password` varchar(200) NOT NULL,
  `nama_lengkap` varchar(100) NOT NULL,
  `tanggal_tes` date DEFAULT NULL,
  `tanggal_lahir` date DEFAULT NULL,
  `umur` smallint(6) DEFAULT NULL,
  `gender` enum('Pria','Wanita') DEFAULT NULL,
  `level_edukasi` enum('SD','SMP','SMU','Diploma 1/2/3','S1','S2','S3') DEFAULT NULL,
  `status_pernikahan` enum('single','married') DEFAULT NULL,
  `posisi` varchar(100) DEFAULT NULL,
  `poh` varchar(50) DEFAULT NULL,
  `login_chances` tinyint(3) unsigned NOT NULL DEFAULT 3,
  `token` varchar(100) DEFAULT NULL,
  `login_at` datetime DEFAULT NULL,
  `token_lifetime` int(10) unsigned NOT NULL DEFAULT 120,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `search_by_id` (`id`),
  KEY `search_by_full_name` (`nama_lengkap`),
  KEY `FK_group_peserta_to_peserta` (`id_batch_peserta`),
  KEY `mst_peserta_kode_candidate_index` (`kode_candidate`),
  CONSTRAINT `FK_batch_peserta_to_batch` FOREIGN KEY (`id_batch_peserta`) REFERENCES `mst_batch_peserta` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_soal` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kode_test` varchar(10) NOT NULL DEFAULT 'PAPI',
  `petunjuk` text DEFAULT NULL,
  `id_pertanyaan` bigint(20) unsigned NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_id_pertanyaan_to_pertanyaan` (`id_pertanyaan`),
  KEY `FK_kode_test_to_test_type` (`kode_test`),
  CONSTRAINT `FK_id_pertanyaan_to_pertanyaan` FOREIGN KEY (`id_pertanyaan`) REFERENCES `mst_pertanyaan` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `FK_kode_test_to_test` FOREIGN KEY (`kode_test`) REFERENCES `mst_test_type` (`kode_test`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_soal_detail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_soal` bigint(20) unsigned NOT NULL,
  `id_opsi` bigint(20) unsigned DEFAULT NULL,
  `kunci_jawaban` varchar(100) NOT NULL DEFAULT '0',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_id_soal_to_soal` (`id_soal`),
  KEY `FK_id_opsi_to_opsi` (`id_opsi`),
  CONSTRAINT `FK_id_opsi_to_opsi` FOREIGN KEY (`id_opsi`) REFERENCES `mst_opsi` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `FK_id_soal_to_soal` FOREIGN KEY (`id_soal`) REFERENCES `mst_soal` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_test_type` (
  `kode_test` varchar(10) NOT NULL,
  `duration` int(10) unsigned DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`kode_test`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_psikotes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_peserta` bigint(20) unsigned NOT NULL,
  `id_sesi` bigint(20) unsigned DEFAULT NULL,
  `id_soal` bigint(20) unsigned NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `INDEX_primary_key` (`id`),
  KEY `FK_id_peserta_to_peserta` (`id_peserta`),
  KEY `FK_id_soal_to_soal_in_trans` (`id_soal`),
  KEY `trn_psikotes_id_sesi_index` (`id_sesi`),
  CONSTRAINT `FK_id_peserta_to_peserta` FOREIGN KEY (`id_peserta`) REFERENCES `mst_peserta` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `FK_id_soal_to_soal_in_trans` FOREIGN KEY (`id_soal`) REFERENCES `mst_soal` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_psikotes_detail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_trn_psikotes` bigint(20) unsigned NOT NULL,
  `id_soal_detail` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_id_soal_jawaban_to_trn` (`id_trn_psikotes`),
  KEY `FK_id_jawaban_to_opsi` (`id_soal_detail`),
  CONSTRAINT `FK_id_soal_detail_to_soal_detail` FOREIGN KEY (`id_soal_detail`) REFERENCES `mst_soal_detail` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `FK_id_trn_psikotes_to_trn_psikotes` FOREIGN KEY (`id_trn_psikotes`) REFERENCES `trn_psikotes` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_psikotes_detail_isi` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_trn_psikotes` bigint(20) unsigned NOT NULL,
  `id_soal_detail` bigint(20) unsigned NOT NULL,
  `jawaban` varchar(100) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_trn_detail_isi_to_soal_detail` (`id_soal_detail`),
  KEY `FK_trn_detail_isi_to_trn_psikotes_isi` (`id_trn_psikotes`),
  CONSTRAINT `FK_trn_detail_isi_to_soal_detail` FOREIGN KEY (`id_soal_detail`) REFERENCES `mst_soal_detail` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `FK_trn_detail_isi_to_trn_psikotes_isi` FOREIGN KEY (`id_trn_psikotes`) REFERENCES `trn_psikotes_isi` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_psikotes_isi` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_peserta` bigint(20) unsigned NOT NULL,
  `id_sesi` bigint(20) unsigned DEFAULT NULL,
  `id_soal` bigint(20) unsigned NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_trn_psikotes_isi_to_peserta` (`id_peserta`),
  KEY `FK_trn_psikotes_isi_to_soal` (`id_soal`),
  KEY `trn_psikotes_isi_id_sesi_index` (`id_sesi`),
  CONSTRAINT `FK_trn_psikotes_isi_to_peserta` FOREIGN KEY (`id_peserta`) REFERENCES `mst_peserta` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `FK_trn_psikotes_isi_to_soal` FOREIGN KEY (`id_soal`) REFERENCES `mst_soal` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_psikotes_sesi` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_peserta` bigint(20) unsigned NOT NULL,
  `ke` int(10) unsigned NOT NULL,
  `kode_candidate` varchar(20) DEFAULT NULL,
  `kode_ptk` varchar(30) DEFAULT NULL,
  `id_batch_peserta` bigint(20) unsigned DEFAULT NULL,
  `is_cfit` tinyint(4) DEFAULT NULL,
  `is_papi` tinyint(4) DEFAULT NULL,
  `is_kraeplin` tinyint(4) DEFAULT NULL,
  `is_ist_ra` tinyint(4) DEFAULT NULL,
  `is_ist_zr` tinyint(4) DEFAULT NULL,
  `tanggal_awal` datetime DEFAULT NULL,
  `tanggal_akhir` datetime DEFAULT NULL,
  `tanggal_tes` date DEFAULT NULL,
  `umur` smallint(6) DEFAULT NULL,
  `level_edukasi` varchar(100) DEFAULT NULL,
  `status_pernikahan` varchar(50) DEFAULT NULL,
  `posisi` varchar(255) DEFAULT NULL,
  `poh` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trn_psikotes_sesi_id_peserta_ke_unique` (`id_peserta`,`ke`),
  KEY `trn_psikotes_sesi_id_peserta_index` (`id_peserta`),
  KEY `trn_psikotes_sesi_kode_candidate_index` (`kode_candidate`),
  KEY `trn_psikotes_sesi_id_batch_peserta_index` (`id_batch_peserta`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;

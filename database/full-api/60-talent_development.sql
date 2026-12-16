-- full-api structure: 60-talent_development (structure only, no data). Database: talent_development_api
-- Taken from the running full-api databases of Evan's team, 16-12-2026. For MariaDB and MySQL 8.4.
-- Safe on a database that already has tables: only missing tables are created, existing ones are not touched.
-- Missing columns of existing tables: php database/full-api/check-structure.php
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `mst_asessment_detail` (
  `kode` varchar(5) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_assessment_detail_to_created_biodata` (`created_by`),
  KEY `FK_assessment_detail_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_assessment_group` (
  `kode` varchar(5) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_assessment_group_to_created_biodata` (`created_by`),
  KEY `FK_assessment_group_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_development_type` (
  `kode` varchar(20) NOT NULL,
  `nama` varchar(50) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  `last_ip_address` varchar(36) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `FK_development_type_to_created_biodata` (`created_by`),
  KEY `FK_development_type_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_kompetensi` (
  `kode` varchar(15) NOT NULL,
  `nama` varchar(50) NOT NULL,
  `keterangan` varchar(250) NOT NULL,
  `group_kompetensi` enum('Tidak Dibatasi','CFIT','PAPI','VALUES','LEADERSHIP','TECHNICAL','INTERPERSONAL') NOT NULL DEFAULT 'Tidak Dibatasi',
  `jenis_test` enum('Tidak dibatasi','Interview','Psikotest','Mentoring') NOT NULL DEFAULT 'Tidak dibatasi',
  `urutan` tinyint(2) unsigned NOT NULL DEFAULT 1,
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  `last_ip_address` varchar(36) DEFAULT NULL,
  PRIMARY KEY (`kode`),
  KEY `index_kompetensi_by_keterangan` (`group_kompetensi`),
  KEY `index_kompetensi_by_kode` (`kode`),
  KEY `index_kompetensi_by_nama` (`nama`),
  KEY `FK_kompetensi_to_created_biodata` (`created_by`),
  KEY `FK_kompetensi_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_kompetensi_pdr` (
  `kode` varchar(5) NOT NULL,
  `deskripsi` longtext DEFAULT NULL,
  `is_active` tinyint(4) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_assessment` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `year` int(11) NOT NULL,
  `nik` varchar(10) NOT NULL,
  `nama` varchar(100) NOT NULL,
  `summary` text NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_trn_assessment_to_created_biodata` (`created_by`),
  KEY `FK_trn_assessment_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_assessment_detail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_trn_assessment` bigint(20) unsigned NOT NULL,
  `kode_assessment_group` varchar(5) NOT NULL,
  `kode_assessment_detail` varchar(5) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_trn_assessment_detail_to_assessment_group` (`kode_assessment_group`),
  KEY `FK_trn_assessment_detail_to_assessment_detail` (`kode_assessment_detail`),
  KEY `FK_trn_assessment_detail_to_created_biodata` (`created_by`),
  KEY `FK_trn_assessment_detail_to_updated_biodata` (`updated_by`),
  KEY `FK_trn_assessment_detail_to_trn_assessment` (`id_trn_assessment`),
  CONSTRAINT `FK_trn_assessment_detail_to_assessment_detail` FOREIGN KEY (`kode_assessment_detail`) REFERENCES `mst_asessment_detail` (`kode`) ON UPDATE CASCADE,
  CONSTRAINT `FK_trn_assessment_detail_to_assessment_group` FOREIGN KEY (`kode_assessment_group`) REFERENCES `mst_assessment_group` (`kode`) ON UPDATE CASCADE,
  CONSTRAINT `FK_trn_assessment_detail_to_trn_assessment` FOREIGN KEY (`id_trn_assessment`) REFERENCES `trn_assessment` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_idp` (
  `id` varchar(12) NOT NULL COMMENT 'IDP202401001',
  `nik_leader` varchar(10) NOT NULL,
  `nik_staff` varchar(10) NOT NULL,
  `tgl_mulai` date NOT NULL,
  `tgl_selesai` date NOT NULL,
  `tipe_idp` enum('Management Associate','Staff < 2y LOS','High Potential','Tidak Dibatasi','Acting','Training') NOT NULL DEFAULT 'Tidak Dibatasi',
  `keterangan_idp` varchar(150) DEFAULT NULL,
  `file_idp` varchar(250) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  `cancel_reason` mediumtext DEFAULT NULL,
  `canceled_at` datetime DEFAULT NULL,
  `canceled_by` varchar(10) DEFAULT NULL,
  `last_ip_address` varchar(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `index_idp_by_tgl_mulai` (`tgl_mulai`),
  KEY `index_idp_by_tgl_selesai` (`tgl_selesai`),
  KEY `index_idp_by_created_by` (`created_by`),
  KEY `index_idp_by_updated_by` (`updated_by`),
  KEY `index_idp_by_tipe_idp` (`tipe_idp`),
  KEY `index_idp_by_keterangan_idp` (`keterangan_idp`),
  KEY `FK_idp_cancel_by_to_users` (`canceled_by`),
  KEY `index_idp_by_leader` (`nik_leader`),
  KEY `index_idp_by_staff` (`nik_staff`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_idp_actual` (
  `id` varchar(50) NOT NULL COMMENT 'IDPACTUAL202402001',
  `idp_target_id` varchar(50) NOT NULL COMMENT 'reff to idp target',
  `actual_date` date NOT NULL,
  `actual_value` int(11) NOT NULL,
  `keterangan_actual` text DEFAULT NULL,
  `file_actual` varchar(250) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  `last_ip_address` varchar(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_idp_actual_to_idp_target` (`idp_target_id`),
  KEY `FK_idp_actual_to_created_biodata` (`created_by`),
  KEY `FK_idp_actual_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_idp_actual_to_idp_target` FOREIGN KEY (`idp_target_id`) REFERENCES `trn_idp_target` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_idp_actual_file` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `idp_actual_id` varchar(50) NOT NULL COMMENT 'FK to idp_actual',
  `file_path` varchar(250) NOT NULL COMMENT 'file_path',
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_idp_actual_file_to_idp_actual` (`idp_actual_id`),
  KEY `FK_idp_actual_file_to_created_biodata` (`created_by`),
  KEY `FK_idp_actual_file_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_idp_actual_file_to_idp_actual` FOREIGN KEY (`idp_actual_id`) REFERENCES `trn_idp_actual` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_idp_actual_review` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `idp_actual_id` varchar(50) NOT NULL,
  `people_comment` text DEFAULT NULL,
  `review` enum('Sangat Memuaskan','Memuaskan','Kurang Memuaskan','Sangat Tidak Memuaskan','Empty') NOT NULL DEFAULT 'Empty',
  `last_ip_address` varchar(36) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_idp_actual_review_to_idp_actual` (`idp_actual_id`),
  KEY `FK_idp_actual_review_to_updated_biodata` (`updated_by`),
  KEY `FK_idp_actual_review_to_created_biodata` (`created_by`),
  CONSTRAINT `FK_idp_actual_review_to_idp_actual` FOREIGN KEY (`idp_actual_id`) REFERENCES `trn_idp_actual` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_idp_target` (
  `id` varchar(50) NOT NULL COMMENT 'IDPTARGET202402001',
  `idp_id` varchar(12) NOT NULL COMMENT 'reff to idp',
  `kode_kompetensi` varchar(15) NOT NULL,
  `target` text NOT NULL,
  `quantity` int(11) unsigned NOT NULL,
  `uom` varchar(50) NOT NULL,
  `due_date` date NOT NULL,
  `kode_development` varchar(20) NOT NULL COMMENT 'reff to development_type',
  `nik_pic` varchar(10) NOT NULL COMMENT 'reff to job history hr transaksi',
  `keterangan_target` text DEFAULT NULL,
  `periode` enum('daily','weekly','monthly','adhoc') NOT NULL DEFAULT 'adhoc',
  `allow_mentor` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `allow_pic` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `allow_mentee` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_idp_target_to_idp` (`idp_id`),
  KEY `FK_idp_target_to_kompetensi` (`kode_kompetensi`),
  KEY `FK_idp_target_to_development` (`kode_development`),
  KEY `FK_idp_target_to_pic_biodata` (`nik_pic`),
  KEY `FK_idp_target_to_created_biodata` (`created_by`),
  KEY `FK_idp_target_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_idp_target_to_development` FOREIGN KEY (`kode_development`) REFERENCES `mst_development_type` (`kode`) ON UPDATE CASCADE,
  CONSTRAINT `FK_idp_target_to_idp` FOREIGN KEY (`idp_id`) REFERENCES `trn_idp` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `FK_idp_target_to_kompetensi` FOREIGN KEY (`kode_kompetensi`) REFERENCES `mst_kompetensi` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_pdr` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `year` int(10) unsigned NOT NULL,
  `nik_staff` varchar(10) NOT NULL,
  `nama_staff` varchar(100) NOT NULL,
  `jabatan_staff` varchar(100) NOT NULL,
  `nik_leader` varchar(10) NOT NULL,
  `nama_leader` varchar(100) NOT NULL,
  `jabatan_leader` varchar(100) NOT NULL,
  `kode_lokasi` varchar(15) DEFAULT NULL,
  `kode_lokasi_grup` varchar(10) NOT NULL,
  `deskripsi` longtext DEFAULT NULL,
  `kelebihan` text NOT NULL,
  `kelemahan` text NOT NULL,
  `saran` enum('Dipertahankan','Rotasi','Promosi','Terminasi') NOT NULL,
  `predikat` enum('Low Performer','Performer','Star Performer') NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_nik_staff_to_biodata` (`nik_staff`),
  KEY `FK_nik_leader_to_biodata` (`nik_leader`),
  KEY `FK_kode_lokasi_to_mst_lokasi` (`kode_lokasi`),
  KEY `FK_kode_region_to_mst_wilayah` (`kode_lokasi_grup`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_pdr_detail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `id_trn_pdr` bigint(20) unsigned NOT NULL,
  `kode_kompetensi` varchar(5) NOT NULL COMMENT 'Kompetensi PDR',
  `catatan` longtext NOT NULL,
  `nilai` int(11) NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_id_trn_pdr_to_trn_pdr` (`id_trn_pdr`),
  KEY `FL_id_kompetensi_to_trn_pdr` (`kode_kompetensi`),
  KEY `FK_trn_pdr_detail_to_created_biodata` (`created_by`),
  KEY `FK_trn_pdr_detail_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_id_trn_pdr_to_trn_pdr` FOREIGN KEY (`id_trn_pdr`) REFERENCES `trn_pdr` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `FK_trn_pdr_detail_to_kompetensi` FOREIGN KEY (`kode_kompetensi`) REFERENCES `mst_kompetensi_pdr` (`kode`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_talent_development` (
  `id` varchar(12) NOT NULL,
  `nik_leader` varchar(10) NOT NULL,
  `nik_staff` varchar(10) NOT NULL,
  `deskripsi` mediumtext NOT NULL,
  `nilai` tinyint(3) unsigned DEFAULT NULL COMMENT 'untuk FRLC',
  `nama_penilai` varchar(50) DEFAULT NULL COMMENT 'untuk FRLC',
  `keterangan_nilai` mediumtext DEFAULT NULL COMMENT 'untuk FRLC',
  `nilai_leader` tinyint(3) unsigned DEFAULT NULL,
  `keterangan_nilai_leader` mediumtext DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  `canceled_reason` mediumtext DEFAULT NULL,
  `canceled_at` datetime DEFAULT NULL,
  `canceled_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_talent_development_created_user` (`created_by`),
  KEY `FK_talent_development_canceled_user` (`canceled_by`),
  KEY `FK_talent_development_updated_user` (`updated_by`),
  KEY `FK_talent_development_to_leader_job_history` (`nik_leader`),
  KEY `FK_talent_development_staff_riwayat_pekerjaan` (`nik_staff`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_talent_development_actual` (
  `id` varchar(50) NOT NULL,
  `talent_development_target_id` varchar(19) NOT NULL,
  `actual_date` date DEFAULT NULL,
  `deskripsi` text DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_talent_development_actual_to_talent_development_target` (`talent_development_target_id`),
  KEY `FK_talent_development_actual_to_created_biodata` (`created_by`),
  KEY `FK_talent_development_actual_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_talent_development_actual_to_talent_development_target` FOREIGN KEY (`talent_development_target_id`) REFERENCES `trn_talent_development_target` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_talent_development_actual_file` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `talent_development_actual_id` varchar(50) NOT NULL,
  `file_path` longtext NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_talent_development_actual_file_to_talent_development_actual` (`talent_development_actual_id`),
  KEY `FK_talent_development_actual_file_to_created_biodata` (`created_by`),
  KEY `FK_talent_development_actual_file_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_talent_development_actual_file_to_talent_development_actual` FOREIGN KEY (`talent_development_actual_id`) REFERENCES `trn_talent_development_actual` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_talent_development_actual_review` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `talent_development_actual_id` varchar(50) NOT NULL,
  `people_comment` text DEFAULT NULL,
  `review` enum('Sangat Memuaskan','Memuaskan','Kurang Memuaskan','Sangat Tidak Memuaskan','Empty') NOT NULL DEFAULT 'Empty',
  `last_ip_address` varchar(36) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_talent_development_actual_review_to_talent_development_actual` (`talent_development_actual_id`),
  KEY `FK_talent_development_actual_review_to_created_biodata` (`created_by`),
  KEY `FK_talent_development_actual_review_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_talent_development_actual_review_to_talent_development_actual` FOREIGN KEY (`talent_development_actual_id`) REFERENCES `trn_talent_development_actual` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_talent_development_target` (
  `id` varchar(19) NOT NULL,
  `talent_development_id` varchar(12) NOT NULL,
  `target` varchar(100) NOT NULL,
  `deskripsi` text DEFAULT NULL,
  `periode` enum('daily','weekly','monthly','yearly') NOT NULL,
  `due_date` date NOT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(10) DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_talent_development_target_to_talent_development` (`talent_development_id`),
  KEY `FK_talent_development_target_to_created_biodata` (`created_by`),
  KEY `FK_talent_development_target_to_updated_biodata` (`updated_by`),
  CONSTRAINT `FK_talent_development_target_to_talent_development` FOREIGN KEY (`talent_development_id`) REFERENCES `trn_talent_development` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;

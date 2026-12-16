-- full-api structure: 30-hr_access (structure only, no data). Database: hr_access_api
-- Taken from the running full-api databases of Evan's team, 16-12-2026. For MariaDB and MySQL 8.4.
-- Safe on a database that already has tables: only missing tables are created, existing ones are not touched.
-- Missing columns of existing tables: php database/full-api/check-structure.php
-- The default value of users.password is left out on purpose (it was an encrypted password).
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `mst_action` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `feature_id` int(10) unsigned NOT NULL,
  `kode` varchar(50) NOT NULL,
  `nama` varchar(150) NOT NULL,
  `aktif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_action_kode` (`feature_id`,`kode`),
  CONSTRAINT `fk_action_feature` FOREIGN KEY (`feature_id`) REFERENCES `mst_feature` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_application` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `kode` varchar(50) NOT NULL,
  `nama` varchar(150) NOT NULL,
  `aktif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_application_kode` (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_feature` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `module_id` int(10) unsigned NOT NULL,
  `kode` varchar(50) NOT NULL,
  `nama` varchar(150) NOT NULL,
  `aktif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_feature_kode` (`module_id`,`kode`),
  CONSTRAINT `fk_feature_module` FOREIGN KEY (`module_id`) REFERENCES `mst_module` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_module` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `application_id` int(10) unsigned NOT NULL,
  `kode` varchar(50) NOT NULL,
  `nama` varchar(150) NOT NULL,
  `aktif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_module_kode` (`application_id`,`kode`),
  CONSTRAINT `fk_module_application` FOREIGN KEY (`application_id`) REFERENCES `mst_application` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `mst_role` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `nama` varchar(100) NOT NULL,
  `keterangan` varchar(255) DEFAULT NULL,
  `trustee_type` enum('all','user_defined') NOT NULL DEFAULT 'all',
  `by_lokasi` tinyint(1) NOT NULL DEFAULT 0,
  `by_tingkat_jabatan` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_nama` (`nama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `personal_access_token` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nik` varchar(10) DEFAULT NULL,
  `name` varchar(150) NOT NULL COMMENT 'USERNAME - APP_NAME ex: marvin.priyatno - Care or marvin.priyatno - Informance',
  `token` varchar(100) DEFAULT NULL,
  `last_used_at` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `personal_access_token_details` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `personal_access_token_id` bigint(20) unsigned NOT NULL,
  `fcm_token` varchar(255) NOT NULL COMMENT 'FCM registration token of the device, not the login token',
  `platform` enum('android','ios') DEFAULT NULL COMMENT 'App\\Enums\\Platform',
  `last_seen_at` datetime DEFAULT NULL COMMENT 'last time the app sent this fcm_token',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_pat_details_access_token` (`personal_access_token_id`),
  UNIQUE KEY `unique_pat_details_fcm_token` (`fcm_token`),
  CONSTRAINT `fk_pat_details_access_token` FOREIGN KEY (`personal_access_token_id`) REFERENCES `personal_access_token` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_audit_trail` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `created_at` datetime(3) NOT NULL COMMENT 'Waktu request (Asia/Jakarta)',
  `api` varchar(50) NOT NULL COMMENT 'API yang menerima request, mis. api-hris',
  `app` varchar(30) DEFAULT NULL COMMENT 'Aplikasi asal: hris_web, ess_mobile, web_career, psikotes',
  `actor_type` varchar(20) NOT NULL COMMENT 'karyawan, kandidat, peserta, publik, sistem, token_tidak_valid, tidak_diketahui',
  `actor_id` varchar(150) DEFAULT NULL COMMENT 'NIK karyawan, email kandidat / peserta',
  `actor_name` varchar(150) DEFAULT NULL COMMENT 'Nama bila diketahui saat dicatat (karyawan: dari mst_biodata saat dibaca)',
  `method` varchar(10) NOT NULL,
  `route` varchar(255) NOT NULL COMMENT 'METHOD uri dari routes/api.php',
  `path` varchar(500) DEFAULT NULL COMMENT 'URL yang dipanggil, tanpa query',
  `modul` varchar(100) DEFAULT NULL COMMENT 'Fitur, mis. trn_ptkp_diary',
  `aksi` varchar(50) DEFAULT NULL COMMENT 'create, update, delete, approve, export, login ...',
  `access_key` varchar(150) DEFAULT NULL,
  `record_id` varchar(255) DEFAULT NULL COMMENT 'Parameter route atau id/kode/nik di body',
  `target_nik` varchar(20) DEFAULT NULL COMMENT 'NIK karyawan yang datanya diubah (pertama bila bulk), beda dengan actor_id',
  `target_niks` text DEFAULT NULL COMMENT 'JSON semua NIK target pada request bulk (maks 50), NULL bila hanya satu',
  `is_bulk` tinyint(1) NOT NULL DEFAULT 0,
  `total` int(10) unsigned DEFAULT NULL COMMENT 'Jumlah data pada request bulk',
  `keterangan` varchar(500) DEFAULT NULL,
  `http_status` smallint(5) unsigned NOT NULL,
  `success` tinyint(1) NOT NULL,
  `message` varchar(500) DEFAULT NULL COMMENT 'Pesan dari response API',
  `ip` varchar(45) DEFAULT NULL COMMENT 'IP koneksi (REMOTE_ADDR), bukan dari input user',
  `user_agent` varchar(500) DEFAULT NULL,
  `payload` mediumtext DEFAULT NULL COMMENT 'Body request; password/token disamarkan, file jadi nama',
  `duration_ms` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_actor` (`actor_id`,`created_at`),
  KEY `idx_audit_ip` (`ip`,`created_at`),
  KEY `idx_audit_app` (`app`,`created_at`),
  KEY `idx_audit_modul` (`modul`,`created_at`),
  KEY `idx_audit_type` (`actor_type`,`created_at`),
  KEY `idx_audit_target` (`target_nik`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Audit trail semua API (1 baris per request)';

CREATE TABLE IF NOT EXISTS `trn_role_action` (
  `role_id` int(10) unsigned NOT NULL,
  `action_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`role_id`,`action_id`),
  KEY `idx_role_action_action` (`action_id`),
  CONSTRAINT `fk_role_action_action` FOREIGN KEY (`action_id`) REFERENCES `mst_action` (`id`),
  CONSTRAINT `fk_role_action_role` FOREIGN KEY (`role_id`) REFERENCES `mst_role` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_role_lokasi` (
  `role_id` int(10) unsigned NOT NULL,
  `kode_lokasi` varchar(15) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`role_id`,`kode_lokasi`),
  CONSTRAINT `fk_role_lokasi_role` FOREIGN KEY (`role_id`) REFERENCES `mst_role` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_role_perusahaan` (
  `role_id` int(10) unsigned NOT NULL,
  `kode_perusahaan` varchar(5) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`role_id`,`kode_perusahaan`),
  CONSTRAINT `fk_role_perusahaan_role` FOREIGN KEY (`role_id`) REFERENCES `mst_role` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_role_tingkat_jabatan` (
  `role_id` int(10) unsigned NOT NULL,
  `kode_tingkat_jabatan` varchar(5) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`role_id`,`kode_tingkat_jabatan`),
  CONSTRAINT `fk_role_tingkat_jabatan_role` FOREIGN KEY (`role_id`) REFERENCES `mst_role` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_user_action` (
  `nik` varchar(50) NOT NULL,
  `action_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`nik`,`action_id`),
  KEY `idx_user_action_action` (`action_id`),
  CONSTRAINT `fk_user_action_action` FOREIGN KEY (`action_id`) REFERENCES `mst_action` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_user_action_deny` (
  `nik` varchar(50) NOT NULL,
  `action_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`nik`,`action_id`),
  KEY `idx_user_action_deny_action` (`action_id`),
  CONSTRAINT `fk_user_action_deny_action` FOREIGN KEY (`action_id`) REFERENCES `mst_action` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_user_data_exception` (
  `nik` varchar(50) NOT NULL,
  `jenis` enum('lokasi','tingkat_jabatan','perusahaan') NOT NULL,
  `kode` varchar(15) NOT NULL,
  `mode` enum('add','remove') NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`nik`,`jenis`,`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `trn_user_role` (
  `nik` varchar(50) NOT NULL,
  `role_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `created_by` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`nik`,`role_id`),
  KEY `idx_user_role_role` (`role_id`),
  CONSTRAINT `fk_user_role_role` FOREIGN KEY (`role_id`) REFERENCES `mst_role` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nik` varchar(10) NOT NULL,
  `password` varchar(300) NOT NULL,
  `is_password_changed` tinyint(1) NOT NULL DEFAULT 0,
  `remember_token` varchar(100) DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `last_login_ip` varchar(15) DEFAULT NULL,
  `is_ess_mobile` tinyint(4) NOT NULL DEFAULT 1,
  `is_hris_web` tinyint(4) NOT NULL DEFAULT 0,
  `aktif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp(),
  `created_by` varchar(10) DEFAULT NULL,
  `updated_by` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `FK_users_to_biodata` (`nik`),
  KEY `FK_users_to_created_biodata` (`created_by`),
  KEY `FK_users_to_updated_biodata` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;

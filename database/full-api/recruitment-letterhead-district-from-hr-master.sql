-- full-api (Evan team, 12-12-2026): the districts (kecamatan) and the company letterheads (kop surat + logo) the recruitment portal
-- reads, copied ONCE from the old hr_master database into the HRIS masters (master_records, collections /kecamatan and /kop_surat,
-- menu Recruitment > Configuration > Letterhead & District). After this copy HR changes them on that screen; the portal reads
-- them through API v1 (masters/districts, masters/letterheads).
--
-- Run by the database admin during the move (like move-data), never by an application:
--   mariadb --defaults-extra-file=<cnf> -P<port> < database/full-api/recruitment-letterhead-district-from-hr-master.sql
-- Source: hr_master_2026 (only read). Production with another source prefix: replace "hr_master_2026." first. Target: hris_api.
-- Rows already there (same collection + key) are kept (INSERT IGNORE), so the script can run again without overwriting what HR
-- changed. legacy_table / legacy_id say where a row came from.
--
-- Old table -> collection (the portal's old readers: CandidateAddress, PortalStatusController::search, OfferingLetter, McuLetter):
--   mst_kecamatan (kode, nama, kode_kota, aktif)                                   -> /kecamatan
--   mst_kop_surat + mst_logo_perusahaan (id_logo; plain base64 -> data URI)       -> /kop_surat (logo kept per letterhead)

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, parent_key, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/kecamatan', k.kode, k.nama, k.kode_kota, IF(k.aktif = 1, 'Active', 'Inactive'),
       JSON_OBJECT('kode', k.kode, 'nama', k.nama, 'kode_kota', k.kode_kota),
       'hr_master_2026.mst_kecamatan', k.kode, 1, NOW(3)
FROM hr_master_2026.mst_kecamatan k
ORDER BY k.kode;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, parent_key, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/kop_surat', s.kode_perusahaan, NULL, NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', s.kode_perusahaan, 'kota_alamat_1', s.kota_alamat_1, 'alamat_1', s.alamat_1,
                   'kota_alamat_2', IFNULL(s.kota_alamat_2, ''), 'alamat_2', IFNULL(s.alamat_2, ''),
                   'show_alamat_di_kop', IF(s.show_alamat_di_kop = 1, 'Yes', 'No'),
                   'logo', CASE WHEN l.logo IS NULL OR l.logo = '' THEN ''
                                WHEN l.logo LIKE 'data:%' THEN l.logo
                                WHEN l.logo LIKE 'iVBOR%' THEN CONCAT('data:image/png;base64,', l.logo)
                                WHEN l.logo LIKE '/9j/%' THEN CONCAT('data:image/jpeg;base64,', l.logo)
                                WHEN l.logo LIKE 'R0lGOD%' THEN CONCAT('data:image/gif;base64,', l.logo)
                                ELSE CONCAT('data:image/png;base64,', l.logo) END),
       'hr_master_2026.mst_kop_surat', CAST(s.id AS CHAR), 1, NOW(3)
FROM hr_master_2026.mst_kop_surat s
LEFT JOIN hr_master_2026.mst_logo_perusahaan l ON l.id = s.id_logo
ORDER BY s.id;

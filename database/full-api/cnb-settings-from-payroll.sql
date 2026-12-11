-- full-api (Evan team, 12-12-2026): the C&B proposal settings of the recruitment portal, copied ONCE from the old payroll
-- database into the HRIS masters (master_records, collections /cnb_setting/*, menu Recruitment > C&B Proposal Settings).
-- After this copy HR changes them on that screen; the portal reads them through API v1 (masters.payroll).
--
-- Run by the database admin during the move (like move-data), never by an application:
--   mariadb --defaults-extra-file=<cnf> -P<port> < database/full-api/cnb-settings-from-payroll.sql
-- Source: payroll_2026 + hr_transaksi_2026 (only read). Production with another source prefix: replace "payroll_2026." and
-- "hr_transaksi_2026." first. Target: hris_api. Rows already there (same collection + key) are kept (INSERT IGNORE), so the
-- script can run again without overwriting what HR changed. legacy_table / legacy_id say where a row came from.
--
-- Old table -> collection (the portal's old reader: api-portal-recruitment app/Support/PayrollRates.php):
--   mst_komponen_gaji (type, is_cnb_proposal, kategori_cnb, formula_cnb_proposal, init_show_cnb_proposal)
--     + mst_bpjs_komponen_gaji + order of mst_template_gaji_detail          -> /cnb_setting/item
--   trn_template_gaji_perusahaan                                             -> /cnb_setting/company_template
--   mst_bpjs_tk_formula, mst_bpjs_kes_formula                                -> /cnb_setting/bpjs_formula
--   mst_bpjs_tk_detail (+ hr_transaksi trn_detail_perusahaan)                -> /cnb_setting/bpjs_tk_map
--   mst_bpjs_kes_detail                                                      -> /cnb_setting/bpjs_kes_map
--   mst_npp_bpjs_tk + _detail (active)                                       -> /cnb_setting/npp_tk_map
--   mst_npp_bpjs_kes + _detail (active)                                      -> /cnb_setting/npp_kes_map
--   mst_kpp + mst_kpp_detail (active)                                        -> /cnb_setting/kpp_map
--   mst_template_pph + _detail_kriteria (active; template by its name)       -> /cnb_setting/pph_template_map
-- Where the old reader took "the first" of several rows, the rows are inserted in that order, so INSERT IGNORE keeps the same one.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/item', k.kode, k.nama, IF(k.aktif = 1, 'Active', 'Inactive'),
       JSON_OBJECT('kode', k.kode, 'jenis', k.type, 'tampil', IF(k.is_cnb_proposal = 1, 'Yes', 'No'), 'kategori', IFNULL(k.kategori_cnb, ''),
                   'rumus', IFNULL(k.formula_cnb_proposal, ''), 'tampil_awal', IF(k.init_show_cnb_proposal = 1, 'Yes', 'No'),
                   'bpjs', IFNULL(b.formula, ''), 'urutan', o.urutan),
       'payroll_2026.mst_komponen_gaji', k.kode, 1, NOW(3)
FROM payroll_2026.mst_komponen_gaji k
LEFT JOIN payroll_2026.mst_bpjs_komponen_gaji b ON b.kode_komponen_gaji = k.kode AND b.formula IN ('jht_tk', 'jp_tk')
LEFT JOIN (SELECT kode_komponen_gaji, MIN(n) AS urutan
           FROM (SELECT kode_komponen_gaji, ROW_NUMBER() OVER (PARTITION BY kode_template_gaji ORDER BY id) AS n
                 FROM payroll_2026.mst_template_gaji_detail) x GROUP BY kode_komponen_gaji) o ON o.kode_komponen_gaji = k.kode
ORDER BY k.kode;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/company_template', CONCAT(o.kode_perusahaan, '|', o.kode_template_gaji), NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', o.kode_perusahaan, 'kode_template_gaji', o.kode_template_gaji, 'is_default', IF(o.is_default = 1, 'Yes', 'No')),
       'payroll_2026.trn_template_gaji_perusahaan', o.id, 1, NOW(3)
FROM payroll_2026.trn_template_gaji_perusahaan o ORDER BY o.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/bpjs_formula', CONCAT(f.kode_template_gaji, '|BPJS TK|', f.kode_bpjs_tk), NULL, 'Active',
       JSON_OBJECT('kode_template_gaji', f.kode_template_gaji, 'jenis', 'BPJS TK', 'kode_bpjs', f.kode_bpjs_tk, 'rumus', IFNULL(f.formula, '')),
       'payroll_2026.mst_bpjs_tk_formula', f.id, 1, NOW(3)
FROM payroll_2026.mst_bpjs_tk_formula f ORDER BY f.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/bpjs_formula', CONCAT(f.kode_template_gaji, '|BPJS Kesehatan|', f.kode_bpjs_kes), NULL, 'Active',
       JSON_OBJECT('kode_template_gaji', f.kode_template_gaji, 'jenis', 'BPJS Kesehatan', 'kode_bpjs', f.kode_bpjs_kes, 'rumus', IFNULL(f.formula, '')),
       'payroll_2026.mst_bpjs_kes_formula', f.id, 1, NOW(3)
FROM payroll_2026.mst_bpjs_kes_formula f ORDER BY f.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/bpjs_tk_map', CONCAT(p.kode_perusahaan, '|', p.kode_lokasi, '|', d.kode_tipe_karyawan, '|', d.kode_bpjs_tk), NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', p.kode_perusahaan, 'kode_lokasi', p.kode_lokasi, 'kode_tipe_karyawan', d.kode_tipe_karyawan, 'kode_bpjs_tk', d.kode_bpjs_tk),
       'payroll_2026.mst_bpjs_tk_detail', d.id, 1, NOW(3)
FROM payroll_2026.mst_bpjs_tk_detail d
JOIN hr_transaksi_2026.trn_detail_perusahaan p ON p.id = d.id_detail_perusahaan
ORDER BY d.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/bpjs_kes_map', CONCAT(d.kode_tingkat_jabatan, '|', d.kode_bpjs_kes), NULL, 'Active',
       JSON_OBJECT('kode_tingkat_jabatan', d.kode_tingkat_jabatan, 'kode_bpjs_kes', d.kode_bpjs_kes),
       'payroll_2026.mst_bpjs_kes_detail', d.id, 1, NOW(3)
FROM payroll_2026.mst_bpjs_kes_detail d ORDER BY d.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/npp_tk_map', CONCAT(n.kode_perusahaan, '|', d.kode_lokasi, '|', d.kode_tingkat_jabatan), NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', n.kode_perusahaan, 'kode_lokasi', d.kode_lokasi, 'kode_tingkat_jabatan', d.kode_tingkat_jabatan, 'kode_npp', n.kode),
       'payroll_2026.mst_npp_bpjs_tk_detail', d.id, 1, NOW(3)
FROM payroll_2026.mst_npp_bpjs_tk n
JOIN payroll_2026.mst_npp_bpjs_tk_detail d ON d.kode_npp_bpjs_tk = n.kode
WHERE n.aktif = 1
ORDER BY n.kode, d.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/npp_kes_map', CONCAT(n.kode_perusahaan, '|', d.kode_tingkat_jabatan), NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', n.kode_perusahaan, 'kode_tingkat_jabatan', d.kode_tingkat_jabatan, 'kode_npp', n.kode),
       'payroll_2026.mst_npp_bpjs_kes_detail', d.id, 1, NOW(3)
FROM payroll_2026.mst_npp_bpjs_kes n
JOIN payroll_2026.mst_npp_bpjs_kes_detail d ON d.kode_npp_bpjs_kes = n.kode
WHERE n.aktif = 1
ORDER BY n.kode, d.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/kpp_map', CONCAT(d.kode_perusahaan, '|', d.kode_lokasi, '|', d.kode_tingkat_jabatan), NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', d.kode_perusahaan, 'kode_lokasi', d.kode_lokasi, 'kode_tingkat_jabatan', d.kode_tingkat_jabatan, 'kode_kpp', k.kode),
       'payroll_2026.mst_kpp_detail', d.id, 1, NOW(3)
FROM payroll_2026.mst_kpp_detail d
JOIN payroll_2026.mst_kpp k ON k.kode = d.kode_kpp
WHERE d.aktif = 1 AND k.aktif = 1
ORDER BY d.id;

INSERT IGNORE INTO hris_api.master_records (collection, record_key, name, status, data, legacy_table, legacy_id, version, created_at)
SELECT '/cnb_setting/pph_template_map', CONCAT(c.kode_perusahaan, '|', c.kode_lokasi, '|', c.kode_tipe_karyawan), NULL, 'Active',
       JSON_OBJECT('kode_perusahaan', c.kode_perusahaan, 'kode_lokasi', c.kode_lokasi, 'kode_tipe_karyawan', c.kode_tipe_karyawan, 'kode_pph_template', t.nama),
       'payroll_2026.mst_template_pph_detail_kriteria', c.id, 1, NOW(3)
FROM payroll_2026.mst_template_pph_detail_kriteria c
JOIN payroll_2026.mst_template_pph t ON t.id = c.id_template_pph
WHERE t.aktif = 1
ORDER BY t.id, c.id;

-- what was copied, and the codes the HRIS masters do not know (to fix in HRIS before using the C&B sheet)
SELECT collection, COUNT(*) AS rows_now FROM hris_api.master_records WHERE collection LIKE '/cnb\_setting/%' GROUP BY collection;

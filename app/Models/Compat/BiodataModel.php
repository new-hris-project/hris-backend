<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * full-api stand-in for the old hr_master.mst_biodata, from hris_api.employees (read-only). Old column names; the two
 * superiors come from employees.manager_employee_id (1 = manager, 2 = manager of the manager, as LegacySync did).
 * Extra columns the old table did not have: employment_status, kode_perusahaan, kode_lokasi, kode_department, kode_posisi,
 * kode_tingkat_jabatan, kode_tipe_karyawan.
 */
class BiodataModel extends HrisView
{
    protected $table = 'mst_biodata';

    protected $primaryKey = 'nik';

    protected $keyType = 'string';

    protected $casts = ['tanggal_lahir' => 'date', 'tanggal_bergabung' => 'date', 'tanggal_resign' => 'date'];

    protected static function source(): QueryBuilder
    {
        $db = static::db();

        return $db->table('employees as e')
            ->leftJoin('employees as m1', 'm1.id', '=', 'e.manager_employee_id')
            ->leftJoin('employees as m2', 'm2.id', '=', 'm1.manager_employee_id')
            ->select([
                'e.id', 'e.employee_no AS nik', 'e.full_name AS nama', 'e.birth_date AS tanggal_lahir', 'e.birth_place AS tempat_lahir',
                'e.join_date AS tanggal_bergabung', 'e.resign_date AS tanggal_resign',
                $db->raw("(CASE e.gender WHEN 'Male' THEN 'L' WHEN 'Female' THEN 'P' ELSE e.gender END) AS jenis_kelamin"),
                'e.marital_status_code AS kode_status_pernikahan', 'e.religion_code AS kode_agama', 'e.ethnicity_code AS kode_etnis',
                'e.nationality_code AS kewarganegaraan', 'e.work_email AS email_kantor', 'e.personal_email AS email_pribadi',
                'e.phone_1 AS no_telp_01', 'e.phone_2 AS no_telp_02', 'e.id_card_address AS alamat_ktp', 'e.domicile_address AS alamat_domisili',
                'e.tax_address AS alamat_npwp', 'm1.employee_no AS nik_superior_01', 'm2.employee_no AS nik_superior_02',
                'e.employment_status', 'e.company_code AS kode_perusahaan', 'e.physical_location_code AS kode_lokasi',
                'e.department_code AS kode_department', 'e.job_title_code AS kode_posisi', 'e.job_level_code AS kode_tingkat_jabatan',
                'e.employee_type_code AS kode_tipe_karyawan', 'e.created_at', 'e.updated_at',
                // old columns HRIS does not give out here: the NPWP number is sealed in HRIS (API v1 masks it), created_by/updated_by were never kept
                $db->raw('NULL AS nomor_npwp'), $db->raw('NULL AS created_by'), $db->raw('NULL AS updated_by'),
            ]);
    }

    /** the extra HRIS columns are for the code, not for the answers: a serialized row has the old mst_biodata keys only */
    protected $hidden = ['id', 'employment_status', 'kode_perusahaan', 'kode_lokasi', 'kode_department', 'kode_posisi', 'kode_tingkat_jabatan', 'kode_tipe_karyawan'];

    public function status_pernikahan()
    {
        return $this->belongsTo(StatusPernikahanModel::class, 'kode_status_pernikahan', 'kode');
    }

    public function agama()
    {
        return $this->belongsTo(AgamaModel::class, 'kode_agama', 'kode');
    }

    public function riwayat_detail_perusahaan()
    {
        return $this->hasOne(TrnRiwayatDetailPerusahaanModel::class, 'nik', 'nik');
    }

    public function riwayat_posisi()
    {
        return $this->hasOne(TrnRiwayatPosisiModel::class, 'nik', 'nik');
    }

    public function riwayat_tingkat_jabatan()
    {
        return $this->hasOne(TrnRiwayatTingkatJabatanModel::class, 'nik', 'nik');
    }

    public function riwayat_tipe_karyawan()
    {
        return $this->hasOne(TrnRiwayatTipeKaryawanModel::class, 'nik', 'nik');
    }

    public function keluarga()
    {
        return $this->hasMany(TrnKeluargaModel::class, 'nik', 'nik');
    }

    public function trn_terminasi()
    {
        return $this->hasOne(TrnTerminasiModel::class, 'nik', 'nik');
    }
}

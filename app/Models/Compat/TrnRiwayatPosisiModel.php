<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_riwayat_posisi: the current value per employee from hris_api.employees (read-only). */
class TrnRiwayatPosisiModel extends EmployeeView
{
    protected $table = 'trn_riwayat_posisi';

    protected static function source(): QueryBuilder
    {
        return static::db()->table('employees as e')->select([
            'e.id', 'e.employee_no AS nik', static::db()->raw("CONCAT(e.department_code, '|', e.physical_location_code, '|', e.job_title_code) AS id_posisi"), 'e.job_title_code AS kode_posisi', 'e.department_code AS kode_department',
            'e.join_date AS tanggal_awal', 'e.join_date AS tanggal_efektif', 'e.created_at', 'e.updated_at',
        ]);
    }

    public function trn_posisi()
    {
        return $this->belongsTo(TrnPosisiModel::class, 'id_posisi', 'id');
    }
}

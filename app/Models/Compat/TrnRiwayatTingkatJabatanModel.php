<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_riwayat_tingkat_jabatan: the current value per employee from hris_api.employees (read-only). */
class TrnRiwayatTingkatJabatanModel extends EmployeeView
{
    protected $table = 'trn_riwayat_tingkat_jabatan';

    protected static function source(): QueryBuilder
    {
        return static::db()->table('employees as e')->select([
            'e.id', 'e.employee_no AS nik', 'e.job_level_code AS kode_tingkat_jabatan',
            'e.join_date AS tanggal_awal', 'e.join_date AS tanggal_efektif', 'e.created_at', 'e.updated_at',
        ]);
    }

    public function tingkat_jabatan()
    {
        return $this->belongsTo(TingkatJabatanModel::class, 'kode_tingkat_jabatan', 'kode');
    }
}

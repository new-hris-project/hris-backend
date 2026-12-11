<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_riwayat_tipe_karyawan: the current value per employee from hris_api.employees (read-only). */
class TrnRiwayatTipeKaryawanModel extends EmployeeView
{
    protected $table = 'trn_riwayat_tipe_karyawan';

    protected static function source(): QueryBuilder
    {
        return static::db()->table('employees as e')->select([
            'e.id', 'e.employee_no AS nik', 'e.employee_type_code AS kode_tipe_karyawan', 'e.contract_end AS tanggal_akhir_kontrak', static::db()->raw('NULL AS tanggal_akhir'),
            'e.join_date AS tanggal_awal', 'e.join_date AS tanggal_efektif', 'e.created_at', 'e.updated_at',
        ]);
    }

    public function tipe_karyawan()
    {
        return $this->belongsTo(TipeKaryawanModel::class, 'kode_tipe_karyawan', 'kode');
    }
}

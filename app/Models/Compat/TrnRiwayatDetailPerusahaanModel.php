<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_riwayat_detail_perusahaan: the current value per employee from hris_api.employees (read-only). */
class TrnRiwayatDetailPerusahaanModel extends EmployeeView
{
    protected $table = 'trn_riwayat_detail_perusahaan';

    protected static function source(): QueryBuilder
    {
        return static::db()->table('employees as e')->select([
            'e.id', 'e.employee_no AS nik', static::db()->raw("CONCAT(e.company_code, '|', e.physical_location_code) AS id_detail_perusahaan"), 'e.company_code AS kode_perusahaan', 'e.physical_location_code AS kode_lokasi',
            'e.join_date AS tanggal_awal', 'e.join_date AS tanggal_efektif', 'e.created_at', 'e.updated_at',
        ]);
    }

    public function detail_perusahaan()
    {
        return $this->belongsTo(TrnDetailPerusahaanModel::class, 'id_detail_perusahaan', 'id');
    }
}

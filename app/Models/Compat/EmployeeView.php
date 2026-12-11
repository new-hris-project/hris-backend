<?php

namespace App\Models\Compat;

/**
 * Base of the old trn_riwayat_* stand-ins: HRIS keeps only the current value per employee (employees), so each
 * "history" has one row per employee (id = employees.id, tanggal_awal = join date). The old history rows are not kept.
 */
abstract class EmployeeView extends HrisView
{
    protected $keyType = 'int';

    public function biodata()
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }
}

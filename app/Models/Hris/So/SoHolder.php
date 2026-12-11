<?php

namespace App\Models\Hris\So;

/** trn_struktur_organisasi: an employee in a slot; biodata is the HRIS employee of the NIK */
class SoHolder extends SoModel
{
    protected $table = 'trn_struktur_organisasi';

    public function biodata()
    {
        return $this->belongsTo(SoEmployee::class, 'nik', 'employee_no');
    }
}

<?php

namespace App\Models\Hris\So;

/** an org position (/trn_posisi): department + location + job title; its id is what a slot keeps in id_trn_posisi */
class OrgPosition extends MasterRecord
{
    protected const COLLECTION = '/trn_posisi';

    public function getKodePosisiAttribute(): ?string
    {
        return $this->field('kode_posisi');
    }

    public function posisi()
    {
        return $this->belongsTo(JobTitle::class, 'kode_posisi', 'record_key');
    }
}

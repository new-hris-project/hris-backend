<?php

namespace App\Models\Hris\So;

/** a job title (/posisi), with its job level range (level_start..level_end, as kode_tingkat_jabatan_awal..akhir before) */
class JobTitle extends MasterRecord
{
    protected const COLLECTION = '/posisi';

    public function getNamaAttribute(): ?string
    {
        return $this->attributes['name'] ?? null;
    }

    public function getKodeTingkatJabatanAwalAttribute(): ?string
    {
        return $this->field('level_start');
    }

    public function getKodeTingkatJabatanAkhirAttribute(): ?string
    {
        return $this->field('level_end');
    }
}

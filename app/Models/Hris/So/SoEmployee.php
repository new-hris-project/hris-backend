<?php

namespace App\Models\Hris\So;

/** an HRIS employee with the names the structure used for the old biodata: nik, nama, tanggal_bergabung (read only) */
class SoEmployee extends SoModel
{
    protected $table = 'employees';

    public function getNikAttribute(): string
    {
        return (string) $this->attributes['employee_no'];
    }

    public function getNamaAttribute(): ?string
    {
        return $this->attributes['full_name'] ?? null;
    }

    public function getTanggalBergabungAttribute(): ?string
    {
        $d = $this->attributes['join_date'] ?? null;

        return $d === null ? null : substr((string) $d, 0, 10);
    }
}

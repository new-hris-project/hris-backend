<?php

namespace App\Models\Hris\So;

/** mst_struktur_organisasi: one structure (a department tree) */
class SoStructure extends SoModel
{
    protected $table = 'mst_struktur_organisasi';

    public function so_detail()
    {
        return $this->hasMany(SoSlot::class, 'id_so', 'id');
    }

    public function change_request()
    {
        return $this->hasOne(SoChangeRequest::class, 'id_so', 'id')->latestOfMany();
    }

    public function change_requests()
    {
        return $this->hasMany(SoChangeRequest::class, 'id_so', 'id');
    }
}

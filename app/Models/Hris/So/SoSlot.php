<?php

namespace App\Models\Hris\So;

/** mst_struktur_organisasi_detail: a slot; id_trn_posisi is the id of the HRIS master record /trn_posisi */
class SoSlot extends SoModel
{
    protected $table = 'mst_struktur_organisasi_detail';

    /** allow_request_ptk of a slot from a change: the value sent, else 1 for level group E and above (the same rule as before) */
    public static function allowRequestPtk($payload): int
    {
        if (isset($payload->allow_request_ptk)) {
            return (int) (bool) $payload->allow_request_ptk;
        }

        return strcmp(strtoupper((string) ($payload->kode_group_tingkat_jabatan ?? '')), 'E') >= 0 ? 1 : 0;
    }

    public function so()
    {
        return $this->belongsTo(SoStructure::class, 'id_so', 'id');
    }

    public function jabatan()
    {
        return $this->belongsTo(OrgPosition::class, 'id_trn_posisi', 'id');
    }

    public function child()
    {
        return $this->hasMany(SoSlot::class, 'id_so_detail', 'id');
    }

    public function parent()
    {
        return $this->belongsTo(SoSlot::class, 'id_so_detail', 'id');
    }

    public function trn()
    {
        return $this->hasMany(SoHolder::class, 'id_so_detail', 'id');
    }

    public function coordinated()
    {
        return $this->hasMany(SoCoordinated::class, 'id_so_detail_parent', 'id');
    }
}

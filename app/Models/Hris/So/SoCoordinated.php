<?php

namespace App\Models\Hris\So;

/** trn_struktur_organisasi_coordinated: a slot shown beside another one */
class SoCoordinated extends SoModel
{
    protected $table = 'trn_struktur_organisasi_coordinated';

    public function parent()
    {
        return $this->belongsTo(SoSlot::class, 'id_so_detail_parent', 'id');
    }

    public function child()
    {
        return $this->belongsTo(SoSlot::class, 'id_so_detail_child', 'id');
    }
}

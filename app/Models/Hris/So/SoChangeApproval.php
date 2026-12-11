<?php

namespace App\Models\Hris\So;

class SoChangeApproval extends SoModel
{
    protected $table = 'trn_so_change_request_approval';

    public function change_request()
    {
        return $this->belongsTo(SoChangeRequest::class, 'id_trn_so_cr', 'id');
    }
}

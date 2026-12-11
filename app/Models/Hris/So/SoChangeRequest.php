<?php

namespace App\Models\Hris\So;

/** trn_so_change_request: a draft of changes to one structure (Open, Verified, Approved, Rejected) */
class SoChangeRequest extends SoModel
{
    protected $table = 'trn_so_change_request';

    public function approval()
    {
        return $this->hasMany(SoChangeApproval::class, 'id_trn_so_cr', 'id');
    }

    public function cr_so_detail()
    {
        return $this->hasMany(SoChangeSlot::class, 'id_trn_so_cr', 'id');
    }

    public function cr_trn_people()
    {
        return $this->hasMany(SoChangePeople::class, 'id_trn_so_cr', 'id');
    }

    public function cr_trn_approval()
    {
        return $this->hasMany(SoChangeApproval::class, 'id_trn_so_cr', 'id');
    }
}

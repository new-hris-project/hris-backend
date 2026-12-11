<?php

namespace App\Models;

class TrnIdpActualReviewModel extends ParentModel
{
    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_idp_actual_review';
    }

    public function idpActual(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnIdpActualModel', 'idp_actual_id', 'id');
    }

    public function created_nik(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'created_by', 'nik');
    }

    public function updated_nik(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'updated_by', 'nik');
    }
}

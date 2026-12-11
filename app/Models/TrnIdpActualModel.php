<?php

namespace App\Models;

class TrnIdpActualModel extends ParentModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_idp_actual';
    }

    public function idpTarget(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnIdpTargetModel', 'idp_target_id', 'id');
    }

    public function idpActualFiles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnIdpActualFileModel', 'idp_actual_id', 'id');
    }

    public function idpActualReviews(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnIdpActualReviewModel', 'idp_actual_id', 'id');
    }

    public function created_nik(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'created_by', 'nik');
    }
}

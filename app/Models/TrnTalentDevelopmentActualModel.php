<?php

namespace App\Models;

/** talent_development.trn_talent_development_actual: a progress entry, made in mobile ESS (My Task). */
class TrnTalentDevelopmentActualModel extends ParentModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_talent_development_actual';
    }

    public function tdTarget(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnTalentDevelopmentTargetModel', 'talent_development_target_id', 'id');
    }

    public function tdActualFiles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnTalentDevelopmentActualFileModel', 'talent_development_actual_id', 'id');
    }

    public function tdActualReviews(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnTalentDevelopmentActualReviewModel', 'talent_development_actual_id', 'id');
    }

    public function created_nik(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'created_by', 'nik');
    }
}

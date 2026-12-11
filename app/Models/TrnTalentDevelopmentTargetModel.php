<?php

namespace App\Models;

/** talent_development.trn_talent_development_target: a target of a talent development (target, deskripsi, periode, due_date). */
class TrnTalentDevelopmentTargetModel extends ParentModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_talent_development_target';
    }

    public function talentDevelopment(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnTalentDevelopmentModel', 'talent_development_id', 'id');
    }

    public function tdActuals(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnTalentDevelopmentActualModel', 'talent_development_target_id', 'id');
    }
}

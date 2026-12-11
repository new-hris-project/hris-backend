<?php

namespace App\Models;

/** talent_development.trn_talent_development_actual_review: a review or comment on an entry, made in mobile ESS. */
class TrnTalentDevelopmentActualReviewModel extends ParentModel
{

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_talent_development_actual_review';
    }

    public function tdActual(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnTalentDevelopmentActualModel', 'talent_development_actual_id', 'id');
    }

    public function created_nik(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'created_by', 'nik');
    }
}

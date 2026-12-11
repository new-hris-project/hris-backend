<?php

namespace App\Models;

/** talent_development.trn_talent_development_actual_file: a photo of an entry, made in mobile ESS. */
class TrnTalentDevelopmentActualFileModel extends ParentModel
{

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_talent_development_actual_file';
    }

    public function tdActual(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnTalentDevelopmentActualModel', 'talent_development_actual_id', 'id');
    }
}

<?php

namespace App\Models;

class TrnIdpTargetModel extends ParentModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = [
        'pic_job' => 'object',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_idp_target';
    }

    public function idp(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\TrnIdpModel', 'idp_id', 'id');
    }

    public function idpActuals(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnIdpActualModel', 'idp_target_id', 'id');
    }

    public function kompetensi(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\MstKompetensiModel', 'kode_kompetensi', 'kode');
    }

    public function developmentType(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\MstDevelopmentTypeModel', 'kode_development', 'kode');
    }

    public function pic(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'nik_pic', 'nik');
    }

    /**
     * Adds `pic_job` (JSON): the job of this target's PIC as of the date the target was registered.
     */
    public function scopeWithJobAtRegistration($query)
    {
        $query->addSelect('trn_idp_target.*');
        $query->selectRaw('('.TrnIdpModel::job_at_registration_sql('trn_idp_target.nik_pic', 'trn_idp_target.created_at').') AS pic_job');

        return $query;
    }

    /** full-api: the current job from HRIS (see TrnIdpModel::job_at_registration_sql) */
    public function getPicJobAttribute($value)
    {
        return \App\Models\Compat\JobNow::of($this->attributes['nik_pic'] ?? null);
    }
}

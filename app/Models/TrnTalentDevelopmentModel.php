<?php

namespace App\Models;

/** talent_development.trn_talent_development: one program of a leader (mentor) for a staff (mentee); different from an IDP (trn_idp). */
class TrnTalentDevelopmentModel extends ParentModel
{
    protected $keyType = 'string';

    protected $casts = [
        'leader_job' => 'object',
        'staff_job' => 'object',
    ];

    public $incrementing = false;

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_talent_development';
    }

    public function leader(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'nik_leader', 'nik');
    }

    public function staff(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'nik_staff', 'nik');
    }

    public function biodata_create(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'created_by', 'nik');
    }

    public function biodata_cancel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'canceled_by', 'nik');
    }

    public function tdTargets(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnTalentDevelopmentTargetModel', 'talent_development_id', 'id');
    }

    /** Adds `leader_job` and `staff_job` (JSON): the job of the leader/staff as of the date it was registered, as TrnIdpModel. */
    public function scopeWithJobAtRegistration($query)
    {
        $query->addSelect('trn_talent_development.*');
        $query->selectRaw('('.TrnIdpModel::job_at_registration_sql('trn_talent_development.nik_leader', 'trn_talent_development.created_at').') AS leader_job');
        $query->selectRaw('('.TrnIdpModel::job_at_registration_sql('trn_talent_development.nik_staff', 'trn_talent_development.created_at').') AS staff_job');

        return $query;
    }

    /** full-api: the current job from HRIS (see TrnIdpModel::job_at_registration_sql) */
    public function getLeaderJobAttribute($value)
    {
        return \App\Models\Compat\JobNow::of($this->attributes['nik_leader'] ?? null);
    }

    /** full-api: the current job from HRIS (see TrnIdpModel::job_at_registration_sql) */
    public function getStaffJobAttribute($value)
    {
        return \App\Models\Compat\JobNow::of($this->attributes['nik_staff'] ?? null);
    }
}

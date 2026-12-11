<?php

namespace App\Models;

class TrnIdpModel extends ParentModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = [
        'leader_job' => 'object',
        'staff_job' => 'object',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development . 'trn_idp';
    }

    public function biodata_create(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'created_by', 'nik');
    }

    public function leader(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'nik_leader', 'nik');
    }

    public function staff(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo('App\Models\Compat\BiodataModel', 'nik_staff', 'nik');
    }

    public function idpTargets(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany('App\Models\TrnIdpTargetModel', 'idp_id', 'id');
    }

    /**
     * Adds `leader_job` and `staff_job` (JSON): the job of the leader/staff as of the date the IDP was
     * registered (created_at), taken from the 4 riwayat tables. Same logic as the ESS TrnIDPModel, so
     * both apps show the same jabatan.
     */
    public function scopeWithJobAtRegistration($query)
    {
        $query->addSelect('trn_idp.*');
        $query->selectRaw('(' . self::job_at_registration_sql('trn_idp.nik_leader') . ') AS leader_job');
        $query->selectRaw('(' . self::job_at_registration_sql('trn_idp.nik_staff') . ') AS staff_job');

        return $query;
    }

    /**
     * full-api: no SQL to the hr_transaksi histories any more (no code may read the old databases). The column is NULL here
     * and the accessors (leader_job / staff_job / pic_job) fill the current job from HRIS (Compat\JobNow).
     */
    public static function job_at_registration_sql($nikColumn, $dateColumn = 'trn_idp.created_at')
    {
        return 'SELECT NULL';
    }

    public function getLeaderJobAttribute($value)
    {
        return \App\Models\Compat\JobNow::of($this->attributes['nik_leader'] ?? null);
    }

    public function getStaffJobAttribute($value)
    {
        return \App\Models\Compat\JobNow::of($this->attributes['nik_staff'] ?? null);
    }
}

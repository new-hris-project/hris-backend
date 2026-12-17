<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class MedicalTypeModel extends ParentModel
{
    protected $connection = 'ess_master';
    protected $primaryKey = 'kode';
    public $incrementing = false;
    protected $keyType = 'string';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_medical_type';
    }

    /** The diagnosis is asked only for outpatient (RJ) and inpatient (RI) claims (UAT 16-12-2026). Same rule in api-ess. */
    public function needs_diagnosis(): bool
    {
        return in_array(strtoupper(trim((string) $this->kode_format)), ['RJ', 'RI'], true);
    }

    public function expense(): HasMany
    {
        return $this->hasMany(ExpenseModel::class, 'kode_medical_type', 'kode');
    }

    public function plafon(): HasMany
    {
        return $this->hasMany(MedicalPlafonModel::class, 'kode_medical', 'kode');
    }

    public function trn_medical(): HasMany
    {
        return $this->hasMany('App\Models\TrnMedicalModel', 'kode_medical_type', 'kode');
    }

    public function trn_plafon(): HasMany
    {
        return $this->hasMany('App\Models\TrnPlafonMedicalModel', 'kode_medical', 'kode');
    }
}

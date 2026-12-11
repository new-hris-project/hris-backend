<?php

namespace App\Models;

use App\Models\Compat\BiodataModel;
use App\Models\Compat\TrnKeluargaModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrnMedicalModel extends ParentModel
{
    protected $connection = 'ess_transaction';
    public $incrementing = false;
    protected $keyType = 'string';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trans . "trn_medical";
    }

    public function detail(): HasMany
    {
        return $this->hasMany(TrnMedicalDetailModel::class, 'id_trn_medical', 'id');
    }

    public function image(): HasMany
    {
        return $this->hasMany(TrnMedicalImageModel::class, 'id_trn_medical', 'id');
    }

    public function medical_type(): BelongsTo
    {
        return $this->belongsTo(MedicalTypeModel::class, 'kode_medical_type', 'kode');
    }

    public function saldo_usage(): HasMany
    {
        return $this->hasMany(SaldoMedicalUsageModel::class, 'id_trn_medical', 'id');
    }

    public function keluarga(): BelongsTo
    {
        return $this->belongsTo(TrnKeluargaModel::class, 'id_keluarga', 'id');
    }

    public function biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }
}

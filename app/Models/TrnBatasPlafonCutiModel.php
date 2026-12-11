<?php

namespace App\Models;

use App\Models\Compat\PerusahaanModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrnBatasPlafonCutiModel extends ParentModel
{
    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . "trn_batas_plafon_cuti";
    }

    public function perusahaan(): BelongsTo
    {
        return $this->belongsTo(PerusahaanModel::class, 'kode_perusahaan', 'kode');
    }

    public function detail(): HasMany
    {
        return $this->hasMany(TrnBatasPlafonCutiDetailModel::class, 'id_batas_plafon_cuti', 'id')->orderBy('kode_grup_tingkat_jabatan')->orderBy('length_of_service');
    }
}

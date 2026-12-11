<?php

namespace App\Models;

use App\Models\Compat\BiodataModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrnPlafonCutiModel extends ParentModel
{
    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . "trn_plafon_cuti";
    }

    public function biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }

    public function detail(): HasMany
    {
        return $this->hasMany(TrnCutiDetailModel::class, 'id_plafon', 'id');
    }
}

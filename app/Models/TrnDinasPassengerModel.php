<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasPassengerModel.php

namespace App\Models;

use App\Models\Compat\BiodataModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrnDinasPassengerModel extends ParentModel
{
    protected $connection = 'ess_transaction';

    protected $casts = [
        'is_candidate' => 'integer',
        'id_candidate_family' => 'integer',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . 'trn_dinas_passenger';
    }

    public function dinas(): BelongsTo
    {
        return $this->belongsTo(TrnDinasNewModel::class, 'id_dinas', 'id');
    }

    // Employee row only.
    public function biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }

    public function transport_rows(): HasMany
    {
        return $this->hasMany(TrnDinasTransportPassengerModel::class, 'id_passenger', 'id');
    }

    public function hotel_rows(): HasMany
    {
        return $this->hasMany(TrnDinasHotelPassengerModel::class, 'id_passenger', 'id');
    }
}

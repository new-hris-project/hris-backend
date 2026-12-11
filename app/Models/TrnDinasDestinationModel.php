<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasDestinationModel.php

namespace App\Models;

use App\Models\Compat\KotaModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrnDinasDestinationModel extends ParentModel
{
    protected $connection = 'ess_transaction';

    protected $casts = [
        'seq' => 'integer',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . 'trn_dinas_destination';
    }

    public function dinas(): BelongsTo
    {
        return $this->belongsTo(TrnDinasNewModel::class, 'id_dinas', 'id');
    }

    public function origin_kota(): BelongsTo
    {
        return $this->belongsTo(KotaModel::class, 'origin_city', 'kode');
    }

    public function destination_kota(): BelongsTo
    {
        return $this->belongsTo(KotaModel::class, 'destination_city', 'kode');
    }

    public function transports(): HasMany
    {
        return $this->hasMany(TrnDinasTransportModel::class, 'id_destination', 'id');
    }

    public function hotels(): HasMany
    {
        return $this->hasMany(TrnDinasHotelModel::class, 'id_destination', 'id');
    }
}

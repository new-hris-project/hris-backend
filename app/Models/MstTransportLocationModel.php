<?php

// Keep in sync with api-employee-self-service/app/Models/MstTransportLocationModel.php

namespace App\Models;

use App\Models\Compat\KotaModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MstTransportLocationModel extends ParentModel
{
    protected $connection = 'ess_master';
    protected $primaryKey = 'kode';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $casts = [
        'active' => 'integer',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_transport_location';
    }

    public function location_type(): BelongsTo
    {
        return $this->belongsTo(MstTransportLocationTypeModel::class, 'kode_location_type', 'kode');
    }

    public function kota(): BelongsTo
    {
        return $this->belongsTo(KotaModel::class, 'kode_kota', 'kode');
    }

    // The other cities this location serves besides its home city (kode_kota).
    public function cities(): HasMany
    {
        return $this->hasMany(MstTransportLocationCityModel::class, 'kode_location', 'kode');
    }
}

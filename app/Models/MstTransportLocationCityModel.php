<?php

// Keep in sync with api-employee-self-service/app/Models/MstTransportLocationCityModel.php

namespace App\Models;

use App\Models\Compat\KotaModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A city, besides its home city, that a transport location serves (CGK serves every Jakarta city and Tangerang).
 * The key is the pair (kode_location, kode_kota), which Eloquent cannot address as one key: read with where(), and
 * delete with a where() on both columns. created_at is set by the writer, so there are no automatic timestamps.
 */
class MstTransportLocationCityModel extends ParentModel
{
    protected $connection = 'ess_master';
    protected $primaryKey = null;
    public $incrementing = false;
    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_transport_location_city';
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(MstTransportLocationModel::class, 'kode_location', 'kode');
    }

    public function kota(): BelongsTo
    {
        return $this->belongsTo(KotaModel::class, 'kode_kota', 'kode');
    }
}

<?php

namespace App\Models;

use App\Models\Compat\KotaModel;
use App\Models\Compat\TingkatJabatanModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HotelModel extends ParentModel
{
    protected $connection = 'ess_master';
    protected $primaryKey = 'kode';
    public $incrementing = false;
    protected $keyType = 'string';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_hotel';
    }

    public function kota(): BelongsTo
    {
        return $this->belongsTo(KotaModel::class, 'kode_kota', 'kode');
    }

    public function stars(): BelongsTo
    {
        return $this->belongsTo(MstHotelStarsModel::class, 'kode_hotel_stars', 'kode');
    }

    public function room_types(): HasMany
    {
        return $this->hasMany(MstHotelRoomTypeModel::class, 'kode_hotel', 'kode');
    }

    public function from_jabatan(): BelongsTo
    {
        return $this->belongsTo(TingkatJabatanModel::class, 'from_job_level', 'kode');
    }

    public function to_jabatan(): BelongsTo
    {
        return $this->belongsTo(TingkatJabatanModel::class, 'to_job_level', 'kode');
    }
}

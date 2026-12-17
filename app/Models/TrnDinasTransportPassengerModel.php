<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasTransportPassengerModel.php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrnDinasTransportPassengerModel extends ParentModel
{
    protected $connection = 'ess_transaction';

    protected $casts = [
        'harga' => 'integer',
        'harga_tambahan' => 'integer',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . 'trn_dinas_transport_passenger';
    }

    public function transport(): BelongsTo
    {
        return $this->belongsTo(TrnDinasTransportModel::class, 'id_transport', 'id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MstDinasMediaModel::class, 'kode_dinas_media', 'kode');
    }

    public function metode_pembayaran(): BelongsTo
    {
        return $this->belongsTo(MstDinasMetodePembayaranModel::class, 'kode_dinas_metode_pembayaran', 'kode');
    }

    public function kelas_maskapai(): BelongsTo
    {
        return $this->belongsTo(MstDinasKelasMaskapaiModel::class, 'kode_dinas_kelas_maskapai', 'kode');
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(TrnDinasPassengerModel::class, 'id_passenger', 'id');
    }
}

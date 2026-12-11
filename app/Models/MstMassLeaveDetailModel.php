<?php

// Keep in sync with api-employee-self-service/app/Models/MstMassLeaveDetailModel.php

namespace App\Models;

use App\Models\Compat\LokasiModel;
use App\Models\Compat\PerusahaanModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table mst_mass_leave_detail in ess_master: one perusahaan + lokasi in a mass leave.
 * potong_cuti = 1 is a record only (employees apply annual leave themselves); potong_cuti = 0 makes the dates a holiday for every
 * employee of that perusahaan + lokasi except the ones in mst_mass_leave_exception.
 */
class MstMassLeaveDetailModel extends ParentModel
{
    public $timestamps = false;

    protected $casts = [
        'potong_cuti' => 'integer',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = $this->ess_mst . 'mst_mass_leave_detail';
    }

    public function mass_leave(): BelongsTo
    {
        return $this->belongsTo(MstMassLeaveModel::class, 'id_mass_leave', 'id');
    }

    public function exception(): HasMany
    {
        return $this->hasMany(MstMassLeaveExceptionModel::class, 'id_mass_leave_detail', 'id');
    }

    public function perusahaan(): BelongsTo
    {
        return $this->belongsTo(PerusahaanModel::class, 'kode_perusahaan', 'kode');
    }

    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(LokasiModel::class, 'kode_lokasi', 'kode');
    }
}

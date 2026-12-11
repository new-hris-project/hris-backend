<?php

namespace App\Models;

use App\Models\Compat\LokasiModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table mst_shift_assignment in ess_master: the location that uses a shift. One location has at most one shift (unique kode_lokasi). */
class ShiftAssignmentModel extends ParentModel
{
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = $this->ess_mst . 'mst_shift_assignment';
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ShiftModel::class, 'kode_shift', 'kode');
    }

    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(LokasiModel::class, 'kode_lokasi', 'kode');
    }
}

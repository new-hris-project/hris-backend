<?php

// Keep in sync with api-employee-self-service/app/Models/MstMassLeaveTanggalModel.php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table mst_mass_leave_tanggal in ess_master: one date of a mass leave. */
class MstMassLeaveTanggalModel extends ParentModel
{
    public $timestamps = false;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = $this->ess_mst . 'mst_mass_leave_tanggal';
    }

    public function mass_leave(): BelongsTo
    {
        return $this->belongsTo(MstMassLeaveModel::class, 'id_mass_leave', 'id');
    }
}

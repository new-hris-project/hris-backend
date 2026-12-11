<?php

// Keep in sync with api-employee-self-service/app/Models/MstMassLeaveExceptionModel.php

namespace App\Models;

use App\Models\Compat\BiodataModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Table mst_mass_leave_exception in ess_master: an employee who still works on the dates of a potong_cuti = 0 mass leave row. */
class MstMassLeaveExceptionModel extends ParentModel
{
    public $timestamps = false;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = $this->ess_mst . 'mst_mass_leave_exception';
    }

    public function detail(): BelongsTo
    {
        return $this->belongsTo(MstMassLeaveDetailModel::class, 'id_mass_leave_detail', 'id');
    }

    public function biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }
}

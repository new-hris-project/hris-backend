<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasNewApprovalModel.php

namespace App\Models;

use App\Models\Compat\BiodataModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One row per approval decision (step superior / om) per revision.
class TrnDinasNewApprovalModel extends ParentModel
{
    const UPDATED_AT = null;

    protected $connection = 'ess_transaction';

    protected $casts = [
        'revision' => 'integer',
        'is_auto' => 'integer',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . 'trn_dinas_new_approval';
    }

    public function dinas(): BelongsTo
    {
        return $this->belongsTo(TrnDinasNewModel::class, 'id_dinas', 'id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'created_by', 'nik');
    }
}

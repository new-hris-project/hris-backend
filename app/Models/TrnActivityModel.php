<?php

namespace App\Models;

use App\Models\Compat\BiodataModel;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrnActivityModel extends ParentModel
{
    protected $connection = 'ess_transaction';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn . 'trn_activity';
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(ActivityModel::class, 'kode_activity', 'kode');
    }

    public function biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }
}

<?php

namespace App\Models;

use App\Models\Compat\LokasiModel;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShiftModel extends ParentModel
{
    protected $primaryKey = 'kode';
    public $incrementing = false;
    protected $keyType = 'string';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . "mst_shift";
    }

    public function shift_detail(): HasMany
    {
        return $this->hasMany(ShiftDetailModel::class, 'kode_shift', 'kode');
    }

    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(LokasiModel::class, 'kode_lokasi', 'kode');
    }

    /** The locations that use this shift (mst_shift_assignment; api-hris 3abf04d2, Shift Setting 11-12-2026). */
    public function shift_assignment(): HasMany
    {
        return $this->hasMany(ShiftAssignmentModel::class, 'kode_shift', 'kode');
    }
}

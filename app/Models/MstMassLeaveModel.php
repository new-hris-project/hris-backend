<?php

// Keep in sync with api-employee-self-service/app/Models/MstMassLeaveModel.php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table mst_mass_leave in ess_master: one mass leave (cuti bersama), with its dates (mst_mass_leave_tanggal) and the
 * perusahaan + lokasi that take part (mst_mass_leave_detail). See docs/sql/2026-11-25-mst-mass-leave.sql in api-hris.
 */
class MstMassLeaveModel extends ParentModel
{
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = $this->ess_mst . 'mst_mass_leave';
    }

    public function tanggal(): HasMany
    {
        return $this->hasMany(MstMassLeaveTanggalModel::class, 'id_mass_leave', 'id')->orderBy('tanggal');
    }

    public function detail(): HasMany
    {
        return $this->hasMany(MstMassLeaveDetailModel::class, 'id_mass_leave', 'id');
    }
}

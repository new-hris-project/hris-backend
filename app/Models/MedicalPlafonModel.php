<?php

namespace App\Models;

use App\Models\Compat\GroupTingkatJabatanModel;

class MedicalPlafonModel extends ParentModel
{
    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_medical_plafon';
    }

    public function medical_type()
    {
        return $this->belongsTo(MedicalTypeModel::class, 'kode_medical', 'kode');
    }

    public function group_tingkat_jabatan()
    {
        return $this->belongsTo(GroupTingkatJabatanModel::class, 'level', 'kode');
    }
}

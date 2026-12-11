<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_grup_bisnis (master /group_bisnis of hris_api.master_records), read-only. */
class GrupBisnisModel extends MasterView
{
    protected $table = 'mst_grup_bisnis';

    public const COLLECTION = '/group_bisnis';

    public const FIELDS = [
        'kode_unit_bisnis' => 'kode_unit_bisnis',
    ];

    public function unit_bisnis()
    {
        return $this->belongsTo(UnitBisnisModel::class, 'kode_unit_bisnis', 'kode');
    }

    public function grup_bisnis()
    {
        return $this->unit_bisnis();
    }
}

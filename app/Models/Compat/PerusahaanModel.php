<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_perusahaan (master /perusahaan of hris_api.master_records), read-only. */
class PerusahaanModel extends MasterView
{
    protected $table = 'mst_perusahaan';

    public const COLLECTION = '/perusahaan';

    public const FIELDS = [
        'kode_grup_bisnis' => 'kode_grup_bisnis',
        'inisial' => 'inisial',
    ];

    public function grup_bisnis()
    {
        return $this->belongsTo(GrupBisnisModel::class, 'kode_grup_bisnis', 'kode');
    }

    public function detail_perusahaan()
    {
        return $this->hasMany(TrnDetailPerusahaanModel::class, 'kode_perusahaan', 'kode');
    }
}

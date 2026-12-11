<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_kota (master /kota of hris_api.master_records), read-only. */
class KotaModel extends MasterView
{
    protected $table = 'mst_kota';

    public const COLLECTION = '/kota';

    public const FIELDS = [
        'kode_provinsi' => 'kode_provinsi',
    ];

    public const FLAGS = [
        'is_kota_besar' => 'is_kota_besar',
        'tampil_regional' => 'tampil_regional',
    ];

    public function provinsi()
    {
        return $this->belongsTo(ProvinsiModel::class, 'kode_provinsi', 'kode');
    }
}

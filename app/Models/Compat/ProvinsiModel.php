<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_provinsi (master /provinsi of hris_api.master_records), read-only. */
class ProvinsiModel extends MasterView
{
    protected $table = 'mst_provinsi';

    public const COLLECTION = '/provinsi';

    public const FIELDS = [
        'kode_negara' => 'kode_negara',
    ];

    public function negara()
    {
        return $this->belongsTo(NegaraModel::class, 'kode_negara', 'kode');
    }
}

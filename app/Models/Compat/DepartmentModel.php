<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_department (master /department of hris_api.master_records), read-only. */
class DepartmentModel extends MasterView
{
    protected $table = 'mst_department';

    public const COLLECTION = '/department';

    public const FIELDS = [
        'kode_tipe_organisasi' => 'kode_tipe_organisasi',
    ];

    public function tipe_organisasi()
    {
        return $this->belongsTo(TipeOrganisasiModel::class, 'kode_tipe_organisasi', 'kode');
    }
}

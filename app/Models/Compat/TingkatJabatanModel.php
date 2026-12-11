<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_tingkat_jabatan (master /tingkat_jabatan of hris_api.master_records), read-only. */
class TingkatJabatanModel extends MasterView
{
    protected $table = 'mst_tingkat_jabatan';

    public const COLLECTION = '/tingkat_jabatan';

    public const FIELDS = [
        'kode_grup_tingkat_jabatan' => 'kode_jl_group',
    ];
}

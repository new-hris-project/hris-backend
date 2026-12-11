<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_tipe_karyawan (master /tipe_karyawan of hris_api.master_records), read-only. */
class TipeKaryawanModel extends MasterView
{
    protected $table = 'mst_tipe_karyawan';

    public const COLLECTION = '/tipe_karyawan';

    public const FIELDS = [
        'bulan' => 'bulan',
    ];

    public const FLAGS = [
        'is_ptk' => 'allow_ptk',
        'check_so' => 'check_so',
    ];
}

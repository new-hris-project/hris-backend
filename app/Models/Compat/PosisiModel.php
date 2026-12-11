<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_posisi (master /posisi of hris_api.master_records), read-only. */
class PosisiModel extends MasterView
{
    protected $table = 'mst_posisi';

    public const COLLECTION = '/posisi';

    public const FIELDS = [
        'kode_tingkat_jabatan_awal' => 'level_start',
        'kode_tingkat_jabatan_akhir' => 'level_end',
        'kode_department' => 'kode_department',
    ];
}

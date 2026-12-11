<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_grup_tingkat_jabatan (master /jl_group of hris_api.master_records), read-only. */
class GroupTingkatJabatanModel extends MasterView
{
    protected $table = 'mst_grup_tingkat_jabatan';

    public const COLLECTION = '/jl_group';
}

<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_tipe_organisasi (master /tipe_organisasi of hris_api.master_records), read-only. */
class TipeOrganisasiModel extends MasterView
{
    protected $table = 'mst_tipe_organisasi';

    public const COLLECTION = '/tipe_organisasi';
}

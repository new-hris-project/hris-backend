<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_tipe_lokasi (master /tipe_lokasi of hris_api.master_records), read-only. */
class TipeLokasiModel extends MasterView
{
    protected $table = 'mst_tipe_lokasi';

    public const COLLECTION = '/tipe_lokasi';
}

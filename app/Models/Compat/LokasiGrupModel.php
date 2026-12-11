<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_lokasi_grup (master /lokasi_group of hris_api.master_records), read-only. */
class LokasiGrupModel extends MasterView
{
    protected $table = 'mst_lokasi_grup';

    public const COLLECTION = '/lokasi_group';

    public const FIELDS = [
        'keterangan' => 'keterangan',
    ];
}

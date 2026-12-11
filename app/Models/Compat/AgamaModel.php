<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_agama (master /agama of hris_api.master_records), read-only. */
class AgamaModel extends MasterView
{
    protected $table = 'mst_agama';

    public const COLLECTION = '/agama';
}

<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_negara (master /negara of hris_api.master_records), read-only. */
class NegaraModel extends MasterView
{
    protected $table = 'mst_negara';

    public const COLLECTION = '/negara';
}

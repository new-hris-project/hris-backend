<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_status_pernikahan (master /status_pernikahan of hris_api.master_records), read-only. */
class StatusPernikahanModel extends MasterView
{
    protected $table = 'mst_status_pernikahan';

    public const COLLECTION = '/status_pernikahan';
}

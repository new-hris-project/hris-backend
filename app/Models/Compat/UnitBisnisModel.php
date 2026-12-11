<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_unit_bisnis (master /unit_bisnis of hris_api.master_records), read-only. */
class UnitBisnisModel extends MasterView
{
    protected $table = 'mst_unit_bisnis';

    public const COLLECTION = '/unit_bisnis';
}

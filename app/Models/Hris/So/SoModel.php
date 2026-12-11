<?php

namespace App\Models\Hris\So;

use Illuminate\Database\Eloquent\Model;

/**
 * The models of the organization structure (SO) in the HRIS database (full-api, the user 11-12-2026: the same concept as the old
 * SOController, on the new database only, with no connection to the old databases).
 */
abstract class SoModel extends Model
{
    protected $connection = 'hris';

    protected $guarded = [];
}

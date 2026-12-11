<?php

namespace App\Models;

/** talent_development.trn_pdr: one People Development Review of a staff for a year by a leader (strengths, weaknesses, recommendation, predicate). */
class TrnPdrModel extends ParentModel
{
    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_pdr';
    }
}

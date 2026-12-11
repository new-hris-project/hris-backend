<?php

namespace App\Models;

/** talent_development.trn_pdr_detail: the score and note of one PDR competency. */
class TrnPdrDetailModel extends ParentModel
{
    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'trn_pdr_detail';
    }
}

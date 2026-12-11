<?php

namespace App\Models;

/** talent_development.mst_kompetensi_pdr: the competencies scored in a PDR. */
class MstKompetensiPdrModel extends ParentModel
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->talent_development.'mst_kompetensi_pdr';
    }
}

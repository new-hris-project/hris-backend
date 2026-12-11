<?php

namespace App\Models;

use App\Models\Compat\AgamaModel;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ActivityModel extends ParentModel
{
    protected $casts = [
        'id' => 'string',
    ];

    protected $primaryKey = 'kode';
    public $incrementing = false;
    protected $keyType = 'string';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_activity';
    }

    public function agama()
    {
        return $this->belongsTo(AgamaModel::class, 'kode_agama', 'kode');
    }
}

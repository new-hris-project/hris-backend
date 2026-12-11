<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_department, from master /trn_department (id = "department|location"). */
class TrnDepartmentModel extends HrisView
{
    protected $table = 'trn_department';

    protected $keyType = 'string';

    protected static function source(): QueryBuilder
    {
        $db = static::db();

        return $db->table('master_records')->where('collection', '/trn_department')->where('status', '!=', 'Deleted')->select([
            'record_key AS id', $db->raw(static::json('data', 'kode_department').' AS kode_department'),
            $db->raw(static::json('data', 'kode_lokasi').' AS kode_lokasi'), 'created_at', 'updated_at',
        ]);
    }

    public function department()
    {
        return $this->belongsTo(DepartmentModel::class, 'kode_department', 'kode');
    }

    public function lokasi()
    {
        return $this->belongsTo(LokasiModel::class, 'kode_lokasi', 'kode');
    }
}

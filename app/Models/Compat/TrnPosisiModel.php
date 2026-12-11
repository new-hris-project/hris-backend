<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_posisi, from master /trn_posisi (id = "department|location|position"). */
class TrnPosisiModel extends HrisView
{
    protected $table = 'trn_posisi';

    protected $keyType = 'string';

    protected static function source(): QueryBuilder
    {
        $db = static::db();

        return $db->table('master_records')->where('collection', '/trn_posisi')->where('status', '!=', 'Deleted')->select([
            'record_key AS id', $db->raw(static::json('data', 'kode_posisi').' AS kode_posisi'),
            $db->raw('CONCAT('.static::json('data', 'kode_department').", '|', ".static::json('data', 'kode_lokasi').') AS id_trn_department'),
            $db->raw(static::json('data', 'kode_department').' AS kode_department'), $db->raw(static::json('data', 'kode_lokasi').' AS kode_lokasi'),
            $db->raw("(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) AS aktif"), 'created_at', 'updated_at',
        ]);
    }

    public function posisi()
    {
        return $this->belongsTo(PosisiModel::class, 'kode_posisi', 'kode');
    }

    public function trn_department()
    {
        return $this->belongsTo(TrnDepartmentModel::class, 'id_trn_department', 'id');
    }
}

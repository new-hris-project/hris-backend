<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/** full-api stand-in for the old hr_transaksi.trn_detail_perusahaan, from master /detail_perusahaan (id = "company|location"). */
class TrnDetailPerusahaanModel extends HrisView
{
    protected $table = 'trn_detail_perusahaan';

    protected $keyType = 'string';

    protected static function source(): QueryBuilder
    {
        $db = static::db();

        return $db->table('master_records')->where('collection', '/detail_perusahaan')->where('status', '!=', 'Deleted')->select([
            'record_key AS id', $db->raw(static::json('data', 'kode_perusahaan').' AS kode_perusahaan'),
            $db->raw(static::json('data', 'kode_lokasi').' AS kode_lokasi'), 'created_at', 'updated_at',
        ]);
    }

    public function perusahaan()
    {
        return $this->belongsTo(PerusahaanModel::class, 'kode_perusahaan', 'kode');
    }

    public function lokasi()
    {
        return $this->belongsTo(LokasiModel::class, 'kode_lokasi', 'kode');
    }
}

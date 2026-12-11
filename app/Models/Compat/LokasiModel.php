<?php

namespace App\Models\Compat;

/** full-api stand-in for the old mst_lokasi (master /lokasi of hris_api.master_records), read-only. */
class LokasiModel extends MasterView
{
    protected $table = 'mst_lokasi';

    public const COLLECTION = '/lokasi';

    public const FIELDS = [
        'kode_lokasi_grup' => 'kode_lokasi_grup',
        'kode_tipe_lokasi' => 'kode_tipe_lokasi',
        'kode_kota' => 'kode_kota',
    ];

    public function lokasi_grup()
    {
        return $this->belongsTo(LokasiGrupModel::class, 'kode_lokasi_grup', 'kode');
    }

    public function tipe_lokasi()
    {
        return $this->belongsTo(TipeLokasiModel::class, 'kode_tipe_lokasi', 'kode');
    }

    public function kota()
    {
        return $this->belongsTo(KotaModel::class, 'kode_kota', 'kode');
    }
}

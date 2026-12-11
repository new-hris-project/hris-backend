<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * full-api stand-in for the old hr_transaksi.trn_keluarga, from hris_api.employee_details section "family" (read-only).
 * id = employee_details.id (the old trn_keluarga.id is not kept by HRIS; locally no medical claim points at one).
 */
class TrnKeluargaModel extends HrisView
{
    protected $table = 'trn_keluarga';

    protected $keyType = 'int';

    protected $casts = ['tanggal_lahir' => 'date', 'tanggal_nikah' => 'date'];

    protected static function source(): QueryBuilder
    {
        $db = static::db();
        $j = fn (string $k) => static::json('d.data', $k);

        return $db->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.section', 'family')->where('d.is_active', 1)->select([
                'd.id', 'e.employee_no AS nik', $db->raw('COALESCE('.$j('rel').', d.type_code) AS relasi'),
                $db->raw('COALESCE(d.name, '.$j('nama').') AS nama_keluarga'), $db->raw($j('tgl').' AS tanggal_lahir'),
                $db->raw($j('tgl_nikah').' AS tanggal_nikah'), $db->raw($j('kode_status_pernikahan').' AS kode_status_pernikahan'),
                $db->raw("(CASE WHEN COALESCE(".$j('hidup').", 'Yes') = 'Yes' THEN 1 ELSE 0 END) AS hidup"),
                $db->raw("(CASE ".$j('jk')." WHEN 'Male' THEN 'L' WHEN 'Female' THEN 'P' ELSE ".$j('jk').' END) AS jenis_kelamin'),
                $db->raw($j('nik_karyawan').' AS nik_karyawan'),
                $db->raw("(CASE WHEN COALESCE(".$j('kerja').", '') IN ('Yes','1') THEN 1 ELSE 0 END) AS is_working"),
                $db->raw("(CASE WHEN COALESCE(".$j('siswa').", '') IN ('Yes','1') THEN 1 ELSE 0 END) AS is_student"),
                $db->raw($j('student_until').' AS student_until'), 'd.created_at', 'd.updated_at',
            ]);
    }

    public function biodata()
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }

    public function status_pernikahan()
    {
        return $this->belongsTo(StatusPernikahanModel::class, 'kode_status_pernikahan', 'kode');
    }

    public function karyawan()
    {
        return $this->belongsTo(BiodataModel::class, 'nik_karyawan', 'nik');
    }
}

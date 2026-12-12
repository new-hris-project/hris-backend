<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * full-api stand-in for the old hr_transaksi.trn_keluarga, from hris_api.employee_details section "family" (read-only).
 * id = employee no x 100 + sequence, the same id as the api-ess copy (HrisCacheSync::rid); the old trn_keluarga.id is not kept by HRIS.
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

        // The family form of HRIS stores the name of master /family_relation (Spouse, Child, ...) and of /status_pernikahan (Nikah);
        // the old trn_keluarga had Istri / Suami / Anak / Ayah / Ibu and a code. Read like the removed LegacyDetailsSync did
        // (12-12-2026): a spouse is Istri / Suami by the member's gender, else the other gender of the employee.
        $rel = 'COALESCE('.$j('rel').', d.type_code)';
        $sys = "LOWER(COALESCE((SELECT ".static::json('r.data', 'sys_rel')." FROM master_records r WHERE r.collection = '/family_relation'"
            ." AND (r.record_key = $rel OR ".static::json('r.data', 'nama')." = $rel) LIMIT 1), $rel))";
        $jk = "COALESCE(CASE ".$j('jk')." WHEN 'Male' THEN 'L' WHEN 'L' THEN 'L' WHEN 'Female' THEN 'P' WHEN 'P' THEN 'P' END,"
            ." CASE e.gender WHEN 'Male' THEN 'P' WHEN 'Female' THEN 'L' END)";
        $relasi = "(CASE WHEN $sys IN ('child','anak') THEN 'Anak' WHEN $sys IN ('father','ayah') THEN 'Ayah' WHEN $sys IN ('mother','ibu') THEN 'Ibu'"
            ." WHEN $sys IN ('istri','wife') THEN 'Istri' WHEN $sys IN ('suami','husband') THEN 'Suami'"
            ." WHEN $sys = 'spouse' THEN (CASE $jk WHEN 'P' THEN 'Istri' WHEN 'L' THEN 'Suami' ELSE 'Suami/Istri' END) ELSE $rel END)";
        $kawin = 'COALESCE('.$j('kawin').', '.$j('kode_status_pernikahan').')';
        $status = "COALESCE((SELECT s.record_key FROM master_records s WHERE s.collection = '/status_pernikahan'"
            ." AND (s.record_key = $kawin OR ".static::json('s.data', 'nama')." = $kawin) LIMIT 1),"
            ." CASE $kawin WHEN 'Single' THEN 'MS001' WHEN 'Married' THEN 'MS004' WHEN 'Widowed' THEN 'MS002' END)";

        return $db->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.section', 'family')->where('d.is_active', 1)->select([
                // id = the id the api-ess copy gives the same row (HrisCacheSync::rid: employee no x 100 + sequence), so a claim or
                // balance saved from HRIS and one saved from the mobile app point at the same family member (12-12-2026)
                $db->raw("(CASE WHEN e.employee_no REGEXP '^[0-9]{1,15}$' THEN CAST(e.employee_no AS UNSIGNED) ELSE CRC32(e.employee_no) END * 100 + d.sequence) AS id"),
                'e.employee_no AS nik', $db->raw("$relasi AS relasi"),
                $db->raw('COALESCE(d.name, '.$j('nama').') AS nama_keluarga'), $db->raw($j('tgl').' AS tanggal_lahir'),
                $db->raw($j('tgl_nikah').' AS tanggal_nikah'), $db->raw("$status AS kode_status_pernikahan"),
                $db->raw("(CASE WHEN COALESCE(".$j('hidup').", 'Yes') = 'Yes' THEN 1 ELSE 0 END) AS hidup"),
                $db->raw("(CASE ".$j('jk')." WHEN 'Male' THEN 'L' WHEN 'Female' THEN 'P' ELSE ".$j('jk').' END) AS jenis_kelamin'),
                $db->raw($j('nik_karyawan').' AS nik_karyawan'),
                $db->raw("(CASE WHEN COALESCE(".$j('kerja').", '') IN ('Yes','1','WRK') THEN 1 ELSE 0 END) AS is_working"),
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

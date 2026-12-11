<?php

namespace App\Models\Compat;

/**
 * full-api: the job of an employee for the IDP / Talent Development lists (leader_job, staff_job, pic_job). The old SQL read
 * the job at the registration date from hr_transaksi histories; HRIS keeps only the current job, so this is the current one
 * (same keys as before). Cached per NIK for the request.
 */
class JobNow
{
    /** @var array<string, object|null> */
    private static array $cache = [];

    public static function of(?string $nik): ?object
    {
        $nik = trim((string) $nik);
        if ($nik === '') {
            return null;
        }
        if (! array_key_exists($nik, self::$cache)) {
            $b = BiodataModel::with(['riwayat_posisi.trn_posisi.posisi', 'riwayat_posisi.trn_posisi.trn_department.lokasi',
                'riwayat_tingkat_jabatan', 'riwayat_tipe_karyawan', 'riwayat_detail_perusahaan'])->where('nik', $nik)->first();
            $tp = $b?->riwayat_posisi?->trn_posisi;
            self::$cache[$nik] = $b ? (object) [
                'nik' => $nik, 'nama' => $b->nama, 'nama_jabatan' => $tp?->posisi?->nama,
                'kode_lokasi' => $tp?->kode_lokasi ?? $b->kode_lokasi, 'nama_lokasi' => $tp?->trn_department?->lokasi?->nama,
                'id_riwayat_posisi' => $b->riwayat_posisi?->id, 'id_riwayat_tingkat_jabatan' => $b->riwayat_tingkat_jabatan?->id,
                'kode_tingkat_jabatan' => $b->riwayat_tingkat_jabatan?->kode_tingkat_jabatan,
                'id_riwayat_tipe_karyawan' => $b->riwayat_tipe_karyawan?->id, 'kode_tipe_karyawan' => $b->riwayat_tipe_karyawan?->kode_tipe_karyawan,
                'id_riwayat_detail_perusahaan' => $b->riwayat_detail_perusahaan?->id,
                'id_detail_perusahaan' => $b->riwayat_detail_perusahaan?->id_detail_perusahaan,
            ] : (object) ['nik' => $nik, 'nama' => null, 'nama_jabatan' => null];
        }

        return self::$cache[$nik];
    }
}

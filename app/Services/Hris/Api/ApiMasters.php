<?php

namespace App\Services\Hris\Api;

use App\Services\Hris\JobLevelRange;
use Illuminate\Support\Facades\DB;

/** The masters of HRIS in the shape of API v1 (docs/KONTRAK-API-FULL-API.md part 3): code, name, active, updated_at, attributes. */
class ApiMasters
{
    /** API name → HRIS collection (master_records) */
    public const NAMES = [
        'companies' => '/perusahaan', 'company-locations' => '/detail_perusahaan',
        'business-groups' => '/group_bisnis', 'business-units' => '/unit_bisnis',
        'locations' => '/lokasi', 'location-groups' => '/lokasi_group', 'location-types' => '/tipe_lokasi',
        'departments' => '/department', 'department-locations' => '/trn_department', 'organization-types' => '/tipe_organisasi',
        'job-titles' => '/posisi', 'positions' => '/trn_posisi',
        'job-levels' => '/tingkat_jabatan', 'job-level-groups' => '/jl_group',
        'employee-types' => '/tipe_karyawan',
        'religions' => '/agama', 'marital-statuses' => '/status_pernikahan', 'ethnics' => '/etnis', 'countries' => '/negara',
        'provinces' => '/provinsi', 'cities' => '/kota',
        'banks' => '/bank', 'schools' => '/institusi_pendidikan', 'majors' => '/jurusan_pendidikan',
        'salary-items' => '/komponen_gaji', 'holidays' => '/trn_hari_libur', 'ptk-rules' => '/ptk_rule',
        'family-relations' => '/family_relation', 'id-card-types' => '/id_card_type', 'education-levels' => '/jenjang_pendidikan',
    ];

    /** fields of a record that are never sent (amounts) */
    private const HIDDEN = ['nominal', 'amount', 'upah', 'gaji', 'nilai'];

    public static function collection(string $name): ?string
    {
        return self::NAMES[strtolower($name)] ?? null;
    }

    public function catalog(?array $only): array
    {
        $times = DB::connection('hris')->table('master_records')->whereIn('collection', array_values(self::NAMES))
            ->groupBy('collection')->selectRaw('collection, MAX(updated_at) AS t')->pluck('t', 'collection');
        $out = [];
        foreach (self::NAMES as $name => $c) {
            if ($only === null || in_array($name, $only, true)) {
                $out[] = ['name' => $name, 'updated_at' => ApiEmployees::time($times[$c] ?? null)];
            }
        }

        return $out;
    }

    public function query(string $collection)
    {
        return DB::connection('hris')->table('master_records')->where('collection', $collection)
            ->select(['id', 'collection', 'record_key', 'name', 'parent_key', 'status', 'effective_from', 'effective_to', 'data', 'updated_at']);
    }

    private ?JobLevelRange $range = null;

    private function range(): JobLevelRange
    {
        return $this->range ??= new JobLevelRange;
    }

    public function present(object $r): array
    {
        $data = json_decode((string) $r->data, true) ?: [];
        foreach (['kode', 'nama'] as $k) {
            unset($data[$k]);
        }
        foreach (array_keys($data) as $k) {
            foreach (self::HIDDEN as $h) {
                if (str_contains(strtolower((string) $k), $h)) {
                    unset($data[$k]);
                }
            }
        }

        // the PTK order of a group and the groups of a job title come from the job levels (JobLevelRange), not from a typed rank
        if (($r->collection ?? null) === '/jl_group') {
            $data['ptk_order'] = $this->range()->groupOrder()[(string) $r->record_key] ?? null;
            unset($data['urutan_ptk']);
        }
        if (($r->collection ?? null) === '/posisi') {
            $data['level_groups'] = $this->range()->titleGroups($data['level_start'] ?? null, $data['level_end'] ?? null);
        }

        return ['code' => (string) $r->record_key, 'name' => $r->name, 'parent_code' => $r->parent_key, 'active' => $r->status === 'Active',
            'effective_from' => ApiEmployees::date($r->effective_from), 'effective_to' => ApiEmployees::date($r->effective_to),
            'attributes' => (object) $data, 'updated_at' => ApiEmployees::time($r->updated_at)];
    }
}

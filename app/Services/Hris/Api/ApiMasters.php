<?php

namespace App\Services\Hris\Api;

use App\Services\Hris\JobLevelRange;
use App\Services\Hris\JobProfile;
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
        // Evan team (12-12-2026): districts for the candidate address, letterheads (kop surat + logo) for the recruitment letters
        'districts' => '/kecamatan', 'letterheads' => '/kop_surat',
        'banks' => '/bank', 'schools' => '/institusi_pendidikan', 'majors' => '/jurusan_pendidikan',
        'salary-items' => '/komponen_gaji', 'holidays' => '/trn_hari_libur', 'ptk-rules' => '/ptk_rule',
        // Evan team (17-12-2026): who verifies a PTK of a location, after the superiors and before OD (Recruitment > PTK Verification)
        'ptk-verifiers' => '/ptk_verification',
        'family-relations' => '/family_relation', 'id-card-types' => '/id_card_type', 'education-levels' => '/jenjang_pendidikan',
    ];

    /**
     * Payroll masters (rates, ceilings, tax tables) for the C&B proposal of the recruitment portal (Evan team, 12-12-2026). Read only
     * with the scope masters.payroll (masters.read alone does not open them), and only these keep their amounts. A sealed value
     * (salary key, "s1:...") is never sent.
     */
    public const PAYROLL = [
        'bpjs-employment' => '/bpjs_tk', 'bpjs-health' => '/bpjs_kesehatan',
        'bpjs-employment-npp' => '/npp_bpjs_tk', 'bpjs-health-npp' => '/npp_bpjs_kes',
        'salary-templates' => '/template_gaji', 'salary-criteria' => '/kriteria_gaji', 'salary-item-groups' => '/group_komponen_gaji',
        'tax-templates' => '/pph_template', 'tax-ter-rates' => '/pph_ter', 'ptkp' => '/ptkp',
        'job-allowance-rates' => '/biaya_jabatan', 'minimum-wages' => '/umr', 'tax-offices' => '/kpp', 'tax-rates' => '/pph_pajak',
        // the C&B proposal settings (Recruitment > C&B Proposal Settings), copied once from the old payroll database
        'cnb-salary-items' => '/cnb_setting/item', 'cnb-company-templates' => '/cnb_setting/company_template',
        'cnb-bpjs-formulas' => '/cnb_setting/bpjs_formula', 'cnb-bpjs-employment-map' => '/cnb_setting/bpjs_tk_map',
        'cnb-bpjs-health-map' => '/cnb_setting/bpjs_kes_map',
        // KPP, NPP and PPh 21 template: the HRIS member rules through POST payroll/memberships (the user, 12-12-2026)
    ];

    /** fields of a record that are never sent (amounts) */
    private const HIDDEN = ['nominal', 'amount', 'upah', 'gaji', 'nilai'];

    public static function collection(string $name): ?string
    {
        return self::NAMES[strtolower($name)] ?? self::PAYROLL[strtolower($name)] ?? null;
    }

    public static function isPayroll(string $name): bool
    {
        return isset(self::PAYROLL[strtolower($name)]);
    }

    public function catalog(?array $only, bool $payroll = false): array
    {
        $names = $payroll ? self::NAMES + self::PAYROLL : self::NAMES;
        $times = DB::connection('hris')->table('master_records')->whereIn('collection', array_values($names))
            ->groupBy('collection')->selectRaw('collection, MAX(updated_at) AS t')->pluck('t', 'collection');
        $out = [];
        foreach ($names as $name => $c) {
            if ($only === null || in_array($name, $only, true) || isset(self::PAYROLL[$name])) {
                $out[] = ['name' => $name, 'updated_at' => ApiEmployees::time($times[$c] ?? null)];
            }
        }

        return $out;
    }

    public function query(string $collection)
    {
        return $this->queryMany([$collection]);
    }

    /** @param  string[]  $collections */
    public function queryMany(array $collections)
    {
        // a deleted record (its key and name carry "deleted") is gone for the other applications, as in HRIS itself (17-12-2026)
        return DB::connection('hris')->table('master_records')->whereIn('collection', $collections)->where('status', '!=', 'Deleted')
            ->select(['id', 'collection', 'record_key', 'name', 'parent_key', 'status', 'effective_from', 'effective_to', 'data', 'updated_at']);
    }

    private ?JobLevelRange $range = null;

    private ?JobProfile $jobProfile = null;

    private function range(): JobLevelRange
    {
        return $this->range ??= new JobLevelRange;
    }

    /** @param  bool  $amounts  a payroll master (PAYROLL): the amounts are sent, sealed values are not */
    public function present(object $r, bool $amounts = false): array
    {
        $data = json_decode((string) $r->data, true) ?: [];
        foreach (['kode', 'nama'] as $k) {
            unset($data[$k]);
        }
        foreach (array_keys($data) as $k) {
            foreach ($amounts ? [] : self::HIDDEN as $h) {
                if (str_contains(strtolower((string) $k), $h)) {
                    unset($data[$k]);
                }
            }
        }
        if ($amounts) {
            $data = self::unsealed($data);
        }

        // the PTK order of a group and the groups of a job title come from the job levels (JobLevelRange), not from a typed rank
        if (($r->collection ?? null) === '/jl_group') {
            $data['ptk_order'] = $this->range()->groupOrder()[(string) $r->record_key] ?? null;
            unset($data['urutan_ptk']);
        }
        if (($r->collection ?? null) === '/posisi') {
            $data['level_groups'] = $this->range()->titleGroups($data['level_start'] ?? null, $data['level_end'] ?? null);
            // the job profile is the list of Job Profile Criteria (15-12-2026); the old fields keep the values of the starting criteria
            $jp = JobProfile::values($data);
            $data['job_profile'] = (object) $jp;
            // a master criteria keeps a code; the old fields keep giving the name, as before
            $named = ($this->jobProfile ??= app(JobProfile::class))->named($jp);
            foreach (JobProfile::START as $code => [$old]) {
                $data[$old] = $named[$code] ?? '';
            }
            unset($data['criteria'], $data['js_major_name']);
        }

        return ['code' => (string) $r->record_key, 'name' => $r->name, 'parent_code' => $r->parent_key, 'active' => $r->status === 'Active',
            'effective_from' => ApiEmployees::date($r->effective_from), 'effective_to' => ApiEmployees::date($r->effective_to),
            'attributes' => (object) $data, 'updated_at' => ApiEmployees::time($r->updated_at)];
    }

    /** drops values sealed with a HRIS key (strings "s1:..."), at any depth */
    private static function unsealed(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::unsealed($v);
            } elseif (is_string($v) && preg_match('/^s\d+:[0-9a-f]{8}:/', $v)) {
                unset($data[$k]);
            }
        }

        return $data;
    }
}

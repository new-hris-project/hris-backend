<?php

namespace App\Services\Hris\Api;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Employees in the shape of API v1 (docs/KONTRAK-API-FULL-API.md part 2). Only reads; no amounts ever.
 * The superiors are the HRIS managers (employees.manager_employee_id): superior 1 the manager, superior 2 the manager of the manager.
 */
class ApiEmployees
{
    public const COLUMNS = ['id', 'employee_no', 'full_name', 'employment_status', 'company_code', 'department_code', 'job_title_code', 'job_level_code',
        'employee_type_code', 'physical_location_code', 'payroll_location_code', 'manager_employee_id', 'join_date', 'resign_date', 'gender', 'birth_date',
        'birth_place', 'marital_status_code', 'religion_code', 'ethnicity_code', 'nationality_code', 'work_email', 'personal_email', 'phone_1', 'phone_2',
        'id_card_address', 'domicile_address', 'tax_number_encrypted', 'tax_number_last4', 'tax_address', 'updated_at'];

    /** filter → column; position_code waits until HRIS keeps the position slot of an employee */
    public const FILTERS = ['company_code' => 'company_code', 'location_code' => 'physical_location_code', 'department_code' => 'department_code',
        'job_title_code' => 'job_title_code', 'job_level_code' => 'job_level_code', 'employee_type_code' => 'employee_type_code'];

    private const PERSONAL = ['birth_place', 'birth_date', 'personal_email', 'phone_1', 'phone_2', 'id_card_address', 'domicile_address', 'npwp_address'];

    private const DETAIL_SECTIONS = ['family' => 'family', 'education' => 'education', 'work-experience' => 'job_experience', 'id-cards' => 'id_card'];

    /** @var array<string, array<string, array{name: ?string, data: array}>> */
    private array $masters = [];

    private function db(): Connection
    {
        return DB::connection('hris');
    }

    public static function time(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, config('app.timezone'))->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    public static function date(?string $value): ?string
    {
        return $value === null || $value === '' ? null : substr($value, 0, 10);
    }

    private function master(string $collection, ?string $code): ?array
    {
        if ($code === null || $code === '') {
            return null;
        }
        if (! isset($this->masters[$collection])) {
            $this->masters[$collection] = $this->db()->table('master_records')->where('collection', $collection)->get(['record_key', 'name', 'data'])
                ->mapWithKeys(fn ($r) => [strtoupper((string) $r->record_key) => ['name' => $r->name, 'data' => json_decode((string) $r->data, true) ?: []]])->all();
        }

        return $this->masters[$collection][strtoupper($code)] ?? null;
    }

    public function query()
    {
        return $this->db()->table('employees')->select(self::COLUMNS);
    }

    public function find(string $no): ?object
    {
        return $this->query()->whereRaw('UPPER(employee_no) = ?', [strtoupper($no)])->first();
    }

    /** @return array<int, string> employee id → NIK, of the managers of these employees and their managers */
    private function managerNumbers(Collection $rows): array
    {
        $ids = $rows->pluck('manager_employee_id')->filter()->unique()->all();
        $m1 = $ids ? $this->db()->table('employees')->whereIn('id', $ids)->get(['id', 'employee_no', 'manager_employee_id']) : collect();
        $ids2 = $m1->pluck('manager_employee_id')->filter()->diff($m1->pluck('id'))->unique()->all();
        $m2 = $ids2 ? $this->db()->table('employees')->whereIn('id', $ids2)->get(['id', 'employee_no', 'manager_employee_id']) : collect();
        $all = $m1->concat($m2);

        return ['no' => $all->pluck('employee_no', 'id')->map(fn ($v) => (string) $v)->all(), 'up' => $all->pluck('manager_employee_id', 'id')->all()];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function superiorsOf(object $e, array $m): array
    {
        $s1 = $e->manager_employee_id ? ($m['no'][$e->manager_employee_id] ?? null) : null;
        $up = $e->manager_employee_id ? ($m['up'][$e->manager_employee_id] ?? null) : null;
        $s2 = $up ? ($m['no'][$up] ?? null) : null;
        $s1 = $s1 === (string) $e->employee_no ? null : $s1;
        $s2 = $s2 === (string) $e->employee_no || $s2 === $s1 ? null : $s2;

        return [$s1, $s2];
    }

    /** @return array<int, array<string, mixed>> */
    public function present(Collection $rows, bool $personal): array
    {
        $m = $this->managerNumbers($rows);

        return $rows->map(function ($e) use ($m, $personal) {
            $company = $this->master('/perusahaan', $e->company_code);
            $level = $this->master('/tingkat_jabatan', $e->job_level_code);
            [$s1, $s2] = $this->superiorsOf($e, $m);
            $out = [
                'employee_no' => (string) $e->employee_no,
                'full_name' => (string) $e->full_name,
                'gender' => match ((string) $e->gender) { 'Male' => 'M', 'Female' => 'F', default => null },
                'birth_place' => $e->birth_place,
                'birth_date' => self::date($e->birth_date),
                'religion_code' => $e->religion_code, 'marital_status_code' => $e->marital_status_code,
                'ethnic_code' => $e->ethnicity_code, 'nationality_code' => $e->nationality_code,
                'office_email' => $e->work_email, 'personal_email' => $e->personal_email,
                'phone_1' => $e->phone_1, 'phone_2' => $e->phone_2,
                'id_card_address' => $e->id_card_address, 'domicile_address' => $e->domicile_address,
                'npwp' => $e->tax_number_encrypted ? str_repeat('*', 11).($e->tax_number_last4 ?? '') : null,
                'npwp_address' => $e->tax_address,
                'join_date' => self::date($e->join_date),
                'termination_date' => self::date($e->resign_date),
                'status' => $e->employment_status === 'Active' ? 'active' : 'inactive',
                'company_code' => $e->company_code, 'company_name' => $company['name'] ?? null,
                'location_code' => $e->physical_location_code, 'location_name' => $this->master('/lokasi', $e->physical_location_code)['name'] ?? null,
                'payroll_location_code' => $e->payroll_location_code,
                'department_code' => $e->department_code, 'department_name' => $this->master('/department', $e->department_code)['name'] ?? null,
                'position_code' => null, 'position_name' => null,
                'job_title_code' => $e->job_title_code, 'job_title_name' => $this->master('/posisi', $e->job_title_code)['name'] ?? null,
                'job_level_code' => $e->job_level_code, 'job_level_name' => $level['name'] ?? null,
                'job_level_group_code' => ($level['data']['kode_jl_group'] ?? null) ?: null,
                'employee_type_code' => $e->employee_type_code, 'employee_type_name' => $this->master('/tipe_karyawan', $e->employee_type_code)['name'] ?? null,
                'business_group_code' => ($company['data']['kode_grup_bisnis'] ?? null) ?: null,
                'business_unit_code' => ($company['data']['kode_unit_bisnis'] ?? null) ?: null,
                'superior_1' => $s1, 'superior_2' => $s2,
                'updated_at' => self::time($e->updated_at),
            ];
            if (! $personal) {
                foreach (self::PERSONAL as $f) {
                    $out[$f] = null;
                }
            }

            return $out;
        })->values()->all();
    }

    /** login: may sign in until the end of the termination date (part 2.2) */
    public function status(object $e): array
    {
        $end = self::date($e->resign_date);
        $today = now('Asia/Jakarta')->toDateString();
        $active = $e->employment_status === 'Active';

        return ['employee_no' => (string) $e->employee_no, 'active' => $active, 'termination_date' => $end,
            'can_login' => $end !== null ? $today <= $end : $active];
    }

    /** @return array<int, array{employee_no: string, full_name: string, level: int}> */
    public function subordinates(object $e, int $levels): array
    {
        $out = [];
        $ids = [(int) $e->id];
        $seen = [(int) $e->id => true];
        for ($level = 1; $level <= $levels && $ids; $level++) {
            $rows = $this->db()->table('employees')->whereIn('manager_employee_id', $ids)->where('employment_status', 'Active')
                ->orderBy('employee_no')->get(['id', 'employee_no', 'full_name']);
            $ids = [];
            foreach ($rows as $r) {
                if (isset($seen[$r->id])) {
                    continue;
                }
                $seen[$r->id] = true;
                $ids[] = (int) $r->id;
                $out[] = ['employee_no' => (string) $r->employee_no, 'full_name' => (string) $r->full_name, 'level' => $level];
            }
        }

        return $out;
    }

    public static function detailSection(string $type): ?string
    {
        return self::DETAIL_SECTIONS[$type] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    public function details(object $e, string $section): array
    {
        return $this->db()->table('employee_details')->where('employee_id', $e->id)->where('section', $section)->orderBy('sequence')
            ->get(['sequence', 'name', 'type_code', 'date_from', 'date_to', 'number_encrypted', 'number_last4', 'is_active', 'data', 'updated_at'])
            ->map(fn ($d) => ['sequence' => (int) $d->sequence, 'name' => $d->name, 'type_code' => $d->type_code,
                'date_from' => self::date($d->date_from), 'date_to' => self::date($d->date_to),
                'number' => $d->number_encrypted ? str_repeat('*', 12).($d->number_last4 ?? '') : null,
                'active' => (bool) $d->is_active, 'attributes' => (object) (json_decode((string) $d->data, true) ?: []),
                'updated_at' => self::time($d->updated_at)])
            ->values()->all();
    }
}

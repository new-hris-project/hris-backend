<?php

namespace App\Console\Commands;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\NewEmployeeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fixes of data that came wrong from the migration, decided by the user on 11-12-2026 (UAT): values that are not in the master
 * get the closest master value. Every change is counted and written to the audit trail; --dry only counts.
 * 1. PCN Type: employee type codes of the old HRIS (PRB = probation, PRT = permanent, MGG = magang) become the codes of the
 *    Employee Type master of this HRIS (PBT, PMN, MGN): "Lulus Probation" asked for PRB, so no probation employee could pass.
 * 2. Family members without a gender: a father (Ayah) is Male, a mother (Ibu) Female, a wife (Istri) Female, a husband (Suami)
 *    Male. A child without a gender stays empty (nothing to go by) and is counted.
 * 3. BPJS TK Template of a location (new field kode_bpjs_tk): the template most active employees of that payroll location have
 *    (expatriate templates not counted; the user: read the pattern of the data). A location that has one keeps it.
 */
class HrisUatDataFix extends Command
{
    protected $signature = 'hris:uat-data-fix {--dry : only count what would change, change nothing}';

    protected $description = 'Fixes migration data of the UAT notes of 11-12-2026 (employee type codes of PCN Type, gender of family members)';

    /** old code => code of the Employee Type master */
    private const TYPES = ['PRB' => 'PBT', 'PRT' => 'PMN', 'MGG' => 'MGN'];

    public function handle(AuditService $audit): int
    {
        $dry = (bool) $this->option('dry');
        $db = DB::connection('hris');
        $known = $db->table('master_records')->where('collection', '/tipe_karyawan')->where('status', '!=', 'Deleted')->pluck('record_key')->all();
        $map = array_filter(self::TYPES, fn ($to) => in_array($to, $known, true));
        $out = [];
        $db->transaction(function () use ($db, $dry, $audit, $map, &$out) {
            // 1. PCN Type
            $types = [];
            foreach ($db->table('master_records')->where('collection', '/pcn_type')->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                $new = $data;
                foreach (['r_from', 'r_to', 'emp_types'] as $k) {
                    if (! is_string($new[$k] ?? null) || $new[$k] === '') {
                        continue;
                    }
                    $codes = array_map('trim', explode(',', $new[$k]));
                    $new[$k] = implode(',', array_values(array_unique(array_map(fn ($c) => $map[$c] ?? $c, $codes))));
                }
                if ($new === $data) {
                    continue;
                }
                $types[] = $r->record_key.' '.$r->name;
                if (! $dry) {
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = 'PCN Type: '.count($types).' changed'.($types ? ' ('.implode('; ', $types).')' : '');

            // 2. family genders
            $fixed = [];
            $child = 0;
            $rows = $db->table('employee_details')->where('section', 'family')->where('is_active', true)->lockForUpdate()->get(['id', 'type_code', 'data', 'version']);
            foreach ($rows as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                if (($data['jk'] ?? '') !== '' && ($data['jk'] ?? null) !== null) {
                    continue;
                }
                $rel = mb_strtolower(trim((string) ($data['rel'] ?? $r->type_code)));
                $role = NewEmployeeService::relationRole($rel);
                $gender = match (true) {
                    $role === 'Father' => 'Male',
                    $role === 'Mother' => 'Female',
                    in_array($rel, ['istri', 'wife'], true) => 'Female',
                    in_array($rel, ['suami', 'husband'], true) => 'Male',
                    default => null,
                };
                if ($gender === null) {
                    $child++;

                    continue;
                }
                $fixed[$gender] = ($fixed[$gender] ?? 0) + 1;
                if (! $dry) {
                    $data['jk'] = $gender;
                    $db->table('employee_details')->where('id', $r->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = 'Family gender: '.array_sum($fixed).' filled ('.json_encode($fixed).'), '.$child.' without a gender left (no rule: child or other relation)';

            // 3. BPJS TK template per payroll location
            $best = [];
            foreach ($db->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->where('a.type', 'BPJS_EMPLOYMENT')->where('a.is_active', true)
                ->where('e.employment_status', 'Active')->where(fn ($q) => $q->whereNull('a.effective_to')->orWhere('a.effective_to', '>=', HrisTime::today()))
                ->whereNotNull('a.code')->where('a.code', 'not like', 'EXPAT%')->groupBy('e.payroll_location_code', 'a.code')
                ->selectRaw('e.payroll_location_code as loc, a.code, count(*) as n')->orderByDesc('n')->get() as $x) {
                $best[$x->loc] ??= $x->code;
            }
            $locs = 0;
            foreach ($db->table('master_records')->where('collection', '/lokasi')->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                if (($data['kode_bpjs_tk'] ?? '') !== '' || ! isset($best[$r->record_key])) {
                    continue;
                }
                $locs++;
                if (! $dry) {
                    $data['kode_bpjs_tk'] = $best[$r->record_key];
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = 'Location BPJS TK Template: '.$locs.' filled ('.json_encode(array_count_values($best)).' over the locations with employees)';

            if (! $dry && ($types || $fixed || $locs)) {
                $audit->add(['action' => 'Edit', 'route' => '/pcn_type', 'record' => 'UAT data fix', 'user_code' => 'system',
                    'detail' => 'hris:uat-data-fix (UAT 11-12-2026): '.implode(' | ', $out)], null);
            }
        });
        foreach ($out as $line) {
            $this->line(($dry ? '[dry] ' : '').$line);
        }

        return self::SUCCESS;
    }
}

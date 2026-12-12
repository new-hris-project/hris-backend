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
 * 4. Termination Reason › Employment Types (the user, 11-12-2026): end of contract CON, (not) passing training TRN, not passing
 *    probation PBT, retirement PMN; a reason that has types keeps them.
 * 5. Family relations stored with the words of the old HRIS (Anak, Ayah, Ibu, Istri, Suami) get the name of the Family Relation
 *    master (Child, Father, Mother, Spouse), so an old row can be edited again.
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

            // 4. employment types of termination reasons
            $reasons = ['CONE' => 'CON', 'FAIL' => 'TRN', 'PASS' => 'TRN', 'PROB' => 'PBT', 'PENSI' => 'PMN'];
            $set = [];
            foreach ($db->table('master_records')->where('collection', '/__terminasi')->whereIn('record_key', array_keys($reasons))->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                if (($data['tipe_karyawan'] ?? '') !== '') {
                    continue;
                }
                $set[] = $r->record_key.'='.$reasons[$r->record_key];
                if (! $dry) {
                    $data['tipe_karyawan'] = $reasons[$r->record_key];
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = 'Termination Reason types: '.count($set).' set'.($set ? ' ('.implode(', ', $set).')' : '');

            // 5. family relation words of the old HRIS
            $names = $db->table('master_records')->where('collection', '/family_relation')->where('status', 'Active')->pluck('name')->all();
            $words = array_filter(['anak' => 'Child', 'ayah' => 'Father', 'bapak' => 'Father', 'ibu' => 'Mother', 'istri' => 'Spouse', 'suami' => 'Spouse'], fn ($n) => in_array($n, $names, true));
            $rel = [];
            foreach ($rows as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                $now = (string) ($data['rel'] ?? $r->type_code);
                $to = $words[mb_strtolower(trim($now))] ?? null;
                if ($to === null) {
                    continue;
                }
                $rel[$now] = ($rel[$now] ?? 0) + 1;
                if (! $dry) {
                    $fresh = json_decode((string) $db->table('employee_details')->where('id', $r->id)->value('data'), true) ?: [];
                    $fresh['rel'] = $to;
                    $db->table('employee_details')->where('id', $r->id)->update(['type_code' => $to, 'data' => json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = 'Family relation words: '.array_sum($rel).' changed ('.json_encode($rel).')';

            // 6. PTK Rule: the Lowest Requester Group MGR of the old HRIS is group E (job levels E1-E4; the user, 12-12-2026)
            $ptk = 0;
            if ($db->table('master_records')->where('collection', '/jl_group')->where('record_key', 'E')->where('status', 'Active')->exists()) {
                foreach ($db->table('master_records')->where('collection', '/ptk_rule')->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                    $data = json_decode((string) $r->data, true) ?: [];
                    if (($data['lowest_requester_group'] ?? '') !== 'MGR') {
                        continue;
                    }
                    $ptk++;
                    if (! $dry) {
                        $data['lowest_requester_group'] = 'E';
                        $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                    }
                }
            }
            $out[] = "PTK Rule MGR -> E: $ptk";
            // Golongan D, E, F: Job Level Group MGR -> E (the user, 12-12-2026)
            foreach ($db->table('master_records')->where('collection', '/golongan')->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                if (($data['kode_jl_group'] ?? '') !== 'MGR') {
                    continue;
                }
                $ptk++;
                if (! $dry) {
                    $data['kode_jl_group'] = 'E';
                    $data['nama_jl_group'] = (string) ($db->table('master_records')->where('collection', '/jl_group')->where('record_key', 'E')->value('name') ?? 'E');
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = "PTK Rule and Golongan MGR -> E: $ptk";

            // 7. points of the job levels without points (the user, 12-12-2026: fill them). 1A-5E (group C, U03): level n sits in the
            // band of Cn (400 + 50 per step), A-E in steps of 10; I2 and J after I1 (1500-1549). The user can change them in the master.
            $want = ['I2' => 1550, 'J' => 1600];
            foreach (range(1, 5) as $n) {
                foreach (str_split('ABCDE') as $i => $l) {
                    $want[$n.$l] = 400 + ($n - 1) * 50 + $i * 10;
                }
            }
            $pts = 0;
            foreach ($db->table('master_records')->where('collection', '/tingkat_jabatan')->whereIn('record_key', array_keys($want))->where('status', 'Active')->lockForUpdate()->get() as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                if (is_numeric($data['lower_point'] ?? null)) {
                    continue;
                }
                $low = $want[$r->record_key];
                $width = strlen($r->record_key) === 2 && ctype_digit($r->record_key[0]) ? 10 : 50;
                $pts++;
                if (! $dry) {
                    $data += ['lower_point' => $low, 'upper_point' => $low + $width - 1, 'mid_point' => $low + intdiv($width, 2)];
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = "Job Level points filled: $pts";

            if (! $dry && ($types || $fixed || $locs || $set || $rel || $ptk || $pts)) {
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

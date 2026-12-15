<?php

namespace App\Services\Hris;

use App\Services\Hris\Payroll\Rules;
use Illuminate\Support\Facades\DB;

/**
 * The reminders of HR Reminders (contract, probation, documents, certificates, birthdays, work anniversaries) and who reviews
 * them. Reminder Setup (the user, 05-12-2026) may name the reviewer: the holder of the parent job title of the employee's
 * job title, or the holders of chosen job titles (those of the same company first, then the same organization). When the
 * reminder comes due the reviewers get it by email (hris:reminders-send).
 */
class Reminders
{
    public function __construct(private ModuleStore $modules)
    {
    }

    /** @param \Illuminate\Database\Query\Builder $scope employees the user may see @return array<int, array> */
    public function list($scope, ?int $days = null): array
    {
        $v = $days === null ? [] : ['days' => $days];
        // the setup that counts per kind: the active one with the most days
        $rules = [];
        $today = HrisTime::today();
        // the days before per kind: the days of the screen, else the Reminder Setup, else 60
        $setup = [];
        $off = [];
        foreach ($this->modules->all('/reminder_setup') as $s) {
            $k = (string) ($s->fields['jenis'] ?? '');
            if ($s->status !== 'Active') {
                $off[$k] = true;

                continue;
            }
            if ((int) ($s->fields['hari'] ?? 0) >= ($setup[$k] ?? -1)) {
                $rules[$k] = $s->fields;
            }
            $setup[$k] = max($setup[$k] ?? 0, (int) ($s->fields['hari'] ?? 0));
        }
        $daysOf = fn (string $k) => isset($off[$k]) && ! isset($setup[$k]) || ! isset($setup[$k]) && in_array($k, ['Birthday', 'Work Anniversary'], true) ? null
            : (isset($v['days']) ? (int) $v['days'] : ($setup[$k] ?? 60));
        $untilOf = fn (string $k) => ($d = $daysOf($k)) === null ? null : date('Y-m-d', strtotime($today.' +'.$d.' days'));
        $until = max(array_map(fn ($k) => (string) $untilOf($k), ['Contract', 'Probation', 'Document', 'Certificate']));
        $people = $scope->where('employees.employment_status', 'Active')
            ->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code', 'employees.employee_type_code', 'employees.contract_end',
                'employees.join_date', 'employees.birth_date', 'employees.job_level_code', 'employees.job_title_code', 'employees.department_code', 'employees.physical_location_code'])->keyBy('id');
        $types = DB::connection('hris')->table('master_records')->where('collection', '/tipe_karyawan')->pluck('name', 'record_key');
        $out = [];
        // the names of the codes, as the list shows them (the user, 04-12-2026)
        $names = fn (string $c) => DB::connection('hris')->table('master_records')->where('collection', $c)->pluck('name', 'record_key');
        $n = ['level' => $names('/tingkat_jabatan'), 'title' => $names('/posisi'), 'org' => $names('/department'), 'loc' => $names('/lokasi'), 'co' => $names('/perusahaan')];
        $add = function (object $e, string $kind, string $what, string $date) use (&$out, $today, $types, $n, $untilOf, $rules, $setup) {
            $u = $untilOf($kind);
            if ($u === null || $date > $u) {
                return;
            }
            $who = isset($rules[$kind]) ? $this->reviewers($e, $rules[$kind]) : [];
            $out[] = ['kind' => $kind, 'employee_id' => $e->id, 'reviewers' => $who, 'reviewed_by' => implode(', ', array_map(fn ($x) => $x->full_name, $who)),
                'due_days' => $setup[$kind] ?? null, 'note' => (string) ($rules[$kind]['keterangan'] ?? ''), 'employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'company_code' => $e->company_code,
                'what' => $what, 'date' => $date, 'days_left' => Rules::days($today, $date), 'join_date' => $e->join_date,
                'employee_type' => (string) ($types[$e->employee_type_code] ?? $e->employee_type_code), 'job_level' => (string) ($n['level'][$e->job_level_code] ?? $e->job_level_code),
                'job_title' => (string) ($n['title'][$e->job_title_code] ?? $e->job_title_code), 'organization' => (string) ($n['org'][$e->department_code] ?? $e->department_code),
                'location' => (string) ($n['loc'][$e->physical_location_code] ?? $e->physical_location_code), 'company' => (string) ($n['co'][$e->company_code] ?? $e->company_code)];
        };
        foreach ($people as $e) {
            if ($e->contract_end !== null && $e->contract_end <= $until) {
                $name = (string) ($types[$e->employee_type_code] ?? $e->employee_type_code);
                $add($e, stripos($name.' '.$e->employee_type_code, 'prob') !== false || $e->employee_type_code === 'PRB' ? 'Probation' : 'Contract', $name, $e->contract_end);
            }
        }
        // the retirement age of the Termination Policy (trm.retire_age, 56 when not set): an active employee reaches it on the birthday of that age (the user, 15-12-2026)
        if (($ru = $untilOf('Retirement')) !== null) {
            $age = (int) (app(PolicyService::class)->value('trm', 'retire_age') ?: 56);
            foreach ($people as $e) {
                if ($e->birth_date === null || $e->birth_date === '') {
                    continue;
                }
                $y = (int) substr($e->birth_date, 0, 4) + $age;
                $md = substr($e->birth_date, 5);
                $date = $y.'-'.($md === '02-29' && ! checkdate(2, 29, $y) ? '02-28' : $md);
                if ($date <= $ru) {
                    $add($e, 'Retirement', 'Age '.$age, $date);
                }
            }
        }
        foreach (DB::connection('hris')->table('employee_details')->where('section', 'id_card')->where('is_active', true)->whereNotNull('date_to')->where('date_to', '<=', $until)
            ->whereIn('employee_id', $people->keys())->get(['employee_id', 'type_code', 'date_to', 'data']) as $c) {
            if ((json_decode((string) $c->data, true)['seumur'] ?? '') === 'Yes') {
                continue;
            }
            $add($people[$c->employee_id], 'Document', (string) $c->type_code, $c->date_to);
        }
        foreach ($this->modules->all('/training_record', 'Active') as $r) {
            $date = (string) ($r->fields['certificate_expiry'] ?? '');
            if ($date !== '' && $date <= $until && isset($people[$r->employee_id])) {
                $add($people[$r->employee_id], 'Certificate', (string) ($r->fields['training_name'] ?? ''), $date);
            }
        }
        // the next birthday and the next work anniversary (whole years of service) within the days of their setup
        $next = function (?string $d) use ($today): ?string {
            if ($d === null || $d === '') {
                return null;
            }
            $y = (int) substr($today, 0, 4);
            $md = substr($d, 5);
            $md = $md === '02-29' && ! checkdate(2, 29, $y) ? '02-28' : $md;
            $x = $y.'-'.$md;
            if ($x < $today) {
                $y++;
                $x = $y.'-'.($md === '02-28' && substr($d, 5) === '02-29' && checkdate(2, 29, $y) ? '02-29' : $md);
            }

            return $x;
        };
        foreach ($people as $e) {
            if ($untilOf('Birthday') !== null && ($b = $next($e->birth_date)) !== null) {
                $add($e, 'Birthday', 'Age '.((int) substr($b, 0, 4) - (int) substr($e->birth_date, 0, 4)), $b);
            }
            if ($untilOf('Work Anniversary') !== null && ($j = $next($e->join_date)) !== null && ($yrs = (int) substr($j, 0, 4) - (int) substr($e->join_date, 0, 4)) > 0) {
                $add($e, 'Work Anniversary', $yrs.' year(s) of service', $j);
            }
        }
        usort($out, fn ($a, $b) => [$a['date'], $a['full_name']] <=> [$b['date'], $b['full_name']]);

        return $out;
    }

    /** @return array<int, object> active employees (id, employee_no, full_name, work_email) who review the reminder of the employee */
    public function reviewers(object $e, array $rule): array
    {
        $how = (string) ($rule['review_by'] ?? '');
        $titles = match ($how) {
            'Parent Job Title' => array_filter([(string) (json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/posisi')
                ->where('record_key', $e->job_title_code)->value('data'), true)['kode_parent'] ?? '')]),
            'Job Title' => array_values(array_filter(array_map('trim', explode(',', (string) ($rule['review_titles'] ?? ''))))),
            default => [],
        };
        if (! $titles) {
            return [];
        }
        $all = DB::connection('hris')->table('employees')->where('employment_status', 'Active')->whereNotNull('employee_no')->whereIn('job_title_code', $titles)
            ->where('id', '<>', $e->id)->orderBy('employee_no')->get(['id', 'employee_no', 'full_name', 'work_email', 'company_code', 'department_code']);
        foreach ([fn ($x) => $x->company_code === $e->company_code && $x->department_code === $e->department_code, fn ($x) => $x->company_code === $e->company_code, fn () => true] as $near) {
            $found = $all->filter($near)->values()->all();
            if ($found) {
                return $found;
            }
        }

        return [];
    }
}

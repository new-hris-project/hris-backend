<?php

namespace App\Services\Hris;

use App\Services\Hris\Payroll\Rules;

/**
 * Weekly Reminder Summary for HR (the user, 15-12-2026): what comes within the chosen days, grouped per week. Built from HR
 * Reminders (contract and probation ends, ID cards and certificates that expire; Reminder Setup) plus the retirement age of
 * Payroll / Termination Policy (trm.retire_age, 56 when not set): an active employee reaches it on the birthday of that age.
 * Read only.
 */
class WeeklyReminders
{
    public const KINDS = ['Contract', 'Probation', 'Retirement', 'Document', 'Certificate'];

    public const BUCKETS = ['Overdue', 'This week', 'Next week', 'Later'];

    public const DAYS = [7, 14, 30, 60, 90];

    public function __construct(private Reminders $reminders, private PolicyService $policies)
    {
    }

    public static function bucket(int $daysLeft): string
    {
        return $daysLeft < 0 ? 'Overdue' : ($daysLeft < 7 ? 'This week' : ($daysLeft < 14 ? 'Next week' : 'Later'));
    }

    /** @param callable():\Illuminate\Database\Query\Builder $scope a fresh query of the employees the user may see */
    public function rows(callable $scope, int $days): array
    {
        $rows = array_values(array_filter($this->reminders->list($scope(), $days), fn ($r) => in_array($r['kind'], self::KINDS, true)));
        $age = (int) ($this->policies->value('trm', 'retire_age') ?: 56);
        $today = HrisTime::today();
        $until = date('Y-m-d', strtotime($today.' +'.$days.' days'));
        $co = \Illuminate\Support\Facades\DB::connection('hris')->table('master_records')->where('collection', '/perusahaan')->pluck('name', 'record_key');
        foreach ($scope()->where('employees.employment_status', 'Active')->whereNotNull('employees.birth_date')
            ->where('employees.birth_date', '<=', date('Y-m-d', strtotime($until.' -'.$age.' years')))
            ->get(['employees.employee_no', 'employees.full_name', 'employees.company_code', 'employees.birth_date', 'employees.join_date']) as $e) {
            $y = (int) substr($e->birth_date, 0, 4) + $age;
            $md = substr($e->birth_date, 5);
            $date = $y.'-'.($md === '02-29' && ! checkdate(2, 29, $y) ? '02-28' : $md);
            $rows[] = ['kind' => 'Retirement', 'employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'company_code' => $e->company_code,
                'company' => (string) ($co[$e->company_code] ?? $e->company_code), 'what' => 'Age '.$age, 'date' => $date, 'days_left' => Rules::days($today, $date), 'join_date' => $e->join_date];
        }
        foreach ($rows as &$r) {
            $r['week'] = self::bucket((int) $r['days_left']);
            $r = array_intersect_key($r, array_flip(['kind', 'employee_no', 'full_name', 'company_code', 'company', 'what', 'date', 'days_left', 'join_date', 'week', 'reviewed_by', 'job_title', 'organization']));
        }
        unset($r);
        usort($rows, fn ($a, $b) => [$a['date'], $a['employee_no']] <=> [$b['date'], $b['employee_no']]);

        return $rows;
    }

    /** the counts per kind and week of the whole list, and one page of the filter */
    public function summary(callable $scope, int $days, ?string $kind, ?string $week, int $page, int $limit): array
    {
        $rows = $this->rows($scope, $days);
        $counts = [];
        foreach (self::KINDS as $k) {
            $counts[$k] = array_fill_keys(self::BUCKETS, 0);
        }
        foreach ($rows as $r) {
            $counts[$r['kind']][$r['week']]++;
        }
        $list = array_values(array_filter($rows, fn ($r) => ($kind === null || $r['kind'] === $kind) && ($week === null || $r['week'] === $week)));

        return ['days' => $days, 'today' => HrisTime::today(), 'kinds' => self::KINDS, 'weeks' => self::BUCKETS, 'day_choices' => self::DAYS, 'counts' => $counts,
            'total' => count($list), 'rows' => array_slice($list, ($page - 1) * $limit, $limit)];
    }
}

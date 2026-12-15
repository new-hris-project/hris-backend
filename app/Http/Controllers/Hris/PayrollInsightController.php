<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\Payroll\PayrollInsight;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\WeeklyReminders;
use Illuminate\Http\Request;

/**
 * Value-added views for management (the user, 15-12-2026), read only; nothing is changed here:
 * - payroll/pre-check: Pre-payroll Check of Monthly Salary (a check only, it does not block Post).
 * - payroll/month-compare (+ /employees): Payroll this month vs last month per company and salary item.
 * - reminders/weekly: Weekly Reminder Summary (contracts, probation, retirement age, ID cards, certificates).
 */
class PayrollInsightController extends HrisController
{
    public const CHECK = '/payroll_process';

    public const COMPARE = '/payroll_month_compare';

    /** the same right as HR Reminders */
    public const WEEKLY = '/hr_reminders';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private EmployeeScope $scope,
        private PayrollInsight $insight, private WeeklyReminders $weekly)
    {
        parent::__construct($sessions, $audit, $access);
    }

    private function may(Request $request, string $menu): void
    {
        $this->allow($request, $menu, $this->schema->menus($menu)['open']);
    }

    private function paging(): array
    {
        return ['page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,500']];
    }

    public function check(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'problem' => ['nullable', 'in:'.implode(',', array_keys(PayrollInsight::PROBLEMS))]] + $this->paging());
        $this->may($request, self::CHECK);

        return $this->ok($this->insight->check($this->user($request), $v['period'], $v['problem'] ?? null, (int) ($v['page'] ?? 1), (int) ($v['limit'] ?? 25)));
    }

    public function compare(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'company' => ['nullable', 'string', 'max:50']]);
        $this->may($request, self::COMPARE);

        return $this->ok($this->insight->compare($this->user($request), $v['period'], $v['company'] ?? null));
    }

    public function compareEmployees(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'company' => ['nullable', 'string', 'max:50'], 'item' => ['nullable', 'string', 'max:50'],
            'show' => ['nullable', 'in:diff,new,left']] + $this->paging());
        $this->may($request, self::COMPARE);

        return $this->ok($this->insight->employees($this->user($request), $v['period'], $v['company'] ?? null, $v['item'] ?? null, $v['show'] ?? 'diff',
            (int) ($v['page'] ?? 1), (int) ($v['limit'] ?? 25)));
    }

    public function weekly(Request $request)
    {
        $v = $request->validate(['days' => ['nullable', 'in:'.implode(',', WeeklyReminders::DAYS)], 'kind' => ['nullable', 'in:'.implode(',', WeeklyReminders::KINDS)],
            'week' => ['nullable', 'in:'.implode(',', WeeklyReminders::BUCKETS)]] + $this->paging());
        $this->may($request, self::WEEKLY);
        $me = $this->user($request);

        return $this->ok($this->weekly->summary(fn () => $this->scope->employees($me), (int) ($v['days'] ?? 14), $v['kind'] ?? null, $v['week'] ?? null,
            (int) ($v['page'] ?? 1), (int) ($v['limit'] ?? 25)));
    }
}

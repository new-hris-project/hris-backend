<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\Payroll\PayrollInsight;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Read only; nothing is changed here (the user, 15-12-2026). Both run only when the user clicks.
 * - payroll/pre-check: the employee checks of the Payroll Closing Checklist (a check only, it does not block Post).
 * - payroll/month-compare (+ /employees): Compare with Last Month in HRIS, a choice of Compare with Manual or Previous Payroll.
 */
class PayrollInsightController extends HrisController
{
    public const CHECK = '/payroll_closing';

    public const COMPARE = '/payroll_compare';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private PayrollInsight $insight)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** the menu, or Monthly Salary: the checklist and the comparison read the results of Monthly Salary */
    private function may(Request $request, string $menu): void
    {
        $this->allow($request, $menu, array_values(array_unique([...$this->schema->menus($menu)['open'], ...$this->schema->menus('/payroll_process')['open']])));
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
}

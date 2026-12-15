<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Reminders;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Contract and document reminders, as common Indonesian HRIS have (the user, 04-12-2026): active employees whose contract
 * (PKWT) or probation ends, whose passport, KITAS or other ID card expires, or whose training certificate expires within the
 * chosen number of days, and those already past the date. The data is what HRIS already keeps; nothing is changed here.
 * Reminder Setup (the user, 04-12-2026) gives the days before per kind; Birthday and Work Anniversary come only when they are set up.
 * A kind with an Inactive setup is not shown. Without any setup every kind of the documents comes with 60 days.
 */
class ReminderController extends HrisController
{
    private const MENU = '/hr_reminders';

    public const WEEKS = ['Overdue', 'This week', 'Next week', 'Later'];

    public static function week(int $daysLeft): string
    {
        return $daysLeft < 0 ? 'Overdue' : ($daysLeft < 7 ? 'This week' : ($daysLeft < 14 ? 'Next week' : 'Later'));
    }

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private ModuleStore $modules)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['days' => ['nullable', 'integer', 'between:1,366'], 'page' => ['nullable', 'integer', 'min:1'], 'limit' => ['nullable', 'integer', 'between:1,250'],
            'kind' => ['nullable', 'string', 'max:30'], 'due' => ['nullable', 'in:over,up'], 'search' => ['nullable', 'string', 'max:100'],
            // per week (Weekly view, the user, 15-12-2026): Overdue, This week (0-6 days), Next week (7-13), Later
            'week' => ['nullable', 'in:'.implode(',', self::WEEKS)]]);
        $m = $this->schema->menus(self::MENU);
        $this->allow($request, self::MENU, $m['open']);
        $rows = app(Reminders::class)->list($this->scope->employees($this->user($request)), isset($v['days']) ? (int) $v['days'] : null);

        // the list shows who reviews; their email addresses stay on the server
        $rows = array_map(fn ($r) => array_diff_key($r, ['reviewers' => 1, 'employee_id' => 1]) + ['week' => self::week((int) $r['days_left'])], $rows);
        if (! isset($v['page'])) {
            return $this->ok($rows);
        }

        // one page for the screen (09-12-2026): the counts per kind and the overdue count are of the whole list, the page of the filter
        $counts = $weeks = [];
        foreach ($rows as $r) {
            $counts[$r['kind']] = ($counts[$r['kind']] ?? 0) + 1;
            $weeks[$r['kind']][$r['week']] = ($weeks[$r['kind']][$r['week']] ?? 0) + 1;
        }
        $over = count(array_filter($rows, fn ($r) => $r['days_left'] < 0));
        $s = mb_strtolower(trim((string) ($v['search'] ?? '')));
        $rows = array_values(array_filter($rows, fn ($r) => (empty($v['kind']) || $r['kind'] === $v['kind'])
            && (empty($v['week']) || $r['week'] === $v['week'])
            && (empty($v['due']) || ($v['due'] === 'over' ? $r['days_left'] < 0 : $r['days_left'] >= 0))
            && ($s === '' || str_contains(mb_strtolower($r['employee_no'].' '.$r['full_name'].' '.$r['what']), $s))));
        $limit = (int) ($v['limit'] ?? 25);

        return $this->ok(['total' => count($rows), 'counts' => (object) $counts, 'weeks' => (object) $weeks, 'overdue' => $over,
            'rows' => array_slice($rows, ((int) $v['page'] - 1) * $limit, $limit)]);
    }
}

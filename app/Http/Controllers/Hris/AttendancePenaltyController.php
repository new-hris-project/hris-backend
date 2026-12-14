<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\PayrollMonthLock;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Time Management › Attendance Penalty (the user, 14-12-2026): the deduction of an approved unpaid permission of ESS
 * ("Izin Potong Upah"). A row: the leave type (Schedule Leave & Absence, where ESS permits and leave arrive), the salary item
 * (a Deduction item calculated by another module = Attendance Penalty), the amount basis per day, active and the effective date.
 * - Base item / working days: the amount of the item for the employee (the basic salary or an item of the salary package of the
 *   month, as Attendance Payment takes its rate) divided by the working days of the cut-off period of the company.
 * - Fixed amount per day.
 * The payroll counts the days of the posted permits of ESS in the cut-off period (PayrollData::unpaidDays, Engine::penalties).
 * One row per leave type, item and effective date. A change from a processed or posted payroll month is refused.
 */
class AttendancePenaltyController extends HrisController
{
    public const MENU = '/attendance_penalty';

    public const ITEM = 'Base item / working days';

    public const FIXED = 'Fixed amount per day';

    public const BASES = [self::ITEM, self::FIXED];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $this->may($request);
        [$penalty, $base] = $this->items();
        $rows = $this->db()->table('attendance_penalties')->orderBy('leave_type')->orderBy('item_code')->orderByDesc('effective_from')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'leave_type' => $r->leave_type, 'item_code' => $r->item_code, 'basis' => $r->basis, 'base_item_code' => $r->base_item_code,
                'amount' => $r->amount === null ? null : (string) $r->amount, 'effective_from' => substr((string) $r->effective_from, 0, 10), 'active' => (bool) $r->is_active,
                'version' => (int) $r->version, 'updated_at' => $r->updated_at])->all();

        return $this->ok(['rows' => $rows, 'leave_types' => $this->leaveTypes(), 'items' => array_values($penalty), 'base_items' => array_values($base), 'bases' => self::BASES]);
    }

    public function save(Request $request)
    {
        $v = $request->validate(['id' => ['nullable', 'integer', 'min:1'], 'version' => ['nullable', 'integer', 'min:1'], 'leave_type' => ['required', 'string', 'max:50'],
            'item_code' => ['required', 'string', 'max:50'], 'basis' => ['required', 'in:'.implode(',', self::BASES)], 'base_item_code' => ['nullable', 'string', 'max:50'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'], 'active' => ['required', 'boolean'], 'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01']]);
        $this->may($request, 'Edit');
        $me = $this->user($request);
        [$penalty, $base] = $this->items();
        $errors = [];
        if (! in_array($v['leave_type'], $this->leaveTypes(), true)) {
            $errors['leave_type'] = ['Choose a leave type of the list.'];
        }
        if (! isset($penalty[$v['item_code']])) {
            $errors['item_code'] = ['Choose an active Deduction item with Calculated by another module = Attendance Penalty (not Monthly).'];
        }
        if ($v['basis'] === self::ITEM && ! isset($base[(string) ($v['base_item_code'] ?? '')])) {
            $errors['base_item_code'] = ['Choose the base item.'];
        }
        if ($v['basis'] === self::FIXED && ($v['amount'] ?? null) === null) {
            $errors['amount'] = ['Give the amount per day.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $values = ['leave_type' => $v['leave_type'], 'item_code' => $v['item_code'], 'basis' => $v['basis'],
            'base_item_code' => $v['basis'] === self::ITEM ? $v['base_item_code'] : null, 'amount' => $v['basis'] === self::FIXED ? (string) $v['amount'] : null,
            'effective_from' => $v['effective_from'], 'is_active' => (bool) $v['active']];

        return $this->ok($this->atomic(function () use ($v, $values, $me) {
            $db = $this->db();
            $now = HrisTime::now();
            $old = null;
            if (! empty($v['id'])) {
                $old = $db->table('attendance_penalties')->where('id', $v['id'])->lockForUpdate()->first();
                if (! $old) {
                    throw new HrisStop(404, 'NOT_FOUND', 'This row is not found.');
                }
                if ((int) $old->version !== (int) ($v['version'] ?? 0)) {
                    throw new HrisStop(409, 'VERSION', 'Someone else changed this row. Open it again.');
                }
            }
            if ($db->table('attendance_penalties')->where('leave_type', $values['leave_type'])->where('item_code', $values['item_code'])
                ->where('effective_from', $values['effective_from'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists()) {
                throw ValidationException::withMessages(['effective_from' => ['This leave type and salary item already have a row from this effective date. Edit that row.']]);
            }
            // a processed or posted payroll keeps the data it used: the first date the change touches
            $from = $old ? min(substr((string) $old->effective_from, 0, 10), $values['effective_from']) : $values['effective_from'];
            $lock = app(PayrollMonthLock::class);
            if ($why = $lock->message($lock->everyone(substr($from, 0, 7)), 'change the attendance penalty', true)) {
                throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
            }
            if ($old) {
                $db->table('attendance_penalties')->where('id', $old->id)->update($values + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
                $id = (int) $old->id;
            } else {
                $id = (int) $db->table('attendance_penalties')->insertGetId($values + ['created_at' => $now, 'created_by' => $me->id, 'updated_at' => $now, 'updated_by' => $me->id]);
            }
            $this->audit->add(['action' => $old ? 'Edit' : 'Add', 'route' => self::MENU, 'record' => $values['leave_type'].' / '.$values['item_code'].' / '.$values['effective_from'],
                'before' => $old ? array_intersect_key((array) $old, $values) : null, 'after' => $values], $me);

            return ['id' => $id, 'saved' => true];
        }));
    }

    /** @return string[] the leave types of Schedule Leave & Absence (ESS permits and leave arrive as one of them) */
    private function leaveTypes(): array
    {
        return array_values((array) ($this->schema->transaction('/leave_schedule')['fields']['jenis']['options'] ?? []));
    }

    /** @return array{0: array<string, array>, 1: array<string, array>} the penalty items and the base items (active) */
    private function items(): array
    {
        $penalty = $base = [];
        foreach ($this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->orderBy('record_key')->get(['record_key', 'name', 'data']) as $m) {
            $d = json_decode((string) $m->data, true) ?: [];
            $row = ['code' => (string) $m->record_key, 'name' => (string) ($m->name ?: ($d['nama'] ?? '')), 'iod' => (string) ($d['iod'] ?? '')];
            $sys = (string) ($d['sistem'] ?? '');
            if ($sys === PayrollData::ATTENDANCE_PENALTY && $row['iod'] === 'Deduction' && ($d['value_type'] ?? '') !== 'Monthly') {
                $penalty[$row['code']] = $row;
            } elseif ($row['iod'] === 'Income' && ($sys === '' || in_array($row['code'], config('hris.basic_items'), true))) {
                $base[$row['code']] = $row;
            }
        }

        return [$penalty, $base];
    }

    private function may(Request $request, ?string $button = null): void
    {
        $m = $this->schema->menus(self::MENU);
        $this->allow($request, self::MENU, $m[$button === null ? 'open' : 'edit'], $button);
    }
}

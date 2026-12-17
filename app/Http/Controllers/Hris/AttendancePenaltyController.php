<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\PayrollMonthLock;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\TimeManagement\AttendanceStatus;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Time Management › Attendance Penalty (the user, 14-12-2026): the deduction of an approved unpaid permission of ESS
 * ("Izin Potong Upah"). A row: the attendance code (the ESS attendance code master, re-UAT 14-12-2026: not the leave type, so
 * WFH and Izin tugas kuliah can differ; kept in the column leave_type), the salary item (a Deduction item calculated by another
 * module = Attendance Penalty), the amount basis per day, active and the effective date.
 * - Base item / days per month: the amount of the item for the employee (the basic salary or an item of the salary package of
 *   the month) divided by the divisor of the row (findings A2-24, 16-12-2026: user-defined, e.g. 25; an old row without one
 *   keeps Payroll Policy > Attendance penalty divisor), the same for every employee whatever their working days.
 * - Fixed amount per day.
 * Add takes many attendance codes at once for one salary item and rule (one row each). Daily Wages Calculation counts the codes
 * in the daily cut-off period (a code of an approved ESS request by the date of its last approval) and saves the deduction; the
 * payroll of the month takes only that result (DailyWages, findings A2-25). One row per code, item and effective date. A change
 * from a processed or posted payroll month is refused.
 */
class AttendancePenaltyController extends HrisController
{
    public const MENU = '/attendance_penalty';

    public const ITEM = 'Base item / days per month';

    public const FIXED = 'Fixed amount per day';

    public const BASES = [self::ITEM, self::FIXED];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private AttendanceStatus $status)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $this->may($request);
        [$penalty, $base] = $this->items();
        $codes = $this->status->essCodes();
        $rows = $this->db()->table('attendance_penalties')->orderBy('leave_type')->orderBy('item_code')->orderByDesc('effective_from')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'attendance_code' => $r->leave_type, 'attendance_name' => $codes[$r->leave_type]['name'] ?? '', 'item_code' => $r->item_code, 'basis' => $r->basis, 'base_item_code' => $r->base_item_code,
                'amount' => $r->amount === null ? null : (string) $r->amount, 'divisor' => $r->basis === self::ITEM ? self::num($r->divisor ?? self::divisor()) : null,
                'effective_from' => substr((string) $r->effective_from, 0, 10), 'active' => (bool) $r->is_active,
                'version' => (int) $r->version, 'updated_at' => $r->updated_at])->all();

        return $this->ok(['rows' => $rows, 'codes' => array_values(array_map(fn ($c) => ['code' => $c['code'], 'name' => $c['name']], $codes)), 'items' => array_values($penalty),
            'base_items' => array_values($base), 'bases' => self::BASES, 'divisor' => self::divisor(), 'ess_error' => $this->status->essError]);
    }

    /**
     * Add: one row per chosen attendance code (attendance_codes, findings A2-24: one salary item and rule for many codes at once),
     * all or nothing. Edit (id): the one row (attendance_code). The divisor of the base item is given per row (A2-24).
     */
    public function save(Request $request)
    {
        $v = $request->validate(['id' => ['nullable', 'integer', 'min:1'], 'version' => ['nullable', 'integer', 'min:1'], 'attendance_code' => ['nullable', 'string', 'max:50'],
            'attendance_codes' => ['nullable', 'array', 'max:200'], 'attendance_codes.*' => ['string', 'max:50', 'distinct'],
            'item_code' => ['required', 'string', 'max:50'], 'basis' => ['required', 'in:'.implode(',', self::BASES)], 'base_item_code' => ['nullable', 'string', 'max:50'],
            'divisor' => ['nullable', 'numeric', 'gt:0', 'max:999.99', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'], 'active' => ['required', 'boolean'], 'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01']]);
        $this->may($request, 'Edit');
        $me = $this->user($request);
        [$penalty, $base] = $this->items();
        $errors = [];
        $list = ! empty($v['id']) ? [(string) ($v['attendance_code'] ?? '')] : array_values(array_filter(array_map('strval', $v['attendance_codes'] ?? [$v['attendance_code'] ?? ''])));
        $codes = $this->status->essCodes();
        $field = ! empty($v['id']) || ! isset($v['attendance_codes']) ? 'attendance_code' : 'attendance_codes';
        if (! $codes) {
            $errors[$field] = ['The ESS attendance codes cannot be read now, so nothing was saved. Try again later.'];
        } elseif (! array_filter($list)) {
            $errors[$field] = ['Choose at least one attendance code.'];
        } elseif ($bad = array_values(array_filter($list, fn ($c) => ! isset($codes[$c])))) {
            $errors[$field] = ['Choose attendance codes of the list ('.implode(', ', $bad).' is not).'];
        }
        if (! isset($penalty[$v['item_code']])) {
            $errors['item_code'] = ['Choose an active Deduction item with Calculated by another module = Attendance Penalty (not Monthly).'];
        }
        if ($v['basis'] === self::ITEM && ! isset($base[(string) ($v['base_item_code'] ?? '')])) {
            $errors['base_item_code'] = ['Choose the base item.'];
        }
        if ($v['basis'] === self::ITEM && ($v['divisor'] ?? null) === null) {
            $errors['divisor'] = ['Give the number the base item is divided by (e.g. 25 days).'];
        }
        if ($v['basis'] === self::FIXED && ($v['amount'] ?? null) === null) {
            $errors['amount'] = ['Give the amount per day.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $values = ['item_code' => $v['item_code'], 'basis' => $v['basis'],
            'base_item_code' => $v['basis'] === self::ITEM ? $v['base_item_code'] : null, 'divisor' => $v['basis'] === self::ITEM ? (string) $v['divisor'] : null,
            'amount' => $v['basis'] === self::FIXED ? (string) $v['amount'] : null, 'effective_from' => $v['effective_from'], 'is_active' => (bool) $v['active']];

        return $this->ok($this->atomic(function () use ($v, $values, $list, $field, $me) {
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
            $taken = $db->table('attendance_penalties')->whereIn('leave_type', $list)->where('item_code', $values['item_code'])
                ->where('effective_from', $values['effective_from'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->pluck('leave_type')->all();
            if ($taken) {
                throw ValidationException::withMessages([$old || count($list) === 1 ? 'effective_from' : $field => ['This salary item already has a row from this effective date for '
                    .implode(', ', $taken).'. Edit that row.']]);
            }
            // a processed or posted payroll keeps the data it used: the first date the change touches
            $from = $old ? min(substr((string) $old->effective_from, 0, 10), $values['effective_from']) : $values['effective_from'];
            $lock = app(PayrollMonthLock::class);
            if ($why = $lock->message($lock->everyone(substr($from, 0, 7)), 'change the attendance penalty', true)) {
                throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
            }
            $ids = [];
            foreach ($list as $code) {
                $row = ['leave_type' => $code] + $values;
                if ($old) {
                    $db->table('attendance_penalties')->where('id', $old->id)->update($row + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
                    $ids[] = (int) $old->id;
                } else {
                    $ids[] = (int) $db->table('attendance_penalties')->insertGetId($row + ['created_at' => $now, 'created_by' => $me->id, 'updated_at' => $now, 'updated_by' => $me->id]);
                }
                $this->audit->add(['action' => $old ? 'Edit' : 'Add', 'route' => self::MENU, 'record' => $code.' / '.$values['item_code'].' / '.$values['effective_from'],
                    'before' => $old ? array_intersect_key((array) $old, $row) : null, 'after' => $row], $me);
            }

            return ['id' => $ids[0], 'ids' => $ids, 'saved' => true];
        }));
    }

    private static function num(mixed $n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    }

    /** Payroll Policy > Attendance penalty divisor: the divisor of an old row saved without its own (default 25) */
    public static function divisor(): int
    {
        $pay = array_merge(config('hris.policy_default.pay'), array_filter(app(\App\Services\Hris\PolicyService::class)->get('pay'), fn ($x) => $x !== null && $x !== ''));

        return min(31, max(1, (int) ($pay['penalty_div'] ?? 25) ?: 25));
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

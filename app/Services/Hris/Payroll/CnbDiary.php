<?php

namespace App\Services\Hris\Payroll;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\PayrollMonthLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rules of the C&B Diary (concept of the user, UAT notes 16-12-2026):
 * - a record replaces the current data of its type from its effective date (CnbOverride for KPP, NPP and templates; the
 *   payroll for the salary items), and can be Extended and Closed like Salary by Schedule;
 * - a resignation ends it on the resign date; a PCN that changes its category asks Replace (end the day before the work
 *   location date) or keep (the C&B Diary wins);
 * - only salary items by criteria (the user, 17-12-2026); Prorate Yes = the month of the start or end is paid by the days on each side;
 * - the start is not before the start date of the employee nor before the last payroll month processed for the employee.
 */
final class CnbDiary
{
    public const COLLECTION = '/cnb_exception';

    public const CRITERIA = 'Items by Criteria';

    /** the line of "What the posting also changes" of a PCN (MovementModule::effects) per type */
    private const PCN_LABEL = ['KPP' => 'KPP', 'NPP BPJS TK' => 'BU BPJS TK (NPP)', 'NPP BPJS Kesehatan' => 'BU BPJS Kesehatan',
        'PPh 21 Template' => 'PPh 21 template', 'PPh Template' => 'PPh 21 template'];

    /** The salary item master of a code (active), or []. */
    public static function item(string $code): array
    {
        return $code === '' ? [] : (json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')
            ->where('record_key', $code)->where('status', 'Active')->value('data'), true) ?: []);
    }

    /**
     * The rules of a salary item record of the C&B Diary (the user, 17-12-2026): only a salary item by criteria, Not paid or Fixed
     * amount, with Prorate Yes or No (empty = No). The other types are KPP, NPP BPJS TK / Kesehatan and the PPh 21, BPJS TK and
     * BPJS Kesehatan templates (checkOverride). Items by schedule or calculated by the system saved before stay as they are, but no
     * new ones. Throws a validation error on the field.
     */
    public static function checkItem(array $data): void
    {
        $code = (string) ($data['code'] ?? '');
        $type = (string) ($data['type'] ?? '');
        $bad = fn (string $field, string $msg) => throw ValidationException::withMessages([$field => [$msg]]);
        if (! in_array($type, ['Not paid', 'Fixed amount'], true)) {
            $bad('type', 'Type: choose Not paid or Fixed amount for a salary item, or a KPP, NPP or template type with its Value.');
        }
        if ((string) (self::item($code)['metode'] ?? '') !== self::CRITERIA) {
            $bad('code', 'Salary Item: choose an active salary item by criteria (method Items by Criteria).');
        }
        if ($type === 'Fixed amount') {
            $v = trim((string) ($data['amount'] ?? ''));
            if ($v === '' || ! is_numeric($v) || (float) $v < 0) {
                $bad('amount', 'Amount: enter the amount (0 or more).');
            }
        }
        if (! in_array(trim((string) ($data['prorate'] ?? '')), ['', 'Yes', 'No'], true)) {
            $bad('prorate', 'Prorate: choose Yes or No.');
        }
    }

    /** KPP, NPP and templates: no item fields (Prorate is only for a salary item by criteria). */
    public static function checkOverride(array $data): void
    {
        if (trim((string) ($data['prorate'] ?? '')) !== '') {
            throw ValidationException::withMessages(['prorate' => ['Prorate: only for a salary item.']]);
        }
    }

    /**
     * The dates against the employee (the user, 16-12-2026): To not before From; From not before the start date of the
     * employee and not before the last payroll month processed for the employee. $old: the record before an edit (the start
     * month rule only when the start changes).
     */
    public static function checkEmployee(array $data, object $employee, ?array $old = null): void
    {
        $from = substr((string) ($data['from'] ?? ''), 0, 10);
        $to = substr((string) ($data['to'] ?? ''), 0, 10);
        if ($from === '') {
            return;
        }
        if ($to !== '' && $to < $from) {
            throw ValidationException::withMessages(['to' => ['To: not before From.']]);
        }
        // To is the last day of a month (the user, 17-12-2026); a To that the edit keeps is not checked again
        if ($to !== '' && ! self::monthEnd($to) && ($old === null || substr((string) ($old['to'] ?? ''), 0, 10) !== $to)) {
            throw ValidationException::withMessages(['to' => ['To: the last day of a month ('.date('t-m-Y', strtotime($to)).').']]);
        }
        $start = substr((string) ($employee->start_date ?: $employee->join_date), 0, 10);
        if ($start !== '' && $from < $start) {
            throw ValidationException::withMessages(['from' => ['From: not before the start date of the employee ('.date('d-m-Y', strtotime($start)).').']]);
        }
        if ($old !== null && substr((string) ($old['from'] ?? ''), 0, 10) === $from) {
            return;
        }
        $last = self::lastPayrollMonth((int) $employee->id);
        if ($last !== null && substr($from, 0, 7) < $last) {
            throw ValidationException::withMessages(['from' => ['From: not before the last payroll month processed for the employee ('.date('m-Y', strtotime($last.'-01')).').']]);
        }
    }

    /** Whether a date (YYYY-MM-DD) is the last day of its month. The automatic ends (resign date, PCN Replace) are not checked. */
    public static function monthEnd(string $date): bool
    {
        return $date !== '' && date('Y-m-t', strtotime($date)) === $date;
    }

    /** The last month with a salary result of the employee (processed or posted), YYYY-MM, or null. */
    public static function lastPayrollMonth(int $employee): ?string
    {
        $months = app(PayrollMonthLock::class)->employee($employee, '0000-01');

        return $months ? (string) array_key_last($months) : null;
    }

    /**
     * The C&B Diary records of employees in force on $date (Active, From on or before, To empty or on or after), with the
     * names of the item and the value. @return array<int, list<array>> employee id => records
     */
    public static function inForce(array $ids, string $date): array
    {
        if (! $ids) {
            return [];
        }
        $db = DB::connection('hris');
        $out = [];
        foreach (array_chunk($ids, 1000) as $part) {
            foreach (app(ModuleStore::class)->query(self::COLLECTION)->where('status', 'Active')->whereIn('employee_id', $part)->orderBy('id')->get() as $r) {
                $f = app(ModuleStore::class)->fields($r);
                $from = substr((string) ($f['from'] ?? ''), 0, 10);
                $to = substr((string) ($f['to'] ?? ''), 0, 10);
                $over = CnbOverride::TYPES[(string) ($f['type'] ?? '')] ?? null;
                // a KPP, NPP or template counts by months (CnbOverride)
                $a = $over ? substr($from, 0, 7).'-01' : $from;
                $b = $over && $to !== '' ? date('Y-m-t', strtotime(substr($to, 0, 7).'-01')) : $to;
                if ($from === '' || $a > $date || ($b !== '' && $b < $date)) {
                    continue;
                }
                $out[(int) $r->employee_id][] = self::view($r, $f, $over);
            }
        }
        $names = [];
        foreach ($out as &$list) {
            foreach ($list as &$x) {
                foreach ([['code', '/komponen_gaji', 'code_name'], ['value', $x['master'], 'value_name']] as [$k, $c, $n]) {
                    if ($x[$k] !== '' && $c !== null) {
                        $names[$c.'|'.$x[$k]] ??= (string) $db->table('master_records')->where('collection', $c)->where('record_key', $x[$k])->value('name');
                        $x[$n] = $names[$c.'|'.$x[$k]];
                    }
                }
            }
        }
        unset($list, $x);

        return $out;
    }

    private static function view(object $r, array $f, ?array $over): array
    {
        return ['id' => (int) $r->id, 'type' => (string) ($f['type'] ?? ''), 'code' => (string) ($f['code'] ?? ''), 'code_name' => '',
            'value' => $over ? (string) ($f['value'] ?? '') : '', 'value_name' => '', 'amount' => (string) ($f['amount'] ?? ''), 'prorate' => (string) ($f['prorate'] ?? ''),
            'from' => substr((string) ($f['from'] ?? ''), 0, 10), 'to' => substr((string) ($f['to'] ?? ''), 0, 10),
            'kind' => $over[0] ?? null, 'field' => $over[1] ?? null, 'master' => $over[2] ?? null];
    }

    /**
     * The record views of an assignment kind with the C&B Diary in force on $date (the user, 16-12-2026: the C&B Diary
     * replaces the current data shown in Display Personal Data Center, BPJS TK and BPJS Kesehatan membership and PPh-21
     * Employee Define): the record in force gets "cnb" with the field, the value and the period; the stored fields stay.
     *
     * @param  array<int|string, array>  $views  key => record view with effective_from, effective_to
     * @param  array<int|string, int>  $employees  key => employee id
     */
    public static function mark(string $kind, array $views, array $employees, string $date): array
    {
        if (! in_array($kind, array_column(CnbOverride::TYPES, 0), true)) {
            return $views;
        }
        $force = self::inForce(array_values(array_unique(array_map('intval', $employees))), $date);
        foreach ($views as $k => $v) {
            $from = (string) ($v['effective_from'] ?? '');
            $to = (string) ($v['effective_to'] ?? '');
            if (($from !== '' && $from > $date) || ($to !== '' && $to < $date)) {
                continue;
            }
            foreach ($force[(int) ($employees[$k] ?? 0)] ?? [] as $x) {
                if ($x['kind'] === $kind && $x['value'] !== '') {
                    $views[$k]['cnb'] = ['id' => $x['id'], 'type' => $x['type'], 'field' => $x['field'], 'value' => $x['value'], 'value_name' => $x['value_name'],
                        'mapped' => (string) ($v[$x['field']] ?? ''), 'from' => $x['from'], 'to' => $x['to']];
                }
            }
        }

        return $views;
    }

    /**
     * Current Salary with the C&B Diary of the month (the user, 16-12-2026): Not paid takes the item out, Fixed amount gives the
     * amount (an item of Salary by Schedule keeps the amount of its schedule). @param array<string, string> $items code => amount
     * @return array{0: array<string, string>, 1: array<string, array>} the items and the C&B Diary per item code
     */
    public static function package(int $employee, string $period, array $items): array
    {
        $marks = [];
        $date = date('Y-m-t', strtotime($period.'-01'));
        foreach (self::inForce([$employee], $date)[$employee] ?? [] as $x) {
            if ($x['kind'] !== null || $x['code'] === '') {
                continue;
            }
            $marks[$x['code']] = array_intersect_key($x, array_flip(['id', 'type', 'code_name', 'amount', 'prorate', 'from', 'to']));
            $schedule = (string) (self::item($x['code'])['metode'] ?? '') !== self::CRITERIA;
            if ($x['type'] === 'Not paid') {
                unset($items[$x['code']]);
            } elseif ($x['type'] === 'Fixed amount' && ! $schedule && (string) (self::item($x['code'])['iod'] ?? '') !== 'Deduction') {
                $items[$x['code']] = Q::text(Q::n($x['amount'] === '' ? 0 : $x['amount']));
            }
        }

        return [$items, $marks];
    }

    /**
     * A posted termination ends the C&B Diary on the resign date (the user, 16-12-2026); a record that starts after it becomes
     * Inactive. @return list<array{0:int, 1:string, 2:string}> id, the To and the status before (for the unposting)
     */
    public static function endOnResign(int $employee, string $date, object $user): array
    {
        $undo = [];
        foreach (app(ModuleStore::class)->query(self::COLLECTION)->where('employee_id', $employee)->where('status', 'Active')->orderBy('id')->lockForUpdate()->get() as $r) {
            $f = app(ModuleStore::class)->fields($r);
            $to = substr((string) ($f['to'] ?? ''), 0, 10);
            if ($to !== '' && $to <= $date) {
                continue;
            }
            $undo[] = self::setEnd($r, $f, $date, $user, 'Termination: ends on the resign date '.$date);
        }

        return $undo;
    }

    /** Puts the To and the status back (unposting of a termination or a PCN). */
    public static function restore(array $undo, object $user, string $why): void
    {
        $store = app(ModuleStore::class);
        foreach ($undo as [$id, $to, $status]) {
            $r = $store->query(self::COLLECTION)->where('id', $id)->lockForUpdate()->first();
            if (! $r) {
                continue;
            }
            $f = ['to' => $to] + $store->fields($r);
            DB::connection('hris')->table('module_records')->where('id', $r->id)->update($store->columns(self::COLLECTION, $r->record_key, [], $f)
                + ['status' => $status, 'version' => $r->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            app(AuditService::class)->add(['action' => 'Edit', 'route' => self::COLLECTION, 'record' => '#'.$r->id, 'detail' => $why.': To '.($to === '' ? 'open' : $to).' again'], $user);
        }
    }

    /** Ends a record on $to; a record that starts after $to becomes Inactive. @return array{0:int, 1:string, 2:string} */
    private static function setEnd(object $r, array $f, string $to, object $user, string $why): array
    {
        $store = app(ModuleStore::class);
        $old = [(int) $r->id, substr((string) ($f['to'] ?? ''), 0, 10), (string) $r->status];
        $status = substr((string) ($f['from'] ?? ''), 0, 10) > $to ? 'Inactive' : $r->status;
        DB::connection('hris')->table('module_records')->where('id', $r->id)->update($store->columns(self::COLLECTION, $r->record_key, [], ['to' => $to] + $f)
            + ['status' => $status, 'version' => $r->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        app(AuditService::class)->add(['action' => 'Edit', 'route' => self::COLLECTION, 'record' => '#'.$r->id,
            'detail' => $why.' (To was '.($old[1] === '' ? 'open' : $old[1]).')'.($status !== $r->status ? '; Inactive: it starts after that date' : '')], $user);

        return $old;
    }

    /**
     * Extend or Close of a record (like Salary by Schedule): Close ends it earlier (on or after From), Extend ends it later.
     * The months already processed for the employee are locked (PayrollMonthLock: from the day after the earlier end).
     */
    public static function changeEnd(object $r, string $action, string $to, object $user, string $reason): array
    {
        $store = app(ModuleStore::class);
        $f = $store->fields($r);
        $from = substr((string) ($f['from'] ?? ''), 0, 10);
        $now = substr((string) ($f['to'] ?? ''), 0, 10);
        if ($r->status !== 'Active') {
            throw new HrisStop(409, 'STATUS', 'Only an Active (posted) C&B Diary can be extended or closed.');
        }
        if (! self::monthEnd($to)) {
            throw ValidationException::withMessages(['to' => [($action === 'close' ? 'Close on' : 'Extend to').': the last day of a month ('.date('t-m-Y', strtotime($to)).').']]);
        }
        if ($action === 'close' && ($to < $from || ($now !== '' && $to >= $now))) {
            throw ValidationException::withMessages(['to' => [$to < $from ? 'Close on: not before From ('.date('d-m-Y', strtotime($from)).').'
                : 'Close on: before the current To ('.date('d-m-Y', strtotime($now)).'); a later date is Extend.']]);
        }
        if ($action === 'extend' && ($now === '' || $to <= $now)) {
            throw ValidationException::withMessages(['to' => [$now === '' ? 'This C&B Diary has no end, so it cannot be extended.' : 'Extend to: after the current To ('.date('d-m-Y', strtotime($now)).').']]);
        }
        app(PayrollMonthLock::class)->refuseModule(self::COLLECTION, (int) $r->employee_id, $f, ['to' => $to] + $f, $action === 'close' ? 'close this C&B Diary' : 'extend this C&B Diary');
        DB::connection('hris')->table('module_records')->where('id', $r->id)->update($store->columns(self::COLLECTION, $r->record_key, [], ['to' => $to] + $f)
            + ['version' => $r->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        app(AuditService::class)->add(['action' => $action === 'close' ? 'Close' : 'Extend', 'route' => self::COLLECTION, 'record' => '#'.$r->id,
            'detail' => ($action === 'close' ? 'Closed on ' : 'Extended to ').$to.' (To was '.($now === '' ? 'open' : $now).'): '.$reason], $user);

        return ['id' => (int) $r->id, 'to' => $to, 'was' => $now];
    }

    /**
     * The C&B Diary records that a PCN changes (the user, 16-12-2026): Active records that run on or after $date and whose
     * category the PCN changes: the KPP, the BU BPJS TK / Kesehatan, the PPh 21 template (memberships of the effects), or the
     * salary item (Salary by Criteria or Salary by Schedule of the effects). @param array $effects MovementModule::effects
     */
    public static function pcnConflicts(int $employee, string $date, array $effects): array
    {
        $labels = [];
        foreach ($effects['memberships'] ?? [] as $m) {
            if (($m['note'] ?? '') !== 'stays') {
                $labels[$m['label']] = $m['to'] ?? '';
            }
        }
        $items = array_flip(array_column($effects['criteria'] ?? [], 'code'));
        foreach (['add', 'close', 'cancel'] as $k) {
            foreach ($effects['schedule'][$k] ?? [] as $s) {
                $items[$s['code']] = true;
            }
        }
        if (! $labels && ! $items) {
            return [];
        }
        $out = [];
        $store = app(ModuleStore::class);
        foreach ($store->query(self::COLLECTION)->where('employee_id', $employee)->where('status', 'Active')->orderBy('id')->get() as $r) {
            $f = $store->fields($r);
            $over = CnbOverride::TYPES[(string) ($f['type'] ?? '')] ?? null;
            $to = substr((string) ($f['to'] ?? ''), 0, 10);
            if (($to !== '' && ($over ? date('Y-m-t', strtotime(substr($to, 0, 7).'-01')) : $to) < $date)) {
                continue;
            }
            $label = self::PCN_LABEL[(string) ($f['type'] ?? '')] ?? null;
            $hit = $over ? ($label !== null && isset($labels[$label])) : isset($items[(string) ($f['code'] ?? '')]);
            if ($hit) {
                $x = self::view($r, $f, $over);
                $x['code_name'] = $x['code'] === '' ? '' : (string) DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', $x['code'])->value('name');
                $x['value_name'] = $x['value'] === '' || $x['master'] === null ? '' : (string) DB::connection('hris')->table('master_records')->where('collection', $x['master'])->where('record_key', $x['value'])->value('name');
                $x['pcn_to'] = $over ? ($labels[$label] ?? '') : '';
                unset($x['master'], $x['field'], $x['kind']);
                $out[] = $x;
            }
        }

        return $out;
    }

    /** "12:Yes;15:No" → [12 => 'Yes', 15 => 'No'] */
    public static function choices(string $v): array
    {
        $out = [];
        foreach (preg_split('/[;,]/', $v) ?: [] as $part) {
            if (preg_match('/^\s*#?(\d+)\s*[:=]\s*(Yes|No)\s*$/i', $part, $m)) {
                $out[(int) $m[1]] = ucfirst(strtolower($m[2]));
            }
        }

        return $out;
    }

    /** The PCN date from which the C&B Diary is replaced: the work location date of the PCN, else its effective date. */
    public static function pcnDate(array $data): string
    {
        return (string) (($data['tanggal_awal_lokasi_fisik'] ?? '') !== '' ? $data['tanggal_awal_lokasi_fisik'] : $data['tanggal_efektif']);
    }

    /** The problem of a PCN whose C&B Diary choice is missing, or null. */
    public static function pcnProblem(array $conflicts, string $choice): ?string
    {
        $c = self::choices($choice);
        $open = array_filter($conflicts, fn ($x) => ! isset($c[$x['id']]));
        if (! $open) {
            return null;
        }

        return 'The employee has a C&B Diary exception that this PCN changes ('.implode('; ', array_map(fn ($x) => '#'.$x['id'].' '.$x['type']
            .($x['code'] !== '' ? ' '.$x['code'] : '').($x['value'] !== '' ? ' '.$x['value'] : '').' from '.date('d-m-Y', strtotime($x['from'])), $open))
            .'). Choose for each: Replace = Yes (the C&B Diary ends the day before the work location date of the PCN) or No (the C&B Diary stays and the PCN change of that type is not used).';
    }

    /**
     * Posting a PCN: each C&B Diary with Replace = Yes ends the day before the work location date of the PCN (Inactive when it
     * starts later); No keeps it (it wins over the PCN). @return list<array> undo
     */
    public static function pcnApply(int $employee, array $data, object $user, string $number): array
    {
        $yes = array_keys(array_filter(self::choices((string) ($data['cnb_replace'] ?? '')), fn ($v) => $v === 'Yes'));
        if (! $yes) {
            return [];
        }
        $end = date('Y-m-d', strtotime(self::pcnDate($data).' -1 day'));
        $undo = [];
        $store = app(ModuleStore::class);
        foreach ($store->query(self::COLLECTION)->where('employee_id', $employee)->where('status', 'Active')->whereIn('id', $yes)->orderBy('id')->lockForUpdate()->get() as $r) {
            $f = $store->fields($r);
            $to = substr((string) ($f['to'] ?? ''), 0, 10);
            if ($to !== '' && $to <= $end) {
                continue;
            }
            $undo[] = self::setEnd($r, $f, $end, $user, 'Replaced by PCN '.$number);
        }

        return $undo;
    }
}

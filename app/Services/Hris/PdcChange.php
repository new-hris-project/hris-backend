<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every save of Personal Data Center is a Personal Data Change (the user, 11-12-2026: "di PDC untuk seluruh edit ataupun
 * penambahan hrs ada approval"). An edit of the employee fields or an addition, edit or removal of a row of a list (identity
 * card, family, education, work experience, contacts, documents …) is kept as a request; the data changes only when the
 * request is approved and posted, with the rights of the menu Personal Data Change, and Unpost puts the old values back.
 * What changes through PCN, salary, termination, tax or BPJS stays outside: those fields are not in config/hris_employee.php.
 *
 * Items of a request: ['field' => '__employee', 'column', 'from', 'to'] and ['field' => '__detail', 'op' => add|edit|remove,
 * 'section', 'detail_id', 'version', 'data', 'label'] (+ 'posted' after posting: what Unpost needs).
 */
class PdcChange
{
    public const MENU = '/personal_data_change';

    public function __construct(private FieldRules $rules, private EmployeeDetails $details, private SensitiveData $sensitive)
    {
    }

    /**
     * A request with these items. One request per employee waits at a time: while it is Open, a save of any menu (Personal
     * Data Center, Bank Account, PTKP, tax, BPJS, BPJS family) is added to it, so one request can hold changes of several menus
     * (the user, 11-12-2026). The same field or row twice is refused; an Approved request takes no more changes.
     *
     * @return object the row: id, number
     */
    public function request(object $e, array $items, object $me, string $reason, string $effective, ?string $document = null): object
    {
        $db = DB::connection('hris');
        if (! $items) {
            throw ValidationException::withMessages(['changes' => ['Change at least one field.']]);
        }
        $wait = $db->table('personal_data_changes')->where('employee_id', $e->id)->whereIn('status', ['Open', 'Approved'])->lockForUpdate()->first();
        // a new row that is the same as a row of the waiting request or of this save (the user, 14-12-2026)
        $seen = [];
        if ($wait !== null) {
            foreach (json_decode((string) $this->sensitive->open('personal_data_change:'.$e->id, $wait->changes_encrypted), true) ?: [] as $c) {
                if (($k = $this->rowKey($c)) !== null) {
                    $seen[$k] = ': Personal Data Change '.$wait->number;
                }
            }
        }
        foreach ($items as $c) {
            if (($k = $this->rowKey($c)) !== null) {
                if (isset($seen[$k])) {
                    throw EmployeeDetails::sameError($c['section'], $seen[$k]);
                }
                $seen[$k] = ' in this change';
            }
        }
        if ($wait !== null && $wait->status === 'Approved') {
            throw new HrisStop(409, 'PENDING', "Personal Data Change {$wait->number} is approved and waits to be posted. A new change is possible after it is posted or canceled.");
        }
        if ($wait !== null) {
            $have = json_decode((string) $this->sensitive->open('personal_data_change:'.$e->id, $wait->changes_encrypted), true) ?: [];
            $keys = array_filter(array_map(fn ($c) => $this->key($c), $have));
            foreach ($items as $c) {
                if (($k = $this->key($c)) !== null && in_array($k, $keys, true)) {
                    throw new HrisStop(409, 'PENDING', "Personal Data Change {$wait->number} already changes this. Wait until it is posted, or cancel it first.");
                }
            }
            $db->table('personal_data_changes')->where('id', $wait->id)->update(['changes_encrypted' => $this->seal($e->id, array_merge($have, $items)),
                'document' => self::documents($wait->document, $document),
                'reason' => mb_substr($wait->reason.(str_contains($wait->reason, $reason) ? '' : ' '.$reason), 0, 1000), 'version' => $wait->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);

            return (object) ['id' => $wait->id, 'number' => $wait->number];
        }
        $now = HrisTime::now();
        $id = $db->table('personal_data_changes')->insertGetId(['number' => 'new-'.bin2hex(random_bytes(8)), 'employee_id' => $e->id, 'request_date' => HrisTime::today(),
            'effective_date' => $effective, 'reason' => $reason, 'document' => $document, 'changes_encrypted' => $this->seal($e->id, $items), 'created_at' => $now, 'created_by' => $me->id]);
        $number = sprintf('PDR/%s/%04d', substr(HrisTime::today(), 0, 4), $id);
        $db->table('personal_data_changes')->where('id', $id)->update(['number' => $number]);

        return (object) ['id' => $id, 'number' => $number];
    }

    /** The documents of a request in one column, "name · size · #id | name · size · #id"; a long list keeps only the ids. */
    public static function documents(?string ...$parts): ?string
    {
        $all = implode(' | ', array_filter($parts, fn ($p) => $p !== null && $p !== ''));
        if (mb_strlen($all) > 255) {
            $all = mb_substr(implode(' | ', array_map(fn ($p) => preg_match('/#\d+$/', $p, $m) ? 'file · '.$m[0] : $p, explode(' | ', $all))), 0, 255);
        }

        return $all === '' ? null : $all;
    }

    /** The key of the row an item adds or changes (EmployeeDetails::SAME), null for other items. */
    private function rowKey(array $c): ?string
    {
        if (($c['field'] ?? '') !== '__detail' || $c['op'] === 'remove' || ! isset(EmployeeDetails::SAME[$c['section']])) {
            return null;
        }
        $d = $c['detail_id'] ? DB::connection('hris')->table('employee_details')->where('id', $c['detail_id'])->first(['data', 'number_hash']) : null;

        return $this->details->sameKey($c['section'], array_merge($d ? (json_decode((string) $d->data, true) ?: []) : [], $c['data'] ?? []), $d?->number_hash);
    }

    /** What an item changes, to find the same change twice; null = always new (a new row). */
    private function key(array $c): ?string
    {
        return match ($c['field']) {
            '__employee' => 'e:'.$c['column'],
            '__detail' => $c['detail_id'] ? 'd:'.$c['detail_id'] : null,
            // a new PTKP: one per request, as a PTKP changes once a year (the user, 15-12-2026)
            '__row' => $c['row_id'] ? 'r:'.$c['source'].':'.$c['kind'].':'.$c['row_id'] : (($c['kind'] ?? '') === 'PTKP' ? 'r:record:PTKP:new' : null),
            '__idcard' => 'c:'.($c['type'] ?? ''),
            default => 'e:'.(['nama' => 'full_name', 'jenis_kelamin' => 'gender', 'tempat_lahir' => 'birth_place', 'tanggal_lahir' => 'birth_date', 'kode_agama' => 'religion_code',
                'kode_status_pernikahan' => 'marital_status_code', 'kode_etnis' => 'ethnicity_code', 'kewarganegaraan' => 'nationality_code'][$c['field']] ?? $c['field']),
        };
    }

    /** The handler of a record of another menu. */
    private function rows(string $source): object
    {
        return app(['record' => \App\Http\Controllers\Hris\EmployeeRecordController::class, 'bpjs_family' => \App\Http\Controllers\Hris\BpjsFamilyController::class][$source]);
    }

    public function seal(int $employee, array $changes): string
    {
        return $this->sensitive->seal('personal_data_change:'.$employee, json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))['encrypted'];
    }

    /** The changed employee fields as items; checked like the form of Personal Data Center. */
    public function employeeItems(object $e, array $in): array
    {
        $fields = config('hris_employee.fields');
        $old = $this->current($e);
        $data = $this->rules->check($fields, $in, array_merge($old, ['tax_number' => $e->tax_number_encrypted]));
        if (array_key_exists('nationality_code', $data) || array_key_exists('is_foreign_worker', $data)) {
            $data['is_foreign_worker'] = Nationality::isForeign($data['nationality_code'] ?? '', ($data['is_foreign_worker'] ?? $old['is_foreign_worker']) === 'Yes') ? 'Yes' : 'No';
        }
        // KTP as NPWP = No: the employee has an own NPWP (e.g. an expatriate) that is filled (UAT 16-12-2026); checked when either changes
        $npwp0 = (string) ($this->sensitive->open('employee:tax_number', $e->tax_number_encrypted) ?? '');
        $npwp = array_key_exists('tax_number', $data) ? (string) $data['tax_number'] : $npwp0;
        if (($data['ktp_as_npwp'] ?? '') === 'No' && $npwp === '' && ($old['ktp_as_npwp'] !== 'No' || $npwp0 !== '')) {
            throw ValidationException::withMessages(['tax_number' => ['Fill the NPWP: KTP as NPWP is No.']]);
        }
        $items = [];
        foreach ($data as $k => $to) {
            $from = $k === 'tax_number' ? (string) ($this->sensitive->open('employee:tax_number', $e->tax_number_encrypted) ?? '') : (string) ($old[$k] ?? '');
            if ((string) $to !== $from) {
                $items[] = ['field' => '__employee', 'menu' => 'Personal Data Center', 'column' => $k, 'from' => $from, 'to' => (string) $to];
            }
        }

        return $items;
    }

    /**
     * A row of a list as an item: add (no row), edit or remove (a row of the employee). Checked like the form, including the
     * card number of another employee; nothing is written.
     */
    public function detailItem(object $e, string $op, string $section, ?object $d, array $in): array
    {
        $s = config('hris_employee.sections')[$section] ?? throw new HrisStop(422, 'SECTION', 'This part of the employee data is not known.');
        if ($op === 'remove') {
            if ($in) {
                throw new HrisStop(422, 'DATA', 'Do not change the data of a row that you remove.');
            }
            $data = json_decode($d->data ?? '{}', true) ?: [];
        } else {
            $old = $d ? (json_decode($d->data ?? '{}', true) ?: []) : [];
            $known = $d && isset($s['number']) ? [$s['number'] => $d->number_encrypted] + $old : $old;
            $data = $this->rules->check($s['fields'], $in, $known);
            $this->details->columns($e->id, $d?->id, $section, $data, $old, $d ? $this->numberOf($d) : null);
            $this->details->twin((int) $e->id, $d?->id, $section, array_merge($old, $data), $d?->number_hash);
        }

        return ['field' => '__detail', 'op' => $op, 'section' => $section, 'detail_id' => $d?->id, 'version' => $d?->version, 'data' => $data,
            'menu' => 'Personal Data Center', 'label' => $this->label($section, $op), 'from' => $d ? $this->summary($section, $d) : '', 'to' => $op === 'remove' ? '' : $this->summaryOf($section, $data, $d)];
    }

    /** The same checks again before Approve and Post: the masters, the rules and the other employees can have changed. */
    public function recheck(object $e, array $items): void
    {
        $fields = config('hris_employee.fields');
        foreach ($items as $c) {
            if ($c['field'] === '__employee') {
                $this->rules->check([$c['column'] => $fields[$c['column']]], [$c['column'] => $c['to']]);
            } elseif ($c['field'] === '__row') {
                $this->rows($c['source'])->pdcItem($e, $c['kind'], $c['op'], $c['row_id'], $c['version'], $c['data']);
            } elseif ($c['field'] === '__detail' && $c['op'] !== 'remove') {
                $s = config('hris_employee.sections')[$c['section']];
                $d = $c['detail_id'] ? DB::connection('hris')->table('employee_details')->where('id', $c['detail_id'])->first() : null;
                $old = $d ? (json_decode($d->data ?? '{}', true) ?: []) : [];
                // only what the request changes is checked, as on the form
                $in = array_filter($c['data'], fn ($v, $k) => ! array_key_exists($k, $old) || (string) $old[$k] !== (string) $v || ! empty($s['fields'][$k]['secret']), ARRAY_FILTER_USE_BOTH);
                $known = $d && isset($s['number']) ? [$s['number'] => $d->number_encrypted] + $old : $old;
                $data = $this->rules->check($s['fields'], $in, $known);
                $this->details->columns($e->id, $d?->id, $c['section'], $data, $old, $d ? $this->numberOf($d) : null);
                $this->details->twin((int) $e->id, $d?->id, $c['section'], array_merge($old, $c['data']), $d?->number_hash);
            }
        }
    }

    /**
     * Posts or takes back the items (other kinds are done by the caller). Data that was changed in another way since the
     * request is not overwritten. Returns the items with what Unpost needs.
     */
    public function apply(object $e, array $items, bool $post, object $me): array
    {
        $now = HrisTime::now();
        $set = [];
        foreach ($items as $i => $c) {
            if ($c['field'] === '__employee') {
                [$was, $new] = $post ? [$c['from'], $c['to']] : [$c['to'], $c['from']];
                $cur = $c['column'] === 'tax_number' ? (string) ($this->sensitive->open('employee:tax_number', $e->tax_number_encrypted) ?? '') : (string) ($this->current($e)[$c['column']] ?? '');
                if ($cur !== (string) $was) {
                    throw new HrisStop(409, 'CHANGED', 'The employee data was changed in another way. Make a new request.');
                }
                if ($c['column'] === 'tax_number') {
                    $set += $this->details->sealed('tax_number', 'employee:tax_number', $new === '' ? null : $new);
                } else {
                    $set[$c['column']] = in_array($c['column'], ['is_foreign_worker', 'ktp_as_npwp'], true) ? ($new === 'Yes') : ($new === '' ? null : $new);
                }

                continue;
            }
            if ($c['field'] === '__row') {
                $items[$i] = $this->rows($c['source'])->pdcApply($e, $c, $post, $me);

                continue;
            }
            if ($c['field'] !== '__detail') {
                continue;
            }
            $items[$i] = $post ? $this->postDetail($e, $c, $me, $now) : $this->unpostDetail($e, $c, $me, $now);
        }
        // a payroll field (birth date, religion, nationality) waits while a month is processed and not posted (findings 11-12-2026)
        if (array_intersect(array_keys($set), PayrollMonthLock::EMPLOYEE_FIELDS)) {
            app(PayrollMonthLock::class)->refuseEmployeeUndated((int) $e->id, ($post ? 'post' : 'unpost').' this request');
        }
        if ($set) {
            DB::connection('hris')->table('employees')->where('id', $e->id)->update($set + ['version' => DB::raw('version + 1'), 'updated_at' => $now, 'updated_by' => $me->id]);
        }

        return $items;
    }

    /** The values of an item for the screens; a protected number is shown masked. */
    public function shown(array $c): array
    {
        if ($c['field'] === '__employee') {
            $mask = fn ($v) => $c['column'] === 'tax_number' && $v !== '' ? SensitiveData::mask(self::last4($v), true) : $v;

            $names = ['full_name' => 'Full Name', 'birth_place' => 'Place of Birth', 'birth_date' => 'Date of Birth', 'marital_status_code' => 'Marital Status', 'religion_code' => 'Religion',
                'ethnicity_code' => 'Ethnicity', 'nationality_code' => 'Nationality', 'is_foreign_worker' => 'Foreign Labour', 'phone_1' => 'Self Phone Number', 'phone_2' => 'Work Phone Number',
                'home_phone' => 'Home Phone', 'id_card_address' => 'KTP Address', 'domicile_address' => 'Domicile Address', 'tax_number' => 'NPWP', 'ktp_as_npwp' => 'KTP as NPWP', 'previous_employee_no' => 'Previous Employee ID'];

            return ['field' => $c['column'], 'menu' => $c['menu'] ?? 'Personal Data Center', 'label' => $names[$c['column']] ?? ucfirst(str_replace('_', ' ', $c['column'])), 'from' => $mask($c['from']), 'to' => $mask($c['to'])];
        }

        if ($c['field'] === '__row') {
            return ['field' => '__row', 'menu' => $c['menu'], 'label' => $c['label'], 'kind' => $c['kind'], 'op' => $c['op'], 'from' => $c['from'], 'to' => $c['to']];
        }

        return ['field' => '__detail', 'menu' => $c['menu'] ?? 'Personal Data Center', 'label' => $c['label'], 'section' => $c['section'], 'op' => $c['op'], 'from' => $c['from'], 'to' => $c['to']];
    }

    private function postDetail(object $e, array $c, object $me, string $now): array
    {
        $db = DB::connection('hris');
        $s = config('hris_employee.sections')[$c['section']];
        if ($c['op'] === 'add') {
            $this->details->twin((int) $e->id, null, $c['section'], $c['data']);
            $cols = $this->details->columns($e->id, null, $c['section'], $c['data']);
            $last = $db->table('employee_details')->where('employee_id', $e->id)->where('section', $c['section'])->lockForUpdate()->max('sequence');
            $id = $db->table('employee_details')->insertGetId($cols + ['employee_id' => $e->id, 'section' => $c['section'], 'sequence' => (int) $last + 1, 'is_active' => true,
                'created_at' => $now, 'created_by' => $me->id]);

            return $c + ['posted' => ['id' => $id, 'version' => 1]];
        }
        $d = $db->table('employee_details')->where('employee_id', $e->id)->where('id', $c['detail_id'])->lockForUpdate()->first();
        if (! $d || (int) $d->version !== (int) $c['version'] || ! $d->is_active) {
            throw new HrisStop(409, 'CHANGED', 'This '.$this->label($c['section'], '').' row was changed in another way. Make a new request.');
        }
        $before = array_intersect_key((array) $d, array_flip(['name', 'type_code', 'date_from', 'date_to', 'data', 'number_encrypted', 'number_hash', 'number_last4', 'is_active']));
        if ($c['op'] === 'remove') {
            $save = ['is_active' => false];
        } else {
            $old = json_decode($d->data ?? '{}', true) ?: [];
            $this->details->twin((int) $e->id, (int) $d->id, $c['section'], array_merge($old, $c['data']), $d->number_hash);
            $save = $this->details->columns($e->id, $d->id, $c['section'], $c['data'], $old, isset($s['number']) ? $this->numberOf($d) : null) + ['is_active' => true];
        }
        $db->table('employee_details')->where('id', $d->id)->update($save + ['version' => $d->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);

        return $c + ['posted' => ['id' => $d->id, 'version' => $d->version + 1, 'before' => $before]];
    }

    private function unpostDetail(object $e, array $c, object $me, string $now): array
    {
        $db = DB::connection('hris');
        $p = $c['posted'] ?? throw new HrisStop(409, 'CHANGED', 'This request cannot be unposted.');
        $d = $db->table('employee_details')->where('employee_id', $e->id)->where('id', $p['id'])->lockForUpdate()->first();
        if (! $d || (int) $d->version !== (int) $p['version']) {
            throw new HrisStop(409, 'CHANGED', 'This '.$this->label($c['section'], '').' row was changed in another way after posting. It cannot be unposted.');
        }
        $back = $c['op'] === 'add' ? ['is_active' => false] : $p['before'];
        $db->table('employee_details')->where('id', $d->id)->update($back + ['version' => $d->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
        unset($c['posted']);

        return $c;
    }

    /** The employee fields as the form has them. */
    private function current(object $e): array
    {
        $old = array_map(fn ($v) => $v === null ? '' : (string) $v, array_intersect_key((array) $e, config('hris_employee.fields')));
        $old['is_foreign_worker'] = $e->is_foreign_worker ? 'Yes' : 'No';
        $old['ktp_as_npwp'] = ($e->ktp_as_npwp ?? false) ? 'Yes' : 'No';
        unset($old['tax_number']);

        return $old;
    }

    private function numberOf(object $d): array
    {
        return ['number_encrypted' => $d->number_encrypted, 'number_hash' => $d->number_hash, 'number_last4' => $d->number_last4];
    }

    private function label(string $section, string $op): string
    {
        $name = ['id_card' => 'Identity Card', 'job_experience' => 'Work Experience', 'emergency' => 'Emergency Contact', 'ex_organization' => 'Organization Experience',
            'other_attribute' => 'Other Attribute', 'other_status' => 'Other Status'][$section] ?? ucfirst(str_replace('_', ' ', $section));

        return trim($name.' '.['add' => '(new)', 'edit' => '(change)', 'remove' => '(removed)', '' => ''][$op]);
    }

    private function summary(string $section, object $d): string
    {
        return $this->summaryOf($section, json_decode($d->data ?? '{}', true) ?: [], $d, true);
    }

    /** The last 4 of a number as SensitiveData::seal keeps them: without separators; a short number shows nothing. */
    private static function last4(string $v): ?string
    {
        $n = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $v));

        return strlen($n) > 6 ? substr($n, -4) : null;
    }

    /** A short text of a row: its values, a protected number masked. */
    private function summaryOf(string $section, array $data, ?object $d, bool $saved = false): string
    {
        $s = config('hris_employee.sections')[$section];
        $out = [];
        foreach ($s['fields'] as $k => $f) {
            if (! empty($f['secret'])) {
                $last4 = array_key_exists($k, $data) && ! $saved ? self::last4((string) $data[$k]) : ($d->number_last4 ?? null);
                $has = (array_key_exists($k, $data) && ! $saved) ? $data[$k] !== '' : ($d && $d->number_encrypted !== null);
                if ($has) {
                    $out[] = SensitiveData::mask($last4, true);
                }

                continue;
            }
            if (($data[$k] ?? '') !== '' && $k !== 'file') {
                $out[] = (string) $data[$k];
            }
        }

        return mb_substr(implode(' · ', $out), 0, 300);
    }
}

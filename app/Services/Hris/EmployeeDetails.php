<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The rules of the lists of an employee (family, education, cards …). Used by Personal Data Center and New Employee. */
class EmployeeDetails
{
    public function __construct(private SensitiveData $sensitive)
    {
    }

    /**
     * The same row twice (the user, 14-12-2026): the fields that make a row the same (compared without case and spaces),
     * with the label of the message. A card compares its type and number.
     */
    public const SAME = [
        'family' => [['nama', 'tgl'], 'Name and Date of Birth'],
        'education' => [['jenjang', 'inst'], 'Level and Institution'],
        'job_experience' => [['pers', 'mulai'], 'Company and Start Date'],
        'emergency' => [['nama', 'telp'], 'Name and Phone'],
        'id_card' => [['tipe', 'no'], 'Card Type and Number'],
    ];

    /**
     * The key of a row for SAME, or null when the list has none or a key field is empty. $hash: the number of a saved card
     * (number_hash) when the data has no number.
     */
    public function sameKey(string $section, array $data, ?string $hash = null): ?string
    {
        $keys = self::SAME[$section][0] ?? null;
        if ($keys === null) {
            return null;
        }
        $out = [];
        foreach ($keys as $k) {
            if ($section === 'id_card' && $k === 'no') {
                $no = trim((string) ($data['no'] ?? ''));
                $out[] = $no !== '' ? $this->sensitive->hash('employee:id_card', $no) : (string) $hash;
            } else {
                $out[] = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($data[$k] ?? ''))) ?? '');
            }
            if (end($out) === '') {
                return null;
            }
        }

        return $section.'|'.implode('|', $out);
    }

    /** The message of a row that is the same as another, on the first field of its key. */
    public static function sameError(string $section, string $where): ValidationException
    {
        return ValidationException::withMessages([self::SAME[$section][0][0] => ['The same row already exists ('.self::SAME[$section][1].$where.'). Change that row instead.']]);
    }

    /** Refuses a row that is the same as another active row of the employee (the row itself does not count). */
    public function twin(int $employee, ?int $rowId, string $section, array $data, ?string $hash = null): void
    {
        $key = $employee > 0 ? $this->sameKey($section, $data, $hash) : null;
        if ($key === null) {
            return;
        }
        $rows = DB::connection('hris')->table('employee_details')->where('employee_id', $employee)->where('section', $section)->where('is_active', true)
            ->when($rowId, fn ($q) => $q->where('id', '<>', $rowId))->lockForUpdate()->get(['data', 'number_hash']);
        foreach ($rows as $x) {
            if ($this->sameKey($section, json_decode((string) $x->data, true) ?: [], $x->number_hash) === $key) {
                throw self::sameError($section, '');
            }
        }
    }

    /**
     * The columns of employee_details for checked data. Employee 0 is a candidate who is not an employee yet.
     *
     * @param  ?array{number_encrypted:?string, number_hash:?string, number_last4:?string}  $keep  the number that stays when no new number was sent
     */
    public function columns(int $employee, ?int $rowId, string $section, array $data, array $old = [], ?array $keep = null): array
    {
        $s = config('hris_employee.sections')[$section];
        $get = fn (string $k) => isset($s[$k]) && ($data[$s[$k]] ?? '') !== '' ? $data[$s[$k]] : null;
        $from = $get('from');
        $to = $get('to');
        if ($section === 'id_card') {
            $this->card($data, $old);
        }
        if ($from !== null && $to !== null && $to < $from) {
            throw ValidationException::withMessages([$s['to'] => ['The end date is before the start date.']]);
        }
        $cols = [];
        if (isset($s['number'])) {
            $sent = array_key_exists($s['number'], $data);
            $cols = $sent ? $this->sealed('number', 'employee:'.$section, $data[$s['number']]) : ($keep ?? []);
            // the number itself is never kept in the data column
            unset($data[$s['number']], $old[$s['number']]);
            $hash = $cols['number_hash'] ?? null;
            if ($section === 'id_card' && $hash !== null && ! preg_match(config('hris_employee.shared_card'), $data['tipe'])) {
                $this->onlyOwner($employee, $data['tipe'], $hash, $sent);
            }
        }
        if ($employee > 0 && isset($s['single']) && ($data[$s['single'][0]] ?? '') === $s['single'][1]) {
            $this->onlyOne($employee, $rowId, $section, $s['single'][0], $s['single'][1]);
        }

        return $cols + ['name' => $get('name'), 'type_code' => $get('type'), 'date_from' => $from, 'date_to' => $to,
            'data' => json_encode(array_merge($old, $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    /**
     * Why a card number does not fit its type, or null (UAT New Employee, 11-12-2026). The number of digits comes from the
     * master Identity Card Type (0 = free); without it a KTP has 16 digits. No spaces and no symbols in any number.
     */
    public function cardProblem(string $type, string $no): ?string
    {
        $m = DB::connection('hris')->table('master_records')->where('collection', '/id_card_type')->where(fn ($q) => $q->where('name', $type)->orWhere('record_key', $type))->value('data');
        $set = json_decode((string) $m, true) ?: [];
        $digits = array_key_exists('digits', $set) ? (int) $set['digits'] : (preg_match('/^KTP/i', $type) ? 16 : 0);
        if ($digits > 0) {
            return preg_match('/^\d{'.$digits.'}$/', $no) ? null : "$type: use exactly $digits digits, without spaces or symbols.";
        }

        return preg_match('/^[A-Za-z0-9]{1,50}$/', $no) ? null : "$type: use letters and digits only, without spaces or symbols.";
    }

    /** The number of a card fits its type; Valid Until is after the Issue Date. Only what was sent or changed is checked. */
    private function card(array $data, array $old): void
    {
        $errors = [];
        $no = trim((string) ($data['no'] ?? ''));
        if (array_key_exists('no', $data) && $no !== '' && ($why = $this->cardProblem((string) ($data['tipe'] ?? ''), $no)) !== null) {
            $errors['no'] = [$why];
        }
        $from = (string) ($data['terbit'] ?? '');
        $to = (string) ($data['exp'] ?? '');
        $changed = ($old['terbit'] ?? '') !== $from || ($old['exp'] ?? '') !== $to;
        if ($from !== '' && $to !== '' && $to <= $from && $changed) {
            $errors['exp'] = ['Valid Until must be after the Issue Date.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function sealed(string $column, string $purpose, ?string $value): array
    {
        $s = $this->sensitive->seal($purpose, $value);

        return [$column.'_encrypted' => $s['encrypted'], $column.'_hash' => $s['hash'], $column.'_last4' => $s['last4']];
    }

    /**
     * The cards of an upload that are already active cards of an employee, as the keys of $cards. The same rule as
     * onlyOwner, read before saving so the upload check can show it. It does not say who has the number.
     * "active": an active employee has it, or a former employee with another birth date than "birth" (refused, UAT 11-12-2026);
     * "taken": only a former employee with the same birth date has it (allowed: a rehire outside the rehire module).
     *
     * @param  array<array{tipe?:string, no?:string, birth?:string}>  $cards
     */
    public function takenCards(array $cards): array
    {
        $want = [];
        foreach ($cards as $i => $c) {
            $t = trim((string) ($c['tipe'] ?? ''));
            $no = trim((string) ($c['no'] ?? ''));
            if ($t !== '' && $no !== '' && ! preg_match(config('hris_employee.shared_card'), $t)) {
                $want[$i] = [$this->sensitive->hash('employee:id_card', $no), mb_strtolower($t)];
            }
        }
        $out = ['taken' => [], 'active' => [], 'blocked' => []];
        if (! $want) {
            return $out;
        }
        $have = [];
        foreach (DB::connection('hris')->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')->where('d.section', 'id_card')->where('d.is_active', true)
            ->whereIn('d.number_hash', array_values(array_unique(array_column($want, 0))))->get(['d.number_hash', 'd.type_code', 'e.employment_status', 'e.birth_date']) as $x) {
            $have[$x->number_hash.'|'.mb_strtolower((string) $x->type_code)][] = $x;
        }
        $black = $this->blacklist();
        foreach ($want as $i => $w) {
            if (in_array($w[0], $black, true)) {
                $out['blocked'][] = $i;
            }
            $birth = trim((string) ($cards[$i]['birth'] ?? ''));
            if (isset($have[$w[0].'|'.$w[1]])) {
                $refused = collect($have[$w[0].'|'.$w[1]])->contains(fn ($x) => $x->employment_status === 'Active' || ($birth !== '' && (string) $x->birth_date !== $birth));
                $out[$refused ? 'active' : 'taken'][] = $i;
            }
        }

        return $out;
    }

    /**
     * A card number of a blacklisted candidate stops the save. A new number of an employee (Personal Data Center) is also
     * refused when another employee has it (the user, 11-12-2026; this replaces the warning of 02-12-2026); see otherOwner.
     * A New Employee (employee 0) is checked by NewEmployeeService, which knows the birth date.
     */
    private function onlyOwner(int $employee, string $type, string $hash, bool $sent = true): void
    {
        if (in_array($hash, $this->blacklist(), true)) {
            throw ValidationException::withMessages(['no' => ['This number belongs to a blacklisted candidate.']]);
        }
        if ($employee > 0 && $sent && ($why = $this->otherOwner($employee, $type, $hash)) !== null) {
            throw ValidationException::withMessages(['no' => [$why]]);
        }
    }

    /**
     * Why another employee's card stops this number, or null (the user, 11-12-2026, the same rule as New Employee): an active
     * employee with the same type and number is refused; a former employee only when the birth date is not the same (the
     * same birth date can be a rehire done outside the rehire module). The employee's own cards never count. It does not
     * say who has the number. A family card is shared and never counts.
     */
    public function otherOwner(int $employee, string $type, string $hash): ?string
    {
        if (preg_match(config('hris_employee.shared_card'), $type)) {
            return null;
        }
        $birth = (string) DB::connection('hris')->table('employees')->where('id', $employee)->value('birth_date');
        foreach (DB::connection('hris')->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')->where('d.section', 'id_card')->where('d.is_active', true)
            ->where('d.number_hash', $hash)->where('d.employee_id', '<>', $employee)->get(['d.type_code', 'd.data', 'e.employment_status', 'e.birth_date']) as $x) {
            $t = (string) ($x->type_code ?? (json_decode((string) $x->data, true)['tipe'] ?? ''));
            if (mb_strtolower($t) !== mb_strtolower($type)) {
                continue;
            }
            if ($x->employment_status === 'Active') {
                return "$type: this number is used by another active employee.";
            }
            if ($birth === '' || (string) $x->birth_date !== $birth) {
                return "$type: this number is used by a former employee with another birth date.";
            }
        }

        return null;
    }

    /** @return string[] hashes of the identity numbers of blacklisted candidates */
    public function blacklist(): array
    {
        return array_values(array_filter(array_map(fn ($r) => trim((string) ($r->fields['id_number'] ?? '')) === '' ? null : $this->sensitive->hash('employee:id_card', (string) $r->fields['id_number']),
            array_filter(app(ModuleStore::class)->all('/recruitment_candidate_database'), fn ($r) => ($r->fields['pool'] ?? '') === 'Blacklist'))));
    }

    private function onlyOne(int $employee, ?int $rowId, string $section, string $field, string $value): void
    {
        $other = DB::connection('hris')->table('employee_details')->where('employee_id', $employee)->where('section', $section)->where('is_active', true)
            ->when($rowId, fn ($q) => $q->where('id', '<>', $rowId))->lockForUpdate()->get(['data'])
            ->contains(fn ($x) => (json_decode($x->data ?? '{}', true)[$field] ?? '') === $value);
        if ($other) {
            throw ValidationException::withMessages([$field => ['Another row already has this value. Change that row first.']]);
        }
    }
}

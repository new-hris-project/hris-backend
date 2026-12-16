<?php

namespace App\Services\Hris;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Checks the fields of a record against the schema and gives every value one fixed form. */
class FieldRules
{
    /**
     * A value that did not change is kept, also when its choice or code is not active any more: an old record can then
     * still be saved. A required field can never be empty.
     *
     * @param  array<string, array>  $fields
     * @param  array<string, mixed>  $old
     * @return array<string, string> all fields except the secret ones that were not sent
     *
     * @throws ValidationException
     */
    public function check(array $fields, array $in, array $old = []): array
    {
        $errors = [];
        foreach (array_diff(array_keys($in), array_keys($fields)) as $k) {
            $errors[$k][] = 'This field is not known.';
        }
        $out = [];
        foreach ($fields as $k => $f) {
            $secret = ! empty($f['secret']);
            if ($secret && ! array_key_exists($k, $in)) {
                if (! empty($f['required']) && empty($old[$k])) {
                    $errors[$k][] = 'This field is required.';
                }

                continue;
            }
            $v = array_key_exists($k, $in) ? $in[$k] : ($old[$k] ?? '');
            if (is_bool($v) || (is_array($v)) || is_object($v)) {
                $errors[$k][] = 'This value is not allowed.';

                continue;
            }
            $v = trim((string) $v);
            if ($v === '') {
                $out[$k] = '';
                if (! empty($f['required'])) {
                    $errors[$k][] = 'This field is required.';
                }

                continue;
            }
            if (! $secret && is_scalar($old[$k] ?? null) && (string) $old[$k] === $v) {
                $out[$k] = $v;

                continue;
            }
            [$value, $problem] = $this->value($f, $v);
            $problem ??= $this->limits($f, $value);
            $out[$k] = $value;
            if ($problem) {
                $errors[$k][] = $problem;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /** @return array{0:string, 1:?string} */
    private function value(array $f, string $v): array
    {
        switch ($f['type']) {
            case 'date':
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);

                return [$v, $d && $d->format('Y-m-d') === $v && $v >= '1900-01-01' && $v <= '9999-12-31' ? null : 'Use a date in the format YYYY-MM-DD.'];
            case 'money':
                return preg_match('/^\d{1,16}(\.\d{1,2})?$/', $v) ? [$this->decimal($v), null] : [$v, 'Use an amount of 0 or more, with at most 2 decimals.'];
            case 'num':
            case 'pct':
                return preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $v) ? [$this->decimal($v), null] : [$v, 'Use a number with at most 6 decimals.'];
            case 'bool':
                return [$v, in_array($v, ['Yes', 'No'], true) ? null : 'Use Yes or No.'];
            case 'email':
                return [$v, filter_var($v, FILTER_VALIDATE_EMAIL) && mb_strlen($v) <= 255 ? null : 'This is not an e-mail address.'];
            case 'sel':
                if (isset($f['options_from'])) {
                    // other words of the same value, e.g. the Yes of the migrated rows for Working
                    $v = (string) ($f['alias'][$v] ?? $v);
                    $name = $this->choice($f, $v);

                    // free: a value of the master becomes its name, any other words are kept (emergency relation, QA 08-12-2026)
                    return [$name ?? $v, $name !== null || ! empty($f['free']) ? null : 'Choose an active value from the master.'];
                }

                return [$v, in_array($v, $f['options'] ?? [], true) ? null : 'Choose one of the values in the list.'];
            case 'ref':
                $key = $this->record($f['ref'], 'record_key', $v);
                // a field that also takes the name of the value, e.g. the Wage Type of a Salary Item ("Upah" from an old screen or upload)
                if ($key === null && ! empty($f['by_name'])) {
                    $key = DB::connection('hris')->table('master_records')->where('collection', $f['ref'])->where('name', $v)->where('status', 'Active')->value('record_key');
                }

                return [$key ?? $v, $key !== null ? null : 'This code is not found or not active.'];
            case 'refs':
                // several codes of one master, comma separated (THR Setup religions, the user, 04-12-2026)
                $keys = [];
                foreach (array_unique(array_filter(array_map('trim', explode(',', $v)), fn ($x) => $x !== '')) as $one) {
                    $key = $this->record($f['ref'], 'record_key', $one);
                    if ($key === null) {
                        return [$v, "The code {$one} is not found or not active."];
                    }
                    $keys[] = $key;
                }

                return [implode(',', $keys), null];
            case 'emp':
                return [$v, DB::connection('hris')->table('employees')->where('employee_no', $v)->exists() ? null : 'This employee is not found.'];
            case 'items':
                return $this->items($v);
            case 'json':
                // a list of rows that a service of the collection checks (the recruitment forms and templates)
                return mb_strlen($v) <= 500000 && is_array(json_decode($v, true)) ? [$v, null] : [$v, 'This list is not readable.'];
            case 'image':
                // a picture kept as a data URI, e.g. the letterhead logo (/kop_surat, team Evan 14-12-2026): PNG, JPG or WebP, at most 300 KB
                if (! preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~', $v, $m) || ($bin = base64_decode($m[2], true)) === false) {
                    return [$v, 'Choose a PNG, JPG or WebP picture.'];
                }
                if (strlen($bin) > 300 * 1024) {
                    return [$v, 'The picture is larger than 300 KB.'];
                }
                $info = @getimagesizefromstring($bin);

                return [$v, $info && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true) ? null : 'This file is not a picture.'];
            case 'area':
                return [$v, mb_strlen($v) <= 20000 ? null : 'Use at most 20,000 characters.'];
            case 'text':
                return [$v, mb_strlen($v) <= 255 ? null : 'Use at most 255 characters.'];
            default:
                return [$v, 'This type of field is not supported.'];
        }
    }

    /** The extra limits of a field: max, pattern, past, future. */
    private function limits(array $f, string $v): ?string
    {
        return match (true) {
            isset($f['max']) && mb_strlen($v) > $f['max'] => 'Use at most '.$f['max'].' characters.',
            isset($f['pattern']) && preg_match($f['pattern'], $v) !== 1 => $f['message'],
            ! empty($f['past']) && $v > now(config('app.display_timezone', 'Asia/Jakarta'))->format('Y-m-d') => 'This date is in the future.',
            // a card that is still valid (UAT New Employee, 11-12-2026): Valid Until is later than today
            ! empty($f['future']) && $v <= now(config('app.display_timezone', 'Asia/Jakarta'))->format('Y-m-d') => 'Use a date later than today.',
            default => null,
        };
    }

    /** The value as it is written in the master, so "tech" is saved as "TECH". */
    private function record(string $collection, string $column, string $v): ?string
    {
        return DB::connection('hris')->table('master_records')->where('collection', $collection)->where($column, $v)->where('status', 'Active')->value($column);
    }

    /**
     * A choice that comes from a master. The code and the name can both be used; the name as it is written in the master is
     * saved. The name goes first. "not" leaves out records, for example the types that only the system uses.
     */
    private function choice(array $f, string $v): ?string
    {
        $rows = DB::connection('hris')->table('master_records')->where('collection', $f['options_from'])->where('status', 'Active')
            ->where(fn ($q) => $q->where('name', $v)->orWhere('record_key', $v))->whereNotNull('name')->get(['name', 'record_key', 'data'])
            ->reject(function ($r) use ($f) {
                $data = json_decode($r->data, true);
                foreach ($f['not'] ?? [] as $k => $x) {
                    if (($data[$k] ?? null) === $x) {
                        return true;
                    }
                }

                return false;
            });
        $byName = $rows->filter(fn ($r) => mb_strtolower($r->name) === mb_strtolower($v));

        return ($byName->first() ?? $rows->first())?->name;
    }

    /**
     * A list of salary items with their new amounts: {"I13":"250000"}. Sorted, with the amounts as exact decimals.
     *
     * @return array{0:string, 1:?string}
     */
    private function items(string $v): array
    {
        $bad = [$v, 'Use salary item codes with amounts of 0 or more, with at most 2 decimals.'];
        // as text, so an amount is never changed by a floating point number
        $list = json_decode(preg_replace('/(:\s*)(-?\d[\d.eE+-]*)(?=\s*[,}])/', '$1"$2"', $v) ?? '', false, 3);
        if (! $list instanceof \stdClass || count((array) $list) > 100) {
            return $bad;
        }
        $out = [];
        foreach ((array) $list as $code => $amount) {
            if (! preg_match('/^[A-Za-z0-9_.-]{1,50}$/', (string) $code) || ! is_string($amount) || ! preg_match('/^\d{1,16}(\.\d{1,2})?$/', $amount)) {
                return $bad;
            }
            $out[(string) $code] = $this->decimal($amount);
        }
        ksort($out, SORT_STRING);

        return [$out ? json_encode((object) $out, JSON_THROW_ON_ERROR) : '', null];
    }

    private function decimal(string $v): string
    {
        $negative = str_starts_with($v, '-');
        [$int, $dec] = array_pad(explode('.', ltrim($v, '-'), 2), 2, '');
        $int = ltrim($int, '0');
        $dec = rtrim($dec, '0');
        $out = ($int === '' ? '0' : $int).($dec === '' ? '' : '.'.$dec);

        return $negative && $out !== '0' ? '-'.$out : $out;
    }
}

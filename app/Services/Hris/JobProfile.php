<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Job Profile Criteria (the user, 15-12-2026: "kriteria untuk job profile itu user bisa define apa saja kriteria"): the job
 * profile of a job title (/posisi) is the list of the master /job_profile_criteria (code, name, section, input type, unit,
 * order), not a fixed list of fields. The values of a job title are kept in its field "criteria" as {"CODE": "value"} and
 * are checked by the input type of each criteria.
 *
 * The fixed fields of before (jd_purpose … js_gender) are the starting criteria (START, added by the migration of
 * 15-12-2026). Their old values stay where they are and are read as the value of that criteria until the job title is saved
 * again; the save writes them into "criteria" and empties the old fields, so no value is lost and none is shown twice.
 */
class JobProfile
{
    public const CRITERIA = '/job_profile_criteria';

    public const POSITION = '/posisi';

    /** the criteria, read once for named() */
    private ?array $all = null;

    public const SECTIONS = ['Job Description', 'Job Specification'];

    public const TYPES = ['Text', 'Long Text', 'Number', 'Yes/No', 'Choice list', 'Master list'];

    /**
     * The masters a "Master list" criteria can use (the user, 15-12-2026: "jika yang kita sudah ada master, pakai master kita"):
     * every HRIS master of the schema with a code and a name, not a list typed here. Lists of dates, of a company, of other
     * apps' setups and the links between masters (/trn_...) are left out, and so are the masters of payroll, tax, BPJS, loans
     * and the system (OTHER: the words of their codes and titles; the user, 15-12-2026: only people and job masters).
     * SchemaService gives these as the choices of the field master_list, so the form and the server offer the same list.
     *
     * @param  array<string, array>  $collections
     * @return string[]
     */
    public const OTHER = '~gaji|salary|pph|tax|kpp|bpjs|pinjaman|loan|bank|report|pcn|changes|award|pelanggaran|violation|peringatan|terminasi|termination|building|room|id_card|other_|family|kecamatan|district|rating|education_result~i';

    public static function masters(array $collections): array
    {
        $out = [];
        foreach ($collections as $name => $c) {
            $f = $c['fields'] ?? [];
            if ($name === self::CRITERIA || ($c['key'] ?? []) !== ['kode'] || ($c['name'] ?? null) !== 'nama' || ! empty($c['company'])
                || array_intersect(['start_date', 'tanggal_efektif', 'effective_date'], array_keys($f))
                || preg_match('~^/(ess_|recruitment|cnb_setting|trn_)~', $name) || preg_match(self::OTHER, $name.' '.($c['title'] ?? ''))) {
                continue;
            }
            $out[$name] = (string) ($c['title'] ?? $name);
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return array_keys($out);
    }

    /** code => [old field, name, section, input type, choices, master, unit]: the job profile fields before 15-12-2026, in their order */
    public const START = [
        'JD_PURPOSE' => ['jd_purpose', 'Main Job', 'Job Description', 'Long Text', '', '', ''],
        'JD_RESP' => ['jd_resp', 'Job Description', 'Job Description', 'Long Text', '', '', ''],
        'JD_AUTH' => ['jd_auth', 'Authority', 'Job Description', 'Long Text', '', '', ''],
        'JS_EDU' => ['js_edu', 'Minimum Education', 'Job Specification', 'Master list', '', '/jenjang_pendidikan', ''],
        'JS_MAJOR' => ['js_major', 'Major', 'Job Specification', 'Master list', '', '/jurusan_pendidikan', ''],
        'JS_EXP' => ['js_exp', 'Minimum Experience', 'Job Specification', 'Number', '', '', 'year(s)'],
        'JS_SKILL' => ['js_skill', 'Job Requirement — skills', 'Job Specification', 'Long Text', '', '', ''],
        'JS_CERT' => ['js_cert', 'Certification / License', 'Job Specification', 'Text', '', '', ''],
        'JS_AGE' => ['js_age', 'Age Range', 'Job Specification', 'Text', '', '', ''],
        'JS_GENDER' => ['js_gender', 'Gender', 'Job Specification', 'Choice list', "Male\nFemale", '', ''],
    ];

    /** the old fields of the job profile (not in the form any more, still read from records that were not saved again) */
    public static function oldFields(): array
    {
        return array_merge(array_column(self::START, 0), ['js_major_name']);
    }

    /** @return array<int, array{code:string, name:string, section:string, type:string, choices:string[], master:string, multiple:bool, unit:string, order:float, active:bool}> */
    public function criteria(bool $activeOnly = true): array
    {
        $rows = DB::connection('hris')->table('master_records')->where('collection', self::CRITERIA)
            ->whereIn('status', $activeOnly ? ['Active'] : ['Active', 'Inactive'])->get(['record_key', 'status', 'data']);
        $out = [];
        foreach ($rows as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            $out[] = ['code' => (string) $r->record_key, 'name' => (string) ($d['nama'] ?? $r->record_key), 'section' => (string) ($d['section'] ?? ''),
                'type' => (string) ($d['input_type'] ?? 'Text'), 'choices' => self::lines((string) ($d['choices'] ?? '')),
                'master' => (string) ($d['master_list'] ?? ''), 'multiple' => ($d['multiple'] ?? '') === 'Yes', 'unit' => (string) ($d['unit'] ?? ''), 'order' => (float) ($d['urutan'] ?? 0),
                'active' => $r->status === 'Active'];
        }
        usort($out, fn ($a, $b) => [array_search($a['section'], self::SECTIONS, true), $a['order'], $a['code']] <=> [array_search($b['section'], self::SECTIONS, true), $b['order'], $b['code']]);

        return $out;
    }

    /**
     * The values of a job title: its "criteria", and for a starting criteria that is not in it yet the old field.
     *
     * @return array<string, string>
     */
    public static function values(array $data): array
    {
        $v = is_string($data['criteria'] ?? null) ? json_decode($data['criteria'], true) : ($data['criteria'] ?? null);
        $v = is_array($v) ? array_map(fn ($x) => is_scalar($x) ? (string) $x : '', $v) : [];
        foreach (self::START as $code => [$old]) {
            if (array_key_exists($code, $v)) {
                continue;
            }
            $x = $old === 'js_major' ? (($data['js_major_name'] ?? '') ?: ($data['js_major'] ?? '')) : ($data[$old] ?? '');
            if (is_scalar($x) && trim((string) $x) !== '') {
                $v[$code] = (string) $x;
            }
        }

        return $v;
    }

    /** the field "criteria" as it is shown and sent: the values with the old fields */
    public static function shown(array $data): string
    {
        $v = self::values($data);

        return $v === [] ? '' : json_encode((object) $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The values with the names of the master values in place of their codes (a code that is not found stays as it is), for
     * the other apps that read the old fields of a job title as text.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    public function named(array $values): array
    {
        foreach ($this->all ??= $this->criteria(false) as $c) {
            $v = (string) ($values[$c['code']] ?? '');
            if ($c['type'] !== 'Master list' || $c['master'] === '' || $v === '') {
                continue;
            }
            $codes = $c['multiple'] ? array_map('trim', explode(',', $v)) : [$v];
            $names = DB::connection('hris')->table('master_records')->where('collection', $c['master'])->whereIn('record_key', $codes)
                ->where('status', '!=', 'Deleted')->pluck('name', 'record_key');
            $values[$c['code']] = implode(', ', array_map(fn ($x) => (string) ($names[$x] ?? $x), $codes));
        }

        return $values;
    }

    /**
     * The code of a master value typed as text before (its code or its name, any case); an active value goes first.
     *
     * @param  \Illuminate\Support\Collection<int, object{record_key:string, name:?string, status:string}>  $rows  the rows of the master
     */
    public static function codeOf(\Illuminate\Support\Collection $rows, string $text): ?string
    {
        $t = mb_strtolower(trim($text));
        if ($t === '') {
            return null;
        }
        $hit = $rows->filter(fn ($r) => mb_strtolower((string) $r->record_key) === $t)->sortBy(fn ($r) => $r->status === 'Active' ? 0 : 1)->first()
            ?? $rows->filter(fn ($r) => mb_strtolower(trim((string) $r->name)) === $t)->sortBy(fn ($r) => $r->status === 'Active' ? 0 : 1)->first();

        return $hit ? (string) $hit->record_key : null;
    }

    /**
     * The values of the master criteria that were kept as text (a name, or a code in other case) become the code of the master
     * value (migration of 15-12-2026). A text that is in no master value stays as it is and is counted; nothing is deleted.
     * The old fields stay too: the value in "criteria" is read first, and the next save empties them.
     *
     * @return array<string, array{mapped:int, unmatched:int, kept:int}> per criteria code
     */
    public static function toCodes(\Illuminate\Database\ConnectionInterface $db, bool $write): array
    {
        $crit = [];
        foreach ($db->table('master_records')->where('collection', self::CRITERIA)->where('status', '!=', 'Deleted')->get(['record_key', 'data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            if (($d['input_type'] ?? '') === 'Master list' && ($d['master_list'] ?? '') !== '') {
                $crit[(string) $r->record_key] = [(string) $d['master_list'], ($d['multiple'] ?? '') === 'Yes'];
            }
        }
        $rows = [];
        foreach (array_unique(array_column($crit, 0)) as $m) {
            $rows[$m] = $db->table('master_records')->where('collection', $m)->where('status', '!=', 'Deleted')->get(['record_key', 'name', 'status']);
        }
        $count = array_fill_keys(array_keys($crit), ['mapped' => 0, 'unmatched' => 0, 'kept' => 0]);
        foreach ($db->table('master_records')->where('collection', self::POSITION)->where('status', '!=', 'Deleted')->orderBy('id')->get(['id', 'data', 'version']) as $p) {
            $data = json_decode((string) $p->data, true);
            if (! is_array($data)) {
                continue;
            }
            $values = self::values($data);
            $saved = is_string($data['criteria'] ?? null) ? json_decode($data['criteria'], true) : null;
            $saved = is_array($saved) ? $saved : [];
            $changed = false;
            foreach ($crit as $code => [$m, $multiple]) {
                $v = trim((string) ($values[$code] ?? ''));
                if ($v === '') {
                    continue;
                }
                $parts = $multiple ? array_values(array_filter(array_map('trim', explode(',', $v)), fn ($x) => $x !== '')) : [$v];
                $codes = array_map(fn ($x) => self::codeOf($rows[$m], $x), $parts);
                if (in_array(null, $codes, true)) {
                    $count[$code]['unmatched']++;

                    continue;
                }
                $new = implode(',', array_unique($codes));
                if ($new === $v && array_key_exists($code, $saved)) {
                    $count[$code]['kept']++;

                    continue;
                }
                $saved[$code] = $new;
                $count[$code]['mapped']++;
                $changed = true;
            }
            if ($changed && $write) {
                $data['criteria'] = json_encode((object) $saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $db->table('master_records')->where('id', $p->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $p->version + 1]);
            }
        }

        return $count;
    }

    /** A job title: the values are checked by the input type of their criteria; the values of inactive criteria are kept. */
    public function check(string $name, array $data, array $old, array $in): array
    {
        if ($name === self::CRITERIA) {
            return $this->criteriaRecord($data, $old);
        }
        if ($name !== self::POSITION || ! array_key_exists('criteria', $in)) {
            return $data;
        }
        $was = self::values($old);
        $sent = (string) ($data['criteria'] ?? '') === '' ? [] : json_decode((string) $data['criteria'], true);
        if (! is_array($sent) || array_is_list($sent) && $sent !== []) {
            throw ValidationException::withMessages(['criteria' => ['The job profile is not readable.']]);
        }
        $all = $this->criteria(false);
        $fields = [];
        $active = [];
        foreach ($all as $c) {
            if ($c['active']) {
                $fields[$c['code']] = $this->field($c);
                $active[$c['code']] = $c;
            }
        }
        $errors = [];
        $in2 = [];
        foreach ($sent as $code => $x) {
            $code = (string) $code;
            if (! isset($active[$code])) {
                // a value of a criteria that is inactive or gone stays as it was; a new one is refused
                if ((string) ($was[$code] ?? '') !== (is_scalar($x) ? (string) $x : '')) {
                    $errors['criteria.'.$code][] = 'This criteria is not active.';
                }

                continue;
            }
            $in2[$code] = $x;
        }
        try {
            $checked = app(FieldRules::class)->check($fields, $in2, array_intersect_key($was, $fields));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $k => $m) {
                $errors['criteria.'.$k] = $m;
            }
            $checked = [];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $out = [];
        foreach ($all as $c) {
            $v = $c['active'] ? (string) ($checked[$c['code']] ?? '') : (string) ($was[$c['code']] ?? '');
            if ($v !== '' || $c['active']) {
                $out[$c['code']] = $v;
            }
        }
        foreach ($was as $code => $v) {
            if (! array_key_exists($code, $out) && $v !== '') {
                $out[$code] = $v;
            }
        }
        $data['criteria'] = $out === [] ? '' : json_encode((object) $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // the old fields are now in "criteria"
        foreach (self::oldFields() as $k) {
            if (array_key_exists($k, $old)) {
                $data[$k] = '';
            }
        }

        return $data;
    }

    /** The job titles that have a value for this criteria (a used criteria is made inactive, not deleted). */
    public function used(string $code): int
    {
        $n = 0;
        foreach (DB::connection('hris')->table('master_records')->where('collection', self::POSITION)->where('status', '!=', 'Deleted')->pluck('data') as $d) {
            $v = self::values(json_decode((string) $d, true) ?: []);
            $n += trim((string) ($v[$code] ?? '')) !== '' ? 1 : 0;
        }

        return $n;
    }

    /** the check of FieldRules for one criteria */
    public function field(array $c): array
    {
        return match ($c['type']) {
            'Long Text' => ['type' => 'area'],
            'Number' => ['type' => 'num'],
            'Yes/No' => ['type' => 'bool'],
            'Choice list' => ['type' => 'sel', 'options' => $c['choices']],
            // the code of a value of the master is kept (several codes comma separated); the name is shown
            'Master list' => $c['multiple'] ? ['type' => 'refs', 'ref' => $c['master']] : ['type' => 'ref', 'ref' => $c['master']],
            default => ['type' => 'text'],
        };
    }

    /** a criteria: a choice list needs its choices, a master list its master; other types keep neither */
    private function criteriaRecord(array $d, array $old): array
    {
        $errors = [];
        $type = (string) ($d['input_type'] ?? '');
        if ($type === 'Choice list') {
            $lines = self::lines((string) ($d['choices'] ?? ''));
            if (! $lines) {
                $errors['choices'][] = 'Type the choices, one per line.';
            } elseif (count($lines) > 100 || max(array_map('mb_strlen', $lines)) > 100) {
                $errors['choices'][] = 'Use at most 100 choices of at most 100 characters.';
            } elseif (count(array_unique(array_map('mb_strtolower', $lines))) !== count($lines)) {
                $errors['choices'][] = 'A choice is typed twice.';
            }
            $d['choices'] = implode("\n", $lines);
        } else {
            $d['choices'] = '';
        }
        if ($type === 'Master list') {
            if ((string) ($d['master_list'] ?? '') === '') {
                $errors['master_list'][] = 'Choose the master of the list.';
            }
            // the codes kept by the job titles belong to the master: a used criteria keeps it (make it inactive, add a new one)
            $was = (string) ($old['master_list'] ?? '');
            if ($was !== '' && $was !== (string) ($d['master_list'] ?? '') && ($n = $this->used((string) ($old['kode'] ?? '')))) {
                $errors['master_list'][] = "This criteria has values in {$n} job title(s): make it inactive and add a new criteria.";
            }
            $d['multiple'] = ($d['multiple'] ?? '') === 'Yes' ? 'Yes' : 'No';
        } else {
            $d['master_list'] = '';
            $d['multiple'] = 'No';
        }
        if (isset($d['urutan']) && $d['urutan'] !== '' && (float) $d['urutan'] < 0) {
            $errors['urutan'][] = 'Use an order of 0 or more.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $d;
    }

    /** @return string[] */
    private static function lines(string $v): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $v)), fn ($x) => $x !== ''));
    }
}

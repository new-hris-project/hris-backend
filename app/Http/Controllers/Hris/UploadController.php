<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\Payroll\CnbOverride;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Server uploads of Personal Data Center, BPJS TK and BPJS Kesehatan Membership, Employee Bank Account, C&B Diary,
 * Performance Allowance Rate (Exceptions) and PPh-21 Income Master (the user, 15-12-2026). The Upload button of the menu decides who may download the template and
 * upload. The screen reads the Excel file and sends its rows; here every row is turned into the request of the form and
 * sent through the form's own action, so the rules, the status flow (Personal Data Change, Open and approval) and the audit
 * rows are those of the form. All rows are checked; one problem and nothing is saved (one transaction), and every problem
 * is answered with its sheet, row and column. The columns are in config/hris_uploads.php.
 */
class UploadController extends HrisController
{
    /** problems of the file: [{sheet, row, column, message}] */
    private array $problems = [];

    private array $masterCache = [];

    private array $employeeCache = [];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The sheets and columns of the template, with the active codes and names of their masters. */
    public function template(Request $request, string $target)
    {
        $spec = $this->spec($request, $target);
        $sheets = [];
        $lists = [];
        foreach ($spec['sheets'] as $name => $sheet) {
            $cols = [];
            foreach ($sheet['columns'] as $key => $c) {
                $col = ['key' => $key, 'title' => $c[0], 'type' => $c[1], 'required' => (bool) ($c[2] ?? false)];
                if ($c[1] === 'opt') {
                    $col['options'] = $this->options($target, $sheet, $key);
                }
                foreach ($c[1] === 'cnbvalue' ? array_values(array_unique(array_column(CnbOverride::TYPES, 2))) : (isset($c[3]) ? [$c[3]] : []) as $master) {
                    $lists[$master] ??= ['master' => $master, 'rows' => $this->db()->table('master_records')->where('collection', $master)->where('status', 'Active')
                        ->orderBy('record_key')->get(['record_key', 'name', 'data'])->map(fn ($r) => [(string) $r->record_key, (string) ($r->name ?? (json_decode((string) $r->data, true)['nama'] ?? ''))])->all()];
                    $col['masters'][] = $master;
                }
                $cols[] = $col;
            }
            $sheets[] = ['name' => $name, 'columns' => $cols];
        }

        return $this->ok(['title' => $spec['title'], 'notes' => $spec['notes'] ?? [], 'sheets' => $sheets, 'lists' => array_values($lists)]);
    }

    /** The rows of a file: {sheets: {name: [{row, values: {key: value}}]}}. All saved, or nothing. */
    public function upload(Request $request, string $target)
    {
        $v = $request->validate(['sheets' => ['required', 'array', 'max:30'], 'sheets.*' => ['array'], 'sheets.*.*.row' => ['required', 'integer', 'min:1'],
            'sheets.*.*.values' => ['present', 'array', 'max:60']]);
        $spec = $this->spec($request, $target);
        // the instance of the route can serve more requests
        $this->problems = $this->masterCache = $this->employeeCache = [];
        $rows = [];
        foreach ($v['sheets'] as $name => $list) {
            $sheet = $spec['sheets'][$name] ?? throw new HrisStop(422, 'SHEET', "Sheet \"$name\" is not in the template of {$spec['title']}. Download the Template again.");
            foreach ($list as $r) {
                $rows[] = ['sheet' => $name, 'spec' => $sheet, 'row' => (int) $r['row'], 'raw' => $r['values']];
            }
        }
        if (! $rows) {
            throw new HrisStop(422, 'EMPTY', 'The file has no data rows under the header.');
        }
        if (count($rows) > config('hris_uploads.max_rows')) {
            throw new HrisStop(422, 'TOO_MANY', 'Use at most '.number_format(config('hris_uploads.max_rows')).' rows per file.');
        }
        $me = $this->user($request);
        $refused = new \RuntimeException('refused');
        try {
            $saved = $this->db()->transaction(function () use ($request, $target, $spec, $rows, $me, $refused) {
                foreach ($rows as &$r) {
                    $r['values'] = $this->values($target, $r);
                }
                unset($r);
                $made = match ($spec['handler']) {
                    'record' => $this->records($request, $spec, $rows),
                    'module' => $this->modules($request, $spec, $rows),
                    'pph_income' => $this->pphIncome($request, $rows),
                    'pdc' => $this->pdc($request, $rows),
                };
                if ($this->problems) {
                    throw $refused;
                }
                $this->audit->add(['action' => 'Upload', 'route' => $spec['menu'], 'record' => $spec['title'],
                    'detail' => count($rows).' row(s) of the file, '.$made.' saved through the form'], $me);

                return $made;
            }, 1);
        } catch (\RuntimeException $x) {
            if ($x !== $refused) {
                throw $x;
            }
            usort($this->problems, fn ($a, $b) => [$a['sheet'], $a['row']] <=> [$b['sheet'], $b['row']]);

            return response()->json(['success' => false, 'code' => 'UPLOAD_REFUSED',
                'message' => 'Nothing was saved: '.count($this->problems).' problem(s) in the file. Correct the rows and upload the whole file again.',
                'problems' => array_slice($this->problems, 0, 500)], 422);
        }

        return $this->ok(['rows' => count($rows), 'saved' => $saved,
            'message' => count($rows).' row(s) saved'.($spec['handler'] === 'record' || $spec['handler'] === 'pdc' ? ' as Personal Data Change(s), waiting for approval.' : ' as Open, waiting for approval.')]);
    }

    /** The upload and its menu; the Upload button of the menu is needed. */
    private function spec(Request $request, string $target): array
    {
        $spec = config("hris_uploads.$target");
        if (! is_array($spec) || ! isset($spec['menu'])) {
            throw new HrisStop(404, 'NOT_FOUND', 'This upload is not known.');
        }
        $menus = $spec['handler'] === 'module' ? ($this->schema->modules()[$spec['collection']]['menus']['edit'] ?? [$spec['menu']]) : $this->schema->menus($spec['menu'])['edit'];
        $this->allow($request, $spec['menu'], $menus, 'Upload');

        return $spec;
    }

    /** The fixed words of a column, as the form has them. */
    private function options(string $target, array $sheet, string $key): array
    {
        return match (true) {
            $target === 'cnb-diary' => $this->schema->modules()['/cnb_exception']['fields'][$key]['options'] ?? [],
            $target === 'pph-income' => array_values((new \ReflectionClassConstant(PphIncomeController::class, 'METHODS'))->getValue()),
            default => config('hris_employee.sections.'.($sheet['section'] ?? '').'.fields.'.$key.'.options', []),
        };
    }

    /** The cells of a row in the form of the form: dates as YYYY-MM-DD, Yes/No, the code of a master that was given by name. */
    private function values(string $target, array $r): array
    {
        $out = [];
        foreach ($r['spec']['columns'] as $key => $c) {
            $raw = $r['raw'][$key] ?? '';
            $v = is_scalar($raw) ? trim((string) $raw) : '';
            if ($v === '') {
                if (! empty($c[2])) {
                    $this->problem($r, $key, $c[0].' is empty.');
                }
                $out[$key] = '';

                continue;
            }
            switch ($c[1]) {
                case 'emp':
                    $v = strtoupper($v);
                    break;
                case 'date':
                    // dd-mm-yyyy (also with / or .) as in the other templates, or yyyy-mm-dd
                    $d = null;
                    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $x) || preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $v, $x)) {
                        [$y, $m, $dd] = strlen($x[1]) === 4 ? [(int) $x[1], (int) $x[2], (int) $x[3]] : [(int) $x[3], (int) $x[2], (int) $x[1]];
                        $d = checkdate($m, $dd, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $dd) : null;
                    }
                    if ($d === null) {
                        $this->problem($r, $key, $c[0].' "'.$v.'" is not a date dd-mm-yyyy.');
                    }
                    $v = $d ?? $v;
                    break;
                case 'period':
                    // a month: yyyy-mm, mm-yyyy (also with / or .) or a date of that month
                    if (preg_match('/^(\d{4})[-\/.](\d{1,2})(?:[-\/.]\d{1,2})?$/', $v, $x) || preg_match('/^(?:\d{1,2}[-\/.])?(\d{1,2})[-\/.](\d{4})$/', $v, $x)) {
                        [$y, $m] = strlen($x[1]) === 4 ? [(int) $x[1], (int) $x[2]] : [(int) $x[2], (int) $x[1]];
                        $v = $m >= 1 && $m <= 12 ? sprintf('%04d-%02d', $y, $m) : $v;
                    }
                    break;
                case 'yesno':
                    $y = ['yes' => 'Yes', 'y' => 'Yes', 'ya' => 'Yes', 'true' => 'Yes', '1' => 'Yes', 'no' => 'No', 'n' => 'No', 'tidak' => 'No', 'false' => 'No', '0' => 'No'][mb_strtolower($v)] ?? null;
                    if ($y === null) {
                        $this->problem($r, $key, $c[0].': use Yes or No.');
                    }
                    $v = $y ?? $v;
                    break;
                case 'money':
                case 'num':
                    $v = str_replace(' ', '', $v);
                    if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $v)) {
                        $v = str_replace(',', '', $v);
                    }
                    break;
                case 'opt':
                    foreach ($this->options($target, $r['spec'], $key) as $o) {
                        if (mb_strtolower($o) === mb_strtolower($v)) {
                            $v = $o;
                        }
                    }
                    break;
                case 'ref':
                    $v = $this->code($c[3], $v);
                    break;
            }
            $out[$key] = $v;
        }
        // C&B Diary: the Value is a code of the master of its type
        if ($target === 'cnb-diary' && ($out['value'] ?? '') !== '' && ($t = CnbOverride::TYPES[$out['type'] ?? ''] ?? null)) {
            $out['value'] = $this->code($t[2], $out['value']);
        }

        return $out;
    }

    /** The code of an active master record given by its code or its name (one record with that name). */
    private function code(string $master, string $v): string
    {
        $k = $master.'|'.mb_strtolower($v);
        if (! array_key_exists($k, $this->masterCache)) {
            $q = fn () => $this->db()->table('master_records')->where('collection', $master)->where('status', 'Active');
            $byCode = $q()->where('record_key', $v)->value('record_key');
            $byName = $byCode === null ? $q()->where('name', $v)->limit(2)->pluck('record_key') : collect();
            $this->masterCache[$k] = $byCode ?? ($byName->count() === 1 ? $byName[0] : null);
        }

        return (string) ($this->masterCache[$k] ?? $v);
    }

    private function employee(Request $request, string $no): ?object
    {
        if ($no === '') {
            return null;
        }

        return $this->employeeCache[$no] ??= $this->scope->employees($this->user($request))->where('employees.employee_no', $no)->first(['employees.*']) ?: null;
    }

    /** Sends a request to the action of a form, as the screen would; [status, answer]. */
    private function call(Request $request, string $class, string $method, array $params, array $body, string $verb = 'POST'): array
    {
        $sub = Request::create('/'.$request->path(), $verb, $body);
        $sub->attributes->add($request->attributes->all());
        $answer = app($class)->callAction($method, array_merge([$sub], $params));

        return [$answer->getStatusCode(), $answer->getData(true)];
    }

    /** The refusal of a form, shown in the row: each field under its column, else the message for the whole row. */
    private function refusal(array $r, array $answer, array $columns = []): void
    {
        $errors = $answer['errors'] ?? [];
        if (! $errors) {
            $code = strtolower((string) ($answer['code'] ?? ''));
            $key = ['employee' => 'employee_no', 'not_found' => str_contains((string) ($answer['message'] ?? ''), 'employee') ? 'employee_no' : ''][$code] ?? $code;
            $this->problem($r, isset($r['spec']['columns'][$key]) ? $key : '', (string) ($answer['message'] ?? 'Not saved.'));

            return;
        }
        foreach ($errors as $k => $m) {
            $key = $columns[$k] ?? $k;
            $this->problem($r, isset($r['spec']['columns'][$key]) ? $key : '', (isset($r['spec']['columns'][$key]) ? '' : $k.': ').implode(' ', (array) $m));
        }
    }

    private function problem(array $r, string $key, string $message): void
    {
        $this->problems[] = ['sheet' => $r['sheet'], 'row' => $r['row'], 'column' => $key === '' ? '' : (string) $r['spec']['columns'][$key][0], 'key' => $key, 'message' => $message];
    }

    private function bad(array $r): bool
    {
        foreach ($this->problems as $p) {
            if ($p['sheet'] === $r['sheet'] && $p['row'] === $r['row']) {
                return true;
            }
        }

        return false;
    }

    /** BPJS TK, BPJS Kesehatan, bank account: one new record per row through POST employees/{id}/records/{kind}. */
    private function records(Request $request, array $spec, array $rows): int
    {
        $kind = $spec['kind'];
        $n = 0;
        foreach ($rows as $r) {
            $vals = $r['values'];
            $e = $this->employee($request, $vals['employee_no']);
            if ($vals['employee_no'] !== '' && ! $e) {
                $this->problem($r, 'employee_no', 'Employee '.$vals['employee_no'].' is not found.');
            }
            if (! $e || $this->bad($r)) {
                continue;
            }
            $data = array_diff_key($vals, ['employee_no' => 1]);
            // the form: an empty template, or an empty BU / NPP of a member, comes from the mapping of the employee
            if ($kind !== 'BANK' && ($data['code'] === '' || ($data['registration_code'] === '' && $data['is_member'] === 'Yes'))) {
                [$st, $m] = $this->call($request, EmployeeRecordController::class, 'mapping', [(string) $e->id, $kind], [], 'GET');
                if ($st < 300) {
                    $data['code'] = $data['code'] !== '' ? $data['code'] : (string) ($m['data']['code'] ?? '');
                    if ($data['registration_code'] === '' && $data['is_member'] === 'Yes') {
                        $data['registration_code'] = (string) ($m['data']['registration_code'] ?? '');
                    }
                }
            }
            [$st, $answer] = $this->call($request, EmployeeRecordController::class, 'store', [(string) $e->id, $kind], ['data' => $data]);
            $st < 300 ? $n++ : $this->refusal($r, $answer);
        }

        return $n;
    }

    /** C&B Diary: one record per row through POST modules/records, Open until it is approved. */
    private function modules(Request $request, array $spec, array $rows): int
    {
        $fields = $this->schema->modules()[$spec['collection']]['fields'];
        $n = 0;
        foreach ($rows as $r) {
            if ($this->bad($r)) {
                continue;
            }
            $vals = $r['values'];
            $data = array_intersect_key($vals, $fields);
            [$st, $answer] = $this->call($request, ModuleController::class, 'store', [],
                ['collection' => $spec['collection'], 'request_id' => (string) Str::uuid(), 'employee_no' => $vals['employee_no'], 'data' => $data]);
            $st < 300 ? $n++ : $this->refusal($r, $answer);
        }

        return $n;
    }

    /**
     * PPh-21 Income Master: the rows of one employee and year are the months and items of one record (POST pph/income), the
     * other amounts of its Open record stay.
     */
    private function pphIncome(Request $request, array $rows): int
    {
        $groups = [];
        foreach ($rows as $r) {
            $v = $r['values'];
            if ($v['month'] !== '' && (! ctype_digit($v['month']) || (int) $v['month'] < 1 || (int) $v['month'] > 12)) {
                $this->problem($r, 'month', 'Month: use a number from 1 to 12.');
            }
            if ($v['year'] !== '' && ! preg_match('/^(19|20)\d{2}$/', $v['year'])) {
                $this->problem($r, 'year', 'Year: use 4 digits.');
            }
            if ($v['method'] !== '' && ! in_array($v['method'], ['Netto', 'Gross Up'], true)) {
                $this->problem($r, 'method', 'Method: use Netto or Gross Up.');
            }
            if (! $this->bad($r)) {
                $groups[$v['employee_no'].'|'.$v['year']][] = $r;
            }
        }
        $method = array_flip((new \ReflectionClassConstant(PphIncomeController::class, 'METHODS'))->getValue());
        $n = 0;
        foreach ($groups as $key => $list) {
            [$no, $year] = explode('|', $key);
            [$st, $one] = $this->call($request, PphIncomeController::class, 'show', [], ['employee' => $no, 'year' => $year], 'GET');
            if ($st >= 300) {
                foreach ($list as $r) {
                    $this->refusal($r, $one);
                }

                continue;
            }
            $rec = $one['data']['record'] ?? null;
            $amounts = ['netto' => (array) ($rec['netto'] ?? []), 'gross' => (array) ($rec['gross'] ?? [])];
            $kpps = (array) ($rec['kpps'] ?? []);
            $reason = '';
            $seen = [];
            foreach ($list as $r) {
                $v = $r['values'];
                $m = (int) $v['month'];
                $cell = $v['method'].'|'.$v['item'].'|'.$m;
                if (isset($seen[$cell])) {
                    $this->problem($r, 'amount', 'The same month, method and PPh item is also in row '.$seen[$cell].'.');

                    continue;
                }
                $seen[$cell] = $r['row'];
                $amounts[$method[$v['method']]][$v['item']] ??= array_fill(0, 12, null);
                $amounts[$method[$v['method']]][$v['item']][$m - 1] = $v['amount'];
                if ($v['kpp'] !== '') {
                    $kpps[sprintf('%02d', $m)] = $v['kpp'];
                }
                $reason = $reason !== '' ? $reason : $v['reason'];
            }
            if (array_filter($list, fn ($r) => $this->bad($r))) {
                continue;
            }
            [$st, $answer] = $this->call($request, PphIncomeController::class, 'save', [], ['employee' => $no, 'year' => $year, 'version' => $rec['version'] ?? null,
                'reason' => $reason !== '' ? $reason : (string) ($rec['reason'] ?? ''), 'kpp' => (string) ($rec['kpp'] ?? ''), 'kpps' => $kpps,
                'netto' => $amounts['netto'], 'gross' => $amounts['gross']]);
            if ($st < 300) {
                $n++;

                continue;
            }
            // a month of kpps.MM is shown at the rows of that month; another refusal at every row of the record
            foreach ($answer['errors'] ?? [] as $k => $msg) {
                $mm = preg_match('/^kpps\.(\d+)$/', (string) $k, $x) ? (int) $x[1] : 0;
                foreach (array_filter($list, fn ($r) => (int) $r['values']['month'] === $mm) ?: [$list[0]] as $r) {
                    $this->problem($r, $mm ? 'kpp' : '', implode(' ', (array) $msg));
                }
            }
            if (! ($answer['errors'] ?? null)) {
                foreach ($list as $r) {
                    $this->refusal($r, $answer);
                }
            }
        }

        return $n;
    }

    /**
     * Personal Data Center: all rows of one employee are one save of the form (POST employees/{id}/changes), one Personal Data
     * Change. The fields of sheets Contact & Address and Personal change when the cell is filled; height and weight are the
     * row "physical"; every row of a list sheet is a new row of that list.
     */
    private function pdc(Request $request, array $rows): int
    {
        $by = [];
        foreach ($rows as $r) {
            $v = $r['values'];
            $e = $this->employee($request, $v['employee_no']);
            if ($v['employee_no'] !== '' && ! $e) {
                $this->problem($r, 'employee_no', 'Employee '.$v['employee_no'].' is not found.');
            }
            if (! $e || $this->bad($r)) {
                continue;
            }
            $g = &$by[$e->employee_no];
            $g ??= ['e' => $e, 'data' => [], 'field' => [], 'details' => [], 'where' => [], 'physical' => null, 'first' => $r, 'sheets' => []];
            $section = $r['spec']['section'];
            $filled = array_filter(array_diff_key($v, ['employee_no' => 1]), fn ($x) => $x !== '');
            if ($section === 'employee') {
                if (isset($g['sheets'][$r['sheet']])) {
                    $this->problem($r, 'employee_no', 'Employee '.$e->employee_no.' is also in row '.$g['sheets'][$r['sheet']].' of this sheet. One row per employee.');

                    continue;
                }
                $g['sheets'][$r['sheet']] = $r['row'];
                foreach ($filled as $k => $x) {
                    if (str_starts_with($k, 'physical.')) {
                        $g['physical'] ??= ['r' => $r, 'data' => []];
                        $g['physical']['data'][substr($k, 9)] = $x;
                    } else {
                        $g['data'][$k] = $x;
                        $g['field'][$k] = $r;
                    }
                }

                continue;
            }
            if (! $filled) {
                continue;
            }
            $g['details'][] = ['op' => 'add', 'section' => $section, 'data' => $filled];
            $g['where'][] = $r;
        }
        unset($g);
        $n = 0;
        foreach ($by as $g) {
            $e = $g['e'];
            if ($g['physical']) {
                // one row of height and weight: changed when the employee has it, else added
                $d = $this->db()->table('employee_details')->where('employee_id', $e->id)->where('section', 'physical')->where('is_active', true)->orderBy('id')->first(['id', 'version']);
                $g['details'][] = $d ? ['op' => 'edit', 'detail' => $d->id, 'version' => $d->version, 'data' => $g['physical']['data']]
                    : ['op' => 'add', 'section' => 'physical', 'data' => $g['physical']['data']];
                $g['where'][] = $g['physical']['r'] + ['physical' => true];
            }
            if (! $g['data'] && ! $g['details']) {
                continue;
            }
            $version = (int) $this->db()->table('employees')->where('id', $e->id)->value('version');
            [$st, $answer] = $this->call($request, EmployeeController::class, 'saveChanges', [(string) $e->id], ['version' => $version, 'data' => $g['data'], 'details' => $g['details']]);
            if ($st < 300) {
                $n++;

                continue;
            }
            if (! ($answer['errors'] ?? null)) {
                $this->refusal($g['first'], $answer);

                continue;
            }
            foreach ($answer['errors'] as $k => $msg) {
                if (preg_match('/^details\.(\d+)\.(.+)$/', (string) $k, $x) && isset($g['where'][(int) $x[1]])) {
                    $r = $g['where'][(int) $x[1]];
                    $key = ! empty($r['physical']) ? 'physical.'.$x[2] : $x[2];
                    $this->problem($r, isset($r['spec']['columns'][$key]) ? $key : '', (isset($r['spec']['columns'][$key]) ? '' : $x[2].': ').implode(' ', (array) $msg));
                } elseif (isset($g['field'][$k])) {
                    $this->problem($g['field'][$k], (string) $k, implode(' ', (array) $msg));
                } else {
                    $this->problem($g['first'], '', $k.': '.implode(' ', (array) $msg));
                }
            }
        }

        return $n;
    }
}

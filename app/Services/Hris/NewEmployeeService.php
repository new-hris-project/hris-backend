<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\Transactions\Membership;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rules and the posting of New Employee. Everything runs in a database transaction that starts with lock(), so two
 * candidates never get the same employee ID, card or account.
 *
 * Saved data: profile, parts (salary, bank, tax, BPJS) and lists (family, education, cards …). Numbers are only kept as
 * {encrypted, hash, last4}; salary_items is encrypted by the caller with the other salary fields.
 */
class NewEmployeeService
{
    private const LISTS = ['family', 'education', 'id_card', 'emergency', 'job_experience'];

    private array $errors = [];

    /** true when approving or posting: then the PPh 21 data must be complete (the portal of Recruitment saves stage 1 without it) */
    private bool $final = false;

    public function __construct(private FieldRules $rules, private EmployeeDetails $details, private EmployeeScope $scope,
        private PolicyService $policies, private PayrollLock $payroll, private SalaryVault $vault)
    {
    }

    public function lock(): void
    {
        $key = ['sequence_key' => 'lock.new_employee', 'reset_key' => 'all'];
        // insert only the first time: an INSERT IGNORE of a row that exists takes locks too, and saves sent together (the upload)
        // then deadlock (40001; 13-12-2026)
        if ($this->db()->table('number_sequences')->where($key)->lockForUpdate()->first() === null) {
            $this->db()->table('number_sequences')->insertOrIgnore($key + ['last_number' => 0, 'updated_at' => HrisTime::now()]);
            $this->db()->table('number_sequences')->where($key)->lockForUpdate()->first();
        }
    }

    /**
     * Checks what the user sent. A number that is not sent stays as it was; a row of a list is recognised by its "key".
     *
     * @param  array  $old  the saved data, or []
     */
    public function check(array $in, array $old, object $user, ?int $id): array
    {
        $this->errors = [];
        $this->known($in, ['profile', 'lists', ...array_keys(config('hris_new_employee.parts'))], '');
        $out = ['profile' => $this->fields('profile', config('hris_new_employee.profile'), $in['profile'] ?? null, $old['profile'] ?? [])];
        foreach (config('hris_new_employee.parts') as $part => $fields) {
            $out[$part] = $this->part($part, $fields, $in[$part] ?? [], $old[$part] ?? []);
        }
        $out['lists'] = $this->lists($in['lists'] ?? [], $old['lists'] ?? []);
        $this->stop();

        return $this->rules($out, $user, $id);
    }

    /** The same rules again for saved data: masters, policies and other employees can have changed. */
    public function recheck(array $data, object $user, int $id): array
    {
        $in = ['profile' => $data['profile'], 'lists' => []];
        foreach (config('hris_new_employee.parts') as $part => $fields) {
            $in[$part] = array_filter($data[$part] ?? [], fn ($v, $k) => empty($fields[$k]['secret']) && $v !== '', ARRAY_FILTER_USE_BOTH);
        }
        foreach ($data['lists'] as $list => $rows) {
            $in['lists'][$list] = array_map(fn ($r) => $r['data'] + ['key' => $r['key']], $rows);
        }
        // choices and codes are checked as new values, so one that is not active any more is found
        $old = ['lists' => array_map(fn ($rows) => array_map(fn ($r) => ['data' => []] + $r, $rows), $data['lists'])];
        foreach (config('hris_new_employee.secrets') as $path => $purpose) {
            [$part, $k] = explode('.', $path);
            $old[$part][$k] = $data[$part][$k] ?? null;
        }

        $this->final = true;
        try {
            return $this->check($in, $old, $user, $id);
        } finally {
            $this->final = false;
        }
    }

    /** The data for the screen: numbers are encrypted in the database only and shown whole (decision of the user, 03-12-2026). */
    public function view(array $data): array
    {
        $out = $data;
        foreach (config('hris_new_employee.secrets') as $path => $purpose) {
            [$part, $k] = explode('.', $path);
            $out[$part][$k] = $this->shown($data[$part][$k] ?? null, $purpose);
        }
        foreach ($data['lists'] as $list => $rows) {
            $no = config("hris_employee.sections.$list.number");
            $out['lists'][$list] = array_map(fn ($r) => ['key' => $r['key']] + $r['data'] + ($no ? [$no => $this->shown($r['number'] ?? null, 'employee:'.$list)] : []), $rows);
        }

        return $out;
    }

    /** Columns of the transaction that follow the data. */
    public function columns(array $data): array
    {
        $p = $data['profile'];

        return [
            // the employee ID is reserved until the transaction is canceled
            'number' => $p['employee_no'] === '' ? null : $p['employee_no'],
            'subject_name' => $p['full_name'], 'transaction_date' => $p['join_date'], 'effective_date' => $p['join_date'], 'reason_code' => $p['recruitment_type'],
            'company_code' => $p['company_code'], 'location_code' => $p['physical_location_code'], 'department_code' => $p['department_code'], 'job_level_code' => $p['job_level_code'],
        ];
    }

    /** Salary rows of the transaction. They count as the salary from the Salary Effective Date (default the join date) when it is posted. */
    public function saveLines(int $id, ?int $employeeId, array $data): void
    {
        $db = $this->db()->table('transaction_lines');
        (clone $db)->where('transaction_id', $id)->delete();
        $n = 0;
        foreach (json_decode($data['salary']['salary_items'], true) + $this->criteriaOfDecision($data) as $code => $amount) {
            (clone $db)->insert(['transaction_id' => $id, 'line_no' => ++$n, 'item_code' => (string) $code, 'effective_from' => self::salaryFrom($data),
                'amount_encrypted' => $this->vault->seal(SalaryVault::purpose('transaction_lines.amount', $employeeId ?? ''), $amount)]);
        }
    }

    /**
     * The items by criteria paid from the salary decision (Paid from Salary Decision = Yes, e.g. Biaya Lokasi) that Salary by Criteria maps
     * to the job of the new hire, at the start date: they go into his first salary decision, as a salary change maps them (PayrollController),
     * else the payroll never pays them (16 hires of 12-12-2026 had no Biaya Lokasi, Proint paid it). An amount typed in the form stays.
     *
     * @return array<string, string>
     */
    public function criteriaOfDecision(array $data): array
    {
        $p = $data['profile'] ?? [];
        // the first salary decision is effective on the join date (the user, 13-12-2026: not the Start Date), or the Salary Effective Date (17-12-2026)
        $date = self::salaryFrom($data) ?: HrisTime::today();
        $period = substr($date, 0, 7);
        $pd = app(\App\Services\Hris\Payroll\PayrollData::class)->load([], substr($date, 0, 4));
        $codes = array_unique(array_column(array_filter($pd->criteria($period), fn (array $h) => $h['sk'] && $h['by']), 'code'));
        if (! $codes) {
            return [];
        }
        $items = array_filter(array_map('trim', explode(',', (string) ($pd->master('/template_gaji', (string) ($data['salary']['template'] ?? ''))['tpl_items'] ?? ''))));
        $own = json_decode((string) ($data['salary']['salary_items'] ?? ''), true) ?: [];
        $job = ['company' => $p['company_code'] ?? '', 'location' => $p['physical_location_code'] ?? '', 'payroll_location' => $p['payroll_location_code'] ?? '',
            'department' => $p['department_code'] ?? '', 'title' => $p['job_title_code'] ?? '', 'level' => $p['job_level_code'] ?? '', 'type' => $p['employee_type_code'] ?? '',
            'poh' => $p['point_of_hire_code'] ?? ''];
        $mapped = (new \App\Services\Hris\Payroll\Engine($pd))->criteriaMapped(array_map(fn ($x) => (string) $x, $job), $period);
        $out = [];
        foreach ($codes as $code) {
            if ((! $items || in_array($code, $items, true)) && ! isset($own[$code]) && isset($mapped[$code]) && \App\Services\Hris\Payroll\Q::pos($mapped[$code])) {
                $out[$code] = \App\Services\Hris\Payroll\Q::text($mapped[$code]);
            }
        }

        return $out;
    }

    /** Makes the employee. @return array{0:int, 1:string} the id and the employee ID */
    public function post(int $transactionId, array $data, object $user): array
    {
        $p = $data['profile'];
        $no = $p['employee_no'] !== '' ? $p['employee_no'] : $this->policies->next('emp', 'empid', $p['join_date'], fn (string $n) => $this->taken($n, $transactionId) !== null);
        $by = ['created_at' => HrisTime::now(), 'created_by' => $user->id];
        $empty = fn (array $a) => array_map(fn ($v) => $v === '' ? null : $v, $a);
        $copy = ['company_code', 'physical_location_code', 'payroll_location_code', 'department_code', 'job_title_code', 'job_level_code', 'employee_type_code',
            'join_date', 'start_date', 'contract_start', 'contract_end', 'point_of_hire_code', ...config('hris_new_employee.same')];
        $grade = mb_strtoupper(mb_substr($p['job_level_code'], 0, 1));
        $id = $this->db()->table('employees')->insertGetId(array_merge($empty(array_intersect_key($p, array_flip($copy))), [
            'employee_no' => $no, 'previous_employee_no' => $p['previous_employee_no'] === '' ? null : $p['previous_employee_no'],
            'employment_status' => 'Active', 'is_foreign_worker' => Nationality::isForeign($p['nationality_code'] ?? '', $p['is_foreign_worker'] === 'Yes'), // follows the nationality
            'birth_place' => $this->master('/kota', $p['birth_city_code'], 'name'), 'homebase_code' => $p['physical_location_code'],
            'grade_code' => $this->db()->table('master_records')->where('collection', '/golongan')->where('record_key', $grade)->value('record_key'),
        ], $this->number('tax_number', $data['tax']['tax_number'] ?? null), $by));
        $this->db()->table('employees')->where('id', $id)->update([
            'base_salary_encrypted' => $this->vault->seal(SalaryVault::purpose('employees.base_salary', $id), json_decode($data['salary']['salary_items'], true)[$this->basicItem($data['salary']['template'])]),
        ]);
        foreach ($data['lists'] as $list => $rows) {
            foreach (array_values($rows) as $i => $r) {
                $this->db()->table('employee_details')->insert($this->details->columns($id, null, $list, $r['data'], [], $this->number('number', $r['number'] ?? null))
                    + ['employee_id' => $id, 'section' => $list, 'sequence' => $i + 1, 'is_active' => true] + $by);
            }
        }
        $from = fn (string $part) => ($data[$part]['effective_from'] ?? '') !== '' ? $data[$part]['effective_from'] : $p['join_date'];
        $add = fn (string $type, array $v) => $this->db()->table('employee_assignments')->insert($empty($v) + ['employee_id' => $id, 'type' => $type,
            'source_transaction_id' => $transactionId, 'is_active' => true, 'effective_from' => $p['join_date']] + $by);
        // KPP and the BU BPJS come from the combination settings, as a PCN (the user, 05-12-2026); without a setting the entered one stays
        $auto = Membership::resolve(['company' => (string) $p['company_code'], 'location' => (string) $p['physical_location_code'],
            'payroll_location' => (string) ($p['payroll_location_code'] ?? ''), 'level' => (string) $p['job_level_code'], 'type' => (string) ($p['employee_type_code'] ?? '')],
            // not a member of BPJS Kesehatan (e.g. Magang): no BU BPJS Kesehatan is needed, as at Save (New Hire notes, 15-12-2026)
            (($data['bpjs_health']['is_member'] ?? '') === 'No') ? ['KPP', 'BPJS_EMPLOYMENT'] : null);
        // the PPh 21 template of the company (members of PPh 21 Template, the user, 11-12-2026): refused when none
        $data['tax']['pph_template'] = Membership::pphTemplate((string) $p['company_code']);
        foreach (['KPP' => ['tax', 'kpp'], 'BPJS_HEALTH' => ['bpjs_health', 'registration_code'], 'BPJS_EMPLOYMENT' => ['bpjs_employment', 'registration_code']] as $kind => [$part, $k]) {
            if (($auto[$kind] ?? null) !== null) {
                $data[$part][$k] = $auto[$kind];
            }
        }
        $add('SALARY_TEMPLATE', ['code' => $data['salary']['template']]);
        foreach (['PTKP' => 'ptkp', 'PPH_TEMPLATE' => 'pph_template', 'KPP' => 'kpp'] as $type => $k) {
            if ($data['tax'][$k] !== '') {
                // PTKP counts from the join date, as on port 3100
                $add($type, ['code' => $data['tax'][$k], 'effective_from' => $type === 'PTKP' ? $p['join_date'] : $from('tax')]);
            }
        }
        $h = $data['bpjs_health'];
        $member = $h['is_member'] !== 'No';
        $add('BPJS_HEALTH', ['code' => ($h['template'] ?? '') !== '' ? $h['template'] : $this->firstActive('/bpjs_kesehatan'), 'is_member' => $member, 'reason_code' => $member ? '' : $h['reason_code'],
            'registration_code' => $member ? $h['registration_code'] : '', 'effective_from' => $from('bpjs_health')] + $this->number('member_no', $member ? $h['member_no'] ?? null : null));
        $t = $data['bpjs_employment'];
        $add('BPJS_EMPLOYMENT', ['code' => $t['template'] !== '' ? $t['template'] : $this->firstActive('/bpjs_tk'), 'is_member' => true,
            'registration_code' => $t['registration_code'], 'effective_from' => $from('bpjs_employment')] + $this->number('member_no', $t['member_no'] ?? null));
        $b = $data['bank'];
        if ($b['account_type'] !== '') {
            $this->db()->table('employee_bank_accounts')->insert($empty(['bank_code' => $b['bank_code'], 'account_holder' => $b['account_holder'], 'account_type' => $b['account_type']])
                + $this->number('account', $b['account'] ?? null) + ['employee_id' => $id, 'effective_from' => $p['join_date'], 'is_active' => true, 'source_transaction_id' => $transactionId] + $by);
        }
        // the last SPT income: a Last SPT record of the employee, its fields kept private as that menu keeps them
        $s = $data['last_spt'] ?? [];
        if (($s['spt_13'] ?? '') !== '' && ($s['spt_13'] ?? null) !== null) {
            $key = 'new-employee-'.$transactionId;
            $this->db()->table('module_records')->insert(app(ModuleStore::class)->columns('/employee_last_spt', $key, [], ['spt_process_date' => $s['spt_process_date'], 'spt_13' => $s['spt_13'], 'spt_18' => $s['spt_18']])
                + ['collection' => '/employee_last_spt', 'record_key' => $key, 'employee_id' => $id, 'company_code' => $p['company_code'], 'location_code' => $p['physical_location_code'],
                    'department_code' => $p['department_code'], 'job_level_code' => $p['job_level_code'], 'status' => 'Active', 'created_at' => $by['created_at'], 'created_by' => $user->id]);
        }

        return [$id, $no];
    }

    /** Why the employee cannot be taken back now, or null. */
    public function blocked(object $row): ?string
    {
        // a processed payroll counts too, not only a posted one (the user, 13-12-2026: what went into a payroll cannot be unposted)
        $lock = app(PayrollMonthLock::class);
        if ($why = $lock->message($lock->employee((int) $row->employee_id, substr($row->effective_date, 0, 7)), 'unpost this New Employee')) {
            return $why;
        }
        $other = $this->db()->table('transactions')->where('employee_id', $row->employee_id)->where('id', '<>', $row->id)->where('status', '<>', 'Canceled')
            ->lockForUpdate()->get(['type', 'number'])->first();

        return $other ? 'This employee has other transactions ('.($other->number ?? $other->type).'). Unpost and cancel those first.' : null;
    }

    /**
     * Nothing is deleted: the employee becomes a hidden record without an employee ID, and its data do not count any more.
     * Posting again makes a new employee.
     */
    public function unpost(int $employeeId, object $user): void
    {
        $by = ['updated_at' => HrisTime::now(), 'updated_by' => $user->id];
        foreach (['employee_details', 'employee_assignments', 'employee_bank_accounts'] as $table) {
            $this->db()->table($table)->where('employee_id', $employeeId)->where('is_active', true)->update(['is_active' => false, 'version' => DB::raw('version + 1')] + $by);
        }
        // the Last SPT that posting added
        $this->db()->table('module_records')->where('collection', '/employee_last_spt')->where('employee_id', $employeeId)->where('record_key', 'like', 'new-employee-%')
            ->where('status', 'Active')->update(['status' => 'Inactive', 'version' => DB::raw('version + 1')] + $by);
        $e = $this->db()->table('employees')->where('id', $employeeId)->lockForUpdate()->first(['data']);
        $this->db()->table('employees')->where('id', $employeeId)->update(['employee_no' => EmployeeScope::UNPOSTED.$employeeId, 'employment_status' => 'Inactive',
            'version' => DB::raw('version + 1'), 'data' => json_encode(['unposted' => true] + (json_decode($e->data ?? '{}', true) ?: []))] + $by);
    }

    private function rules(array $d, object $user, ?int $id): array
    {
        $p = &$d['profile'];
        $p['full_name'] = mb_strtoupper(preg_replace('/\s+/u', ' ', $p['full_name']));
        $p['start_date'] = $p['start_date'] === '' ? $p['join_date'] : $p['start_date'];
        if ($p['start_date'] < $p['join_date']) {
            $this->error('profile.start_date', 'The start date is before the join date.');
        }
        // UAT New Hire II (11-12-2026): no start in a payroll month that is closed already. A late hire who started in the last
        // closed month is taken: the first open payroll pays the days of that month too (Engine::plan, as the old HRIS; the
        // user, 12-12-2026: "Rapel otomatis")
        $period = app(PayrollPeriod::class);
        if ($p['start_date'] !== '' && substr($p['start_date'], 0, 7) !== $period->closed() && ($closed = $period->beforeOpen($p['start_date'], 'The start date')) !== null) {
            $this->error('profile.start_date', $closed);
        }
        $months = (int) ($this->master('/tipe_karyawan', $p['employee_type_code'])['bulan'] ?? 0);
        if ($months < 1) {
            $p['contract_start'] = $p['contract_end'] = '';
        } else {
            $p['contract_start'] = $p['contract_start'] === '' ? $p['join_date'] : $p['contract_start'];
            $p['contract_end'] = $p['contract_end'] === '' ? (new DateTimeImmutable($p['contract_start']))->modify("+$months months")->modify('-1 day')->format('Y-m-d') : $p['contract_end'];
            if ($p['contract_start'] < $p['join_date']) {
                $this->error('profile.contract_start', 'The contract starts before the join date.');
            }
            if ($p['contract_end'] < $p['contract_start']) {
                $this->error('profile.contract_end', 'The contract ends before it starts.');
            }
        }
        $this->identity($p, $user, $id);
        $this->job($p, $user);
        $this->salary($d);
        $this->cards($d, $id);
        $highest = count(array_filter($d['lists']['education'], fn ($r) => $r['data']['terakhir'] === 'Yes'));
        if ($d['lists']['education'] && $highest !== 1) {
            $this->error('lists.education', 'Mark one education as the highest.');
        }
        if ($p['recruitment_type'] !== 'Rehire' && $p['is_fresh_graduate'] !== 'Yes' && $this->policies->value('emp', 'ne_exp') !== 'No' && ! $d['lists']['job_experience']) {
            $this->error('lists.job_experience', 'Add at least one work experience (not needed for a fresh graduate).');
        }
        $this->family($d);
        $this->ktpAsNpwp($d);
        $this->bankAndBpjs($d, $id);
        $this->mappings($d);
        $spt = array_filter([$d['last_spt']['spt_process_date'] ?? '', $d['last_spt']['spt_13'] ?? '', $d['last_spt']['spt_18'] ?? ''], fn ($v) => $v !== '' && $v !== null);
        if ($spt && count($spt) < 3) {
            $this->error('last_spt.spt_process_date', 'Fill the SPT process date, SPT 13 and SPT 18, or leave all three empty.');
        }
        $this->stop();

        return $d;
    }

    /**
     * UAT New Hire II (11-12-2026): once the relation is chosen, every column of the family row is filled (the Employee ID only
     * when the member also works for the company; Dependent is not asked any more, the user); a father is male, a mother female
     * and a spouse of the other gender.
     */
    private function family(array $d): void
    {
        $need = ['nama' => 'Fill the name.', 'jk' => 'Choose the gender.', 'tgl' => 'Fill the date of birth.', 'hidup' => 'Choose whether the family member is alive.',
            'kawin' => 'Choose the marital status.', 'kes' => 'Choose Yes or No for the BPJS Kesehatan.'];
        $me = $d['profile']['gender'] ?? '';
        // a single employee (Marital Status Belum Nikah) has no spouse (New Hire notes, 15-12-2026)
        $marital = strtolower(trim((string) ($this->master('/status_pernikahan', (string) ($d['profile']['marital_status_code'] ?? ''))['nama'] ?? '')));
        foreach ($d['lists']['family'] as $i => $row) {
            if ($marital === 'belum nikah' && self::relationRole((string) ($row['data']['rel'] ?? '')) === 'Spouse') {
                $this->error("lists.family.$i.rel", 'The employee is Belum Nikah: remove the spouse or change the Marital Status.');
            }
        }
        foreach ($d['lists']['family'] as $i => $row) {
            $r = $row['data'];
            foreach ($need as $k => $text) {
                if ((string) ($r[$k] ?? '') === '') {
                    $this->error("lists.family.$i.$k", $text);
                }
            }
            $role = self::relationRole((string) ($r['rel'] ?? ''));
            $gender = match ($role) { 'Father' => 'Male', 'Mother' => 'Female', 'Spouse' => $me === 'Male' ? 'Female' : ($me === 'Female' ? 'Male' : ''), default => '' };
            if ($gender !== '' && ($r['jk'] ?? '') !== '' && $r['jk'] !== $gender) {
                $this->error("lists.family.$i.jk", $role === 'Spouse' ? 'The spouse of a '.strtolower($me).' employee is '.strtolower($gender).'.' : 'A '.strtolower($role).' is '.strtolower($gender).'.');
            }
            if (($r['hidup'] ?? '') === 'Yes' && ($r['tgl_wafat'] ?? '') !== '') {
                $this->error("lists.family.$i.tgl_wafat", 'Only for a family member who passed away.');
            }
        }
    }

    /** KTP as NPWP (New Hire notes, 15-12-2026): the NPWP is the 16 digits of the KTP of the identity cards */
    private function ktpAsNpwp(array &$d): void
    {
        if (($d['tax']['ktp_as_npwp'] ?? '') !== 'Yes') {
            return;
        }
        foreach ($d['lists']['id_card'] as $c) {
            // the card number is sealed by now: opened here and sealed again as the NPWP
            $open = ! empty($c['number']['encrypted']) ? app(SensitiveData::class)->open('employee:id_card', $c['number']['encrypted']) : '';
            $no = preg_replace('/\D/', '', (string) $open);
            if (preg_match('/^KTP/i', (string) ($c['data']['tipe'] ?? '')) && strlen($no) === 16) {
                $d['tax']['tax_number'] = $this->sealed('employee:tax_number', $no);

                return;
            }
        }
        $this->error('tax.ktp_as_npwp', 'Add a KTP of 16 digits in Identity Card first.');
    }

    /** Spouse, Father, Mother, Child or Sibling from the name of the relation master (English or Indonesian words). */
    public static function relationRole(string $relation): string
    {
        $r = strtolower(trim($relation));

        return match (true) {
            (bool) preg_match('/^(spouse|wife|husband|istri|suami|pasangan)$/', $r) => 'Spouse',
            (bool) preg_match('/^(father|ayah|bapak)$/', $r) => 'Father',
            (bool) preg_match('/^(mother|ibu)$/', $r) => 'Mother',
            (bool) preg_match('/^(child|anak)$/', $r) => 'Child',
            default => 'Other',
        };
    }

    private function identity(array $p, object $user, ?int $id): void
    {
        if ($p['employee_no'] === '') {
            if (($this->policies->numbering('emp', 'empid')['method'] ?? '') === 'Manual') {
                $this->error('profile.employee_no', 'Enter the employee ID: it is manual in the Personnel Policy.');
            }
        } elseif (($this->policies->numbering('emp', 'empid')['method'] ?? 'Automatic') !== 'Manual'
            && ! ($id && $this->db()->table('transactions')->where('id', $id)->value('number') === $p['employee_no'])) {
            // the user, 10-12-2026: when the Employee ID is generated by the system, a manual ID (form, upload or recruitment) is refused;
            // the ID that the system already gave this new employee stays (an edit after unapprove, 12-12-2026)
            $this->error('profile.employee_no', 'The employee ID is generated by the system (Personnel Policy > Numbering): leave Manual NIK empty.');
        } elseif (($why = $this->taken($p['employee_no'], $id)) !== null) {
            $this->error('profile.employee_no', $why);
        }
        if ($p['recruitment_type'] !== 'Rehire') {
            if ($p['previous_employee_no'] !== '') {
                $this->error('profile.previous_employee_no', 'Only for a rehire.');
            }

            return;
        }
        // an employee outside the data scope is also "not found"
        if ($p['previous_employee_no'] === '') {
            return;
        }
        $old = $this->scope->employees($user)->where('employees.employee_no', $p['previous_employee_no'])->value('employees.employment_status');
        if ($old !== 'Inactive') {
            $this->error('profile.previous_employee_no', $old === null ? 'Choose the former employee.' : 'This employee is still active.');
        }
    }

    private function job(array $p, object $user): void
    {
        if (! $this->scope->allows($user, ['company' => $p['company_code'], 'location' => $p['physical_location_code'], 'department' => $p['department_code'], 'job_level' => $p['job_level_code']])) {
            $this->error('profile.company_code', 'This company, location, organization or job level is outside your data access.');
        }
        $places = array_column($this->masters('/detail_perusahaan', fn ($m) => ($m['kode_perusahaan'] ?? '') === $p['company_code']), 'kode_lokasi');
        // only the payroll location follows Company Location; the work location may be any location (the user, 05-12-2026)
        foreach (['payroll_location_code'] as $k) {
            if ($places && ! in_array($p[$k], $places, true)) {
                $this->error("profile.$k", 'This is not a location of the company (Company Location).');
            }
        }
        // UAT New Hire II (11-12-2026): Company → (payroll) Location → Department → Job Title. The organization is one of the
        // payroll location (Department by Location) when that location has any.
        $depts = array_column($this->masters('/trn_department', fn ($m) => ($m['kode_lokasi'] ?? '') === $p['payroll_location_code']), 'kode_department');
        if ($depts && ! in_array($p['department_code'], $depts, true)) {
            $this->error('profile.department_code', 'This organization is not linked to the payroll location (Department by Location).');
        }
        // titles without a location count everywhere; without any of those, every title of the organization counts.
        // Only when Personnel Policy › Job Title follows Organization is Yes (the user keeps this setting, 11-12-2026).
        $titles = $this->policies->value('emp', 'jt_org') === 'Yes' ? $this->masters('/trn_posisi', fn ($m) => ($m['kode_department'] ?? '') === $p['department_code']) : [];
        $here = array_filter($titles, fn ($m) => in_array($m['kode_lokasi'] ?? '', ['', null, $p['payroll_location_code']], true));
        if ($titles && ! in_array($p['job_title_code'], array_column($here ?: $titles, 'kode_posisi'), true)) {
            $this->error('profile.job_title_code', 'This job title is not linked to the organization.');
        }
        $levels = $this->db()->table('master_records')->where('collection', '/tingkat_jabatan')->where('status', 'Active')->pluck('record_key')->all();
        usort($levels, 'strnatcasecmp');
        $title = $this->master('/posisi', $p['job_title_code']) ?? [];
        $first = ($title['level_start'] ?? '') ?: ($title['kode_tingkat_jabatan'] ?? '');
        $a = array_search($first, $levels, true);
        $z = array_search(($title['level_end'] ?? '') ?: $first, $levels, true);
        $range = $a === false || $z === false ? $levels : array_slice($levels, min($a, $z), abs($z - $a) + 1);
        if (! in_array($p['job_level_code'], $range, true)) {
            $this->error('profile.job_level_code', 'Choose a job level of this job title: '.implode(', ', $range).'.');
        }
        $master = $this->policies->value('pay', 'bpc_basis') === 'City' ? '/kota' : '/provinsi';
        if (! $this->db()->table('master_records')->where('collection', $master)->where('record_key', $p['point_of_hire_code'])->where('status', 'Active')->exists()) {
            $this->error('profile.point_of_hire_code', 'Choose the point of hire from the '.($master === '/kota' ? 'City' : 'Province').' master.');
        }
    }

    private function salary(array &$d): void
    {
        $s = &$d['salary'];
        // the template follows Salary Template › Members by company, work location and employment type (the user, 12-12-2026)
        try {
            $auto = Membership::salaryTemplate(['company' => (string) ($d['profile']['company_code'] ?? ''), 'location' => (string) ($d['profile']['physical_location_code'] ?? ''),
                'type' => (string) ($d['profile']['employee_type_code'] ?? '')], (string) (($d['profile']['join_date'] ?? '') ?: HrisTime::today()));
        } catch (HrisStop $x) {
            $this->error('salary.template', $x->getMessage());

            return;
        }
        if ($auto !== null) {
            $s['template'] = $auto;
        }
        $own = $this->masters('/template_gaji', fn ($m) => in_array($m['kode_perusahaan'] ?? '', ['', null, $d['profile']['company_code']], true), true);
        if ($s['template'] === '' && count($own) === 1) {
            $s['template'] = (string) array_key_first($own);
        }
        if (! isset($own[$s['template']])) {
            $this->error('salary.template', $s['template'] === '' ? 'Choose the salary template.' : 'This is not a salary template of the company.');

            return;
        }
        $allowed = $this->templateItems($s['template']);
        $basic = $this->basicItem($s['template']);
        $amounts = array_filter(json_decode($s['salary_items'] ?: '{}', true) ?? [], fn ($v) => bccomp((string) $v, '0', 2) > 0);
        $bad = [];
        foreach (array_keys($amounts) as $code) {
            $code = (string) $code;
            if (! in_array($code, $allowed, true)) {
                $bad[] = "$code is not in the salary template";
            } elseif ($code !== $basic && ! $this->individual($code)) {
                $bad[] = "$code is not an Individual or Editable item";
            }
        }
        if ($bad) {
            $this->error('salary.salary_items', implode('; ', $bad).'.');
        } elseif ($basic === null || ! isset($amounts[$basic])) {
            // an employment type may allow a basic salary of 0 (Employee Type › Basic Salary May Be 0, e.g. Magang paid only JKK JKM;
            // the user, 12-12-2026)
            $type = $this->masters('/tipe_karyawan', fn ($m) => true, true)[(string) ($d['profile']['employee_type_code'] ?? '')] ?? [];
            if ($basic !== null && ($type['zero_basic'] ?? '') === 'Yes') {
                $amounts = [$basic => '0'] + $amounts;
            } else {
                $this->error('salary.salary_items', 'Enter the basic salary.');
            }
        }
        $s['salary_items'] = json_encode((object) $amounts, JSON_THROW_ON_ERROR);
        // Salary Effective Date (the user, 17-12-2026): the join date when empty; later is allowed (an employee of 2020 new in HRIS)
        $join = (string) ($d['profile']['join_date'] ?? '');
        $s['effective_from'] = (string) ($s['effective_from'] ?? '') === '' ? $join : (string) $s['effective_from'];
        if ($join !== '' && $s['effective_from'] < $join) {
            $this->error('salary.effective_from', 'The salary effective date is before the join date.');
        }
    }

    /** The Salary Effective Date of the data: the join date when it was saved without one. */
    public static function salaryFrom(array $data): string
    {
        $from = (string) ($data['salary']['effective_from'] ?? '');

        return $from !== '' ? $from : (string) ($data['profile']['join_date'] ?? '');
    }

    private function individual(string $code): bool
    {
        $m = $this->master('/komponen_gaji', $code);
        $allowance = in_array($code, [$this->policies->value('pay', 'tp_code'), $this->policies->value('pay', 'ik_code')], true);

        // an individual deduction (e.g. D99) too, as in a salary decision (the user, 03-12-2026); an Editable item too, as the old
        // New Employee took (api-hris EmployeeController NEW_EMPLOYEE_KOMPONEN_GAJI_TYPES: Individual, Editable, Tunjangan Prestasi)
        return $m !== null && ! in_array($code, config('hris.basic_items'), true)
            && ($allowance || (in_array(strtolower((string) ($m['metode'] ?? '')), ['individual', 'editable'], true) && ($m['sistem'] ?? '') === ''));
    }

    /** @return string[] */
    private function templateItems(string $template): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ($this->master('/template_gaji', $template)['tpl_items'] ?? ''))), fn ($x) => $x !== ''));
    }

    private function basicItem(string $template): ?string
    {
        $items = $this->templateItems($template);

        return array_values(array_intersect($items, config('hris.basic_items')))[0] ?? $items[0] ?? null;
    }

    private function cards(array $d, ?int $id): void
    {
        $cards = $d['lists']['id_card'];
        if (! $cards) {
            $this->error('lists.id_card', 'Add at least one identity card.');
        }
        $kind = fn (string $t) => preg_match('/^KTP/i', $t) ? 'KTP' : (preg_match('/pas+por|kitas|kitap|visa|^SIM/i', $t) ? 'Limited' : 'Other');
        $seen = [];
        $mine = [];
        foreach ($cards as $i => $c) {
            $x = $c['data'];
            $t = $x['tipe'];
            if ($kind($t) === 'KTP' && $d['profile']['id_card_address'] === '') {
                $this->error('profile.id_card_address', 'Fill the address of the KTP.');
            }
            if ($x['exp'] === '' && ($kind($t) === 'Limited' || $x['seumur'] === 'No')) {
                $this->error("lists.id_card.$i.exp", "$t: fill the date until which it is valid.");
            }
            if (isset($seen[$t.$c['number']['hash']])) {
                $this->error("lists.id_card.$i.no", "$t: the same number is entered twice.");
            }
            $seen[$t.$c['number']['hash']] = true;
            if (! preg_match(config('hris_employee.shared_card'), $t) && ! empty($c['number']['hash'])) {
                $mine[mb_strtolower($t).'|'.$c['number']['hash']] = [$t, $i];
            }
        }
        foreach ($this->candidates($id) as $other) {
            foreach ($other['lists']['id_card'] as $c) {
                [$t, $i] = $mine[mb_strtolower($c['data']['tipe']).'|'.($c['number']['hash'] ?? '')] ?? [null, null];
                if ($t !== null) {
                    $this->error("lists.id_card.$i.no", "$t: this number is already used by another new employee.");
                }
            }
        }
        // UAT New Employee (11-12-2026): a number of an active employee is refused. A former employee with the same number and
        // the same birth date is allowed (a rehire done outside the rehire module); with another birth date it is refused.
        // The answer does not say who has the number.
        if ($mine) {
            $hashes = array_values(array_unique(array_map(fn ($k) => explode('|', $k, 2)[1], array_keys($mine))));
            foreach ($this->db()->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')->where('d.section', 'id_card')->where('d.is_active', true)
                ->whereIn('d.number_hash', $hashes)->get(['d.number_hash', 'd.type_code', 'd.data', 'e.employment_status', 'e.birth_date']) as $x) {
                $type = (string) ($x->type_code ?? (json_decode((string) $x->data, true)['tipe'] ?? ''));
                [$t, $i] = $mine[mb_strtolower($type).'|'.$x->number_hash] ?? [null, null];
                if ($t === null) {
                    continue;
                }
                if ($x->employment_status === 'Active') {
                    $this->error("lists.id_card.$i.no", "$t: this number is used by an active employee.");
                } elseif ((string) $x->birth_date !== $d['profile']['birth_date']) {
                    $this->error("lists.id_card.$i.no", "$t: this number is used by a former employee with another birth date.");
                }
            }
        }
    }

    private function bankAndBpjs(array &$d, ?int $id): void
    {
        $b = &$d['bank'];
        $account = $b['account'] ?? null;
        if ($b['account_type'] === '' && ($account || $b['bank_code'] !== '')) {
            $b['account_type'] = 'TAB';
        }
        if ($b['account_type'] === 'TAB') {
            if (! $account) {
                $this->error('bank.account', 'Fill the account number.');
            }
            if ($b['bank_code'] === '') {
                $this->error('bank.bank_code', 'Choose the bank.');
            }
            $b['account_holder'] = $b['account_holder'] === '' ? $d['profile']['full_name'] : mb_strtoupper(preg_replace('/\s+/u', ' ', $b['account_holder']));
            // UAT New Hire II (11-12-2026): the account holder is a name, checked as the full name
            $name = config('hris_employee.fields.full_name');
            if (! preg_match($name['pattern'], $b['account_holder'])) {
                $this->error('bank.account_holder', $name['message']);
            }
            foreach ($account ? $this->candidates($id) : [] as $other) {
                if ($other['bank']['bank_code'] === $b['bank_code'] && ($other['bank']['account']['hash'] ?? null) === $account['hash']) {
                    $this->error('bank.account', 'This account is already used by another new employee.');
                    break;
                }
            }
        }
        $h = &$d['bpjs_health'];
        $h['is_member'] = $h['is_member'] === '' ? 'Yes' : $h['is_member'];
        if ($h['is_member'] === 'No') {
            if ($h['reason_code'] === '') {
                $this->error('bpjs_health.reason_code', 'Choose why the employee is not registered.');
            }
            if (! empty($h['member_no']) || $h['registration_code'] !== '' || $h['effective_from'] !== '') {
                $this->error('bpjs_health.member_no', 'Leave the registration, number and date empty for an employee who is not registered.');
            }
        } elseif ($h['reason_code'] !== '') {
            $this->error('bpjs_health.reason_code', 'Only for an employee who is not registered.');
        }
        // UAT New Hire II (11-12-2026): a registered employee has a BPJS start date, from the join date on (empty = the join date)
        $join = $d['profile']['join_date'];
        foreach ($h['is_member'] === 'No' ? ['bpjs_employment'] : ['bpjs_health', 'bpjs_employment'] as $part) {
            $d[$part]['effective_from'] = $d[$part]['effective_from'] === '' ? $join : $d[$part]['effective_from'];
            if ($d[$part]['effective_from'] < $join) {
                $this->error("$part.effective_from", 'The BPJS start date is before the join date.');
            }
        }
        // PPh 21: all but the NPWP
        $t = &$d['tax'];
        if ($t['ptkp'] === '' && $this->final) {
            $this->error('tax.ptkp', 'Choose the PTKP status.');
        }
        // the PPh 21 template is the one that has the company as a member (the user, 11-12-2026); another template for an
        // employee is a C&B Diary exception. Without a member template the approval and the posting are refused.
        if (($company = (string) ($d['profile']['company_code'] ?? '')) !== '') {
            try {
                $t['pph_template'] = Membership::pphTemplate($company);
            } catch (HrisStop $x) {
                if ($this->final) {
                    $this->error('tax.pph_template', $x->getMessage());
                }
            }
        }
        if ($t['pph_template'] === '') {
            if ($this->final && $company === '') {
                $this->error('tax.pph_template', 'Choose the company first: the PPh 21 template is the one of the company.');
            }
        }
        $t['effective_from'] = $t['effective_from'] === '' ? $join : $t['effective_from'];
    }

    /**
     * UAT New Hire II (11-12-2026): the KPP and the BPJS registrations (NPP) follow the combination settings and the BPJS TK template
     * follows the location, at save: a missing setting is shown on the form, not when posting.
     */
    private function mappings(array &$d): void
    {
        $p = $d['profile'];
        $e = ['company' => (string) $p['company_code'], 'location' => (string) $p['physical_location_code'], 'level' => (string) $p['job_level_code']];
        if (in_array('', $e, true)) {
            return;
        }
        $e['payroll_location'] = (string) ($p['payroll_location_code'] ?? '');
        $e['type'] = (string) ($p['employee_type_code'] ?? '');
        // BU BPJS Kesehatan › Members "Not registered" (e.g. every Magang): not a member, with the reason of the combination
        if (($why = Membership::notRegistered($e)) !== null) {
            $d['bpjs_health'] = array_replace($d['bpjs_health'], ['is_member' => 'No', 'registration_code' => '', 'member_no' => null, 'effective_from' => '']
                + ($why !== '' ? ['reason_code' => $why] : []));
        }
        $kinds = ['KPP' => ['tax', 'kpp'], 'BPJS_EMPLOYMENT' => ['bpjs_employment', 'registration_code']]
            + ($d['bpjs_health']['is_member'] === 'No' ? [] : ['BPJS_HEALTH' => ['bpjs_health', 'registration_code']]);
        foreach ($kinds as $kind => [$part, $k]) {
            try {
                $code = Membership::resolve($e, [$kind])[$kind];
            } catch (HrisStop $x) {
                $this->error("$part.$k", $x->getMessage());

                continue;
            }
            if ($code !== null) {
                $d[$part][$k] = $code;
            }
        }
        // the template of the payroll location is the default; an expatriate, aviation or consultant template stays when chosen
        // (data of 11-12-2026: those differ per employee, not per location)
        $template = (string) ($this->master('/lokasi', (string) $p['payroll_location_code'])['kode_bpjs_tk'] ?? '');
        if ($template !== '' && $d['bpjs_employment']['template'] === '') {
            $d['bpjs_employment']['template'] = $template;
        }
    }

    /** Why this employee ID cannot be used, or null. The answer does not say who uses it. */
    private function taken(string $no, ?int $id): ?string
    {
        if ($this->db()->table('employees')->where('employee_no', $no)->lockForUpdate()->exists()) {
            return 'This employee ID is already used.';
        }

        return $this->db()->table('transactions')->where('type', config('hris_new_employee.type'))->where('number', $no)->when($id, fn ($q) => $q->where('id', '<>', $id))
            ->lockForUpdate()->exists() ? 'This employee ID is already reserved by another new employee.' : null;
    }

    /** The other new employees that are not posted or canceled. @return iterable<array> */
    private function candidates(?int $id): iterable
    {
        foreach ($this->db()->table('transactions')->where('type', config('hris_new_employee.type'))->whereIn('status', ['Open', 'Approved'])->where('is_historical', false)
            ->when($id, fn ($q) => $q->where('id', '<>', $id))->get(['data']) as $t) {
            yield json_decode($t->data, true);
        }
    }

    private function part(string $part, array $fields, mixed $in, array $old): array
    {
        $out = $this->fields($part, $fields, $in, array_filter($old, fn ($v) => ! is_array($v)) + array_map(fn ($v) => 'kept', array_filter($old, 'is_array')));
        foreach (config('hris_new_employee.secrets') as $path => $purpose) {
            [$p, $k] = explode('.', $path);
            if ($p !== $part) {
                continue;
            }
            $out[$k] = array_key_exists($k, $out) ? $this->sealed($purpose, $out[$k]) : ($old[$k] ?? null);
        }

        return $out;
    }

    private function lists(mixed $in, array $old): array
    {
        $out = array_fill_keys(self::LISTS, []);
        if (! is_array($in)) {
            $this->error('lists', 'This value is not allowed.');

            return $out;
        }
        $this->known($in, self::LISTS, 'lists.');
        foreach (self::LISTS as $list) {
            $rows = $in[$list] ?? [];
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 50) {
                $this->error("lists.$list", 'Use a list of at most 50 rows.');

                continue;
            }
            $s = config("hris_employee.sections.$list");
            $saved = array_column($old[$list] ?? [], null, 'key');
            $next = max([0, ...array_keys($saved)]);
            $used = [];
            foreach ($rows as $i => $row) {
                $key = is_array($row) ? ($row['key'] ?? null) : null;
                $was = is_int($key) ? $saved[$key] ?? null : null;
                if (! is_array($row) || ($key !== null && (! $was || isset($used[$key])))) {
                    $this->error("lists.$list.$i", 'This row is not known. Reload the page and try again.');

                    continue;
                }
                unset($row['key']);
                $key ??= ++$next;
                $used[$key] = true;
                if ($list === 'education') {
                    $row += ['tipe' => 'Formal'];
                }
                $no = $s['number'] ?? null;
                $data = $this->fields("lists.$list.$i", $s['fields'], $row, ($was['data'] ?? []) + ($no && ! empty($was['number']) ? [$no => 'kept'] : []));
                // the card number fits its type of the master (UAT New Employee, 11-12-2026)
                // (read from what was sent, so it is also shown when another field of the card is wrong)
                if ($list === 'id_card' && is_scalar($row['no'] ?? null) && trim((string) $row['no']) !== '' && is_scalar($row['tipe'] ?? null)
                    && ($why = $this->details->cardProblem(trim((string) $row['tipe']), trim((string) $row['no']))) !== null) {
                    $this->error("lists.$list.$i.no", $why);
                }
                $item = ['key' => $key, 'data' => $data];
                if ($no) {
                    $item['number'] = array_key_exists($no, $data) ? $this->sealed('employee:'.$list, $data[$no]) : ($was['number'] ?? null);
                    unset($item['data'][$no]);
                }
                if (! $this->errors) {
                    // the same checks as in Personal Data Center, such as a card of another employee
                    try {
                        $this->details->columns(0, null, $list, $item['data'], [], $this->number('number', $item['number'] ?? null));
                    } catch (ValidationException $e) {
                        foreach ($e->errors() as $k => $m) {
                            $this->error("lists.$list.$i.$k", $m[0]);
                        }
                    }
                }
                $out[$list][] = $item;
            }
        }

        return $out;
    }

    private function fields(string $path, array $fields, mixed $in, array $old): array
    {
        if (! is_array($in)) {
            $this->error($path, 'This value is not allowed.');

            return array_fill_keys(array_keys($fields), '');
        }
        try {
            return $this->rules->check($fields, $in, $old);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $k => $m) {
                $this->error("$path.$k", $m[0]);
            }

            return array_fill_keys(array_keys($fields), '');
        }
    }

    private function known(array $in, array $names, string $path): void
    {
        foreach (array_diff(array_keys($in), $names) as $k) {
            $this->error($path.mb_substr((string) $k, 0, 50), 'This field is not known.');
        }
    }

    private function error(string $path, string $message): void
    {
        $this->errors[$path] ??= [$message];
    }

    private function stop(): void
    {
        if ($this->errors) {
            throw ValidationException::withMessages($this->errors);
        }
    }

    /** @return ?array{encrypted:string, hash:string, last4:?string} */
    private function sealed(string $purpose, string $value): ?array
    {
        $s = $this->details->sealed('n', $purpose, $value);

        return $s['n_encrypted'] === null ? null : ['encrypted' => $s['n_encrypted'], 'hash' => $s['n_hash'], 'last4' => $s['n_last4']];
    }

    private function number(string $column, ?array $sealed): array
    {
        return [$column.'_encrypted' => $sealed['encrypted'] ?? null, $column.'_hash' => $sealed['hash'] ?? null, $column.'_last4' => $sealed['last4'] ?? null];
    }

    private function shown(?array $sealed, string $purpose): ?string
    {
        if (! request()->isMethod('GET')) {
            return SensitiveData::mask($sealed['last4'] ?? null, $sealed !== null);
        }

        return $sealed ? app(SensitiveData::class)->open($purpose, $sealed['encrypted'] ?? null) : null;
    }

    private function master(string $collection, string $key, ?string $column = null): mixed
    {
        $m = $this->db()->table('master_records')->where('collection', $collection)->where('record_key', $key)->first(['name', 'data']);

        return $column !== null ? $m?->{$column} : ($m ? (json_decode($m->data, true) ?: []) : null);
    }

    private function masters(string $collection, callable $where, bool $byKey = false): array
    {
        $out = [];
        foreach ($this->db()->table('master_records')->where('collection', $collection)->where('status', 'Active')->orderBy('id')->get(['record_key', 'data']) as $m) {
            $data = json_decode($m->data, true) ?: [];
            if ($where($data)) {
                $byKey ? $out[$m->record_key] = $data : $out[] = $data;
            }
        }

        return $out;
    }

    private function firstActive(string $collection): ?string
    {
        return $this->db()->table('master_records')->where('collection', $collection)->where('status', 'Active')->orderBy('id')->value('record_key');
    }

    private function db()
    {
        return DB::connection('hris');
    }
}

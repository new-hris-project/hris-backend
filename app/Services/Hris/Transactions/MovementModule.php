<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\PolicyService;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Personnel Change Notice. What a type may or must change is set in the PCN Type master; there are no rules per type in
 * the code. A proposed value that equals the current value means "no change". The cost center does not change.
 */
class MovementModule extends EmployeeModule
{
    /** field => [column of the employee, name] */
    private const FIELDS = [
        'after_company' => ['company_code', 'Company'],
        'after_location' => ['physical_location_code', 'Work Location'],
        // the payroll location may change with a PCN too (the user, 05-12-2026)
        'after_payroll_location' => ['payroll_location_code', 'Payroll Location'],
        'after_department' => ['department_code', 'Organization'],
        'after' => ['job_title_code', 'Job Title'],
        'after_level' => ['job_level_code', 'Job Level'],
        'after_type' => ['employee_type_code', 'Employment Type'],
    ];

    private const CONTRACT = ['kontrak_mulai', 'kontrak_bulan', 'kontrak_selesai'];

    public function prepare(array $data, ?object $employee = null): array
    {
        if (! $employee) {
            return $data;
        }
        $type = $this->type($data['tipe_pcn']);
        $typed = (string) ($data['after_type'] ?? '');
        foreach (self::FIELDS as $field => [$column]) {
            if (mb_strtolower($data[$field]) === mb_strtolower((string) $employee->{$column})) {
                $data[$field] = '';
            }
        }
        $to = (string) ($type['r_to'] ?? '');
        if ($data['after_type'] === '' && $to !== '' && $to !== $employee->employee_type_code) {
            $data['after_type'] = $to;
        }
        // acting (a Promotion to the employment type Acting, the user, 03-12-2026): it starts on the effective date and lasts the
        // months that are given; the end is worked out. Without months the Months of the Employment Type master are taken
        // (findings 11-12-2026: ACTING has 6 months in the master)
        // an acting extension (UAT 11-12-2026): the employee is Acting already and the PCN keeps Acting (the type gives Acting, or
        // Acting is chosen); the employment type does not change, the acting runs the months that are given from the effective date
        $extend = ! $this->acting($data) && $this->isActing((string) $employee->employee_type_code) && ($this->isActing($typed) || $this->isActing($to));
        $acting = $this->acting($data) || $extend;
        // the months that are given are used; the Months of the Employment Type master only when none are given (UAT 11-12-2026)
        if ($acting && $this->months((string) ($data['acting_bulan'] ?? '')) < 1) {
            $master = $this->typeMonths($extend ? (string) $employee->employee_type_code : (string) $data['after_type']);
            if ($master > 0) {
                $data['acting_bulan'] = (string) $master;
            }
        }
        $data['acting_selesai'] = $acting && $this->months($data['acting_bulan'] ?? '') > 0 ? $this->end($data['tanggal_efektif'], $this->months($data['acting_bulan'])) : '';
        // the payroll location follows the Company Location mapping (UAT 11-12-2026): with another company and no payroll location
        // given, the work location becomes the payroll location when it is a location of the new company
        if ($data['after_company'] !== '' && $data['after_payroll_location'] === '') {
            $places = $this->companyPlaces($data['after_company']);
            $work = $data['after_location'] !== '' ? $data['after_location'] : (string) $employee->physical_location_code;
            if ($places && ! in_array((string) $employee->payroll_location_code, $places, true) && in_array($work, $places, true)) {
                $data['after_payroll_location'] = $work;
            }
        }
        // contract extension (the user, 03-12-2026): the start is always the Effective Date;
        // the user gives the months, the end date, or both. Without months they come from the end date.
        if (($type['r_contract'] ?? '') === 'Yes') {
            $start = $this->contract(['kontrak_bulan' => '1'] + $data, $employee)[0];
            $data['kontrak_mulai'] = $start;
            if ($this->months($data['kontrak_bulan']) < 1 && $data['kontrak_selesai'] !== '') {
                for ($n = 1; $n <= 600; $n++) {
                    if ($this->end($start, $n) === $data['kontrak_selesai']) {
                        $data['kontrak_bulan'] = (string) $n;
                        break;
                    }
                }
            }
            if ($this->months($data['kontrak_bulan']) > 0 && $data['kontrak_selesai'] === '') {
                $data['kontrak_selesai'] = $this->end($start, $this->months($data['kontrak_bulan']));
            }
        }

        return $data;
    }

    /** True while PcnDue applies a scheduled PCN: the dates and the KPP deadline were checked when it was entered. */
    private bool $applying = false;

    /**
     * The rules again when a scheduled PCN that was entered after another scheduled PCN of the employee is applied: then the
     * employee is as the earlier one left it. @return array<string, string>
     */
    public function applyProblems(array $data, object $employee, int $id): array
    {
        $this->applying = true;
        try {
            return $this->problems($this->prepare($data, $employee), $employee, $id);
        } finally {
            $this->applying = false;
        }
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        // no proposed change before the PCN Type is chosen (the user, 17-12-2026, A4-12): the type decides what may change
        if (($why = $this->typeFirst($data)) !== null) {
            return ['tipe_pcn' => $why];
        }
        $type = $this->type($data['tipe_pcn']);
        // an earlier PCN of the employee is posted and waits for its date: the employee changes then, so only the dates now;
        // the rest is checked when this one is applied (the user, 12-12-2026)
        if (! $this->applying && $this->earlierScheduled($employee, (string) $data['tanggal_efektif'], $id)) {
            $loc = ($why = $this->locationDateProblem($data, $employee)) !== null ? ['tanggal_awal_lokasi_fisik' => $why] : [];

            return $this->dateProblems($type, $data, $employee, $id) + $loc + $this->companyProblem($type, $data, $employee) + $this->titleLevelProblem($data, $employee, true);
        }
        $name = $data['tipe_pcn'];
        $list = fn (string $k) => array_values(array_filter(array_map('trim', explode(',', (string) ($type[$k] ?? ''))), fn ($x) => $x !== ''));
        $to = (string) ($type['r_to'] ?? '');
        $extends = ($type['r_contract'] ?? '') === 'Yes';
        // a field that the type may not change is never required (the PCN Type master can tick both by mistake). A type with the
        // list "Data that this type changes" (may_change, 17-12-2026) requires nothing; only its Company must change when ticked
        $required = self::mayChange($type) !== null ? [] : array_values(array_diff($list('req_changes'), $this->noChange($type)));
        $out = [];

        foreach ($required as $k) {
            if (isset(self::FIELDS[$k]) && $data[$k] === '') {
                $out[$k] = self::FIELDS[$k][1]." must change for $name.";
            }
        }
        // a PCN that changes nothing is refused (UAT 11-12-2026), also when the type has required fields or an employment type after posting
        $actingRun = $this->acting($data) || ($this->isActing((string) $employee->employee_type_code) && ($data['acting_selesai'] ?? '') !== '');
        if (! $extends && ! $actingRun && ! array_filter(array_keys(self::FIELDS), fn ($k) => $data[$k] !== '')) {
            $out['after'] ??= 'Nothing changes: fill at least one proposed change that differs from the current data.';
        }
        foreach ($this->noChange($type) as $k) {
            if (isset(self::FIELDS[$k]) && $data[$k] !== '') {
                $out[$k] = self::FIELDS[$k][1]." may not be changed by $name.";
            }
        }
        // the Work Location may start before the Effective Date (the user, 10-12-2026: work location 01-12, company 01-01); the payroll reads each from its own date

        // employment type
        $from = $list('r_from');
        if ($from && ! in_array($employee->employee_type_code, $from, true)) {
            $out['tipe_pcn'] = "$name is only for employees with the type ".implode(' / ', $from).'; this employee is '.$employee->employee_type_code.'.';
        }
        $allowed = $list('emp_types');
        if ($to !== '') {
            $allowed[] = $to;
        }
        if ($data['after_type'] !== '' && $allowed && ! in_array($data['after_type'], $allowed, true)) {
            $out['after_type'] = $data['after_type']." is not allowed for $name.";
        }

        // company (PCN Type › Company Rule)
        if (self::companyRule($type) === 'Must change' && $data['after_company'] === '') {
            $out['after_company'] = "$name needs another company.";
        }
        $out += $this->companyProblem($type, $data, $employee);

        // the payroll location is a location of the company (Company Location); the work location may be any location of the data access
        if ($data['after_company'] !== '' || $data['after_payroll_location'] !== '') {
            $co = $data['after_company'] !== '' ? $data['after_company'] : (string) $employee->company_code;
            $pay = $data['after_payroll_location'] !== '' ? $data['after_payroll_location'] : (string) $employee->payroll_location_code;
            $places = DB::connection('hris')->table('master_records')->where('collection', '/detail_perusahaan')->where('status', 'Active')->get(['data'])
                ->map(fn ($m) => json_decode((string) $m->data, true) ?: [])->filter(fn ($m) => ($m['kode_perusahaan'] ?? '') === $co)->pluck('kode_lokasi')->all();
            if ($places && ! in_array($pay, $places, true)) {
                $out['after_payroll_location'] = $data['after_payroll_location'] !== '' ? 'This is not a location of the company (Company Location).'
                    : 'The current payroll location is not a location of the new company: choose its payroll location.';
            }
        }

        // the PPh 21 template follows the new company (members of PPh 21 Template, the user, 11-12-2026)
        if ($data['after_company'] !== '' && ! isset($out['after_company'])) {
            try {
                Membership::pphTemplate((string) $data['after_company']);
            } catch (\App\Http\Controllers\Hris\HrisStop $x) {
                $out['after_company'] = $x->getMessage();
            }
        }

        $out += $this->followProblems($data, $employee);
        // not when a posted PCN is applied on its date: it was checked when it was entered
        if (! $this->applying && ! isset($out['after_department']) && ($why = $this->departmentNotAtLocation($data, $employee)) !== null) {
            $out['after_department'] = $why;
        }
        if (! $this->applying && ($why = $this->kppClosed($data, $employee))) {
            $out['tanggal_efektif'] = $why;
        }
        // the KPP and BU BPJS settings are checked when the data is entered, not only when posting (UAT 11-12-2026)
        if (($why = $this->mappingProblem($data, $employee)) !== null) {
            $field = $data['after_company'] !== '' ? 'after_company' : ($data['after_location'] !== '' ? 'after_location' : ($data['after_payroll_location'] !== '' ? 'after_payroll_location' : 'after_level'));
            $out[$field] ??= $why;
        }
        foreach ($this->dateProblems($type, $data, $employee, $id) as $k => $why) {
            $out[$k] ??= $why;
        }
        if (! $this->applying && ($why = $this->locationDateProblem($data, $employee)) !== null) {
            $out['tanggal_awal_lokasi_fisik'] ??= $why;
        }

        $level = $this->levelProblem($type, $data, $employee);
        if ($level !== null) {
            $out['after_level'] = "$name needs $level.";
        }
        // every new PCN ends with a job level of the job title (the user, 17-12-2026); a posted PCN applied on its date is not checked again
        if (! $this->applying) {
            $out += $this->titleLevelProblem($data, $employee, false, $type);
        }

        if ($actingRun && $this->months($data['acting_bulan'] ?? '') < 1) {
            $out['acting_bulan'] = 'Fill the acting period in months (it starts on the effective date).';
        } elseif (! $actingRun && ($data['acting_bulan'] ?? '') !== '') {
            $out['acting_bulan'] = 'Only when the employment type becomes Acting.';
        }

        // a C&B Diary exception that this PCN changes needs the choice Replace Yes / No (the user, 16-12-2026); not when a posted PCN is applied on its date
        if (! $this->applying && ($why = $this->cnbProblem($data, $employee)) !== null) {
            $out['cnb_replace'] = $why;
        }

        return $out + $this->contractProblems($extends, $name, $data, $employee);
    }

    /** The C&B Diary choice that is missing, or null (only an employee with an Active C&B Diary is checked). */
    private function cnbProblem(array $data, object $employee): ?string
    {
        if (($data['tanggal_efektif'] ?? '') === '' || ! app(\App\Services\Hris\ModuleStore::class)->query(\App\Services\Hris\Payroll\CnbDiary::COLLECTION)
            ->where('employee_id', $employee->id)->where('status', 'Active')->exists()) {
            return null;
        }
        try {
            $effects = $this->effects($data, $employee, false);
        } catch (\Throwable) {
            return null;
        }

        return \App\Services\Hris\Payroll\CnbDiary::pcnProblem($effects['cnb'] ?? [], (string) ($data['cnb_replace'] ?? ''));
    }

    /**
     * The organization after this PCN (company, work location, organization, job level), which must be in the data access of
     * the user; null when the PCN changes none of them.
     */
    public function target(array $data, object $employee): ?array
    {
        if (($data['after_company'] ?? '') === '' && ($data['after_location'] ?? '') === '' && ($data['after_department'] ?? '') === '' && ($data['after_level'] ?? '') === '') {
            return null;
        }
        $v = fn (string $f, string $col) => ($data[$f] ?? '') !== '' ? (string) $data[$f] : (string) $employee->{$col};

        return ['company' => $v('after_company', 'company_code'), 'location' => $v('after_location', 'physical_location_code'),
            'department' => $v('after_department', 'department_code'), 'job_level' => $v('after_level', 'job_level_code')];
    }

    /** PCN rules follow the PCN of an earlier date, so they are checked on approval (decision of the user, 03-12-2026). */
    public function checksOnApproval(): bool
    {
        return true;
    }

    /**
     * Saving checks what approving checks (UAT 11-12-2026: the problems showed only on Approve). When an earlier PCN of the
     * employee is still in progress or approved, the employee changes when that one is posted: then only the dates are
     * checked now, and the rest again on approval (decision of 03-12-2026).
     */
    public function saveProblems(array $data, object $employee, ?int $id): array
    {
        if ($this->earlierPending($employee, (string) $data['tanggal_efektif'], $id) || $this->earlierScheduled($employee, (string) $data['tanggal_efektif'], $id)) {
            if (($why = $this->typeFirst($data)) !== null) {
                return ['tipe_pcn' => $why];
            }
            $type = $this->type($data['tipe_pcn']);
            $loc = ($why = $this->locationDateProblem($data, $employee)) !== null ? ['tanggal_awal_lokasi_fisik' => $why] : [];

            return $this->dateProblems($type, $data, $employee, $id) + $loc + $this->companyProblem($type, $data, $employee) + $this->titleLevelProblem($data, $employee, true);
        }

        return $this->problems($this->prepare($data, $employee), $employee, $id);
    }

    public function savedProblems(array $data): array
    {
        $out = [];
        // Policy PCN "Limitation PCN Effective Date": the effective date is on day 1 to N of its month (the user, 09-12-2026)
        $last = (int) $this->policy('pcn_lim_day');
        if ($this->policy('pcn_lim') === 'Yes' && $last > 0 && preg_match('/^\d{4}-\d\d-(\d\d)$/', $data['tanggal_efektif'], $m) && (int) $m[1] > $last) {
            $out['tanggal_efektif'] = "The policy allows an effective date from day 1 to day $last of a month.";
        }

        return $out;
    }

    /**
     * A PCN may be approved and posted before its effective date (the user, 12-12-2026): posted early, it waits as a scheduled
     * PCN and changes the employee on its effective date (PcnDue). This replaces "not approved or posted before its date" of 03-12.
     */
    public function notDue(array $data): ?string
    {
        return null;
    }

    /** Personnel Policy › PCN "Post a PCN at most this many days before its effective date" (default 30; the user, 12-12-2026) */
    private function tooEarly(string $date): ?string
    {
        $set = trim($this->policy('pcn_ahead_days'));
        $days = $set !== '' && is_numeric($set) && (int) $set >= 0 ? (int) $set : 30;
        $last = date('Y-m-d', strtotime(HrisTime::today()." +$days days"));

        return $date > $last ? 'The effective date is more than '.$days.' days ahead: a PCN can be saved and posted at most '.$days
            .' days before its effective date (Personnel Policy). The latest allowed effective date today is '.date('d-m-Y', strtotime($last)).'.' : null;
    }

    /** A posted PCN of the employee before this date that still waits for its effective date. */
    private function earlierScheduled(object $employee, string $date, ?int $id): bool
    {
        return DB::connection('hris')->table('transactions')->where('type', '/employee_movement')->where('employee_id', $employee->id)->where('status', 'Posted')
            ->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->where('effective_date', '<', $date)->where('effective_date', '>', HrisTime::today())
            ->pluck('undo_data')->contains(fn ($u) => self::waiting($u));
    }

    /** True when a posted PCN waits for its effective date: its posting changed nothing yet (undo data of post()). */
    public static function waiting(?string $undo): bool
    {
        return ! empty((json_decode((string) $undo, true) ?: [])['scheduled']);
    }

    /** Policy PCN "Not Allow to approve PCN that already past the effective date" (the user, 09-12-2026) */
    public function refusesApproval(array $data): ?string
    {
        return $this->policy('pcn_appr_past') === 'Yes' && $data['tanggal_efektif'] < HrisTime::today()
            ? 'The policy does not allow approving a PCN after its effective date ('.$data['tanggal_efektif'].'). Nothing was changed.' : null;
    }

    /** Policy PCN "Enable to change Effective Date when Posting PCN" (the user, 09-12-2026) */
    public function dateOnPost(): ?string
    {
        return $this->policy('pcn_post_date') === 'Yes' ? 'tanggal_efektif' : null;
    }

    private function policy(string $key): string
    {
        return (string) (app(PolicyService::class)->value('emp', $key) ?? '');
    }

    /**
     * The date from which the KPP or the BPJS TK registration of this PCN counts. The KPP always starts on the PCN effective date:
     * a PCN that changes it is refused once the payroll before it is processed (kppClosed, the user 11-12-2026; this replaces
     * the KPP settings of 09-12-2026). The BPJS TK follows the Policy PCN: the effective date, or the next month when the payroll
     * of the PCN month is already processed.
     */
    private function membershipDate(int $employee, string $kind, string $date): string
    {
        if ($kind === 'KPP') {
            return $date;
        }
        $setting = $this->policy('pcn_bpjstk') ?: 'Same as PCN effective date';
        if ($setting !== 'Postponed 1 month') {
            return $date;
        }
        $processed = DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')
            ->where('r.employee_id', $employee)->where('p.type', 'Salary')->where('p.period', substr($date, 0, 7))->where('r.status', '<>', 'Replaced')->exists();

        return $processed ? (new DateTimeImmutable(substr($date, 0, 7).'-01'))->modify('+1 month')->format('Y-m-d') : $date;
    }

    /**
     * Policy PCN "KPP change: payroll months before the effective month that must still be open" (default 1; 0 = no check).
     * The user, 11-12-2026: "PCN perubahan KPP hrs diinputkan sblm proses payroll" - a KPP change on 01-12-2026 needs the payroll
     * of November still open, so the PPh 21 of the old KPP is closed in November; entered after it, 01-01-2027 at the earliest.
     */
    private function kppClose(): int
    {
        $v = $this->policy('pcn_kpp_close');

        return $v === '' ? 1 : max(0, min(12, (int) $v));
    }

    /** [old KPP, new KPP] when this PCN changes the KPP of the employee, else null. */
    private function kppChange(array $data, object $employee): ?array
    {
        if (($data['after_company'] ?? '') === '' && ($data['after_location'] ?? '') === '' && ($data['after_payroll_location'] ?? '') === '' && ($data['after_level'] ?? '') === '') {
            return null;
        }
        $v = fn (string $f, string $col) => ($data[$f] ?? '') !== '' ? (string) $data[$f] : (string) $employee->{$col};
        try {
            $new = Membership::resolve(['company' => $v('after_company', 'company_code'), 'location' => $v('after_location', 'physical_location_code'),
                'payroll_location' => $v('after_payroll_location', 'payroll_location_code'), 'level' => $v('after_level', 'job_level_code')], ['KPP'])['KPP'] ?? null;
        } catch (\App\Http\Controllers\Hris\HrisStop) {
            return null;
        }
        $date = ($data['tanggal_efektif'] ?? '') !== '' ? $data['tanggal_efektif'] : HrisTime::today();
        $old = (string) DB::connection('hris')->table('employee_assignments')->where('employee_id', $employee->id)->where('type', 'KPP')->where('is_active', true)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->orderByDesc('effective_from')->value('code');

        return $new === null || $new === $old ? null : [$old, $new];
    }

    /** Why this PCN cannot change the KPP on its effective date: a payroll month before it that must stay open is processed. */
    private function kppClosed(array $data, object $employee): ?string
    {
        $n = $this->kppClose();
        $date = (string) ($data['tanggal_efektif'] ?? '');
        if ($n < 1 || $date === '' || ! ($kpp = $this->kppChange($data, $employee))) {
            return null;
        }
        $first = (new DateTimeImmutable(substr($date, 0, 7).'-01'))->modify("-$n months")->format('Y-m');
        $months = array_keys(app(\App\Services\Hris\PayrollMonthLock::class)->employee((int) $employee->id, $first));
        if (! $months) {
            return null;
        }
        $earliest = (new DateTimeImmutable(end($months).'-01'))->modify('+'.($n + 1).' months')->format('d-m-Y');

        return 'This PCN changes the KPP'.($kpp[0] !== '' ? ' from '.$kpp[0] : '').' to '.$kpp[1].'. The payroll of '.implode(', ', $months).' is already processed, so the PPh 21 of the old KPP'
            .' cannot be closed before the change. Enter a KPP change before the payroll of the month before it is processed. This PCN can be effective from '.$earliest.' at the earliest.';
    }

    /**
     * What posting this PCN also changes, shown in the form, the detail and on approval (UAT 09-12-2026): the KPP and the BU
     * BPJS TK / Kesehatan by the combination settings, the PPh 21 and BPJS templates (they stay), the items of Salary by
     * Criteria whose mapped amount changes, and the Salary by Schedule rows of the criteria items paid by schedule. Amounts only for a user
     * who may open the menu of the amounts ($amounts).
     */
    public function effects(array $data, object $employee, bool $amounts): array
    {
        $db = DB::connection('hris');
        $date = $data['tanggal_efektif'] !== '' ? $data['tanggal_efektif'] : HrisTime::today();
        $v = fn (string $f, string $col) => ($data[$f] ?? '') !== '' ? (string) $data[$f] : (string) $employee->{$col};
        $name = fn (string $c, ?string $k) => $k === null || $k === '' ? '' : (($n = $db->table('master_records')->where('collection', $c)->where('record_key', $k)->value('name')) ? "$k - $n" : $k);
        $assigned = fn (string $type, string $col) => $db->table('employee_assignments')->where('employee_id', $employee->id)->where('type', $type)->where('is_active', true)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->orderByDesc('effective_from')->value($col);
        $out = ['memberships' => [], 'criteria' => [], 'schedule' => ['add' => [], 'close' => [], 'cancel' => []], 'warnings' => []];

        // KPP and BU BPJS
        if (($data['after_company'] ?? '') !== '' || ($data['after_location'] ?? '') !== '' || ($data['after_payroll_location'] ?? '') !== '' || ($data['after_level'] ?? '') !== '') {
            try {
                $codes = Membership::resolve(['company' => $v('after_company', 'company_code'), 'location' => $v('after_location', 'physical_location_code'),
                    'payroll_location' => $v('after_payroll_location', 'payroll_location_code'), 'level' => $v('after_level', 'job_level_code')]);
            } catch (\App\Http\Controllers\Hris\HrisStop $e) {
                $codes = [];
                $out['warnings'][] = $e->getMessage();
            }
            foreach ([['KPP', 'code', '/kpp', 'KPP'], ['BPJS_EMPLOYMENT', 'registration_code', '/npp_bpjs_tk', 'BU BPJS TK (NPP)'], ['BPJS_HEALTH', 'registration_code', '/npp_bpjs_kes', 'BU BPJS Kesehatan']] as [$kind, $col, $c, $label]) {
                $new = $codes[$kind] ?? null;
                if ($new === null) {
                    continue;
                }
                $old = (string) $assigned($kind, $col);
                if ($old === $new || ($old === '' && $kind !== 'KPP')) {
                    continue;
                }
                $at = in_array($kind, ['KPP', 'BPJS_EMPLOYMENT'], true) ? $this->membershipDate((int) $employee->id, $kind, $date) : $date;
                $out['memberships'][] = ['label' => $label, 'from' => $name($c, $old), 'to' => $name($c, $new), 'date' => $at];
                if ($kind === 'KPP') {
                    $out['warnings'][] = "The KPP changes from $at. The PPh 21 of ".$name($c, $old).' is closed in the payroll of the month before: post this PCN before that payroll is processed.';
                }
            }
        }
        // the PPh 21 template follows a new company (members of PPh 21 Template, the user, 11-12-2026)
        $pph = null;
        if (($data['after_company'] ?? '') !== '') {
            try {
                $pph = Membership::pphTemplate((string) $data['after_company']);
            } catch (\App\Http\Controllers\Hris\HrisStop $e) {
                $out['warnings'][] = $e->getMessage();
            }
            $old = (string) $assigned('PPH_TEMPLATE', 'code');
            if ($pph !== null && $pph !== $old) {
                $out['memberships'][] = ['label' => 'PPh 21 template', 'from' => $name('/pph_template', $old), 'to' => $name('/pph_template', $pph), 'date' => $date];
            }
        }
        // the BPJS templates are not changed by a PCN: a new BU BPJS keeps the template of the employee
        foreach (array_filter([$pph === null ? ['PPH_TEMPLATE', '/pph_template', 'PPh 21 template'] : null, ['BPJS_EMPLOYMENT', '/bpjs_tk', 'BPJS TK template'], ['BPJS_HEALTH', '/bpjs_kesehatan', 'BPJS Kesehatan template']]) as [$kind, $c, $label]) {
            $code = (string) $assigned($kind, 'code');
            if ($code !== '') {
                $out['memberships'][] = ['label' => $label, 'from' => $name($c, $code), 'to' => '', 'date' => '', 'note' => 'stays'];
            }
        }

        // the allowances follow the Work Location Start Date when the work location changes (the user, 17-12-2026, A4-16)
        $alw = self::allowanceDate($data) ?: $date;
        // Salary by Criteria: the mapped amount before and after
        if (array_filter(array_keys(self::FIELDS), fn ($k) => ($data[$k] ?? '') !== '')) {
            $p = substr($alw, 0, 7);
            $pd = app(\App\Services\Hris\Payroll\PayrollData::class)->load([(int) $employee->id], substr($p, 0, 4));
            $e = $pd->employee((int) $employee->id, $p);
            $job = ['company' => $e['company'], 'location' => $e['location'], 'payroll_location' => $e['payroll_location'] ?? '', 'department' => $e['department'], 'title' => $e['title'], 'level' => $e['level'], 'type' => $e['type'], 'poh' => $e['poh'] ?? ''];
            $engine = new \App\Services\Hris\Payroll\Engine($pd);
            $before = $engine->criteriaMapped($job, $p);
            foreach (['company' => 'after_company', 'location' => 'after_location', 'payroll_location' => 'after_payroll_location', 'department' => 'after_department', 'title' => 'after', 'level' => 'after_level', 'type' => 'after_type'] as $k => $f) {
                if (($data[$f] ?? '') !== '') {
                    $job[$k] = (string) $data[$f];
                }
            }
            $after = $engine->criteriaMapped($job, $p);
            $sk = $pd->individual((int) $employee->id, $alw);
            foreach ($after as $code => $a) {
                $b = $before[$code] ?? \App\Services\Hris\Payroll\Q::n(0);
                if ($a->isEqualTo($b)) {
                    continue;
                }
                $fromSk = isset($sk[$code]);
                $out['criteria'][] = ['code' => $code, 'name' => $name('/komponen_gaji', $code), 'from' => $amounts ? \App\Services\Hris\Payroll\Q::text($b) : null, 'to' => $amounts ? \App\Services\Hris\Payroll\Q::text($a) : null,
                    'date' => $alw,
                    'note' => $fromSk ? ($a->isZero() ? 'Paid from the salary decision: it stops from the date in From (no amount at the new job and place).' : 'Paid from the salary decision: the new amount is paid from the date in From.') : ''];
            }
        }

        // Salary by Criteria paid by Salary by Schedule (STT, communication allowance) for the new job and place
        $after = [];
        foreach (self::FIELDS as $f => [$col]) {
            if (($data[$f] ?? '') !== '') {
                $after[$col] = (string) $data[$f];
            }
        }
        $plan = $after ? PcnSchedule::plan($employee, $after, $alw) : ['add' => [], 'close' => [], 'cancel' => [], 'warnings' => []];
        array_push($out['warnings'], ...$plan['warnings']);
        foreach ($plan['add'] as [$item, $amount, $every, $from, $to]) {
            $out['schedule']['add'][] = ['code' => $item, 'name' => $name('/komponen_gaji', $item), 'amount' => $amounts ? (string) $amount : null, 'every' => $every, 'from' => $from, 'until' => $to];
        }
        foreach ($plan['cancel'] as [, $item, $amount, $every, $from]) {
            $out['schedule']['cancel'][] = ['code' => $item, 'name' => $name('/komponen_gaji', $item), 'amount' => $amounts ? (string) $amount : null, 'every' => $every, 'from' => $from];
        }
        foreach ($plan['close'] as [, $item, $amount, $every]) {
            $out['schedule']['close'][] = ['code' => $item, 'name' => $name('/komponen_gaji', $item), 'amount' => $amounts ? (string) $amount : null, 'every' => $every,
                'to' => (new DateTimeImmutable($alw))->modify('-1 day')->format('Y-m-d')];
        }
        // the C&B Diary exceptions of the employee that this PCN changes: the form asks Replace or not (the user, 16-12-2026)
        $out['cnb'] = \App\Services\Hris\Payroll\CnbDiary::pcnConflicts((int) $employee->id, $date, $out);

        return $out;
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        // effective later than today: the employee master and its dated rows (KPP, BPJS, PPh template, Salary by Schedule, criteria
        // stops) stay as they are; PcnDue applies the PCN with this same code on its effective date (the user, 12-12-2026: Raw Data
        // of 20-11 still shows the old company of a move effective 01-12)
        // the table of what the posting changes is kept (A4-18); the amounts sit under "amounts", which the vault encrypts
        if (($row->status ?? '') === 'Posted' && self::waiting($row->undo_data ?? null)) {
            // PcnDue applies a scheduled PCN: the table of its posting stays, and its plan is taken out first, so the payroll data
            // read for the criteria below is the data without it
            $old = app(\App\Services\Hris\SalaryVault::class)->openJson(json_decode((string) $row->undo_data, true) ?: [],
                \App\Services\Hris\SalaryVault::purpose('transactions.undo_data', (int) $row->employee_id));
            $kept = isset($old['effects']) ? ['effects' => $old['effects']] : [];
            DB::connection('hris')->table('transactions')->where('id', $row->id)->update(['undo_data' => json_encode(['scheduled' => true])]);
        } else {
            $effects = $this->postedEffects($data, $employee);
            $kept = $effects !== null ? ['effects' => ['amounts' => $effects]] : [];
        }
        if ($data['tanggal_efektif'] > HrisTime::today()) {
            // what the payroll of the months from its dates reads before PcnDue applies it (A4-17/19/21)
            return ['scheduled' => true] + ($this->earlierScheduled($employee, $data['tanggal_efektif'], (int) $row->id) ? ['recheck' => true] : [])
                + ['plan' => ['amounts' => $this->scheduledPlan($data, $employee)]] + $kept;
        }
        // the allowances follow the Work Location Start Date when the work location changes (the user, 17-12-2026, A4-16)
        $alw = self::allowanceDate($data) ?: $data['tanggal_efektif'];
        $values = [];
        foreach (self::FIELDS as $field => [$column]) {
            if ($data[$field] !== '') {
                $values[$column] = $data[$field];
            }
        }
        if ($data['after_level'] !== '') {
            $values['grade_code'] = DB::connection('hris')->table('master_records')->where('collection', '/golongan')
                ->where('record_key', $this->grade($data['after_level']))->value('record_key');
        }
        if ($data['after_type'] !== '') {
            // a type with a number of months starts a new contract; another type has no contract
            $months = (int) ($this->master('/tipe_karyawan', $data['after_type'])['bulan'] ?? 0);
            $values['contract_start'] = $months > 0 ? $data['tanggal_efektif'] : null;
            $values['contract_end'] = $months > 0 ? $this->end($data['tanggal_efektif'], $months) : null;
        }
        // an acting (or an acting extension) ends after the months of the PCN, not after the Months of the master (UAT 11-12-2026)
        if (($data['acting_selesai'] ?? '') !== '') {
            $values['contract_start'] = $data['tanggal_efektif'];
            $values['contract_end'] = $data['acting_selesai'];
        }
        if ($data['kontrak_selesai'] !== '') {
            $values['contract_start'] = $data['kontrak_mulai'];
            $values['contract_end'] = $data['kontrak_selesai'];
        }
        $undo = $this->change($employee, $values, $user);
        if ($data['after_location'] !== '') {
            $this->location($row, $employee, $user, ['code' => $data['after_location'], 'effective_from' => $data['tanggal_awal_lokasi_fisik'], 'is_active' => true]);
        }
        // the KPP and the BPJS registrations follow the combination settings when the company, the location or the job level changes (the user, 05-12-2026)
        if ($data['after_company'] !== '' || $data['after_location'] !== '' || ($data['after_payroll_location'] ?? '') !== '' || $data['after_level'] !== '') {
            $codes = Membership::resolve(['company' => (string) ($values['company_code'] ?? $employee->company_code),
                'location' => (string) ($values['physical_location_code'] ?? $employee->physical_location_code),
                'payroll_location' => (string) ($values['payroll_location_code'] ?? $employee->payroll_location_code), 'level' => (string) ($values['job_level_code'] ?? $employee->job_level_code)]);
            $undo['records'] = [];
            foreach ($codes as $kind => $code) {
                $at = in_array($kind, ['KPP', 'BPJS_EMPLOYMENT'], true) ? $this->membershipDate((int) $employee->id, $kind, $data['tanggal_efektif']) : $data['tanggal_efektif'];
                array_push($undo['records'], ...Membership::apply($employee->id, [$kind => $code], $at, $row->id, $user));
            }
        }
        // the PPh 21 template of the new company (members of PPh 21 Template, the user, 11-12-2026); none: the posting is refused
        if ($data['after_company'] !== '') {
            $undo['records'] ??= [];
            array_push($undo['records'], ...Membership::apply($employee->id, ['PPH_TEMPLATE' => Membership::pphTemplate((string) $data['after_company'])], $data['tanggal_efektif'], $row->id, $user));
        }
        // Salary by Criteria paid by Salary by Schedule follows the new job and place (STT, communication allowance; UAT 09-12-2026)
        $moved = array_intersect_key($values, array_flip(array_column(self::FIELDS, 0)));
        if ($moved) {
            $plan = PcnSchedule::plan($employee, $moved, $alw);
            $undo['schedule'] = PcnSchedule::apply($plan, (object) array_merge((array) $employee, $values), $alw, $row, $user);
        }
        // an item of Salary by Criteria paid from the salary decision with no amount at the new job and place stops from the PCN
        // date (the old HRIS: after = 0, not kept; the user, 10-12-2026); a later salary decision can give it again
        if ($moved) {
            $undo['criteria_stop'] = $this->criteriaStops($employee, $values, $alw);
            // and one with another amount at the new job and place takes that amount from the PCN date, like a new hire
            // (the user, 13-12-2026: "PCN bagian salary hrs loading salary by criteria")
            $undo['criteria_set'] = $this->criteriaSets($employee, $values, $alw);
            $undo['criteria_from'] = $alw;
        }
        // C&B Diary with Replace = Yes ends the day before the work location date of this PCN; No keeps it (the user, 16-12-2026)
        $undo['cnb'] = \App\Services\Hris\Payroll\CnbDiary::pcnApply((int) $employee->id, $data, $user, (string) ($row->number ?? '') ?: '#'.$row->id);

        return $undo + $kept;
    }

    /** @return array<string, string> item => the amount Salary by Criteria gives at the new job and place, when it differs from the salary decision and is above 0 */
    public function criteriaSets(object $employee, array $values, string $date): array
    {
        $p = substr($date, 0, 7);
        $pd = app(\App\Services\Hris\Payroll\PayrollData::class)->load([(int) $employee->id], substr($p, 0, 4));
        $col = ['company' => 'company_code', 'location' => 'physical_location_code', 'payroll_location' => 'payroll_location_code', 'department' => 'department_code',
            'title' => 'job_title_code', 'level' => 'job_level_code', 'type' => 'employee_type_code'];
        $job = ['poh' => (string) ($employee->point_of_hire_code ?? '')];
        foreach ($col as $k => $c) {
            $job[$k] = (string) ($values[$c] ?? $employee->{$c} ?? '');
        }
        $after = (new \App\Services\Hris\Payroll\Engine($pd))->criteriaMapped($job, $p);
        $sk = $pd->individual((int) $employee->id, $date);
        $out = [];
        foreach ($pd->criteria($p) as $h) {
            $code = $h['code'];
            $a = $after[$code] ?? null;
            if ($h['sk'] && $h['by'] && $a !== null && \App\Services\Hris\Payroll\Q::pos($a) && ! $a->isEqualTo($sk[$code] ?? \App\Services\Hris\Payroll\Q::n(0))) {
                $out[$code] = \App\Services\Hris\Payroll\Q::text($a);
            }
        }

        return $out;
    }

    /** @return list<string> the items paid from the salary decision that the criteria give no amount at the new job and place */
    public function criteriaStops(object $employee, array $values, string $date): array
    {
        $p = substr($date, 0, 7);
        $pd = app(\App\Services\Hris\Payroll\PayrollData::class)->load([(int) $employee->id], substr($p, 0, 4));
        $col = ['company' => 'company_code', 'location' => 'physical_location_code', 'payroll_location' => 'payroll_location_code', 'department' => 'department_code',
            'title' => 'job_title_code', 'level' => 'job_level_code', 'type' => 'employee_type_code'];
        $job = ['poh' => (string) ($employee->point_of_hire_code ?? '')];
        foreach ($col as $k => $c) {
            $job[$k] = (string) ($values[$c] ?? $employee->{$c} ?? '');
        }
        $after = (new \App\Services\Hris\Payroll\Engine($pd))->criteriaMapped($job, $p);
        $sk = $pd->individual((int) $employee->id, $date);
        $out = [];
        foreach ($pd->criteria($p) as $h) {
            $code = $h['code'];
            if ($h['sk'] && $h['amounts'] && isset($sk[$code]) && ! \App\Services\Hris\Payroll\Q::zero($sk[$code]) && \App\Services\Hris\Payroll\Q::zero($after[$code] ?? \App\Services\Hris\Payroll\Q::n(0))) {
                $out[] = $code;
            }
        }

        return array_values(array_unique($out));
    }

    public function blocked(object $row, array $data): ?string
    {
        return $this->paid((int) $row->employee_id, $data['tanggal_efektif']);
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        // a scheduled PCN that is not applied yet changed nothing: only the schedule goes (the status leaves Posted)
        if (! empty($undo['scheduled'])) {
            return;
        }
        parent::unpost($row, $data, $undo, $user);
        Membership::undo($undo['records'] ?? [], $user);
        PcnSchedule::undo($undo['schedule'] ?? [], $user);
        \App\Services\Hris\Payroll\CnbDiary::restore($undo['cnb'] ?? [], $user, 'PCN unposted');
        // the history of the work location stays, but does not count any more
        DB::connection('hris')->table('employee_assignments')->where('source_transaction_id', $row->id)->where('type', 'LOCATION')
            ->update(['is_active' => false, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
    }

    private function location(object $row, object $employee, object $user, array $values): void
    {
        $db = DB::connection('hris')->table('employee_assignments');
        $old = (clone $db)->where('source_transaction_id', $row->id)->where('type', 'LOCATION')->lockForUpdate()->first(['id', 'version']);
        if ($old) {
            (clone $db)->where('id', $old->id)->update($values + ['version' => $old->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        } else {
            $db->insert($values + ['employee_id' => $employee->id, 'type' => 'LOCATION', 'source_transaction_id' => $row->id, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
        }
    }

    private function levelProblem(array $type, array $data, object $employee): ?string
    {
        $old = (string) $employee->job_level_code;
        $new = $data['after_level'] !== '' ? $data['after_level'] : $old;
        $levels = $this->levelOrder();
        $rank = fn (string $k) => ($i = array_search($k, $levels, true)) === false ? -1 : $i;
        [$g0, $g1, $r0, $r1] = [$this->grade($old), $this->grade($new), $rank($old), $rank($new)];
        // the level grading counts (UAT 11-12-2026: a Promotion D1 → D2 was refused because only the golongan letter was read):
        // a higher golongan, or a higher grade of the same golongan
        [$ok, $need] = match ($type['r_level'] ?? '') {
            'Higher level' => [$r1 > $r0, 'a higher job level'],
            'Higher golongan' => [strcmp($g1, $g0) > 0 || ($g1 === $g0 && $r1 > $r0 && $r0 >= 0), "a higher golongan or a higher grade (now $old)"],
            'Lower level' => [$r1 < $r0 && $r1 >= 0, 'a lower job level'],
            'Lower golongan' => [strcmp($g1, $g0) < 0 || ($g1 === $g0 && $r1 < $r0 && $r1 >= 0), "a lower golongan or a lower grade (now $old)"],
            'No change' => [$new === $old, 'no change of the job level'],
            default => [true, ''],
        };
        if ($ok) {
            return null;
        }
        $acting = ($type['r_acting'] ?? '') === 'Yes';
        if ($acting && $data['after_type'] !== '') {
            $name = DB::connection('hris')->table('master_records')->where('collection', '/tipe_karyawan')->where('record_key', $data['after_type'])->value('name');
            if ($data['after_type'] === 'ACT' || stripos((string) $name, 'acting') !== false) {
                return null;
            }
        }

        return $need.($acting ? ', or a change to Acting' : '');
    }

    /**
     * The company of a PCN type (the user, 17-12-2026): Data that this type changes (or the old Required Changes) › Company ticked = the company must change (the types
     * for Transfer Company); not ticked = the company may not change. The old Company Rule (r_company) is no longer read.
     */
    public static function companyRule(array $type): string
    {
        $req = self::mayChange($type) ?? array_map('trim', explode(',', (string) ($type['req_changes'] ?? '')));

        return in_array('after_company', $req, true) ? 'Must change' : 'Must not change';
    }

    /**
     * PCN Type › Data that this type changes (may_change, the user 17-12-2026): ticked = may change in this type, not ticked = locked;
     * Company ticked = it must change. The employment type may also change when the type gives one after posting or has Allowed
     * Employment Types. Null for a type saved before this list (then the old rules apply).
     *
     * @return list<string>|null
     */
    public static function mayChange(array $type): ?array
    {
        if (! array_key_exists('may_change', $type) || $type['may_change'] === null) {
            return null;
        }
        $list = array_values(array_filter(array_map('trim', explode(',', (string) $type['may_change'])), fn ($x) => $x !== ''));
        // a type that keeps the employment type (Perpanjangan Kontrak: only for CONTRACT, becomes CONTRACT) changes no employment type
        $to = trim((string) ($type['r_to'] ?? ''));
        if (($to !== '' && trim((string) ($type['r_from'] ?? '')) !== $to) || trim((string) ($type['emp_types'] ?? '')) !== '') {
            $list[] = 'after_type';
        }

        return array_values(array_unique($list));
    }

    /** @return array<string, string> a company change that the Company Rule of the type does not allow (a proposed company equal to the current one is no change) */
    private function companyProblem(array $type, array $data, object $employee): array
    {
        $co = trim((string) ($data['after_company'] ?? ''));
        if ($co === '' || mb_strtolower($co) === mb_strtolower((string) $employee->company_code) || self::companyRule($type) !== 'Must not change') {
            return [];
        }

        return ['after_company' => ($data['tipe_pcn'] ?? 'This PCN type').' may not change the company: use a PCN type for Transfer Company.'];
    }

    /**
     * @return array<string, string> the job level must be one of the job title (Job Title › Job Level Start to End, the user
     *                               17-12-2026), checked when the PCN changes the job title or the job level. $given: only with
     *                               both given (an earlier PCN of the employee may still change the other)
     */
    private function titleLevelProblem(array $data, object $employee, bool $given, array $type = []): array
    {
        [$title, $level] = [trim((string) ($data['after'] ?? '')), trim((string) ($data['after_level'] ?? ''))];
        if ($given && ($title === '' || $level === '')) {
            return [];
        }
        $why = \App\Services\Hris\JobLevelRange::titleLevelProblem($title !== '' ? $title : (string) $employee->job_title_code, $level !== '' ? $level : (string) $employee->job_level_code);

        if ($why === null) {
            return [];
        }
        // an employee whose current level is outside the range: the PCN is refused until the level is corrected (the user, 17-12-2026)
        $locked = $level === '' && $type && in_array('after_level', $this->noChange($type), true);

        return ['after_level' => $why.($locked ? ' Correct the job level first with a PCN type that changes the job level.' : ' Correct the job level in this PCN.')];
    }

    /**
     * The fields that the type may not change (PCN Type › Must not change). The employment type after posting of the type
     * itself is always allowed (Lulus Probation: only the employment type changes, UAT 09-12-2026).
     */
    private function noChange(array $type): array
    {
        // PCN Type › Data that this type changes (the user, 17-12-2026): what is not ticked is locked; the company has its own rule
        if (($may = self::mayChange($type)) !== null) {
            return array_values(array_diff(array_keys(self::FIELDS), $may, ['after_company']));
        }
        $list = array_values(array_filter(array_map('trim', explode(',', (string) ($type['r_nochange'] ?? ''))), fn ($x) => $x !== ''));
        // the company and the job level have their own rules (Company Rule, Job Level Rule): a stale tick of the old form is
        // ignored, so a type with Company Rule = Free may change the company (UAT 14-12-2026, the form has no such ticks)
        $list = array_values(array_diff($list, ['after_company', 'after_level']));

        return ($type['r_to'] ?? '') !== '' ? array_values(array_diff($list, ['after_type'])) : $list;
    }

    /**
     * The choices follow the masters (UAT 09-12-2026), unless Personnel Policy › Job Title follows Organization is No:
     * the work location is a location of the company (Company Detail) and the job title is one of the organization (Job
     * Titles per Organization). A master without rows for the company or organization does not limit. Only what this PCN
     * changes is checked.
     */
    private function followProblems(array $data, object $employee): array
    {
        if ($this->policy('jt_org') === 'No') {
            return [];
        }
        $v = fn (string $f, string $col) => $data[$f] !== '' ? (string) $data[$f] : (string) $employee->{$col};
        [$co, $loc, $dept, $title] = [$v('after_company', 'company_code'), $v('after_location', 'physical_location_code'), $v('after_department', 'department_code'), $v('after', 'job_title_code')];
        $rows = fn (string $c, string $k, string $val, string $col) => DB::connection('hris')->table('master_records')->where('collection', $c)->where('status', 'Active')
            ->where('data', 'like', '%"'.$k.'":"'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $val).'"%')->get(['data'])
            ->map(fn ($m) => json_decode((string) $m->data, true) ?: [])->filter(fn ($m) => (string) ($m[$k] ?? '') === $val)->pluck($col)->map(fn ($x) => (string) $x)->unique()->all();
        $name = fn (string $c, string $k) => ($n = DB::connection('hris')->table('master_records')->where('collection', $c)->where('record_key', $k)->value('name')) ? "$k - $n" : $k;
        $out = [];
        // the work location may be any location of a company of the same Business Group (UAT 11-12-2026: staff of one company
        // placed at a site of another company of the group); the payroll location stays a location of the company
        if ($data['after_company'] !== '' || $data['after_location'] !== '') {
            $places = $this->groupPlaces($co);
            if ($places && ! in_array($loc, $places, true)) {
                $out['after_location'] = 'The work location '.$name('/lokasi', $loc).' is not a location of the business group of '.$name('/perusahaan', $co).' (Company Detail).';
            }
        }
        if ($data['after_department'] !== '' || $data['after'] !== '') {
            $titles = $rows('/trn_posisi', 'kode_department', $dept, 'kode_posisi');
            if ($titles && ! in_array($title, $titles, true)) {
                $out['after'] = 'The job title '.$name('/posisi', $title).' is not a job title of '.$name('/department', $dept).' (Job Titles per Organization).';
            }
        }

        return $out;
    }

    /**
     * Re-UAT 13-12-2026: the organization (department) is one of the work location (master Department by Location, /trn_department).
     * Checked when this PCN changes the work location or the organization; a location without rows in that master does not limit.
     */
    private function departmentNotAtLocation(array $data, object $employee): ?string
    {
        if (($data['after_department'] ?? '') === '' && ($data['after_location'] ?? '') === '') {
            return null;
        }
        $loc = ($data['after_location'] ?? '') !== '' ? (string) $data['after_location'] : (string) $employee->physical_location_code;
        $dept = ($data['after_department'] ?? '') !== '' ? (string) $data['after_department'] : (string) $employee->department_code;
        $depts = DB::connection('hris')->table('master_records')->where('collection', '/trn_department')->where('status', 'Active')
            ->where('data', 'like', '%"kode_lokasi":"'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $loc).'"%')->get(['data'])
            ->map(fn ($m) => json_decode((string) $m->data, true) ?: [])->filter(fn ($m) => (string) ($m['kode_lokasi'] ?? '') === $loc)
            ->pluck('kode_department')->map(fn ($x) => (string) $x)->unique()->all();
        if (! $depts || in_array($dept, $depts, true)) {
            return null;
        }
        $name = fn (string $c, string $k) => ($n = DB::connection('hris')->table('master_records')->where('collection', $c)->where('record_key', $k)->value('name')) ? "$k - $n" : $k;

        return 'The organization '.$name('/department', $dept).' is not an organization of work location '.$name('/lokasi', $loc).' (Department by Location)'
            .(($data['after_department'] ?? '') === '' ? ': choose the organization at the new work location.' : '.');
    }

    /** The PCN makes the employee Acting: the proposed employment type is Acting. */
    private function acting(array $data): bool
    {
        $type = (string) ($data['after_type'] ?? '');
        if ($type === '') {
            return false;
        }
        $name = DB::connection('hris')->table('master_records')->where('collection', '/tipe_karyawan')->where('record_key', $type)->value('name');

        return $type === 'ACT' || stripos((string) $name, 'acting') !== false;
    }

    private function contractProblems(bool $extends, string $name, array $data, object $employee): array
    {
        if (! $extends) {
            $filled = array_filter(self::CONTRACT, fn ($k) => $data[$k] !== '');

            return array_fill_keys($filled, "Only for a contract extension. Leave it empty for $name.");
        }
        if ($this->months($data['kontrak_bulan']) < 1) {
            return $data['kontrak_selesai'] !== ''
                ? ['kontrak_selesai' => 'The contract starts on '.$data['kontrak_mulai'].'; an extension of whole months ends on the day before the same date of a later month.']
                : ['kontrak_bulan' => 'Fill the extension in months, the contract end date, or both.'];
        }
        [$start, $end] = $this->contract($data, $employee);
        if ($data['kontrak_mulai'] !== $start) {
            return ['kontrak_mulai' => "The contract starts on $start ".'(the Effective Date)'.'.'];
        }
        // an extension makes the contract longer (UAT 11-12-2026: an extension to 08-01-2027 of a contract that ends 04-03-2027 was accepted)
        $now = substr((string) ($employee->contract_end ?? ''), 0, 10);
        if ($now !== '' && $data['kontrak_selesai'] !== '' && $data['kontrak_selesai'] <= $now) {
            return ['kontrak_selesai' => 'The contract ends on '.date('d-m-Y', strtotime($now)).' now. An extension must end after it.'];
        }

        return $data['kontrak_selesai'] !== $end ? ['kontrak_selesai' => "With {$data['kontrak_bulan']} month(s) the contract ends on $end."] : [];
    }

    /** @return array{0:string, 1:string} the first and the last day of the extension */
    private function contract(array $data, object $employee): array
    {
        // the contract starts on the Effective Date of the PCN (the user, 03-12-2026); with the Policy PCN "Set PCN Effective Date as
        // Contract Start Date" = No it starts on the day after the current contract (the user, 09-12-2026)
        $start = $data['tanggal_efektif'];
        if ($this->policy('pcn_contract_start') === 'No' && ($employee->contract_end ?? null)) {
            $start = (new DateTimeImmutable((string) $employee->contract_end))->modify('+1 day')->format('Y-m-d');
        }

        return [$start, $this->end($start, $this->months($data['kontrak_bulan']))];
    }

    private function end(string $start, int $months): string
    {
        return (new DateTimeImmutable($start))->modify("+$months months")->modify('-1 day')->format('Y-m-d');
    }

    /** The Months of an Employment Type in its master (0 when not set). */
    private function typeMonths(string $type): int
    {
        $data = DB::connection('hris')->table('master_records')->where('collection', '/tipe_karyawan')->where('record_key', $type)->value('data');

        return $this->months((string) ((json_decode((string) $data, true) ?: [])['bulan'] ?? ''));
    }

    private function months(string $value): int
    {
        return preg_match('/^[1-9]\d{0,2}$/', $value) && (int) $value <= 600 ? (int) $value : 0;
    }

    private function grade(string $level): string
    {
        return mb_strtoupper(mb_substr($level, 0, 1));
    }

    /**
     * The rules of the effective date (UAT 11-12-2026), checked on save, approve and post:
     * - not in a closed payroll month (PayrollPeriod), unless the type allows it (PCN Type › Closed Payroll Month; default: a type that
     *   makes the employee permanent, as Lulus Probation);
     * - on the first day of the month when the type says so (PCN Type › Effective Date; default any day);
     * - not before a PCN of the employee that is already posted: the PCNs of an employee follow their effective dates.
     */
    private function dateProblems(array $type, array $data, object $employee, ?int $id): array
    {
        $date = (string) ($data['tanggal_efektif'] ?? '');
        if ($this->applying || ! preg_match('/^\d{4}-\d\d-\d\d$/', $date)) {
            return [];
        }
        // posted early, a PCN waits for its date, but at most Personnel Policy › PCN days ahead (default 30; the user, 12-12-2026)
        if ($why = $this->tooEarly($date)) {
            return ['tanggal_efektif' => $why];
        }
        $name = (string) $data['tipe_pcn'];
        if (! $this->closedAllowed($type) && ($why = app(\App\Services\Hris\PayrollPeriod::class)->beforeOpen($date, 'The effective date of '.$name))) {
            return ['tanggal_efektif' => $why];
        }
        if (($type['r_day'] ?? '') === 'First day of the month' && substr($date, 8, 2) !== '01') {
            return ['tanggal_efektif' => "$name starts on the first day of a month (PCN Type › Effective Date)."];
        }
        $last = DB::connection('hris')->table('transactions')->where('type', '/employee_movement')->where('employee_id', $employee->id)->where('status', 'Posted')
            ->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->where('effective_date', '>=', $date)->orderByDesc('effective_date')->first(['number', 'effective_date', 'undo_data']);
        // a posted PCN that waits for its effective date (the user, 12-12-2026): a PCN on or before that date is refused, a later one may wait too
        if ($last && self::waiting($last->undo_data)) {
            return ['tanggal_efektif' => 'The PCN '.($last->number ?: 'without number').' of this employee is posted and scheduled: it changes the employee on '
                .date('d-m-Y', strtotime((string) $last->effective_date)).'. A PCN of this employee must be effective after that date, or unpost the scheduled PCN first.'];
        }
        if ($last && substr((string) $last->effective_date, 0, 10) > $date) {
            return ['tanggal_efektif' => 'The PCN '.($last->number ?: 'without number').' of '.date('d-m-Y', strtotime((string) $last->effective_date)).' of this employee is already posted.'
                .' A PCN cannot be effective before it: the PCNs of an employee follow their effective dates. Unpost the later PCN first.'];
        }

        return [];
    }

    /**
     * A PCN that only changes the employment type (Lulus Probation, no company, place, organization, job or level) and whose type
     * may be effective in a closed month is not refused by a posted salary of the months from its date (the user, 13-12-2026:
     * probation ends in November after November is posted). The posted months do not change; a month that is only processed
     * still blocks.
     */
    public function payrollLocked(int $employee, array $data, array $t, string $name, string $what): ?string
    {
        $range = $this->payrollMonths($data, $t);
        if ($range === null) {
            return null;
        }
        $lock = app(\App\Services\Hris\PayrollMonthLock::class);
        $months = $lock->employee($employee, $range[0], $range[1]);
        if ($months && $this->typeOnly($data)) {
            $months = array_filter($months, fn ($s) => $s !== 'Posted');
        }

        return $lock->message($months, "$what this $name");
    }

    /** Only the employment type changes and the PCN type may be effective in a closed payroll month. */
    private function typeOnly(array $data): bool
    {
        foreach (array_keys(self::FIELDS) as $f) {
            if ($f !== 'after_type' && (string) ($data[$f] ?? '') !== '') {
                return false;
            }
        }
        foreach (self::CONTRACT as $f) {
            if (trim((string) ($data[$f] ?? '')) !== '') {
                return false;
            }
        }
        if ($this->acting($data) || (string) ($data['tipe_pcn'] ?? '') === '') {
            return false;
        }

        return $this->closedAllowed($this->type((string) $data['tipe_pcn']));
    }

    /** The type may be effective in a closed payroll month: PCN Type › Closed Payroll Month, or by default a type that makes the employee permanent. */
    private function closedAllowed(array $type): bool
    {
        $v = (string) ($type['r_closed'] ?? '');
        if ($v !== '' && $v !== 'Default') {
            return $v === 'Allowed';
        }
        $to = (string) ($type['r_to'] ?? '');

        return $to !== '' && ($type['r_contract'] ?? '') !== 'Yes' && ! $this->isActing($to) && $this->typeMonths($to) === 0;
    }

    /** An earlier PCN of the employee that is in progress or approved (it is posted first). */
    private function earlierPending(object $employee, string $date, ?int $id): bool
    {
        return DB::connection('hris')->table('transactions')->where('type', '/employee_movement')->where('employee_id', $employee->id)
            ->whereIn('status', ['Open', 'Approved'])->where('is_historical', false)->when($id !== null, fn ($q) => $q->where('id', '<>', $id))
            ->where(fn ($q) => $q->where('effective_date', '<', $date)->when($id !== null, fn ($q) => $q->orWhere(fn ($q) => $q->where('effective_date', $date)->where('id', '<', $id))))
            ->exists();
    }

    /** Why the KPP or a BU BPJS of the employee after this PCN has no setting, or null (the same as posting resolves). */
    private function mappingProblem(array $data, object $employee): ?string
    {
        if ($data['after_company'] === '' && $data['after_location'] === '' && $data['after_payroll_location'] === '' && $data['after_level'] === '') {
            return null;
        }
        $v = fn (string $f, string $col) => $data[$f] !== '' ? (string) $data[$f] : (string) $employee->{$col};
        try {
            Membership::resolve(['company' => $v('after_company', 'company_code'), 'location' => $v('after_location', 'physical_location_code'),
                'payroll_location' => $v('after_payroll_location', 'payroll_location_code'), 'level' => $v('after_level', 'job_level_code')]);
        } catch (\App\Http\Controllers\Hris\HrisStop $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @return list<string> the locations of a company (Company Detail) */
    private function companyPlaces(string $company): array
    {
        return DB::connection('hris')->table('master_records')->where('collection', '/detail_perusahaan')->where('status', 'Active')->get(['data'])
            ->map(fn ($m) => json_decode((string) $m->data, true) ?: [])->filter(fn ($m) => (string) ($m['kode_perusahaan'] ?? '') === $company)
            ->pluck('kode_lokasi')->map(fn ($x) => (string) $x)->unique()->values()->all();
    }

    /** @return list<string> the locations of the companies of the Business Group of a company (only the company without a group) */
    private function groupPlaces(string $company): array
    {
        $db = DB::connection('hris');
        $group = fn (string $c) => (string) ((json_decode((string) $db->table('master_records')->where('collection', '/perusahaan')->where('record_key', $c)->value('data'), true) ?: [])['kode_grup_bisnis'] ?? '');
        $g = $group($company);
        $companies = $g === '' ? [$company] : $db->table('master_records')->where('collection', '/perusahaan')->where('status', 'Active')->get(['record_key', 'data'])
            ->filter(fn ($m) => (string) ((json_decode((string) $m->data, true) ?: [])['kode_grup_bisnis'] ?? '') === $g)->pluck('record_key')->map(fn ($x) => (string) $x)->push($company)->all();
        $out = [];
        foreach (array_unique($companies) as $c) {
            array_push($out, ...$this->companyPlaces($c));
        }

        return array_values(array_unique($out));
    }

    /**
     * The job levels from low to high: by the grading points of the master (lower point), else by code (A1, A2 … B1). A level
     * without points comes by code among the others.
     *
     * @return list<string>
     */
    private function levelOrder(): array
    {
        $rows = DB::connection('hris')->table('master_records')->where('collection', '/tingkat_jabatan')->where('status', 'Active')->get(['record_key', 'data'])
            ->map(function ($m) {
                $d = json_decode((string) $m->data, true) ?: [];
                $p = $d['lower_point'] ?? $d['mid_point'] ?? null;

                return [(string) $m->record_key, is_numeric($p) ? (float) $p : null];
            })->all();
        usort($rows, fn ($a, $b) => $a[1] !== null && $b[1] !== null && $a[1] != $b[1] ? $a[1] <=> $b[1] : strnatcasecmp($a[0], $b[0]));

        return array_column($rows, 0);
    }

    /** The employment type is Acting (code ACT or a name with "acting"). */
    private function isActing(string $type): bool
    {
        if ($type === '') {
            return false;
        }
        $name = DB::connection('hris')->table('master_records')->where('collection', '/tipe_karyawan')->where('record_key', $type)->value('name');

        return $type === 'ACT' || stripos((string) $name, 'acting') !== false;
    }

    /** A proposed change without a PCN Type (the user, 17-12-2026, A4-12): refused, the type decides what may change. */
    private function typeFirst(array $data): ?string
    {
        if (trim((string) ($data['tipe_pcn'] ?? '')) !== '') {
            return null;
        }
        foreach (array_keys(self::FIELDS) as $f) {
            if (trim((string) ($data[$f] ?? '')) !== '') {
                return 'Choose the PCN Type first: the proposed changes depend on it.';
            }
        }

        return null;
    }

    /**
     * The Work Location Start Date (the user, 17-12-2026):
     * - A4-13: when the work location does not change it is the Effective Date;
     * - A4-14: when it changes it may be before the Effective Date, but its month must come after the last processed monthly
     *   salary of the employee (the posted and processed months keep their data).
     */
    private function locationDateProblem(array $data, object $employee): ?string
    {
        $loc = (string) ($data['tanggal_awal_lokasi_fisik'] ?? '');
        $eff = (string) ($data['tanggal_efektif'] ?? '');
        if (! preg_match('/^\d{4}-\d\d-\d\d$/', $loc) || ! preg_match('/^\d{4}-\d\d-\d\d$/', $eff)) {
            return null;
        }
        $after = (string) ($data['after_location'] ?? '');
        if ($after === '' || mb_strtolower($after) === mb_strtolower((string) $employee->physical_location_code)) {
            return $loc === $eff ? null : 'The work location does not change: the Work Location Start Date must be the Effective Date ('.date('d-m-Y', strtotime($eff)).').';
        }
        $last = DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee->id)
            ->where('p.type', 'Salary')->where('r.status', '<>', 'Replaced')->max('p.period');
        if ($last !== null && substr($loc, 0, 7) <= $last) {
            return 'The monthly salary of '.date('F Y', strtotime($last.'-01')).' is already processed for this employee: the Work Location Start Date must be in a later month.';
        }

        return null;
    }

    /**
     * The date from which the allowances that this PCN changes count (Salary by Criteria, Salary by Schedule; the user,
     * 17-12-2026, A4-16): the Work Location Start Date when the work location changes, else the Effective Date.
     */
    public static function allowanceDate(array $data): string
    {
        $loc = (string) ($data['tanggal_awal_lokasi_fisik'] ?? '');

        return ($data['after_location'] ?? '') !== '' && preg_match('/^\d{4}-\d\d-\d\d$/', $loc) ? $loc : (string) ($data['tanggal_efektif'] ?? '');
    }

    /**
     * What a PCN posted before its effective date will change, kept with it so the payroll of the months from its dates reads it
     * before PcnDue applies it (the user, 17-12-2026, A4-17/19/21): KPP, BU BPJS and PPh 21 template codes with their dates,
     * the Salary by Criteria items it sets or stops and the Salary by Schedule plan, from the allowance date.
     */
    private function scheduledPlan(array $data, object $employee): array
    {
        $values = [];
        foreach (self::FIELDS as $field => [$column]) {
            if ((string) ($data[$field] ?? '') !== '') {
                $values[$column] = (string) $data[$field];
            }
        }
        $eff = (string) $data['tanggal_efektif'];
        $alw = self::allowanceDate($data) ?: $eff;
        $plan = ['alw' => $alw, 'memberships' => [], 'criteria_set' => [], 'criteria_stop' => [], 'schedule' => ['add' => [], 'close' => [], 'cancel' => []]];
        if (isset($values['company_code']) || isset($values['physical_location_code']) || isset($values['payroll_location_code']) || isset($values['job_level_code'])) {
            try {
                $codes = Membership::resolve(['company' => (string) ($values['company_code'] ?? $employee->company_code), 'location' => (string) ($values['physical_location_code'] ?? $employee->physical_location_code),
                    'payroll_location' => (string) ($values['payroll_location_code'] ?? $employee->payroll_location_code), 'level' => (string) ($values['job_level_code'] ?? $employee->job_level_code)]);
                foreach ($codes as $kind => $code) {
                    if ($code !== null) {
                        $plan['memberships'][] = [$kind, (string) $code, in_array($kind, ['KPP', 'BPJS_EMPLOYMENT'], true) ? $this->membershipDate((int) $employee->id, $kind, $eff) : $eff];
                    }
                }
            } catch (\App\Http\Controllers\Hris\HrisStop) {
                // checked again when the PCN is applied on its date
            }
        }
        if (isset($values['company_code'])) {
            try {
                $plan['memberships'][] = ['PPH_TEMPLATE', Membership::pphTemplate($values['company_code']), $eff];
            } catch (\App\Http\Controllers\Hris\HrisStop) {
            }
        }
        if ($values) {
            $s = PcnSchedule::plan($employee, $values, $alw);
            $plan['schedule'] = ['add' => $s['add'], 'close' => $s['close'], 'cancel' => $s['cancel']];
            $plan['criteria_stop'] = $this->criteriaStops($employee, $values, $alw);
            $plan['criteria_set'] = $this->criteriaSets($employee, $values, $alw);
        }

        return $plan;
    }

    /** The table "What the posting also changes" as it was when posted: the detail keeps showing it (the user, 17-12-2026, A4-18). */
    private function postedEffects(array $data, object $employee): ?array
    {
        try {
            return $this->effects($data, $employee, true);
        } catch (\App\Http\Controllers\Hris\HrisStop) {
            return null;
        }
    }

    /** The settings of the type. The name is what a transaction keeps. */
    private function type(string $name): array
    {
        $row = DB::connection('hris')->table('master_records')->where('collection', '/pcn_type')->where('status', '!=', 'Deleted')->where('name', $name)
            ->orderByRaw("status = 'Active' DESC")->orderBy('id')->first(['record_key', 'name', 'data']);

        return $row === null ? [] : (json_decode((string) $row->data, true) ?: []) + ['nama' => (string) $row->name, 'kode' => (string) $row->record_key];
    }
}

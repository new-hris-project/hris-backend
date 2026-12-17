<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\Bridge\EssMedicalPull;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Everything the payroll needs, read once for the chosen employees. Only posted transactions count. The job and the
 * salary are those at the end of the month that is calculated.
 */
class PayrollData
{
    /** PCN field => employee column (MovementModule), for a scheduled PCN */
    private const PCN_FIELDS = ['after_company' => 'company_code', 'after_location' => 'physical_location_code', 'after_payroll_location' => 'payroll_location_code',
        'after_department' => 'department_code', 'after' => 'job_title_code', 'after_level' => 'job_level_code', 'after_type' => 'employee_type_code'];

    public Rules $rules;

    public Tax $tax;

    /** @var array<string, array<string, array<string, mixed>>> collection => code => data of the active records */
    private array $masters = [];

    /** @var array<int, array<string, mixed>> */
    private array $employees = [];

    /** @var array<string, array<int, array>> kind => employee id => rows */
    private array $rows = [];

    /** @var array<int, array<string, array>> employee id => month => posted result */
    private array $results = [];

    /** @var array<string, int> the months with a posted salary run */
    private array $postedMonths = [];

    /** @var array<int, array<string, ?string>> the company of each posted salary month */
    private array $resultCompany = [];

    /** @var array<int, array<string, array<string, string>>> employee id => month => the job of its posted salary slip */
    private array $resultJob = [];

    /** @var array<int, array<string, bool>> employee id => month => its posted salary slip is imported history */
    private array $resultHistorical = [];

    /** @var array<int, array<string, array>> */
    private array $thr = [];

    private array $criteria = [];

    private array $taxPolicy;

    private array $annualRates = [];

    private array $areas;

    private array $areaRates;

    public function __construct(private PolicyService $policies, private SalaryVault $vault, private ModuleStore $modules)
    {
    }

    /** @param int[]|null $ids null = everyone @param string $year results of this year are needed for the tax */
    /** The cut-off date of the month being calculated (Salary Generate, 12-12-2026) */
    public function cutoffDate(string $date): void
    {
        $this->rules = $this->rules->withCutoffDate($date);
    }

    public function load(?array $ids, string $year): static
    {
        $this->rows = $this->results = $this->thr = $this->employees = $this->masters = $this->criteria = $this->annualRates = $this->resultCompany = $this->resultJob = $this->resultHistorical = [];
        $this->salaryBrutos = [];
        $this->newHireFrom = $this->firstMonth = [];
        $this->masters();
        $db = $this->db();
        // the cut-off day of each month by the cut-off date of its own salary run (Rules::withMonthCutoffs)
        $days = [];
        foreach ($db->table('payroll_runs')->where('type', 'Salary')->whereNotNull('cutoff_date')->whereBetween('period', [((int) $year - 1).'-12', $year.'-12'])
            ->orderBy('id')->get(['period', 'cutoff_date']) as $r) {
            $days[$r->period] = min(32, max(1, (int) substr((string) $r->cutoff_date, 8, 2) + 1));
        }
        $this->rules = $this->rules->withMonthCutoffs($days);
        // which employees had a salary (processed or posted) last month: the carry follows that, not the cut-off (Engine::plan)
        $this->salaryRan = $this->hadSalary = [];
        foreach ($db->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])
            ->whereBetween('p.period', [((int) $year - 1).'-12', $year.'-11'])->when($ids !== null, fn ($q) => $q->whereIn('r.employee_id', $ids))
            ->distinct()->get(['r.employee_id', 'p.period']) as $r) {
            $this->hadSalary[(int) $r->employee_id][$r->period] = true;
        }
        $this->salaryRan = array_flip($db->table('payroll_runs as p')->where('p.type', 'Salary')->whereBetween('p.period', [((int) $year - 1).'-12', $year.'-11'])
            ->whereExists(fn ($q) => $q->from('payroll_results as r')->whereColumn('r.run_id', 'p.id')->whereIn('r.status', ['Processed', 'Posted']))->distinct()->pluck('p.period')->all());
        $this->postedMonths = array_flip($db->table('payroll_runs')->where('type', 'Salary')->whereIn('status', ['Posted', 'Transferred', 'Paid'])->whereBetween('period', [$year.'-01', $year.'-12'])->distinct()->pluck('period')->all());
        foreach ($db->table('employees')->where('employee_no', 'not like', '~%')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('id')->get() as $e) {
            $this->employees[$e->id] = [
                'id' => (int) $e->id, 'no' => $e->employee_no, // a posted termination not in force yet still ends the pay at the resign date (prorate), the user 05-12-2026
                'active' => $e->employment_status === 'Active' && ($e->resign_date === null || $e->resign_date < $e->join_date), 'join' => $e->join_date, 'start' => $e->start_date, 'resign' => $e->resign_date, 'birth' => $e->birth_date,
                'foreign' => \App\Services\Hris\Nationality::isForeign($e->nationality_code, (bool) $e->is_foreign_worker), 'poh' => (string) $e->point_of_hire_code, 'religion' => (string) $e->religion_code, 'nationality' => (string) $e->nationality_code,  // foreign follows the nationality (10-12-2026)
                'company' => $e->company_code, 'location' => $e->physical_location_code, 'payroll_location' => $e->payroll_location_code, 'department' => $e->department_code,
                'title' => $e->job_title_code, 'level' => $e->job_level_code, 'type' => $e->employee_type_code, 'cost_center' => $e->cost_center_code, 'gender' => (string) $e->gender,
                'opening' => Q::n($this->vault->open(SalaryVault::purpose('employees.base_salary', $e->id), $e->base_salary_encrypted)),
            ];
        }
        $all = array_keys($this->employees);
        foreach (array_chunk($all, 500) as $part) {
            $this->transactions($part);
            $this->assignments($part);
            $this->loadResults($part, $year);
        }
        // an imported join month that the next imported month paid again is no income of its own for the tax (2026060747, the user 12-12-2026)
        foreach ($this->resultHistorical as $id => $months) {
            foreach (array_keys($months) as $p) {
                if ($this->carriedJoin($id, $p)) {
                    $this->results[$id][$p] = array_merge($this->results[$id][$p], ["bruto" => "0", "tkE" => "0"]);
                }
            }
        }
        // the medical claims of ESS to pay (EssMedicalPull, the user, 05-12-2026)
        foreach (['/cnb_exception' => 'exceptions', '/tp_ik_rate' => 'rates', EssMedicalPull::COLLECTION => 'medical'] as $collection => $kind) {
            foreach ($this->modules->all($collection, 'Active') as $r) {
                if (isset($this->employees[$r->employee_id])) {
                    $this->rows[$kind][$r->employee_id][] = $r->fields;
                }
            }
        }
        // C&B Diary exceptions KPP, NPP, PPh Template and BPJS TK Template override the mapped records in their months (the user, 11-12-2026)
        foreach (CnbOverride::load($all, $this->rows['exceptions'] ?? []) as $id => $types) {
            foreach ($types as $type => $ex) {
                $this->rows[$type][$id] = CnbOverride::apply($this->rows[$type][$id] ?? [], $ex, 'from', ['code' => 'code', 'registration_code' => 'npp']);
            }
        }
        $this->loadDaily($all, $year);
        $this->loadPenalties($all, $year);
        $this->loadTaxOpening($all, $year);

        return $this;
    }

    /** @var array<int, array<string, array{netto:array<string,int>, gross:array<string,int>}>> employee id => month => Approved PPh-21 Income Master amounts */
    private array $income = [];

    /** @var array<int, string> employee id => the KPP of the Approved PPh-21 Income Master of the year */
    private array $incomeKpp = [];

    /** @var array<int, array<string, string>> employee id => month => the KPP of that Income Master month (the user, 14-12-2026) */
    private array $incomeKppMonth = [];

    /** @var array<int, array{net:BigRational, tax:BigRational}> employee id => the Last SPT of the year (previous employer) */
    private array $lastSpt = [];

    /**
     * PPh-21 Income Master (Approved) and Last SPT of the year (the user, 11-12-2026: as the old HRIS). A month of the Income
     * Master counts for the yearly tax like a payroll month; the Last SPT gives the neto (13) and the PPh (18) of the previous
     * employer to the yearly tax.
     */
    private function loadTaxOpening(array $ids, string $year): void
    {
        $this->income = $this->lastSpt = $this->incomeKpp = $this->incomeKppMonth = [];
        foreach (array_chunk($ids, 1000) as $part) {
            foreach ($this->modules->query(IncomeMaster::COLLECTION)->where('status', 'Approved')->where('record_date', $year.'-01-01')
                ->whereIn('employee_id', $part)->get() as $r) {
                $f = $this->modules->fields($r);
                $this->income[(int) $r->employee_id] = IncomeMaster::byMonth($f, $year);
                // the KPP of the record (USER DECISION B, 13-12-2026)
                $this->incomeKpp[(int) $r->employee_id] = (string) ($f['kpp'] ?? '');
                // and the KPP of each month (the user, 14-12-2026); an old record has the KPP of the record in every month
                $this->incomeKppMonth[(int) $r->employee_id] = IncomeMaster::kpps($f, $year);
            }
            $spt = $this->modules->query(LastSptCheck::COLLECTION)->whereIn('status', ['Active', 'Approved', 'Posted', 'Closed'])->whereIn('employee_id', $part)->orderBy('id')->get();
            foreach ($spt as $r) {
                $f = $this->modules->fields($r);
                if (str_starts_with((string) ($f['spt_process_date'] ?? ''), $year)) {
                    // the newest record of the year counts
                    $this->lastSpt[(int) $r->employee_id] = ['net' => Q::n($f['spt_13'] ?? 0), 'tax' => Q::n($f['spt_18'] ?? 0)];
                }
            }
        }
    }

    /** @return array{netto:array<string,int>, gross:array<string,int>}|null the Approved PPh-21 Income Master of a month */
    public function income(int $id, string $p): ?array
    {
        return $this->income[$id][$p] ?? null;
    }

    /** For the screen of the PPh-21 Income Master: the months of a record that is not approved yet, to show its tax before Approve. */
    public function useIncome(int $id, array $byMonth, ?string $kpp = null, ?array $kpps = null): void
    {
        $this->income[$id] = $byMonth;
        if ($kpp !== null) {
            $this->incomeKpp[$id] = $kpp;
        }
        if ($kpps !== null) {
            $this->incomeKppMonth[$id] = $kpps;
        }
    }

    /**
     * Link to Payroll of PPh-21 Employee Define in month $p (the user, B4 14-12-2026): Yes = the month uses the Monthly Salary
     * Process (payroll); No = the month uses the PPh-21 Income Master, which replaces the payroll of that month. No record = Yes
     * (the old HRIS had Yes for every employee). A month without payroll uses the Income Master either way.
     */
    public function incomeLinked(int $id, string $p): bool
    {
        return $this->assigned($id, 'LINK_PAYROLL', $p) !== 'No';
    }

    /** Link to Payroll is No in month $p: the PPh-21 Income Master of the month replaces a processed or posted payroll */
    public function incomeReplacesPayroll(int $id, string $p): bool
    {
        return ! $this->incomeLinked($id, $p);
    }

    /** @return int|null the first month of the year with PPh-21 Income Master */
    public function incomeFirst(int $id): ?int
    {
        $m = array_keys($this->income[$id] ?? []);

        return $m ? (int) substr(min($m), 5, 2) : null;
    }

    /** @return array{net:BigRational, tax:BigRational} the Last SPT of the year (0 when there is none) */
    public function lastSpt(int $id): array
    {
        return $this->lastSpt[$id] ?? ['net' => Q::n(0), 'tax' => Q::n(0)];
    }

    /** @var array<string, true> the salary items paid per day (Attendance Payment, the user 11-12-2026) */
    private array $dailyCodes = [];

    /** the daily items and the Daily Wages Calculation results of the year */
    private function loadDaily(array $ids, string $year): void
    {
        $db = $this->db();
        // Monthly / Daily of the salary item (the user, 14-12-2026): Daily reads the attendance, Monthly never does. Empty = as before:
        // Daily when the item is a daily item of Attendance Payment. An item calculated by Attendance Payment is always daily.
        $this->dailyCodes = [];
        foreach ($db->table('daily_items')->where('is_active', true)->pluck('item_code') as $c) {
            if ($this->item((string) $c, 'value_type') !== 'Monthly') {
                $this->dailyCodes[(string) $c] = true;
            }
        }
        foreach ($this->masters['/komponen_gaji'] as $code => $m) {
            // an item of Attendance Penalty is deducted only from Daily Wages Calculation too (findings A2-25, 16-12-2026)
            if (($m['value_type'] ?? '') === 'Daily' || in_array($m['sistem'] ?? '', [self::ATTENDANCE_PAYMENT, self::ATTENDANCE_PENALTY], true)) {
                $this->dailyCodes[(string) $code] = true;
            }
        }
        if (! $this->dailyCodes) {
            return;
        }
        foreach (array_chunk($ids, 500) as $part) {
            foreach ($db->table('daily_wage_results')->where('is_active', true)->whereBetween('period', [$year.'-01', $year.'-12'])->whereIn('employee_id', $part)
                ->get(['employee_id', 'period', 'item_code', 'amount_encrypted']) as $r) {
                $this->rows['daily'][(int) $r->employee_id][] = ['period' => $r->period, 'code' => (string) $r->item_code,
                    'amount' => Q::n($this->vault->open(SalaryVault::purpose('daily_wage_results.amount_encrypted', $r->employee_id), $r->amount_encrypted) ?? 0)];
            }
        }
    }

    /** @return array<string, true> */
    public function dailyCodes(): array
    {
        return $this->dailyCodes;
    }

    /** @return array<int, array{0:string, 1:BigRational}> the daily wages of the month (Daily Wages Calculation) */
    public function daily(int $id, string $p): array
    {
        $out = [];
        foreach ($this->rows['daily'][$id] ?? [] as $r) {
            if ($r['period'] === $p && isset($this->dailyCodes[$r['code']])) {
                $out[] = [$r['code'], $r['amount']];
            }
        }

        return $out;
    }

    public const ATTENDANCE_PAYMENT = 'Attendance Payment';

    public const ATTENDANCE_PENALTY = 'Attendance Penalty';

    /** THP of the salary item (the user, 14-12-2026): No = shown and taxed by its other settings, but not in the take home pay. Empty = Yes. */
    public function inThp(string $code): bool
    {
        return $this->item($code, 'thp') !== 'No';
    }

    /** @var array<int, array<string, mixed>> the rows of Attendance Penalty, oldest effective date first */
    private array $penalties = [];

    /** @var array{0: array<string, int>, 1: int} the cut-off day per company and the default */
    private array $penaltyCut = [[], 16];

    /** @var array<string, array<int, array<string, string>>|string> per cut-off range "from|to": employee id => date => attendance code, or why ESS failed */
    private array $penaltyDays = [];

    /**
     * Attendance Penalty (the user, 14-12-2026; re-UAT 14-12-2026): the rows, by attendance code. The days come later per cut-off
     * period from Time Management (penaltyDays), only when a row is in force.
     */
    private function loadPenalties(array $ids, string $year): void
    {
        $this->penaltyDays = [];
        // findings A2-25 (16-12-2026): the payroll no longer counts the days itself; the penalty comes only from Daily Wages
        // Calculation (daily(), an item calculated by Attendance Penalty is a daily code), counted by the date of the last approval
        // in the daily cut-off. unpaidDays() stays empty.
        $this->penalties = [];
    }

    /**
     * The days of each attendance code of an Attendance Penalty row in the cut-off period of the company, per row in force at the
     * end of that period (the newest row of a code and item from its effective date; an inactive one stops it). The code of a day
     * is the one Time Management shows (ESS attendance code of the day, AttendanceStatus), so WFH and Izin tugas kuliah differ.
     * Only an item calculated by Attendance Penalty that is not Monthly.
     *
     * @return array<int, array{row: array, days: BigRational, from: string, to: string}>
     */
    public function unpaidDays(array $e, string $p): array
    {
        if (! $this->penalties) {
            return [];
        }
        [$from, $to] = \App\Services\Hris\TimeManagement\DailyWages::range($p, $this->penaltyCut[0][(string) $e['company']] ?? $this->penaltyCut[1]);
        $now = [];
        foreach ($this->penalties as $r) {
            if (substr((string) $r['effective_from'], 0, 10) <= $to) {
                $now[$r['leave_type'].'|'.$r['item_code']] = $r;
            }
        }
        $now = array_filter($now, fn ($r) => $r['is_active'] && $this->item((string) $r['item_code'], 'sistem') === self::ATTENDANCE_PENALTY
            && $this->item((string) $r['item_code'], 'value_type') !== 'Monthly');
        if (! $now) {
            return [];
        }
        $codes = $this->penaltyDays($p, $from, $to)[(int) $e['id']] ?? [];
        $out = [];
        foreach ($now as $r) {
            $n = 0;
            foreach ($codes as $d => $code) {
                if ($code === (string) $r['leave_type'] && $d >= (string) $e['join']) {
                    $n++;
                }
            }
            if ($n > 0) {
                $out[] = ['row' => $r, 'days' => Q::n($n), 'from' => $from, 'to' => $to];
            }
        }

        return $out;
    }

    /** the attendance code of each day of the loaded employees of that cut-off range; ESS that cannot be read stops the employee */
    private function penaltyDays(string $p, string $from, string $to): array
    {
        $key = $from.'|'.$to;
        if (isset($this->penaltyDays[$key])) {
            // one failed read of ESS is not repeated for every employee of the run
            if (is_string($this->penaltyDays[$key])) {
                throw new \App\Http\Controllers\Hris\HrisStop(503, 'ESS_UNAVAILABLE', $this->penaltyDays[$key]);
            }

            return $this->penaltyDays[$key];
        }
        $list = [];
        foreach ($this->employees as $e) {
            if (\App\Services\Hris\TimeManagement\DailyWages::range($p, $this->penaltyCut[0][(string) $e['company']] ?? $this->penaltyCut[1]) === [$from, $to]) {
                $list[] = (object) ['id' => $e['id'], 'employee_no' => (string) $e['no'], 'physical_location_code' => $e['location'], 'join_date' => $e['join'], 'resign_date' => $e['resign']];
            }
        }
        $out = [];
        foreach (array_chunk($list, 300) as $part) {
            $status = app(\App\Services\Hris\TimeManagement\AttendanceStatus::class);
            foreach ($status->days($part, $from, $to) as $id => $days) {
                foreach ($days as $d => $day) {
                    if ($day['status'] !== null) {
                        $out[(int) $id][$d] = (string) $day['status'];
                    }
                }
            }
            if ($status->essError !== null) {
                $this->penaltyDays[$key] = 'Attendance Penalty needs the attendance codes of ESS: '.$status->essError
                    .' This employee was not calculated. Try again later, or set the rows of Attendance Penalty inactive.';

                throw new \App\Http\Controllers\Hris\HrisStop(503, 'ESS_UNAVAILABLE', $this->penaltyDays[$key]);
            }
        }

        return $this->penaltyDays[$key] = $out;
    }

    /** The policies and the masters with rates, as they are used now. */
    public function settings(): array
    {
        $names = ['/komponen_gaji', '/bpjs_tk', '/bpjs_kesehatan', '/pph_ter', '/pph_pajak', '/ptkp', '/biaya_jabatan', '/pph_template', '/kriteria_gaji', '/tingkat_peringatan', '/template_gaji', '/umr', '/bpc_rate'];

        return ['pay' => $this->rules->policy, 'pph' => $this->taxPolicy, 'masters' => array_intersect_key($this->masters, array_flip($names)),
            'tp_rates' => $this->annualRates, 'areas' => $this->areas, 'area_rates' => $this->areaRates];
    }

    /**
     * The months of the year for the occupational expense (biaya jabatan) of the final tax, from month $first to $last.
     * With "From the first salary month" (as Blue, the user, 03-12-2026) a join month after the cut-off day, paid the next
     * month, does not count.
     */
    public function taxMonths(array $e, int $year, int $first, int $last, ?array $bruto = null): int
    {
        $join = (string) $e['join'];
        $salary = $this->taxPolicy['bj_months'] === 'From the first salary month';
        $late = str_starts_with($join, (string) $year) && (int) substr($join, 5, 2) === $first && $first < $last
            && $salary && $this->rules->deferred($join, $e['resign'], substr($join, 0, 7));
        $count = $last - $first + 1 - ($late ? 1 : 0);
        // only the months with salary count, as Blue: a month without income (unpaid leave, a gap) has no job cost (the user, 04-12-2026)
        if ($salary && $bruto !== null) {
            $count = max(1, min($count, count(array_filter($bruto, fn ($b) => Q::pos($b)))));
        }

        return $count;
    }

    /** @return int[] */
    public function ids(): array
    {
        return array_keys($this->employees);
    }

    /**
     * The month the employee started at the company of month $p, in the year of $p (null when it was the whole year).
     * A move to another company in the group is a new employer: its tax year starts in that month (as in Blue; the user, 03-12-2026).
     * The company of a month is the one of its posted salary, otherwise the one of a posted PCN (imported history has no PCN).
     */
    public function companyMonth(int $id, string $p): ?int
    {
        $year = substr($p, 0, 4);
        $now = $this->companyAt($id, $p);
        // a change of KPP also starts a new tax period (USER DECISION B, 13-12-2026)
        for ($k = (int) substr($p, 5, 2); $k > 1 && $this->companyAt($id, sprintf('%s-%02d', $year, $k - 1)) === $now && ! $this->kppStarts($id, sprintf('%s-%02d', $year, $k)); $k--);

        return $k > 1 ? $k : null;
    }

    /** Month $p is the last one at the company: the next month of the same year is at another company (the old one gives the final tax). */
    public function leavesCompany(int $id, string $p): bool
    {
        return $this->periodEnd($id, $p) !== null;
    }

    /**
     * Why the tax period ends in month $p before December: 'Transfer' when the next month of the year is at another company,
     * 'KPP Change' when it is at the same company under another KPP (USER DECISION B, 13-12-2026: "a KPP change must make the
     * tax final: the month before the KPP change is finalized"), otherwise null.
     */
    public function periodEnd(int $id, string $p): ?string
    {
        if (substr($p, 5, 2) === '12') {
            return null;
        }
        $next = Rules::month($p, 1);
        if ($this->companyAt($id, $next) !== $this->companyAt($id, $p)) {
            return 'Transfer';
        }

        return $this->kppStarts($id, $next) ? 'KPP Change' : null;
    }

    /**
     * A new KPP from month $p (same year): the KPP of $p differs from the one of the month before, and the month before was
     * finalized by HRIS or is not posted yet. A migrated month on either side (Jan-Oct 2026 are taken raw) or a month posted without a final
     * tax keeps the period going, so a month already paid is never taxed again by this rule.
     */
    public function kppStarts(int $id, string $p): bool
    {
        if (substr($p, 5, 2) === '01') {
            return false;
        }
        $before = Rules::month($p, -1);
        $now = $this->kppAt($id, $p);
        $old = $this->kppAt($id, $before);
        if ($now === '' || $old === '' || $now === $old || isset($this->resultHistorical[$id][$before]) || isset($this->resultHistorical[$id][$p])) {
            return false;
        }
        $posted = $this->results[$id][$before] ?? null;

        return $posted === null || isset($posted['final']);
    }

    /**
     * The KPP of month $p: of the Approved PPh-21 Income Master in its months (the KPP of that month, the user 14-12-2026, else
     * the KPP of the record), also when it replaces a posted payroll (Link to Payroll = No); otherwise as assigned (with the
     * C&B Diary exceptions).
     */
    public function kppAt(int $id, string $p): string
    {
        if (isset($this->income[$id][$p]) && (! isset($this->results[$id][$p]) || $this->incomeReplacesPayroll($id, $p))) {
            $k = ($this->incomeKppMonth[$id][$p] ?? '') ?: ($this->incomeKpp[$id] ?? '');
            if ($k !== '') {
                return $k;
            }
        }

        return $this->assigned($id, 'KPP', $p);
    }

    private function companyAt(int $id, string $p): string
    {
        // a posted PCN that moves the employee to another company in the year: the company follows its effective date, so the
        // final tax at the old company is the month before it and the new tax period starts in its month, also when the slip of
        // that month was still made at the old company (as the old HRIS; the user, 10-12-2026)
        foreach ($this->rows['moves'][$id] ?? [] as $m) {
            if (isset($m['changes']['company_code']) && substr((string) $m['from'], 0, 4) === substr($p, 0, 4)) {
                return (string) ($this->employee($id, $p)['company'] ?? '');
            }
        }
        // a migrated PCN keeps only its date: when the slips change company (A up to month a, B from month b) and a PCN starts
        // after the first slip of A and not after b (the last such PCN, at most 3 months before b), the months from it are at B
        $posted = $this->resultCompany[$id] ?? [];
        ksort($posted);
        $months = array_keys($posted);
        foreach ($months as $i => $a) {
            $b = $months[$i + 1] ?? null;
            if ($b === null || (string) $posted[$a] === (string) $posted[$b] || $p > $a || $p >= $b) {
                continue;
            }
            $switch = null;
            foreach ($this->rows['moves'][$id] ?? [] as $m) {
                $from = substr((string) $m['from'], 0, 7);
                if ($from <= $b && $from > $months[0] && ($switch === null || $from > $switch)) {
                    $switch = $from;
                }
            }
            if ($switch !== null && $switch <= $p && Rules::months($switch, $b) <= 3) {
                return (string) $posted[$b];
            }
        }
        $posted = (string) ($this->resultCompany[$id][$p] ?? '');

        return $posted !== '' ? $posted : (string) ($this->employee($id, $p)['company'] ?? '');
    }
    /** The employee with the job and the basic salary at the end of the month. */
    /** Salary data for the month: a basic salary above 0, or a posted Salary Decision effective up to its last day (the user, 12-12-2026). */
    public function hasSalary(int $id, string $p): bool
    {
        $basic = $this->employee($id, $p)['basic'] ?? null;
        if ($basic !== null && Q::n($basic)->isGreaterThan(0)) {
            return true;
        }
        $end = Rules::last($p);
        foreach ($this->rows['salary'][$id] ?? [] as $s) {
            if ($s['from'] <= $end) {
                return true;
            }
        }

        return false;
    }

    public function employee(int $id, string $p): array
    {
        $e = $this->employees[$id] ?? throw new RuntimeException('This employee was not loaded.');
        $end = Rules::last($p);
        // the payroll location too (the user, 17-12-2026, A4-19: a PCN to Pabrik MII from 01-01-2027, the payroll of February kept the old one)
        $columns = ['company_code' => 'company', 'physical_location_code' => 'location', 'payroll_location_code' => 'payroll_location', 'department_code' => 'department', 'job_title_code' => 'title', 'job_level_code' => 'level', 'employee_type_code' => 'type'];
        $moves = $this->rows['moves'][$id] ?? [];
        foreach ($columns as $column => $k) {
            // the first posted move that only counts later says what the value was before it
            $first = null;
            foreach ($moves as $i => $m) {
                if ($m['from'] > $end && isset($m['changes'][$column]) && empty($m['scheduled'])) {
                    $first = $i;
                    break;
                }
            }
            if ($first === null) {
                continue;
            }
            $value = $moves[$first]['changes'][$column][0];
            $date = '';
            foreach (array_slice($moves, $first + 1) as $m) {
                // posted after that, but counts in this month
                if ($m['from'] <= $end && isset($m['changes'][$column]) && $m['from'] >= $date) {
                    [$value, $date] = [$m['changes'][$column][1], $m['from']];
                }
            }
            $e[$k] = (string) $value;
        }
        // a scheduled PCN (not applied yet) that counts in this month: its new values (the master still has the old ones)
        $due = array_filter($moves, fn ($m) => ! empty($m['scheduled']) && $m['from'] <= $end);
        usort($due, fn ($a, $b) => strcmp((string) $a['from'], (string) $b['from']));
        foreach ($due as $m) {
            foreach ($columns as $column => $k) {
                if (isset($m['changes'][$column])) {
                    $e[$k] = (string) $m['changes'][$column][1];
                }
            }
        }
        // a migrated PCN that only counts later (no old values kept): before it, the job of the last posted slip before this month
        // (the master already has the new job; the user, 12-12-2026: Generate again gives the old company and its final tax)
        if ($job = $this->jobBefore($id, $p)) {
            foreach ($job as $k => $v) {
                if ($v !== null && $v !== '') {
                    $e[$k] = (string) $v;
                }
            }
        }
        $e['basic'] = $e['opening'];
        foreach ($this->rows['salary'][$id] ?? [] as $s) {
            if ($s['from'] <= $end && $s['basic'] !== null) {
                $e['basic'] = $s['basic'];
            }
        }
        $e['grade'] = mb_strtoupper(mb_substr($e['level'], 0, 1));
        $e['location_group'] = (string) ($this->master('/lokasi', $e['location'])['kode_lokasi_grup'] ?? '');
        $e['payroll_location_group'] = (string) ($this->master('/lokasi', (string) ($e['payroll_location'] ?? ''))['kode_lokasi_grup'] ?? '');
        $template = $this->assignment($id, 'SALARY_TEMPLATE', $end)['code'] ?? '';
        $e['template'] = (string) $template;
        $e['items'] = array_values(array_filter(array_map('trim', explode(',', (string) ($this->master('/template_gaji', (string) $template)['tpl_items'] ?? '')))));

        return $e;
    }

    /** The job of the last posted slip before month $p, when a migrated PCN starts after $p; null otherwise. */
    private function jobBefore(int $id, string $p): ?array
    {
        $end = Rules::last($p);
        $later = array_filter($this->rows['moves'][$id] ?? [], fn ($m) => ($m['migrated'] ?? false) && $m['from'] > $end);
        if (! $later) {
            return null;
        }
        $before = array_filter($this->resultJob[$id] ?? [], fn ($k) => $k < $p, ARRAY_FILTER_USE_KEY);
        ksort($before);

        return $before ? end($before) : null;
    }

    public function item(string $code, ?string $field = null): mixed
    {
        $m = $this->masters['/komponen_gaji'][$code] ?? null;

        return $field === null ? $m : ($m[$field] ?? null);
    }

    public function isDeduction(string $code): bool
    {
        return $this->item($code, 'iod') === 'Deduction';
    }

    /**
     * An Individual item whose current amount is set by Individual Salary Changes and paid every month, while an upload of a month
     * (Other Income) replaces it for that month (master Monthly Upload Replaces = Yes; e.g. Premi Muatan, cut for a reason; the user, 13-12-2026).
     */
    public function uploadReplaces(string $code): bool
    {
        $m = $this->item($code);

        return $m !== null && strcasecmp((string) ($m['metode'] ?? ''), 'Individual') === 0 && ($m['upload_replaces'] ?? '') === 'Yes' && ($m['sistem'] ?? '') === '';
    }

    /** Set per employee with a salary decision: the Individual items and the performance allowance. */
    public function isIndividual(string $code): bool
    {
        $m = $this->item($code);

        return $m !== null && (in_array($code, [$this->rules->tp, $this->rules->ik], true)
            || (strcasecmp((string) ($m['metode'] ?? ''), 'Individual') === 0 && ! in_array($code, [...config('hris.basic_items'), 'I52'], true)));
    }

    /** @return array<string, BigRational> the items of the posted salary decisions on a date; 0 = stopped */
    public function individual(int $id, string $date): array
    {
        $out = [];
        foreach ($this->rows['salary'][$id] ?? [] as $s) {
            if ($s['from'] <= $date) {
                $out = array_replace($out, $s['items']);
            }
        }

        return $out;
    }

    /** The effective date of the first salary decision or schedule of the employee that gives the item an amount above 0, or null. */
    public function firstGiven(int $id, string $code): ?string
    {
        $first = null;
        foreach ($this->rows['salary'][$id] ?? [] as $s) {
            if (isset($s['items'][$code]) && Q::pos($s['items'][$code]) && ($first === null || $s['from'] < $first)) {
                $first = $s['from'];
            }
        }
        foreach ($this->rows['schedules'][$id] ?? [] as $s) {
            if ($s['code'] === $code && Q::pos($s['amount']) && ($first === null || $s['from'] < $first)) {
                $first = $s['from'];
            }
        }

        return $first;
    }

    /** @return array<int, array{0:string, 1:BigRational}> Salary by Schedule of the month */
    public function scheduled(int $id, string $p): array
    {
        $out = [];
        foreach ($this->rows['schedules'][$id] ?? [] as $s) {
            if ($s['from'] <= Rules::last($p) && (! $s['to'] || $s['to'] >= Rules::first($p)) && Rules::months($s['from'], $p) % $s['every'] === 0) {
                $out[] = [$s['code'], $s['amount']];
            }
        }

        return $out;
    }

    /** @return array<int, array{0:string, 1:BigRational}> Other Income & Deduction; of the performance allowance only the last upload counts */
    public function other(int $id, string $p): array
    {
        $rows = array_values(array_filter($this->rows['other'][$id] ?? [], fn ($r) => $r['period'] === $p));
        $uploads = array_keys(array_filter($rows, fn ($r) => $r['code'] === $this->rules->tp));
        foreach (array_slice($uploads, 0, -1) as $i) {
            unset($rows[$i]);
        }

        return array_map(fn ($r) => [$r['code'], $r['amount']], array_values($rows));
    }

    /** @var array<string, true>|null the Editable items of the active THR Setups (bonuses) */
    private ?array $bonusCodes = null;

    /** @return array<string, true> */
    public function bonusCodes(): array
    {
        if ($this->bonusCodes === null) {
            $this->bonusCodes = [];
            foreach ($this->moduleRecords('/thr_setup') as $r) {
                try {
                    foreach (ThrSetup::components((string) ($r->fields['komponen'] ?? '')) as $c) {
                        if ($c['editable']) {
                            $this->bonusCodes[$c['code']] = true;
                        }
                    }
                    foreach (ThrSetup::items((string) ($r->fields['items'] ?? '')) as $it) {
                        if ($it['type'] === 'E') {
                            $this->bonusCodes[$it['code']] = true;
                        }
                    }
                } catch (Throwable) {
                    // a setup that cannot be read is refused when it is saved or generated
                }
            }
        }

        return $this->bonusCodes;
    }

    /**
     * The medical claims of ESS paid in a month, on the salary item calculated by "Medical Claim (ESS)" (the first by code when
     * there are more). Without such an item nothing is paid.
     *
     * @return array<int, array{0:string, 1:BigRational}>
     */
    public function medical(int $id, string $p): array
    {
        $rows = array_filter($this->rows['medical'][$id] ?? [], fn (array $r) => ($r['periode'] ?? '') === $p);
        $codes = array_keys(array_filter($this->masters['/komponen_gaji'], fn (array $m) => ($m['sistem'] ?? '') === EssMedicalPull::METHOD));
        if (! $rows || ! $codes) {
            return [];
        }
        sort($codes);

        return [[(string) $codes[0], Q::add(0, ...array_map(fn (array $r) => Q::n($r['amount']), $rows))]];
    }

    /** an Other Income & Deduction of the item in the month */
    public function hasUpload(int $id, string $p, string $code): bool
    {
        foreach ($this->rows['other'][$id] ?? [] as $r) {
            if ($r['period'] === $p && $r['code'] === $code) {
                return true;
            }
        }

        return false;
    }

    public function hasUploadedAllowance(int $id, string $p): bool
    {
        foreach ($this->rows['other'][$id] ?? [] as $r) {
            if ($r['period'] === $p && $r['code'] === $this->rules->tp) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array{from:string, tenor:int, amount:BigRational}> */
    /** the salary item of a loan type (Loan Salary Component: L06 Koperasi = D02); D01 when the master has none */
    public function loanItem(string $type): string
    {
        foreach ($this->masters['/pinjaman_komponen_gaji'] ?? [] as $m) {
            if ((string) ($m['kode_tipe_pinjaman'] ?? '') === $type && ($m['kode_komponen_gaji'] ?? '') !== '') {
                return (string) $m['kode_komponen_gaji'];
            }
        }

        return 'D01';
    }

    /**
     * The parts of an installment of a loan type: Loan Type "Porsi Karyawan" (employee) and "Subsidi Perusahaan" (company),
     * e.g. L03 30 : 70. Null when the company pays nothing: the employee pays the whole installment, as before.
     *
     * @return array{employee:string, company:string}|null
     */
    public function loanShare(string $type): ?array
    {
        $m = $this->masters['/tipe_pinjaman'][$type] ?? [];
        $co = is_numeric($m['subsidi_perusahaan'] ?? null) ? (string) $m['subsidi_perusahaan'] : '0';
        $emp = is_numeric($m['porsi_karyawan'] ?? null) ? (string) $m['porsi_karyawan'] : '0';

        return Q::pos($co) ? ['employee' => Q::text(Q::max(0, $emp)), 'company' => $co] : null;
    }

    public function loans(int $id): array
    {
        return $this->rows['loans'][$id] ?? [];
    }

    public function warnings(int $id): array
    {
        return $this->rows['warnings'][$id] ?? [];
    }

    public function exceptions(int $id, string $p): array
    {
        return array_filter($this->rows['exceptions'][$id] ?? [], fn ($r) => ! CnbOverride::isOverride($r) && $r['from'] <= Rules::last($p) && (($r['to'] ?? '') === '' || $r['to'] >= Rules::first($p)));
    }

    /** @return array{date:string, death:bool}|null the termination of the year that is not canceled */
    public function termination(int $id, string $year): ?array
    {
        $out = null;
        foreach ($this->rows['terminations'][$id] ?? [] as $t) {
            if (str_starts_with($t['date'], $year) && ($out === null || $t['date'] > $out['date'])) {
                $out = $t;
            }
        }

        return $out;
    }

    /** The full performance allowance of a month. */
    public function allowanceBase(array $e, string $code, string $p): BigRational
    {
        $items = $this->individual($e['id'], Rules::last($p));
        if (array_key_exists($code, $items) && $this->isIndividual($code)) {
            return $items[$code];
        }
        if ($code === $this->rules->tp && $e['foreign']) {
            return Q::n(0);
        }
        $amount = Q::n(0);
        foreach ($this->rows['schedules'][$e['id']] ?? [] as $s) {
            if ($s['code'] === $code && $s['from'] <= Rules::last($p) && (! $s['to'] || $s['to'] >= Rules::first($p))) {
                $amount = $s['amount'];
            }
        }

        return $amount;
    }

    /** The Active (posted) records of a module, such as Bonus Amounts */
    public function moduleRecords(string $collection): array
    {
        return $this->modules->all($collection, 'Active');
    }

    /** The rate of a month: an exception of the employee, then the most specific posted rate of the year. $kind = tp or ik */
    public function allowanceRate(array $e, string $p, string $kind): BigRational
    {
        foreach ($this->rows['rates'][$e['id']] ?? [] as $r) {
            if ($r['period'] === $p) {
                return Q::n($r[$kind.'_rate'] ?? 0);
            }
        }
        $company = $this->master('/perusahaan', $e['company']);
        $group = (string) ($company['kode_grup_bisnis'] ?? '');
        $unit = (string) ($this->master('/group_bisnis', $group)['kode_unit_bisnis'] ?? '');
        foreach (['Company|'.$e['company'], $group === '' ? '' : 'Business Group|'.$group, $unit === '' ? '' : 'Business Unit|'.$unit, 'All employees|'] as $scope) {
            $item = $kind === 'ik' ? $this->rules->ik : $this->rules->tp;
            $one = $this->annualRates[(int) substr($p, 0, 4).'|'.$scope.'|'.$item] ?? null;
            if ($one) {
                return Q::n($one['rate'][(int) substr($p, 5, 2) - 1] ?? 0);
            }
            $rate = $this->annualRates[(int) substr($p, 0, 4).'|'.$scope] ?? null;
            if ($rate) {
                return Q::n($rate[$kind][(int) substr($p, 5, 2) - 1] ?? 0);
            }
        }

        return Q::n(0);
    }

    /** @return array<int, array{code:string, by:string[], full:bool, amounts:array<string, BigRational>}> */
    public function criteria(string $p): array
    {
        return $this->criteria[$p] ??= $this->criteriaOf($p);
    }

    /** The Salary by Criteria paid by Salary by Schedule (Schedule = Yes): who gets the item and how much, e.g. the spare part of a motorcycle loan. */
    public function scheduleCriteria(string $p): array
    {
        return $this->criteria['S'.$p] ??= $this->criteriaOf($p, true);
    }

    public function taxStatus(int $id, string $p): string
    {
        $best = null;
        $first = null;
        // the PTKP in force on 1 January counts for the whole tax year; a change during the year counts from the next year
        // (the user, 15-12-2026). An employee who joined during the year takes the PTKP of the join date.
        $on = substr($p, 0, 4).'-01-01';
        $join = (string) ($this->employees[$id]['join'] ?? '');
        if (substr($join, 0, 4) === substr($p, 0, 4) && $join > $on) {
            $on = $join;
        }
        foreach ($this->rows['PTKP'][$id] ?? [] as $r) {
            $first ??= $r;
            if ((string) $r['from'] <= $on) {
                $best = $r;
            }
        }

        return ($best ?? $first)['code'] ?? 'TK/0';
    }

    /** A month from $first to $last of the year uses a "PPh Mix" template: the yearly gross-up follows the Pajak Mix sheet (Tax::grossUpYear). */
    public function mixYear(int $id, string $year, int $first, int $last): bool
    {
        for ($k = max(1, $first); $k <= min(12, $last); $k++) {
            if ($this->taxMethod($id, sprintf('%s-%02d', $year, $k)) === 'Mix') {
                return true;
            }
        }

        return false;
    }

    public function taxMethod(int $id, string $p): string
    {
        $code = $this->taxTemplate($id, $p);
        $v = $code === null ? '' : (string) ($this->master('/pph_template', $code)['metode'] ?? $code);

        return match (true) {
            stripos($v, 'mix') !== false => 'Mix', stripos($v, 'gross up') !== false => 'Gross Up', preg_match('/borne|netto/i', $v) === 1 => 'Netto', default => 'Gross'
        };
    }

    /**
     * The taxable items of the employee's PPh Template (the old HRIS listed them per template). null = no list: the PPh 21
     * setting of each salary item counts. NONE = nothing is taxed (e.g. trainees).
     * @return array<string, true>|null
     */
    public function taxItems(int $id, string $p): ?array
    {
        $v = trim((string) ($this->master('/pph_template', (string) $this->taxTemplate($id, $p))['pph_items'] ?? ''));
        if ($v === '') {
            return null;
        }

        return strtoupper($v) === 'NONE' ? [] : array_fill_keys(array_values(array_filter(array_map(fn ($x) => strtoupper(trim(explode(':', $x)[0])), preg_split('/[,\s]+/', $v)))), true);
    }

    /** @return string[] */
    public function grossUpItems(int $id, string $p): array
    {
        $v = (string) ($this->master('/pph_template', (string) $this->taxTemplate($id, $p))['gu_comp'] ?? '') ?: 'BASIC';

        return array_values(array_filter(array_map(fn ($x) => strtoupper(trim($x)), explode(',', $v))));
    }

    public function borneByCompany(int $id, string $p): bool
    {
        $code = $this->taxPolicy['per_emp'] !== 'Yes' ? null : $this->taxTemplate($id, $p);

        return ($code === null ? $this->taxPolicy['def'] : ($this->master('/pph_template', $code)['metode'] ?? $code)) === 'PPh Borne by Company';
    }

    /** The JP Wage Cap of a month from the tab JP Wage Cap (the user, 11-12-2026); null = none there, the cap of the setting is used. */
    public function jpWageCap(string $p): ?BigRational
    {
        $best = null;
        foreach ($this->masters['/jp_wage_cap'] ?? [] as $r) {
            $from = (string) ($r['start_date'] ?? '');
            $to = (string) ($r['end_date'] ?? '');
            if ($from !== '' && $from <= Rules::last($p) && ($to === '' || $to >= Rules::first($p)) && ($best === null || $from > $best['start_date'])) {
                $best = $r;
            }
        }

        return $best === null ? null : Q::n($best['amount'] ?? 0);
    }

    /** The BPJS TK rates in force in a month: rates saved before a later start date stay in rate_hist (the user, 11-12-2026). */
    public static function ratesAt(array $t, string $p): array
    {
        $hist = json_decode((string) ($t['rate_hist'] ?? ''), true);
        if (! is_array($hist) || $hist === [] || (string) ($t['start_date'] ?? '') <= Rules::last($p)) {
            return $t;
        }
        $best = null;
        foreach ($hist as $h) {
            if (is_array($h) && (string) ($h['start_date'] ?? '') <= Rules::last($p) && ($best === null || $h['start_date'] > $best['start_date'])) {
                $best = $h;
            }
        }
        // a month before the first rates: the oldest rates, as before there was a history
        foreach ($best === null ? $hist : [] as $h) {
            if (is_array($h) && ($best === null || (string) ($h['start_date'] ?? '') < $best['start_date'])) {
                $best = $h;
            }
        }

        return $best === null ? $t : array_intersect_key($best, array_flip(['jkk', 'jk', 'jpk', 'jht_p', 'jht_tk', 'jp_p', 'jp_tk'])) + $t;
    }

    /** @return array{template:array, member:bool} */
    public function employment(int $id, string $p): array
    {
        return $this->membership($id, 'BPJS_EMPLOYMENT', '/bpjs_tk', $p)
            ?? ['template' => ['jht_p' => '3.7', 'jht_tk' => 2, 'jp_p' => 2, 'jp_tk' => 1, 'jkk' => '0.24', 'jk' => '0.3'], 'member' => true];
    }

    /** @return array{template:array, member:bool} */
    public function health(int $id, string $p): array
    {
        return $this->membership($id, 'BPJS_HEALTH', '/bpjs_kesehatan', $p) ?? ['template' => ['perusahaan' => 4, 'karyawan' => 1, 'premi_maks' => 12000000], 'member' => true];
    }

    public function minimumWage(string $location, string $p): BigRational
    {
        // the city of the location as its code or its name in any case ("Pekanbaru" = "PEKANBARU": 278 employees on 3388
        // had a location with the name of the city, so their minimum wage was 0; mapping check 12-12-2026)
        $key = fn ($c) => mb_strtoupper(trim((string) $c));
        $city = $key($this->master('/lokasi', $location)['kode_kota'] ?? '');
        $best = null;
        foreach ($city === '' ? [] : $this->masters['/umr'] as $u) {
            if ($key($u['kode_kota'] ?? '') === $city && ($u['start_date'] ?? '') <= Rules::last($p) && ($best === null || ($u['start_date'] ?? '') > ($best['start_date'] ?? ''))) {
                $best = $u;
            }
        }

        return Q::n($best['upah'] ?? 0);
    }

    /** The posted result of a month, with every amount as text. */
    public function posted(int $id, string $p): ?array
    {
        return $this->results[$id][$p] ?? null;
    }

    /**
     * The bruto of the salary of month $p of the employee when that salary is already processed or posted, else null. The THR of a month
     * whose salary was processed first is taxed on that salary (the user, 13-12-2026: "di proint, mrk proses salary analisis dl, kmd proses
     * THR"; THR Natal 2026: 68 of the 80 tax differences are the December salary).
     */
    /** @var array<string, array<int, string>> the sealed totals of the processed or posted salary of a month, of the loaded employees */
    private array $salaryBrutos = [];

    public function salaryBruto(int $id, string $p): ?string
    {
        if (isset($this->results[$id][$p]['bruto'])) {
            return (string) $this->results[$id][$p]['bruto'];
        }
        // one query for the loaded employees of the month (one query per employee made a THR of 854 employees seconds slower; 13-12-2026)
        if (! isset($this->salaryBrutos[$p])) {
            $this->salaryBrutos[$p] = [];
            foreach (array_chunk(array_keys($this->employees), 1000) as $part) {
                foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->whereIn('r.employee_id', $part)
                    ->where('p.type', 'Salary')->where('p.period', $p)->whereIn('r.status', ['Processed', 'Posted'])->orderBy('r.id')->get(['r.employee_id', 'r.totals_encrypted']) as $r) {
                    $this->salaryBrutos[$p][(int) $r->employee_id] = $r->totals_encrypted;
                }
            }
        }
        $sealed = $this->salaryBrutos[$p][$id] ?? null;
        if ($sealed === null && ! isset($this->employees[$id])) {
            $sealed = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $id)
                ->where('p.type', 'Salary')->where('p.period', $p)->whereIn('r.status', ['Processed', 'Posted'])->orderByDesc('r.id')->value('r.totals_encrypted');
        }
        if ($sealed === null) {
            return null;
        }
        $t = json_decode($this->vault->open(SalaryVault::purpose('payroll_results.totals', $id), $sealed), true, 64, JSON_THROW_ON_ERROR);

        return isset($t['bruto']) ? (string) $t['bruto'] : null;
    }

    /**
     * An imported (old HRIS) slip of the join month of someone who joined on or after the cut-off day, when the next month is
     * imported too: the old HRIS paid that month again with the next one (its TER base has it), as HRIS defers it. The tax of the
     * year counts it once (as Blue: 32 of 34 such joiners of 2026; the user, 12-12-2026).
     */
    public function carriedJoin(int $id, string $p): bool
    {
        $e = $this->employees[$id] ?? null;

        return $e !== null && isset($this->resultHistorical[$id][$p], $this->resultHistorical[$id][Rules::month($p, 1)]) && $this->rules->deferred($e['join'], $e['resign'], $p);
    }

    /** Monthly Salary Terminated Employee put this employee, who left before month $p, in the payroll of $p (the user, 12-12-2026). */
    /**
     * The last month of the tax period of someone who left: the resign month, or the month of the end date of his Employee PPh 21
     * Template when that is later (the PPh 21 end date of the old HRIS, extended for a THR paid later; the user, 12-12-2026: the year is
     * then final in that month, the resign month is a TER month). '' for someone who has not left.
     */
    public function taxEnd(array $e): string
    {
        $resign = substr((string) ($e['resign'] ?? ''), 0, 10);
        if ($resign === '') {
            return '';
        }
        $end = '';
        foreach ($this->rows['PPH_TEMPLATE'][$e['id']] ?? [] as $r) {
            if ($r['to'] && $r['to'] > $end) {
                $end = (string) $r['to'];
            }
        }

        return substr($end > $resign && substr($end, 0, 4) === substr($resign, 0, 4) ? $end : $resign, 0, 7);
    }

    public function terminatedPay(int $id, string $p): bool
    {
        return in_array($p, array_column($this->rows['terminated'][$id] ?? [], 'period'), true);
    }

    /**
     * The PPh 21 of a Mantan Pegawai (PMK 168/2023 Pasal 16(6) and 12(8); the user, 12-12-2026): Pasal 17 x the bruto paid to the
     * former employee in the tax period $p, without PTKP or job cost. What was paid before in the period (posted Mantan Pegawai
     * entries before $before, posted THR / Bonus of a Mantan Pegawai) comes first; $amount adds the tax of its own layers.
     *
     * @return array{bruto:BigRational, earlier:BigRational, total:BigRational, tax:BigRational, rate:BigRational, layers:array}
     */
    public function formerTax(int $id, string $p, mixed $amount, ?int $before = null): array
    {
        $earlier = Q::n(0);
        foreach ($this->rows['mantan'][$id] ?? [] as $m) {
            if ($m['period'] === $p && ($before === null || $m['id'] < $before)) {
                $earlier = Q::add($earlier, $m['amount']);
            }
        }
        foreach ($this->thr[$id][$p] ?? [] as $r) {
            if ($r['mantan'] && $r['posted']) {
                $earlier = Q::add($earlier, $r['amount']);
            }
        }
        $total = Q::add($earlier, $amount);
        $all = $this->tax->progressive($total);
        $tax = Q::sub(Q::round($all['tax']), Q::round($this->tax->progressive($earlier)['tax']));
        $rate = Q::pos($amount) ? Q::round(Q::div(Q::mul($tax, 100), $amount), 2) : Q::n(0);

        return ['bruto' => Q::n($amount), 'earlier' => $earlier, 'total' => $total, 'tax' => $tax, 'rate' => $rate, 'layers' => $all['layers']];
    }

    /** The salary of month $p is posted (for anyone). */
    /** @var array<string, int> months with a processed or posted salary of anyone; array<int, array<string, bool>> of the loaded employees */
    private array $salaryRan = [];

    private array $hadSalary = [];

    /** @var array<int, string> the Salary Effective Date of the posted New Employee (not migrated) of an employee (Engine::backPay) */
    private array $newHireFrom = [];

    /** @var array<string, ?string> the first month with a salary result of a company */
    private array $firstMonth = [];

    /** The Salary Effective Date of a New Employee posted in HRIS (not migrated), or null (the user, 17-12-2026). */
    public function newHireFrom(int $id): ?string
    {
        return $this->newHireFrom[$id] ?? null;
    }

    /**
     * The months from $from up to before $p that already paid the salary of employee $id (the user, 17-12-2026): a month with its
     * own salary result (processed or posted), the month before a result that paid it as carry, and the months a result back-paid.
     *
     * @return array<string, true>
     */
    public function salaryPaidMonths(int $id, string $from, string $p): array
    {
        $out = [];
        foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as u', 'u.id', '=', 'r.run_id')->where('u.type', 'Salary')->where('r.employee_id', $id)
            ->whereIn('r.status', ['Processed', 'Posted'])->where('u.period', '>=', substr($from, 0, 7))->where('u.period', '<', $p)->get(['u.period', 'r.totals_encrypted']) as $r) {
            $out[$r->period] = true;
            $t = json_decode((string) $this->vault->open(SalaryVault::purpose('payroll_results.totals', $id), $r->totals_encrypted), true) ?: [];
            if (! Q::zero($t['pr']['carry'] ?? 0)) {
                $out[Rules::month($r->period, -1)] = true;
            }
            foreach ($t['rapel'] ?? [] as $x) {
                $out[(string) ($x['month'] ?? '')] = true;
            }
        }

        return $out;
    }

    /** The first month with a salary result (processed or posted) of the company: no back pay before it (no Rapel back to 2020). */
    public function companyFirstMonth(string $company): ?string
    {
        if (! array_key_exists($company, $this->firstMonth)) {
            $this->firstMonth[$company] = $this->db()->table('payroll_results as r')->join('payroll_runs as u', 'u.id', '=', 'r.run_id')->where('u.type', 'Salary')
                ->where('r.company_code', $company)->whereIn('r.status', ['Processed', 'Posted'])->min('u.period');
        }

        return $this->firstMonth[$company];
    }

    /** null when no salary of month $p was processed at all, else whether employee $id had a salary in it */
    public function hadSalary(int $id, string $p): ?bool
    {
        return isset($this->salaryRan[$p]) ? isset($this->hadSalary[$id][$p]) : null;
    }

    public function monthPosted(string $p): bool
    {
        return isset($this->postedMonths[$p]);
    }

    /** The last posted month before $p in the same year. */
    public function lastPosted(int $id, string $p): ?array
    {
        $months = array_filter(array_keys($this->results[$id] ?? []), fn ($m) => $m < $p && substr($m, 0, 4) === substr($p, 0, 4));

        return $months ? $this->results[$id][max($months)] : null;
    }

    /** @return array{amount:BigRational, tax:BigRational} */
    public function thr(int $id, string $p, bool $onlyPosted, bool $withOld = true): array
    {
        // a THR of a Mantan Pegawai (paid after leaving, BP 21) is not income of the 1721-A1 (the user, 12-12-2026)
        $rows = array_filter($this->thr[$id][$p] ?? [], fn ($r) => (! $onlyPosted || $r['posted']) && ($withOld || ! $r['old']) && ! $r['mantan']);

        return ['amount' => Q::add(0, ...array_column($rows, 'amount')), 'tax' => Q::add(0, ...array_column($rows, 'tax'))];
    }

    /**
     * The THR paid with the salary of month $p (Payment Monthly): the amount, the parts and the loan it paid.
     *
     * @return array{net:BigRational, loan:BigRational, parts:array}
     */
    public function thrMonthly(int $id, string $p): array
    {
        $rows = array_filter($this->thr[$id][$p] ?? [], fn ($r) => $r['monthly']);
        $parts = [];
        foreach ($rows as $r) {
            foreach ($r['parts'] as [$code, $amount]) {
                $parts[] = [(string) $code, Q::n($amount)];
            }
        }

        return ['net' => Q::add(0, ...array_column($rows, 'net')), 'loan' => Q::add(0, ...array_column($rows, 'loan')), 'parts' => $parts];
    }

    /**
     * What a THR of $code already paid in the year in other months, per item (THR Lalu: the second payment is the whole THR less this).
     *
     * @return array<string, BigRational>
     */
    public function thrPaid(int $id, string $year, string $code, string $except): array
    {
        $out = [];
        foreach ($this->thr[$id] ?? [] as $p => $rows) {
            foreach ($rows as $r) {
                if (str_starts_with($p, $year) && $p !== $except && $r['code'] === $code && $r['posted']) {
                    foreach ($r['parts'] as [$c, $amount]) {
                        $out[(string) $c] = Q::add($out[(string) $c] ?? 0, $amount);
                    }
                }
            }
        }

        return $out;
    }

    /** Another THR / Bonus of the year than $code (THR Policy: an employee has one THR only) */
    public function otherThr(int $id, string $year, string $code): bool
    {
        foreach ($this->thr[$id] ?? [] as $p => $rows) {
            foreach ($rows as $r) {
                if (str_starts_with($p, $year) && $r['code'] !== $code) {
                    return true;
                }
            }
        }

        return false;
    }

    public function leaveAllowanceMonth(): int
    {
        return min(12, max(1, (int) $this->rules->policy['bpc_month'] ?: 1));
    }

    /** The leave travel allowance (BPC) for the months of a service year that were worked away from the point of hire. */
    public function leaveAllowance(array $e, int $year): array
    {
        $policy = $this->rules->policy;
        $none = ['months' => 0, 'amount' => Q::n(0), 'status' => $e['poh'] === '' ? 'No PoH' : 'Not employed'];
        if (! $e['join'] || $e['poh'] === '' || (int) substr($e['join'], 0, 4) > $year) {
            return $none;
        }
        $places = $this->places($e);
        $day = sprintf('%02d', max(1, $this->rules->cutoff - 1));
        $minimum = is_numeric($policy['bpc_min']) && $policy['bpc_min'] >= 0 ? (int) $policy['bpc_min'] : 12;
        $count = 0;
        $last = null;
        for ($p = substr($e['join'], 0, 7); $p <= $year.'-12'; $p = Rules::month($p, 1)) {
            $date = "$p-$day";
            $employed = $e['join'] <= $date && (! $e['resign'] || $e['resign'] >= $date);
            $place = null;
            foreach ($employed ? $places : [] as $x) {
                $place = $x['from'] <= $date ? $x['location'] : $place;
            }
            if ($place !== null && $this->away($e['poh'], $place)) {
                $count++;
                $last = $place;
            } elseif ($employed && $policy['bpc_reset'] !== 'No') {
                $count = 0;
                $last = null;
            }
            if (substr($p, 5) !== '12') {
                continue;
            }
            $pay = sprintf('%04d-%02d-01', (int) substr($p, 0, 4) + 1, $this->leaveAllowanceMonth());
            $service = Rules::months($e['join'], $pay);
            if ((int) substr($p, 0, 4) !== $year) {
                $count = $service >= $minimum ? 0 : $count;

                continue;
            }
            $gone = $e['resign'] && $e['resign'] < $pay && $policy['bpc_resign'] !== 'Yes';
            $rate = $last === null ? Q::n(0) : $this->leaveRate($e['poh'], $last, $pay, $this->businessGroup($e));
            $persons = 1;
            // a business group with its own BPC persons rules uses them (the user, 12-12-2026: per Business Group; First
            // Resources, Sugarcane); the other groups follow the Payroll Policy
            $own = (string) ($this->masters['/group_bisnis'][$this->businessGroup($e)]['bpc_max_persons'] ?? '') !== '';
            if ($own || $policy['bpc_persons'] === 'Employee and living family (Business Group)') {
                $persons += $this->leaveFamily($e, $pay);
            } elseif ($policy['bpc_persons'] === 'Employee and dependents (PTKP)' && preg_match('#^(TK|K)/(\d)#', $this->taxStatus($e['id'], $pay), $m)) {
                $persons += ($m[1] === 'K' ? 1 : 0) + (int) $m[2];
            }

            return ['months' => $count, 'rate' => $rate, 'persons' => $persons, 'location' => $last,
                'amount' => $service >= $minimum && $count > 0 && ! $gone ? Q::mul(Q::div($count, 12), $rate, $persons) : Q::n(0),
                'status' => ! $count ? 'No months outside PoH' : ($gone ? 'Resigned before payment' : ($service < $minimum ? "Carried to next year (service $service < $minimum months)" : 'Paid'))];
        }

        return $none;
    }

    /**
     * The family members counted for the BPC (the user, 12-12-2026): living members only (Alive not No, no date of death
     * before the payment), by the rules of the business group of the company (Business Group: BPC spouse, parents, maximum
     * children and the age of a child, empty = no limit). Default: spouse and children, no parents.
     */
    private function leaveFamily(array $e, string $pay): int
    {
        $group = $this->masters['/group_bisnis'][$this->businessGroup($e)] ?? [];
        // a female employee is counted alone (the user, 12-12-2026, BPC guide)
        if (($group['bpc_female_alone'] ?? '') === 'Yes' && ($e['gender'] ?? '') === 'Female') {
            return 0;
        }
        // a child counts only when Belum Nikah and Not Working (the user, 12-12-2026); empty = Belum Nikah / Not Working, the
        // migrated rows have Yes for working
        $single = ($group['bpc_child_single'] ?? '') === 'Yes';
        $max = is_numeric($group['bpc_max_persons'] ?? null) && (int) $group['bpc_max_persons'] > 0 ? (int) $group['bpc_max_persons'] - 1 : null;
        $spouse = ($group['bpc_spouse'] ?? '') !== 'No';
        $parents = ($group['bpc_parents'] ?? '') === 'Yes';
        $maxChild = is_numeric($group['bpc_child_max'] ?? null) ? max(0, (int) $group['bpc_child_max']) : null;
        $age = is_numeric($group['bpc_child_age'] ?? null) && (int) $group['bpc_child_age'] > 0 ? (int) $group['bpc_child_age'] : null;
        $n = ['Spouse' => 0, 'Child' => 0, 'Parent' => 0];
        $rows = $this->db()->table('employee_details')->where('employee_id', $e['id'])->where('section', 'family')->where('is_active', true)->orderBy('sequence')->get(['type_code', 'data']);
        foreach ($rows as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            $rel = \App\Services\Hris\NewEmployeeService::relationRole((string) ($r->type_code ?: ($d['rel'] ?? '')));
            $dead = ($d['hidup'] ?? '') === 'No' || (($d['tgl_wafat'] ?? '') !== '' && $d['tgl_wafat'] <= $pay);
            if ($dead) {
                continue;
            }
            if ($rel === 'Spouse' && $spouse) {
                $n['Spouse'] = 1;
            } elseif (($rel === 'Father' || $rel === 'Mother') && $parents) {
                $n['Parent']++;
            } elseif ($rel === 'Child') {
                $born = (string) ($d['tgl'] ?? '');
                // up to the age: a child of 23 years still counts until the 24th birthday
                if ($age !== null && ($born === '' || Rules::months($born, $pay) >= ($age + 1) * 12)) {
                    continue;
                }
                $kawin = strtoupper(trim((string) ($d['kawin'] ?? '')));
                $kerja = strtoupper(trim((string) ($d['kerja'] ?? '')));
                if ($single && (! in_array($kawin, ['', 'BELUM NIKAH', 'MS001'], true) || in_array($kerja, ['WORKING', 'WRK', 'YES', '1'], true))) {
                    continue;
                }
                $n['Child']++;
            }
        }
        if ($maxChild !== null) {
            $n['Child'] = min($n['Child'], $maxChild);
        }

        return $max === null ? array_sum($n) : min($max, array_sum($n));
    }

    /** the business group of the company of the employee */
    private function businessGroup(array $e): string
    {
        return (string) ($this->masters['/perusahaan'][$e['company']]['kode_grup_bisnis'] ?? '');
    }

    public function master(string $collection, string $code): array
    {
        return $this->masters[$collection][$code] ?? [];
    }

    private function masters(): void
    {
        $names = ['/komponen_gaji', '/bpjs_tk', '/bpjs_kesehatan', '/pph_ter', '/pph_pajak', '/ptkp', '/biaya_jabatan', '/pph_pesangon', '/pph_template', '/kriteria_gaji', '/lokasi', '/umr', '/perusahaan',
            '/group_bisnis', '/tingkat_peringatan', '/trn_hari_libur', '/template_gaji', '/bpc_rate', '/__terminasi', '/kota', '/provinsi', '/pinjaman_komponen_gaji', '/tipe_pinjaman', '/jp_wage_cap'];
        $this->masters = array_fill_keys($names, []);
        // codes of old records are still needed, but their rates are not used
        $any = ['/komponen_gaji', '/lokasi', '/perusahaan', '/group_bisnis', '/tingkat_peringatan', '/pph_template', '/template_gaji', '/__terminasi', '/kota', '/provinsi', '/pph_ter', '/pph_pesangon',
            // a running loan keeps the subsidy of its type, also when the type is made Inactive later
            '/tipe_pinjaman'];
        // an Inactive holiday is no holiday, as for leave (the user, 05-12-2026: what is used elsewhere can be made Inactive)
        foreach ($this->db()->table('master_records')->whereIn('collection', $names)->where('status', '!=', 'Deleted')->orderBy('id')->get(['collection', 'record_key', 'status', 'data', 'effective_to']) as $m) {
            // a BPJS TK Template with an End Date stays in the months up to that date (UAT 16-12-2026), also when it is Inactive now
            if ($m->status === 'Active' || in_array($m->collection, $any, true) || ($m->collection === '/bpjs_tk' && $m->effective_to !== null)) {
                $this->masters[$m->collection][$m->record_key] = $this->vault->openJson(json_decode($m->data, true) ?: [], SalaryVault::purpose('master_records.data', $m->collection.'|'.$m->record_key));
            }
        }
        $all = fn (string $c) => array_values($this->masters[$c]);
        $this->rules = new Rules(array_merge(config('hris.policy_default.pay'), array_filter($this->policies->get('pay'), fn ($v) => $v !== null && $v !== '')),
            array_filter(array_map(fn ($h) => (string) ($h['tanggal'] ?? ''), $all('/trn_hari_libur'))));

        $this->taxPolicy = array_merge(config('hris.policy_default.pph'), array_filter($this->policies->get('pph'), fn ($v) => $v !== null && $v !== ''));
        $this->tax = new Tax($all('/pph_ter'), $all('/pph_pajak'), $all('/ptkp'), $all('/biaya_jabatan')[0] ?? [], $all('/pph_pesangon'), $this->taxPolicy);
        foreach ($this->modules->all('/tp_rate_annual', 'Posted') as $r) {
            $f = $r->fields;
            // a rate of one salary item (the user, 04-12-2026) has the item in its key; an older rate has TP and IK together
            $key = (int) $f['tahun'].'|'.(($f['scope'] ?? '') ?: 'All employees').'|'.($f['scode'] ?? '').(($f['item'] ?? '') === '' ? '' : '|'.$f['item']);
            if (! isset($this->annualRates[$key]) || (int) $f['ver'] > $this->annualRates[$key]['ver']) {
                $this->annualRates[$key] = ['ver' => (int) $f['ver'], 'tp' => $f['tp'] ?? [], 'ik' => $f['ik'] ?? [], 'rate' => $f['rate'] ?? []];
            }
        }
        $this->areas = $this->modules->setting('ltaArea', []);
        $this->areaRates = $this->modules->setting('ltaMx', []);
    }

    private function transactions(array $ids): void
    {
        $db = $this->db();
        $opened = fn ($t, string $column) => $this->vault->openJson(json_decode($t->{$column} ?? '{}', true) ?: [], SalaryVault::purpose('transactions.'.$column, $t->employee_id));
        $types = ['/trn_personal_salary', '/new_employee', '/salary_by_schedule', '/ScreenSalaryAdjustment', '/mantan_pegawai'];
        $lines = [];
        foreach ($db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('t.employee_id', $ids)->where('t.status', 'Posted')->whereIn('t.type', $types)
            ->orderBy('l.line_no')->get(['l.transaction_id', 'l.item_code', 'l.amount_encrypted', 'l.quantity', 'l.effective_from', 't.employee_id']) as $l) {
            $lines[$l->transaction_id][] = [$l->item_code, Q::n($this->vault->open(SalaryVault::purpose('transaction_lines.amount', $l->employee_id), $l->amount_encrypted)), $l->quantity, $l->effective_from];
        }
        $all = $db->table('transactions')->whereIn('employee_id', $ids)->where('status', 'Posted')->whereIn('type', [...$types, '/trn_pelanggaran', '/employee_movement', '/terminated_salary'])
            ->orderBy('id')->get(['id', 'type', 'employee_id', 'effective_date', 'effective_to', 'period', 'reason_code', 'posted_at', 'undo_data', 'data', 'is_historical', 'company_code'])->all();
        // Mass Salary Changes (the user, 11-12-2026): one SK of many employees; each employee gets it as a salary decision of its own
        $massLines = $db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('t.type', \App\Services\Hris\SalaryService::MASS)
            ->where('t.status', 'Posted')->whereIn('l.employee_id', $ids)->orderBy('l.line_no')->get(['l.transaction_id', 'l.employee_id', 'l.item_code', 'l.amount_encrypted', 't.effective_date']);
        $massRows = [];
        foreach ($massLines as $l) {
            $massRows[$l->transaction_id.'|'.$l->employee_id] ??= (object) ['id' => (int) $l->transaction_id, 'type' => '/trn_personal_salary', 'employee_id' => (int) $l->employee_id,
                'effective_date' => $l->effective_date, 'effective_to' => null, 'period' => null, 'reason_code' => null, 'posted_at' => null, 'undo_data' => null, 'data' => '{}', 'mass' => true];
            $lines['m'.$l->transaction_id.'|'.$l->employee_id][] = [$l->item_code, Q::n($this->vault->open(SalaryVault::purpose('transaction_lines.amount', $l->employee_id), $l->amount_encrypted)), null];
        }
        if ($massRows) {
            $all = array_merge($all, array_values($massRows));
            usort($all, fn ($a, $b) => (int) $a->id <=> (int) $b->id);
        }
        foreach ($all as $t) {
            $add = function (string $kind, array $row) use ($t) {
                $this->rows[$kind][$t->employee_id][] = $row;
            };
            $own = isset($t->mass) ? ($lines['m'.$t->id.'|'.$t->employee_id] ?? []) : ($lines[$t->id] ?? []);
            switch ($t->type) {
                case '/trn_personal_salary':
                case '/new_employee':
                    $items = array_column($own, 1, 0);
                    $basic = array_intersect_key($items, array_flip(config('hris.basic_items')));
                    // a New Employee counts from its Salary Effective Date (the date of its lines; the user, 17-12-2026), else the join date
                    $from = $t->type === '/new_employee' ? (min(array_filter(array_column($own, 3)) ?: [$t->effective_date])) : $t->effective_date;
                    if ($t->type === '/new_employee' && empty($t->is_historical)) {
                        $this->newHireFrom[(int) $t->employee_id] = substr((string) $from, 0, 10);
                    }
                    $add('salary', ['from' => $from, 'id' => $t->id, 'basic' => array_values($basic)[0] ?? null, 'items' => array_diff_key($items, $basic)]);
                    break;
                case '/salary_by_schedule':
                    foreach ($own as [$code, $amount, $every]) {
                        $add('schedules', ['code' => $code, 'amount' => $amount, 'every' => (int) $every ?: 1, 'from' => $t->effective_date, 'to' => $t->effective_to, 'tid' => (int) $t->id]);
                    }
                    break;
                case '/ScreenSalaryAdjustment':
                    foreach ($own as [$code, $amount]) {
                        $add('other', ['code' => $code, 'amount' => $amount, 'period' => $t->period]);
                    }
                    break;
                case '/mantan_pegawai':
                    $add('mantan', ['id' => (int) $t->id, 'period' => (string) $t->period, 'amount' => Q::add(0, ...array_column($own, 1))]);
                    break;
                case '/terminated_salary':
                    $add('terminated', ['period' => (string) $t->period]);
                    break;
                case '/trn_pelanggaran':
                    $level = $this->master('/tingkat_peringatan', (string) $t->reason_code);
                    if ($level && $t->effective_date) {
                        // the first month of the deduction chosen on the violation (the user, 13-12-2026); older records: by the issue date
                        // items: the salary items the level deducts (Disciplinary Setup, the user, 16-12-2026); empty = the Payroll Policy (TP / IK)
                        $add('warnings', ['from' => $t->effective_date, 'to' => $t->effective_to, 'pct' => $level['potongan_tp'] ?? 0, 'months' => (int) ($level['potongan_bulan'] ?? 0),
                            'start' => (string) ($opened($t, 'data')['periode_potongan'] ?? ''),
                            'items' => array_values(array_filter(array_map('trim', explode(',', (string) ($level['potongan_items'] ?? ''))), fn ($c) => $c !== ''))]);
                    }
                    break;
                default:
                    $undo = $opened($t, 'undo_data');
                    // a PCN posted before its effective date that is not applied yet (the user, 12-12-2026): the master still has the
                    // old job, the PCN counts from its effective date (a move to another company in the year closes the old tax period)
                    if ($t->type === '/employee_movement' && ! empty($undo['scheduled'])) {
                        $d = $opened($t, 'data');
                        $new = [];
                        foreach (self::PCN_FIELDS as $f => $column) {
                            if ((string) ($d[$f] ?? '') !== '') {
                                $new[$column] = [null, (string) $d[$f]];
                            }
                        }
                        // the work location from its own start date, as an applied PCN (A4-14/16, 17-12-2026)
                        $locFrom = (string) ($d['tanggal_awal_lokasi_fisik'] ?? '');
                        if (isset($new['physical_location_code']) && $locFrom !== '' && $locFrom !== $t->effective_date) {
                            $add('moves', ['from' => $locFrom, 'order' => $t->posted_at, 'changes' => ['physical_location_code' => $new['physical_location_code']], 'scheduled' => true]);
                            unset($new['physical_location_code']);
                        }
                        $add('moves', ['from' => $t->effective_date, 'order' => $t->posted_at, 'changes' => $new, 'scheduled' => true]);
                        $this->scheduledPlan($t, $undo['plan']['amounts'] ?? null, $add);
                        break;
                    }
                    $changes = $undo['employee'] ?? [];
                    // a PCN whose Work Location starts on its own date (the user, 10-12-2026): the location counts from that date, the rest from the Effective Date
                    $locFrom = $t->type === '/employee_movement' && isset($changes['physical_location_code']) ? (string) ($opened($t, 'data')['tanggal_awal_lokasi_fisik'] ?? '') : '';
                    if ($locFrom !== '' && $locFrom !== $t->effective_date) {
                        $add('moves', ['from' => $locFrom, 'order' => $t->posted_at, 'changes' => ['physical_location_code' => $changes['physical_location_code']]]);
                        unset($changes['physical_location_code']);
                    }
                    // a migrated PCN keeps no old values: the months before it take the job of the last posted slip (the user, 12-12-2026)
                    $add('moves', ['from' => $t->effective_date, 'order' => $t->posted_at, 'changes' => $changes, 'migrated' => $t->type === '/employee_movement' && $t->is_historical && empty($undo['employee'])]);
                    // items of the salary decision that the PCN stops (MovementModule::criteriaStops): 0 from its date
                    if (! empty($undo['criteria_stop']) && $t->effective_date) {
                        $add('salary', ['from' => $undo['criteria_from'] ?? $t->effective_date, 'id' => $t->id, 'basic' => null, 'items' => array_fill_keys($undo['criteria_stop'], Q::n(0))]);
                    }
                    // items the PCN gives another amount by Salary by Criteria (MovementModule::criteriaSets)
                    if (! empty($undo['criteria_set']) && $t->effective_date) {
                        $add('salary', ['from' => $undo['criteria_from'] ?? $t->effective_date, 'id' => $t->id, 'basic' => null, 'items' => array_map(fn ($v) => Q::n((string) $v), $undo['criteria_set'])]);
                    }
            }
        }
        $this->cutSchedules($ids);
        foreach ($ids as $id) {
            if (isset($this->rows['salary'][$id])) {
                usort($this->rows['salary'][$id], fn ($a, $b) => [$a['from'], $a['id']] <=> [$b['from'], $b['id']]);
            }
            if (isset($this->rows['moves'][$id])) {
                usort($this->rows['moves'][$id], fn ($a, $b) => $a['order'] <=> $b['order']);
            }
        }
        foreach ($db->table('transactions')->whereIn('employee_id', $ids)->where('type', '/employee_termination')->where('status', '<>', 'Canceled')->get(['employee_id', 'effective_date', 'reason_code']) as $t) {
            $m = $this->master('/__terminasi', (string) $t->reason_code);
            $this->rows['terminations'][$t->employee_id][] = ['date' => (string) $t->effective_date, 'death' => $t->reason_code === 'MD'
                || preg_match('/meninggal|death|deceased/i', implode(' ', [$m['nama'] ?? '', $m['alasan_terminasi_pph'] ?? '', $t->reason_code])) === 1];
        }
        $loans = $db->table('employee_loans as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('l.employee_id', $ids)->where('t.status', 'Posted')->orderBy('l.id')
            ->get(['l.id', 'l.employee_id', 'l.loan_type_code', 'l.first_installment_period', 'l.tenor', 'l.installment_amount_encrypted', 'l.principal_amount_encrypted', 'l.eliminated_at',
                // USER DECISION C (13-12-2026): a loan saved with employee_share is already only the part of the employee
                DB::raw("JSON_EXTRACT(t.data, '$.employee_share') as employee_share")]);
        // the THR payments of the loans (THR Process Entry, Loan; the user, 06-12-2026)
        $pays = LoanSchedule::pays($loans->pluck('employee_id', 'id')->all(), $this->vault);
        foreach ($loans as $l) {
            $open = fn (string $c) => Q::n($this->vault->open(SalaryVault::purpose('employee_loans.'.$c, $l->employee_id), $l->{$c.'_encrypted'}));
            $this->rows['loans'][$l->employee_id][] = ['id' => $l->id, 'from' => $l->first_installment_period, 'tenor' => (int) $l->tenor, 'amount' => $open('installment_amount'),
                'principal' => $open('principal_amount'), 'eliminated' => $l->eliminated_at, 'item' => $this->loanItem((string) $l->loan_type_code), 'pays' => $pays[$l->id] ?? [],
                'share' => $l->employee_share === null ? $this->loanShare((string) $l->loan_type_code) : null];
        }
    }

    private function assignments(array $ids): void
    {
        foreach ($this->db()->table('employee_assignments')->whereIn('employee_id', $ids)->where('is_active', true)->orderBy('effective_from')->orderBy('id')
            ->get(['employee_id', 'type', 'code', 'registration_code', 'is_member', 'effective_from', 'effective_to']) as $a) {
            $this->rows[$a->type][$a->employee_id][] = ['code' => (string) $a->code, 'npp' => (string) $a->registration_code, 'from' => $a->effective_from, 'to' => $a->effective_to, // a membership that ended (Inactive with an end date) still counts in the months up to its end date
                'member' => $a->is_member === null || (bool) $a->is_member || $a->effective_to !== null];
        }
        // BPJS Kesehatan additional members (UAT 09-12-2026)
        foreach ($this->db()->table('employee_bpjs_health_family')->whereIn('employee_id', $ids)->where('is_active', true)->get(['employee_id', 'effective_from', 'effective_to']) as $f) {
            $this->rows['BPJS_FAMILY'][$f->employee_id][] = ['from' => $f->effective_from, 'to' => $f->effective_to];
        }
        $this->planMemberships($ids);
    }

    /** @var array<int, list<array{0:string, 1:string, 2:string}>> employee => [kind, code, from] of scheduled PCNs (A4-21) */
    private array $pcnMemberships = [];

    /** @var array<int, array<int, ?string>> employee => schedule transaction id => the day before a scheduled PCN closes it, null = canceled */
    private array $pcnScheduleCuts = [];

    /**
     * What a PCN posted before its effective date changes from its dates (MovementModule::scheduledPlan; the user, 17-12-2026,
     * A4-17/21): the Salary by Criteria items it sets or stops, the Salary by Schedule rows it adds, closes or cancels, and the KPP,
     * BU BPJS and PPh 21 template codes. PcnDue writes them for real on the effective date; until then the payroll reads them here.
     */
    private function scheduledPlan(object $t, mixed $plan, \Closure $add): void
    {
        if (! is_array($plan)) {
            return;
        }
        $from = (string) (($plan['alw'] ?? '') ?: $t->effective_date);
        if (! empty($plan['criteria_stop'])) {
            $add('salary', ['from' => $from, 'id' => $t->id, 'basic' => null, 'items' => array_fill_keys(array_map('strval', $plan['criteria_stop']), Q::n(0))]);
        }
        if (! empty($plan['criteria_set'])) {
            $add('salary', ['from' => $from, 'id' => $t->id, 'basic' => null, 'items' => array_map(fn ($v) => Q::n((string) $v), $plan['criteria_set'])]);
        }
        $before = (new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        foreach ($plan['schedule']['close'] ?? [] as $c) {
            $this->pcnScheduleCuts[(int) $t->employee_id][(int) $c[0]] = $before;
        }
        foreach ($plan['schedule']['cancel'] ?? [] as $c) {
            $this->pcnScheduleCuts[(int) $t->employee_id][(int) $c[0]] = null;
        }
        foreach ($plan['schedule']['add'] ?? [] as [$item, $amount, $every, $start, $to]) {
            $add('schedules', ['code' => (string) $item, 'amount' => Q::n((string) $amount), 'every' => max(1, (int) $every), 'from' => (string) $start, 'to' => $to, 'tid' => 0]);
        }
        foreach ($plan['memberships'] ?? [] as [$kind, $code, $date]) {
            $this->pcnMemberships[(int) $t->employee_id][] = [(string) $kind, (string) $code, (string) $date];
        }
    }

    /** The Salary by Schedule rows that scheduled PCNs close (end the day before) or cancel. @param int[] $ids */
    private function cutSchedules(array $ids): void
    {
        foreach ($ids as $id) {
            $cuts = $this->pcnScheduleCuts[$id] ?? [];
            unset($this->pcnScheduleCuts[$id]);
            if (! $cuts || ! isset($this->rows['schedules'][$id])) {
                continue;
            }
            $rows = [];
            foreach ($this->rows['schedules'][$id] as $s) {
                $tid = (int) ($s['tid'] ?? 0);
                if ($tid && array_key_exists($tid, $cuts)) {
                    if ($cuts[$tid] === null || $cuts[$tid] < $s['from']) {
                        continue;
                    }
                    $s['to'] = $s['to'] && $s['to'] < $cuts[$tid] ? $s['to'] : $cuts[$tid];
                }
                $rows[] = $s;
            }
            $this->rows['schedules'][$id] = $rows;
        }
    }

    /** The KPP, BU BPJS and PPh 21 template codes of scheduled PCNs, from their dates, as Membership::apply would write them. @param int[] $ids */
    private function planMemberships(array $ids): void
    {
        foreach ($ids as $id) {
            $plans = $this->pcnMemberships[$id] ?? [];
            unset($this->pcnMemberships[$id]);
            usort($plans, fn ($a, $b) => strcmp($a[2], $b[2]));
            foreach ($plans as [$kind, $code, $date]) {
                $col = in_array($kind, ['BPJS_EMPLOYMENT', 'BPJS_HEALTH'], true) ? 'npp' : 'code';
                $rows = $this->rows[$kind][$id] ?? [];
                $old = null;
                foreach ($rows as $i => $r) {
                    if ($r['from'] <= $date && (! $r['to'] || $r['to'] >= $date)) {
                        $old = $i;
                    }
                }
                if ($old !== null ? (string) $rows[$old][$col] === $code : ! in_array($kind, ['KPP', 'PPH_TEMPLATE'], true)) {
                    continue;
                }
                $new = ($old !== null ? $rows[$old] : ['code' => '', 'npp' => '', 'to' => null, 'member' => true]);
                $new[$col] = $code;
                $new['from'] = $date;
                if ($old !== null) {
                    if ($rows[$old]['from'] === $date) {
                        unset($rows[$old]);
                    } else {
                        $rows[$old]['to'] = (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
                    }
                }
                $rows[] = $new;
                usort($rows, fn ($a, $b) => strcmp((string) $a['from'], (string) $b['from']));
                $this->rows[$kind][$id] = array_values($rows);
            }
        }
    }

    /** The number of BPJS Kesehatan additional members of the employee in force in month $p (any day of the month). */
    public function healthFamily(int $id, string $p): int
    {
        return count(array_filter($this->rows['BPJS_FAMILY'][$id] ?? [], fn ($f) => $f['from'] <= Rules::last($p) && (! $f['to'] || $f['to'] >= Rules::first($p))));
    }

    private function loadResults(array $ids, string $year): void
    {
        $rows = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->whereIn('r.employee_id', $ids)->where('r.status', '<>', 'Replaced')
            ->whereIn('p.type', ['Salary', 'THR'])->whereBetween('p.period', [$year.'-01', $year.'-12'])
            ->where(fn ($q) => $q->where('p.type', 'THR')->orWhere('r.status', 'Posted'))->get(['r.employee_id', 'r.status', 'r.totals_encrypted', 'p.type', 'p.period', 'p.code', 'r.company_code', 'r.physical_location_code', 'r.payroll_location_code',
                'r.department_code', 'r.job_title_code', 'r.job_level_code', 'r.employee_type_code', 'r.cost_center_code', 'p.is_historical']);
        foreach ($rows as $r) {
            $t = json_decode($this->vault->open(SalaryVault::purpose('payroll_results.totals', $r->employee_id), $r->totals_encrypted), true, 64, JSON_THROW_ON_ERROR);
            if ($r->type === 'Salary') {
                $this->results[$r->employee_id][$r->period] = $t;
                $this->resultCompany[$r->employee_id][$r->period] = $r->company_code;
                if ($r->status === 'Posted') {
                    if ($r->is_historical) {
                        $this->resultHistorical[$r->employee_id][$r->period] = true;
                    }
                    $this->resultJob[$r->employee_id][$r->period] = ['company' => $r->company_code, 'location' => $r->physical_location_code, 'payroll_location' => $r->payroll_location_code,
                        'department' => $r->department_code, 'title' => $r->job_title_code, 'level' => $r->job_level_code, 'type' => $r->employee_type_code, 'cost_center' => $r->cost_center_code];
                }
            } else {
                // the taxable part counts for the tax of the month (THR Item Master PPh = No, Generate PPh = No; the user, 06-12-2026)
                $this->thr[$r->employee_id][$r->period][] = ['amount' => Q::n($t['taxable'] ?? $t['total']), 'tax' => Q::n($t['pph']), 'posted' => $r->status === 'Posted',
                    // a THR of the old HRIS (migrated): taxed in its own run there, the salary of the month kept its own TER (12-12-2026)
                    'old' => (bool) $r->is_historical, 'code' => (string) $r->code, 'mantan' => isset($t['mantan']),
                    // Payment Monthly: paid with the salary of the month, less the loan it paid; the parts for THR Lalu (the user, 06-12-2026)
                    'monthly' => ($t['pay'] ?? 'Cash') === 'Monthly', 'net' => Q::sub($t['total'], $t['loan'] ?? 0), 'loan' => Q::n($t['loan'] ?? 0), 'parts' => $t['parts'] ?? [], 'full' => $t['full'] ?? null];
            }
        }
    }

    /**
     * The KPP, NPP or template used for employee $id in month $p ($key code or npp), with the C&B Diary exceptions; the
     * payroll result keeps them (the user, 11-12-2026).
     */
    public function assigned(int $id, string $type, string $p, string $key = 'code'): string
    {
        return (string) ($this->assignment($id, $type, Rules::last($p))[$key] ?? '');
    }

    private function assignment(int $id, string $type, string $date): ?array
    {
        return self::pick($this->rows[$type][$id] ?? [], $date);
    }

    /**
     * The record of a date: the last one (in start order) that starts on or before it, else the first. Also used by the
     * KPP Changes screen to show the record of each month (the user, 09-12-2026). @param array<int, array{from:?string}> $rows
     */
    public static function pick(array $rows, string $date): ?array
    {
        $out = null;
        foreach ($rows as $r) {
            $out = $r['from'] <= $date ? $r : $out;
        }

        return $out ?? $rows[0] ?? null;
    }

    private function taxTemplate(int $id, string $p): ?string
    {
        $out = null;
        foreach ($this->rows['PPH_TEMPLATE'][$id] ?? [] as $r) {
            $out = $r['from'] <= Rules::last($p) ? $r['code'] : $out;
        }

        return $out;
    }

    private function membership(int $id, string $type, string $collection, string $p): ?array
    {
        $r = $this->assignment($id, $type, Rules::last($p));
        $templates = $this->masters[$collection];
        $template = $templates[$r['code'] ?? ''] ?? array_values($templates)[0] ?? null;
        if ($template !== null && $collection === '/bpjs_tk') {
            $template = self::ratesAt($template, $p);
        }
        // the BPJS TK Template is not used after its End Date (UAT 16-12-2026): from the month after it, no BPJS TK (JHT, JKK/JKM, JP)
        $ended = $template !== null && $collection === '/bpjs_tk' && (string) ($template['end_date'] ?? '') !== '' && $template['end_date'] < Rules::first($p);
        // no membership row: not a member, nothing is charged (as the old HRIS; the user, 08-12-2026). A new employee always gets the rows.
        $member = ! $ended && $r && $r['member'] && $r['from'] <= Rules::last($p) && (! $r['to'] || $r['to'] >= Rules::first($p));

        return $template === null ? null : ['template' => $template, 'member' => $member];
    }

    /** @return array<string, true> the items whose criteria say Prorate = No (also the ones paid by Salary by Schedule): paid in full in a paid month */
    public function unprorated(string $p): array
    {
        $out = [];
        foreach ($this->masters['/kriteria_gaji'] ?? [] as $code => $h) {
            $on = ($h['start_date'] ?? '') !== '' && $h['start_date'] <= Rules::last($p) && (($h['end_date'] ?? '') === '' || $h['end_date'] >= Rules::first($p));
            if ($on && ($h['prorate'] ?? '') === 'No') {
                $out[(string) $code] = true;
            }
        }

        return $out;
    }

    private function criteriaOf(string $p, bool $scheduled = false): array
    {
        $names = ['job level' => 'level', 'tingkat jabatan' => 'level', 'location' => 'location', 'lokasi' => 'location', 'lokasi fisik' => 'location', 'employee type' => 'type', 'tipe karyawan' => 'type',
            'department' => 'department', 'departemen' => 'department', 'company' => 'company', 'perusahaan' => 'company', 'position' => 'title', 'posisi' => 'title', 'jabatan' => 'title',
            'location group' => 'location_group', 'lokasi grup' => 'location_group', 'grup lokasi' => 'location_group', 'golongan' => 'grade', 'gol' => 'grade',
            'location type' => 'location_type', 'tipe lokasi' => 'location_type', 'business unit' => 'business_unit', 'unit bisnis' => 'business_unit'];
        $s = Rules::first($p);
        $end = Rules::last($p);
        $list = fn (mixed $v) => is_array($v) ? $v : (json_decode((string) $v, true) ?: []);
        $out = [];
        foreach ($this->masters['/kriteria_gaji'] as $code => $h) {
            if (($h['start_date'] ?? '') === '' || $h['start_date'] > $end || (($h['end_date'] ?? '') !== '' && $h['end_date'] < $s)) {
                continue;
            }
            // paid by Salary by Schedule (old HRIS is_schedule): the criteria only say who may get it, the payroll takes the schedule
            if ((($h['jadwal'] ?? '') === 'Yes') !== $scheduled) {
                continue;
            }
            // "POH ≠ Location" is a condition, not a value of the amounts: only an employee whose point of hire is not the work location gets it
            $parts = preg_split('/[+,]/', (string) ($h['kriteria'] ?? ''));
            $away = false;
            foreach ($parts as $i => $x) {
                if (preg_match('/^\s*poh\s*(≠|!=|<>)/iu', $x)) {
                    $away = true;
                    unset($parts[$i]);
                }
            }
            $by = array_map(fn ($x) => $names[mb_strtolower(trim($x))] ?? null, array_values($parts));
            // a criterion the payroll does not know (e.g. location type, point of hire) never matches: no amount rather than a wrong one
            if (in_array(null, $by, true)) {
                continue;
            }
            // Location by (the user, 05-12-2026): the location of a criteria is the work location, or the payroll location when set so
            if (($h['lokasi_dasar'] ?? '') === 'Payroll Location') {
                $by = array_map(fn ($k) => match ($k) { 'location' => 'payroll_location', 'location_group' => 'payroll_location_group', default => $k }, $by);
            }
            $amounts = [];
            foreach ($list($h['amounts'] ?? '') as $a) {
                if (($a['from'] ?? '') === '' || $a['from'] <= $end) {
                    $amounts[implode(';', $a['v'] ?? [])] ??= Q::n($a['upah'] ?? 0);
                }
            }
            $old = array_filter($list($h['hist'] ?? ''), fn ($a) => $a['from'] <= $end && $a['to'] >= $s);
            usort($old, fn ($a, $b) => $b['from'] <=> $a['from']);
            foreach ($old as $a) {
                $amounts[$a['k']] ??= Q::n($a['upah'] ?? 0);
            }
            $out[] = ['code' => (string) $code, 'by' => array_values(array_filter($by)), 'full' => ($h['prorate'] ?? '') === 'No', 'amounts' => $amounts, 'away' => $away, 'sk' => ($h['dari_sk'] ?? '') === 'Yes'];
        }

        return $out;
    }

    /** @return array<int, array{from:string, location:string}> */
    private function places(array $e): array
    {
        $rows = array_map(fn ($r) => ['from' => $r['from'], 'location' => $r['code']], $this->rows['LOCATION'][$e['id']] ?? []);

        return $rows ?: [['from' => $e['join'], 'location' => $e['location']]];
    }

    private function provinceOfCity(string $city): string
    {
        // a location may keep the city by its name (Pekanbaru for PEKANBARU; the user, 12-12-2026: OF02-01 is in Riau)
        $c = $this->master('/kota', $city) ?: $this->master('/kota', strtoupper(trim($city)));
        if (! $c && $city !== '') {
            foreach ($this->masters['/kota'] as $x) {
                if (strcasecmp(trim((string) ($x['nama'] ?? '')), trim($city)) === 0) {
                    $c = $x;
                    break;
                }
            }
        }

        return (string) ($c['kode_provinsi'] ?? '');
    }

    /** A province as point of hire compares provinces; a city compares cities. */
    /** the values of a criteria that the employee row does not carry: location type, business unit, point of hire away from the work location */
    public function placeOf(array $e): array
    {
        $loc = $this->master('/lokasi', (string) ($e['location'] ?? '')) ?? [];
        $group = (string) ($this->master('/perusahaan', (string) ($e['company'] ?? ''))['kode_grup_bisnis'] ?? '');

        return ['location_type' => (string) ($loc['kode_tipe_lokasi'] ?? ''), 'business_unit' => (string) ($this->master('/group_bisnis', $group)['kode_unit_bisnis'] ?? ''),
            'away' => ($e['poh'] ?? '') !== '' && $this->away((string) $e['poh'], (string) ($e['location'] ?? ''))];
    }

    private function away(string $poh, string $location): bool
    {
        $city = (string) ($this->master('/lokasi', $location)['kode_kota'] ?? '');
        if ($city === '') {
            return false;
        }
        if (! isset($this->masters['/provinsi'][$poh])) {
            return $city !== $poh;
        }
        $province = $this->provinceOfCity($city);

        return $province !== '' && $province !== $poh;
    }

    private function leaveRate(string $poh, string $location, string $date, string $group = ''): BigRational
    {
        $l = $this->master('/lokasi', $location);
        // the islands of a business group may differ (the user, 12-12-2026: for First Resources Bali is Jawa): Business Group ›
        // BPC provinces on another island, e.g. BALI=JAWA
        $own = [];
        foreach (preg_split('/[,;\s]+/', (string) ($this->masters['/group_bisnis'][$group]['bpc_island_map'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $pair) {
            if (str_contains($pair, '=')) {
                [$p, $i] = array_map(fn ($x) => strtoupper(trim($x)), explode('=', $pair, 2));
                $own[$p] = $i;
            }
        }
        $area = function (string $city) use ($own): ?string {
            $key = $this->rules->policy['bpc_basis'] === 'City' || isset($this->masters['/provinsi'][$city]) ? $city : $this->provinceOfCity($city);
            if ($city !== '' && isset($own[strtoupper($key)])) {
                return $own[strtoupper($key)];
            }
            foreach ($city === '' ? [] : $this->areas as $a) {
                if (in_array($key, $a['members'] ?? [], true)) {
                    return $a['kode'];
                }
            }

            return null;
        };
        $home = $area($poh);
        $work = $area((string) ($l['kode_kota'] ?? ''));
        // the amounts of the business group of the employee first (the user, 12-12-2026: per Business Group), then the rows of
        // no group; a row of another group is never used
        $best = null;
        foreach ($group === '' ? [''] : [$group, ''] as $g) {
            foreach ($home !== null && $work !== null ? $this->areaRates : [] as $r) {
                if ((string) ($r['grp'] ?? '') === $g && $r['from'] === $home && $r['to'] === $work && ($r['eff'] ?? '') <= $date && ($best === null || ($r['eff'] ?? '') > ($best['eff'] ?? ''))) {
                    $best = $r;
                }
            }
            if ($best !== null) {
                break;
            }
        }
        if ($best !== null) {
            return Q::n($best['amt'] ?? 0);
        }
        $rows = array_filter($this->masters['/bpc_rate'], fn ($r) => ($r['kode_lokasi_grup'] ?? '') === ($l['kode_lokasi_grup'] ?? '') && ($r['tanggal_efektif'] ?? '') <= $date
            && in_array($r['poh'] ?? '', ['', null, $poh], true));
        usort($rows, fn ($a, $b) => [($b['poh'] ?? '') !== '', $b['tanggal_efektif'] ?? ''] <=> [($a['poh'] ?? '') !== '', $a['tanggal_efektif'] ?? '']);

        return Q::n($rows[0]['nominal'] ?? 0);
    }

    private function db()
    {
        return DB::connection('hris');
    }
}

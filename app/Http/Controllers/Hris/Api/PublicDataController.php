<?php

namespace App\Http\Controllers\Hris\Api;

use App\Http\Controllers\Controller;
use App\Services\Hris\Api\ApiClients;
use App\Services\Hris\Api\ApiEmployees;
use App\Services\Hris\Bridge\EssFaceCard;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\Transactions\Membership;
use App\Http\Controllers\Hris\HrisStop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * API v1 data that the public applications need and v1 did not have yet (Evan team, 12-12-2026; CLAUDE.md section 8). General
 * HRIS data, not one screen: the logic of the application stays in its own API.
 */
class PublicDataController extends Controller
{
    public function __construct(private ApiEmployees $employees, private SensitiveData $sensitive)
    {
    }

    /**
     * POST employees/by-id-card {type, number}: the employees whose active card of this type has this number (matched on the hash,
     * the number is never sent back). POST, so the number is not in a URL or a log. A business trip guest that is an employee, a
     * candidate who is already an employee.
     */
    public function byIdCard(Request $r): JsonResponse
    {
        $type = trim((string) $r->input('type', ''));
        $number = preg_replace('/\s+/', '', (string) $r->input('number', ''));
        $fields = [];
        if ($type === '' || mb_strlen($type) > 40) {
            $fields['type'] = 'required';
        }
        if ($number === '' || mb_strlen($number) > 60) {
            $fields['number'] = 'required';
        }
        if ($fields) {
            return ApiClients::error(400, 'bad_request', 'type and number are required', $fields);
        }
        $hash = $this->sensitive->hash('employee:id_card', $number);
        $rows = DB::connection('hris')->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.section', 'id_card')->where('d.is_active', true)->where('d.number_hash', $hash)
            ->whereRaw('LOWER(d.type_code) = ?', [mb_strtolower($type)])
            ->orderBy('e.employee_no')->get(['e.employee_no', 'e.full_name', 'e.employment_status', 'e.resign_date'])
            ->unique('employee_no')->values();

        return response()->json(['data' => $rows->map(fn ($e) => ['employee_no' => (string) $e->employee_no, 'full_name' => (string) $e->full_name,
            'active' => $e->employment_status === 'Active', 'termination_date' => ApiEmployees::date($e->resign_date)])->all()]);
    }

    /**
     * GET payroll/periods?employee_no=&company_code=&type=&from=YYYY-MM&to=YYYY-MM: the payroll runs that are Posted, Transferred or Paid
     * (no amounts). With employee_no / company_code: only the runs with a posted result of that employee / company. For example
     * ESS locks an attendance correction of a period that payroll has posted.
     */
    public function payrollPeriods(Request $r): JsonResponse
    {
        $fields = [];
        foreach (['from', 'to'] as $k) {
            $v = (string) $r->query($k, '');
            if ($v !== '' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v)) {
                $fields[$k] = 'YYYY-MM';
            }
        }
        if ($fields) {
            return ApiClients::error(400, 'bad_request', 'from and to are months (YYYY-MM)', $fields);
        }
        $db = DB::connection('hris');
        $q = $db->table('payroll_runs as r')->whereIn('r.status', ['Posted', 'Transferred', 'Paid']);
        $no = trim((string) $r->query('employee_no', ''));
        $company = trim((string) $r->query('company_code', ''));
        if ($no !== '' || $company !== '') {
            $employee = null;
            if ($no !== '') {
                $employee = $db->table('employees')->whereRaw('UPPER(employee_no) = ?', [strtoupper($no)])->value('id');
                if (! $employee) {
                    return ApiClients::error(404, 'employee_not_found', 'Employee not found');
                }
            }
            $q->whereExists(fn ($x) => $x->selectRaw('1')->from('payroll_results as p')->whereColumn('p.run_id', 'r.id')->where('p.status', 'Posted')
                ->when($employee, fn ($y) => $y->where('p.employee_id', $employee))
                ->when($company !== '', fn ($y) => $y->where('p.company_code', $company)));
        }
        $q->when($r->query('type'), fn ($x, $t) => $x->where('r.type', (string) $t))
            ->when($r->query('from'), fn ($x, $f) => $x->where('r.period', '>=', (string) $f))
            ->when($r->query('to'), fn ($x, $t) => $x->where('r.period', '<=', (string) $t));
        $rows = $q->orderByDesc('r.period')->orderBy('r.type')->orderBy('r.id')->limit(500)
            ->get(['r.code', 'r.type', 'r.period', 'r.status', 'r.cutoff_date', 'r.transfer_date', 'r.payment_date']);

        return response()->json(['data' => $rows->map(fn ($x) => ['code' => (string) $x->code, 'type' => (string) $x->type, 'period' => (string) $x->period,
            'status' => (string) $x->status, 'cutoff_date' => ApiEmployees::date($x->cutoff_date), 'transfer_date' => ApiEmployees::date($x->transfer_date),
            'payment_date' => ApiEmployees::date($x->payment_date)])->all()]);
    }

    /**
     * GET payroll/cutoff?month=YYYY-MM: the payroll cut-off of a month from the Payroll Policy (cut-off day; default 16). Whoever
     * joins on or after the cut-off day is paid from the next month (Rules::deferred), so cutoff_date is the last day of the month
     * still paid in it: the date the old trn_cutoff_period held (the recruitment portal starts PPh and BPJS from it).
     */
    public function payrollCutoff(Request $r, PolicyService $policies): JsonResponse
    {
        $month = (string) $r->query('month', '');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return ApiClients::error(400, 'bad_request', 'month must be YYYY-MM', ['month' => 'invalid']);
        }
        // a Salary month generated with its own cut-off date (PayrollService::salaryCutoff, 12-12-2026) uses that date
        $own = DB::connection('hris')->table('payroll_runs')->where('type', 'Salary')->where('period', $month)->whereNotNull('cutoff_date')->value('cutoff_date');
        if ($own) {
            $paid = (int) substr((string) $own, 8, 2);

            return response()->json(['data' => ['month' => $month, 'cutoff_day' => $paid + 1, 'cutoff_date' => $month.'-'.str_pad((string) $paid, 2, '0', STR_PAD_LEFT)]]);
        }
        $policy = array_merge(config('hris.policy_default.pay'), array_filter($policies->get('pay'), fn ($v) => $v !== null && $v !== ''));
        $day = min(31, max(1, (int) $policy['cutoff'] ?: 16));
        $last = (int) date('t', strtotime($month.'-01'));
        $paid = min($last, $day - 1);

        return response()->json(['data' => ['month' => $month, 'cutoff_day' => $day,
            'cutoff_date' => $paid < 1 ? null : $month.'-'.str_pad((string) $paid, 2, '0', STR_PAD_LEFT)]]);
    }

    /**
     * POST payroll/criteria-amounts {date, salary_items[], job{company_code, location_code, payroll_location_code, department_code,
     * job_title_code, job_level_code, employee_type_code, point_of_hire}}: the monthly amounts that Salary by Criteria gives a job
     * that is not an employee yet (a candidate, a new hire before Post), with the rule of the payroll (Engine::criteriaOfJob, the
     * same as New Employee shows). no_criteria = items without Salary by Criteria in force on the date; not_for_new_hire = items
     * paid from the salary decision (Paid from Salary Decision = Yes), which a new hire does not have yet.
     */
    public function criteriaAmounts(Request $r, PayrollData $data): JsonResponse
    {
        $date = (string) $r->input('date', '');
        $items = $r->input('salary_items', []);
        $job = $r->input('job', []);
        $fields = [];
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $fields['date'] = 'invalid';
        }
        if (! is_array($items) || count($items) > 300 || array_filter($items, fn ($x) => ! is_string($x) || $x === '' || mb_strlen($x) > 30)) {
            $fields['salary_items'] = 'invalid';
        }
        if (! is_array($job) || array_filter($job, fn ($x) => $x !== null && (! is_scalar($x) || mb_strlen((string) $x) > 60))) {
            $fields['job'] = 'invalid';
        }
        if ($fields) {
            return ApiClients::error(400, 'bad_request', 'date, salary_items or job is not valid', $fields);
        }
        $items = array_values(array_unique($items));
        $data->load([], substr($date, 0, 4));
        $s = fn (string $k) => (string) ($job[$k] ?? '');
        $e = ['company' => $s('company_code'), 'location' => $s('location_code'), 'payroll_location' => $s('payroll_location_code'),
            'department' => $s('department_code'), 'title' => $s('job_title_code'), 'level' => $s('job_level_code'), 'type' => $s('employee_type_code'),
            'poh' => $s('point_of_hire')];
        $amounts = (new Engine($data))->criteriaOfJob($e, $items, substr($date, 0, 7));
        $matched = $this->matchedValues($data, $e, substr($date, 0, 7));
        $out = $none = $sk = [];
        foreach ($items as $code) {
            $h = $data->master('/kriteria_gaji', $code);
            $on = $h && ($h['start_date'] ?? '') !== '' && $h['start_date'] <= $date && (($h['end_date'] ?? '') === '' || $h['end_date'] >= $date);
            if (! $on) {
                $none[] = $code;
            } elseif (($h['dari_sk'] ?? '') === 'Yes') {
                $sk[] = $code;
            } elseif (isset($amounts[$code])) {
                $out[] = ['code' => $code, 'amount' => Q::text($amounts[$code]), 'prorate' => ($h['prorate'] ?? '') !== 'No', 'matched' => $matched[$code] ?? []];
            }
        }

        return response()->json(['data' => ['date' => $date, 'items' => $out, 'no_criteria' => $none, 'not_for_new_hire' => $sk]]);
    }

    /**
     * The values of the job each Salary by Criteria row used (the row with the most own values, as Engine::criteriaAmount picks it):
     * code => [{criterion, value}], the wildcard parts ((NULL)) left out. criterion = level, location, payroll_location, type,
     * department, company, title, grade, location_group, payroll_location_group, location_type, business_unit.
     */
    private function matchedValues(PayrollData $data, array $e, string $p): array
    {
        $e['grade'] = mb_strtoupper(mb_substr($e['level'], 0, 1));
        $e['location_group'] = (string) ($data->master('/lokasi', $e['location'])['kode_lokasi_grup'] ?? '');
        $e['payroll_location_group'] = (string) ($data->master('/lokasi', $e['payroll_location'])['kode_lokasi_grup'] ?? '');
        $e += $data->placeOf($e);
        $out = [];
        foreach ($data->criteria($p) as $h) {
            $vals = array_map(fn (string $k) => (string) ($e[$k] ?? ''), $h['by']);
            $n = count($vals);
            $best = null;
            $bestOwn = -1;
            for ($mask = 0; $mask < (1 << $n); $mask++) {
                $v = $vals;
                $own = $n;
                for ($i = 0; $i < $n; $i++) {
                    if ($mask & (1 << $i)) {
                        $v[$i] = '(NULL)';
                        $own--;
                    }
                }
                if (isset($h['amounts'][implode(';', $v)]) && $own > $bestOwn) {
                    [$best, $bestOwn] = [$v, $own];
                }
            }
            if ($best !== null && ! isset($out[$h['code']])) {
                $out[$h['code']] = array_values(array_filter(array_map(fn ($k, $v) => ['criterion' => $k, 'value' => $v], $h['by'], $best), fn ($x) => $x['value'] !== '(NULL)'));
            }
        }

        return $out;
    }

    /**
     * POST payroll/memberships {company_code, location_code, payroll_location_code, job_level_code, employee_type_code}: the KPP, BU BPJS TK, BU BPJS
     * Kesehatan and PPh 21 template HRIS gives an employee of that job (Evan team, 12-12-2026; the C&B proposal of the portal uses
     * the HRIS rules instead of its own mapping). The same rules as New Employee and PCN (Membership: KPP Master › Members,
     * BU BPJS TK › Members, BU BPJS Kesehatan › Members, PPh 21 Template › Members). Per kind {code, name} or null with the
     * reason in errors (no setting yet, nothing matches, a company in more than one PPh template). bpjs_health "not_registered": a
     * "Not registered" combination matches (e.g. every Magang), so the employee gets no BPJS Kesehatan (15-12-2026).
     */
    public function memberships(Request $r): JsonResponse
    {
        $job = [];
        $fields = [];
        foreach (['company_code' => true, 'location_code' => false, 'payroll_location_code' => false, 'job_level_code' => false, 'employee_type_code' => false] as $k => $needed) {
            $v = $r->input($k);
            if ($v !== null && (! is_scalar($v) || mb_strlen((string) $v) > 60)) {
                $fields[$k] = 'invalid';
            } elseif ($needed && (string) $v === '') {
                $fields[$k] = 'required';
            }
            $job[$k] = trim((string) $v);
        }
        if ($fields) {
            return ApiClients::error(400, 'bad_request', 'company_code is required; the codes are text', $fields);
        }
        $e = ['company' => $job['company_code'], 'location' => $job['location_code'], 'payroll_location' => $job['payroll_location_code'], 'level' => $job['job_level_code'], 'type' => $job['employee_type_code']];
        $masters = ['KPP' => '/kpp', 'BPJS_EMPLOYMENT' => '/npp_bpjs_tk', 'BPJS_HEALTH' => '/npp_bpjs_kes'];
        $keys = ['KPP' => 'tax_office', 'BPJS_EMPLOYMENT' => 'bpjs_employment', 'BPJS_HEALTH' => 'bpjs_health'];
        $out = $errors = [];
        foreach ($masters as $kind => $collection) {
            try {
                $code = Membership::resolve($e, [$kind])[$kind] ?? null;
                if ($code === null) {
                    $errors[$keys[$kind]] = $kind === 'BPJS_HEALTH' && Membership::notRegistered($e) !== null ? 'not_registered' : 'not_set';
                }
            } catch (HrisStop $x) {
                [$code, $errors[$keys[$kind]]] = [null, $x->getMessage()];
            }
            $out[$keys[$kind]] = $code === null ? null : ['code' => $code, 'name' => $this->masterName($collection, $code)];
        }
        try {
            $tpl = Membership::pphTemplate($e['company']);
            $out['tax_template'] = ['code' => $tpl, 'name' => $this->masterName('/pph_template', $tpl)];
        } catch (HrisStop $x) {
            [$out['tax_template'], $errors['tax_template']] = [null, $x->getMessage()];
        }

        return response()->json(['data' => $out + ['errors' => (object) $errors]]);
    }

    // ---- the Face Card of mobile ESS is built by api-ess (the user, 12-12-2026: "pindah ke api-ess"); HRIS gives the data ----

    /**
     * GET employees/{no}/visible?menu=/rpt_facecard: whom the employee may see in HRIS for this menu. When an active HRIS user of
     * the employee opens the menu (User Group), everyone of that user's data scope ("by": "data_scope"); otherwise the employee
     * and everyone below them (HRIS manager, "by": "team"). Only employees who are active and whose access has not ended, plus
     * the employee themself; ordered by name. The same rule as the Facecard of HRIS (EssFaceCard).
     */
    public function visible(Request $r, string $no): JsonResponse
    {
        $menu = (string) $r->query('menu', '');
        if ($menu !== EssFaceCard::MENU) {
            return ApiClients::error(400, 'bad_request', 'menu must be '.EssFaceCard::MENU, ['menu' => 'invalid']);
        }
        $e = $this->employees->find($no);
        if (! $e) {
            return ApiClients::error(404, 'employee_not_found', 'Employee not found');
        }
        $card = new EssFaceCard($e);

        return response()->json(['data' => ['by' => $card->full() ? 'data_scope' : 'team',
            'employee_no' => array_values(array_map(fn ($p) => (string) $p->employee_no, $card->people()))]]);
    }

    /** POST employees/job-history {employee_no[]}: the job history rows of the import (oldest record first) */
    public function jobHistory(Request $r, ModuleStore $store): JsonResponse
    {
        return $this->perEmployee($r, function (array $ids, array $nos) use ($store) {
            $out = [];
            foreach ($store->query('profile:jobh')->whereIn('employee_id', array_keys($ids))->orderBy('id')->get() as $row) {
                $f = $store->fields($row);
                $out[] = ['id' => (int) $row->id, 'employee_no' => $ids[(int) $row->employee_id], 'effective_date' => $f['efektif'] ?? null,
                    'job_title' => $f['jab'] ?? null, 'job_level_code' => $f['lvl'] ?? null, 'employee_type_code' => $f['tipe'] ?? null];
            }

            return $out;
        });
    }

    /** POST employees/appraisals {employee_no[]}: the performance appraisal ratings, every year */
    public function appraisals(Request $r, ModuleStore $store): JsonResponse
    {
        return $this->perEmployee($r, function (array $ids) use ($store) {
            $out = [];
            foreach ($store->query('/performance_appraisal')->whereIn('employee_id', array_keys($ids))->get() as $row) {
                $f = $store->fields($row);
                $out[] = ['id' => (int) $row->id, 'employee_no' => $ids[(int) $row->employee_id], 'year' => isset($f['year']) ? (string) $f['year'] : null,
                    'rating' => $f['rating'] ?? null];
            }

            return $out;
        });
    }

    /** POST employees/details {employee_no[], type: family|education|work-experience}: the active detail rows, as GET employees/{no}/{type} with id and employee_no */
    public function detailRows(Request $r): JsonResponse
    {
        $type = (string) $r->input('type', '');
        $section = in_array($type, ['family', 'education', 'work-experience'], true) ? ApiEmployees::detailSection($type) : null;
        if (! $section) {
            return ApiClients::error(400, 'bad_request', 'type must be family, education or work-experience', ['type' => 'invalid']);
        }

        // all=1: inactive rows too (like GET employees/{no}/{type}), with "active"
        $all = $r->boolean('all');

        return $this->perEmployee($r, fn (array $ids) => DB::connection('hris')->table('employee_details')->where('section', $section)
            ->when(! $all, fn ($q) => $q->where('is_active', true))->whereIn('employee_id', array_keys($ids))->orderBy('employee_id')->orderBy('sequence')->get()
            ->map(fn ($d) => ['id' => (int) $d->id, 'employee_no' => $ids[(int) $d->employee_id], 'sequence' => (int) $d->sequence, 'name' => $d->name,
                'type_code' => $d->type_code, 'date_from' => ApiEmployees::date($d->date_from), 'date_to' => ApiEmployees::date($d->date_to),
                'attributes' => (object) (json_decode((string) $d->data, true) ?: [])] + ($all ? ['active' => (bool) $d->is_active] : []))->all());
    }

    /** POST employees/ptkp {employee_no[]}: the PTKP (tax status) of today */
    public function ptkp(Request $r): JsonResponse
    {
        return $this->perEmployee($r, function (array $ids) {
            $by = [];
            foreach (DB::connection('hris')->table('employee_assignments')->where('type', 'PTKP')->where('is_active', true)->whereIn('employee_id', array_keys($ids))
                ->where(fn ($w) => $w->whereNull('effective_from')->orWhere('effective_from', '<=', date('Y-m-d')))->orderBy('effective_from')->orderBy('id')->get() as $a) {
                $by[(int) $a->employee_id] = (string) $a->code;
            }

            return array_values(array_map(fn ($id) => ['employee_no' => $ids[$id], 'ptkp_code' => $by[$id]], array_keys($by)));
        });
    }

    /** GET report-settings: the Report Settings of the Facecard (title, years of PA and PDR) */
    public function reportSettings(PolicyService $policies): JsonResponse
    {
        $years = fn (string $k) => ($v = (int) $policies->value('rpt', $k)) > 0 ? $v : null;

        return response()->json(['data' => ['facecard_title' => ($t = (string) $policies->value('rpt', 'fc_title')) !== '' ? $t : null,
            'facecard_pa_years' => $years('fc_pa'), 'facecard_pdr_years' => $years('fc_pdr')]]);
    }

    /** reads employee_no[] (1 to 500) and answers {data: fn(ids: id => employee_no, nos)} */
    private function perEmployee(Request $r, callable $rows): JsonResponse
    {
        $nos = $r->json('employee_no');
        if (! is_array($nos) || $nos === [] || count($nos) > 500 || array_filter($nos, fn ($n) => ! is_string($n) || $n === '' || strlen($n) > 30)) {
            return ApiClients::error(422, 'validation_failed', 'Send employee_no as a list of 1 to 500 numbers', ['employee_no' => 'invalid']);
        }
        $ids = $this->employees->query()->whereIn('employee_no', array_values(array_unique(array_map('strtoupper', $nos))))
            ->pluck('employee_no', 'id')->map(fn ($v) => (string) $v)->all();

        return response()->json(['data' => $ids ? $rows($ids, array_values($ids)) : []]);
    }

    private function masterName(string $collection, string $code): ?string
    {
        $name = DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('name');

        return $name === null || $name === '' ? null : (string) $name;
    }
}

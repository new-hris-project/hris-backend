<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\Payroll\PphDetail;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * PPh 21 by the PPh items of the 1721-A1 (UAT 11-12-2026): the detail of one employee per month (Display PPh-21 › Detail),
 * the rows of the PPh-21 Analysis report builder, the KPP and NPWP of some employees (PPh21 Final) and the PPh Template as
 * PPh items. Read only; only employees in the data scope; the whole NPWP numbers only for a user who may export.
 */
class PphController extends HrisController
{
    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private PphDetail $pph)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** One employee, the months of a year: the PPh items, bruto, PPh 21 (regular and THR/bonus), TER and the final calculation. */
    public function detail(Request $request)
    {
        $v = $request->validate(['employee' => ['required', 'string', 'max:30'], 'year' => ['required', 'regex:/^(19|20)\d{2}$/']]);
        $menus = $this->open($request);
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee'])->first(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code', 'employees.join_date', 'employees.resign_date'])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
        $months = $this->pph->months([(int) $e->id], $v['year'].'-01', $v['year'].'-12')[$e->id] ?? [];
        $last = $months ? array_key_last($months) : $v['year'].'-12';
        $info = $this->pph->info([(int) $e->id], \App\Services\Hris\Payroll\Rules::last($last), $this->access->canUse($this->user($request), $menus, 'Export'))[$e->id] ?? [];
        // the KPPs of the year in month order (UAT A11): more than one = the header KPP is the current one and the screen shows
        // the KPP of each month
        $codes = array_values(array_unique(array_filter(array_map(fn ($m) => (string) $m['kpp'], $months), fn ($k) => $k !== '')));
        $names = $codes ? $this->db()->table('master_records')->where('collection', '/kpp')->where('status', '!=', 'Deleted')->whereIn('record_key', $codes)->get(['record_key', 'data'])
            ->mapWithKeys(fn ($r) => [$r->record_key => (string) (json_decode((string) $r->data, true)['nama'] ?? '')])->all() : [];
        $info['kpps'] = array_map(fn ($k) => ['code' => $k, 'name' => $names[$k] ?? ''], $codes);
        $info['kpp_multi'] = count($codes) > 1;
        foreach ($months as $p => $m) {
            $months[$p]['kpp_name'] = $names[$m['kpp']] ?? '';
        }

        return $this->ok(['employee' => ['no' => $e->employee_no, 'name' => $e->full_name, 'company' => $e->company_code, 'join' => $e->join_date, 'resign' => $e->resign_date],
            'info' => $info, 'months' => array_values($months)]);
    }

    /** PPh-21 Analysis: per employee and month of the period, the PPh items with the KPP, NPWP and PTKP. */
    public function items(Request $request)
    {
        $v = $request->validate(['from' => ['required', 'date_format:Y-m'], 'to' => ['required', 'date_format:Y-m', 'after_or_equal:from']]);
        if (substr($v['from'], 0, 4) !== substr($v['to'], 0, 4)) {
            throw new HrisStop(422, 'PERIOD', 'Choose months of one year.');
        }
        $menus = $this->open($request);
        $emp = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->whereBetween('p.period', [$v['from'], $v['to']])
            ->where('r.status', '<>', 'Replaced')->whereIn('r.employee_id', $this->scope->employees($this->user($request))->select('employees.id'))->distinct()->pluck('r.employee_id')->map(fn ($x) => (int) $x)->all();
        // and the employees with Approved months of the PPh-21 Income Master in the year (the user, 11-12-2026)
        $emp = array_values(array_unique(array_merge($emp, $this->db()->table('module_records')->where('collection', \App\Services\Hris\Payroll\IncomeMaster::COLLECTION)->where('status', 'Approved')
            ->where('record_date', substr($v['from'], 0, 4).'-01-01')->whereIn('employee_id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->pluck('employee_id')->map(fn ($x) => (int) $x)->all())));
        $names = $this->db()->table('employees')->whereIn('id', $emp)->get(['id', 'employee_no', 'full_name'])->keyBy('id');
        $info = $this->pph->info($emp, \App\Services\Hris\Payroll\Rules::last($v['to']), $this->access->canUse($this->user($request), $menus, 'Export'));
        $kpp = $this->db()->table('master_records')->where('collection', '/kpp')->where('status', '!=', 'Deleted')->get(['record_key', 'data'])
            ->mapWithKeys(fn ($r) => [$r->record_key => (string) (json_decode((string) $r->data, true)['nama'] ?? '')])->all();
        $rows = [];
        foreach ($this->pph->months($emp, $v['from'], $v['to']) as $id => $months) {
            $n = $names[$id] ?? null;
            foreach ($months as $m) {
                $rows[] = ['no' => $n?->employee_no, 'name' => $n?->full_name, 'kpp_name' => $kpp[$m['kpp']] ?? ''] + $m + ['npwp' => $info[$id]['npwp'] ?? '', 'company_npwp' => $info[$id]['company_npwp'] ?? ''];
            }
        }

        return $this->ok(['rows' => $rows]);
    }

    /** The KPP, NPWP, PTKP and PPh method of some employees on a date (PPh21 Final). */
    public function info(Request $request)
    {
        $v = $request->validate(['employees' => ['required', 'array', 'max:5000'], 'employees.*' => ['string', 'max:30'], 'date' => ['required', 'date_format:Y-m-d']]);
        $menus = $this->open($request);
        $rows = $this->scope->employees($this->user($request))->whereIn('employees.employee_no', $v['employees'])->get(['employees.id', 'employees.employee_no']);
        $info = $this->pph->info($rows->pluck('id')->map(fn ($x) => (int) $x)->all(), $v['date'], $this->access->canUse($this->user($request), $menus, 'Export'));

        return $this->ok($rows->mapWithKeys(fn ($r) => [$r->employee_no => $info[$r->id] ?? null])->all());
    }

    /** The PPh Template as PPh items with their salary items, Netto and Gross Up (as the old HRIS). */
    public function template(Request $request, string $code)
    {
        $this->allow($request, '/pph_template', $this->schema->menus('/pph_template')['open']);

        $t = $this->pph->template($code) ?: throw new HrisStop(404, 'NOT_FOUND', 'This template is not found.');
        // the record and its version, for a change in PPh Template · PPh Items (masters/{id}/pph-items)
        $row = $this->db()->table('master_records')->where('collection', '/pph_template')->where('record_key', $code)->where('status', '!=', 'Deleted')->first(['id', 'version', 'status']);

        return $this->ok($t + ['id' => (int) ($row->id ?? 0), 'version' => (int) ($row->version ?? 0), 'status' => (string) ($row->status ?? '')]);
    }

    /** Display PPh-21, PPh21 Final or the Monthly Salary may be opened. @return string[] the menus */
    private function open(Request $request): array
    {
        $menus = array_values(array_unique(array_merge($this->schema->menus('/payroll_process')['open'], $this->schema->menus('/pph_correction')['open'])));
        $this->allow($request, '/pph_display_monthly', $menus);

        return $menus;
    }
}

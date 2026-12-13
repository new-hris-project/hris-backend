<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Medical Generate: the yearly limit of each medical type for each active employee with a medical template. The limit
 * comes from the master Medical Plafon (medical type and job level); a proportional limit of someone who joined in that
 * year counts the months from the join month. Port 3100 uses fixed amounts per template here; the server follows the
 * master. Used amounts are the approved and closed medical requests of that year.
 */
class MedicalController extends HrisController
{
    private const MENU = '/generate_medical';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private ModuleStore $modules, private SalaryVault $vault)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function balances(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2200']]);
        $this->may($request);
        $me = $this->user($request);
        $rows = $this->db()->table('medical_balances as b')->join('employees as e', 'e.id', '=', 'b.employee_id')->where('b.year', $v['year'])->where('b.status', 'Active')
            ->whereIn('e.id', $this->scope->employees($me)->select('employees.id'))->orderBy('e.full_name')->orderBy('b.medical_type_code')
            ->get(['b.id', 'b.employee_id', 'b.template_code', 'b.medical_type_code', 'b.limit_encrypted', 'e.employee_no', 'e.full_name']);
        $used = $this->used((int) $v['year']);

        return $this->ok($this->paged($request, $rows, function ($r) use ($used) {
            $limit = Q::n($this->vault->open(SalaryVault::purpose('medical_balances.limit', $r->employee_id), $r->limit_encrypted));
            $u = $used[$r->employee_id][$r->medical_type_code] ?? Q::n(0);

            return ['employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'template' => $r->template_code, 'medical_type' => $r->medical_type_code,
                'limit' => Q::text($limit), 'used' => Q::text($u), 'remaining' => Q::text(Q::sub($limit, $u))];
        }));
    }

    public function runs(Request $request)
    {
        $this->may($request);

        $me = $this->user($request);
        $mine = $this->scope->employees($me)->select('employees.id');

        // only the runs that touch the employees of the data scope (or that this user made)
        return $this->ok($this->db()->table('medical_generations')
            ->where(fn ($w) => $w->where('created_by', $me->id)->orWhereIn('id', $this->db()->table('medical_balances')->whereIn('employee_id', $mine)->select('generation_id')))
            ->orderByDesc('id')->limit(200)->get()->all());
    }

    public function generate(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2200'], 'employee_no' => ['nullable', 'string', 'max:30']]);
        $this->may($request, 'Add');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($v, $me) {
            $year = (int) $v['year'];
            $people = $this->scope->employees($me)->where('employment_status', 'Active')->when($v['employee_no'] ?? null, fn ($q, $x) => $q->where('employees.employee_no', $x))
                ->orderBy('employees.id')->lockForUpdate()->get(['employees.id', 'employees.gender', 'employees.join_date', 'employees.job_level_code']);
            $template = [];
            foreach ($this->modules->all('/ess_medical_template_assignment', 'Active') as $a) {
                if ($a->employee_id !== null) {
                    $template[$a->employee_id] = (string) ($a->fields['template'] ?? '');
                }
            }
            $types = $this->masters('/ess_medical_type');
            $plafon = $this->masters('/ess_medical_plafon');
            $run = $this->db()->table('medical_generations')->insertGetId(['year' => $year, 'reference' => $v['employee_no'] ?? 'All active employees', 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $n = ['created' => 0, 'replaced' => 0, 'no_template' => 0];
            foreach ($people as $e) {
                if (($template[$e->id] ?? '') === '') {
                    $n['no_template']++;

                    continue;
                }
                $n['replaced'] += $this->db()->table('medical_balances')->where('employee_id', $e->id)->where('year', $year)->where('status', 'Active')->exists() ? 1 : 0;
                $this->db()->table('medical_balances')->where('employee_id', $e->id)->where('year', $year)->where('status', 'Active')
                    ->update(['status' => 'Replaced', 'version' => $this->db()->raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
                foreach ($types as $code => $t) {
                    if (! in_array($t['gender'] ?? 'All', ['All', '', $e->gender], true)) {
                        continue;
                    }
                    $limit = $this->limit($plafon, (string) $code, (string) $e->job_level_code, $year, (string) $e->join_date);
                    if ($limit === null) {
                        continue;
                    }
                    $this->db()->table('medical_balances')->insert(['generation_id' => $run, 'employee_id' => $e->id, 'year' => $year, 'template_code' => $template[$e->id], 'medical_type_code' => $code,
                        'limit_encrypted' => $this->vault->seal(SalaryVault::purpose('medical_balances.limit', $e->id), $limit), 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
                }
                $n['created']++;
            }
            $this->db()->table('medical_generations')->where('id', $run)->update(['created_count' => $n['created'], 'replaced_count' => $n['replaced'], 'no_template_count' => $n['no_template']]);
            $this->audit->add(['action' => 'Generate', 'route' => self::MENU, 'record' => 'Medical '.$year, 'after' => $n], $me);

            return $n + ['id' => $run];
        }));
    }

    /** The limits of the run stop counting. The employees get limits again with a new run. */
    public function unpost(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->may($request, 'Unpost');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($id, $v, $me) {
            $run = $this->db()->table('medical_generations')->where('id', (int) $id)->lockForUpdate()->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This run is not found.');
            if ($run->status !== 'Posted') {
                throw new HrisStop(409, 'STATUS', 'This run is already unposted.');
            }
            // only the limits of the employees of the data scope stop counting; a run that still has limits outside the scope stays Posted
            $mine = $this->scope->employees($me)->select('employees.id');
            $active = fn () => $this->db()->table('medical_balances')->where('generation_id', $run->id)->where('status', 'Active');
            if (! $active()->whereIn('employee_id', $mine)->exists()) {
                throw new HrisStop(403, 'SCOPE', 'This run has no limits of the employees in your data scope.');
            }
            $active()->whereIn('employee_id', $mine)
                ->update(['status' => 'Unposted', 'version' => $this->db()->raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
            if (! $active()->exists()) {
                $this->saveVersion('medical_generations', $run->id, $v['version'], ['status' => 'Unposted', 'unposted_at' => HrisTime::now(), 'unposted_by' => $me->id], $me);
            }
            $this->audit->add(['action' => 'Unpost', 'route' => self::MENU, 'record' => 'Medical '.$run->year.' #'.$run->id], $me);

            return $this->db()->table('medical_generations')->where('id', $run->id)->first();
        }));
    }

    /** The newest plafon of the type and the job level that starts before the end of the year. */
    private function limit(array $plafon, string $type, string $level, int $year, string $join): ?string
    {
        $best = null;
        foreach ($plafon as $p) {
            if (($p['kode_medical'] ?? '') === $type && ($p['level'] ?? '') === $level && ($p['start_date'] ?? '') <= "$year-12-31" && ($best === null || $p['start_date'] > $best['start_date'])) {
                $best = $p;
            }
        }
        if ($best === null) {
            return null;
        }
        $amount = Q::n($best['plafon'] ?? 0);
        if (($best['plafon_proporsional'] ?? '') === 'Yes' && substr($join, 0, 4) === (string) $year) {
            $amount = Q::round(Q::div(Q::mul($amount, 13 - (int) substr($join, 5, 2)), 12));
        }

        return Q::text($amount);
    }

    /** approved and closed requests of a year: employee => type => amount */
    private function used(int $year): array
    {
        $out = [];
        foreach ($this->modules->all('/ess_medical_request') as $r) {
            $f = $r->fields;
            if ($r->employee_id === null || ! in_array($r->status, ['Approved', 'Closed'], true) || substr((string) ($f['tgl_dokumen'] ?? ''), 0, 4) !== (string) $year) {
                continue;
            }
            $type = (string) ($f['kode_medical_type'] ?? '');
            $out[$r->employee_id][$type] = Q::add($out[$r->employee_id][$type] ?? Q::n(0), Q::n($f['klaim_total'] ?? 0));
        }

        return $out;
    }

    /** active records of a master: code => data */
    private function masters(string $collection): array
    {
        $out = [];
        foreach ($this->db()->table('master_records')->where('collection', $collection)->where('status', 'Active')->orderBy('id')->get(['record_key', 'data']) as $r) {
            $out[$r->record_key] = $this->vault->openJson(json_decode((string) $r->data, true) ?: [], SalaryVault::purpose('master_records.data', $collection.'|'.$r->record_key));
        }

        return $out;
    }

    /**
     * Medical Recap, as in the vendor HRIS (the user, 04-12-2026): the medical requests of a period per employee and medical
     * type: how many, what was claimed, approved (Approved and Closed), still open and rejected, with the limit of the year and
     * what is left of it. A Revise is a change of the claim while it is open.
     */
    public function recap(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2200'], 'from' => ['nullable', 'integer', 'between:1,12'], 'to' => ['nullable', 'integer', 'between:1,12']]);
        $this->may($request, null, '/ess_medical_recap');
        $from = sprintf('%04d-%02d', $v['year'], $v['from'] ?? 1);
        $to = sprintf('%04d-%02d', $v['year'], $v['to'] ?? 12);
        $people = $this->scope->employees($this->user($request))->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code'])->keyBy('id');
        $limits = [];
        foreach ($this->db()->table('medical_balances')->where('year', $v['year'])->where('status', 'Active')->whereIn('employee_id', $people->keys())->get() as $b) {
            $limits[$b->employee_id][$b->medical_type_code] = Q::n($this->vault->open(SalaryVault::purpose('medical_balances.limit', $b->employee_id), $b->limit_encrypted));
        }
        $used = $this->used((int) $v['year']);
        $types = $this->masters('/ess_medical_type');
        $names = $this->db()->table('master_records')->where('collection', '/ess_medical_type')->pluck('name', 'record_key');
        $zero = Q::n(0);
        $out = [];
        foreach ($this->modules->all('/ess_medical_request') as $r) {
            $f = $r->fields;
            $month = substr((string) ($f['tgl_dokumen'] ?? ''), 0, 7);
            if ($r->employee_id === null || ! isset($people[$r->employee_id]) || $month < $from || $month > $to || $r->status === 'Canceled') {
                continue;
            }
            $type = (string) ($f['kode_medical_type'] ?? '');
            $k = $r->employee_id.'|'.$type;
            $o = $out[$k] ??= ['employee_id' => $r->employee_id, 'type' => $type, 'claims' => 0, 'claimed' => $zero, 'approved' => $zero, 'open' => $zero, 'rejected' => $zero];
            $amount = Q::n($f['klaim_total'] ?? 0);
            $o['claims']++;
            $o['claimed'] = Q::add($o['claimed'], $amount);
            $bucket = match ($r->status) { 'Approved', 'Closed' => 'approved', 'Rejected' => 'rejected', default => 'open' };
            $o[$bucket] = Q::add($o[$bucket], $amount);
            $out[$k] = $o;
        }
        $rows = [];
        foreach ($out as $o) {
            $e = $people[$o['employee_id']];
            $limit = $limits[$o['employee_id']][$o['type']] ?? null;
            $year = $used[$o['employee_id']][$o['type']] ?? $zero;
            $rows[] = ['employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'company_code' => $e->company_code, 'medical_type' => $o['type'],
                'medical_type_name' => (string) ($names[$o['type']] ?? $o['type']), 'claims' => $o['claims'],
                'claimed' => Q::text($o['claimed']), 'approved' => Q::text($o['approved']), 'open' => Q::text($o['open']), 'rejected' => Q::text($o['rejected']),
                'limit' => $limit === null ? null : Q::text($limit), 'used_year' => Q::text($year), 'remaining' => $limit === null ? null : Q::text(Q::sub($limit, $year))];
        }
        usort($rows, fn ($a, $b) => [$a['full_name'], $a['medical_type']] <=> [$b['full_name'], $b['medical_type']]);

        return $this->ok($rows);
    }

    private function may(Request $request, ?string $button = null, string $menu = self::MENU): void
    {
        $m = $this->schema->menus($menu);
        $this->allow($request, $menu, $m[$button === null ? 'open' : 'edit'], $button);
    }
}

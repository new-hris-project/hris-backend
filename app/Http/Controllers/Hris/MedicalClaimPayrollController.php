<?php

namespace App\Http\Controllers\Hris;

use App\Models\MedicalTypeModel;
use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\Bridge\EssMedicalPull;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ESS Medical Claims (Medical module, the user, 05-12-2026): the medical claims of ESS that the payroll pays back.
 * Per payroll month, within the data scope of the user. Status: Open (not posted, the payroll does not pay it), Active (posted, to
 * pay), Paid (on a posted payslip), Canceled, Error. HR posts and unposts them here.
 */
class MedicalClaimPayrollController extends HrisController
{
    private const MENU = '/ess_medical_claims';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private ModuleStore $modules)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['open']);
        $people = $this->scope->employees($this->user($request))->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code'])->keyBy('id');
        $types = $this->typeNames();
        $rows = [];
        foreach ($this->modules->all(EssMedicalPull::COLLECTION) as $r) {
            $f = $r->fields;
            // a claim of an employee who is not in HRIS (Error) has no employee: only a user who sees every employee sees it
            $e = $r->employee_id === null ? null : ($people[$r->employee_id] ?? false);
            if ($e === false || ($e === null && ! $this->seesAll($people->count())) || (($v['period'] ?? null) && ($f['periode'] ?? '') !== $v['period'])) {
                continue;
            }
            $rows[] = ['id' => $r->id, 'claim_no' => $r->record_key, 'employee_no' => $e->employee_no ?? (string) ($f['nik'] ?? ''), 'full_name' => $e->full_name ?? '',
                'company_code' => $e->company_code ?? '', 'medical_type' => (string) ($f['medical_type'] ?? ''),
                'medical_type_name' => $types[$f['medical_type'] ?? ''] ?? null, 'document_date' => $f['document_date'] ?? null,
                'approved_at' => $f['approved_at'] ?? null, 'amount' => isset($f['amount']) ? (string) $f['amount'] : null, 'period' => $f['periode'] ?? null,
                'status' => $r->status === 'Active' && isset($f['paid_in']) ? 'Paid' : $r->status, 'message' => $f['message'] ?? null];
        }
        usort($rows, fn ($a, $b) => [$a['period'] ?? '', $a['full_name'], $a['claim_no']] <=> [$b['period'] ?? '', $b['full_name'], $b['claim_no']]);

        return $this->ok($rows);
    }

    public function post(Request $request): JsonResponse
    {
        return $this->change($request, 'Post');
    }

    public function unpost(Request $request): JsonResponse
    {
        return $this->change($request, 'Unpost');
    }

    private function change(Request $request, string $act): JsonResponse
    {
        $v = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:1000'], 'ids.*' => ['integer', 'min:1']]);
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['edit'], $act);
        $me = $this->user($request);
        // only the claims of the employees of the data scope
        $mine = $this->scope->employees($me)->pluck('employees.id')->all();
        $ids = $this->db()->table('module_records')->where('collection', EssMedicalPull::COLLECTION)->whereIn('id', $v['ids'])->whereIn('employee_id', $mine)->pluck('id')->all();
        $pull = app(EssMedicalPull::class);
        $n = $this->atomic(function () use ($pull, $act, $ids, $me) {
            $n = $act === 'Post' ? $pull->post($ids, (int) $me->id) : $pull->unpost($ids, (int) $me->id);
            $this->audit->add(['action' => $act, 'route' => self::MENU, 'record' => 'ESS medical claims', 'after' => ['claims' => $n]], $me);

            return $n;
        });

        return $this->ok(['done' => $n, 'skipped' => count($v['ids']) - $n]);
    }

    /** the names of the medical types of ESS by code; without ESS the screen shows the code */
    private function typeNames(): array
    {
        try {
            return MedicalTypeModel::query()->pluck('medical_type', 'kode')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** a user whose scope has every employee */
    private function seesAll(int $seen): bool
    {
        return $seen === (int) $this->db()->table('employees')->where('employee_no', 'not like', EmployeeScope::UNPOSTED.'%')->count();
    }
}

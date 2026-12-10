<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\Transactions\LoanSparepart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The employees that the form Loan Sparepart may choose (the user, 10-12-2026): only employees within the data scope with a
 * posted loan whose loan type has an active spare part.
 */
class LoanSparepartController extends HrisController
{
    private const MENU = '/loan_sparepart';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function employees(Request $request): JsonResponse
    {
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['open']);
        $types = DB::connection('hris')->table('master_records')->where('collection', '/tipe_pinjaman')->get(['record_key', 'data'])
            ->filter(fn ($t) => LoanSparepart::setting(json_decode((string) $t->data, true) ?: []) !== null)->pluck('record_key')->map(fn ($k) => (string) $k)->all();
        if ($types === []) {
            return $this->ok([]);
        }
        $ids = $this->scope->employees($this->user($request))->select('employees.id');

        return $this->ok(DB::connection('hris')->table('transactions as t')->join('employees as e', 'e.id', '=', 't.employee_id')
            ->where('t.type', '/employee_loan')->where('t.status', 'Posted')->whereIn('t.employee_id', $ids)
            ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(t.data, '$.loan_type'))"), $types)
            ->distinct()->orderBy('e.employee_no')->pluck('e.employee_no')->all());
    }
}

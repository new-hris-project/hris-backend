<?php

namespace App\Http\Controllers\Hris\Api;

use App\Http\Controllers\Controller;
use App\Services\Hris\Api\ApiClients;
use App\Services\Hris\Api\ApiEmployees;
use App\Services\Hris\Api\ApiMasters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** API v1 for the other applications (docs/KONTRAK-API-FULL-API.md parts 2 and 3). Reads only. */
class V1Controller extends Controller
{
    public function __construct(private ApiEmployees $employees, private ApiMasters $masters)
    {
    }

    /** @return array{0: int, 1: int}|JsonResponse */
    private function paging(Request $r): array|JsonResponse
    {
        $page = $r->query('page', '1');
        $per = $r->query('per_page', '100');
        if (! ctype_digit((string) $page) || ! ctype_digit((string) $per) || (int) $page < 1 || (int) $per < 1 || (int) $per > 500) {
            return ApiClients::error(400, 'bad_request', 'page must be 1 or more and per_page 1 to 500', ['page' => 'invalid', 'per_page' => 'invalid']);
        }

        return [(int) $page, (int) $per];
    }

    private function since(Request $r): string|false|null
    {
        $v = $r->query('updated_since');
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $v)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return false;
        }
    }

    private function personal(Request $r): bool
    {
        return ApiClients::can($r, 'fields.personal');
    }

    private function list($query, int $page, int $per, callable $present): JsonResponse
    {
        $total = (clone $query)->count();
        $rows = $query->forPage($page, $per)->get();

        return response()->json(['data' => $present($rows), 'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total]]);
    }

    private function notFound(): JsonResponse
    {
        return ApiClients::error(404, 'employee_not_found', 'Employee not found');
    }

    public function employee(Request $r, string $no): JsonResponse
    {
        $e = $this->employees->find($no);

        return $e ? response()->json(['data' => $this->employees->present(collect([$e]), $this->personal($r))[0]]) : $this->notFound();
    }

    public function batch(Request $r): JsonResponse
    {
        $nos = $r->json('employee_no');
        if (! is_array($nos) || $nos === [] || count($nos) > 500 || array_filter($nos, fn ($n) => ! is_string($n) || $n === '' || strlen($n) > 30)) {
            return ApiClients::error(422, 'validation_failed', 'Send employee_no as a list of 1 to 500 numbers', ['employee_no' => 'invalid']);
        }
        $wanted = array_values(array_unique(array_map('strtoupper', $nos)));
        $rows = $this->employees->query()->whereIn('employee_no', $wanted)->orderBy('employee_no')->get();
        $found = $rows->map(fn ($e) => strtoupper((string) $e->employee_no))->all();

        return response()->json(['data' => $this->employees->present($rows, $this->personal($r)),
            'meta' => ['not_found' => array_values(array_diff($wanted, $found))]]);
    }

    public function search(Request $r): JsonResponse
    {
        $p = $this->paging($r);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        $since = $this->since($r);
        $status = (string) $r->query('status', 'active');
        if ($since === false || ! in_array($status, ['active', 'inactive', 'all'], true)) {
            return ApiClients::error(400, 'bad_request', 'updated_since or status is not valid');
        }
        $q = $this->employees->query()->orderBy('employee_no');
        if ($status !== 'all') {
            $q->where('employment_status', $status === 'active' ? 'Active' : 'Inactive');
        }
        if ($since !== null) {
            $q->where('updated_at', '>=', $since);
        }
        foreach (ApiEmployees::FILTERS as $param => $col) {
            $v = $r->query($param);
            if (is_string($v) && $v !== '') {
                $q->whereRaw("UPPER($col) = ?", [strtoupper($v)]);
            }
        }
        // superior_1 / superior_2 = employee_no of the manager / of the manager's manager (same rule as superior_1/2 in the rows);
        // a comma list = any of them (one call per level of a team)
        foreach (['superior_1' => 1, 'superior_2' => 2] as $param => $level) {
            $bosses = array_values(array_filter(array_map(fn ($n) => strtoupper(trim($n)), explode(',', (string) $r->query($param, '')))));
            if ($bosses === []) {
                continue;
            }
            if (count($bosses) > 500) {
                return ApiClients::error(400, 'bad_request', $param.' takes at most 500 numbers');
            }
            $emp = \Illuminate\Support\Facades\DB::connection('hris')->table('employees');
            $ids = (clone $emp)->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(employee_no)'), $bosses)->pluck('id')->map(fn ($v) => (int) $v)->all();
            // same rule as ApiEmployees::superiorsOf: superior_1 = the manager unless it is the employee; superior_2 = the
            // manager's manager unless it is the employee or the same as superior_1
            $t = 'employees';
            $q->whereColumn("$t.manager_employee_id", '!=', "$t.id");
            if ($level === 1) {
                $q->whereIn("$t.manager_employee_id", $ids ?: [0]);
            } else {
                $q->whereExists(fn ($x) => $x->from('employees as m')->whereColumn('m.id', "$t.manager_employee_id")
                    ->whereIn('m.manager_employee_id', $ids ?: [0])->whereColumn('m.manager_employee_id', '!=', "$t.id")
                    ->whereColumn('m.manager_employee_id', '!=', 'm.id'));
            }
        }
        $text = trim((string) $r->query('q', ''));
        if ($text !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($text)).'%';
            $q->where(fn ($w) => $w->whereRaw('LOWER(full_name) LIKE ?', [$like])->orWhereRaw('LOWER(employee_no) LIKE ?', [$like]));
        }

        return $this->list($q, $p[0], $p[1], fn ($rows) => $this->employees->present($rows, $this->personal($r)));
    }

    public function status(string $no): JsonResponse
    {
        $e = $this->employees->find($no);

        return $e ? response()->json(['data' => $this->employees->status($e)]) : $this->notFound();
    }

    public function superiors(string $no): JsonResponse
    {
        $e = $this->employees->find($no);
        if (! $e) {
            return $this->notFound();
        }
        $one = $this->employees->present(collect([$e]), false)[0];

        return response()->json(['data' => ['employee_no' => $one['employee_no'], 'superior_1' => $one['superior_1'], 'superior_2' => $one['superior_2']]]);
    }

    public function subordinates(Request $r, string $no): JsonResponse
    {
        $level = (string) $r->query('level', '1');
        if (! in_array($level, ['1', '2'], true)) {
            return ApiClients::error(400, 'bad_request', 'level must be 1 or 2', ['level' => 'invalid']);
        }
        $e = $this->employees->find($no);

        return $e ? response()->json(['data' => $this->employees->subordinates($e, (int) $level)]) : $this->notFound();
    }

    public function details(string $no, string $type): JsonResponse
    {
        $section = ApiEmployees::detailSection($type);
        $e = $section ? $this->employees->find($no) : null;
        if (! $section) {
            return ApiClients::error(404, 'not_found', 'Not found');
        }

        return $e ? response()->json(['data' => $this->employees->details($e, $section)]) : $this->notFound();
    }

    private function cached(Request $r, array $body): JsonResponse
    {
        $res = response()->json($body);
        $etag = '"'.sha1((string) $res->getContent()).'"';
        $res->headers->set('ETag', $etag);
        $res->headers->set('Cache-Control', 'private, max-age=300');
        if (in_array($etag, array_map('trim', explode(',', (string) $r->header('If-None-Match'))), true)) {
            $res->setStatusCode(304);
            $res->setContent('');
        }

        return $res;
    }

    public function masterList(Request $r): JsonResponse
    {
        $payroll = in_array('masters.payroll', (array) ($r->attributes->get('api_client')['scopes'] ?? []), true);

        return $this->cached($r, ['data' => $this->masters->catalog(ApiClients::masterNames($r), $payroll)]);
    }

    public function master(Request $r, string $name): JsonResponse
    {
        $c = ApiMasters::collection($name);
        if (! $c) {
            return ApiClients::error(404, 'master_not_found', 'Master not found');
        }
        $p = $this->paging($r);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        $since = $this->since($r);
        if ($since === false) {
            return ApiClients::error(400, 'bad_request', 'updated_since is not valid', ['updated_since' => 'invalid']);
        }
        $q = $this->masters->query($c)->orderBy('record_key');
        if ($r->query('active') === '1') {
            $q->where('status', 'Active');
        }
        if ($since !== null) {
            $q->where('updated_at', '>=', $since);
        }
        if (strtolower($name) === 'holidays' && ctype_digit((string) $r->query('year', ''))) {
            // the date is inside the record (a short list), so the year is picked here, the same on every database engine
            $year = (string) $r->query('year');
            $all = $q->get()->filter(fn ($x) => str_starts_with((string) ((json_decode((string) $x->data, true) ?: [])['tanggal'] ?? ''), $year.'-'))->values();
            $total = $all->count();
            $rows = $all->forPage($p[0], $p[1]);
        } else {
            $total = (clone $q)->count();
            $rows = $q->forPage($p[0], $p[1])->get();
        }

        $amounts = ApiMasters::isPayroll($name);

        return $this->cached($r, ['data' => $rows->map(fn ($x) => $this->masters->present($x, $amounts))->values()->all(),
            'meta' => ['page' => $p[0], 'per_page' => $p[1], 'total' => $total]]);
    }

    /**
     * GET masters-bundle?names=a,b[&codes=x,y] (Evan team, 17-12-2026): several masters in one call, {data: {name: rows}}, every row
     * (active and inactive) in the shape of masters/{name}; codes = only these records. One call instead of one per master: the
     * portal and ESS screens waited 20-30 s for 30 calls. A name this HRIS does not have is left out (the app keeps its default,
     * e.g. ptk-verifiers); a master the key may not read is refused (403), as masters/{name}.
     */
    public function masterBundle(Request $r): JsonResponse
    {
        $names = array_values(array_unique(array_filter(array_map(fn ($n) => strtolower(trim($n)), explode(',', (string) $r->query('names', ''))))));
        $codes = array_values(array_unique(array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) $r->query('codes', ''))), 'strlen')));
        if (! $names || count($names) > 50 || count($codes) > 2000) {
            return ApiClients::error(400, 'bad_request', 'names (1-50) is required; at most 2000 codes', ['names' => 'invalid']);
        }
        $allowed = ApiClients::masterNames($r);
        $payroll = ApiClients::can($r, 'masters.payroll');
        $out = [];
        foreach ($names as $name) {
            $c = ApiMasters::collection($name);
            if (! $c) {
                continue;
            }
            $amounts = ApiMasters::isPayroll($name);
            if ($amounts ? ! $payroll : ($allowed !== null && ! in_array($name, $allowed, true))) {
                return ApiClients::error(403, 'forbidden', 'This key may not read the master '.$name);
            }
            $q = $this->masters->query($c)->orderBy('record_key');
            if ($codes) {
                $q->whereIn(DB::raw('UPPER(record_key)'), $codes);
            }
            $out[$name] = $q->get()->map(fn ($x) => $this->masters->present($x, $amounts))->values()->all();
        }

        return $this->cached($r, ['data' => (object) $out]);
    }

    public function masterRecord(Request $r, string $name, string $code): JsonResponse
    {
        $c = ApiMasters::collection($name);
        $row = $c ? $this->masters->query($c)->whereRaw('UPPER(record_key) = ?', [strtoupper($code)])->first() : null;

        return $row ? $this->cached($r, ['data' => $this->masters->present($row, ApiMasters::isPayroll($name))]) : ApiClients::error(404, 'master_not_found', 'Master not found');
    }
}

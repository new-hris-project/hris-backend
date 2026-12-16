<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\SessionService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/** Error answers never contain SQL or data. The general handler of this project can show them, so errors stop here. */
abstract class HrisController
{
    public function __construct(protected SessionService $sessions, protected AuditService $audit, protected AccessService $access)
    {
    }

    public function callAction($method, $parameters)
    {
        try {
            return $this->{$method}(...array_values($parameters));
        } catch (HrisStop $e) {
            return $this->fail($e->status, $e->errorCode, $e->getMessage());
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'code' => 'INVALID', 'message' => 'Some fields are not correct.', 'errors' => $e->errors()], 422);
        } catch (UniqueConstraintViolationException) {
            return $this->fail(409, 'DUPLICATE', 'This code or user ID is already used.');
        } catch (\Throwable $e) {
            // the database error number and the first table or command it names help find the cause; no values (UAT 11-12-2026)
            $db = $e instanceof \Illuminate\Database\QueryException ? ' db'.($e->errorInfo[1] ?? '?').' '.(preg_match('/(command denied[^\\x27]*\\x27\w+\\x27|table \\x27[\w.]+\\x27|Unknown column \\x27[\w.]+\\x27|database \\x27\w*\\x27)/', $e->getMessage(), $m) ? $m[1] : '') : '';
            $app = collect($e->getTrace())->first(fn ($f) => str_contains($f['file'] ?? '', DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR));
            Log::error('HRIS request failed: '.$e::class.' '.$e->getCode().' '.basename($e->getFile()).':'.$e->getLine().$db.($app ? ' at '.basename($app['file']).':'.($app['line'] ?? '') : ''));

            return $this->fail(500, 'ERROR', 'Something went wrong. Nothing was saved. Try again later.');
        }
    }

    protected function db()
    {
        return DB::connection('hris');
    }

    /** All changes and their audit row are saved together, or not at all. */
    protected function atomic(callable $work): mixed
    {
        return $this->db()->transaction($work, 3);
    }

    /**
     * The same, but every read sees the newest saved data. For work that first waits for locks and then reads a lot
     * without locks, such as payroll. Uniqueness must then come from a lock or an index: gaps are not locked here.
     */
    protected function fresh(callable $work): mixed
    {
        for ($try = 1; ; $try++) {
            // counts for the next transaction only
            $this->db()->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            try {
                return $this->db()->transaction($work);
            } catch (QueryException $e) {
                // a deadlock: nothing was saved, so try again
                if ($try >= 5 || ! in_array($e->errorInfo[1] ?? 0, [1205, 1213], true)) {
                    throw $e;
                }
            }
        }
    }

    protected function user(Request $request): object
    {
        return $request->attributes->get('hris_user');
    }

    /** Without a button: the page may be opened. A refusal is written in the audit. */
    protected function allow(Request $request, string $route, array $menus, ?string $button = null): void
    {
        $user = $this->user($request);
        if ($button === null ? $this->access->canOpen($user, $menus) : $this->access->canUse($user, $menus, $button)) {
            return;
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Access', 'result' => 'Denied', 'route' => $route,
            'detail' => $request->method().' '.$request->path().($button ? " ($button)" : '')], $user));
        throw new HrisStop(403, 'NO_ACCESS', 'You have no access to this.');
    }

    /**
     * A list of employees as one page when the screen asks for one (page, limit, search on the employee ID or name): the
     * total and the rows of that page; without a page the whole list as before (server paging, the user, 07-12-2026).
     */
    protected function paged(Request $request, \Illuminate\Support\Collection $rows, ?callable $map = null): array
    {
        $map ??= fn ($r) => $r;
        if (! $request->filled('page')) {
            return $rows->map($map)->values()->all();
        }
        $s = mb_strtolower(trim((string) $request->query('search', '')));
        if ($s !== '') {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower(((array) $r)['employee_no'].' '.((array) $r)['full_name']), $s));
        }
        $limit = max(1, min(250, (int) $request->query('limit', 50)));
        $page = max(1, (int) $request->query('page'));

        return ['total' => $rows->count(), 'rows' => $rows->slice(($page - 1) * $limit, $limit)->map($map)->values()->all()];
    }

    protected function ok(mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    protected function fail(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status);
    }

    /** Saves only when nobody else saved in between. */
    protected function saveVersion(string $table, int $id, int $version, array $values, object $actor): void
    {
        $n = $this->db()->table($table)->where('id', $id)->where('version', $version)
            ->update($values + ['version' => $version + 1, 'updated_at' => \App\Services\Hris\HrisTime::now(), 'updated_by' => $actor->id]);
        if ($n !== 1) {
            throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
        }
    }

    /** Locked first by every change of accounts and groups, so two changes cannot remove the last Administrator together. */
    protected function lockAdministrators(): void
    {
        // Company Administrator groups too: they count in the Administrator limit (the user, 16-12-2026)
        $this->db()->table('access_groups')->whereIn('type', ['Administrator', 'Company Administrator'])->orderBy('id')->lockForUpdate()->pluck('id');
    }

    protected function keepAnAdministrator(): void
    {
        $left = $this->db()->table('users as u')->join('access_groups as g', 'g.id', '=', 'u.group_id')
            ->where('g.type', 'Administrator')->where('g.status', 'Active')->where('u.status', 'Active')->lockForUpdate()->count();
        if ($left < 1) {
            throw new HrisStop(422, 'LAST_ADMIN', 'HRIS needs at least one active Administrator.');
        }
    }
}

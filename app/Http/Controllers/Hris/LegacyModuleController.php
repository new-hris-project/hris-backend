<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\EmployeeScope;
use App\Services\Hris\LegacyModuleAccess;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Event;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A module of the old HRIS app run in HRIS (Business Trip 09-12-2026, Medical 10-12-2026): the data stays in the ESS databases, so the
 * HRIS screens call the old API of this backend (routes/api.php), for the signed-in HRIS user. The call runs here, in the same
 * process: the old route gets the user's employee number as its NIK (ValidateBearerToken / BaseController::getNik read it) and HRIS
 * checks the right first: the key config/access_routes.php asks for, as a menu button of User Group (rights()).
 * Only the routes of the module may be called; a route without a key (null) only when it is in OPEN or LOOKUP.
 */
abstract class LegacyModuleController extends HrisController
{
    /** routes without a key that every screen of the module may call */
    protected const OPEN = [];

    /** lookups any menu of the module may read, whatever key they ask in the old app */
    protected const LOOKUP = [];

    /** old routes the module never calls although one of its keys would allow them (a key shared with another module) */
    protected const DENY = [];

    /** the module's name in messages and the audit, and the error code of a failed call */
    protected const LABEL = '';

    protected const CODE = '';

    /** the keys that hold an employee number in a request or in a row of the answer */
    private const NIK_KEYS = ['nik', 'nik_penumpang', 'requester_nik', 'target_nik', 'employee_no'];

    /** routes that add up every employee (no row to cut): only a user without a data scope limit may use them (pentest 13-12-2026, #6) */
    private const ALL_EMPLOYEES = '#^(GET dashboard_|GET report_medical_rekap|GET log_generate_medical|POST (cron/)?generate_(medical|cuti)|POST regenerate_medical|POST ess_medical_template_generate_assignment|(POST|PUT|PATCH|DELETE) ess_mass_leave)#';

    abstract protected function rights(): LegacyModuleAccess;

    /** changes the old request before it runs (a parameter the HRIS right decides) */
    protected function prepare(string $name, Request $sub, object $user, LegacyModuleAccess $rights): void
    {
    }

    /** changes the old answer before it goes to the screen (a value HRIS holds, not the old tables) */
    protected function finish(string $name, array $data): array
    {
        return $data;
    }

    public function forward(Request $request, string $path)
    {
        $rights = $this->rights();
        $user = $this->user($request);
        $nik = (string) ($user->employee_no ?? '');
        if ($nik === '') {
            return $this->fail(422, 'NO_NIK', 'Your HRIS user has no employee number, so the '.static::LABEL.' data cannot know you.');
        }
        if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            return $this->fail(404, 'NOT_FOUND', 'Not found.');
        }
        $method = $request->method();
        $query = array_filter($request->query(), fn ($v, $k) => is_string($k) && strlen($k) <= 60 && (is_scalar($v) || is_array($v)), ARRAY_FILTER_USE_BOTH);
        $body = $method === 'GET' ? [] : $request->json()->all();

        // an upload comes as _files {field: {name, content (base64)}}, as in the recruitment screens (HRIS takes JSON only)
        $files = [];
        foreach ((array) ($body['_files'] ?? []) as $field => $f) {
            $bin = is_array($f) && is_string($f['content'] ?? null) ? base64_decode($f['content'], true) : false;
            if (! is_string($field) || ! preg_match('/^[a-z][a-z0-9_]{0,40}$/', $field) || $bin === false || $bin === '' || strlen($bin) > 20 * 1024 * 1024) {
                return $this->fail(422, 'FILE', 'Choose a file of at most 20 MB.');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'btf');
            file_put_contents($tmp, $bin);
            $files[$field] = new UploadedFile($tmp, mb_substr(basename((string) ($f['name'] ?? 'file')), 0, 200), null, null, true);
        }
        unset($body['_files']);

        $uri = '/api/'.$path.($method !== 'GET' && $query ? '?'.http_build_query($query) : '');
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'hris-web', 'REMOTE_ADDR' => $request->ip()];
        $sub = $files
            ? Request::create($uri, $method === 'GET' ? 'GET' : 'POST', $method === 'POST' ? $body : $body + ['_method' => $method], [], $files, $server)
            : ($method === 'GET'
                ? Request::create($uri, 'GET', $query, [], [], $server)
                : Request::create($uri, $method, [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode((object) $body)));

        // which old route this is, and the key it asks for
        $found = $this->route($sub, $method === 'HEAD' ? 'GET' : $method, $path);
        if ($found === null) {
            return $this->fail(404, 'NOT_FOUND', 'Not found.');
        }
        [$name, $params] = $found;
        $map = config('access_routes', []);
        if (! array_key_exists($name, $map) || $map[$name] === false || in_array($name, static::DENY, true)) {
            return $this->fail(404, 'NOT_FOUND', 'Not found.');
        }
        $needed = array_values(array_filter((array) $map[$name], fn ($k) => $rights::owns($k)));
        $menu = $rights::REQUEST;
        $button = null;
        if (in_array($name, static::LOOKUP, true)) {
            if (! $rights->opensModule($user)) {
                $this->allow($request, $menu, $rights::MENUS);
            }
        } elseif ($map[$name] === null) {
            if (! in_array($name, static::OPEN, true)) {
                return $this->fail(404, 'NOT_FOUND', 'Not found.');
            }
            if (! $rights->opensModule($user)) {
                $this->allow($request, $menu, $rights::MENUS);
            }
        } else {
            if ($needed === []) {
                return $this->fail(404, 'NOT_FOUND', 'Not found.');
            }
            $held = array_values(array_filter($needed, fn ($k) => $rights->holds($user, $k)));
            [$menu, $button] = $rights::map()[$held[0] ?? $needed[0]];
            if ($held === []) {
                // refused: written in the audit with the menu and button it needs
                $this->allow($request, $menu, [$menu], $button);
            }
        }

        // data scope (company, location, job level, department): a limited user works only with the employees of the scope
        $seen = $this->employeesInScope($user);
        if ($seen !== null) {
            if (preg_match(self::ALL_EMPLOYEES, $name)) {
                $this->atomic(fn () => $this->audit->add(['action' => 'Access', 'result' => 'Denied', 'route' => $menu, 'detail' => static::LABEL.": $name needs a user without a data scope limit"], $user));

                return $this->fail(403, 'DATA_SCOPE', 'This function covers every employee, so it is only for a user without a data scope limit.');
            }
            $companies = $this->access->dataScope($user)['companies'] ?? null;
            if (is_array($companies)) {
                $asked = array_values(array_filter(array_map('strval', $this->named([$params, $query, $body], ['kode_perusahaan', 'perusahaan', 'company_code']))));
                if (array_udiff($asked, $companies, 'strcasecmp') !== []) {
                    return $this->fail(403, 'DATA_SCOPE', 'A company of this request is outside your data scope.');
                }
            }
            $named = $this->namedEmployees([$params, $query, $body]);
            if (array_diff($named, $seen) !== []) {
                $this->atomic(fn () => $this->audit->add(['action' => 'Access', 'result' => 'Denied', 'route' => $menu, 'detail' => static::LABEL.": $name names an employee outside the data scope"], $user));

                return $this->fail(403, 'DATA_SCOPE', 'An employee of this request is outside your data scope.');
            }
        }

        $this->prepare($name, $sub, $user, $rights);
        $sub->attributes->set('hris_internal_nik', $nik);
        // the old keys the user holds by User Group, for a route that checks a key itself (AccessKeyService::holds_any)
        $sub->attributes->set('hris_internal_keys', $rights->keys($user));
        // a change is checked row by row as it is written (an id in the request does not say whose record it is)
        $violation = null;
        $writes = $seen !== null && $method !== 'GET' ? $this->guardWrites($seen, $violation) : null;
        $response = $this->run($name, $sub, $params, $nik);
        if ($writes !== null) {
            $writes->on = false;
        }
        foreach ($files as $f) {
            @unlink($f->getPathname());
        }
        if ($violation !== null) {
            $this->atomic(fn () => $this->audit->add(['action' => 'Access', 'result' => 'Denied', 'route' => $menu, 'detail' => static::LABEL.": $name wrote a record of an employee outside the data scope ($violation)"], $user));

            return $this->fail(403, 'DATA_SCOPE', 'This record belongs to an employee outside your data scope.');
        }
        $status = $response->getStatusCode();
        if ($method !== 'GET' && $status < 400) {
            $this->atomic(fn () => $this->audit->add(['action' => $button ?? 'Edit', 'route' => $menu, 'detail' => static::LABEL.": $method $path"], $user));
        }
        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse
            || ! str_contains((string) $response->headers->get('Content-Type'), 'json') && $status < 400) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }
        $data = json_decode((string) $response->getContent(), true);
        if ($status >= 500) {
            // the details stay in the log; the screen gets a plain message
            return $this->fail(502, static::CODE, 'The '.strtolower(static::LABEL).' data could not be processed. Try again later.');
        }

        if (is_array($data) && $status < 400) {
            $data = $this->finish($name, $data);
            if ($seen !== null && ! in_array($name, static::OPEN, true) && ! in_array($name, static::LOOKUP, true)) {
                $data = $this->narrow($data, $seen);
                if ($data === null) {
                    return $this->fail(403, 'DATA_SCOPE', 'This record belongs to an employee outside your data scope.');
                }
            }
        }

        return response()->json($data ?? ['success' => false, 'message' => 'No answer.'], $status);
    }

    /** which route a path is: ['METHOD uri', parameters], by default from the old routes of routes/api.php; null when none */
    protected function route(Request $sub, string $method, string $path): ?array
    {
        try {
            $route = app('router')->getRoutes()->match($sub);
        } catch (HttpException) {
            return null;
        }

        return [$method.' '.preg_replace('#^api/#', '', $route->uri()), $route->parameters()];
    }

    /** runs the route: by default the old route of routes/api.php in this process; a module rewritten on HRIS answers itself */
    protected function run(string $name, Request $sub, array $params, string $nik)
    {
        \App\Models\Compat\CompatRelations::register();
        // full-api: the old master lists come from hris_api.master_records, never from hr_master / payroll (same answer)
        if (isset(\App\Services\Hris\LegacyMasterLists::ROUTES[$name])) {
            [$status, $body] = app(\App\Services\Hris\LegacyMasterLists::class)->answer($name, $sub->query());

            return response()->json($body, $status);
        }

        return $this->dispatch($sub);
    }

    /** runs the old route in this process and gives the HRIS request back to the container afterwards */
    private function dispatch(Request $sub)
    {
        $app = app();
        $outer = $app->make('request');
        try {
            return $app->make(Kernel::class)->handle($sub);
        } finally {
            $app->instance('request', $outer);
            Facade::clearResolvedInstance('request');
        }
    }

    /** the employee numbers of the user's data scope; null when the user has no limit */
    private function employeesInScope(object $user): ?array
    {
        $s = $this->access->dataScope($user);
        if ($s['all'] || ($s['companies'] === null && $s['loc'] === null && $s['jl'] === null && $s['org'] === null && ! $s['dep'])) {
            return null;
        }

        return array_map('strval', app(EmployeeScope::class)->employees($user)->pluck('employees.employee_no')->all());
    }

    /** every employee number a request names (route parameter, query or body; a list or "a,b" too) */
    private function namedEmployees(array $parts): array
    {
        return $this->named($parts, self::NIK_KEYS);
    }

    /** the values of the given keys in a request (route parameter, query or body) */
    private function named(array $parts, array $keys): array
    {
        $out = [];
        $walk = function ($v, $key = null) use (&$walk, &$out, $keys) {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $walk($x, is_string($k) ? $k : $key);
                }
            } elseif ($key !== null && in_array($key, $keys, true) && (is_string($v) || is_int($v)) && trim((string) $v) !== '') {
                foreach (explode(',', (string) $v) as $n) {
                    if (trim($n) !== '') {
                        $out[trim($n)] = true;
                    }
                }
            }
        };
        foreach ($parts as $p) {
            $walk($p);
        }

        return array_map('strval', array_keys($out));
    }

    private function outside(array $row, array $seen): bool
    {
        foreach (self::NIK_KEYS as $k) {
            if (isset($row[$k]) && (is_string($row[$k]) || is_int($row[$k])) && trim((string) $row[$k]) !== '' && ! in_array((string) $row[$k], $seen, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cuts the rows of employees outside the data scope from the answer (the list in data / data.data / data.rows / data.items).
     * A single record outside the scope gives null (refused). Rows without an employee (a candidate's trip) stay.
     */
    private function narrow(array $data, array $seen): ?array
    {
        $cut = fn (array $rows) => array_values(array_filter($rows, fn ($r) => ! is_array($r) || ! $this->outside($r, $seen)));
        $inner = $data['data'] ?? null;
        if (! is_array($inner)) {
            return $data;
        }
        if (array_is_list($inner)) {
            $data['data'] = $cut($inner);

            return $data;
        }
        foreach (['data', 'rows', 'items', 'list'] as $k) {
            if (isset($inner[$k]) && is_array($inner[$k]) && array_is_list($inner[$k])) {
                $data['data'][$k] = $cut($inner[$k]);

                return $data;
            }
        }

        return $this->outside($inner, $seen) ? null : $data;
    }

    /**
     * Watches every record the old route writes through a model (create, update, delete). A record of an employee outside the data
     * scope stops the write (the route's own transaction rolls back) and the call is answered 403. The owner of a record is its employee
     * number, or the main employee of the trip it belongs to (a candidate's trip has none and stays open).
     */
    private function guardWrites(array $seen, ?string &$violation): \stdClass
    {
        $state = (object) ['on' => true];
        Event::listen(['eloquent.creating: *', 'eloquent.updating: *', 'eloquent.deleting: *'], function ($event, $payload) use ($seen, $state, &$violation) {
            $model = $payload[0] ?? null;
            if ($state->on && $model instanceof Model && $this->rowOutside($model, $seen)) {
                $violation = substr(strrchr('.'.$model->getTable(), '.'), 1);

                throw new HttpResponseException($this->fail(403, 'DATA_SCOPE', 'This record belongs to an employee outside your data scope.'));
            }
        });

        return $state;
    }

    /** tables whose employee number is not the owner of the record (a reader of a notice, a passenger of a trip) */
    private const NOT_OWNER_NIK = ['trn_dinas_notification_read', 'trn_dinas_passenger'];

    private function rowOutside(Model $m, array $seen): bool
    {
        $attrs = $m->getAttributes();
        $before = $m->getOriginal();
        $table = substr(strrchr('.'.$m->getTable(), '.'), 1); // a model's table may carry its database ("db.table")
        if (! in_array($table, self::NOT_OWNER_NIK, true)) {
            foreach (self::NIK_KEYS as $k) {
                foreach ([$attrs[$k] ?? null, $before[$k] ?? null] as $v) {
                    if ((is_string($v) || is_int($v)) && trim((string) $v) !== '' && ! in_array((string) $v, $seen, true)) {
                        return true;
                    }
                }
            }
        }
        if (str_starts_with($table, 'trn_dinas') || str_starts_with($table, 'trn_medical')) {
            foreach ([$attrs, $before] as $a) {
                $owner = $this->tripOwner($m->getConnection(), $a);
                if ($owner !== null && ! in_array($owner, $seen, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** the main employee of the trip (or medical claim) a row belongs to, from the link it carries; null when none */
    private function tripOwner(ConnectionInterface $db, array $a): ?string
    {
        $dest = fn ($id) => $db->table('trn_dinas_destination')->where('id', $id)->value('id_dinas');
        $trip = null;
        if (! empty($a['id_dinas'])) {
            $trip = $a['id_dinas'];
        } elseif (! empty($a['id_passenger'])) {
            $trip = $db->table('trn_dinas_passenger')->where('id', $a['id_passenger'])->value('id_dinas');
        } elseif (! empty($a['id_round'])) {
            $trip = $db->table('trn_dinas_booking_round')->where('id', $a['id_round'])->value('id_dinas');
        } elseif (! empty($a['id_request'])) {
            $trip = $db->table('trn_dinas_reschedule_request')->where('id', $a['id_request'])->value('id_dinas');
        } elseif (! empty($a['id_destination'])) {
            $trip = $dest($a['id_destination']);
        } elseif (! empty($a['id_transport'])) {
            $trip = $dest($db->table('trn_dinas_transport')->where('id', $a['id_transport'])->value('id_destination'));
        } elseif (! empty($a['id_hotel'])) {
            $trip = $dest($db->table('trn_dinas_hotel')->where('id', $a['id_hotel'])->value('id_destination'));
        } elseif (! empty($a['id_trn_medical'])) {
            $nik = $db->table('trn_medical')->where('id', $a['id_trn_medical'])->value('nik');

            return $nik === null ? null : (string) $nik;
        }
        if ($trip === null) {
            return null;
        }
        $nik = $db->table('trn_dinas_new')->where('id', $trip)->value('nik');

        return $nik === null ? null : (string) $nik;
    }
}

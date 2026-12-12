<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\LegacyModuleAccess;
use Illuminate\Contracts\Http\Kernel;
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

        $this->prepare($name, $sub, $user, $rights);
        $sub->attributes->set('hris_internal_nik', $nik);
        // the old keys the user holds by User Group, for a route that checks a key itself (AccessKeyService::holds_any)
        $sub->attributes->set('hris_internal_keys', $rights->keys($user));
        $response = $this->run($name, $sub, $params, $nik);
        foreach ($files as $f) {
            @unlink($f->getPathname());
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
}

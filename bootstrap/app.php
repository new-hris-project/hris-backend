<?php

use App\Http\Middleware\AuthFile;
use App\Http\Middleware\CaptureUserAgent;
use App\Http\Middleware\CheckPermissionCare;
use App\Http\Middleware\CorsAuth;
use App\Http\Middleware\Decrypt;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\LengthRequiredHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

        $middleware->redirectGuestsTo('api/expired');
        // the address of the computer comes from X-Forwarded-For only when the HRIS proxy (serve-hris.mjs, or the web server of
        // production) sends it; a browser cannot claim one (pen test 13-12-2026)
        $middleware->trustProxies(at: array_values(array_filter(array_map('trim', explode(',', (string) env('HRIS_TRUSTED_PROXIES', '127.0.0.1,::1'))))),
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
        // the old API answers outside callers only with HRIS_LEGACY_API=true (HRIS Business Trip calls it inside the process)
        $middleware->api(prepend: [\App\Http\Middleware\Hris\LegacyInternalOnly::class]);
        $middleware->use([
            // \Illuminate\Http\Middleware\TrustHosts::class,
            \Illuminate\Http\Middleware\TrustProxies::class,
            \Illuminate\Http\Middleware\HandleCors::class,
            \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class,
            \App\Http\Middleware\SetApiLocale::class,
            \Illuminate\Http\Middleware\ValidatePostSize::class,
            \Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,

            // \App\Http\Middleware\AuthFile::class,
            // \App\Http\Middleware\CaptureUserAgent::class,
            // \App\Http\Middleware\CheckPermission::class,
            // \App\Http\Middleware\CorsAuth::class,
            // \App\Http\Middleware\Decrypt::class,
        ]);

        $middleware->alias([
            'authFile' => AuthFile::class,
            'captureUA' => CaptureUserAgent::class,
            // 'permissionsCare' => CheckPermissionCare::class,
            'corsAuth' => CorsAuth::class,
            'decrypt' => Decrypt::class,
            'throttle' => ThrottleRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {

        $exceptions->renderable(function (BadRequestHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Bad Request';
            $res['success'] = false;
            return response()->json($res, 400);
        });
        $exceptions->renderable(function (UnauthorizedHttpException $e, Request $request) {
            $res['message'] = 'Ops.. unauthorized request';
            $res['success'] = false;
            return response()->json($res, 401);
        });
        $exceptions->renderable(function (AuthenticationException $e, Request $request) {
            $res['data'] = [];
            $res['expired_token'] = true;
            $res['message'] = 'Ops.. Your Session is expired, please re-login and try again';
            $res['success'] = false;
            return response()->json($res, 401);
        });
        $exceptions->renderable(function (AccessDeniedHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Access Denied';
            $res['success'] = false;
            return response()->json($res, 403);
        });
        $exceptions->renderable(function (NotFoundHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Not Found';
            $res['success'] = false;
            return response()->json($res, 404);
        });
        $exceptions->renderable(function (MethodNotAllowedHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Request method not allowed';
            $res['success'] = false;
            return response()->json($res, 405);
        });
        $exceptions->renderable(function (NotAcceptableHttpException $e, Request $request) {
            $res['message'] = 'Ops.. your request is not acceptable';
            $res['success'] = false;
            return response()->json($res, 406);
        });
        $exceptions->renderable(function (ConflictHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Confict Reqest';
            $res['success'] = false;
            return response()->json($res, 409);
        });
        $exceptions->renderable(function (GoneHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Your request has gone';
            $res['success'] = false;
            return response()->json($res, 410);
        });
        $exceptions->renderable(function (LengthRequiredHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Request Length not meet the requirement';
            $res['success'] = false;
            return response()->json($res, 411);
        });
        $exceptions->renderable(function (PreconditionFailedHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Precondition Failed';
            $res['success'] = false;
            return response()->json($res, 412);
        });
        $exceptions->renderable(function (UnsupportedMediaTypeHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Unsupported Media type';
            $res['success'] = false;
            return response()->json($res, 415);
        });
        $exceptions->renderable(function (ValidationException $e, Request $request) {
            $res['message'] = 'Ops.. '.implode(' ', \Illuminate\Support\Arr::flatten($e->errors()));
            $res['success'] = false;
            return response()->json($res, 422);
        });
        $exceptions->renderable(function (UnprocessableEntityHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Unprocessable Entity request';
            $res['success'] = false;
            return response()->json($res, 422);
        });
        $exceptions->renderable(function (TooManyRequestsHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Too many request, try again later';
            $res['success'] = false;
            return response()->json($res, 429);
        });
        $exceptions->renderable(function (QueryException $e, Request $request) {
            $res['message'] = 'Ops.. Something Wrong Happen when processing data. Please try again later';
            // the SQL and its values are never sent back or logged; only the error number (pen test 13-12-2026)
            Log::error('Query failed: db'.($e->errorInfo[1] ?? '?'));
            $res['success'] = false;
            return response()->json($res, 500);
        });
        $exceptions->renderable(function (ServiceUnavailableHttpException $e, Request $request) {
            $res['message'] = 'Ops.. Sorry service is not available right now, please try again later';
            $res['success'] = false;
            return response()->json($res, 503);
        });

    })->create();

<?php

namespace App\Support;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Work the screen does not wait for (emails, phone pushes): it runs after the answer was sent. One email takes about 3 seconds to
 * reach the mail server, so a button that told three people answered only after all of them (the user, 16-12-2026). It needs no queue
 * worker and no table. A console command (and a test) runs the work at once. A failure is only logged: the answer has gone.
 */
class AfterResponse
{
    /** tells scripts/serve-hris.mjs that this PHP process is still working; never passed on to the browser */
    public const HEADER = 'X-HRIS-Working';

    public static function run(callable $work): void
    {
        $app = app();
        if ($app->runningInConsole()) {
            $work();

            return;
        }
        if (! $app->bound(self::class.'.on')) {
            $app->instance(self::class.'.on', true);
            // the length lets the browser finish without the end of the connection (a server without fastcgi_finish_request)
            Event::listen(RequestHandled::class, function (RequestHandled $e): void {
                $body = $e->response->getContent();
                if (is_string($body)) {
                    $e->response->headers->set('Content-Length', (string) strlen($body));
                    $e->response->headers->set(self::HEADER, '1');
                }
            });
            $app->terminating(function (): void {
                ignore_user_abort(true);
                set_time_limit(300);
            });
        }
        $app->terminating(function () use ($work): void {
            try {
                $work();
            } catch (Throwable $e) {
                Log::error('Work after the answer failed: '.$e->getMessage());
            }
        });
    }
}

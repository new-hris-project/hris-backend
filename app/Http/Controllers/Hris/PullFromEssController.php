<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\Bridge\PullFromEss;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Schedule Leave & Absence › Leave requests: the button "Take from ESS", the interval of the automatic run and its last runs
 * (tracker U-20, the user 18-12-2026). The interval itself is saved as the setting essPull (PUT settings/values/essPull).
 */
class PullFromEssController extends HrisController
{
    private const MENU = '/leave_schedule';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema,
        private ModuleStore $store, private PullFromEss $pull)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function show(Request $request)
    {
        $menus = $this->schema->menus(self::MENU);
        $this->allow($request, self::MENU, $menus['open']);
        $r = $this->store->query('_setting')->where('record_key', PullFromEss::SETTING)->first();

        return $this->ok([
            'enabled' => (bool) config('hris_ess.enabled'),
            'minutes' => $this->pull->minutes(),
            'default_minutes' => PullFromEss::DEFAULT_MINUTES,
            'max_minutes' => PullFromEss::MAX_MINUTES,
            'version' => $r ? (int) $r->version : 0,
            'next_at' => $this->pull->nextAt(),
            'runs' => array_slice($this->pull->runs(), 0, 10),
            'can_run' => $this->access->canUse($this->user($request), $menus['edit'], 'Edit'),
        ]);
    }

    /** The button: one run now, whatever the interval says. */
    public function run(Request $request)
    {
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['edit'], 'Edit');
        $me = $this->user($request);
        $r = $this->pull->run('Button', $me);
        if (! $r['ran']) {
            throw new HrisStop(! empty($r['busy']) ? 409 : 422, ! empty($r['busy']) ? 'BUSY' : 'ESS_OFF', $r['message']);
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Edit', 'route' => self::MENU, 'record' => 'Take from ESS', 'detail' => $r['message']], $me));

        return $this->ok($r);
    }
}

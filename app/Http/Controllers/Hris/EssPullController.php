<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\Bridge\EssPullRunner;
use App\Services\Hris\EssOnBehalf;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Take from ESS" (the user, 18-12-2026): runs the 5-minute job hris:ess-pull now, so HR does not wait for it. The same process
 * (EssPullRunner): leave, permits, attendance corrections and medical claims final in ESS come into HRIS, those canceled in ESS
 * are reversed. On Schedule Leave & Absence (Add) and ESS Medical Claims (Post).
 * POST ess-pull {menu} -> per kind {taken, reversed, errors, failed?, message?}.
 */
class EssPullController extends HrisController
{
    private const MEDICAL = '/ess_medical_claims';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema,
        private EssPullRunner $runner, private EssOnBehalf $ess)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function run(Request $request): JsonResponse
    {
        $v = $request->validate(['menu' => ['required', 'in:'.LeaveRequestController::MENU.','.self::MEDICAL]]);
        $user = $this->user($request);
        if (! $this->access->canUse($user, [LeaveRequestController::MENU], 'Add') && ! $this->access->canUse($user, $this->schema->menus(self::MEDICAL)['edit'], 'Post')) {
            $this->allow($request, $v['menu'], [$v['menu']], $v['menu'] === self::MEDICAL ? 'Post' : 'Add');
        }
        if (! config('hris_ess.enabled')) {
            throw new HrisStop(409, 'ESS_OFF', 'Taking from ESS is off on this server (HRIS_ESS). Ask IT to turn it on.');
        }
        if (trim((string) config('hris_ess.user')) === '') {
            throw new HrisStop(409, 'ESS_USER_NOT_SET', 'HRIS_ESS_USER is not set on this server: the HRIS user that takes from ESS. Ask IT to fill it in.');
        }
        if (! $this->ess->ready()) {
            throw new HrisStop(409, 'ESS_NOT_SET', 'ESS is not set up: HRIS_ESS_API_URL and HRIS_ESS_SERVICE_KEY must be filled in.');
        }
        // the job may be running: wait for it a little, it does the same
        $result = $this->runner->run(200, 20);
        if ($result === null) {
            throw new HrisStop(409, 'ESS_PULL_BUSY', 'ESS is being taken right now. Try again in a minute.');
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Take from ESS', 'route' => $v['menu'], 'record' => 'ESS pull',
            'after' => array_map(fn (array $r) => array_intersect_key($r, array_flip(['taken', 'reversed', 'errors', 'failed'])), $result)], $user));

        return $this->ok($result);
    }
}

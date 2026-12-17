<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LoadsBusinessTripRoutes;
use Tests\TestCase;

/**
 * The requester routes of dinas_request/* take their key action on hris_web.ess.ess_dinas_reservation.
 * Reads config/access_routes.php and the route table only: no database, no users API.
 */
class DinasRequesterKeyActionsTest extends TestCase
{
    use LoadsBusinessTripRoutes;

    private const FEATURE = 'hris_web.ess.ess_dinas_reservation.';

    /** @return array<string, array{0: string, 1: string}> */
    public static function key_per_route(): array
    {
        $edit = [
            'PUT dinas_request/header', 'POST dinas_request/guest', 'DELETE dinas_request/guest', 'PUT dinas_request/passenger',
            'POST dinas_request/destination', 'PUT dinas_request/destination', 'DELETE dinas_request/destination',
            'POST dinas_request/transport', 'PUT dinas_request/transport', 'POST dinas_request/hotel', 'PUT dinas_request/hotel',
            'PATCH dinas_request/transport/change/withdraw', 'PATCH dinas_request/hotel/change/withdraw',
        ];
        $rows = [];
        foreach ($edit as $route) {
            $rows[$route] = [$route, 'edit'];
        }
        $others = [
            'PATCH dinas_request/transport/confirm' => 'confirm',
            'PATCH dinas_request/hotel/confirm' => 'confirm',
            'POST dinas_request/transport/reschedule' => 'reschedule',
            'POST dinas_request/hotel/reschedule' => 'reschedule',
            'GET dinas_request/reschedule/approvals' => 'reschedule',
            'PATCH dinas_request/reschedule/decision' => 'reschedule',
            'PATCH dinas_request/cancel' => 'cancel',
            'POST dinas_request/transport/cancellation' => 'refund',
            'POST dinas_request/hotel/cancellation' => 'refund',
            'PATCH dinas_request/finish' => 'finish',
        ];
        foreach ($others as $route => $action) {
            $rows[$route] = [$route, $action];
        }

        return $rows;
    }

    #[DataProvider('key_per_route')]
    public function test_route_needs_its_key_action(string $route, string $action): void
    {
        $map = require base_path('config/access_routes.php');

        $this->assertSame(self::FEATURE.$action, $map[$route] ?? null, "$route should need $action");
    }

    public function test_deleting_a_row_accepts_edit_or_cancel(): void
    {
        $map = require base_path('config/access_routes.php');

        foreach (['DELETE dinas_request/transport', 'DELETE dinas_request/hotel'] as $route) {
            $this->assertEqualsCanonicalizing([self::FEATURE.'edit', self::FEATURE.'cancel'], $map[$route], $route);
        }
    }

    public function test_view_create_and_lookups_stay_open(): void
    {
        $map = require base_path('config/access_routes.php');

        foreach (['GET dinas_request', 'GET dinas_request/detail', 'GET dinas_request/file', 'POST dinas_request',
            'GET dinas_request/types', 'GET dinas_request/locations', 'GET dinas_request/operators', 'GET dinas_request/hotels',
            'GET dinas_request/companies'] as $route) {
            $this->assertArrayHasKey($route, $map);
            $this->assertNull($map[$route], "$route should stay as it was");
        }
    }

    public function test_new_requester_routes_are_registered(): void
    {
        $registered = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $registered[] = $method.' '.$route->uri();
            }
        }

        foreach (['PATCH api/dinas_request/cancel', 'PATCH api/dinas_request/finish', 'POST api/dinas_request/transport/cancellation',
            'POST api/dinas_request/hotel/cancellation'] as $expected) {
            $this->assertContains($expected, $registered);
        }
    }
}

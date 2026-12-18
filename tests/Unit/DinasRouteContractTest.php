<?php

namespace Tests\Unit;

use Tests\Support\LoadsBusinessTripRoutes;
use Tests\TestCase;

class DinasRouteContractTest extends TestCase
{
    use LoadsBusinessTripRoutes;

    public function test_adjustment_routes_have_registered_actions_and_expected_actor_access(): void
    {
        $r = 'hris_web.ess.ess_dinas_reservation.';
        $keys = ['PUT dinas_request/destination' => $r.'edit', 'POST dinas_request/transport/reschedule' => $r.'reschedule',
            'POST dinas_request/hotel/reschedule' => $r.'reschedule', 'GET dinas_request/reschedule/approvals' => $r.'reschedule',
            'PATCH dinas_request/reschedule/decision' => $r.'reschedule', 'PATCH dinas_request/transport/confirm' => $r.'confirm',
            'PATCH dinas_request/hotel/confirm' => $r.'confirm', 'PATCH dinas_request/transport/change/withdraw' => $r.'edit',
            'PATCH dinas_request/hotel/change/withdraw' => $r.'edit', 'PATCH process_dinas_reschedule' => 'hris_web.om.ess_transport_accommodation.book',
            'GET dinas_change_log' => 'hris_web.ess.ess_dinas_reservation.view', 'PATCH dinas_change_log/seen' => 'hris_web.ess.ess_dinas_reservation.view',
            'PATCH decline_dinas_transport_change' => 'hris_web.om.ess_transport_accommodation.book',
            'PATCH decline_dinas_hotel_change' => 'hris_web.om.ess_transport_accommodation.book'];
        $routes = app('router')->getRoutes();
        foreach ($keys as $key => $access) {
            $this->assertArrayHasKey($key, config('access_routes'));
            $this->assertSame($access, config('access_routes.'.$key));
            [$method, $uri] = explode(' ', $key, 2);
            $matches = array_filter(iterator_to_array($routes), fn ($route): bool => $route->uri() === 'api/'.$uri && in_array($method, $route->methods(), true));
            $this->assertCount(1, $matches, $key);
            [$class, $action] = explode('@', array_values($matches)[0]->getActionName());
            $this->assertTrue(method_exists($class, $action));
        }
    }

    public function test_every_om_route_accepts_only_its_head_action(): void
    {
        $a = 'hris_web.om.ess_transport_accommodation.';
        $o = 'hris_web.om.om_dinas_reservation.';
        $map = [
            'PATCH book_dinas_transport' => $a.'book',
            'PATCH replace_dinas_hotel_offer' => $a.'book',
            'PATCH generate_gl_dinas_hotel' => $a.'book',
            'POST dinas_hotel_gl_send' => $a.'book',
            'PATCH dinas_hotel_price' => $a.'issue',
            'PATCH issued_dinas_hotel_passenger' => $a.'issue',
            'PATCH dinas_transport_passenger_fee' => $a.'issue',
            'DELETE dinas_transport' => $a.'cancel',
            'DELETE dinas_hotel' => $a.'cancel',
            'POST dinas_transport_cancellation' => $a.'cancel',
            'PATCH complete_dinas_booking_cancellation' => $a.'cancel',
            'POST dinas_passenger' => $a.'edit',
            'PUT dinas_hotel' => $a.'edit',
            'POST dinas_hotel_room' => $a.'create_room',
            'PATCH assign_dinas_hotel_rooms' => $a.'create_room',
            'PATCH cancel_dinas_candidate' => $a.'cancel_trip',
            'POST finish_dinas' => $a.'close_trip',
            'GET dinas_booking_history' => ['hris_web.ess.ess_dinas_reservation.view', $a.'view'],
            'GET trn_dinas' => ['hris_web.ess.ess_dinas_reservation.view', $o.'view', $a.'view'],
            'GET trn_dinas_detail' => ['hris_web.ess.ess_dinas_reservation.view', $o.'view', $a.'view'],
            'POST dinas_candidate' => $o.'create',
            'GET dinas_candidates' => $o.'create',
        ];
        foreach ($map as $route => $keys) {
            $this->assertSame($keys, config('access_routes.'.$route), $route);
        }
        foreach (['GET dinas_file' => ['hris_web.ess.ess_dinas_reservation.view', $a.'view'], 'GET dinas_candidate_family' => [$o.'create', $a.'edit'],
            'GET dinas_types' => ['hris_web.ess.ess_dinas_reservation.create', $o.'create', $a.'book', $a.'issue', $a.'edit'],
            'GET dinas_hotels' => ['hris_web.ess.ess_dinas_reservation.create', $o.'create', $a.'book', $a.'edit', $a.'create_room']] as $route => $must) {
            $this->assertEqualsCanonicalizing($must, array_intersect($must, config('access_routes.'.$route)), $route);
        }
    }

    public function test_retired_om_keys_are_only_left_on_routes_web_hris_no_longer_calls(): void
    {
        $retired = '/\.(om_dinas_reservation\.(book|issue|edit|finish|assign)|ess_transport_accommodation\.assign_room)$/';
        $unused = ['PATCH dinas_request/claim', 'POST rebook_dinas_transport', 'POST rebook_dinas_hotel', 'PATCH confirm_dinas_candidate_offer'];
        foreach (config('access_routes') as $route => $keys) {
            foreach ((array) $keys as $key) {
                if (is_string($key) && preg_match($retired, $key)) {
                    $this->assertContains($route, $unused, $route.' still uses '.$key);
                }
            }
        }
    }

    public function test_configuration_routes_have_specific_permissions_and_real_controller_actions(): void
    {
        $prefix = config('dinas.access_prefix');
        $routes = app('router')->getRoutes();
        foreach (['target_access', 'golden_ticket'] as $resource) {
            foreach ([['GET', '', 'view'], ['POST', '', 'create'], ['GET', '/{id}', 'view'], ['PUT', '/{id}', 'edit'], ['DELETE', '/{id}', 'delete']] as [$method, $suffix, $action]) {
                $uri = 'dinas_'.$resource.$suffix;
                $this->assertSame($prefix.'.dinas_'.$resource.'.'.$action, config('access_routes.'.$method.' '.$uri));
                $found = false;
                foreach ($routes as $route) {
                    if ($route->uri() === 'api/'.$uri && in_array($method, $route->methods(), true)) {
                        [$class, $name] = explode('@', $route->getActionName());
                        $this->assertTrue(method_exists($class, $name));
                        $found = true;
                    }
                }
                $this->assertTrue($found, $method.' '.$uri.' is not registered');
            }
        }
    }

    public function test_employee_routes_are_registered_without_om_access_keys(): void
    {
        $expected = ['GET employee_option', 'POST dinas_request', 'GET dinas_request', 'GET dinas_request/detail', 'GET dinas_request/file'];
        foreach (['types', 'locations', 'operators', 'hotels', 'companies'] as $lookup) {
            $expected[] = 'GET dinas_request/'.$lookup;
        }
        $map = config('access_routes');
        $routes = app('router')->getRoutes();
        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $map);
            $this->assertNull($map[$key]);
            [$method, $uri] = explode(' ', $key, 2);
            $found = false;
            foreach ($routes as $route) {
                if ($route->uri() === 'api/'.$uri && in_array($method, $route->methods(), true)) {
                    [$class, $name] = explode('@', $route->getActionName());
                    $this->assertTrue(method_exists($class, $name));
                    $found = true;
                }
            }
            $this->assertTrue($found, $key.' is not registered');
        }
    }
}

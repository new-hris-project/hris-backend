<?php

namespace Tests\Feature;

use App\Http\Controllers\DinasEmployeeRequestEditController;
use App\Models\MstDinasRouteTypeModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasNewModel;
use Illuminate\Http\Request;
use Tests\Support\DinasDatabaseTestCase;

class DinasDestinationAdjustmentTest extends DinasDatabaseTestCase
{
    public function test_requester_can_insert_before_return_and_route_origins_follow_previous_destination(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'canceled_at']);
        $this->master('/kota', [['kode' => 'A'], ['kode' => 'B'], ['kode' => 'C']]);
        $trip = $row->leg->dinas;
        $trip->origin_city = 'A';
        $route = new MstDinasRouteTypeModel();
        $route->must_return_to_origin = 1;
        $trip->setRelation('route_type', $route);
        $trip->setRelation('passengers', collect());
        $row->leg->forceFill(['origin_city' => 'A', 'destination_city' => 'B', 'departure_date' => '2027-01-01'])->save();
        $return = new TrnDinasDestinationModel();
        $return->forceFill(['id_dinas' => $trip->id, 'seq' => 2, 'origin_city' => 'B', 'destination_city' => 'A', 'departure_date' => '2027-01-10'])->save();
        $controller = new class($trip) extends DinasEmployeeRequestEditController {
            public function __construct(private TrnDinasNewModel $trip) {}
            protected function edit_trip(mixed $id, callable $change, string $message, bool $requires_reapproval = true): void { $change($this->trip, 'EMP'); }
        };
        $controller->insert_destination(new Request(['id_dinas' => $trip->id, 'origin_city' => 'B', 'destination_city' => 'C', 'departure_date' => '2027-01-05']));
        $legs = TrnDinasDestinationModel::where('id_dinas', $trip->id)->orderBy('seq')->get();
        $this->assertSame(['B', 'C', 'A'], $legs->pluck('destination_city')->all());
        $this->assertSame(['A', 'B', 'C'], $legs->pluck('origin_city')->all());
    }
}

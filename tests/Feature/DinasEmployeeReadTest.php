<?php

namespace Tests\Feature;

use App\Http\Controllers\DinasEmployeeRequestController;
use App\Models\TrnDinasNewModel;
use App\Services\DinasRefusal;
use Tests\TestCase;

class DinasEmployeeReadTest extends TestCase
{
    public function test_employee_detail_only_advertises_actions_exposed_by_employee_routes(): void
    {
        $this->assertSame(['is_requester' => true, 'can_edit' => true], $this->controller()->capabilities());
    }

    public function test_unrelated_employee_cannot_read_another_request(): void
    {
        $this->assertTrue(method_exists(DinasEmployeeRequestController::class, 'employee_trip'));
        $controller = $this->controller();
        $this->expectExceptionCode(404);
        $controller->readAs('OTHER');
    }

    public function test_requester_traveller_and_assigned_approver_can_read(): void
    {
        $this->assertTrue(method_exists(DinasEmployeeRequestController::class, 'employee_trip'));
        $controller = $this->controller();
        foreach (['ACTOR', 'TARGET', 'SUPERIOR'] as $nik) {
            $this->assertSame('TRIP', $controller->readAs($nik)->id);
        }
    }

    private function controller(): DinasEmployeeRequestController
    {
        return new class extends DinasEmployeeRequestController {
            protected function employee_trip(mixed $id): ?TrnDinasNewModel
            {
                $trip = new TrnDinasNewModel();
                $trip->id = 'TRIP';
                $trip->created_by = 'ACTOR';
                $trip->nik = 'TARGET';
                $trip->approver_nik = 'SUPERIOR';

                return $trip;
            }
            public function readAs(string $nik): TrnDinasNewModel { return $this->visible_trip('TRIP', $nik); }
            public function capabilities(): array { return $this->permissions($this->employee_trip('TRIP'), 'ACTOR'); }
            protected function edit_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal { return null; }
            protected function cancel_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal { return null; }
            protected function finish_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal { return null; }
            protected function approval_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal { return null; }
            public function jsonFalse(mixed $param = false, mixed $code = false): never { throw new \RuntimeException('Denied', (int) $code); }
        };
    }
}

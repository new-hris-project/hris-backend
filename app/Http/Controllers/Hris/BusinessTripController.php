<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\BusinessTripAccess;
use Illuminate\Http\Request;

/**
 * Business Trip as in the old HRIS app (the user, 09-12-2026): the data stays in the ESS databases, so the HRIS screens call the old
 * API of this backend (routes/api.php, the controllers Dinas* and ESS*), for the signed-in HRIS user. The call runs here, in the same
 * process: the old route gets the user's employee number as its NIK (ValidateBearerToken / BaseController::getNik read it) and HRIS
 * checks the right first: the key config/access_routes.php asks for, as a menu button of User Group (BusinessTripAccess).
 * Only the routes of the module may be called; a route without a key (null) only when it is in OPEN.
 */
class BusinessTripController extends LegacyModuleController
{
    protected const LABEL = 'Business trip';

    protected const CODE = 'BUSINESS_TRIP';

    /** routes every Business Trip screen may read (lookups without their own key in the old app) */
    protected const OPEN = [
        'GET dinas_request/types', 'GET dinas_request/locations', 'GET dinas_request/operators', 'GET dinas_request/hotels', 'GET dinas_request/companies',
        'GET dinas_notification', 'PATCH dinas_notification/read',
    ];

    /** lookups of the masters, read by any Business Trip menu (a hotel needs the city, a transport location its location type, ...) */
    protected const LOOKUP = ['GET kota', 'GET provinsi', 'GET lokasi', 'GET ess_medical_type', 'GET ess_transport_location_type', 'GET ess_transport_type', 'GET ess_hotel_stars', 'GET ess_dinas_room_type'];

    protected function rights(): \App\Services\Hris\LegacyModuleAccess
    {
        return app(BusinessTripAccess::class);
    }

    /**
     * The employees a Business Trip screen may pick (Special Access, Golden Ticket, a request for someone): employee number and
     * name only, within the user's data scope, at most 30.
     */
    public function employees(Request $request, BusinessTripAccess $rights, \App\Services\Hris\EmployeeScope $scope)
    {
        $user = $this->user($request);
        if (! $rights->opensModule($user)) {
            $this->allow($request, BusinessTripAccess::REQUEST, BusinessTripAccess::MENUS);
        }
        $q = trim((string) $request->query('search', ''));
        // nik=a,b,c: the names of employee numbers already saved (a list shows "Name (NIK)")
        $niks = array_slice(array_values(array_filter(array_map('trim', explode(',', (string) $request->query('nik', ''))))), 0, 100);
        $rows = $scope->employees($user)
            ->when($niks !== [], fn ($w) => $w->whereIn('employees.employee_no', $niks))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('employees.employee_no', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('employees.full_name', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->orderBy('employees.full_name')->limit($niks !== [] ? 100 : 30)->get(['employees.employee_no', 'employees.full_name', 'employees.employment_status']);

        return $this->ok($rows->map(fn ($r) => ['nik' => $r->employee_no, 'nama' => $r->full_name, 'status' => $r->employment_status])->all());
    }
}

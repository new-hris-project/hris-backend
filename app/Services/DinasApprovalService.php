<?php

// Keep in sync with api-employee-self-service/app/Services/DinasApprovalService.php

namespace App\Services;

use App\Models\Compat\BiodataModel;
use App\Models\TrnDinasNewApprovalModel;
use App\Models\TrnDinasNewModel;
use Carbon\Carbon;

// Approval history (rule A6) and the re-approval round (A5) of the new dinas flow. Call inside a transaction on the trip's connection.
class DinasApprovalService
{
    public function log(TrnDinasNewModel $trip, string $step, string $action, string $by, ?string $reason = null, bool $auto = false): void
    {
        $row = new TrnDinasNewApprovalModel();
        $row->id_dinas = $trip->id;
        $row->revision = $trip->revision;
        $row->step = $step;
        $row->action = $action;
        $row->reason = $reason;
        $row->is_auto = $auto ? 1 : 0;
        $row->created_at = Carbon::now();
        $row->created_by = $by;
        $row->save();
        $trip->unsetRelation('approvals');
    }

    /**
     * A requester edit after approval sends the trip back to Pending Superior with revision + 1.
     */
    public function reset_for_reapproval(TrnDinasNewModel $trip, string $requester): void
    {
        (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
        if (! $trip->approved_at) {
            return;
        }

        $golden = app(GoldenTicketService::class);
        // Re-approval belongs to the one who requested the trip, whoever made the edit. The first approval stays in the approval log.
        if ($trip->kode_candidate === null && ! $golden->has_ticket((string) $trip->nik, 'dinas')) {
            $approvers = app(DinasApproverService::class);
            $superior = $approvers->requester_superior(BiodataModel::where('nik', $trip->created_by)->first());
            if (! $superior || $superior === $trip->created_by) {
                throw DinasRefusal::key('a_different_superior_must_approve_this_change');
            }
            $trip->approver_nik = $superior;
        }


        $now = Carbon::now();
        $trip->revision = $trip->revision + 1;
        $trip->approved_at = null;
        $trip->approved_by = null;
        $trip->approved_final_at = null;
        $trip->approved_final_by = null;
        $trip->updated_at = $now;
        $trip->updated_by = $requester;

        if (! $golden->auto_approve($trip, $requester)) {
            if (! $trip->approver_nik) {
                $trip->approver_nik = app(DinasApproverService::class)->resolve_for_trip(
                    (int) ($trip->employee_travels ?? 1), (string) $trip->nik, $requester,
                );
            }
            $trip->save();
        }
    }
}

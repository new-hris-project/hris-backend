<?php

// Keep in sync with api-employee-self-service/app/Services/ApprovalEmailService.php

namespace App\Services;

use RuntimeException;

use App\Mail\ApprovalRequestEmail;
use App\Models\Compat\BiodataModel; // full-api: the employee (name, email) from hris_api, not mst_biodata
use App\Models\TrnApprovalEmailTokenModel;
use App\Models\TrnDinasCancellationModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasRescheduleRequestModel;
use App\Support\AfterResponse;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Emails the current approver of a request with one-tap Approve / Reject links (design: docs/superpowers/specs/
 * 2026-11-03-approval-request-email-design.md). Call AFTER the request's transaction committed. Never throws: a failed email
 * must not break the submit. Opening a link is handled by ApprovalLinkService.
 */
class ApprovalEmailService
{
    protected function trip_for_email(string $id): ?TrnDinasNewModel
    {
        return TrnDinasNewModel::find($id);
    }

    public const DINAS = 'dinas';

    public const DINAS_CANCELLATION = 'dinas_cancellation';
    public const DINAS_RESCHEDULE = 'dinas_reschedule';

    public function send_dinas_reschedule(int $id): void
    {
        try {
            $request = TrnDinasRescheduleRequestModel::find($id);
            if ($request && $request->status === 'waiting_superior' && $request->approver_nik && $request->approver_nik !== $request->created_by) {
                app(DinasNotificationService::class)->approval_requested((string) $request->id_dinas, $request->approver_nik, 'Trip reschedule needs approval',
                    ($this->name($request->created_by) ?? 'Someone').' asks to reschedule a ticket of business trip '.$request->id_dinas.'. It needs your approval.');
                $this->send(self::DINAS_RESCHEDULE, (string) $id, 'reschedule', 1, $request->approver_nik);
            }
        } catch (Throwable $e) {
            Log::error('Reschedule approval email failed', ['id' => $id, 'error' => $e->getMessage()]);
        }
    }

    /** Step 1 (superior) of a new dinas trip, for its current revision. Nothing is sent when the trip no longer waits for that approver (rule A3, decided, canceled). */
    public function send_dinas_superior(string $trip_id): void
    {
        try {
            $trip = $this->trip_for_email($trip_id);
            if (! $trip || $trip->kode_candidate !== null || ! $trip->approver_nik || (new DinasSuperiorDecisionService())->refusal($trip, $trip->approver_nik) !== null) {
                return;
            }
            // Push first: it does not depend on a valid email address, and a failed email must not stop it.
            app(DinasNotificationService::class)->approval_requested($trip->id, $trip->approver_nik, 'Business trip needs approval',
                ($this->name($trip->created_by) ?? 'Someone').' submitted business trip '.$trip->id.'. It needs your approval.');
            $this->send(self::DINAS, $trip->id, 'superior', (int) $trip->revision, $trip->approver_nik);
        } catch (Throwable $e) {
            Log::error("Approval email not sent: {$e->getMessage()}", ['dinas' => $trip_id]);
        }
    }

    /** The superior's decision on a dinas cancellation request. */
    public function send_dinas_cancellation(int $cancellation_id): void
    {
        try {
            $request = TrnDinasCancellationModel::find($cancellation_id);
            if (! $request || $request->status !== 'pending') {
                return;
            }
            if ($request->approver_nik) {
                app(DinasNotificationService::class)->approval_requested((string) $request->id_dinas, $request->approver_nik, 'Trip cancellation needs approval',
                    ($this->name($request->requested_by) ?? 'Someone').' asks to cancel business trip '.$request->id_dinas.'. It needs your approval.');
            }
            $this->send(self::DINAS_CANCELLATION, (string) $request->id, 'cancellation', (int) $request->revision, $request->approver_nik);
        } catch (Throwable $e) {
            Log::error("Approval email not sent: {$e->getMessage()}", ['cancellation' => $cancellation_id]);
        }
    }

    /** [subject, one-line body, details] of a request, for the email and the reject page; null when it does not exist. */
    public function describe(string $type, string $id): ?array
    {
        if ($type === self::DINAS_RESCHEDULE) {
            $request = TrnDinasRescheduleRequestModel::find($id);
            $trip = $request ? TrnDinasNewModel::find($request->id_dinas) : null;
            if (! $request || ! $trip) {
                return null;
            }
            $oldDates = array_intersect_key($request->original_values, $request->requested_values);

            return ['Approval needed: Business Trip Reschedule', 'A ticket reschedule needs your approval.',
                $this->clean($this->trip_details($trip) + ['Reason' => $request->reason, 'Original dates' => implode(' / ', $oldDates), 'Requested dates' => implode(' / ', $request->requested_values)])];
        }
        if ($type === self::DINAS_CANCELLATION) {
            $request = TrnDinasCancellationModel::find($id);
            $trip = $request ? TrnDinasNewModel::find($request->id_dinas) : null;
            if (! $request || ! $trip) {
                return null;
            }
            $requester = $this->name($request->requested_by);
            $details = ['Requester' => $requester] + $this->trip_details($trip) + ['Cancellation Reason' => trim((string) $request->requested_reason)];

            return ['Approval needed: Business Trip Cancellation', "**{$requester}** asks to cancel a **business trip**. It needs your approval.", $this->clean($details)];
        }

        $trip = TrnDinasNewModel::find($id);
        if (! $trip) {
            return null;
        }
        $requester = $this->name($trip->created_by);
        $employee = $this->name($trip->nik);
        $body = $trip->created_by === $trip->nik || $employee === null
            ? "**{$requester}** submitted a **business trip** request. It needs your approval."
            : "**{$requester}** submitted a **business trip** request for **{$employee}**. It needs your approval.";

        return ['Approval needed: Business Trip', $body, $this->clean(['Requester' => $requester] + $this->trip_details($trip))];
    }

    /** The email goes out after the answer to the screen (AfterResponse): the one who submits does not wait for the mail server. */
    private function send(string $type, string $id, string $step, int $revision, string $nik): void
    {
        AfterResponse::run(function () use ($type, $id, $step, $revision, $nik): void {
            try {
                $this->deliver($type, $id, $step, $revision, $nik);
            } catch (Throwable $e) {
                Log::error("Approval email not sent: {$e->getMessage()}", ['type' => $type, 'id' => $id]);
            }
        });
    }

    private function deliver(string $type, string $id, string $step, int $revision, string $nik): void
    {
        $recipient = BiodataModel::where('nik', $nik)->first(['nik', 'nama', 'email_kantor', 'email_pribadi']);
        $address = trim((string) ($recipient?->email_kantor ?: $recipient?->email_pribadi));
        if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
            Log::warning('Approval email skipped, no valid email in mst_biodata', ['type' => $type, 'id' => $id, 'nik' => $nik]);

            return;
        }
        if (! $described = $this->describe($type, $id)) {
            return;
        }
        [$subject, $body, $details] = $described;

        $expires = Carbon::now()->addHours(max(1, (int) config('ess.approval_link_ttl_hours', 72)));
        $links = $this->issue($type, $id, $step, $revision, $nik, $expires);

        Mail::to($address)->send(new ApprovalRequestEmail(
            $subject, $body, $recipient->nama, $details, $links['approve'], $links['reject'],
            config('ess.hris_web_url') ?: null, $expires->format('j M Y H:i'),
        ));
    }

    /** One token row per button (only the hash is stored). Returns action => link. */
    private function issue(string $type, string $id, string $step, int $revision, string $nik, Carbon $expires): array
    {
        if (! filter_var(config('ess.approval_link_base'), FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Configure ESS_APPROVAL_LINK_BASE with the ESS application URL');
        }
        $links = [];
        foreach (['approve', 'reject'] as $action) {
            $token = Str::random(48);
            (new TrnApprovalEmailTokenModel())->forceFill([
                'token_hash' => TrnApprovalEmailTokenModel::hash_token($token),
                'approver_nik' => $nik,
                'request_type' => $type,
                'request_id' => $id,
                'step' => $step,
                'revision' => $revision,
                'action' => $action,
                'expires_at' => $expires,
            ])->save();
            $links[$action] = rtrim((string) config('ess.approval_link_base'), '/').'/approval/'.$token;
        }

        return $links;
    }

    private function trip_details(TrnDinasNewModel $trip): array
    {
        $trip->loadMissing(['request_type', 'trip_type', 'origin_kota', 'destinations.destination_kota']);
        $cities = $trip->destinations->sortBy('seq')->map(fn (mixed $leg): mixed => $leg->destination_kota?->nama)->filter()->all();
        $route = $cities ? trim(($trip->origin_kota?->nama ?? '').' > '.implode(' > ', $cities), ' >') : null;
        $start = Carbon::parse($trip->start_date)->format('j M Y');
        $end = Carbon::parse($trip->end_date)->format('j M Y');

        return [
            'Employee' => $this->name($trip->nik),
            'Type' => $trip->request_type?->nama ?? $trip->trip_type?->nama,
            'Date' => $start === $end ? $start : "$start - $end",
            'Route' => $route,
            'Purpose' => trim((string) $trip->purpose),
        ];
    }

    private function name(?string $nik): ?string
    {
        return $nik ? BiodataModel::where('nik', $nik)->value('nama') : null;
    }

    private function clean(array $details): array
    {
        return array_filter($details, fn (mixed $value): mixed => $value !== null && $value !== '');
    }
}

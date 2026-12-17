<?php

namespace App\Services;

use App\Services\Hris\EssOnBehalf;
use App\Support\AfterResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the employee that Medical Process approved, rejected or revised their claim (the user, 17-12-2026). The texts, the inbox, the
 * push and the email belong to the ESS side (api-ess hris/medical_decided), as for the superior's decision. Call it after the claim is
 * saved: it runs after the answer to the screen and never breaks the decision; a failure is only logged.
 */
class MedicalDecisionNotice
{
    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REVISED = 'revised';

    public static function send(string $id, string $event, string $by): void
    {
        AfterResponse::run(function () use ($id, $event, $by): void {
            try {
                [$status, $answer] = app(EssOnBehalf::class)->call('POST', 'medical_decided', '', [], ['id' => $id, 'event' => $event, 'by' => $by]);
                if ($status !== 200) {
                    Log::error('Medical notification refused', ['id' => $id, 'event' => $event, 'message' => $answer['message'] ?? $status]);
                }
            } catch (Throwable $e) {
                Log::error('Medical notification not sent: '.$e->getMessage(), ['id' => $id, 'event' => $event]);
            }
        });
    }
}

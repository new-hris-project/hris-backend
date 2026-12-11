<?php

namespace App\Services\Hris\Transactions;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\EssOnBehalf;
use App\Services\Hris\LeaveService;
use Illuminate\Support\Facades\DB;

/**
 * Adds days to the annual leave entitlement of one year, or takes days away (the user, 11-12-2026). The balances are those of
 * ESS (trn_plafon_cuti): Post adds the days to the column penyesuaian of the employee's entitlement of that year through
 * POST hris/leave_adjust, Unpost sends the opposite. There is no check of the balance: any employee may be adjusted and the
 * balance may go below zero (the user). The year must have an entitlement in ESS (Annual Leave Posting).
 * An adjustment posted before 11-12-2026 went to the HRIS leave entries; its Unpost still reverses that entry.
 */
class LeaveAdjustModule extends Module
{
    public function problems(array $data, object $employee, ?int $id): array
    {
        $adj = trim((string) ($data['adj'] ?? ''));

        return match (true) {
            ! preg_match('/^-?\d{1,3}$/', $adj) => ['adj' => 'Use whole days, at most 999 (minus takes days away).'],
            (int) $adj === 0 => ['adj' => 'The adjustment cannot be 0.'],
            default => $this->noEntitlement($employee, (int) $data['tahun']),
        };
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        $undo = ['ess' => ['nik' => (string) $employee->employee_no, 'year' => (int) $data['tahun'], 'days' => (int) $data['adj']]];
        $this->send($undo['ess'], 1);
        // ESS is another database: when HRIS cannot save the posting after all, the days are taken back there too
        DB::connection('hris')->afterRollBack(fn () => $this->send($undo['ess'], -1, false));

        return $undo;
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        if (isset($undo['entry'])) {
            // posted before 11-12-2026, into the HRIS leave entries
            app(LeaveService::class)->reverse($user, $undo['entry']);

            return;
        }
        $this->send($undo['ess'], -1);
        DB::connection('hris')->afterRollBack(fn () => $this->send($undo['ess'], 1, false));
    }

    /** The year has no entitlement in ESS yet: Post would be refused there. */
    private function noEntitlement(object $employee, int $year): array
    {
        $ess = app(EssOnBehalf::class);
        [$status, $json] = $ess->call('POST', 'leave_balances', '', [], ['year' => $year, 'nik' => [(string) $employee->employee_no]]);
        if ($status !== 200) {
            throw new HrisStop(502, 'ESS_LEAVE', (string) ($json['message'] ?? 'ESS did not give the leave balances.'));
        }

        return empty($json['data']) ? ['tahun' => "No leave entitlement for $year in ESS yet: run Annual Leave Posting for this employee first."] : [];
    }

    /** Adds [sign] × days in ESS; a refusal stops the posting (or, when [stop] is false, after a rollback, is only logged). */
    private function send(array $ess, int $sign, bool $stop = true): void
    {
        try {
            [$status, $json] = app(EssOnBehalf::class)->call('POST', 'leave_adjust', '', [], ['nik' => $ess['nik'], 'year' => $ess['year'], 'days' => $sign * $ess['days']]);
        } catch (HrisStop $e) {
            if ($stop) {
                throw $e;
            }
            $status = 502;
            $json = ['message' => $e->getMessage()];
        }
        if ($status === 200) {
            return;
        }
        $message = is_string($json['message'] ?? null) ? $json['message'] : 'ESS refused the leave adjustment.';
        if ($stop) {
            throw new HrisStop(422, 'ESS_LEAVE', $message);
        }
        \Log::error('Leave adjustment: HRIS rolled back but ESS kept '.($sign * $ess['days']).' day(s) for '.$ess['nik'].' '.$ess['year'].': '.$message);
    }
}

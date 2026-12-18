<?php

namespace App\Services\Hris\Bridge;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One run of the four ESS pulls (leave, permits, attendance corrections, medical claims), as hris:ess-pull has always done.
 * Used by the 5-minute job (HrisEssPull) and by the "Take from ESS" button of Schedule Leave & Absence and ESS Medical Claims
 * (the user, 18-12-2026: the same process, without waiting for the job). One lock for both, so a click while the job runs never
 * takes a request twice. The lock is in the file cache: all applications are on one server (CATATAN no. 22).
 */
class EssPullRunner
{
    public const LOCK = 'hris-ess-pull';

    /** the four pulls in the order of the job, with the label the job prints */
    public const KINDS = ['leave' => 'Leave', 'permits' => 'Permits', 'attendance' => 'Attendance corrections', 'medical' => 'Medical claims'];

    public function __construct(private EssLeavePull $leave, private EssPermitPull $permits, private EssAttendancePull $attendance, private EssMedicalPull $medical)
    {
    }

    /**
     * Runs the four pulls once. $wait: seconds to wait for a run that is going on (0 = do not wait).
     * null = another run holds the lock. Otherwise per kind {taken, reversed, errors} and, when that kind could not be read at all,
     * failed (the class and code, as the job prints) and message (for the screen). One kind that fails does not stop the others.
     *
     * @return array<string, array{taken:int, reversed:int, errors:int, failed?:string, message?:string}>|null
     */
    public function run(int $limit = 200, int $wait = 0): ?array
    {
        $lock = Cache::store('file')->lock(self::LOCK, 600);
        try {
            $got = $wait > 0 ? $lock->block($wait) : $lock->get();
        } catch (LockTimeoutException) {
            $got = false;
        }
        if (! $got) {
            return null;
        }
        try {
            $out = [];
            foreach (['leave' => $this->leave, 'permits' => $this->permits, 'attendance' => $this->attendance, 'medical' => $this->medical] as $kind => $pull) {
                try {
                    $out[$kind] = $pull->run($limit);
                } catch (Throwable $e) {
                    $out[$kind] = ['taken' => 0, 'reversed' => 0, 'errors' => 1, 'failed' => class_basename($e).' '.$e->getCode(),
                        'message' => mb_substr($e->getMessage(), 0, 300)];
                }
            }

            return $out;
        } finally {
            $lock->release();
        }
    }
}

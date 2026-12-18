<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Takes what was approved in ESS into HRIS (leave, permits, attendance corrections, medical claims), automatically every
 * N minutes and by the button "Take from ESS" of Schedule Leave & Absence (tracker U-20, the user 18-12-2026).
 * N is the setting essPull {minutes} (Settings › values, menu Schedule Leave & Absence; default 15, 0 = automatic off).
 * One run at a time (a database lock); the last runs are kept in the setting essPullLog, counts only, for the screen.
 */
class PullFromEss
{
    public const SETTING = 'essPull';

    public const LOG = 'essPullLog';

    public const DEFAULT_MINUTES = 15;

    public const MAX_MINUTES = 1440;

    private const KEEP = 30;

    private const LOCK = 'hris_ess_pull';

    public function __construct(private EssLeavePull $leave, private EssPermitPull $permits, private EssAttendancePull $attendance,
        private EssMedicalPull $medical, private ModuleStore $store) {}

    /** The interval of the automatic run in minutes; 0 = off. */
    public function minutes(): int
    {
        $v = $this->store->setting(self::SETTING);

        return is_array($v) && isset($v['minutes']) && is_numeric($v['minutes']) ? max(0, min(self::MAX_MINUTES, (int) $v['minutes'])) : self::DEFAULT_MINUTES;
    }

    /** The last runs, newest first. */
    public function runs(): array
    {
        $r = $this->store->query('_setting')->where('record_key', self::LOG)->first();
        $v = $r ? ($this->store->fields($r)['value'] ?? []) : [];

        return is_array($v) ? array_values($v) : [];
    }

    /** When the automatic run is due next (null: off). */
    public function nextAt(): ?string
    {
        $m = $this->minutes();
        if ($m === 0 || ! config('hris_ess.enabled')) {
            return null;
        }
        $last = $this->runs()[0]['at'] ?? null;

        return $last === null ? HrisTime::now() : CarbonImmutable::parse($last, 'UTC')->addMinutes($m)->format('Y-m-d H:i:s.v');
    }

    public function due(): bool
    {
        $next = $this->nextAt();

        // a few seconds early still counts, so a run every minute does not slip by one minute each time
        return $next !== null && CarbonImmutable::parse($next, 'UTC')->subSeconds(10) <= CarbonImmutable::now('UTC');
    }

    /**
     * One run. $by: Automatic, Button or Command.
     *
     * @return array{ran: bool, busy?: bool, message: string, taken?: int, reversed?: int, errors?: int, kinds?: array}
     */
    public function run(string $by, ?object $user = null, int $limit = 200): array
    {
        if (! config('hris_ess.enabled')) {
            return ['ran' => false, 'message' => 'ESS is off (HRIS_ESS). Nothing was done.'];
        }
        if (! $this->lock()) {
            return ['ran' => false, 'busy' => true, 'message' => 'A run from ESS is going on now. Try again in a minute.'];
        }
        try {
            $out = ['taken' => 0, 'reversed' => 0, 'errors' => 0, 'kinds' => []];
            foreach (['Leave' => $this->leave, 'Permits' => $this->permits, 'Attendance corrections' => $this->attendance, 'Medical claims' => $this->medical] as $what => $p) {
                // one kind that cannot be read (ESS not reached, a table missing) does not stop the others
                try {
                    $r = $p->run($limit);
                } catch (\Throwable $e) {
                    $out['errors']++;
                    $out['kinds'][$what] = ['failed' => class_basename($e).' '.$e->getCode()];

                    continue;
                }
                $out['kinds'][$what] = ['taken' => (int) $r['taken'], 'reversed' => (int) $r['reversed'], 'errors' => (int) $r['errors']];
                foreach (['taken', 'reversed', 'errors'] as $k) {
                    $out[$k] += (int) $r[$k];
                }
            }
            $entry = ['at' => HrisTime::now(), 'by' => $by, 'user' => $user->user_id ?? null] + $out;
            $this->log($entry, $user);

            return ['ran' => true, 'message' => "Taken: {$out['taken']}, reversed: {$out['reversed']}, with a problem: {$out['errors']}."] + $entry;
        } finally {
            $this->unlock();
        }
    }

    private function log(array $entry, ?object $user): void
    {
        $db = DB::connection('hris');
        $db->transaction(function () use ($db, $entry, $user) {
            $old = $this->store->query('_setting')->where('record_key', self::LOG)->lockForUpdate()->first();
            $runs = array_slice(array_merge([$entry], $old ? ($this->store->fields($old)['value'] ?? []) : []), 0, self::KEEP);
            // counts only, so the data part (not encrypted) is enough
            $cols = $this->store->columns('_setting', self::LOG, ['value' => $runs]);
            if ($old) {
                $db->table('module_records')->where('id', $old->id)->update($cols + ['version' => $old->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id ?? null]);
            } else {
                $db->table('module_records')->insertOrIgnore($cols + ['collection' => '_setting', 'record_key' => self::LOG, 'status' => 'Active', 'created_at' => HrisTime::now(), 'created_by' => $user->id ?? null]);
            }
        });
    }

    private function mysql(): bool
    {
        return in_array(DB::connection('hris')->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function lock(): bool
    {
        return ! $this->mysql() || (int) DB::connection('hris')->selectOne('SELECT GET_LOCK(?, 0) AS l', [self::LOCK])->l === 1;
    }

    private function unlock(): void
    {
        if ($this->mysql()) {
            DB::connection('hris')->selectOne('SELECT RELEASE_LOCK(?) AS l', [self::LOCK]);
        }
    }
}

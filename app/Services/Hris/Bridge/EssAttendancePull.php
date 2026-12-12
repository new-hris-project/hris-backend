<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * An attendance correction approved by HR in ESS replaces the time in and out of that day in HRIS (the user, 05-12-2026).
 * - Final: approved by HR (approved_hrd_at), not rejected or canceled. A time out before the time in is the next day (a night shift).
 * - The day before the correction is kept in the data of the day, so a cancel in ESS after it was taken puts it back.
 * - A day locked by a posted payroll is not changed: the correction waits with the reason in ess_links.
 * Nothing is written to ESS; ESS is read through its API (EssPullSource, full-api 12-12-2026).
 */
class EssAttendancePull
{
    public const SOURCE = 'trn_attendance';

    private const SYSTEM_USER = 'hris_ess.user';

    public function __construct(private EssPullSource $source)
    {
    }

    /** @return array{taken:int, reversed:int, errors:int} */
    public function run(int $limit = 200): array
    {
        if (! config('hris_ess.enabled')) {
            throw new RuntimeException('ESS is off (HRIS_ESS).');
        }
        $user = DB::connection('hris')->table('users')->where('user_id', (string) config(self::SYSTEM_USER))->where('status', 'Active')->value('id');
        if (! $user) {
            throw new RuntimeException('HRIS_ESS_USER is not an active HRIS user.');
        }
        $out = ['taken' => 0, 'reversed' => 0, 'errors' => 0];
        $done = $this->links()->where('state', '!=', 'error')->distinct()->pluck('source_id')->all();
        foreach ($this->source->final('attendance', (string) config('hris_ess.from'), $done, $limit)['rows'] ?? [] as $r) {
            $this->take((object) $r, (int) $user) ? $out['taken']++ : $out['errors']++;
        }
        $taken = $this->links()->where('state', 'posted')->pluck('source_id')->all();
        foreach ($this->source->gone('attendance', $taken, $limit) as $r) {
            $this->reverse((object) $r, (int) $user) ? $out['reversed']++ : $out['errors']++;
        }

        return $out;
    }

    private function take(object $r, int $user): bool
    {
        try {
            DB::connection('hris')->transaction(function () use ($r, $user) {
                $employee = DB::connection('hris')->table('employees')->where('employee_no', (string) $r->nik)->lockForUpdate()->value('id')
                    ?? throw new RuntimeException('The employee '.$r->nik.' is not in HRIS.');
                $date = substr((string) $r->date, 0, 10);
                $old = $this->day($employee, $date);
                $in = $r->time_in ? $date.' '.substr((string) $r->time_in, 0, 8) : null;
                $outAt = $r->time_out ? $date.' '.substr((string) $r->time_out, 0, 8) : null;
                if ($in && $outAt && $outAt < $in) {
                    $outAt = date('Y-m-d H:i:s', strtotime($outAt.' +1 day'));
                }
                $data = ($old && $old->data ? json_decode($old->data, true) : []) ?: [];
                // what the day was before ESS, once: a second correction of the same day keeps the first "before"
                $data['ess'] = ['correction' => (int) $r->id, 'before' => $data['ess']['before'] ?? ($old ? ['status_code' => $old->status_code, 'time_in' => $old->time_in,
                    'time_out' => $old->time_out, 'work_minutes' => $old->work_minutes] : null)];
                $this->write($employee, $date, $old, ['status_code' => 'Present', 'time_in' => $in, 'time_out' => $outAt,
                    'work_minutes' => $in && $outAt ? intdiv(strtotime($outAt) - strtotime($in), 60) : null, 'data' => json_encode($data)], $user);
                $this->link((int) $r->id, 'posted', null);
            });

            return true;
        } catch (Throwable $e) {
            $this->link((int) $r->id, 'error', mb_substr($e->getMessage(), 0, 1000));

            return false;
        }
    }

    /** $r = {id, nik, date} of the correction canceled or rejected in ESS */
    private function reverse(object $r, int $user): bool
    {
        $id = (int) $r->id;
        try {
            DB::connection('hris')->transaction(function () use ($r, $id, $user) {
                $employee = DB::connection('hris')->table('employees')->where('employee_no', (string) $r->nik)->lockForUpdate()->value('id');
                $date = substr((string) $r->date, 0, 10);
                $old = $this->day($employee, $date);
                $data = ($old && $old->data ? json_decode($old->data, true) : []) ?: [];
                // only when this correction is still the one on the day
                if ($old && (int) ($data['ess']['correction'] ?? 0) === $id) {
                    $before = $data['ess']['before'] ?? null;
                    unset($data['ess']);
                    $this->write($employee, $date, $old, ($before ?? ['status_code' => null, 'time_in' => null, 'time_out' => null, 'work_minutes' => null])
                        + ['data' => $data ? json_encode($data) : null], $user);
                }
                $this->link($id, 'reversed', null);
            });

            return true;
        } catch (Throwable $e) {
            $this->links()->where('source_id', $id)->update(['message' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => HrisTime::now()]);

            return false;
        }
    }

    private function day(int $employee, string $date): ?object
    {
        return DB::connection('hris')->table('attendance_days')->where('employee_id', $employee)->where('work_date', $date)->lockForUpdate()->first();
    }

    private function write(int $employee, string $date, ?object $old, array $values, int $user): void
    {
        if ($old && $old->is_locked) {
            throw new RuntimeException("The attendance of $date is locked by a posted payroll.");
        }
        if ($old) {
            DB::connection('hris')->table('attendance_days')->where('id', $old->id)->update($values + ['version' => $old->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user]);
        } else {
            DB::connection('hris')->table('attendance_days')->insert($values + ['employee_id' => $employee, 'work_date' => $date, 'created_at' => HrisTime::now(), 'created_by' => $user]);
        }
    }

    private function links()
    {
        return DB::connection('hris')->table('ess_links')->where('source', self::SOURCE);
    }

    private function link(int $id, string $state, ?string $message): void
    {
        DB::connection('hris')->table('ess_links')->updateOrInsert(['source' => self::SOURCE, 'source_id' => $id, 'part' => 1],
            ['transaction_id' => null, 'state' => $state, 'message' => $message, 'created_at' => HrisTime::now(), 'updated_at' => HrisTime::now()]);
    }
}

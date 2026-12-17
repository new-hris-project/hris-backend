<?php

namespace App\Services\Hris\TimeManagement;

use App\Services\Hris\HrisTime;
use App\Services\Hris\SchemaService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The attendance status of employees per day (the user, 11-12-2026): ESS + HRIS, the shift as ESS keeps it.
 * - Shift of a day: the ESS row of the employee (trn_shift, the latest start that covers the day), otherwise the shift of the
 *   physical location (mst_shift_assignment); its hours of the weekday (mst_shift_detail, no hours = day off).
 * - Status, first found: the ESS daily activity (trn_activity: Hadir, Terlambat, Dinas ...), a posted Schedule Leave & Absence
 *   of HRIS (its type), the HRIS attendance (taps upload, ESS corrections) = the present activity of ESS, a holiday (master or Mass Leave of ESS), a day off;
 *   a work day with nothing = Absent. A day after today has no status yet.
 * The status codes are the ESS Activity master, the leave types of Schedule Leave & Absence and three of the system.
 * full-api (Evan team, 12-12-2026): the ESS data comes from the ESS API (EssTimeData), not from the ESS databases.
 */
class AttendanceStatus
{
    public const ABSENT = 'ABSENT';

    public const OFF = 'OFF';

    public const HOLIDAY = 'HOLIDAY';

    /** the group of the codes of the ESS attendance code master (Activity: WFH, Izin ...); a day of ESS has its code (UAT 14-12-2026) */
    public const ESS_SOURCE = 'ESS attendance code';

    private const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    private ?array $codes = null;

    private ?array $shifts = null;

    /** the reason the ESS data could not be read (the report still shows the HRIS data) */
    public ?string $essError = null;

    public function __construct(private SchemaService $schema, private EssTimeData $ess)
    {
    }

    /** @return array<string, array{code:string, name:string, source:string}> every status a day can have */
    public function codes(): array
    {
        if ($this->codes !== null) {
            return $this->codes;
        }
        $out = [];
        try {
            foreach ($this->ess->masters()['activities'] ?? [] as $a) {
                $out[(string) $a['kode']] = ['code' => (string) $a['kode'], 'name' => trim((string) $a['nama']), 'source' => self::ESS_SOURCE];
            }
        } catch (Throwable $e) {
            $this->essError = 'The ESS Activity master could not be read.';
        }
        foreach ($this->leaveTypes() as $t) {
            $out[$t] = ['code' => $t, 'name' => $t, 'source' => 'Schedule Leave & Absence'];
        }
        $out[self::ABSENT] = ['code' => self::ABSENT, 'name' => 'Absent (no attendance on a work day)', 'source' => 'System'];
        $out[self::OFF] = ['code' => self::OFF, 'name' => 'Day Off (no shift hours)', 'source' => 'System'];
        $out[self::HOLIDAY] = ['code' => self::HOLIDAY, 'name' => 'Holiday', 'source' => 'System'];

        return $this->codes = $out;
    }

    /** @return array<string, array{code:string, name:string, source:string}> only the codes of the ESS attendance code master (empty when ESS cannot be read) */
    public function essCodes(): array
    {
        return array_filter($this->codes(), fn ($c) => $c['source'] === self::ESS_SOURCE);
    }

    /** @return string[] */
    private function leaveTypes(): array
    {
        return (array) ($this->schema->transaction('/leave_schedule')['fields']['jenis']['options'] ?? []);
    }

    /** the activity of ESS that means present (Activity: Present), for the HRIS taps */
    private function presentCode(): ?string
    {
        static $code = false;
        if ($code === false) {
            try {
                $code = null;
                foreach ($this->ess->masters()['activities'] ?? [] as $a) {
                    if (! empty($a['is_present'])) {
                        $code = (string) $a['kode'];
                        break;
                    }
                }
            } catch (Throwable) {
                $code = null;
            }
        }

        return $code === null ? null : (string) $code;
    }

    /** @return array<string, array{code:string, name:string, days:array<string, array{0:?string, 1:?string}>}> the ESS shifts with their weekly hours */
    public function shifts(): array
    {
        if ($this->shifts !== null) {
            return $this->shifts;
        }
        $out = [];
        try {
            foreach ($this->ess->masters()['shifts'] ?? [] as $s) {
                $out[(string) $s['kode']] = ['code' => (string) $s['kode'], 'name' => (string) $s['nama'], 'days' => []];
                foreach ($s['days'] ?? [] as $d) {
                    $out[(string) $s['kode']]['days'][(string) $d['hari']] = [self::hm($d['waktu_masuk'] ?? null), self::hm($d['waktu_keluar'] ?? null)];
                }
            }
        } catch (Throwable $e) {
            $this->essError = 'The ESS shifts could not be read.';
        }

        return $this->shifts = $out;
    }

    /**
     * The days of the employees from $from to $to.
     *
     * @param  array<int, object>  $employees  id, employee_no, company_code (for Mass Leave), physical_location_code, join_date, resign_date
     * @return array<int, array<string, array<string, mixed>>> employee id => date => day
     */
    public function days(array $employees, string $from, string $to): array
    {
        if (! $employees) {
            return [];
        }
        $byNo = [];
        foreach ($employees as $e) {
            $byNo[(string) $e->employee_no] = (int) $e->id;
        }
        $nos = array_keys($byNo);
        $ids = array_values($byNo);
        $shifts = $this->shifts();
        $codes = $this->codes();
        $present = $this->presentCode();
        $today = HrisTime::today();

        $own = [];
        $byLocation = [];
        $activity = [];
        $mass = [];
        try {
            foreach (array_chunk($nos, 500) as $part) {
                $rows = $this->ess->rows($part, $from, $to);
                foreach ($rows['shifts'] ?? [] as $r) {
                    $own[(string) $r['nik']][] = [(string) $r['kode_shift'], $r['tanggal_awal'] ? substr((string) $r['tanggal_awal'], 0, 10) : null, $r['tanggal_akhir'] ? substr((string) $r['tanggal_akhir'], 0, 10) : null];
                }
                // Mass Leave of ESS (17-12-2026): a holiday of every employee of a company + location, except its exception employees
                foreach ($rows['mass_leave'] ?? [] as $r) {
                    $mass[$r['kode_perusahaan'].'|'.$r['kode_lokasi']][substr((string) $r['tanggal'], 0, 10)] = [(string) $r['nama'], array_map('strval', $r['exception'] ?? [])];
                }
                foreach ($rows['activities'] ?? [] as $r) {
                    $activity[(string) $r['nik']][substr((string) $r['date'], 0, 10)] = (object) $r;
                }
            }
            foreach ($this->ess->masters()['shift_assignments'] ?? [] as $a) {
                $byLocation[(string) $a['kode_lokasi']] = (string) $a['kode_shift'];
            }
        } catch (Throwable $e) {
            $this->essError = 'The ESS attendance and shifts could not be read.';
        }

        $db = DB::connection('hris');
        $holidays = [];
        foreach ($db->table('master_records')->where('collection', '/trn_hari_libur')->where('status', 'Active')->pluck('data') as $d) {
            $h = json_decode((string) $d, true) ?: [];
            if (! empty($h['tanggal'])) {
                $holidays[substr((string) $h['tanggal'], 0, 10)] = (string) ($h['deskripsi'] ?? 'Holiday');
            }
        }
        $hris = [];
        $leave = [];
        foreach (array_chunk($ids, 500) as $part) {
            foreach ($db->table('attendance_days')->whereIn('employee_id', $part)->whereBetween('work_date', [$from, $to])->get(['employee_id', 'work_date', 'status_code', 'time_in', 'time_out']) as $r) {
                $hris[(int) $r->employee_id][substr((string) $r->work_date, 0, 10)] = $r;
            }
            foreach ($db->table('transactions')->where('type', '/leave_schedule')->where('status', 'Posted')->whereIn('employee_id', $part)->get(['employee_id', 'data']) as $t) {
                $d = json_decode((string) $t->data, true) ?: [];
                $a = substr((string) ($d['mulai'] ?? ''), 0, 10);
                $z = substr((string) ($d['akhir'] ?? $a), 0, 10) ?: $a;
                if ($a !== '' && $a <= $to && $z >= $from) {
                    $leave[(int) $t->employee_id][] = [$a, $z, (string) ($d['jenis'] ?? '')];
                }
            }
        }

        $out = [];
        foreach ($employees as $e) {
            $id = (int) $e->id;
            $no = (string) $e->employee_no;
            $join = $e->join_date ? substr((string) $e->join_date, 0, 10) : null;
            $resign = $e->resign_date ? substr((string) $e->resign_date, 0, 10) : null;
            for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
                if (($join && $d < $join) || ($resign && $d > $resign && $resign >= (string) $join)) {
                    continue;
                }
                [$shift, $source] = $this->shiftOn($own[$no] ?? [], $byLocation[(string) $e->physical_location_code] ?? null, $d);
                $ml = $mass[($e->company_code ?? '').'|'.$e->physical_location_code][$d] ?? null;
                $holiday = $holidays[$d] ?? ($ml && ! in_array($no, $ml[1], true) ? $ml[0] : null);
                $hours = $shift !== null ? ($shifts[$shift]['days'][self::DAYS[(int) date('w', strtotime($d))]] ?? [null, null]) : [null, null];
                $works = $hours[0] !== null;
                $day = ['date' => $d, 'shift' => $shift, 'shift_name' => $shift !== null ? ($shifts[$shift]['name'] ?? '') : '', 'shift_source' => $source,
                    'shift_in' => $hours[0], 'shift_out' => $hours[1], 'holiday' => $holiday, 'in' => null, 'out' => null, 'status' => null, 'late' => 0];
                $ess = $activity[$no][$d] ?? null;
                $tap = $hris[$id][$d] ?? null;
                $lv = null;
                foreach ($leave[$id] ?? [] as [$a, $z, $type]) {
                    if ($a <= $d && $z >= $d) {
                        $lv = $type;
                    }
                }
                if ($ess) {
                    $day['status'] = (string) $ess->kode_activity;
                    $day['in'] = self::hm($ess->time_in);
                    $day['out'] = self::hm($ess->time_out);
                } elseif ($lv !== null && $lv !== '') {
                    $day['status'] = $lv;
                } elseif ($tap && ($tap->time_in || $tap->time_out)) {
                    $day['status'] = $present ?? 'Present';
                } elseif ($holiday !== null) {
                    $day['status'] = self::HOLIDAY;
                } elseif ($shift !== null && ! $works) {
                    $day['status'] = self::OFF;
                } elseif ($d <= $today) {
                    $day['status'] = $shift === null && in_array((int) date('w', strtotime($d)), [0, 6], true) ? self::OFF : self::ABSENT;
                }
                if ($tap && $day['in'] === null) {
                    $day['in'] = $tap->time_in ? substr((string) $tap->time_in, 11, 5) : null;
                    $day['out'] = $tap->time_out ? substr((string) $tap->time_out, 11, 5) : null;
                }
                if ($day['in'] !== null && $hours[0] !== null && $day['in'] > $hours[0]) {
                    $day['late'] = (int) ((strtotime('2000-01-01 '.$day['in']) - strtotime('2000-01-01 '.$hours[0])) / 60);
                }
                $day['status_name'] = $day['status'] === null ? '' : ($codes[$day['status']]['name'] ?? $day['status']);
                $out[$id][$d] = $day;
            }
        }

        return $out;
    }

    /** @return array{0:?string, 1:string} the shift and where it comes from */
    private function shiftOn(array $rows, ?string $location, string $d): array
    {
        foreach ($rows as [$code, $a, $z]) {
            if (($a === null || $a <= $d) && ($z === null || $z >= $d)) {
                return [$code, 'Employee'];
            }
        }

        return $location !== null ? [$location, 'Location'] : [null, ''];
    }

    private static function hm(mixed $t): ?string
    {
        return $t === null || $t === '' ? null : substr((string) $t, 0, 5);
    }
}

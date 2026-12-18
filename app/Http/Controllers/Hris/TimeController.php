<?php

namespace App\Http\Controllers\Hris;

use App\Http\Controllers\ESSTransaksiController;
use App\Models\Compat\BiodataModel;
use App\Services\Hris\AccessService;
use App\Services\Hris\EssOnBehalf;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\LeaveService;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\TimeManagement\MachineAttendanceFile;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Leave balances and attendance. Leave requests and adjustments are transactions. */
class TimeController extends HrisController
{
    private const LEAVE = '/generate_cuti';

    private const TAPS = '/upload_attendance';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private LeaveService $leave, private PolicyService $policies, private EssOnBehalf $ess, private MachineAttendanceFile $machine)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /**
     * Annual leave balances of a year. They are those of ESS (trn_plafon_cuti), the balances the employees see in the mobile app
     * (the user, 11-12-2026: "saldo HRIS tidak boleh beda dengan mobile ESS"): ESS computes them with the same code as the app.
     * One row per leave period that starts in that year. taken = used + still waiting for approval, as ESS counts them;
     * balance = what is left in the app (the debt of borrowed days is taken from the latest period).
     */
    public function balances(Request $request)
    {
        // employee_no: one number or a comma list (at most 100), so a list asks only the balances of the rows it shows (17-12-2026)
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2200'], 'employee_no' => ['nullable', 'string', 'max:3100'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100'], 'search' => ['nullable', 'string', 'max:100']]);
        $this->allow($request, self::LEAVE, [...$this->schema->menus(self::LEAVE)['open'], '/severance', '/personal_data_center']);
        $people = $this->scope->employees($this->user($request))
            ->when($v['employee_no'] ?? null, fn ($q, $no) => $q->whereIn('employees.employee_no', array_slice(array_filter(array_map('trim', explode(',', $no))), 0, 100)))
            ->get(['employees.employee_no', 'employees.full_name'])->keyBy('employee_no');
        $paged = isset($v['page']);
        if ($people->isEmpty()) {
            return $this->ok($paged ? ['rows' => [], 'total' => 0, 'total_page' => 1, 'current_page' => 1, 'per_page' => (int) ($v['per_page'] ?? 25)] : []);
        }
        $niks = $people->keys()->map(fn ($n) => (string) $n)->all();
        if ($paged) {
            // Annual Leave Posting per page (the user, 12-12-2026: loading every balance was too slow): ESS lists who has a period
            // that year (no balance computed), the page is cut here by name, and only that page's balances are computed.
            [$status, $json] = $this->ess->call('POST', 'leave_balances', '', [], ['year' => (int) $v['year'], 'nik' => $niks, 'niks_only' => true]);
            if ($status !== 200) {
                throw new HrisStop(502, 'ESS_LEAVE', (string) ($json['message'] ?? 'ESS did not give the leave balances.'));
            }
            $q = mb_strtolower(trim((string) ($v['search'] ?? '')));
            $have = collect($json['data'] ?? [])->map(fn ($n) => (string) $n)->filter(fn ($n) => isset($people[$n]))
                ->filter(fn ($n) => $q === '' || str_contains(mb_strtolower($n.' '.$people[$n]->full_name), $q))
                ->sortBy(fn ($n) => [(string) $people[$n]->full_name, $n])->values();
            $per = (int) ($v['per_page'] ?? 25);
            $pages = max(1, (int) ceil($have->count() / $per));
            $page = min((int) $v['page'], $pages);
            $niks = $have->slice(($page - 1) * $per, $per)->values()->all();
            $meta = ['total' => $have->count(), 'total_page' => $pages, 'current_page' => $page, 'per_page' => $per];
            if (! $niks) {
                return $this->ok(['rows' => []] + $meta);
            }
        }
        [$status, $json] = $this->ess->call('POST', 'leave_balances', '', [], ['year' => (int) $v['year'], 'nik' => $niks]);
        if ($status !== 200) {
            throw new HrisStop(502, 'ESS_LEAVE', (string) ($json['message'] ?? 'ESS did not give the leave balances.'));
        }
        $rows = $this->balanceRows($json, $people);

        return $this->ok($paged ? ['rows' => $rows] + $meta : $rows);
    }

    /** ESS balance rows → HRIS rows (one per leave period), sorted by name. */
    private function balanceRows(array $json, $people): array
    {
        return collect($json['data'] ?? [])->map(fn ($p) => [
            'employee_no' => (string) $p['nik'], 'full_name' => (string) ($people[$p['nik']]->full_name ?? ''), 'leave_type_code' => LeaveService::ANNUAL,
            'period_from' => $p['date'], 'expires_on' => $p['exp_date'], 'entitled' => (int) $p['amount'], 'used' => (int) $p['used'], 'pending' => (int) $p['pending'],
            'taken' => (int) $p['used'] + (int) $p['pending'], 'borrowed' => (int) $p['borrowed'], 'balance' => (int) $p['balance'], 'remainder' => (int) $p['remainder'], 'expired' => (bool) $p['is_expired'],
        ])->sortBy('full_name')->values()->all();
    }

    /**
     * Annual Leave Posting = the Generate Leave Balance of the old HRIS app (the user, 11-12-2026): the leave periods of ESS
     * (trn_plafon_cuti) of a year for the active employees, or for one, from the Leave Regulation of their company. It runs the
     * same code as the yearly job cuti:generate, so the mobile app shows the new balance at once. A year never gets a period twice.
     */
    public function generate(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2200'], 'employee_no' => ['nullable', 'string', 'max:30']]);
        $this->may($request, self::LEAVE, 'Add');
        $me = $this->user($request);
        if ($v['year'] > (int) substr(HrisTime::today(), 0, 4)) {
            throw ValidationException::withMessages(['year' => 'This year has not started yet.']);
        }
        $one = ($v['employee_no'] ?? '') !== '' ? (string) $v['employee_no'] : null;
        if ($one !== null && ! $this->scope->employees($me)->where('employees.employee_no', $one)->exists()) {
            throw ValidationException::withMessages(['employee_no' => 'This employee is not found.']);
        }
        if ($one !== null && ! BiodataModel::where('nik', $one)->exists()) {
            throw ValidationException::withMessages(['employee_no' => 'This employee is not in ESS yet.']);
        }
        // created_by of trn_plafon_cuti points to mst_biodata: the NIK of the user, or nobody (as the yearly job)
        $by = (string) ($me->employee_no ?? '');
        $by = $by !== '' && BiodataModel::where('nik', $by)->exists() ? $by : null;
        $out = app(ESSTransaksiController::class)->proses_generate_cuti((int) $v['year'], $by, $one);
        if (! $out['berhasil']) {
            throw new HrisStop(409, 'LEAVE_GENERATE', (string) $out['message']);
        }
        $r = $out['res'];
        $n = ['added' => (int) $r['generated'], 'existing' => (int) $r['skipped_existing'], 'not_eligible' => count($r['skipped_invalid']),
            'skipped' => array_values(array_map(fn ($x) => ['employee_no' => (string) $x['nik'], 'reason' => (string) $x['reason']], $r['skipped_invalid']))];
        $this->atomic(fn () => $this->audit->add(['action' => 'Generate', 'route' => self::LEAVE, 'record' => 'Leave '.$v['year'].($one ? ' '.$one : ''),
            'after' => ['added' => $n['added'], 'existing' => $n['existing'], 'not_eligible' => $n['not_eligible']]], $me));

        return $this->ok($n);
    }

    public function taps(Request $request)
    {
        $v = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $this->may($request, self::TAPS);
        $q = $this->db()->table('attendance_logs as l')->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))->whereBetween('l.tapped_at', [$v['from'].' 00:00:00', $v['to'].' 23:59:59']);
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('e.employee_no', 'like', $like)->orWhere('e.full_name', 'like', $like));
        }

        return $this->ok(['total' => (clone $q)->count(), 'rows' => $q->orderByDesc('l.tapped_at')->orderBy('l.id')->offset(((int) ($v['page'] ?? 1) - 1) * 100)->limit(100)
            ->get(['l.id', 'e.employee_no', 'e.full_name', 'l.tapped_at', 'l.source', 'l.location_code', 'l.device_code'])]);
    }

    public function days(Request $request)
    {
        $v = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $this->may($request, self::TAPS);
        $q = $this->db()->table('attendance_days as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))->whereBetween('d.work_date', [$v['from'], $v['to']]);

        return $this->ok(['total' => (clone $q)->count(), 'rows' => $q->orderByDesc('d.work_date')->orderBy('e.full_name')->offset(((int) ($v['page'] ?? 1) - 1) * 100)->limit(100)
            ->get(['d.id', 'e.employee_no', 'e.full_name', 'd.work_date', 'd.status_code', 'd.time_in', 'd.time_out', 'd.work_minutes', 'd.is_locked', 'd.version'])]);
    }

    /** All rows are saved or none. A tap that is already there is skipped. The day of the employee is made again. */
    public function upload(Request $request)
    {
        $v = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:5000'],
            'rows.*.employee_no' => ['required', 'string', 'max:30'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.time' => ['required', 'date_format:H:i'],
            'rows.*.location_code' => ['nullable', 'string', 'max:50'],
        ]);
        $this->may($request, self::TAPS, 'Upload');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($v, $me) {
            $ids = $this->scope->employees($me)->whereIn('employees.employee_no', array_unique(array_column($v['rows'], 'employee_no')))
                ->orderBy('employees.id')->lockForUpdate()->pluck('employees.id', 'employees.employee_no');
            $bad = [];
            foreach ($v['rows'] as $i => $r) {
                if (! isset($ids[$r['employee_no']])) {
                    $bad["rows.$i.employee_no"] = ['This employee is not found.'];
                } elseif ($r['date'] > HrisTime::today()) {
                    $bad["rows.$i.date"] = ['This date is in the future.'];
                }
            }
            if ($bad) {
                throw ValidationException::withMessages($bad);
            }
            $added = 0;
            $days = [];
            foreach ($v['rows'] as $r) {
                $id = $ids[$r['employee_no']];
                $added += $this->db()->table('attendance_logs')->insertOrIgnore(['employee_id' => $id, 'tapped_at' => $r['date'].' '.$r['time'].':00', 'source' => 'Upload',
                    'location_code' => $r['location_code'] ?? null, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
                $days[$id.'|'.$r['date']] = [$id, $r['date']];
            }
            foreach ($days as [$id, $date]) {
                $this->day($me, $id, $date);
            }
            $out = ['added' => $added, 'existing' => count($v['rows']) - $added];
            $this->audit->add(['action' => 'Upload', 'route' => self::TAPS, 'record' => 'Attendance', 'after' => $out], $me);

            return $out;
        }));
    }

    /**
     * The "First In And Last Out" report of the attendance machine, uploaded as it is (the user, 18-12-2026). Unlike the template,
     * a machine file holds guests and people outside the user's data scope, so they are skipped and named instead of refusing the
     * file; so are future taps and days locked by a posted payroll. The rest is saved at once, or nothing.
     */
    public function uploadMachine(Request $request)
    {
        $v = $request->validate(['file' => ['required', 'array'], 'file.name' => ['required', 'string', 'max:200', 'regex:/\.xlsx?$/i'], 'file.content' => ['required', 'string']],
            ['file.name.regex' => 'Upload the .xls or .xlsx file of the attendance machine.']);
        $this->may($request, self::TAPS, 'Upload');
        $me = $this->user($request);
        $bin = base64_decode($v['file']['content'], true);
        if ($bin === false || $bin === '' || strlen($bin) > 12 * 1024 * 1024) {
            throw new HrisStop(422, 'FILE', 'The file is empty, damaged, or larger than 12 MB.');
        }
        $path = tempnam(sys_get_temp_dir(), 'att');
        try {
            file_put_contents($path, $bin);
            $taps = $this->machine->taps($path);
        } finally {
            @unlink($path);
        }
        if (! $taps) {
            throw new HrisStop(422, 'FILE', 'The file has no taps under the header.');
        }
        if (count($taps) > 200000) {
            throw new HrisStop(422, 'FILE', 'Use at most 100,000 rows per file (one month or a few months).');
        }

        return $this->ok($this->fresh(function () use ($taps, $me) {
            $ids = $this->scope->employees($me)->whereIn('employees.employee_no', array_values(array_unique(array_column($taps, 'employee_no'))))
                ->orderBy('employees.id')->lockForUpdate()->pluck('employees.id', 'employees.employee_no');
            $today = HrisTime::today();
            $dates = array_map(fn ($t) => substr($t['tapped_at'], 0, 10), $taps);
            $locked = $ids->isEmpty() ? [] : $this->db()->table('attendance_days')->whereIn('employee_id', $ids->values())->where('is_locked', 1)
                ->whereBetween('work_date', [min($dates), max($dates)])->get(['employee_id', 'work_date'])
                ->mapWithKeys(fn ($d) => [$d->employee_id.'|'.substr((string) $d->work_date, 0, 10) => true])->all();
            $unknown = $lockedDays = [];
            $future = 0;
            $rows = $days = [];
            foreach ($taps as $i => $t) {
                $id = $ids[$t['employee_no']] ?? null;
                $key = $id.'|'.$dates[$i];
                if ($id === null) {
                    $unknown[$t['employee_no']] = true;
                } elseif ($dates[$i] > $today) {
                    $future++;
                } elseif (isset($locked[$key])) {
                    $lockedDays[$key] = true;
                } else {
                    $rows[] = ['employee_id' => $id, 'tapped_at' => $t['tapped_at'], 'source' => 'Upload', 'device_code' => $t['reader'], 'created_at' => HrisTime::now(), 'created_by' => $me->id];
                    $days[$key] = [$id, $dates[$i]];
                }
            }
            $added = 0;
            foreach (array_chunk($rows, 500) as $chunk) {
                $added += $this->db()->table('attendance_logs')->insertOrIgnore($chunk);
            }
            $this->remakeDays($me, $days);
            $out = ['added' => $added, 'existing' => count($rows) - $added, 'days' => count($days),
                'skipped' => ['unknown' => count($unknown), 'unknown_ids' => array_slice(array_map('strval', array_keys($unknown)), 0, 50), 'future' => $future, 'locked_days' => count($lockedDays)]];
            $this->audit->add(['action' => 'Upload', 'route' => self::TAPS, 'record' => 'Attendance (machine file)',
                'after' => ['added' => $added, 'existing' => $out['existing'], 'days' => $out['days'], 'unknown' => $out['skipped']['unknown'], 'future' => $future, 'locked_days' => $out['skipped']['locked_days']]], $me);

            return $out;
        }));
    }

    /**
     * The same as day() for many days at once (a machine file holds thousands): the first and the last tap of each day, read in
     * one query. Locked days were left out by the caller.
     *
     * @param  array<string, array{0:int, 1:string}>  $days  "employee|date" => [employee id, date]
     */
    private function remakeDays(object $me, array $days): void
    {
        if (! $days) {
            return;
        }
        $emp = array_values(array_unique(array_column($days, 0)));
        $all = array_column($days, 1);
        [$from, $to] = [min($all), max($all)];
        $taps = $this->db()->table('attendance_logs')->whereIn('employee_id', $emp)->whereBetween('tapped_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->groupBy('employee_id', $this->db()->raw('DATE(tapped_at)'))->selectRaw('employee_id, DATE(tapped_at) d, MIN(tapped_at) a, MAX(tapped_at) z')->get()
            ->keyBy(fn ($x) => $x->employee_id.'|'.substr((string) $x->d, 0, 10));
        $old = $this->db()->table('attendance_days')->whereIn('employee_id', $emp)->whereBetween('work_date', [$from, $to])->get(['id', 'employee_id', 'work_date', 'version'])
            ->keyBy(fn ($x) => $x->employee_id.'|'.substr((string) $x->work_date, 0, 10));
        $new = [];
        foreach ($days as $key => [$id, $date]) {
            $t = $taps[$key];
            $one = $t->z === $t->a;
            $values = ['status_code' => 'Present', 'time_in' => $t->a, 'time_out' => $one ? null : $t->z, 'work_minutes' => $one ? null : intdiv(strtotime($t->z) - strtotime($t->a), 60)];
            if (isset($old[$key])) {
                $this->db()->table('attendance_days')->where('id', $old[$key]->id)->update($values + ['version' => $old[$key]->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
            } else {
                $new[] = $values + ['employee_id' => $id, 'work_date' => $date, 'created_at' => HrisTime::now(), 'created_by' => $me->id];
            }
        }
        foreach (array_chunk($new, 500) as $chunk) {
            $this->db()->table('attendance_days')->insert($chunk);
        }
    }

    /** The first and the last tap. The employee is locked, so two uploads never write the same day. */
    private function day(object $me, int $employee, string $date): void
    {
        $old = $this->db()->table('attendance_days')->where('employee_id', $employee)->where('work_date', $date)->first(['id', 'is_locked', 'version']);
        if ($old && $old->is_locked) {
            throw new HrisStop(409, 'LOCKED', "The attendance of $date is locked by a posted payroll. Nothing was saved.");
        }
        $t = $this->db()->table('attendance_logs')->where('employee_id', $employee)->whereBetween('tapped_at', [$date.' 00:00:00', $date.' 23:59:59'])
            ->selectRaw('MIN(tapped_at) a, MAX(tapped_at) z')->first();
        $one = $t->z === $t->a;
        $values = ['status_code' => 'Present', 'time_in' => $t->a, 'time_out' => $one ? null : $t->z, 'work_minutes' => $one ? null : intdiv(strtotime($t->z) - strtotime($t->a), 60)];
        if ($old) {
            $this->db()->table('attendance_days')->where('id', $old->id)->update($values + ['version' => $old->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
        } else {
            $this->db()->table('attendance_days')->insert($values + ['employee_id' => $employee, 'work_date' => $date, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
        }
    }

    private function may(Request $request, string $menu, ?string $button = null): void
    {
        $this->allow($request, $menu, $this->schema->menus($menu)[$button === null ? 'open' : 'edit'], $button);
    }
}

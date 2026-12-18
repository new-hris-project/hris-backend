<?php

namespace Tests\Feature\Hris;

use App\Http\Controllers\ESSTransaksiController;
use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SalaryStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Leave, attendance and the other modules. All data in these tests is fictional. */
class ModuleTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['E1' => '2020-01-15', 'E2' => '2026-06-30'] as $no => $join) {
            DB::connection('hris')->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => $no === 'E1' ? 'O01' : 'J26',
                'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
                'join_date' => $join, 'created_at' => HrisTime::now()]);
        }
        $this->master('/trn_hari_libur', 'H', ['tanggal' => '2026-11-18']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function add(string $type, array $data, string $no = 'E1')
    {
        return $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => $data]);
    }

    private function leave(array $data = [])
    {
        return $this->add('/leave_schedule', $data + ['jenis' => 'Annual Leave', 'mulai' => '2026-11-16', 'akhir' => '2026-11-20', 'ket' => 'Cuti']);
    }

    private function act(int $id, string $action)
    {
        $version = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');

        return $this->api('POST', "transactions/$id/$action", ['version' => $version, 'reason' => 'x']);
    }

    public function test_leave_balances_and_annual_leave_posting_are_those_of_ess(): void
    {
        // the balances are those of ESS, the same numbers as the mobile app (the user, 11-12-2026)
        config(['hris_bridge.ess_api_url' => 'http://ess.test/api', 'hris_bridge.service_key' => 'k1']);
        // the second call: ESS cannot answer
        Http::fake(['ess.test/api/hris/leave_balances' => Http::sequence()->push(['success' => true, 'data' => [['nik' => 'E1', 'date' => '2026-01-01', 'exp_date' => '2027-06-30',
            'amount' => 12, 'used' => 2, 'pending' => 1, 'borrowed' => 1, 'remainder' => 9, 'balance' => 8, 'is_expired' => false]]])->push(['success' => false, 'message' => 'Down'], 500)]);
        $this->assertSame(['employee_no' => 'E1', 'full_name' => 'Person E1', 'leave_type_code' => 'Annual Leave', 'period_from' => '2026-01-01', 'expires_on' => '2027-06-30',
            'entitled' => 12, 'used' => 2, 'pending' => 1, 'taken' => 3, 'borrowed' => 1, 'balance' => 8, 'remainder' => 9, 'expired' => false],
            $this->api('GET', 'leave/balances?year=2026')->assertOk()->json('data.0'));
        Http::assertSent(fn ($r) => $r->url() === 'http://ess.test/api/hris/leave_balances' && $r->header('X-Service-Key') === ['k1'] && ! $r->hasHeader('X-Nik')
            && $r['year'] === 2026 && collect($r['nik'])->sort()->values()->all() === ['E1', 'E2']);

        // Annual Leave Posting runs the generate of ESS (Leave Regulation), as the yearly job
        $ess = \Mockery::mock(ESSTransaksiController::class);
        $ess->shouldReceive('proses_generate_cuti')->once()->with(2026, null, null)->andReturn(['berhasil' => true, 'res' => ['generated' => 1, 'skipped_existing' => 0,
            'skipped_invalid' => [['nik' => 'E2', 'reason' => 'Join date is after the leave year']]]]);
        $this->app->instance(ESSTransaksiController::class, $ess);
        $this->api('POST', 'leave/generate', ['year' => 2026])->assertOk()->assertJsonPath('data', ['added' => 1, 'existing' => 0, 'not_eligible' => 1,
            'skipped' => [['employee_no' => 'E2', 'reason' => 'Join date is after the leave year']]]);
        $this->api('POST', 'leave/generate', ['year' => 2099])->assertStatus(422)->assertJsonPath('errors.year.0', 'This year has not started yet.');
        $this->api('POST', 'leave/generate', ['year' => 2026, 'employee_no' => 'NONE'])->assertStatus(422)->assertJsonValidationErrorFor('employee_no');

        // annual leave is asked in ESS (New Leave / Absence); other leave stays a transaction
        $this->assertSame('Annual leave uses the balance in ESS: ask for it with New Leave / Absence.', $this->leave()->assertStatus(422)->json('errors.jenis.0'));
        $r = $this->leave(['jenis' => 'Paid Permit'])->assertStatus(201);
        $this->assertSame(['4', 'LV/2026/0001'], [$r->json('data.data.jumlah'), $r->json('data.number')]);
        $this->leave(['mulai' => '2026-11-20', 'akhir' => '2026-11-16', 'jenis' => 'Paid Permit'])->assertStatus(422);
        $this->assertSame(0, DB::connection('hris')->table('leave_entries')->count());

        // ESS cannot answer: the screen says so
        $this->api('GET', 'leave/balances?year=2026')->assertStatus(502);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_leave_adjustment_changes_the_entitlement_in_ess_without_a_balance_check(): void
    {
        // Adjust Leave Entitlement (the user, 11-12-2026): Post adds the days in ESS, Unpost takes them back; any balance may be adjusted
        config(['hris_bridge.ess_api_url' => 'http://ess.test/api', 'hris_bridge.service_key' => 'k1']);
        $year = fn (array $req) => (int) $req['year'] === 2026 ? [['nik' => 'E1', 'date' => '2026-01-01', 'exp_date' => '2027-06-30', 'amount' => 12, 'used' => 12,
            'pending' => 0, 'borrowed' => 0, 'remainder' => 0, 'balance' => 7, 'is_expired' => false]] : [];
        $sent = [];
        Http::fake(function ($req) use ($year, &$sent) {
            if (str_ends_with($req->url(), '/hris/leave_balances')) {
                return Http::response(['success' => true, 'data' => $year($req->data())]);
            }
            $sent[] = $req->data();

            return count($sent) === 3 ? Http::response(['success' => false, 'message' => 'Kunci tidak cocok'], 400) : Http::response(['success' => true, 'data' => []]);
        });

        // whole days only, not 0; the year needs its Annual Leave Posting in ESS
        $this->add('/leave_adjust', ['tgl' => '2026-11-20', 'tahun' => '2026', 'adj' => '1.5', 'ket' => 'Koreksi'])->assertStatus(422)->assertJsonValidationErrorFor('adj');
        $this->add('/leave_adjust', ['tgl' => '2026-11-20', 'tahun' => '2026', 'adj' => '0', 'ket' => 'Koreksi'])->assertStatus(422)->assertJsonValidationErrorFor('adj');
        $this->assertStringContainsString('run Annual Leave Posting', $this->add('/leave_adjust', ['tgl' => '2026-11-20', 'tahun' => '2025', 'adj' => '2', 'ket' => 'Koreksi'])
            ->assertStatus(422)->json('errors.tahun.0'));

        // a minus adjustment of an employee whose balance is not 0 is taken: no balance check
        $id = $this->add('/leave_adjust', ['tgl' => '2026-11-20', 'tahun' => '2026', 'adj' => '-3', 'ket' => 'Koreksi'])->assertStatus(201)->json('data.id');
        $this->assertSame([], $sent);
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame([['nik' => 'E1', 'year' => 2026, 'days' => -3]], $sent);
        $this->act($id, 'unpost')->assertOk();
        $this->assertSame(['nik' => 'E1', 'year' => 2026, 'days' => 3], $sent[1]);
        // ESS refuses: nothing is posted in HRIS
        $this->act($id, 'post')->assertStatus(422)->assertJsonPath('message', 'Kunci tidak cocok');
        $this->assertSame('Approved', DB::connection('hris')->table('transactions')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::connection('hris')->table('leave_entries')->count());
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_attendance_taps_are_added_once_and_make_the_day(): void
    {
        $row = fn (string $time, string $date = '2026-11-20', string $no = 'E1') => ['employee_no' => $no, 'date' => $date, 'time' => $time];
        $this->api('POST', 'attendance/taps', ['rows' => [$row('17:05'), $row('08:00'), $row('08:00'), $row('09:00', '2026-11-21')]])->assertOk()->assertJsonPath('data', ['added' => 3, 'existing' => 1]);
        $day = $this->api('GET', 'attendance/days?from=2026-11-20&to=2026-11-20')->assertOk()->json('data.rows.0');
        $this->assertSame(['2026-11-20 08:00:00', '2026-11-20 17:05:00', 545], [$day['time_in'], $day['time_out'], $day['work_minutes']]);
        $this->assertNull($this->api('GET', 'attendance/days?from=2026-11-21&to=2026-11-21')->json('data.rows.0.time_out'));
        // one wrong row: nothing is saved
        $r = $this->api('POST', 'attendance/taps', ['rows' => [$row('10:00'), $row('10:00', '2026-11-20', 'NONE'), $row('10:00', '2099-01-01')]])->assertStatus(422);
        $this->assertSame(['rows.1.employee_no', 'rows.2.date'], array_keys($r->json('errors')));
        $this->api('POST', 'attendance/taps', ['rows' => [$row('25:00')]])->assertStatus(422);
        $this->assertSame(3, $this->api('GET', 'attendance/taps?from=2026-11-01&to=2026-11-30')->assertOk()->json('data.total'));
        $this->assertSame([200, 200, 200], $this->together(array_fill(0, 3, ['attendance/taps', ['rows' => [$row('18:00'), $row('07:30')]]])));
        $this->assertSame([5, 2], [DB::connection('hris')->table('attendance_logs')->count(), DB::connection('hris')->table('attendance_days')->count()]);
        DB::connection('hris')->table('attendance_days')->update(['is_locked' => true]);
        $this->api('POST', 'attendance/taps', ['rows' => [$row('19:00')]])->assertStatus(409)->assertJson(['code' => 'LOCKED']);
        $this->assertSame(5, DB::connection('hris')->table('attendance_logs')->count());

        $g = $this->group('HR', 'Ordinary', ['/upload_attendance' => ['Upload']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'J26']);
        $this->account('hr1', $g);
        $this->signIn('hr1')->assertOk();
        $this->assertSame(0, $this->api('GET', 'attendance/taps?from=2026-11-01&to=2026-11-30')->assertOk()->json('data.total'));
        $this->api('POST', 'attendance/taps', ['rows' => [$row('10:00', '2026-11-22')]])->assertStatus(422);
        $this->api('POST', 'leave/generate', ['year' => 2026])->assertStatus(403);
        $this->api('GET', 'leave/balances?year=2026')->assertStatus(403);
    }

    /** The First In And Last Out report of the attendance machine, uploaded as it is (the user, 18-12-2026). */
    public function test_attendance_machine_file_is_read_as_it_is(): void
    {
        $file = function (array $rows, string $type = 'Xls'): array {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
            $book->getActiveSheet()->fromArray(array_merge([['First In And Last Out'], ['Personnel ID', 'First Name', 'Last Name', 'First in-Reader Name', 'First in Time',
                'Last Out-Reader Name', 'Last Out Time', 'Department Number', 'Department Name']], $rows), null, 'A1', true);
            $path = tempnam(sys_get_temp_dir(), 'att');
            \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, $type)->save($path);
            $out = ['name' => 'First In And Last Out.'.strtolower($type), 'content' => base64_encode(file_get_contents($path))];
            unlink($path);

            return $out;
        };
        $rows = [['E1', 'A', '', 'Lobby-In', '2026-11-20 07:58:12', 'Lobby-Out', '2026-11-20 17:31:40', '03', 'Finance'],
            ['E1', 'A', '', 'Lobby-In', '2026-11-21 08:05:00', '', '', '03', 'Finance'],
            ['TAMU008', 'Tamu 008', 'AME', 'Pantry-In', '2026-11-20 10:22:38', 'Pantry-Out', '2026-11-20 10:42:34', '1', 'First Resources'],
            ['E1', 'A', '', 'Lobby-In', '2099-01-01 08:00:00', '', '', '03', 'Finance']];
        $r = $this->api('POST', 'attendance/taps/machine', ['file' => $file($rows)])->assertOk()->json('data');
        $this->assertSame([3, 0, 2, 1, ['TAMU008'], 1, 0], [$r['added'], $r['existing'], $r['days'], $r['skipped']['unknown'], $r['skipped']['unknown_ids'], $r['skipped']['future'], $r['skipped']['locked_days']]);
        $day = $this->api('GET', 'attendance/days?from=2026-11-20&to=2026-11-20')->assertOk()->json('data.rows.0');
        $this->assertSame(['2026-11-20 07:58:12', '2026-11-20 17:31:40', 573], [$day['time_in'], $day['time_out'], $day['work_minutes']]);
        $this->assertSame('Lobby-In', $this->api('GET', 'attendance/taps?from=2026-11-20&to=2026-11-20')->json('data.rows.1.device_code'));
        $this->assertNull($this->api('GET', 'attendance/days?from=2026-11-21&to=2026-11-21')->json('data.rows.0.time_out'));
        // the same file again (here as .xlsx): nothing twice; a day locked by payroll is skipped, not refused
        DB::connection('hris')->table('attendance_days')->where('work_date', '2026-11-21')->update(['is_locked' => true]);
        $r = $this->api('POST', 'attendance/taps/machine', ['file' => $file($rows, 'Xlsx')])->assertOk()->json('data');
        $this->assertSame([0, 2, 1], [$r['added'], $r['existing'], $r['skipped']['locked_days']]);
        $this->assertSame(3, DB::connection('hris')->table('attendance_logs')->count());
        // another workbook or another file
        $other = $file([]);
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->fromArray([['NIK (*)', 'Date (DD-MM-YYYY) (*)', 'Time (HH:MM) (*)']]);
        $path = tempnam(sys_get_temp_dir(), 'att');
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xls')->save($path);
        $this->assertStringContainsString('Personnel ID', $this->api('POST', 'attendance/taps/machine', ['file' => ['name' => 'a.xls', 'content' => base64_encode(file_get_contents($path))]])->assertStatus(422)->json('message'));
        unlink($path);
        $this->api('POST', 'attendance/taps/machine', ['file' => ['name' => 'a.pdf'] + $other])->assertStatus(422)->assertJsonValidationErrors(['file.name']);
        $this->assertStringContainsString('no taps', $this->api('POST', 'attendance/taps/machine', ['file' => $other])->assertStatus(422)->json('message'));
        $this->api('POST', 'attendance/taps/machine', ['file' => ['name' => 'a.xls', 'content' => base64_encode('not a workbook')]])->assertStatus(422);
    }

    public function test_module_records_are_encrypted_and_follow_their_steps(): void
    {
        $this->assertGreaterThan(15, count($this->api('GET', 'modules')->assertOk()->json('data')));
        $post = fn (string $collection, array $data, ?string $no = null, ?string $request = null) => $this->api('POST', 'modules/records',
            ['collection' => $collection, 'request_id' => $request ?? (string) Str::uuid(), 'data' => $data] + ($no ? ['employee_no' => $no] : []));
        // a salary item of the C&B Diary is an item by criteria, Not paid or Fixed amount (the user, 17-12-2026; CnbDiaryTest)
        $this->master('/komponen_gaji', 'I12', ['metode' => 'Items by Criteria']);
        $data = ['code' => 'I12', 'type' => 'Fixed amount', 'amount' => '7319555', 'from' => '2026-11-01', 'reason' => 'Rahasia pribadi'];
        $post('/cnb_exception', $data)->assertStatus(422);
        $post('/cnb_exception', ['type' => 'Other'] + $data, 'E1')->assertStatus(422)->assertJsonValidationErrors(['type']);
        $this->master('/komponen_gaji', 'I14', ['metode' => 'Items by Schedule']);
        $this->master('/komponen_gaji', 'D03', ['metode' => 'Calculated by system']);
        foreach (['I14', 'D03'] as $other) {
            $post('/cnb_exception', ['code' => $other, 'type' => 'Not paid', 'amount' => ''] + $data, 'E1')->assertStatus(422)
                ->assertJsonPath('errors.code.0', 'Salary Item: choose an active salary item by criteria (method Items by Criteria).');
        }
        $request = (string) Str::uuid();
        $r = $post('/cnb_exception', $data, 'E1', $request)->assertStatus(201)->json('data');
        $this->assertSame($r['id'], $post('/cnb_exception', $data, 'E1', $request)->assertStatus(200)->json('data.id'));
        // C&B Diary has an approval (the user, 04-12-2026): it starts Open
        $this->assertSame(['Open', '7319555', 'post'], [$r['status'], $r['data']['amount'], collect($this->api('GET', 'modules')->json('data'))->firstWhere('collection', '/cnb_exception')['approval']]);
        $edit = fn (array $x, array $data) => $this->api('PUT', 'modules/records/'.$x['id'], ['version' => $x['version'], 'data' => $data]);
        $r2 = $edit($r, ['amount' => '7319556'])->assertOk()->assertJsonPath('data.data.reason', 'Rahasia pribadi')->json('data');
        $edit($r, ['amount' => '1'])->assertStatus(409);
        $raw = json_encode(DB::connection('hris')->table('module_records')->get()).json_encode(DB::connection('hris')->table('audit_logs')->get());
        foreach (['7319555', '7319556', 'Rahasia'] as $plain) {
            $this->assertStringNotContainsString($plain, $raw);
        }
        $step = fn (array $x, string $status, ?string $reason = null) => $this->api('POST', "modules/records/{$x['id']}/status", ['version' => $x['version'], 'status' => $status, 'reason' => $reason]);
        $step($r2, 'Inactive')->assertStatus(409);
        $a2 = $step($r2, 'Approved')->assertOk()->assertJsonPath('data.status', 'Approved')->json('data');
        $edit($a2, ['amount' => '2'])->assertStatus(409)->assertJson(['code' => 'STATUS']);
        $p2 = $step($a2, 'Active')->assertOk()->json('data');
        $u2 = $step($p2, 'Approved')->assertOk()->json('data');
        $p2 = $step($u2, 'Active')->assertOk()->json('data');
        $r2 = $step($p2, 'Inactive')->assertOk()->assertJsonPath('data.status', 'Inactive')->json('data');
        // "Post on approval": Approve makes it Active at once
        DB::connection('hris')->table('master_records')->insert(['collection' => '/policy', 'record_key' => 'pay', 'name' => 'pay', 'status' => 'Active', 'data' => json_encode(['post_cnb' => 'Post on approval']), 'created_at' => HrisTime::now()]);
        $q = $post('/cnb_exception', $data, 'E1')->assertStatus(201)->json('data');
        $step($q, 'Approved')->assertStatus(409);
        $step($q, 'Active')->assertOk()->assertJsonPath('data.status', 'Active');

        // a process: only an open record can be changed
        $process = array_filter($this->api('GET', 'modules')->json('data'), fn ($m) => $m['process'] && ! $m['employee']);
        $m = reset($process);
        $fill = [];
        foreach ($m['fields'] as $k => $f) {
            $fill[$k] = match ($f['type']) {
                'date' => '2026-11-20', 'money', 'num', 'pct' => '5', 'bool' => 'Yes', 'sel' => $f['options'][0], 'email' => 'a@b.co', 'ref', 'emp' => '', default => 'Teks'
            };
            if ($f['type'] === 'ref' && $f['required']) {
                $this->master($f['ref'], 'R', []);
                $fill[$k] = 'R';
            }
            if ($f['type'] === 'emp') {
                $fill[$k] = 'E1';
            }
        }
        $x = $post($m['collection'], $fill)->assertStatus(201)->assertJsonPath('data.status', 'Open')->json('data');
        $step($x, 'Rejected')->assertStatus(422);
        $step($x, 'Closed')->assertStatus(409);
        $x = $step($x, 'Approved')->assertOk()->json('data');
        $edit($x, $fill)->assertStatus(409)->assertJson(['code' => 'STATUS']);
        $x = $step($x, 'Closed')->assertOk()->json('data');
        $back = $step($step($x, 'Approved')->assertOk()->json('data'), 'Open')->assertOk()->json('data');
        // Delete: an Open record that was never approved goes; one that was approved before or a list record does not (the user, 04-12-2026)
        $del = fn (array $x) => $this->api('POST', "modules/records/{$x['id']}/delete", ['version' => $x['version']]);
        $del($back)->assertStatus(409)->assertJson(['code' => 'STATUS']);
        $del($r2)->assertStatus(409);
        $y = $post($m['collection'], $fill)->assertStatus(201)->json('data');
        $del(['version' => 99] + $y)->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        $del($y)->assertOk()->assertJsonPath('data.status', 'Deleted');
        // the application account may not delete rows: the record is marked Deleted and is not read again (the user, 05-12-2026)
        $this->assertSame('Deleted', DB::connection('hris')->table('module_records')->where('id', $y['id'])->value('status'));
        $this->api('GET', 'modules/records?collection='.urlencode($m['collection']))->assertOk()->assertJsonMissing(['id' => $y['id']]);
        $this->assertSame(1, DB::connection('hris')->table('audit_logs')->where('action', 'Delete')->where('route', $m['collection'])->count());
        $post('/unknown', [])->assertStatus(422);
        $this->api('GET', 'modules/records?collection=/unknown')->assertStatus(404);
        // data of the import and settings cannot be opened here
        DB::connection('hris')->table('module_records')->insert(['collection' => 'legacy:x', 'record_key' => '1', 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $hidden = (int) DB::connection('hris')->table('module_records')->where('collection', 'legacy:x')->value('id');
        $this->api('PUT', "modules/records/$hidden", ['version' => 1, 'data' => ['a' => 'b']])->assertStatus(404);
        app(SalaryStore::class)->check(DB::connection('hris'));

        $g = $this->group('PX', 'Ordinary', ['/cnb_exception' => ['Add']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'J26']);
        $this->account('px1', $g);
        $this->signIn('px1')->assertOk();
        $this->assertSame(['/cnb_exception'], array_column($this->api('GET', 'modules')->json('data'), 'collection'));
        $this->assertSame(0, $this->api('GET', 'modules/records?collection=/cnb_exception')->assertOk()->json('data.total'));
        $post('/cnb_exception', $data, 'E1')->assertStatus(422);
        $mine = $post('/cnb_exception', $data, 'E2')->assertStatus(201)->json('data');
        $edit($mine, $data)->assertStatus(403);
        $step($mine, 'Active')->assertStatus(403);
        $this->api('GET', 'modules/records?collection='.$m['collection'])->assertStatus(403);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
    public function test_a_new_record_is_for_an_active_employee_unless_the_module_takes_former_employees(): void
    {
        // the user, 15-12-2026: employee lists show active employees only; C&B Diary also one who left since the previous month
        $db = DB::connection('hris');
        $base = ['employment_status' => 'Inactive', 'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN',
            'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()];
        $from = date('Y-m-01', strtotime(substr(HrisTime::today(), 0, 7).'-01 -1 month'));
        $db->table('employees')->insert(['employee_no' => 'L1', 'full_name' => 'Left lately', 'resign_date' => $from] + $base);
        $db->table('employees')->insert(['employee_no' => 'L2', 'full_name' => 'Left long ago', 'resign_date' => date('Y-m-d', strtotime($from.' -1 day'))] + $base);
        $post = fn (string $collection, array $data, string $no) => $this->api('POST', 'modules/records', ['collection' => $collection, 'request_id' => (string) Str::uuid(), 'data' => $data, 'employee_no' => $no]);
        $this->master('/komponen_gaji', 'I12', ['metode' => 'Items by Criteria']);
        $cnb = ['code' => 'I12', 'type' => 'Not paid', 'from' => substr(HrisTime::today(), 0, 7).'-01', 'reason' => 'Test'];
        $post('/cnb_exception', $cnb, 'L1')->assertStatus(201);
        $post('/cnb_exception', $cnb, 'L2')->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'Choose an active employee, or one who left since '.date('d-m-Y', strtotime($from)).'.');
        $modules = collect($this->api('GET', 'modules')->assertOk()->json('data'))->keyBy('collection');
        $this->assertSame(['recent', 'active', 'active'], [$modules['/cnb_exception']['employee_scope'], $modules['/pph_income_master']['employee_scope'], $modules['/training_record']['employee_scope']]);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
    public function test_an_employee_search_lists_active_employees_first(): void
    {
        // the user, 15-12-2026: a search showed many leavers before the active employees
        $db = DB::connection('hris');
        $base = ['company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN',
            'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()];
        $db->table('employees')->insert(['employee_no' => 'S1', 'full_name' => 'Abe Samesearch', 'employment_status' => 'Inactive', 'resign_date' => '2025-01-31'] + $base);
        $db->table('employees')->insert(['employee_no' => 'S2', 'full_name' => 'Zed Samesearch', 'employment_status' => 'Active'] + $base);
        $this->assertSame(['S2', 'S1'], array_column($this->api('GET', 'employees?search=samesearch')->assertOk()->json('data.rows'), 'employee_no'));
        // a chosen sort still decides
        $this->assertSame(['S1', 'S2'], array_column($this->api('GET', 'employees?search=samesearch&sort=full_name')->assertOk()->json('data.rows'), 'employee_no'));
        // Current Employee Salary: searched on the server by status, one page at a time (the user, 15-12-2026)
        $this->api('GET', 'salaries?date=2026-12-15&status=Inactive&search=samesearch&page=1&limit=25')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.employee_no', 'S1');
        $this->api('GET', 'salaries?date=2026-12-15&status=All&search=samesearch&page=1')->assertOk()->assertJsonPath('data.total', 2);
    }
}

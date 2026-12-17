<?php

namespace Tests\Feature\Hris;

use App\Http\Controllers\Hris\AttendancePenaltyController;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\TimeManagement\ApprovedCodes;
use App\Services\Hris\TimeManagement\DailyWages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Attendance Penalty, THP and Monthly / Daily of the salary item (the user, 14-12-2026). All people and amounts are fictional. */
class AttendancePenaltyTest extends HrisTestCase
{
    /** the tables of this test that HrisTestCase does not empty: cleaned before and after, so no other test sees a daily item */
    private function clean(): void
    {
        foreach (['attendance_penalties', 'daily_wage_results', 'daily_item_statuses', 'daily_items'] as $t) {
            DB::connection('hris')->table($t)->delete();
        }
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clean();
        foreach (['I01' => ['Individual', 'Income', ''], 'I12' => ['Editable', 'Income', ''], 'I13' => ['Individual', 'Income', ''], 'I31' => ['Individual', 'Income', ''],
            'D60' => ['System', 'Deduction', 'Attendance Penalty'], 'D61' => ['System', 'Deduction', 'Attendance Penalty'], 'D62' => ['Editable', 'Deduction', ''], 'I32' => ['System', 'Income', 'Attendance Payment']] as $k => [$m, $iod, $sys]) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => $iod, 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'sistem' => $sys]);
        }
        $this->master('/bpjs_tk', 'TK', ['jkk' => '0.54', 'jk' => '0.3', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1', 'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000']);
        $this->master('/bpjs_kesehatan', 'KS', ['perusahaan' => '4', 'karyawan' => '1', 'premi_maks' => '12000000', 'tipe_bpjs' => 'by Current Salary']);
        foreach ([[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]] as [$a, $b, $r]) {
            $this->master('/pph_ter', "2026|A|$a", ['kode_ter' => 'TER A', 'pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        $this->master('/pph_pajak', '2026|0', ['pendapatan_mulai' => '0', 'pendapatan_akhir' => '0', 'persentase' => '5']);
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        $this->master('/bank', 'BK1', []);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function item(string $code, array $more): void
    {
        $row = DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', $code)->first();
        DB::connection('hris')->table('master_records')->where('id', $row->id)->update(['data' => json_encode(array_merge(json_decode($row->data, true), $more))]);
    }

    private function employee(string $no, string $salary = '10000000'): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2025-01-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($id, $salary);

        return $id;
    }

    /** the totals of the employee in a fresh payroll of November 2026 */
    private function totals(array $ids): array
    {
        $run = $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-11', 'companies' => ['O01']])->assertOk()->json('data.id');
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        }

        return $out;
    }

    private function amount(array $t, string $code): string
    {
        foreach ($t['comp'] ?? [] as [$c, $a]) {
            if ($c === $code) {
                return (string) Q::n($a);
            }
        }

        return '0';
    }

    private function posted(string $type, array $data, string $no): int
    {
        $id = $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => $data])->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$id/approve", ['version' => 1])->assertOk();
        $this->api('POST', "transactions/$id/post", ['version' => 2])->assertOk();

        return $id;
    }

    private const ESS = 'http://ess.test/api';

    /**
     * the ESS attendance code master and the days of ESS (re-UAT 14-12-2026): E1 has Izin tugas kuliah (ACT021) on Mon 09-11 and
     * Tue 10-11 and on 20-11 (next cut-off period), WFH (ACT020) on 11-11; E2 has WFH only
     */
    private function fakeEss(bool $down = false): void
    {
        config(['hris_bridge.ess_api_url' => self::ESS, 'hris_bridge.service_key' => 'k-test-penalty']);
        if ($down) {
            Http::fake([self::ESS.'/*' => Http::response('down', 500)]);

            return;
        }
        $act = fn (string $nik, string $code, string $date) => ['nik' => $nik, 'kode_activity' => $code, 'date' => $date, 'time_in' => null, 'time_out' => null];
        Http::fake([
            self::ESS.'/hris/time_masters' => Http::response(['success' => true, 'data' => [
                'activities' => [['kode' => 'ACT001', 'nama' => 'Hadir', 'is_present' => true], ['kode' => 'ACT020', 'nama' => 'WFH', 'is_present' => false],
                    ['kode' => 'ACT021', 'nama' => 'Izin tugas kuliah', 'is_present' => false]],
                'shifts' => [], 'shift_assignments' => [],
            ]]),
            self::ESS.'/hris/time_rows' => Http::response(['success' => true, 'data' => ['shifts' => [], 'activities' => [
                $act('E1', 'ACT021', '2026-11-09'), $act('E1', 'ACT021', '2026-11-10'), $act('E1', 'ACT021', '2026-11-20'), $act('E1', 'ACT020', '2026-11-11'),
                $act('E2', 'ACT020', '2026-11-09'), $act('E1', 'ACT020', '2026-12-13'),
            ]]]),
        ]);
    }

    private function save(array $data)
    {
        return $this->api('POST', 'time/penalty-setup', $data + ['attendance_code' => 'ACT021', 'item_code' => 'D60', 'basis' => AttendancePenaltyController::ITEM, 'base_item_code' => 'I01',
            'divisor' => 25, 'active' => true, 'effective_from' => '2026-01-01']);
    }

    /**
     * The approved requests of ESS (findings A2-25): E1 has Izin tugas kuliah (ACT021) on 10-10-2026 approved by the last approver on
     * 20-10-2026 (in the November cut-off 16-10..15-11), and on 10-11-2026 approved on 18-11-2026 (the December cut-off).
     */
    private function fakeApprovals(bool $down = false): void
    {
        app()->instance(ApprovedCodes::class, new class($down) extends ApprovedCodes
        {
            private const ROWS = [['nik' => 'E1', 'date' => '2026-10-10', 'code' => 'ACT021', 'approved' => '2026-10-20'], ['nik' => 'E1', 'date' => '2026-11-10', 'code' => 'ACT021', 'approved' => '2026-11-18'],
                ['nik' => 'E1', 'date' => '2026-12-13', 'code' => 'ACT020', 'approved' => '2026-12-17']];

            public function __construct(private bool $down)
            {
            }

            public function approvedIn(array $niks, string $from, string $to): array
            {
                $this->error = $this->down ? 'The approved requests of ESS could not be read.' : null;
                $out = [];
                foreach (self::ROWS as $r) {
                    if (in_array($r['nik'], $niks, true) && $r['approved'] >= $from && $r['approved'] <= $to) {
                        $out[$r['nik']][] = ['date' => $r['date'], 'code' => $r['code'], 'approved' => $r['approved']];
                    }
                }

                return $this->down ? [] : $out;
            }

            public function requestDays(array $niks, string $from, string $to): array
            {
                $out = [];
                foreach (self::ROWS as $r) {
                    if (in_array($r['nik'], $niks, true) && $r['date'] >= $from && $r['date'] <= $to) {
                        $out[$r['nik']][$r['date']] = true;
                    }
                }

                return $this->down ? [] : $out;
            }
        });
    }

    private function calculate(string $period = '2026-11')
    {
        return $this->api('POST', 'time/daily-wages/calculate', ['period' => $period]);
    }

    private function ungenerate(): void
    {
        $run = DB::connection('hris')->table('payroll_runs')->where('type', 'Salary')->where('period', '2026-11')->first();
        $this->api('POST', "payroll/runs/{$run->id}/ungenerate", ['version' => (int) $run->version])->assertOk();
    }

    public function test_a_penalty_comes_into_the_payroll_only_after_daily_wages_calculation_by_the_date_of_the_last_approval(): void
    {
        $this->fakeEss();
        $this->fakeApprovals();
        $a = $this->employee('E1');
        $b = $this->employee('E2');
        $this->save([])->assertOk();
        // Add: one salary item and rule for many attendance codes at once (A2-24): one row each
        $this->save(['attendance_code' => null, 'attendance_codes' => ['ACT021', 'ACT020'], 'item_code' => 'D61', 'basis' => AttendancePenaltyController::FIXED, 'amount' => 50000,
            'base_item_code' => null, 'divisor' => null])->assertOk()->assertJsonCount(2, 'data.ids');
        $this->assertSame(3, DB::connection('hris')->table('attendance_penalties')->count());
        // no Daily Wages Calculation yet: no deduction in the payroll (A2-25)
        $t = $this->totals([$a]);
        $this->assertSame('0', $this->amount($t[$a], 'D60'));
        $this->ungenerate();
        // cut-off 16: November 2026 = 16-10-2026 to 15-11-2026. ACT021 of E1: 09-11 (no request: its own date) and 10-10 (approved
        // 20-10); 10-11 was approved on 18-11, so it belongs to December; 20-11 is December's. WFH (ACT020) only in D61.
        $this->calculate()->assertOk()->assertJsonPath('data.calculated', 2);
        $t = $this->totals([$a, $b]);
        // 10,000,000 / 25 (the divisor of the row, not the working days) x 2 days
        $this->assertSame('-800000', $this->amount($t[$a], 'D60'));
        $this->assertSame('-150000', $this->amount($t[$a], 'D61'));
        $this->assertSame('0', $this->amount($t[$b], 'D60'));
        $this->assertSame('-50000', $this->amount($t[$b], 'D61'));
        $this->assertSame((string) Q::sub($t[$b]['thp'], 900000), (string) Q::n($t[$a]['thp']));
        // the divisor is the user's per row (A2-24): 20
        $this->ungenerate();
        $row = DB::connection('hris')->table('attendance_penalties')->where('item_code', 'D60')->first();
        $this->save(['id' => $row->id, 'version' => $row->version, 'divisor' => 20])->assertOk();
        $this->save(['effective_from' => '2026-02-01', 'divisor' => 0])->assertStatus(422)->assertJsonValidationErrors('divisor');
        $this->save(['effective_from' => '2026-02-01', 'divisor' => null])->assertStatus(422)->assertJsonValidationErrors('divisor');
        $this->calculate()->assertOk();
        $this->assertSame('-1000000', $this->amount($this->totals([$a])[$a], 'D60'));
        // December: 10-11 (approved 18-11) and 20-11
        $this->calculate('2026-12')->assertOk();
        $this->assertSame(2, (int) DB::connection('hris')->table('daily_wage_results')->where('employee_id', $a)->where('period', '2026-12')->where('item_code', 'D60')->value('days'));
        // a processed month is not calculated again
        $this->calculate()->assertStatus(409);
        // an inactive newer row stops the penalty from its date
        $this->ungenerate();
        $this->save(['item_code' => 'D61', 'basis' => AttendancePenaltyController::FIXED, 'amount' => 50000, 'base_item_code' => null, 'divisor' => null, 'active' => false, 'effective_from' => '2026-11-01'])->assertOk();
        $this->calculate()->assertOk();
        $this->assertSame('-50000', $this->amount($this->totals([$a])[$a], 'D61'));
    }

    public function test_ess_that_cannot_be_read_stops_daily_wages_calculation_and_the_setup(): void
    {
        // ESS is down from the start (a second Http::fake would not replace the first)
        $this->fakeEss(true);
        $this->fakeApprovals(true);
        $a = $this->employee('E1');
        DB::connection('hris')->table('attendance_penalties')->insert(['leave_type' => 'ACT021', 'item_code' => 'D60', 'basis' => AttendancePenaltyController::ITEM, 'base_item_code' => 'I01',
            'divisor' => 25, 'effective_from' => '2026-01-01', 'is_active' => true, 'created_at' => now()]);
        // nothing is calculated and the screen says why; the payroll itself does not read ESS
        $this->calculate()->assertStatus(503)->assertJsonPath('code', 'ESS_UNAVAILABLE');
        $this->assertSame(0, DB::connection('hris')->table('daily_wage_results')->count());
        $this->assertSame('0', $this->amount($this->totals([$a])[$a], 'D60'));
        $this->save(['effective_from' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('attendance_code');
        $this->api('GET', 'time/penalty-setup')->assertOk()->assertJsonPath('data.codes', [])->assertJsonPath('data.divisor', 25);
    }
    public function test_an_item_with_thp_no_is_shown_and_taxed_but_not_in_the_take_home_pay(): void
    {
        $a = $this->employee('E1');
        $this->item('I12', ['thp' => 'No']);
        $this->posted('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '500000'], 'E1');
        $t = $this->totals([$a])[$a];
        $this->assertSame('500000', $this->amount($t, 'I12'));
        $this->assertSame((string) Q::n(10500000), (string) Q::n($t['gross']));
        $this->assertSame((string) Q::sub($t['gross'], $t['kesE'], $t['tkE'], $t['pph'], 500000), (string) Q::n($t['thp']));
        // an item without the setting stays in the take home pay (THP empty = Yes)
        $this->item('I12', ['thp' => '']);
        $run = DB::connection('hris')->table('payroll_runs')->where('type', 'Salary')->where('period', '2026-11')->first();
        $this->api('POST', "payroll/runs/{$run->id}/ungenerate", ['version' => (int) $run->version])->assertOk();
        $t = $this->totals([$a])[$a];
        $this->assertSame((string) Q::sub($t['gross'], $t['kesE'], $t['tkE'], $t['pph']), (string) Q::n($t['thp']));
    }

    public function test_a_daily_item_is_paid_by_attendance_and_a_monthly_item_never_reads_it(): void
    {
        $a = $this->employee('E1');
        $this->posted('/trn_personal_salary', ['tanggal_efektif' => '2026-11-01', 'upah_baru' => '10000000', 'sk_items' => '{"I13":"2000000","I31":"1000000"}'], 'E1');
        // I13 is Daily (no daily item of Attendance Payment needed to stop its monthly amount); I31 is a daily item but set to Monthly
        $this->item('I13', ['value_type' => 'Daily']);
        $this->item('I31', ['value_type' => 'Monthly']);
        $db = DB::connection('hris');
        foreach (['I13', 'I31'] as $c) {
            $db->table('daily_items')->insert(['item_code' => $c, 'is_active' => true, 'created_at' => now()]);
            $db->table('daily_wage_results')->insert(['employee_id' => $a, 'period' => '2026-11', 'item_code' => $c, 'date_from' => '2026-10-16', 'date_to' => '2026-11-15', 'days' => 3,
                'rate_encrypted' => app(SalaryVault::class)->seal(SalaryVault::purpose('daily_wage_results.rate_encrypted', $a), '100000'),
                'amount_encrypted' => app(SalaryVault::class)->seal(SalaryVault::purpose('daily_wage_results.amount_encrypted', $a), '300000'), 'is_active' => true, 'created_at' => now()]);
        }
        $this->assertSame(['I13'], array_keys(app(DailyWages::class)->items()));
        $t = $this->totals([$a])[$a];
        $this->assertSame('300000', $this->amount($t, 'I13'));
        $this->assertSame('1000000', $this->amount($t, 'I31'));
        // Attendance Payment refuses a Monthly item; the master refuses Monthly for an item paid per day
        $this->api('POST', 'time/daily-setup/item', ['item_code' => 'I31', 'active' => true, 'statuses' => []])->assertStatus(422)->assertJsonValidationErrors('item_code');
    }

    public function test_duplicates_and_wrong_items_are_refused(): void
    {
        $this->fakeEss();
        $this->save([])->assertOk();
        $this->save([])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        // another effective date of the same leave type and item is a new row
        $this->save(['effective_from' => '2026-12-01'])->assertOk();
        $row = DB::connection('hris')->table('attendance_penalties')->where('effective_from', '2026-12-01')->first();
        // editing a row onto the date of another is a duplicate too
        $this->save(['id' => $row->id, 'version' => $row->version, 'effective_from' => '2026-01-01'])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        // only a Deduction item calculated by Attendance Penalty; an ESS attendance code; the base item or the amount
        $this->save(['item_code' => 'D62'])->assertStatus(422)->assertJsonValidationErrors('item_code');
        $this->save(['attendance_code' => 'Absence (unpaid)'])->assertStatus(422)->assertJsonValidationErrors('attendance_code');
        $this->save(['basis' => 'Fixed amount per day', 'base_item_code' => null, 'effective_from' => '2026-06-01'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->assertSame(2, DB::connection('hris')->table('attendance_penalties')->count());
        $list = $this->api('GET', 'time/penalty-setup')->assertOk()->json('data');
        $this->assertSame(['D60', 'D61'], array_column($list['items'], 'code'));
        $this->assertSame(['ACT001', 'ACT020', 'ACT021'], array_column($list['codes'], 'code'));
        $this->assertSame('ACT021', $list['rows'][0]['attendance_code']);
        $this->assertSame('Izin tugas kuliah', $list['rows'][0]['attendance_name']);
        // the salary item master: Attendance Penalty is a Deduction and never Monthly
        $this->master('/group_komponen_gaji', 'G1', ['nama' => 'Group']);
        $this->api('POST', 'masters', ['collection' => '/komponen_gaji', 'data' => ['kode' => 'D70', 'nama' => 'Penalty', 'iod' => 'Income', 'type' => 'Upah', 'sistem' => 'Attendance Penalty',
            'metode' => 'Editable', 'kode_grup_komponen_gaji' => 'G1']])->assertStatus(422)->assertJsonValidationErrors('iod');
    }

    public function test_attendance_payment_takes_only_its_items_with_a_user_divisor_and_the_daily_cut_off_of_the_policy(): void
    {
        $this->fakeEss();
        $this->fakeApprovals();
        $a = $this->employee('E1');
        // only an item calculated by Attendance Payment (A2-24)
        $this->api('POST', 'time/daily-setup/item', ['item_code' => 'I13', 'active' => true, 'statuses' => ['ACT020']])->assertStatus(422)->assertJsonValidationErrors('item_code');
        $this->assertSame(['I32'], array_column($this->api('GET', 'time/daily-setup')->assertOk()->json('data.items'), 'code'));
        $pay = ['item_code' => 'I32', 'active' => true, 'statuses' => ['ACT020', 'ACT021'], 'basis' => DailyWages::PAY_BASE, 'base_item_code' => 'I01'];
        $this->api('POST', 'time/daily-setup/item', $pay)->assertStatus(422)->assertJsonValidationErrors('divisor');
        $this->api('POST', 'time/daily-setup/item', $pay + ['divisor' => 20])->assertOk();
        $this->assertSame('20', rtrim(rtrim((string) DB::connection('hris')->table('daily_items')->value('divisor'), '0'), '.'));
        // 10,000,000 / 20 x 3 days (WFH 11-11, ACT021 09-11 and the one approved on 20-10)
        $this->calculate()->assertOk();
        $this->assertSame('1500000', $this->amount($this->totals([$a])[$a], 'I32'));
        // Payroll Policy > Daily cut-off (A2-22): 1 = the calendar month; the Monthly cut-off stays
        $this->api('PUT', 'policies/pay', ['version' => 0, 'data' => ['daily_cutoff' => 29]])->assertStatus(422)->assertJsonValidationErrors('daily_cutoff');
        $this->api('PUT', 'policies/pay', ['version' => 0, 'data' => ['daily_cutoff' => 1]])->assertOk();
        $this->api('GET', 'time/daily-setup')->assertOk()->assertJsonPath('data.default_cutoff', 1);
        $this->api('GET', 'time/daily-wages/employees', ['period' => '2026-12'])->assertOk()->assertJsonPath('data.rows.0.from', '2026-12-01');
    }

    public function test_an_item_calculated_by_another_module_is_saved_with_the_method_system(): void
    {
        $this->master('/group_komponen_gaji', 'G1', ['nama' => 'Group']);
        $item = ['kode' => 'D71', 'nama' => 'Penalty', 'iod' => 'Deduction', 'type' => 'Upah', 'sistem' => 'Attendance Penalty', 'metode' => 'Editable', 'kode_grup_komponen_gaji' => 'G1'];
        $row = $this->api('POST', 'masters', ['collection' => '/komponen_gaji', 'data' => $item])->assertStatus(201)->json('data');
        $this->assertSame('System', json_decode((string) DB::connection('hris')->table('master_records')->where('record_key', 'D71')->value('data'), true)['metode']);
        // the form sends System once Calculated by another module is chosen (findings A2-23: it could not be saved)
        $this->api('PUT', 'masters/'.$row['id'], ['version' => $row['version'], 'status' => 'Active', 'data' => ['nama' => 'Penalty 2', 'metode' => 'System']])->assertOk();
        // System without Calculated by another module is refused
        $this->api('POST', 'masters', ['collection' => '/komponen_gaji', 'data' => ['kode' => 'D72', 'sistem' => '', 'metode' => 'System'] + $item])->assertStatus(422)->assertJsonValidationErrors('metode');
    }

    public function test_a_request_counts_in_the_cut_off_of_its_last_approval_and_the_cut_off_is_global(): void
    {
        $this->fakeEss();
        $this->fakeApprovals();
        $a = $this->employee('E1');
        $this->api('POST', 'time/daily-setup/item', ['item_code' => 'I32', 'active' => true, 'statuses' => ['ACT020'], 'basis' => DailyWages::PAY_FIXED, 'amount' => 100000])->assertOk();
        // the user's example (O-26): daily cut-off 16; WFH for 13-12-2026 approved on 17-12-2026 is paid in January, not December
        $this->calculate('2026-12')->assertOk();
        $days = fn (string $p) => DB::connection('hris')->table('daily_wage_results')->where('employee_id', $a)->where('period', $p)->where('item_code', 'I32')->first();
        $this->assertSame(0, (int) $days('2026-12')->days);
        $this->calculate('2027-01')->assertOk();
        $this->assertSame(1, (int) $days('2027-01')->days);
        $this->assertSame(['2026-12-13' => 'ACT020 approved 2026-12-17'], json_decode((string) $days('2027-01')->data, true));
        // the cut-off is global (O-27): no day per company; an old stored day is ignored
        $this->api('POST', 'time/daily-setup/cutoff', ['company_code' => 'O01', 'cutoff_day' => 1])->assertStatus(422)->assertJsonPath('code', 'CUTOFF_GLOBAL');
        DB::connection('hris')->table('daily_cutoffs')->insert(['company_code' => 'O01', 'cutoff_day' => 1, 'created_at' => now()]);
        try {
            $this->api('GET', 'time/daily-wages/employees', ['period' => '2026-12'])->assertOk()->assertJsonPath('data.rows.0.from', '2026-11-16');
        } finally {
            DB::connection('hris')->table('daily_cutoffs')->delete();
        }
        // Upload Other Income takes only Editable items (O-28): an item calculated by another module is refused
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'D60', 'upah' => '50000']])->assertStatus(422)
            ->assertJsonPath('errors.kode_komponen_gaji.0', 'D60 is not an Editable item: it is calculated by Attendance Penalty.');
    }
}

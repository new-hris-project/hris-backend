<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** UAT notes 11-12-2026 (Loan, Termination, New Hire stage II, PCN). All people in these tests are fictional. */
class UatNotesTest extends HrisTestCase
{
    private const TERM = ['tanggal_pengajuan' => '2026-12-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30', 'hitung_pesangon' => 'No'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01'], '/department' => ['D1'], '/posisi' => ['J1'], '/tingkat_jabatan' => ['C2'], '/lokasi' => ['KP01'], '/tipe_pinjaman' => ['L01']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, 'Name '.$k);
            }
        }
        $this->master('/__terminasi', 'T1', 'Resign', ['kategori' => 'Voluntary']);
        $this->master('/__terminasi', 'T2', 'End of contract', ['kategori' => 'End of Contract', 'tipe_karyawan' => 'CON, PRB']);
        $this->master('/tipe_karyawan', 'PMN', 'Permanent');
        DB::connection('hris')->table('employees')->insert(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C2', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'join_date' => '2020-01-01', 'created_at' => HrisTime::now()]);
        // payroll November 2026 is closed: December is the open payroll month
        DB::connection('hris')->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2026-11', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, string $name, array $data = []): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function add(string $type, array $data)
    {
        return $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => $data]);
    }

    private function act(int $id, string $action)
    {
        return $this->api('POST', "transactions/$id/$action", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')]);
    }

    public function test_a_loan_cannot_start_in_a_closed_payroll_month(): void
    {
        $loan = ['loan_type' => 'L01', 'handover_date' => '2026-11-01', 'total' => '1200000', 'tenor' => '12', 'amount_per_month' => '100000'];
        $this->add('/employee_loan', ['effective_date' => '2026-11-01'] + $loan)->assertStatus(422)
            ->assertJsonPath('errors.effective_date.0', 'Payroll 2026-11 is closed. The first deduction period must be in 2026-12 or later.');
        $this->add('/employee_loan', ['effective_date' => '2026-12-01'] + $loan)->assertStatus(201);
    }

    public function test_a_loan_type_can_be_limited_to_locations_and_job_levels(): void
    {
        // the user, 12-12-2026: Loan Type › Allowed Locations / Allowed Job Levels; empty = any
        $loan = ['loan_type' => 'L01', 'handover_date' => '2026-12-01', 'effective_date' => '2026-12-01', 'total' => '1200000', 'tenor' => '12', 'amount_per_month' => '100000'];
        $this->master('/lokasi', 'KP02', 'Name KP02');
        $this->master('/tingkat_jabatan', 'E1', 'Name E1');
        $this->master('/tipe_pinjaman', 'L01', 'Name L01', ['allowed_locations' => 'KP02']);
        $this->add('/employee_loan', $loan)->assertStatus(422)->assertJsonPath('errors.loan_type.0', 'This loan type is not for work location KP01 (Loan Type › Allowed Locations).');
        $this->master('/tipe_pinjaman', 'L01', 'Name L01', ['allowed_locations' => 'KP01,KP02', 'allowed_levels' => 'E1']);
        $this->add('/employee_loan', $loan)->assertStatus(422)->assertJsonPath('errors.loan_type.0', 'This loan type is not for job level C2 (Loan Type › Allowed Job Levels).');
        $this->master('/tipe_pinjaman', 'L01', 'Name L01', ['allowed_locations' => 'KP01', 'allowed_levels' => 'C2,E1']);
        $this->add('/employee_loan', $loan)->assertStatus(201);
    }

    public function test_the_loan_type_members_of_the_user_are_filled_and_a_loan_outside_them_is_refused(): void
    {
        // the user, 12-12-2026: Motor all locations but OF*, levels C1-C5 and D1-D4; FKO only OF* locations, grades E-I; FKMK inactive
        $this->master('/lokasi', 'OF01-01', 'Office');
        foreach (['C5', 'D4', 'E1', 'I2', 'J'] as $l) {
            $this->master('/tingkat_jabatan', $l, 'Name '.$l);
        }
        $this->master('/tipe_pinjaman', 'L03', 'PINJAMAN MOTOR');
        $this->master('/tipe_pinjaman', 'L09', 'PINJAMAN FKO');
        $this->master('/tipe_pinjaman', 'L02', 'PINJAMAN FKMK');
        $dir = sys_get_temp_dir().'/uat1212-'.uniqid();
        $this->artisan('hris:uat-1212-fix', ['--loan-types' => true, '--dry' => true])->assertSuccessful();
        $this->assertSame('Active', DB::connection('hris')->table('master_records')->where('collection', '/tipe_pinjaman')->where('record_key', 'L02')->value('status'));
        $this->artisan('hris:uat-1212-fix', ['--loan-types' => true, '--backup' => $dir])->assertSuccessful();
        $data = fn (string $k) => json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/tipe_pinjaman')->where('record_key', $k)->value('data'), true);
        $this->assertStringNotContainsString('OF01-01', $data('L03')['allowed_locations']);
        $this->assertContains('KP01', explode(',', $data('L03')['allowed_locations']));
        $this->assertSame(['C2', 'C5', 'D4'], array_values(array_intersect(explode(',', $data('L03')['allowed_levels']), ['C2', 'C5', 'D4', 'E1', 'J'])));
        $this->assertSame(['OF01-01', 'E1,I2'], [$data('L09')['allowed_locations'], $data('L09')['allowed_levels']]);
        $this->assertSame('Inactive', DB::connection('hris')->table('master_records')->where('collection', '/tipe_pinjaman')->where('record_key', 'L02')->value('status'));
        $loan = fn (string $type) => ['loan_type' => $type, 'handover_date' => '2026-12-01', 'effective_date' => '2026-12-01', 'total' => '1200000', 'tenor' => '12', 'amount_per_month' => '100000'];
        $this->add('/employee_loan', $loan('L09'))->assertStatus(422)->assertJsonPath('errors.loan_type.0', 'This loan type is not for work location KP01 (Loan Type › Allowed Locations).');
        $this->add('/employee_loan', $loan('L03'))->assertStatus(201);
    }

    public function test_termination_dates_follow_the_open_payroll_month_and_the_notice_is_not_checked(): void
    {
        $this->master('/policy', 'trm', 'Termination', ['notice' => 30]);
        $this->add('/employee_termination', ['tanggal_efektif' => '2026-11-29', 'tanggal_kerja_terakhir' => '2026-11-28'] + self::TERM)->assertStatus(422)
            ->assertJsonPath('errors.tanggal_efektif.0', 'Payroll 2026-11 is closed. The effective date can be 2026-11-30 at the earliest.');
        // applied 1 December, effective 30 November: no notice is checked any more
        $id = $this->add('/employee_termination', ['tanggal_efektif' => '2026-11-30', 'tanggal_kerja_terakhir' => '2026-11-29'] + self::TERM)->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$id/cancel", ['version' => 1, 'reason' => 'Test'])->assertOk();

        // a termination of February 2028 is saved and approved, and posted only when payroll February 2028 is open
        $later = $this->add('/employee_termination', ['tanggal_efektif' => '2028-02-29', 'tanggal_kerja_terakhir' => '2028-02-28'] + self::TERM)->assertStatus(201)->json('data.id');
        $this->act($later, 'approve')->assertOk();
        $this->act($later, 'post')->assertStatus(409)
            ->assertJsonPath('message', 'The effective date of this termination is in 2028-02. It can be posted when payroll 2028-02 is the open payroll (now 2026-12).');
    }

    public function test_a_termination_reason_can_be_limited_to_employment_types(): void
    {
        $this->add('/employee_termination', ['kode_terminasi' => 'T2'] + self::TERM)->assertStatus(422)
            ->assertJsonPath('errors.kode_terminasi.0', 'This termination reason is for employment type CON, PRB only; this employee is PMN.');
        $this->add('/employee_termination', self::TERM)->assertStatus(201);
    }
}

<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Re-UAT 13-12-2026 of Termination (tester's BRD) and the PCN organization by work location. All people are made up. */
class TerminationReUatTest extends HrisTestCase
{
    private const TERM = ['tanggal_pengajuan' => '2026-12-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30', 'hitung_pesangon' => 'No'];

    private int $e1;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01'], '/department' => ['D1', 'D2', 'D3'], '/posisi' => ['J1'], '/tingkat_jabatan' => ['C2'], '/lokasi' => ['KP01', 'KP02', 'KP03']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, 'Name '.$k);
            }
        }
        $this->master('/__terminasi', 'T1', 'Resign', ['kategori' => 'Voluntary']);
        $this->master('/tipe_karyawan', 'PMN', 'Permanent');
        $this->master('/pcn_type', 'P-Free', 'Free');
        $this->master('/pph_template', 'TP1', 'Name TP1', ['companies' => 'O01']);
        $this->e1 = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01',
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

    private function salaryRun(string $period, string $status): int
    {
        $db = DB::connection('hris');
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => $period, 'status' => 'Processed', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);

        return $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $this->e1, 'status' => $status, 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
    }

    public function test_a_processed_salary_of_the_effective_month_refuses_the_save(): void
    {
        $result = $this->salaryRun('2026-12', 'Processed');
        $this->add('/employee_termination', self::TERM)->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0',
            'The salary payroll of 2026-12 is already processed for this employee. Payroll must be unprocessed before the termination is entered: ungenerate the payroll of 2026-12 in Payroll Process first.');
        // a later month counts too
        $this->add('/employee_termination', ['tanggal_efektif' => '2026-11-30', 'tanggal_kerja_terakhir' => '2026-11-30'] + self::TERM)->assertStatus(422)
            ->assertJsonPath('errors.tanggal_efektif.0', fn ($m) => str_contains($m, 'payroll of 2026-12 is already processed'));
        // the effective month posted (a late resignation, the user 12-12-2026) does not block; the closed month rule still applies
        DB::connection('hris')->table('payroll_results')->where('id', $result)->update(['status' => 'Posted']);
        $this->add('/employee_termination', self::TERM)->assertStatus(201);
    }

    public function test_a_leave_or_pcn_after_the_effective_date_refuses_the_save_and_a_canceled_one_does_not(): void
    {
        $db = DB::connection('hris');
        $leave = $db->table('transactions')->insertGetId(['type' => '/leave_schedule', 'number' => 'LV/2027/0001', 'employee_id' => $this->e1, 'transaction_date' => '2026-12-10',
            'effective_date' => '2026-12-31', 'effective_to' => '2027-01-04', 'status' => 'Approved', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->add('/employee_termination', self::TERM)->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0',
            'Leave / permit LV/2027/0001 of 31-12-2026 to 04-01-2027 (Approved) is after the effective date 31-12-2026. Cancel that record or choose a later effective date.');
        $db->table('transactions')->where('id', $leave)->update(['status' => 'Canceled']);
        $pcn = $db->table('transactions')->insertGetId(['type' => '/employee_movement', 'number' => 'PCN/1', 'employee_id' => $this->e1, 'transaction_date' => '2026-12-10',
            'effective_date' => '2027-01-01', 'status' => 'Open', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->add('/employee_termination', self::TERM)->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0', fn ($m) => str_starts_with($m, 'PCN PCN/1 of 01-01-2027 (In Progress) is after'));
        $db->table('transactions')->where('id', $pcn)->update(['status' => 'Deleted']);
        // overtime of a day after the effective date
        $db->table('attendance_days')->insert(['employee_id' => $this->e1, 'work_date' => '2027-01-02', 'status_code' => 'Present', 'overtime_minutes' => 120, 'created_at' => HrisTime::now()]);
        $this->add('/employee_termination', self::TERM)->assertStatus(422)
            ->assertJsonPath('errors.tanggal_efektif.0', 'Overtime of 02-01-2027 is after the effective date 31-12-2026. Remove that overtime or choose a later effective date.');
        $this->add('/employee_termination', ['tanggal_efektif' => '2027-01-02'] + self::TERM)->assertStatus(201);
    }

    public function test_a_medical_claim_with_a_document_date_after_the_effective_date_refuses_the_save(): void
    {
        $db = DB::connection('hris');
        $claim = $db->table('module_records')->insertGetId(['collection' => '/medical_claim_payroll', 'record_key' => 'MC-9001', 'employee_id' => $this->e1, 'record_date' => '2027-01-03',
            'status' => 'Open', 'data' => '{}', 'version' => 1, 'created_at' => HrisTime::now()]);
        $this->add('/employee_termination', self::TERM)->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0',
            'Medical claim MC-9001 has the document date 03-01-2027, after the effective date 31-12-2026. The document date of a medical claim must be on or before the effective date: cancel the claim or choose a later effective date.');
        // on the effective date itself is allowed
        $db->table('module_records')->where('id', $claim)->update(['record_date' => '2026-12-31']);
        $this->add('/employee_termination', self::TERM)->assertStatus(201);
    }

    /** Finding A4-30 (17-12-2026): a salary of the effective month posted with this termination keeps it approved. */
    public function test_a_salary_posted_with_the_termination_refuses_unapprove_and_unpost(): void
    {
        $id = $this->add('/employee_termination', self::TERM)->assertStatus(201)->json('data.id');
        $row = fn () => DB::connection('hris')->table('transactions')->where('id', $id)->first(['status', 'version']);
        $this->api('POST', "transactions/$id/approve", ['version' => $row()->version])->assertOk();
        $undo = fn () => $row()->status === 'Posted'
            ? $this->api('POST', "transactions/$id/unpost", ['version' => $row()->version, 'reason' => 'Test'])
            : $this->api('POST', "transactions/$id/unapprove", ['version' => $row()->version, 'reason' => 'Test']);
        // the salary of December was processed with the resign date of this termination, then posted
        $result = $this->salaryRun('2026-12', 'Posted');
        DB::connection('hris')->table('payroll_results')->where('id', $result)->update(['resign_date' => '2026-12-31']);
        $undo()->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'The salary of 2026-12 is already processed (2026-12 is posted)'));
        $this->assertContains($row()->status, ['Approved', 'Posted']);
        // a salary posted before the termination was known (a late resignation) does not keep it
        DB::connection('hris')->table('payroll_results')->where('id', $result)->update(['resign_date' => null]);
        $undo()->assertOk();
    }

    public function test_the_last_working_date_defaults_to_the_effective_date(): void
    {
        $data = self::TERM;
        unset($data['tanggal_kerja_terakhir']);
        $id = $this->add('/employee_termination', $data)->assertStatus(201)->json('data.id');
        $saved = json_decode((string) DB::connection('hris')->table('transactions')->where('id', $id)->value('data'), true);
        $this->assertSame('2026-12-31', $saved['tanggal_kerja_terakhir']);
    }

    public function test_the_pcn_organization_must_be_one_of_the_work_location(): void
    {
        // Department by Location: KP02 has D2 only; KP03 has no rows (does not limit)
        $this->master('/trn_department', 'D2|KP02', 'D2 - KP02', ['kode_department' => 'D2', 'kode_lokasi' => 'KP02']);
        $this->master('/trn_department', 'D1|KP01', 'D1 - KP01', ['kode_department' => 'D1', 'kode_lokasi' => 'KP01']);
        $pcn = fn (array $d) => $this->add('/employee_movement', $d + ['tipe_pcn' => 'P-Free', 'tanggal_efektif' => '2026-12-15', 'tanggal_awal_lokasi_fisik' => '2026-12-15']);
        $pcn(['after_department' => 'D3'])->assertStatus(422)
            ->assertJsonPath('errors.after_department.0', 'The organization D3 - Name D3 is not an organization of work location KP01 - Name KP01 (Department by Location).');
        $pcn(['after_location' => 'KP02'])->assertStatus(422)
            ->assertJsonPath('errors.after_department.0', 'The organization D1 - Name D1 is not an organization of work location KP02 - Name KP02 (Department by Location): choose the organization at the new work location.');
        $pcn(['after_location' => 'KP03', 'after_department' => 'D3'])->assertJsonMissingPath('errors.after_department');
        $pcn(['after_location' => 'KP02', 'after_department' => 'D2'])->assertJsonMissingPath('errors.after_department');
    }
}

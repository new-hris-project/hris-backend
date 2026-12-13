<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeDetails;
use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/** All people, numbers and amounts in these tests are fictional. */
class MedicalAndChangeTest extends HrisTestCase
{
    private function staff(string $no, string $level, string $join, string $gender = 'Female'): int
    {
        return DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => "PERSON $no", 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => $level, 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => $join,
            'gender' => $gender, 'birth_date' => '1990-01-02', 'religion_code' => 'R1', 'marital_status_code' => 'M1', 'created_at' => HrisTime::now()]);
    }

    private function master(string $c, string $k, string $name, array $data): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $name, 'status' => 'Active', 'data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    public function test_medical_limits_follow_the_plafon_master_and_requests_count_as_used(): void
    {
        $a = $this->staff('0012', 'C1', '2020-01-01');
        $b = $this->staff('0013', 'C1', '2026-04-10', 'Male');
        $this->staff('0014', 'C1', '2020-01-01');
        $this->master('/ess_medical_type', 'RJ', 'Outpatient', ['kode' => 'RJ', 'gender' => 'All']);
        $this->master('/ess_medical_type', 'PN', 'Delivery', ['kode' => 'PN', 'gender' => 'Female']);
        $this->master('/ess_medical_plafon', 'RJ|2025-01-01|C1', 'RJ', ['kode_medical' => 'RJ', 'level' => 'C1', 'start_date' => '2025-01-01', 'plafon' => '6000000', 'plafon_proporsional' => 'Yes']);
        $this->master('/ess_medical_plafon', 'RJ|2027-01-01|C1', 'RJ', ['kode_medical' => 'RJ', 'level' => 'C1', 'start_date' => '2027-01-01', 'plafon' => '9000000', 'plafon_proporsional' => 'Yes']);
        $this->master('/ess_medical_plafon', 'PN|2025-01-01|C1', 'PN', ['kode_medical' => 'PN', 'level' => 'C1', 'start_date' => '2025-01-01', 'plafon' => '7319555', 'plafon_proporsional' => 'No']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $this->master('/ess_medical_template', 'MED-A', 'Medical A', ['kode' => 'MED-A']);
        foreach (['0012', '0013'] as $no) {
            $this->api('POST', 'modules/records', ['collection' => '/ess_medical_template_assignment', 'request_id' => (string) \Illuminate\Support\Str::uuid(), 'employee_no' => $no, 'data' => ['template' => 'MED-A']])->assertStatus(201);
        }
        $this->master('/ess_medical_type', 'X', 'X', ['kode' => 'X']);
        $req = $this->api('POST', 'modules/records', ['collection' => '/ess_medical_request', 'request_id' => (string) \Illuminate\Support\Str::uuid(), 'employee_no' => '0012',
            'data' => ['kode_medical_type' => 'RJ', 'nama_pasien' => 'Pasien', 'hubungan' => 'Employee', 'tgl_dokumen' => '2026-05-05', 'diagnosa' => 'Flu', 'klaim_total' => '250000']])->assertStatus(201)->json('data');
        $this->api('POST', 'modules/records/'.$req['id'].'/status', ['version' => $req['version'], 'status' => 'Approved'])->assertOk();
        $this->assertStringNotContainsString('250000', json_encode(DB::connection('hris')->table('module_records')->get()));

        $this->api('POST', 'medical/generate', ['year' => 2026])->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.no_template', 1);
        $rows = collect($this->api('GET', 'medical/balances?year=2026')->assertOk()->json('data'))->map(fn ($r) => [$r['employee_no'], $r['medical_type'], $r['limit'], $r['used'], $r['remaining']])->all();
        $this->assertSame([['0012', 'PN', '7319555', '0', '7319555'], ['0012', 'RJ', '6000000', '250000', '5750000'], ['0013', 'RJ', '4500000', '0', '4500000']], $rows);
        $this->assertStringNotContainsString('7319555', json_encode(DB::connection('hris')->table('medical_balances')->get()));
        // Medical Recap: a claim is revised while open, another is rejected; per employee and medical type of the period
        $add = fn (string $date, string $amount) => $this->api('POST', 'modules/records', ['collection' => '/ess_medical_request', 'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'employee_no' => '0012', 'data' => ['kode_medical_type' => 'RJ', 'nama_pasien' => 'Pasien', 'hubungan' => 'Employee', 'tgl_dokumen' => $date, 'diagnosa' => 'Flu', 'klaim_total' => $amount]])->assertStatus(201)->json('data');
        $open = $add('2026-06-10', '400000');
        $this->api('PUT', 'modules/records/'.$open['id'], ['version' => $open['version'], 'data' => ['kode_medical_type' => 'RJ', 'nama_pasien' => 'Pasien', 'hubungan' => 'Employee',
            'tgl_dokumen' => '2026-06-10', 'diagnosa' => 'Flu', 'klaim_total' => '300000']])->assertOk();
        $no = $add('2026-06-12', '100000');
        $this->api('POST', 'modules/records/'.$no['id'].'/status', ['version' => $no['version'], 'status' => 'Rejected', 'reason' => 'No receipt'])->assertOk();
        $recap = fn (string $q) => collect($this->api('GET', 'medical/recap?'.$q)->assertOk()->json('data'))
            ->map(fn ($r) => [$r['employee_no'], $r['medical_type_name'], $r['claims'], $r['claimed'], $r['approved'], $r['open'], $r['rejected'], $r['limit'], $r['remaining']])->all();
        $this->assertSame([['0012', 'Outpatient', 3, '650000', '250000', '300000', '100000', '6000000', '5750000']], $recap('year=2026'));
        $this->assertSame([['0012', 'Outpatient', 2, '400000', '0', '300000', '100000', '6000000', '5750000']], $recap('year=2026&from=6&to=6'));
        $run = $this->api('POST', 'medical/generate', ['year' => 2026, 'employee_no' => '0012'])->assertOk()->assertJsonPath('data.replaced', 1)->json('data.id');
        $this->assertSame(3, count($this->api('GET', 'medical/balances?year=2026')->json('data')));
        $this->assertSame(2, DB::connection('hris')->table('medical_balances')->where('status', 'Replaced')->count());
        $this->api('POST', "medical/runs/$run/unpost", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'Unposted');
        $this->api('POST', "medical/runs/$run/unpost", ['version' => 2])->assertStatus(409);
        $this->assertSame(['0013'], array_column($this->api('GET', 'medical/balances?year=2026')->json('data'), 'employee_no'));

        $this->account('view1', $this->group('VW', 'Ordinary', ['/generate_medical' => []]));
        $this->signIn('view1')->assertOk();
        $this->api('GET', 'medical/balances?year=2026')->assertOk();
        $this->api('POST', 'medical/generate', ['year' => 2026])->assertStatus(403);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_unposting_a_medical_run_only_touches_the_employees_of_the_data_scope(): void
    {
        $a = $this->staff('0012', 'C1', '2020-01-01');
        $b = $this->staff('0013', 'C1', '2020-01-01');
        DB::connection('hris')->table('employees')->where('employee_no', '0012')->update(['physical_location_code' => 'KP01']);
        DB::connection('hris')->table('employees')->where('employee_no', '0013')->update(['physical_location_code' => 'KP02']);
        $this->master('/ess_medical_type', 'RJ', 'Outpatient', ['kode' => 'RJ', 'gender' => 'All']);
        $this->master('/ess_medical_plafon', 'RJ|2025-01-01|C1', 'RJ', ['kode_medical' => 'RJ', 'level' => 'C1', 'start_date' => '2025-01-01', 'plafon' => '6000000', 'plafon_proporsional' => 'Yes']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $this->master('/ess_medical_template', 'MED-A', 'Medical A', ['kode' => 'MED-A']);
        foreach (['0012', '0013'] as $no) {
            $this->api('POST', 'modules/records', ['collection' => '/ess_medical_template_assignment', 'request_id' => (string) \Illuminate\Support\Str::uuid(), 'employee_no' => $no, 'data' => ['template' => 'MED-A']])->assertStatus(201);
        }
        $run = $this->api('POST', 'medical/generate', ['year' => 2026])->assertOk()->assertJsonPath('data.created', 2)->json('data.id');

        $g = $this->group('KP1', 'Ordinary', ['/generate_medical' => ['Add', 'Unpost']], ['member_rule' => '{"trustee":"Selected"}', 'criteria' => '{"loc":true,"jl":false,"dep":false}', 'data_scope' => '{"loc":["KP01"]}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('kp1', $g);
        $this->signIn('kp1')->assertOk();
        // the run is visible, but only the limits of KP01 stop counting; the run stays Posted because KP02 still has limits
        $this->assertContains((int) $run, array_map('intval', array_column($this->api('GET', 'medical/runs')->assertOk()->json('data'), 'id')));
        $this->api('POST', "medical/runs/$run/unpost", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame(['Unposted'], DB::connection('hris')->table('medical_balances')->where('employee_id', $a)->pluck('status')->unique()->all());
        $this->assertSame(['Active'], DB::connection('hris')->table('medical_balances')->where('employee_id', $b)->pluck('status')->unique()->all());
        // nothing left in the scope: refused
        $this->api('POST', "medical/runs/$run/unpost", ['version' => 1])->assertStatus(403);
    }

    public function test_a_data_change_is_only_applied_when_posted_and_can_be_taken_back(): void
    {
        $e = $this->staff('0012', 'C1', '2020-01-01');
        $other = $this->staff('0013', 'C1', '2020-01-01');
        foreach (['/agama' => ['R1', 'Agama Satu'], '/status_pernikahan' => ['M1', 'Belum Menikah']] as $c => [$k, $n]) {
            $this->master($c, $k, $n, ['kode' => $k, 'nama' => $n]);
        }
        $this->master('/agama', 'R2', 'Agama Dua', ['kode' => 'R2', 'nama' => 'Agama Dua']);
        $card = fn (int $id, string $no) => DB::connection('hris')->table('employee_details')->insert(app(EmployeeDetails::class)->sealed('number', 'employee:id_card', $no) + ['employee_id' => $id, 'section' => 'id_card', 'sequence' => 1,
            'type_code' => 'KTP', 'data' => json_encode(['tipe' => 'KTP']), 'is_active' => true, 'created_at' => HrisTime::now()]);
        $card($e, '3171000000000012');
        $card($other, '3171000000000013');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $add = fn (array $changes) => $this->api('POST', 'data-changes', ['employee_no' => '0012', 'effective_date' => '2026-12-01', 'reason' => 'Koreksi', 'document' => 'KK.pdf', 'changes' => $changes]);
        $add([['field' => 'kode_agama', 'to' => 'R1']])->assertStatus(422);
        $add([['field' => 'base_salary', 'to' => '1']])->assertStatus(422);
        // a KTP of another active employee is refused at once (11-12-2026), not only when the change is posted
        $this->assertSame('KTP: this number is used by another active employee.', $add([['field' => '__idcard', 'type' => 'KTP', 'to' => '3171000000000013']])->assertStatus(422)->json('errors')['changes.0.to'][0]);
        $add([['field' => '__idcard', 'type' => 'KTP', 'to' => '3171000000000015']])->assertStatus(201);
        $r = $this->api('GET', 'data-changes')->json('data.0');
        $this->assertSame('3171000000000015', $r['changes'][0]['to']);
        $this->api('POST', "data-changes/{$r['id']}/approve", ['version' => 1])->assertOk();
        $this->api('POST', "data-changes/{$r['id']}/cancel", ['version' => 2])->assertOk();

        $x = $add([['field' => 'kode_agama', 'to' => 'Agama Dua'], ['field' => 'nama', 'to' => ' person  baru '], ['field' => '__idcard', 'type' => 'KTP', 'to' => '3171 0000 0000 9999']])->assertStatus(201)->json('data');
        $add([['field' => 'nama', 'to' => 'X']])->assertStatus(409);
        $this->assertSame([['kode_agama', 'R1', 'R2'], ['nama', 'PERSON 0012', 'PERSON BARU']], array_map(fn ($c) => [$c['field'], $c['from'], $c['to']], array_slice($x['changes'], 0, 2)));
        $this->assertSame('PERSON 0012', DB::connection('hris')->table('employees')->where('id', $e)->value('full_name'));
        $this->api('POST', "data-changes/{$x['id']}/approve", ['version' => 1])->assertOk();
        $this->api('POST', "data-changes/{$x['id']}/post", ['version' => 2])->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame(['PERSON BARU', 'R2', '9999'], [DB::connection('hris')->table('employees')->where('id', $e)->value('full_name'), DB::connection('hris')->table('employees')->where('id', $e)->value('religion_code'),
            DB::connection('hris')->table('employee_details')->where('employee_id', $e)->value('number_last4')]);
        $this->api('POST', "data-changes/{$x['id']}/unpost", ['version' => 3])->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->assertSame(['PERSON 0012', '0012'], [DB::connection('hris')->table('employees')->where('id', $e)->value('full_name'), DB::connection('hris')->table('employee_details')->where('employee_id', $e)->value('number_last4')]);
        $this->assertStringNotContainsString('9999', json_encode(DB::connection('hris')->table('personal_data_changes')->get()).json_encode(DB::connection('hris')->table('audit_logs')->get()));

        $this->account('view1', $this->group('VW', 'Ordinary', ['/personal_data_change' => []]));
        $this->signIn('view1')->assertOk();
        $this->api('GET', 'data-changes')->assertOk()->assertJsonCount(2, 'data');
        $this->api('POST', "data-changes/{$x['id']}/post", ['version' => 4])->assertStatus(403);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_start_date_is_changed_through_a_data_change_request(): void
    {
        $e = $this->staff('0012', 'C1', '2020-01-01');
        DB::connection('hris')->table('employees')->where('id', $e)->update(['start_date' => '2020-01-01', 'resign_date' => '2026-12-31']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $add = fn (string $to) => $this->api('POST', 'data-changes', ['employee_no' => '0012', 'effective_date' => '2026-12-01', 'reason' => 'Transfer', 'changes' => [['field' => 'tanggal_awal', 'to' => $to]]]);
        $add('2019-12-31')->assertStatus(422);
        $add('2027-01-01')->assertStatus(422);
        $add('31-10-2026')->assertStatus(422);
        $x = $add('2026-11-01')->assertStatus(201)->json('data');
        $this->assertSame(['tanggal_awal', '2020-01-01', '2026-11-01'], [$x['changes'][0]['field'], $x['changes'][0]['from'], $x['changes'][0]['to']]);
        $start = fn () => DB::connection('hris')->table('employees')->where('id', $e)->value('start_date');
        $this->assertSame('2020-01-01', $start());
        $this->api('POST', "data-changes/{$x['id']}/approve", ['version' => 1])->assertOk();
        $this->api('POST', "data-changes/{$x['id']}/post", ['version' => 2])->assertOk();
        $this->assertSame('2026-11-01', $start());
        $this->api('POST', "data-changes/{$x['id']}/unpost", ['version' => 3])->assertOk();
        $this->assertSame('2020-01-01', $start());
    }
}

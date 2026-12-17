<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Termination and PCN. All people in these tests are fictional. */
class EmployeePostingTest extends HrisTestCase
{
    private const TERM = ['tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01', 'J26'], '/department' => ['D1', 'D2'], '/posisi' => ['J1', 'J2', 'J3'], '/tingkat_jabatan' => ['B2', 'C1', 'C2', 'C10', 'D1'], '/lokasi' => ['KP01', 'OF01'], '/golongan' => ['C', 'D'], '/__terminasi' => ['T1', 'T2']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, 'Name '.$k);
            }
        }
        foreach (['PMN' => ['Permanent', 0], 'PRB' => ['Probation', 3], 'CON' => ['Contract', 12], 'XAC' => ['Acting Post', 6]] as $k => [$n, $months]) {
            $this->master('/tipe_karyawan', $k, $n, ['bulan' => $months]);
        }
        foreach (['Free' => ['r_company' => 'May change'], 'Promotion' => ['r_level' => 'Higher golongan', 'r_acting' => 'Yes'], 'Step Up' => ['r_level' => 'Higher level'], 'Demotion' => ['r_level' => 'Lower level'], 'Lower Group' => ['r_level' => 'Lower golongan'],
            'Mutation' => ['r_level' => 'No change', 'r_company' => 'No change', 'r_nochange' => 'after_type'], 'Company Move' => ['r_company' => 'Must change'], 'Pass' => ['r_from' => 'PRB', 'r_to' => 'PMN'],
            'Extension' => ['r_contract' => 'Yes', 'r_from' => 'CON', 'r_to' => 'CON'], 'Title' => ['req_changes' => 'after,after_department', 'emp_types' => 'CON']] as $n => $d) {
            $this->master('/pcn_type', 'P-'.$n, $n, $d);
        }
        // the PPh 21 template of the companies (members, 11-12-2026): a PCN to another company takes it
        $this->master('/pph_template', 'T1', 'Name T1', ['companies' => 'O01,J26']);
        $this->employee('E1');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, string $name, array $data = []): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function employee(string $no, array $more = []): int
    {
        return DB::connection('hris')->table('employees')->insertGetId($more + [
            'employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1',
            'job_level_code' => 'C2', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'cost_center_code' => 'CC-77', 'grade_code' => 'C',
            'join_date' => '2026-01-01', 'created_at' => HrisTime::now(),
        ]);
    }

    /** the employee without its version and times */
    private function facts(string $no): array
    {
        return array_diff_key((array) DB::connection('hris')->table('employees')->where('employee_no', $no)->first(), array_flip(['version', 'updated_at', 'updated_by']));
    }

    private function add(string $type, array $data, string $no = 'E1')
    {
        return $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => $data]);
    }

    private function pcn(string $type, array $data, string $no = 'E1', string $date = '2026-11-15')
    {
        return $this->add('/employee_movement', $data + ['tipe_pcn' => $type, 'tanggal_efektif' => $date, 'tanggal_awal_lokasi_fisik' => $date], $no);
    }

    private function act(int $id, string $action, ?string $reason = null)
    {
        $version = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');

        return $this->api('POST', "transactions/$id/$action", ['version' => $version] + ($reason ? ['reason' => $reason] : []));
    }

    private function posted($response): int
    {
        $id = $response->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');

        return $id;
    }

    /** @param array<string, mixed> $expected the only columns that changed */
    private function changed(array $before, string $no, array $expected): void
    {
        $now = $this->facts($no);
        $this->assertEquals($expected, array_filter($now, fn ($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
    }

    public function test_a_termination_is_posted_unposted_and_posted_again(): void
    {
        $before = $this->facts('E1');
        $r = $this->add('/employee_termination', ['hitung_pesangon' => 'No', 'bayar_pesangon' => 'Payroll'] + self::TERM);
        $this->assertSame(['T1', ''], [$r->json('data.data.alasan_eksternal'), $r->json('data.data.bayar_pesangon')]);
        $id = $this->posted($r);
        // the employee stays Active until the resign date (termination in progress), the user 05-12-2026
        $result = ['resign_date' => '2026-12-31', 'last_working_date' => '2026-12-30', 'termination_code' => 'T1'];
        $this->changed($before, 'E1', $result);
        $this->pcn('Free', ['after' => 'J2'])->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'This employee is not active.');
        $this->act($id, 'unpost', 'Wrong')->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->assertSame($before, $this->facts('E1'));
        $this->act($id, 'post')->assertOk();
        $this->changed($before, 'E1', $result);
        // a change that did not come from this posting is never overwritten
        DB::connection('hris')->table('employees')->update(['resign_date' => '2027-01-15']);
        $this->act($id, 'unpost', 'x')->assertStatus(409)->assertJson(['code' => 'BLOCKED', 'message' => 'The data of this employee was changed after this posting (resign date). Correct it with a new transaction.']);
        $this->assertSame('Active', $this->facts('E1')['employment_status']);
        // the day after the resign date the employee is Inactive
        DB::connection('hris')->table('employees')->update(['resign_date' => '2026-12-01']);
        DB::connection('hris')->table('transactions')->where('id', $id)->update(['effective_date' => '2026-12-01']);
        $this->assertSame(1, app(\App\Services\Hris\EmployeeStatus::class)->sync());
        $this->assertSame('Inactive', $this->facts('E1')['employment_status']);
        $this->employee('E2');
        $this->add('/employee_termination', ['hitung_pesangon' => 'Yes', 'bayar_pesangon' => 'Payroll'] + self::TERM, 'E2')->assertStatus(201)->assertJsonPath('data.data.bayar_pesangon', 'Payroll');
        $this->add('/employee_termination', ['tanggal_efektif' => '2025-12-31'] + self::TERM, 'E2')->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0', 'The effective date is before the join date.');
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_an_old_clearance_setting_no_longer_stops_the_posting(): void
    {
        // the clearance sheet is made by the posting, so the setting was removed (the user, 04-12-2026)
        $this->master('/policy', 'trm', '', ['clr_req' => 'Yes']);
        $id = $this->add('/employee_termination', self::TERM)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();
        $this->assertSame('Posted', DB::connection('hris')->table('transactions')->value('status'));
    }

    public function test_a_pcn_changes_the_payroll_location_of_the_company_and_the_work_location_of_the_data_access(): void
    {
        $this->master('/detail_perusahaan', 'O01|KP01', 'x', ['kode_perusahaan' => 'O01', 'kode_lokasi' => 'KP01']);
        $this->master('/detail_perusahaan', 'J26|OF01', 'x', ['kode_perusahaan' => 'J26', 'kode_lokasi' => 'OF01']);
        // the payroll location must be a Company Location; the work location may be any location of the business group (UAT 11-12-2026)
        $this->master('/perusahaan', 'O01', 'Name O01', ['kode_grup_bisnis' => 'G1']);
        $this->master('/perusahaan', 'J26', 'Name J26', ['kode_grup_bisnis' => 'G1']);
        // refused when it is saved (UAT 11-12-2026), no longer only on approval
        $last = fn () => DB::connection('hris')->table('transactions')->orderByDesc('id')->value('id');
        $this->pcn('Free', ['after_payroll_location' => 'OF01'])->assertStatus(422)->assertJsonPath('errors.after_payroll_location.0', 'This is not a location of the company (Company Location).');
        $this->pcn('Free', ['after_company' => 'J26'], 'E1', '2026-11-16')->assertStatus(422)->assertJsonPath('errors.after_payroll_location.0', 'The current payroll location is not a location of the new company: choose its payroll location.');
        $id = $this->posted($this->pcn('Free', ['after_company' => 'J26', 'after_payroll_location' => 'OF01', 'after_location' => 'KP01']));
        $f = $this->facts('E1');
        $this->assertSame(['J26', 'OF01', 'KP01'], [$f['company_code'], $f['payroll_location_code'], $f['physical_location_code']]);
        $this->act($id, 'unpost', 'Wrong')->assertOk();
        $this->assertSame('KP01', $this->facts('E1')['payroll_location_code']);

        // a user with the data of KP01 only cannot move an employee to the work location OF01
        // the history rows that the posting wrote (inactive after Unpost) keep their PCN: take them away first
        DB::connection('hris')->table('employee_assignments')->whereNotNull('source_transaction_id')->delete();
        DB::connection('hris')->table('transactions')->delete();
        $g = $this->group('HRK', 'Ordinary', ['/employee_movement' => ['Add', 'Edit', 'Approve', 'Post']],
            ['criteria' => json_encode(['loc' => true]), 'data_scope' => json_encode(['loc' => ['KP01']])]);
        $this->account('hrk', $g);
        $this->signIn('hrk')->assertOk()->assertJsonPath('data.locations', ['KP01']);
        $this->pcn('Free', ['after_location' => 'OF01'])->assertStatus(422)->assertJsonPath('errors.after_location.0', 'This company, work location, organization or job level is outside your data access.');
        DB::connection('hris')->table('transactions')->delete();
        $this->pcn('Free', ['after_department' => 'D2'], 'E1', '2026-11-16')->assertStatus(201);
        $this->act($last(), 'approve')->assertOk();
    }

    public function test_a_pcn_changes_only_its_own_data_and_puts_it_back(): void
    {
        $before = $this->facts('E1');
        $r = $this->pcn('Free', ['after_company' => 'J26', 'after_location' => 'OF01', 'after_department' => 'D2', 'after' => 'J2', 'after_level' => 'D1', 'after_type' => 'CON', 'tanggal_awal_lokasi_fisik' => '2026-11-20']);
        $id = $this->posted($r);
        $result = ['company_code' => 'J26', 'physical_location_code' => 'OF01', 'department_code' => 'D2', 'job_title_code' => 'J2', 'job_level_code' => 'D1', 'grade_code' => 'D',
            'employee_type_code' => 'CON', 'contract_start' => '2026-11-15', 'contract_end' => '2027-11-14'];
        $this->changed($before, 'E1', $result);
        $this->assertSame('CC-77', $this->facts('E1')['cost_center_code']);
        $place = fn () => DB::connection('hris')->table('employee_assignments')->get(['type', 'code', 'effective_from', 'is_active', 'source_transaction_id'])->map(fn ($a) => array_values((array) $a))->all();
        // the new company also gives the PPh 21 template of that company (members, 11-12-2026)
        $this->assertEquals([['LOCATION', 'OF01', '2026-11-20', 1, $id], ['PPH_TEMPLATE', 'T1', '2026-11-15', 1, $id]], $place());
        $this->act($id, 'unpost', 'Wrong')->assertOk();
        $this->assertSame($before, $this->facts('E1'));
        $this->assertEquals([['LOCATION', 'OF01', '2026-11-20', 0, $id], ['PPH_TEMPLATE', 'T1', '2026-11-15', 0, $id]], $place());
        $this->act($id, 'post')->assertOk();
        $this->changed($before, 'E1', $result);
        $this->assertEquals([['LOCATION', 'OF01', '2026-11-20', 1, $id], ['PPH_TEMPLATE', 'T1', '2026-11-15', 0, $id], ['PPH_TEMPLATE', 'T1', '2026-11-15', 1, $id]], $place());
        // back to a permanent type: no contract
        $this->posted($this->pcn('Free', ['after_type' => 'PMN'], 'E1', '2026-11-16'));
        $this->assertSame([null, null], [$this->facts('E1')['contract_start'], $this->facts('E1')['contract_end']]);
    }

    public function test_a_pcn_posted_before_its_effective_date_waits_and_is_at_most_the_policy_days_ahead(): void
    {
        // the user 12-12-2026: posted early, a PCN waits for its date (this replaces "not approved or posted before its date" of 03-12)
        $day = fn (string $change) => now('Asia/Jakarta')->modify($change)->format('Y-m-d');
        $before = $this->facts('E1');
        $id = $this->pcn('Free', ['after' => 'J2'], 'E1', $day('+1 day'))->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame($before, $this->facts('E1'));
        // at most 30 days ahead (the default), for every PCN type: on save and on post
        $latest = date('d-m-Y', strtotime($day('+30 days')));
        $text = 'The effective date is more than 30 days ahead: a PCN can be saved and posted at most 30 days before its effective date (Personnel Policy). The latest allowed effective date today is '.$latest.'.';
        $this->pcn('Free', ['after_department' => 'D2'], 'E1', $day('+31 days'))->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0', $text);
        $ok = $this->pcn('Free', ['after_department' => 'D2'], 'E1', $day('+30 days'))->assertStatus(201)->json('data.id');
        $this->act($ok, 'approve')->assertOk();
        // the setting is changed in Personnel Policy (with an audit row): 10 days; the saved PCN cannot be posted any more
        $this->api('PUT', 'policies/emp', ['version' => 0, 'data' => ['pcn_ahead_days' => 10]])->assertOk();
        $this->assertSame(1, DB::connection('hris')->table('audit_logs')->where('action', 'Edit')->where('record', 'Policy emp')->count());
        $this->act($ok, 'post')->assertStatus(422)->assertJsonPath('errors.tanggal_efektif.0', str_replace(['30 days', $latest], ['10 days', date('d-m-Y', strtotime($day('+10 days')))], $text));
        $this->assertSame($before, $this->facts('E1'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_postings_are_undone_in_the_opposite_order(): void
    {
        $start = $this->facts('E1');
        $one = $this->posted($this->pcn('Free', ['after' => 'J2']));
        $two = $this->posted($this->pcn('Free', ['after' => 'J1'], 'E1', '2026-11-16'));
        $other = $this->posted($this->pcn('Free', ['after_department' => 'D2'], 'E1', '2026-11-17'));
        // the title is J1 again, but the first posting still cannot be undone before the second
        $number = DB::connection('hris')->table('transactions')->where('id', $two)->value('number');
        $this->act($one, 'unpost', 'x')->assertStatus(409)->assertJson(['message' => "A later transaction ($number) changed the same data. Unpost that transaction first."]);
        $this->act($two, 'unpost', 'x')->assertOk();
        $this->assertSame(['J2', 'D2'], [$this->facts('E1')['job_title_code'], $this->facts('E1')['department_code']]);
        $this->act($one, 'unpost', 'x')->assertOk();
        $this->act($other, 'unpost', 'x')->assertOk();
        $this->assertSame($start, $this->facts('E1'));
        // an imported posting does not say what it changed
        DB::connection('hris')->table('transactions')->where('id', $one)->update(['status' => 'Posted', 'posted_at' => HrisTime::now(), 'undo_data' => null]);
        $this->act($one, 'unpost', 'x')->assertStatus(409)->assertJson(['code' => 'BLOCKED']);
    }

    public function test_pcns_of_one_employee_are_uploaded_together_and_approved_in_date_order(): void
    {
        $this->employee('PRB2', ['employee_type_code' => 'PRB', 'contract_start' => '2026-09-01', 'contract_end' => '2026-11-30']);
        // the company move of December is saved before the probation is passed, though now it would break the rules
        $pass = $this->pcn('Pass', ['after' => 'J2'], 'PRB2', '2026-11-10')->assertStatus(201)->json('data.id');
        $move = $this->pcn('Company Move', ['after_company' => 'J26', 'after_type' => 'PMN'], 'PRB2', '2026-11-12')->assertStatus(201)->json('data.id');
        $text = fn () => $this->act($move, 'approve')->assertStatus(409)->assertJson(['code' => 'ORDER'])->json('message');
        $this->assertStringContainsString('of 10-11-2026 (In Progress)', $text());
        $this->act($pass, 'approve')->assertOk();
        $this->assertStringContainsString('(Approved)', $text());
        $this->act($pass, 'post')->assertOk();
        // now the employee is PMN, so the company move is checked with that
        $this->act($move, 'approve')->assertOk();
        $this->act($move, 'post')->assertOk();
        $this->assertSame(['PMN', 'J26', 'J2'], [$this->facts('PRB2')['employee_type_code'], $this->facts('PRB2')['company_code'], $this->facts('PRB2')['job_title_code']]);
    }

    public function test_the_rules_of_a_pcn_come_from_the_pcn_type(): void
    {
        $this->employee('PRB1', ['employee_type_code' => 'PRB', 'contract_start' => '2026-09-01', 'contract_end' => '2026-11-30']);
        // the rules are checked when the PCN is saved (UAT 11-12-2026) and again on approval; a tried record is taken away again
        $bad = function (string $type, array $data, string $field, string $text, string $no = 'E1') {
            $this->assertSame($text, $this->pcn($type, $data, $no)->assertStatus(422)->json("errors.$field.0"), "$type $field");
        };
        $good = function (string $type, array $data, string $no = 'E1') {
            $id = $this->pcn($type, $data, $no)->assertStatus(201)->json('data.id');
            $r = $this->act($id, 'approve')->assertOk();
            $this->act($id, 'unapprove', 'tried')->assertOk();
            $this->act($id, 'cancel', 'tried')->assertOk();

            return $r;
        };

        $none = 'Nothing changes: fill at least one proposed change that differs from the current data.';
        $bad('Free', [], 'after', $none);
        // the same value as now means no change
        $bad('Free', ['after' => 'j1', 'after_company' => 'O01', 'after_level' => 'C2', 'after_type' => 'PMN'], 'after', $none);
        $free = $good('Free', ['after' => 'J2', 'after_level' => 'C2'])->json('data.data');
        $this->assertSame(['J2', ''], [$free['after'], $free['after_level']]);
        // the work location may start before the effective date (the user, 10-12-2026)
        $good('Free', ['after_location' => 'OF01', 'tanggal_awal_lokasi_fisik' => '2026-11-14']);

        // the level grading counts (UAT 11-12-2026): a higher grade of the same golongan is a promotion
        $good('Promotion', ['after_level' => 'C10']);
        $bad('Promotion', ['after_level' => 'C1'], 'after_level', 'Promotion needs a higher golongan or a higher grade (now C2), or a change to Acting.');
        $bad('Promotion', ['after' => 'J2', 'after_type' => 'CON'], 'after_level', 'Promotion needs a higher golongan or a higher grade (now C2), or a change to Acting.');
        $good('Promotion', ['after_level' => 'D1']);
        $good('Promotion', ['after' => 'J2', 'after_type' => 'XAC', 'acting_bulan' => '3']);
        // without months the Months of the employment type master (XAC: 6)
        $this->assertSame('6', $good('Promotion', ['after' => 'J2', 'after_type' => 'XAC'])->json('data.data.acting_bulan'));
        // C10 is higher than C2
        $good('Step Up', ['after_level' => 'C10']);
        $bad('Step Up', ['after_level' => 'C1'], 'after_level', 'Step Up needs a higher job level.');
        $good('Demotion', ['after_level' => 'C1']);
        $bad('Demotion', ['after_level' => 'C10'], 'after_level', 'Demotion needs a lower job level.');
        $bad('Lower Group', ['after_level' => 'D1'], 'after_level', 'Lower Group needs a lower golongan or a lower grade (now C2).');
        $good('Lower Group', ['after_level' => 'C1']);
        $good('Lower Group', ['after_level' => 'B2']);

        $good('Mutation', ['after_department' => 'D2', 'after_level' => 'C2', 'after_company' => 'O01']);
        $bad('Mutation', ['after_level' => 'D1'], 'after_level', 'Mutation needs no change of the job level.');
        $bad('Mutation', ['after' => 'J2', 'after_company' => 'J26'], 'after_company', 'Mutation may not change the company (Company Rule: Must not change): use a PCN type for Transfer Company.');
        $bad('Mutation', ['after_type' => 'CON'], 'after_type', 'Employment Type may not be changed by Mutation.');
        $bad('Company Move', ['after' => 'J2'], 'after_company', 'Company Move needs another company.');
        $good('Company Move', ['after_company' => 'J26']);

        $bad('Title', ['after' => 'J2'], 'after_department', 'Organization must change for Title.');
        $bad('Title', ['after' => 'J2', 'after_department' => 'D2', 'after_type' => 'XAC'], 'after_type', 'XAC is not allowed for Title.');
        $good('Title', ['after' => 'J2', 'after_department' => 'D2', 'after_type' => 'CON']);

        $bad('Pass', [], 'tipe_pcn', 'Pass is only for employees with the type PRB; this employee is PMN.');
        $bad('Pass', ['after_type' => 'CON'], 'after_type', 'CON is not allowed for Pass.', 'PRB1');
        $bad('Pass', ['kontrak_bulan' => '3'], 'kontrak_bulan', 'Only for a contract extension. Leave it empty for Pass.', 'PRB1');
        $before = $this->facts('PRB1');
        $r = $this->pcn('Pass', ['after' => 'J1', 'after_company' => 'O01', 'after_location' => 'KP01'], 'PRB1');
        $this->posted($r);
        $this->assertSame('PMN', $this->facts('PRB1')['employee_type_code']);
        $this->changed($before, 'PRB1', ['employee_type_code' => 'PMN', 'contract_start' => null, 'contract_end' => null]);
    }

    public function test_a_contract_extension_starts_on_the_effective_date(): void
    {
        $this->employee('C1', ['employee_type_code' => 'CON', 'contract_start' => '2025-12-01', 'contract_end' => '2026-11-30']);
        $this->employee('C2', ['employee_type_code' => 'CON']);
        // checked on approval; a refused one is taken away again
        $refused = function (array $data, string $field) {
            $r = $this->pcn('Extension', $data, 'C1');
            if ($r->status() === 422) {
                return $r->json("errors.$field.0");
            }
            $id = $r->assertStatus(201)->json('data.id');
            $text = $this->act($id, 'approve')->assertStatus(422)->json("errors.$field.0");
            $this->act($id, 'delete')->assertOk();

            return $text;
        };
        foreach (['', '0', '1.5', '601'] as $months) {
            $this->assertNotNull($refused(['kontrak_bulan' => $months], 'kontrak_bulan'));
        }
        // the start is worked out by HRIS; a start typed in the file does not count
        $typed = $this->pcn('Extension', ['kontrak_bulan' => '12', 'kontrak_mulai' => '2026-11-20'], 'C1')->json('data.id');
        $this->assertSame(['2026-11-15', '2027-11-14'], array_values(array_intersect_key($this->act($typed, 'approve')->assertOk()->json('data.data'), ['kontrak_mulai' => 1, 'kontrak_selesai' => 1])));
        $this->act($typed, 'unapprove', 'x')->assertOk();
        $this->act($typed, 'cancel', 'x')->assertOk();
        // only the end date: the months come from it; an end that is not whole months is refused
        $this->assertStringContainsString('starts on 2026-11-15', $refused(['kontrak_selesai' => '2027-11-15'], 'kontrak_selesai'));
        $this->assertSame('With 12 month(s) the contract ends on 2027-11-14.', $refused(['kontrak_bulan' => '12', 'kontrak_selesai' => '2027-11-15'], 'kontrak_selesai'));
        // a file with the start and end but without the months: the months come from the dates
        $byDates = $this->pcn('Extension', ['kontrak_mulai' => '2026-11-15', 'kontrak_selesai' => '2027-11-14'], 'C1')->assertStatus(201)->json('data.id');
        $this->assertSame('12', $this->act($byDates, 'approve')->assertOk()->json('data.data.kontrak_bulan'));
        $this->act($byDates, 'unapprove', 'x')->assertOk();
        $this->act($byDates, 'cancel', 'x')->assertOk();
        $before = $this->facts('C1');
        $first = $this->pcn('Extension', ['kontrak_bulan' => '12', 'after_type' => 'CON'], 'C1');
        $second = $this->pcn('Extension', ['kontrak_bulan' => '13'], 'C1', '2026-11-16')->assertStatus(201)->json('data.id');
        $id = $this->posted($first);
        $this->changed($before, 'C1', ['contract_start' => '2026-11-15', 'contract_end' => '2027-11-14']);
        // the next extension also starts on its own effective date; it must end after the current contract (UAT 11-12-2026)
        $next = $this->act($second, 'approve')->assertOk()->json('data.data');
        $this->assertSame(['2026-11-16', '2027-12-15'], [$next['kontrak_mulai'], $next['kontrak_selesai']]);
        $this->act($second, 'unapprove', 'x')->assertOk();
        $this->act($id, 'unpost', 'x')->assertOk();
        $this->assertSame($before, $this->facts('C1'));
        // without an end date the extension starts on the effective date, as on port 3100
        $c2 = $this->act($this->pcn('Extension', ['kontrak_bulan' => '12'], 'C2', '2026-11-28')->json('data.id'), 'approve')->assertOk()->json('data.data');
        $this->assertSame(['2026-11-28', '12', '2027-11-27'], [$c2['kontrak_mulai'], $c2['kontrak_bulan'], $c2['kontrak_selesai']]);
    }

    public function test_a_posted_payroll_blocks_unpost_from_its_month_on(): void
    {
        $term = $this->posted($this->add('/employee_termination', self::TERM));
        $this->employee('E2');
        $pcn = $this->posted($this->pcn('Free', ['after' => 'J2'], 'E2'));
        $this->app->instance(PayrollLock::class, new class extends PayrollLock
        {
            public function posted(int $employeeId, string $from, ?string $to = null): array
            {
                return $from <= '2026-11' && $to === null ? ['2026-11'] : [];
            }
        });
        $this->act($pcn, 'unpost', 'x')->assertStatus(409)->assertJson(['message' => 'Payroll 2026-11 is already posted. Unpost that payroll first.']);
        $this->assertSame('J2', $this->facts('E2')['job_title_code']);
        $this->act($term, 'unpost', 'x')->assertOk();
    }

    public function test_a_type_only_pcn_posts_into_a_posted_payroll_month(): void
    {
        // the user, 13-12-2026: probation ends in November after November is posted; the posted month stays as it is
        $this->app->instance(\App\Services\Hris\PayrollMonthLock::class, new class extends \App\Services\Hris\PayrollMonthLock
        {
            public function employee(int $employee, string $from, ?string $to = null): array
            {
                return $from <= '2026-11' ? ['2026-11' => 'Posted'] : [];
            }
        });
        $this->employee('PRB3', ['employee_type_code' => 'PRB', 'contract_start' => '2026-08-01', 'contract_end' => '2026-11-14']);
        $this->posted($this->pcn('Pass', [], 'PRB3'));
        $this->assertSame('PMN', $this->facts('PRB3')['employee_type_code']);
        // a PCN that changes more than the type is still refused
        $this->employee('E3');
        $id = $this->pcn('Free', ['after' => 'J2'], 'E3')->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->assertStringContainsString('2026-11 posted', (string) $this->act($id, 'post')->json('message'));
        $this->assertSame('J1', $this->facts('E3')['job_title_code']);
    }

    public function test_everything_is_checked_again_when_posting(): void
    {
        $id = $this->pcn('Step Up', ['after_level' => 'C10'])->json('data.id');
        $this->act($id, 'approve')->assertOk();
        // an earlier PCN may still be posted; the approved one of a later date waits for it
        $this->posted($this->pcn('Free', ['after_level' => 'D1'], 'E1', '2026-11-14'));
        $before = $this->facts('E1');
        $this->act($id, 'post')->assertStatus(422)->assertJsonPath('errors.after_level.0', 'Step Up needs a higher job level.');
        // the refused one is taken back, so the next PCN of the same date is not waiting for it
        $this->act($id, 'unapprove', 'x')->assertOk();
        $this->act($id, 'cancel', 'x')->assertOk();
        $term = $this->add('/employee_termination', self::TERM)->json('data.id');
        $this->act($term, 'approve')->assertOk();
        $other = $this->pcn('Free', ['after' => 'J3'])->json('data.id');
        $this->act($other, 'approve')->assertOk();
        $this->assertSame($before, $this->facts('E1'));
        $this->act($term, 'post')->assertOk();
        $this->act($other, 'post')->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'This employee is not active.');
        $this->assertSame('J1', $this->facts('E1')['job_title_code']);
    }

    public function test_requests_at_the_same_time_keep_the_employee_consistent(): void
    {
        $before = $this->facts('E1');
        $id = $this->pcn('Free', ['after' => 'J2', 'after_location' => 'OF01'])->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->assertSame([200, 409, 409, 409], $this->together(array_fill(0, 4, ["transactions/$id/post", ['version' => 2]])));
        $this->assertSame([1, 1, 1], [$this->audit('Post', 'Success'), DB::connection('hris')->table('employee_assignments')->count(), (int) DB::connection('hris')->table('employees')->value('version') - 1]);
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ["transactions/$id/unpost", ['version' => 3, 'reason' => 'x']])));
        $this->assertSame($before, $this->facts('E1'));
        // a termination and a PCN of one employee: whatever comes first, the PCN is never posted for an inactive employee
        for ($i = 0; $i < 3; $i++) {
            $no = 'R'.$i;
            $this->employee($no);
            $move = $this->pcn('Free', ['after' => 'J2'], $no)->json('data.id');
            $term = $this->add('/employee_termination', self::TERM, $no)->json('data.id');
            $this->act($move, 'approve')->assertOk();
            $this->act($term, 'approve')->assertOk();
            $codes = $this->together([["transactions/$move/post", ['version' => 2]], ["transactions/$term/post", ['version' => 2]]]);
            $status = DB::connection('hris')->table('transactions')->where('id', $move)->value('status');
            $this->assertSame($status === 'Posted' ? [200, 200] : [200, 422], $codes);
            $this->assertSame(['Active', $status === 'Posted' ? 'J2' : 'J1'], [$this->facts($no)['employment_status'], $this->facts($no)['job_title_code']]);
        }
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_a_user_needs_the_rights_and_the_employee_in_the_scope(): void
    {
        $id = $this->pcn('Free', ['after' => 'J2'])->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $g = $this->group('PM', 'Ordinary', ['/employee_movement' => ['Approve']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('pm1', $g);
        $g2 = $this->group('PX', 'Ordinary', ['/employee_movement' => ['Post', 'Unpost']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g2, 'company_code' => 'J26']);
        $this->account('px1', $g2);
        $this->signIn('pm1')->assertOk();
        $this->act($id, 'post')->assertStatus(403);
        $this->signIn('px1')->assertOk();
        $this->act($id, 'post')->assertStatus(404);
        $this->assertSame('J1', $this->facts('E1')['job_title_code']);
    }

    public function test_the_salary_change_of_a_pcn_is_approved_and_unapproved_with_it(): void
    {
        $status = fn ($id) => DB::connection('hris')->table('transactions')->where('id', $id)->value('status');
        $pcn = $this->pcn('Free', ['after' => 'J2'])->assertStatus(201)->json('data.id');
        $sk = $this->add('/trn_personal_salary', ['tanggal_efektif' => '2026-11-15', 'upah_baru' => '7000000'])->assertStatus(201)->json('data.id');
        $other = $this->add('/trn_personal_salary', ['tanggal_efektif' => '2026-11-01', 'upah_baru' => '6000000'])->assertStatus(201)->json('data.id');

        // without the right to approve Salary Changes, the PCN is not approved either
        $g = $this->group('PM', 'Ordinary', ['/employee_movement' => ['Approve']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('pm1', $g);
        $this->signIn('pm1')->assertOk();
        $this->act($pcn, 'approve')->assertStatus(403)->assertJsonPath('code', 'NO_ACCESS');
        $this->assertSame(['Open', 'Open'], [$status($pcn), $status($sk)]);

        $this->signIn('admin1')->assertOk();
        $this->act($pcn, 'approve')->assertOk()->assertJsonPath('data.salary_change.id', $sk)->assertJsonPath('data.salary_change.status', 'Approved');
        $this->assertSame(['Approved', 'Approved', 'Open'], [$status($pcn), $status($sk), $status($other)]);
        $this->act($pcn, 'unapprove', 'Wrong job')->assertOk();
        $this->assertSame(['Open', 'Open', 'Open'], [$status($pcn), $status($sk), $status($other)]);

        // a PCN without a Salary Change of its date is approved alone
        $this->act($sk, 'cancel', 'Not needed')->assertOk();
        $this->act($pcn, 'approve')->assertOk()->assertJsonMissingPath('data.salary_change');
    }

    public function test_a_pcn_moves_the_kpp_and_the_bpjs_registrations_by_the_combination_settings(): void
    {
        foreach (['K1', 'K2'] as $k) {
            $this->master('/kpp', $k, 'KPP '.$k);
        }
        foreach (['NT1', 'NT2'] as $k) {
            $this->master('/npp_bpjs_tk', $k, 'BU '.$k, ['kode_perusahaan' => 'O01']);
        }
        $this->master('/npp_bpjs_kes', 'NK1', 'BU NK1', ['kode_perusahaan' => 'O01']);
        $put = fn (string $key, array $value) => $this->api('PUT', "settings/values/$key", ['version' => 0, 'value' => $value])->assertOk();
        $put('kppMem', [['kpp' => 'K1', 'co' => ['O01'], 'loc' => ['KP01'], 'lvl' => []], ['kpp' => 'K2', 'co' => ['O01'], 'loc' => ['OF01'], 'lvl' => []]]);
        $put('nppTkMem', [['npp' => 'NT1', 'loc' => ['KP01'], 'lvl' => []], ['npp' => 'NT2', 'loc' => ['OF01'], 'lvl' => []]]);
        $put('nppKesMem', [['npp' => 'NK1', 'lvl' => ['C2', 'D1']]]);
        $e = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id');
        foreach ([['KPP', 'K1', null], ['BPJS_EMPLOYMENT', null, 'NT1'], ['BPJS_HEALTH', null, 'NK1']] as [$type, $code, $reg]) {
            DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $e, 'type' => $type, 'code' => $code, 'registration_code' => $reg,
                'is_member' => $type === 'KPP' ? null : true, 'effective_from' => '2026-01-01', 'created_at' => HrisTime::now()]);
        }
        $rows = fn () => DB::connection('hris')->table('employee_assignments')->where('type', '<>', 'LOCATION')->orderBy('id')
            ->get(['type', 'code', 'registration_code', 'effective_from', 'effective_to', 'is_active'])->map(fn ($a) => implode(' ', array_map('strval', (array) $a)))->all();
        $start = $rows();
        $id = $this->posted($this->pcn('Free', ['after_location' => 'OF01']));
        $this->assertSame([
            'KPP K1  2026-01-01 2026-11-14 1', 'BPJS_EMPLOYMENT  NT1 2026-01-01 2026-11-14 1', 'BPJS_HEALTH  NK1 2026-01-01  1',
            'KPP K2  2026-11-15  1', 'BPJS_EMPLOYMENT  NT2 2026-11-15  1',
        ], $rows());
        $this->assertSame(1, DB::connection('hris')->table('employee_assignments')->where('registration_code', 'NT2')->value('is_member'));
        // Unpost puts the old ones back
        $this->act($id, 'unpost', 'Wrong')->assertOk();
        $this->assertSame(array_merge($start, ['KPP K2  2026-11-15  0', 'BPJS_EMPLOYMENT  NT2 2026-11-15  0']), $rows());
        $this->act($id, 'unapprove', 'Wrong')->assertOk();
        $this->act($id, 'cancel', 'Wrong')->assertOk();
        // a job level without a BU BPJS Kesehatan: the PCN is refused when it is entered (UAT 11-12-2026), not only on Post
        $this->assertStringContainsString('No BU BPJS Kesehatan matches company O01', (string) $this->pcn('Free', ['after_level' => 'B2'], 'E1', '2026-11-16')->assertStatus(422)->json('errors.after_level.0'));
    }
}

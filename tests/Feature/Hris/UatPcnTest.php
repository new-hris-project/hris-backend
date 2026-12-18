<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The PCN rules of the UAT notes of 11-12-2026. */
class UatPcnTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/department' => ['D1', 'D2'], '/posisi' => ['J1', 'J2', 'J3'], '/lokasi' => ['KP01', 'OF01', 'LS01', 'XX01'], '/golongan' => ['C', 'D'], '/grup_bisnis' => ['G1']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, 'Name '.$k);
            }
        }
        $this->master('/perusahaan', 'O01', 'Name O01', ['kode_grup_bisnis' => 'G1']);
        $this->master('/perusahaan', 'J26', 'Name J26', ['kode_grup_bisnis' => 'G1']);
        $this->master('/perusahaan', 'Z99', 'Name Z99', ['kode_grup_bisnis' => 'G2']);
        foreach ([['O01', 'KP01'], ['O01', 'OF01'], ['J26', 'LS01'], ['Z99', 'XX01']] as $i => [$co, $loc]) {
            $this->master('/detail_perusahaan', 'DP'.$i, 'DP'.$i, ['kode_perusahaan' => $co, 'kode_lokasi' => $loc]);
        }
        // the grading points order the levels: C2 < D1 < D2 (D10 has no points and comes by code)
        foreach (['C2' => 600, 'D1' => 650, 'D2' => 700, 'C10' => null] as $k => $p) {
            $this->master('/tingkat_jabatan', $k, 'Name '.$k, $p === null ? [] : ['lower_point' => $p]);
        }
        foreach (['PMN' => ['Permanent', 0], 'PBT' => ['Probation', 3], 'CON' => ['Contract', 12], 'ACT' => ['Acting', 6]] as $k => [$n, $months]) {
            $this->master('/tipe_karyawan', $k, $n, ['bulan' => $months]);
        }
        foreach (['Free' => [], 'Move' => ['req_changes' => 'after_company'], 'Promotion' => ['r_level' => 'Higher golongan', 'r_acting' => 'Yes'], 'Demotion' => ['r_level' => 'Lower level', 'r_company' => 'No change'],
            'Mutation' => ['r_level' => 'No change', 'r_company' => 'No change', 'r_day' => 'First day of the month'], 'Pass' => ['r_from' => 'PBT', 'r_to' => 'PMN'],
            'Extension' => ['r_contract' => 'Yes', 'r_from' => 'CON', 'r_to' => 'CON'], 'Acting' => ['r_to' => 'ACT']] as $n => $d) {
            $this->master('/pcn_type', 'P-'.$n, $n, $d);
        }
        $this->master('/pph_template', 'T1', 'Name T1', ['companies' => 'O01,J26,Z99']);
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

    private function pcn(string $type, array $data, string $no = 'E1', string $date = '2026-11-15', ?string $number = null)
    {
        return $this->api('POST', 'transactions', ['type' => '/employee_movement', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => $data + ['tipe_pcn' => $type, 'tanggal_efektif' => $date, 'tanggal_awal_lokasi_fisik' => $date]] + ($number === null ? [] : ['number' => $number]));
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

    private function refused($response, string $field): string
    {
        return (string) $response->assertStatus(422)->json("errors.$field.0");
    }

    private function closePayroll(string $period): void
    {
        DB::connection('hris')->table('payroll_runs')->insert(['type' => 'Salary', 'period' => $period, 'status' => 'Posted', 'engine_version' => 't', 'created_at' => HrisTime::now()]);
    }

    public function test_the_manual_pcn_number_is_required_with_letters_and_the_length_of_the_policy(): void
    {
        $this->api('PUT', 'policies/emp', ['version' => 0, 'data' => ['pcn_no_len' => 6, 'num' => ['pcn' => ['method' => 'Manual', 'fmt' => 'PCN/{YYYY}/', 'dig' => 4, 'reset' => 'Yearly']]]])->assertOk();
        $this->assertStringContainsString('Enter the number', $this->refused($this->pcn('Free', ['after' => 'J2']), 'number'));
        $this->assertSame('The PCN Number has at most 6 characters (Personnel Policy).', $this->refused($this->pcn('Free', ['after' => 'J2'], number: 'AB12345'), 'number'));
        $this->assertSame('Use letters and digits (and / . _ -) only.', $this->refused($this->pcn('Free', ['after' => 'J2'], number: 'AB*12'), 'number'));
        $this->pcn('Free', ['after' => 'J2'], number: 'AB1234')->assertStatus(201)->assertJsonPath('data.number', 'AB1234');
        // the letters and / . _ - are kept as typed (full check 18-12-2026, U-27: the screen kept only the digits)
        $this->employee('E2');
        $this->pcn('Free', ['after' => 'J2'], 'E2', number: 'P/1.a-')->assertStatus(201)->assertJsonPath('data.number', 'P/1.a-');
    }

    /** U-28 (full check 18-12-2026): From - To of the PCN list reads the effective date, the entry date (Jakarta) or either. */
    public function test_the_list_period_reads_the_effective_date_the_entry_date_or_either(): void
    {
        $db = DB::connection('hris')->table('transactions');
        $e = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id');
        foreach ([['N-JAN', '2027-01-01', '2026-12-18 07:28:52'], ['N-DEC', '2026-12-10', '2026-11-20 10:00:00'], ['N-LATE', '2026-11-05', '2026-11-30 18:00:00'], ['N-NOV', '2026-11-03', '2026-11-30 16:59:59']] as [$no, $date, $at]) {
            $db->insert(['type' => '/employee_movement', 'number' => $no, 'employee_id' => $e, 'transaction_date' => $date, 'effective_date' => $date, 'status' => 'Open', 'data' => '{}', 'created_at' => $at]);
        }
        // a migrated PCN of 2019, written in December: its entry date does not count
        $db->insert(['type' => '/employee_movement', 'number' => 'N-OLD', 'employee_id' => $e, 'transaction_date' => '2019-03-01', 'effective_date' => '2019-03-01', 'status' => 'Posted',
            'data' => '{}', 'is_historical' => true, 'created_at' => '2026-12-05 03:00:00']);
        $list = fn (string $by) => collect($this->api('GET', 'transactions?type=/employee_movement&date_from=2026-12-01&date_to=2026-12-31&counts=1'.($by === '' ? '' : '&date_by='.$by))
            ->assertOk()->json('data.rows'))->pluck('number')->sort()->values()->all();
        // the default stays the transaction (effective) date, as on every other list
        $this->assertSame(['N-DEC'], $list(''));
        $this->assertSame(['N-DEC'], $list('effective'));
        // entered on 18-12 for 1 January; entered at 01:00 on 1 December in Jakarta (18:00 UTC on 30 November); not 23:59 on 30 November
        $this->assertSame(['N-JAN', 'N-LATE'], $list('entry'));
        $this->assertSame(['N-DEC', 'N-JAN', 'N-LATE'], $list('either'));
        $this->api('GET', 'transactions?type=/employee_movement&date_from=2026-12-01&date_by=entry&counts=1')->assertOk()->assertJsonPath('data.total', 2);
        $this->api('GET', 'transactions?type=/employee_movement&date_by=posted')->assertStatus(422);
    }

    public function test_a_pcn_without_a_change_and_the_rules_of_the_type_are_refused_on_save(): void
    {
        // only the number, employee, type and dates: nothing changes
        $this->assertStringContainsString('Nothing changes', $this->refused($this->pcn('Free', []), 'after'));
        // the current value is no change either
        $this->assertStringContainsString('Nothing changes', $this->refused($this->pcn('Free', ['after' => 'J1', 'after_level' => 'C2']), 'after'));
        // a rule that was only checked on Approve is checked on save (Demotion needs a lower level)
        $this->assertSame('Demotion needs a lower job level.', $this->refused($this->pcn('Demotion', ['after_level' => 'D1']), 'after_level'));
        // a demotion that moves to another company is refused by the type (Demotion › Company = No change)
        $this->assertSame('Demotion may not change the company: use a PCN type for Transfer Company.', $this->refused($this->pcn('Demotion', ['after_level' => 'C10', 'after_company' => 'J26', 'after_location' => 'LS01']), 'after_company'));
    }

    public function test_the_effective_date_follows_the_closed_payroll_and_the_day_of_the_type(): void
    {
        $this->closePayroll('2026-11');
        $this->assertStringContainsString('Payroll 2026-11 is closed', $this->refused($this->pcn('Free', ['after' => 'J2'], date: '2026-11-20'), 'tanggal_efektif'));
        // a type that makes the employee permanent (Lulus Probation) may be in the closed month
        $this->employee('P1', ['employee_type_code' => 'PBT']);
        $this->pcn('Pass', [], 'P1', '2026-11-20')->assertStatus(201);
        // the type says: first day of the month
        $this->assertStringContainsString('first day of a month', $this->refused($this->pcn('Mutation', ['after' => 'J2'], date: '2026-12-10'), 'tanggal_efektif'));
        $this->pcn('Mutation', ['after' => 'J2'], date: '2026-12-01')->assertStatus(201);
        // the type can allow the closed month
        $this->master('/pcn_type', 'P-Free', 'Free', ['r_closed' => 'Allowed']);
        $this->pcn('Free', ['after' => 'J3'], date: '2026-11-21')->assertStatus(201);
    }

    public function test_pcns_of_an_employee_follow_their_effective_dates(): void
    {
        $this->posted($this->pcn('Free', ['after' => 'J2'], date: '2026-11-20'));
        // UAT: a PCN of 12-11 after the one of 20-11 was posted changed the job title back
        $this->assertStringContainsString('already posted', $this->refused($this->pcn('Free', ['after' => 'J1'], date: '2026-11-12'), 'tanggal_efektif'));
        $this->posted($this->pcn('Free', ['after' => 'J3'], date: '2026-11-21'));
        $this->assertSame('J3', DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('job_title_code'));
    }

    public function test_an_upload_with_an_earlier_pcn_in_progress_is_checked_on_approval_in_date_order(): void
    {
        // a mutation of 01-11 and the pass of probation of 12-11, uploaded in the other order: both are saved
        $this->employee('P2', ['employee_type_code' => 'PBT']);
        $pass = $this->pcn('Pass', [], 'P2', '2026-11-12')->assertStatus(201)->json('data.id');
        $move = $this->pcn('Free', ['after' => 'J2'], 'P2', '2026-11-01')->assertStatus(201)->json('data.id');
        $this->act($pass, 'approve')->assertStatus(409)->assertJson(['code' => 'ORDER']);
        $this->act($move, 'approve')->assertOk();
        $this->act($move, 'post')->assertOk();
        $this->act($pass, 'approve')->assertOk();
        $this->act($pass, 'post')->assertOk();
        $this->assertSame(['PMN', 'J2'], array_values((array) DB::connection('hris')->table('employees')->where('employee_no', 'P2')->first(['employee_type_code', 'job_title_code'])));
    }

    public function test_the_mapping_of_kpp_shows_when_the_data_is_entered(): void
    {
        // a KPP setting that has no row for company J26
        $this->master('/kpp', 'K1', 'KPP K1');
        $this->api('PUT', 'settings/values/kppMem', ['version' => 0, 'value' => [['kpp' => 'K1', 'co' => ['O01'], 'loc' => [], 'lvl' => []]]])->assertOk();
        $text = $this->refused($this->pcn('Move', ['after_company' => 'J26', 'after_location' => 'LS01', 'after_payroll_location' => 'LS01']), 'after_company');
        $this->assertStringContainsString('No KPP matches company J26', $text);
    }

    public function test_the_work_location_is_any_location_of_the_business_group_and_the_payroll_location_follows_the_company(): void
    {
        $this->api('PUT', 'policies/emp', ['version' => 0, 'data' => ['jt_org' => 'Yes']])->assertOk();
        // LS01 belongs to J26, a company of the same group as O01
        $this->pcn('Free', ['after_location' => 'LS01'])->assertStatus(201);
        // XX01 belongs to a company of another group (another employee: a later PCN of E1 waits for the earlier one)
        $this->employee('E5');
        $this->assertStringContainsString('business group', $this->refused($this->pcn('Free', ['after_location' => 'XX01'], 'E5'), 'after_location'));
        // to J26 with the work location LS01: the payroll location becomes LS01 (Company Location of J26)
        $id = $this->pcn('Move', ['after_company' => 'J26', 'after_location' => 'LS01'], 'E5')->assertStatus(201)->json('data.id');
        $this->assertSame('LS01', $this->act($id, 'approve')->assertOk()->json('data.data.after_payroll_location'));
    }

    public function test_required_company_decides_the_company_and_a_stale_must_not_change_tick_is_ignored(): void
    {
        // Required Changes › Company ticked (Transfer Company), but an old r_nochange still holds after_company and after_level
        $this->master('/pcn_type', 'P-Stale', 'Stale', ['req_changes' => 'after_company', 'r_nochange' => 'after_company,after_level,after_department']);
        $this->pcn('Stale', ['after_company' => 'J26', 'after_location' => 'LS01', 'after_level' => 'D1'])->assertStatus(201);
        // the other ticks still hold
        $this->employee('E6');
        $this->assertSame('Organization may not be changed by Stale.', $this->refused($this->pcn('Stale', ['after_department' => 'D2'], 'E6'), 'after_department'));
    }

    public function test_a_contract_extension_must_make_the_contract_longer(): void
    {
        $this->employee('C1', ['employee_type_code' => 'CON', 'contract_start' => '2026-03-05', 'contract_end' => '2027-03-04']);
        $this->assertStringContainsString('must end after it', $this->refused($this->pcn('Extension', ['kontrak_selesai' => '2027-01-08'], 'C1', '2026-12-09'), 'kontrak_selesai'));
        $this->posted($this->pcn('Extension', ['kontrak_selesai' => '2027-10-10'], 'C1', '2026-12-11'));
        $this->assertSame('2027-10-10', DB::connection('hris')->table('employees')->where('employee_no', 'C1')->value('contract_end'));
        // an extension dated before the posted one is refused
        $this->assertStringContainsString('already posted', $this->refused($this->pcn('Extension', ['kontrak_selesai' => '2028-01-08'], 'C1', '2026-12-09'), 'tanggal_efektif'));
    }

    public function test_the_acting_months_that_are_given_are_used(): void
    {
        $id = $this->posted($this->pcn('Acting', ['acting_bulan' => '2'], date: '2026-10-01'));
        $e = DB::connection('hris')->table('employees')->where('employee_no', 'E1')->first();
        $this->assertSame(['ACT', '2026-10-01', '2026-11-30'], [$e->employee_type_code, $e->contract_start, $e->contract_end]);
        // an acting extension of 3 months (the type stays Acting)
        $this->posted($this->pcn('Acting', ['acting_bulan' => '3'], date: '2026-12-01'));
        $this->assertSame('2027-02-28', DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('contract_end'));
        // without months the Months of the master (6)
        $this->employee('E2');
        $this->posted($this->pcn('Acting', [], 'E2', '2026-11-01'));
        $this->assertSame('2027-04-30', DB::connection('hris')->table('employees')->where('employee_no', 'E2')->value('contract_end'));
        $this->assertGreaterThan(0, $id);
    }

    public function test_an_edited_job_level_of_a_demotion_is_saved_and_posted(): void
    {
        $this->employee('E3', ['job_level_code' => 'D2', 'grade_code' => 'D']);
        $id = $this->pcn('Demotion', ['after_level' => 'D1'], 'E3')->assertStatus(201)->json('data.id');
        $row = DB::connection('hris')->table('transactions')->where('id', $id)->first();
        $this->api('PUT', "transactions/$id", ['version' => (int) $row->version, 'data' => ['tipe_pcn' => 'Demotion', 'tanggal_efektif' => '2026-11-15', 'tanggal_awal_lokasi_fisik' => '2026-11-15', 'after_level' => 'C2']])
            ->assertOk()->assertJsonPath('data.data.after_level', 'C2');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();
        $this->assertSame('C2', DB::connection('hris')->table('employees')->where('employee_no', 'E3')->value('job_level_code'));
    }

    public function test_a_promotion_reads_the_level_grading(): void
    {
        $this->employee('E4', ['job_level_code' => 'D1', 'grade_code' => 'D']);
        $this->posted($this->pcn('Promotion', ['after_level' => 'D2'], 'E4'));
        $this->assertStringContainsString('a higher golongan or a higher grade', $this->refused($this->pcn('Promotion', ['after_level' => 'D1'], 'E4', '2026-11-20'), 'after_level'));
    }

    public function test_only_a_pcn_type_for_transfer_company_may_change_the_company(): void
    {
        // a type without Company in Required Changes (Lulus Probation, UAT 17-12-2026: T13 → B01) may not change the company
        $this->employee('E7', ['employee_type_code' => 'PBT']);
        $this->assertSame('Pass may not change the company: use a PCN type for Transfer Company.',
            $this->refused($this->pcn('Pass', ['after_company' => 'J26', 'after_location' => 'LS01', 'after_payroll_location' => 'LS01'], 'E7'), 'after_company'));
        // the same company typed again is no change
        $this->pcn('Pass', ['after_company' => 'O01'], 'E7')->assertStatus(201);
        // a type with Company in Required Changes must change it
        $this->master('/pcn_type', 'P-MTC', 'Mutasi with Transfer Company', ['req_changes' => 'after_company']);
        $this->assertSame('Mutasi with Transfer Company needs another company.', $this->refused($this->pcn('Mutasi with Transfer Company', ['after' => 'J2']), 'after_company'));
        $this->pcn('Mutasi with Transfer Company', ['after_company' => 'J26', 'after_location' => 'LS01'])->assertStatus(201);
        // the rule is checked again on approval: a type whose Company was unticked after the save is refused
        $this->employee('E8');
        $id = $this->pcn('Move', ['after_company' => 'J26', 'after_location' => 'LS01'], 'E8')->assertStatus(201)->json('data.id');
        $this->master('/pcn_type', 'P-Move', 'Move', []);
        $this->assertStringContainsString('may not change the company', $this->refused($this->act($id, 'approve'), 'after_company'));
        $this->assertSame('O01', DB::connection('hris')->table('employees')->where('employee_no', 'E8')->value('company_code'));
    }

    public function test_the_job_level_lies_within_the_level_range_of_the_job_title(): void
    {
        // Asst. Manager D1..D2 (by the order of the level codes), a title with only its own Job Level, a title without levels
        $this->master('/posisi', 'AM', 'Asst. Manager', ['level_start' => 'D1', 'level_end' => 'D2']);
        $this->master('/posisi', 'ONE', 'One Level', ['kode_tingkat_jabatan' => 'C2']);
        $this->assertSame('Job level C2 is not a level of job title AM: choose D1 to D2 (Job Title › Job Level Start to End). Correct the job level in this PCN.',
            $this->refused($this->pcn('Free', ['after' => 'AM', 'after_level' => 'C2']), 'after_level'));
        // the current level is checked against a new title too
        $this->assertStringContainsString('choose D1 to D2', $this->refused($this->pcn('Free', ['after' => 'AM']), 'after_level'));
        $this->assertStringContainsString('choose C2 (Job Title', $this->refused($this->pcn('Free', ['after' => 'ONE', 'after_level' => 'D1']), 'after_level'));
        $this->employee('E10');
        $this->pcn('Free', ['after' => 'J2', 'after_level' => 'C10'], 'E10')->assertStatus(201);
        $this->posted($this->pcn('Free', ['after' => 'AM', 'after_level' => 'D1'], 'E1', '2026-11-20'));
        // a new level for the current title
        $this->assertStringContainsString('choose D1 to D2', $this->refused($this->pcn('Free', ['after_level' => 'C10'], 'E1', '2026-11-21'), 'after_level'));
        $this->posted($this->pcn('Free', ['after_level' => 'D2'], 'E1', '2026-11-21'));
        // posted records are not changed, but every new PCN of an employee outside the range is refused until the level is
        // corrected (the user, 17-12-2026): in this PCN, or first with a type that changes the job level
        $this->employee('E9', ['job_title_code' => 'AM', 'job_level_code' => 'C2']);
        $this->assertStringContainsString('Correct the job level in this PCN.', $this->refused($this->pcn('Free', ['after_department' => 'D2'], 'E9'), 'after_level'));
        $this->master('/pcn_type', 'P-Dept', 'Dept Only', ['may_change' => 'after_department']);
        $this->assertStringContainsString('Correct the job level first with a PCN type that changes the job level.', $this->refused($this->pcn('Dept Only', ['after_department' => 'D2'], 'E9'), 'after_level'));
        $this->posted($this->pcn('Free', ['after_department' => 'D2', 'after_level' => 'D1'], 'E9'));
    }

    public function test_the_data_that_a_pcn_type_changes_are_ticked_and_the_rest_is_locked(): void
    {
        // Lulus Probation changes only the employment type (the user, 17-12-2026)
        $this->master('/pcn_type', 'P-LP', 'Lulus Probation', ['may_change' => 'after_type', 'r_from' => 'PBT', 'r_to' => 'PMN']);
        $this->employee('E11', ['employee_type_code' => 'PBT']);
        $this->assertSame('Job Title may not be changed by Lulus Probation.', $this->refused($this->pcn('Lulus Probation', ['after' => 'J2'], 'E11'), 'after'));
        $this->assertSame('Work Location may not be changed by Lulus Probation.', $this->refused($this->pcn('Lulus Probation', ['after_location' => 'OF01'], 'E11'), 'after_location'));
        $this->assertSame('Lulus Probation may not change the company: use a PCN type for Transfer Company.',
            $this->refused($this->pcn('Lulus Probation', ['after_company' => 'J26', 'after_location' => 'LS01'], 'E11'), 'after_company'));
        $this->posted($this->pcn('Lulus Probation', [], 'E11'));
        $this->assertSame('PMN', DB::connection('hris')->table('employees')->where('employee_no', 'E11')->value('employee_type_code'));
        // Mutasi: ticked fields may change, at least one must; the level is locked; Company ticked = it must change
        $this->master('/pcn_type', 'P-MU', 'Mutasi', ['may_change' => 'after_location,after_payroll_location,after_department,after']);
        $this->assertStringContainsString('Nothing changes', $this->refused($this->pcn('Mutasi', []), 'after'));
        $this->assertSame('Job Level may not be changed by Mutasi.', $this->refused($this->pcn('Mutasi', ['after' => 'J2', 'after_level' => 'D1']), 'after_level'));
        $this->pcn('Mutasi', ['after' => 'J2', 'after_department' => 'D2'])->assertStatus(201);
        $this->master('/pcn_type', 'P-MUT', 'Mutasi with Transfer Company', ['may_change' => 'after_company,after_location,after_payroll_location,after_department,after']);
        $this->employee('E12');
        $this->assertSame('Mutasi with Transfer Company needs another company.', $this->refused($this->pcn('Mutasi with Transfer Company', ['after' => 'J2'], 'E12'), 'after_company'));
        $this->pcn('Mutasi with Transfer Company', ['after_company' => 'J26', 'after_location' => 'LS01'], 'E12')->assertStatus(201);
        // Perpanjangan Kontrak: no data changes, only the extension
        $this->master('/pcn_type', 'P-PK', 'Perpanjangan Kontrak', ['may_change' => '', 'r_from' => 'CON', 'r_to' => 'CON', 'r_contract' => 'Yes']);
        $this->employee('E13', ['employee_type_code' => 'CON', 'contract_start' => '2026-01-01', 'contract_end' => '2026-12-31']);
        $this->assertSame('Job Title may not be changed by Perpanjangan Kontrak.', $this->refused($this->pcn('Perpanjangan Kontrak', ['after' => 'J2', 'kontrak_bulan' => '12'], 'E13'), 'after'));
        $this->assertStringContainsString('Fill the extension', $this->refused($this->pcn('Perpanjangan Kontrak', [], 'E13'), 'kontrak_bulan'));
    }
}

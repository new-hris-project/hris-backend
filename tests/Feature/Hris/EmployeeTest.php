<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SchemaService;
use Illuminate\Support\Facades\DB;

/** All people and numbers in these tests are fictional. */
class EmployeeTest extends HrisTestCase
{
    private function employee(string $no, array $more = []): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId($more + [
            'employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2026-01-01', 'gender' => 'Male', 'birth_date' => '1990-01-01', 'marital_status_code' => 'M1', 'religion_code' => 'R1',
            'created_at' => HrisTime::now(),
        ]);
        $this->salary($id, '12345678.90');

        return $id;
    }

    private function master(string $collection, string $key, string $name, array $more = []): void
    {
        DB::connection('hris')->table('master_records')->insert($more + ['collection' => $collection, 'record_key' => $key, 'name' => $name, 'data' => '{}', 'created_at' => HrisTime::now()]);
    }

    private function masters(): void
    {
        $this->master('/status_pernikahan', 'M1', 'Single');
        $this->master('/status_pernikahan', 'M2', 'Married');
        $this->master('/agama', 'R1', 'Religion One');
        $this->master('/family_relation', 'F1', 'Child');
        $this->master('/jenjang_pendidikan', 'E5', 'BACHELOR');
        $this->master('/id_card_type', 'I1', 'KTP');
        $this->master('/id_card_type', 'I2', 'Kartu Keluarga');
        $this->master('/other_attribute_type', 'SHOE', 'Shoe Size');
        $this->master('/other_status_type', 'POH', 'Point of Hire');
        foreach ([['/language', 'EN', 'English'], ['/language_level', 'GOOD', 'Good'], ['/skill_group', 'TECH', 'Technical'], ['/skill_grade', 'B', 'B']] as [$c, $k, $n]) {
            $this->master($c, $k, $n);
        }
    }

    private function admin(): void
    {
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function scoped(string $user, array $criteria, array $data, ?array $companies = null, array $buttons = ['Edit'], array $more = []): void
    {
        $menu = app(SchemaService::class)->menus('/personal_data_center')['edit'][0];
        $g = $this->group('G'.$user, 'Ordinary', [$menu => $buttons], ['member_rule' => json_encode(['trustee' => $companies === null ? 'All' : 'Selected']),
            'criteria' => json_encode($criteria), 'data_scope' => json_encode($data)]);
        foreach ($companies ?? [] as $c) {
            DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => $c]);
        }
        $this->account($user, $g, $more);
        $this->signIn($user)->assertOk();
    }

    private function seen(string $query = ''): array
    {
        $r = $this->api('GET', 'employees?limit=200'.$query)->assertOk();
        $this->assertSame($r->json('data.total'), count($r->json('data.rows')));

        return collect($r->json('data.rows'))->pluck('employee_no')->sort()->values()->all();
    }

    public function test_the_list_search_filters_and_names(): void
    {
        $this->masters();
        $this->master('/department', 'D1', 'Department One');
        $this->employee('E1');
        $this->employee('E2', ['full_name' => '50% Person', 'employment_status' => 'Inactive', 'department_code' => 'D2']);
        $this->admin();
        $this->assertSame(['E1', 'E2'], $this->seen());
        $this->assertSame(['E2'], $this->seen('&search=50%25'));
        $this->assertSame(['E2'], $this->seen('&search=%25'));
        $this->assertSame(['E1'], $this->seen('&status=Active'));
        $this->assertSame(['E2'], $this->seen('&department_code=D2'));
        $this->assertSame([], $this->seen('&search='.urlencode("' or 1=1 -- ")));
        $r = $this->api('GET', 'employees?limit=1&page=2')->assertOk()->assertJsonPath('data.total', 2)->assertJsonCount(1, 'data.rows');
        $this->assertStringNotContainsString('12345678', $r->getContent());
        $this->assertSame(['D1' => 'Department One'], $this->api('GET', 'employees')->json('data.names')['/department']);
        $this->api('GET', 'employees?limit=201')->assertStatus(422);
    }

    public function test_every_part_of_the_data_scope_is_used_together(): void
    {
        $this->employee('A');
        $this->employee('B', ['company_code' => 'J26']);
        $this->employee('C', ['physical_location_code' => 'KP02']);
        $this->employee('D', ['job_level_code' => 'G1']);
        $this->employee('E', ['department_code' => 'D9']);
        $this->scoped('all', [], []);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $this->seen());
        $this->scoped('co', [], [], ['O01']);
        $this->assertSame(['A', 'C', 'D', 'E'], $this->seen());
        $this->scoped('none', [], [], []);
        $this->assertSame([], $this->seen());
        $this->scoped('mix', ['loc' => true, 'jl' => true, 'org' => true], ['loc' => ['KP01'], 'jl' => ['C1'], 'org' => ['D1', 'D9']], ['O01']);
        $this->assertSame(['A', 'E'], $this->seen());
        $this->scoped('emptyloc', ['loc' => true], ['loc' => []]);
        $this->assertSame([], $this->seen());
        // a filter cannot make the scope wider
        $this->scoped('co2', [], [], ['O01']);
        $this->assertSame([], $this->seen('&company_code=J26'));
    }

    public function test_own_department_includes_the_departments_below_it(): void
    {
        foreach (['TOP' => null, 'MID' => 'TOP', 'LOW' => 'mid', 'OTHER' => 'TOP'] as $k => $p) {
            $this->master('/department', $k, $k, ['parent_key' => $p]);
        }
        // a circle in old data does not hang the server
        $this->master('/department', 'X1', 'X1', ['parent_key' => 'X2']);
        $this->master('/department', 'X2', 'X2', ['parent_key' => 'X1']);
        foreach (['TOP', 'MID', 'LOW', 'OTHER', 'X1', 'X2'] as $d) {
            $this->employee('E-'.$d, ['department_code' => $d]);
        }
        $this->scoped('boss', ['dep' => true], [], null, [], ['employee_no' => 'E-MID']);
        $this->assertSame(['E-LOW', 'E-MID'], $this->seen());
        $this->scoped('round', ['dep' => true], [], null, [], ['employee_no' => 'E-X1']);
        $this->assertSame(['E-X1', 'E-X2'], $this->seen());
        $this->scoped('nobody', ['dep' => true], []);
        $this->assertSame([], $this->seen());
        $this->scoped('gone', ['dep' => true], [], null, [], ['employee_no' => 'UNKNOWN']);
        $this->assertSame([], $this->seen());
    }

    public function test_an_employee_outside_the_scope_looks_like_one_that_does_not_exist(): void
    {
        $this->masters();
        $in = $this->employee('IN');
        $out = $this->employee('OUT', ['company_code' => 'J26']);
        $this->admin();
        $card = $this->api('POST', "employees/$out/details", ['section' => 'emergency', 'data' => ['nama' => 'Contact', 'rel' => 'Child', 'telp' => '0811111111']])->assertStatus(201)->json('data.id');
        $this->scoped('u', [], [], ['O01']);
        $calls = fn (int $id, int $d) => [
            ['GET', "employees/$id", []],
            ['PUT', "employees/$id", ['version' => 1, 'data' => ['birth_place' => 'X']]],
            ['POST', "employees/$id/details", ['section' => 'emergency', 'data' => ['nama' => 'X', 'rel' => 'Child', 'telp' => '0811111111']]],
            ['PUT', "employees/$id/details/$d", ['version' => 1, 'is_active' => false, 'data' => []]],
            ['POST', "employees/$id/reveal", []],
            ['POST', "employees/$id/details/$d/reveal", []],
        ];
        foreach (array_map(null, $calls($out, $card), $calls(999999, 999999)) as [$a, $b]) {
            $this->assertSame($this->api(...$b)->assertStatus(404)->json(), $this->api(...$a)->assertStatus(404)->json(), $a[0].' '.$a[1]);
        }
        // a detail of another employee cannot be reached through an employee that is allowed
        $this->api('PUT', "employees/$in/details/$card", ['version' => 1, 'is_active' => false, 'data' => []])->assertStatus(404);
        $this->api('POST', "employees/$in/details/$card/reveal")->assertStatus(404);
        $this->assertSame(1, DB::connection('hris')->table('employee_details')->where('is_active', true)->count());
        $this->assertNull(DB::connection('hris')->table('employees')->where('id', $out)->value('birth_place'));
        $this->api('GET', "employees/$in")->assertOk();
    }

    public function test_menu_button_and_salary_are_checked(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->scoped('view', [], [], null, ['Export']);
        $r = $this->api('GET', "employees/$id")->assertOk();
        $this->assertArrayNotHasKey('base_salary', $r->json('data.employee'));
        $this->assertStringNotContainsString('12345678', $r->getContent());
        $this->api('PUT', "employees/$id", ['version' => 1, 'data' => ['birth_place' => 'X']])->assertStatus(403);
        $this->api('POST', "employees/$id/details", ['section' => 'family', 'data' => ['nama' => 'X']])->assertStatus(403);
        $this->api('POST', "employees/$id/reveal")->assertStatus(403);
        $this->account('nomenu', $this->group('N', 'Ordinary', ['/kota' => ['Edit']]));
        $this->signIn('nomenu');
        $this->api('GET', 'employees')->assertStatus(403);
        $this->api('GET', "employees/$id")->assertStatus(403);
        $this->assertSame(5, $this->audit('Access', 'Denied'));
        $this->admin();
        $this->api('GET', "employees/$id")->assertOk()->assertJsonPath('data.employee.base_salary', '12345678.90');
    }

    public function test_personal_data_is_checked_and_job_data_cannot_be_changed_here(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $put = fn (array $data, int $version = 1) => $this->api('PUT', "employees/$id", ['version' => $version, 'data' => $data]);
        foreach (['company_code' => 'J26', 'base_salary' => '1', 'employment_status' => 'Inactive', 'employee_no' => 'X', 'join_date' => '2020-01-01', 'version' => '9', 'id' => '5', 'tax_number_hash' => 'x'] as $k => $x) {
            $put([$k => $x])->assertStatus(422)->assertJsonPath("errors.$k.0", 'This field is not known.');
        }
        foreach ([['full_name' => ''], ['gender' => 'X'], ['birth_date' => '2999-01-01'], ['birth_date' => '1990-02-30'], ['marital_status_code' => 'ZZ'], ['work_email' => 'abc'],
            ['phone_1' => 'abc'], ['phone_1' => str_repeat('1', 31)], ['postal_code' => '12345678901'], ['tax_number' => '123'], ['is_foreign_worker' => ''], ['full_name' => str_repeat('x', 256)]] as $bad) {
            $put($bad)->assertStatus(422);
        }
        $this->assertSame(1, (int) DB::connection('hris')->table('employees')->value('version'));
        $put(['full_name' => ' New Name ', 'marital_status_code' => 'm2', 'is_foreign_worker' => 'Yes', 'phone_1' => '+62 811-1111-111', 'birth_place' => 'Kota'])->assertOk()
            ->assertJsonPath('data.full_name', 'New Name')->assertJsonPath('data.marital_status_code', 'M2')->assertJsonPath('data.is_foreign_worker', 'Yes')
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.company_code', 'O01');
        $put(['birth_place' => 'Other'])->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        // a value that became inactive is kept when it does not change
        DB::connection('hris')->table('master_records')->where('record_key', 'M2')->update(['status' => 'Inactive']);
        $put(['birth_place' => ''], 2)->assertOk()->assertJsonPath('data.birth_place', null)->assertJsonPath('data.marital_status_code', 'M2');
        $this->api('GET', "employees/$id")->assertOk()->assertJsonPath('data.employee.base_salary', '12345678.90');
        $this->assertSame(2, $this->audit('Edit', 'Success'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_tax_number_is_protected(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $put = fn (array $data, int $version) => $this->api('PUT', "employees/$id", ['version' => $version, 'data' => $data]);
        $put(['tax_number' => '01.234.567.8-901.234'], 1)->assertOk()->assertJsonPath('data.tax_number', '••••1234');
        $put(['birth_place' => 'Kota'], 2)->assertOk()->assertJsonPath('data.tax_number', '••••1234');
        $this->api('POST', "employees/$id/reveal")->assertOk()->assertJsonPath('data.value', '01.234.567.8-901.234');
        $put(['tax_number' => ''], 3)->assertOk()->assertJsonPath('data.tax_number', null);
        $all = json_encode([DB::connection('hris')->table('employees')->get(), DB::connection('hris')->table('audit_logs')->get()]);
        foreach (['01.234.567', '012345678901234'] as $plain) {
            $this->assertStringNotContainsString($plain, $all);
        }
        $this->assertSame(1, $this->audit('Show Number', 'Success'));
        $this->assertSame(2, DB::connection('hris')->table('audit_logs')->where('detail', 'The tax number was changed')->count());
    }

    public function test_family_and_education_rows_are_added_changed_and_removed(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $add = fn (string $s, array $d) => $this->api('POST', "employees/$id/details", ['section' => $s, 'data' => $d]);
        $a = $add('family', ['rel' => 'Child', 'nama' => 'Child One', 'tgl' => '2020-01-01', 'tanggungan' => 'Yes'])->assertStatus(201)->assertJsonPath('data.sequence', 1)->json('data.id');
        $add('family', ['rel' => 'Child', 'nama' => 'Child Two'])->assertStatus(201)->assertJsonPath('data.sequence', 2);
        $add('family', ['rel' => 'Friend', 'nama' => 'X'])->assertStatus(422);
        $add('family', ['rel' => 'Child', 'nama' => 'X', 'salary' => '1'])->assertStatus(422);
        $add('salary', ['x' => '1'])->assertStatus(422)->assertJson(['code' => 'SECTION']);
        $edu = ['tipe' => 'Formal', 'jenjang' => 'BACHELOR', 'inst' => 'School'];
        $first = $add('education', $edu + ['terakhir' => 'Yes', 'lulus' => '2012'])->assertStatus(201)->json('data.id');
        $add('education', $edu + ['terakhir' => 'Yes'])->assertStatus(422)->assertJsonPath('errors.terakhir.0', 'Another row already has this value. Change that row first.');
        $add('education', $edu + ['lulus' => '12'])->assertStatus(422);
        $add('education', ['jenjang' => 'S1'] + $edu)->assertStatus(422);
        $put = fn (int $d, array $x) => $this->api('PUT', "employees/$id/details/$d", $x + ['version' => 1, 'is_active' => true, 'data' => []]);
        $put($first, ['data' => ['lulus' => '2013']])->assertOk()->assertJsonPath('data.data.terakhir', 'Yes')->assertJsonPath('data.data.lulus', '2013');
        $put($first, ['data' => ['lulus' => '2014']])->assertStatus(409);
        DB::connection('hris')->table('employee_details')->where('id', $a)->update(['data' => DB::raw("JSON_SET(data, '$.from_import', 'kept')")]);
        $put($a, ['data' => ['nama' => 'Child Uno']])->assertOk();
        $raw = DB::connection('hris')->table('employee_details')->where('id', $a)->first();
        $this->assertSame(['Child Uno', 'Child', 'kept'], [$raw->name, $raw->type_code, json_decode($raw->data, true)['from_import']]);
        $put($a, ['version' => 2, 'is_active' => false, 'data' => ['nama' => 'X']])->assertStatus(422);
        DB::connection('hris')->table('master_records')->where('collection', '/family_relation')->update(['status' => 'Inactive']);
        $put($a, ['version' => 2, 'is_active' => false])->assertOk();
        $this->api('GET', "employees/$id")->assertOk()->assertJsonCount(1, 'data.details.family')->assertJsonPath('data.details.family.0.data.nama', 'Child Two');
        $this->assertSame(3, DB::connection('hris')->table('employee_details')->count(), 'nothing is really deleted');
        $this->assertSame(1, $this->audit('Delete', 'Success'));
    }

    public function test_every_list_of_the_personal_data_center_is_kept_on_the_server(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $add = fn (string $s, array $d) => $this->api('POST', "employees/$id/details", ['section' => $s, 'data' => $d]);
        $add('training', ['nama' => 'K3 Dasar', 'tgl' => '2026-03-01', 'nilai' => '85', 'ket' => str_repeat('x', 300)])->assertStatus(201);
        $add('training', ['nama' => 'X', 'tgl' => '2026-03-01', 'mulai' => '2026-03-02', 'selesai' => '2026-03-01'])->assertStatus(422);
        $add('language', ['bahasa' => 'English', 'baca' => 'Good'])->assertStatus(201);
        $add('skill', ['skill' => 'Welding', 'grup' => 'Technical', 'grade' => 'B'])->assertStatus(201);
        $add('language', ['bahasa' => 'Klingon'])->assertStatus(422)->assertJsonValidationErrors(['details.0.bahasa']);
        $add('ex_organization', ['org' => 'Karang Taruna', 'mulai' => '2015-01-01', 'akhir' => '2017-12-31'])->assertStatus(201);
        $add('other_attribute', ['kat' => 'Shoe Size', 'attr' => '42', 'qty' => '1'])->assertStatus(201);
        $add('other_status', ['st' => 'Point of Hire', 'nilai' => 'Bali', 'mulai' => '2026-01-01'])->assertStatus(201);
        $add('other_status', ['st' => 'Point of Hire'])->assertStatus(422);
        // the category and the status come from their masters (no fixed list): a code becomes the name, other words are refused
        $add('other_attribute', ['kat' => 'Hobby', 'attr' => 'Chess'])->assertStatus(422)->assertJsonValidationErrors(['details.0.kat' => 'Choose an active value from the master.']);
        $add('other_attribute', ['kat' => 'SHOE', 'attr' => '41'])->assertStatus(201);
        $add('other_status', ['st' => 'Union Member', 'mulai' => '2026-01-01'])->assertStatus(422);
        $add('document', ['nama' => 'Contract', 'file' => 'contract.pdf · 12 KB · #7'])->assertStatus(201);
        $add('physical', ['tinggi' => '170', 'berat' => '65'])->assertStatus(201);
        $add('physical', ['tinggi' => 'tall'])->assertStatus(422);
        // the fields of the screens that were refused before (QA, 08-12-2026)
        $add('education', ['tipe' => 'Formal', 'jenjang' => 'BACHELOR', 'inst' => 'School', 'file' => 'ijazah.pdf · 1 KB · #8'])->assertStatus(201);
        $add('job_experience', ['pers' => 'PT Lama', 'gaji_awal' => '3000000', 'gaji_akhir' => '4000000', 'kota' => 'Medan', 'telp' => '0612345'])->assertStatus(201);
        $add('emergency', ['nama' => 'Budi', 'rel' => 'Parent'])->assertStatus(201);
        $d = $this->api('GET', "employees/$id")->assertOk()->json('data.details');
        foreach (['training', 'language', 'skill', 'ex_organization', 'other_attribute', 'other_status', 'document', 'physical', 'education', 'job_experience', 'emergency'] as $s) {
            $this->assertCount(1, $d[$s] ?? [], $s);
        }
        $this->assertSame('K3 Dasar', $d['training'][0]['data']['nama']);
    }

    public function test_a_card_number_belongs_to_one_employee_and_a_family_card_is_shared(): void
    {
        $this->masters();
        $one = $this->employee('E1');
        $two = $this->employee('E2');
        $this->admin();
        $add = fn (int $id, string $type, string $no, array $more = []) => $this->api('POST', "employees/$id/details", ['section' => 'id_card', 'data' => $more + ['tipe' => $type, 'no' => $no]]);
        $card = $add($one, 'KTP', '9999000000000001')->assertStatus(201)->assertJsonPath('data.data.no', '••••0001')->json('data.id');
        // a number of another employee is only a warning of the upload check (decision of the user, 02-12-2026)
        $add($two, 'KTP', '9999 0000 0000 0001')->assertStatus(201);
        // a number of a blacklisted candidate stops it
        $this->master('/posisi', 'J1', 'Operator');
        $this->api('POST', 'modules/records', ['collection' => '/recruitment_candidate_database', 'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'data' => ['first_name' => 'Calon', 'email' => 'calon@contoh.test', 'phone_number' => '0811000222', 'applied_position' => 'J1', 'pool' => 'Blacklist', 'id_number' => '9999000000000077']])->assertStatus(201);
        $add($two, 'KTP', '9999000000000077')->assertStatus(422)->assertJsonPath('errors.no.0', 'This number belongs to a blacklisted candidate.');
        $add($one, 'Kartu Keluarga', '9999000000000002')->assertStatus(201);
        $add($two, 'Kartu Keluarga', '9999000000000002')->assertStatus(201);
        $add($two, 'KTP', '')->assertStatus(422);
        $add($two, 'KTP', '9999000000000003', ['terbit' => '2020-01-02', 'exp' => '2020-01-01'])->assertStatus(422);
        $this->api('PUT', "employees/$one/details/$card", ['version' => 1, 'is_active' => true, 'data' => ['penerbit' => 'Office']])->assertOk()->assertJsonPath('data.data.no', '••••0001');
        $this->api('PUT', "employees/$one/details/$card", ['version' => 2, 'is_active' => true, 'data' => ['no' => '']])->assertStatus(422);
        $this->api('POST', "employees/$one/details/$card/reveal")->assertOk()->assertJsonPath('data.value', '9999000000000001');
        // after the first card is removed its number is free again, and the old card cannot come back
        $this->api('PUT', "employees/$one/details/$card", ['version' => 2, 'is_active' => false, 'data' => []])->assertOk();
        $add($two, 'KTP', '9999000000000001')->assertStatus(201);
        $this->api('PUT', "employees/$one/details/$card", ['version' => 3, 'is_active' => true, 'data' => []])->assertOk();
        $all = json_encode([DB::connection('hris')->table('employee_details')->get(), DB::connection('hris')->table('audit_logs')->get()]);
        $this->assertStringNotContainsString('99990000', $all);
    }

    public function test_the_fields_in_the_settings_are_supported(): void
    {
        $c = config('hris_employee');
        $schema = app(SchemaService::class);
        foreach (['personal' => ['fields' => $c['fields']]] + $c['sections'] as $name => $s) {
            foreach (array_intersect_key($s, array_flip(['name', 'type', 'from', 'to', 'number'])) as $field) {
                $this->assertArrayHasKey($field, $s['fields'], $name);
            }
            foreach ($s['fields'] as $k => $f) {
                foreach (['ref', 'options_from'] as $x) {
                    if (isset($f[$x])) {
                        $this->assertNotNull($schema->collection($f[$x]), "$name.$k");
                    }
                }
                if (isset($f['pattern'])) {
                    $this->assertNotFalse(@preg_match($f['pattern'], ''), "$name.$k");
                    $this->assertNotEmpty($f['message'], "$name.$k");
                }
            }
        }
        foreach (array_keys($c['fields']) as $k) {
            $this->assertTrue(DB::connection('hris')->getSchemaBuilder()->hasColumn('employees', $k === 'tax_number' ? 'tax_number_hash' : $k), $k);
        }
    }
}

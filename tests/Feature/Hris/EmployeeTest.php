<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SchemaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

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

    /**
     * Every save of Personal Data Center is a Personal Data Change that waits for approval (the user, 11-12-2026): this
     * approves and posts the request that the save made, as HR does in the menu Personal Data Change. Returns its id.
     */
    private function posted(TestResponse $saved): int
    {
        $r = $saved->assertStatus(201)->assertJsonPath('data.pending', true)->json('data.id');
        $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $r)->value('version');
        $this->api('POST', "data-changes/$r/approve", ['version' => $v])->assertOk();
        $this->api('POST', "data-changes/$r/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');

        return $r;
    }

    /** The employee as the screen reads it after posting. */
    private function fresh(int $id): array
    {
        return $this->api('GET', "employees/$id")->assertOk()->json('data');
    }

    /** The newest active row of a list of the employee, as the screen reads it. */
    private function newest(int $id, string $section): array
    {
        return collect($this->fresh($id)['details'][$section] ?? [])->sortByDesc('id')->first();
    }

    /** What the list of Personal Data Change shows of a request (protected numbers masked). */
    private function shown(int $request): array
    {
        return collect($this->api('GET', 'data-changes')->assertOk()->json('data'))->firstWhere('id', $request)['changes'];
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
        // a page has at most 250 rows (raised from 200 with the server paging of Personal Data Center, 11-12-2026)
        $this->api('GET', 'employees?limit=250')->assertOk();
        $this->api('GET', 'employees?limit=251')->assertStatus(422);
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
        $this->posted($this->api('POST', "employees/$out/details", ['section' => 'emergency', 'data' => ['nama' => 'Contact', 'rel' => 'Child', 'telp' => '0811111111']]));
        $card = $this->newest($out, 'emergency')['id'];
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
        // no request was made for the employee outside the scope (only the one that the administrator posted)
        $this->assertSame(1, DB::connection('hris')->table('personal_data_changes')->count());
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
        $this->assertSame(0, DB::connection('hris')->table('personal_data_changes')->count(), 'a refused save makes no request');
        $saved = $put(['full_name' => ' New Name ', 'marital_status_code' => 'm2', 'is_foreign_worker' => 'Yes', 'ktp_as_npwp' => 'Yes', 'phone_1' => '+62 811-1111-111', 'birth_place' => 'Kota']);
        // nothing of the employee changes until the request is approved and posted
        $this->assertSame(['Person E1', 1], [DB::connection('hris')->table('employees')->value('full_name'), (int) DB::connection('hris')->table('employees')->value('version')]);
        $this->posted($saved);
        $e = $this->fresh($id)['employee'];
        $this->assertSame(['New Name', 'M2', 'Yes', 'Yes', 2, 'O01'], [$e['full_name'], $e['marital_status_code'], $e['is_foreign_worker'], $e['ktp_as_npwp'], $e['version'], $e['company_code']]);
        $put(['birth_place' => 'Other'])->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        // a value that became inactive is kept when it does not change
        DB::connection('hris')->table('master_records')->where('record_key', 'M2')->update(['status' => 'Inactive']);
        $this->posted($put(['birth_place' => ''], 2));
        $this->assertSame([null, 'M2'], [$this->fresh($id)['employee']['birth_place'], $this->fresh($id)['employee']['marital_status_code']]);
        $this->api('GET', "employees/$id")->assertOk()->assertJsonPath('data.employee.base_salary', '12345678.90');
        $this->assertSame(2, $this->audit('Post', 'Success'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_tax_number_is_protected(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $put = fn (array $data, int $version) => $this->api('PUT', "employees/$id", ['version' => $version, 'data' => $data]);
        $r = $this->posted($put(['tax_number' => '01.234.567.8-901.234'], 1));
        // the request shows the new number masked
        $this->assertSame(['tax_number', '', '••••1234'], array_values(array_intersect_key(collect($this->shown($r))->firstWhere('field', 'tax_number'), array_flip(['field', 'from', 'to']))));
        $this->assertSame('1234', DB::connection('hris')->table('employees')->where('id', $id)->value('tax_number_last4'));
        // another field keeps the number
        $this->posted($put(['birth_place' => 'Kota'], 2));
        $this->assertSame('1234', DB::connection('hris')->table('employees')->where('id', $id)->value('tax_number_last4'));
        $this->api('POST', "employees/$id/reveal")->assertOk()->assertJsonPath('data.value', '01.234.567.8-901.234');
        // an NPWP is cleared together with KTP as NPWP = Yes (KTP as NPWP = No needs an NPWP, UAT 16-12-2026)
        $r = $this->posted($put(['tax_number' => '', 'ktp_as_npwp' => 'Yes'], 3));
        $this->assertSame('••••1234', collect($this->shown($r))->firstWhere('field', 'tax_number')['from']);
        $this->assertNull($this->fresh($id)['employee']['tax_number']);
        $all = json_encode([DB::connection('hris')->table('employees')->get(), DB::connection('hris')->table('audit_logs')->get(), DB::connection('hris')->table('personal_data_changes')->get()]);
        foreach (['01.234.567', '012345678901234'] as $plain) {
            $this->assertStringNotContainsString($plain, $all);
        }
        $this->assertSame(1, $this->audit('Show Number', 'Success'));
        $this->assertSame(3, $this->audit('Post', 'Success'));
    }

    public function test_family_and_education_rows_are_added_changed_and_removed(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $add = fn (string $s, array $d) => $this->api('POST', "employees/$id/details", ['section' => $s, 'data' => $d]);
        $child = ['rel' => 'Child', 'jk' => 'Male', 'tgl' => '2020-01-01', 'hidup' => 'Yes', 'kawin' => 'Single', 'kes' => 'Yes'];
        // two rows saved while the first request waits go into the same request; they get their numbers when it is posted
        $r = $add('family', $child + ['nama' => 'Child One', 'tanggungan' => 'Yes'])->assertStatus(201)->json('data.id');
        $this->assertSame($r, $add('family', $child + ['nama' => 'Child Two'])->assertStatus(201)->json('data.id'));
        $this->assertSame(0, DB::connection('hris')->table('employee_details')->count(), 'nothing is written before posting');
        $this->posted($add('family', $child + ['nama' => 'Child Three']));
        $family = collect($this->fresh($id)['details']['family'])->sortBy('id')->values();
        $this->assertSame([[1, 'Child One'], [2, 'Child Two'], [3, 'Child Three']], $family->map(fn ($d) => [$d['sequence'], $d['data']['nama']])->all());
        [$a, $three] = [$family[0]['id'], $family[2]['id']];
        $add('family', ['rel' => 'Friend', 'nama' => 'X'] + $child)->assertStatus(422);
        $add('family', $child + ['nama' => 'X', 'salary' => '1'])->assertStatus(422);
        $add('salary', ['x' => '1'])->assertStatus(422)->assertJson(['code' => 'SECTION']);
        $edu = ['tipe' => 'Formal', 'jenjang' => 'BACHELOR', 'inst' => 'School'];
        $this->posted($add('education', $edu + ['terakhir' => 'Yes', 'lulus' => '2012']));
        $first = $this->newest($id, 'education')['id'];
        $add('education', $edu + ['terakhir' => 'Yes'])->assertStatus(422)->assertJsonValidationErrors(['details.0.terakhir' => 'Another row already has this value. Change that row first.']);
        $add('education', $edu + ['lulus' => '12'])->assertStatus(422);
        $add('education', ['jenjang' => 'S1'] + $edu)->assertStatus(422);
        $put = fn (int $d, array $x) => $this->api('PUT', "employees/$id/details/$d", $x + ['version' => 1, 'is_active' => true, 'data' => []]);
        $this->posted($put($first, ['data' => ['lulus' => '2013']]));
        $this->assertSame(['Yes', '2013'], [$this->newest($id, 'education')['data']['terakhir'], $this->newest($id, 'education')['data']['lulus']]);
        $put($first, ['data' => ['lulus' => '2014']])->assertStatus(409);
        DB::connection('hris')->table('employee_details')->where('id', $a)->update(['data' => DB::raw("JSON_SET(data, '$.from_import', 'kept')")]);
        $this->posted($put($a, ['data' => ['nama' => 'Child Uno']]));
        $raw = DB::connection('hris')->table('employee_details')->where('id', $a)->first();
        $this->assertSame(['Child Uno', 'Child', 'kept'], [$raw->name, $raw->type_code, json_decode($raw->data, true)['from_import']]);
        $put($a, ['version' => 2, 'is_active' => false, 'data' => ['nama' => 'X']])->assertStatus(422);
        DB::connection('hris')->table('master_records')->where('collection', '/family_relation')->update(['status' => 'Inactive']);
        // removing rows is possible even when their relation became inactive in the master
        $this->posted($put($a, ['version' => 2, 'is_active' => false]));
        $this->posted($put($three, ['is_active' => false]));
        $this->api('GET', "employees/$id")->assertOk()->assertJsonCount(1, 'data.details.family')->assertJsonPath('data.details.family.0.data.nama', 'Child Two');
        $this->assertSame(4, DB::connection('hris')->table('employee_details')->count(), 'nothing is really deleted');
        $this->assertSame(2, DB::connection('hris')->table('employee_details')->where('is_active', false)->count());
    }

    public function test_every_list_of_the_personal_data_center_is_kept_on_the_server(): void
    {
        $this->masters();
        $id = $this->employee('E1');
        $this->admin();
        $add = fn (string $s, array $d) => $this->api('POST', "employees/$id/details", ['section' => $s, 'data' => $d]);
        $this->posted($add('training', ['nama' => 'K3 Dasar', 'tgl' => '2026-03-01', 'nilai' => '85', 'ket' => str_repeat('x', 300)]));
        $add('training', ['nama' => 'X', 'tgl' => '2026-03-01', 'mulai' => '2026-03-02', 'selesai' => '2026-03-01'])->assertStatus(422);
        $this->posted($add('language', ['bahasa' => 'English', 'baca' => 'Good']));
        $this->posted($add('skill', ['skill' => 'Welding', 'grup' => 'Technical', 'grade' => 'B']));
        $add('language', ['bahasa' => 'Klingon'])->assertStatus(422)->assertJsonValidationErrors(['details.0.bahasa']);
        $this->posted($add('ex_organization', ['org' => 'Karang Taruna', 'mulai' => '2015-01-01', 'akhir' => '2017-12-31']));
        $this->posted($add('other_attribute', ['kat' => 'Shoe Size', 'attr' => '42', 'qty' => '1']));
        $this->posted($add('other_status', ['st' => 'Point of Hire', 'nilai' => 'Bali', 'mulai' => '2026-01-01']));
        $add('other_status', ['st' => 'Point of Hire'])->assertStatus(422);
        // the category and the status come from their masters (no fixed list): a code becomes the name, other words are refused
        $add('other_attribute', ['kat' => 'Hobby', 'attr' => 'Chess'])->assertStatus(422)->assertJsonValidationErrors(['details.0.kat' => 'Choose an active value from the master.']);
        $this->posted($add('other_attribute', ['kat' => 'SHOE', 'attr' => '41']));
        $add('other_status', ['st' => 'Union Member', 'mulai' => '2026-01-01'])->assertStatus(422);
        $this->posted($add('document', ['nama' => 'Contract', 'file' => 'contract.pdf · 12 KB · #7']));
        $this->posted($add('physical', ['tinggi' => '170', 'berat' => '65']));
        $add('physical', ['tinggi' => 'tall'])->assertStatus(422);
        // the fields of the screens that were refused before (QA, 08-12-2026)
        $this->posted($add('education', ['tipe' => 'Formal', 'jenjang' => 'BACHELOR', 'inst' => 'School', 'file' => 'ijazah.pdf · 1 KB · #8']));
        $this->posted($add('job_experience', ['pers' => 'PT Lama', 'gaji_awal' => '3000000', 'gaji_akhir' => '4000000', 'kota' => 'Medan', 'telp' => '0612345678']));
        $this->posted($add('emergency', ['nama' => 'Budi', 'rel' => 'Parent']));
        $add('emergency', ['nama' => 'Budi', 'rel' => 'Parent', 'telp' => '0612345'])->assertStatus(422)->assertJsonValidationErrors(['details.0.telp']);
        $d = $this->api('GET', "employees/$id")->assertOk()->json('data.details');
        foreach (['training', 'language', 'skill', 'ex_organization', 'other_status', 'document', 'physical', 'education', 'job_experience', 'emergency'] as $s) {
            $this->assertCount(1, $d[$s] ?? [], $s);
        }
        // two attributes: one by the name and one by the code of the master, both kept with the name
        $this->assertSame(['Shoe Size', 'Shoe Size'], array_column(array_column($d['other_attribute'], 'data'), 'kat'));
        $this->assertSame('K3 Dasar', $d['training'][0]['data']['nama']);
    }

    public function test_a_card_number_belongs_to_one_employee_and_a_family_card_is_shared(): void
    {
        $this->masters();
        $one = $this->employee('E1');
        $two = $this->employee('E2');
        $this->admin();
        $add = fn (int $id, string $type, string $no, array $more = []) => $this->api('POST', "employees/$id/details", ['section' => 'id_card', 'data' => $more + ['tipe' => $type, 'no' => $no]]);
        $r = $this->posted($add($one, 'KTP', '9999000000000001'));
        // the request shows the number masked; the screen of the employee reads it whole (decision of the user, 03-12-2026)
        $this->assertSame('KTP · ••••0001', $this->shown($r)[0]['to']);
        $card = $this->newest($one, 'id_card')['id'];
        $this->assertSame('0001', DB::connection('hris')->table('employee_details')->where('id', $card)->value('number_last4'));
        // a number of another active employee is refused (the user, 11-12-2026; this replaces the warning of 02-12-2026)
        $add($two, 'KTP', '9999000000000001')->assertStatus(422)->assertJsonValidationErrors(['details.0.no' => 'KTP: this number is used by another active employee.']);
        // the number is written as the master type says: no spaces or symbols (UAT New Employee, 11-12-2026)
        $add($two, 'KTP', '9999 0000 0000 0001')->assertStatus(422)->assertJsonValidationErrors(['details.0.no' => 'KTP: use exactly 16 digits, without spaces or symbols.']);
        // a number of a blacklisted candidate stops it
        $this->master('/posisi', 'J1', 'Operator');
        $this->api('POST', 'modules/records', ['collection' => '/recruitment_candidate_database', 'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'data' => ['first_name' => 'Calon', 'email' => 'calon@contoh.test', 'phone_number' => '0811000222', 'applied_position' => 'J1', 'pool' => 'Blacklist', 'id_number' => '9999000000000077']])->assertStatus(201);
        $add($two, 'KTP', '9999000000000077')->assertStatus(422)->assertJsonValidationErrors(['details.0.no' => 'This number belongs to a blacklisted candidate.']);
        // a family card is shared by a family
        $this->posted($add($one, 'Kartu Keluarga', '9999000000000002'));
        $this->posted($add($two, 'Kartu Keluarga', '9999000000000002'));
        $add($two, 'KTP', '')->assertStatus(422);
        $add($two, 'KTP', '9999000000000003', ['terbit' => '2020-01-02', 'exp' => '2020-01-01'])->assertStatus(422);
        $r = $this->posted($this->api('PUT', "employees/$one/details/$card", ['version' => 1, 'is_active' => true, 'data' => ['penerbit' => 'Office']]));
        $this->assertStringContainsString('••••0001', $this->shown($r)[0]['to']);
        $this->assertSame('0001', DB::connection('hris')->table('employee_details')->where('id', $card)->value('number_last4'), 'another field keeps the number');
        $this->api('PUT', "employees/$one/details/$card", ['version' => 2, 'is_active' => true, 'data' => ['no' => '']])->assertStatus(422);
        $this->api('POST', "employees/$one/details/$card/reveal")->assertOk()->assertJsonPath('data.value', '9999000000000001');
        // after the first card is removed its number is free again, and the old card cannot come back
        $this->posted($this->api('PUT', "employees/$one/details/$card", ['version' => 2, 'is_active' => false, 'data' => []]));
        $this->posted($add($two, 'KTP', '9999000000000001'));
        $this->api('PUT', "employees/$one/details/$card", ['version' => 3, 'is_active' => true, 'data' => []])->assertStatus(409);
        $all = json_encode([DB::connection('hris')->table('employee_details')->get(), DB::connection('hris')->table('audit_logs')->get(), DB::connection('hris')->table('personal_data_changes')->get()]);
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

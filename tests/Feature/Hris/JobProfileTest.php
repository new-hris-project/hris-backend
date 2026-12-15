<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\JobProfile;
use Illuminate\Support\Facades\DB;

/** Job Profile Criteria (the user, 15-12-2026): the job profile of a job title is the list of a master, checked by input type. */
class JobProfileTest extends HrisTestCase
{
    private function admin(): void
    {
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function add(string $collection, array $data)
    {
        return $this->api('POST', 'masters', ['collection' => $collection, 'data' => $data]);
    }

    private function raw(string $collection, string $key, array $data, string $status = 'Active'): int
    {
        return DB::connection('hris')->table('master_records')->insertGetId(['collection' => $collection, 'record_key' => $key, 'status' => $status,
            'name' => $data['nama'] ?? null, 'data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    private function seedJobProfile(): void
    {
        (require base_path('database/migrations/hris/2026_12_15_000250_job_profile_criteria.php'))->up();
        $this->raw('/tingkat_jabatan', 'L1', ['kode' => 'L1', 'nama' => 'Staff']);
        $this->raw('/jenjang_pendidikan', 'EDU04', ['kode' => 'EDU04', 'nama' => 'DIPLOMA']);
        $this->raw('/jenjang_pendidikan', 'EDU05', ['kode' => 'EDU05', 'nama' => 'BACHELOR']);
    }

    private function criteria(string $code): array
    {
        return json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/posisi')->where('record_key', 'JT1')->value('data'), true);
    }

    public function test_the_starting_criteria_are_the_old_fields_in_their_order_and_the_master_has_its_rules(): void
    {
        $this->admin();
        $this->seedJobProfile();
        $rows = app(JobProfile::class)->criteria();
        $this->assertSame(array_keys(JobProfile::START), array_column($rows, 'code'));
        $this->assertSame(['Main Job', 'Job Description', 'Authority'], array_column(array_slice($rows, 0, 3), 'name'));
        $this->assertSame(['Any', 'Male', 'Female'], $rows[9]['choices']);
        // the migration adds them once
        (require base_path('database/migrations/hris/2026_12_15_000250_job_profile_criteria.php'))->up();
        $this->assertSame(10, DB::connection('hris')->table('master_records')->where('collection', JobProfile::CRITERIA)->count());

        $c = fn (array $x) => $this->add(JobProfile::CRITERIA, $x + ['kode' => 'LANG', 'nama' => 'Language', 'section' => 'Job Specification', 'input_type' => 'Text', 'urutan' => '200']);
        $c(['input_type' => 'Choice list'])->assertStatus(422)->assertJsonPath('errors.choices.0', 'Type the choices, one per line.');
        $c(['input_type' => 'Choice list', 'choices' => "A\na"])->assertStatus(422)->assertJsonPath('errors.choices.0', 'A choice is typed twice.');
        $c(['input_type' => 'Master list'])->assertStatus(422)->assertJsonPath('errors.master_list.0', 'Choose the master of the list.');
        $c(['input_type' => 'Master list', 'master_list' => '/users'])->assertStatus(422)->assertJsonPath('errors.master_list.0', 'Choose one of the values in the list.');
        $c(['input_type' => 'Formula'])->assertStatus(422)->assertJsonPath('errors.input_type.0', 'Choose one of the values in the list.');
        $c(['section' => 'Other'])->assertStatus(422);
        $c(['kode' => 'A B'])->assertStatus(422)->assertJsonPath('errors.kode.0', 'Use letters, numbers, dot, underscore or dash.');
        $c(['urutan' => '-1'])->assertStatus(422);
        // a text keeps neither choices nor a master
        $r = $c(['choices' => "A\nB", 'master_list' => '/agama'])->assertStatus(201)->assertJsonPath('data.data.choices', '')->assertJsonPath('data.data.master_list', '')->json('data');
        $this->api('PUT', "masters/{$r['id']}", ['version' => 1, 'status' => 'Active', 'data' => ['kode' => 'LANG2']])->assertStatus(422);
        $c(['kode' => 'TRAVEL', 'input_type' => 'Choice list', 'choices' => " Yes, often \n\nNo\n"])->assertStatus(201)->assertJsonPath('data.data.choices', "Yes, often\nNo");
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_a_job_title_keeps_its_values_per_criteria_checked_by_input_type(): void
    {
        $this->admin();
        $this->seedJobProfile();
        $this->add(JobProfile::CRITERIA, ['kode' => 'DRIVE', 'nama' => 'Driving licence', 'section' => 'Job Specification', 'input_type' => 'Yes/No', 'urutan' => '200'])->assertStatus(201);
        $jt = fn (array $crit) => $this->add('/posisi', ['kode' => 'JT1', 'nama' => 'Analyst', 'kode_tingkat_jabatan' => 'L1', 'criteria' => json_encode($crit)]);
        $jt(['JS_EXP' => 'three'])->assertStatus(422)->assertJson(['errors' => ['criteria.JS_EXP' => ['Use a number with at most 6 decimals.']]]);
        $jt(['JS_EDU' => 'PHD'])->assertStatus(422)->assertJson(['errors' => ['criteria.JS_EDU' => ['Choose an active value from the master.']]]);
        $jt(['JS_GENDER' => 'Unknown'])->assertStatus(422)->assertJson(['errors' => ['criteria.JS_GENDER' => ['Choose one of the values in the list.']]]);
        $jt(['DRIVE' => 'Maybe'])->assertStatus(422)->assertJson(['errors' => ['criteria.DRIVE' => ['Use Yes or No.']]]);
        $jt(['NOPE' => 'x'])->assertStatus(422)->assertJson(['errors' => ['criteria.NOPE' => ['This criteria is not active.']]]);
        $jt(['JS_CERT' => str_repeat('x', 256)])->assertStatus(422);
        $this->add('/posisi', ['kode' => 'JT1', 'nama' => 'Analyst', 'kode_tingkat_jabatan' => 'L1', 'js_edu' => 'DIPLOMA'])->assertStatus(422)->assertJsonPath('errors.js_edu.0', 'This field is not known.');
        // a code of the master is saved as its name, like the other choices of a master
        $r = $jt(['JS_EDU' => 'EDU05', 'JS_EXP' => '3', 'JS_GENDER' => 'Any', 'DRIVE' => 'Yes', 'JD_PURPOSE' => "Line 1\nLine 2"])->assertStatus(201)->json('data');
        $v = json_decode($r['data']['criteria'], true);
        $this->assertSame('BACHELOR', $v['JS_EDU']);
        $this->assertSame('3', $v['JS_EXP']);
        $this->assertSame('Yes', $v['DRIVE']);
        $this->assertSame("Line 1\nLine 2", $v['JD_PURPOSE']);
        $this->assertSame('', $v['JS_CERT']);

        // an inactive criteria keeps its value, cannot get a new one, and a used criteria is not deleted
        $drive = DB::connection('hris')->table('master_records')->where('collection', JobProfile::CRITERIA)->where('record_key', 'DRIVE')->first();
        $this->api('POST', "masters/{$drive->id}/delete", ['version' => $drive->version])->assertStatus(409)->assertJson(['code' => 'USED']);
        $this->api('PUT', "masters/{$drive->id}", ['version' => $drive->version, 'status' => 'Inactive', 'data' => []])->assertOk();
        $put = fn (array $crit, int $version) => $this->api('PUT', "masters/{$r['id']}", ['version' => $version, 'status' => 'Active', 'data' => ['criteria' => json_encode($crit)]]);
        $put(['DRIVE' => 'No'], 1)->assertStatus(422)->assertJson(['errors' => ['criteria.DRIVE' => ['This criteria is not active.']]]);
        $r2 = $put(['DRIVE' => 'Yes', 'JS_EXP' => '5'], 1)->assertOk()->json('data');
        $v = json_decode($r2['data']['criteria'], true);
        $this->assertSame('Yes', $v['DRIVE']);
        $this->assertSame('5', $v['JS_EXP']);
        $this->assertSame('BACHELOR', $v['JS_EDU']);
        // the master value that is no longer active stays when it is not changed
        DB::connection('hris')->table('master_records')->where('collection', '/jenjang_pendidikan')->where('record_key', 'EDU05')->update(['status' => 'Inactive']);
        $put($v, 2)->assertOk();
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_old_values_of_a_job_title_show_under_the_starting_criteria_and_move_on_the_next_save(): void
    {
        $this->admin();
        $this->seedJobProfile();
        $old = ['kode' => 'JT1', 'nama' => 'Analyst', 'kode_tingkat_jabatan' => 'L1', 'jd_purpose' => 'Keep the books', 'js_edu' => 'DIPLOMA', 'js_exp' => '3',
            'js_age' => '18 - 50 Tahun', 'js_gender' => 'Any', 'js_major' => 'ACC', 'js_major_name' => 'ACCOUNTING', 'jp_status' => 'Partial'];
        $id = $this->raw('/posisi', 'JT1', $old);
        $row = collect($this->api('GET', 'masters?collection='.urlencode('/posisi'))->assertOk()->json('data.rows'))->firstWhere('id', $id);
        $v = json_decode($row['data']['criteria'], true);
        $this->assertSame(['JD_PURPOSE' => 'Keep the books', 'JS_EDU' => 'DIPLOMA', 'JS_MAJOR' => 'ACCOUNTING', 'JS_EXP' => '3', 'JS_AGE' => '18 - 50 Tahun', 'JS_GENDER' => 'Any'], $v);
        // the API of the other apps keeps the old attributes and gets the job profile
        $api = app(\App\Services\Hris\Api\ApiMasters::class)->present(DB::connection('hris')->table('master_records')->find($id));
        $this->assertSame('DIPLOMA', $api['attributes']->js_edu);
        $this->assertSame('ACCOUNTING', $api['attributes']->js_major);
        $this->assertSame('3', $api['attributes']->job_profile->JS_EXP);

        // saving without a change of the job profile keeps every value and empties the old fields
        $this->raw('/jurusan_pendidikan', 'ACC', ['kode' => 'ACC', 'nama' => 'ACCOUNTING']);
        $this->api('PUT', "masters/$id", ['version' => 1, 'status' => 'Active', 'data' => ['criteria' => $row['data']['criteria']]])->assertOk();
        $data = $this->criteria('JT1');
        $this->assertSame('', $data['js_edu']);
        $this->assertSame('', $data['jd_purpose']);
        $this->assertSame('', $data['js_major_name']);
        $saved = json_decode($data['criteria'], true);
        $this->assertSame('DIPLOMA', $saved['JS_EDU']);
        $this->assertSame('ACCOUNTING', $saved['JS_MAJOR']);
        $this->assertSame('', $saved['JS_SKILL']);
        $this->assertEquals(JobProfile::values($old) + ['JD_RESP' => '', 'JD_AUTH' => '', 'JS_SKILL' => '', 'JS_CERT' => ''], $saved);
        // a value made empty stays empty: the old field is not read again
        $this->api('PUT', "masters/$id", ['version' => 2, 'status' => 'Active', 'data' => ['criteria' => json_encode(['JD_PURPOSE' => ''] + $saved)]])->assertOk();
        $this->assertSame('', json_decode($this->criteria('JT1')['criteria'], true)['JD_PURPOSE']);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
}

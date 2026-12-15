<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ZipArchive;

/** The same data twice is refused on every input menu (the user, 14-12-2026). All people in these tests are fictional. */
class DuplicateGuardTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['E1', 'E2'] as $no) {
            DB::connection('hris')->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
                'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
                'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data = [], ?string $name = null): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name ?? $key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function add(string $collection, array $data, ?string $no = null)
    {
        return $this->api('POST', 'modules/records', ['collection' => $collection, 'request_id' => (string) Str::uuid(), 'data' => $data] + ($no ? ['employee_no' => $no] : []));
    }

    private function edit(array $x, array $data)
    {
        return $this->api('PUT', 'modules/records/'.$x['id'], ['version' => $x['version'], 'data' => $data]);
    }

    private function step(array $x, string $status)
    {
        return $this->api('POST', "modules/records/{$x['id']}/status", ['version' => $x['version'], 'status' => $status, 'reason' => 'x']);
    }

    public function test_module_lists_without_a_code_refuse_the_same_record(): void
    {
        // C&B Diary: employee + item code + type + overlapping dates
        $this->master('/komponen_gaji', 'I12', ['metode' => 'Items by Criteria']);
        $cnb = ['code' => 'I12', 'type' => 'Fixed amount', 'amount' => '100', 'from' => '2026-11-01', 'to' => '2026-12-31', 'reason' => 'Test'];
        $a = $this->add('/cnb_exception', $cnb, 'E1')->assertStatus(201)->json('data');
        $this->add('/cnb_exception', ['from' => '2026-12-01', 'to' => ''] + $cnb, 'E1')->assertStatus(422)->assertJsonValidationErrors(['from']);
        $this->assertStringStartsWith('The same record already exists (same item code, type and overlapping dates: #'.$a['id'].', In Progress)',
            $this->add('/cnb_exception', $cnb, 'E1')->json('errors.from.0'));
        $this->add('/cnb_exception', ['from' => '2027-01-01', 'to' => ''] + $cnb, 'E1')->assertStatus(201);
        $this->add('/cnb_exception', ['type' => 'Not paid'] + $cnb, 'E1')->assertStatus(201);
        $this->add('/cnb_exception', $cnb, 'E2')->assertStatus(201);
        // an edit never conflicts with itself; a canceled record does not count
        $a = $this->edit($a, ['amount' => '200'])->assertOk()->json('data');
        $this->step($a, 'Canceled')->assertOk();
        $this->add('/cnb_exception', $cnb, 'E1')->assertStatus(201);

        // Performance Allowance Rate exceptions: employee + period
        $tp = $this->add('/tp_ik_rate', ['period' => '2026-11', 'tp_rate' => '1', 'ik_rate' => '1'], 'E1')->assertStatus(201)->json('data');
        $this->add('/tp_ik_rate', ['period' => '2026-11', 'tp_rate' => '2', 'ik_rate' => '2'], 'E1')->assertStatus(422)->assertJsonValidationErrors(['period']);
        $tp2 = $this->add('/tp_ik_rate', ['period' => '2026-12', 'tp_rate' => '2', 'ik_rate' => '2'], 'E1')->assertStatus(201)->json('data');
        $this->edit($tp2, ['period' => '2026-11'])->assertStatus(422)->assertJsonValidationErrors(['period']);
        $this->edit($tp, ['tp_rate' => '3'])->assertOk();

        // BU BPJS Kesehatan and TK: BU / NPP + overlapping dates
        $this->master('/npp_bpjs_kes', 'K1');
        $this->master('/npp_bpjs_tk', 'T1');
        $this->add('/employee_npp_bpjs_kesehatan', ['bu' => 'K1', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30'])->assertStatus(201);
        $this->add('/employee_npp_bpjs_kesehatan', ['bu' => 'K1', 'start_date' => '2026-06-01'])->assertStatus(422)->assertJsonValidationErrors(['bu']);
        $this->add('/employee_npp_bpjs_kesehatan', ['bu' => 'K1', 'start_date' => '2026-07-01'])->assertStatus(201);
        $tk = $this->add('/employee_npp_bpjs_tk', ['mapped_npp' => 'T1'])->assertStatus(201)->json('data');
        $this->add('/employee_npp_bpjs_tk', ['mapped_npp' => 'T1', 'start_date' => '2030-01-01'])->assertStatus(422)->assertJsonValidationErrors(['mapped_npp']);
        // an Inactive record does not count, and it cannot be made Active again while the same record is active
        $tk = $this->step($tk, 'Inactive')->assertOk()->json('data');
        $this->add('/employee_npp_bpjs_tk', ['mapped_npp' => 'T1'])->assertStatus(201);
        $this->step($tk, 'Active')->assertStatus(422)->assertJsonValidationErrors(['mapped_npp']);

        // PDR: employee + year
        $this->add('/pdr_result', ['year' => '2025', 'result' => 'A'], 'E1')->assertStatus(201);
        $this->add('/pdr_result', ['year' => '2025', 'result' => 'B'], 'E1')->assertStatus(422)->assertJsonValidationErrors(['year']);
        $this->add('/pdr_result', ['year' => '2025', 'result' => 'B'], 'E2')->assertStatus(201);

        // Training History: employee + training (without case) + date
        $h = ['training_name' => 'K3 Dasar', 'training_date' => '2026-03-01', 'result' => 'Passed'];
        $this->add('/training_record', $h, 'E1')->assertStatus(201);
        $this->add('/training_record', ['training_name' => ' k3  dasar '] + $h, 'E1')->assertStatus(422)->assertJsonValidationErrors(['training_name']);
        $this->add('/training_record', ['training_date' => '2026-03-02'] + $h, 'E1')->assertStatus(201);

        // Training Plan: title + start date
        $p = ['title' => 'Leadership 1', 'category' => 'Leadership', 'provider' => 'X', 'method' => 'Internal', 'start_date' => '2026-05-01', 'end_date' => '2026-05-02',
            'participants' => '5', 'budget' => '1000'];
        $plan = $this->add('/training_plan', $p)->assertStatus(201)->json('data');
        $this->add('/training_plan', ['provider' => 'Y'] + $p)->assertStatus(422)->assertJsonValidationErrors(['title']);
        $this->step($plan, 'Rejected')->assertOk();
        $this->add('/training_plan', $p)->assertStatus(201);

        // Reminder Setup: kind + days
        $this->add('/reminder_setup', ['jenis' => 'Contract', 'hari' => '30'])->assertStatus(201);
        $this->add('/reminder_setup', ['jenis' => 'Contract', 'hari' => '30', 'keterangan' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['jenis']);
        $this->add('/reminder_setup', ['jenis' => 'Contract', 'hari' => '60'])->assertStatus(201);
    }

    public function test_personal_data_center_refuses_a_new_row_that_is_the_same_as_an_active_or_requested_row(): void
    {
        $this->master('/status_pernikahan', 'M1', [], 'Single');
        $this->master('/family_relation', 'F1', [], 'Child');
        $this->master('/jenjang_pendidikan', 'E5', [], 'BACHELOR');
        $this->master('/id_card_type', 'I1', [], 'Passport');
        $id = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id');
        $add = fn (string $s, array $d) => $this->api('POST', "employees/$id/details", ['section' => $s, 'data' => $d]);
        $child = ['rel' => 'Child', 'jk' => 'Male', 'tgl' => '2020-01-01', 'hidup' => 'Yes', 'kawin' => 'Single', 'nama' => 'Child One'];
        $r = $add('family', $child)->assertStatus(201)->json('data.id');
        // the same row in the waiting request
        $same = $add('family', ['nama' => 'CHILD  one'] + $child)->assertStatus(422);
        $this->assertStringContainsString('The same row already exists (Name and Date of Birth', json_encode($same->json('errors')));
        $add('family', ['tgl' => '2021-01-01'] + $child)->assertStatus(201);
        $add('emergency', ['nama' => 'Contact', 'rel' => 'Child', 'telp' => '0811111111'])->assertStatus(201);
        $add('emergency', ['nama' => 'contact', 'rel' => 'Child', 'telp' => '0811111111'])->assertStatus(422);
        $add('education', ['tipe' => 'Formal', 'jenjang' => 'BACHELOR', 'inst' => 'School'])->assertStatus(201);
        $add('education', ['tipe' => 'Formal', 'jenjang' => 'BACHELOR', 'inst' => 'school', 'lulus' => '2012'])->assertStatus(422);
        $add('job_experience', ['pers' => 'PT A', 'mulai' => '2015-01-01'])->assertStatus(201);
        $add('job_experience', ['pers' => 'PT A', 'mulai' => '2015-01-01', 'jab' => 'Staff'])->assertStatus(422);
        $add('id_card', ['tipe' => 'Passport', 'no' => 'AB123456'])->assertStatus(201);
        $add('id_card', ['tipe' => 'Passport', 'no' => 'AB123456', 'penerbit' => 'Jakarta'])->assertStatus(422);
        // posted: the rows are active; the same row again is refused, a row of another employee is not
        $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $r)->value('version');
        $this->api('POST', "data-changes/$r/approve", ['version' => $v])->assertOk();
        $this->api('POST', "data-changes/$r/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame(2, DB::connection('hris')->table('employee_details')->where('employee_id', $id)->where('section', 'family')->where('is_active', true)->count());
        $this->assertStringContainsString('The same row already exists', json_encode($add('family', $child)->assertStatus(422)->json('errors')));
        $add('id_card', ['tipe' => 'Passport', 'no' => 'AB123456'])->assertStatus(422);
        $two = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E2')->value('id');
        $this->api('POST', "employees/$two/details", ['section' => 'family', 'data' => $child])->assertStatus(201);
        // an edit of a row never conflicts with itself
        $row = DB::connection('hris')->table('employee_details')->where('employee_id', $id)->where('section', 'family')->orderBy('id')->first();
        $this->api('PUT', "employees/$id/details/{$row->id}", ['version' => $row->version, 'is_active' => true, 'data' => ['tanggungan' => 'Yes']])->assertStatus(201);
    }

    public function test_letter_templates_refuse_the_same_name_process_and_kind(): void
    {
        $up = fn (string $name, string $process = 'PCN') => $this->api('POST', 'letter-templates', ['name' => $name, 'process' => $process, 'file_name' => 'f.docx', 'content' => base64_encode($this->docx('{{full_name}}'))]);
        $t = $up('SK Mutasi')->assertStatus(201)->json('data');
        $up('sk  mutasi')->assertStatus(422)->assertJsonValidationErrors(['name']);
        $up('SK Mutasi', 'Termination')->assertStatus(201);
        $o = $up('SK Other')->assertStatus(201)->json('data');
        $this->api('PUT', 'letter-templates/'.$o['id'], ['name' => 'SK Mutasi', 'process' => 'PCN', 'version' => 1])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->api('PUT', 'letter-templates/'.$t['id'], ['name' => 'SK Mutasi', 'process' => 'PCN', 'note' => 'x', 'version' => 1])->assertOk();
        $this->api('POST', 'letter-templates/'.$t['id'].'/post', ['version' => 2])->assertOk();
        $this->api('POST', 'letter-templates/'.$t['id'].'/status', ['status' => 'Inactive', 'version' => 3])->assertOk();
        $up('SK Mutasi')->assertStatus(201);
        $this->api('POST', 'letter-templates/'.$t['id'].'/status', ['status' => 'Active', 'version' => 4])->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    public function test_a_loan_sparepart_record_is_unique_by_loan_action_and_date(): void
    {
        $this->assertSame(['same' => ['loan_id', 'action', 'tanggal'], 'label' => ['loan', 'action', 'date']], config('hris_transactions')['/loan_sparepart']['unique']);
    }

    private function docx(string $text): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tst');
        $z = new ZipArchive();
        $z->open($file, ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $z->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'
            .htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body></w:document>');
        $z->close();
        $c = file_get_contents($file);
        unlink($file);

        return $c;
    }
}

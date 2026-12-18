<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The recruitment portal sends a hired candidate to HRIS New Employee. All people and numbers here are fictional. */
class RecruitmentBridgeTest extends HrisTestCase
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01'], '/department' => ['D1'], '/tingkat_jabatan' => ['C1'], '/lokasi' => ['KP01'], '/kota' => ['JKT'], '/provinsi' => ['DKI'],
            '/agama' => ['R1'], '/status_pernikahan' => ['MS001', 'MS004'], '/bank' => ['BK1'], '/id_card_type' => ['KTP'], '/bank_account_type' => ['TAB', 'CASH']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, $c === '/id_card_type' ? $k : 'Name '.$k);
            }
        }
        $this->master('/negara', 'INA', 'Indonesia');
        $this->master('/family_relation', '200', 'Child');
        $this->master('/family_relation', '101', 'Spouse');
        $this->master('/jenjang_pendidikan', 'EDU05', 'BACHELOR');
        $this->master('/institusi_pendidikan', 'UI', 'Universitas Contoh');
        $this->master('/posisi', 'J1', 'Title', ['level_start' => 'C1', 'level_end' => 'C1']);
        $this->master('/tipe_karyawan', 'PMN', 'Permanent', ['bulan' => 0]);
        foreach (['I01' => ['System', 'Income'], 'I13' => ['Individual', 'Income']] as $k => [$m, $iod]) {
            $this->master('/komponen_gaji', $k, 'Item '.$k, ['metode' => $m, 'iod' => $iod]);
        }
        $this->master('/template_gaji', 'SIL', 'Silver', ['tpl_items' => 'I01,I13', 'kode_perusahaan' => '']);

        // the api-users-new token table, here in the test database
        Schema::connection('hris')->dropIfExists('personal_access_token');
        Schema::connection('hris')->create('personal_access_token', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('nik')->nullable();
            $t->string('token', 64);
            $t->timestamp('expires_at')->nullable();
        });
        $this->key = random_bytes(32);
        config(['hris_bridge.enabled' => true, 'hris_bridge.users_connection' => 'hris', 'hris_bridge.users_key' => 'base64:'.base64_encode($this->key)]);
    }

    protected function tearDown(): void
    {
        Schema::connection('hris')->dropIfExists('personal_access_token');
        parent::tearDown();
    }

    private function master(string $collection, string $key, string $name, array $data = []): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    /** a login of api-users-new: "id|encrypted token" */
    private function token(string $nik, string $app = 'hris_web', ?string $expires = '+1 day'): string
    {
        $plain = bin2hex(random_bytes(20));
        $id = DB::connection('hris')->table('personal_access_token')->insertGetId(['name' => $app, 'nik' => $nik, 'token' => $plain,
            'expires_at' => $expires ? date('Y-m-d H:i:s', strtotime($expires)) : null]);

        return $id.'|'.(new Encrypter($this->key, 'AES-256-CBC'))->encryptString($plain);
    }

    private function bridge(string $method, string $path, string $token, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->json($method, '/hris-bridge/'.$path, $body);
    }

    /** what HrisTransfer::build of the portal sends */
    private function payload(array $change = []): array
    {
        return array_replace_recursive([
            'employee_profile' => ['tipe_rekrut' => 'new_hire', 'nik_manual' => null, 'nama' => 'calon contoh', 'tanggal_bergabung' => '2026-12-14', 'jekel' => 'P',
                'kode_status_pernikahan' => 'MS004', 'tanggal_lahir' => '1995-02-03', 'kode_kota' => 'JKT', 'kode_agama' => 'R1', 'kode_negara' => 'INA', 'kode_perusahaan' => 'O01',
                'kode_lokasi_payroll' => 'KP01', 'kode_lokasi_fisik' => 'KP01', 'kode_department' => 'D1', 'kode_posisi' => 'J1', 'kode_tingkat_jabatan' => 'C1',
                'kode_tipe_karyawan' => 'PMN', 'tanggal_awal' => '2026-12-14', 'tanggal_akhir' => '2999-12-31'],
            'contact_information' => [['tipe_kontak' => 'telepon', 'tipe' => 'pribadi', 'kontak' => '0812333444', 'primary' => 'yes'],
                ['tipe_kontak' => 'email', 'tipe' => 'pribadi', 'kontak' => 'calon@example.com', 'primary' => 'yes']],
            'formal_education' => [['edukasi_terakhir' => 'yes', 'kode_institusi' => 'UI', 'kode_jurusan_pendidikan' => 'X1', 'tingkat_edukasi' => 'BACHELOR', 'tahun_mulai' => '2013', 'tahun_akhir' => '2017', 'gpa_score' => '3.5']],
            'emergency_contact' => [['nama_kontak' => 'Suami Contoh', 'relasi_kontak' => 'suami', 'nomor_kontak' => '0812555666']],
            'address' => [['alamat_domisili' => 'Jalan Contoh 2', 'domisili' => 'no', 'alamat_ktp' => 'Jalan Contoh 1']],
            'identity_card' => [['tipe_kartu' => 'KTP', 'nomor_kartu' => '3171999900002222', 'tanggal_kadaluarsa' => '2999-12-31']],
            'family' => [['relasi' => 'anak', 'nama' => 'Anak Contoh', 'jekel' => 'L', 'kode_status_pernikahan' => 'MS001', 'tanggal_lahir' => '2021-01-01', 'masih_hidup' => 'yes']],
            'job_experience' => [['nama_jabatan' => 'Staff', 'nama_perusahaan' => 'PT Lama', 'tanggal_awal' => '2018-01-01', 'tanggal_akhir' => '2026-11-30']],
            'poh' => [['kode_provinsi' => 'DKI', 'tanggal_efektif' => '2026-12-14']],
            'bank_account' => [['kode_bank' => 'BK1', 'nomor_akun' => '7009998887', 'atas_nama' => 'CALON CONTOH', 'tipe_akun' => 'TAB']],
            'salary' => [['kode_template_gaji' => 'SIL', 'kode_komponen_gaji' => 'I01', 'prorate' => 'yes', 'upah' => '8000000'],
                ['kode_template_gaji' => 'SIL', 'kode_komponen_gaji' => 'I13', 'prorate' => 'yes', 'upah' => '500000']],
        ], $change);
    }

    public function test_the_portal_saves_a_hired_candidate_as_a_new_employee_with_the_rights_of_its_hris_user(): void
    {
        $this->account('hr1', $this->group('ADM', 'Administrator'), ['employee_no' => '9900000001']);
        $t = $this->token('9900000001');

        $this->bridge('POST', 'new_employee_form_validation_stage_1', $t, $this->payload())->assertOk()->assertJson(['success' => true, 'message' => 'Stage 1 data is valid']);
        $this->bridge('POST', 'new_employee_form_validation_stage_2', $t, $this->payload(['employee_profile' => ['kode_posisi' => 'NOPE']]))->assertStatus(400)
            ->assertJsonPath('success', false)->assertJson(fn ($j) => $j->etc()->where('errors.employee_profile', fn ($m) => collect($m)->contains(fn ($x) => str_starts_with($x, 'job_title_code: '))));

        $r = $this->bridge('POST', 'new_employee_form', $t, $this->payload())->assertOk()->assertJsonPath('success', true);
        $id = $r->json('data.id');
        $this->assertIsInt($id);
        // sent again after a time-out: the same draft
        $this->assertSame($id, $this->bridge('POST', 'new_employee_form', $t, $this->payload())->assertOk()->json('data.id'));
        $this->assertSame(1, DB::connection('hris')->table('transactions')->where('type', config('hris_new_employee.type'))->count());

        $this->bridge('GET', "new_employee/$id", $t)->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.hris_status', 'Open');
        $this->bridge('GET', 'new_employee/999999', $t)->assertStatus(400)->assertJsonPath('success', false);

        // HR sees it in HRIS New Employee with the candidate's data
        $this->signIn('hr1')->assertOk();
        $d = $this->api('GET', "new-employees/$id")->assertOk()->json('data');
        $this->assertSame(['CALON CONTOH', 'Female', 'No', 'Open'], [$d['data']['profile']['full_name'], $d['data']['profile']['gender'], $d['data']['profile']['is_foreign_worker'], $d['status']]);
        $this->assertSame(['Child', 'Spouse', 'Universitas Contoh', 'BACHELOR'], [$d['data']['lists']['family'][0]['rel'], $d['data']['lists']['emergency'][0]['rel'],
            $d['data']['lists']['education'][0]['inst'], $d['data']['lists']['education'][0]['jenjang']]);
    }

    public function test_only_a_valid_hr_login_of_an_active_hris_user_with_the_right_gets_in(): void
    {
        $this->account('hr1', $this->group('ADM', 'Administrator'), ['employee_no' => '9900000001']);
        $this->account('u1', $this->group('ORD'), ['employee_no' => '9900000003']);
        $body = $this->payload();
        $this->bridge('POST', 'new_employee_form', 'nonsense', $body)->assertStatus(401);
        $this->bridge('POST', 'new_employee_form', $this->token('9900000001', 'ess_mobile'), $body)->assertStatus(401);
        $this->bridge('POST', 'new_employee_form', $this->token('9900000001', 'hris_web', '-1 hour'), $body)->assertStatus(401);
        [$id, $enc] = explode('|', $this->token('9900000001'));
        $this->bridge('POST', 'new_employee_form', $id.'|'.(new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('x'), $body)->assertStatus(401);
        $this->bridge('POST', 'new_employee_form', $this->token('9999999999'), $body)->assertStatus(403);
        $this->bridge('POST', 'new_employee_form', $this->token('9900000003'), $body)->assertStatus(403);
        $this->bridge('POST', 'new_employee_form_validation_stage_1', $this->token('9900000003'), $body)->assertStatus(403);
        $this->assertSame(0, DB::connection('hris')->table('transactions')->count());

        config(['hris_bridge.enabled' => false]);
        $this->bridge('POST', 'new_employee_form', $this->token('9900000001'), $body)->assertStatus(404);
    }
    public function test_a_call_back_from_the_portal_with_the_internal_key_brings_every_section_into_new_employee(): void
    {
        // HRIS called the portal with its internal key and the NIK: the portal answers back the same way (the user, 09-12-2026)
        config(['hris_portal.key' => 'test-internal-key']);
        $this->account('hr1', $this->group('ADM', 'Administrator'), ['employee_no' => '9900000001']);
        $this->master('/bpjs_tk', 'AVI', 'Aviation');
        $this->master('/bpjs_tk', 'EST', 'Estate');
        $this->master('/bpjs_kesehatan', 'KESA', 'Kes A');
        $this->master('/bpjs_kesehatan', 'KESB', 'Kes B');
        $this->master('/pph_template', 'UMUM', 'UMUM', ['is_default' => 'Yes', 'companies' => 'O01']);
        $this->master('/pph_template', 'EXPAT', 'EXPAT');
        $this->master('/npp_bpjs_tk', 'NT1', 'NPP TK');
        $this->master('/family_relation', '301', 'Father');
        $in = fn (string $key, string $nik = '9900000001') => $this->withHeaders(['X-Internal-Key' => $key, 'X-Nik' => $nik]);
        $body = $this->payload([
            'family' => [['relasi' => 'anak', 'nama' => 'Anak Contoh', 'jekel' => 'L', 'kode_status_pernikahan' => 'MS001', 'tanggal_lahir' => '2021-01-01', 'masih_hidup' => 'yes'],
                ['relasi' => 'suami', 'nama' => 'Suami Contoh', 'jekel' => 'L', 'kode_status_pernikahan' => 'MS004', 'tanggal_lahir' => '1990-01-01', 'masih_hidup' => 'yes', 'tanggal_nikah' => '2019-06-01']],
            'formal_education' => [['nama_fakultas' => 'Fakultas Contoh']],
            'pph_status' => [['kode_ptkp' => 'K/1', 'tanggal_awal' => '2026-12-14', 'ktp_as_npwp' => 'yes', 'link_to_payroll' => 'yes']],
            'bpjs_tk' => [['kode_bpjs' => 'EST', 'kode_npp' => 'NT1', 'tanggal_membership' => '2026-12-14']],
            // NK9 is not an HRIS NPP: left for HRIS to map at posting
            'bpjs_kes' => [['kode_bpjs' => 'KESB', 'kode_npp' => 'NK9', 'tanggal_membership' => '2026-12-14', 'additional_employee' => 'yes', 'additional_family' => [1]]],
            'last_spt' => [['spt_process' => '2026-11-30', 'spt13' => 45000000, 'spt18' => 1200000]],
        ]);
        $in('wrong-key')->json('POST', '/hris-bridge/new_employee_form', $body)->assertStatus(401);
        $in('test-internal-key', '9999999999')->json('POST', '/hris-bridge/new_employee_form', $body)->assertStatus(403);
        // only half of the last SPT: refused
        $half = $body;
        unset($half['last_spt'][0]['spt18']);
        $in('test-internal-key')->json('POST', '/hris-bridge/new_employee_form', $half)->assertStatus(400)
            ->assertJson(fn ($j) => $j->etc()->where('errors.last_spt', fn ($m) => collect($m)->contains(fn ($x) => str_starts_with($x, 'spt_process_date: '))));

        $id = $in('test-internal-key')->json('POST', '/hris-bridge/new_employee_form', $body)->assertOk()->json('data.id');
        $this->signIn('hr1')->assertOk();
        $d = $this->api('GET', "new-employees/$id")->assertOk()->json('data');
        $this->assertSame('Open', $d['status']);
        $x = $d['data'];
        $this->assertSame(['No', 'Yes', 'Name MS004', 'Fakultas Contoh'], [$x['lists']['family'][0]['kes'], $x['lists']['family'][1]['kes'], $x['lists']['family'][1]['kawin'], $x['lists']['education'][0]['fakultas']]);
        $this->assertSame(['UMUM', 'EST', 'NT1', 'KESB', ''], [$x['tax']['pph_template'], $x['bpjs_employment']['template'], $x['bpjs_employment']['registration_code'],
            $x['bpjs_health']['template'], $x['bpjs_health']['registration_code']]);
        $this->assertSame('3171999900002222', $x['tax']['tax_number']);
        $this->assertSame('Yes', $x['tax']['ktp_as_npwp']);
        $this->assertSame(['2026-11-30', '45000000', '1200000'], [$x['last_spt']['spt_process_date'], $x['last_spt']['spt_13'], $x['last_spt']['spt_18']]);

        // approved and posted in HRIS: the templates, the family and a Last SPT record of the employee
        foreach (['approve', 'post'] as $step) {
            $v = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');
            $r = $this->api('POST', "new-employees/$id/$step", ['version' => $v]);
            $this->assertSame(200, $r->status(), $step.': '.$r->getContent());
        }
        $e = DB::connection('hris')->table('employees')->first();
        $a = DB::connection('hris')->table('employee_assignments')->where('employee_id', $e->id)->pluck('code', 'type')->all();
        $this->assertSame(['UMUM', 'EST', 'KESB'], [$a['PPH_TEMPLATE'], $a['BPJS_EMPLOYMENT'], $a['BPJS_HEALTH']]);
        $spt = DB::connection('hris')->table('module_records')->where('collection', '/employee_last_spt')->where('employee_id', $e->id)->first();
        $this->assertSame(['Active', "new-employee-$id"], [$spt->status, $spt->record_key]);
        $this->assertSame(['spt_process_date' => '2026-11-30', 'spt_13' => '45000000', 'spt_18' => '1200000'], app(\App\Services\Hris\ModuleStore::class)->private($spt));
        $this->assertStringNotContainsString('45000000', (string) $spt->data);
    }

    public function test_hris_errors_come_back_under_the_sections_of_the_portal(): void
    {
        $out = \App\Http\Controllers\Hris\Bridge\RecruitmentBridgeController::portalErrors([
            'profile.employee_type_code' => ['This code is not found or not active.'],
            'lists.family.1.nama' => ['Required.'], 'lists.family.1.tgl' => ['Not a date.'],
            'salary.salary_items' => ['I51 is not an Individual or Editable item.'], 'other' => ['x'],
        ]);
        $this->assertSame(['employee_type_code: This code is not found or not active.', 'other: x'], $out['employee_profile']);
        $this->assertSame([1 => ['nama: Required.', 'tgl: Not a date.']], $out['family']);
        $this->assertSame(['salary_items: I51 is not an Individual or Editable item.'], $out['salary']);
    }
}

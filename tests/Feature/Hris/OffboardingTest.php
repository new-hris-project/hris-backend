<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Offboarding Clearance and Exit Interview come from the posted termination (the user, 04-12-2026). All people are made up. */
class OffboardingTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection('hris');
        foreach (['/perusahaan' => 'O01', '/department' => 'D1', '/posisi' => 'J1', '/tingkat_jabatan' => 'C2', '/lokasi' => 'KP01', '/tipe_karyawan' => 'PMN', '/__terminasi' => 'T1'] as $c => $k) {
            $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => 'Name '.$k, 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
        }
        foreach (['E1' => 'Leaver', 'IT1' => 'It Person', 'FN1' => 'Finance Person'] as $no => $name) {
            $db->table('employees')->insert(['employee_no' => $no, 'full_name' => $name, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
                'job_title_code' => 'J1', 'job_level_code' => 'C2', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
                'join_date' => '2026-01-01', 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    /** a setup form is a draft until it is posted (the user, 05-12-2026) */
    private function postForm(string $c, string $kode): array
    {
        $r = collect($this->rows($c))->firstWhere('data.kode', $kode);
        $this->api('POST', 'modules/records/'.$r['id'].'/status', ['version' => $r['version'], 'status' => 'Active'])->assertOk();

        return collect($this->rows($c))->firstWhere('data.kode', $kode);
    }

    private function define(string $c, array $data): void
    {
        $this->api('POST', 'modules/records', ['collection' => $c, 'request_id' => (string) Str::uuid(), 'data' => $data])->assertStatus(201);
    }

    private function act(int $id, string $action, ?string $reason = null)
    {
        return $this->api('POST', "transactions/$id/$action", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')] + ($reason ? ['reason' => $reason] : []));
    }

    private function rows(string $c): array
    {
        return $this->api('GET', 'modules/records', ['collection' => $c])->assertOk()->json('data.rows');
    }

    /** The Form Check List Karyawan Berhenti of the user (05-12-2026): activities with PIC and items, Estate only for the plantation */
    public function test_the_exit_clearance_setup_makes_the_checklist_of_the_form(): void
    {
        $db = DB::connection('hris');
        foreach (['/department' => ['HRD', 'IT', 'GA', 'ACC', 'KOP', 'EST'], '/tipe_lokasi' => ['KBN']] as $c => $keys) {
            foreach ($keys as $k) {
                $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => 'Bagian '.$k, 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
            }
        }
        $db->table('employees')->where('employee_no', 'E1')->update(['manager_employee_id' => $db->table('employees')->where('employee_no', 'IT1')->value('id')]);
        $org = fn (string $no, string $name, string $code, array $items, array $more = []) => ['no' => $no, 'nama' => $name, 'pic_type' => 'Organization', 'pic' => $code,
            'items' => array_map(fn ($i) => ['nama' => $i, 'wajib' => ! str_contains($i, '(jika ada)')], $items)] + $more;
        $acts = [
            ['nama' => 'Serah Terima Dengan Atasan Langsung', 'pic_type' => 'Direct superior', 'pic' => '', 'items' => array_map(fn ($i) => ['nama' => $i, 'wajib' => ! str_contains($i, '(jika ada)')],
                ['Daftar Pekerjaan yang dilakukan', 'Daftar Status Pekerjaan Terakhir', 'Progress Sasaran Kerja', 'Daftar Contact Person pihak luar', 'Daftar Penyimpanan Hard File',
                    'Daftar Penyimpanan Soft File', 'Daftar Password File', 'Pengembalian Laptop (jika ada)'])],
            $org('2', 'Serah Terima Dengan Bagian HRD', 'HRD', ['Pengembalian ID-Card', 'Penghapusan Data Finger Scan', 'Pengembalian Buku PKB', 'Pengembalian Kartu Nama (jika ada)',
                'List ATK & Peralatan Kerja', 'Pengembalian Alat Komunikasi (jika ada)', 'Pengembalian Kartu Askes']),
            $org('3', 'Serah Terima Dengan Bagian IT', 'IT', ['Penghapusan Email Account', 'Penghapusan Akses Jaringan', 'Penghapusan Internet Account', 'Penghapusan Akses ERP/HRIS/System Informasi lainnya']),
            $org('4', 'Serah Terima Dengan Bagian Umum', 'GA', ['Pengembalian Kartu Parkir (jika ada)', 'Pengembalian Kendaraan Operasional (jika ada)', 'Penghapusan Password Telpon']),
            $org('5', 'Serah Terima Dengan Bagian Accounting', 'ACC', ['Clearance Loan (jika ada)', 'Clearance Advance SPD (jika ada)', 'Clearance Klaim (jika ada)']),
            $org('6', 'Serah Terima Dengan Bagian Koperasi', 'KOP', ['Clearance Iuran Anggota (jika ada)', 'Clearance Loan (jika ada)']),
            $org('7', 'Serah Terima Dengan Bagian Estate (bagi yang dikebun)', 'EST', ['Serah terima fasilitas perumahan/mess (perabotan & kunci)'], ['tipe_lokasi' => 'KBN']),
        ];
        $setup = ['kode' => 'CL1', 'nama' => 'Form Check List Karyawan Berhenti', 'batas_hari' => '7', 'catatan' => 'Form ini harus ditandatangani paling lambat 7 hari sebelum Tanggal Kerja Terakhir.'];
        $bad = $acts;
        $bad[2]['pic'] = 'NOPE';
        $this->api('POST', 'modules/records', ['collection' => '/clearance_setup', 'request_id' => (string) Str::uuid(), 'data' => $setup + ['kegiatan' => json_encode($bad)]])
            ->assertStatus(422)->assertJsonPath('errors.kegiatan.0', 'Activity 3 has a PIC that is not found.');
        $this->define('/clearance_setup', $setup + ['kegiatan' => json_encode($acts)]);
        $this->postForm('/clearance_setup', 'CL1');
        $this->define('/clearance_item', ['kode' => 'OLD', 'nama' => 'Not used when a setup exists', 'pic' => 'IT1']);

        $id = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => [
            'tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();

        [$sheet] = $this->rows('/offboarding');
        $d = $sheet['data'];
        $items = json_decode($d['items'], true);
        // the office employee: no Estate activity; 8 + 7 + 4 + 3 + 3 + 2 items
        $this->assertSame(['CL1', '2026-12-23', 'Name D1', 'Name J1', '0/27', 'FORM CHECK LIST KARYAWAN BERHENTI'], [$d['setup_code'], $d['deadline'], $d['bagian'], $d['posisi'], $d['progress'], $d['judul']]);
        $this->assertSame(['1.1', 1, 'Direct superior', 'Atasan Langsung', 'It Person', true], [$items[0]['kode'], $items[0]['kegiatan_no'], $items[0]['pic_type'], $items[0]['pic_role'], $items[0]['pic_name'], $items[0]['wajib']]);
        $this->assertSame(['2.1', 'Bagian HRD', false], [$items[8]['kode'], $items[8]['pic_role'], $items[7]['wajib']]);
        $this->assertSame(6, max(array_column($items, 'kegiatan_no')));

        $hold = fn () => $this->api('GET', 'offboarding/hold', ['employee_no' => 'E1'])->assertOk()->json('data.held');
        $this->assertTrue($hold());
        $this->assertSame([], app(\App\Services\Hris\Offboarding::class)->held([(int) $db->table('employees')->where('employee_no', 'E1')->value('id')], '2026-11-30'));
        $save = fn (int $version, array $items, array $more = []) => $this->api('POST', 'offboarding/'.$sheet['id'].'/items', ['version' => $version, 'items' => $items] + $more);
        $save($sheet['version'], [['kode' => '1.1', 'status' => 'Not applicable']])->assertStatus(422);   // a required item
        $all = array_map(fn ($i) => ['kode' => $i['kode'], 'status' => $i['wajib'] ? 'Done' : 'Not applicable', 'tanggal' => '2026-12-20'], $items);
        $all[0]['status'] = 'Pending';
        $save($sheet['version'], $all, ['resign_letter_date' => '2026-11-01'])->assertOk()->assertJsonPath('data.status', 'Open')->assertJsonPath('data.progress', '26/27');
        $this->assertTrue($hold());
        $all[0]['status'] = 'Done';
        // every item signed: still Open until the completion date is filled (by the direct superior in ESS, or by HR here)
        $save($sheet['version'] + 1, $all, ['exit_form_date' => '2026-12-21'])->assertOk()->assertJsonPath('data.status', 'Open')->assertJsonPath('data.progress', '27/27');
        $this->assertTrue($hold());
        $save($sheet['version'] + 2, $all, ['completion_date' => '2026-12-22'])->assertOk()->assertJsonPath('data.status', 'Closed');
        $this->assertFalse($hold());
        $d = $this->rows('/offboarding')[0]['data'];
        $this->assertSame(['2026-11-01', '2026-12-21', '2026-12-20', '2026-12-22', 'HRIS'], [$d['resign_letter_date'], $d['exit_form_date'], json_decode($d['items'], true)[0]['tanggal'], $d['completion_date'], $d['confirmed_via']]);
    }

    /** The Form Exit Interview of the user (05-12-2026): sections, ticks, Ya/Tidak with a follow-up, the group name from the data */
    public function test_the_exit_interview_setup_makes_the_interview_of_the_form(): void
    {
        $db = DB::connection('hris');
        $db->table('master_records')->insert(['collection' => '/group_bisnis', 'record_key' => 'G1', 'name' => 'Grup Satu', 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $db->table('master_records')->where('collection', '/perusahaan')->where('record_key', 'O01')->update(['data' => '{"kode_grup_bisnis":"G1"}']);
        $db->table('employees')->where('employee_no', 'E1')->update(['manager_employee_id' => $db->table('employees')->where('employee_no', 'FN1')->value('id')]);
        $secs = [
            ['judul' => 'Alasan Pengunduran Diri', 'pertanyaan' => [['teks' => 'Apakah alasan anda mengundurkan diri dari {group}?', 'jenis' => 'Checkboxes', 'wajib' => true, 'alasan' => true,
                'pilihan' => "Pengembangan karir\nKeluarga\nMelanjutkan pendidikan\nAtasan\nLingkungan kerja\nKesehatan"]]],
            ['judul' => 'Kesan Pribadi', 'pertanyaan' => [
                ['teks' => 'Hal positif apa yang anda rasakan selama bekerja di {group}?', 'jenis' => 'Text', 'wajib' => true],
                ['teks' => 'Apakah anda bersedia kembali bekerja di {group}?', 'jenis' => 'Yes/No', 'wajib' => true, 'lanjutan' => ['teks' => 'Sebutkan alasan anda?', 'jenis' => 'Text', 'kapan' => '', 'wajib' => true]],
                ['teks' => 'Inactive question', 'jenis' => 'Text', 'aktif' => false]]],
        ];
        $bad = $secs;
        $bad[1]['pertanyaan'][1]['lanjutan']['kapan'] = 'Mungkin';
        $this->api('POST', 'modules/records', ['collection' => '/exit_interview_setup', 'request_id' => (string) Str::uuid(), 'data' => ['kode' => 'EI1', 'nama' => 'Form', 'bagian' => json_encode($bad)]])
            ->assertStatus(422)->assertJsonPath('errors.bagian.0', 'Section 2 question 2 follow-up is asked on an answer that is not a choice.');
        $this->define('/exit_interview_setup', ['kode' => 'EI1', 'nama' => 'Form Exit Interview', 'bagian' => json_encode($secs)]);
        $this->postForm('/exit_interview_setup', 'EI1');
        $this->define('/clearance_item', ['kode' => 'IT', 'nama' => 'Laptop', 'pic' => 'IT1']);

        $id = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => [
            'tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();

        [$iv] = $this->rows('/exit_interview');
        $qs = json_decode($iv['data']['answers'], true);
        $this->assertSame(['FORM EXIT INTERVIEW', 'Name J1', 'Finance Person', '2026-01-01', '2026-12-31'], [$iv['data']['judul'], $iv['data']['jabatan'], $iv['data']['atasan'], $iv['data']['join_date'], $iv['data']['resign_date']]);
        $this->assertSame(['Q1', 'Q2', 'Q3', 'Q3F'], array_column($qs, 'kode'));
        $this->assertSame(['Apakah alasan anda mengundurkan diri dari Grup Satu?', ['Ya', 'Tidak'], 'Q3'], [$qs[0]['pertanyaan'], $qs[2]['pilihan'], $qs[3]['parent']]);

        $send = fn (array $a) => $this->api('POST', 'exit-interview/'.$iv['id'].'/answers', ['version' => $iv['version'], 'interview_date' => '2026-12-29', 'interviewer' => 'HR', 'answers' => $a]);
        $send(['Q1' => ['Keluarga', 'Gaji'], 'Q2' => 'Tim', 'Q3' => 'Tidak', 'Q3F' => 'Jauh'])->assertStatus(422)->assertJsonValidationErrors('answers.Q1');
        $send(['Q1' => ['Keluarga'], 'Q2' => 'Tim', 'Q3' => 'Tidak'])->assertStatus(422)->assertJsonValidationErrors('answers.Q3F');
        $send(['Q1' => ['Keluarga', 'Pengembangan karir'], 'Q2' => 'Tim', 'Q3' => 'Tidak', 'Q3F' => 'Jauh dari rumah'])->assertOk();
        $qs = json_decode($this->rows('/exit_interview')[0]['data']['answers'], true);
        $this->assertSame([['Keluarga', 'Pengembangan karir'], 'Jauh dari rumah'], [$qs[0]['jawaban'], $qs[3]['jawaban']]);
        $this->assertSame('2026-12-29', $this->rows('/offboarding')[0]['data']['exit_form_date']);

        $r = $this->api('GET', 'exit-interview/reasons', ['from' => '2026-12-01', 'to' => '2026-12-31'])->assertOk()->json('data');
        $this->assertSame(1, $r['interviews']);
        $this->assertEqualsCanonicalizing(['Keluarga', 'Pengembangan karir'], array_column($r['rows'], 'reason'));
        $this->assertSame(0, $this->api('GET', 'exit-interview/reasons', ['from' => '2027-01-01', 'to' => '2027-01-31'])->json('data.interviews'));

        // Exit Analysis: the leaver with the reason of the termination, the answers and the clearance (the user, 05-12-2026)
        [$a] = $this->api('GET', 'exit-interview/analysis', ['from' => '2026-12-01', 'to' => '2026-12-31'])->assertOk()->json('data');
        $this->assertSame(['E1', 'T1', '2026-12-31', 'D1', 'Closed', '2026-12-29', ['Keluarga', 'Pengembangan karir'], true, 'Open', '0/1'],
            [$a['employee_no'], $a['reason_code'], $a['effective_date'], $a['department_code'], $a['interview']['status'], $a['interview']['interview_date'],
                $a['interview']['answers'][0]['jawaban'], $a['interview']['answers'][0]['alasan'], $a['clearance']['status'], $a['clearance']['progress']]);
        $this->assertSame([], $this->api('GET', 'exit-interview/analysis', ['from' => '2027-01-01', 'to' => '2027-01-31'])->json('data'));
    }

    /** a login of api-users-new for the bridge: "id|encrypted token" */
    private function essToken(string $nik, string $app = 'ess_mobile'): string
    {
        $plain = bin2hex(random_bytes(20));
        $id = DB::connection('hris')->table('personal_access_token')->insertGetId(['name' => $app, 'nik' => $nik, 'token' => $plain, 'expires_at' => null]);

        return $id.'|'.(new \Illuminate\Encryption\Encrypter($this->essKey, 'AES-256-CBC'))->encryptString($plain);
    }

    private string $essKey = '';

    /**
     * ESS (the user, 05-12-2026): the leaver sees the own checklist; a PIC of the organization signs for all and is recorded;
     * the direct superior fills the completion date; the interview is answered by the employee and the HRD PIC; a reason
     * that needs no exit interview makes none.
     */
    /** the HRIS manager and the manager of that manager count as the direct superior (as superior_1 / superior_2 of the API v1) */
    public function test_the_direct_superior_is_the_manager_or_the_manager_above(): void
    {
        \App\Services\Hris\DirectSuperior::forget();
        $db = DB::connection('hris');
        $id = fn (string $no) => $db->table('employees')->where('employee_no', $this->person($no))->first();
        $up = function (string $no, ?string $boss) use ($db) {
            $db->table('employees')->where('employee_no', $no)->update(['manager_employee_id' => $boss ? $db->table('employees')->where('employee_no', $boss)->value('id') : null]);
        };
        [$s1, $s2, $o] = [$id('S1'), $id('S2'), $id('O9')];
        $id('L9');
        $up('S2', 'O9');
        $up('S1', 'S2');
        $up('L9', 'S1');
        $l = $db->table('employees')->where('employee_no', 'L9')->first();
        $is = fn ($x) => \App\Services\Hris\DirectSuperior::is($x, $l);
        // the third one up is no direct superior, nor is the employee
        $this->assertSame([true, true, false, false], [$is($s1), $is($s2), $is($o), $is($l)]);
        $this->assertSame('Person S1', \App\Services\Hris\DirectSuperior::name($l));
        $this->assertTrue(app(\App\Services\Hris\OffboardingTasks::class)->isPic($s2, ['pic_type' => 'Direct superior', 'pic' => ''], $l));
        // no manager in HRIS: nobody
        $up('L9', null);
        $l = $db->table('employees')->where('employee_no', 'L9')->first();
        $this->assertSame([false, false, ''], [\App\Services\Hris\DirectSuperior::is($s1, $l), \App\Services\Hris\DirectSuperior::is($s2, $l), \App\Services\Hris\DirectSuperior::name($l)]);
        \App\Services\Hris\DirectSuperior::forget();
    }

    public function test_ess_tasks_of_the_exit_clearance_and_the_interview(): void
    {
        \App\Services\Hris\DirectSuperior::forget();
        $db = DB::connection('hris');
        \Illuminate\Support\Facades\Schema::connection('hris')->dropIfExists('personal_access_token');
        \Illuminate\Support\Facades\Schema::connection('hris')->create('personal_access_token', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('nik')->nullable();
            $t->string('token', 64);
            $t->timestamp('expires_at')->nullable();
        });
        $this->essKey = random_bytes(32);
        config(['hris_bridge.enabled' => true, 'hris_bridge.users_connection' => 'hris', 'hris_bridge.users_key' => 'base64:'.base64_encode($this->essKey)]);
        try {
            $db->table('master_records')->insert(['collection' => '/department', 'record_key' => 'IT', 'name' => 'Bagian IT', 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
            $db->table('master_records')->insert(['collection' => '/__terminasi', 'record_key' => 'PHK', 'name' => 'PHK', 'status' => 'Active', 'data' => '{"perlu_interview":"No"}', 'created_at' => HrisTime::now()]);
            foreach (['IT2' => 'It Two', 'HR1' => 'Hr Person'] as $no => $name) {
                $db->table('employees')->insert(['employee_no' => $no, 'full_name' => $name, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
                    'job_title_code' => 'J1', 'job_level_code' => 'C2', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
                    'join_date' => '2026-01-01', 'created_at' => HrisTime::now()]);
            }
            $db->table('employees')->whereIn('employee_no', ['IT1', 'IT2'])->update(['department_code' => 'IT']);
            $db->table('employees')->where('employee_no', 'E1')->update(['manager_employee_id' => $db->table('employees')->where('employee_no', 'FN1')->value('id')]);
            $this->define('/clearance_setup', ['kode' => 'CL1', 'nama' => 'Form', 'batas_hari' => '7', 'kegiatan' => json_encode([
                ['nama' => 'Atasan', 'pic_type' => 'Direct superior', 'pic' => '', 'items' => [['nama' => 'Serah terima', 'wajib' => true]]],
                ['nama' => 'IT', 'pic_type' => 'Organization', 'pic' => 'IT', 'items' => [['nama' => 'Email', 'wajib' => true], ['nama' => 'Laptop (jika ada)', 'wajib' => false]]]])]);
            $this->postForm('/clearance_setup', 'CL1');
            $secs = json_encode([['judul' => 'S', 'pertanyaan' => [['teks' => 'Kenapa?', 'jenis' => 'Text', 'wajib' => true]]]]);
            $this->api('POST', 'modules/records', ['collection' => '/exit_interview_setup', 'request_id' => (string) Str::uuid(), 'data' => ['kode' => 'EI1', 'nama' => 'Form', 'bagian' => $secs,
                'responden' => 'Employee and HRD', 'hrd_pic_type' => 'Employee', 'hrd_pic' => 'NOPE']])->assertStatus(422)->assertJsonValidationErrors('hrd_pic');
            $this->define('/exit_interview_setup', ['kode' => 'EI1', 'nama' => 'Form', 'bagian' => $secs, 'responden' => 'Employee and HRD', 'hrd_pic_type' => 'Employee', 'hrd_pic' => 'HR1']);
            $this->postForm('/exit_interview_setup', 'EI1');
            $terminate = function (string $no, string $reason) {
                $id = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => [
                    'tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => $reason, 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
                $this->act($id, 'approve')->assertOk();
                $this->act($id, 'post')->assertOk();
            };
            $terminate('E1', 'T1');
            $ess = fn (string $nik, string $method, string $path, array $body = []) => $this->withHeaders(['Authorization' => 'Bearer '.$this->essToken($nik)])->json($method, '/hris-ess/offboarding/'.$path, $body);
            $tasks = fn (string $nik) => $ess($nik, 'GET', 'tasks')->assertOk()->json('data');

            $this->withHeaders(['Authorization' => 'Bearer '.$this->essToken('E1', 'hris_web')])->getJson('/hris-ess/offboarding/tasks')->assertStatus(401);
            $t = $tasks('E1');
            $this->assertSame([1, 0, 0, 1, 0], [count($t['my_clearance']), count($t['pic']), count($t['confirm']), count($t['my_interview']), count($t['interview'])]);
            $this->assertSame(['Atasan', 'IT'], array_column($t['my_clearance'][0]['activities'], 'kegiatan'));
            [$sheet] = $tasks('IT2')['pic'];
            $this->assertSame([2, ['2.1', '2.2']], [$sheet['activities'][0]['no'], array_column($sheet['activities'][0]['items'], 'kode')]);
            $submit = fn (string $nik, int $no, string $comment) => $ess($nik, 'POST', 'clearance/'.$sheet['id'].'/submit', ['version' => $sheet['version'], 'kegiatan_no' => $no, 'comment' => $comment]);
            $submit('IT2', 1, 'Bukan bagian saya')->assertStatus(422);
            $submit('IT2', 2, '')->assertStatus(422);
            $submit('IT2', 2, 'Email dan akses sudah dihapus, laptop tidak ada')->assertOk()->assertJsonPath('data.progress', '2/3');
            $this->assertSame([], $tasks('IT1')['pic']);   // one PIC submitted for the organization
            [$sheet] = $tasks('FN1')['pic'];
            $ess('FN1', 'POST', 'clearance/'.$sheet['id'].'/confirm', ['version' => $sheet['version'], 'completion_date' => '2026-12-28'])->assertStatus(409);
            // HR may submit an activity in HRIS for the PIC
            $this->api('POST', 'offboarding/'.$sheet['id'].'/submit', ['version' => $sheet['version'], 'kegiatan_no' => 1, 'comment' => 'Serah terima selesai'])->assertOk()->assertJsonPath('data.status', 'Open');
            $this->assertSame([], $tasks('FN1')['pic']);
            [$sheet] = $tasks('FN1')['confirm'];
            $this->assertSame(['Done', 'Serah terima selesai', 'HRIS', HrisTime::today()], [$sheet['activities'][0]['status'], $sheet['activities'][0]['comment'], $sheet['activities'][0]['via'], $sheet['activities'][0]['tanggal']]);
            $ess('IT1', 'POST', 'clearance/'.$sheet['id'].'/confirm', ['version' => $sheet['version'], 'completion_date' => '2026-12-28'])->assertStatus(403);
            $ess('FN1', 'POST', 'clearance/'.$sheet['id'].'/confirm', ['version' => $sheet['version'], 'completion_date' => '2026-12-28'])->assertOk()->assertJsonPath('data.status', 'Closed');
            $d = $this->rows('/offboarding')[0]['data'];
            $items = array_column(json_decode($d['items'], true), null, 'kode');
            $this->assertSame(['IT2', 'It Two', 'ESS', 'Done', 'Email dan akses sudah dihapus, laptop tidak ada', HrisTime::today(), '2026-12-28', 'FN1', 'ESS'],
                [$items['2.2']['signed_by'], $items['2.2']['signed_name'], $items['2.2']['via'], $items['2.2']['status'], $items['2.2']['note'], $items['2.2']['tanggal'], $d['completion_date'], $d['confirmed_by'], $d['confirmed_via']]);

            [$iv] = $tasks('HR1')['interview'];
            $ess('E1', 'POST', 'interview/'.$iv['id'].'/answers', ['version' => $iv['version'], 'part' => 'hrd', 'answers' => ['Q1' => 'x']])->assertStatus(403);
            $ess('E1', 'POST', 'interview/'.$iv['id'].'/answers', ['version' => $iv['version'], 'part' => 'employee', 'answers' => ['Q1' => 'Keluarga']])->assertOk()->assertJsonPath('data.status', 'Open');
            $this->assertSame([], $tasks('E1')['my_interview']);
            [$iv] = $tasks('HR1')['interview'];
            $ess('HR1', 'POST', 'interview/'.$iv['id'].'/answers', ['version' => $iv['version'], 'part' => 'hrd', 'answers' => ['Q1' => 'Jarak rumah']])->assertOk()->assertJsonPath('data.status', 'Closed');
            $d = $this->rows('/exit_interview')[0]['data'];
            $this->assertSame(['Keluarga', 'Jarak rumah', 'Hr Person'], [json_decode($d['answers'], true)[0]['jawaban'], json_decode($d['answers_hrd'], true)[0]['jawaban'], $d['interviewer']]);

            // PHK needs no exit interview: only the clearance is made, and the missing list does not ask for it
            $terminate('IT1', 'PHK');
            $this->assertCount(2, $this->rows('/offboarding'));
            $this->assertCount(1, $this->rows('/exit_interview'));
            $this->assertSame([], array_values(array_filter(app(\App\Services\Hris\Offboarding::class)->missing(null, $db->table('employees')->pluck('id'))->get()->all(), fn ($r) => $r->employee_no === 'IT1')));

            // ESS asks HRIS before each use: an employee still works (last day today or later), a leaver and an unknown NIK do not
            $access = fn (string $nik) => $this->withHeaders(['Authorization' => 'Bearer '.$this->essToken($nik)])->getJson('/hris-ess/access');
            $access('E1')->assertOk()->assertJsonPath('data.active', true);
            $db->table('employees')->where('employee_no', 'E1')->update(['last_working_date' => HrisTime::today()]);
            $access('E1')->assertOk();
            $db->table('employees')->where('employee_no', 'E1')->update(['last_working_date' => date('Y-m-d', strtotime(HrisTime::today().' -1 day'))]);
            $access('E1')->assertStatus(403)->assertJsonPath('message', 'This employee has left the company.');
            $ess('E1', 'GET', 'tasks')->assertStatus(403);
            $access('NOBODY')->assertStatus(403);
        } finally {
            \Illuminate\Support\Facades\Schema::connection('hris')->dropIfExists('personal_access_token');
        }
    }

    /** A form is a draft until it is posted: a draft is changed or deleted, a posted one is never changed, only made Inactive (the user, 05-12-2026) */
    public function test_a_setup_form_is_a_draft_until_it_is_posted(): void
    {
        $acts = json_encode([['nama' => 'Serah Terima Dengan Atasan Langsung', 'pic_type' => 'Direct superior', 'items' => [['nama' => 'Laptop', 'wajib' => true]]]]);
        $this->define('/clearance_setup', ['kode' => 'D1', 'nama' => 'Draft one', 'kegiatan' => $acts]);
        $this->define('/clearance_setup', ['kode' => 'D2', 'nama' => 'Draft two', 'kegiatan' => $acts]);
        [$d1, $d2] = [collect($this->rows('/clearance_setup'))->firstWhere('data.kode', 'D1'), collect($this->rows('/clearance_setup'))->firstWhere('data.kode', 'D2')];
        $this->assertSame(['Open', 'Open'], [$d1['status'], $d2['status']]);

        // a draft is not used by a termination
        $id = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => [
            'tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();
        $this->assertSame([], $this->rows('/offboarding'));

        $this->api('PUT', 'modules/records/'.$d1['id'], ['version' => $d1['version'], 'data' => ['nama' => 'Draft one changed']])->assertOk();
        $this->api('POST', 'modules/records/'.$d2['id'].'/delete', ['version' => $d2['version']])->assertOk();
        $d1 = $this->postForm('/clearance_setup', 'D1');
        $this->assertSame(['Active', 'Draft one changed'], [$d1['status'], $d1['data']['nama']]);
        $this->api('PUT', 'modules/records/'.$d1['id'], ['version' => $d1['version'], 'data' => ['nama' => 'Changed after posting']])->assertStatus(409)->assertJsonPath('code', 'POSTED');
        $this->api('POST', 'modules/records/'.$d1['id'].'/delete', ['version' => $d1['version']])->assertStatus(409);
        $this->api('POST', 'modules/records/'.$d1['id'].'/status', ['version' => $d1['version'], 'status' => 'Open'])->assertStatus(409);
        $this->api('POST', 'modules/records/'.$d1['id'].'/status', ['version' => $d1['version'], 'status' => 'Inactive'])->assertOk();
        $this->assertSame(['Inactive', 'Draft one changed'], [$this->rows('/clearance_setup')[0]['status'], $this->rows('/clearance_setup')[0]['data']['nama']]);
    }

    /** Terminations imported as Posted or posted before a setup existed get their sheets when HR makes them (the user, 05-12-2026) */
    public function test_the_missing_sheets_of_posted_terminations_are_made_on_request(): void
    {
        $id = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => [
            'tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();   // no setup yet: nothing is made
        $this->assertSame([], $this->rows('/offboarding'));
        $this->api('POST', 'offboarding/make', ['ids' => [$id]])->assertStatus(409)->assertJsonPath('code', 'NO_SETUP');

        $m = $this->api('GET', 'offboarding/missing', ['from' => '2026-12-01'])->assertOk()->json('data');
        $this->assertSame([1, $id, false, false, false], [$m['total'], $m['rows'][0]['id'], $m['rows'][0]['has_sheet'], $m['rows'][0]['has_interview'], $m['ready']['clearance']]);
        $this->assertSame(0, $this->api('GET', 'offboarding/missing', ['from' => '2027-01-01'])->json('data.total'));

        $this->define('/clearance_item', ['kode' => 'IT', 'nama' => 'Laptop', 'pic' => 'IT1']);
        $this->api('POST', 'offboarding/make', ['ids' => [$id]])->assertOk()->assertJsonPath('data.sheets', 1)->assertJsonPath('data.interviews', 0);
        $this->assertSame([true, false], array_values(array_intersect_key($this->api('GET', 'offboarding/missing')->json('data.rows.0'), array_flip(['has_sheet', 'has_interview']))));

        $this->define('/exit_question', ['kode' => 'Q1', 'pertanyaan' => 'Why?', 'jenis' => 'Long text']);
        $this->api('POST', 'offboarding/make', ['ids' => [$id]])->assertOk()->assertJsonPath('data.sheets', 0)->assertJsonPath('data.interviews', 1);
        $this->assertSame(0, $this->api('GET', 'offboarding/missing')->json('data.total'));
        [$sheet] = $this->rows('/offboarding');
        [$iv] = $this->rows('/exit_interview');
        $this->assertSame(['2026-12-30', 'E1'], [$sheet['data']['last_working_date'], $iv['employee_no']]);
        $this->assertSame($sheet['record_key'] ?? null, $iv['record_key'] ?? null);   // one key: the interview date reaches this sheet
        $this->api('POST', 'offboarding/make', ['ids' => [$id]])->assertOk()->assertJsonPath('data.sheets', 0)->assertJsonPath('data.interviews', 0);
    }

    public function test_posting_a_termination_makes_the_clearance_and_the_exit_interview(): void
    {
        $this->define('/clearance_item', ['kode' => 'IT', 'nama' => 'Laptop and access', 'pic' => 'IT1', 'urutan' => '2']);
        $this->define('/clearance_item', ['kode' => 'FIN', 'nama' => 'Loans settled', 'pic' => 'FN1', 'urutan' => '1']);
        $this->define('/exit_question', ['kode' => 'Q1', 'pertanyaan' => 'Main reason?', 'jenis' => 'Multiple choice', 'pilihan' => "Salary\nCareer", 'urutan' => '1', 'wajib' => 'Yes']);
        $this->define('/exit_question', ['kode' => 'Q2', 'pertanyaan' => 'Anything else?', 'jenis' => 'Long text', 'urutan' => '2']);
        $this->assertSame([], $this->rows('/offboarding'));   // active employees are not in the list

        $id = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => [
            'tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->assertSame([], $this->rows('/offboarding'));
        $this->act($id, 'post')->assertOk();

        [$sheet] = $this->rows('/offboarding');
        $items = json_decode($sheet['data']['items'], true);
        $this->assertSame(['E1', 'Open', '0/2', '2026-12-30'], [$sheet['employee_no'], $sheet['status'], $sheet['data']['progress'], $sheet['data']['last_working_date']]);
        $this->assertSame([['FIN', 'FN1', 'Finance Person'], ['IT', 'IT1', 'It Person']], array_map(fn ($i) => [$i['kode'], $i['pic'], $i['pic_name']], $items));
        $this->api('PUT', 'modules/records/'.$sheet['id'], ['version' => $sheet['version'], 'data' => ['progress' => '2/2']])->assertStatus(409)->assertJsonPath('code', 'AUTO');

        $this->api('POST', 'offboarding/'.$sheet['id'].'/items', ['version' => $sheet['version'], 'items' => [['kode' => 'FIN', 'status' => 'Done', 'note' => 'Paid off']]])
            ->assertOk()->assertJsonPath('data.progress', '1/2')->assertJsonPath('data.status', 'Open');
        $this->api('POST', 'offboarding/'.$sheet['id'].'/items', ['version' => $sheet['version'] + 1, 'items' => [['kode' => 'IT', 'status' => 'Not applicable']]])
            ->assertOk()->assertJsonPath('data.status', 'Closed');
        $this->assertSame('Paid off', json_decode($this->rows('/offboarding')[0]['data']['items'], true)[0]['note']);

        [$iv] = $this->rows('/exit_interview');
        $send = fn (array $a) => $this->api('POST', 'exit-interview/'.$iv['id'].'/answers', ['version' => $iv['version'], 'interview_date' => '2026-12-29', 'interviewer' => 'HR', 'answers' => $a]);
        $send(['Q2' => 'Thanks'])->assertStatus(422);
        $send(['Q1' => 'Money'])->assertStatus(422);
        $send(['Q1' => 'Career', 'Q2' => 'Thanks'])->assertOk();
        $iv = $this->rows('/exit_interview')[0];
        $this->assertSame(['Closed', 'Career', 'HR'], [$iv['status'], json_decode($iv['data']['answers'], true)[0]['jawaban'], $iv['data']['interviewer']]);

        // unposting the termination cancels both; posting again makes new ones
        $this->act($id, 'unpost', 'Wrong date')->assertOk();
        $this->assertSame(['Canceled', 'Canceled'], [$this->rows('/offboarding')[0]['status'], $this->rows('/exit_interview')[0]['status']]);
        $this->act($id, 'post')->assertOk();
        $this->assertSame(['Open', 'Canceled'], array_column($this->rows('/offboarding'), 'status'));
    }
}

<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Face Card of mobile ESS comes from HRIS, as the HRIS report Facecard, never from the informance database (the user,
 * 10-12-2026). Everyone for an employee whose HRIS User Group opens /rpt_facecard, otherwise the own team. People are made up.
 */
class EssFaceCardTest extends HrisTestCase
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::connection('hris')->dropIfExists('personal_access_token');
        Schema::connection('hris')->create('personal_access_token', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('nik')->nullable();
            $t->string('token', 64);
            $t->timestamp('expires_at')->nullable();
        });
        $this->key = random_bytes(32);
        // the ESS superiors table is not in the test database: only the HRIS manager counts here
        config(['hris_bridge.enabled' => true, 'hris_bridge.users_connection' => 'hris', 'hris_bridge.users_key' => 'base64:'.base64_encode($this->key),
            'hris_bridge.superiors_table' => 'no_such_table']);
    }

    protected function tearDown(): void
    {
        DB::connection('hris')->table('employees')->update(['manager_employee_id' => null]);
        Schema::connection('hris')->dropIfExists('personal_access_token');
        parent::tearDown();
    }

    private function card(string $nik, string $query)
    {
        $db = DB::connection('hris');
        $plain = bin2hex(random_bytes(20));
        $id = $db->table('personal_access_token')->insertGetId(['name' => 'ess_mobile', 'nik' => $nik, 'token' => $plain, 'expires_at' => null]);
        $token = $id.'|'.(new Encrypter($this->key, 'AES-256-CBC'))->encryptString($plain);

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/hris-ess/facecard?'.$query);
    }

    public function test_the_face_card_follows_the_hris_facecard_and_its_rights(): void
    {
        $db = DB::connection('hris');
        $now = HrisTime::now();
        foreach ([['/posisi', 'J1', 'Juru Mudi'], ['/lokasi', 'OF1', 'Kantor Satu'], ['/tingkat_jabatan', 'C1', 'Staff C1'], ['/tipe_karyawan', 'PMN', 'PERMANENT']] as [$c, $k, $n]) {
            $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $n, 'status' => 'Active', 'data' => '{}', 'created_at' => $now]);
        }
        $id = [];
        // BOSS <- MID <- LOW; OUT has no superior; GONE has left; HR sees everyone through the Facecard menu
        foreach ([['BOSS', null, null], ['MID', 'BOSS', null], ['LOW', 'MID', null], ['OUT', null, null], ['GONE', 'BOSS', '2020-06-01'], ['HR', null, null]] as [$no, $mgr, $resign]) {
            $id[$no] = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => $resign ? 'Inactive' : 'Active',
                'company_code' => 'C1', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN',
                'physical_location_code' => 'OF1', 'payroll_location_code' => 'OF1', 'join_date' => '2020-01-01', 'birth_date' => '1990-01-01', 'birth_place' => 'Medan',
                'created_at' => $now, 'manager_employee_id' => $mgr ? $id[$mgr] : null, 'resign_date' => $resign]);
        }
        $db->table('employees')->where('id', $id['MID'])->update(['gender' => 'Female', 'personal_email' => 'mid@example.test']);
        $db->table('employee_assignments')->insert(['employee_id' => $id['MID'], 'type' => 'PTKP', 'code' => 'K/1', 'effective_from' => '2020-01-01', 'is_active' => 1, 'created_at' => $now]);
        foreach ([['education', 'Univ A', ['tipe' => 'Formal', 'jenjang' => 'SMA', 'inst' => 'SMA 1', 'mulai_th' => '2005', 'lulus' => '2008']],
            ['education', 'Univ B', ['tipe' => 'Formal', 'jenjang' => 'S1', 'jurusan' => 'Teknik', 'inst' => 'Univ B', 'mulai_th' => '2008', 'lulus' => '2012', 'terakhir' => 'Yes']],
            ['job_experience', 'PT Lama', ['pers' => 'PT Lama', 'jab' => 'Staff', 'mulai' => '2012-02-01', 'akhir' => '2019-12-31']]] as $i => [$s, $n, $d]) {
            $db->table('employee_details')->insert(['employee_id' => $id['MID'], 'section' => $s, 'sequence' => $i + 1, 'name' => $n, 'is_active' => 1, 'data' => json_encode($d), 'created_at' => $now]);
        }
        foreach ([['/performance_appraisal', ['year' => 2023, 'rating' => 'B']], ['/performance_appraisal', ['year' => 2024, 'rating' => 'A']], ['/performance_appraisal', ['year' => 2022, 'rating' => 'C']],
            ['/performance_appraisal', ['year' => 2021, 'rating' => 'D']],
            ['profile:jobh', ['efektif' => '2020-01-01', 'jab' => 'Helper', 'lvl' => 'B1', 'tipe' => 'CON']], ['profile:jobh', ['efektif' => '2022-01-01', 'jab' => 'Juru Mudi', 'lvl' => 'C1', 'tipe' => 'PMN']]] as $i => [$c, $d]) {
            $db->table('module_records')->insert(['collection' => $c, 'record_key' => 'R'.$i, 'employee_id' => $id['MID'], 'status' => 'Posted', 'data' => json_encode($d), 'created_at' => $now]);
        }
        // the PDR is read from talent_development.trn_pdr (PdrRows, 11-12-2026), not from a HRIS module
        $this->app->instance(\App\Services\Hris\PdrRows::class, new class extends \App\Services\Hris\PdrRows
        {
            public function of(array $niks): array
            {
                return in_array('MID', $niks, true) ? [['id' => 7, 'nik' => 'MID', 'year' => 2024, 'predikat' => 'Ready', 'saran' => '']] : [];
            }
        });
        $this->account('hr', $this->group('FC', 'Ordinary', ['/rpt_facecard' => []]), ['employee_no' => 'HR']);
        $this->account('other', $this->group('OT', 'Ordinary', ['/agama' => ['Edit']]), ['employee_no' => 'OUT']);
        $niks = fn (string $who) => array_column($this->card($who, 'part=employees')->assertOk()->json('data'), 'nik');

        // the own team through the HRIS manager (not the one who left); another menu is no right; the Facecard menu sees everyone active
        $this->assertEqualsCanonicalizing(['BOSS', 'MID', 'LOW'], $niks('BOSS'));
        $this->assertEqualsCanonicalizing(['MID', 'LOW'], $niks('MID'));
        $this->assertSame(['OUT'], $niks('OUT'));
        $this->assertEqualsCanonicalizing(['BOSS', 'MID', 'LOW', 'OUT', 'HR'], $niks('HR'));

        // one person: the parts of the HRIS Facecard
        $d = $this->card('BOSS', 'nik=MID')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        $this->assertSame(['Juru Mudi', 'Kantor Satu', 'Staff C1', 'PERMANENT'], [$d['employee']['nama_jabatan'], $d['employee']['nama_lokasi'], $d['employee']['nama_tingkat_jabatan'], $d['employee']['nama_tipe_karyawan']]);
        // PTKP only on the own card and for the Facecard menu
        $this->assertNull($d['employee']['ptkp']);
        $own = $this->card('MID', 'nik=MID')->json('data.employee');
        $this->assertSame(['K/1', 'P', 'mid@example.test'], [$own['ptkp'], $own['jenis_kelamin'], $own['email_pribadi']]);
        // gender and personal email only on the own card
        $this->assertSame([null, null], [$d['employee']['jenis_kelamin'], $d['employee']['email_pribadi']]);
        $this->assertSame('K/1', $this->card('HR', 'nik=MID')->json('data.employee.ptkp'));
        // the highest formal education; PA and PDR of the last 3 years, newest first; job history newest first, the older one closed
        $this->assertSame([['S1', 'Teknik', 'Univ B', '2008', '2012']], array_map(fn ($x) => [$x['nama_pendidikan'], $x['nama_jurusan'], $x['nama_institusi'], $x['tahun_awal'], $x['tahun_akhir']], $d['education']));
        $this->assertSame([['Staff', 'PT Lama', '2012', '2019']], array_map(fn ($x) => [$x['nama_jabatan'], $x['nama_perusahaan'], $x['tahun_awal'], $x['tahun_akhir']], $d['experience']));
        $this->assertSame([['2024', 'A'], ['2023', 'B'], ['2022', 'C']], array_map(fn ($x) => [$x['year'], $x['performance']], $d['pa']));
        $this->assertSame([['2024', 'Ready']], array_map(fn ($x) => [$x['year'], $x['predikat']], $d['pdr']));
        $this->assertSame([['Juru Mudi', '2022-01-01', null], ['Helper', '2020-01-01', '2021-12-31']], array_map(fn ($x) => [$x['nama_jabatan'], $x['tgl_awal'], $x['tgl_akhir']], $d['job_history']));

        // the sizes of the parts for the offline download: the JSON bytes of each part
        $sizes = $this->card('MID', 'part=sizes')->assertOk()->json('data');
        $this->assertSame(['employees', 'job_history', 'education', 'experience', 'pa', 'pdr'], array_keys($sizes));
        $this->assertSame(strlen(json_encode($this->card('MID', 'part=pa')->json('data'))), $sizes['pa']);

        // not in the team: refused; nothing asked; a wrong part; no token
        $this->card('LOW', 'nik=MID')->assertStatus(403);
        $this->card('OUT', 'nik=MID')->assertStatus(403);
        $this->card('MID', '')->assertStatus(422);
        $this->card('MID', 'part=kpi')->assertStatus(422);
        $this->flushHeaders()->getJson('/hris-ess/facecard?part=employees')->assertStatus(401);
        // one who has left signs in no more
        $this->card('GONE', 'part=employees')->assertStatus(403);
    }
}

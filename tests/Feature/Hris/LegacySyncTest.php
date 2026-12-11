<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\LegacySync;
use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** HRIS fills the old databases the apps of the other team read (the user, 04-12-2026). People and codes are made up. */
class LegacySyncTest extends HrisTestCase
{
    private const M = 'test_legacy_master';

    private const T = 'test_legacy_trx';

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection('hris');
        $this->dropLegacy();
        $db->statement('CREATE DATABASE '.self::M);
        $db->statement('CREATE DATABASE '.self::T);
        // a few tables as in the old databases: required columns without a default, a short name, a column with a default
        $db->statement('CREATE TABLE '.self::M.'.mst_posisi (kode varchar(10) NOT NULL PRIMARY KEY, nama varchar(10) NOT NULL, kode_tingkat_jabatan_awal varchar(10), kode_tingkat_jabatan_akhir varchar(10), aktif tinyint(1) DEFAULT 1, created_at datetime)');
        $db->statement('CREATE TABLE '.self::M.".mst_tingkat_jabatan (kode varchar(10) NOT NULL PRIMARY KEY, nama varchar(50) NOT NULL, kode_grup_tingkat_jabatan varchar(10) NOT NULL DEFAULT 'X', aktif tinyint(1) DEFAULT 1)");
        $db->statement('CREATE TABLE '.self::M.".mst_biodata (nik varchar(10) NOT NULL PRIMARY KEY, nama varchar(100) NOT NULL, tanggal_lahir date NOT NULL, tempat_lahir varchar(50) NOT NULL, jenis_kelamin enum('P','L'), kode_agama varchar(10) NOT NULL, tanggal_resign date, email_pribadi varchar(100))");
        $db->statement('CREATE TABLE '.self::M.'.mst_struktur_organisasi_detail (id bigint PRIMARY KEY, id_trn_posisi bigint NOT NULL, alias varchar(100), kode_group_tingkat_jabatan varchar(10) NOT NULL, start_date date NOT NULL, end_date date, id_so_detail bigint)');
        $db->statement('CREATE TABLE '.self::T.'.trn_posisi (id bigint PRIMARY KEY, id_trn_department bigint NOT NULL, kode_posisi varchar(10) NOT NULL)');
        $db->statement('CREATE TABLE '.self::T.'.trn_riwayat_tipe_karyawan (id bigint PRIMARY KEY, nik varchar(10) NOT NULL, kode_tipe_karyawan varchar(10) NOT NULL, tanggal_awal date NOT NULL, tanggal_akhir date, tanggal_akhir_kontrak date)');

        foreach ([['/posisi', 'J1', 'A very long job title', ['level_start' => 'C1', 'level_end' => 'C2']], ['/tingkat_jabatan', 'C1', 'Staff', ['kode_jl_group' => 'STF']],
            ['/tingkat_jabatan', 'C2', 'Senior', []], ['/trn_posisi', 'D1|L9|J1', 'J1', ['kode_department' => 'D1', 'kode_lokasi' => 'L9', 'kode_posisi' => 'J1', 'id_trn_department' => 7]]] as [$c, $k, $n, $d]) {
            $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $n, 'status' => 'Active', 'data' => json_encode((object) $d), 'created_at' => HrisTime::now()]);
        }
        foreach (['E1' => [null, 'Female'], 'E2' => ['2026-10-31', 'Male']] as $no => [$resign, $g]) {
            $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
                'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF1', 'payroll_location_code' => 'OF1',
                'join_date' => '2020-01-15', 'resign_date' => $resign, 'gender' => $g, 'birth_date' => '1990-05-06', 'religion_code' => 'R1',
                'personal_email' => $no === 'E1' ? 'e1@example.com' : null, 'created_at' => HrisTime::now()]);
        }
        config(['hris_legacy.enabled' => true, 'hris_legacy.connection' => 'hris', 'hris_legacy.hr_master' => self::M, 'hris_legacy.hr_transaksi' => self::T]);
    }

    protected function tearDown(): void
    {
        // the managers of the superior test point to each other: cleared, so the next test can empty employees
        DB::connection('hris')->table('employees')->update(['manager_employee_id' => null]);
        $this->dropLegacy();
        parent::tearDown();
    }

    private function dropLegacy(): void
    {
        DB::connection('hris')->statement('DROP DATABASE IF EXISTS '.self::M);
        DB::connection('hris')->statement('DROP DATABASE IF EXISTS '.self::T);
    }

    public function test_the_old_tables_get_the_hris_data_and_each_run_replaces_it(): void
    {
        $count = app(LegacySync::class)->run();
        $this->assertSame([1, 2, 2, 1, 2], [$count[self::M.'.mst_posisi'], $count[self::M.'.mst_tingkat_jabatan'], $count[self::M.'.mst_biodata'], $count[self::T.'.trn_posisi'], $count[self::T.'.trn_riwayat_tipe_karyawan']]);
        $this->assertNull($count[self::M.'.mst_agama']);   // not in this old database: left out

        $db = DB::connection('hris');
        $p = $db->table(self::M.'.mst_posisi')->first();
        $this->assertSame(['J1', 'A very lon', 'C1', 'C2', 1], [$p->kode, $p->nama, $p->kode_tingkat_jabatan_awal, $p->kode_tingkat_jabatan_akhir, (int) $p->aktif]);
        $this->assertSame(['STF', 'X'], $db->table(self::M.'.mst_tingkat_jabatan')->orderBy('kode')->pluck('kode_grup_tingkat_jabatan')->all());

        $b = $db->table(self::M.'.mst_biodata')->orderBy('nik')->get()->keyBy('nik');
        $this->assertSame(['Person E1', 'P', '1990-05-06', '', 'R1', null, 'e1@example.com'], [$b['E1']->nama, $b['E1']->jenis_kelamin, $b['E1']->tanggal_lahir, $b['E1']->tempat_lahir,
            $b['E1']->kode_agama, $b['E1']->tanggal_resign, $b['E1']->email_pribadi]);
        $this->assertSame(['L', '2026-10-31', null], [$b['E2']->jenis_kelamin, $b['E2']->tanggal_resign, $b['E2']->email_pribadi]);

        // the organization structure is made in SO Setup, never written by the sync (the user, 10-12-2026)
        $this->assertSame(0, $db->table(self::M.'.mst_struktur_organisasi_detail')->count());
        $this->assertSame(7, (int) $db->table(self::T.'.trn_posisi')->value('id_trn_department'));

        // HRIS changes, the next run shows it, without rows twice
        $db->table('employees')->where('employee_no', 'E2')->delete();
        $db->table('employees')->where('employee_no', 'E1')->update(['full_name' => 'Person E1 New']);
        app(LegacySync::class)->run();
        $this->assertSame(['E1' => 'Person E1 New'], $db->table(self::M.'.mst_biodata')->pluck('nama', 'nik')->all());
        $this->assertSame(1, $db->table(self::T.'.trn_riwayat_tipe_karyawan')->count());

        $this->artisan('hris:legacy-sync')->expectsOutputToContain('mst_biodata: 1 rows')->assertSuccessful();
        config(['hris_legacy.enabled' => false]);
        $this->artisan('hris:legacy-sync')->expectsOutputToContain('off')->assertSuccessful();
        $this->expectException(RuntimeException::class);
        app(LegacySync::class)->run();
    }

    public function test_ptk_rule_jl_group_order_and_the_structure_is_left_alone(): void
    {
        $db = DB::connection('hris');
        $tr = 'test_legacy_talent';
        $db->statement("DROP DATABASE IF EXISTS $tr");
        $db->statement("CREATE DATABASE $tr");
        try {
            $db->statement("CREATE TABLE $tr.mst_talent_request_rule (kode_perusahaan varchar(10) NOT NULL PRIMARY KEY, jumlah_approver tinyint NOT NULL DEFAULT 2, min_level_atas tinyint NOT NULL DEFAULT 2, min_grup_requester char(1) NOT NULL DEFAULT 'E', created_at datetime, updated_at datetime)");
            $db->statement('CREATE TABLE '.self::M.'.mst_struktur_organisasi (id bigint PRIMARY KEY, nama text)');
            $db->statement('CREATE TABLE '.self::M.'.mst_grup_tingkat_jabatan (kode varchar(10) NOT NULL PRIMARY KEY, nama varchar(50) NOT NULL, urutan_ptk char(1))');
            config(['hris_legacy.talent_recruitment' => $tr]);
            foreach ([['/jl_group', 'MGR', 'Manager', ['urutan_ptk' => 'C']], ['/jl_group', 'STF', 'Staff', ['urutan_ptk' => 'B']],
                ['/ptk_rule', 'O01', null, ['approvers_needed' => 1, 'levels_above_requester' => 1, 'lowest_requester_group' => 'MGR']],
                ['/ptk_rule', 'P02', null, ['approvers_needed' => 2, 'levels_above_requester' => 2, 'lowest_requester_group' => 'Group E']],
                ['/ptk_rule', 'P03', null, ['approvers_needed' => 1, 'levels_above_requester' => 1, 'lowest_requester_group' => 'NOPE']],
                ['/posisi', 'J0', 'Head', []]] as [$c, $k, $n, $d]) {
                $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $n, 'status' => 'Active', 'data' => json_encode((object) $d), 'created_at' => HrisTime::now()]);
            }
            $db->table('master_records')->where('collection', '/posisi')->where('record_key', 'J1')->update(['data' => json_encode(['level_start' => 'C1', 'level_end' => 'C2', 'kode_parent' => 'J0'])]);
            // two holders of the parent job title: one in another company, one in the same department (the one chosen)
            foreach (['B9' => 'X99', 'B1' => 'O01'] as $no => $co) {
                $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Boss '.$no, 'employment_status' => 'Active', 'company_code' => $co, 'department_code' => 'D1',
                    'job_title_code' => 'J0', 'job_level_code' => 'C2', 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF1', 'payroll_location_code' => 'OF1',
                    'join_date' => '2020-01-01', 'birth_date' => '1980-01-01', 'religion_code' => 'R1', 'created_at' => HrisTime::now()]);
            }
            $db->table(self::M.'.mst_struktur_organisasi')->insert(['id' => 5, 'nama' => 'Built in SO Setup']);
            $count = app(LegacySync::class)->run();

            $this->assertSame(2, $count["$tr.mst_talent_request_rule"]);   // P03: a group that is not a JL Group and not a letter is left out
            $this->assertSame(['O01' => '1|1|C', 'P02' => '2|2|E'], $db->table("$tr.mst_talent_request_rule")->orderBy('kode_perusahaan')->get()
                ->mapWithKeys(fn ($r) => [$r->kode_perusahaan => $r->jumlah_approver.'|'.$r->min_level_atas.'|'.$r->min_grup_requester])->all());
            $this->assertSame(['MGR' => 'C', 'STF' => 'B'], $db->table(self::M.'.mst_grup_tingkat_jabatan')->orderBy('kode')->pluck('urutan_ptk', 'kode')->all());
            // the structure HR builds in SO Setup stays as it is
            $this->assertSame([5 => 'Built in SO Setup'], $db->table(self::M.'.mst_struktur_organisasi')->pluck('nama', 'id')->all());
            $this->assertArrayNotHasKey(self::M.'.mst_struktur_organisasi_detail', $count);
        } finally {
            $db->statement("DROP DATABASE IF EXISTS $tr");
        }
    }

    public function test_superiors_and_the_position_of_each_employee_are_written_for_ess(): void
    {
        $db = DB::connection('hris');
        $db->statement('ALTER TABLE '.self::M.'.mst_biodata ADD nik_superior_01 varchar(10) NULL, ADD nik_superior_02 varchar(10) NULL');
        $db->statement('CREATE TABLE '.self::T.'.trn_riwayat_posisi (id bigint PRIMARY KEY, nik varchar(10) NOT NULL, id_posisi bigint NOT NULL, tanggal_awal date NOT NULL, tanggal_akhir date, tanggal_akhir_kontrak date)');
        $db->statement('CREATE TABLE '.self::T.'.trn_struktur_organisasi (id bigint PRIMARY KEY, id_so_detail bigint NOT NULL, nik varchar(10) NOT NULL, start_date date NOT NULL, end_date date)');
        $slot = fn (string $dept, string $loc, string $job, string $status = 'Active') => $db->table('master_records')->insertGetId(['collection' => '/trn_posisi', 'record_key' => "$dept|$loc|$job|$status",
            'name' => $job, 'status' => $status, 'data' => json_encode(['kode_department' => $dept, 'kode_lokasi' => $loc, 'kode_posisi' => $job, 'id_trn_department' => 7]), 'created_at' => HrisTime::now()]);
        $slot('D1', 'OF1', 'J1', 'Inactive');           // an inactive slot is never chosen, though it comes first
        $atOffice = $slot('D1', 'OF1', 'J1');          // J1 in D1 at OF1, where E1 and E2 work (the slot at L9 of setUp is another one)
        $held = $slot('D9', 'L1', 'J5');                // the slot B2 holds in the structure, though B2 has another job title
        foreach (['B1' => 'J0', 'B2' => 'J0'] as $no => $job) {
            $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Boss '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
                'job_title_code' => $job, 'job_level_code' => 'C2', 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF1', 'payroll_location_code' => 'OF1',
                'join_date' => '2019-01-01', 'birth_date' => '1980-01-01', 'religion_code' => 'R1', 'created_at' => HrisTime::now()]);
        }
        $id = $db->table('employees')->pluck('id', 'employee_no');
        // B1 <- B2 <- E1 <- E2; B1 is his own manager (left out)
        foreach (['B1' => 'B1', 'B2' => 'B1', 'E1' => 'B2', 'E2' => 'E1'] as $no => $mgr) {
            $db->table('employees')->where('employee_no', $no)->update(['manager_employee_id' => $id[$mgr]]);
        }
        $db->table(self::M.'.mst_struktur_organisasi_detail')->insert([['id' => 50, 'id_trn_posisi' => $held, 'kode_group_tingkat_jabatan' => 'MGR', 'start_date' => '2020-01-01', 'end_date' => null],
            ['id' => 51, 'id_trn_posisi' => $held, 'kode_group_tingkat_jabatan' => 'MGR', 'start_date' => '2020-01-01', 'end_date' => null]]);
        $db->table(self::T.'.trn_struktur_organisasi')->insert([['id' => 1, 'id_so_detail' => 50, 'nik' => 'B2', 'start_date' => '2021-01-01', 'end_date' => null],
            ['id' => 2, 'id_so_detail' => 51, 'nik' => 'B1', 'start_date' => '2020-01-01', 'end_date' => '2020-12-31'],   // B1 left that seat
            ['id' => 3, 'id_so_detail' => 52, 'nik' => 'E1', 'start_date' => '2026-12-01', 'end_date' => null]]);   // a newer seat of E1 ...
        // ... on an org position made in the old database only: the sync removes it, so the job title decides for E1
        $db->table(self::M.'.mst_struktur_organisasi_detail')->insert(['id' => 52, 'id_trn_posisi' => 999999, 'kode_group_tingkat_jabatan' => 'STF', 'start_date' => '2026-12-01', 'end_date' => null]);

        $count = app(LegacySync::class)->run();

        $sup = $db->table(self::M.'.mst_biodata')->orderBy('nik')->get()->mapWithKeys(fn ($b) => [$b->nik => [$b->nik_superior_01, $b->nik_superior_02]])->all();
        $this->assertSame(['B1' => [null, null], 'B2' => ['B1', null], 'E1' => ['B2', 'B1'], 'E2' => ['E1', 'B2']], $sup);
        // the slot in the structure first, then the job title in the department at the location; B1 holds no slot and J0 has none
        $this->assertSame(3, $count[self::T.'.trn_riwayat_posisi']);
        $this->assertSame(['B2' => $held, 'E1' => $atOffice, 'E2' => $atOffice], $db->table(self::T.'.trn_riwayat_posisi')->orderBy('nik')->pluck('id_posisi', 'nik')->map(fn ($v) => (int) $v)->all());
        $e2 = $db->table(self::T.'.trn_riwayat_posisi')->where('nik', 'E2')->first();
        $this->assertSame([(int) $id['E2'], '2020-01-15', '2026-10-31'], [(int) $e2->id, $e2->tanggal_awal, $e2->tanggal_akhir]);

        // HRIS changes the manager: the next run follows it
        $db->table('employees')->where('employee_no', 'E2')->update(['manager_employee_id' => $id['B2']]);
        app(LegacySync::class)->run();
        $e2 = $db->table(self::M.'.mst_biodata')->where('nik', 'E2')->first();
        $this->assertSame(['B2', 'B1'], [$e2->nik_superior_01, $e2->nik_superior_02]);
    }

    /** Big City and Show for Regional Trip of the master City (Business Trip reads them in the old mst_kota; the user, 11-12-2026). */
    public function test_city_flags_follow_hris_and_a_city_without_an_answer_keeps_the_old_value(): void
    {
        $db = DB::connection('hris');
        $db->statement('CREATE TABLE '.self::M.'.mst_kota (kode varchar(10) NOT NULL PRIMARY KEY, nama varchar(50) NOT NULL, kode_provinsi varchar(10), is_kota_besar tinyint(1) NOT NULL DEFAULT 0, tampil_regional tinyint(1) NOT NULL DEFAULT 1, aktif tinyint(1) DEFAULT 1)');
        $db->table(self::M.'.mst_kota')->insert([['kode' => 'MDN', 'nama' => 'Medan', 'is_kota_besar' => 1, 'tampil_regional' => 1],
            ['kode' => 'SBY', 'nama' => 'Surabaya', 'is_kota_besar' => 1, 'tampil_regional' => 0], ['kode' => 'BDG', 'nama' => 'Bandung', 'is_kota_besar' => 0, 'tampil_regional' => 0]]);
        foreach (['MDN' => [], 'SBY' => ['is_kota_besar' => 'No'], 'BDG' => ['is_kota_besar' => 'Yes', 'tampil_regional' => 'Yes'], 'NEW' => []] as $k => $d) {
            $db->table('master_records')->insert(['collection' => '/kota', 'record_key' => $k, 'name' => 'City '.$k, 'status' => 'Active',
                'data' => json_encode((object) (['kode' => $k, 'nama' => 'City '.$k, 'kode_provinsi' => 'P1'] + $d)), 'created_at' => HrisTime::now()]);
        }

        // once before HRIS_LEGACY=on: the cities of HRIS without an answer take the old values; an answer HRIS has stays
        $this->artisan('hris:legacy-city-flags', ['--dry' => true])->expectsOutputToContain('Would change: 2 cities; big cities: MDN')->assertSuccessful();
        $this->assertArrayNotHasKey('is_kota_besar', json_decode($db->table('master_records')->where('record_key', 'MDN')->value('data'), true));
        $this->artisan('hris:legacy-city-flags')->expectsOutputToContain('Changed: 2 cities; big cities: MDN')->assertSuccessful();
        $flags = fn () => $db->table('master_records')->where('collection', '/kota')->orderBy('record_key')->get()
            ->mapWithKeys(fn ($r) => [$r->record_key => [json_decode($r->data, true)['is_kota_besar'] ?? '', json_decode($r->data, true)['tampil_regional'] ?? '']])->all();
        $this->assertSame(['BDG' => ['Yes', 'Yes'], 'MDN' => ['Yes', 'Yes'], 'NEW' => ['', ''], 'SBY' => ['No', 'No']], $flags());
        $this->assertSame(2, (int) $db->table('master_records')->where('record_key', 'SBY')->value('version'));
        $this->assertSame('system', $db->table('audit_logs')->where('route', '/kota')->latest('id')->value('user_code'));
        $this->artisan('hris:legacy-city-flags')->expectsOutputToContain('Changed: 0 cities')->assertSuccessful();

        // the sync: Yes/No of HRIS become 1/0; a city HRIS has no answer for keeps the value of the old table (here a new city: the default)
        $db->table('master_records')->where('record_key', 'MDN')->update(['data' => json_encode(['kode' => 'MDN', 'nama' => 'City MDN', 'kode_provinsi' => 'P1'])]);
        app(LegacySync::class)->run();
        $this->assertSame(['BDG' => '1|1', 'MDN' => '1|1', 'NEW' => '0|1', 'SBY' => '0|0'], $db->table(self::M.'.mst_kota')->orderBy('kode')->get()
            ->mapWithKeys(fn ($r) => [$r->kode => $r->is_kota_besar.'|'.$r->tampil_regional])->all());
    }
}

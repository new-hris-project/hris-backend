<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssPermitPull;
use App\Services\Hris\HrisTime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Permits approved in ESS become Schedule Leave & Absence in HRIS, the kind from the Activity master of ESS (the user, 05-12-2026). */
class EssPermitPullTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('hris')->table('employees')->insert(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()]);
        $this->account('ess', $this->group('ADM', 'Administrator'));

        $s = Schema::connection('hris');
        $this->dropEss();
        $s->create('trn_izin', function (Blueprint $t) {
            $t->id();
            $t->string('nik');
            $t->string('reason')->nullable();
            foreach (['approved_at', 'rejected_at', 'canceled_at'] as $c) {
                $t->dateTime($c)->nullable();
            }
        });
        $s->create('trn_izin_detail', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_header');
            $t->string('kode_activity');
            $t->date('date');
            $t->time('start_time')->nullable();
            $t->time('end_time')->nullable();
        });
        $s->create('mst_activity', function (Blueprint $t) {
            $t->string('kode')->primary();
            $t->string('nama');
            $t->boolean('is_cuti_tidak_dibayar')->default(false);
            $t->boolean('is_late')->default(false);
        });
        DB::connection('hris')->table('mst_activity')->insert([
            ['kode' => 'ACT003', 'nama' => 'Sakit', 'is_cuti_tidak_dibayar' => false, 'is_late' => false],
            ['kode' => 'ACT005', 'nama' => 'Izin', 'is_cuti_tidak_dibayar' => false, 'is_late' => false],
            ['kode' => 'ACT014', 'nama' => 'Terlambat', 'is_cuti_tidak_dibayar' => false, 'is_late' => true],
            ['kode' => 'ACT016', 'nama' => 'Mangkir', 'is_cuti_tidak_dibayar' => false, 'is_late' => false],
        ]);
        config(['hris_ess.enabled' => true, 'hris_ess.user' => 'ess', 'hris_ess.from' => '2026-12-01']);
        $this->app->instance(\App\Services\Hris\Bridge\EssPullSource::class, new TableEssPullSource);
    }

    protected function tearDown(): void
    {
        $this->dropEss();
        parent::tearDown();
    }

    private function dropEss(): void
    {
        foreach (['trn_izin_detail', 'trn_izin', 'mst_activity'] as $t) {
            Schema::connection('hris')->dropIfExists($t);
        }
    }

    private function izin(array $days, array $head = []): int
    {
        $id = DB::connection('hris')->table('trn_izin')->insertGetId($head + ['nik' => 'E1', 'reason' => 'Doctor', 'approved_at' => '2026-12-01 09:00:00']);
        foreach ($days as $d) {
            DB::connection('hris')->table('trn_izin_detail')->insert(['id_header' => $id, 'kode_activity' => $d[0], 'date' => $d[1], 'start_time' => $d[2] ?? null, 'end_time' => $d[3] ?? null]);
        }

        return $id;
    }

    private function permits(): array
    {
        $this->token ?? $this->signIn('ess')->assertOk();

        return DB::connection('hris')->table('transactions')->where('type', '/leave_schedule')->orderBy('id')->pluck('id')->map(function ($id) {
            $d = $this->api('GET', "transactions/$id")->json('data');

            return [$d['status'], $d['data']['jenis'], $d['data']['hari'], substr($d['data']['mulai'], 0, 10), substr($d['data']['akhir'], 0, 10)];
        })->all();
    }

    public function test_approved_permits_become_posted_hris_absence_by_the_activity_master(): void
    {
        // sick Thursday to Monday is one paid permit; Mangkir is unpaid; a late arrival is its own day; hours in the morning are the 1st half
        $one = $this->izin([['ACT003', '2026-12-03'], ['ACT003', '2026-12-04'], ['ACT003', '2026-12-07'], ['ACT016', '2026-12-08'],
            ['ACT014', '2026-12-09', '08:30', '09:15'], ['ACT014', '2026-12-10', '08:30', '09:00'], ['ACT005', '2026-12-11', '08:00', '11:00']]);
        $this->izin([['ACT005', '2026-12-14']], ['approved_at' => null]);                                 // not approved yet
        $this->izin([['ACT005', '2026-12-15']], ['rejected_at' => '2026-12-01 11:00:00']);               // rejected
        $this->izin([['ACT005', '2026-11-20']]);                                                         // before HRIS_ESS_FROM

        $this->assertSame(['taken' => 1, 'reversed' => 0, 'errors' => 0], app(EssPermitPull::class)->run());
        $this->assertSame([
            ['Posted', 'Paid Permit', 'Full Day', '2026-12-03', '2026-12-07'],
            ['Posted', 'Absence (unpaid)', 'Full Day', '2026-12-08', '2026-12-08'],
            ['Posted', 'Late Present', 'Full Day', '2026-12-09', '2026-12-09'],
            ['Posted', 'Late Present', 'Full Day', '2026-12-10', '2026-12-10'],
            ['Posted', 'Paid Permit', '1st Half', '2026-12-11', '2026-12-11'],
        ], $this->permits());
        // once only
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 0], app(EssPermitPull::class)->run());

        // canceled in ESS after it was taken: reversed in HRIS
        DB::connection('hris')->table('trn_izin')->where('id', $one)->update(['canceled_at' => '2026-12-02 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 1, 'errors' => 0], app(EssPermitPull::class)->run());
        $this->assertSame(['Canceled'], array_values(array_unique(array_column($this->permits(), 0))));
    }
}

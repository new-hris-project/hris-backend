<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssLeavePull;
use App\Services\Hris\HrisTime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Leave approved in the ESS of the other team comes into HRIS (the user, 04-12-2026). People and dates are made up. */
class EssLeavePullTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('hris')->table('employees')->insert(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()]);
        $this->account('ess', $this->group('ADM', 'Administrator'));

        // the two ESS tables, here in the test database
        $s = Schema::connection('hris');
        $this->dropEss();
        $s->create('trn_cuti', function (Blueprint $t) {
            $t->id();
            $t->string('nik');
            $t->string('reason')->nullable();
            foreach (['approved_at', 'approved_final_at', 'rejected_at', 'canceled_at'] as $c) {
                $t->dateTime($c)->nullable();
            }
        });
        $s->create('trn_cuti_detail', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_header');
            $t->string('tipe')->nullable();
            $t->date('date');
        });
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
        Schema::connection('hris')->dropIfExists('trn_cuti_detail');
        Schema::connection('hris')->dropIfExists('trn_cuti');
    }

    private function cuti(string $nik, array $days, array $head = []): int
    {
        $id = DB::connection('hris')->table('trn_cuti')->insertGetId($head + ['nik' => $nik, 'reason' => 'Family', 'approved_at' => '2026-12-01 09:00:00']);
        foreach ($days as $date => $tipe) {
            DB::connection('hris')->table('trn_cuti_detail')->insert(['id_header' => $id, 'tipe' => $tipe, 'date' => $date]);
        }

        return $id;
    }

    private function leave(): array
    {
        $this->token ?? $this->signIn('ess')->assertOk();

        return DB::connection('hris')->table('transactions')->where('type', '/leave_schedule')->orderBy('id')->pluck('id')
            ->map(fn ($id) => [$this->api('GET', "transactions/$id")->json('data.status'), $this->api('GET', "transactions/$id")->json('data.data')])->all();
    }

    public function test_approved_leave_becomes_posted_hris_leave_once_and_a_cancel_in_ess_reverses_it(): void
    {
        // Thursday to Monday is one run of annual leave (the weekend is no working day), the unpaid Tuesday another
        $one = $this->cuti('E1', ['2026-12-03' => 'plafon', '2026-12-04' => 'plafon', '2026-12-07' => 'pinjam', '2026-12-08' => 'potong_gaji'], ['approved_final_at' => '2026-12-01 10:00:00']);
        $this->cuti('E1', ['2026-12-10' => 'potong_gaji']);                                            // waits for the final approver
        $this->cuti('E1', ['2026-12-11' => 'plafon'], ['rejected_at' => '2026-12-01 11:00:00']);       // rejected
        $this->cuti('E1', ['2026-11-20' => 'plafon']);                                                 // before HRIS_ESS_FROM
        $this->cuti('E1', ['2026-12-14' => 'plafon'], ['approved_at' => null]);                       // not approved yet

        $this->assertSame(['taken' => 1, 'reversed' => 0, 'errors' => 0], app(EssLeavePull::class)->run());
        $rows = $this->leave();
        $this->assertSame(['Posted', 'Posted'], array_column($rows, 0));
        $this->assertSame(['Annual Leave', '2026-12-03', '2026-12-07', '3'], [$rows[0][1]['jenis'], $rows[0][1]['mulai'], $rows[0][1]['akhir'], (string) $rows[0][1]['jumlah']]);
        $this->assertSame(['Absence (unpaid)', '2026-12-08', '2026-12-08'], [$rows[1][1]['jenis'], $rows[1][1]['mulai'], $rows[1][1]['akhir']]);
        $this->assertSame("ESS leave #$one: Family", $rows[0][1]['ket']);
        $this->assertEquals(-3, DB::connection('hris')->table('leave_entries')->sum('days'));

        // nothing twice
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 0], app(EssLeavePull::class)->run());
        $this->assertCount(2, $this->leave());

        // canceled in ESS: unposted and canceled in HRIS, the balance is back
        DB::connection('hris')->table('trn_cuti')->where('id', $one)->update(['canceled_at' => '2026-12-02 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 1, 'errors' => 0], app(EssLeavePull::class)->run());
        $this->assertSame(['Canceled', 'Canceled'], array_column($this->leave(), 0));
        $this->assertEquals(0, DB::connection('hris')->table('leave_entries')->sum('days'));
        $this->assertSame(['reversed', 'reversed'], DB::connection('hris')->table('ess_links')->orderBy('part')->pluck('state')->all());
    }

    public function test_a_request_hris_refuses_is_kept_with_the_reason_and_nothing_of_it_is_saved(): void
    {
        $bad = $this->cuti('NOBODY', ['2026-12-03' => 'plafon']);
        $ok = $this->cuti('E1', ['2026-12-03' => null]);                                              // special leave, without the balance
        $this->assertSame(['taken' => 1, 'reversed' => 0, 'errors' => 1], app(EssLeavePull::class)->run());
        $link = DB::connection('hris')->table('ess_links')->where('source_id', $bad)->first();
        $this->assertSame('error', $link->state);
        $this->assertStringContainsString('employee', $link->message);
        $this->assertSame('posted', DB::connection('hris')->table('ess_links')->where('source_id', $ok)->value('state'));
        $this->assertSame([['Posted', 'Paid Permit']], array_map(fn ($r) => [$r[0], $r[1]['jenis']], $this->leave()));
        $this->assertEquals(0, DB::connection('hris')->table('leave_entries')->sum('days'));
        // tried again in the next run
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 1], app(EssLeavePull::class)->run());
        $this->assertSame(1, DB::connection('hris')->table('ess_links')->where('source_id', $bad)->count());

        $this->artisan('hris:ess-pull')->assertFailed();
        config(['hris_ess.enabled' => false]);
        $this->artisan('hris:ess-pull')->expectsOutputToContain('ESS is off')->assertSuccessful();
        $this->expectException(RuntimeException::class);
        app(EssLeavePull::class)->run();
    }
}

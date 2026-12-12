<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssAttendancePull;
use App\Services\Hris\HrisTime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An attendance correction approved by HR in ESS replaces the time in and out of that day in HRIS (the user, 05-12-2026). */
class EssAttendancePullTest extends HrisTestCase
{
    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active',
            'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN',
            'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()]);
        $this->account('ess', $this->group('ADM', 'Administrator'));
        Schema::connection('hris')->dropIfExists('trn_attendance');
        Schema::connection('hris')->create('trn_attendance', function (Blueprint $t) {
            $t->id();
            $t->string('nik');
            $t->date('date');
            $t->time('time_in')->nullable();
            $t->time('time_out')->nullable();
            foreach (['approved_hrd_at', 'rejected_hrd_at', 'rejected_superior_at', 'canceled_at'] as $c) {
                $t->dateTime($c)->nullable();
            }
        });
        config(['hris_ess.enabled' => true, 'hris_ess.user' => 'ess', 'hris_ess.from' => '2026-12-01']);
        $this->app->instance(\App\Services\Hris\Bridge\EssPullSource::class, new TableEssPullSource);
    }

    protected function tearDown(): void
    {
        Schema::connection('hris')->dropIfExists('trn_attendance');
        parent::tearDown();
    }

    private function day(string $date): ?object
    {
        return DB::connection('hris')->table('attendance_days')->where('employee_id', $this->employee)->where('work_date', $date)->first();
    }

    public function test_an_approved_correction_replaces_the_day_and_a_cancel_puts_it_back(): void
    {
        // the tapped day before the correction
        DB::connection('hris')->table('attendance_days')->insert(['employee_id' => $this->employee, 'work_date' => '2026-12-02', 'status_code' => 'Present',
            'time_in' => '2026-12-02 09:40:00', 'time_out' => null, 'created_at' => HrisTime::now()]);
        $one = DB::connection('hris')->table('trn_attendance')->insertGetId(['nik' => 'E1', 'date' => '2026-12-02', 'time_in' => '08:00:00', 'time_out' => '17:00:00', 'approved_hrd_at' => '2026-12-03 08:00:00']);
        $night = DB::connection('hris')->table('trn_attendance')->insertGetId(['nik' => 'E1', 'date' => '2026-12-03', 'time_in' => '22:00:00', 'time_out' => '06:00:00', 'approved_hrd_at' => '2026-12-04 08:00:00']);
        DB::connection('hris')->table('trn_attendance')->insert(['nik' => 'E1', 'date' => '2026-12-04', 'time_in' => '08:00:00', 'time_out' => '17:00:00']);                // not approved by HR yet
        DB::connection('hris')->table('trn_attendance')->insert(['nik' => 'E9', 'date' => '2026-12-05', 'time_in' => '08:00:00', 'time_out' => '17:00:00', 'approved_hrd_at' => '2026-12-05 08:00:00']); // not in HRIS

        $this->assertSame(['taken' => 2, 'reversed' => 0, 'errors' => 1], app(EssAttendancePull::class)->run());
        $d = $this->day('2026-12-02');
        $this->assertSame(['2026-12-02 08:00:00', '2026-12-02 17:00:00', 540], [substr($d->time_in, 0, 19), substr($d->time_out, 0, 19), (int) $d->work_minutes]);
        $n = $this->day('2026-12-03');
        $this->assertSame(['2026-12-04 06:00:00', 480], [substr($n->time_out, 0, 19), (int) $n->work_minutes]);
        $this->assertSame('error', DB::connection('hris')->table('ess_links')->where('source', 'trn_attendance')->where('state', 'error')->value('state'));
        // once only (the error stays an error until it is fixed)
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 1], app(EssAttendancePull::class)->run());

        // canceled in ESS: the tapped day is back; the day that had nothing before is empty again
        DB::connection('hris')->table('trn_attendance')->whereIn('id', [$one, $night])->update(['canceled_at' => '2026-12-06 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 2, 'errors' => 1], app(EssAttendancePull::class)->run());
        $d = $this->day('2026-12-02');
        $this->assertSame(['2026-12-02 09:40:00', null], [substr($d->time_in, 0, 19), $d->time_out]);
        $this->assertNull($this->day('2026-12-03')->time_in);

        // a day locked by a posted payroll is not changed
        DB::connection('hris')->table('attendance_days')->where('work_date', '2026-12-02')->update(['is_locked' => true]);
        DB::connection('hris')->table('trn_attendance')->insert(['nik' => 'E1', 'date' => '2026-12-02', 'time_in' => '07:00:00', 'time_out' => '16:00:00', 'approved_hrd_at' => '2026-12-07 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 2], app(EssAttendancePull::class)->run());
        $this->assertSame('2026-12-02 09:40:00', substr($this->day('2026-12-02')->time_in, 0, 19));
    }
}

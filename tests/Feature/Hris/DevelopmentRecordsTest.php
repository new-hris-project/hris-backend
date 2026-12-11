<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Performance Appraisal Result, Training Plan and Training History are HRIS modules (module_records). What the schema cannot
 * say is checked by DevelopmentRecords (final test before production, 10-12-2026). All people here are fictional.
 */
class DevelopmentRecordsTest extends HrisTestCase
{
    private function add(string $collection, array $data, ?string $employee = null)
    {
        return $this->api('POST', 'modules/records', ['collection' => $collection, 'request_id' => (string) Str::uuid(), 'employee_no' => $employee, 'data' => $data]);
    }

    public function test_one_appraisal_result_per_employee_per_year_and_training_dates_and_scores_that_make_sense(): void
    {
        $db = DB::connection('hris');
        $db->table('master_records')->insert(['collection' => '/pa_rating', 'record_key' => 'B', 'name' => 'Good', 'status' => 'Active', 'data' => '{"kode":"B","nama":"Good"}', 'created_at' => HrisTime::now()]);
        foreach (['A', 'B'] as $no) {
            $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D01', 'job_title_code' => 'J01', 'job_level_code' => 'L01', 'employee_type_code' => 'PERM', 'physical_location_code' => 'JKT', 'payroll_location_code' => 'JKT', 'join_date' => '2020-01-01', 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();

        $first = $this->add('/performance_appraisal', ['year' => 2025, 'rating' => 'B'], 'A')->assertStatus(201)->json('data');
        $this->add('/performance_appraisal', ['year' => 2025, 'rating' => 'B'], 'A')->assertStatus(422)->assertJsonPath('errors.year.0', 'This employee already has an appraisal result for 2025.');
        $this->add('/performance_appraisal', ['year' => 2025, 'rating' => 'B'], 'B')->assertStatus(201);
        $this->add('/performance_appraisal', ['year' => 1, 'rating' => 'B'], 'A')->assertStatus(422)->assertJsonStructure(['errors' => ['year']]);
        $other = $this->add('/performance_appraisal', ['year' => 2024, 'rating' => 'B'], 'A')->assertStatus(201)->json('data');
        $this->api('PUT', 'modules/records/'.$other['id'], ['version' => 1, 'data' => ['year' => 2025]])->assertStatus(422);
        $this->api('PUT', 'modules/records/'.$first['id'], ['version' => 1, 'data' => ['remarks' => 'Same year, same record']])->assertOk();

        $plan = ['title' => 'K3', 'category' => 'Safety (K3)', 'provider' => 'P', 'method' => 'External', 'start_date' => '2026-12-20', 'end_date' => '2026-12-18', 'participants' => 0, 'budget' => 1];
        $this->add('/training_plan', $plan)->assertStatus(422)->assertJsonStructure(['errors' => ['end_date', 'participants']]);
        $planId = $this->add('/training_plan', ['end_date' => '2026-12-22', 'participants' => 10] + $plan)->assertStatus(201)->json('data.id');

        $done = ['training_name' => 'K3', 'training_date' => '2026-12-01', 'result' => 'Passed', 'score' => 150, 'hours' => -1, 'certificate_expiry' => '2026-01-01'];
        $this->add('/training_record', $done, 'A')->assertStatus(422)->assertJsonStructure(['errors' => ['score', 'hours', 'certificate_expiry']]);
        $this->add('/training_record', ['score' => 85, 'hours' => 16, 'certificate_expiry' => '2029-12-01'] + $done, 'A')->assertStatus(201);

        // the plan of a training history: an approved or closed Training Plan, picked by its id (QA A6, 11-12-2026)
        $ok = ['score' => 85, 'hours' => 16, 'certificate_expiry' => '2029-12-01'] + $done;
        $this->add('/training_record', ['plan_no' => (string) $planId] + $ok, 'A')->assertStatus(422)->assertJsonPath('errors.plan_no.0', 'Pick an approved or closed training plan.');
        $this->add('/training_record', ['plan_no' => 'K3-2026'] + $ok, 'A')->assertStatus(422)->assertJsonStructure(['errors' => ['plan_no']]);
        $this->add('/training_record', ['plan_no' => '999999'] + $ok, 'A')->assertStatus(422)->assertJsonStructure(['errors' => ['plan_no']]);
        $this->api('POST', 'modules/records/'.$planId.'/status', ['version' => 1, 'status' => 'Approved'])->assertOk();
        $history = $this->add('/training_record', ['plan_no' => (string) $planId] + $ok, 'B')->assertStatus(201)->json('data');
        $this->assertSame((string) $planId, $history['data']['plan_no']);
    }
}

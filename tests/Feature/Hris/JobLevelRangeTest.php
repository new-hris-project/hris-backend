<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Api\ApiMasters;
use App\Services\Hris\HrisTime;
use App\Services\Hris\JobLevelRange;
use Illuminate\Support\Facades\DB;

/** The PTK order of the job level groups and the groups of a job title come from the job levels (the user, 12-12-2026). */
class JobLevelRangeTest extends HrisTestCase
{
    private function master(string $collection, string $key, array $data, string $status = 'Active'): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => $data['nama'] ?? $key,
            'status' => $status, 'data' => json_encode(['kode' => $key] + $data), 'created_at' => HrisTime::now()]);
    }

    public function test_the_order_of_the_groups_and_the_range_of_a_job_title_follow_the_points_of_the_job_levels(): void
    {
        // E ranks above C by the points of its levels, whatever the letters or a typed order say
        $this->master('/jl_group', 'C', ['nama' => 'C', 'urutan_ptk' => 'J']);
        $this->master('/jl_group', 'E', ['nama' => 'E', 'urutan_ptk' => 'A']);
        $this->master('/jl_group', 'D', ['nama' => 'D']);
        $this->master('/tingkat_jabatan', 'C1', ['kode_jl_group' => 'C', 'lower_point' => 400, 'upper_point' => 449]);
        $this->master('/tingkat_jabatan', 'D1', ['kode_jl_group' => 'D', 'lower_point' => 600, 'upper_point' => 649]);
        $this->master('/tingkat_jabatan', 'E2', ['kode_jl_group' => 'E', 'lower_point' => 900, 'upper_point' => 949]);
        $this->master('/tingkat_jabatan', 'X9', ['kode_jl_group' => 'E', 'lower_point' => 100], 'Inactive');
        $this->master('/posisi', 'JD1', ['nama' => 'Supervisor', 'level_start' => 'C1', 'level_end' => 'D1']);
        $this->master('/posisi', 'JD2', ['nama' => 'Manager', 'level_start' => 'E2']);
        $this->master('/posisi', 'JD3', ['nama' => 'Unknown', 'level_start' => 'ZZ']);

        $range = new JobLevelRange;
        $this->assertSame(['C' => 1, 'D' => 2, 'E' => 3], $range->groupOrder());
        $this->assertSame(['C', 'D'], $range->titleGroups('C1', 'D1'));
        $this->assertSame(['C', 'D'], $range->titleGroups('D1', 'C1'));
        $this->assertSame(['E'], $range->titleGroups('E2', null));
        $this->assertSame([], $range->titleGroups('ZZ', null));

        $api = new ApiMasters;
        $groups = collect($api->query('/jl_group')->get())->mapWithKeys(fn ($r) => [$r->record_key => $api->present($r)['attributes']]);
        $this->assertSame(3, $groups['E']->ptk_order);
        $this->assertObjectNotHasProperty('urutan_ptk', $groups['C']);
        $titles = collect($api->query('/posisi')->get())->mapWithKeys(fn ($r) => [$r->record_key => $api->present($r)['attributes']]);
        $this->assertSame(['C', 'D'], $titles['JD1']->level_groups);
        $this->assertSame([], $titles['JD3']->level_groups);
    }

    public function test_a_level_without_points_can_still_start_or_end_a_range_and_its_group_comes_last(): void
    {
        // data to complete (12-12-2026): a level without points is not in the order, but a job title on it still gets its group
        $this->master('/tingkat_jabatan', 'C1', ['kode_jl_group' => 'C', 'lower_point' => 400, 'upper_point' => 449]);
        $this->master('/tingkat_jabatan', 'D1', ['kode_jl_group' => 'D', 'lower_point' => 600]);
        $this->master('/tingkat_jabatan', 'J', ['kode_jl_group' => 'J', 'lower_point' => '']);
        $this->master('/posisi', 'JD9', ['nama' => 'Director', 'level_start' => 'C1', 'level_end' => 'J']);

        $range = new JobLevelRange;
        $this->assertSame(['C' => 1, 'D' => 2, 'J' => 3], $range->groupOrder());
        $this->assertSame(['J'], $range->titleGroups('J', null));
        $this->assertSame(['C', 'J'], $range->jobTitleGroups('JD9'));
        $this->assertFalse($range->jobTitleKnown('NOPE'));
    }
}

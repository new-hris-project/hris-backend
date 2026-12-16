<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Recruitment\PlacementCheck;
use Illuminate\Support\Facades\DB;

/** The placement of a C&B proposal against the HRIS settings (recruitment, 15-12-2026). All codes here are fictional. */
class PlacementCheckTest extends HrisTestCase
{
    private object $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = (object) ['id' => 0];
        $this->mock(\App\Services\Hris\AccessService::class, fn ($m) => $m->shouldReceive('dataScope')->andReturnUsing(fn () => $this->scope));
        foreach (['/detail_perusahaan', '/trn_department', '/trn_posisi', '/template_gaji', '/npp_bpjs_tk', '/npp_bpjs_kes', '/pph_template'] as $c) {
            DB::connection('hris')->table('master_records')->where('collection', $c)->delete();
        }
        DB::connection('hris')->table('module_records')->where('collection', '_setting')->delete();
        $this->master('/detail_perusahaan', 'ZZ1|L1', ['kode_perusahaan' => 'ZZ1', 'kode_lokasi' => 'L1']);
        $this->master('/trn_department', 'D1|L1', ['kode_department' => 'D1', 'kode_lokasi' => 'L1']);
        $this->master('/template_gaji', 'TA', ['kode_perusahaan' => '']);
        $this->master('/template_gaji', 'TB', ['kode_perusahaan' => 'ZZ2']);
        $this->master('/pph_template', 'PA', ['companies' => 'ZZ1']);
    }

    private array $scope = ['all' => true];

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => $key, 'status' => 'Active',
            'data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    private function setting(string $key, array $value): void
    {
        $cols = app(\App\Services\Hris\ModuleStore::class)->columns('_setting', $key, [], ['value' => $value]);
        DB::connection('hris')->table('module_records')->where('collection', '_setting')->where('record_key', $key)->delete();
        DB::connection('hris')->table('module_records')->insert($cols + ['collection' => '_setting', 'record_key' => $key, 'status' => 'Active', 'created_at' => HrisTime::now()]);
    }

    private function codes(array $change = []): array
    {
        return array_column(app(PlacementCheck::class)->problems($change + ['company' => 'ZZ1', 'payroll_location' => 'L1', 'location' => 'W1', 'department' => 'D1',
            'job_title' => 'J1', 'level' => 'C1', 'types' => ['PMN', 'PBT'], 'template' => 'TA', 'date' => '2026-12-15'], $this->user), 'kode');
    }

    public function test_a_complete_placement_has_no_problem_and_a_setting_never_used_is_not_asked(): void
    {
        $this->assertSame([], $this->codes());
    }

    public function test_every_gap_is_named(): void
    {
        $this->assertSame(['template_perusahaan'], $this->codes(['template' => 'TB']));
        $this->assertSame(['template_perusahaan'], $this->codes(['template' => 'NONE']));
        $this->assertSame(['department'], $this->codes(['department' => 'D2']));
        $this->assertSame(['lokasi_payroll'], $this->codes(['payroll_location' => 'L9']));
        $this->assertSame(['pph'], $this->codes(['company' => 'ZZ3']));
        $this->assertSame(['ptk'], $this->codes(['department' => '', 'job_title' => '']));
        $this->scope = ['all' => false, 'companies' => ['ZZ2'], 'loc' => null, 'jl' => null, 'org' => null, 'dep' => false];
        $this->assertSame(['akses'], $this->codes());
    }

    public function test_the_memberships_once_they_are_in_use(): void
    {
        $this->master('/npp_bpjs_kes', 'N1', ['kode_perusahaan' => 'ZZ2']);
        $this->setting('kppMem', [['kpp' => 'K1', 'co' => ['ZZ2'], 'loc' => [], 'lvl' => []]]);
        $this->setting('nppKesMem', [['npp' => 'N1', 'co' => ['ZZ2'], 'loc' => [], 'lvl' => []]]);
        $this->assertSame(['kpp', 'bpjs_kes'], $this->codes());
    }

    public function test_a_membership_by_employee_type(): void
    {
        $this->master('/npp_bpjs_kes', 'N1', ['kode_perusahaan' => 'ZZ1']);
        $this->setting('nppKesMem', [['npp' => 'N1', 'co' => ['ZZ1'], 'typ' => ['PBT']], ['npp' => '', 'none' => 'Yes', 'reason' => 'R1', 'typ' => ['MGN']]]);
        $this->assertSame([], $this->codes());                          // permanent: the probation type fits
        $this->assertSame([], $this->codes(['types' => ['MGN']]));      // not registered by its type
        $this->assertSame(['bpjs_kes'], $this->codes(['types' => ['CON']]));
    }

    public function test_a_magang_needs_the_not_registered_rule_of_bpjs_kesehatan(): void
    {
        $this->master('/npp_bpjs_kes', 'N1', ['kode_perusahaan' => 'ZZ1']);
        $bu = ['npp' => 'N1', 'co' => ['ZZ1']];
        $rule = ['npp' => '', 'none' => 'Yes', 'reason' => 'R1', 'typ' => ['MGN']];
        $this->setting('nppKesMem', [$bu]);
        $this->assertSame(['bpjs_kes_magang'], $this->codes(['types' => ['MGN']]));
        $this->assertSame([], $this->codes(['types' => ['CON']]));
        $this->setting('nppKesMem', [$bu, $rule + ['co' => ['ZZ2']]]);      // a rule of another company does not help
        $this->assertSame(['bpjs_kes_magang'], $this->codes(['types' => ['MGN']]));
        $this->setting('nppKesMem', [$bu, $rule]);
        $this->assertSame([], $this->codes(['types' => ['MGN']]));
    }

    public function test_the_template_hris_would_use_must_be_the_one_of_the_proposal(): void
    {
        $this->setting('salTplMem', [['tpl' => 'TA', 'co' => ['ZZ1'], 'loc' => [], 'typ' => ['PBT']]]);
        $this->assertSame([], $this->codes());
        $this->assertSame(['template_members'], $this->codes(['types' => ['CON']]));
        $this->master('/template_gaji', 'TC', ['kode_perusahaan' => 'ZZ1']);
        $this->assertSame(['template_members'], $this->codes(['template' => 'TC']));
    }
}

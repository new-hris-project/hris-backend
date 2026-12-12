<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use Illuminate\Support\Facades\DB;

/** hris:uat-1212-fix fills the PCN Type rules and Salary Template › Members (the user, 12-12-2026). */
class Uat1212FixTest extends HrisTestCase
{
    private function master(string $collection, string $key, string $name, array $data = []): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    public function test_pcn_types_and_salary_template_members_are_filled_once_with_a_backup(): void
    {
        $this->master('/pcn_type', 'PCN001', 'Demotion', ['r_level' => 'Lower level']);
        $this->master('/pcn_type', 'PCN003', 'Lulus Probation', ['r_from' => 'PBT', 'r_to' => 'PMN']);
        $this->master('/pcn_type', 'PCN007', 'Mutasi', ['r_company' => 'No change']);
        $this->master('/template_gaji', 'GEN', 'General');
        $this->master('/template_gaji', 'SHP', 'Ship');
        foreach (['O01', 'O02', 'O03'] as $c) {
            $this->master('/perusahaan', $c, 'Company '.$c);
        }
        $map = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($map, "O01\tGeneral\nO02\tShip\nO03\tGeneral\nO09\tGeneral\nO01\tCarbon\n");
        $dir = sys_get_temp_dir().'/uat1212-'.uniqid();

        $this->artisan('hris:uat-1212-fix', ['--dry' => true, '--salary-map' => $map])->assertSuccessful();
        $this->assertSame('{"r_level":"Lower level"}', DB::connection('hris')->table('master_records')->where('record_key', 'PCN001')->value('data'));

        $this->artisan('hris:uat-1212-fix', ['--salary-map' => $map, '--backup' => $dir])->assertSuccessful();
        $data = fn (string $k) => json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/pcn_type')->where('record_key', $k)->value('data'), true);
        $this->assertSame(['First day of the month', 'No change'], [$data('PCN001')['r_day'], $data('PCN001')['r_company']]);
        $this->assertSame('First day of the month', $data('PCN007')['r_day']);
        $this->assertArrayNotHasKey('r_day', $data('PCN003'));
        $store = app(ModuleStore::class);
        $value = $store->fields($store->query('_setting')->where('record_key', 'salTplMem')->first())['value'];
        $this->assertSame([['tpl' => 'GEN', 'co' => ['O01', 'O03'], 'loc' => [], 'typ' => []], ['tpl' => 'SHP', 'co' => ['O02'], 'loc' => [], 'typ' => []]], $value);
        $this->assertCount(1, glob($dir.'/uat-1212-fix-*.tsv'));
        $this->assertStringContainsString('hris:uat-1212-fix', (string) DB::connection('hris')->table('audit_logs')->orderByDesc('id')->value('detail'));

        // a second run changes nothing: the PCN types are set and the members are kept
        $this->artisan('hris:uat-1212-fix', ['--salary-map' => $map, '--backup' => $dir])->assertSuccessful();
        $this->assertSame($value, $store->fields($store->query('_setting')->where('record_key', 'salTplMem')->first())['value']);
    }
}

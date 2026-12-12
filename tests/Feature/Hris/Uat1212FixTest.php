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
        // one member row per company; the templates combine Company
        $this->assertSame([['tpl' => 'GEN', 'co' => ['O01'], 'loc' => [], 'typ' => []], ['tpl' => 'GEN', 'co' => ['O03'], 'loc' => [], 'typ' => []], ['tpl' => 'SHP', 'co' => ['O02'], 'loc' => [], 'typ' => []]], $value);
        $this->assertSame('Company', json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/template_gaji')->where('record_key', 'SHP')->value('data'), true)['mem_dims']);
        $this->assertCount(1, glob($dir.'/uat-1212-fix-*.tsv'));
        $this->assertStringContainsString('hris:uat-1212-fix', (string) DB::connection('hris')->table('audit_logs')->orderByDesc('id')->value('detail'));

        // a second run changes nothing: the PCN types are set and the members are kept
        $this->artisan('hris:uat-1212-fix', ['--salary-map' => $map, '--backup' => $dir])->assertSuccessful();
        $this->assertSame($value, $store->fields($store->query('_setting')->where('record_key', 'salTplMem')->first())['value']);
    }

    public function test_the_thr_natal_setup_is_added_once_and_passes_the_checks_of_the_form(): void
    {
        foreach (['AG001', 'AG002', 'AG003', 'AG004', 'AG006'] as $a) {
            $this->master('/agama', $a, 'Religion '.$a);
        }
        $dir = sys_get_temp_dir().'/uat1212-'.uniqid();
        // an item of the formula that is not in Salary Items stops the run, as a save from the form
        $this->artisan('hris:uat-1212-fix', ['--thr-natal' => true, '--backup' => $dir])->assertFailed();
        foreach (['I01', 'I02', 'I16', 'I99', 'I31', 'T01', 'T04'] as $c) {
            $this->master('/komponen_gaji', $c, 'Item '.$c);
        }
        $this->artisan('hris:uat-1212-fix', ['--thr-natal' => true, '--dry' => true])->assertSuccessful();
        $this->assertSame(0, DB::connection('hris')->table('module_records')->where('collection', '/thr_setup')->count());
        $this->artisan('hris:uat-1212-fix', ['--thr-natal' => true, '--backup' => $dir])->assertSuccessful();
        $this->artisan('hris:uat-1212-fix', ['--thr-natal' => true, '--backup' => $dir])->assertSuccessful();
        $rows = DB::connection('hris')->table('module_records')->where('collection', '/thr_setup')->get();
        $this->assertSame([1, 'Active'], [$rows->count(), $rows[0]->status]);
        $f = app(ModuleStore::class)->fields($rows[0]);
        // a setup made before is brought in line (the user, 12-12-2026: trainees get no THR)
        DB::connection('hris')->table('module_records')->where('id', $rows[0]->id)->update(app(ModuleStore::class)->columns('/thr_setup', 'NATAL', [], ['excl_type' => 'EXP'] + $f));
        $this->artisan('hris:uat-1212-fix', ['--thr-natal' => true, '--backup' => $dir])->assertSuccessful();
        $f = app(ModuleStore::class)->fields(DB::connection('hris')->table('module_records')->where('collection', '/thr_setup')->first());
        $this->assertSame(["T01 = I01+I02+I16+I99\nT04 = I31", 'AG001,AG002,AG003,AG004,AG006', 'EXP,MGN,MHS,TRN', 'Not paid', 'Days worked / 365', ''], [$f['komponen'], $f['agama'], $f['excl_type'], $f['tka_rule'], $f['prorata'], (string) ($f['member'] ?? '')]);
    }

    public function test_bali_goes_with_ntt_and_maluku_with_sulawesi(): void
    {
        foreach (['BALI', 'MALUKU', 'NTB', 'SULSEL'] as $p) {
            $this->master('/provinsi', $p, 'Province '.$p);
        }
        $store = app(ModuleStore::class);
        DB::connection('hris')->table('module_records')->insert($store->columns('_setting', 'ltaArea', [], ['value' => [['kode' => 'NTTNTB', 'members' => ['NTB']], ['kode' => 'SULAWESI', 'members' => ['SULSEL']], ['kode' => 'JAWA', 'members' => ['BALI']]]])
            + ['collection' => '_setting', 'record_key' => 'ltaArea', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $dir = sys_get_temp_dir().'/uat1212-'.uniqid();
        $this->artisan('hris:uat-1212-fix', ['--bpc-areas' => true, '--dry' => true])->assertSuccessful();
        $this->artisan('hris:uat-1212-fix', ['--bpc-areas' => true, '--backup' => $dir])->assertSuccessful();
        $areas = collect($store->fields($store->query('_setting')->where('record_key', 'ltaArea')->first())['value'])->pluck('members', 'kode')->all();
        // Bali moves from JAWA to NTT/NTB; MALUKUU is not a province here, so it is not added
        $this->assertSame(['NTTNTB' => ['NTB', 'BALI'], 'SULAWESI' => ['SULSEL', 'MALUKU'], 'JAWA' => []], $areas);
        // for one business group a province may be on another island
        $this->master('/group_bisnis', 'FR', 'First Resources', ['bpc_max_persons' => '5']);
        $this->artisan('hris:uat-1212-fix', ['--bpc-island' => ['FR:BALI=JAWA', 'FR:XX=JAWA'], '--backup' => $dir])->assertSuccessful();
        $this->assertSame(['BALI=JAWA', '5'], array_values(array_intersect_key(json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/group_bisnis')->where('record_key', 'FR')->value('data'), true), ['bpc_island_map' => 1, 'bpc_max_persons' => 1])));
    }

    public function test_new_templates_start_later_and_the_bpc_rules_of_a_business_group_are_set(): void
    {
        $this->master('/template_gaji', 'SILVER', 'SILVER', ['tpl_items' => 'I01,I13,D01,B01']);
        $this->master('/perusahaan', 'O01', 'Company O01');
        $this->master('/group_bisnis', 'SGN', 'Group', ['nama' => 'Group']);
        $items = tempnam(sys_get_temp_dir(), 'itm');
        file_put_contents($items, "Carbon\tI01,I02,B01\nSILVER\tI01\n");
        $map = tempnam(sys_get_temp_dir(), 'map');
        file_put_contents($map, "O01\tCarbon\n");
        $dir = sys_get_temp_dir().'/uat1212-'.uniqid();
        $this->artisan('hris:uat-1212-fix', ['--salary-items' => $items, '--salary-map' => $map, '--from' => '2027-01-01', '--bpc-group' => 'SGN', '--bpc-eff' => '2026-01-01', '--backup' => $dir])->assertSuccessful();
        $tpl = json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/template_gaji')->where('record_key', 'CARBON')->value('data'), true);
        // the items of the file and the non-income items of SILVER; SILVER itself is kept
        $this->assertSame(['I01,I02,B01,D01', 'Company'], [$tpl['tpl_items'], $tpl['mem_dims']]);
        $this->assertSame(1, DB::connection('hris')->table('master_records')->where('collection', '/template_gaji')->where('record_key', 'SILVER')->count());
        $store = app(ModuleStore::class);
        $this->assertSame([['tpl' => 'CARBON', 'co' => ['O01'], 'loc' => [], 'typ' => [], 'from' => '2027-01-01']], $store->fields($store->query('_setting')->where('record_key', 'salTplMem')->first())['value']);
        $g = json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/group_bisnis')->where('record_key', 'SGN')->value('data'), true);
        $this->assertSame(['5', 'Yes', '3', '23', 'Yes', 'Yes'], [$g['bpc_max_persons'], $g['bpc_spouse'], $g['bpc_child_max'], $g['bpc_child_age'], $g['bpc_child_single'], $g['bpc_female_alone']]);
        $mx = collect($store->fields($store->query('_setting')->where('record_key', 'ltaMx')->first())['value']);
        $this->assertCount(25, $mx);
        $this->assertSame(7500000, $mx->first(fn ($r) => $r['from'] === 'SUMATERA' && $r['to'] === 'IRJA')['amt']);
        $this->assertSame(['SGN'], $mx->pluck('grp')->unique()->values()->all());

        // another group from a file of amounts in rupiah, without the persons rules; the rows of SGN are kept
        $this->master('/group_bisnis', 'FR', 'Group FR', ['nama' => 'Group FR']);
        $file = tempnam(sys_get_temp_dir(), 'bpc');
        file_put_contents($file, "JAWA\tIRJA\t11,000,000\nSUMATERA\tSUMATERA\t0\n");
        $this->artisan('hris:uat-1212-fix', ['--bpc-group' => 'FR', '--bpc-eff' => '2011-07-01', '--bpc-matrix' => $file, '--bpc-no-rules' => true, '--backup' => $dir])->assertSuccessful();
        $mx = collect($store->fields($store->query('_setting')->where('record_key', 'ltaMx')->first())['value']);
        $this->assertSame([25, 2], [$mx->where('grp', 'SGN')->count(), $mx->where('grp', 'FR')->count()]);
        $this->assertSame([11000000, 0], $mx->where('grp', 'FR')->pluck('amt')->values()->all());
        $this->assertArrayNotHasKey('bpc_max_persons', json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/group_bisnis')->where('record_key', 'FR')->value('data'), true));
    }
}

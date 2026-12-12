<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use Illuminate\Support\Facades\DB;

/** The legal masters of a new installation (installer, 12-12-2026) */
class LegalMastersTest extends HrisTestCase
{
    public function test_the_legal_masters_are_added_once_and_never_change_a_row_that_is_there(): void
    {
        $db = DB::connection('hris');
        $file = json_decode((string) file_get_contents(database_path('legal-masters.json')), true)['rows'];
        $this->assertNotEmpty($file);
        // only legal and general lists: nothing of companies, employees or salaries
        $this->assertSame([], array_values(array_diff(array_unique(array_column($file, 'collection')), \App\Console\Commands\HrisLegalMasters::COLLECTIONS)));
        $db->table('master_records')->where('collection', '/agama')->delete();
        $db->table('master_records')->insert(['collection' => '/agama', 'record_key' => $file[array_search('/agama', array_column($file, 'collection'), true)]['record_key'],
            'name' => 'Kept', 'data' => '{}', 'created_at' => now()]);
        $this->artisan('hris:legal-masters', ['action' => 'import'])->assertSuccessful();
        $this->assertSame('Kept', $db->table('master_records')->where('collection', '/agama')->where('name', 'Kept')->value('name'));
        $this->assertGreaterThan(100, $db->table('master_records')->whereIn('collection', ['/pph_ter', '/kota'])->count());
        $this->artisan('hris:legal-masters', ['action' => 'import'])->expectsOutput('0 rows added.')->assertSuccessful();
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
}

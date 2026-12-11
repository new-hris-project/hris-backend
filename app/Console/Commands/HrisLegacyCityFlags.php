<?php

namespace App\Console\Commands;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Big City (is_kota_besar) and Show for Regional Trip (tampil_regional) of a city are fields of the HRIS master City since 11-12-2026
 * (the user): Business Trip reads them in the old mst_kota, and LegacySync writes that table from HRIS. Run once before HRIS_LEGACY=on:
 * a city of HRIS without an answer gets the value of the old table (the old HRIS had no form for them). An answer HRIS has stays.
 */
class HrisLegacyCityFlags extends Command
{
    protected $signature = 'hris:legacy-city-flags {--dry : only count what would change, change nothing}';

    protected $description = 'Fills Big City and Show for Regional Trip of the HRIS cities from the old mst_kota (once, before HRIS_LEGACY=on)';

    private const FLAGS = ['is_kota_besar', 'tampil_regional'];

    public function handle(AuditService $audit): int
    {
        $m = config('hris_legacy.hr_master');
        try {
            $old = DB::connection(config('hris_legacy.connection'))->table("$m.mst_kota")->get(['kode', ...self::FLAGS])
                ->keyBy(fn ($r) => mb_strtolower((string) $r->kode));
        } catch (QueryException) {
            $this->error("The old table $m.mst_kota (with is_kota_besar and tampil_regional) cannot be read. Nothing was done.");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry');
        $db = DB::connection('hris');
        $changed = 0;
        $big = [];
        $db->transaction(function () use ($db, $old, $audit, $dry, &$changed, &$big) {
            foreach ($db->table('master_records')->where('collection', '/kota')->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                $o = $old[mb_strtolower((string) $r->record_key)] ?? null;
                if ($o === null) {
                    continue;
                }
                $data = json_decode((string) $r->data, true) ?: [];
                $new = $data;
                foreach (self::FLAGS as $k) {
                    if (! in_array($new[$k] ?? '', ['Yes', 'No'], true)) {
                        $new[$k] = (int) $o->$k === 1 ? 'Yes' : 'No';
                    }
                }
                if ($new === $data) {
                    continue;
                }
                $changed++;
                if ($new['is_kota_besar'] === 'Yes' && ($data['is_kota_besar'] ?? '') !== 'Yes') {
                    $big[] = $r->record_key;
                }
                if (! $dry) {
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            if ($changed > 0 && ! $dry) {
                $audit->add(['action' => 'Edit', 'route' => '/kota', 'record' => $changed.' cities', 'user_code' => 'system',
                    'detail' => 'Big City and Show for Regional Trip taken from the old HRIS (mst_kota) by hris:legacy-city-flags; big cities: '.($big ? implode(', ', $big) : 'none')], null);
            }
        });
        $this->line(($dry ? 'Would change' : 'Changed').": $changed cities; big cities: ".($big ? implode(', ', $big) : 'none'));

        return self::SUCCESS;
    }
}

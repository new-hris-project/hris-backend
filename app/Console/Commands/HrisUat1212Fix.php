<?php

namespace App\Console\Commands;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The settings the user asked to fill on 12-12-2026 ("Perlu diisi di setting tolong isikan saja"). Every change is counted,
 * the rows before are written to tools/data-fix-backup and one audit row is written; --dry only counts.
 * 1. PCN Type PCN001 Demotion: Company = "No change" (a move to another company is Demotion with Transfer Company).
 * 2. PCN Type Effective Date = "First day of the month" for Demotion, Promotion and Mutasi (with or without transfer company);
 *    Lulus Probation, Perpanjangan Kontrak and Promotion Acting stay "Any day".
 * 3. Salary Template › Members (setting salTplMem) from the user's file "Mapping Salary Template": a TSV of company code and
 *    template (code or name) given with --salary-map. Only when the setting has no rows yet; a template that is not in the
 *    master, or a company that is not, is listed and skipped.
 * 4. C&B Diary exceptions with an item by schedule are only counted (they belong in Salary by Schedule; none on 12-12-2026).
 */
class HrisUat1212Fix extends Command
{
    protected $signature = 'hris:uat-1212-fix {--dry : only count what would change, change nothing} {--salary-map= : TSV file, company code TAB template}
        {--backup= : the folder of the backup (default tools/data-fix-backup)}';

    protected $description = 'Fills the settings of the user\'s answers of 12-12-2026 (PCN Type rules, Salary Template members)';

    private const FIRST_DAY = ['PCN001', 'PCN002', 'PCN005', 'PCN006', 'PCN007', 'PCN008'];

    public function handle(AuditService $audit, ModuleStore $store): int
    {
        $dry = (bool) $this->option('dry');
        $db = DB::connection('hris');
        $out = [];
        $backup = [];
        $map = $this->salaryMap();
        if ($map === null) {
            return self::FAILURE;
        }
        $db->transaction(function () use ($db, $dry, $store, $map, &$out, &$backup) {
            // 1 and 2. PCN Type
            $changed = [];
            foreach ($db->table('master_records')->where('collection', '/pcn_type')->whereIn('record_key', self::FIRST_DAY)->where('status', '!=', 'Deleted')->lockForUpdate()->get() as $r) {
                $data = json_decode((string) $r->data, true) ?: [];
                $new = ['r_day' => 'First day of the month'] + $data;
                $new['r_day'] = 'First day of the month';
                if ($r->record_key === 'PCN001') {
                    $new['r_company'] = 'No change';
                }
                if ($new == $data) {
                    continue;
                }
                $backup[] = ['master_records', $r->id, '/pcn_type', $r->record_key, $r->version, (string) $r->data];
                $changed[] = $r->record_key;
                if (! $dry) {
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode((object) $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'version' => $r->version + 1, 'updated_at' => HrisTime::now()]);
                }
            }
            $out[] = 'PCN Type changed: '.($changed ? implode(', ', $changed) : 'none');

            // 3. Salary Template › Members
            if ($map) {
                $old = $store->query('_setting')->where('record_key', 'salTplMem')->lockForUpdate()->first();
                $rows = $old ? (array) ($store->fields($old)['value'] ?? []) : [];
                if ($rows) {
                    $out[] = 'Salary Template members: the setting already has '.count($rows).' row(s), not changed';
                } else {
                    $tpl = [];
                    foreach ($db->table('master_records')->where('collection', '/template_gaji')->where('status', 'Active')->get(['record_key', 'name']) as $t) {
                        $tpl[strtolower((string) $t->record_key)] = (string) $t->record_key;
                        $tpl[strtolower((string) $t->name)] ??= (string) $t->record_key;
                    }
                    $companies = array_flip($db->table('master_records')->where('collection', '/perusahaan')->where('status', '!=', 'Deleted')->pluck('record_key')->map(fn ($x) => (string) $x)->all());
                    $by = [];
                    $skip = [];
                    foreach ($map as [$co, $t]) {
                        $code = $tpl[strtolower($t)] ?? null;
                        if ($code === null || ! isset($companies[$co])) {
                            $skip[] = "{$co} > {$t}".($code === null ? ' (no template)' : ' (no company)');

                            continue;
                        }
                        $by[$code][] = $co;
                    }
                    $value = [];
                    foreach ($by as $code => $list) {
                        $value[] = ['tpl' => $code, 'co' => array_values(array_unique($list)), 'loc' => [], 'typ' => []];
                    }
                    $out[] = 'Salary Template members: '.count($value).' template(s), '.array_sum(array_map(fn ($v) => count($v['co']), $value)).' company(ies)'.($skip ? '; skipped '.implode(', ', $skip) : '');
                    $backup[] = ['module_records', $old->id ?? '', '_setting', 'salTplMem', $old->version ?? 0, '(no rows)'];
                    if (! $dry && $value) {
                        $cols = $store->columns('_setting', 'salTplMem', [], ['value' => $value]);
                        if ($old) {
                            $db->table('module_records')->where('id', $old->id)->update($cols + ['version' => $old->version + 1, 'updated_at' => HrisTime::now()]);
                        } else {
                            $db->table('module_records')->insert($cols + ['collection' => '_setting', 'record_key' => 'salTplMem', 'status' => 'Active', 'created_at' => HrisTime::now()]);
                        }
                    }
                }
            }

            // 4. C&B Diary exceptions with an item by schedule: counted only
            $schedule = array_flip($db->table('master_records')->where('collection', '/komponen_gaji')->get(['record_key', 'data'])
                ->filter(fn ($m) => ((json_decode((string) $m->data, true) ?: [])['metode'] ?? '') === 'Items by Schedule')->pluck('record_key')->map(fn ($x) => (string) $x)->all());
            $n = 0;
            foreach ($store->query('/cnb_exception')->where('status', '!=', 'Deleted')->get() as $r) {
                $n += isset($schedule[(string) ($store->fields($r)['code'] ?? '')]) ? 1 : 0;
            }
            $out[] = "C&B Diary exceptions with an item by schedule: $n";
        });
        if (! $dry && $backup) {
            $dir = (string) ($this->option('backup') ?: base_path('../tools/data-fix-backup'));
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true)) {
                $this->error('The backup folder cannot be made; nothing more is written.');

                return self::FAILURE;
            }
            $file = $dir.'/uat-1212-fix-'.date('Ymd-His').'.tsv';
            file_put_contents($file, "table\tid\tcollection\trecord_key\tversion\tdata (before)\n".implode("\n", array_map(fn ($r) => implode("\t", $r), $backup))."\n");
            $out[] = 'backup '.basename($file);
            $db->transaction(fn () => $audit->add(['action' => 'Edit', 'route' => '/pcn_type', 'record' => 'UAT data fix', 'user_code' => 'system',
                'detail' => 'hris:uat-1212-fix (the user, 12-12-2026): '.implode(' | ', $out)], null));
        }
        foreach ($out as $line) {
            $this->line(($dry ? '[dry] ' : '').$line);
        }

        return self::SUCCESS;
    }

    /** @return ?array<int, array{0:string,1:string}> null when the file cannot be read, [] when none is given */
    private function salaryMap(): ?array
    {
        $file = (string) $this->option('salary-map');
        if ($file === '') {
            return [];
        }
        if (! is_readable($file)) {
            $this->error('The salary map file cannot be read.');

            return null;
        }
        $rows = [];
        foreach (preg_split('/\r?\n/', (string) file_get_contents($file)) as $line) {
            $a = array_map('trim', explode("\t", $line));
            if (count($a) >= 2 && $a[0] !== '' && $a[1] !== '') {
                $rows[] = [$a[0], $a[1]];
            }
        }

        return $rows;
    }
}

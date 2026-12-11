<?php

namespace App\Console\Commands;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * First members of the PPh 21 templates (the user, 11-12-2026): every active company uses the template UMUM; an active employee
 * who uses another template now (EXPAT, TRAINEE) gets a C&B Diary exception "PPh 21 Template" with that template from the start
 * of the record, so the payroll keeps the template. Before a change the old rows are written to tools/data-fix-backup and the
 * change goes to the audit trail. --dry only counts. Running it again changes nothing that is already set.
 */
class HrisPphTemplateMembers extends Command
{
    protected $signature = 'hris:pph-template-members {--dry : only count what would change, change nothing} {--template=UMUM : the template of every active company} {--backup= : the folder of the backup (default tools/data-fix-backup)}';

    protected $description = 'Sets the members of the PPh 21 templates and the C&B Diary exceptions of the employees on another template (UAT 11-12-2026)';

    private const TYPE = 'PPh 21 Template';

    public function handle(AuditService $audit, ModuleStore $store): int
    {
        $dry = (bool) $this->option('dry');
        $main = (string) $this->option('template');
        $db = DB::connection('hris');
        $today = HrisTime::today();
        $tpl = $db->table('master_records')->where('collection', '/pph_template')->where('record_key', $main)->where('status', 'Active')->first();
        if (! $tpl) {
            $this->error("The template $main is not active.");

            return self::FAILURE;
        }
        $companies = $db->table('master_records')->where('collection', '/perusahaan')->where('status', 'Active')->orderBy('record_key')->pluck('record_key')->map(fn ($c) => (string) $c)->all();
        $data = json_decode((string) $tpl->data, true) ?: [];
        $now = array_values(array_filter(array_map('trim', explode(',', (string) ($data['companies'] ?? '')))));
        $add = array_values(array_diff($companies, $now));
        // a company that another active template already has stays there (a company is in one template only)
        $elsewhere = [];
        foreach ($db->table('master_records')->where('collection', '/pph_template')->where('status', 'Active')->where('record_key', '<>', $main)->get(['record_key', 'data']) as $o) {
            foreach (array_filter(array_map('trim', explode(',', (string) ((json_decode((string) $o->data, true) ?: [])['companies'] ?? '')))) as $c) {
                $elsewhere[$c] = (string) $o->record_key;
            }
        }
        $add = array_values(array_filter($add, fn ($c) => ! isset($elsewhere[$c])));

        // the template in force today of every active employee (the latest record)
        $rows = $db->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->where('e.employment_status', 'Active')
            ->where('a.type', 'PPH_TEMPLATE')->where('a.is_active', true)->where('a.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('a.effective_to')->orWhere('a.effective_to', '>=', $today))
            ->orderBy('a.employee_id')->orderByDesc('a.effective_from')->orderByDesc('a.id')
            ->get(['a.employee_id', 'a.code', 'a.effective_from', 'e.company_code', 'e.physical_location_code', 'e.department_code', 'e.job_level_code'])->unique('employee_id');
        $have = [];
        foreach ($store->all('/cnb_exception', 'Active') as $r) {
            if (in_array($r->fields['type'] ?? '', [self::TYPE, 'PPh Template'], true)) {
                $have[$r->employee_id][] = (string) ($r->fields['value'] ?? '');
            }
        }
        $exceptions = $rows->filter(function ($a) use ($main, $have, $elsewhere) {
            $code = (string) $a->code;
            $own = $elsewhere[(string) $a->company_code] ?? $main;

            return $code !== '' && $code !== $own && ! in_array($code, $have[$a->employee_id] ?? [], true);
        })->values();
        $per = $exceptions->countBy('code')->all();
        $out = ["Template $main: ".count($add).' compan(ies) added ('.count($now).' already members, '.count($elsewhere).' in another template)',
            'C&B Diary exceptions '.self::TYPE.': '.$exceptions->count().' new '.json_encode($per)];
        if ($dry || (! $add && $exceptions->isEmpty())) {
            foreach ($out as $line) {
                $this->line(($dry ? '[dry] ' : '').$line);
            }

            return self::SUCCESS;
        }

        // backup of the template row before the change; the new exception rows are listed after it (to take them back)
        $dir = (string) ($this->option('backup') ?: base_path('../tools/data-fix-backup'));
        if (! is_dir($dir) && ! mkdir($dir, 0775, true)) {
            $this->error('The backup folder cannot be made.');

            return self::FAILURE;
        }
        $file = $dir.'/pph-template-members-'.date('Ymd-His').'.tsv';
        file_put_contents($file, "table\tid\tcollection\trecord_key\tversion\tdata (before)\n"."master_records\t{$tpl->id}\t/pph_template\t{$main}\t{$tpl->version}\t{$tpl->data}\n");

        $ids = [];
        $db->transaction(function () use ($db, $store, $audit, $tpl, $data, $now, $add, $exceptions, $out, $file, &$ids) {
            $at = HrisTime::now();
            if ($add) {
                $row = $db->table('master_records')->where('id', $tpl->id)->lockForUpdate()->first(['version']);
                $db->table('master_records')->where('id', $tpl->id)->update(['data' => json_encode((object) (['companies' => implode(',', array_merge($now, $add))] + $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'version' => $row->version + 1, 'updated_at' => $at]);
            }
            foreach ($exceptions as $a) {
                $key = (string) Str::uuid();
                $fields = ['type' => self::TYPE, 'value' => (string) $a->code, 'from' => (string) $a->effective_from, 'to' => '',
                    'reason' => "Employee on template {$a->code}, not the template of the company (PPh 21 Template members, 11-12-2026)."];
                $ids[] = $db->table('module_records')->insertGetId($store->columns('/cnb_exception', $key, $fields) + ['collection' => '/cnb_exception', 'record_key' => $key,
                    'employee_id' => $a->employee_id, 'company_code' => $a->company_code, 'location_code' => $a->physical_location_code, 'department_code' => $a->department_code,
                    'job_level_code' => $a->job_level_code, 'status' => 'Active', 'version' => 1, 'created_at' => $at]);
            }
            // the audit row is written in the same transaction (AuditService needs one)
            $audit->add(['action' => 'Edit', 'route' => '/pph_template', 'record' => 'UAT data fix', 'user_code' => 'system',
                'detail' => 'hris:pph-template-members (UAT 11-12-2026): '.implode(' | ', $out).' | backup '.basename($file).' | new /cnb_exception ids '.($ids ? min($ids).'-'.max($ids) : '-')], null);
        });
        file_put_contents($file, "module_records (new /cnb_exception ids)\t".implode(',', $ids)."\n", FILE_APPEND);
        foreach ($out as $line) {
            $this->line($line);
        }
        $this->line('Backup: '.basename($file));

        return self::SUCCESS;
    }
}

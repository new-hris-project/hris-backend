<?php

namespace App\Console\Commands;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The legal and general masters an empty HRIS starts with (installer, 12-12-2026): tax (PTKP, TER, PPh rates, job allowance,
 * severance tax), BPJS, minimum wages, and general lists (religion, marital status, family relation, identity card type,
 * employment type, job level group, bank, country, province, city, blood type). No company, employee or salary data.
 *
 *   php artisan hris:legal-masters export   writes database/legal-masters.json from this database
 *   php artisan hris:legal-masters import   adds the rows that are missing (never changes a row that is there)
 */
class HrisLegalMasters extends Command
{
    protected $signature = 'hris:legal-masters {action : export or import} {--file= : another file than database/legal-masters.json}';

    protected $description = 'Export or import the legal and general masters for a new installation';

    public const COLLECTIONS = ['/ptkp', '/pph_ter', '/pph_pajak', '/biaya_jabatan', '/pph_pesangon', '/bpjs_tk', '/bpjs_kesehatan', '/umr',
        '/agama', '/status_pernikahan', '/family_relation', '/id_card_type', '/tipe_karyawan', '/jl_group', '/golongan_darah',
        '/bank', '/negara', '/provinsi', '/kota'];

    public function handle(AuditService $audit): int
    {
        $file = $this->option('file') ?: database_path('legal-masters.json');
        $db = DB::connection('hris');
        if ($this->argument('action') === 'export') {
            $rows = $db->table('master_records')->whereIn('collection', self::COLLECTIONS)->where('status', '!=', 'Deleted')
                ->orderBy('collection')->orderBy('record_key')->get(['collection', 'record_key', 'name', 'parent_key', 'effective_from', 'effective_to', 'status', 'data'])
                ->map(fn ($r) => ['data' => json_decode((string) $r->data, true)] + (array) $r)->all();
            file_put_contents($file, json_encode(['made' => HrisTime::today(), 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            $this->info(count($rows).' rows written.');

            return self::SUCCESS;
        }
        if ($this->argument('action') !== 'import') {
            $this->error('Use export or import.');

            return self::FAILURE;
        }
        $rows = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['rows'];
        $n = $db->transaction(function () use ($db, $rows, $audit) {
            $n = 0;
            foreach ($rows as $r) {
                if (! in_array($r['collection'], self::COLLECTIONS, true)
                    || $db->table('master_records')->where('collection', $r['collection'])->where('record_key', $r['record_key'])->exists()) {
                    continue;
                }
                $db->table('master_records')->insert(['data' => json_encode((object) ($r['data'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created_at' => HrisTime::now()] + array_intersect_key($r, array_flip(['collection', 'record_key', 'name', 'parent_key', 'effective_from', 'effective_to', 'status'])));
                $n++;
            }
            if ($n) {
                $audit->add(['action' => 'Add', 'route' => '/legal_masters', 'record' => 'installer', 'user_code' => 'system', 'detail' => "hris:legal-masters import: $n rows"]);
            }

            return $n;
        });
        $this->info("$n rows added.");

        return self::SUCCESS;
    }
}

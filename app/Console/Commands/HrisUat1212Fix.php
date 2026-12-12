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
        {--salary-items= : TSV file, template name TAB salary items (comma separated): a template that is not in the master is made}
        {--from= : the start date of the salary template members}
        {--bpc-group= : the business group that gets the BPC rules of the user (12-12-2026)} {--bpc-eff= : the effective date of its island amounts}
        {--bpc-matrix= : TSV file of the island amounts of the group (from TAB to TAB rupiah per person; 0 = no BPC); without it the First Resources amounts}
        {--bpc-no-rules : set only the island amounts, not the persons rules of First Resources}
        {--bpc-areas : put Bali with NTT/NTB and Maluku with Sulawesi in the BPC islands (the user, 12-12-2026)}
        {--bpc-island=* : a province on another island for one business group, GROUP:PROVINCE=ISLAND (the user, 12-12-2026: FR:BALI=JAWA)}
        {--loan-types : set the members of the loan types and make the unused ones inactive (the user, 12-12-2026)}
        {--thr-natal : add the THR Setup NATAL of the old HRIS Natal group (mst_grup_tunjangan 3; the user, 12-12-2026)}
        {--thr-simulate= : PERIOD:CUTOFF, e.g. 2026-12:2026-12-25: calculate THR NATAL for every employee without saving anything}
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
        try {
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

            // 3a. the salary templates of the user's file, next to SILVER: the items of the file and the items of SILVER that are
            // not income items (the deductions and the system items), so the payroll keeps calculating them
            $made = [];
            $silver = json_decode((string) $db->table('master_records')->where('collection', '/template_gaji')->where('record_key', 'SILVER')->value('data'), true) ?: [];
            $keep = array_values(array_filter(array_map('trim', explode(',', (string) ($silver['tpl_items'] ?? ''))), fn ($c) => $c !== '' && ! str_starts_with($c, 'I')));
            foreach ($this->tsv('salary-items') as [$name, $items]) {
                $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name));
                if ($db->table('master_records')->where('collection', '/template_gaji')->where(fn ($q) => $q->where('record_key', $key)->orWhere('name', $name))->exists()) {
                    continue;
                }
                $list = array_values(array_unique(array_merge(array_filter(array_map('trim', explode(',', $items))), $keep)));
                $made[] = "$key (".count($list).' items)';
                $backup[] = ['master_records', '(new)', '/template_gaji', $key, 0, '(none)'];
                if (! $dry) {
                    $db->table('master_records')->insert(['collection' => '/template_gaji', 'record_key' => $key, 'name' => $name, 'status' => 'Active', 'version' => 1,
                        'data' => json_encode(['kode' => $key, 'nama' => $name, 'kode_perusahaan' => '', 'tpl_items' => implode(',', $list), 'mem_dims' => 'Company'], JSON_UNESCAPED_SLASHES), 'created_at' => HrisTime::now()]);
                }
            }
            $out[] = 'Salary templates made: '.($made ? implode(', ', $made) : 'none');

            // 3. Salary Template › Members
            if ($map) {
                $old = $store->query('_setting')->where('record_key', 'salTplMem')->lockForUpdate()->first();
                $rows = $old ? (array) ($store->fields($old)['value'] ?? []) : [];
                if ($rows) {
                    $out[] = 'Salary Template members: the setting already has '.count($rows).' row(s), not changed';
                } else {
                    $tpl = [];
                    $rowsT = $db->table('master_records')->where('collection', '/template_gaji')->where('status', 'Active')->get(['record_key', 'name'])->all();
                    foreach ($dry ? $this->tsv('salary-items') : [] as [$name]) {
                        // in a dry run the templates are not made: count them as if they were
                        $rowsT[] = (object) ['record_key' => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name)), 'name' => $name];
                    }
                    foreach ($rowsT as $t) {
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
                    // one member row per company (the user, 12-12-2026: a template chooses its combination, here Company)
                    $value = [];
                    foreach ($by as $code => $list) {
                        foreach (array_values(array_unique($list)) as $co) {
                            $value[] = ['tpl' => $code, 'co' => [$co], 'loc' => [], 'typ' => []] + ((string) $this->option('from') !== '' ? ['from' => (string) $this->option('from')] : []);
                        }
                        $t = $db->table('master_records')->where('collection', '/template_gaji')->where('record_key', $code)->first();
                        $td = $t ? (json_decode((string) $t->data, true) ?: []) : [];
                        if ($t && ($td['mem_dims'] ?? '') === '') {
                            $backup[] = ['master_records', $t->id, '/template_gaji', $code, $t->version, (string) $t->data];
                            if (! $dry) {
                                $db->table('master_records')->where('id', $t->id)->update(['data' => json_encode((object) ($td + ['mem_dims' => 'Company']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $t->version + 1, 'updated_at' => HrisTime::now()]);
                            }
                        }
                    }
                    $out[] = 'Salary Template members: '.count($by).' template(s), '.count($value).' company(ies)'.($skip ? '; skipped '.implode(', ', $skip) : '');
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

            // 5. BPC rules of one business group (the user, 12-12-2026, from the BPC guide): at most 5 persons (employee, spouse and
            // 3 children up to 23 years, unmarried and not working); a female employee alone; the island amounts (Rp 000 per person)
            if (($grp = (string) $this->option('bpc-group')) !== '') {
                $g = $db->table('master_records')->where('collection', '/group_bisnis')->where('record_key', $grp)->lockForUpdate()->first();
                if (! $g) {
                    $out[] = "BPC: business group $grp not found";
                } else {
                    $data = json_decode((string) $g->data, true) ?: [];
                    $new = $this->option('bpc-no-rules') ? $data : array_merge($data, ['bpc_max_persons' => '5', 'bpc_spouse' => 'Yes', 'bpc_child_max' => '3', 'bpc_child_age' => '23', 'bpc_child_single' => 'Yes', 'bpc_female_alone' => 'Yes', 'bpc_parents' => 'No']);
                    $backup[] = ['master_records', $g->id, '/group_bisnis', $grp, $g->version, (string) $g->data];
                    if (! $dry && $new != $data) {
                        $db->table('master_records')->where('id', $g->id)->update(['data' => json_encode((object) $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $g->version + 1, 'updated_at' => HrisTime::now()]);
                    }
                    $isl = ['JAWA', 'SUMATERA', 'KALIMANTAN', 'SULAWESI', 'IRJA'];
                    $amt = [[1500, 2000, 2700, 2000, 6000], [2000, 1500, 4000, 2800, 7500], [2700, 4000, 2000, 2400, 7000], [2000, 2800, 2400, 1500, 7500], [6000, 7500, 7000, 7500, 2500]];
                    $eff = (string) ($this->option('bpc-eff') ?: '2026-01-01');
                    $mx = $store->query('_setting')->where('record_key', 'ltaMx')->lockForUpdate()->first();
                    $rowsM = $mx ? array_values(array_filter((array) ($store->fields($mx)['value'] ?? []), fn ($r) => ! (($r['grp'] ?? '') === $grp && ($r['eff'] ?? '') === $eff))) : [];
                    $given = $this->tsv('bpc-matrix');
                    foreach ($given as [$from, $to, $rp]) {
                        $rowsM[] = ['from' => strtoupper(trim($from)), 'to' => strtoupper(trim($to)), 'amt' => (int) preg_replace('/\D/', '', (string) $rp), 'eff' => $eff, 'grp' => $grp];
                    }
                    foreach ($given ? [] : $isl as $i => $from) {
                        foreach ($isl as $j => $to) {
                            $rowsM[] = ['from' => $from, 'to' => $to, 'amt' => $amt[$i][$j] * 1000, 'eff' => $eff, 'grp' => $grp];
                        }
                    }
                    $backup[] = ['module_records', $mx->id ?? '', '_setting', 'ltaMx', $mx->version ?? 0, '(rows of other groups kept; '.$grp.' '.$eff.' replaced)'];
                    if (! $dry) {
                        $cols = $store->columns('_setting', 'ltaMx', [], ['value' => $rowsM]);
                        $mx ? $db->table('module_records')->where('id', $mx->id)->update($cols + ['version' => $mx->version + 1, 'updated_at' => HrisTime::now()])
                            : $db->table('module_records')->insert($cols + ['collection' => '_setting', 'record_key' => 'ltaMx', 'status' => 'Active', 'created_at' => HrisTime::now()]);
                    }
                    $out[] = 'BPC '.($this->option('bpc-no-rules') ? '' : "rules of $grp set; ")."island amounts of $grp from $eff: ".($given ? count($given) : 25);
                }
            }

            // 7. BPC islands (the user, 12-12-2026): Bali goes with NTT/NTB, Maluku with Sulawesi; a province is in one island only
            if ($this->option('bpc-areas')) {
                $move = ['BALI' => 'NTTNTB', 'MALUKU' => 'SULAWESI', 'MALUKUU' => 'SULAWESI'];
                $known = array_flip($db->table('master_records')->where('collection', '/provinsi')->pluck('record_key')->map(fn ($x) => (string) $x)->all());
                $ar = $store->query('_setting')->where('record_key', 'ltaArea')->lockForUpdate()->first();
                $areas = $ar ? array_values((array) ($store->fields($ar)['value'] ?? [])) : [];
                $codes = array_column($areas, 'kode');
                $done = [];
                foreach ($move as $prov => $to) {
                    if (! isset($known[$prov]) || ! in_array($to, $codes, true)) {
                        $done[] = "$prov: ".(isset($known[$prov]) ? "island $to not found" : 'province not found');

                        continue;
                    }
                    foreach ($areas as &$a) {
                        $m = array_values(array_filter((array) ($a['members'] ?? []), fn ($x) => $x !== $prov));
                        $a['members'] = $a['kode'] === $to ? array_merge($m, [$prov]) : $m;
                    }
                    unset($a);
                    $done[] = "$prov > $to";
                }
                $before = $ar ? (array) ($store->fields($ar)['value'] ?? []) : [];
                if ($areas != $before) {
                    $backup[] = ['module_records', $ar->id ?? '', '_setting', 'ltaArea', $ar->version ?? 0, json_encode($before)];
                    if (! $dry) {
                        $db->table('module_records')->where('id', $ar->id)->update($store->columns('_setting', 'ltaArea', [], ['value' => $areas]) + ['version' => $ar->version + 1, 'updated_at' => HrisTime::now()]);
                    }
                }
                $out[] = 'BPC islands: '.implode(', ', $done).($areas == $before ? ' (already so)' : '');
            }

            // 8. the islands of one business group (Business Group › bpc_island_map)
            foreach ((array) $this->option('bpc-island') as $spec) {
                if (! preg_match('/^([^:]+):([^=]+)=(.+)$/', trim((string) $spec), $m)) {
                    $out[] = "BPC island $spec: use GROUP:PROVINCE=ISLAND";

                    continue;
                }
                [$grp, $prov, $isl] = [trim($m[1]), strtoupper(trim($m[2])), strtoupper(trim($m[3]))];
                $g = $db->table('master_records')->where('collection', '/group_bisnis')->where('record_key', $grp)->lockForUpdate()->first();
                $ar = $store->query('_setting')->where('record_key', 'ltaArea')->first();
                $islands = $ar ? array_column((array) ($store->fields($ar)['value'] ?? []), 'kode') : [];
                if (! $g || ! in_array($isl, $islands, true) || ! $db->table('master_records')->where('collection', '/provinsi')->where('record_key', $prov)->exists()) {
                    $out[] = "BPC island $spec: ".(! $g ? 'business group not found' : (! in_array($isl, $islands, true) ? 'island not found' : 'province not found'));

                    continue;
                }
                $data = json_decode((string) $g->data, true) ?: [];
                $map = [];
                foreach (preg_split('/[,;\s]+/', (string) ($data['bpc_island_map'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $pair) {
                    [$p, $i] = array_pad(explode('=', $pair, 2), 2, '');
                    $map[strtoupper($p)] = strtoupper($i);
                }
                $map[$prov] = $isl;
                $text = implode(',', array_map(fn ($p, $i) => "$p=$i", array_keys($map), $map));
                if (($data['bpc_island_map'] ?? '') !== $text) {
                    $backup[] = ['master_records', $g->id, '/group_bisnis', $grp, $g->version, (string) $g->data];
                    if (! $dry) {
                        $db->table('master_records')->where('id', $g->id)->update(['data' => json_encode((object) (['bpc_island_map' => $text] + $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $g->version + 1, 'updated_at' => HrisTime::now()]);
                    }
                }
                $out[] = "BPC island of $grp: $text";
            }

            // 9. THR Natal (the user, 12-12-2026): the old Natal group as a THR Setup by components; the month and the cut-off are
            // given at Generate and the tax comes from the TER of the month, so the setup has no fields for them
            if ($this->option('thr-natal')) {
                $data = app(\App\Services\Hris\FieldRules::class)->check(app(\App\Services\Hris\SchemaService::class)->modules()['/thr_setup']['fields'], self::NATAL);
                $items = $db->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->pluck('record_key')->flip()->all();
                \App\Services\Hris\Payroll\ThrSetup::check($data, fn (string $code) => isset($items[$code]));
                $old = $store->query('/thr_setup')->where('record_key', 'NATAL')->lockForUpdate()->first();
                $have = $old ? $store->fields($old) : null;
                if ($old && array_intersect_key($have, $data) == $data) {
                    $out[] = 'THR Setup NATAL: already so ('.$old->status.'), not changed';
                } elseif ($old) {
                    $backup[] = ['module_records', $old->id, '/thr_setup', 'NATAL', $old->version, (string) $old->data];
                    if (! $dry) {
                        $db->table('module_records')->where('id', $old->id)->update($store->columns('/thr_setup', 'NATAL', [], $data + $have) + ['version' => $old->version + 1, 'updated_at' => HrisTime::now()]);
                    }
                    $out[] = 'THR Setup NATAL: changed '.implode(', ', array_keys(array_diff_assoc(array_map('strval', $data), array_map('strval', array_intersect_key($have, $data)))));
                } else {
                    $backup[] = ['module_records', '(new)', '/thr_setup', 'NATAL', 0, '(none)'];
                    if (! $dry) {
                        $db->table('module_records')->insert($store->columns('/thr_setup', 'NATAL', [], $data) + ['collection' => '/thr_setup', 'record_key' => 'NATAL', 'status' => 'Active', 'created_at' => HrisTime::now()]);
                    }
                    $out[] = 'THR Setup NATAL: added (Active)';
                }
            }

            // 6. Loan Type members (the user, 12-12-2026): picked from the location and level masters as they are today (a member
            // list, not a rule: a location made later is not a member until someone adds it). Found by the name of the loan type.
            if ($this->option('loan-types')) {
                $codes = fn (string $c) => $db->table('master_records')->where('collection', $c)->where('status', 'Active')->orderBy('record_key')->pluck('record_key')->map(fn ($x) => (string) $x)->all();
                $locs = $codes('/lokasi');
                $levels = $codes('/tingkat_jabatan');
                $notOf = array_values(array_filter($locs, fn ($c) => ! str_starts_with(strtoupper($c), 'OF')));
                $of = array_values(array_filter($locs, fn ($c) => str_starts_with(strtoupper($c), 'OF')));
                $cd = array_values(array_filter($levels, fn ($c) => preg_match('/^(C[1-5]|D[1-4])$/i', $c)));
                $efghi = array_values(array_filter($levels, fn ($c) => preg_match('/^[EFGHI]\d*$/i', $c)));
                $plan = ['PINJAMAN PERUSAHAAN' => [[], []], 'PINJAMAN LAPTOP' => [[], []], 'PINJAMAN KOPERASI' => [[], []], 'PINJAMAN MOTOR' => [$notOf, $cd], 'PINJAMAN HT' => [$notOf, []],
                    'PINJAMAN FKO' => [$of, $efghi], 'PINJAMAN FKMK' => null, 'PINJAMAN GPS' => null, 'PINJAMAN COP' => null];
                $done = [];
                foreach ($plan as $name => $set) {
                    $t = $db->table('master_records')->where('collection', '/tipe_pinjaman')->whereRaw('UPPER(TRIM(name)) = ?', [$name])->lockForUpdate()->get();
                    if ($t->count() !== 1) {
                        $done[] = "$name: ".($t->count() ? 'found '.$t->count().' times, not changed' : 'not found');

                        continue;
                    }
                    $t = $t->first();
                    $data = json_decode((string) $t->data, true) ?: [];
                    $new = $data;
                    $status = $t->status;
                    if ($set === null) {
                        $status = 'Inactive';
                        if (array_key_exists('aktif', $data)) {
                            $new['aktif'] = 'Inactive';
                        }
                        $done[] = "{$t->record_key} $name: inactive";
                    } else {
                        $new['allowed_locations'] = implode(',', $set[0]);
                        $new['allowed_levels'] = implode(',', $set[1]);
                        $done[] = "{$t->record_key} $name: ".($set[0] ? count($set[0]).' location(s)' : 'any location').', '.($set[1] ? count($set[1]).' level(s)' : 'any level');
                    }
                    if ($new == $data && $status === $t->status) {
                        continue;
                    }
                    $backup[] = ['master_records', $t->id, '/tipe_pinjaman', $t->record_key, $t->version, $t->status.' '.(string) $t->data];
                    if (! $dry) {
                        $db->table('master_records')->where('id', $t->id)->update(['status' => $status, 'data' => json_encode((object) $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $t->version + 1, 'updated_at' => HrisTime::now()]);
                    }
                }
                $out[] = 'Loan types: '.implode('; ', $done);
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
        } catch (\App\Http\Controllers\Hris\HrisStop $x) {
            // nothing is written when a check refuses (the same checks as a save from the form)
            $this->error($x->getMessage());

            return self::FAILURE;
        }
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
        if (($sim = (string) $this->option('thr-simulate')) !== '') {
            $this->simulate($sim);
        }
        foreach ($out as $line) {
            $this->line(($dry ? '[dry] ' : '').$line);
        }

        return self::SUCCESS;
    }

    /** @return array<int, array{0:string,1:string}> the rows of a TSV option (none when not given or not readable) */
    /** the old HRIS Natal group (mst_grup_tunjangan 3 with mst_tunjangan, mst_kriteria_tunjangan, mst_komponen_tunjangan) */
    private const NATAL = ['kode' => 'NATAL', 'nama' => 'THR Natal', 'jenis' => 'THR', 'komponen' => "T01 = I01+I02+I16+I99\nT04 = I31", 'agama' => 'AG001,AG002,AG003,AG004,AG006',
        // trainees are not employees, so no THR (the user, 12-12-2026)
        'excl_type' => 'EXP,MGN,MHS,TRN', 'tka_rule' => 'Not paid', 'ref_date' => 'Join Date', 'term_days' => '30', 'min_days' => '30', 'prorata' => 'Days worked / 365'];

    /** THR NATAL for every employee, nothing saved: per religion and employee type the employees in scope, paid and with 0 */
    private function simulate(string $spec): void
    {
        if (! preg_match('/^(\d{4}-\d{2}):(\d{4}-\d{2}-\d{2})$/', $spec, $m)) {
            $this->error('Use --thr-simulate=2026-12:2026-12-25');

            return;
        }
        [, $period, $cut] = $m;
        $store = app(ModuleStore::class);
        $row = $store->query('/thr_setup')->where('record_key', 'NATAL')->first();
        $t = ($row ? $store->fields($row) : self::NATAL) + ['cutoff' => $cut, 'opt' => []];
        $t['cutoff'] = $cut;
        $ids = DB::connection('hris')->table('employees')->where('employee_no', 'not like', '~%')->orderBy('id')->pluck('id')->all();
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load($ids, substr($period, 0, 4));
        $thr = new \App\Services\Hris\Payroll\Thr($data, new \App\Services\Hris\Payroll\Engine($data));
        $rel = array_filter(explode(',', (string) $t['agama']));
        $ex = array_filter(explode(',', (string) $t['excl_type']));
        $tally = ['religion' => [], 'type' => []];
        $sum = ['in scope' => 0, 'paid' => 0, 'zero' => 0, 'errors' => 0];
        foreach ($ids as $id) {
            $e = $data->employee($id, $period);
            $working = $e['join'] && $e['join'] <= $cut && (! $e['resign'] || $e['resign'] >= substr($cut, 0, 8).'01');
            if (! $working || ! in_array($e['religion'], $rel, true) || in_array($e['type'], $ex, true)) {
                continue;
            }
            try {
                $r = $thr->calculate($id, $period, $t);
                $k = $r !== null && \App\Services\Hris\Payroll\Q::pos($r['total']) ? 'paid' : 'zero';
                if ($k === 'zero') {
                    $foreign = $e['foreign'] || ($e['nationality'] !== '' && ! in_array(strtoupper($e['nationality']), ['ID', 'IDN', 'WNI', 'INA'], true));
                    $why = $foreign ? 'foreign (TKA not paid)' : (\App\Services\Hris\Payroll\Rules::days($e['join'], $cut) < 30 ? 'under 30 days of service' : ($e['resign'] && $e['resign'] < $cut ? 'left before the cut-off' : 'formula items are 0'));
                    $sum['why'][$why] = ($sum['why'][$why] ?? 0) + 1;
                }
            } catch (\Throwable $x) {
                $k = 'errors';
            }
            $sum['in scope']++;
            $sum[$k]++;
            foreach (['religion' => $e['religion'], 'type' => $e['type']] as $by => $v) {
                $tally[$by][$v] ??= ['paid' => 0, 'zero' => 0, 'errors' => 0];
                $tally[$by][$v][$k]++;
            }
        }
        $this->line("THR NATAL $period cut-off $cut (nothing saved): ".json_encode($sum));
        foreach ($tally as $by => $rows) {
            ksort($rows);
            foreach ($rows as $v => $c) {
                $this->line("  $by $v: paid {$c['paid']}, zero {$c['zero']}, errors {$c['errors']}");
            }
        }
    }

    private function tsv(string $option): array
    {
        $file = (string) $this->option($option);
        $rows = [];
        foreach ($file !== '' && is_readable($file) ? preg_split('/\r?\n/', (string) file_get_contents($file)) : [] as $line) {
            $a = array_map('trim', explode("\t", $line));
            if (count($a) >= 2 && $a[0] !== '' && $a[1] !== '') {
                $rows[] = $a;
            }
        }

        return $rows;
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

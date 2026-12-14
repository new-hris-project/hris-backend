<?php

namespace App\Services\Hris;

use App\Services\Hris\Payroll\Q;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Port 3300 (the user, 06-12-2026): the full backup of the old HRIS (databases u7165805_*) into a copy of port 3200.
 * - Masters: those of port 3200 stay; every master of the old HRIS whose code is not there yet is added ("master all").
 * - Employees: everyone who worked on or after 1 January 2025, with the data of the backup ("backup menang"): the
 *   employees, transactions and payroll of port 3200 in this database are replaced.
 * - Transactions: 2025 and 2026 only; the salary decision in force on 1 January 2025 is the opening one.
 * - Payroll: the posted months that have amounts in the backup (January-October 2026; 2025 has no amounts in it).
 * Only works in the environment hrisfull on the database hris_full. The old databases are only read. Messages only have counts.
 */
class LegacyFullImport
{
    /** transactions of 2026 only (the user, 07-12-2026: "Untuk transaksi, bawa saja dl tahun 2026"); the salary in force on 1 January 2026 opens */
    public const FROM = '2026-01-01';

    /** payroll months with amounts start here; the full migration of 3388 (the user, 12-12-2026) takes every year of the rest */
    public const PAY_FROM = '2026-01-01';

    /** the database of the full migration of 3388: every employee and every year, read from the backup loaded on 3308 (never from port 3300) */
    public const FULL_DB = 'hris_full_api';

    private const SOURCES = ['hr_master_2026' => 'ref_hrm_api', 'hr_transaksi_2026' => 'ref_hr_api', 'payroll_2026' => 'ref_payroll_full_api'];

    private string $from = self::FROM;

    private const OLD = 'u7165805_';

    /** collection => old table, where the names differ */
    private const TABLES = ['/bpjs_kesehatan' => 'payroll_2026.mst_bpjs_kes', '/lokasi_group' => 'hr_master_2026.mst_lokasi_grup', '/group_bisnis' => 'hr_master_2026.mst_grup_bisnis',
        '/jl_group' => 'hr_master_2026.mst_grup_tingkat_jabatan', '/__terminasi' => 'hr_master_2026.mst_terminasi', '/group_komponen_gaji' => 'payroll_2026.mst_grup_komponen_gaji',
        '/pph_template' => 'payroll_2026.mst_template_pph', '/detail_perusahaan' => 'hr_transaksi_2026.trn_detail_perusahaan'];

    /** settings of payroll and tax: only those of port 3200 (the latest), the old rows have no dates and rates in the form of HRIS */
    private const SETTINGS = ['/ptkp', '/pph_pajak', '/pph_ter', '/biaya_jabatan', '/pph_pesangon', '/umr', '/kriteria_gaji', '/template_gaji', '/bpjs_kesehatan', '/npwp_perusahaan'];

    /** old column => field of the form (the reverse of the bridge to the old HRIS) */
    private const RENAME = ['kode_grup_tingkat_jabatan' => 'kode_jl_group', 'kode_tingkat_jabatan_awal' => 'level_start', 'kode_tingkat_jabatan_akhir' => 'level_end',
        'parent' => 'parent_code', 'kode_lokasi_grup' => 'kode_lokasi_group',
        // mst_pinjaman_komponen_gaji: the loan type (lost before, so only one row per item came over; found 08-12-2026)
        'kode_pinjaman' => 'kode_tipe_pinjaman'];

    /** payroll lines that are not salary items of the employee: employer BPJS (and their offsets), BPJS of the employee, PPh, loans */
    private const OWN = ['I01', 'I56', 'I59', 'I60', 'I62', 'D01', 'D02', 'D03', 'D04', 'D05', 'D06', 'D07', 'D08'];

    private array $count = [];

    public function __construct(private ImportService $import, private SchemaService $schema)
    {
    }

    public function run(callable $say, bool $dry = false): array
    {
        if ($this->full()) {
            // every employee and every year (the user, 12-12-2026: "seluruh data ... tanpa kecuali")
            $this->from = '1900-01-01';
        } elseif (config('app.env') !== 'hrisfull' || DB::connection('hris')->getDatabaseName() !== 'hris_full') {
            throw new RuntimeException('This only works for port 3300 (APP_ENV=hrisfull, database hris_full). Nothing was changed.');
        }
        ini_set('memory_limit', '3072M');
        if ($dry) {
            foreach ($this->masters() as $name => $rows) {
                $this->count['old masters '.$name] = count($rows);
            }
            foreach ($this->settings() as $name => $rows) {
                $this->count['old settings '.$name] = count($rows);
            }
            foreach ($this->people() as $list => $rows) {
                $this->count[$list] = in_array($list, ['payruns', 'thr'], true) ? array_sum(array_map(fn ($r) => count($r['rows']), $rows)).' rows in '.count($rows).' months' : count($rows);
            }

            return $this->count;
        }
        // the masters of 3388 stay as they are in the full migration; only the people of the backup come in
        if (! $this->full()) {
            $say('masters ...');
            foreach ($this->import->addMasters($this->masters()) as $what => $n) {
                $this->count[$what] = $n;
            }
            $say('settings of the backup (salary by criteria, minimum wage, company NPWP) ...');
            foreach ($this->replaceSettings() as $what => $n) {
                $this->count['settings '.$what] = $n;
            }
            $say('master values of the backup ...');
            foreach ($this->syncMasters() as $what => $n) {
                $this->count['master values '.$what] = $n;
            }
            $say('masters that the backup does not have ...');
            foreach ($this->dropExtras() as $what => $n) {
                $this->count['removed (not in the backup) '.$what] = $n;
            }
        }
        $say('employees, transactions and payroll of the backup ...');
        $in = $this->people();
        $this->wipe();
        foreach ($this->import->runPeople($in) as $what => $n) {
            $this->count[$what] = $n;
        }

        return $this->count;
    }

    // ---------------------------------------------------------------------------------------------------------------- masters

    private function masters(): array
    {
        $out = [];
        foreach ($this->schema->collections() as $name) {
            $table = in_array($name, self::SETTINGS, true) ? null : $this->table($name);
            if ($table === null) {
                continue;
            }
            $rows = [];
            // the rates of BPJS TK: the latest row of each code (mst_bpjs_tk_detail_date)
            $tk = $name === '/bpjs_tk' ? $this->old()->table($this->src('payroll_2026').'.mst_bpjs_tk_detail_date')->orderBy('tanggal_efektif')->orderBy('id')->get()->keyBy('kode_bpjs_tk') : [];
            // formula Job Level: the wage base per job level (mst_bpjs_tk_job_level), written as LEVEL=amount
            $lv = $name === '/bpjs_tk' ? $this->old()->table($this->src('payroll_2026').'.mst_bpjs_tk_job_level')->orderBy('id')->get()->groupBy('kode_bpjs_tk')
                ->map(fn ($g) => $g->map(fn ($l) => $l->kode_tingkat_jabatan.'='.$l->formula)->implode('; ')) : collect();
            $dept = $name === '/trn_posisi' ? $this->old()->table($this->src('hr_transaksi_2026').'.trn_department')->get()->keyBy('id') : null;
            foreach ($this->old()->table($table)->get() as $r) {
                $r = (array) $r;
                if ($dept !== null) {
                    $r['kode_department'] = $dept[$r['id_trn_department']]->kode_department ?? '';
                    $r['kode_lokasi'] = $dept[$r['id_trn_department']]->kode_lokasi ?? '';
                }
                foreach (self::RENAME as $a => $b) {
                    if (array_key_exists($a, $r) && ! array_key_exists($b, $r)) {
                        $r[$b] = $r[$a];
                    }
                }
                if ($name === '/bpjs_tk' && isset($tk[$r['kode']])) {
                    $x = $tk[$r['kode']];
                    $r += ['effective_date' => $x->tanggal_efektif, 'jkk' => $x->jkk, 'jk' => $x->jk, 'jpk' => $x->jpk, 'jht_p' => $x->jht_p, 'jht_tk' => $x->jht_tk,
                        'jp_p' => $x->jp_p, 'jp_tk' => $x->jp_tk, 'maks_gaji_jp' => $x->maks_gaji_jp, 'maks_umur_jp' => $x->maks_umur_jp, 'min_gaji' => $x->min_gaji];
                    $r['start_date'] = $r['tanggal_awal'] ?? $x->tanggal_efektif;
                    $r['level_base'] = (string) ($lv[$r['kode']] ?? '');
                }
                if ($name === '/komponen_gaji') {
                    [$method, $system] = self::ITEM_KIND[$r['type']] ?? [$r['type'], null];
                    $r['metode'] = $method;
                    $r['type'] = in_array($r['tipe_pembayaran'] ?? '', ['Upah', 'Non Upah'], true) ? $r['tipe_pembayaran'] : 'Non Upah';
                    if ($system !== null) {
                        $r['sistem'] = $system;
                    }
                }
                if ($name === '/pph_template' && ! isset($r['kode'])) {
                    $r['kode'] = $r['nama'];
                }
                // the taxable items of the template (mst_template_pph_detail_gaji); Gross Up items make the method Mix (or Gross Up when all are)
                if ($name === '/pph_template') {
                    $d = $this->old()->table($this->src('payroll_2026').'.mst_template_pph_detail_gaji')->where('id_pph_template', $r['id'])->where('aktif', 1)->orderBy('kode_komponen_gaji')->get();
                    $gu = $d->where('tipe', 'Gross Up')->pluck('kode_komponen_gaji')->all();
                    $r['pph_items'] = $d->isEmpty() ? 'NONE' : $d->map(fn ($x) => $x->kode_komponen_gaji.':'.$x->kode_komponen_pph)->implode(',');
                    // a single gross-up bonus item (UMUM: I73 Retainer Bonus) does not make the template a gross-up one; the basic salary does (EXPAT)
                    $r['metode'] = ! in_array('I01', $gu, true) ? 'PPh Gross' : (count($gu) === $d->count() ? 'PPh Gross Up' : 'PPh Mix');
                    $r['gu_comp'] = implode(',', array_map(fn ($c) => $c === 'I01' ? 'BASIC' : $c, $gu));
                    $r['start_date'] = $r['tanggal_awal'] ?? '';
                }
                if (array_key_exists('aktif', $r)) {
                    $r['aktif'] = (string) $r['aktif'] === '0' ? 'Inactive' : 'Active';
                }
                $rows[] = array_map(fn ($v) => $v === null ? '' : (is_scalar($v) ? (string) $v : $v), $r);
            }
            $out[$name] = $rows;
        }

        return $out;
    }

    /** fields that port 3200 keeps in its own form; the old HRIS has other values for them (the user set them in 3200) */
    private const KEEP = [];

    /** the old Type of a salary item => Method and System of HRIS (the old Method Monthly/Daily is the pay frequency) */
    private const ITEM_KIND = ['Individual' => ['Individual', null], 'Items by Criteria' => ['Items by Criteria', null], 'Items by Schedule' => ['Items by Schedule', null],
        'Editable' => ['Editable', null], 'Bonus & Allowance Item' => ['System', 'THR'], 'BPJS Kesehatan by Company' => ['System', 'BPJS Kesehatan'],
        'BPJS Kesehatan by Employee' => ['System', 'BPJS Kesehatan'], 'BPJS Ketenagakerjaan' => ['System', 'BPJS Ketenagakerjaan'], 'Loan Installment' => ['System', 'Loan'],
        'PPh-21' => ['System', 'PPh 21'], 'Tunjangan PPh-21' => ['System', 'PPh 21'], 'Formula' => ['System', null]];

    /**
     * The values of the backup win (the user, 07-12-2026: "data yg di 3300 hrs sama persis dengan database yg sy berikan"): a master
     * that port 3200 already had gets the fields, the name and the status of the old row, in the form of HRIS (1/0 become Yes/No).
     * Fields that only HRIS has stay. Salary masters are not touched here (their amounts are sealed).
     * @return array<string, int> the masters changed per collection
     */
    public function syncMasters(): array
    {
        $db = DB::connection('hris_owner');
        $out = [];
        foreach ($this->masters() as $name => $rows) {
            $c = $this->schema->collection($name);
            if ($c === null || isset(config('hris.salary_masters')[$name])) {
                continue;
            }
            $keep = array_flip([...($c['key'] ?? []), ...(self::KEEP[$name] ?? [])]);
            $have = $db->table('master_records')->where('collection', $name)->get()->keyBy(fn ($r) => mb_strtolower($r->record_key));
            foreach ($rows as $r) {
                $key = implode('|', array_map(fn ($k) => (string) ($r[$k] ?? ''), $c['key']));
                $m = $have[mb_strtolower($key)] ?? null;
                if ($m === null) {
                    continue;
                }
                $data = json_decode((string) $m->data, true) ?: [];
                $new = $data;
                foreach ($c['fields'] as $f => $def) {
                    if (isset($keep[$f]) || ! array_key_exists($f, $r)) {
                        continue;
                    }
                    $v = is_array($r[$f]) ? $r[$f] : trim((string) $r[$f]);
                    $v = match ($def['type'] ?? 'text') {
                        'bool' => $v === '' ? '' : (in_array(mb_strtolower((string) $v), ['1', 'yes', 'y', 'true'], true) ? 'Yes' : 'No'),
                        'date' => $v === '' ? '' : substr((string) $v, 0, 10),
                        'num', 'money', 'pct' => $v === '' ? '' : (is_numeric($v) ? $v + 0 : $v),
                        default => $v,
                    };
                    $old = $data[$f] ?? '';
                    $same = is_numeric($old) && is_numeric($v) ? (float) $old == (float) $v : (string) (is_array($old) ? json_encode($old) : $old) === (string) (is_array($v) ? json_encode($v) : $v);
                    if (! $same) {
                        $new[$f] = $v;
                    }
                }
                $label = $c['name'] !== null && ($r[$c['name']] ?? '') !== '' ? mb_substr((string) $r[$c['name']], 0, 255) : $m->name;
                $status = in_array('Inactive', [$r['aktif'] ?? '', $r['status'] ?? ''], true) ? 'Inactive' : (isset($r['aktif']) || isset($r['status']) ? 'Active' : $m->status);
                if ($new !== $data || $label !== $m->name || $status !== $m->status) {
                    $db->table('master_records')->where('id', $m->id)->update(['data' => json_encode((object) $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'name' => $label, 'status' => $status, 'version' => $m->version + 1, 'updated_at' => HrisTime::now()]);
                    $out[$name] = ($out[$name] ?? 0) + 1;
                }
            }
        }

        return $out;
    }

    /** criteria of the old HRIS (table;table) => the criteria of HRIS; a criterion HRIS does not know keeps its old name (it never matches) */
    private const CRITERIA = ['mst_tingkat_jabatan' => 'Job Level', 'mst_lokasi' => 'Location', 'mst_posisi' => 'Position', 'mst_tipe_karyawan' => 'Employee Type',
        'mst_tipe_karyawan_after' => 'Employee Type', 'mst_lokasi_grup' => 'Location Group', 'mst_department' => 'Department', 'mst_perusahaan' => 'Company',
        'mst_tipe_lokasi' => 'Location Type', 'mst_unit_bisnis' => 'Business Unit'];

    /**
     * Settings that the backup has and port 3200 keeps in its own form: Salary by Criteria (mst_kriteria_gaji + detail), Minimum Wage
     * (mst_umr) and Company NPWP (mst_npwp_perusahaan). The user, 07-12-2026: the masters and setup of 3300 are those of the backup.
     * @return array<string, list<array<string, mixed>>>
     */
    private function settings(): array
    {
        $P = $this->src('payroll_2026').'';
        $yes = fn ($v) => (string) $v === '1' ? 'Yes' : 'No';
        $item = $this->old()->table("$P.mst_komponen_gaji")->pluck('nama', 'kode');
        $sched = $this->old()->table("$P.trn_jadwal_gaji")->where('tanggal_akhir', '>=', $this->from)->groupBy('kode_komponen_gaji')->selectRaw('kode_komponen_gaji k, count(*) n')->pluck('n', 'k')->all();
        $detail = $this->old()->table("$P.mst_kriteria_gaji_detail")->where('aktif', 1)->orderBy('id')->get()->groupBy('id_kriteria_gaji');
        $out = ['/kriteria_gaji' => [], '/umr' => [], '/npwp_perusahaan' => [], '/template_gaji' => []];
        foreach ($this->old()->table("$P.mst_template_gaji")->orderBy('kode')->get() as $t) {
            $codes = $this->old()->table("$P.mst_template_gaji_detail")->where('kode_template_gaji', $t->kode)->orderBy('kode_komponen_gaji')->pluck('kode_komponen_gaji')->all();
            $out['/template_gaji'][] = ['kode' => $t->kode, 'nama' => (string) $t->nama, 'kode_perusahaan' => '', 'nama_perusahaan' => 'All companies', 'tpl_items' => implode(',', $codes),
                'tpl_items_txt' => implode(', ', array_map(fn ($c) => (string) ($item[$c] ?? $c), $codes)), 'aktif' => (string) $t->aktif === '0' ? 'Inactive' : 'Active'];
        }
        foreach ($this->old()->table("$P.mst_kriteria_gaji")->orderBy('id')->get() as $k) {
            // the point of hire condition (trn_poh!=mst_lokasi) has no value in the detail: it is not a criterion here
            $parts = array_values(array_filter(explode(';', $k->tabel_referensi), fn ($t) => ! str_contains($t, '!=')));
            $poh = str_contains($k->tabel_referensi, 'trn_poh!=');
            $amounts = [];
            foreach ($detail[$k->id] ?? [] as $d) {
                $v = explode(';', (string) $d->nilai);
                $amounts[] = ['v' => array_slice($v, count($v) - count($parts)), 'upah' => (int) $d->upah];
            }
            $out['/kriteria_gaji'][] = ['kode' => $k->kode_komponen_gaji, 'komponen_gaji' => (string) ($item[$k->kode_komponen_gaji] ?? ''),
                'kriteria' => ($poh ? 'POH ≠ Location + ' : '').implode(' + ', array_map(fn ($t) => self::CRITERIA[$t] ?? $t, $parts)), 'lokasi_dasar' => 'Work Location',
                // paid by schedule only when the old HRIS made schedules for it (I10, I17, I63); I13 has the flag but is paid by the criteria every month
                'start_date' => (string) $k->tanggal_awal, 'end_date' => (string) ($k->tanggal_akhir ?? ''), 'prorate' => $yes($k->prorate),
                // the old HRIS pays a criteria item only from the salary decision (SK): in the SK = paid at its amount, else not paid
                'dari_sk' => 'Yes',
                'jadwal' => $yes($k->is_schedule && ($sched[$k->kode_komponen_gaji] ?? 0) >= 10),
                // a PCN recalculates the item for the new job and place (old is_pcn), and a schedule item starts every N months (old
                // schedule_interval "first;every"; UAT 09-12-2026)
                'pcn' => $yes($k->is_pcn ?? 0), 'jadwal_interval' => (string) ($k->schedule_interval ?? ''),
                'amounts' => json_encode($amounts, JSON_UNESCAPED_UNICODE), 'amount_txt' => count($amounts).' amounts', 'aktif' => (string) $k->aktif === '0' ? 'Inactive' : 'Active'];
        }
        $city = $this->old()->table($this->src('hr_master_2026').'.mst_kota')->pluck('nama', 'kode');
        foreach ($this->old()->table("$P.mst_umr")->orderBy('id')->get() as $u) {
            $out['/umr'][] = ['kode_kota' => $u->kode_kota, 'nama_kota' => (string) ($city[$u->kode_kota] ?? ''), 'start_date' => (string) $u->tanggal_efektif,
                'upah' => (int) $u->upah, 'tahun' => (int) substr((string) $u->tanggal_efektif, 0, 4), 'aktif' => (string) $u->aktif === '0' ? 'Inactive' : 'Active'];
        }
        $kpp = $this->old()->table("$P.mst_kpp")->pluck('nama', 'kode');
        foreach ($this->old()->table("$P.mst_npwp_perusahaan")->orderBy('id')->get() as $n) {
            $out['/npwp_perusahaan'][] = ['kode_kpp' => $n->kode_kpp, 'nama_kpp' => (string) ($kpp[$n->kode_kpp] ?? ''), 'id_npwp' => str_pad((string) $n->id, 4, '0', STR_PAD_LEFT),
                'npwp' => (string) $n->npwp, 'npwp_coretax' => (string) $n->npwp_coretax, 'registration_date' => (string) ($n->tanggal_registrasi ?? ''),
                'nik_penganggung_jawab' => (string) $n->nik_penanggung_jawab, 'nama_penganggung_jawab' => (string) $n->nama_penanggung_jawab,
                'aktif' => (string) $n->aktif === '0' ? 'Inactive' : 'Active'];
        }

        return $out;
    }

    /** @return array<string, int> */
    public function replaceSettings(): array
    {
        $lists = $this->settings();
        DB::connection('hris_owner')->table('master_records')->whereIn('collection', array_keys($lists))->delete();

        return $this->import->addMasters($lists);
    }

    /** the national holidays of 2026 stay: the old HRIS has none in trn_hari_libur, the leave and attendance need them */
    private const KEEP_EXTRA = ['/trn_hari_libur'];

    /**
     * Masters that port 3200 had (tests and its own codes, e.g. cities CT0001-CT0197) and the backup does not: removed, so a
     * master list of 3300 is the one of the backup (the user, 07-12-2026). Only collections that have an old table.
     * @return array<string, int>
     */
    public function dropExtras(): array
    {
        $db = DB::connection('hris_owner');
        $out = [];
        foreach ($this->masters() as $name => $rows) {
            $c = $this->schema->collection($name);
            if ($c === null || in_array($name, self::KEEP_EXTRA, true)) {
                continue;
            }
            $old = [];
            foreach ($rows as $r) {
                $old[mb_strtolower(implode('|', array_map(fn ($k) => (string) ($r[$k] ?? ''), $c['key'])))] = 1;
            }
            $gone = $db->table('master_records')->where('collection', $name)->get(['id', 'record_key'])->filter(fn ($m) => ! isset($old[mb_strtolower($m->record_key)]))->pluck('id');
            foreach ($gone->chunk(500) as $ids) {
                $db->table('master_records')->whereIn('id', $ids->all())->delete();
            }
            if ($gone->isNotEmpty()) {
                $out[$name] = $gone->count();
            }
        }

        return $out;
    }

    private function table(string $name): ?string
    {
        $n = ltrim($name, '/');
        $try = isset(self::TABLES[$name]) ? [self::TABLES[$name]] : (str_starts_with($n, 'trn_') ? ["hr_transaksi_2026.$n", "payroll_2026.$n"] : ["hr_master_2026.mst_$n", "payroll_2026.mst_$n"]);
        foreach ($try as $t) {
            [$db, $tb] = explode('.', $t);
            if ($this->old()->selectOne('SELECT 1 AS x FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [$this->src($db), $tb])) {
                return $this->src($db).'.'.$tb;
            }
        }

        return null;
    }

    // -------------------------------------------------------------------------------------------------------------- employees

    private function people(): array
    {
        $H = $this->src('hr_master_2026').'';
        $T = $this->src('hr_transaksi_2026').'';
        $P = $this->src('payroll_2026').'';
        $o = $this->old();
        $today = substr(HrisTime::now(), 0, 10);
        $bio = $o->table("$H.mst_biodata")->where(fn ($q) => $q->whereNull('tanggal_resign')->orWhere('tanggal_resign', '>=', $this->from))->orderBy('nik')->get();
        $in = array_flip($bio->pluck('nik')->map(fn ($v) => (string) $v)->all());
        $mine = fn ($rows) => collect($rows)->filter(fn ($r) => isset($in[(string) $r->nik]))->groupBy(fn ($r) => (string) $r->nik);

        // places and jobs of the old ids
        $detail = $o->table("$T.trn_detail_perusahaan")->get()->keyBy('id');
        $dept = $o->table("$T.trn_department")->get()->keyBy('id');
        $pos = $o->table("$T.trn_posisi")->get()->keyBy('id');
        $job = fn ($id) => ($p = $pos[$id] ?? null) ? ['kode_posisi' => (string) $p->kode_posisi, 'kode_department' => (string) ($dept[$p->id_trn_department]->kode_department ?? '')] : ['kode_posisi' => '', 'kode_department' => ''];
        $place = fn ($id) => ($d = $detail[$id] ?? null) ? ['kode_perusahaan' => (string) $d->kode_perusahaan, 'kode_lokasi' => (string) $d->kode_lokasi] : ['kode_perusahaan' => '', 'kode_lokasi' => ''];
        $latest = fn ($rows) => collect($rows)->sortBy(fn ($r) => [$r->tanggal_awal ?? $r->tanggal_efektif ?? "", $r->id])->last();
        $hist = [];
        foreach (['dp' => 'trn_riwayat_detail_perusahaan', 'pos' => 'trn_riwayat_posisi', 'lvl' => 'trn_riwayat_tingkat_jabatan', 'type' => 'trn_riwayat_tipe_karyawan'] as $k => $t) {
            $hist[$k] = $mine($o->table("$T.$t")->get());
        }
        $term = $mine($o->table("$T.trn_terminasi")->whereNotNull('approved_at')->whereNull('canceled_at')->whereNull('rejected_at')->get());
        $poh = $mine($o->table("$T.trn_poh")->get());
        $nation = $o->table("$H.mst_negara")->pluck('nama', 'kode')->all();
        $sk = $this->decisions($mine);

        $b = ['/personal_data_center' => [], '__x' => []];
        foreach ($bio as $e) {
            $n = (string) $e->nik;
            $dp = $latest($hist['dp'][$n] ?? []);
            $ps = $latest($hist['pos'][$n] ?? []);
            $lv = $latest($hist['lvl'][$n] ?? []);
            $tp = $latest($hist['type'][$n] ?? []);
            $at = $dp ? $place($dp->id_detail_perusahaan) : ['kode_perusahaan' => '', 'kode_lokasi' => ''];
            $jb = $ps ? $job($ps->id_posisi) : ['kode_posisi' => '', 'kode_department' => ''];
            $t = collect($term[$n] ?? [])->sortBy('tanggal_efektif')->last();
            $resign = $this->d($e->tanggal_resign);
            $b['/personal_data_center'][] = ['id' => $n, 'nik' => $n, 'nama' => (string) $e->nama, 'status' => ($resign === null || $resign >= $today) ? 'Active' : 'Inactive',
                'kode_perusahaan' => $at['kode_perusahaan'], 'kode_lokasi_fisik' => $at['kode_lokasi'], 'kode_lokasi_payroll' => $at['kode_lokasi'],
                'kode_department' => $jb['kode_department'], 'kode_posisi' => $jb['kode_posisi'], 'kode_tingkat_jabatan' => (string) ($lv->kode_tingkat_jabatan ?? ''),
                'kode_tipe_karyawan' => (string) ($tp->kode_tipe_karyawan ?? ''), 'tanggal_bergabung' => $this->d($e->tanggal_bergabung), 'tanggal_awal' => $this->d($tp->tanggal_awal ?? null) ?? '',
                'kontrak_awal' => ($tp->tanggal_akhir_kontrak ?? null) ? $this->d($tp->tanggal_awal) : '', 'kontrak_akhir' => $this->d($tp->tanggal_akhir_kontrak ?? null) ?? '',
                'tanggal_resign' => $resign ?? '', 'kode_terminasi' => (string) ($t->kode_terminasi ?? ''), 'poh' => (string) ($latest($poh[$n] ?? [])->kode_provinsi ?? ''),
                'jenis_kelamin' => match ((string) $e->jenis_kelamin) { 'L' => 'Male', 'P' => 'Female', default => '' }, 'tanggal_lahir' => $this->d($e->tanggal_lahir) ?? '',
                'tempat_lahir' => (string) $e->tempat_lahir, 'kode_status_pernikahan' => (string) $e->kode_status_pernikahan, 'kode_agama' => (string) $e->kode_agama,
                'kode_etnis' => (string) $e->kode_etnis, 'kewarganegaraan' => (string) ($nation[$e->kewarganegaraan] ?? ''), 'tenaga_asing' => ($e->kewarganegaraan && $e->kewarganegaraan !== 'INA') ? 'Yes' : 'No',
                'email_kantor' => (string) $e->email_kantor, 'email_pribadi' => (string) $e->email_pribadi, 'no_telp_1' => (string) $e->no_telp_01, 'no_telp_2' => (string) $e->no_telp_02,
                'alamat_ktp' => (string) $e->alamat_ktp, 'alamat_domisili' => (string) $e->alamat_domisili, 'npwp' => (string) $e->nomor_npwp, 'upah' => $sk['opening'][$n] ?? '',
                'created_at' => $this->d($e->created_at) ?? '', 'created_by' => 'Migration'];
        }
        $this->profiles($b, $mine);
        $b['/trn_personal_salary'] = $sk['rows'];
        $this->movements($b, $mine, $place, $job);
        if ($this->full()) {
            $this->jobHistory($b, $mine, $place, $job);
        }
        foreach ($term as $n => $rows) {
            foreach ($rows as $r) {
                if ($this->d($r->tanggal_efektif) >= $this->from) {
                    $b['/employee_termination'][] = ['id' => 'trm'.$r->id, 'nik' => $n, 'no_trm' => (string) $r->no_terminasi, 'kode_terminasi' => (string) $r->kode_terminasi,
                        'tanggal_efektif' => $this->d($r->tanggal_efektif), 'tanggal_pengajuan' => $this->d($r->created_at) ?? '', 'proporsional_payroll' => $r->proporsional_payroll ? 'Yes' : 'No',
                        'deskripsi' => (string) $r->deskripsi, 'status' => 'Posted', 'approved_at' => (string) $r->approved_at, 'posted_at' => (string) $r->approved_at, 'created_by' => 'Migration'];
                }
            }
        }
        foreach ($mine($o->table("$P.trn_penyesuaian_gaji")->where('tanggal_periode', '>=', $this->from)->get()) as $n => $rows) {
            foreach ($rows as $r) {
                // an upload of 0 counts: it stops the amount of the salary decision for that month (e.g. Premi Muatan 0)
                $b['/ScreenSalaryAdjustment'][] = ['id' => 'adj'.$r->id, 'nik' => $n, 'periode' => substr((string) $r->tanggal_periode, 0, 7), 'kode_komponen_gaji' => (string) $r->kode_komponen_gaji,
                    'upah' => Q::text((string) $r->upah), 'deskripsi' => (string) $r->deskripsi, 'status' => 'Posted', 'posted_at' => (string) $r->created_at, 'created_by' => 'Migration'];
            }
        }
        $this->loans($b, $mine);
        $this->schedules($b, $mine);
        $this->violations($b, $mine);
        $this->assignments($b, $mine, $place);
        $b['payruns'] = $this->payroll($in, $place, $job);
        if ($this->full()) {
            // not the THR/bonus of trn_tunjangan: the same THR/bonus is already in the salary slips (trn_gaji_final); taken twice it doubled
            // item 07 of the final PPh 21 (the user, 12-12-2026)
            $b['thr'] = [];
            // PTKP Changes of the old HRIS (PTKP diary): every request with its status (the user, 12-12-2026: 100% of the backup)
            foreach ($this->old()->table($this->src('payroll_2026').'.trn_ptkp_diary')->orderBy('id')->get() as $r) {
                $was = json_decode((string) $r->before, true) ?: [];
                $to = json_decode((string) $r->after, true) ?: [];
                $start = $this->d($to['tanggal_awal'] ?? null) ?? '';
                $b['/ptkp_change'][] = ['id' => $r->id, 'nik' => (string) $r->target_nik, 'tahun' => substr($start, 0, 4), 'tanggal' => $start,
                    'ptkp_lama' => (string) ($was['kode_tipe_ptkp'] ?? ''), 'kode_ptkp' => (string) ($to['kode_tipe_ptkp'] ?? ''), 'alasan' => (string) $r->deskripsi,
                    'status' => match (true) { $r->canceled_at !== null || $r->rejected_at !== null => 'Canceled', $r->unposted_at === null && $r->approved_at !== null => 'Posted', default => 'Open' },
                    'approved_at' => $r->approved_at, 'created_at' => $r->created_at, 'created_by' => 'Migration'];
            }
        }
        // HRIS keeps one number per transaction; the old HRIS gave one number to a mass decision of many employees: the
        // second and later get the employee ID after the number
        foreach (['/trn_personal_salary' => 'no_surat', '/employee_movement' => 'no_pcn', '/employee_termination' => 'no_trm', '/employee_loan' => 'no_loan', '/salary_by_schedule' => 'nomor', '/trn_pelanggaran' => 'nomor_pelanggaran'] as $list => $k) {
            $seen = [];
            foreach ($b[$list] ?? [] as $i => $r) {
                $no = mb_strtolower(trim((string) ($r[$k] ?? '')));
                if ($no === '') {
                    continue;
                }
                $new = trim((string) $r[$k]);
                for ($x = 1; isset($seen[$no]); $x++) {
                    $new = mb_substr(trim((string) $r[$k]), 0, 80).'/'.$r['nik'].($x > 1 ? '-'.$x : '');
                    $no = mb_strtolower($new);
                }
                $b[$list][$i][$k] = $new;
                $seen[$no] = 1;
            }
        }

        return $b;
    }

    /**
     * Salary decisions. The old HRIS lists per decision only the items that change; an item keeps its amount until a later
     * decision changes it. Each decision here has every item in force (as HRIS keeps them). The decisions before 2025 are
     * joined into one: the salary in force on 1 January 2025.
     */
    private function decisions(callable $mine): array
    {
        $P = $this->src('payroll_2026').'';
        $tpl = $this->old()->table("$P.trn_template_gaji")->get()->keyBy('id');
        $lines = $this->old()->table("$P.trn_komponen_gaji")->orderBy('tanggal_efektif')->orderBy('id')->get()
            ->map(fn ($l) => (object) (['nik' => (string) ($tpl[$l->id_trn_template_gaji]->nik ?? ''), 'tpl' => (string) ($tpl[$l->id_trn_template_gaji]->kode_template_gaji ?? '')] + (array) $l));
        $rows = [];
        $opening = [];
        foreach ($mine($lines) as $n => $list) {
            $now = [];
            $by = collect($list)->groupBy(fn ($l) => $this->d($l->tanggal_efektif));
            $before = null;
            foreach ($by as $date => $ls) {
                $old = $now;
                // a salary decision of the old HRIS is the whole package: an item that the newest decision does not list has stopped
                // (e.g. a special allowance of 2011, the basic salary of a commissioner who now has an honorarium) - the payroll of 2026 shows it
                $now = [];
                foreach ($ls as $l) {
                    $now[(string) $l->kode_komponen_gaji] = Q::text((string) $l->upah);
                }
                $now = array_filter($now, fn ($v) => ! Q::zero($v));
                $row = fn (string $at, array $was) => ['id' => 'sk'.$ls[0]->id, 'nik' => $n, 'no_surat' => (string) $ls[0]->nomor_surat, 'tanggal_efektif' => $at,
                    'deskripsi' => (string) ($ls[0]->deskripsi ?? ''), 'salary_tpl' => $ls[0]->tpl, 'upah_lama' => $was['I01'] ?? '',
                    // a decision without the basic salary after one with it stopped the basic (a commissioner paid an honorarium; 12-12-2026)
                    'upah_baru' => $now['I01'] ?? (isset($was['I01']) ? '0' : ''),
                    'sk_items' => array_diff_key($now, ['I01' => 1]) + array_map(fn () => '0', array_diff_key($was, $now, ['I01' => 1])), 'status' => 'Posted', 'posted_at' => (string) ($ls[0]->created_at ?? '') ?: $at.' 00:00',
                    // the decision date is the day the old HRIS made it, not the day of the import
                    'created_at' => (string) ($ls[0]->created_at ?? ''), 'created_by' => 'Migration'];
                if ($date < $this->from) {
                    $before = $row($date, $old);
                } else {
                    if ($before !== null) {
                        $rows[] = $before;
                        $before = null;
                    }
                    $rows[] = $row($date, $old);
                }
            }
            if ($before !== null) {
                $rows[] = $before;
            }
            $opening[$n] = $now['I01'] ?? '';
        }

        return ['rows' => $rows, 'opening' => $opening];
    }

    private function profiles(array &$b, callable $mine): void
    {
        $H = $this->src('hr_master_2026').'';
        $T = $this->src('hr_transaksi_2026').'';
        $inst = $this->old()->table("$H.mst_institusi_pendidikan")->pluck('nama', 'kode')->all();
        $major = $this->old()->table("$H.mst_jurusan_pendidikan")->pluck('nama', 'kode')->all();
        $yn = fn ($v) => $v ? 'Yes' : 'No';
        $sex = fn ($v) => match ((string) $v) { 'L' => 'Male', 'P' => 'Female', default => '' };
        foreach ($mine($this->old()->table("$T.trn_keluarga")->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $b['__x'][$n]['family'][] = ['rel' => (string) $r->relasi, 'nama' => (string) $r->nama_keluarga, 'jk' => $sex($r->jenis_kelamin), 'tgl' => $this->d($r->tanggal_lahir) ?? '',
                    'hidup' => $yn($r->hidup), 'kerja' => $r->is_working ? 'Yes' : '', 'siswa' => $yn($r->is_student)];
            }
        }
        foreach ($mine($this->old()->table("$T.trn_pendidikan")->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $b['__x'][$n]['education'][] = ['tipe' => 'Formal', 'jenjang' => (string) $r->tingkat_pendidikan, 'jurusan' => (string) ($major[$r->kode_jurusan_pendidikan] ?? ''),
                    'inst' => (string) ($inst[$r->kode_institusi] ?? $r->kode_institusi ?? ''), 'mulai_th' => (string) ($r->tahun_mulai ?? ''), 'lulus' => (string) ($r->tahun_akhir ?? ''),
                    'ipk' => (string) ($r->gpa_score ?? $r->nilai ?? ''), 'terakhir' => $yn($r->is_last_education)];
            }
        }
        foreach ($mine($this->old()->table("$T.trn_kartu_tanda_pengenal")->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                if ((string) $r->nomor_kartu !== '') {
                    $b['__x'][$n]['idcard'][] = ['tipe' => (string) $r->tipe_kartu, 'no' => (string) $r->nomor_kartu, 'exp' => $this->d($r->tanggal_kadaluarsa) ?? '', 'seumur' => $r->tanggal_kadaluarsa ? 'No' : 'Yes'];
                }
            }
        }
        foreach ($mine($this->old()->table("$T.trn_pengalaman_kerja")->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $b['__x'][$n]['jobexp'][] = ['pers' => (string) $r->nama_perusahaan, 'jab' => (string) $r->nama_jabatan, 'mulai' => $this->d($r->tanggal_awal) ?? '', 'akhir' => $this->d($r->tanggal_akhir) ?? ''];
            }
        }
    }

    /**
     * The job history of the old HRIS (the user, 12-12-2026: "job history 100% dan akurat, hati-hati tanggal efektif"): one row for each
     * date on which the level, the position, the company/location or the employee type of trn_riwayat_* starts, with the values in force
     * on that date. The PCN of that date gives the number and the type; the first row is the hire. Names as the screen shows them,
     * codes beside them for the API.
     */
    private function jobHistory(array &$b, callable $mine, callable $place, callable $job): void
    {
        $T = $this->src('hr_transaksi_2026');
        $name = fn (string $c, string $k) => $k === '' ? '' : (string) (DB::connection('hris')->table('master_records')->where('collection', $c)->where('record_key', $k)->value('name') ?? $k);
        $names = [];
        $nm = function (string $c, string $k) use (&$names, $name) {
            return $names[$c][$k] ??= $name($c, $k);
        };
        $hist = [];
        foreach (['lvl' => 'trn_riwayat_tingkat_jabatan', 'pos' => 'trn_riwayat_posisi', 'at' => 'trn_riwayat_detail_perusahaan', 'type' => 'trn_riwayat_tipe_karyawan'] as $k => $t) {
            foreach ($mine($this->old()->table("$T.$t")->orderBy('tanggal_awal')->orderBy('id')->get()) as $n => $rows) {
                $hist[$n][$k] = $rows->all();
            }
        }
        $pcns = [];
        foreach ($mine($this->old()->table("$T.trn_pcn")->whereNotNull('approved_at')->whereNull('canceled_at')->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $pcns[$n][$this->d($r->tanggal_efektif)] = $r;
            }
        }
        $at = fn (array $rows, string $date) => collect($rows)->filter(fn ($r) => ($this->d($r->tanggal_awal) ?? '') <= $date)->last();
        foreach ($hist as $n => $h) {
            $dates = [];
            foreach ($h as $rows) {
                foreach ($rows as $r) {
                    if ($d = $this->d($r->tanggal_awal)) {
                        $dates[$d] = true;
                    }
                }
            }
            ksort($dates);
            $first = true;
            foreach (array_keys($dates) as $d) {
                $lv = $at($h['lvl'] ?? [], $d);
                $ps = $at($h['pos'] ?? [], $d);
                $pl = $at($h['at'] ?? [], $d);
                $ty = $at($h['type'] ?? [], $d);
                $jb = $ps ? $job($ps->id_posisi) : ['kode_posisi' => '', 'kode_department' => ''];
                $where = $pl ? $place($pl->id_detail_perusahaan) : ['kode_perusahaan' => '', 'kode_lokasi' => ''];
                $p = $pcns[$n][$d] ?? null;
                $level = $lv ? (string) $lv->kode_tingkat_jabatan : '';
                $type = $ty ? (string) $ty->kode_tipe_karyawan : '';
                $b['__x'][$n]['jobh'][] = ['pcn' => $p ? (string) $p->no_pcn : '', 'tgl' => $p ? ($this->d($p->approved_at) ?? $d) : $d, 'efektif' => $d,
                    'tipe' => $p ? (string) $p->tipe_pcn : ($first ? 'New Hire' : ''),
                    'jab' => $nm('/posisi', $jb['kode_posisi']), 'lvl' => $nm('/tingkat_jabatan', $level), 'org' => $nm('/department', $jb['kode_department']),
                    'lok' => $nm('/lokasi', $where['kode_lokasi']), 'etype' => $nm('/tipe_karyawan', $type), 'pt' => $nm('/perusahaan', $where['kode_perusahaan']),
                    'jab_code' => $jb['kode_posisi'], 'lvl_code' => $level, 'org_code' => $jb['kode_department'], 'lok_code' => $where['kode_lokasi'], 'etype_code' => $type,
                    'pt_code' => $where['kode_perusahaan'], // the end of the employment type period is of the employment-type history (UAT 14-12-2026); the job rows only if it has none
                    // never an end before the row itself (the old type history was not updated then)
                    'akhir_kontrak' => (fn ($e) => $e !== '' && $e < $d ? '' : $e)($this->d($ty?->tanggal_akhir_kontrak ?? null) ?? $this->d(($ps ?? $lv)?->tanggal_akhir_kontrak ?? null) ?? '')];
                $first = false;
            }
        }
    }

    /**
     * THR and bonus of the old HRIS (trn_tunjangan, its own runs with its own PPh): every posted one, so the tax of December counts the
     * THR and bonus of the year as HRIS does with its own THR runs (the user, 12-12-2026). One run per group and month.
     */
    private function allowances(callable $mine, callable $place, callable $job): array
    {
        $P = $this->src('payroll_2026');
        $group = $this->old()->table("$P.mst_grup_tunjangan")->pluck('nama', 'id')->all();
        $lines = $this->old()->table("$P.trn_tunjangan_detail")->orderBy('id')->get()->groupBy('id_trn_tunjangan');
        $runs = [];
        $seen = [];
        foreach ($mine($this->old()->table("$P.trn_tunjangan")->whereNotNull('tanggal_posting')->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                // 2018-2025 of the old HRIS are headers without amounts (total 0, no lines): nothing to keep
                if (empty($lines[$r->id])) {
                    continue;
                }
                $parts = [];
                $pph = '0';
                foreach ($lines[$r->id] ?? [] as $d) {
                    if ((string) $d->kode_komponen_gaji === 'D04') {
                        $pph = self::add($pph, $d->upah);

                        continue;
                    }
                    $parts[] = [(string) $d->kode_komponen_gaji, (string) $d->upah];
                }
                // the old HRIS keeps no totals on these rows (all NULL): the total is the sum of the items, the PPh line apart
                $income = self::add('0', ...array_column($parts, 1));
                $at = $place($r->id_detail_perusahaan);
                $jb = $job($r->id_trn_posisi);
                $period = substr((string) $this->d($r->tanggal_periode), 0, 7);
                $code = (string) ($group[$r->id_grup_tunjangan] ?? $r->id_grup_tunjangan);
                // the old HRIS paid some employees twice in one group and month (two postings, both paid; the user, 12-12-2026): revision 2 of the same run
                $nth = $seen[$n.'|'.$period.'|'.$code] = ($seen[$n.'|'.$period.'|'.$code] ?? 0) + 1;
                $runs[$period.'|'.$code]['period'] = $period;
                $runs[$period.'|'.$code]['rows'][] = ['nik' => $n, 'revision' => $nth, 'thr_kode' => $code, 'upah' => $income, 'pph' => $pph, 'parts' => $parts,
                    'thp' => Q::text(Q::sub($income, $pph)), 'potongan' => $pph, 'is_posted' => 'Yes', 'tanggal_posting' => $this->d($r->tanggal_posting) ?? '',
                    'tanggal_bergabung' => $this->d($r->tanggal_bergabung) ?? '', 'tanggal_resign' => $this->d($r->tanggal_resign) ?? '', 'kode_perusahaan' => $at['kode_perusahaan'],
                    'kode_lokasi_payroll' => $at['kode_lokasi'], 'kode_lokasi_fisik' => $at['kode_lokasi'], 'kode_department' => $jb['kode_department'], 'kode_posisi' => $jb['kode_posisi'],
                    'kode_tingkat_jabatan' => (string) $r->kode_tingkat_jabatan, 'kode_tipe_karyawan' => (string) $r->kode_tipe_karyawan];
            }
        }
        ksort($runs);

        return array_values($runs);
    }

    private function movements(array &$b, callable $mine, callable $place, callable $job): void
    {
        $T = $this->src('hr_transaksi_2026').'';
        foreach ($mine($this->old()->table("$T.trn_pcn")->whereNotNull('approved_at')->whereNull('canceled_at')->where('tanggal_efektif', '>=', $this->from)->orderBy('id')->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $at = $place($r->id_detail_perusahaan);
                $jb = $job($r->id_posisi);
                $b['/employee_movement'][] = ['id' => 'pcn'.$r->id, 'nik' => $n, 'no_pcn' => (string) $r->no_pcn, 'tipe_pcn' => (string) $r->tipe_pcn, 'tanggal_efektif' => $this->d($r->tanggal_efektif),
                    'tanggal_awal_lokasi_fisik' => $this->d($r->tanggal_lokasi_fisik) ?? '', 'after_company' => $at['kode_perusahaan'], 'after_location' => $at['kode_lokasi'],
                    'after_payroll_location' => $at['kode_lokasi'], 'after_department' => $jb['kode_department'], 'after' => $jb['kode_posisi'], 'after_level' => (string) $r->kode_tingkat_jabatan,
                    'after_type' => (string) $r->kode_tipe_karyawan, 'kontrak_mulai' => $this->d($r->kontrak_awal) ?? '', 'kontrak_selesai' => $this->d($r->kontrak_akhir) ?? '',
                    'acting_selesai' => $this->d($r->acting_sampai) ?? '', 'deskripsi' => (string) $r->deskripsi, 'status' => 'Posted', 'approved_at' => (string) $r->approved_at,
                    'posted_at' => (string) $r->approved_at, 'created_by' => 'Migration'];
            }
        }
    }

    /** loans that still had installments in 2025 or later */
    private function loans(array &$b, callable $mine): void
    {
        $P = $this->src('payroll_2026').'';
        // a loan without an approval was still paid by the old payroll: it comes over approved on its loan date (the user, 12-12-2026)
        $rows = $this->old()->table("$P.trn_pinjaman")->whereNull('rejected_at')->whereNull('canceled_at')->get()
            ->filter(fn ($r) => (int) $r->tenor > 0 && date('Y-m-d', strtotime($this->d($r->tanggal_efektif).' +'.((int) $r->tenor - 1).' months')) >= $this->from);
        // the installment of the old schedule (trn_pinjaman_detail, first period): the old HRIS rounds it up and the last one is the rest,
        // so total / tenor rounded is 1 rupiah off (the user, 09-12-2026)
        $first = [];
        foreach ($rows->pluck('id')->chunk(2000) as $ids) {
            $this->old()->table("$P.trn_pinjaman_detail")->whereIn('id_trn_pinjaman', $ids->all())->orderBy('periode_pembayaran')->orderBy('id')
                ->get(['id_trn_pinjaman', 'harga'])->each(function ($d) use (&$first) { $first[$d->id_trn_pinjaman] ??= (string) $d->harga; });
        }
        foreach ($mine($rows) as $n => $list) {
            foreach ($list as $r) {
                $b['/employee_loan'][] = ['id' => 'loan'.$r->id, 'nik' => $n, 'no_loan' => (string) $r->nomor_pinjaman, 'loan_type' => (string) $r->kode_tipe_pinjaman,
                    'handover_date' => $this->d($r->tanggal_diserahkan) ?? '', 'effective_date' => $this->d($r->tanggal_efektif), 'total' => Q::text((string) $r->harga), 'tenor' => (string) (int) $r->tenor,
                    'amount_per_month' => Q::text($first[$r->id] ?? Q::round(Q::div((string) $r->harga, (int) $r->tenor))), 'eliminated' => $this->d($r->tanggal_eliminasi) ?? '',
                    'elim_reason' => (string) ($r->eliminated_reason ?? ''), 'status' => 'Posted', 'approved_at' => self::loanApproved($r), 'posted_at' => self::loanApproved($r), 'created_by' => 'Migration'];
            }
        }
    }

    /** the approval of an old loan; none, or the approval stamp of the move of the old HRIS on 27-11-2026, gives the loan date (the user, 12-12-2026) */
    public static function loanApproved(object $r): string
    {
        $at = (string) ($r->approved_at ?? '');

        return $at === '' || substr($at, 0, 10) === '2026-11-27' ? substr((string) $r->tanggal_diserahkan, 0, 10).' 00:00:00' : $at;
    }

    /** Salary by Schedule (trn_jadwal_gaji) still running in 2026: approved, not rejected; an eliminated one ends the day before */
    private function schedules(array &$b, callable $mine): void
    {
        $P = $this->src('payroll_2026').'';
        $rows = $this->old()->table("$P.trn_jadwal_gaji")->whereNotNull('approved_at')->whereNull('rejected_at')->where('tanggal_akhir', '>=', $this->from)
            ->where(fn ($q) => $q->whereNull('tanggal_eliminasi')->orWhere('tanggal_eliminasi', '>', $this->from))->orderBy('id')->get();
        foreach ($mine($rows) as $n => $list) {
            foreach ($list as $r) {
                $end = $this->d($r->tanggal_akhir);
                if (($e = $this->d($r->tanggal_eliminasi)) !== null) {
                    $end = min($end, date('Y-m-d', strtotime($e.' -1 day')));
                }
                $b['/salary_by_schedule'][] = ['id' => 'sch'.$r->id, 'nik' => $n, 'nomor' => (string) $r->nomor, 'kode_komponen_gaji' => (string) $r->kode_komponen_gaji,
                    'tanggal_awal' => $this->d($r->tanggal_awal), 'tanggal_akhir' => $end, 'interval_per_periode' => (string) (int) $r->interval_per_periode,
                    'upah_per_periode' => Q::text((string) $r->upah_per_periode), 'deskripsi' => (string) ($r->deskripsi ?? ''), 'status' => 'Posted',
                    'approved_at' => (string) $r->approved_at, 'posted_at' => (string) $r->approved_at, 'created_at' => (string) ($r->created_at ?? ''), 'created_by' => 'Migration'];
            }
        }
    }

    /** warnings (trn_pelanggaran) of 2026: approved, not rejected or canceled */
    private function violations(array &$b, callable $mine): void
    {
        $H = $this->src('hr_master_2026').'';
        $T = $this->src('hr_transaksi_2026').'';
        $det = $this->old()->table("$H.mst_tingkat_peringatan_detail")->get()->keyBy('id');
        $months = $this->old()->table("$H.mst_tingkat_peringatan")->get()->keyBy('kode');
        $rows = $this->old()->table("$T.trn_pelanggaran")->whereNotNull('approved_at')->whereNull('rejected_at')->whereNull('canceled_at')->where('tanggal_mulai', '>=', $this->from)->orderBy('id')->get();
        foreach ($mine($rows) as $n => $list) {
            foreach ($list as $r) {
                $d = $det[$r->id_tingkat_peringatan_detail] ?? null;
                $lvl = (string) ($d->kode_tingkat_peringatan ?? '');
                $m = (int) ($months[$lvl]->period_month ?? $months[$lvl]->periode_bulan ?? 0);
                $b['/trn_pelanggaran'][] = ['id' => 'vio'.$r->id, 'nik' => $n, 'nomor_pelanggaran' => (string) $r->nomor_pelanggaran, 'kode_peringatan' => $lvl,
                    'kode_pelanggaran' => (string) ($d->kode_pelanggaran ?? ''), 'tanggal_peringatan' => $this->d($r->tanggal_peringatan) ?? $this->d($r->tanggal_mulai),
                    'tanggal_mulai' => $this->d($r->tanggal_mulai), 'tanggal_akhir' => $m > 0 ? date('Y-m-d', strtotime($this->d($r->tanggal_mulai)." +$m months -1 day")) : '',
                    'catatan' => (string) ($r->catatan ?? ''), 'status' => 'Posted', 'approved_at' => (string) $r->approved_at, 'posted_at' => (string) $r->approved_at,
                    'created_at' => (string) ($r->created_at ?? ''), 'created_by' => 'Migration'];
            }
        }
    }

    private function assignments(array &$b, callable $mine, callable $place): void
    {
        $T = $this->src('hr_transaksi_2026').'';
        $P = $this->src('payroll_2026').'';
        $o = $this->old();
        $live = fn ($q, string $to = 'tanggal_akhir') => $q->where(fn ($w) => $w->whereNull($to)->orWhere($to, '>=', $this->from));
        foreach ($mine($live($o->table("$P.trn_ptkp"))->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $b['/employee_ptkp'][] = ['id' => $r->id, 'nik' => $n, 'mapped_ptkp_type' => (string) $r->kode_tipe_ptkp, 'start_date' => $this->d($r->tanggal_awal) ?? ''];
            }
        }
        foreach ($mine($live($o->table("$P.trn_kpp"))->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $b['/employee_kpp'][] = ['id' => $r->id, 'nik' => $n, 'mapped_kpp' => (string) $r->kode_kpp, 'start_date' => $this->d($r->tanggal_awal) ?? ''];
            }
        }
        $pph = $o->table("$P.mst_template_pph")->pluck('nama', 'id')->all();
        foreach ($mine($o->table("$P.trn_template_pph")->get()) as $n => $rows) {
            foreach ($this->inForce($rows, 'tanggal_efektif') as $r) {
                $b['/employee_template_pph'][] = ['id' => $r->id, 'nik' => $n, 'mapped_pph_template' => (string) ($pph[$r->id_template_pph] ?? ''), 'effective_date' => $this->d($r->tanggal_efektif) ?? ''];
            }
        }
        foreach ($mine($o->table("$P.trn_template_gaji")->get()) as $n => $rows) {
            foreach ($this->inForce($rows, 'tanggal_efektif') as $r) {
                $b['/employee_template_gaji'][] = ['id' => $r->id, 'nik' => $n, 'template_code' => (string) $r->kode_template_gaji, 'effective_date' => $this->d($r->tanggal_efektif) ?? ''];
            }
        }
        foreach ($mine($live($o->table("$T.trn_riwayat_detail_perusahaan"))->get()) as $n => $rows) {
            foreach (collect($rows)->sortBy('tanggal_awal') as $r) {
                $b['/employee_location_history'][] = ['id' => $r->id, 'nik' => $n, 'kode_lokasi_fisik' => $place($r->id_detail_perusahaan)['kode_lokasi'], 'tanggal_mulai' => $this->d($r->tanggal_awal) ?? ''];
            }
        }
        foreach (['kes' => ['/employee_bpjs_kesehatan', 'mapped_bpjs_kesehatan_template', 'bu'], 'tk' => ['/employee_bpjs_tk', 'mapped_bpjs_tk', 'mapped_npp']] as $k => [$list, $code, $reg]) {
            $npp = $mine($o->table("$P.trn_npp_$k")->get());
            // BPJS Kesehatan: port 3200 has one template (BK001); the old code BP001 is the same programme
            $known = DB::connection('hris')->table('master_records')->where('collection', $k === 'kes' ? '/bpjs_kesehatan' : '/bpjs_tk')->pluck('record_key')->all();
            $fix = fn (string $c) => $k === 'kes' && ! in_array($c, $known, true) && count($known) === 1 ? $known[0] : $c;
            foreach ($mine($live($o->table("$P.trn_bpjs_$k"))->get()) as $n => $rows) {
                $all = collect($npp[$n] ?? [])->sortBy('tanggal_awal')->values();
                foreach ($rows as $r) {
                    $end = $this->d($r->tanggal_akhir);
                    $start = $this->d($r->tanggal_membership) ?? '';
                    // the old HRIS has no inactive flag: a membership that ended was in force until its end date, so it stays a membership
                    // with that end (marking it Inactive took BPJS away from the months before the end; found 08-12-2026)
                    $active = 'Active';
                    // the programme of the membership changes over time (ESTATE until August, MILL from September): one row per
                    // NPP period in the membership, each with its own dates, so a month is paid at the rates of that month (the user, 08-12-2026)
                    $parts = $all->filter(fn ($u) => ($this->d($u->tanggal_akhir) ?? '9999-12-31') >= max($start, $this->from) && ($end === null || ($this->d($u->tanggal_awal) ?? '') <= $end))->values();
                    if ($parts->isEmpty()) {
                        $parts = collect([$all->last()]);
                    }
                    foreach ($parts as $i => $u) {
                        $last = $i === $parts->count() - 1;
                        $from = $i === 0 ? $start : max($start, $this->d($u->tanggal_awal ?? null) ?? $start);
                        $to = $last ? $end : min($end ?? '9999-12-31', $this->d($u->tanggal_akhir ?? null) ?? '9999-12-31');
                        $b[$list][] = ['id' => $i === 0 ? $r->id : $r->id.'.'.$i, 'nik' => $n, $code => $fix((string) ($u->kode_bpjs ?? '')), $reg => (string) ($u->kode_npp ?? ''), 'member_no' => (string) $r->nomor_member,
                            'membership' => $active, 'membership_date' => $from, 'end_of_membership' => $to ?? ''];
                    }
                }
            }
        }
        foreach ($mine($o->table("$T.trn_bank_karyawan")->where('aktif', 1)->get()) as $n => $rows) {
            foreach ($rows as $r) {
                $b['/employee_bank_account'][] = ['id' => $r->id, 'nik' => $n, 'kode_bank' => (string) $r->kode_bank, 'no_rekening' => (string) $r->nomor_akun, 'nama_rekening' => (string) $r->atas_nama,
                    'tipe_akun' => strtoupper((string) $r->tipe_akun) === 'CASH' ? 'CASH' : 'TAB', 'created_at' => $this->d($r->created_at) ?? ''];
            }
        }
    }

    /** the row in force on 1 January 2025 and the later ones */
    private function inForce($rows, string $date): array
    {
        $rows = collect($rows)->sortBy(fn ($r) => [$r->$date, $r->id])->values();
        $first = $rows->filter(fn ($r) => $this->d($r->$date) <= $this->from)->last();

        return $rows->filter(fn ($r) => $r === $first || $this->d($r->$date) > $this->from)->values()->all();
    }

    // ---------------------------------------------------------------------------------------------------------------- payroll

    /** The posted months with amounts: one run per month, a row per employee, as the history of port 3100 ("before HRIS"). */
    private function payroll(array $in, callable $place, callable $job): array
    {
        $P = $this->src('payroll_2026').'';
        $H = $this->src('hr_master_2026').'';
        $names = $this->old()->table("$P.mst_komponen_gaji")->pluck('nama', 'kode')->all();
        $person = $this->old()->table("$H.mst_biodata")->pluck('nama', 'nik')->all();
        $ptkp = collect($this->old()->table("$P.trn_ptkp")->orderBy('tanggal_awal')->get())->groupBy(fn ($r) => (string) $r->nik);
        $runs = [];
        $mn = DB::connection('hris')->table('master_records')->whereIn('collection', ['/perusahaan', '/lokasi', '/posisi', '/department', '/tingkat_jabatan', '/tipe_karyawan'])
            ->get(['collection', 'record_key', 'name'])->groupBy('collection')->map(fn ($g) => $g->pluck('name', 'record_key')->all())->all();
        $nm = fn (string $c, string $k) => (string) ($mn[$c][$k] ?? $k);
        $months =$this->old()->table("$P.trn_gaji_final as f")->whereNotNull('f.tanggal_posting')->where('f.tanggal_periode', '>=', self::PAY_FROM)
            ->whereExists(fn ($q) => $q->from("$P.trn_gaji_final_detail as d")->whereColumn('d.id_trn_gaji', 'f.id'))
            ->selectRaw("DISTINCT DATE_FORMAT(f.tanggal_periode, '%Y-%m') AS p")->orderBy('p')->pluck('p');
        foreach ($months as $p) {
            $finals = $this->old()->table("$P.trn_gaji_final")->whereNotNull('tanggal_posting')->whereRaw("DATE_FORMAT(tanggal_periode, '%Y-%m') = ?", [$p])->get();
            // the taxable income of the month is the one the old HRIS taxed (PPh monthly, components 01-07): the salary lines also
            // hold items that are not taxed (I10, I28 ...), which made the yearly tax of a resign too high (the user, 10-12-2026).
            // A month with a PPh allowance (02, gross-up) keeps the bruto of the lines, as the gross-up part is taken off later.
            $taxed = $this->old()->table("$P.trn_pph_monthly as m")->join("$P.trn_pph_monthly_detail as d", 'd.id_trn_pph_monthly', '=', 'm.id')
                ->where('m.type', 'monthly')->whereRaw("DATE_FORMAT(m.tanggal_periode, '%Y-%m') = ?", [$p])->groupBy('m.nik')
                ->selectRaw("m.nik, SUM(CASE WHEN d.kode_komponen_pph IN ('01','02','03','04','05','06','07') THEN d.upah ELSE 0 END) AS b, SUM(CASE WHEN d.kode_komponen_pph = '02' THEN d.upah ELSE 0 END) AS x")
                ->get()->keyBy(fn ($r) => (string) $r->nik);
            // someone who joins after the cut-off day is paid with the next month: the old HRIS keeps that first month as its own row
            // with only its lines but with the totals of the payment (same posting, same totals as the next month). It is not a payment
            // of its own: its lines go to the next month and it gets no result (the user, 08-12-2026)
            $same = fn ($a, $b) => (string) $a->tanggal_posting === (string) $b->tanggal_posting && (string) $a->total_thp === (string) $b->total_thp && (string) $a->total_income === (string) $b->total_income;
            $month = fn (string $m) => $this->old()->table("$P.trn_gaji_final")->whereNotNull('tanggal_posting')->whereRaw("DATE_FORMAT(tanggal_periode, '%Y-%m') = ?", [$m])->get()->keyBy(fn ($r) => (string) $r->nik);
            $next = $month(\App\Services\Hris\Payroll\Rules::month($p, 1));
            $prev = $month(\App\Services\Hris\Payroll\Rules::month($p, -1));
            $carried = [];
            foreach ($finals as $f) {
                $b = $prev[(string) $f->nik] ?? null;
                if ($b && $same($b, $f)) {
                    $carried[$f->id] = $b->id;
                }
            }
            $finals = $finals->reject(fn ($f) => ($x = $next[(string) $f->nik] ?? null) && $same($f, $x))->values();
            $lines = $this->old()->table("$P.trn_gaji_final_detail")->whereIn('id_trn_gaji', [...$finals->pluck('id'), ...array_values($carried)])->get()->groupBy('id_trn_gaji');
            foreach ($carried as $id => $from) {
                $lines[$id] = collect($lines[$id] ?? [])->concat($lines[$from] ?? []);
            }
            $rows = [];
            $posted = '';
            foreach ($finals as $f) {
                $n = (string) $f->nik;
                if (! isset($in[$n]) || ! isset($lines[$f->id])) {
                    continue;
                }
                $amt = [];
                foreach ($lines[$f->id] as $l) {
                    $c = (string) $l->kode_komponen_gaji;
                    $amt[$c] = self::add($amt[$c] ?? '0', Q::text((string) $l->upah));
                }
                $g = fn (string $c) => $amt[$c] ?? '0';
                $comp = [];
                foreach ($amt as $c => $a) {
                    if (in_array($c, self::OWN, true) || Q::zero($a)) {
                        continue;
                    }
                    $comp[] = [(string) ($names[$c] ?? $c), $c[0] === 'D' ? self::neg($a) : $a, $c];
                }
                // the old HRIS has the full total income (without the non-THP I60 and I62), but for some employees not every income line: the rest is one line, so the
                // take-home pay is the old one (the user, 07-12-2026)
                $lined = array_reduce(array_keys($amt), fn ($t, $c) => $c[0] === 'I' && ! in_array($c, ['I60', 'I62'], true) ? self::add($t, $amt[$c]) : $t, '0');
                if (($f->total_income ?? null) !== null && ! Q::zero($rest = self::sub(Q::text((string) $f->total_income), $lined))) {
                    $comp[] = ['Selisih Rincian Data Lama', $rest, 'OLD'];
                }
                $dLined = array_reduce(array_keys($amt), fn ($t, $c) => $c[0] === 'D' ? self::add($t, $amt[$c]) : $t, '0');
                if (($f->total_deduction ?? null) !== null && ! Q::zero($restD = self::sub(Q::text((string) $f->total_deduction), $dLined))) {
                    $comp[] = ['Selisih Potongan Data Lama', self::neg($restD), 'OLD-D'];
                }
                $allow = array_reduce($comp, fn ($s, $x) => Q::pos($x[1]) ? self::add($s, $x[1]) : $s, '0');
                $ded = array_reduce($comp, fn ($s, $x) => Q::pos($x[1]) ? $s : self::sub($s, $x[1]), '0');
                $gross = self::add($g('I01'), $allow);
                $tkE = self::add($g('D03'), $g('D08'));
                $tkC = self::add(self::add($g('I56'), $g('I62')), $g('I60'));
                $loan = self::add($g('D01'), $g('D02'));
                $thp = self::sub(self::sub(self::sub(self::sub(self::sub($gross, $g('D06')), $tkE), $g('D04')), $loan), $ded);
                $bruto = self::add(self::add($gross, $g('I59')), $g('I56'));
                // the bruto of the old 1721-A1 monthly rows, also in a gross-up month: the slip total has non-taxable items in it
                // (I95, I61, I14, I13, I11; the user, 14-12-2026)
                if ($tx = $taxed[$n] ?? null) {
                    $bruto = Q::text((string) round((float) $tx->b));
                }
                $tax = collect($ptkp[$n] ?? [])->filter(fn ($r) => $this->d($r->tanggal_awal) <= $p.'-28')->last();
                $code = (string) ($tax->kode_tipe_ptkp ?? 'TK/0');
                $calc = ['basic' => $g('I01'), 'comp' => $comp, 'allow' => $allow, 'ded' => $ded, 'gross' => $gross, 'kesE' => $g('D06'), 'kesC' => $g('I59'), 'tkE' => $tkE, 'tkC' => $tkC,
                    'bruto' => $bruto, 'ptkp' => $code, 'cat' => $this->category($code), 'rate' => Q::zero($bruto) ? '0' : Q::text(round((float) $g('D04') / (float) $bruto * 100, 2)), 'pph' => $g('D04'),
                    'dt' => false, 'loan' => $loan, 'loans' => array_filter(['D01' => $g('D01'), 'D02' => $g('D02')], fn ($v) => ! Q::zero($v)), 'thp' => $thp, 'nonTax' => '0',
                    'tk' => ['base' => $g('I01'), 'kb' => '0', 'jb' => '0', 'jkk' => $g('I56'), 'jkm' => '0', 'jhtC' => $g('I62'), 'jhtE' => $g('D03'), 'jpC' => $g('I60'), 'jpE' => $g('D08'), 'kesC' => $g('I59'), 'kesE' => $g('D06')],
                    'hist' => 'Old HRIS', 'cur' => [], 'old_thp' => Q::text((string) ($f->total_thp ?? ''))];
                if (! Q::zero($g('I52'))) {
                    $calc['gu'] = ['m' => 'Gross Up', 'X' => $g('I52'), 'tG' => $g('D04'), 'N' => '0'];
                }
                $at = $place($f->id_detail_perusahaan);
                $jb = $job($f->id_trn_posisi);
                $posted = max($posted, (string) $this->d($f->tanggal_posting));
                $rows[] = ['nik' => $n, 'nama' => (string) ($person[$n] ?? ''), 'tanggal_periode' => $this->d($f->tanggal_periode), 'tanggal_bergabung' => $this->d($f->tanggal_bergabung),
                    'tanggal_resign' => $this->d($f->tanggal_resign) ?? '', 'kode_perusahaan' => $at['kode_perusahaan'], 'kode_lokasi_payroll' => $at['kode_lokasi'], 'kode_lokasi_fisik' => $at['kode_lokasi'],
                    'kode_posisi' => $jb['kode_posisi'], 'kode_department' => $jb['kode_department'], 'kode_tingkat_jabatan' => (string) $f->kode_tingkat_jabatan, 'kode_tipe_karyawan' => (string) $f->kode_tipe_karyawan,
                    // the names, as a payroll row of HRIS has them (Salary Analysis groups by them)
                    'nama_perusahaan' => $nm('/perusahaan', $at['kode_perusahaan']), 'nama_lokasi_payroll' => $nm('/lokasi', $at['kode_lokasi']), 'nama_lokasi_fisik' => $nm('/lokasi', $at['kode_lokasi']),
                    'nama_posisi' => $nm('/posisi', $jb['kode_posisi']), 'nama_department' => $nm('/department', $jb['kode_department']),
                    'tingkat_jabatan' => $nm('/tingkat_jabatan', (string) $f->kode_tingkat_jabatan), 'tipe_karyawan' => $nm('/tipe_karyawan', (string) $f->kode_tipe_karyawan),
                    'upah' => $g('I01'), 'is_posted' => 'Yes', 'tanggal_posting' => $this->d($f->tanggal_posting), 'calc' => $calc];
            }
            // a month that was not closed (November 2026: one employee posted) is processed again on port 3300
            if (count($rows) >= 100) {
                $runs[] = ['period' => $p, 'status' => 'Paid', 'transfer' => $posted, 'paid' => $posted, 'rows' => $rows, 'source' => 'Old HRIS'];
            }
        }

        return $runs;
    }

    private function category(string $ptkp): string
    {
        return match ($ptkp) { 'TK/0', 'TK/1', 'K/0' => 'A', 'TK/2', 'TK/3', 'K/1', 'K/2' => 'B', 'K/3' => 'C', default => 'A' };
    }

    // ------------------------------------------------------------------------------------------------------------------ other

    /** The employees of port 3200 in this copy, with all that belongs to them. Masters, settings and users stay. */
    private function wipe(): void
    {
        $db = DB::connection('hris_owner');
        if (! in_array($db->getDatabaseName(), ['hris_full', self::FULL_DB], true)) {
            throw new RuntimeException('Wrong database. Nothing was changed.');
        }
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (['payroll_payments', 'payroll_result_lines', 'payroll_results', 'payroll_runs', 'statutory_payments', 'employee_loan_changes', 'employee_loans', 'ess_links', 'letter_prints',
                'transaction_lines', 'transactions', 'leave_entries', 'attendance_days', 'attendance_logs', 'medical_balances', 'medical_generations', 'cost_allocations', 'personal_data_changes',
                'attachments', 'employee_assignments', 'employee_details', 'employee_bank_accounts', 'form_drafts', 'employees'] as $t) {
                $db->table($t)->delete();
            }
            $db->table('module_records')->whereNotNull('employee_id')->delete();
            $db->table('module_records')->whereIn('collection', ['payruns', 'legacy:payruns', 'thr', 'leaveBal', 'bpjsPay'])->delete();
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private static function add(mixed ...$v): string
    {
        return Q::text(Q::add(...$v));
    }

    private static function sub(mixed $a, mixed ...$b): string
    {
        return Q::text(Q::sub($a, ...$b));
    }

    private static function neg(mixed $a): string
    {
        return Q::text(Q::sub('0', $a));
    }

    private function src(string $db): string
    {
        return $this->full() ? self::SOURCES[$db] : self::OLD.$db;
    }

    /** the full migration of 3388 runs on its own database only */
    private function full(): bool
    {
        return DB::connection('hris')->getDatabaseName() === self::FULL_DB && DB::connection('hris_owner')->getDatabaseName() === self::FULL_DB;
    }

    private function old()
    {
        return DB::connection('hris_owner');
    }

    private function d(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d\d-\d\d/', $v) && ! str_starts_with($v, '0000') ? substr($v, 0, 10) : null;
    }
}

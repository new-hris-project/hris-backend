<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\HrisTime;
use App\Services\Hris\JobProfile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fills the old HRIS databases (hr_master, hr_transaksi) with the data of HRIS, so the recruitment portal and the ESS of the
 * other team read HRIS without being changed (the user, 04-12-2026). HRIS stays the only place where the data is changed:
 * each run replaces the rows of the tables below. The ids are the HRIS ids, so they stay the same between runs.
 * Only the columns that exist in the old table are written; a required column HRIS has no value for gets an empty text, 0, or 1900-01-01 for a date.
 * The superiors of an employee (mst_biodata.nik_superior_01/02) are the HRIS manager and the manager of that manager, and the
 * position (trn_riwayat_posisi) is the org position (trn_posisi) of the employee (the user, 11-12-2026): ESS reads both.
 * Not filled (HRIS has no such data): company bank accounts,
 * tax numbers (kept encrypted in HRIS) and logins (api-users-new).
 */
class LegacySync
{
    private array $columns = [];

    protected string $now;

    public function run(): array
    {
        if (! config('hris_legacy.enabled')) {
            throw new RuntimeException('The old databases are off (HRIS_LEGACY).');
        }
        $this->now = HrisTime::now();
        $m = config('hris_legacy.hr_master');
        $t = config('hris_legacy.hr_transaksi');
        $tr = config('hris_legacy.talent_recruitment');
        $masters = $this->masters();
        $employees = $this->employees();
        $ids = fn (string $c) => collect($masters[$c] ?? [])->mapWithKeys(fn ($r) => [$r->record_key => $r->id]);
        $detail = $ids('/detail_perusahaan');
        $active = fn ($r) => $r->status === 'Active' ? 1 : 0;
        $plain = fn (string $c, array $more = []) => fn ($r) => array_merge(['kode' => $r->record_key, 'nama' => $r->name, 'aktif' => $active($r)], $r->data, ...array_map(fn ($f) => [$f[0] => $f[1]($r)], $more));
        // Big City and Show for Regional Trip of a city (Business Trip, the user 11-12-2026): Yes/No of HRIS become 1/0; a city HRIS
        // has no answer for keeps the value of the old table (the old HRIS had no form for them, they were set in the database)
        $oldCity = $this->oldCityFlags($m);
        $flag = fn (string $k) => fn ($r) => match ($r->data[$k] ?? '') {
            'Yes' => 1, 'No' => 0, default => $oldCity[$r->record_key][$k] ?? null
        };

        $tables = [
            "$m.mst_agama" => ['/agama', $plain('/agama')],
            "$m.mst_status_pernikahan" => ['/status_pernikahan', $plain('/status_pernikahan')],
            "$m.mst_negara" => ['/negara', $plain('/negara')],
            "$m.mst_etnis" => ['/etnis', $plain('/etnis')],
            "$m.mst_bank" => ['/bank', $plain('/bank')],
            "$m.mst_provinsi" => ['/provinsi', $plain('/provinsi')],
            "$m.mst_kota" => ['/kota', $plain('/kota', [['is_kota_besar', $flag('is_kota_besar')], ['tampil_regional', $flag('tampil_regional')]])],
            "$m.mst_jurusan_pendidikan" => ['/jurusan_pendidikan', $plain('/jurusan_pendidikan')],
            "$m.mst_institusi_pendidikan" => ['/institusi_pendidikan', $plain('/institusi_pendidikan')],
            "$m.mst_tipe_lokasi" => ['/tipe_lokasi', $plain('/tipe_lokasi')],
            "$m.mst_lokasi_grup" => ['/lokasi_group', $plain('/lokasi_group')],
            "$m.mst_lokasi" => ['/lokasi', $plain('/lokasi')],
            "$m.mst_tipe_organisasi" => ['/tipe_organisasi', $plain('/tipe_organisasi')],
            "$m.mst_department" => ['/department', $plain('/department', [['parent', fn ($r) => $r->data['parent_code'] ?? null]])],
            "$m.mst_grup_bisnis" => ['/group_bisnis', $plain('/group_bisnis')],
            "$m.mst_perusahaan" => ['/perusahaan', $plain('/perusahaan', [['inisial', fn ($r) => $r->record_key]])],
            "$m.mst_grup_tingkat_jabatan" => ['/jl_group', $plain('/jl_group')],
            "$m.mst_tingkat_jabatan" => ['/tingkat_jabatan', $plain('/tingkat_jabatan', [['kode_grup_tingkat_jabatan', fn ($r) => $r->data['kode_jl_group'] ?? null]])],
            "$m.mst_tipe_karyawan" => ['/tipe_karyawan', $plain('/tipe_karyawan', [['is_ptk', fn ($r) => ($r->data['allow_ptk'] ?? '') === 'Yes' ? 1 : 0],
                ['check_so', fn ($r) => ($r->data['check_so'] ?? '') === 'Yes' ? 1 : 0]])],
            "$m.mst_posisi" => ['/posisi', $plain('/posisi', [['kode_tingkat_jabatan_awal', fn ($r) => $r->data['level_start'] ?? null],
                ['kode_tingkat_jabatan_akhir', fn ($r) => $r->data['level_end'] ?? null]])],
            "$m.mst_posisi_detail" => ['/posisi', fn ($r) => ['id' => $r->id, 'kode_posisi' => $r->record_key, 'main_desc' => JobProfile::values($r->data)['JD_PURPOSE'] ?? null, 'job_desc' => JobProfile::values($r->data)['JD_RESP'] ?? null]],
            "$t.trn_hari_libur" => ['/trn_hari_libur', fn ($r) => ['id' => $r->id, 'date' => $r->data['tanggal'] ?? null, 'deskripsi' => $r->data['deskripsi'] ?? $r->name]],
            // the old ids of the departments, as the org positions point to them
            "$t.trn_department" => ['/trn_department', fn ($r) => ['id' => $r->data['id_trn_department'] ?? $r->id] + $r->data],
            "$t.trn_posisi" => ['/trn_posisi', fn ($r) => ['id' => $r->id, 'kode_posisi' => $r->data['kode_posisi'] ?? '',
                'id_trn_department' => $r->data['id_trn_department'] ?? 0]],
            "$t.trn_detail_perusahaan" => ['/detail_perusahaan', fn ($r) => ['id' => $r->id] + $r->data],
        ];
        $rows = [];
        foreach ($tables as $table => [$collection, $make]) {
            $rows[$table] = array_map($make, $masters[$collection] ?? []);
        }

        // the PTK rule per company (PTK Rule of 3200). The lowest requester group is a JL Group; ESS compares letters, so it is
        // the PTK Order of that group (JL Group), or the letter of an old value "Group E" (the user, 06-12-2026)
        $order = collect($masters['/jl_group'] ?? [])->mapWithKeys(fn ($r) => [strtoupper($r->record_key) => strtoupper((string) ($r->data['urutan_ptk'] ?? ''))])->all();
        $letter = function ($g) use ($order) {
            $g = strtoupper(trim((string) $g));
            $g = preg_match('/^GROUP ([A-J])$/', $g, $x) ? $x[1] : $g;

            return ($order[$g] ?? '') ?: (preg_match('/^[A-J]$/', $g) ? $g : null);
        };
        $rows["$tr.mst_talent_request_rule"] = collect($masters['/ptk_rule'] ?? [])->filter(fn ($r) => $r->status === 'Active')->map(fn ($r) => ['kode_perusahaan' => $r->record_key,
            'jumlah_approver' => max(1, (int) ($r->data['approvers_needed'] ?? 1)), 'min_level_atas' => max(1, (int) ($r->data['levels_above_requester'] ?? 1)),
            'min_grup_requester' => $letter($r->data['lowest_requester_group'] ?? '')])->filter(fn ($r) => $r['min_grup_requester'] !== null)->values()->all();
        // the organization structure (mst_struktur_organisasi, mst_struktur_organisasi_detail, trn_struktur_organisasi) is NOT
        // written: it is made in HRIS SO Setup on those tables, with the concept of the old app (the user, 10-12-2026). Before,
        // each run replaced it with one slot per employee, which would wipe the structure HR builds.
        $rows["$m.mst_biodata"] = [];
        foreach (['trn_riwayat_detail_perusahaan', 'trn_riwayat_tipe_karyawan', 'trn_riwayat_tingkat_jabatan', 'trn_riwayat_posisi'] as $x) {
            $rows["$t.$x"] = [];
        }
        // the superiors: ESS approves with nik_superior_01 or nik_superior_02 and builds the team from both; in the old data 01 is
        // the direct superior and 02 the superior of that superior (156 of 156 local rows, 11-12-2026)
        $no = $employees->pluck('employee_no', 'id')->map(fn ($n) => (string) $n)->all();
        $manager = $employees->pluck('manager_employee_id', 'id')->all();
        $boss = function (?int $id, int $self) use ($no) {
            $n = $id !== null ? ($no[$id] ?? null) : null;

            return $n !== null && $n !== ($no[$self] ?? null) ? $n : null;
        };
        $slot = $this->positions($m, $t, $masters['/trn_posisi'] ?? []);
        foreach ($employees as $e) {
            $period = ['tanggal_awal' => $e->start_date ?? $e->join_date, 'tanggal_akhir' => $e->resign_date, 'tanggal_akhir_kontrak' => $e->contract_end];
            $rows["$m.mst_biodata"][] = ['nik' => $e->employee_no, 'nama' => $e->full_name, 'tanggal_lahir' => $e->birth_date, 'tempat_lahir' => $e->birth_place,
                'tanggal_bergabung' => $e->join_date, 'tanggal_resign' => $e->resign_date, 'jenis_kelamin' => match ($e->gender) {
                    'Male' => 'L', 'Female' => 'P', default => null
                },
                'kode_status_pernikahan' => $e->marital_status_code, 'kode_agama' => $e->religion_code, 'kode_etnis' => $e->ethnicity_code, 'kewarganegaraan' => $e->nationality_code,
                'email_kantor' => $e->work_email, 'email_pribadi' => $e->personal_email, 'no_telp_01' => $e->phone_1, 'no_telp_02' => $e->phone_2,
                'alamat_ktp' => $e->id_card_address, 'alamat_domisili' => $e->domicile_address,
                'nik_superior_01' => $sup1 = $boss($manager[$e->id] ?? null, $e->id)];
            $sup2 = $sup1 !== null ? $boss($manager[$manager[$e->id]] ?? null, $e->id) : null;
            $rows["$m.mst_biodata"][array_key_last($rows["$m.mst_biodata"])]['nik_superior_02'] = $sup2 !== $sup1 ? $sup2 : null;
            if (($position = $slot($e)) !== null) {
                $rows["$t.trn_riwayat_posisi"][] = ['id' => $e->id, 'nik' => $e->employee_no, 'id_posisi' => $position] + $period;
            }
            $rows["$t.trn_riwayat_detail_perusahaan"][] = ['id' => $e->id, 'nik' => $e->employee_no,
                'id_detail_perusahaan' => $detail[$e->company_code.'|'.$e->physical_location_code] ?? 0] + $period;
            $rows["$t.trn_riwayat_tipe_karyawan"][] = ['id' => $e->id, 'nik' => $e->employee_no, 'kode_tipe_karyawan' => $e->employee_type_code] + $period;
            $rows["$t.trn_riwayat_tingkat_jabatan"][] = ['id' => $e->id, 'nik' => $e->employee_no, 'kode_tingkat_jabatan' => $e->job_level_code] + $period;
        }

        return $this->write($rows);
    }

    /** the active and inactive records of each collection, the data decoded; and the names by code */
    private function masters(): array
    {
        $out = ['names' => []];
        foreach (DB::connection('hris')->table('master_records')->orderBy('id')->get(['id', 'collection', 'record_key', 'name', 'status', 'data']) as $r) {
            $r->data = array_filter(json_decode($r->data ?: '{}', true) ?: [], fn ($v) => ! is_array($v));
            $out[$r->collection][] = $r;
            $out['names'][$r->collection][$r->record_key] = $r->name;
        }

        return $out;
    }

    private function employees()
    {
        return DB::connection('hris')->table('employees')->orderBy('id')->get(['id', 'employee_no', 'full_name', 'birth_date', 'birth_place', 'join_date', 'start_date',
            'resign_date', 'contract_end', 'gender', 'marital_status_code', 'religion_code', 'ethnicity_code', 'nationality_code', 'work_email', 'personal_email',
            'phone_1', 'phone_2', 'id_card_address', 'domicile_address', 'company_code', 'department_code', 'job_title_code', 'job_level_code',
            'employee_type_code', 'physical_location_code', 'manager_employee_id']);
    }

    /**
     * The org position (trn_posisi id) of an employee: the slot that holds the employee in the organization structure of SO Setup
     * (the final structure: mst_struktur_organisasi_detail + trn_struktur_organisasi, now); otherwise the org position of the job
     * title in the department of the employee (at the location, when there are more), or of the job title alone; null: none.
     */
    private function positions(string $m, string $t, array $orgPositions): \Closure
    {
        $today = substr($this->now, 0, 10);
        $held = [];
        try {
            $held = DB::connection(config('hris_legacy.connection'))->table("$t.trn_struktur_organisasi as p")
                ->join("$m.mst_struktur_organisasi_detail as d", 'd.id', '=', 'p.id_so_detail')
                ->where(fn ($q) => $q->whereNull('p.end_date')->orWhere('p.end_date', '>=', $today))
                ->where(fn ($q) => $q->whereNull('d.end_date')->orWhere('d.end_date', '>=', $today))
                ->orderByDesc('p.start_date')->orderByDesc('p.id')->get(['p.nik', 'd.id_trn_posisi'])
                ->groupBy('nik')->map(fn ($seats) => $seats->pluck('id_trn_posisi')->map(fn ($id) => (int) $id)->all())->all();
        } catch (\Throwable) {
            // an old database without the structure tables: the job title decides
        }
        $byJob = [];
        foreach ($orgPositions as $r) {
            if ($r->status !== 'Active') {
                continue;
            }
            $byJob[(string) ($r->data['kode_posisi'] ?? '')][] = ['id' => (int) $r->id, 'department' => (string) ($r->data['kode_department'] ?? ''),
                'location' => (string) ($r->data['kode_lokasi'] ?? '')];
        }

        // a slot of the structure counts only when its org position is in HRIS: the sync writes trn_posisi from HRIS, so an org
        // position made in the old database alone is gone after the run (found 11-12-2026: three made by test scripts)
        $known = array_flip(array_map(fn ($r) => (int) $r->id, $orgPositions));

        return function ($e) use ($held, $byJob, $known): ?int {
            // the newest seat of the employee in the structure
            foreach ($held[(string) $e->employee_no] ?? [] as $id) {
                if (isset($known[$id])) {
                    return $id;
                }
            }
            $all = $byJob[(string) $e->job_title_code] ?? [];
            $dept = array_values(array_filter($all, fn ($p) => $p['department'] === (string) $e->department_code));
            $here = array_values(array_filter($dept, fn ($p) => $p['location'] === (string) $e->physical_location_code));

            return ($here[0] ?? $dept[0] ?? $all[0] ?? null)['id'] ?? null;
        };
    }

    /** replaces the rows of each table, all tables at once */
    /** @return array<string, array<string, int>> city code => is_kota_besar, tampil_regional of the old table (empty when it has no such columns) */
    private function oldCityFlags(string $m): array
    {
        try {
            return DB::connection(config('hris_legacy.connection'))->table("$m.mst_kota")->get(['kode', 'is_kota_besar', 'tampil_regional'])
                ->mapWithKeys(fn ($r) => [(string) $r->kode => ['is_kota_besar' => (int) $r->is_kota_besar, 'tampil_regional' => (int) $r->tampil_regional]])->all();
        } catch (QueryException) {
            return [];
        }
    }

    protected function write(array $rows): array
    {
        $db = DB::connection(config('hris_legacy.connection'));
        $count = [];
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $db->transaction(function () use ($db, $rows, &$count) {
                foreach ($rows as $table => $list) {
                    [$schema, $name] = explode('.', $table);
                    $cols = $this->columns($db, $schema, $name);
                    if (! $cols) {
                        // a table the old database of this server does not have is left out
                        $count[$table] = null;

                        continue;
                    }
                    $fill = $cols['required'] + array_intersect_key(['created_at' => $this->now, 'updated_at' => $this->now], array_flip($cols['all']));
                    $db->table($table)->delete();
                    $clean = array_map(fn ($r) => array_filter(array_intersect_key($r, array_flip($cols['all'])), fn ($v) => $v !== null && $v !== ''), $list);
                    // every row the same columns: what a row has no value for is empty, or the value a required column needs
                    $keys = array_fill_keys(array_keys(array_merge([], ...$clean)), null);
                    $clean = array_map(fn ($r) => array_merge($keys, array_intersect_key($cols['defaults'], $keys), $fill, $r), $clean);
                    // a text longer than the old column is cut (the old tables are shorter than HRIS)
                    $clean = array_map(fn ($r) => array_combine(array_keys($r), array_map(fn ($v, $k) => isset($cols['len'][$k]) && is_string($v) ? mb_substr($v, 0, $cols['len'][$k]) : $v, $r, array_keys($r))), $clean);
                    foreach (array_chunk($clean, 500) as $chunk) {
                        $db->table($table)->insert($chunk);
                    }
                    $count[$table] = count($clean);
                }
            });
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        return $count;
    }

    private function columns($db, string $schema, string $table): array
    {
        if (! isset($this->columns["$schema.$table"])) {
            $c = $db->select('SELECT column_name AS c, is_nullable AS n, column_default AS d, extra AS x, data_type AS t, character_maximum_length AS l FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position', [$schema, $table]);
            if (! $c) {
                return $this->columns["$schema.$table"] = [];
            }
            $this->columns["$schema.$table"] = ['all' => array_column($c, 'c'),
                'len' => collect($c)->filter(fn ($r) => $r->l !== null && in_array($r->t, ['varchar', 'char'], true))->mapWithKeys(fn ($r) => [$r->c => (int) $r->l])->all(),
                'defaults' => collect($c)->filter(fn ($r) => $r->n === 'NO' && $r->d !== null && strtoupper((string) $r->d) !== 'CURRENT_TIMESTAMP()')
                    ->mapWithKeys(fn ($r) => [$r->c => trim((string) $r->d, "'")])->all(),
                'required' => collect($c)->filter(fn ($r) => $r->n === 'NO' && $r->d === null && ! str_contains((string) $r->x, 'auto_increment'))
                    ->mapWithKeys(fn ($r) => [$r->c => match (true) {
                        str_contains($r->t, 'int') || in_array($r->t, ['decimal', 'double', 'float'], true) => 0, in_array($r->t, ['date', 'datetime', 'timestamp'], true) => '1900-01-01', default => ''
                    }])->all()];
        }

        return $this->columns["$schema.$table"];
    }
}

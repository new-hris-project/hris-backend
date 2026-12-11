<?php

namespace App\Services\Hris\Api;

use Illuminate\Support\Facades\DB;

/**
 * The organization structure (SO) in the shape of API v1 (docs/KONTRAK-API-FULL-API.md part 4). Reads only.
 * A slot is mst_struktur_organisasi_detail; its org position (id_trn_posisi) is the id of the HRIS master record /trn_posisi
 * (the same rule as LegacySync); its holders are trn_struktur_organisasi. Only slots and holders valid today count.
 */
class ApiOrg
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $slots = null;

    /** @var array<int, array<string, mixed>>|null slots with history (ended slots and past holders) */
    private ?array $history = null;

    private function valid($q, string $prefix, string $today)
    {
        return $q->where(fn ($w) => $w->whereNull($prefix.'end_date')->orWhere($prefix.'end_date', '>=', $today))
            ->where(fn ($w) => $w->whereNull($prefix.'start_date')->orWhere($prefix.'start_date', '<=', $today));
    }

    /**
     * @param  bool  $history  also the slots that ended and the past holders (holders then carry end_date); holder_employee_no
     *                         and vacant still count only the holders valid today (api-ess: replacement, vacant since)
     * @return array<int, array<string, mixed>> so_detail_id → slot
     */
    public function slots(bool $history = false): array
    {
        if (($history ? $this->history : $this->slots) !== null) {
            return $history ? $this->history : $this->slots;
        }
        $db = DB::connection('hris');
        $today = now('Asia/Jakarta')->toDateString();
        $only = fn ($q) => $history ? $q : $this->valid($q, '', $today);
        $rows = $only($db->table('mst_struktur_organisasi_detail'))->orderBy('id')->get();
        $positions = $db->table('master_records')->where('collection', '/trn_posisi')->whereIn('id', $rows->pluck('id_trn_posisi')->filter()->unique()->all())
            ->get(['id', 'data'])->mapWithKeys(fn ($r) => [(int) $r->id => json_decode((string) $r->data, true) ?: []])->all();
        $titles = $db->table('master_records')->where('collection', '/posisi')->get(['record_key', 'name', 'data'])
            ->mapWithKeys(fn ($r) => [strtoupper((string) $r->record_key) => $r])->all();
        $holders = $only($db->table('trn_struktur_organisasi'))->whereIn('id_so_detail', $rows->pluck('id')->all())
            ->orderBy('start_date')->orderBy('id')->get(['id_so_detail', 'nik', 'start_date', 'end_date'])->groupBy('id_so_detail');
        $soNames = $db->table('mst_struktur_organisasi')->pluck('nama', 'id')->all();
        $companies = $db->table('employees')->whereIn('employee_no', $holders->flatten()->pluck('nik')->unique()->all())->pluck('company_code', 'employee_no')->all();
        $out = [];
        foreach ($rows as $d) {
            $p = $positions[(int) $d->id_trn_posisi] ?? null;
            $job = $p ? ($titles[strtoupper((string) ($p['kode_posisi'] ?? ''))] ?? null) : null;
            $jobData = $job ? (json_decode((string) $job->data, true) ?: []) : [];
            $all = $holders[$d->id] ?? collect();
            $now = $history ? $all->filter(fn ($h) => ($h->start_date === null || (string) $h->start_date <= $today)
                && ($h->end_date === null || (string) $h->end_date >= $today)) : $all;
            $hs = $all->map(fn ($h) => ['employee_no' => (string) $h->nik, 'start_date' => ApiEmployees::date($h->start_date)]
                + ($history ? ['end_date' => ApiEmployees::date($h->end_date)] : []))->values()->all();
            $first = $now->isNotEmpty() ? (string) $now->first()->nik : null;
            $out[(int) $d->id] = [
                'so_detail_id' => (int) $d->id,
                'parent_so_detail_id' => $d->id_so_detail !== null ? (int) $d->id_so_detail : null,
                'so_id' => $d->id_so !== null ? (int) $d->id_so : null,
                'so_name' => $d->id_so !== null ? ($soNames[$d->id_so] ?? null) : null,
                'alias' => $d->alias,
                'position_id' => $d->id_trn_posisi !== null ? (int) $d->id_trn_posisi : null,
                'company_code' => $first !== null ? ($companies[$first] ?? null) : null,
                'department_code' => ($p['kode_department'] ?? null) ?: null,
                'location_code' => ($p['kode_lokasi'] ?? null) ?: null,
                'position_code' => ($p['kode_posisi'] ?? null) ?: null,
                'job_title_code' => ($p['kode_posisi'] ?? null) ?: null,
                'job_title_name' => $job?->name,
                'job_level_code' => ($jobData['kode_tingkat_jabatan'] ?? null) ?: null,
                'job_level_group_code' => $d->kode_group_tingkat_jabatan,
                'allow_request_ptk' => (bool) $d->allow_request_ptk,
                'budget' => $d->budget !== null ? (int) $d->budget : null,
                'layer' => $d->layer !== null ? (int) $d->layer : null,
                'horizontal' => $d->horizontal !== null ? (int) $d->horizontal : null,
                'start_date' => ApiEmployees::date($d->start_date),
                'end_date' => ApiEmployees::date($d->end_date),
                'holder_employee_no' => $first,
                'holders' => $hs,
                'vacant' => $now->isEmpty(),
            ];
        }

        return $history ? ($this->history = $out) : ($this->slots = $out);
    }

    /** the ids of the slots under a slot (not the slot itself) */
    public function under(int $id): array
    {
        $children = [];
        foreach ($this->slots() as $s) {
            if ($s['parent_so_detail_id'] !== null) {
                $children[$s['parent_so_detail_id']][] = $s['so_detail_id'];
            }
        }
        $out = [];
        $todo = $children[$id] ?? [];
        while ($todo) {
            $x = array_shift($todo);
            if (isset($out[$x]) || $x === $id) {
                continue;
            }
            $out[$x] = true;
            array_push($todo, ...($children[$x] ?? []));
        }

        return array_keys($out);
    }

    /** the tree: every slot without a (valid) parent is a root; children nested */
    public function tree(?string $company): array
    {
        $slots = $this->slots();
        $kids = [];
        foreach ($slots as $s) {
            $kids[$s['parent_so_detail_id'] !== null && isset($slots[$s['parent_so_detail_id']]) ? $s['parent_so_detail_id'] : 0][] = $s['so_detail_id'];
        }
        $build = function (int $id, array $seen) use (&$build, $slots, $kids) {
            $seen[$id] = true;
            $node = $slots[$id];
            unset($node['holders']);
            $node['children'] = array_values(array_map(fn ($c) => $build($c, $seen), array_filter($kids[$id] ?? [], fn ($c) => ! isset($seen[$c]))));

            return $node;
        };
        $roots = array_map(fn ($id) => $build($id, []), $kids[0] ?? []);
        if ($company !== null && $company !== '') {
            // a root counts when one slot under it is held by an employee of the company
            $roots = array_values(array_filter($roots, function ($r) use ($company, $slots) {
                foreach ([$r['so_detail_id'], ...$this->under($r['so_detail_id'])] as $id) {
                    if (strcasecmp((string) $slots[$id]['company_code'], $company) === 0) {
                        return true;
                    }
                }

                return false;
            }));
        }

        return $roots;
    }

    /** report-to: the holders of the nearest slot above the employee's slot that has a holder */
    public function reportTo(string $employeeNo): ?array
    {
        $slots = $this->slots();
        $mine = array_values(array_filter($slots, fn ($s) => in_array(strtoupper($employeeNo), array_map(fn ($h) => strtoupper($h['employee_no']), $s['holders']), true)));
        if (! $mine) {
            return null;
        }
        $out = [];
        foreach ($mine as $s) {
            $seen = [$s['so_detail_id'] => true];
            $found = false;
            $up = $s['parent_so_detail_id'];
            while ($up !== null && isset($slots[$up]) && ! isset($seen[$up])) {
                $seen[$up] = true;
                if (! $slots[$up]['vacant']) {
                    $out[] = ['so_detail_id' => $s['so_detail_id'], 'report_to_so_detail_id' => $up,
                        'report_to_employee_no' => array_column($slots[$up]['holders'], 'employee_no')];
                    $found = true;
                    break;
                }
                $up = $slots[$up]['parent_so_detail_id'];
            }
            if (! $found) {
                $out[] = ['so_detail_id' => $s['so_detail_id'], 'report_to_so_detail_id' => null, 'report_to_employee_no' => []];
            }
        }

        return $out;
    }
}

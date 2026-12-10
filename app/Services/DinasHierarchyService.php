<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DinasHierarchyService
{
    /**
     * The superiors above the requester, by the chain of direct superiors of the new HRIS (employees.manager_employee_id), not by
     * the slots of the organization structure (the user, 10-12-2026: modules read roles and employee data, the structure only for
     * PTK). The level group comes from the job level of HRIS. Same rule as before: requester C-H, superiors of a higher group C-H.
     */
    public function superior_niks(string $requester_nik, string $on_date): array
    {
        $db = DB::connection('hris');
        $group = $db->table('master_records')->where('collection', '/tingkat_jabatan')->get(['record_key', 'data'])
            ->mapWithKeys(fn ($r) => [(string) $r->record_key => strtoupper(trim((string) ((json_decode((string) $r->data, true) ?: [])['kode_jl_group'] ?? '')))])->all();
        $staff = $db->table('employees')->where(fn ($q) => $q->whereNull('resign_date')->orWhere('resign_date', '>=', $on_date))
            ->get(['id', 'employee_no', 'manager_employee_id', 'job_level_code']);
        $me = $staff->firstWhere('employee_no', $requester_nik);
        if (! $me) {
            return [];
        }
        $nodes = $staff->mapWithKeys(fn ($e) => [(int) $e->id => $e->manager_employee_id ? (int) $e->manager_employee_id : null])->all();
        $holders = $staff->mapWithKeys(fn ($e) => [(int) $e->id => [['nik' => (string) $e->employee_no, 'group' => $group[(string) $e->job_level_code] ?? '']]])->all();

        return array_values(array_diff($this->select_superiors($group[(string) $me->job_level_code] ?? '', [(int) $me->id], $nodes, $holders), [$requester_nik]));
    }

    public function select_superiors(string $requester_group, array $seats, array $nodes, array $holders): array
    {
        if (! preg_match('/^[C-H]$/', $requester_group)) {
            return [];
        }
        $niks = [];
        foreach ($this->ancestor_ids($seats, $nodes) as $id) {
            foreach ($holders[$id] ?? [] as $holder) {
                $group = $holder['group'];
                if (preg_match('/^[C-H]$/', $group) && strcmp($group, $requester_group) > 0) {
                    $niks[] = (string) $holder['nik'];
                }
            }
        }

        return array_values(array_unique($niks));
    }

    private function ancestor_ids(array $seats, array $nodes): array
    {
        $visited = array_fill_keys($seats, true);
        $ancestors = [];
        foreach ($seats as $seat) {
            $parent = $nodes[$seat] ?? null;
            while ($parent && ! isset($visited[$parent])) {
                $visited[$parent] = true;
                $ancestors[] = $parent;
                $parent = $nodes[$parent] ?? null;
            }
        }

        return $ancestors;
    }
}

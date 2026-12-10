<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The organization structure (slots of the old tables, edited by hand in SO Setup) is checked against the employees of the new HRIS
 * (the user, 10-12-2026): the job title, department and status that New Employee, PCN and Termination keep up to date. The old
 * trn_riwayat_posisi is no longer written since the new HRIS, so it is not read here.
 */
class EmployeeSlotCheck
{
    private ?array $employees = null;

    private ?array $groups = null;

    private array $slots = [];

    /** the employee in the new HRIS: job title, department, level group, active; null when HRIS does not know the NIK */
    public function employee(?string $nik): ?array
    {
        if ($nik === null || $nik === '') {
            return null;
        }
        if ($this->employees === null) {
            $this->employees = DB::connection('hris')->table('employees')->get(['employee_no', 'job_title_code', 'department_code', 'job_level_code', 'employment_status'])
                ->mapWithKeys(fn ($e) => [(string) $e->employee_no => $e])->all();
        }
        $e = $this->employees[$nik] ?? null;
        if (! $e) {
            return null;
        }

        return ['job' => (string) $e->job_title_code, 'department' => (string) $e->department_code, 'group' => $this->group((string) $e->job_level_code),
            'active' => $e->employment_status === 'Active'];
    }

    /** an employee who has left (Inactive in HRIS) or whom HRIS does not know keeps the seat as a vacancy: "needs a replacement" */
    public function active(?string $nik): bool
    {
        return (bool) ($this->employee($nik)['active'] ?? false);
    }

    /** the warnings of an employee in a slot: another job title or department than in HRIS, another level group */
    public function warning($id_trn_posisi, ?string $slotGroup, ?string $nik): ?string
    {
        $e = $this->employee($nik);
        if (! $e) {
            return null;
        }
        $warning = [];
        $slot = $this->slot($id_trn_posisi);
        if ($slot === null || $slot['job'] !== $e['job'] || ($slot['department'] !== '' && $slot['department'] !== $e['department'])) {
            $warning[] = (count($warning) + 1).'. Jabatan tidak sesuai';
        }
        if ((string) $slotGroup !== (string) $e['group']) {
            $warning[] = (count($warning) + 1).'. Tingkat jabatan tidak sesuai';
        }

        return $warning ? implode("\n", $warning) : null;
    }

    /** the job title and department of an org position (trn_posisi) as the new HRIS knows it */
    private function slot($id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! array_key_exists((string) $id, $this->slots)) {
            $r = DB::connection('hris')->table('master_records')->where('collection', '/trn_posisi')->where('id', $id)->value('data');
            $d = $r ? (json_decode($r, true) ?: []) : null;
            $this->slots[(string) $id] = $d === null ? null : ['job' => (string) ($d['kode_posisi'] ?? ''), 'department' => (string) ($d['kode_department'] ?? '')];
        }

        return $this->slots[(string) $id];
    }

    private function group(string $level): ?string
    {
        if ($this->groups === null) {
            $this->groups = DB::connection('hris')->table('master_records')->where('collection', '/tingkat_jabatan')->get(['record_key', 'data'])
                ->mapWithKeys(fn ($r) => [(string) $r->record_key => (json_decode($r->data, true) ?: [])['kode_jl_group'] ?? null])->all();
        }

        return $this->groups[$level] ?? null;
    }
}

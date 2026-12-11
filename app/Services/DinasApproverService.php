<?php

namespace App\Services;

use App\Models\Compat\BiodataModel;

class DinasApproverService
{
    /**
     * Superior 1 approves; if there is none, or it is the requester, superior 2 does. Neither usable means refusal.
     */
    public function resolve(string $target_nik, string $requester_nik): string
    {
        $employee = BiodataModel::where('nik', $target_nik)->first();

        return $this->choose($employee?->nik_superior_01, $employee?->nik_superior_02, $requester_nik);
    }

    public function choose(?string $first, ?string $second, string $requester_nik): string
    {
        foreach ([$first, $second] as $superior) {
            $superior = trim((string) $superior);
            if ($superior !== '' && $superior !== $requester_nik) {
                return $superior;
            }
        }

        throw DinasRefusal::key('employee_superior_missing');
    }

    /**
     * Who approves anything after the trip is created (cancellation, reschedule, re-approval): the requester's superior.
     * Null means the requester has none.
     */
    public function requester_superior(?BiodataModel $requester): ?string
    {
        $superior = trim((string) ($requester?->nik_superior_01 ?: $requester?->nik_superior_02));

        return $superior !== '' ? $superior : null;
    }

    /**
     * The approver of a trip. A guest trip (employee_travels = 0) is approved by the requester's superior, because nik there is
     * only the sponsor. Every other trip is approved by the superior of nik, the traveller.
     */
    public function resolve_for_trip(int $employee_travels, string $nik, string $requester_nik): string
    {
        return $this->resolve($employee_travels === 0 ? $requester_nik : $nik, $requester_nik);
    }
}

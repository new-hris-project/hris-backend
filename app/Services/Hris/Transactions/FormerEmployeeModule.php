<?php

namespace App\Services\Hris\Transactions;

/**
 * Mantan Pegawai (the user, 12-12-2026): a payment to an employee who left before the tax period (bonus, tantiem, jasa produksi,
 * or any other right the company chooses to pay this way). PMK 168/2023 Pasal 16(6): PPh 21 = Pasal 17 x the bruto of the tax
 * period, without PTKP or job cost; the slip is a BP 21 of that period and the 1721-A1 of the employee does not change. The tax is
 * not kept: it is worked out from the posted entries of the period (PayrollData::formerTax), so it is always the same.
 */
class FormerEmployeeModule extends Module
{
    public function problems(array $data, object $employee, ?int $id): array
    {
        $p = (string) ($data['periode'] ?? '');
        if (! preg_match('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/', $p)) {
            return ['periode' => 'Tax period: a month as YYYY-MM.'];
        }
        $resign = (string) ($employee->resign_date ?? '');
        if ($resign === '' || $resign >= $p.'-01') {
            return ['employee_no' => $resign === '' ? 'Mantan Pegawai is only for an employee who left. This employee has no resign date.'
                : 'Mantan Pegawai is for a payment after the resign month: this employee left on '.date('d-m-Y', strtotime($resign)).'.'];
        }
        $item = $this->master('/komponen_gaji', (string) $data['kode_komponen_gaji']) ?? [];
        if (($item['iod'] ?? '') === 'Deduction' || (string) ($item['sistem'] ?? '') !== '') {
            return ['kode_komponen_gaji' => 'Choose an income item that is not calculated by another module.'];
        }

        return [];
    }
}

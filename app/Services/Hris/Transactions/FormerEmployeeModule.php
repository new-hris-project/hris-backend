<?php

namespace App\Services\Hris\Transactions;

/**
 * Mantan Pegawai (the user, 12-12-2026): a payment to an employee who left before the tax period (bonus, tantiem, jasa produksi,
 * or any other right the company chooses to pay this way). PMK 168/2023 Pasal 16(6): PPh 21 = Pasal 17 x the bruto of the tax
 * period, without PTKP or job cost; the slip is a BP 21 of that period and the 1721-A1 of the employee does not change. The tax is
 * not kept: it is worked out from the posted entries of the period (PayrollData::formerTax), so it is always the same.
 * Findings A4-23/A4-24 (17-12-2026): the Tax Object Code is filled by the server (the Coretax code of a former employee) and the
 * salary item is no longer asked.
 */
class FormerEmployeeModule extends Module
{
    /** The Coretax tax object of a payment to a former employee (BP 21). */
    public const OBJECT_CODE = '21-100-11';

    public const OBJECT_NAME = 'Mantan Pegawai yang menerima jasa produksi, tantiem, bonus, atau imbalan lain';

    /** The tax object is not typed: the server fills it in (finding A4-23). */
    public function prepare(array $data, ?object $employee = null): array
    {
        return array_merge($data, ['kode_objek' => self::OBJECT_CODE]);
    }

    public function onSave(array $in): array
    {
        $in['kode_objek'] = self::OBJECT_CODE;

        return $in;
    }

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
        // the salary item is optional since finding A4-24 (older entries have one)
        $code = (string) ($data['kode_komponen_gaji'] ?? '');
        $item = $code === '' ? [] : ($this->master('/komponen_gaji', $code) ?? []);
        if ($code !== '' && (($item['iod'] ?? '') === 'Deduction' || (string) ($item['sistem'] ?? '') !== '')) {
            return ['kode_komponen_gaji' => 'Choose an income item that is not calculated by another module.'];
        }

        return [];
    }
}

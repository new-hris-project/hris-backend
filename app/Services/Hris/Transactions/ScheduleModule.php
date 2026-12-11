<?php

namespace App\Services\Hris\Transactions;

/** Salary by Schedule: an item that is paid every N months. The performance allowance (TP) is only for foreign workers. */
class ScheduleModule extends Module
{
    public function problems(array $data, object $employee, ?int $id): array
    {
        $code = $data['kode_komponen_gaji'];
        $item = $this->master('/komponen_gaji', $code) ?? [];
        if ($code === $this->policies->value('pay', 'tp_code')) {
            return $employee->is_foreign_worker ? [] : ['kode_komponen_gaji' => "$code through Salary by Schedule is only for foreign workers. Use Individual Salary Changes."];
        }
        $problem = match (true) {
            ($item['sistem'] ?? '') !== '' || ($item['metode'] ?? '') === 'System' => 'This item is calculated by the system.',
            in_array($code, config('hris.basic_items'), true) => 'The basic salary is set through Individual Salary Changes.',
            ($item['metode'] ?? '') === 'Individual' || $code === $this->policies->value('pay', 'ik_code') => 'This is an Individual item. Use Individual Salary Changes.',
            ($item['metode'] ?? '') === 'Items by Criteria' => 'This is an item by criteria. Use Salary by Criteria.',
            // only items with method Items by Schedule (UAT 11-12-2026: Editable and other items were offered)
            ($item['metode'] ?? '') !== 'Items by Schedule' => 'Only salary items with method Items by Schedule can be used here.',
            // an item whose Salary by Criteria is paid by schedule (criteria and interval, e.g. I63) gets its schedules from the
            // PCN and the new employee; it is not added by hand (UAT 11-12-2026)
            self::byCriteria($this->master('/kriteria_gaji', $code) ?? [], $data['tanggal_awal']) => 'This item is paid by schedule from its Salary by Criteria (criteria and interval): HRIS makes the schedule from the PCN or the new employee. Change the criteria or the interval in Salary by Criteria.',
            default => null,
        };

        return $problem ? ['kode_komponen_gaji' => $problem] : [];
    }

    /** Salary by Criteria of the item in force on $date says Paid by Salary by Schedule = Yes. */
    private static function byCriteria(array $h, string $date): bool
    {
        return ($h['jadwal'] ?? '') === 'Yes' && ($h['start_date'] ?? '') !== '' && $h['start_date'] <= $date
            && (($h['end_date'] ?? '') === '' || $h['end_date'] >= $date);
    }

    public function blocked(object $row, array $data): ?string
    {
        return $this->paid((int) $row->employee_id, $data['tanggal_awal'], $data['tanggal_akhir']);
    }
}

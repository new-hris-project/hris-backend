<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\LeaveService;
use App\Services\Hris\Payroll\Rules;

/** Leave and absence. Annual leave comes only from ESS (EssLeavePull), which already used the ESS balance. */
class LeaveModule extends Module
{
    /** true while HRIS takes leave approved in ESS: ESS already checked the notice and its own balance (the user, 04-12-2026) */
    public static bool $checked = false;

    public function prepare(array $data, ?object $employee = null): array
    {
        $data['hari'] = $data['hari'] === '' ? 'Full Day' : $data['hari'];
        $short = in_array($data['jenis'], ['Late Present', 'Leaving Early'], true);
        $data['akhir'] = $short ? $data['mulai'] : $data['akhir'];
        // a long range is refused in problems(), so it is not counted day by day
        $days = $short || Rules::days($data['mulai'], $data['akhir']) > 366 ? 0 : app(LeaveService::class)->workDays($data['mulai'], $data['akhir']);
        $half = $data['jenis'] === LeaveService::ANNUAL && $data['hari'] !== 'Full Day';
        $data['jumlah'] = $half ? (string) ($days / 2) : (string) $days;

        return $data;
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        $out = [];
        if (Rules::days($data['mulai'], $data['akhir']) > 366) {
            $out['akhir'] = 'Use at most one year.';
        }
        if (! self::$checked && $this->policies->value('lv', 'half') !== 'Yes' && $data['hari'] !== 'Full Day') {
            $out['hari'] = 'Half-day leave is not allowed (Leave Policy).';
        }
        if ($data['jenis'] !== LeaveService::ANNUAL || $out || self::$checked) {
            return $out;
        }
        // the balance is that of ESS (the user, 11-12-2026): annual leave is asked with New Leave / Absence, which runs the ESS
        // request (its balance, its notice, the leader's approval) and comes back here when approved
        $out['jenis'] = 'Annual leave uses the balance in ESS: ask for it with New Leave / Absence.';

        return $out;
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        if ($data['jenis'] !== LeaveService::ANNUAL || bccomp($data['jumlah'], '0', 2) === 0) {
            return [];
        }

        return ['entry' => app(LeaveService::class)->add($user, $employee->id, (int) substr($data['mulai'], 0, 4), 'Taken', bcmul($data['jumlah'], '-1', 2),
            ['date_from' => $data['mulai'], 'date_to' => $data['akhir'], 'source_transaction_id' => $row->id])];
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        if (isset($undo['entry'])) {
            app(LeaveService::class)->reverse($user, $undo['entry']);
        }
    }
}

<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Salary decision (SK): the basic salary and the individual salary items. Posting puts the amounts in force from the
 * effective date (see SalaryService) and does not change the employee, so unposting has nothing to put back.
 */
class SalaryDecisionModule extends Module
{
    public function problems(array $data, object $employee, ?int $id): array
    {
        $items = self::items($data);
        if ($data['upah_baru'] === '' && ! $items && $data['salary_tpl'] === '') {
            return ['sk_items' => 'Nothing changes: fill the basic salary, the template or at least one salary item.'];
        }
        if ($data['tanggal_efektif'] < $employee->join_date) {
            return ['tanggal_efektif' => 'The effective date is before the join date.'];
        }
        $bad = [];
        foreach (array_keys($items) as $code) {
            $problem = $this->itemProblem((string) $code, $data['tanggal_efektif']);
            if ($problem !== null) {
                $bad[] = "$code $problem";
            }
        }

        return $bad ? ['sk_items' => implode('; ', $bad).'.'] : [];
    }

    public function notDue(array $data): ?string
    {
        return $this->notBefore($data['tanggal_efektif'], 'salary decision');
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        if ($data['salary_tpl'] !== '') {
            $db = DB::connection('hris')->table('employee_assignments');
            $values = ['code' => $data['salary_tpl'], 'effective_from' => $data['tanggal_efektif'], 'is_active' => true];
            $old = (clone $db)->where('source_transaction_id', $row->id)->where('type', 'SALARY_TEMPLATE')->lockForUpdate()->first(['id', 'version']);
            if ($old) {
                (clone $db)->where('id', $old->id)->update($values + ['version' => $old->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            } else {
                $db->insert($values + ['employee_id' => $employee->id, 'type' => 'SALARY_TEMPLATE', 'source_transaction_id' => $row->id, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
            }
        }

        return [];
    }

    public function blocked(object $row, array $data): ?string
    {
        // the opening salary comes from the import
        if ($row->legacy_table !== null) {
            return 'This is opening salary data. Change it with a new salary decision.';
        }

        return $this->paid((int) $row->employee_id, $data['tanggal_efektif']);
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        DB::connection('hris')->table('employee_assignments')->where('source_transaction_id', $row->id)->where('type', 'SALARY_TEMPLATE')
            ->update(['is_active' => false, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
    }

    /** One line per amount, with the amount that was in force before the effective date. */
    public function lines(int $id, array $data, int $employeeId): array
    {
        $vault = app(SalaryVault::class);
        $before = app(SalaryService::class)->at($employeeId, $data['tanggal_efektif'], $id);
        $seal = fn (string $column, ?string $v) => $vault->seal(SalaryVault::purpose('transaction_lines.'.$column, $employeeId), $v);
        $rows = [];
        $add = function (string $code, string $amount, ?string $old) use (&$rows, $seal) {
            $rows[] = ['item_code' => $code, 'amount_encrypted' => $seal('amount', $amount), 'previous_amount_encrypted' => $seal('previous_amount', $old)];
        };
        if ($data['upah_baru'] !== '') {
            $add(config('hris.basic_items')[0], $data['upah_baru'], $before['basic']);
        }
        foreach (self::items($data) as $code => $amount) {
            $add((string) $code, $amount, $before['items'][$code] ?? null);
        }

        return $rows;
    }

    /** @return array<string, string> code => amount */
    private static function items(array $data): array
    {
        return $data['sk_items'] === '' ? [] : json_decode($data['sk_items'], true, 4, JSON_THROW_ON_ERROR);
    }

    /** Salary by Criteria of $code in force on $date says Paid from Salary Decision = Yes. */
    private function criteriaFromDecision(string $code, string $date): bool
    {
        foreach (app(\App\Services\Hris\Payroll\PayrollData::class)->load([], substr($date, 0, 4))->criteria(substr($date, 0, 7)) as $h) {
            if ($h['code'] === $code && $h['sk']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Individual items, the performance allowance items of Payroll Policy and the items by criteria paid from the salary
     * decision (Salary by Criteria: Paid from Salary Decision = Yes, not by schedule) can be changed here (UAT 11-12-2026).
     */
    public function itemProblem(string $code, string $date): ?string
    {
        $master = DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', $code)->first(['record_key', 'status', 'data']);
        if (! $master || $master->status !== 'Active' || $master->record_key !== $code) {
            return 'is not an active salary item';
        }
        if (in_array($code, config('hris.basic_items'), true)) {
            return 'is the basic salary, which has its own field';
        }
        $allowance = in_array($code, [$this->policies->value('pay', 'tp_code'), $this->policies->value('pay', 'ik_code')], true);
        $item = json_decode($master->data, true) ?: [];
        if (! $allowance && (strcasecmp((string) ($item['metode'] ?? ''), 'Individual') !== 0 || ($item['sistem'] ?? '') !== '')
            && ! $this->criteriaFromDecision($code, $date)) {
            return 'is not an Individual item or an item by criteria paid from the salary decision';
        }

        return null;
    }
}

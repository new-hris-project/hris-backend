<?php

namespace App\Services\Hris;

use Generator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Finds every place in the database that holds encrypted salary amounts. A new place must be added here. */
class SalaryStore
{
    /** table => [encrypted columns, JSON columns] */
    private const PLACES = [
        'employees' => [['base_salary_encrypted'], ['data']],
        'transactions' => [[], ['data', 'snapshot', 'undo_data']],
        'transaction_lines' => [['amount_encrypted', 'previous_amount_encrypted', 'rate_encrypted'], ['data']],
        'employee_assignments' => [[], ['data']],
        'employee_loans' => [['principal_amount_encrypted', 'installment_amount_encrypted', 'eliminated_amount_encrypted'], []],
        'employee_loan_changes' => [['amount_encrypted'], []],
        'master_records' => [[], ['data']],
        'audit_logs' => [[], ['before_value', 'after_value']],
        'uat_records' => [['payload_encrypted'], []],
        'payroll_runs' => [['settings_encrypted'], []],
        'payroll_results' => [['totals_encrypted'], []],
        'payroll_result_lines' => [['amount_encrypted'], []],
        'payroll_payments' => [['amount_encrypted'], []],
        'statutory_payments' => [['amounts_encrypted'], []],
        'module_records' => [['private_encrypted'], []],
        'attachments' => [['file_name_encrypted'], []],
        'medical_balances' => [['limit_encrypted'], []],
        'form_drafts' => [['data_encrypted'], []],
        // the key of two-step sign-in (the user, 04-12-2026)
        'users' => [['totp_secret_encrypted'], []],
        // daily wages of Time Management and the old payslips 2018-2025 (found 12-12-2026: a new key would have left them unreadable)
        'daily_wage_results' => [['amount_encrypted', 'rate_encrypted'], []],
        'payslip_archives' => [['totals_encrypted', 'lines_encrypted'], []],
    ];

    /** encrypted with the data key of personal data, not with the salary key */
    private const DATA_KEY = ['personal_data_changes.changes_encrypted', 'webhook_subscriptions.secret_encrypted'];

    public function __construct(private SalaryVault $vault)
    {
    }

    /** @return Generator<array{table:string, id:int, owner:string, column:string, json:bool, purpose:string, value:string}> */
    public function all(Connection $db): Generator
    {
        $this->allKnown($db);
        foreach (self::PLACES as $table => [$sealed, $json]) {
            $q = $db->table($table)->select([$table.'.id', ...array_map(fn ($c) => "$table.$c", [...$sealed, ...$json])])->orderBy($table.'.id');
            match ($table) {
                'employees' => $q->selectRaw('employees.id AS owner'),
                'transactions', 'employee_assignments', 'employee_loans', 'medical_balances' => $q->addSelect("$table.employee_id AS owner"),
                'transaction_lines' => $q->join('transactions', 'transactions.id', '=', 'transaction_lines.transaction_id')->selectRaw('COALESCE(transaction_lines.employee_id, transactions.employee_id) AS owner'),
                'employee_loan_changes' => $q->join('employee_loans', 'employee_loans.id', '=', 'employee_loan_changes.loan_id')->addSelect('employee_loans.employee_id AS owner'),
                'master_records' => $q->whereIn('collection', array_keys(config('hris.salary_masters')))->selectRaw("CONCAT(collection, '|', record_key) AS owner"),
                'payroll_runs' => $q->selectRaw("CONCAT(type, '|', code, '|', period) AS owner"),
                'payroll_results' => $q->addSelect('payroll_results.employee_id AS owner'),
                'payroll_result_lines', 'payroll_payments' => $q->join('payroll_results', 'payroll_results.id', '=', $table.'.result_id')->addSelect('payroll_results.employee_id AS owner'),
                'statutory_payments' => $q->selectRaw("CONCAT(type, '|', period, '|', registration_code) AS owner"),
                'module_records' => $q->selectRaw("CONCAT(collection, '|', record_key) AS owner"),
                'attachments' => $q->selectRaw('storage_key AS owner'),
                'form_drafts' => $q->selectRaw('route AS owner'),
                'users', 'payslip_archives' => $q->selectRaw("$table.id AS owner"),
                'daily_wage_results' => $q->addSelect('daily_wage_results.employee_id AS owner'),
                'uat_records' => $q->selectRaw("CONCAT(collection, '|', part) AS owner"),
                'audit_logs' => $q->selectRaw("CONCAT(COALESCE(route, ''), '|', COALESCE(record, '')) AS owner"),
            };
            foreach ($q->get() as $row) {
                foreach ([...$sealed, ...$json] as $c) {
                    if ($row->{$c} !== null) {
                        yield ['table' => $table, 'id' => (int) $row->id, 'owner' => (string) $row->owner, 'column' => $c, 'json' => in_array($c, $json, true),
                            'purpose' => SalaryVault::purpose(match ($table) {
                                'audit_logs' => 'audit',
                                // DailyWages seals with the full column name
                                'daily_wage_results' => "$table.$c",
                                default => "$table.".preg_replace('/_encrypted$/', '', $c),
                            }, (string) $row->owner),
                            'value' => $row->{$c}];
                    }
                }
            }
        }
    }

    /** Opens every amount. @return int the number of places that were opened */
    public function check(Connection $db): int
    {
        $n = 0;
        foreach ($this->all($db) as $x) {
            $x['json'] ? $this->vault->openJson($this->decode($x['value']), $x['purpose']) : $this->vault->open($x['purpose'], $x['value']);
            $n++;
        }

        return $n;
    }

    /** Seals everything with the newest key, except the audit, which never changes. All or nothing. */
    public function reseal(): int
    {
        // the application account cannot change the history of the loans, so this runs with the owner account
        $db = DB::connection('hris_owner');

        return $db->transaction(function () use ($db) {
            $n = 0;
            $list = [];
            foreach (array_keys(self::PLACES) as $table) {
                // nobody changes an amount until all of them are sealed again
                $db->table($table)->orderBy('id')->lockForUpdate()->pluck('id');
            }
            foreach ($this->all($db) as $x) {
                if ($x['table'] === 'audit_logs') {
                    continue;
                }
                $old = $x['json'] ? $this->decode($x['value']) : null;
                $new = $x['json'] ? $this->vault->resealJson($old, $x['purpose']) : $this->vault->seal($x['purpose'], $this->vault->open($x['purpose'], $x['value']));
                if ($x['json']) {
                    if ($new === $old) {
                        continue;
                    }
                    $new = json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                }
                $list[] = [$x['table'], $x['id'], $x['column'], $new];
            }
            foreach ($list as [$table, $id, $column, $new]) {
                $db->table($table)->where('id', $id)->update([$column => $new]);
                $n++;
            }
            $this->check($db);

            return $n;
        });
    }

    private function decode(string $json): array
    {
        return (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** A new encrypted column that is not in PLACES would be forgotten when the key changes. */
    private function allKnown(Connection $db): void
    {
        // the identity and bank numbers have their own key and always have a _last4 column
        $found = $db->select("SELECT c.TABLE_NAME t, c.COLUMN_NAME c FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME LIKE '%\\_encrypted'
            AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS x WHERE x.TABLE_SCHEMA = DATABASE() AND x.TABLE_NAME = c.TABLE_NAME AND x.COLUMN_NAME = REPLACE(c.COLUMN_NAME, '_encrypted', '_last4'))");
        foreach ($found as $f) {
            if (! in_array($f->c, self::PLACES[$f->t][0] ?? [], true) && ! in_array($f->t.'.'.$f->c, self::DATA_KEY, true)) {
                throw new RuntimeException("SalaryStore does not know {$f->t}.{$f->c}.");
            }
        }
    }
}

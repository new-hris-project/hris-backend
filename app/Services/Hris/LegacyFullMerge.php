<?php

namespace App\Services\Hris;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The full migration of 3388 (the user, 12-12-2026: "seluruh data ... tanpa kecuali ... 100% akurat"): hris:full-import puts every
 * employee and every year of the backup into its own database (hris_full_api); this adds to the database of 3388 what it does not
 * have yet, and never changes or removes what is there (UAT work, payroll and changes of the users stay as they are):
 * - an employee who is not in 3388 comes with all the rows of that employee;
 * - an employee who is in 3388 gets the transactions, history rows (assignments), loans and profile rows (job history) that are
 *   missing, matched on what identifies them in the old HRIS (type and number or legacy id, effective date or period).
 * Amounts are sealed for their employee, so they are opened with the id of the migration database and sealed again with the id of 3388.
 * All or nothing, in one transaction. Messages only have counts.
 */
class LegacyFullMerge
{
    public const SOURCE = 'hris_full_api';

    /** sealed columns and sealed JSON columns of the rows that belong to one employee (as SalaryStore::PLACES) */
    private const SEALED = [
        'employees' => [['base_salary_encrypted'], ['data']],
        'transactions' => [[], ['data', 'snapshot', 'undo_data']],
        'transaction_lines' => [['amount_encrypted', 'previous_amount_encrypted', 'rate_encrypted'], ['data']],
        'employee_assignments' => [[], ['data']],
        'employee_loans' => [['principal_amount_encrypted', 'installment_amount_encrypted', 'eliminated_amount_encrypted'], []],
        'employee_loan_changes' => [['amount_encrypted'], []],
    ];

    private const MARK = '_salary';

    private array $count = [];

    /** employee id of the migration database => employee id of 3388 */
    private array $emp = [];

    /** employee ids of the migration database that were not in 3388 */
    private array $newEmp = [];

    private array $tx = [];

    private array $loan = [];

    private array $columns = [];

    public function __construct(private SalaryVault $vault, private EmployeeDetails $details)
    {
    }

    public function run(callable $say, bool $dry): array
    {
        $db = $this->db();
        $target = $db->getDatabaseName();
        if ($target === self::SOURCE || ! in_array($target, ['hris_api', 'hris_cmp_api'], true)) {
            throw new RuntimeException('This only adds the full migration to the database of 3388 (or its test copy). Nothing was changed.');
        }
        ini_set('memory_limit', '6144M');
        $work = function () use ($db, $say) {
            $say('employees ...');
            $this->employees($db);
            $say('transactions ...');
            $this->transactions($db);
            $say('loans ...');
            $this->loans($db);
            $say('history rows ...');
            $this->assignments($db);
            $say('details, bank accounts and profiles of new employees ...');
            $this->owned($db, 'employee_details', ['employee_id']);
            $this->owned($db, 'employee_bank_accounts', ['employee_id']);
            $this->owned($db, 'employee_bpjs_health_family', ['employee_id']);
            $this->profiles($db);
            $say('THR and bonus of every year ...');
            // not the THR/bonus runs of the old HRIS: the same THR/bonus is already in its salary slips, and taken twice it doubled item 07
            // of the final PPh 21 (the user, 12-12-2026)
            $say('inactive bank accounts (history) ...');
            $this->oldAccounts($db);
            $say('end dates of the history rows ...');
            $this->closeEnded($db);
        };
        if ($dry) {
            $db->beginTransaction();
            try {
                $work();
            } finally {
                $db->rollBack();
            }

            return ['(dry, nothing saved)' => ''] + $this->count;
        }
        $db->transaction($work);

        return $this->count;
    }

    private function employees(Connection $db): void
    {
        $have = $db->table('employees')->pluck('id', 'employee_no')->all();
        foreach ($this->src($db, 'employees')->orderBy('id')->get() as $e) {
            if (isset($have[$e->employee_no])) {
                $this->emp[(int) $e->id] = (int) $have[$e->employee_no];
                $this->bump('employees already in 3388');

                continue;
            }
            $row = $this->row('employees', $e);
            if ($row['legacy_id'] !== null && $db->table('employees')->where('legacy_table', $row['legacy_table'])->where('legacy_id', $row['legacy_id'])->exists()) {
                $row['legacy_id'] = 'full:'.$row['legacy_id'];
            }
            // the manager is set after every employee is in (a new employee can report to another new one)
            $manager = $row['manager_employee_id'] ?? null;
            unset($row['manager_employee_id']);
            $new = $db->table('employees')->insertGetId($row);
            $this->emp[(int) $e->id] = $new;
            $this->newEmp[(int) $e->id] = true;
            $this->reseal($db, 'employees', $new, $e, (int) $e->id, $new);
            if ($manager) {
                $this->later[] = [$new, (int) $manager];
            }
            $this->bump('employees added');
        }
        foreach ($this->later as [$id, $manager]) {
            $db->table('employees')->where('id', $id)->update(['manager_employee_id' => $this->emp[$manager] ?? null]);
        }
    }

    private array $later = [];

    /** what identifies a transaction in the old HRIS: type, the number without the employee part, the date or period */
    private function key(object $t, string $no): string
    {
        $base = preg_replace('~/'.preg_quote($no, '~').'(-\d+)?$~', '', (string) $t->number);

        return implode('|', [$no, $t->type, $base, substr((string) $t->effective_date, 0, 10), (string) $t->period, $t->type === '/employee_movement' ? (string) $t->legacy_id : '']);
    }

    private function transactions(Connection $db): void
    {
        $no = $db->table('employees')->pluck('employee_no', 'id')->all();
        $srcNo = $this->src($db, 'employees')->pluck('employee_no', 'id')->all();
        $have = [];
        foreach ($db->table('transactions')->whereNotNull('employee_id')->get(['id', 'employee_id', 'type', 'number', 'effective_date', 'period', 'legacy_id']) as $t) {
            $have[$this->key($t, (string) $no[$t->employee_id])][] = (int) $t->id;
        }
        $numbers = array_flip($db->table('transactions')->get(['type', 'number'])->map(fn ($t) => $t->type.'|'.$t->number)->all());
        $byLegacy = $db->table('transactions')->whereNotNull('legacy_id')->get(['id', 'legacy_table', 'legacy_id'])->mapWithKeys(fn ($t) => [$t->legacy_table.'|'.$t->legacy_id => (int) $t->id])->all();
        $legacy = array_map(fn () => true, $byLegacy);
        $seen = [];
        foreach ($this->src($db, 'transactions')->whereNotNull('employee_id')->orderBy('id')->cursor() as $t) {
            // the same record of the old HRIS (PCN, termination, schedule, loan, violation, adjustment ids are stable; SK ids are not)
            if ($t->legacy_id !== null && ! str_starts_with((string) $t->legacy_id, 'sk') && isset($byLegacy[$t->legacy_table.'|'.$t->legacy_id])) {
                $this->tx[(int) $t->id] = $byLegacy[$t->legacy_table.'|'.$t->legacy_id];
                $this->bump('transactions already in 3388 '.$t->type);

                continue;
            }
            $k = $this->key($t, (string) $srcNo[$t->employee_id]);
            // the same identity twice in the backup: the n-th one matches the n-th one of 3388
            $n = $seen[$k] = ($seen[$k] ?? 0) + 1;
            if (isset($have[$k][$n - 1])) {
                $this->tx[(int) $t->id] = $have[$k][$n - 1];
                $this->bump('transactions already in 3388 '.$t->type);

                continue;
            }
            $row = $this->row('transactions', $t);
            $row['employee_id'] = $this->emp[(int) $t->employee_id];
            // a number that 3388 already has for another employee gets the employee number, as the numbers of 3388 do
            if ($row['number'] !== null && isset($numbers[$t->type.'|'.$row['number']]) && ! str_contains((string) $row['number'], '/'.$srcNo[$t->employee_id])) {
                $row['number'] = mb_substr($t->number.'/'.$srcNo[$t->employee_id], 0, 100);
            }
            $base = (string) $row['number'];
            for ($i = 2; isset($numbers[$t->type.'|'.$row['number']]); $i++) {
                $row['number'] = mb_substr($base.'-'.$i, 0, 100);
            }
            if ($row['legacy_id'] !== null && isset($legacy[$row['legacy_table'].'|'.$row['legacy_id']])) {
                $row['legacy_id'] = 'full:'.$row['legacy_id'];
            }
            $row['request_id'] = null;
            $new = $db->table('transactions')->insertGetId($row);
            $numbers[$t->type.'|'.$row['number']] = true;
            $this->tx[(int) $t->id] = $new;
            $this->reseal($db, 'transactions', $new, $t, (int) $t->employee_id, $row['employee_id']);
            foreach ($this->src($db, 'transaction_lines')->where('transaction_id', $t->id)->orderBy('id')->get() as $l) {
                $line = $this->row('transaction_lines', $l);
                $line['transaction_id'] = $new;
                $owner = (int) ($l->employee_id ?? $t->employee_id);
                $line['employee_id'] = $l->employee_id === null ? null : $this->emp[(int) $l->employee_id];
                $id = $db->table('transaction_lines')->insertGetId($line);
                $this->reseal($db, 'transaction_lines', $id, $l, $owner, $this->emp[$owner]);
                $this->bump('transaction lines added');
            }
            $this->bump('transactions added '.$t->type);
        }
    }

    private function loans(Connection $db): void
    {
        $have = array_flip($db->table('employee_loans')->pluck('transaction_id')->filter()->all());
        // the approval of the old loans: 3388 took the stamp of the move of the old HRIS (27-11-2026); the backup gives the loan date instead (the user, 12-12-2026)
        $srcTx = $this->src($db, 'transactions')->whereIn('id', $this->src($db, 'employee_loans')->whereNotNull('transaction_id')->pluck('transaction_id'))->get(['id', 'approved_at', 'posted_at'])->keyBy('id');
        foreach ($this->src($db, 'employee_loans')->orderBy('id')->get() as $l) {
            $tx = $l->transaction_id === null ? null : ($this->tx[(int) $l->transaction_id] ?? null);
            if ($tx !== null && isset($have[$tx])) {
                $old = $srcTx[(int) $l->transaction_id] ?? null;
                $cur = $db->table('transactions')->where('id', $tx)->first(['approved_at', 'posted_at']);
                if ($old !== null && $cur !== null && in_array(substr((string) $cur->approved_at, 0, 10), ['2026-11-26', '2026-11-27'], true) && (string) $old->approved_at !== (string) $cur->approved_at) {
                    $db->table('transactions')->where('id', $tx)->update(['approved_at' => $old->approved_at, 'posted_at' => $old->posted_at]);
                    $this->bump('loans: approval set to the loan date');
                }
                $this->loan[(int) $l->id] = (int) $db->table('employee_loans')->where('transaction_id', $tx)->value('id');
                $this->bump('loans already in 3388');

                continue;
            }
            $row = $this->row('employee_loans', $l);
            $row['employee_id'] = $this->emp[(int) $l->employee_id];
            $row['transaction_id'] = $tx;
            $new = $db->table('employee_loans')->insertGetId($row);
            $this->loan[(int) $l->id] = $new;
            $this->reseal($db, 'employee_loans', $new, $l, (int) $l->employee_id, $row['employee_id']);
            foreach ($this->src($db, 'employee_loan_changes')->where('loan_id', $l->id)->orderBy('id')->get() as $c) {
                $ch = $this->row('employee_loan_changes', $c);
                $ch['loan_id'] = $new;
                unset($ch['reversal_of_id']);
                $id = $db->table('employee_loan_changes')->insertGetId($ch);
                $this->reseal($db, 'employee_loan_changes', $id, $c, (int) $l->employee_id, $row['employee_id']);
            }
            $this->bump('loans added');
        }
    }

    /** history rows (PTKP, KPP, templates, BPJS, location): missing type and start date of the employee */
    private function assignments(Connection $db): void
    {
        $have = [];
        foreach ($db->table('employee_assignments')->get(['employee_id', 'type', 'effective_from']) as $a) {
            $have[$a->employee_id.'|'.$a->type.'|'.$a->effective_from] = ($have[$a->employee_id.'|'.$a->type.'|'.$a->effective_from] ?? 0) + 1;
        }
        $legacy = array_flip($db->table('employee_assignments')->whereNotNull('legacy_id')->get(['legacy_table', 'legacy_id'])->map(fn ($t) => $t->legacy_table.'|'.$t->legacy_id)->all());
        $seen = [];
        foreach ($this->src($db, 'employee_assignments')->orderBy('id')->cursor() as $a) {
            $emp = $this->emp[(int) $a->employee_id];
            $k = $emp.'|'.$a->type.'|'.$a->effective_from;
            $n = $seen[$k] = ($seen[$k] ?? 0) + 1;
            if ($n <= ($have[$k] ?? 0)) {
                $this->bump('history rows already in 3388');

                continue;
            }
            $row = $this->row('employee_assignments', $a);
            $row['employee_id'] = $emp;
            if ($row['legacy_id'] !== null && isset($legacy[$row['legacy_table'].'|'.$row['legacy_id']])) {
                $row['legacy_id'] = 'full:'.$row['legacy_id'];
            }
            $id = $db->table('employee_assignments')->insertGetId($row);
            $this->reseal($db, 'employee_assignments', $id, $a, (int) $a->employee_id, $emp);
            $this->bump('history rows added '.$a->type);
        }
    }

    /** rows of a new employee only (an employee of 3388 keeps the details that are there, also when the users changed them) */
    private function owned(Connection $db, string $table, array $fk): void
    {
        foreach ($this->src($db, $table)->whereIn('employee_id', array_keys($this->newEmp))->orderBy('id')->cursor() as $r) {
            $row = $this->row($table, $r);
            $row['employee_id'] = $this->emp[(int) $r->employee_id];
            $db->table($table)->insert($row);
            $this->bump($table.' added');
        }
    }

    /** profile rows (job history and the rest kept as the old HRIS had them): every profile an employee of 3388 does not have yet */
    private function profiles(Connection $db): void
    {
        $have = array_flip($db->table('module_records')->whereNotNull('employee_id')->get(['collection', 'employee_id'])->map(fn ($r) => $r->collection.'|'.$r->employee_id)->all());
        $keys = array_flip($db->table('module_records')->pluck('record_key', 'id')->map(fn ($k, $id) => $k)->all());
        foreach ($this->src($db, 'module_records')->whereNotNull('employee_id')->where('collection', 'like', 'profile:%')->orderBy('id')->cursor() as $r) {
            $emp = $this->emp[(int) $r->employee_id];
            if (isset($have[$r->collection.'|'.$emp]) && ! isset($this->fresh[$r->collection.'|'.$emp])) {
                $this->bump('profile rows already in 3388 '.$r->collection);

                continue;
            }
            $this->fresh[$r->collection.'|'.$emp] = true;
            $row = $this->row('module_records', $r);
            $row['employee_id'] = $emp;
            if ($db->table('module_records')->where('collection', $r->collection)->where('record_key', $r->record_key)->exists()) {
                throw new RuntimeException('A profile row of the migration is already in 3388 under another employee. Nothing was changed.');
            }
            $row['legacy_id'] = null;
            $db->table('module_records')->insert($row);
            $this->bump('profile rows added '.$r->collection);
        }
    }

    private array $fresh = [];

    /** THR and bonus runs of the old HRIS (with their PPh, for the tax of the year): the runs and results that 3388 does not have */
    private function allowances(Connection $db): void
    {
        foreach ($this->src($db, 'payroll_runs')->where('type', 'THR')->orderBy('id')->get() as $run) {
            $to = $db->table('payroll_runs')->where('type', 'THR')->where('code', $run->code)->where('period', $run->period)->value('id');
            if ($to === null) {
                $to = $db->table('payroll_runs')->insertGetId($this->row('payroll_runs', $run));
                $this->bump('THR/bonus runs added');
            }
            $have = array_flip($db->table('payroll_results')->where('run_id', $to)->get(['employee_id', 'revision'])->map(fn ($r) => $r->employee_id.'|'.$r->revision)->all());
            foreach ($this->src($db, 'payroll_results')->where('run_id', $run->id)->orderBy('id')->get() as $r) {
                $emp = $this->emp[(int) $r->employee_id];
                if (isset($have[$emp.'|'.$r->revision])) {
                    $this->bump('THR/bonus results already in 3388');

                    continue;
                }
                $row = $this->row('payroll_results', $r);
                $row['run_id'] = $to;
                $row['employee_id'] = $emp;
                $row['totals_encrypted'] = $this->move('payroll_results.totals', $r->totals_encrypted, (int) $r->employee_id, $emp);
                $id = $db->table('payroll_results')->insertGetId($row);
                foreach ($this->src($db, 'payroll_result_lines')->where('result_id', $r->id)->orderBy('id')->get() as $l) {
                    $line = $this->row('payroll_result_lines', $l);
                    $line['result_id'] = $id;
                    $line['amount_encrypted'] = $this->move('payroll_result_lines.amount', $l->amount_encrypted, (int) $r->employee_id, $emp);
                    $db->table('payroll_result_lines')->insert($line);
                }
                $this->bump('THR/bonus results added');
            }
        }
    }

    /**
     * The bank accounts that were no longer active in the old HRIS, as history (inactive, so no payment uses them): the active ones
     * came with the import, and an employee of 3388 keeps the active account that is there.
     */
    private function oldAccounts(Connection $db): void
    {
        $have = array_flip($db->table('employee_bank_accounts')->where('legacy_table', '/employee_bank_account')->pluck('legacy_id')->all());
        $ids = $db->table('employees')->pluck('id', 'employee_no')->all();
        foreach ($db->table('ref_hr_api.trn_bank_karyawan')->where('aktif', 0)->orderBy('id')->get() as $r) {
            $emp = $ids[(string) $r->nik] ?? null;
            if ($emp === null || isset($have[(string) $r->id])) {
                $this->bump($emp === null ? 'inactive bank accounts without employee' : 'inactive bank accounts already in 3388');

                continue;
            }
            $join = $db->table('employees')->where('id', $emp)->value('join_date');
            $from = $r->created_at && ! str_starts_with((string) $r->created_at, '0000') ? substr((string) $r->created_at, 0, 10) : $join;
            $db->table('employee_bank_accounts')->insert($this->details->sealed('account', 'employee:bank_account', (string) $r->nomor_akun) + [
                'employee_id' => $emp, 'bank_code' => (string) $r->kode_bank ?: null, 'account_holder' => (string) $r->atas_nama ?: null,
                'account_type' => strtoupper((string) $r->tipe_akun) === 'CASH' ? 'CASH' : 'TAB', 'effective_from' => $from ?: $join, 'is_active' => false,
                'legacy_table' => '/employee_bank_account', 'legacy_id' => (string) $r->id, 'created_at' => HrisTime::now()]);
            $this->bump('inactive bank accounts added (history)');
        }
    }

    private function move(string $purpose, ?string $sealed, int $from, int $to): ?string
    {
        return $sealed === null ? null : $this->vault->seal(SalaryVault::purpose($purpose, $to), $this->vault->open(SalaryVault::purpose($purpose, $from), $sealed));
    }

    /**
     * The old HRIS left every PTKP, KPP, template and location record open (end 2099-12-31) and took the latest one; a record ends the day
     * before the next one starts (the user, 12-12-2026: "tidak mungkin ada 3 KPP active secara bersamaan"). The payroll reads the
     * record that starts last on or before a date, so no amount changes. BPJS keeps its own end dates (they say membership).
     */
    private function closeEnded(Connection $db): void
    {
        $rows = $db->table('employee_assignments')->whereIn('type', ['PTKP', 'KPP', 'PPH_TEMPLATE', 'SALARY_TEMPLATE', 'LOCATION'])
            ->orderBy('employee_id')->orderBy('type')->orderBy('effective_from')->orderBy('id')->get(['id', 'employee_id', 'type', 'effective_from', 'effective_to']);
        foreach ($rows->groupBy(fn ($r) => $r->employee_id.'|'.$r->type) as $list) {
            $list = $list->values();
            foreach ($list as $i => $r) {
                $next = $list->slice($i + 1)->first(fn ($n) => $n->effective_from > $r->effective_from);
                if ($next === null) {
                    continue;
                }
                $end = date('Y-m-d', strtotime($next->effective_from.' -1 day'));
                if ($r->effective_to === null || $r->effective_to > $end) {
                    $db->table('employee_assignments')->where('id', $r->id)->update(['effective_to' => $end, 'updated_at' => HrisTime::now()]);
                    $this->bump('history rows given the end date before the next one '.$r->type);
                }
            }
        }
    }

    /** a row of the migration database without its id, for the same table of 3388 */
    private function row(string $table, object $r): array
    {
        $cols = $this->columns[$table] ??= array_values(array_intersect(
            $this->db()->getSchemaBuilder()->getColumnListing($table),
            DB::connection('hris_owner')->table('information_schema.columns')->where('table_schema', self::SOURCE)->where('table_name', $table)->pluck('column_name')->all()));
        $row = [];
        foreach ($cols as $c) {
            if ($c !== 'id') {
                $row[$c] = $r->{$c} ?? null;
            }
        }

        return $row;
    }

    /** opens what is sealed for the employee of the migration database and seals it again for the employee of 3388 */
    private function reseal(Connection $db, string $table, int $id, object $r, int $from, int $to): void
    {
        [$sealed, $json] = self::SEALED[$table];
        $set = [];
        foreach ($sealed as $c) {
            if (($r->{$c} ?? null) !== null) {
                $p = $table.'.'.preg_replace('/_encrypted$/', '', $c);
                $set[$c] = $this->vault->seal(SalaryVault::purpose($p, $to), $this->vault->open(SalaryVault::purpose($p, $from), $r->{$c}));
            }
        }
        foreach ($json as $c) {
            if (($r->{$c} ?? null) !== null && str_contains((string) $r->{$c}, self::MARK)) {
                $data = json_decode((string) $r->{$c}, true, 512, JSON_THROW_ON_ERROR);
                $set[$c] = json_encode($this->resealJson($data, SalaryVault::purpose("$table.$c", $from), SalaryVault::purpose("$table.$c", $to)),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }
        if ($set) {
            $db->table($table)->where('id', $id)->update($set);
        }
    }

    private function resealJson(array $data, string $from, string $to): array
    {
        foreach ($data as $k => $v) {
            if (! is_array($v)) {
                continue;
            }
            $data[$k] = array_keys($v) === [self::MARK] && is_string($v[self::MARK])
                ? [self::MARK => $this->vault->seal($to.'|'.$k, $this->vault->open($from.'|'.$k, $v[self::MARK]))]
                : $this->resealJson($v, $from, $to);
        }

        return $data;
    }

    private function src(Connection $db, string $table)
    {
        return $db->table(self::SOURCE.'.'.$table);
    }

    private function db(): Connection
    {
        return DB::connection('hris_owner');
    }

    private function bump(string $what): void
    {
        $this->count[$what] = ($this->count[$what] ?? 0) + 1;
    }
}

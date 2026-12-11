<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Tells whether a record was ever used, so it may be deleted (the user, 05-12-2026: what can be added can be deleted,
 * unless it was used; a used record is made Inactive). When in doubt it counts as used.
 */
class UsageService
{
    /** columns that hold the code of a master */
    private const COLUMNS = [
        '/perusahaan' => ['employees.company_code', 'payroll_results.company_code', 'transactions.company_code', 'module_records.company_code', 'mass_leaves.company_code', 'access_group_companies.company_code', 'cost_centers.company_code'],
        '/department' => ['employees.department_code', 'payroll_results.department_code', 'transactions.department_code', 'module_records.department_code'],
        '/posisi' => ['employees.job_title_code', 'payroll_results.job_title_code'],
        '/tingkat_jabatan' => ['employees.job_level_code', 'payroll_results.job_level_code', 'transactions.job_level_code', 'module_records.job_level_code'],
        '/tipe_karyawan' => ['employees.employee_type_code', 'payroll_results.employee_type_code', 'gl_mappings.employee_type_code'],
        '/lokasi' => ['employees.physical_location_code', 'employees.payroll_location_code', 'payroll_results.physical_location_code', 'payroll_results.payroll_location_code',
            'transactions.location_code', 'module_records.location_code', 'attendance_logs.location_code'],
        '/status_pernikahan' => ['employees.marital_status_code'],
        '/agama' => ['employees.religion_code'],
        '/etnis' => ['employees.ethnicity_code'],
        '/negara' => ['employees.nationality_code'],
        '/golongan' => ['employees.grade_code'],
        '/komponen_gaji' => ['payroll_result_lines.item_code', 'transaction_lines.item_code', 'gl_mappings.item_code'],
        '/bank' => ['employee_bank_accounts.bank_code', 'payroll_payments.bank_code'],
    ];

    /** settings whose key is the start date; payroll reads them by month */
    private const BY_START = ['/jp_wage_cap' => true];

    /** tables whose JSON data may hold any code (the employee data and its lists) */
    private const ANY = ['employees', 'employee_details', 'employee_assignments', 'transaction_lines', 'statutory_payments'];

    public function __construct(private SchemaService $schema)
    {
    }

    /** null = never used; otherwise where it was used, for the message */
    public function master(string $collection, string $code, int $id): ?string
    {
        $db = DB::connection('hris');
        // a setting keyed by its start date (JP wage cap): the date is in almost every employee record, so searching for it
        // found a use that was not there. It is used when a payroll ran in the months it was in force: from its start to
        // the day before the next start of the same setting.
        if (isset(self::BY_START[$collection]) && preg_match('/^\d{4}-\d\d-\d\d$/', $code)) {
            $next = $db->table('master_records')->where('collection', $collection)->where('id', '!=', $id)->where('status', '!=', 'Deleted')
                ->where('record_key', '>', $code)->orderBy('record_key')->value('record_key');
            $runs = $db->table('payroll_runs')->where('period', '>=', substr($code, 0, 7));
            if ($next) {
                $runs->where('period', '<', substr($next, 0, 7));
            }

            return $runs->exists() ? 'a payroll of the months it was in force' : null;
        }
        foreach (self::COLUMNS[$collection] ?? [] as $at) {
            [$table, $column] = explode('.', $at);
            if ($db->table($table)->where($column, $code)->exists()) {
                return $this->label($table);
            }
        }
        foreach ($this->schema->collections() as $name) {
            if ($this->refers($this->schema->collection($name)['fields'] ?? [], $collection)
                && $this->json($db->table('master_records')->where('collection', $name)->where('id', '!=', $id)->where('status', '!=', 'Deleted'), $code)) {
                return 'master '.$name;
            }
        }
        foreach ($this->schema->modules() as $name => $m) {
            if ($this->refers($m['fields'] ?? [], $collection) && $this->json($db->table('module_records')->where('collection', $name)->where('status', '!=', 'Deleted'), $code)) {
                return 'module '.$name;
            }
        }
        $types = array_keys(array_filter($this->schema->transactions(), fn ($t) => $this->refers($t['fields'] ?? [], $collection)));
        if ($types && $this->json($db->table('transactions')->whereIn('type', $types)->where('status', '!=', 'Deleted'), $code)) {
            return 'transactions';
        }
        foreach (self::ANY as $table) {
            if ($this->json($db->table($table), $code)) {
                return $this->label($table);
            }
        }
        if ($db->table('employee_assignments')->where('code', $code)->exists() || $db->table('employee_details')->where('type_code', $code)->exists()) {
            return 'employee data';
        }

        return null;
    }

    /**
     * A list record of a module: used when another record refers to it, or, for a list that payroll reads,
     * when a payroll was posted after it was added.
     */
    public function module(string $collection, object $row, bool $payroll): ?string
    {
        $db = DB::connection('hris');
        foreach ($this->schema->modules() as $name => $m) {
            if ($this->refers($m['fields'] ?? [], $collection)
                && $this->json($db->table('module_records')->where('collection', $name)->where('id', '!=', $row->id)->where('status', '!=', 'Deleted'), (string) $row->record_key)) {
                return 'module '.$name;
            }
        }
        if ($payroll && $db->table('payroll_runs')->where('status', '!=', 'Processed')->where('updated_at', '>=', $row->created_at)->exists()) {
            return 'a posted payroll';
        }

        return null;
    }

    private function refers(array $fields, string $collection): bool
    {
        foreach ($fields as $f) {
            if (in_array($f['type'] ?? '', ['ref', 'refs'], true) && ($f['ref'] ?? '') === $collection) {
                return true;
            }
            if (($f['type'] ?? '') === 'items' && $this->refers($f['fields'] ?? [], $collection)) {
                return true;
            }
        }

        return false;
    }

    /** the code as a value anywhere in the data, also in a list of codes "A,B" */
    private function json($q, string $code): bool
    {
        $like = '%'.addcslashes($code, '%_\\').'%';

        return $q->whereNotNull('data')->where(fn ($w) => $w->whereRaw("JSON_SEARCH(data, 'one', ?) IS NOT NULL", [addcslashes($code, '%_\\')])
            ->orWhereRaw('data LIKE ?', ['%"'.substr($like, 1, -1).',%'])->orWhereRaw('data LIKE ?', ['%,'.substr($like, 1, -1).'"%'])
            ->orWhereRaw('data LIKE ?', ['%,'.substr($like, 1, -1).',%']))->exists();
    }

    private function label(string $table): string
    {
        return str_replace('_', ' ', $table);
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrisMigrate extends Command
{
    protected $signature = 'hris:migrate';

    protected $description = 'Creates or updates the HRIS tables, and limits the database account of the application';

    /** tables where rows are replaced when they are saved */
    // gl_accounts, cost_centers and access_groups: only a record never used is deleted (the user, 05-12-2026)
    private const CAN_DELETE = ['access_group_companies', 'access_group_menus', 'transaction_lines', 'transaction_employees', 'form_drafts', 'gl_accounts', 'cost_centers', 'access_groups', 'password_history'];

    /** rows are only added */
    private const ADD_ONLY = ['audit_logs', 'employee_loan_changes', 'payroll_result_lines', 'leave_entries', 'attendance_logs', 'api_call_logs'];

    /** rows are only read: the payslips of the old HRIS (full-api, the user, 11-12-2026); hris:legacy-archive writes them as owner */
    private const READ_ONLY = ['payslip_archives', 'api_clients', 'webhook_subscriptions'];

    public function handle(): int
    {
        if ($this->call('migrate', ['--database' => 'hris_owner', '--path' => 'database/migrations/hris', '--force' => true]) !== 0) {
            return self::FAILURE;
        }
        $owner = DB::connection('hris_owner');
        $app = config('database.connections.hris.username');
        if ($app === config('database.connections.hris_owner.username')) {
            return self::SUCCESS;
        }
        $db = $owner->getDatabaseName();
        $host = config('hris.app_host');
        if (! preg_match('/^[A-Za-z0-9_]+$/', $db.$app) || ! preg_match('/^[A-Za-z0-9.%-]+$/', $host)) {
            $this->error('The database, account or host name is not allowed.');

            return self::FAILURE;
        }
        $tables = array_column($owner->select('SHOW TABLES'), 'Tables_in_'.$db);
        foreach (array_diff($tables, ['migrations']) as $t) {
            $rights = in_array($t, self::READ_ONLY, true) ? 'SELECT'
                : (in_array($t, self::ADD_ONLY, true) ? 'SELECT, INSERT'
                : 'SELECT, INSERT, UPDATE'.(in_array($t, self::CAN_DELETE, true) ? ', DELETE' : ''));
            $owner->statement("GRANT $rights ON `$db`.`$t` TO '$app'@'$host'");
        }
        $this->info(count($tables) - 1 .' tables ready; the application account can only add and read the audit rows.');

        return self::SUCCESS;
    }
}

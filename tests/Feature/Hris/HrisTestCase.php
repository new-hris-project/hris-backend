<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\PasswordService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

abstract class HrisTestCase extends TestCase
{
    protected const PASSWORD = 'Sample#Value7';

    private static bool $ready = false;

    protected ?string $token = null;

    protected ?string $csrf = null;

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.hris');
        if (config('app.env') !== 'hristest' || $c['database'] !== 'hris_test' || $c['host'] !== '127.0.0.1' || DB::connection('hris')->getDatabaseName() !== 'hris_test') {
            throw new RuntimeException('HRIS tests only run on the local database hris_test.');
        }
        $this->withCredentials();
        if (! self::$ready) {
            DB::connection('hris_owner')->getSchemaBuilder()->dropAllTables();
            $this->artisan('hris:migrate')->assertSuccessful();
            self::$ready = true;
        }
        $db = DB::connection('hris');
        // a reversal points to another change, so it is deleted first
        $db->table('employee_loan_changes')->whereNotNull('reversal_of_id')->delete();
        // a reversal and a record under another record point to the same table
        $db->table('leave_entries')->whereNotNull('reversal_of_id')->delete();
        $db->table('module_records')->update(['parent_id' => null]);
        foreach (['password_history', 'letter_prints', 'letter_templates', 'ess_links', 'form_drafts', 'personal_data_changes', 'medical_balances', 'medical_generations', 'payroll_payments', 'payroll_run_parts', 'payroll_result_lines', 'payroll_results', 'payroll_runs', 'statutory_payments', 'leave_entries', 'attendance_days', 'attendance_logs', 'attachments', 'module_records', 'uat_records', 'audit_logs', 'employee_loan_changes', 'employee_loans', 'employee_bank_accounts', 'employee_assignments', 'transaction_lines', 'transaction_employees', 'transactions', 'employee_details', 'employees', 'master_records', 'number_sequences', 'user_sessions', 'users', 'access_group_menus', 'access_group_companies', 'access_groups'] as $t) {
            $db->table($t)->delete();
        }
        // the Wage Types the migration adds (Upah, Non Upah, IK, THR, Bonus; the user 16-12-2026)
        foreach (\App\Services\Hris\Payroll\WageType::SEED as $w) {
            $db->table('master_records')->insert(['collection' => '/wage_type', 'record_key' => $w['kode'], 'name' => $w['nama'], 'status' => 'Active', 'data' => json_encode($w), 'created_at' => HrisTime::now()]);
        }
        $db->table('settings')->where('setting_key', 'audit_head')->update(['value' => json_encode(['hash' => null, 'count' => 0])]);
        $db->table('settings')->where('setting_key', 'security')->update(['version' => 1,
            'value' => json_encode(['min' => 8, 'complex' => 'Yes', 'lock' => 3, 'exp' => 90, 'sess' => 30])]);
    }

    /** Sends requests at the same time, each from its own process. @return int[] the sorted status codes */
    protected function together(array $requests): array
    {
        $code = '[$uri, $body, $cookie, $csrf] = json_decode(stream_get_contents(STDIN), true);'
            .'$r = Illuminate\Http\Request::create("/hris-api/".$uri, "POST", [], [App\Services\Hris\SessionService::COOKIE => $cookie], [], ["CONTENT_TYPE" => "application/json", "HTTP_ACCEPT" => "application/json", "HTTP_X_CSRF_TOKEN" => $csrf], json_encode($body));'
            .'echo $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($r)->getStatusCode();';
        $boot = 'require "vendor/autoload.php";$app=require "bootstrap/app.php";';
        $all = [];
        foreach ($requests as [$uri, $body]) {
            $process = proc_open([PHP_BINARY, '-r', $boot.$code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), ['APP_ENV' => 'hristest'] + getenv());
            $this->assertIsResource($process);
            fwrite($pipes[0], json_encode([$uri, $body, $this->token, $this->csrf]));
            $all[] = [$process, $pipes];
        }
        // every process waits until its input is closed, so they start at the same time
        foreach ($all as [, $pipes]) {
            fclose($pipes[0]);
        }
        $out = [];
        foreach ($all as [$process, $pipes]) {
            $out[] = trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            proc_close($process);
        }
        foreach ($out as $text) {
            $this->assertMatchesRegularExpression('/^\d{3}$/', $text);
        }
        sort($out);

        return array_map('intval', $out);
    }

    protected function salary(int $employeeId, string $amount): void
    {
        DB::connection('hris')->table('employees')->where('id', $employeeId)
            ->update(['base_salary_encrypted' => app(SalaryVault::class)->seal('employees.base_salary|'.$employeeId, $amount)]);
    }

    protected function group(string $code, string $type = 'Ordinary', array $menus = [], array $more = []): int
    {
        $id = DB::connection('hris')->table('access_groups')->insertGetId($more + [
            'code' => $code, 'name' => $code, 'type' => $type, 'created_at' => HrisTime::now(),
            'member_rule' => json_encode(['member' => 'User', 'trustee' => 'All']), 'criteria' => '{}', 'data_scope' => '{}',
        ]);
        foreach ($menus as $route => $buttons) {
            DB::connection('hris')->table('access_group_menus')->insert(['group_id' => $id, 'menu_route' => $route, 'buttons' => json_encode($buttons)]);
        }

        return $id;
    }

    protected function account(string $userId, int $group, array $more = []): int
    {
        return DB::connection('hris')->table('users')->insertGetId($more + [
            'user_id' => $userId, 'name' => 'Test Person', 'group_id' => $group, 'must_change_password' => false,
            'password_hash' => app(PasswordService::class)->hash(self::PASSWORD), 'password_changed_at' => HrisTime::now(), 'created_at' => HrisTime::now(),
        ]);
    }

    /** an employee for a user ID (every user ID belongs to one); made when missing. All made up. */
    protected function person(string $no = 'U1', ?string $resign = null): string
    {
        DB::connection('hris')->table('employees')->updateOrInsert(['employee_no' => $no], ['full_name' => 'Person '.$no, 'employment_status' => $resign ? 'Inactive' : 'Active',
            'resign_date' => $resign, 'join_date' => '2020-01-01', 'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C2',
            'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'created_at' => HrisTime::now()]);

        return $no;
    }

    protected function signIn(string $userId, string $password = self::PASSWORD): TestResponse
    {
        $r = $this->postJson('/hris-api/auth/login', ['user_id' => $userId, 'password' => $password]);
        if ($r->status() === 200) {
            $this->useSession($r);
        }

        return $r;
    }

    protected function useSession(TestResponse $r): void
    {
        $this->token = $r->getCookie(SessionService::COOKIE, false)->getValue();
        $this->csrf = $r->json('data.csrf_token');
    }

    protected function api(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withUnencryptedCookie(SessionService::COOKIE, (string) $this->token)
            ->json($method, '/hris-api/'.$uri, $data, $headers + ['X-CSRF-Token' => (string) $this->csrf]);
    }

    protected function audit(string $action, string $result): int
    {
        return DB::connection('hris')->table('audit_logs')->where('action', $action)->where('result', $result)->count();
    }
}

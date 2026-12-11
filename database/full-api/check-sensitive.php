<?php

/**
 * full-api, after move-data: checks that encrypted HRIS data can still be opened with the keys of this server's .env
 * (they must be the keys of the old HRIS). Prints only counts, never a value.
 *
 *   php database/full-api/check-sensitive.php [rows per check, default 200]
 */

use App\Services\Hris\SalaryVault;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$limit = max(1, (int) ($argv[1] ?? 200));
$db = DB::connection('hris');
$sensitive = app(SensitiveData::class);
$vault = app(SalaryVault::class);

$checks = [
    'employees.tax_number (data key)' => fn () => $db->table('employees')->whereNotNull('tax_number_encrypted')->inRandomOrder()->limit($limit)->get(['id', 'tax_number_encrypted'])
        ->map(fn ($r) => $sensitive->open('employee:tax_number', $r->tax_number_encrypted)),
    'employees.base_salary (salary key)' => fn () => $db->table('employees')->whereNotNull('base_salary_encrypted')->inRandomOrder()->limit($limit)->get(['id', 'base_salary_encrypted'])
        ->map(fn ($r) => $vault->open(SalaryVault::purpose('employees.base_salary', $r->id), $r->base_salary_encrypted)),
];

$bad = 0;
foreach ($checks as $name => $run) {
    $ok = 0;
    $fail = 0;
    try {
        foreach ($run() as $value) {
            $value !== null && $value !== '' ? $ok++ : $fail++;
        }
    } catch (Throwable $e) {
        $fail++;
        $name .= ' error: '.get_class($e);
    }
    $bad += $fail;
    printf("%-40s opened=%d failed=%d\n", $name, $ok, $fail);
}
exit($bad ? 1 : 0);

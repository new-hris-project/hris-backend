<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The direct superior of an employee for the exit clearance: the HRIS manager (employees.manager_employee_id) or the manager
 * of that manager. Either one is enough, as in ESS: the same two superiors as superior_1 / superior_2 of the API v1
 * (ApiEmployees::superiorsOf), which mobile ESS approves with. full-api: the old table mst_biodata is not read.
 */
class DirectSuperior
{
    /** @var array<int, int> manager id => the id of their own manager (0 = none) */
    private static array $above = [];

    public static function is(object $x, object $employee): bool
    {
        $manager = (int) $employee->manager_employee_id;
        if (! $manager || (int) $x->id === (int) $employee->id) {
            return false;
        }

        return (int) $x->id === $manager || (int) $x->id === self::above($manager);
    }

    /** the name of the (first) direct superior, for the forms */
    public static function name(object $employee): string
    {
        return $employee->manager_employee_id
            ? (string) DB::connection('hris')->table('employees')->where('id', $employee->manager_employee_id)->value('full_name') : '';
    }

    private static function above(int $manager): int
    {
        return self::$above[$manager] ??= (int) DB::connection('hris')->table('employees')->where('id', $manager)->value('manager_employee_id');
    }

    public static function forget(): void
    {
        self::$above = [];
    }
}

<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The wage type of a salary item for the reports per wage type (Employee Movement, Fund Request, Recap, Detail; the user,
 * 16-12-2026). The Wage Type master (Upah, Non Upah, IK, THR, Bonus, each with its process) is made at the same time by
 * another change (tools/wage-type-plan.md): when its class is there, every answer comes from it. Until then the type is the
 * Type of the salary item (/komponen_gaji: Upah or Non Upah) and the item of the Performance Allowance policy (ik_code, I30)
 * is "IK", with its own report.
 *
 * This is the ONE place where the reports ask for a wage type.
 */
class WageTypes
{
    /** the class of the Wage Type master, the first that exists */
    private const MASTERS = ['App\\Services\\Hris\\Payroll\\WageType', 'App\\Services\\Hris\\WageType'];

    /** @var array<string, string>|null item code => wage type code */
    private ?array $types = null;

    /** the class of the master when it is there */
    private function master(string $method): ?string
    {
        foreach (self::MASTERS as $c) {
            if (class_exists($c) && method_exists($c, $method)) {
                return $c;
            }
        }

        return null;
    }

    /** a call of the master: static or on the instance of the container */
    private function call(string $class, string $method, array $args): mixed
    {
        $m = new \ReflectionMethod($class, $method);

        return $m->isStatic() ? $m->invoke(null, ...$args) : $m->invoke(app($class), ...$args);
    }

    /** a wage type as text: the code of a row or the text itself */
    private static function code(mixed $t): string
    {
        return is_array($t) || is_object($t) ? (string) (((array) $t)['kode'] ?? ((array) $t)['code'] ?? '') : (string) $t;
    }

    /** the wage type code of an item ('' = none) */
    public function of(string $item): string
    {
        if ($c = $this->master('of')) {
            return self::code($this->call($c, 'of', [$item]));
        }

        return $this->fallback()[$item] ?? '';
    }

    /**
     * The wage types paid by Monthly Salary, in the order of the master.
     *
     * @return array<int, array{kode:string, nama:string}>
     */
    public function monthly(): array
    {
        $c = $this->master('forProcess') ?? $this->master('types');
        if ($c !== null) {
            $out = [];
            // forProcess('Monthly Salary'), or types() of the run of Monthly Salary ("Salary", Payroll\WageType::PROCESSES)
            $list = method_exists($c, 'forProcess') ? (array) $this->call($c, 'forProcess', ['Monthly Salary']) : (array) $this->call($c, 'types', ['Salary']);
            foreach ($list as $k => $t) {
                $row = is_array($t) || is_object($t) ? (array) $t : null;
                if ($row !== null && array_key_exists('active', $row) && ! $row['active']) {
                    continue;
                }
                $code = $row !== null ? self::code($row) : (is_string($k) ? $k : (string) $t);
                $name = $row !== null ? (string) ($row['nama'] ?? $row['name'] ?? $code) : (string) $t;
                if ($code !== '') {
                    $out[] = ['kode' => $code, 'nama' => $name];
                }
            }

            return $out;
        }
        $have = array_unique(array_values($this->fallback()));
        $out = [];
        foreach (['Upah' => 'Upah', 'Non Upah' => 'Non Upah', 'IK' => 'Insentif Kinerja'] as $code => $name) {
            if (in_array($code, $have, true)) {
                $out[] = ['kode' => $code, 'nama' => $name];
            }
        }

        return $out;
    }

    /** /komponen_gaji type; the IK item of the payroll policy is IK */
    private function fallback(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $this->types = [];
        foreach (DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->orderBy('id')->get(['record_key', 'data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            $this->types[(string) $r->record_key] ??= (string) ($d['type'] ?? '');
        }
        $ik = (string) (app(PolicyService::class)->value('pay', 'ik_code') ?: 'I30');
        if (isset($this->types[$ik])) {
            $this->types[$ik] = 'IK';
        }

        return $this->types;
    }
}

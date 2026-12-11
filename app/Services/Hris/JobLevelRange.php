<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The PTK order of the job level groups comes from the job levels, not from a typed rank (the user, 12-12-2026: "ikut rentang
 * Job Title"): a group ranks by the lowest point of its active job levels, and a job title takes the groups of the job levels
 * between its level start and level end (by points).
 */
class JobLevelRange
{
    /** @var array<string, array{group: string, lower: float, upper: float}>|null */
    private ?array $levels = null;

    /** @return array<string, array{group: string, lower: float, upper: float}> code => group and points */
    public function levels(): array
    {
        if ($this->levels !== null) {
            return $this->levels;
        }
        $this->levels = [];
        foreach (DB::connection('hris')->table('master_records')->where('collection', '/tingkat_jabatan')->where('status', 'Active')->get(['record_key', 'data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            if (($d['kode_jl_group'] ?? '') === '' || ! is_numeric($d['lower_point'] ?? null)) {
                continue;
            }
            $lower = (float) $d['lower_point'];
            $this->levels[(string) $r->record_key] = ['group' => (string) $d['kode_jl_group'], 'lower' => $lower,
                'upper' => is_numeric($d['upper_point'] ?? null) ? (float) $d['upper_point'] : $lower];
        }

        return $this->levels;
    }

    /** @return array<string, int> group => PTK order (1 = lowest) */
    public function groupOrder(): array
    {
        $min = [];
        foreach ($this->levels() as $l) {
            $min[$l['group']] = min($min[$l['group']] ?? INF, $l['lower']);
        }
        asort($min);

        $out = [];
        foreach (array_keys($min) as $i => $g) {
            $out[$g] = $i + 1;
        }

        return $out;
    }

    /** @return list<string> the groups of a job title, lowest first; empty when a level is unknown */
    public function titleGroups(?string $start, ?string $end): array
    {
        $levels = $this->levels();
        $from = $levels[(string) $start] ?? null;
        $to = $levels[(string) ($end ?: $start)] ?? null;
        if (! $from || ! $to) {
            return [];
        }
        [$lo, $hi] = [min($from['lower'], $to['lower']), max($from['upper'], $to['upper'])];
        $order = $this->groupOrder();
        $groups = array_unique(array_column(array_filter($levels, fn ($l) => $l['lower'] >= $lo && $l['lower'] <= $hi), 'group'));
        usort($groups, fn ($a, $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return array_values($groups);
    }
}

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

    /** @var array<string, list<string>> job title code => groups */
    private array $titles = [];

    /**
     * @return array<string, array{group: string, lower: ?float, upper: ?float}> code => group and points; null points = a level
     *                                                                            without points (it keeps its group, outside the order)
     */
    public function levels(): array
    {
        if ($this->levels !== null) {
            return $this->levels;
        }
        $rows = [];
        foreach (DB::connection('hris')->table('master_records')->where('collection', '/tingkat_jabatan')->where('status', 'Active')->get(['record_key', 'data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            if (($d['kode_jl_group'] ?? '') !== '') {
                $rows[(string) $r->record_key] = $d;
            }
        }
        // the points order the levels. Only when no level has points, the codes in natural order do (A1 < A2 < B1 …).
        // A level without points (data to complete, 12-12-2026) is not in the order but can still be the start or end of a range.
        $points = (bool) array_filter($rows, fn ($d) => is_numeric($d['lower_point'] ?? null));
        $codes = array_keys($rows);
        usort($codes, 'strnatcasecmp');
        $this->levels = [];
        foreach ($codes as $i => $code) {
            $d = $rows[$code];
            $lower = $points ? (is_numeric($d['lower_point'] ?? null) ? (float) $d['lower_point'] : null) : (float) $i;
            $this->levels[$code] = ['group' => (string) $d['kode_jl_group'], 'lower' => $lower,
                'upper' => $lower !== null && $points && is_numeric($d['upper_point'] ?? null) ? (float) $d['upper_point'] : $lower];
        }

        return $this->levels;
    }

    /** @return array<string, int> group => PTK order (1 = lowest); groups that only have levels without points come last */
    public function groupOrder(): array
    {
        $min = [];
        $loose = [];
        foreach ($this->levels() as $l) {
            if ($l['lower'] === null) {
                $loose[$l['group']] = true;
            } else {
                $min[$l['group']] = min($min[$l['group']] ?? INF, $l['lower']);
            }
        }
        asort($min);
        $rest = array_diff(array_keys($loose), array_keys($min));
        usort($rest, 'strnatcasecmp');
        $out = [];
        foreach (array_merge(array_keys($min), $rest) as $i => $g) {
            $out[$g] = $i + 1;
        }

        return $out;
    }

    /** @return list<string> the groups of the job title with this code (master /posisi), lowest first */
    public function jobTitleGroups(?string $code): array
    {
        if (array_key_exists((string) $code, $this->titles)) {
            return $this->titles[(string) $code];
        }
        $d = json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/posisi')->where('record_key', (string) $code)->value('data'), true) ?: [];

        return $this->titles[(string) $code] = $this->titleGroups($d['level_start'] ?? null, $d['level_end'] ?? null);
    }

    /** true when a job title with this code exists in the master /posisi */
    public function jobTitleKnown(?string $code): bool
    {
        return (string) $code !== '' && DB::connection('hris')->table('master_records')->where('collection', '/posisi')->where('record_key', (string) $code)->exists();
    }

    /**
     * @return list<string> the groups of a job title, lowest first: the groups of the levels between level start and level end by
     *                      points, and always the groups of the start and end levels themselves (also without points); empty when
     *                      neither level is known
     */
    public function titleGroups(?string $start, ?string $end): array
    {
        $levels = $this->levels();
        $from = $levels[(string) $start] ?? null;
        $to = $levels[(string) ($end ?: $start)] ?? null;
        $groups = array_column(array_filter([$from, $to]), 'group');
        if ($from && $to && $from['lower'] !== null && $to['lower'] !== null) {
            [$lo, $hi] = [min($from['lower'], $to['lower']), max($from['upper'], $to['upper'])];
            $inside = array_filter($levels, fn ($l) => $l['lower'] !== null && $l['lower'] >= $lo && $l['lower'] <= $hi);
            $groups = array_merge($groups, array_column($inside, 'group'));
        }
        $order = $this->groupOrder();
        $groups = array_values(array_unique($groups));
        usort($groups, fn ($a, $b) => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));

        return $groups;
    }

    /**
     * The job levels a job title allows (the user, 17-12-2026): Job Level Start..Job Level End of the Job Title master in the
     * order of the Job Level master codes (A1 < A2 < … < C1 < … < D4, as New Employee); only one of them = that level; neither
     * = the single Job Level of the title; none at all = null (no check). A start or end that is not an active level still
     * counts itself. @return list<string>|null
     */
    public static function titleLevels(?string $title): ?array
    {
        if ((string) $title === '') {
            return null;
        }
        $d = json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/posisi')->where('record_key', (string) $title)
            ->where('status', '!=', 'Deleted')->orderByRaw("status = 'Active' DESC")->value('data'), true) ?: [];
        [$a, $z] = [trim((string) ($d['level_start'] ?? '')), trim((string) ($d['level_end'] ?? ''))];
        if ($a === '' && $z === '') {
            $one = trim((string) ($d['kode_tingkat_jabatan'] ?? ''));

            return $one === '' ? null : [$one];
        }
        [$a, $z] = [$a ?: $z, $z ?: $a];
        $levels = DB::connection('hris')->table('master_records')->where('collection', '/tingkat_jabatan')->where('status', 'Active')->pluck('record_key')->map(fn ($x) => (string) $x)->all();
        usort($levels, 'strnatcasecmp');
        [$i, $j] = [array_search($a, $levels, true), array_search($z, $levels, true)];
        if ($i === false || $j === false) {
            return array_values(array_unique([$a, $z]));
        }

        return array_slice($levels, min($i, $j), abs($j - $i) + 1);
    }

    /** The refusal when a job level is not one of the job title (null = allowed or no check). */
    public static function titleLevelProblem(?string $title, ?string $level): ?string
    {
        $allowed = self::titleLevels($title);
        if ($allowed === null || (string) $level === '' || in_array((string) $level, $allowed, true)) {
            return null;
        }
        $range = count($allowed) === 1 ? $allowed[0] : $allowed[0].' to '.$allowed[count($allowed) - 1];

        return "Job level $level is not a level of job title $title: choose $range (Job Title › Job Level Start to End).";
    }
}

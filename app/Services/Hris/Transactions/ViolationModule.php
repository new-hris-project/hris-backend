<?php

namespace App\Services\Hris\Transactions;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/** Violation: the end date follows the level; a level can lower the performance allowance of payroll. */
class ViolationModule extends Module
{
    public function prepare(array $data, ?object $employee = null): array
    {
        $months = (int) ($this->master('/tingkat_peringatan', $data['kode_peringatan'])['period_month'] ?? 0);
        // a level without a period keeps the date of the user
        if ($months > 0 && $data['tanggal_mulai'] !== '') {
            $data['tanggal_akhir'] = (new DateTimeImmutable($data['tanggal_mulai']))->modify("+$months months")->modify('-1 day')->format('Y-m-d');
        }

        return $data;
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        $out = [];
        if ($data['tanggal_mulai'] < $data['tanggal_peringatan']) {
            $out['tanggal_mulai'] = 'The issue date is before the incident date.';
        }
        // a level without its own list can be used with every violation
        $list = DB::connection('hris')->table('master_records')->where('collection', '/vio_level_map')->where('status', 'Active')
            ->get(['data'])->map(fn ($m) => json_decode($m->data, true))->where('warning_level_code', $data['kode_peringatan'])->pluck('violation_code');
        if ($list->isNotEmpty() && ! $list->contains($data['kode_pelanggaran'])) {
            $out['kode_pelanggaran'] = 'This violation is not in the list of this level.';
        }
        // while a warning letter is still in its period, the next one goes up a level (findings 11-12-2026: SP 1 was given twice)
        if ($why = $this->belowActive($data, $employee, $id)) {
            $out['kode_peringatan'] = $why;
        }

        return $out;
    }

    /** The violations of the employee for the form (not canceled), with the rank of their level: the form shows the active ones. */
    public function hint(object $employee): array
    {
        return ['active' => $this->warnings($employee, null, false)->values()->all()];
    }

    /**
     * Why the level is too low: another warning letter of the employee (not canceled) is in its period on the issue date and
     * its level (the order number "level" of Violation Level) is the same or higher. Null when the level is fine.
     */
    private function belowActive(array $data, object $employee, ?int $id): ?string
    {
        $start = (string) ($data['tanggal_mulai'] ?? '');
        $rank = $this->rank((string) $data['kode_peringatan']);
        if ($start === '' || $rank === null) {
            return null;
        }
        $top = $this->warnings($employee, $id, true)->filter(fn ($w) => $w['start'] <= $start && $w['end'] !== '' && $w['end'] >= $start && $w['rank'] !== null)
            ->sortByDesc('rank')->first();
        if (! $top || $rank > $top['rank']) {
            return null;
        }
        $next = collect($this->levels())->filter(fn ($l) => $l['rank'] > $top['rank'])->sortBy('rank')->first();

        return $top['name'].' ('.($top['number'] ?: 'without number').') is active until '.date('d-m-Y', strtotime($top['end']))
            .($next ? '. The next violation needs a higher level: '.$next['name'].' or above.' : '. There is no higher Violation Level.');
    }

    /** The warning letters of the employee that are not canceled: number, level code, name, rank, start and end date. */
    private function warnings(object $employee, ?int $id, bool $lock)
    {
        $q = DB::connection('hris')->table('transactions')->where('type', '/trn_pelanggaran')->where('employee_id', $employee->id)
            ->whereNotIn('status', ['Canceled', 'Deleted'])->when($id, fn ($q) => $q->where('id', '<>', $id));
        $levels = $this->levels();

        return ($lock ? $q->lockForUpdate() : $q)->orderBy('effective_date')->get(['id', 'number', 'status', 'reason_code', 'effective_date', 'effective_to'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'number' => (string) $r->number, 'status' => $r->status, 'code' => (string) $r->reason_code,
                'name' => $levels[$r->reason_code]['name'] ?? (string) $r->reason_code, 'rank' => $levels[$r->reason_code]['rank'] ?? null,
                'start' => substr((string) $r->effective_date, 0, 10), 'end' => substr((string) $r->effective_to, 0, 10)]);
    }

    private function rank(string $code): ?int
    {
        return $this->levels()[$code]['rank'] ?? null;
    }

    /** Violation Level master: code => name and rank (its "level" number; a level without one is not compared). */
    private function levels(): array
    {
        return $this->levels ??= DB::connection('hris')->table('master_records')->where('collection', '/tingkat_peringatan')->where('status', '!=', 'Deleted')
            ->get(['record_key', 'data'])->mapWithKeys(function ($m) {
                $d = json_decode($m->data, true) ?: [];
                $n = $d['level'] ?? '';

                return [$m->record_key => ['name' => (string) ($d['nama'] ?? $m->record_key), 'rank' => is_numeric($n) ? (int) $n : null]];
            })->all();
    }

    private ?array $levels = null;

    public function blocked(object $row, array $data): ?string
    {
        $range = $this->payrollMonths($data, []);

        return $range === null ? null : $this->paid((int) $row->employee_id, $range[0], $range[1]);
    }

    /** The months of the warning deduction (a level without a deduction does not feed the payroll). */
    public function payrollMonths(array $data, array $t): ?array
    {
        $level = $this->master('/tingkat_peringatan', (string) ($data['kode_peringatan'] ?? '')) ?? [];
        if ((float) ($level['potongan_tp'] ?? 0) <= 0 || ($data['tanggal_mulai'] ?? '') === '') {
            return null;
        }
        $start = $this->firstMonth($data['tanggal_mulai']);
        $months = (int) ($level['potongan_bulan'] ?? 0);
        $to = match (true) {
            $months > 0 => (new DateTimeImmutable($start.'-01'))->modify('+'.($months - 1).' months')->format('Y-m'),
            $this->policies->value('pay', 'sp_scope') === 'Whole warning period' => max($start, substr((string) ($data['tanggal_akhir'] ?? ''), 0, 7)),
            default => $start,
        };

        return [$start, $to];
    }

    /** The first payroll month of the deduction: issued on or after the cut-off day = the next month. */
    public function firstMonth(string $issued): string
    {
        $cutoff = min(31, max(1, (int) $this->policies->value('pay', 'cutoff') ?: 16));
        $next = $this->policies->value('pay', 'sp_start') !== 'Month of the issue date' && (int) substr($issued, 8, 2) >= $cutoff;

        return $next ? (new DateTimeImmutable(substr($issued, 0, 7).'-01'))->modify('+1 month')->format('Y-m') : substr($issued, 0, 7);
    }
}

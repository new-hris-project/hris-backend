<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * A medical claim approved by HR in ESS and paid upfront by the employee is paid back through the payroll (the user, 05-12-2026:
 * not the C&B diary, but a salary item whose method comes from the medical module).
 * - Final: approved by HR (approved_hrd_at), not rejected or canceled, paid by the employee (pembayaran_muka = Employee).
 * - The amount is the adjusted total (klaim_total_penyesuaian), else the total claimed (klaim_total).
 * - The payroll month is the month of the HR approval, or the first later month whose salary of the employee is not posted yet.
 * - Each claim is one record of /medical_claim_payroll keyed by the ESS id (a text id, so not in ess_links); the amount is in the
 *   private part. A claim comes in Open; HR posts it in the Medical module (ESS Medical Claims) and only then is it Active: the
 *   payroll adds the Active records of a month to the salary item calculated by "Medical Claim (ESS)" (the user, 05-12-2026).
 * - A claim canceled or rejected in ESS after it was taken is Canceled, unless the salary of its month is already posted:
 *   then it stays, with a message for HR to settle it by hand.
 * - A claim of a month that was posted without it (the payroll was calculated before the claim came in) moves to the next month
 *   whose salary is not posted; what the posted payslip paid is marked paid (paid_in). See reconcile().
 * Nothing is written to ESS; ESS is read through its API (EssPullSource, full-api 12-12-2026).
 */
class EssMedicalPull
{
    public const SOURCE = 'trn_medical';

    public const COLLECTION = '/medical_claim_payroll';

    /** the value of "Calculated by another module" (sistem) of the salary item that pays the claims */
    public const METHOD = 'Medical Claim (ESS)';

    public function __construct(private ModuleStore $store, private SalaryVault $vault, private EssPullSource $source)
    {
    }

    /** @return array{taken:int, reversed:int, errors:int} */
    public function run(int $limit = 200): array
    {
        if (! config('hris_ess.enabled')) {
            throw new RuntimeException('ESS is off (HRIS_ESS).');
        }
        /** @var ?int $user */
        $user = DB::connection('hris')->table('users')->where('user_id', (string) config('hris_ess.user'))->where('status', 'Active')->value('id');
        if (! $user) {
            throw new RuntimeException('HRIS_ESS_USER is not an active HRIS user.');
        }
        $out = ['taken' => 0, 'reversed' => 0, 'errors' => 0];
        // an Error record is tried again
        $done = $this->store->query(self::COLLECTION)->where('status', '!=', 'Error')->pluck('record_key')->all();
        $claims = $this->source->final('medical', (string) config('hris_ess.from'), $done, $limit)['rows'] ?? [];
        foreach ($claims as $c) {
            $this->take((object) $c, (int) $user) ? $out['taken']++ : $out['errors']++;
        }
        // before a cancel: a claim that its posted month did not pay is moved on first
        $out['errors'] += $this->reconcile((int) $user);
        $taken = $this->store->query(self::COLLECTION)->whereIn('status', ['Active', 'Open'])->get(['id', 'record_key', 'employee_id', 'status', 'data'])
            ->filter(fn ($r) => empty(json_decode($r->data, true)['ess_canceled']))->keyBy('record_key');
        if ($taken->isNotEmpty()) {
            $gone = array_column($this->source->gone('medical', $taken->keys()->all(), $limit), 'id');
            foreach ($gone as $id) {
                $this->reverse($taken[(string) $id], (int) $user) ? $out['reversed']++ : $out['errors']++;
            }
        }

        return $out;
    }

    private function take(object $c, int $user): bool
    {
        $key = (string) $c->id;
        $data = ['nik' => (string) $c->nik, 'medical_type' => (string) $c->kode_medical_type, 'document_date' => substr((string) $c->tgl_dokumen, 0, 10),
            'approved_at' => substr((string) $c->approved_hrd_at, 0, 19)];
        try {
            DB::connection('hris')->transaction(function () use ($c, $key, $data, $user) {
                $e = DB::connection('hris')->table('employees')->where('employee_no', (string) $c->nik)->lockForUpdate()->first()
                    ?? throw new RuntimeException('The employee '.$c->nik.' is not in HRIS.');
                $amount = (int) ($c->klaim_total_penyesuaian ?? $c->klaim_total ?? 0);
                if ($amount <= 0) {
                    throw new RuntimeException('The claim has no amount.');
                }
                $data['periode'] = $this->openMonth((int) $e->id, substr((string) $c->approved_hrd_at, 0, 7));
                // since when the claim waits for this month: a payroll calculated before it cannot have it
                $data['since'] = HrisTime::now();
                $this->save($key, $e, 'Open', $data, ['amount' => (string) $amount], $user);
            });

            return true;
        } catch (Throwable $e) {
            $this->save($key, null, 'Error', $data + ['message' => mb_substr($e->getMessage(), 0, 1000)], [], $user);

            return false;
        }
    }

    private function reverse(object $r, int $user): bool
    {
        $data = json_decode($r->data, true) ?: [];
        $now = ['updated_at' => HrisTime::now(), 'updated_by' => $user];
        // a claim not posted yet was never paid
        if ($r->status === 'Active' && $r->employee_id && $this->posted((int) $r->employee_id, (string) $data['periode'])) {
            // already paid: HRIS does not take it back by itself; once only
            $data['ess_canceled'] = true;
            $data['message'] = 'Canceled in ESS after it was paid in the payroll of '.$data['periode'].': settle it by hand (Other Income & Deduction).';
            DB::connection('hris')->table('module_records')->where('id', $r->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] + $now);

            return false;
        }
        DB::connection('hris')->table('module_records')->where('id', $r->id)->update(['status' => 'Canceled', 'version' => DB::raw('version + 1')] + $now);

        return true;
    }

    /**
     * The claims of a month whose salary is posted: what the posted payslip paid on the items of "Medical Claim (ESS)" is
     * compared with the claims (the user, 05-12-2026). Paid claims are marked paid; claims that came in after the payroll was
     * calculated, and were not paid, move to the next month whose salary is not posted. When the amounts do not tell which
     * claims were paid, nothing moves (a claim is never paid twice) and HR gets a message.
     *
     * @return int the months that need HR, each counted once
     */
    private function reconcile(int $user): int
    {
        $problems = 0;
        $groups = $this->store->query(self::COLLECTION)->where('status', 'Active')->whereNotNull('employee_id')->orderBy('id')->get()
            ->each(fn ($r) => $r->fields = $this->store->fields($r))->groupBy(fn ($r) => $r->employee_id.'|'.$r->fields['periode']);
        $codes = null;
        foreach ($groups as $records) {
            $employee = (int) $records[0]->employee_id;
            $month = (string) $records[0]->fields['periode'];
            $result = $this->postedResult($employee, $month);
            if (! $result) {
                // not posted (any more, after an unpost): the payroll pays them when it is calculated again
                foreach ($records->filter(fn ($r) => isset($r->fields['paid_in'])) as $r) {
                    $this->change($r, ['paid_in' => null], $user);
                }

                continue;
            }
            if ($records->every(fn ($r) => ($r->fields['paid_in'] ?? null) === $month)) {
                continue;
            }
            $codes ??= $this->medicalCodes();
            $paid = $this->paidOnSlip($result, $employee, $codes);
            $sum = fn ($list) => Q::add(0, ...$list->map(fn ($r) => (string) $r->fields['amount'])->all());
            // taken before the payroll was calculated
            $before = $records->filter(fn ($r) => (string) ($r->fields['since'] ?? $r->created_at) <= (string) $result->created_at);
            [$keep, $move] = match (true) {
                Q::cmp($paid, $sum($records)) === 0 => [$records, collect()],
                Q::cmp($paid, $sum($before)) === 0 => [$before, $records->diffKeys($before)],
                Q::zero($paid) => [collect(), $records],
                default => [null, null],
            };
            if ($keep === null) {
                $text = "The payroll of $month paid ".Q::text($paid).' on the medical claim items, which does not match the claims of the month: check by hand which were paid.';
                // once: a message already given is not counted again
                if ($records->contains(fn ($r) => ($r->fields['message'] ?? '') !== $text)) {
                    $records->each(fn ($r) => $this->change($r, ['message' => $text], $user));
                    $problems++;
                }

                continue;
            }
            foreach ($keep as $r) {
                $this->change($r, ['paid_in' => $month, 'message' => null], $user);
            }
            foreach ($move as $r) {
                $to = $this->openMonth($employee, $month);
                $this->change($r, ['periode' => $to, 'since' => HrisTime::now(), 'paid_in' => null,
                    'message' => "Not paid in the payroll of $month (calculated before the claim came in): moved to $to."], $user);
            }
        }

        return $problems;
    }

    /**
     * HR posts claims in the Medical module: Open becomes Active, for the month of the claim or the first later month whose
     * salary is not posted. Only posted claims are paid by the payroll (the user, 05-12-2026).
     *
     * @return int the claims posted
     */
    public function post(array $ids, int $user): int
    {
        $n = 0;
        foreach ($this->store->query(self::COLLECTION)->whereIn('id', $ids)->where('status', 'Open')->whereNotNull('employee_id')->lockForUpdate()->get() as $r) {
            $f = $this->store->fields($r);
            $this->change($r, ['periode' => $this->openMonth((int) $r->employee_id, (string) $f['periode']), 'since' => HrisTime::now(),
                'posted_at' => HrisTime::now(), 'posted_by' => $user, 'message' => null], $user);
            DB::connection('hris')->table('module_records')->where('id', $r->id)->update(['status' => 'Active']);
            $n++;
        }

        return $n;
    }

    /**
     * Back to Open, only while the payroll of its month is not posted and it is not paid.
     *
     * @return int the claims unposted
     */
    public function unpost(array $ids, int $user): int
    {
        $n = 0;
        foreach ($this->store->query(self::COLLECTION)->whereIn('id', $ids)->where('status', 'Active')->whereNotNull('employee_id')->lockForUpdate()->get() as $r) {
            $f = $this->store->fields($r);
            if (isset($f['paid_in']) || $this->posted((int) $r->employee_id, (string) $f['periode'])) {
                continue;
            }
            $this->change($r, ['posted_at' => null, 'posted_by' => null], $user);
            DB::connection('hris')->table('module_records')->where('id', $r->id)->update(['status' => 'Open']);
            $n++;
        }

        return $n;
    }

    /** the posted salary result of a month, the latest one */
    private function postedResult(int $employee, string $month): ?object
    {
        return DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee)
            ->where('r.status', 'Posted')->where('p.type', 'Salary')->where('p.period', $month)->orderByDesc('r.id')->first(['r.id', 'r.created_at']);
    }

    /** @return string[] the salary items calculated by "Medical Claim (ESS)" */
    private function medicalCodes(): array
    {
        $codes = [];
        foreach (DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->get(['record_key', 'data']) as $m) {
            $data = $this->vault->openJson(json_decode($m->data, true) ?: [], SalaryVault::purpose('master_records.data', '/komponen_gaji|'.$m->record_key));
            if (($data['sistem'] ?? '') === self::METHOD) {
                $codes[] = (string) $m->record_key;
            }
        }

        return $codes;
    }

    /** what the posted payslip paid on the medical claim items */
    private function paidOnSlip(object $result, int $employee, array $codes): BigRational
    {
        if (! $codes) {
            return Q::n(0);
        }
        $lines = DB::connection('hris')->table('payroll_result_lines')->where('result_id', $result->id)->whereIn('item_code', $codes)->where('kind', 'Income')->pluck('amount_encrypted');

        return Q::add(0, ...$lines->map(fn ($a) => (string) $this->vault->open(SalaryVault::purpose('payroll_result_lines.amount', $employee), $a))->all());
    }

    /** changes the plain part of a record; a null value is taken out */
    private function change(object $r, array $values, int $user): void
    {
        $data = array_filter(array_merge(json_decode($r->data, true) ?: [], $values), fn ($v) => $v !== null);
        DB::connection('hris')->table('module_records')->where('id', $r->id)->update(['data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user]);
        $r->data = json_encode((object) $data);
    }

    /** the month of the approval, or the first later month whose salary is not posted */
    private function openMonth(int $employee, string $month): string
    {
        while ($this->posted($employee, $month)) {
            $month = date('Y-m', strtotime($month.'-01 +1 month'));
        }

        return $month;
    }

    private function posted(int $employee, string $month): bool
    {
        return DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')
            ->where('r.employee_id', $employee)->where('r.status', 'Posted')->where('p.type', 'Salary')->where('p.period', $month)->exists();
    }

    private function save(string $key, ?object $e, string $status, array $data, array $private, int $user): void
    {
        $values = $this->store->columns(self::COLLECTION, $key, $data, $private) + ['status' => $status, 'employee_id' => $e?->id, 'company_code' => $e?->company_code,
            'location_code' => $e?->physical_location_code, 'department_code' => $e?->department_code, 'job_level_code' => $e?->job_level_code,
            'record_date' => $data['document_date'] ?: null];
        $old = $this->store->query(self::COLLECTION)->where('record_key', $key)->first(['id']);
        if ($old) {
            DB::connection('hris')->table('module_records')->where('id', $old->id)->update($values + ['version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user]);
        } else {
            DB::connection('hris')->table('module_records')->insert($values + ['collection' => self::COLLECTION, 'record_key' => $key, 'created_at' => HrisTime::now(), 'created_by' => $user]);
        }
    }
}

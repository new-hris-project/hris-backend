<?php

namespace App\Services\Hris\Transactions;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\Payroll\Rules;
use Illuminate\Support\Facades\DB;

/**
 * Ends a posted Salary by Schedule early (the user, 11-12-2026): by the button End Schedule, or when a new loan starts a spare part
 * while an older schedule of the same item still runs. The schedule then ends on the last day of a month; months after it must
 * not be in a posted payroll yet. The old end is kept in the record, so a loan that is unposted gives it back.
 */
class ScheduleEnd
{
    public function __construct(private PayrollLock $payroll) {}

    /** @return string the old end date */
    public function end(int $id, string $to, object $user, string $why, ?int $loan = null): string
    {
        $db = DB::connection('hris');
        $t = $db->table('transactions')->where('id', $id)->where('type', '/salary_by_schedule')->lockForUpdate()->first(['id', 'employee_id', 'status', 'effective_date', 'effective_to', 'data', 'version'])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This schedule is not found.');
        if ($t->status !== 'Posted') {
            throw new HrisStop(409, 'STATUS', 'Only a posted schedule can be ended.');
        }
        $to = Rules::last(substr($to, 0, 7));
        $old = (string) ($t->effective_to ?? '');
        if ($to < Rules::last(substr((string) $t->effective_date, 0, 7)) || ($old !== '' && $to >= $old)) {
            throw new HrisStop(422, 'DATE', 'Choose a month from '.substr((string) $t->effective_date, 0, 7).' and before the end now ('.($old === '' ? 'open' : substr($old, 0, 7)).').');
        }
        $after = Rules::month(substr($to, 0, 7), 1);
        $paid = $this->payroll->posted((int) $t->employee_id, $after, $old === '' ? null : substr($old, 0, 7));
        if ($paid) {
            throw new HrisStop(409, 'PAID', 'Payroll '.implode(', ', $paid).' is already posted with this schedule. Unpost that payroll first.');
        }
        $data = json_decode((string) $t->data, true) ?: [];
        $data['tanggal_akhir'] = $to;
        $data['_ended'] = ['was' => $old, 'at' => HrisTime::now(), 'by' => $user->id, 'why' => mb_substr($why, 0, 500)] + ($loan ? ['loan' => $loan] : []);
        $db->table('transactions')->where('id', $id)->update(['effective_to' => $to, 'data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'version' => $t->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        $db->table('transaction_lines')->where('transaction_id', $id)->update(['effective_to' => $to]);

        return $old;
    }

    /** Gives back the end of the schedules that a loan ended (the loan or its spare part is unposted). */
    public function restoreFor(int $loan, object $user): void
    {
        $db = DB::connection('hris');
        foreach ($db->table('transactions')->where('type', '/salary_by_schedule')->where('status', 'Posted')
            ->whereRaw("JSON_VALUE(data, '$._ended.loan') = ?", [(string) $loan])->lockForUpdate()->get(['id', 'data', 'version']) as $t) {
            $data = json_decode((string) $t->data, true) ?: [];
            $was = (string) ($data['_ended']['was'] ?? '');
            $data['tanggal_akhir'] = $was === '' ? null : $was;
            unset($data['_ended']);
            $db->table('transactions')->where('id', $t->id)->update(['effective_to' => $was === '' ? null : $was,
                'data' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'version' => $t->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            $db->table('transaction_lines')->where('transaction_id', $t->id)->update(['effective_to' => $was === '' ? null : $was]);
        }
    }

    /** The posted schedules of an item that started before $from and still run on it (older than a new spare part). @return int[] */
    public function older(int $employee, string $code, string $from): array
    {
        return DB::connection('hris')->table('transactions as t')->join('transaction_lines as l', 'l.transaction_id', '=', 't.id')
            ->where('t.type', '/salary_by_schedule')->where('t.status', 'Posted')->where('t.employee_id', $employee)->where('l.item_code', $code)
            ->where('t.effective_date', '<', $from)->where(fn ($q) => $q->whereNull('t.effective_to')->orWhere('t.effective_to', '>=', $from))
            ->lockForUpdate()->distinct()->pluck('t.id')->map(fn ($v) => (int) $v)->all();
    }
}

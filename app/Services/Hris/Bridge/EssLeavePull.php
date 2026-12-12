<?php

namespace App\Services\Hris\Bridge;

use App\Http\Controllers\Hris\HrisStop;
use App\Http\Controllers\Hris\TransactionController;
use App\Services\Hris\HrisTime;
use App\Services\Hris\LeaveService;
use App\Services\Hris\SessionService;
use App\Services\Hris\Transactions\LeaveModule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\InputBag;
use Throwable;

/**
 * Leave approved in the ESS of the other team becomes Schedule Leave & Absence in HRIS (the user, 04-12-2026).
 * ESS keeps its own request, approval and balance; HRIS only takes the result, so payroll and the leave balance of HRIS see it.
 * - A request is final when it is approved, and also approved by the final approver when it has unpaid (potong_gaji) days;
 *   it is not rejected or canceled.
 * - Its days become HRIS transactions, one per run of working days of the same kind: unpaid days are "Absence (unpaid)",
 *   days of the balance or borrowed are "Annual Leave", days without the balance (special leave) are "Paid Permit". ESS already checked the balance and the notice, so HRIS takes it as it is.
 * - Each is saved, approved and posted with the rights of the HRIS user of HRIS_ESS_USER, once (ess_links).
 * - A request canceled in ESS after it was taken is unposted, unapproved and canceled in HRIS.
 * Nothing is written to ESS. full-api (12-12-2026): ESS is read through its API (EssPullSource), not its database.
 */
class EssLeavePull
{
    public const SOURCE = 'trn_cuti';

    /** the kind of hris/pull_final of ESS */
    protected const KIND = 'leave';

    protected const LABEL = 'ESS leave #';

    protected const TYPE = '/leave_schedule';

    protected const UNPAID = 'Absence (unpaid)';

    protected const PAID = 'Paid Permit';

    public function __construct(protected SessionService $sessions, protected LeaveService $leave, protected EssPullSource $source)
    {
    }

    /** @return array{taken:int, reversed:int, errors:int} */
    public function run(int $limit = 200): array
    {
        if (! config('hris_ess.enabled')) {
            throw new RuntimeException('ESS is off (HRIS_ESS).');
        }
        $user = $this->sessions->userQuery()->where('u.user_id', (string) config('hris_ess.user'))->first();
        if (! $user || $user->status !== 'Active' || $user->group_status !== 'Active') {
            throw new RuntimeException('HRIS_ESS_USER is not an active HRIS user.');
        }
        $out = ['taken' => 0, 'reversed' => 0, 'errors' => 0];
        foreach ($this->finalNotTaken($limit) as $head) {
            $this->take($head, $user) ? $out['taken']++ : $out['errors']++;
        }
        foreach ($this->canceledTaken($limit) as $sourceId) {
            $this->reverse((int) $sourceId, $user) ? $out['reversed']++ : $out['errors']++;
        }

        return $out;
    }

    /** the final requests not taken yet, each with its days (ESS: hris/pull_final) */
    protected function finalNotTaken(int $limit): array
    {
        $done = DB::connection('hris')->table('ess_links')->where('source', static::SOURCE)->where('state', '!=', 'error')->distinct()->pluck('source_id')->all();

        return array_map(fn (array $r) => (object) $r, $this->source->final(static::KIND, (string) config('hris_ess.from'), $done, $limit)['rows'] ?? []);
    }

    /** the requests taken and posted that were canceled or rejected in ESS since (ESS: hris/pull_gone) */
    protected function canceledTaken(int $limit): array
    {
        $taken = DB::connection('hris')->table('ess_links')->where('source', static::SOURCE)->where('state', 'posted')->distinct()->pluck('source_id')->all();

        return array_column($this->source->gone(static::KIND, $taken, $limit), 'id');
    }

    /** the days in runs: the same kind, and no working day between two days that is not in the request */
    protected function runs(object $head): array
    {
        $runs = [];
        foreach ($head->days as $d) {
            $d = (object) $d;
            $date = substr((string) $d->date, 0, 10);
            // ESS: plafon = the balance, pinjam = borrowed from the balance, potong_gaji = unpaid, empty = leave without the balance (special leave)
            $kind = match ($d->tipe) { 'potong_gaji' => self::UNPAID, 'plafon', 'pinjam' => LeaveService::ANNUAL, default => self::PAID };
            $i = count($runs) - 1;
            if ($i >= 0 && $runs[$i]['jenis'] === $kind && $this->leave->workDays($runs[$i]['mulai'], $date) === $runs[$i]['n'] + 1) {
                $runs[$i]['akhir'] = $date;
                $runs[$i]['n']++;
            } else {
                $runs[] = ['jenis' => $kind, 'mulai' => $date, 'akhir' => $date, 'n' => 1];
            }
        }

        return $runs;
    }

    protected function take(object $head, object $user): bool
    {
        // an old error row is overwritten by the parts below (the application account may not delete rows)
        $part = 0;
        try {
            LeaveModule::$checked = true;
            // all the parts of a request, or none
            DB::connection('hris')->transaction(fn () => $this->parts($head, $user, $part));

            return true;
        } catch (Throwable $e) {
            $this->link((int) $head->id, 1, null, 'error', 'part '.max(1, $part).': '.$this->message($e));

            return false;
        } finally {
            LeaveModule::$checked = false;
        }
    }

    protected function parts(object $head, object $user, int &$part): void
    {
        foreach ($this->runs($head) as $run) {
            $part++;
            $hash = md5('ess|'.static::SOURCE.'|'.$head->id.'|'.$part);
            $body = ['type' => self::TYPE, 'employee_no' => (string) $head->nik,
                'request_id' => substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-a'.substr($hash, 17, 3).'-'.substr($hash, 20, 12),
                'data' => ['jenis' => $run['jenis'], 'hari' => $run['hari'] ?? 'Full Day', 'mulai' => $run['mulai'], 'akhir' => $run['akhir'],
                    'ket' => mb_substr(static::LABEL.$head->id.': '.trim((string) $head->reason), 0, 1000)]];
            $row = $this->call($user, 'store', $body);
            foreach (['Open' => 'approve', 'Approved' => 'post'] as $from => $action) {
                if ($row['status'] === $from) {
                    $row = $this->call($user, 'action', ['version' => (int) $row['version']], $row['id'], $action);
                }
            }
            $this->link((int) $head->id, $part, (int) $row['id'], 'posted');
        }
    }

    protected function reverse(int $sourceId, object $user): bool
    {
        $links = DB::connection('hris')->table('ess_links')->where('source', static::SOURCE)->where('source_id', $sourceId)->where('state', 'posted')->orderByDesc('part')->get();
        foreach ($links as $l) {
            try {
                $row = $this->call($user, 'show', [], $l->transaction_id);
                foreach (['Posted' => 'unpost', 'Approved' => 'unapprove', 'Open' => 'cancel'] as $from => $action) {
                    if ($row['status'] === $from) {
                        $row = $this->call($user, 'action', ['version' => (int) $row['version'], 'reason' => 'Canceled in ESS'], $l->transaction_id, $action);
                    }
                }
                DB::connection('hris')->table('ess_links')->where('id', $l->id)->update(['state' => 'reversed', 'message' => null, 'updated_at' => HrisTime::now()]);
            } catch (Throwable $e) {
                DB::connection('hris')->table('ess_links')->where('id', $l->id)->update(['message' => $this->message($e), 'updated_at' => HrisTime::now()]);

                return false;
            }
        }

        return true;
    }

    /** the transaction screens of HRIS, as HR would use them, with the rights of the ESS user */
    protected function call(object $user, string $method, array $body, ?int $id = null, ?string $action = null): array
    {
        $r = Request::create('/hris-api/transactions', $method === 'show' ? 'GET' : 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $r->setJson(new InputBag($body));
        $r->attributes->set('hris_user', $user);
        $c = app(TransactionController::class);
        $response = match ($method) {
            'store' => $c->store($r),
            'show' => $c->show($r, (string) $id),
            default => $c->action($r, (string) $id, $action),
        };

        return $response->getData(true)['data'];
    }

    protected function link(int $sourceId, int $part, ?int $transaction, string $state, ?string $message = null): void
    {
        DB::connection('hris')->table('ess_links')->updateOrInsert(['source' => static::SOURCE, 'source_id' => $sourceId, 'part' => $part],
            ['transaction_id' => $transaction, 'state' => $state, 'message' => $message, 'created_at' => HrisTime::now(), 'updated_at' => HrisTime::now()]);
    }

    protected function message(Throwable $e): string
    {
        $text = $e instanceof ValidationException ? collect($e->errors())->map(fn ($m, $k) => "$k: ".implode(' ', $m))->implode('; ')
            : ($e instanceof HrisStop ? $e->getMessage() : class_basename($e).': '.$e->getMessage().' @'.basename($e->getFile()).':'.$e->getLine());

        return mb_substr($text, 0, 1000);
    }
}

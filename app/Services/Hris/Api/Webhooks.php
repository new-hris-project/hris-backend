<?php

namespace App\Services\Hris\Api;

use App\Services\Hris\SensitiveData;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Webhooks of API v1 (docs/KONTRAK-API-FULL-API.md part 6).
 * scan() finds the events by comparing with what it saw last time (webhook_watch), so no screen of HRIS has to call it:
 * - employee.created: a new employee record appeared (a New Employee was posted); api-users-new makes the login
 *   (Evan, 11-12-2026);
 * - employee.deactivated / employee.reactivated: the login state (part 2.2) of an employee changed (a posted termination
 *   whose date passed, an unposted one, or the day after the resign date);
 * - employee.changed: the employee record changed (PCN, Personal Data Change, any save);
 * - master.changed: a master of the API changed (one event per master name);
 * - payslip.published: a payroll run became Posted or Paid.
 * The first scan only remembers the present state.
 * send() posts the due deliveries with an HMAC signature and tries again after 1, 5, 30, 120 and 720 minutes.
 * The body holds keys only (NIK, master name, period), never sensitive data.
 */
class Webhooks
{
    public const EVENTS = ['employee.created', 'employee.deactivated', 'employee.reactivated', 'employee.changed', 'master.changed', 'payslip.published'];

    public function __construct(private SensitiveData $sensitive, private ApiEmployees $employees)
    {
    }

    private function db(): Connection
    {
        return DB::connection('hris');
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s.v');
    }

    /** one delivery per active subscription of the event; @return int deliveries made */
    public function emit(string $event, array $data): int
    {
        $subs = $this->db()->table('webhook_subscriptions')->where('active', true)->get(['client_name', 'events'])
            ->filter(fn ($s) => in_array($event, json_decode((string) $s->events, true) ?: [], true));
        $now = $this->now();
        $rows = [];
        foreach ($subs as $s) {
            $id = (string) Str::uuid();
            $rows[] = ['delivery_id' => $id, 'client_name' => $s->client_name, 'event' => $event, 'status' => 'Pending', 'attempts' => 0,
                'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                'body' => json_encode(['event' => $event, 'id' => $id, 'occurred_at' => now('Asia/Jakarta')->toIso8601String(), 'data' => $data],
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }
        if ($rows) {
            $this->db()->table('webhook_deliveries')->insert($rows);
        }

        return count($rows);
    }

    /** @return array<string, string> */
    private function watched(string $prefix): array
    {
        return $this->db()->table('webhook_watch')->where('watch_key', 'like', $prefix.'%')->pluck('value', 'watch_key')->all();
    }

    private function remember(array $values): void
    {
        $now = $this->now();
        foreach (array_chunk($values, 500, true) as $part) {
            $this->db()->table('webhook_watch')->upsert(array_map(fn ($k, $v) => ['watch_key' => $k, 'value' => $v, 'updated_at' => $now], array_keys($part), $part),
                ['watch_key'], ['value', 'updated_at']);
        }
    }

    /** @return array<string, int> events made per kind */
    public function scan(): array
    {
        $out = array_fill_keys(self::EVENTS, 0);
        $first = ! $this->db()->table('webhook_watch')->where('watch_key', 'mark:started')->exists();

        // login state per employee
        $seen = $this->watched('login:');
        $changed = [];
        $created = [];
        foreach ($this->db()->table('employees')->orderBy('id')->cursor(['employee_no', 'employment_status', 'resign_date']) as $e) {
            $now = $this->employees->status($e)['can_login'] ? '1' : '0';
            $k = 'login:'.$e->employee_no;
            if (($seen[$k] ?? null) !== $now) {
                if (! $first && ! isset($seen[$k])) {
                    $this->emit('employee.created', ['employee_no' => (string) $e->employee_no]);
                    $out['employee.created']++;
                    $created[(string) $e->employee_no] = true;
                } elseif (! $first) {
                    $ev = $now === '1' ? 'employee.reactivated' : 'employee.deactivated';
                    $this->emit($ev, ['employee_no' => (string) $e->employee_no]);
                    $out[$ev]++;
                }
                $changed[$k] = $now;
            }
        }
        $this->remember($changed);

        // changed employees and masters since the last scan
        $marks = $this->watched('mark:');
        $top = (string) $this->db()->table('employees')->max('updated_at');
        if (! $first && isset($marks['mark:employees']) && $top > $marks['mark:employees']) {
            foreach ($this->db()->table('employees')->where('updated_at', '>', $marks['mark:employees'])->orderBy('id')->pluck('employee_no') as $no) {
                if (isset($created[(string) $no])) {
                    continue; // a new employee is sent as employee.created only
                }
                $out['employee.changed'] += $this->emit('employee.changed', ['employee_no' => (string) $no]) > 0 ? 1 : 0;
            }
        }
        $names = array_flip(ApiMasters::NAMES);
        $topMaster = (string) $this->db()->table('master_records')->whereIn('collection', array_keys($names))->max('updated_at');
        if (! $first && isset($marks['mark:masters']) && $topMaster > $marks['mark:masters']) {
            foreach ($this->db()->table('master_records')->whereIn('collection', array_keys($names))->where('updated_at', '>', $marks['mark:masters'])
                ->distinct()->pluck('collection') as $c) {
                $out['master.changed'] += $this->emit('master.changed', ['name' => $names[$c]]) > 0 ? 1 : 0;
            }
        }

        // payroll runs that became Posted or Paid
        $runs = $this->watched('payroll:');
        $state = [];
        foreach ($this->db()->table('payroll_runs')->get(['id', 'type', 'code', 'period', 'status']) as $r) {
            $k = 'payroll:'.$r->id;
            $was = $runs[$k] ?? null;
            if ($was !== $r->status) {
                if (! $first && in_array($r->status, ['Posted', 'Paid'], true) && ! in_array($was, ['Posted', 'Paid'], true)) {
                    $out['payslip.published'] += $this->emit('payslip.published', ['period' => $r->period, 'type' => $r->type, 'code' => $r->code]) > 0 ? 1 : 0;
                }
                $state[$k] = (string) $r->status;
            }
        }
        $this->remember($state + ['mark:employees' => $top !== '' ? $top : ($marks['mark:employees'] ?? ''),
            'mark:masters' => $topMaster !== '' ? $topMaster : ($marks['mark:masters'] ?? ''), 'mark:started' => '1']);

        return $out;
    }

    public static function hostAllowed(string $url): bool
    {
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));

        return in_array($p['scheme'] ?? '', ['https', 'http'], true) && $host !== '' && ! isset($p['user'])
            && in_array($host, array_map('strtolower', config('hris_api.webhook_hosts')), true);
    }

    /** @return array<string, int> */
    public function send(int $limit = 200): array
    {
        $out = ['sent' => 0, 'retry' => 0, 'failed' => 0];
        $subs = $this->db()->table('webhook_subscriptions')->get()->keyBy('client_name');
        $waits = config('hris_api.webhook_retry_minutes');
        $due = $this->db()->table('webhook_deliveries')->where('status', 'Pending')->where('next_attempt_at', '<=', $this->now())
            ->orderBy('id')->limit($limit)->get();
        foreach ($due as $d) {
            $sub = $subs[$d->client_name] ?? null;
            $status = null;
            $error = null;
            if (! $sub || ! $sub->active) {
                $error = 'The subscription is stopped.';
            } elseif (! self::hostAllowed((string) $sub->url)) {
                $error = 'The host is not in HRIS_WEBHOOK_HOSTS.';
            } else {
                try {
                    $secret = (string) $this->sensitive->open('webhook:'.$sub->client_name, $sub->secret_encrypted);
                    $res = Http::timeout(config('hris_api.webhook_timeout'))->withoutRedirecting()->withHeaders([
                        'X-HRIS-Event' => $d->event, 'X-HRIS-Delivery' => $d->delivery_id,
                        'X-HRIS-Signature' => 'sha256='.hash_hmac('sha256', $d->body, $secret),
                    ])->withBody($d->body, 'application/json')->post($sub->url);
                    $status = $res->status();
                    $error = $res->successful() ? null : 'Answered '.$status.'.';
                } catch (Throwable $e) {
                    $error = 'Not reached: '.class_basename($e).'.';
                }
            }
            $attempts = (int) $d->attempts + 1;
            $final = $error !== null && ($attempts > count($waits) || ! $sub || ! $sub->active);
            $values = ['attempts' => $attempts, 'last_status' => $status, 'last_error' => $error, 'updated_at' => $this->now()];
            if ($error === null) {
                $values['status'] = 'Sent';
                $out['sent']++;
            } elseif ($final) {
                $values['status'] = 'Failed';
                $out['failed']++;
                Log::warning('HRIS webhook failed for good: '.$d->client_name.' '.$d->event.' '.$d->delivery_id);
            } else {
                $values['next_attempt_at'] = now()->addMinutes($waits[$attempts - 1])->format('Y-m-d H:i:s.v');
                $out['retry']++;
            }
            $this->db()->table('webhook_deliveries')->where('id', $d->id)->update($values);
        }

        return $out;
    }
}

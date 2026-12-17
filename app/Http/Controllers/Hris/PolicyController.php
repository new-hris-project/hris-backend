<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The policies of the Setup menu. Their fields come from resources/hris/policies.json (made from the screens of port 3100).
 * Every signed-in user can read them, because the forms follow them. Posted payroll keeps what it was calculated with.
 */
class PolicyController extends HrisController
{
    private const COLLECTION = '/policy';

    /** field => lowest and highest value */
    private const RANGE = ['retire_age' => [40, 70], 'cutoff' => [1, 31], 'daily_cutoff' => [1, 28], 'penalty_div' => [1, 31], 'bpc_month' => [1, 12], 'thr_join_day' => [0, 31], 'thr_min_mos' => [0, 120], 'thr_min_days' => [0, 31]];

    public function index(Request $request)
    {
        $this->user($request);

        return $this->ok($this->db()->table('master_records')->where('collection', self::COLLECTION)->whereIn('record_key', array_keys($this->policies()))
            ->orderBy('record_key')->get(['record_key', 'version', 'data', 'updated_at'])->map(fn ($r) => $this->view($r))->all());
    }

    /**
     * The last number issued by each automatic numbering, per reset period ("all" or the year), for the preview of
     * the next number in Setup › Policy. Reading it changes nothing: the number is only taken when a record is saved.
     *
     * @return JsonResponse {"emp": {"pcn": {"2026": 1}, "empid": {"all": 1}}, ...}
     */
    public function numbers(Request $request): JsonResponse
    {
        $this->user($request);
        $keys = [];
        foreach ($this->policies() as $key => $policy) {
            foreach ($policy['numbering'] ?? [] as $setting) {
                $keys[] = "$key.$setting";
            }
        }
        $out = [];
        foreach ($this->db()->table('number_sequences')->whereIn('sequence_key', $keys)->get(['sequence_key', 'reset_key', 'last_number']) as $row) {
            [$key, $setting] = explode('.', $row->sequence_key, 2);
            $out[$key][$setting][$row->reset_key] = (int) $row->last_number;
        }

        return $this->ok((object) $out);
    }

    /** Only the fields that are sent are changed. The version is 0 for a policy that still has the default settings. */
    public function update(Request $request, string $key)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:0'], 'data' => ['required', 'array', 'min:1', 'max:60']]);
        $policy = $this->policies()[$key] ?? throw new HrisStop(404, 'NOT_FOUND', 'This policy is not found.');
        $this->allow($request, $policy['menu'], [$policy['menu']], 'Edit');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($v, $key, $policy, $me) {
            $new = $this->check($policy, $v['data']);
            $where = ['collection' => self::COLLECTION, 'record_key' => $key];
            $old = $this->db()->table('master_records')->where($where)->lockForUpdate()->first();
            $before = $old ? json_decode($old->data, true) ?: [] : [];
            $changed = $new;
            if (isset($new['num'])) {
                $new['num'] += $before['num'] ?? [];
            }
            $after = json_encode((object) ($new + $before), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($old) {
                $this->saveVersion('master_records', $old->id, $v['version'], ['data' => $after], $me);
            } elseif ((int) $v['version'] !== 0 || ! $this->db()->table('master_records')->insertOrIgnore($where + ['name' => $key, 'status' => 'Active', 'data' => $after, 'created_at' => HrisTime::now(), 'created_by' => $me->id])) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this policy. Reload the page and try again.');
            }
            $this->audit->add(['action' => 'Edit', 'route' => $policy['menu'], 'record' => "Policy $key", 'before' => array_intersect_key($before, $changed), 'after' => $changed], $me);

            return $this->view($this->db()->table('master_records')->where($where)->first(['record_key', 'version', 'data', 'updated_at']));
        }));
    }

    private function check(array $policy, array $in): array
    {
        $errors = $out = [];
        foreach ($in as $k => $x) {
            if ($k === 'num' || in_array($k, $policy['numbering'], true)) {
                if (! $this->numbering($policy, $k === 'num' ? $x : [$k => $x])) {
                    $errors[$k] = ['The numbering is not correct.'];
                }
                $out[$k] = $x;

                continue;
            }
            $f = $policy['fields'][$k] ?? null;
            $text = is_string($x) || is_int($x) || is_float($x) ? trim((string) $x) : ($x === null ? '' : null);
            if ($f === null || $text === null) {
                $errors[$k] = ['This setting is not known.'];

                continue;
            }
            $error = $this->problem($k, $f, $text);
            if ($error !== null) {
                $errors[$k] = [$error];
            }
            $out[$k] = $f['type'] === 'num' ? (float) $text + 0 : $text;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    private function problem(string $k, array $f, string $text): ?string
    {
        if (isset($f['master'])) {
            $f['options'] = $this->db()->table('master_records')->where('collection', $f['master'])->where('status', 'Active')->pluck('name')->all();
        } elseif ($f['type'] === 'bool') {
            $f['options'] = ['Yes', 'No'];
        }
        if (isset($f['options'])) {
            return in_array($text, $f['options'], true) ? null : 'Choose one of the options.';
        }
        if ($f['type'] === 'num') {
            [$low, $high] = self::RANGE[$k] ?? [0, 999999];

            return preg_match('/^[0-9]{1,6}(\.[0-9]{1,4})?$/D', $text) && $text >= $low && $text <= $high ? null : "Enter a number from $low to $high.";
        }
        if ($f['type'] === 'date') {
            return preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/D', $text) ? null : 'Use a correct date.';
        }
        if (in_array($k, ['tp_code', 'ik_code', 'bpc_code'], true)
            && ! $this->db()->table('master_records')->where(['collection' => '/komponen_gaji', 'record_key' => $text, 'status' => 'Active'])->exists()) {
            return 'This salary item is not found or not active.';
        }

        return mb_strlen($text) > 500 ? 'Use at most 500 characters.' : null;
    }

    private function numbering(array $policy, mixed $sets): bool
    {
        if (! is_array($sets) || ! $sets) {
            return false;
        }
        foreach ($sets as $name => $n) {
            if (! in_array($name, $policy['numbering'], true) || ! is_array($n) || array_diff_key($n, ['method' => 1, 'fmt' => 1, 'dig' => 1, 'reset' => 1])
                || ! in_array($n['method'] ?? 'Automatic', ['Automatic', 'Manual'], true) || ! in_array($n['reset'] ?? null, ['Yearly', 'Never'], true)
                || ! is_string($n['fmt'] ?? null) || ! preg_match('#^[A-Za-z0-9/._{}-]{0,20}$#D', $n['fmt']) || ! in_array((string) json_encode($n['dig'] ?? null), array_map(strval(...), range(1, 10)), true)) {
                return false;
            }
        }

        return true;
    }

    private function view(object $r): array
    {
        return ['key' => $r->record_key, 'version' => $r->version, 'updated_at' => $r->updated_at, 'data' => (object) (json_decode($r->data, true) ?: [])];
    }

    private function policies(): array
    {
        return json_decode(file_get_contents(resource_path('hris/policies.json')), true, 16, JSON_THROW_ON_ERROR);
    }
}

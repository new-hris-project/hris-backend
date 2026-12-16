<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * At most a few people hold the Administrator role (the user, 16-12-2026): the active users of all active groups of type
 * Administrator together. The maximum is the Sign-in Rules setting "admins" (default 3); only an Administrator changes it.
 * Counted: status Active, also when the user ID expired or the employee left, because the user still holds the role and gets
 * it back by a date only; Inactive frees the place. Open users cannot sign in: they count when they are activated.
 * Company Administrator groups do not count (they are limited to their companies).
 * Every change that can raise the number takes a snapshot first (after the Administrator groups are locked), changes,
 * then calls check(): a change that raises the number above the maximum is refused and rolled back.
 */
class AdministratorLimit
{
    public function __construct(private SecuritySettings $settings)
    {
    }

    public function max(): int
    {
        return max(1, (int) ($this->settings->get()['admins'] ?? 3));
    }

    /** @return array<string,int> group name => active users, only the groups that have some */
    public function byGroup(): array
    {
        return DB::connection('hris')->table('users as u')->join('access_groups as g', 'g.id', '=', 'u.group_id')
            ->where('g.type', 'Administrator')->where('g.status', 'Active')->where('u.status', 'Active')
            ->groupBy('g.id', 'g.name')->orderBy('g.name')->selectRaw('g.name, COUNT(*) AS n')->lockForUpdate()->get()
            ->mapWithKeys(fn ($r) => [(string) $r->name => (int) $r->n])->all();
    }

    public function count(): int
    {
        return array_sum($this->byGroup());
    }

    /** @return array<string,int> */
    public function snapshot(): array
    {
        return $this->byGroup();
    }

    /** @param array<string,int> $before the snapshot taken before the change */
    public function check(array $before, string $field = 'group_id'): void
    {
        $was = array_sum($before);
        $now = $this->count();
        $max = $this->max();
        if ($now > $was && $now > $max) {
            throw ValidationException::withMessages([$field => [$this->message($before, $max)]]);
        }
    }

    /** @param array<string,int> $groups */
    public function message(array $groups, int $max): string
    {
        $list = implode(', ', array_map(fn ($name, $n) => "$name $n", array_keys($groups), $groups));

        return "An Administrator group can have at most $max active users in total (now ".array_sum($groups).($list !== '' ? ": $list" : '').'). Make another user inactive or move them to another group first.';
    }
}

<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The people of a role, from HRIS User Group (the user, 10-12-2026: roles come from access, never from a slot of the organization
 * structure). A role = a menu and the buttons that work in it. An administrator opens every menu but holds no role.
 */
class RoleHolders
{
    /** Office Management of Business Trip: a working button of Accommodation & Transport (as api-ess OM_KEYS). */
    public const OM = ['/ess_transport_accommodation', ['Add', 'Edit', 'Post', 'Delete']];

    /** Same cache key as api-ess AccessKeyService::holders, so a test or a warm cache answers without a query. */
    public const OM_EMAIL_KEY = 'hris_web.om.ess_transport_accommodation.send_email';

    /** @return list<string> the employee numbers of the active users who hold the role */
    public function niks(string $menu, array $buttons): array
    {
        try {
            $sessions = app(SessionService::class);
            $access = app(AccessService::class);
            $out = [];
            foreach ($sessions->userQuery()->where('u.status', 'Active')->where('g.status', 'Active')->whereNotNull('u.employee_no')
                ->where('u.employee_no', '<>', '')->get() as $u) {
                $menus = $access->menus($u);
                if ($menus !== null && array_intersect($buttons, $menus[$menu] ?? [])) {
                    $out[] = (string) $u->employee_no;
                }
            }

            return array_values(array_unique($out));
        } catch (Throwable $e) {
            // an email that cannot find its readers is skipped, never an error (as api-ess)
            report($e);

            return [];
        }
    }

    /** @return list<string> who gets the emails meant for Office Management */
    public function om(): array
    {
        $cached = Cache::get('access_holders:'.self::OM_EMAIL_KEY);

        return is_array($cached) ? array_values(array_map('strval', $cached)) : $this->niks(...self::OM);
    }
}

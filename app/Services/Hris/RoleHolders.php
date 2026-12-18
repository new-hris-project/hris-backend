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

    /** Medical Process: who decides a claim (the Approve button) gets the medical emails meant for OM (the user, 10-12-2026). */
    public const MEDICAL = ['/ess_medical_claim', ['Approve']];

    /** Mobil Pool Request: who approves the requests for a pool car gets the emails of new requests (18-12-2026) */
    public const MOBIL_POOL = ['/ess_mobil_pool_request', ['Approve']];

    /**
     * The final approver of a leave with unpaid (potong gaji) days, after the superior (the user, 12-12-2026): whoever holds the
     * Approve button of the right "Unpaid Leave Approval" (a right without a screen, any position) and whose data scope covers the
     * employee (company, location, ...). One of them is enough. Before, one NIK per company in ess_master.mst_approval_cuti_potong_gaji.
     */
    public const UNPAID_LEAVE = ['/unpaid_leave_approval', ['Approve']];

    public const UNPAID_LEAVE_KEY = 'ess.leave.unpaid_approve';

    /** The approver keys api-employee-self-service asks about for one employee (GET role-holders?key=&employee_no=). */
    public const APPROVER_ROLES = [
        self::UNPAID_LEAVE_KEY => self::UNPAID_LEAVE,
    ];

    /**
     * The "send email" keys api-employee-self-service asks about (GET hris-ess/role-holders) and the role of each.
     * HRIS User Group has no Send Email button, so the email goes to the people who do the work.
     */
    public const EMAIL_ROLES = [
        self::OM_EMAIL_KEY => self::OM,
        'hris_web.ess.ess_medical_claim.send_email' => self::MEDICAL,
        'hris_web.om.ess_mobil_pool_request.send_email' => self::MOBIL_POOL,
    ];

    /**
     * Who sees the data of every employee in mobile ESS: before, the lists roles_00_* of the informance database, which HRIS
     * does not have (the user, 10-12-2026). Now the users whose User Group opens the menu (an admin group too).
     */
    public const VIEW_ROLES = [
        'ess.idp.view_all' => '/idp',
        'ess.talent_development.view_all' => '/talent_development',
        'ess.employees.view_all' => '/rpt_facecard',
    ];

    /**
     * @param  string|null  $for  an employee number: only the users whose data scope covers that employee
     * @return list<string> the employee numbers of the active users who hold the role
     */
    public function niks(string $menu, array $buttons, ?string $for = null): array
    {
        try {
            $sessions = app(SessionService::class);
            $access = app(AccessService::class);
            $out = [];
            foreach ($sessions->userQuery()->where('u.status', 'Active')->where('g.status', 'Active')->whereNotNull('u.employee_no')
                ->where('u.employee_no', '<>', '')->get() as $u) {
                $menus = $access->menus($u);
                if (($buttons === [] ? ($menus === null || array_key_exists($menu, $menus))
                    : ($menus !== null && array_intersect($buttons, $menus[$menu] ?? [])))
                    && ($for === null || app(EmployeeScope::class)->employees($u)->where('employees.employee_no', $for)->exists())) {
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

    /**
     * @return list<string>|null the holders of the role of a "send email" key; null for a key that is not listed. An approver key
     * needs the employee ($for): its holders are only those who see that employee; without one, nobody.
     */
    public function forEmailKey(string $key, ?string $for = null): ?array
    {
        if (isset(self::APPROVER_ROLES[$key])) {
            return $for === null || $for === '' ? [] : $this->niks(...[...self::APPROVER_ROLES[$key], $for]);
        }

        if (isset(self::VIEW_ROLES[$key])) {
            return $this->niks(self::VIEW_ROLES[$key], []);
        }

        return isset(self::EMAIL_ROLES[$key]) ? $this->niks(...self::EMAIL_ROLES[$key]) : null;
    }

    /** @return list<string> who gets the emails meant for Office Management */
    public function om(): array
    {
        $cached = Cache::get('access_holders:'.self::OM_EMAIL_KEY);

        return is_array($cached) ? array_values(array_map('strval', $cached)) : $this->niks(...self::OM);
    }
}

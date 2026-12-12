<?php

namespace App\Http\Controllers\Hris\Bridge;

use App\Http\Controllers\Controller;
use App\Services\Hris\RoleHolders;
use Illuminate\Http\Request;

/**
 * GET hris-ess/role-holders?key=<send email key>[&employee_no=]: the NIKs who get an email api-employee-self-service sends to a role (OM of
 * Business Trip, Medical), from HRIS User Group (RoleHolders::EMAIL_ROLES). Before, ESS asked api-users-new
 * /api/access/holders, which does not exist there, so those emails reached nobody (the user, 10-12-2026).
 * Answers {success, message, data: {key, niks}}; an unlisted key is 422.
 */
class EssRoleHoldersController extends Controller
{
    public function show(Request $request, RoleHolders $roles)
    {
        $key = (string) $request->query('key', '');
        $niks = $roles->forEmailKey($key, $request->query('employee_no') !== null ? (string) $request->query('employee_no') : null);
        if ($niks === null) {
            return response()->json(['success' => false, 'message' => 'Unknown key.', 'data' => []], 422);
        }

        return response()->json(['success' => true, 'message' => 'OK', 'data' => ['key' => $key, 'niks' => $niks]], 200, ['Cache-Control' => 'no-store']);
    }
}

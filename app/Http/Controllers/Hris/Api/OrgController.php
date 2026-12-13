<?php

namespace App\Http\Controllers\Hris\Api;

use App\Http\Controllers\Controller;
use App\Services\Hris\Api\ApiClients;
use App\Services\Hris\Api\ApiOrg;
use App\Services\Hris\RoleHolders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** API v1, organization structure (docs/KONTRAK-API-FULL-API.md part 4). Reads only. */
class OrgController extends Controller
{
    public function __construct(private ApiOrg $org)
    {
    }

    public function structure(Request $r): JsonResponse
    {
        return response()->json(['data' => $this->org->tree($r->query('company_code'))]);
    }

    public function slots(Request $r): JsonResponse
    {
        $under = $r->query('under');
        if (($under !== null && ! ctype_digit((string) $under)) || ! in_array((string) $r->query('vacant', ''), ['', '0', '1'], true)
            || ! in_array((string) $r->query('history', ''), ['', '0', '1'], true)) {
            return ApiClients::error(400, 'bad_request', 'under must be a slot id, vacant and history 0 or 1');
        }
        $slots = $this->org->slots($r->query('history') === '1');
        if ($under !== null) {
            $slots = array_intersect_key($slots, array_flip($this->org->under((int) $under)));
        }
        foreach (['company_code', 'department_code', 'location_code', 'position_code', 'job_title_code', 'job_level_group_code'] as $f) {
            $v = $r->query($f);
            if (is_string($v) && $v !== '') {
                $slots = array_filter($slots, fn ($s) => strcasecmp((string) $s[$f], $v) === 0);
            }
        }
        if ($r->query('vacant') !== null && $r->query('vacant') !== '') {
            $slots = array_filter($slots, fn ($s) => $s['vacant'] === ($r->query('vacant') === '1'));
        }
        if ($r->query('allow_request_ptk') === '1') {
            $slots = array_filter($slots, fn ($s) => $s['allow_request_ptk']);
        }

        return response()->json(['data' => array_values($slots), 'meta' => ['total' => count($slots)]]);
    }

    public function reportTo(Request $r): JsonResponse
    {
        $no = (string) $r->query('employee_no', '');
        if ($no === '') {
            return ApiClients::error(422, 'validation_failed', 'Give employee_no', ['employee_no' => 'required']);
        }
        $out = $this->org->reportTo($no);

        return $out === null ? ApiClients::error(404, 'not_found', 'This employee holds no slot in the structure') : response()->json(['data' => $out]);
    }

    public function roleHolders(Request $r, RoleHolders $roles): JsonResponse
    {
        $key = (string) $r->query('key', $r->query('role', ''));
        $niks = $roles->forEmailKey($key, $r->query('employee_no') !== null ? (string) $r->query('employee_no') : null);

        return $niks === null ? ApiClients::error(422, 'validation_failed', 'Unknown key', ['key' => 'unknown'])
            : response()->json(['data' => ['key' => $key, 'employee_no' => array_values($niks)]]);
    }
}

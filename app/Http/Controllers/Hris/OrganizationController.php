<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\LegacyModuleAccess;
use App\Services\Hris\Organization\SoRefusal;
use App\Services\Hris\Organization\SoStructureService;
use App\Services\Hris\OrganizationAccess;
use Illuminate\Http\Request;

/**
 * The organization structure (Organization Structure and SO Setup screens): hris-api/organization/{path} with the paths of the old
 * SOController routes. full-api (the user, 11-12-2026): the same concept, rewritten on the HRIS database (SoStructureService), with no
 * connection to the old databases. The right is still the menu button of User Group (OrganizationAccess, config/access_routes.php);
 * LegacyModuleController keeps the check, the audit and the error mapping; only the work is done here instead of the old route.
 */
class OrganizationController extends LegacyModuleController
{
    protected const LABEL = 'Organization structure';

    protected const CODE = 'ORGANIZATION';

    protected function rights(): LegacyModuleAccess
    {
        return app(OrganizationAccess::class);
    }

    /** the paths of the old SOController routes, known here so the old route file (routes/api.php) is not needed */
    private const ROUTES = [
        ['GET', 'struktur_organisasi'], ['GET', 'list_department'], ['PATCH', 'so_history/{id}'], ['POST', 'change_request'],
        ['POST', 'submit_draft/{id}'], ['GET', 'approval_list'], ['GET', 'so_jabatan'], ['POST', 'approved_so/{id}'],
        ['POST', 'rejected_so/{id}'], ['POST', 'create_people'], ['PATCH', 'remove_people'], ['GET', 'trn_posisi'],
    ];

    protected function route(Request $sub, string $method, string $path): ?array
    {
        foreach (self::ROUTES as [$m, $uri]) {
            $re = '#^'.str_replace('\{id\}', '(?<id>[0-9]{1,18})', preg_quote($uri, '#')).'$#';
            if ($m === $method && preg_match($re, $path, $hit)) {
                return ["$m $uri", isset($hit['id']) ? ['id' => $hit['id']] : []];
            }
        }

        return null;
    }

    protected function run(string $name, Request $sub, array $params, string $nik)
    {
        $so = app(SoStructureService::class);
        $input = $sub->isMethod('GET') ? $sub->query() : $sub->json()->all() + $sub->query();
        $id = $params['id'] ?? null;
        try {
            $data = match ($name) {
                'GET struktur_organisasi' => $so->struktur_organisasi($input),
                'GET list_department' => $so->list_department($input),
                'PATCH so_history/{id}' => $so->so_history($id),
                'POST change_request' => $so->change_request($input, $nik),
                'POST submit_draft/{id}' => $so->submit_draft($id, $nik),
                'GET approval_list' => $so->approval_list($nik),
                'GET so_jabatan' => $so->so_jabatan(),
                'POST approved_so/{id}' => $so->approved_so($id, $nik),
                'POST rejected_so/{id}' => $so->rejected_so($input, $id, $nik),
                'POST create_people' => $so->create_people($input, $nik),
                'PATCH remove_people' => $so->remove_people($input, $nik),
                'GET trn_posisi' => $so->trn_posisi($input),
                default => null,
            };
        } catch (SoRefusal $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
        if ($data === null) {
            return response()->json(['success' => false, 'message' => 'Not found.'], 404);
        }

        return response()->json(['success' => true] + $data);
    }
}

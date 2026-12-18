<?php

namespace App\Services\Hris\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The applications that call API v1, one key each (docs/KONTRAK-API-FULL-API.md part 9). The key is kept only as an HMAC.
 * Scopes: employees.read, employees.batch, employees.search, employees.status, employees.superiors, employees.subordinates,
 * employees.details, masters.read or masters.read:<name>|<name>, org.read, pdc.read, pdc.write, fields.personal (birth date, addresses, phones, personal email).
 */
class ApiClients
{
    /** the first rights per application; changed with --scopes */
    public const PRESETS = [
        'api-users-new' => [['employees.status', 'employees.read', 'employees.batch', 'employees.superiors', 'employees.search', 'fields.personal', 'masters.read:locations|departments|organization-types'], 6000],
        'api-ess' => [['employees.read', 'employees.batch', 'employees.search', 'employees.status', 'employees.superiors', 'employees.subordinates',
            'employees.details', 'employees.id-card', 'masters.read', 'fields.personal', 'org.read', 'pdc.read', 'pdc.write', 'payroll.periods',
            'employees.visible', 'employees.history', 'employees.appraisals', 'employees.ptkp', 'settings.report'], 6000],
        'portal' => [['employees.search', 'masters.read', 'masters.payroll', 'org.read', 'payroll.periods', 'payroll.criteria'], 6000],
        'psikotes' => [['employees.read', 'masters.read:companies|locations'], 600],
        'web-career' => [['masters.read:companies|locations|countries|provinces|cities|religions|schools|majors'], 1200],
    ];

    public static function hash(string $key): string
    {
        $secret = (string) config('hris.hash_key');
        if ($secret === '') {
            throw new RuntimeException('HRIS_HASH_KEY is not set.');
        }

        return hash_hmac('sha256', 'api-client|'.$key, $secret);
    }

    /** @return array{name: string, scopes: string[], rate_per_minute: int}|null */
    public static function find(string $key): ?array
    {
        if (strlen($key) < 32 || strlen($key) > 200) {
            return null;
        }
        $row = DB::connection('hris')->table('api_clients')->where('key_hash', self::hash($key))->where('active', true)->first();
        if (! $row || ! hash_equals((string) $row->key_hash, self::hash($key))) {
            return null;
        }

        return ['name' => (string) $row->name, 'scopes' => json_decode((string) $row->scopes, true) ?: [], 'rate_per_minute' => max(1, (int) $row->rate_per_minute)];
    }

    public static function allows(array $client, string $scope, Request $request): bool
    {
        if ($scope === 'masters.read') {
            $name = strtolower((string) $request->route('name'));
            // payroll masters keep their amounts: only for a key with masters.payroll
            if ($name !== '' && ApiMasters::isPayroll($name)) {
                return in_array('masters.payroll', $client['scopes'], true);
            }
            foreach ($client['scopes'] as $s) {
                if ($s === 'masters.read' || ($name !== '' && str_starts_with($s, 'masters.read:') && in_array($name, explode('|', substr($s, 13)), true))) {
                    return true;
                }
                // the list of masters: any key that may read one master
                if ($name === '' && str_starts_with($s, 'masters.read')) {
                    return true;
                }
            }

            return false;
        }

        return in_array($scope, $client['scopes'], true);
    }

    public static function can(Request $request, string $scope): bool
    {
        return in_array($scope, (array) ($request->attributes->get('api_client')['scopes'] ?? []), true);
    }

    /** the master names this key may read, or null for all */
    public static function masterNames(Request $request): ?array
    {
        $names = [];
        foreach ((array) ($request->attributes->get('api_client')['scopes'] ?? []) as $s) {
            if ($s === 'masters.read') {
                return null;
            }
            if (str_starts_with($s, 'masters.read:')) {
                $names = [...$names, ...explode('|', substr($s, 13))];
            }
        }

        return $names;
    }

    public static function error(int $status, string $code, string $message, array $fields = []): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message, 'fields' => (object) $fields]], $status);
    }
}

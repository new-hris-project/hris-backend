<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\Recruitment\PsikotesReportPdf;
use App\Services\Hris\RecruitmentAccess;
use App\Services\Hris\RecruitmentPortal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The recruitment screens of HRIS reach the HR endpoints of the candidate portal only through here (the user, 05-12-2026):
 * a known first part of the address (config/hris_portal.php), the right on its HRIS menu, the NIK of the signed-in user
 * (never one sent by the screen), and every change in the audit.
 */
class RecruitmentPortalController extends HrisController
{
    private const BUTTON = ['POST' => 'Add', 'PUT' => 'Edit', 'PATCH' => 'Edit', 'DELETE' => 'Delete'];

    public function forward(Request $request, RecruitmentPortal $portal, RecruitmentAccess $rights, string $path)
    {
        $parts = explode('/', $path);
        $menus = (array) (config('hris_portal.paths')[$parts[0]] ?? []);
        // a part is a word, a code or (candidate-database/{email}) an e-mail address; never "." or ".." or an empty part
        if ($menus === [] || count($parts) > 6 || preg_grep('/^[A-Za-z0-9][A-Za-z0-9_+@-]{0,63}(\.[A-Za-z0-9_+@-]{1,63}){0,6}$/', $parts) !== $parts) {
            return $this->fail(404, 'NOT_FOUND', 'Not found.');
        }
        $method = $request->method();
        $user = $this->user($request);
        $menu = $menus[0];
        $key = false;
        foreach (config('hris_portal.actions') as $pattern => $k) {
            [$p, $m] = array_pad(explode('#', $pattern, 2), 2, null);
            if (($m === null || $m === $method) && fnmatch($p, $path, FNM_PATHNAME)) {
                $key = $k;
            }
        }
        $button = null;
        if ($method === 'GET' && is_string($key) && $rights->holds($user, $key)) {
            // a read with its own right (payroll downloads a contract letter from Contract Letters, without the process menu)
        } elseif ($method === 'GET') {
            // the dropdowns of the masters may be read from every recruitment screen
            if (in_array($parts[0], config('hris_portal.shared_read'), true)) {
                $menus = array_values(array_unique(array_merge($menus, array_column(RecruitmentAccess::MAP, 0))));
            }
            $this->allow($request, $menu, $menus);
        } elseif (is_string($key) || is_array($key)) {
            // a list of rights: any one of them is enough (the profile of a candidate is edited from two menus)
            $keys = (array) $key;
            $held = array_values(array_filter($keys, fn ($k) => $rights->holds($user, $k)));
            [$menu, $button] = RecruitmentAccess::MAP[$held[0] ?? $keys[0]];
            if ($held === []) {
                $this->allow($request, $menu, [$menu], $button ?? 'Edit');
            }
        } else {
            $button = self::BUTTON[$method] ?? 'Edit';
            $this->allow($request, $menu, [$menu], $button);
        }
        $nik = (string) ($user->employee_no ?? '');
        if ($nik === '') {
            return $this->fail(422, 'NO_NIK', 'Your HRIS user has no employee number, so the recruitment portal cannot know you.');
        }
        $query = array_filter($request->query(), fn ($v, $k) => is_string($k) && strlen($k) <= 40 && (is_scalar($v) || is_array($v)), ARRAY_FILTER_USE_BOTH);
        // HRIS takes only JSON: an upload comes as _files {field: {name, content (base64)}} next to the fields, and goes on to the
        // portal as one multipart form, as the old app sent it (the portal checks the type and the size of the file)
        $body = $method === 'GET' ? [] : $request->json()->all();
        $files = [];
        foreach ((array) ($body['_files'] ?? []) as $field => $f) {
            $bin = is_array($f) && is_string($f['content'] ?? null) ? base64_decode($f['content'], true) : false;
            if (! is_string($field) || ! preg_match('/^[a-z][a-z0-9_]{0,40}$/', $field) || $bin === false || $bin === '' || strlen($bin) > 20 * 1024 * 1024) {
                return $this->fail(422, 'FILE', 'Choose a file of at most 20 MB.');
            }
            $files[$field] = ['name' => mb_substr(basename((string) ($f['name'] ?? 'file')), 0, 200), 'content' => $bin];
        }
        unset($body['_files']);
        // the signer of a letter is a member of a User Group (the user, 10-12-2026): one member signs, of several the user picks one
        foreach (self::SIGNED as $pattern => $role) {
            if ($method === 'POST' && fnmatch($pattern, $path, FNM_PATHNAME)) {
                $signers = array_column($this->signerList($role), 'nik');
                $pick = trim((string) ($body['nik_penandatangan'] ?? ''));
                if ($pick !== '' && ! in_array($pick, $signers, true)) {
                    return $this->fail(422, 'NOT_SIGNER', 'Choose the signer of the letter among the people HRIS allows to sign it.');
                }
                if ($pick === '' && count($signers) === 1) {
                    $body['nik_penandatangan'] = $signers[0];
                }
            }
        }
        $answer = $portal->call($method, $path, $query, $body, $nik, $rights->keys($user), $files);
        [$status, $data] = $answer;
        if (isset($answer[2])) {
            // a file of the portal (CV, document, letter): the browser saves it, never shows it as a page of HRIS
            $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $answer[2]['name']) ?: 'file';

            return response($answer[2]['body'], $status, ['Content-Type' => $answer[2]['type'], 'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store']);
        }
        if ($method !== 'GET' && $status < 400) {
            $this->atomic(fn () => $this->audit->add(['action' => $button ?? 'Edit', 'route' => $menu, 'detail' => "Recruitment portal: $method $path"], $user));
        }

        return response()->json($data, $status);
    }

    /**
     * The people a PTK may get as recruiter: the active HRIS users with an employee number whose user group opens Recruitment Process.
     * Set in HRIS (User Group), not by a fixed place in the structure (the user, 05-12-2026).
     */
    /** path => role: the letters whose signer is chosen in HRIS */
    private const SIGNED = ['mcus/*/letter' => 'mcu', 'onboardings/*/letter' => 'contract', 'onboardings/pkwtt' => 'contract'];

    /** role => [menu, button]: MCU letter = the Recruitment Manager (Approve of Recruitment Process), contract letter = the VP HR */
    private const SIGNER_RIGHT = ['mcu' => ['/recruitment_process', 'Approve'], 'contract' => ['/recruitment_cnb_approval', 'Approve']];

    /**
     * GET recruitment-psikotes-report/{candidate}?attempt=: the psikotes report (Integrity Check, PAPI, CFIT) as one PDF, laid out as
     * the report of the old app (UAT 14-12-2026). Read with the same right as the psikotes of the candidate on the process screens.
     */
    public function psikotesReport(Request $request, RecruitmentPortal $portal, RecruitmentAccess $rights, PsikotesReportPdf $report, string $candidate)
    {
        $this->allow($request, '/recruitment_process', (array) (config('hris_portal.paths')['candidates'] ?? []));
        $user = $this->user($request);
        $nik = (string) ($user->employee_no ?? '');
        if ($nik === '') {
            return $this->fail(422, 'NO_NIK', 'Your HRIS user has no employee number, so the recruitment portal cannot know you.');
        }
        $attempt = (string) $request->query('attempt', '');
        $query = preg_match('/^[0-9]{1,10}$/', $attempt) ? ['attempt' => $attempt] : [];
        $data = [];
        foreach (['papi' => 'scores/papi', 'cfit' => 'scores/cfit', 'images' => 'images'] as $k => $p) {
            [$status, $body] = $portal->call('GET', "candidates/$candidate/psikotes/$p", $query, [], $nik, $rights->keys($user));
            $data[$k] = $status < 400 && is_array($body['data'] ?? null) ? $body['data'] : null;
        }
        if ($data['papi'] === null && $data['cfit'] === null) {
            return $this->fail(404, 'NO_RESULT', 'This attempt has no PAPI or CFIT result yet.');
        }
        $name = trim((string) ($data['cfit']['nama'] ?? $data['papi']['nama'] ?? $candidate));
        $file = preg_replace('/[^A-Za-z0-9 ._-]/', '', 'Psikotes '.$name) ?: 'Psikotes';

        return response($report->build($data['papi'], $data['cfit'], $data['images'], $file), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$file.'.pdf"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store']);
    }

    /** GET recruitment-signers/{role}: who may sign the MCU letter (mcu) or the contract letter (contract), by name */
    public function signers(Request $request, string $role)
    {
        if (! isset(self::SIGNER_RIGHT[$role])) {
            return $this->fail(404, 'NOT_FOUND', 'Not found.');
        }
        $this->allow($request, self::SIGNER_RIGHT[$role][0], array_values(array_unique(array_column(RecruitmentAccess::MAP, 0))));

        return $this->ok($this->signerList($role));
    }

    /** @return array<int, array{nik: string, nama: string}> the active HRIS users with an employee number who hold the right of $role */
    private function signerList(string $role): array
    {
        [$menu, $button] = self::SIGNER_RIGHT[$role];
        $out = [];
        foreach ($this->sessions->userQuery()->where('u.status', 'Active')->where('g.status', 'Active')->whereNotNull('u.employee_no')
            ->where('u.employee_no', '<>', '')->orderBy('u.name')->get() as $u) {
            // an administrator opens every menu but signs no letter: only a group that has the button
            $menus = $this->access->menus($u);
            if ($menus !== null && in_array($button, $menus[$menu] ?? [], true)) {
                $out[] = ['nik' => (string) $u->employee_no, 'nama' => $u->name];
            }
        }
        // the name of the employee, as on the letter: the user name ("hrrec.uji") only when the employee is not in HRIS (QA B56)
        $names = DB::connection('hris')->table('employees')->whereIn('employee_no', array_column($out, 'nik'))->pluck('full_name', 'employee_no');
        foreach ($out as &$o) {
            $o['nama'] = (string) ($names[$o['nik']] ?? '') !== '' ? (string) $names[$o['nik']] : $o['nama'];
        }
        unset($o);
        usort($out, fn ($a, $b) => strcasecmp($a['nama'], $b['nama']));

        return $out;
    }

    public function recruiters(Request $request)
    {
        $this->allow($request, '/recruitment_employee_request', ['/recruitment_employee_request']);

        return $this->ok($this->recruiterList((string) $request->query('search'), 50));
    }

    /** @return array<int, array{nik: string, nama: string}> the recruiters, by name; $search matches the name or the employee number */
    private function recruiterList(string $search, ?int $limit = null): array
    {
        $q = mb_strtolower(trim($search));
        $out = [];
        foreach ($this->sessions->userQuery()->where('u.status', 'Active')->where('g.status', 'Active')->whereNotNull('u.employee_no')
            ->where('u.employee_no', '<>', '')->orderBy('u.name')->get() as $u) {
            if ($q !== '' && ! str_contains(mb_strtolower($u->name.' '.$u->employee_no), $q)) {
                continue;
            }
            if ($this->access->canOpen($u, ['/recruitment_process'])) {
                $out[] = ['nik' => (string) $u->employee_no, 'nama' => $u->name];
            }
            if ($limit !== null && count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}

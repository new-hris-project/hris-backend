<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\AccessService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Settings of screens of port 3100 that are one value each, such as the areas of the leave travel allowance or the
 * severance table. They are kept encrypted in module_records (collection _setting), as the import keeps them.
 */
class SettingValueController extends HrisController
{
    /** setting => [menu, must be a list] */
    private const KEYS = ['ltaArea' => ['/bpc_rate', true], 'ltaMx' => ['/bpc_rate', true], 'kppMem' => ['/kpp', true], 'nppTkMem' => ['/npp_bpjs_tk', true], 'nppKesMem' => ['/npp_bpjs_kes', true], 'salTplMem' => ['/template_gaji', true], 'sevTab' => ['/severance_setup', false],
        'so' => ['/so_setup', true], 'bpjsPay' => ['/bpjs_premium', false], 'sev' => ['/severance', true],
        // the logo and the name of the company on the screens (the user, 05-12-2026)
        'brand' => ['/brand_setting', false],
        // the saved report templates of the Report Builder of Payroll, Medical and Recruitment (the user, 05-12-2026)
        'rptPay' => ['/salary_analysis', true], 'rptMed' => ['/ess_medical_claims', true], 'rptRec' => ['/recruitment_candidate_database', true],
        // PPh-21 Analysis, the report builder of PPh 21 (UAT 11-12-2026)
        'rptPph' => ['/payroll_process', true],
        // how often HRIS takes the approved leave of ESS, in minutes (0 = off), Schedule Leave & Absence (U-20, the user 18-12-2026)
        'essPull' => ['/leave_schedule', false]];

    /** report templates: whoever may open the report may save a template, as in the old system */
    private const OPEN_SAVE = ['rptPay', 'rptMed', 'rptRec', 'rptPph'];

    /** setting => other menus that may read it */
    private const READ = ['sevTab' => ['/severance']];

    private const COLLECTION = '_setting';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private ModuleStore $store)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['keys' => ['required', 'string', 'max:300']]);
        $out = [];
        foreach (array_unique(explode(',', $v['keys'])) as $key) {
            $this->may($request, $key);
            $r = $this->store->query(self::COLLECTION)->where('record_key', $key)->first();
            $out[$key] = ['version' => $r ? (int) $r->version : 0, 'value' => $r ? $this->store->fields($r)['value'] ?? null : null];
        }

        return $this->ok($out);
    }

    /** The version is 0 for a setting that was never saved. */
    public function update(Request $request, string $key)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:0'], 'value' => ['present']]);
        [, $list] = $this->may($request, $key, in_array($key, self::OPEN_SAVE, true) ? null : 'Edit');
        $value = $v['value'];
        if (! is_array($value) || ($list && ! array_is_list($value)) || ($list && array_filter($value, fn ($x) => ! is_array($x))) || strlen(json_encode($value)) > 2_000_000) {
            throw new HrisStop(422, 'INVALID', $list ? 'This setting must be a list of records.' : 'This setting must be a group of values.');
        }
        if ($key === 'salTplMem') {
            $value = \App\Services\Hris\Transactions\Membership::checkSalaryMembers($value);
        }
        if ($key === 'brand') {
            $value = $this->brandValue($value);
        }
        if ($key === 'essPull') {
            $value = $this->essPullValue($value);
        }
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($key, $v, $value, $me) {
            $old = $this->store->query(self::COLLECTION)->where('record_key', $key)->lockForUpdate()->first();
            $cols = $this->store->columns(self::COLLECTION, $key, [], ['value' => $value]);
            if ($old) {
                $this->saveVersion('module_records', $old->id, $v['version'], $cols, $me);
            } elseif ((int) $v['version'] !== 0 || ! $this->db()->table('module_records')->insertOrIgnore($cols + ['collection' => self::COLLECTION, 'record_key' => $key, 'status' => 'Active', 'created_at' => HrisTime::now(), 'created_by' => $me->id])) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this setting. Reload the page and try again.');
            }
            // the values can hold rates and wages, so the audit only says what was changed
            $this->audit->add(['action' => 'Edit', 'route' => self::KEYS[$key][0], 'record' => "Setting $key"], $me);
            $r = $this->store->query(self::COLLECTION)->where('record_key', $key)->first();

            return ['version' => (int) $r->version, 'value' => $this->store->fields($r)['value'] ?? null];
        }));
    }

    /** The logo and the name, for every screen and for the sign-in page: no session is needed. */
    public function brand()
    {
        $r = $this->store->query(self::COLLECTION)->where('record_key', 'brand')->first();
        $v = $r ? $this->store->fields($r)['value'] ?? [] : [];

        return $this->ok(['logo' => (string) ($v['logo'] ?? ''), 'name' => (string) ($v['name'] ?? '')]);
    }

    /** minutes: a whole number from 0 (the automatic run is off) to 1440 */
    private function essPullValue(array $v): array
    {
        $m = $v['minutes'] ?? null;
        if (! (is_int($m) && $m >= 0) && ! (is_string($m) && ctype_digit($m))) {
            throw new HrisStop(422, 'INVALID', 'Fill in the minutes as a whole number from 0 to '.\App\Services\Hris\Bridge\PullFromEss::MAX_MINUTES.'.');
        }
        if ((int) $m > \App\Services\Hris\Bridge\PullFromEss::MAX_MINUTES) {
            throw new HrisStop(422, 'INVALID', 'At most '.\App\Services\Hris\Bridge\PullFromEss::MAX_MINUTES.' minutes (one day).');
        }

        return ['minutes' => (int) $m];
    }

    /** a PNG, JPEG or WebP picture of at most 300 KB, and a name of at most 40 characters */
    private function brandValue(array $v): array
    {
        $logo = (string) ($v['logo'] ?? '');
        $name = trim((string) ($v['name'] ?? ''));
        if ($logo !== '') {
            if (! preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~', $logo, $m) || ($bin = base64_decode($m[2], true)) === false || strlen($bin) > 300 * 1024) {
                throw new HrisStop(422, 'INVALID', 'Choose a PNG, JPG or WebP picture of at most 300 KB.');
            }
            $info = @getimagesizefromstring($bin);
            if (! $info || ! in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
                throw new HrisStop(422, 'INVALID', 'This file is not a picture.');
            }
        }
        if (mb_strlen($name) > 40 || preg_match('/[<>]/', $name)) {
            throw new HrisStop(422, 'INVALID', 'The name has at most 40 characters, without < or >.');
        }

        return ['logo' => $logo, 'name' => $name];
    }

    private function may(Request $request, string $key, ?string $button = null): array
    {
        $k = self::KEYS[$key] ?? throw new HrisStop(404, 'NOT_FOUND', 'This setting is not found.');
        $menus = $this->schema->menus($k[0]);
        $this->allow($request, $k[0], $button === null ? array_merge($menus['open'], self::READ[$key] ?? []) : $menus['edit'], $button);

        return $k;
    }
}

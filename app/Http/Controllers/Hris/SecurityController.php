<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AdministratorLimit;
use App\Services\Hris\HrisTime;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SecurityController extends HrisController
{
    public function show()
    {
        return $this->ok($this->read(false) + ['admins_now' => app(AdministratorLimit::class)->byGroup()]);
    }

    public function update(Request $request)
    {
        $v = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'min' => ['required', 'integer', 'between:8,64'],
            'complex' => ['required', 'in:Yes,No'],
            'lock' => ['required', 'integer', 'between:1,20'],
            'exp' => ['required', 'integer', 'between:0,3650'],
            'sess' => ['required', 'integer', 'between:1,480'],
            // as in Blue; when a screen leaves them out they keep their value
            'hist' => ['sometimes', 'integer', 'between:0,12'],
            'warn' => ['sometimes', 'integer', 'between:0,90'],
            'lockmin' => ['sometimes', 'integer', 'between:1,1440'],
            'weak' => ['sometimes', 'array', 'max:500'],
            'weak.*' => ['string', 'min:1', 'max:64'],
            // the most active users of all Administrator and Company Administrator groups together (the user, 16-12-2026)
            'admins' => ['sometimes', 'integer', 'between:1,20'],
        ]);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me) {
            $this->lockAdministrators();
            $old = $this->read(true);
            $was = $old['value'];
            $admins = (int) ($v['admins'] ?? $was['admins']);
            $now = app(AdministratorLimit::class)->count();
            if ($admins !== (int) $was['admins'] && $admins < $now) {
                throw ValidationException::withMessages(['admins' => ["The maximum cannot be below the $now active Administrator and Company Administrator users now. Make users inactive or move them to another group first."]]);
            }
            $new = ['min' => (int) $v['min'], 'complex' => $v['complex'], 'lock' => (int) $v['lock'], 'exp' => (int) $v['exp'], 'sess' => (int) $v['sess'],
                'hist' => (int) ($v['hist'] ?? $was['hist']), 'warn' => (int) ($v['warn'] ?? $was['warn']), 'lockmin' => (int) ($v['lockmin'] ?? $was['lockmin']),
                'weak' => array_key_exists('weak', $v) ? array_values(array_unique(array_filter(array_map(fn ($w) => mb_strtolower(trim($w)), $v['weak'])))) : $was['weak'], 'admins' => $admins];
            $n = $this->db()->table('settings')->where('setting_key', 'security')->where('version', $v['version'])
                ->update(['value' => json_encode($new), 'version' => $v['version'] + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
            if ($n !== 1) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $this->audit->add(['action' => 'Edit', 'route' => '/policy', 'record' => 'Security Policy', 'before' => $old['value'], 'after' => $new], $me);

            return $this->read(false);
        }));
    }

    private function read(bool $lock): array
    {
        $q = $this->db()->table('settings')->where('setting_key', 'security');
        $s = ($lock ? $q->lockForUpdate() : $q)->first(['value', 'version']);

        return ['value' => array_merge(config('hris.security_default'), json_decode($s->value, true) ?: []), 'version' => $s->version];
    }
}

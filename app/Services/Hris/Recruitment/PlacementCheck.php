<?php

namespace App\Services\Hris\Recruitment;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\PolicyService;
use App\Services\Hris\Transactions\Membership;
use Illuminate\Support\Facades\DB;

/**
 * Whether the placement of a C&B proposal can become a New Employee later (the user, 15-12-2026): the portal asks this while payroll
 * picks the company, payroll location, job level and salary template, and again before the proposal goes to VP HR. Before, a gap in
 * the settings came out only at Pass Onboarding, when the candidate had agreed and the numbers were locked.
 *
 * The rules are those of NewEmployeeService::job(), salary() and mappings(); the memberships are asked of the same Membership class.
 * New Employee still checks everything at Pass.
 */
final class PlacementCheck
{
    public function __construct(private EmployeeScope $scope, private PolicyService $policies)
    {
    }

    /**
     * @param array{company:string, payroll_location:string, location:string, department:string, job_title:string, level:string,
     *     types:list<string>, template:string, date:string} $p types: the employment types the candidate may join as (a permanent
     *     employee may start on probation); one that fits is enough
     * @return list<array{kode:string, bagian:string, pesan:string, menu:?string}> empty: HRIS takes the placement
     */
    public function problems(array $p, object $user): array
    {
        $out = [];
        $add = function (string $kode, string $bagian, string $pesan, ?string $menu) use (&$out) {
            $out[] = compact('kode', 'bagian', 'pesan', 'menu');
        };
        $empty = array_keys(array_filter(['posisi' => $p['job_title'], 'department' => $p['department'], 'lokasi kerja' => $p['location']], fn ($v) => $v === ''));
        if ($empty) {
            $add('ptk', 'PTK', 'Slot PTK belum punya '.implode(', ', $empty).'.', 'SO Setup');
        }
        if (! $this->scope->allows($user, ['company' => $p['company'], 'location' => $p['location'], 'department' => $p['department'], 'job_level' => $p['level']])) {
            $add('akses', 'Akses data', 'Data Scope Anda tidak mencakup perusahaan, lokasi kerja, department, atau level jabatan ini, jadi Onboarding tidak bisa di-Pass.', 'User Manager');
        }
        $places = array_column($this->masters('/detail_perusahaan', 'kode_perusahaan', $p['company']), 'kode_lokasi');
        if ($places && ! in_array($p['payroll_location'], $places, true)) {
            $add('lokasi_payroll', 'Lokasi payroll', "Lokasi payroll {$p['payroll_location']} bukan lokasi perusahaan {$p['company']}.", 'Company Location');
        }
        $departments = array_column($this->masters('/trn_department', 'kode_lokasi', $p['payroll_location']), 'kode_department');
        if ($p['department'] !== '' && $departments && ! in_array($p['department'], $departments, true)) {
            $add('department', 'Department', "Department {$p['department']} belum terhubung ke lokasi payroll {$p['payroll_location']}.", 'Organization by Location');
        }
        $titles = $p['department'] !== '' && $this->policies->value('emp', 'jt_org') === 'Yes' ? $this->masters('/trn_posisi', 'kode_department', $p['department']) : [];
        $here = array_filter($titles, fn ($m) => in_array($m['kode_lokasi'] ?? '', ['', null, $p['payroll_location']], true));
        if ($p['job_title'] !== '' && $titles && ! in_array($p['job_title'], array_column($here ?: $titles, 'kode_posisi'), true)) {
            $add('posisi', 'Posisi', "Posisi {$p['job_title']} belum terhubung ke department {$p['department']}.", 'Job Title by Department');
        }
        $this->template($p, $add);

        $e = ['company' => $p['company'], 'location' => $p['location'], 'payroll_location' => $p['payroll_location'], 'level' => $p['level']];
        if ($p['location'] !== '') {
            foreach (['KPP' => ['kpp', 'KPP', 'KPP Master › Members'], 'BPJS_EMPLOYMENT' => ['bpjs_tk', 'BPJS Ketenagakerjaan', 'BU BPJS TK Master › Members'],
                'BPJS_HEALTH' => ['bpjs_kes', 'BPJS Kesehatan', 'BU BPJS Kesehatan Master › Members']] as $kind => [$kode, $bagian, $menu]) {
                if (! $this->member($e, $kind, $p['types'])) {
                    $add($kode, $bagian, "$bagian belum diatur untuk perusahaan {$p['company']}, lokasi kerja {$p['location']}, lokasi payroll {$p['payroll_location']}, level {$p['level']}.", $menu);
                }
            }
        }
        // every Magang joins without BPJS Kesehatan (the user, 15-12-2026): without the rule HRIS would register the employee and charge it
        $why = $p['location'] === '' ? [] : array_filter($p['types'], fn ($t) => $this->magang((string) $t) && Membership::notRegistered($e + ['type' => (string) $t]) === null);
        if ($why) {
            $out = array_values(array_filter($out, fn ($x) => $x['kode'] !== 'bpjs_kes'));
            $add('bpjs_kes_magang', 'BPJS Kesehatan', 'Kandidat Magang tidak didaftarkan BPJS Kesehatan, tetapi aturannya belum ada di HRIS, jadi iurannya masih dihitung. '
                .'Tambahkan kombinasi "Not registered" untuk Employee Type '.implode('/', $why)." (perusahaan {$p['company']} atau semua).", 'BU BPJS Kesehatan › Members › Not registered');
        }
        try {
            Membership::pphTemplate($p['company']);
        } catch (HrisStop) {
            $add('pph', 'Template PPh 21', "Perusahaan {$p['company']} harus terdaftar di tepat satu template PPh 21.", 'PPh Template › Members');
        }

        return $out;
    }

    /** A combination may name employee types too (HRIS team, 15-12-2026, e.g. Magang without BPJS Kesehatan): one type that fits is enough */
    private function member(array $e, string $kind, array $types): bool
    {
        foreach ($types ?: [''] as $type) {
            try {
                Membership::resolve($e + ['type' => (string) $type], [$kind]);

                return true;
            } catch (HrisStop) {
                continue;
            }
        }

        return false;
    }

    /** Magang by its code or by its name in the Employee Type master */
    private function magang(string $type): bool
    {
        return $type !== '' && ($type === 'MGN' || preg_match('/\bmagang\b/i', (string) DB::connection('hris')->table('master_records')
            ->where('collection', '/tipe_karyawan')->where('record_key', $type)->value('name')) === 1);
    }

    private function template(array $p, callable $add): void
    {
        $row = DB::connection('hris')->table('master_records')->where('collection', '/template_gaji')->where('record_key', $p['template'])->where('status', 'Active')->value('data');
        $owner = $row === null ? null : (string) ((json_decode((string) $row, true) ?: [])['kode_perusahaan'] ?? '');
        if ($owner === null || ! in_array($owner, ['', $p['company']], true)) {
            $add('template_perusahaan', 'Template gaji', $owner === null ? "Template gaji {$p['template']} tidak aktif di HRIS."
                : "Template gaji {$p['template']} milik perusahaan $owner, bukan {$p['company']}.", 'Salary Template Designer');

            return;
        }
        // Salary Template › Members decides the template of a new employee when rows are in force: it must be the one of the proposal
        $found = [];
        foreach ($p['types'] ?: [''] as $type) {
            try {
                $auto = Membership::salaryTemplate(['company' => $p['company'], 'location' => $p['location'], 'type' => (string) $type], $p['date']);
            } catch (HrisStop) {
                continue;
            }
            if ($auto === null || $auto === $p['template']) {
                return;
            }
            $found[] = $auto;
        }
        $add('template_members', 'Template gaji', $found ? "HRIS memakai template gaji {$found[0]} untuk penempatan ini, bukan {$p['template']}."
            : "Belum ada template gaji untuk perusahaan {$p['company']}, lokasi kerja {$p['location']}, tipe ".implode('/', $p['types']).'.', 'Salary Template Designer › Members');
    }

    /** the active records of a master with this value in a field */
    private function masters(string $collection, string $field, string $value): array
    {
        $out = [];
        foreach (DB::connection('hris')->table('master_records')->where('collection', $collection)->where('status', 'Active')->pluck('data') as $d) {
            $d = json_decode((string) $d, true) ?: [];
            if (($d[$field] ?? '') === $value) {
                $out[] = $d;
            }
        }

        return $out;
    }
}

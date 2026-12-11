<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\AccessService;
use App\Services\Hris\EmployeeAccess;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\PdrRows;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Face Card of mobile ESS from HRIS (the user, 10-12-2026: "basic info is the Face Card; mobile ESS follows the Facecard
 * of HRIS and no longer reads the informance database"). The same data as the HRIS report Facecard (/rpt_facecard):
 * personal data, the highest formal education, performance appraisal and PDR of the last years, job history and job
 * experience. The rows keep the shapes mobile ESS already reads (the sync/* packages of api-employee-self-service).
 *
 * Who sees whom (the user, 10-12-2026): everyone of the user's data scope when an HRIS user of the employee opens the
 * Facecard menu (an administrator too); otherwise the employee and the people below them (HRIS manager, or the ESS
 * superiors nik_superior_01/_02, as DirectSuperior). Only active employees, except the employee themself.
 */
class EssFaceCard
{
    public const MENU = '/rpt_facecard';

    public const PARTS = ['employees', 'job_history', 'education', 'experience', 'pa', 'pdr'];

    /** years of PA and PDR on the card when Report Settings (fc_pa / fc_pdr) has none, as the HRIS Facecard */
    private const YEARS = 3;

    private ?bool $full = null;

    public function __construct(private object $viewer)
    {
    }

    /** the viewer may see everyone of their data scope (Facecard menu in HRIS User Group) */
    public function full(): bool
    {
        return $this->full ??= $this->facecardUser() !== null;
    }

    /** @return array<int, object> the employees the viewer may see, keyed by employees.id */
    public function people(): array
    {
        $db = DB::connection('hris');
        $user = $this->facecardUser();
        if ($user) {
            $q = app(EmployeeScope::class)->employees($user);
        } else {
            $q = $db->table('employees')->whereIn('employees.id', $this->team());
        }
        $out = [];
        foreach ($q->where(fn ($w) => $w->where('employees.employment_status', 'Active')->orWhere('employees.id', $this->viewer->id))->orderBy('employees.full_name')->get(['employees.*']) as $e) {
            if ((int) $e->id !== (int) $this->viewer->id && EmployeeAccess::employeeEnded($e)) {
                continue;
            }
            $out[(int) $e->id] = $e;
        }
        $out[(int) $this->viewer->id] ??= $this->viewer;

        return $out;
    }

    /** the one employee of the NIK, or null when the viewer may not see them */
    public function person(string $nik): ?object
    {
        foreach ($this->people() as $e) {
            if ((string) $e->employee_no === $nik) {
                return $e;
            }
        }

        return null;
    }

    /**
     * @param  array<int, object>  $people  keyed by employees.id
     * @return list<array<string, mixed>>
     */
    public function rows(string $part, array $people): array
    {
        if (! $people) {
            return [];
        }

        return match ($part) {
            'employees' => $this->employees($people),
            'job_history' => $this->jobHistory($people),
            'education' => $this->education($people),
            'experience' => $this->experience($people),
            'pa' => $this->appraisal($people, '/performance_appraisal'),
            'pdr' => $this->pdr($people),
        };
    }

    // ---- the parts ----

    private function employees(array $people): array
    {
        $title = $this->names('/posisi');
        $level = $this->names('/tingkat_jabatan');
        $type = $this->names('/tipe_karyawan');
        $place = $this->names('/lokasi');
        $ptkp = $this->ptkp(array_keys($people));
        $out = [];
        foreach ($people as $id => $e) {
            // PTKP (marital status and dependants) only on the own card and for the HR viewers of the Facecard menu
            $own = $id === (int) $this->viewer->id;
            $out[] = [
                'nik' => (string) $e->employee_no,
                'nama' => (string) $e->full_name,
                'nama_jabatan' => $title[$e->job_title_code] ?? $e->job_title_code,
                'kode_jabatan' => $e->job_title_code,
                'nama_lokasi' => $place[$e->physical_location_code] ?? $e->physical_location_code,
                'tgl_lahir' => $e->birth_date,
                'tempat_lahir' => $e->birth_place,
                'tgl_bergabung' => $e->join_date,
                'kode_tingkat_jabatan' => $e->job_level_code,
                'nama_tingkat_jabatan' => $level[$e->job_level_code] ?? $e->job_level_code,
                'kode_tipe_karyawan' => $e->employee_type_code,
                'nama_tipe_karyawan' => $type[$e->employee_type_code] ?? $e->employee_type_code,
                'ptkp' => $own || $this->full() ? ($ptkp[$id] ?? null) : null,
                // My Info of mobile ESS: only on the own card
                'jenis_kelamin' => $own ? match ($e->gender) { 'Male' => 'L', 'Female' => 'P', default => $e->gender } : null,
                'email_pribadi' => $own ? $e->personal_email : null,
                'allow_access' => true,
            ];
        }

        return $out;
    }

    /** the job history of the import (the HRIS Facecard reads the same rows): one row per period, the latest open */
    private function jobHistory(array $people): array
    {
        $store = app(ModuleStore::class);
        $by = [];
        foreach ($store->query('profile:jobh')->whereIn('employee_id', array_keys($people))->orderBy('id')->get() as $r) {
            $by[(int) $r->employee_id][] = ['id' => (int) $r->id] + $store->fields($r);
        }
        $out = [];
        foreach ($by as $id => $rows) {
            usort($rows, fn ($a, $b) => strcmp((string) ($b['efektif'] ?? ''), (string) ($a['efektif'] ?? '')));
            foreach ($rows as $i => $h) {
                $next = $i > 0 ? (string) ($rows[$i - 1]['efektif'] ?? '') : '';
                $out[] = [
                    'id' => (string) $h['id'],
                    'nik' => (string) $people[$id]->employee_no,
                    'tgl_awal' => $h['efektif'] ?? null,
                    'tgl_akhir' => $next !== '' ? date('Y-m-d', strtotime($next.' -1 day')) : null,
                    'nama_jabatan' => $h['jab'] ?? null,
                    'kode_tingkat_jabatan' => $h['lvl'] ?? null,
                    'kode_tipe_karyawan' => $h['tipe'] ?? null,
                ];
            }
        }

        return $out;
    }

    /** the highest formal education, as the HRIS Facecard (the row marked last, else the latest graduation) */
    private function education(array $people): array
    {
        $by = [];
        foreach ($this->details('education', array_keys($people)) as $d) {
            if (($d['data']['tipe'] ?? '') !== 'Non Formal') {
                $by[$d['employee_id']][] = $d;
            }
        }
        $out = [];
        foreach ($by as $id => $rows) {
            $hi = collect($rows)->first(fn ($d) => ($d['data']['terakhir'] ?? '') === 'Yes')
                ?? collect($rows)->sortByDesc(fn ($d) => (int) ($d['data']['lulus'] ?? 0))->first();
            $x = $hi['data'];
            $out[] = [
                'id' => (string) $hi['id'],
                'nik' => (string) $people[$id]->employee_no,
                'nama_pendidikan' => $x['jenjang'] ?? null,
                'nama_jurusan' => $x['jurusan'] ?? null,
                'nama_institusi' => $x['inst'] ?? $hi['name'],
                'tahun_awal' => $x['mulai_th'] ?? null,
                'tahun_akhir' => $x['lulus'] ?? null,
            ];
        }

        return $out;
    }

    private function experience(array $people): array
    {
        $out = [];
        foreach ($this->details('job_experience', array_keys($people)) as $d) {
            $x = $d['data'];
            $from = $x['mulai'] ?? $d['date_from'];
            $to = $x['akhir'] ?? $d['date_to'];
            $out[] = [
                'id' => (string) $d['id'],
                'nik' => (string) $people[$d['employee_id']]->employee_no,
                'nama_jabatan' => $x['jab'] ?? null,
                'nama_perusahaan' => $x['pers'] ?? $d['name'],
                'tanggal_awal' => $from,
                'tanggal_akhir' => $to,
                'tahun_awal' => $from ? substr((string) $from, 0, 4) : null,
                'tahun_akhir' => $to ? substr((string) $to, 0, 4) : null,
            ];
        }
        usort($out, fn ($a, $b) => strcmp((string) $b['tanggal_awal'], (string) $a['tanggal_awal']));

        return $out;
    }

    /** PDR of the last years, from talent_development.trn_pdr (PdrRows; the user, 11-12-2026) */
    private function pdr(array $people): array
    {
        $ids = [];
        foreach ($people as $p) {
            $ids[(string) $p->employee_no] = true;
        }
        $years = max(1, (int) (app(PolicyService::class)->value('rpt', 'fc_pdr') ?: self::YEARS));
        $out = [];
        $count = [];
        foreach (app(PdrRows::class)->of(array_keys($ids)) as $r) {
            if (($count[$r['nik']] = ($count[$r['nik']] ?? 0) + 1) <= $years) {
                $out[] = ['id' => (string) $r['id'], 'nik_staff' => $r['nik'], 'year' => (string) $r['year'], 'predikat' => $r['predikat']];
            }
        }

        return $out;
    }

    /** PA (rating) of the last years */
    private function appraisal(array $people, string $collection): array
    {
        $store = app(ModuleStore::class);
        $by = [];
        foreach ($store->query($collection)->whereIn('employee_id', array_keys($people))->get() as $r) {
            $by[(int) $r->employee_id][] = ['id' => (int) $r->id] + $store->fields($r);
        }
        $out = [];
        foreach ($by as $id => $rows) {
            usort($rows, fn ($a, $b) => (int) ($b['year'] ?? 0) <=> (int) ($a['year'] ?? 0));
            $years = max(1, (int) (app(PolicyService::class)->value('rpt', 'fc_pa') ?: self::YEARS));
            foreach (array_slice($rows, 0, $years) as $r) {
                $nik = (string) $people[$id]->employee_no;
                $out[] = ['id' => (string) $r['id'], 'nik' => $nik, 'year' => (string) ($r['year'] ?? ''), 'performance' => $r['rating'] ?? null];
            }
        }

        return $out;
    }

    // ---- helpers ----

    /** the HRIS user of the employee that opens the Facecard menu; null when there is none */
    private function facecardUser(): ?object
    {
        try {
            $access = app(AccessService::class);
            foreach (app(SessionService::class)->userQuery()->where('u.employee_no', (string) $this->viewer->employee_no)
                ->where('u.status', 'Active')->where('g.status', 'Active')->get() as $u) {
                $menus = $access->menus($u);
                if ($menus === null || array_key_exists(self::MENU, $menus)) {
                    return $u;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Face Card: the HRIS users of '.$this->viewer->employee_no.' cannot be read: '.$e::class);
        }

        return null;
    }

    /** @return list<int> the viewer and everyone below them: HRIS manager, or the ESS superiors (as DirectSuperior) */
    private function team(): array
    {
        $db = DB::connection('hris');
        $ids = [(int) $this->viewer->id];
        $wave = [(int) $this->viewer->id];
        while ($wave) {
            $wave = array_values(array_diff($db->table('employees')->whereIn('manager_employee_id', $wave)->pluck('id')->map(fn ($x) => (int) $x)->all(), $ids));
            $ids = array_merge($ids, $wave);
        }
        $niks = $this->essTeam((string) $this->viewer->employee_no);
        if ($niks) {
            $ids = array_merge($ids, $db->table('employees')->whereIn('employee_no', $niks)->pluck('id')->map(fn ($x) => (int) $x)->all());
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> the NIKs below the employee in ESS (nik_superior_01 / _02), none when the bridge cannot read them */
    private function essTeam(string $nik): array
    {
        if ($nik === '' || ! config('hris_bridge.enabled') || ! config('hris_bridge.users_connection')) {
            return [];
        }
        try {
            $t = config('hris_bridge.superiors_table');
            // UNION (not UNION ALL) drops repeated rows, so a loop in the superior data cannot recurse forever
            $rows = DB::connection(config('hris_bridge.users_connection'))->select("WITH RECURSIVE team AS (
                SELECT nik FROM {$t} WHERE nik_superior_01 = ? OR nik_superior_02 = ?
                UNION SELECT b.nik FROM {$t} b INNER JOIN team x ON b.nik_superior_01 = x.nik OR b.nik_superior_02 = x.nik
            ) SELECT nik FROM team WHERE nik <> ?", [$nik, $nik, $nik]);

            return array_map(fn ($r) => (string) $r->nik, $rows);
        } catch (Throwable $e) {
            Log::warning('Face Card: the ESS superiors cannot be read: '.$e::class);

            return [];
        }
    }

    /** @return array<string, string> master code => name */
    private function names(string $collection): array
    {
        return DB::connection('hris')->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')
            ->map(fn ($n, $k) => (string) ($n ?? $k))->all();
    }

    /** @return array<int, string> the PTKP of today per employee id */
    private function ptkp(array $ids): array
    {
        $out = [];
        foreach (DB::connection('hris')->table('employee_assignments')->where('type', 'PTKP')->where('is_active', true)->whereIn('employee_id', $ids)
            ->where(fn ($w) => $w->whereNull('effective_from')->orWhere('effective_from', '<=', date('Y-m-d')))->orderBy('effective_from')->orderBy('id')->get() as $a) {
            $out[(int) $a->employee_id] = (string) $a->code;
        }

        return $out;
    }

    /** @return list<array{id: int, employee_id: int, name: ?string, date_from: ?string, date_to: ?string, data: array}> */
    private function details(string $section, array $ids): array
    {
        return DB::connection('hris')->table('employee_details')->where('section', $section)->where('is_active', true)->whereIn('employee_id', $ids)
            ->orderBy('employee_id')->orderBy('sequence')->get(['id', 'employee_id', 'name', 'date_from', 'date_to', 'data'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'employee_id' => (int) $d->employee_id, 'name' => $d->name, 'date_from' => $d->date_from, 'date_to' => $d->date_to,
                'data' => json_decode((string) $d->data, true) ?: []])->all();
    }
}

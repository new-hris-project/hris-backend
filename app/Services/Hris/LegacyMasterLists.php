<?php

namespace App\Services\Hris;

use App\Http\Controllers\BaseController;
use App\Models\SettingAttendanceModel;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * full-api: the old master GET routes our modules call (Business Trip, Medical, Time ESS, Development) answered from
 * hris_api.master_records instead of hr_master_YYYY / payroll_YYYY (no code may read the old databases, the user 11-12-2026).
 * Each answer has the same keys, filters, paging and grouping as the old HrMasterController / PayrollController method of the
 * same name, so the screens do not change. A value the new master does not keep is null (listed in the QA document).
 * Extends BaseController only for kategori_parts / group_by_kategori / summary_by_kategori.
 */
class LegacyMasterLists extends BaseController
{
    /** old route => method here */
    public const ROUTES = [
        'GET agama' => 'agama', 'GET department' => 'department', 'GET grup_bisnis' => 'grup_bisnis', 'GET kota' => 'kota',
        'GET lokasi' => 'lokasi', 'GET lokasi_grup' => 'lokasi_grup', 'GET pelanggaran' => 'pelanggaran',
        'GET perusahaan' => 'perusahaan', 'GET provinsi' => 'provinsi', 'GET terminasi' => 'terminasi',
        'GET tingkat_jabatan' => 'tingkat_jabatan', 'GET tingkat_peringatan' => 'tingkat_peringatan',
        'GET tipe_karyawan' => 'tipe_karyawan', 'GET tipe_organisasi' => 'tipe_organisasi',
        'GET komponen_gaji' => 'komponen_gaji', 'GET tipe_pinjaman' => 'tipe_pinjaman',
    ];

    /** @var array<string, Collection> */
    private array $loaded = [];

    /** @return array{0:int,1:array} status and body */
    public function answer(string $name, array $input): array
    {
        $method = self::ROUTES[$name];
        $out = $this->{$method}($input);

        return isset($out['message']) && ! isset($out['data']) ? [400, ['success' => false] + $out] : [200, ['success' => true] + $out];
    }

    /** rows of a collection with the old column names: data + kode, nama, aktif, created_at, updated_at; keyed by kode */
    private function rows(string $collection): Collection
    {
        return $this->loaded[$collection] ??= DB::connection('hris')->table('master_records')->where('collection', $collection)
            ->where('status', '!=', 'Deleted')->orderBy('record_key')->get()
            ->mapWithKeys(function ($r) {
                $data = json_decode((string) $r->data, true) ?: [];

                return [(string) $r->record_key => array_merge($data, [
                    'kode' => (string) $r->record_key,
                    'nama' => $r->name ?? ($data['nama'] ?? null),
                    'aktif' => $r->status === 'Active' ? 1 : 0,
                    'parent_key' => $r->parent_key,
                    'created_at' => $r->created_at ? substr((string) $r->created_at, 0, 19) : null,
                    'updated_at' => $r->updated_at ? substr((string) $r->updated_at, 0, 19) : null,
                ])];
            });
    }

    private function name(string $collection, $kode): ?string
    {
        return $kode === null || $kode === '' ? null : ($this->rows($collection)[(string) $kode]['nama'] ?? null);
    }

    /** text (kode or nama contains, case-insensitive like MySQL) and aktif filters of every old list */
    private function filtered(Collection $rows, array $input, bool $aktif = true): Collection
    {
        if (isset($input['text'])) {
            $t = mb_strtolower((string) $input['text']);
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['kode']), $t) || str_contains(mb_strtolower((string) $r['nama']), $t));
        }
        if ($aktif && isset($input['aktif']) && $input['aktif'] !== '') {
            $rows = $rows->filter(fn ($r) => (string) $r['aktif'] === (string) $input['aktif']);
        }

        return $rows->values();
    }

    /** paginate($limit) of the old lists: total_page, current_page, data */
    private function page(Collection $rows, array $input, callable $map, $limit = null, bool $more = false): array
    {
        $limit = max((int) ($limit ?? ($input['limit'] ?? 10)), 1);
        $page = max((int) ($input['page'] ?? 1), 1);
        $p = new LengthAwarePaginator($rows->forPage($page, $limit)->map($map)->values()->all(), $rows->count(), $limit, $page);
        $res = ['total_page' => $p->lastPage()];
        if ($more) {
            $res['last_page'] = $p->lastPage();
        }
        $res['current_page'] = $p->currentPage();
        if ($more) {
            $res += ['total' => $p->total(), 'per_page' => $p->perPage(), 'has_more' => $p->hasMorePages()];
        }
        $res['data'] = $p->items();

        return $res;
    }

    private static function stamp(array $r): array
    {
        return ['created_at' => $r['created_at'], 'updated_at' => $r['updated_at']];
    }

    private function simple(string $collection, array $input): array
    {
        return $this->page($this->filtered($this->rows($collection), $input), $input,
            fn ($r) => ['kode' => $r['kode'], 'nama' => $r['nama'], 'aktif' => $r['aktif']] + self::stamp($r));
    }

    /** grouped answer (kategori) of kota / lokasi / perusahaan */
    private function grouped(array $rows, array $kategori, array $allowed, bool $summary): array
    {
        $invalid = array_diff($kategori, $allowed);
        if (count($invalid) > 0) {
            return ['message' => 'Kategori '.implode(', ', $invalid).' is not valid, use '.implode(', ', $allowed)];
        }
        $rows = collect($rows)->sortBy(array_merge(array_map(fn ($key) => [$key, 'asc'], $kategori), [['kode', 'asc']]))->values()->all();

        return ['data' => $summary ? $this->summary_by_kategori($rows, $kategori) : $this->group_by_kategori($rows, $kategori)];
    }

    private function agama(array $input): array
    {
        return $this->simple('/agama', $input);
    }

    private function lokasi_grup(array $input): array
    {
        return $this->simple('/lokasi_group', $input);
    }

    private function tingkat_jabatan(array $input): array
    {
        return $this->simple('/tingkat_jabatan', $input);
    }

    private function tipe_organisasi(array $input): array
    {
        return $this->simple('/tipe_organisasi', $input);
    }

    private function department(array $input): array
    {
        return $this->page($this->filtered($this->rows('/department'), $input), $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'],
            'kode_tipe_organisasi' => $r['kode_tipe_organisasi'] ?? null,
            'nama_tipe_organisasi' => $this->name('/tipe_organisasi', $r['kode_tipe_organisasi'] ?? null),
            'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    /** the old answer names the unit "kode_unit_bisnis" / "nama_grup_bisnis" (kept as is) */
    private function grup_bisnis(array $input): array
    {
        return $this->page($this->filtered($this->rows('/group_bisnis'), $input), $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'],
            'kode_unit_bisnis' => $this->unitOf($r),
            'nama_grup_bisnis' => $this->name('/unit_bisnis', $this->unitOf($r)),
            'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    /** the unit of a business group: kode_unit_bisnis when the master keeps it, else the parent */
    private function unitOf(?array $grup): ?string
    {
        $u = $grup['kode_unit_bisnis'] ?? $grup['parent_key'] ?? null;

        return $u === '' ? null : $u;
    }

    private function provinsi(array $input): array
    {
        return $this->page($this->filtered($this->rows('/provinsi'), $input), $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'],
            'kode_negara' => $r['kode_negara'] ?? null, 'nama_negara' => $this->name('/negara', $r['kode_negara'] ?? null),
            'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    private function terminasi(array $input): array
    {
        return $this->page($this->filtered($this->rows('/__terminasi'), $input, false), $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'], 'kategori' => $r['kategori'] ?? null,
            'alasan_terminasi_pph' => $r['alasan_terminasi_pph'] ?? null,
            'rehiring' => isset($r['rehire_ok']) ? ($r['rehire_ok'] === 'Yes' ? 1 : 0) : ($r['rehiring'] ?? null),
        ] + self::stamp($r));
    }

    private function tipe_karyawan(array $input): array
    {
        $yes = fn ($v) => in_array($v, ['Yes', 1, '1', true], true) ? 1 : 0;

        return $this->page($this->filtered($this->rows('/tipe_karyawan'), $input), $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'], 'bulan' => isset($r['bulan']) && $r['bulan'] !== '' ? (int) $r['bulan'] : null,
            'is_ptk' => $yes($r['allow_ptk'] ?? $r['is_ptk'] ?? 0), 'check_so' => $yes($r['check_so'] ?? 0),
            'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    private function komponen_gaji(array $input): array
    {
        return $this->page($this->filtered($this->rows('/komponen_gaji'), $input), $input, function ($r) {
            $grup = ($r['kode_grup_komponen_gaji'] ?? '') !== '' ? $r['kode_grup_komponen_gaji'] : null;

            return [
                'kode' => $r['kode'], 'nama' => $r['nama'],
                'income_or_deduction' => $r['iod'] ?? $r['income_or_deduction'] ?? null,
                'type' => $r['type'] ?? null, 'metode' => $r['metode'] ?? null,
                'kode_grup_komponen_gaji' => $grup,
                'nama_grup_komponen_gaji' => $r['nama_grup_komponen_gaji'] ?? $this->name('/group_komponen_gaji', $grup),
                'aktif' => $r['aktif'],
            ] + self::stamp($r);
        });
    }

    private function tipe_pinjaman(array $input): array
    {
        return $this->page($this->filtered($this->rows('/tipe_pinjaman'), $input), $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'], 'kode_grup_tipe_pinjaman' => $r['kode_grup_tipe_pinjaman'] ?? null,
            'subsidi_perusahaan' => $r['subsidi_perusahaan'] ?? null, 'porsi_karyawan' => $r['porsi_karyawan'] ?? null,
            'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    /** business group of an employee: employees.company_code → perusahaan.kode_grup_bisnis; false when the NIK is unknown */
    private function employeeGroup(string $nik)
    {
        $company = DB::connection('hris')->table('employees')->where('employee_no', $nik)->value('company_code');
        if ($company === null && ! DB::connection('hris')->table('employees')->where('employee_no', $nik)->exists()) {
            return false;
        }

        return $this->rows('/perusahaan')[(string) $company]['kode_grup_bisnis'] ?? null;
    }

    /** violation ↔ warning level per business group (old trn_tingkat_peringatan_detail + _grup_bisnis) */
    private function levelMap(?string $group): Collection
    {
        return $this->rows('/tingkat_pelanggaran')->filter(fn ($r) => ($r['business_group_code'] ?? null) === $group)->values();
    }

    private function pelanggaran(array $input): array
    {
        $rows = $this->filtered($this->rows('/pelanggaran'), $input);
        if (($input['nik'] ?? '') !== '') {
            $group = $this->employeeGroup((string) $input['nik']);
            if ($group === false) {
                return ['message' => 'Biodata not found'];
            }
            $mapped = $this->levelMap($group)->pluck('violation_code')->all();
            $rows = $rows->filter(fn ($r) => in_array($r['kode'], $mapped, true))->values();
        }

        return $this->page($rows, $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'], 'deskripsi' => $r['deskripsi'] ?? null, 'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    private function tingkat_peringatan(array $input): array
    {
        $nik = (string) ($input['nik'] ?? '');
        $violation = (string) ($input['kode_pelanggaran'] ?? '');
        $rows = $this->filtered($this->rows('/tingkat_peringatan'), $input);
        if ($nik !== '' || $violation !== '') {
            if ($nik === '' || $violation === '') {
                return ['message' => 'nik and kode_pelanggaran must be sent together'];
            }
            $group = $this->employeeGroup($nik);
            if ($group === false) {
                return ['message' => 'Biodata not found'];
            }
            $mapped = $this->levelMap($group)->where('violation_code', $violation)->pluck('warning_level_code')->all();
            $rows = $rows->filter(fn ($r) => in_array($r['kode'], $mapped, true))->sortBy('level')->values();
        }

        return $this->page($rows, $input, fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'], 'level' => $r['level'] ?? null, 'period_month' => $r['period_month'] ?? null,
            'aktif' => $r['aktif'],
        ] + self::stamp($r));
    }

    private function kota(array $input): array
    {
        $kategori = $this->kategori_parts($input['kategori'] ?? []);
        $summary = filter_var($input['summary'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($summary && count($kategori) == 0) {
            return ['message' => 'Kategori is required for summary'];
        }
        $kode_provinsi = $input['kode_provinsi'] ?? '';
        $kode_negara = $input['kode_negara'] ?? '';
        $domestic = filter_var($input['domestic'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $area = strtolower(trim((string) ($input['area'] ?? '')));
        $area = in_array($area, ['national', 'regional', 'international'], true) ? $area : '';
        $domestic = $domestic || in_array($area, ['national', 'regional'], true);
        $yes = fn ($v) => in_array($v, ['Yes', 1, '1', true], true);
        $country = fn ($r) => $this->rows('/provinsi')[(string) ($r['kode_provinsi'] ?? '')]['kode_negara'] ?? null;

        $rows = $this->filtered($this->rows('/kota'), $input)
            ->reject(fn ($r) => in_array(mb_strtolower($r['kode']), array_map('mb_strtolower', config('dinas.province_level_kota')), true)) // SQL NOT IN ignores case
            ->when($domestic, fn ($c) => $c->filter(fn ($r) => $r['aktif'] === 1 && $country($r) === config('dinas.domestic_negara')))
            ->when($area === 'national' || $area === 'international', fn ($c) => $c->filter(fn ($r) => $r['aktif'] === 1 && $yes($r['is_kota_besar'] ?? 0)))
            ->when($area === 'regional', fn ($c) => $c->filter(fn ($r) => $r['aktif'] === 1 && $yes($r['tampil_regional'] ?? 0)))
            ->when($kode_provinsi !== '', fn ($c) => $c->filter(fn ($r) => in_array($r['kode_provinsi'] ?? null, (array) $kode_provinsi, true)))
            ->when($kode_negara !== '', fn ($c) => $c->filter(fn ($r) => in_array($country($r), (array) $kode_negara, true)))
            ->values();

        $map = fn ($r) => [
            'kode' => $r['kode'],
            'nama' => $domestic ? (preg_replace('/\s*\([A-Z]{2}\)$/', '', (string) $r['nama']) ?? $r['nama']) : $r['nama'],
            'kode_provinsi' => $r['kode_provinsi'] ?? null, 'nama_provinsi' => $this->name('/provinsi', $r['kode_provinsi'] ?? null),
            'kode_negara' => $country($r), 'nama_negara' => $this->name('/negara', $country($r)),
            'aktif' => $r['aktif'],
        ] + self::stamp($r);

        if (count($kategori) == 0) {
            $limit = (int) ($input['limit'] ?? 0);
            $limit = $limit < 1 ? 20 : min($limit, 100);
            $sorted = $rows->sortBy([fn ($a, $b) => strcasecmp((string) $a['nama'], (string) $b['nama']) ?: strcmp($a['kode'], $b['kode'])])->values();

            return $this->page($sorted, $input, $map, $limit, true);
        }

        return $this->grouped($rows->map($map)->all(), $kategori, ['kode_negara', 'nama_negara', 'kode_provinsi', 'nama_provinsi'], $summary);
    }

    private function lokasi(array $input): array
    {
        $kategori = $this->kategori_parts($input['kategori'] ?? []);
        $map = fn ($r) => [
            'kode' => $r['kode'], 'nama' => $r['nama'],
            'kode_lokasi_grup' => ($r['kode_lokasi_grup'] ?? '') !== '' ? $r['kode_lokasi_grup'] : null,
            'nama_lokasi_grup' => $this->name('/lokasi_group', $r['kode_lokasi_grup'] ?? null),
            'kode_tipe_lokasi' => $r['kode_tipe_lokasi'] ?? null, 'nama_tipe_lokasi' => $this->name('/tipe_lokasi', $r['kode_tipe_lokasi'] ?? null),
            'kode_kota' => ($r['kode_kota'] ?? '') !== '' ? $r['kode_kota'] : null, 'nama_kota' => $this->name('/kota', $r['kode_kota'] ?? null),
            'aktif' => $r['aktif'],
        ] + self::stamp($r);
        $rows = $this->filtered($this->rows('/lokasi'), $input);
        if (count($kategori) == 0) {
            return $this->page($rows, $input, $map);
        }

        return $this->grouped($rows->map($map)->all(), $kategori,
            ['kode_lokasi_grup', 'nama_lokasi_grup', 'kode_tipe_lokasi', 'nama_tipe_lokasi', 'kode_kota', 'nama_kota'], false);
    }

    private function perusahaan(array $input): array
    {
        $kategori = $this->kategori_parts($input['kategori'] ?? []);
        $summary = filter_var($input['summary'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($summary && count($kategori) == 0) {
            return ['message' => 'Kategori is required for summary'];
        }
        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';
        $kode_unit_bisnis = $input['kode_unit_bisnis'] ?? '';
        $groups = $this->rows('/group_bisnis');
        $unit = fn ($r) => $this->unitOf($groups[(string) ($r['kode_grup_bisnis'] ?? '')] ?? null);
        $details = $this->rows('/detail_perusahaan')->groupBy('kode_perusahaan');
        $settings = SettingAttendanceModel::query()->get()->keyBy('kode_perusahaan');

        $rows = $this->filtered($this->rows('/perusahaan'), $input)
            ->when($kode_grup_bisnis !== '', fn ($c) => $c->filter(fn ($r) => in_array($r['kode_grup_bisnis'] ?? null, (array) $kode_grup_bisnis, true)))
            ->when($kode_unit_bisnis !== '', fn ($c) => $c->filter(fn ($r) => in_array($unit($r), (array) $kode_unit_bisnis, true)))
            ->values();

        $map = function ($r) use ($unit, $details, $settings) {
            $setting = $settings[$r['kode']] ?? null;

            return [
                'kode' => $r['kode'], 'nama' => $r['nama'],
                'kode_grup_bisnis' => $r['kode_grup_bisnis'] ?? null, 'nama_grup_bisnis' => $this->name('/group_bisnis', $r['kode_grup_bisnis'] ?? null),
                'kode_unit_bisnis' => $unit($r), 'nama_unit_bisnis' => $this->name('/unit_bisnis', $unit($r)),
                // the old numeric trn_detail_perusahaan.id is not kept by the new master: null
                'lokasi' => collect($details[$r['kode']] ?? [])->sortBy('kode_lokasi')->map(fn ($d) => [
                    'id_detail_perusahaan' => null, 'kode_lokasi' => $d['kode_lokasi'] ?? null, 'nama_lokasi' => $this->name('/lokasi', $d['kode_lokasi'] ?? null),
                ])->values(),
                'aktif' => $r['aktif'],
                'maks_hari_kerja_backdate_absen' => $setting?->max_hari_mundur ?? SettingAttendanceModel::DEFAULT_MAX_HARI_MUNDUR,
                'maks_koreksi_absen_per_bulan' => $setting?->max_revisi,
            ] + self::stamp($r);
        };
        if (count($kategori) == 0) {
            return $this->page($rows, $input, $map);
        }

        return $this->grouped($rows->map($map)->all(), $kategori, ['kode_unit_bisnis', 'nama_unit_bisnis', 'kode_grup_bisnis', 'nama_grup_bisnis'], $summary);
    }
}

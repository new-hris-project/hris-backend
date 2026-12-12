<?php

namespace App\Models;

use App\Models\Compat\BiodataModel;
use App\Models\Compat\TrnKeluargaModel;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class TemplateMedicalModel extends ParentModel
{
    protected $connection = 'ess_master';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_template_medical';
    }

    public function assignment(): HasMany
    {
        return $this->hasMany(TemplateMedicalAssignmentModel::class, 'id_template_medical', 'id');
    }

    public function karyawan(): HasMany
    {
        return $this->hasMany(TemplateMedicalKaryawanModel::class, 'id_template_medical', 'id');
    }

    public function detail(): HasMany
    {
        return $this->hasMany(TemplateMedicalDetailModel::class, 'id_template_medical', 'id');
    }

    ## Fields an employee is matched on, every field needs at least one value, * = every value including ones added later
    public static $fields = ['lokasi', 'jenis_kelamin', 'status_pernikahan', 'grup_tingkat_jabatan', 'tipe_karyawan', 'kewarganegaraan'];

    ## Fields a template may leave out: no rows = every value (templates saved before the field existed keep matching everyone)
    public static $fields_opsional = ['kewarganegaraan'];

    ## Nationality values of the kewarganegaraan field: WNI = Indonesian (nationality INA or empty), WNA = any other nationality
    public static $kewarganegaraan = ['WNI' => 'WNI (Indonesia)', 'WNA' => 'WNA (foreign)'];

    public static function kewarganegaraan($kode)
    {
        $kode = strtoupper(trim((string)$kode));

        return $kode === '' || $kode === 'INA' ? 'WNI' : 'WNA';
    }

    ## Payroll component of the basic salary for {gaji_pokok}
    public static $komponen_gaji_pokok = 'I01';

    ## Template versions used for the period starting 1 Jan $tahun, with everything matching and generate need, loaded in 4 queries
    ## Per kode the latest version with tanggal_efektif <= 1 Jan $tahun, skipped when the kode is not aktif (aktif is per kode, so a retired kode never falls back to an older version)
    ## Returns ['versi' => [id => model], 'field' => [id => [field => [nilai => true]]], 'nik' => [nik => [id, ...]]]
    public static function versi_tahun($tahun)
    {
        $versi = self::where('tanggal_efektif', '<=', $tahun . '-01-01')
            ->orderByDesc('tanggal_efektif')->get()
            ->unique('kode')
            ->where('aktif', 1)
            ->values();

        $versi->load(['assignment', 'karyawan', 'detail.expense']);

        $index = ['versi' => [], 'field' => [], 'nik' => []];
        foreach ($versi as $item) {
            $index['versi'][$item->id] = $item;
            $index['field'][$item->id] = self::field_index($item->assignment);

            foreach ($item->karyawan as $karyawan) {
                $index['nik'][$karyawan->nik][] = $item->id;
            }
        }

        return $index;
    }

    ## The 5 values of an employee to match on, null when the employee has no record of it
    ## $biodata needs riwayat_posisi.trn_posisi.trn_department, riwayat_tingkat_jabatan.tingkat_jabatan and riwayat_tipe_karyawan
    ## Location is from the organisation structure, its department row is picked by department + physical location when the employee is created
    public static function atribut_karyawan($biodata)
    {
        return [
            'lokasi' => $biodata->riwayat_posisi?->trn_posisi?->trn_department?->kode_lokasi,
            'jenis_kelamin' => $biodata->jenis_kelamin,
            'status_pernikahan' => $biodata->kode_status_pernikahan,
            'grup_tingkat_jabatan' => $biodata->riwayat_tingkat_jabatan?->tingkat_jabatan?->kode_grup_tingkat_jabatan,
            'tipe_karyawan' => $biodata->riwayat_tipe_karyawan?->kode_tipe_karyawan,
            'kewarganegaraan' => self::kewarganegaraan($biodata->kewarganegaraan ?? null),
        ];
    }

    ## Id of the template version of an employee from versi_tahun's $index
    ## A NIK assignment wins over the 6 field match. Returns null and fills $reason when no template or more than one matches
    public static function cocokkan_template($nik, $atribut, $index, &$reason = null)
    {
        $reason = null;

        $by_nik = $index['nik'][$nik] ?? [];
        if (count($by_nik) === 1) {
            return $by_nik[0];
        }
        if (count($by_nik) > 1) {
            $reason = 'Assigned to multiple templates: ' . self::kode_of($by_nik, $index);
            return null;
        }

        $match = [];
        foreach ($index['field'] as $id => $field) {
            if (self::field_match($field, $atribut)) {
                $match[] = $id;
            }
        }

        if (count($match) === 1) {
            return $match[0];
        }

        if (count($match) > 1) {
            $reason = 'Matches multiple templates: ' . self::kode_of($match, $index);
        } else {
            $label = [];
            foreach (self::$fields as $key) {
                $label[] = $key . ' ' . ($atribut[$key] ?? '-');
            }
            $reason = 'No template matches the employee (' . implode(', ', $label) . ')';
        }

        return null;
    }

    ## Kode of other active templates that overlap $field ([field => [nilai, ...]]) from 1 Jan $tahun onwards
    ## Two templates overlap when they share at least one value in all 6 fields, * shares every value
    public static function overlap_template($field, $kode_kecuali, $tahun)
    {
        $versi = self::versi_berlaku_sejak($tahun, $kode_kecuali);
        if ($versi->isEmpty()) {
            return [];
        }

        $assignment = TemplateMedicalAssignmentModel::whereIn('id_template_medical', $versi->pluck('id')->all())->get()
            ->groupBy('id_template_medical');

        $field_baru = self::field_index_input($field);

        $kode = [];
        foreach ($versi as $item) {
            if (self::field_overlap($field_baru, self::field_index($assignment[$item->id] ?? collect()))) {
                $kode[$item->kode] = true;
            }
        }

        return array_keys($kode);
    }

    ## [nik => kode] of NIKs in $nik that are already assigned to another active template from 1 Jan $tahun onwards
    public static function nik_konflik($nik, $kode_kecuali, $tahun)
    {
        if (empty($nik)) {
            return [];
        }

        $versi = self::versi_berlaku_sejak($tahun, $kode_kecuali)->keyBy('id');
        if ($versi->isEmpty()) {
            return [];
        }

        $konflik = [];
        $karyawan = TemplateMedicalKaryawanModel::whereIn('id_template_medical', $versi->keys()->all())
            ->whereIn('nik', $nik)->get(['id_template_medical', 'nik']);
        foreach ($karyawan as $item) {
            $konflik[$item->nik] = $versi[$item->id_template_medical]->kode;
        }

        return $konflik;
    }

    ## Versions of $kode a NIK assignment from 1 Jan $tahun applies to: the one in force on 1 Jan $tahun and every later one, newest first
    public static function versi_assignment($kode, $tahun)
    {
        $mulai = $tahun . '-01-01';
        $versi = self::where('kode', $kode)->orderByDesc('tanggal_efektif')->get(['id', 'kode', 'nama', 'tanggal_efektif', 'aktif']);

        $berlaku = $versi->first(function ($item) use ($mulai) {
            return $item->tanggal_efektif <= $mulai;
        });

        return $versi->filter(function ($item) use ($mulai, $berlaku) {
            return $item->tanggal_efektif > $mulai || (isset($berlaku) && $item->id === $berlaku->id);
        })->values();
    }

    ## NIKs of active employees on $tanggal whose 6 values match the assignment of $versi (assignment relation is loaded when missing)
    public static function nik_cocok($versi, $tanggal)
    {
        $field = self::field_index($versi->assignment);
        $data = self::data_karyawan(null, $tanggal);

        $nik = [];
        foreach ($data['karyawan'] as $karyawan) {
            if (self::field_match($field, self::atribut_karyawan($karyawan))) {
                $nik[] = (string)$karyawan->nik;
            }
        }

        return $nik;
    }

    ## Active templates in force in $tahun whose 6 fields match $atribut, as [['kode', 'nama']]
    ## With $index from versi_tahun the kodes the NIK is on the list of are in ['nik'] of it
    public static function template_cocok($atribut, $index)
    {
        $hasil = [];
        foreach ($index['field'] as $id => $field) {
            if (self::field_match($field, $atribut)) {
                $hasil[] = ['kode' => $index['versi'][$id]->kode, 'nama' => $index['versi'][$id]->nama];
            }
        }

        return $hasil;
    }

    ## Active employees with everything matching and generate need on $tanggal, $nik null = every active employee
    ## Loads in a fixed number of queries whatever the number of employees (no query per employee)
    ## Returns ['karyawan' => Collection keyed by nik, 'keluarga' => [nik => Collection of living family], 'gaji_pokok' => [nik => upah], 'aktif' => [nik => true]]
    public static function data_karyawan($nik, $tanggal)
    {
        $query = BiodataModel::select('nik', 'nama', 'jenis_kelamin', 'kode_status_pernikahan', 'tanggal_bergabung', 'kewarganegaraan')
            ->with([
                'riwayat_posisi.trn_posisi.trn_department',
                'riwayat_tingkat_jabatan.tingkat_jabatan',
                'riwayat_tipe_karyawan',
            ])
            ->whereNull('tanggal_resign')
            ->whereDoesntHave('trn_terminasi', function ($query) {
                $query->whereNotNull('approved_at');
            });
        if (isset($nik)) {
            $query->whereIn('nik', (array)$nik);
        }
        $karyawan = $query->get()->keyBy('nik');

        $semua = !isset($nik);
        $nik_karyawan = $karyawan->keys()->all();

        ## all employees: no whereIn of thousands of NIKs, the whole table is read once
        $keluarga_query = TrnKeluargaModel::where('hidup', 1);
        if (!$semua) {
            $keluarga_query->whereIn('nik', $nik_karyawan);
        }
        $keluarga = $keluarga_query->orderBy('tanggal_lahir')->get()->groupBy('nik')->all();

        ## when husband and wife both work here the line's pasangan_karyawan decides who claims for the family (TemplateMedicalDetailModel::tanggung_keluarga),
        ## so a spouse with nik_karyawan must be known as active, one query for the ones not loaded above
        $aktif = array_fill_keys($nik_karyawan, true);
        if (!$semua) {
            $nik_pasangan = [];
            foreach ($keluarga as $rows) {
                foreach ($rows as $row) {
                    if (in_array($row->relasi, TemplateMedicalDetailModel::$relasi_pasangan) && isset($row->nik_karyawan) && !isset($aktif[$row->nik_karyawan])) {
                        $nik_pasangan[$row->nik_karyawan] = true;
                    }
                }
            }

            if (!empty($nik_pasangan)) {
                $aktif_pasangan = BiodataModel::whereIn('nik', array_keys($nik_pasangan))->whereNull('tanggal_resign')->pluck('nik')->all();
                $aktif += array_fill_keys($aktif_pasangan, true);
            }
        }

        return [
            'karyawan' => $karyawan,
            'keluarga' => $keluarga,
            'gaji_pokok' => self::gaji_pokok($semua ? null : $nik_karyawan, $tanggal),
            'aktif' => $aktif,
        ];
    }

    ## [nik => upah] of the basic salary on $tanggal, $nik null = everyone
    ## full-api: from HRIS (SalaryService: the opening basic salary, then the posted salary SKs up to $tanggal), not payroll_2026
    public static function gaji_pokok($nik, $tanggal)
    {
        $employees = \Illuminate\Support\Facades\DB::connection('hris')->table('employees')
            ->when(isset($nik), fn ($q) => $q->whereIn('employee_no', (array) $nik))->pluck('employee_no', 'id')->all();
        if (empty($employees)) {
            return [];
        }

        $gaji = [];
        foreach (app(\App\Services\Hris\SalaryService::class)->all(array_keys($employees), (string) $tanggal) as $id => $salary) {
            if ($salary['basic'] !== null && $salary['basic'] !== '') {
                $gaji[(string) $employees[$id]] = (float) $salary['basic'];
            }
        }

        return $gaji;
    }

    ## Balances an employee gets from template version $versi (with detail loaded) in $periode ['mulai' => Y-m-d, 'akhir' => Y-m-d], tenure checked on $tanggal_run
    ## Used by generate and by the template preview, nothing is written. $data is from data_karyawan, $atribut from atribut_karyawan
    ## Returns rows [nik, kode_medical, id_template_medical, id_template_medical_detail, id_keluarga, level, amount, start_date, exp_date]
    ## A line that is skipped is added to $skip as ['nik', 'kode_medical', 'reason']
    public static function saldo_karyawan($versi, $karyawan, $atribut, $data, $periode, $tanggal_run, &$skip)
    {
        $nik = $karyawan->nik;
        $rows = [];

        $bulan_periode = $versi->masa_berlaku_tahun * 12;
        $tanggal_bergabung = Carbon::parse($karyawan->tanggal_bergabung)->startOfDay();
        $level = $atribut['grup_tingkat_jabatan'] ?? '';

        foreach ($versi->detail as $detail) {
            $tanggal_berhak = $tanggal_bergabung->copy()->addMonthsNoOverflow((int)$detail->min_masa_kerja_bulan)->format('Y-m-d');
            if ($tanggal_berhak > $tanggal_run || $tanggal_berhak > $periode['akhir']) {
                $skip[] = ['nik' => $nik, 'kode_medical' => $detail->kode_medical, 'reason' => 'Not eligible yet (eligible on ' . $tanggal_berhak . ')', 'tanggal_berhak' => $tanggal_berhak];
                continue;
            }

            if (str_contains($detail->formula, '{gaji_pokok}') && !isset($data['gaji_pokok'][$nik])) {
                $skip[] = ['nik' => $nik, 'kode_medical' => $detail->kode_medical, 'reason' => 'Basic salary not found'];
                continue;
            }

            $start_date = max($periode['mulai'], $tanggal_berhak);
            $exp_date = $periode['akhir'];

            $tanggung_keluarga = TemplateMedicalDetailModel::tanggung_keluarga($detail, $nik, $karyawan->jenis_kelamin, $data['keluarga'], $data['aktif']);
            $keluarga = TemplateMedicalDetailModel::keluarga_berhak($detail, $data['keluarga'][$nik] ?? null, $start_date, $tanggung_keluarga);

            $mulai = Carbon::parse($start_date);
            $akhir = Carbon::parse($exp_date);
            $vars = [
                'gaji_pokok' => $data['gaji_pokok'][$nik] ?? 0,
                'masa_kerja_bulan' => (int)floor($tanggal_bergabung->diffInMonths($mulai)),
                'jumlah_tanggungan' => count($keluarga),
            ];
            $sisa_bulan = ($akhir->year * 12 + $akhir->month) - ($mulai->year * 12 + $mulai->month) + 1;
            $prorate = $detail->prorate && $start_date > $periode['mulai'];

            $amount = TemplateMedicalDetailModel::hitung_amount($detail->formula, $vars, $detail->max_amount, $prorate, $sisa_bulan, $bulan_periode, $reason);
            if ($amount === null) {
                $skip[] = ['nik' => $nik, 'kode_medical' => $detail->kode_medical, 'reason' => $reason];
                continue;
            }

            ## pooled: one balance for the employee and family (id_keluarga null), per_person: one balance per person
            $pemegang = [null];
            if ($detail->mode_sharing === 'per_person') {
                $pemegang = $detail->allow_self ? [null] : [];
                foreach ($keluarga as $row) {
                    $pemegang[] = $row->id;
                }
            }

            foreach ($pemegang as $id_keluarga) {
                $rows[] = [
                    'nik' => $nik,
                    'kode_medical' => $detail->kode_medical,
                    'id_template_medical' => $versi->id,
                    'id_template_medical_detail' => $detail->id,
                    'id_keluarga' => $id_keluarga,
                    'level' => $level,
                    'amount' => $amount,
                    'start_date' => $start_date,
                    'exp_date' => $exp_date,
                ];
            }
        }

        return $rows;
    }

    ## Re-generates the medical of everyone affected by saving template $kode, when the saved version $id_versi is the one in force this year
    ## and the kode is active: holders of an active balance from any version of $kode, and employees with template balances who now match
    ## $id_versi (its criteria or NIK list changed). Old balances end yesterday and new ones start today from the template each employee
    ## matches now, worth the new amount minus what was used in the period (regenerate_karyawan, forced with $jenis 'template').
    ## Returns ['jalan' => bool, 'regenerated' => [nik], 'skipped' => [nik => reason], 'failed' => [nik => reason]]
    public static function regenerate_template($kode, $id_versi, $by, $referensi)
    {
        $today = Carbon::today()->format('Y-m-d');
        $hasil = ['jalan' => false, 'regenerated' => [], 'skipped' => [], 'failed' => []];

        $index = self::versi_tahun((int)substr($today, 0, 4));
        if (!isset($index['versi'][$id_versi])) {
            return $hasil;
        }
        $hasil['jalan'] = true;

        ## one regenerate per employee: a big template takes longer than the default limit, and must finish even if the caller disconnects
        set_time_limit(0);
        ignore_user_abort(true);

        $saldo = SaldoMedicalModel::whereNotNull('id_template_medical')
            ->where('start_date', '<=', $today)->where('exp_date', '>=', $today)
            ->get(['nik', 'id_template_medical']);
        $id_kode = self::where('kode', $kode)->pluck('id')->flip()->all();

        $nik = [];
        foreach ($saldo as $item) {
            if (isset($id_kode[$item->id_template_medical])) {
                $nik[(string)$item->nik] = true;
            }
        }

        ## employees holding another template's balances who now match this version
        $lain = $saldo->filter(function ($item) use ($nik) {
            return !isset($nik[(string)$item->nik]);
        })->pluck('nik')->map(function ($item) {
            return (string)$item;
        })->unique()->values()->all();
        if (!empty($lain)) {
            $data = self::data_karyawan($lain, $today);
            foreach ($data['karyawan'] as $karyawan) {
                if (self::cocokkan_template($karyawan->nik, self::atribut_karyawan($karyawan), $index) == $id_versi) {
                    $nik[(string)$karyawan->nik] = true;
                }
            }
        }

        foreach (array_keys($nik) as $item) {
            $res = self::regenerate_karyawan((string)$item, $today, 'template', 1, $by, $referensi);
            if ($res['status'] === 'regenerated') {
                $hasil['regenerated'][] = (string)$item;
            } else if ($res['status'] === 'failed') {
                $hasil['failed'][(string)$item] = $res['reason'];
            } else {
                $hasil['skipped'][(string)$item] = $res['reason'];
            }
        }

        return $hasil;
    }

    ## Re-generates an employee's medical after a PCN ($jenis 'pcn'), a family change ($jenis 'keluarga') or a template change ($jenis 'template', always forced) effective on $tanggal_ubah
    ## Runs only when the employee has template balances, matches a template, and the template's regenerate_pcn / regenerate_keluarga
    ## (or the HR override $paksa 0 / 1, null = the template's setting) is on. Old balances end the day before the change, new ones run
    ## to the end of the current period and are worth the new amount minus what was used in the period. A balance that starts on the
    ## change date is updated in place instead. Every old -> new pair is kept in trn_saldo_medical_lanjutan for propagation and un-posting
    ## $referensi is what caused it (pcn:{id}, keluarga:{id}). Returns ['status' => regenerated / skipped / failed, 'reason', 'saldo']
    public static function regenerate_karyawan($nik, $tanggal_ubah, $jenis, $paksa, $by, $referensi)
    {
        $today = Carbon::today()->format('Y-m-d');
        $hasil = function ($status, $reason, $saldo = []) {
            return ['status' => $status, 'reason' => $reason, 'saldo' => $saldo];
        };

        ## balances of the current period: on the change date, or today for a change in the past (a late approval)
        $acuan = max($tanggal_ubah, $today);
        $lama = SaldoMedicalModel::with('template_detail')->where('nik', $nik)->whereNotNull('id_template_medical')
            ->where('start_date', '<=', $acuan)->where('exp_date', '>=', $acuan)->get();
        if ($lama->isEmpty()) {
            ## nothing to carry over: a PCN or a new employee gets a first-time generate from the template they match now (a family change does not)
            if ($jenis === 'keluarga' || $jenis === 'template') {
                return $hasil('skipped', 'No medical template balance on ' . $acuan);
            }
            if ($jenis === 'pcn' && isset($paksa) && !$paksa) {
                return $hasil('skipped', 'Re-generate is turned off for this PCN, no medical balance is generated');
            }

            return self::generate_karyawan($nik, $tanggal_ubah, $jenis === 'pcn' ? $tanggal_ubah : null, $by, $referensi);
        }
        if ($jenis === 'karyawan_baru') {
            return $hasil('skipped', 'Employee already has medical template balances');
        }

        ## a change before the period: a PCN applies from the period start, a family member registered late from the date entered
        $mulai_periode = $lama->min('start_date');
        if ($tanggal_ubah < $mulai_periode) {
            $tanggal_ubah = $jenis === 'keluarga' ? max($today, $mulai_periode) : $mulai_periode;
        }
        $akhir_periode = $lama->max('exp_date');

        $index = self::versi_tahun((int)substr($tanggal_ubah, 0, 4));
        $data = self::data_karyawan([$nik], $tanggal_ubah);
        $karyawan = $data['karyawan']->first();
        if (!isset($karyawan)) {
            return $hasil('skipped', 'Employee is not active');
        }

        $atribut = self::atribut_karyawan($karyawan);
        $id_versi = self::cocokkan_template($nik, $atribut, $index, $reason);
        if (!isset($id_versi)) {
            return $hasil('skipped', $reason . ', the current balances are kept');
        }
        $versi = $index['versi'][$id_versi];

        $jalan = isset($paksa) ? (bool)$paksa : (bool)$versi->{'regenerate_' . $jenis};
        if (!$jalan) {
            return $hasil('skipped', 'Re-generate is off for template ' . $versi->kode . ', the current balances are kept');
        }

        $skip = [];
        $baru = self::saldo_karyawan($versi, $karyawan, $atribut, $data, ['mulai' => $tanggal_ubah, 'akhir' => $akhir_periode], $tanggal_ubah, $skip);

        ## used in the period of every old balance and of the balances they follow from, one query per chain level
        $semua_id = SaldoMedicalLanjutanModel::leluhur($lama->pluck('id')->all());
        $used = SaldoMedicalModel::whereIn('id', $semua_id)->pluck('used', 'id')->all();

        $rencana = [];
        $lama_per_kode = $lama->groupBy('kode_medical');
        foreach ($baru as $row) {
            $lama_kode = $lama_per_kode[$row['kode_medical']] ?? collect();
            $detail_baru = $versi->detail->firstWhere('id', $row['id_template_medical_detail']);

            ## pooled inherits every old balance of the type, per person inherits the same holder, or the old pooled one
            if ($detail_baru->mode_sharing !== 'per_person') {
                $warisan = $lama_kode;
            } else {
                $warisan = $lama_kode->filter(function ($item) use ($row) {
                    return $item->id_keluarga == $row['id_keluarga'];
                });
                if ($warisan->isEmpty() && isset($row['id_keluarga'])) {
                    $warisan = $lama_kode->filter(function ($item) {
                        return !isset($item->id_keluarga) && $item->template_detail?->mode_sharing !== 'per_person';
                    });
                }
            }

            ## the same holder's balance starting on the change date is updated in place (a new row would repeat its start date)
            $ganti = $warisan->first(function ($item) use ($row, $tanggal_ubah) {
                return $item->id_keluarga == $row['id_keluarga'] && $item->start_date >= $tanggal_ubah;
            });
            ## a balance of this holder with the same start date that an earlier re-generate closed (exp_date before start_date, so not in $lama)
            ## is reused in place too: a new row would break UQ_saldo_medical (before: re-generate failed, 12-12-2026)
            $ganti ??= SaldoMedicalModel::where('nik', $nik)->where('kode_medical', $row['kode_medical'])->where('start_date', $row['start_date'])
                ->when(isset($row['id_keluarga']), fn($q) => $q->where('id_keluarga', $row['id_keluarga']), fn($q) => $q->whereNull('id_keluarga'))
                ->whereColumn('exp_date', '<', 'start_date')->first();

            $id_warisan = $warisan->pluck('id')->all();
            if (isset($ganti) && !$warisan->contains('id', $ganti->id)) {
                ## a closed balance reused in place: what its own predecessors used in the period still counts
                $id_warisan[] = $ganti->id;
            }
            $id_warisan = SaldoMedicalLanjutanModel::leluhur($id_warisan);
            $used += SaldoMedicalModel::whereIn('id', array_diff($id_warisan, array_keys($used)))->pluck('used', 'id')->all();
            $dipotong = 0;
            foreach ($id_warisan as $id) {
                if (!isset($ganti) || $id != $ganti->id) {
                    $dipotong += (float)($used[$id] ?? 0);
                }
            }

            $rencana[] = ['row' => $row, 'warisan' => $warisan, 'ganti' => $ganti, 'dipotong' => $dipotong];
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $sebelum_ubah = Carbon::parse($tanggal_ubah)->subDay()->format('Y-m-d');

        $log = new LogGenerateMedicalModel();
        $log->trigger = 'regenerate';
        $log->referensi = $referensi;
        $log->tahun = (int)substr($tanggal_ubah, 0, 4);
        $log->status = 'running';
        $log->lock_key = 'medical';
        $log->created_at = $now;
        $log->updated_at = $now;
        $log->created_by = $by;
        try {
            $log->save();
        } catch (\Illuminate\Database\QueryException $e) {
            return $hasil('failed', ($e->errorInfo[1] ?? null) == 1062 ? 'Generate is already running, please try again' : 'Failed to re-generate medical');
        }

        $connection = DB::connection('ess_transaction');
        $saldo_hasil = [];
        try {
            $connection->beginTransaction();

            $diganti = [];
            $lanjutan = [];
            foreach ($rencana as $item) {
                $row = $item['row'];
                $amount = max(0, $row['amount'] - $item['dipotong']);

                if (isset($item['ganti'])) {
                    $saldo = SaldoMedicalModel::where('id', $item['ganti']->id)->lockForUpdate()->first();
                    $data_lama = json_encode($saldo->only(['amount', 'used', 'level', 'id_template_medical', 'id_template_medical_detail', 'exp_date', 'sumber']));
                    $diganti[$saldo->id] = true;
                } else {
                    $saldo = new SaldoMedicalModel();
                    $saldo->nik = $nik;
                    $saldo->kode_medical = $row['kode_medical'];
                    $saldo->id_keluarga = $row['id_keluarga'];
                    $saldo->id_saldo_medical_sebelumnya = $item['warisan']->first(function ($old) use ($row) {
                        return $old->id_keluarga == $row['id_keluarga'];
                    })?->id;
                    $saldo->used = 0;
                    $saldo->plafon_proporsional = 0;
                    $saldo->start_date = $row['start_date'];
                    $saldo->created_at = $now;
                    $saldo->created_by = $by;
                    $data_lama = null;
                }

                $saldo->id_template_medical = $row['id_template_medical'];
                $saldo->id_template_medical_detail = $row['id_template_medical_detail'];
                $saldo->level = $row['level'];
                $saldo->amount = $amount;
                $saldo->exp_date = $row['exp_date'];
                $saldo->sumber = 'regenerate';
                $saldo->updated_at = $now;
                $saldo->updated_by = $by;
                $saldo->save();

                if (isset($data_lama)) {
                    $lanjutan[] = ['id_saldo_lama' => $saldo->id, 'id_saldo_baru' => $saldo->id, 'exp_date_lama' => $item['ganti']->exp_date, 'dipotong' => $item['dipotong'], 'data_lama' => $data_lama];
                }
                foreach ($item['warisan'] as $old) {
                    if (!isset($item['ganti']) || $old->id != $item['ganti']->id) {
                        $lanjutan[] = ['id_saldo_lama' => $old->id, 'id_saldo_baru' => $saldo->id, 'exp_date_lama' => $old->exp_date, 'dipotong' => (float)$old->used, 'data_lama' => null];
                    }
                }

                $saldo_hasil[] = ['id' => $saldo->id, 'kode_medical' => $saldo->kode_medical, 'id_keluarga' => $saldo->id_keluarga, 'amount' => $amount, 'dipotong' => $item['dipotong'], 'start_date' => $saldo->start_date, 'exp_date' => $saldo->exp_date, 'diganti_di_tempat' => isset($data_lama)];
            }

            ## every other old balance ends the day before the change, also types the new template no longer has
            $sudah_ada = [];
            foreach ($lanjutan as $item) {
                $sudah_ada[$item['id_saldo_lama']] = true;
            }
            foreach ($lama as $old) {
                if (isset($diganti[$old->id])) {
                    continue;
                }
                if (!isset($sudah_ada[$old->id])) {
                    $lanjutan[] = ['id_saldo_lama' => $old->id, 'id_saldo_baru' => 0, 'exp_date_lama' => $old->exp_date, 'dipotong' => 0, 'data_lama' => null];
                }
            }
            $id_ditutup = $lama->pluck('id')->diff(array_keys($diganti))->values()->all();
            if (!empty($id_ditutup)) {
                SaldoMedicalModel::whereIn('id', $id_ditutup)->update(['exp_date' => $sebelum_ubah, 'updated_at' => $now, 'updated_by' => $by]);
            }

            ## a balance replaced in place or closed a second time (template saved again) already has that row: keep the first row, it holds the
            ## data from before the first change, so un-posting still restores the original (before: duplicate key, re-generate failed, 12-12-2026)
            $sudah_tercatat = SaldoMedicalLanjutanModel::whereIn('id_saldo_lama', array_column($lanjutan, 'id_saldo_lama'))->get(['id_saldo_lama', 'id_saldo_baru'])
                ->mapWithKeys(fn($item) => [(int)$item->id_saldo_lama . '-' . (int)$item->id_saldo_baru => true])->all();
            $lanjutan = array_values(array_filter($lanjutan, fn($item) => !isset($sudah_tercatat[(int)$item['id_saldo_lama'] . '-' . (int)$item['id_saldo_baru']])));
            foreach ($lanjutan as $i => $item) {
                $lanjutan[$i] = $item + ['id_log_generate_medical' => $log->id, 'created_at' => $now];
            }
            if (!empty($lanjutan)) {
                SaldoMedicalLanjutanModel::insert($lanjutan);
            }

            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $log->status = 'failed';
            $log->pesan = $e->getMessage();
            $log->lock_key = null;
            $log->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $log->save();

            return $hasil('failed', 'Failed to re-generate medical');
        }

        $log->status = 'success';
        $log->generated = count($saldo_hasil);
        $log->skipped_invalid = count($skip);
        $log->lock_key = null;
        $log->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $log->save();

        LogGenerateMedicalTemplateModel::insert([
            'id_log_generate_medical' => $log->id,
            'id_template_medical' => $versi->id,
            'kode_template' => $versi->kode,
            'tanggal_efektif' => $versi->tanggal_efektif,
            'jumlah_karyawan' => 1,
            'jumlah_saldo' => count($saldo_hasil),
            'created_at' => $now,
        ]);

        return ['status' => 'regenerated', 'reason' => null, 'saldo' => $saldo_hasil, 'skipped' => $skip, 'kode_template' => $versi->kode, 'tanggal_ubah' => $tanggal_ubah, 'id_log_generate_medical' => $log->id];
    }

    ## First-time generate of one employee's medical from the template they match, for a new employee ($jenis karyawan_baru) or a PCN of someone
    ## without template balances. $tanggal_run is the date the template version, tenure and basic salary are read on, never before today (a future
    ## join date reads on that date), and its year is the period. $mulai_periode null = 1 Jan of that year, so a late joiner is prorated by the line's
    ## toggle; a PCN passes its effective date, so the balances run from it with no proration. Lines not eligible yet are returned in 'pending'
    ## with their eligibility date, a balance overlapping an existing one of the same holder and type is skipped, so running it twice adds nothing
    ## Logged as a regenerate with id_saldo_lama 0 (no predecessor), so unposting_regenerate($referensi) deletes what it created
    ## Returns ['status' => generated / skipped / failed, 'reason', 'saldo', 'skipped', 'pending', 'kode_template', 'id_log_generate_medical']
    public static function generate_karyawan($nik, $tanggal_run, $mulai_periode, $by, $referensi)
    {
        $hasil = function ($status, $reason, $extra = []) {
            return ['status' => $status, 'reason' => $reason] + $extra + ['saldo' => [], 'skipped' => [], 'pending' => []];
        };

        $tanggal_run = max($tanggal_run, Carbon::today()->format('Y-m-d'));
        $tahun = (int)substr($tanggal_run, 0, 4);
        $mulai_periode = max($mulai_periode ?? '', $tahun . '-01-01');

        $data = self::data_karyawan([$nik], $tanggal_run);
        $karyawan = $data['karyawan']->first();
        if (!isset($karyawan)) {
            return $hasil('skipped', 'Employee is not active');
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $log = new LogGenerateMedicalModel();
        $log->trigger = 'regenerate';
        $log->referensi = $referensi;
        $log->tahun = $tahun;
        $log->status = 'running';
        $log->created_at = $now;
        $log->updated_at = $now;
        $log->created_by = $by;

        $atribut = self::atribut_karyawan($karyawan);
        $index = self::versi_tahun($tahun);
        $id_versi = self::cocokkan_template($nik, $atribut, $index, $reason);
        if (!isset($id_versi)) {
            ## a gap in the templates, logged so HR can see it
            $log->status = 'success';
            $log->generated = 0;
            $log->no_template = 1;
            $log->pesan = $reason;
            $log->save();

            //# no_template: callers that must have a template (new employee approval) treat this as an error, not as a skip
            return $hasil('skipped', $reason, ['id_log_generate_medical' => $log->id, 'no_template' => true]);
        }
        $versi = $index['versi'][$id_versi];

        $periode = ['mulai' => $mulai_periode, 'akhir' => ($tahun + $versi->masa_berlaku_tahun - 1) . '-12-31'];
        $skip = [];
        $baru = self::saldo_karyawan($versi, $karyawan, $atribut, $data, $periode, $tanggal_run, $skip);

        $pending = [];
        foreach ($skip as $item) {
            if (isset($item['tanggal_berhak'])) {
                $pending[] = ['kode_medical' => $item['kode_medical'], 'tanggal_berhak' => $item['tanggal_berhak']];
            }
        }

        $existing = SaldoMedicalModel::where('nik', $nik)->where('exp_date', '>=', $periode['mulai'])->where('start_date', '<=', $periode['akhir'])
            ->get(['kode_medical', 'id_keluarga', 'start_date', 'exp_date']);
        $rencana = [];
        foreach ($baru as $row) {
            $bentrok = $existing->first(function ($item) use ($row) {
                return $item->kode_medical == $row['kode_medical'] && $item->id_keluarga == $row['id_keluarga']
                    && $item->start_date <= $row['exp_date'] && $item->exp_date >= $row['start_date'];
            });
            if (!isset($bentrok)) {
                $rencana[] = $row;
            }
        }

        $extra = ['skipped' => $skip, 'pending' => $pending, 'kode_template' => $versi->kode];
        if (empty($rencana)) {
            return $hasil('skipped', 'No medical balance to generate', $extra);
        }

        $log->lock_key = 'medical';
        try {
            $log->save();
        } catch (\Illuminate\Database\QueryException $e) {
            return $hasil('failed', ($e->errorInfo[1] ?? null) == 1062 ? 'Generate is already running, please try again' : 'Failed to generate medical', $extra);
        }

        $connection = DB::connection('ess_transaction');
        $saldo_hasil = [];
        try {
            $connection->beginTransaction();

            $lanjutan = [];
            foreach ($rencana as $row) {
                $saldo = new SaldoMedicalModel();
                $saldo->nik = $nik;
                $saldo->kode_medical = $row['kode_medical'];
                $saldo->id_keluarga = $row['id_keluarga'];
                $saldo->id_template_medical = $row['id_template_medical'];
                $saldo->id_template_medical_detail = $row['id_template_medical_detail'];
                $saldo->level = $row['level'];
                $saldo->amount = $row['amount'];
                $saldo->used = 0;
                $saldo->plafon_proporsional = 0;
                $saldo->start_date = $row['start_date'];
                $saldo->exp_date = $row['exp_date'];
                $saldo->sumber = 'generate';
                $saldo->created_at = $now;
                $saldo->created_by = $by;
                $saldo->updated_at = $now;
                $saldo->updated_by = $by;
                $saldo->save();

                $lanjutan[] = ['id_log_generate_medical' => $log->id, 'id_saldo_lama' => 0, 'id_saldo_baru' => $saldo->id, 'exp_date_lama' => $row['exp_date'], 'dipotong' => 0, 'data_lama' => null, 'created_at' => $now];
                $saldo_hasil[] = ['id' => $saldo->id, 'kode_medical' => $saldo->kode_medical, 'id_keluarga' => $saldo->id_keluarga, 'amount' => $saldo->amount, 'start_date' => $saldo->start_date, 'exp_date' => $saldo->exp_date];
            }
            SaldoMedicalLanjutanModel::insert($lanjutan);

            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $log->status = 'failed';
            $log->pesan = $e->getMessage();
            $log->lock_key = null;
            $log->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $log->save();

            return $hasil('failed', 'Failed to generate medical', $extra);
        }

        $log->status = 'success';
        $log->generated = count($saldo_hasil);
        $log->skipped_invalid = count($skip);
        $log->lock_key = null;
        $log->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $log->save();

        LogGenerateMedicalTemplateModel::insert([
            'id_log_generate_medical' => $log->id,
            'id_template_medical' => $versi->id,
            'kode_template' => $versi->kode,
            'tanggal_efektif' => $versi->tanggal_efektif,
            'jumlah_karyawan' => 1,
            'jumlah_saldo' => count($saldo_hasil),
            'created_at' => $now,
        ]);

        ## matched by the 6 fields (no NIK assignment yet): put the NIK on the template's list so the assignment screen shows it
        if (empty($index['nik'][$nik])) {
            self::tetapkan_karyawan((string)$nik, $versi->kode, $tahun, $by);
        }

        return ['status' => 'generated', 'reason' => null, 'saldo' => $saldo_hasil, 'id_log_generate_medical' => $log->id] + $extra;
    }

    ## Puts $nik on the NIK list of template $kode from 1 Jan $tahun onwards (the version in force and every later one), like insert_ess_medical_template_assignment
    ## Versions the NIK is already on are skipped. Runs after the saldo is committed on another connection, so a failure is swallowed and never undoes the saldo
    public static function tetapkan_karyawan(string $nik, string $kode, int $tahun, mixed $by): void
    {
        try {
            $versi = self::versi_assignment($kode, $tahun);
            if ($versi->isEmpty()) {
                return;
            }

            $sudah = TemplateMedicalKaryawanModel::whereIn('id_template_medical', $versi->pluck('id')->all())->where('nik', $nik)
                ->pluck('id_template_medical')->flip()->all();

            $now = Carbon::now()->format('Y-m-d H:i:s');
            $baru = [];
            foreach ($versi as $item) {
                if (!isset($sudah[$item->id])) {
                    $baru[] = ['id_template_medical' => $item->id, 'nik' => $nik, 'created_at' => $now, 'created_by' => $by, 'updated_at' => $now, 'updated_by' => $by];
                }
            }
            if (!empty($baru)) {
                TemplateMedicalKaryawanModel::insert($baru);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    ## Un-posts every re-generate caused by $referensi (newest first): deletes the balances it created, restores the ones it updated
    ## in place and the exp_date of the ones it closed. Blocked when one of its balances has been used since, or a newer re-generate
    ## of the same employee is still posted. Called inside the caller's transaction on ess_transaction. Returns true, or false and $reason
    public static function unposting_regenerate($referensi, $by, &$reason = null)
    {
        $reason = null;

        $log = LogGenerateMedicalModel::where('referensi', $referensi)->where('trigger', 'regenerate')->where('status', 'success')
            ->whereNull('unposted_at')->orderByDesc('id')->get();
        if ($log->isEmpty()) {
            return true;
        }

        $lanjutan = SaldoMedicalLanjutanModel::whereIn('id_log_generate_medical', $log->pluck('id')->all())->get();
        $id_baru = $lanjutan->filter(function ($item) {
            return $item->id_saldo_baru != 0 && $item->id_saldo_baru != $item->id_saldo_lama;
        })->pluck('id_saldo_baru')->unique()->values()->all();
        $di_tempat = $lanjutan->filter(function ($item) {
            return $item->id_saldo_baru == $item->id_saldo_lama;
        });

        ## a newer re-generate built on these balances must be un-posted first (un-posting deletes its lanjutan rows)
        $semua_id = array_merge($id_baru, $di_tempat->pluck('id_saldo_lama')->all());
        if (!empty($semua_id) && SaldoMedicalLanjutanModel::whereIn('id_saldo_lama', $semua_id)->whereNotIn('id_log_generate_medical', $log->pluck('id')->all())->exists()) {
            $reason = 'There is a newer medical re-generate, please unpost it first';
            return false;
        }

        $saldo = SaldoMedicalModel::whereIn('id', $semua_id)->lockForUpdate()->get()->keyBy('id');
        foreach ($id_baru as $id) {
            if (isset($saldo[$id]) && $saldo[$id]->used > 0) {
                $reason = 'Medical balance from this change has been used, cannot be unposted';
                return false;
            }
        }
        foreach ($di_tempat as $item) {
            $data_lama = json_decode($item->data_lama, true);
            if (isset($saldo[$item->id_saldo_lama]) && (float)$saldo[$item->id_saldo_lama]->used != (float)($data_lama['used'] ?? 0)) {
                $reason = 'Medical balance from this change has been used, cannot be unposted';
                return false;
            }
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        if (!empty($id_baru)) {
            SaldoMedicalModel::whereIn('id', $id_baru)->delete();
        }
        foreach ($di_tempat as $item) {
            SaldoMedicalModel::where('id', $item->id_saldo_lama)->update(json_decode($item->data_lama, true) + ['updated_at' => $now, 'updated_by' => $by]);
        }
        foreach ($lanjutan as $item) {
            if ($item->id_saldo_baru != $item->id_saldo_lama) {
                SaldoMedicalModel::where('id', $item->id_saldo_lama)->update(['exp_date' => $item->exp_date_lama, 'updated_at' => $now, 'updated_by' => $by]);
            }
        }

        SaldoMedicalLanjutanModel::whereIn('id_log_generate_medical', $log->pluck('id')->all())->delete();
        LogGenerateMedicalModel::whereIn('id', $log->pluck('id')->all())->update(['unposted_at' => $now, 'unposted_by' => $by, 'updated_at' => $now]);

        return true;
    }

    ## [field => [nilai => true]] of a template payload, $field is [field => [nilai, ...]]
    public static function field_index_input($field)
    {
        $index = array_fill_keys(self::$fields, []);
        foreach (self::$fields as $key) {
            foreach ((array)($field[$key] ?? []) as $nilai) {
                $index[$key][$nilai] = true;
            }
        }

        return self::isi_opsional($index);
    }

    ## Whether an employee's 6 values ($atribut) match a field index
    public static function field_match($field, $atribut)
    {
        foreach (self::$fields as $key) {
            if (isset($field[$key]['*'])) {
                continue;
            }
            if (!isset($atribut[$key]) || !isset($field[$key][$atribut[$key]])) {
                return false;
            }
        }

        return true;
    }

    ## Versions of other active kodes that can be in force in $tahun or later: the one in force on 1 Jan $tahun and every later one
    private static function versi_berlaku_sejak($tahun, $kode_kecuali)
    {
        $query = self::where('aktif', 1)->orderByDesc('tanggal_efektif');
        if (isset($kode_kecuali)) {
            $query->where('kode', '!=', $kode_kecuali);
        }

        $mulai = $tahun . '-01-01';
        $sudah_berlaku = [];

        return $query->get(['id', 'kode', 'tanggal_efektif'])->filter(function ($item) use ($mulai, &$sudah_berlaku) {
            if ($item->tanggal_efektif > $mulai) {
                return true;
            }
            ## ordered newest first, so the first one on or before $mulai is the one in force, older ones are not used any more
            if (isset($sudah_berlaku[$item->kode])) {
                return false;
            }
            $sudah_berlaku[$item->kode] = true;
            return true;
        })->values();
    }

    ## [field => [nilai => true]] of assignment rows
    private static function field_index($assignment)
    {
        $field = array_fill_keys(self::$fields, []);
        foreach ($assignment as $item) {
            $field[$item->field][$item->nilai] = true;
        }

        return self::isi_opsional($field);
    }

    ## An optional field without values means every value
    private static function isi_opsional($index)
    {
        foreach (self::$fields_opsional as $key) {
            if (empty($index[$key])) {
                $index[$key] = ['*' => true];
            }
        }

        return $index;
    }

    private static function field_overlap($a, $b)
    {
        foreach (self::$fields as $key) {
            if (empty($a[$key]) || empty($b[$key])) {
                return false;
            }
            if (isset($a[$key]['*']) || isset($b[$key]['*'])) {
                continue;
            }
            if (empty(array_intersect_key($a[$key], $b[$key]))) {
                return false;
            }
        }

        return true;
    }

    private static function kode_of($id, $index)
    {
        return implode(', ', array_map(function ($item) use ($index) {
            return $index['versi'][$item]->kode;
        }, $id));
    }
}

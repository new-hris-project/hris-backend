<?php

namespace App\Models;

use App\Models\Compat\StatusPernikahanModel;
use App\Models\Compat\TipeKaryawanModel;
use App\Models\Compat\TrnRiwayatTipeKaryawanModel;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TemplateMedicalDetailModel extends ParentModel
{
    protected $connection = 'ess_master';

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_mst . 'mst_template_medical_detail';
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(TemplateMedicalModel::class, 'id_template_medical', 'id');
    }

    public function medical_type(): BelongsTo
    {
        return $this->belongsTo(MedicalTypeModel::class, 'kode_medical', 'kode');
    }

    public function expense(): HasMany
    {
        return $this->hasMany(TemplateMedicalExpenseModel::class, 'id_template_medical_detail', 'id');
    }

    ## Variables HR may use in formula, written as {name}
    public static $formula_variables = ['gaji_pokok', 'masa_kerja_bulan', 'jumlah_tanggungan'];

    ## [formula => tokens], so generate parses each formula once per request instead of once per employee
    private static $formula_tokens = [];

    ## trn_keluarga.relasi of a spouse and of a child
    public static $relasi_pasangan = ['Istri', 'Suami', 'Suami/Istri'];
    public static $relasi_anak = ['Anak'];

    ## Nama of mst_status_pernikahan that counts as not married for the child rule
    public static $status_belum_menikah = 'Belum Nikah';

    ## [kode => true] of $status_belum_menikah, read once per request
    private static $kode_belum_menikah = null;

    ## Family members of an employee this line allows to claim on $tanggal, as trn_keluarga rows (the employee self is not included)
    ## $keluarga is the living family of the employee ordered by tanggal_lahir, $tanggung_keluarga is the result of tanggung_keluarga
    ## (false = the employee may only claim for herself). Spouse: the first by tanggal_nikah. Children: oldest first, checked against
    ## max_umur_anak (age on $tanggal), anak_belum_menikah, anak_tidak_bekerja and anak_pelajar, then the first max_anak of them
    public static function keluarga_berhak($detail, $keluarga, $tanggal, $tanggung_keluarga)
    {
        $berhak = [];
        if (!isset($keluarga) || !$tanggung_keluarga) {
            return $berhak;
        }

        if ($detail->allow_spouse) {
            $pasangan = $keluarga->whereIn('relasi', self::$relasi_pasangan)->sortBy('tanggal_nikah')->first();
            if (isset($pasangan)) {
                $berhak[] = $pasangan;
            }
        }

        if ($detail->allow_child && !self::is_persalinan($detail)) {
            if (!isset(self::$kode_belum_menikah)) {
                self::$kode_belum_menikah = StatusPernikahanModel::where('nama', self::$status_belum_menikah)->pluck('kode')->flip()->all();
            }

            $tanggal_cek = Carbon::parse($tanggal);
            $anak = [];
            foreach ($keluarga as $row) {
                if (!in_array($row->relasi, self::$relasi_anak)) {
                    continue;
                }
                if (isset($detail->max_umur_anak) && (!isset($row->tanggal_lahir) || (int) abs(Carbon::parse($row->tanggal_lahir)->diffInYears($tanggal_cek)) >= $detail->max_umur_anak)) {
                    continue;
                }
                // an empty status (not filled in HRIS; the ESS copy keeps '') is unknown, not married (12-12-2026)
                if ($detail->anak_belum_menikah && (string) ($row->kode_status_pernikahan ?? '') !== '' && !isset(self::$kode_belum_menikah[$row->kode_status_pernikahan])) {
                    continue;
                }
                ## a child with nik_karyawan works at this company
                if ($detail->anak_tidak_bekerja && ($row->is_working || isset($row->nik_karyawan))) {
                    continue;
                }
                if ($detail->anak_pelajar && (!$row->is_student || (isset($row->student_until) && $row->student_until < $tanggal))) {
                    continue;
                }
                $anak[] = $row;
            }

            if (isset($detail->max_anak)) {
                $anak = array_slice($anak, 0, $detail->max_anak);
            }
            $berhak = array_merge($berhak, $anak);
        }

        return $berhak;
    }

    ## Values of pasangan_karyawan: who claims for the family when husband and wife both work here
    ## suami = only the husband (the wife only for herself), istri = only the wife, masing_masing = no special rule
    public static $pasangan_karyawan = ['suami' => 'L', 'istri' => 'P', 'masing_masing' => null];

    ## A child born within this many days before the maternity kwitansi date is the baby being claimed and is not counted
    public static $hari_bayi_baru = 60;

    ## [kode => true] of the maternity types (found by name, mst_medical_type has no flag), read once per request
    private static $kode_persalinan = null;

    ## Whether the line is for a maternity type: a male employee claims only for his wife, a female employee only for herself, no children
    public static function is_persalinan($detail)
    {
        if (!isset(self::$kode_persalinan)) {
            self::$kode_persalinan = MedicalTypeModel::get(['kode', 'medical_type'])
                ->filter(fn($t) => str_contains(strtolower($t->medical_type ?? ''), 'persalinan') || str_contains(strtolower($t->medical_type ?? ''), 'melahirkan'))
                ->mapWithKeys(fn($t) => [(string)$t->kode => true])->all();
        }

        return isset(self::$kode_persalinan[(string)$detail->kode_medical]);
    }

    ## Living children the employee already had before the maternity on $tanggal (kwitansi date): every child with no other rule,
    ## except the ones born in the last $hari_bayi_baru days
    public static function anak_sebelum_persalinan($keluarga, $tanggal)
    {
        $batas = Carbon::parse($tanggal)->subDays(self::$hari_bayi_baru);

        return collect($keluarga ?? [])->filter(fn($row) => in_array($row->relasi, self::$relasi_anak)
            && (!isset($row->tanggal_lahir) || Carbon::parse($row->tanggal_lahir)->lt($batas)))->count();
    }

    ## Whether the line's maternity is no longer covered: max_anak is set and the children before it are max_anak or more
    public static function persalinan_penuh($detail, $keluarga, $tanggal)
    {
        return self::is_persalinan($detail) && isset($detail->max_anak) && self::anak_sebelum_persalinan($keluarga, $tanggal) >= $detail->max_anak;
    }

    ## Whether an employee of $jenis_kelamin may claim the line for themself (maternity: not a male employee)
    public static function boleh_sendiri($detail, $jenis_kelamin)
    {
        return (bool)$detail->allow_self && !(self::is_persalinan($detail) && strtoupper((string)$jenis_kelamin) === 'L');
    }

    ## Values of klaim_keluarga_oleh: which employee gender may claim for the family at all (default laki_laki: a female employee
    ## only for herself), checked before pasangan_karyawan
    public static $klaim_keluarga_oleh = ['laki_laki' => 'L', 'perempuan' => 'P', 'semua' => null];

    ## Employee type codes allowed to claim for the family on the line (tipe_karyawan_keluarga, comma separated); empty = every type
    public static function tipe_keluarga($detail)
    {
        return array_values(array_filter(array_map('trim', explode(',', (string)($detail->tipe_karyawan_keluarga ?? '')))));
    }

    ## Employee type code of $nik (trn_riwayat_tipe_karyawan) valid on $tanggal, null when there is none
    public static function tipe_karyawan($nik, $tanggal)
    {
        static $cache = [];
        $key = $nik . '|' . $tanggal;
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = TrnRiwayatTipeKaryawanModel::where('nik', $nik)
                ->whereDate('tanggal_awal', '<=', $tanggal)
                ->where(function ($query) use ($tanggal) {
                    $query->whereNull('tanggal_akhir')->orWhereDate('tanggal_akhir', '>=', $tanggal);
                })
                ->orderByDesc('tanggal_awal')
                ->value('kode_tipe_karyawan');
        }

        return $cache[$key];
    }

    ## Whether the employee type of $nik on $tanggal (the receipt date) may claim for the family on the line (tipe_karyawan_keluarga,
    ## e.g. PMN = permanent only). Checked at claim time, not at generate: an employee made permanent can claim right away. Same as api-ess
    public static function tipe_boleh_keluarga($detail, $nik, $tanggal)
    {
        $tipe = self::tipe_keluarga($detail);

        return empty($tipe) || in_array(self::tipe_karyawan($nik, $tanggal), $tipe, true);
    }

    ## Whether an employee of $jenis_kelamin (L / P) may claim for the family under the line's klaim_keluarga_oleh setting
    public static function gender_boleh_keluarga($detail, $jenis_kelamin)
    {
        $gender = self::$klaim_keluarga_oleh[$detail->klaim_keluarga_oleh ?? 'laki_laki'] ?? null;

        return !isset($gender) || strtoupper((string)$jenis_kelamin) === $gender;
    }

    ## Whether employee $nik may claim for the family under the line's klaim_keluarga_oleh and pasangan_karyawan settings
    ## Husband and wife both work here when the spouse row has the nik_karyawan of an active employee, then only the spouse the setting names
    ## claims for the family and the other one only for themself. $keluarga is [nik => living family] and $aktif is [nik => true]
    ## of active employees, both from TemplateMedicalModel::data_karyawan
    public static function tanggung_keluarga($detail, $nik, $jenis_kelamin, $keluarga, $aktif)
    {
        if (!self::gender_boleh_keluarga($detail, $jenis_kelamin)) {
            return false;
        }
        ## maternity of a female employee is only for herself
        if (self::is_persalinan($detail) && strtoupper((string)$jenis_kelamin) !== 'L') {
            return false;
        }

        $penanggung = self::$pasangan_karyawan[$detail->pasangan_karyawan ?? 'suami'] ?? null;
        if (!isset($penanggung) || $jenis_kelamin === $penanggung) {
            return true;
        }

        $pasangan = isset($keluarga[$nik]) ? $keluarga[$nik]->whereIn('relasi', self::$relasi_pasangan)->sortBy('tanggal_nikah')->first() : null;

        return !isset($pasangan) || !isset($pasangan->nik_karyawan) || !isset($aktif[$pasangan->nik_karyawan]);
    }

    ## Whether the patient may claim this line on the kwitansi date $tgl_dokumen, $id_keluarga null = the employee self
    ## $data is TemplateMedicalModel::data_karyawan([$nik], $tgl_dokumen). Returns true, or false and fills $reason
    public static function cek_pasien($detail, $nik, $jenis_kelamin, $id_keluarga, $tgl_dokumen, $data, &$reason = null)
    {
        $reason = null;

        if (!isset($id_keluarga)) {
            if (!$detail->allow_self) {
                $reason = 'Patient is not allowed for this medical type!';
                return false;
            }
            if (!self::boleh_sendiri($detail, $jenis_kelamin)) {
                $reason = 'Maternity claims for male employees must be for the wife';
                return false;
            }
            return true;
        }

        $keluarga = $data['keluarga'][$nik] ?? collect();
        $row = $keluarga->firstWhere('id', (int)$id_keluarga);
        if (!isset($row)) {
            $reason = 'Family member not found';
            return false;
        }

        $relasi_boleh = (in_array($row->relasi, self::$relasi_pasangan) && $detail->allow_spouse)
            || (in_array($row->relasi, self::$relasi_anak) && $detail->allow_child);
        if (!$relasi_boleh) {
            $reason = 'Patient is not allowed for this medical type!';
            return false;
        }

        if (!self::tipe_boleh_keluarga($detail, $nik, $tgl_dokumen)) {
            $nama = TipeKaryawanModel::whereIn('kode', self::tipe_keluarga($detail))->pluck('nama')->map(function ($n) {
                return strtolower((string)$n);
            })->implode(' / ');
            $reason = 'Family claims for this medical type are for ' . $nama . ' employees only';
            return false;
        }

        if (self::is_persalinan($detail) && strtoupper((string)$jenis_kelamin) !== 'L') {
            $reason = 'Maternity claims from female employees are for herself only';
            return false;
        }

        if (!self::gender_boleh_keluarga($detail, $jenis_kelamin)) {
            $reason = 'Family claims for this medical type are made by ' . ($detail->klaim_keluarga_oleh === 'perempuan' ? 'female' : 'male') . ' employees only';
            return false;
        }

        if (!self::tanggung_keluarga($detail, $nik, $jenis_kelamin, $data['keluarga'], $data['aktif'])) {
            $reason = 'Family claims are made by the ' . ($detail->pasangan_karyawan === 'istri' ? 'wife' : 'husband') . ', both spouses are employees';
            return false;
        }

        $berhak = self::keluarga_berhak($detail, $keluarga, $tgl_dokumen, true);
        foreach ($berhak as $item) {
            if ($item->id == $row->id) {
                return true;
            }
        }

        $reason = 'Family member does not meet the criteria of this medical type!';
        return false;
    }

    ## Kwitansi deadline: $tanggal_submit - $tgl_dokumen must not be more than batas_hari_klaim days, and the kwitansi is not in the future
    public static function cek_batas_klaim($detail, $tgl_dokumen, $tanggal_submit, &$reason = null)
    {
        $reason = null;

        if ($tgl_dokumen > $tanggal_submit) {
            $reason = 'Tgl_dokumen must not be in the future!';
            return false;
        }

        if (isset($detail->batas_hari_klaim) && (int) abs(Carbon::parse($tgl_dokumen)->diffInDays(Carbon::parse($tanggal_submit))) > $detail->batas_hari_klaim) {
            $reason = 'Kwitansi is older than ' . $detail->batas_hari_klaim . ' days';
            return false;
        }

        return true;
    }

    ## Every expense must be on the line's whitelist, an empty whitelist allows every expense of the line's medical type
    ## $kode_expense is the list of the claim's expenses, the whole claim is rejected when one is not covered
    public static function cek_expense($detail, $kode_expense, &$reason = null)
    {
        $reason = null;
        $kode_expense = array_values(array_unique(array_map('strval', $kode_expense)));

        $whitelist = $detail->expense->pluck('kode_expense')->map(function ($item) {
            return (string)$item;
        })->all();

        if (empty($whitelist)) {
            $type = ExpenseModel::whereIn('kode', $kode_expense)->pluck('kode_medical_type', 'kode')->all();
            foreach ($kode_expense as $kode) {
                if (($type[$kode] ?? null) !== $detail->kode_medical) {
                    $reason = 'Expense ' . $kode . ' is not covered by this medical type!';
                    return false;
                }
            }
            return true;
        }

        foreach ($kode_expense as $kode) {
            if (!in_array($kode, $whitelist)) {
                $reason = 'Expense ' . $kode . ' is not covered by this medical type!';
                return false;
            }
        }

        return true;
    }

    ## Claims that count for frequency, in one query: [nik => [kode_medical_type => Collection]], canceled claims are left out
    ## Load once for a page of employees and pass to cek_frekuensi, so the check runs without a query per employee and type
    public static function klaim_medical($nik, $kode_medical = null)
    {
        return TrnMedicalModel::whereIn('nik', (array)$nik)
            ->when(isset($kode_medical), function ($query) use ($kode_medical) {
                $query->whereIn('kode_medical_type', (array)$kode_medical);
            })
            ->whereNull('canceled_at')
            ->get(['id', 'nik', 'kode_medical_type', 'id_keluarga', 'tgl_dokumen', 'approved_hrd_at', 'rejected_superior_at', 'rejected_hrd_at'])
            ->groupBy('nik')
            ->map(function ($item) {
                return $item->groupBy('kode_medical_type');
            })->all();
    }

    ## Claim count and interval of the line. $saldo is the balance the claim draws from (its period is the count period)
    ## max_klaim: claims in the period that are not rejected (pending ones count), per patient when mode_sharing is per_person
    ## interval_bulan: months since the kwitansi of the last HRD approved claim of the same NIK and type, whatever the template or patient
    ## $kecuali_id is the claim itself when it is checked again at approval. $klaim is from klaim_medical (null = loaded here, 1 query)
    ## $berikutnya is filled with the first date the interval allows again, or null
    public static function cek_frekuensi($detail, $saldo, $nik, $kode_medical, $id_keluarga, $tgl_dokumen, $kecuali_id, &$reason = null, $klaim = null, &$berikutnya = null)
    {
        $reason = null;
        $berikutnya = null;

        if (!isset($detail->max_klaim) && !isset($detail->interval_bulan)) {
            return true;
        }

        if (!isset($klaim)) {
            $klaim = self::klaim_medical([$nik], [$kode_medical])[$nik][$kode_medical] ?? collect();
        }
        if (isset($kecuali_id)) {
            $klaim = $klaim->where('id', '!=', $kecuali_id);
        }

        if (isset($detail->interval_bulan)) {
            $terakhir = $klaim->filter(function ($item) {
                return isset($item->approved_hrd_at) && !isset($item->rejected_hrd_at);
            })->max('tgl_dokumen');

            if (isset($terakhir)) {
                $berikutnya = Carbon::parse($terakhir)->addMonthsNoOverflow((int)$detail->interval_bulan)->format('Y-m-d');
                if ($tgl_dokumen < $berikutnya) {
                    $reason = 'Next claim is allowed from ' . $berikutnya;
                    return false;
                }
            }
        }

        if (isset($detail->max_klaim) && isset($saldo)) {
            $jumlah = $klaim->filter(function ($item) use ($saldo, $detail, $id_keluarga) {
                if (isset($item->rejected_superior_at) || isset($item->rejected_hrd_at)) {
                    return false;
                }
                if ($item->tgl_dokumen < $saldo->start_date || $item->tgl_dokumen > $saldo->exp_date) {
                    return false;
                }
                return $detail->mode_sharing !== 'per_person' || $item->id_keluarga == $id_keluarga;
            })->count();

            if ($jumlah >= $detail->max_klaim) {
                $reason = 'Maximum ' . $detail->max_klaim . ' claims in this period has been reached';
                return false;
            }
        }

        return true;
    }

    ## Claim total after the per item caps: per_claim caps the item total, per_day caps it at max_amount x $hari
    ## $items is [['kode_expense', 'jumlah_klaim'], ...]. Returns the total, or null and fills $reason when $hari is needed but missing
    public static function hitung_klaim($detail, $items, $hari, &$reason = null)
    {
        $reason = null;

        $total_per_expense = [];
        foreach ($items as $item) {
            $kode = (string)($item['kode_expense'] ?? $item['id_expense'] ?? '');
            $total_per_expense[$kode] = ($total_per_expense[$kode] ?? 0) + (float)$item['jumlah_klaim'];
        }

        $cap = $detail->expense->keyBy(function ($item) {
            return (string)$item->kode_expense;
        });

        $total = 0;
        foreach ($total_per_expense as $kode => $jumlah) {
            $item_cap = $cap[$kode] ?? null;
            if (isset($item_cap) && isset($item_cap->max_amount)) {
                if ($item_cap->tipe_cap === 'per_day') {
                    if (!isset($hari) || !is_numeric($hari) || $hari <= 0) {
                        $reason = 'Hari is required!';
                        return null;
                    }
                    $jumlah = min($jumlah, $item_cap->max_amount * $hari);
                } else {
                    $jumlah = min($jumlah, $item_cap->max_amount);
                }
            }
            $total += $jumlah;
        }

        return $total;
    }

    ## Claim total under the template line of the balance $saldo_klaim (2027 onwards), checked in this order:
    ## kwitansi deadline, patient, per person balance, expense whitelist, claim count and interval, item caps, inpatient room prorate
    ## ($biaya_kamar per day above the room entitlement), then capped at the remaining balance
    ## Used on submit, and again at HRD approval with $kecuali_id = the claim itself. Returns the total, or null and fills $reason
    public static function total_klaim($id_template_detail, $saldo_klaim, $biodata, $kode_medical, $id_keluarga, $tgl_dokumen, $tanggal_submit, $items, $hari, $kecuali_id, &$reason = null, $biaya_kamar = null)
    {
        $reason = null;

        $detail = self::with('expense')->where('id', $id_template_detail)->first();
        if (!isset($detail)) {
            $reason = 'Medical template not found';
            return null;
        }

        if (!self::cek_batas_klaim($detail, $tgl_dokumen, $tanggal_submit, $reason)) {
            return null;
        }

        $data = TemplateMedicalModel::data_karyawan([$biodata->nik], $tgl_dokumen);
        if (!self::cek_pasien($detail, $biodata->nik, $biodata->jenis_kelamin, $id_keluarga, $tgl_dokumen, $data, $reason)) {
            return null;
        }

        ## maternity is covered up to the child number max_anak (every registered child, no age / status rule)
        $keluarga = $data['keluarga'][$biodata->nik] ?? null;
        if (self::persalinan_penuh($detail, $keluarga, $tgl_dokumen)) {
            $reason = 'Maternity is covered up to the child number ' . $detail->max_anak . ', the employee already has ' . self::anak_sebelum_persalinan($keluarga, $tgl_dokumen) . ' registered children';
            return null;
        }

        ## per person line: a family patient needs their own balance, never the employee's
        if ($detail->mode_sharing === 'per_person' && isset($id_keluarga) && !$saldo_klaim->contains('id_keluarga', (int)$id_keluarga)) {
            $reason = 'Saldo medical has not been generated for this family member';
            return null;
        }

        $kode_expense = array_map(function ($item) {
            return $item['kode_expense'] ?? $item['id_expense'] ?? '';
        }, $items);
        if (!self::cek_expense($detail, $kode_expense, $reason)) {
            return null;
        }

        if (!self::cek_frekuensi($detail, $saldo_klaim->first(), $biodata->nik, $kode_medical, $id_keluarga, $tgl_dokumen, $kecuali_id, $reason)) {
            return null;
        }

        $total_klaim = self::hitung_klaim($detail, $items, $hari, $reason);
        if ($total_klaim === null) {
            return null;
        }

        ## inpatient: a room above the line's batas_biaya_kamar per day pays total x limit / room cost (before the balance cap)
        $total_klaim = self::prorate_kamar($total_klaim, (float)($detail->batas_biaya_kamar ?? 0), $biaya_kamar);

        ## at approval the claim's own usage is still available to it
        $dipakai_sendiri = isset($kecuali_id) ? (float)SaldoMedicalUsageModel::where('id_trn_medical', $kecuali_id)->sum('amount') : 0;
        $sisa_plafon = $saldo_klaim->sum(function ($saldo) {
            return $saldo->amount - $saldo->used;
        }) + $dipakai_sendiri;
        if ($sisa_plafon <= 0) {
            $reason = 'There is Rp.0 left for claim';
            return null;
        }

        return (int)round(min($total_klaim, $sisa_plafon));
    }

    ## Room limit per day (inpatient prorate) of the template line of the balance $saldo_klaim: batas_biaya_kamar, 0 when empty
    ## or for an old balance. Per template, so employees on different templates can have different limits. Same as api-ess
    public static function plafon_kamar($saldo_klaim)
    {
        $id = collect($saldo_klaim)->pluck('id_template_medical_detail')->filter()->first();

        return isset($id) ? (float)(self::where('id', $id)->value('batas_biaya_kamar') ?? 0) : 0;
    }

    ## Claim after the room prorate: a room cost per day above $plafon_kamar pays $total x entitlement / room cost, below it nothing changes
    public static function prorate_kamar($total, $plafon_kamar, $biaya_kamar)
    {
        $biaya = (float)($biaya_kamar ?? 0);

        return $plafon_kamar > 0 && $biaya > $plafon_kamar ? $total * $plafon_kamar / $biaya : $total;
    }

    ## Checks the syntax of a formula, every variable is counted as 1
    ## Returns true, or false and fills $reason with a message for the user
    public static function validate_formula($formula, &$reason = null)
    {
        return self::hitung_formula($formula, null, $reason) !== null;
    }

    ## Result of a formula with the given variables, e.g. hitung_formula('2 * {gaji_pokok}', ['gaji_pokok' => 5000000]) = 10000000
    ## Only numbers, + - * /, brackets and $formula_variables are allowed, the formula is parsed here and never run with eval()
    ## $vars null is the validation mode: every variable is 1 and dividing by zero is not an error
    ## Returns the result, or null and fills $reason with a message for the user
    public static function hitung_formula($formula, $vars, &$reason = null)
    {
        $reason = null;

        if (trim((string)$formula) === '') {
            $reason = 'Formula is required!';
            return null;
        }

        if (!isset(self::$formula_tokens[$formula])) {
            $tokens = self::token_formula((string)$formula, $reason);
            if ($tokens === null) {
                return null;
            }
            self::$formula_tokens[$formula] = $tokens;
        }
        $tokens = self::$formula_tokens[$formula];

        $pos = 0;
        $value = self::formula_expression($tokens, $pos, $vars, $reason);
        if ($value === null) {
            return null;
        }

        if ($pos < count($tokens)) {
            $reason = 'Formula has an unexpected "' . $tokens[$pos]['text'] . '"!';
            return null;
        }

        return $value;
    }

    ## Amount of a balance: formula, then the cap $max_amount, then prorate by $sisa_bulan / $bulan_periode, then rounded down to 1,000
    ## A negative result is 0. Returns null and fills $reason when the formula fails (e.g. divides by zero)
    public static function hitung_amount($formula, $vars, $max_amount, $prorate, $sisa_bulan, $bulan_periode, &$reason = null)
    {
        $amount = self::hitung_formula($formula, $vars, $reason);
        if ($amount === null) {
            return null;
        }

        if (isset($max_amount) && $amount > $max_amount) {
            $amount = $max_amount;
        }

        if ($prorate && $bulan_periode > 0 && $sisa_bulan < $bulan_periode) {
            $amount = $amount * $sisa_bulan / $bulan_periode;
        }

        ## round first so 4999.9999999 from a float division doesn't drop to 4000
        $amount = floor(round($amount, 6) / 1000) * 1000;

        return max($amount, 0);
    }

    ## Tokens of a formula as [['type' => number|variable|operator, 'value', 'text'], ...], or null and fills $reason
    private static function token_formula($formula, &$reason)
    {
        $tokens = [];
        $length = strlen($formula);
        $i = 0;

        while ($i < $length) {
            $char = $formula[$i];

            if (ctype_space($char)) {
                $i++;
                continue;
            }

            if (ctype_digit($char) || $char === '.') {
                if (!preg_match('/\G\d+(\.\d+)?/', $formula, $match, 0, $i)) {
                    $reason = 'Formula has an invalid number at position ' . ($i + 1) . '!';
                    return null;
                }
                $tokens[] = ['type' => 'number', 'value' => (float)$match[0], 'text' => $match[0]];
                $i += strlen($match[0]);
                continue;
            }

            if ($char === '{') {
                if (!preg_match('/\G\{([a-z_]+)\}/', $formula, $match, 0, $i)) {
                    $reason = 'Formula has an invalid variable at position ' . ($i + 1) . '!';
                    return null;
                }
                if (!in_array($match[1], self::$formula_variables)) {
                    $reason = 'Variable {' . $match[1] . '} is not allowed!';
                    return null;
                }
                $tokens[] = ['type' => 'variable', 'value' => $match[1], 'text' => $match[0]];
                $i += strlen($match[0]);
                continue;
            }

            if (in_array($char, ['+', '-', '*', '/', '(', ')'])) {
                $tokens[] = ['type' => 'operator', 'value' => $char, 'text' => $char];
                $i++;
                continue;
            }

            $reason = 'Formula has an invalid character "' . $char . '" at position ' . ($i + 1) . '!';
            return null;
        }

        return $tokens;
    }

    ## expression := term (('+' | '-') term)*
    private static function formula_expression($tokens, &$pos, $vars, &$reason)
    {
        $value = self::formula_term($tokens, $pos, $vars, $reason);
        if ($value === null) {
            return null;
        }

        while (self::formula_operator($tokens, $pos, ['+', '-'])) {
            $operator = $tokens[$pos++]['value'];
            $right = self::formula_term($tokens, $pos, $vars, $reason);
            if ($right === null) {
                return null;
            }
            $value = $operator === '+' ? $value + $right : $value - $right;
        }

        return $value;
    }

    ## term := factor (('*' | '/') factor)*
    private static function formula_term($tokens, &$pos, $vars, &$reason)
    {
        $value = self::formula_factor($tokens, $pos, $vars, $reason);
        if ($value === null) {
            return null;
        }

        while (self::formula_operator($tokens, $pos, ['*', '/'])) {
            $operator = $tokens[$pos++]['value'];
            $right = self::formula_factor($tokens, $pos, $vars, $reason);
            if ($right === null) {
                return null;
            }

            if ($operator === '*') {
                $value = $value * $right;
            } else if ($right == 0) {
                ## validation mode: variables are 1, so {x} / ({y} - 1) is valid
                if (!isset($vars)) {
                    $value = 0;
                    continue;
                }
                $reason = 'Formula divides by zero!';
                return null;
            } else {
                $value = $value / $right;
            }
        }

        return $value;
    }

    ## factor := ('+' | '-') factor | number | variable | '(' expression ')'
    private static function formula_factor($tokens, &$pos, $vars, &$reason)
    {
        $token = $tokens[$pos] ?? null;
        if (!isset($token)) {
            $reason = 'Formula ends unexpectedly!';
            return null;
        }

        if (self::formula_operator($tokens, $pos, ['+', '-'])) {
            $pos++;
            $value = self::formula_factor($tokens, $pos, $vars, $reason);
            if ($value === null) {
                return null;
            }
            return $token['value'] === '-' ? -$value : $value;
        }

        if (self::formula_operator($tokens, $pos, ['('])) {
            $pos++;
            $value = self::formula_expression($tokens, $pos, $vars, $reason);
            if ($value === null) {
                return null;
            }
            if (!self::formula_operator($tokens, $pos, [')'])) {
                $reason = 'Formula is missing a closing bracket!';
                return null;
            }
            $pos++;
            return $value;
        }

        if ($token['type'] === 'number') {
            $pos++;
            return $token['value'];
        }

        if ($token['type'] === 'variable') {
            $pos++;
            if (!isset($vars)) {
                return 1;
            }
            return (float)($vars[$token['value']] ?? 0);
        }

        $reason = 'Formula has an unexpected "' . $token['text'] . '"!';
        return null;
    }

    private static function formula_operator($tokens, $pos, $operators)
    {
        $token = $tokens[$pos] ?? null;
        return isset($token) && $token['type'] === 'operator' && in_array($token['value'], $operators);
    }
}

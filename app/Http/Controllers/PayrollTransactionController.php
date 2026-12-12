<?php

namespace App\Http\Controllers;

use App\Models\BiodataModel;
use App\Models\BPJSKesehatanDetailModel;
use App\Models\BPJSKesehatanModel;
use App\Models\BPJSTKDetailModel;
use App\Models\BPJSTKModel;
use App\Models\KomponenGajiModel;
use App\Models\KPPDetailModel;
use App\Models\KPPModel;
use App\Models\KriteriaGajiModel;
use App\Models\NPPBPJSKesModel;
use App\Models\NPPBPJSTKDetailModel;
use App\Models\NPPBPJSTKModel;
use App\Models\PPHTemplateDetailKriteriaModel;
use App\Models\PPHTemplateModel;
use App\Models\StatusPernikahanModel;
use App\Models\TemplateGajiModel;
use App\Models\TrnCNBDiaryModel;
use App\Models\TipePTKPModel;
use App\Models\TrnGajiFinalModel;
use App\Models\TrnLastSPTModel;
use App\Models\TrnPTKPModel;
use App\Models\TrnKomponenGajiModel;
use App\Models\TrnKPPModel;
use App\Models\TrnBPJSKesDetailModel;
use App\Models\TrnBPJSKesModel;
use App\Models\TrnKeluargaModel;
use App\Models\TrnBPJSTKModel;
use App\Models\TrnNPPBPJSKesModel;
use App\Models\TrnNPPBPJSTKModel;
use App\Models\TrnPPHTemplateModel;
use App\Models\TrnTemplateGajiModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PayrollTransactionController extends BaseController
{
    public function update_ptkp(Request $request)
    {
        $input = $request->all();

        $target_nik = $input['nik'] ?? '';
        $kode_tipe_ptkp = $input['kode_tipe_ptkp'] ?? '';

        if ($target_nik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }

        if ($kode_tipe_ptkp === '') {
            $res['message'] = 'PTKP type is required!';
            return $this->jsonFalse($res);
        }

        if (!BiodataModel::where('nik', $target_nik)->exists()) {
            $res['message'] = 'Biodata not found';
            return $this->jsonFalse($res);
        }

        if (!TrnPTKPModel::where('nik', $target_nik)->exists()) {
            $res['message'] = 'PTKP not found';
            return $this->jsonFalse($res);
        }

        if (!TipePTKPModel::where('kode', $kode_tipe_ptkp)->exists()) {
            $res['message'] = 'PTKP type not found';
            return $this->jsonFalse($res);
        }

        if (TrnGajiFinalModel::where('nik', $target_nik)->whereNotNull('tanggal_posting')->exists()) {
            $res['message'] = 'PTKP cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        // A canceled Last SPT no longer counts.
        if (TrnLastSPTModel::where('nik', $target_nik)->whereNull('canceled_at')->exists()) {
            $res['message'] = 'PTKP cannot be changed, employee already has SPT';
            return $this->jsonFalse($res);
        }

        $tanggal_awal = Carbon::now()->addYear()->startOfYear()->format('Y-m-d');

        if (TrnPTKPModel::where('nik', $target_nik)->where('tanggal_awal', $tanggal_awal)->exists()) {
            $res['message'] = 'PTKP for next year already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TrnPTKPModel();
        $model->nik = $target_nik;
        $model->kode_tipe_ptkp = $kode_tipe_ptkp;
        $model->tanggal_awal = $tanggal_awal;
        $model->created_by = $nik;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');

        $model->save();

        $res['message'] = 'PTKP created successfully';
        return $this->jsonTrue($res);
    }

    //#### LAST SPT ####
    // Status is derived, there is no status column: pending (no stamp), approved (approved_at), canceled (canceled_at).
    private function last_spt_status(TrnLastSPTModel $row): string
    {
        if ($row->canceled_at !== null) {
            return 'canceled';
        }

        return $row->approved_at !== null ? 'approved' : 'pending';
    }

    // Returns an error message, or null when spt_process, spt13 and spt18 are valid.
    private function last_spt_value_error(array $input): ?string
    {
        $spt_process = $input['spt_process'] ?? '';
        $spt13 = $input['spt13'] ?? '';
        $spt18 = $input['spt18'] ?? '';

        if ($spt_process === '') {
            return 'SPT process date is required!';
        }

        if (! is_string($spt_process) || ! Carbon::hasFormat($spt_process, 'Y-m-d')) {
            return 'SPT process date is invalid!';
        }

        if ($spt13 === '' || $spt18 === '') {
            return 'SPT13 and SPT18 are required!';
        }

        if (filter_var($spt13, FILTER_VALIDATE_INT) === false || filter_var($spt18, FILTER_VALIDATE_INT) === false || $spt13 < 0 || $spt18 < 0) {
            return 'SPT13 and SPT18 must be whole numbers, zero or more!';
        }

        return null;
    }

    public function get_last_spt(Request $request): mixed
    {
        $input = $request->all();

        $text = $input['text'] ?? '';
        $status = $input['status'] ?? '';

        if ($status !== '' && ! in_array($status, ['pending', 'approved', 'canceled'], true)) {
            $res['message'] = 'Status is invalid!';
            return $this->jsonFalse($res);
        }

        $data = TrnLastSPTModel::with('biodata:nik,nama')
            ->when($text !== '', function (Builder $query) use ($text) {
                $query->where(function (Builder $query) use ($text) {
                    $query->where('nik', 'LIKE', '%' . $text . '%')
                        ->orWhereHas('biodata', function (Builder $query) use ($text) {
                            $query->where('nama', 'LIKE', '%' . $text . '%');
                        });
                });
            })
            ->when($status === 'pending', function (Builder $query) {
                $query->whereNull('approved_at')->whereNull('canceled_at');
            })
            ->when($status === 'approved', function (Builder $query) {
                $query->whereNotNull('approved_at')->whereNull('canceled_at');
            })
            ->when($status === 'canceled', function (Builder $query) {
                $query->whereNotNull('canceled_at');
            })
            ->orderBy('id', 'desc')
            ->paginate($input['limit'] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function (TrnLastSPTModel $item) {
                return [
                    'id' => $item->id,
                    'nik' => $item->nik,
                    'nama' => $item->biodata->nama ?? null,
                    'spt_process' => $item->spt_process,
                    'spt13' => $item->spt13,
                    'spt18' => $item->spt18,
                    'status' => $this->last_spt_status($item),
                    'created_by' => $item->created_by,
                    'created_at' => $item->created_at,
                    'approved_by' => $item->approved_by,
                    'approved_at' => $item->approved_at,
                    'canceled_by' => $item->canceled_by,
                    'canceled_at' => $item->canceled_at,
                    'canceled_reason' => $item->canceled_reason,
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function get_last_spt_detail(Request $request): mixed
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnLastSPTModel::with('biodata:nik,nama')->where('id', $id)->first();

        if (! isset($model)) {
            $res['message'] = 'Last SPT not found';
            return $this->jsonFalse($res);
        }

        $res['data'] = array_merge($model->toArray(), ['status' => $this->last_spt_status($model)]);
        return $this->jsonTrue($res);
    }

    public function insert_last_spt(Request $request): mixed
    {
        $input = $request->all();

        $target_nik = $input['nik'] ?? '';

        if (! is_string($target_nik) || $target_nik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }

        $error = $this->last_spt_value_error($input);
        if ($error !== null) {
            $res['message'] = $error;
            return $this->jsonFalse($res);
        }

        if (! BiodataModel::where('nik', $target_nik)->exists()) {
            $res['message'] = 'Biodata not found';
            return $this->jsonFalse($res);
        }

        // One active (not canceled) row per NIK: cancel the old one before entering a new one.
        if (TrnLastSPTModel::where('nik', $target_nik)->whereNull('canceled_at')->exists()) {
            $res['message'] = 'Last SPT already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        // Fields are copied one by one, not in a loop over the request: approved_* and canceled_* must only be set by approve/cancel.
        $model = new TrnLastSPTModel();
        $model->nik = $target_nik;
        $model->spt_process = $input['spt_process'];
        $model->spt13 = $input['spt13'];
        $model->spt18 = $input['spt18'];
        $model->created_by = $nik;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');

        $model->save();

        $res['message'] = 'Last SPT created successfully';
        return $this->jsonTrue($res);
    }

    public function update_last_spt(Request $request): mixed
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        $error = $this->last_spt_value_error($input);
        if ($error !== null) {
            $res['message'] = $error;
            return $this->jsonFalse($res);
        }

        $model = TrnLastSPTModel::where('id', $id)->first();

        if (! isset($model)) {
            $res['message'] = 'Last SPT not found';
            return $this->jsonFalse($res);
        }

        if ($this->last_spt_status($model) !== 'pending') {
            $res['message'] = 'Last SPT cannot be changed, it is already ' . $this->last_spt_status($model);
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        // Conditional update: if someone approved or canceled the row since it was read above, nothing is written.
        $changed = TrnLastSPTModel::where('id', $id)->whereNull('approved_at')->whereNull('canceled_at')->update([
            'spt_process' => $input['spt_process'],
            'spt13' => $input['spt13'],
            'spt18' => $input['spt18'],
            'updated_by' => $nik,
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        if ($changed === 0) {
            $res['message'] = 'Last SPT is no longer pending';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Last SPT updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_last_spt(Request $request): mixed
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnLastSPTModel::where('id', $id)->first();

        if (! isset($model)) {
            $res['message'] = 'Last SPT not found';
            return $this->jsonFalse($res);
        }

        if ($this->last_spt_status($model) !== 'pending') {
            $res['message'] = 'Last SPT cannot be deleted, it is already ' . $this->last_spt_status($model);
            return $this->jsonFalse($res);
        }

        $deleted = TrnLastSPTModel::where('id', $id)->whereNull('approved_at')->whereNull('canceled_at')->delete();

        if ($deleted === 0) {
            $res['message'] = 'Last SPT is no longer pending';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Last SPT deleted successfully';
        return $this->jsonTrue($res);
    }

    public function approve_last_spt(Request $request): mixed
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnLastSPTModel::where('id', $id)->first();

        if (! isset($model)) {
            $res['message'] = 'Last SPT not found';
            return $this->jsonFalse($res);
        }

        if ($this->last_spt_status($model) !== 'pending') {
            $res['message'] = 'Last SPT cannot be approved, it is already ' . $this->last_spt_status($model);
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        // Four-eyes rule: the person who entered the row cannot approve it.
        if ($model->created_by === $nik) {
            $res['message'] = 'Last SPT cannot be approved by the person who created it';
            return $this->jsonFalse($res);
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');

        // Conditional update: two approvers clicking at once, or an approve racing a cancel, cannot both win.
        $changed = TrnLastSPTModel::where('id', $id)->whereNull('approved_at')->whereNull('canceled_at')->update([
            'approved_by' => $nik,
            'approved_at' => $now,
            'updated_by' => $nik,
            'updated_at' => $now,
        ]);

        if ($changed === 0) {
            $res['message'] = 'Last SPT is no longer pending';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Last SPT approved successfully';
        return $this->jsonTrue($res);
    }

    public function cancel_last_spt(Request $request): mixed
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $canceled_reason = $input['canceled_reason'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        if (! is_string($canceled_reason) || trim($canceled_reason) === '') {
            $res['message'] = 'Canceled_reason is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnLastSPTModel::where('id', $id)->first();

        if (! isset($model)) {
            $res['message'] = 'Last SPT not found';
            return $this->jsonFalse($res);
        }

        if ($this->last_spt_status($model) === 'canceled') {
            $res['message'] = 'Last SPT is already canceled';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $now = Carbon::now()->format('Y-m-d H:i:s');

        // Pending and approved rows can be canceled; the approved_* stamps stay as history.
        $changed = TrnLastSPTModel::where('id', $id)->whereNull('canceled_at')->update([
            'canceled_by' => $nik,
            'canceled_at' => $now,
            'canceled_reason' => trim($canceled_reason),
            'updated_by' => $nik,
            'updated_at' => $now,
        ]);

        if ($changed === 0) {
            $res['message'] = 'Last SPT is already canceled';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Last SPT canceled successfully';
        return $this->jsonTrue($res);
    }

    public function get_employee_template_gaji(Request $request)
    {
        $input = $request->all();

        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $trn_template_gaji_table = (new TrnTemplateGajiModel())->getTable();

        $data = BiodataModel::with([
            ## Sama seperti hitung_gaji, template gaji yang berlaku sampai tanggal $date
            'trn_template_gaji' => function ($query) use ($date) {
                $query->with([
                    'trn_komponen_gaji' => function ($query) use ($date) {
                        $query->with('komponen_gaji')->where('tanggal_efektif', '<=', $date);
                    },
                    'template_gaji'
                ])->where('tanggal_efektif', '<=', $date)->orderBy('tanggal_efektif', 'desc')->orderBy('id', 'desc');
            }
        ])->where(function ($query) use ($date) {
            $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00')->orWhere('tanggal_resign', '>=', $date);
        })->when(isset($input['text']), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
            });
        })->when(isset($input['kode_template_gaji']), function ($query) use ($input, $date, $trn_template_gaji_table) {
            ## Hanya cek template yang sedang berlaku, bukan riwayat template sebelumnya
            $query->whereHas('trn_template_gaji', function ($query) use ($input, $date, $trn_template_gaji_table) {
                $query->where('kode_template_gaji', $input['kode_template_gaji'])
                    ->whereRaw(
                        'id = (SELECT t.id FROM ' . $trn_template_gaji_table . ' t WHERE t.nik = ' . $trn_template_gaji_table . '.nik AND t.tanggal_efektif <= ? ORDER BY t.tanggal_efektif DESC, t.id DESC LIMIT 1)',
                        [$date]
                    );
            });
        })->orderBy('nik')->paginate($input['limit'] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $trn_template_gaji = $item->trn_template_gaji;

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "id_trn_template_gaji" => $trn_template_gaji->id ?? null,
                    "kode_template_gaji" => $trn_template_gaji->kode_template_gaji ?? null,
                    "nama_template_gaji" => $trn_template_gaji->template_gaji->nama ?? null,
                    "tanggal_efektif_template_gaji" => $trn_template_gaji->tanggal_efektif ?? null,
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function update_employee_template_gaji(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_template_gaji = $input['kode_template_gaji'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        if ($kode_template_gaji === '') {
            $res['message'] = 'Salary template is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnTemplateGajiModel::where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Employee salary template not found';
            return $this->jsonFalse($res);
        }

        if (!TemplateGajiModel::where('kode', $kode_template_gaji)->exists()) {
            $res['message'] = 'Salary template not found';
            return $this->jsonFalse($res);
        }

        if ($model->kode_template_gaji == $kode_template_gaji) {
            $res['message'] = 'Salary template is the same as the current one';
            return $this->jsonFalse($res);
        }

        ## Template sudah dipakai di payroll yang diposting sejak tanggal_efektif, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $model->nik)->whereNotNull('tanggal_posting')->where('tanggal_periode', '>=', $model->tanggal_efektif)->exists()) {
            $res['message'] = 'Salary template cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model->kode_template_gaji = $kode_template_gaji;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');

        $model->save();

        $res['message'] = 'Salary template updated successfully';
        return $this->jsonTrue($res);
    }

    public function get_komponen_gaji_by_nik(Request $request)
    {
        $input = $request->all();

        $target_nik = $input['nik'] ?? '';

        if ($target_nik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_detail_perusahaan.detail_perusahaan',
            'riwayat_tingkat_jabatan',
            'riwayat_tipe_karyawan',
            'riwayat_posisi.trn_posisi.trn_department'
        ])->where('nik', $target_nik)->first();

        if (!isset($biodata)) {
            $res['message'] = 'Biodata not found';
            return $this->jsonFalse($res);
        }

        $salary_criteria = $this->salary_criteria($biodata, null);

        ## Semua komponen gaji dari semua template gaji karyawan (riwayat lengkap)
        $data = TrnKomponenGajiModel::with([
            'komponen_gaji',
            'trn_template_gaji.template_gaji'
        ])->whereHas('trn_template_gaji', function ($query) use ($target_nik) {
            $query->where('nik', $target_nik);
        })->orderBy('tanggal_efektif', 'desc')->orderBy('kode_komponen_gaji')->get()->map(function ($item) use ($salary_criteria) {
            $editable = ($item->komponen_gaji->type ?? null) == 'Items by Criteria';

            return [
                "id" => $item->id,
                "nomor_surat" => $item->nomor_surat,
                "id_trn_template_gaji" => $item->id_trn_template_gaji,
                "kode_template_gaji" => $item->trn_template_gaji->kode_template_gaji ?? null,
                "nama_template_gaji" => $item->trn_template_gaji->template_gaji->nama ?? null,
                "tanggal_efektif" => $item->tanggal_efektif,
                "deskripsi" => $item->deskripsi,
                "kode_komponen_gaji" => $item->kode_komponen_gaji,
                "nama_komponen_gaji" => $item->komponen_gaji->nama ?? null,
                "iod" => $item->komponen_gaji->iod ?? null,
                "type" => $item->komponen_gaji->type ?? null,
                "upah" => $item->upah,
                "upah_kriteria" => $editable ? ($salary_criteria->firstWhere('kode_komponen_gaji', $item->kode_komponen_gaji)["upah"] ?? null) : null,
                "prorate" => $item->prorate,
                "sk_gaji" => $item->sk_gaji,
                "editable" => $editable
            ];
        })->values();

        $res['data'] = [
            "nik" => $biodata->nik,
            "nama" => $biodata->nama,
            "komponen_gaji" => $data
        ];
        return $this->jsonTrue($res);
    }

    public function get_current_salary_by_nik(Request $request)
    {
        $input = $request->all();

        $target_nik = $input['nik'] ?? '';
        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        if ($target_nik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_detail_perusahaan.detail_perusahaan',
            'riwayat_tingkat_jabatan',
            'riwayat_tipe_karyawan',
            'riwayat_posisi.trn_posisi.trn_department',
            ## Sama seperti hitung_gaji, template gaji yang berlaku sampai tanggal $date
            'trn_template_gaji' => function ($query) use ($date) {
                $query->with([
                    'trn_komponen_gaji' => function ($query) use ($date) {
                        $query->where('tanggal_efektif', '<=', $date);
                    },
                    'template_gaji.detail.komponen_gaji'
                ])->where('tanggal_efektif', '<=', $date)->orderBy('tanggal_efektif', 'desc')->orderBy('id', 'desc');
            }
        ])->where('nik', $target_nik)->first();

        if (!isset($biodata)) {
            $res['message'] = 'Biodata not found';
            return $this->jsonFalse($res);
        }

        $trn_template_gaji = $biodata->trn_template_gaji;

        if (!isset($trn_template_gaji) || !isset($trn_template_gaji->template_gaji)) {
            $res['message'] = 'Employee salary template not found';
            return $this->jsonFalse($res);
        }

        $salary_criteria = $this->salary_criteria($biodata, $date);

        ## Upah terakhir per komponen gaji dari template yang sedang berlaku
        $current_komponen_gaji = $trn_template_gaji->trn_komponen_gaji
            ->sortByDesc(fn($item) => $item->tanggal_efektif . '|' . str_pad($item->id, 10, '0', STR_PAD_LEFT))
            ->groupBy('kode_komponen_gaji')
            ->map(fn($items) => $items->first());

        ## Komponen gaji mengikuti detail template, komponen yang belum ada upahnya tetap ditampilkan
        $data = $trn_template_gaji->template_gaji->detail->map(function ($detail) use ($current_komponen_gaji, $salary_criteria) {
            $item = $current_komponen_gaji->get($detail->kode_komponen_gaji);
            $type = $detail->komponen_gaji->type ?? null;
            ## Hanya komponen gaji dengan type Individual, Editable atau Tunjangan Prestasi yang boleh diubah
            $editable = in_array($type, KomponenGajiModel::UPDATE_SALARY_TYPES, true) ? 1 : 0;

            return [
                "id" => $item->id ?? null,
                "nomor_surat" => $item->nomor_surat ?? null,
                "tanggal_efektif" => $item->tanggal_efektif ?? null,
                "deskripsi" => $item->deskripsi ?? null,
                "kode_komponen_gaji" => $detail->kode_komponen_gaji,
                "nama_komponen_gaji" => $detail->komponen_gaji->nama ?? null,
                "iod" => $detail->komponen_gaji->iod ?? null,
                "type" => $detail->komponen_gaji->type ?? null,
                "upah" => $item->upah ?? 0,
                "upah_kriteria" => $type == 'Items by Criteria' ? ($salary_criteria->firstWhere('kode_komponen_gaji', $detail->kode_komponen_gaji)["upah"] ?? null) : null,
                "prorate" => $item->prorate ?? null,
                "sk_gaji" => $item->sk_gaji ?? null,
                "editable" => $editable
            ];
        })->values();

        $res['data'] = [
            "nik" => $biodata->nik,
            "nama" => $biodata->nama,
            "id_trn_template_gaji" => $trn_template_gaji->id,
            "kode_template_gaji" => $trn_template_gaji->kode_template_gaji,
            "nama_template_gaji" => $trn_template_gaji->template_gaji->nama ?? null,
            "tanggal_efektif_template_gaji" => $trn_template_gaji->tanggal_efektif,
            "komponen_gaji" => $data
        ];
        return $this->jsonTrue($res);
    }

    public function update_gaji(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $upah = $input['upah'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        if ($upah === '' || !is_numeric($upah) || $upah < 0) {
            $res['message'] = 'Salary must be a positive number!';
            return $this->jsonFalse($res);
        }

        $model = TrnKomponenGajiModel::with(['komponen_gaji', 'trn_template_gaji'])->where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Salary component not found';
            return $this->jsonFalse($res);
        }

        ## Hanya komponen gaji dengan type Items by Criteria yang boleh diubah
        if (($model->komponen_gaji->type ?? null) != 'Items by Criteria') {
            $res['message'] = 'Only salary by criteria component can be changed';
            return $this->jsonFalse($res);
        }

        if ((float) $model->upah == (float) $upah) {
            $res['message'] = 'Salary is the same as the current one';
            return $this->jsonFalse($res);
        }

        $target_nik = $model->trn_template_gaji->nik;

        ## Komponen gaji sudah dipakai di payroll yang diposting sejak tanggal_efektif, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $target_nik)->whereNotNull('tanggal_posting')->where('tanggal_periode', '>=', $model->tanggal_efektif)->exists()) {
            $res['message'] = 'Salary cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_detail_perusahaan.detail_perusahaan',
            'riwayat_tingkat_jabatan',
            'riwayat_tipe_karyawan',
            'riwayat_posisi.trn_posisi.trn_department'
        ])->where('nik', $target_nik)->first();

        $salary_criteria = $this->salary_criteria($biodata, (string) $model->tanggal_efektif)->where('kode_komponen_gaji', $model->kode_komponen_gaji);

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        try {
            DB::beginTransaction();

            $model->upah = $upah;
            $model->updated_by = $nik;
            $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $model->save();

            ## Upah yang diinput berbeda dari standar mst_kriteria_gaji + mst_kriteria_gaji_detail
            if ($salary_criteria->isEmpty()) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $target_nik,
                    class_basename($model),
                    '-',
                    $upah,
                    "Upah komponen gaji " . $model->kode_komponen_gaji . " has no matching kriteria gaji"
                );
            } else if (!$salary_criteria->contains(fn($kriteria) => (float) $kriteria["upah"] == (float) $upah)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $target_nik,
                    class_basename($model),
                    $salary_criteria->first()["upah"],
                    $upah,
                    "Upah komponen gaji " . $model->kode_komponen_gaji . " differs from kriteria gaji"
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error($e);

            $res['message'] = 'Failed to update salary';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Salary updated successfully';
        return $this->jsonTrue($res);
    }

    public function get_employee_bpjs_kes(Request $request)
    {
        $input = $request->all();

        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $trn_npp_kes_table = (new TrnNPPBPJSKesModel())->getTable();

        ## status: active / inactive / all (default) dari membership terbaru trn_bpjs_kes
        $status = is_string($input['status'] ?? null) && $input['status'] !== '' ? $input['status'] : 'all';
        if (!in_array($status, ['active', 'inactive', 'all'], true)) {
            $res['message'] = 'Status must be active, inactive or all!';
            return $this->jsonFalse($res);
        }

        $data = BiodataModel::with([
            ## BPJS Kesehatan yang berlaku sampai tanggal $date
            'trn_npp_bpjs_kes_one' => function ($query) use ($date) {
                $query->with('bpjs')->where('tanggal_awal', '<=', $date)->orderBy('tanggal_awal', 'desc')->orderBy('id', 'desc');
            },
            ## Membership terbaru (trn_bpjs_kes), sama dengan yang diubah update_employee_bpjs_kes
            'trn_bpjs_kes_one' => function ($query) {
                $query->orderBy('tanggal_membership', 'desc')->orderBy('id', 'desc');
            },
            'riwayat_tingkat_jabatan',
            'riwayat_tipe_karyawan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where(function ($query) use ($date) {
            $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00')->orWhere('tanggal_resign', '>=', $date);
        })->when(isset($input['text']), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
            });
        })->when(isset($input['kode_bpjs']), function ($query) use ($input, $date, $trn_npp_kes_table) {
            ## Hanya cek BPJS Kesehatan yang sedang berlaku, bukan riwayat sebelumnya
            $query->whereHas('trn_npp_bpjs_kes_one', function ($query) use ($input, $date, $trn_npp_kes_table) {
                $query->where('kode_bpjs', $input['kode_bpjs'])
                    ->whereRaw(
                        'id = (SELECT t.id FROM ' . $trn_npp_kes_table . ' t WHERE t.nik = ' . $trn_npp_kes_table . '.nik AND t.tanggal_awal <= ? ORDER BY t.tanggal_awal DESC, t.id DESC LIMIT 1)',
                        [$date]
                    );
            });
        })->when($status !== 'all', function ($query) use ($status) {
            $this->where_membership_status($query, 'trn_bpjs_kes_one', (new TrnBPJSKesModel())->getTable(), $status);
        })->orderBy('nik')->paginate($input['limit'] ?? 10);

        $mapping_bpjs_kes = $this->mapping_bpjs_kes();

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($mapping_bpjs_kes) {
                $trn_npp_kes = $item->trn_npp_bpjs_kes_one;
                $kode_tingkat_jabatan = $item->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? null;
                $mapping = $mapping_bpjs_kes->get($kode_tingkat_jabatan, collect());

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "kode_perusahaan" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_perusahaan ?? null,
                    "kode_lokasi_payroll" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_lokasi ?? null,
                    "kode_tingkat_jabatan" => $kode_tingkat_jabatan,
                    "kode_tipe_karyawan" => $item->riwayat_tipe_karyawan->kode_tipe_karyawan ?? null,
                    "id_trn_npp_kes" => $trn_npp_kes->id ?? null,
                    "kode_npp" => $trn_npp_kes->kode_npp ?? null,
                    "kode_bpjs" => $trn_npp_kes->kode_bpjs ?? null,
                    "nama_bpjs" => $trn_npp_kes->bpjs->nama ?? null,
                    "tanggal_awal" => $trn_npp_kes->tanggal_awal ?? null,
                    "tanggal_akhir" => $trn_npp_kes->tanggal_akhir ?? null,
                    "id_bpjs_kes" => $item->trn_bpjs_kes_one->id ?? null,
                    "nomor_member" => $item->trn_bpjs_kes_one->nomor_member ?? null,
                    "tanggal_membership_bpjs" => $item->trn_bpjs_kes_one->tanggal_membership ?? null,
                    "tanggal_akhir_bpjs" => $item->trn_bpjs_kes_one->tanggal_akhir ?? null,
                    "kode_bpjs_mapping" => $mapping->first()->kode_bpjs_kes ?? null,
                    "sesuai_mapping" => isset($trn_npp_kes) && $mapping->contains('kode_bpjs_kes', $trn_npp_kes->kode_bpjs)
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function update_employee_bpjs_kes(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        ## nomor_member, tanggal_akhir (trn_bpjs_kes) dan detail (trn_bpjs_kes_detail) juga boleh diubah sendiri
        $has_bpjs_kes_input = array_key_exists('nomor_member', $input) || array_key_exists('tanggal_akhir', $input) || array_key_exists('detail', $input);

        if (($input['kode_bpjs'] ?? '') === '' && ($input['kode_npp'] ?? '') === '' && !$has_bpjs_kes_input) {
            $res['message'] = 'BPJS Kesehatan or NPP is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnNPPBPJSKesModel::where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Employee BPJS Kesehatan not found';
            return $this->jsonFalse($res);
        }

        ## Yang tidak dikirim tetap memakai nilai sekarang
        $kode_bpjs = ($input['kode_bpjs'] ?? '') !== '' ? $input['kode_bpjs'] : $model->kode_bpjs;
        $kode_npp = ($input['kode_npp'] ?? '') !== '' ? $input['kode_npp'] : $model->kode_npp;

        $bpjs_kes_changed = $kode_bpjs != $model->kode_bpjs;
        $npp_kes_changed = $kode_npp != $model->kode_npp;

        if (!$bpjs_kes_changed && !$npp_kes_changed && !$has_bpjs_kes_input) {
            $res['message'] = 'BPJS Kesehatan and NPP are the same as the current one';
            return $this->jsonFalse($res);
        }

        if ($bpjs_kes_changed && !BPJSKesehatanModel::where('kode', $kode_bpjs)->where('aktif', 1)->exists()) {
            $res['message'] = 'BPJS Kesehatan not found';
            return $this->jsonFalse($res);
        }

        if ($npp_kes_changed && !NPPBPJSKesModel::where('kode', $kode_npp)->where('aktif', 1)->exists()) {
            $res['message'] = 'NPP BPJS Kesehatan not found';
            return $this->jsonFalse($res);
        }

        ## BPJS Kesehatan sudah dipakai di payroll yang diposting sejak tanggal_awal, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $model->nik)->whereNotNull('tanggal_posting')->where('tanggal_periode', '>=', $model->tanggal_awal)->exists()) {
            $res['message'] = 'BPJS Kesehatan cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_tingkat_jabatan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where('nik', $model->nik)->first();

        $kode_tingkat_jabatan = $biodata->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? null;
        $kode_perusahaan = $biodata->riwayat_detail_perusahaan->detail_perusahaan->kode_perusahaan ?? null;

        $mapping = $this->mapping_bpjs_kes()->get($kode_tingkat_jabatan, collect());
        $mapping_npp = $this->mapping_npp_bpjs_kes($kode_perusahaan, $kode_tingkat_jabatan);

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        try {
            DB::beginTransaction();

            $model->kode_bpjs = $kode_bpjs;
            $model->kode_npp = $kode_npp;
            $model->updated_by = $nik;
            $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $model->save();

            if ($has_bpjs_kes_input) {
                ## Membership terbaru karyawan, sama dengan get_employee_bpjs_kes_detail
                /** @var ?TrnBPJSKesModel $trn_bpjs_kes */
                $trn_bpjs_kes = TrnBPJSKesModel::where('nik', $model->nik)->orderBy('tanggal_membership', 'desc')->orderBy('id', 'desc')->first();

                if (!isset($trn_bpjs_kes)) {
                    DB::rollBack();
                    $res['message'] = 'Employee BPJS Kesehatan membership not found';
                    return $this->jsonFalse($res);
                }

                if (array_key_exists('nomor_member', $input)) {
                    $trn_bpjs_kes->nomor_member = $input['nomor_member'];
                }
                if (array_key_exists('tanggal_akhir', $input)) {
                    $trn_bpjs_kes->tanggal_akhir = $input['tanggal_akhir'];
                }
                $trn_bpjs_kes->updated_by = $nik;
                $trn_bpjs_kes->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                $trn_bpjs_kes->save();

                ## detail: [{id?, id_keluarga?, active?}], dengan id = ubah active, tanpa id = tambah dari keluarga karyawan (id_keluarga)
                foreach ((array) ($input['detail'] ?? []) as $item) {
                    if (isset($item['id'])) {
                        $detail = TrnBPJSKesDetailModel::where('id', $item['id'])->where('id_bpjs_kes', $trn_bpjs_kes->id)->first();

                        if (!isset($detail)) {
                            DB::rollBack();
                            $res['message'] = 'BPJS Kesehatan addition not found';
                            return $this->jsonFalse($res);
                        }

                        ## The family member of an existing row is fixed, to change the person deactivate the row and add a new one
                        if (isset($item['id_keluarga']) && (int) $item['id_keluarga'] !== (int) $detail->id_keluarga) {
                            DB::rollBack();
                            $res['message'] = 'Family member of an existing row cannot be changed';
                            return $this->jsonFalse($res);
                        }
                    } else {
                        $family_error = $this->bpjs_kes_family_error($trn_bpjs_kes, $item['id_keluarga'] ?? null);

                        if (isset($family_error)) {
                            DB::rollBack();
                            $res['message'] = $family_error;
                            return $this->jsonFalse($res);
                        }

                        $detail = new TrnBPJSKesDetailModel();
                        $detail->id_bpjs_kes = $trn_bpjs_kes->id;
                        $detail->id_keluarga = $item['id_keluarga'];
                        $detail->active = 1;
                        $detail->created_by = $nik;
                        $detail->created_at = Carbon::now()->format('Y-m-d H:i:s');
                    }

                    if (isset($item['active'])) {
                        $detail->active = $item['active'] ? 1 : 0;
                    }
                    $detail->updated_by = $nik;
                    $detail->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                    $detail->save();
                }
            }

            ## BPJS Kesehatan yang dipilih berbeda dari mapping mst_bpjs_kes_detail (tingkat jabatan karyawan)
            if ($bpjs_kes_changed && !$mapping->contains('kode_bpjs_kes', $kode_bpjs)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping->first()->kode_bpjs_kes ?? '-',
                    $kode_bpjs,
                    $mapping->isEmpty() ? "Kode bpjs kes has no matching mapping bpjs kes" : "Kode bpjs kes differs from mapping bpjs kes"
                );
            }

            ## NPP yang dipilih berbeda dari mapping mst_npp_bpjs_kes + detail (perusahaan dan tingkat jabatan karyawan)
            if ($npp_kes_changed && !$mapping_npp->contains($kode_npp)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping_npp->first() ?? '-',
                    $kode_npp,
                    $mapping_npp->isEmpty() ? "Kode npp kes has no matching mapping npp kes" : "Kode npp kes differs from mapping npp kes"
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error($e);

            $res['message'] = 'Failed to update BPJS Kesehatan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'BPJS Kesehatan updated successfully';
        return $this->jsonTrue($res);
    }

    ## Why [$id_keluarga] cannot be an additional family of [$trn_bpjs_kes], null when it can:
    ## it must be a family member (trn_keluarga) of the same employee and not listed yet (active or not, an inactive one is switched on instead)
    private function bpjs_kes_family_error(TrnBPJSKesModel $trn_bpjs_kes, mixed $id_keluarga): ?string
    {
        if (!is_scalar($id_keluarga) || (string) $id_keluarga === '') {
            return 'Family member is required!';
        }

        /** @var ?TrnKeluargaModel $keluarga */
        $keluarga = TrnKeluargaModel::where('id', $id_keluarga)->first();

        if (!isset($keluarga) || $keluarga->nik != $trn_bpjs_kes->nik) {
            return 'Family member not found for this employee';
        }

        if (TrnBPJSKesDetailModel::where('id_bpjs_kes', $trn_bpjs_kes->id)->where('id_keluarga', $id_keluarga)->exists()) {
            return 'Family member is already an additional family of this BPJS Kesehatan';
        }

        return null;
    }

    ## People attached to an employee's BPJS Kesehatan (trn_bpjs_kes_detail), each active one adds BPJS Kesehatan Addition in payroll
    ## nik = the employee, uses the latest trn_bpjs_kes (same one posting uses for the current month), returns active and inactive people
    ## family = every family member of the employee (trn_keluarga), the people an additional family can be picked from
    public function get_employee_bpjs_kes_detail(Request $request): void
    {
        $input = $request->all();
        $nik = is_scalar($input['nik'] ?? null) ? (string) $input['nik'] : '';

        if ($nik === '') {
            $this->jsonFalse('NIK is required!');
            return;
        }

        /** @var ?TrnBPJSKesModel $trn_bpjs_kes */
        $trn_bpjs_kes = TrnBPJSKesModel::with([
            'detail' => function ($query) {
                $query->orderBy('active', 'desc')->orderBy('id');
            },
            'detail.keluarga',
        ])->where('nik', $nik)->orderBy('tanggal_membership', 'desc')->orderBy('id', 'desc')->first();

        if (!isset($trn_bpjs_kes)) {
            $this->jsonFalse('Employee BPJS Kesehatan not found');
            return;
        }

        $res['data'] = [
            "id_bpjs_kes" => $trn_bpjs_kes->id,
            "nik" => $trn_bpjs_kes->nik,
            "nomor_member" => $trn_bpjs_kes->nomor_member,
            "tanggal_membership" => $trn_bpjs_kes->tanggal_membership,
            "tanggal_akhir" => $trn_bpjs_kes->tanggal_akhir,
            "jumlah_aktif" => $trn_bpjs_kes->detail->where('active', 1)->count(),
            "detail" => $trn_bpjs_kes->detail->map(fn(TrnBPJSKesDetailModel $item): array => [
                "id" => $item->id,
                "id_bpjs_kes" => $item->id_bpjs_kes,
                "id_keluarga" => $item->id_keluarga,
                "name" => $item->keluarga->nama_keluarga ?? null,
                "active" => (int) $item->active,
            ])->values(),
            "family" => TrnKeluargaModel::where('nik', $nik)->orderBy('id')->get()->map(fn(TrnKeluargaModel $item): array => [
                "id" => $item->id,
                "nama" => $item->nama_keluarga,
                "relasi" => $item->relasi,
                "tanggal_lahir" => $item->tanggal_lahir,
            ])->values(),
        ];
        $this->jsonTrue($res);
    }

    public function insert_employee_bpjs_kes_detail(Request $request): void
    {
        $input = $request->all();
        $id_bpjs_kes = is_scalar($input['id_bpjs_kes'] ?? null) ? (string) $input['id_bpjs_kes'] : '';

        if ($id_bpjs_kes === '') {
            $this->jsonFalse('ID BPJS Kesehatan is required!');
            return;
        }

        /** @var ?TrnBPJSKesModel $trn_bpjs_kes */
        $trn_bpjs_kes = TrnBPJSKesModel::where('id', $id_bpjs_kes)->first();

        if (!isset($trn_bpjs_kes)) {
            $this->jsonFalse('Employee BPJS Kesehatan not found');
            return;
        }

        $family_error = $this->bpjs_kes_family_error($trn_bpjs_kes, $input['id_keluarga'] ?? null);

        if (isset($family_error)) {
            $this->jsonFalse($family_error);
            return;
        }

        $nik = $this->getNik($request->bearerToken());

        $model = new TrnBPJSKesDetailModel();
        $model->id_bpjs_kes = $id_bpjs_kes;
        $model->id_keluarga = $input['id_keluarga'];
        $model->active = 1;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;
        $model->save();

        $res['message'] = 'BPJS Kesehatan addition created successfully';
        $res['data'] = ["id" => $model->id];
        $this->jsonTrue($res);
    }

    ## Change active (0 = no longer counted in payroll). The person is the family member (id_keluarga) and cannot be changed, add a new one instead
    public function update_employee_bpjs_kes_detail(Request $request): void
    {
        $input = $request->all();
        $id = is_scalar($input['id'] ?? null) ? (string) $input['id'] : '';

        if ($id === '') {
            $this->jsonFalse('ID is required!');
            return;
        }

        /** @var ?TrnBPJSKesDetailModel $model */
        $model = TrnBPJSKesDetailModel::where('id', $id)->first();

        if (!isset($model)) {
            $this->jsonFalse('BPJS Kesehatan addition not found');
            return;
        }

        if (isset($input['id_keluarga']) && (int) $input['id_keluarga'] !== (int) $model->id_keluarga) {
            $this->jsonFalse('Family member of an existing row cannot be changed');
            return;
        }

        if (array_key_exists('active', $input)) {
            $active = filter_var($input['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($active === null) {
                $this->jsonFalse('Active must be 0 or 1!');
                return;
            }

            $model->active = $active ? 1 : 0;
        }

        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $this->getNik($request->bearerToken());
        $model->save();

        $res['message'] = 'BPJS Kesehatan addition updated successfully';
        $this->jsonTrue($res);
    }

    ## Export (data saja, Excel dibuat di frontend): membership yang masih aktif, tanggal_akhir >= hari ini atau kosong
    public function export_employee_bpjs_kes(Request $request): void
    {
        $data = TrnBPJSKesModel::with([
            'biodata',
            'detail' => function ($query) {
                $query->where('active', 1);
            },
        ])->where(function ($query) {
            $this->where_active_until_today($query);
        })->orderBy('nik')->orderBy('tanggal_membership')->get();

        $res['data'] = $data->map(fn(TrnBPJSKesModel $item): array => [
            "nik" => $item->nik,
            "nama" => $item->biodata->nama ?? null,
            "nomor_member" => $item->nomor_member,
            "tanggal_membership" => $item->tanggal_membership,
            "tanggal_akhir" => $item->tanggal_akhir,
            "jumlah_tambahan" => $item->detail->count(),
        ])->values();
        $this->jsonTrue($res);
    }

    public function export_employee_bpjs_tk(Request $request): void
    {
        $data = TrnBPJSTKModel::with('biodata')->where(function ($query) {
            $this->where_active_until_today($query);
        })->orderBy('nik')->orderBy('tanggal_membership')->get();

        $res['data'] = $data->map(fn(TrnBPJSTKModel $item): array => [
            "nik" => $item->nik,
            "nama" => $item->biodata->nama ?? null,
            "nomor_member" => $item->nomor_member,
            "tanggal_membership" => $item->tanggal_membership,
            "tanggal_akhir" => $item->tanggal_akhir,
        ])->values();
        $this->jsonTrue($res);
    }

    public function export_employee_npp_bpjs_kes(Request $request): void
    {
        $data = TrnNPPBPJSKesModel::with('bpjs')->where(function ($query) {
            $this->where_active_until_today($query);
        })->orderBy('nik')->orderBy('tanggal_awal')->get();

        ## trn_npp_kes tidak punya relasi biodata, nama diambil sekali untuk semua nik
        /** @var Collection $nama */
        $nama = BiodataModel::whereIn('nik', $data->pluck('nik')->unique()->values())->pluck('nama', 'nik');

        $res['data'] = $data->map(fn(TrnNPPBPJSKesModel $item): array => [
            "nik" => $item->nik,
            "nama" => $nama->get($item->nik),
            "kode_bpjs" => $item->kode_bpjs,
            "nama_bpjs" => $item->bpjs->nama ?? null,
            "kode_npp" => $item->kode_npp,
            "tanggal_awal" => $item->tanggal_awal,
            "tanggal_akhir" => $item->tanggal_akhir,
        ])->values();
        $this->jsonTrue($res);
    }

    public function export_employee_npp_bpjs_tk(Request $request): void
    {
        $data = TrnNPPBPJSTKModel::where(function ($query) {
            $this->where_active_until_today($query);
        })->orderBy('nik')->orderBy('tanggal_awal')->get();

        ## trn_npp_tk tidak punya relasi biodata, nama diambil sekali untuk semua nik
        /** @var Collection $nama */
        $nama = BiodataModel::whereIn('nik', $data->pluck('nik')->unique()->values())->pluck('nama', 'nik');

        ## mst_bpjs_tk tidak punya kolom nama, jadi hanya kode_bpjs
        $res['data'] = $data->map(fn(TrnNPPBPJSTKModel $item): array => [
            "nik" => $item->nik,
            "nama" => $nama->get($item->nik),
            "kode_bpjs" => $item->kode_bpjs,
            "kode_npp" => $item->kode_npp,
            "tanggal_awal" => $item->tanggal_awal,
            "tanggal_akhir" => $item->tanggal_akhir,
        ])->values();
        $this->jsonTrue($res);
    }

    ## Masih aktif: tanggal_akhir >= hari ini, atau tanggal_akhir kosong (belum ada akhir)
    private function where_active_until_today(Builder $query): void
    {
        $query->whereNull('tanggal_akhir')->orWhere('tanggal_akhir', '>=', Carbon::now()->format('Y-m-d'));
    }

    ## Filter karyawan dari membership terbarunya ($relation, urut tanggal_membership lalu id):
    ## active = masih aktif (where_active_until_today), inactive = tanggal_akhir sebelum hari ini
    private function where_membership_status(Builder $query, string $relation, string $table, string $status): void
    {
        $query->whereHas($relation, function ($query) use ($table, $status) {
            $query->whereRaw('id = (SELECT t.id FROM ' . $table . ' t WHERE t.nik = ' . $table . '.nik ORDER BY t.tanggal_membership DESC, t.id DESC LIMIT 1)');

            if ($status === 'active') {
                $query->where(function ($query) {
                    $this->where_active_until_today($query);
                });
            } else {
                $query->where('tanggal_akhir', '<', Carbon::now()->format('Y-m-d'));
            }
        });
    }

    ## Mapping BPJS Kesehatan per tingkat jabatan dari mst_bpjs_kes_detail, sama seperti approve PCN di EmployeeController
    private function mapping_bpjs_kes()
    {
        return BPJSKesehatanDetailModel::whereHas('bpjs_kes', function ($query) {
            $query->where('aktif', 1);
        })->orderBy('id')->get()->groupBy('kode_tingkat_jabatan');
    }

    ## Mapping NPP BPJS Kesehatan per perusahaan dan tingkat jabatan, sama seperti approve PCN di EmployeeController
    private function mapping_npp_bpjs_kes($kode_perusahaan, $kode_tingkat_jabatan)
    {
        if (!isset($kode_perusahaan) || !isset($kode_tingkat_jabatan)) {
            return collect();
        }

        return NPPBPJSKesModel::where('aktif', 1)->where('kode_perusahaan', $kode_perusahaan)->whereHas('detail', function ($query) use ($kode_tingkat_jabatan) {
            $query->where('kode_tingkat_jabatan', $kode_tingkat_jabatan);
        })->orderBy('kode')->pluck('kode');
    }

    public function get_employee_bpjs_tk(Request $request)
    {
        $input = $request->all();

        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $trn_npp_tk_table = (new TrnNPPBPJSTKModel())->getTable();

        ## status: active / inactive / all (default) dari membership terbaru trn_bpjs_tk
        $status = is_string($input['status'] ?? null) && $input['status'] !== '' ? $input['status'] : 'all';
        if (!in_array($status, ['active', 'inactive', 'all'], true)) {
            $res['message'] = 'Status must be active, inactive or all!';
            return $this->jsonFalse($res);
        }

        $data = BiodataModel::with([
            ## BPJS TK yang berlaku sampai tanggal $date
            'trn_npp_bpjs_tk_one' => function ($query) use ($date) {
                $query->where('tanggal_awal', '<=', $date)->orderBy('tanggal_awal', 'desc')->orderBy('id', 'desc');
            },
            ## Membership terbaru (trn_bpjs_tk), sama dengan yang diubah update_employee_bpjs_tk
            'trn_bpjs_tk_one' => function ($query) {
                $query->orderBy('tanggal_membership', 'desc')->orderBy('id', 'desc');
            },
            'riwayat_tingkat_jabatan',
            'riwayat_tipe_karyawan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where(function ($query) use ($date) {
            $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00')->orWhere('tanggal_resign', '>=', $date);
        })->when(isset($input['text']), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
            });
        })->when(isset($input['kode_bpjs']), function ($query) use ($input, $date, $trn_npp_tk_table) {
            ## Hanya cek BPJS TK yang sedang berlaku, bukan riwayat sebelumnya
            $query->whereHas('trn_npp_bpjs_tk_one', function ($query) use ($input, $date, $trn_npp_tk_table) {
                $query->where('kode_bpjs', $input['kode_bpjs'])
                    ->whereRaw(
                        'id = (SELECT t.id FROM ' . $trn_npp_tk_table . ' t WHERE t.nik = ' . $trn_npp_tk_table . '.nik AND t.tanggal_awal <= ? ORDER BY t.tanggal_awal DESC, t.id DESC LIMIT 1)',
                        [$date]
                    );
            });
        })->when($status !== 'all', function ($query) use ($status) {
            $this->where_membership_status($query, 'trn_bpjs_tk_one', (new TrnBPJSTKModel())->getTable(), $status);
        })->orderBy('nik')->paginate($input['limit'] ?? 10);

        $mapping_bpjs_tk = $this->mapping_bpjs_tk();
        $mapping_npp_bpjs_tk = $this->mapping_npp_bpjs_tk();

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($mapping_bpjs_tk, $mapping_npp_bpjs_tk) {
                $trn_npp_tk = $item->trn_npp_bpjs_tk_one;
                [$key_bpjs, $key_npp] = $this->mapping_bpjs_tk_key($item);
                $mapping = $mapping_bpjs_tk->get($key_bpjs, collect());
                $mapping_npp = $mapping_npp_bpjs_tk->get($key_npp, collect());

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "kode_perusahaan" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_perusahaan ?? null,
                    "kode_lokasi_payroll" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_lokasi ?? null,
                    "kode_tingkat_jabatan" => $item->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? null,
                    "kode_tipe_karyawan" => $item->riwayat_tipe_karyawan->kode_tipe_karyawan ?? null,
                    "id_trn_npp_tk" => $trn_npp_tk->id ?? null,
                    "kode_npp" => $trn_npp_tk->kode_npp ?? null,
                    "kode_bpjs" => $trn_npp_tk->kode_bpjs ?? null,
                    "tanggal_awal" => $trn_npp_tk->tanggal_awal ?? null,
                    "tanggal_akhir" => $trn_npp_tk->tanggal_akhir ?? null,
                    "id_bpjs_tk" => $item->trn_bpjs_tk_one->id ?? null,
                    "nomor_member" => $item->trn_bpjs_tk_one->nomor_member ?? null,
                    "tanggal_membership_bpjs" => $item->trn_bpjs_tk_one->tanggal_membership ?? null,
                    "tanggal_akhir_bpjs" => $item->trn_bpjs_tk_one->tanggal_akhir ?? null,
                    "kode_bpjs_mapping" => $mapping->first(),
                    "kode_npp_mapping" => $mapping_npp->first(),
                    "sesuai_mapping_bpjs" => isset($trn_npp_tk) && $mapping->contains($trn_npp_tk->kode_bpjs),
                    "sesuai_mapping_npp" => isset($trn_npp_tk) && $mapping_npp->contains($trn_npp_tk->kode_npp)
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function update_employee_bpjs_tk(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        ## nomor_member dan tanggal_akhir (trn_bpjs_tk) juga boleh diubah sendiri
        $has_bpjs_tk_input = array_key_exists('nomor_member', $input) || array_key_exists('tanggal_akhir', $input);

        if (($input['kode_bpjs'] ?? '') === '' && ($input['kode_npp'] ?? '') === '' && !$has_bpjs_tk_input) {
            $res['message'] = 'BPJS TK or NPP is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnNPPBPJSTKModel::where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Employee BPJS TK not found';
            return $this->jsonFalse($res);
        }

        ## Yang tidak dikirim tetap memakai nilai sekarang
        $kode_bpjs = ($input['kode_bpjs'] ?? '') !== '' ? $input['kode_bpjs'] : $model->kode_bpjs;
        $kode_npp = ($input['kode_npp'] ?? '') !== '' ? $input['kode_npp'] : $model->kode_npp;

        $bpjs_tk_changed = $kode_bpjs != $model->kode_bpjs;
        $npp_tk_changed = $kode_npp != $model->kode_npp;

        if (!$bpjs_tk_changed && !$npp_tk_changed && !$has_bpjs_tk_input) {
            $res['message'] = 'BPJS TK and NPP are the same as the current one';
            return $this->jsonFalse($res);
        }

        if ($bpjs_tk_changed && !BPJSTKModel::where('kode', $kode_bpjs)->where('aktif', 1)->exists()) {
            $res['message'] = 'BPJS TK not found';
            return $this->jsonFalse($res);
        }

        if ($bpjs_tk_changed && !BPJSTKModel::where('kode', $kode_bpjs)->berlaku(Carbon::now()->format('Y-m-d'))->exists()) {
            $res['message'] = 'BPJS TK is not valid today, check its tanggal awal and tanggal akhir';
            return $this->jsonFalse($res);
        }

        if ($npp_tk_changed && !NPPBPJSTKModel::where('kode', $kode_npp)->where('aktif', 1)->exists()) {
            $res['message'] = 'NPP BPJS TK not found';
            return $this->jsonFalse($res);
        }

        ## BPJS TK sudah dipakai di payroll yang diposting sejak tanggal_awal, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $model->nik)->whereNotNull('tanggal_posting')->where('tanggal_periode', '>=', $model->tanggal_awal)->exists()) {
            $res['message'] = 'BPJS TK cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_tingkat_jabatan',
            'riwayat_tipe_karyawan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where('nik', $model->nik)->first();

        [$key_bpjs, $key_npp] = $this->mapping_bpjs_tk_key($biodata);
        $mapping = $this->mapping_bpjs_tk()->get($key_bpjs, collect());
        $mapping_npp = $this->mapping_npp_bpjs_tk()->get($key_npp, collect());

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        try {
            DB::beginTransaction();

            $model->kode_bpjs = $kode_bpjs;
            $model->kode_npp = $kode_npp;
            $model->updated_by = $nik;
            $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $model->save();

            if ($has_bpjs_tk_input) {
                ## Membership terbaru karyawan
                /** @var ?TrnBPJSTKModel $trn_bpjs_tk */
                $trn_bpjs_tk = TrnBPJSTKModel::where('nik', $model->nik)->orderBy('tanggal_membership', 'desc')->orderBy('id', 'desc')->first();

                if (!isset($trn_bpjs_tk)) {
                    DB::rollBack();
                    $res['message'] = 'Employee BPJS TK membership not found';
                    return $this->jsonFalse($res);
                }

                if (array_key_exists('nomor_member', $input)) {
                    ## nomor_member di trn_bpjs_tk NOT NULL
                    $trn_bpjs_tk->nomor_member = $input['nomor_member'] ?? '';
                }
                if (array_key_exists('tanggal_akhir', $input)) {
                    $trn_bpjs_tk->tanggal_akhir = $input['tanggal_akhir'];
                }
                $trn_bpjs_tk->updated_by = $nik;
                $trn_bpjs_tk->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                $trn_bpjs_tk->save();
            }

            ## BPJS TK yang dipilih berbeda dari mapping mst_bpjs_tk_detail (detail perusahaan dan tipe karyawan)
            if ($bpjs_tk_changed && !$mapping->contains($kode_bpjs)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping->first() ?? '-',
                    $kode_bpjs,
                    $mapping->isEmpty() ? "Kode bpjs tk has no matching mapping bpjs tk" : "Kode bpjs tk differs from mapping bpjs tk"
                );
            }

            ## NPP yang dipilih berbeda dari mapping mst_npp_bpjs_tk + detail (perusahaan, lokasi payroll dan tingkat jabatan)
            if ($npp_tk_changed && !$mapping_npp->contains($kode_npp)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping_npp->first() ?? '-',
                    $kode_npp,
                    $mapping_npp->isEmpty() ? "Kode npp tk has no matching mapping npp tk" : "Kode npp tk differs from mapping npp tk"
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error($e);

            $res['message'] = 'Failed to update BPJS TK';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'BPJS TK updated successfully';
        return $this->jsonTrue($res);
    }

    ## Mapping BPJS TK [id_detail_perusahaan|kode_tipe_karyawan => kode bpjs tk], sama seperti approve PCN di EmployeeController
    private function mapping_bpjs_tk()
    {
        return BPJSTKDetailModel::whereHas('bpjs_tk', function ($query) {
            $query->where('aktif', 1)->berlaku(Carbon::now()->format('Y-m-d'));
        })->orderBy('id')->get()->groupBy(function ($item) {
            return $item->id_detail_perusahaan . '|' . $item->kode_tipe_karyawan;
        })->map(function ($item) {
            return $item->pluck('kode_bpjs_tk')->unique()->values();
        });
    }

    ## Mapping NPP BPJS TK [kode_perusahaan|kode_lokasi|kode_tingkat_jabatan => kode npp tk], sama seperti approve PCN di EmployeeController
    private function mapping_npp_bpjs_tk()
    {
        return NPPBPJSTKDetailModel::with('npp_bpjs_tk')->whereHas('npp_bpjs_tk', function ($query) {
            $query->where('aktif', 1);
        })->orderBy('kode_npp_bpjs_tk')->get()->groupBy(function ($item) {
            return $item->npp_bpjs_tk->kode_perusahaan . '|' . $item->kode_lokasi . '|' . $item->kode_tingkat_jabatan;
        })->map(function ($item) {
            return $item->pluck('kode_npp_bpjs_tk')->unique()->values();
        });
    }

    ## Key mapping BPJS TK dan NPP TK dari data karyawan saat ini
    private function mapping_bpjs_tk_key($biodata)
    {
        $detail_perusahaan = $biodata->riwayat_detail_perusahaan->detail_perusahaan ?? null;

        return [
            ($detail_perusahaan->id ?? '') . '|' . ($biodata->riwayat_tipe_karyawan->kode_tipe_karyawan ?? ''),
            ($detail_perusahaan->kode_perusahaan ?? '') . '|' . ($detail_perusahaan->kode_lokasi ?? '') . '|' . ($biodata->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? '')
        ];
    }

    public function get_employee_template_pph(Request $request)
    {
        $input = $request->all();

        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $trn_template_pph_table = (new TrnPPHTemplateModel())->getTable();

        $data = BiodataModel::with([
            ## Template PPh yang berlaku sampai tanggal $date, diambil yang pertama
            'trn_template_pph' => function ($query) use ($date) {
                $query->with('template_pph')->where('tanggal_efektif', '<=', $date)->orderBy('tanggal_efektif', 'desc')->orderBy('id', 'desc');
            },
            'riwayat_tipe_karyawan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where(function ($query) use ($date) {
            $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00')->orWhere('tanggal_resign', '>=', $date);
        })->when(isset($input['text']), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
            });
        })->when(isset($input['id_template_pph']), function ($query) use ($input, $date, $trn_template_pph_table) {
            ## Hanya cek template PPh yang sedang berlaku, bukan riwayat sebelumnya
            $query->whereHas('trn_template_pph', function ($query) use ($input, $date, $trn_template_pph_table) {
                $query->where('id_template_pph', $input['id_template_pph'])
                    ->whereRaw(
                        'id = (SELECT t.id FROM ' . $trn_template_pph_table . ' t WHERE t.nik = ' . $trn_template_pph_table . '.nik AND t.tanggal_efektif <= ? ORDER BY t.tanggal_efektif DESC, t.id DESC LIMIT 1)',
                        [$date]
                    );
            });
        })->orderBy('nik')->paginate($input['limit'] ?? 10);

        $mapping_template_pph = $this->mapping_template_pph($date);

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($mapping_template_pph) {
                $trn_template_pph = $item->trn_template_pph->first();
                $mapping = $mapping_template_pph->get($this->mapping_template_pph_key($item), collect());

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "kode_perusahaan" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_perusahaan ?? null,
                    "kode_lokasi_payroll" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_lokasi ?? null,
                    "kode_tipe_karyawan" => $item->riwayat_tipe_karyawan->kode_tipe_karyawan ?? null,
                    "id_trn_template_pph" => $trn_template_pph->id ?? null,
                    "id_template_pph" => $trn_template_pph->id_template_pph ?? null,
                    "nama_template_pph" => $trn_template_pph->template_pph->nama ?? null,
                    "tanggal_efektif" => $trn_template_pph->tanggal_efektif ?? null,
                    "id_template_pph_mapping" => $mapping->first(),
                    "sesuai_mapping" => isset($trn_template_pph) && $mapping->contains($trn_template_pph->id_template_pph)
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function update_employee_template_pph(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $id_template_pph = $input['id_template_pph'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        if ($id_template_pph === '') {
            $res['message'] = 'PPh template is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnPPHTemplateModel::where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Employee PPh template not found';
            return $this->jsonFalse($res);
        }

        /** @var ?PPHTemplateModel $pph_template */
        $pph_template = PPHTemplateModel::where('id', $id_template_pph)->where('aktif', 1)->first();
        if (!isset($pph_template)) {
            $res['message'] = 'PPh template not found';
            return $this->jsonFalse($res);
        }

        ## The template must be valid (tanggal_awal - tanggal_akhir) on the employee's tanggal_efektif
        $tanggal_efektif = Carbon::parse($model->tanggal_efektif)->format('Y-m-d');
        if (!$pph_template->isBerlaku($tanggal_efektif)) {
            $res['message'] = 'PPh template is not active on ' . $tanggal_efektif;
            return $this->jsonFalse($res);
        }

        if ($model->id_template_pph == $id_template_pph) {
            $res['message'] = 'PPh template is the same as the current one';
            return $this->jsonFalse($res);
        }

        ## Template PPh sudah dipakai di payroll yang diposting sejak tanggal_efektif, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $model->nik)->whereNotNull('tanggal_posting')->where('tanggal_periode', '>=', $model->tanggal_efektif)->exists()) {
            $res['message'] = 'PPh template cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_tipe_karyawan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where('nik', $model->nik)->first();

        $mapping = $this->mapping_template_pph($tanggal_efektif)->get($this->mapping_template_pph_key($biodata), collect());

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        try {
            DB::beginTransaction();

            ## PK trn_template_pph (id, updated_at), update lewat id saja
            TrnPPHTemplateModel::where('id', $model->id)->update([
                "id_template_pph" => $id_template_pph,
                "updated_by" => $nik,
                "updated_at" => Carbon::now()->format('Y-m-d H:i:s')
            ]);

            ## Template PPh yang dipilih berbeda dari mapping mst_template_pph_detail_kriteria (perusahaan, lokasi payroll dan tipe karyawan)
            if (!$mapping->contains($id_template_pph)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping->first() ?? '-',
                    $id_template_pph,
                    $mapping->isEmpty() ? "PPH template has no matching mapping PPH template" : "PPH template differs from mapping PPH template"
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error($e);

            $res['message'] = 'Failed to update PPh template';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'PPh template updated successfully';
        return $this->jsonTrue($res);
    }

    ## Mapping template PPh [kode_perusahaan|kode_lokasi|kode_tipe_karyawan => id template pph], sama seperti approve PCN di EmployeeController
    ## Hanya template aktif yang berlaku pada $date (tanggal_awal - tanggal_akhir)
    private function mapping_template_pph(string $date): Collection
    {
        return PPHTemplateDetailKriteriaModel::whereHas('pph_template', function ($query) use ($date) {
            $query->where('aktif', 1)->berlaku($date);
        })->orderBy('id')->get()->groupBy(function ($item) {
            return $item->kode_perusahaan . '|' . $item->kode_lokasi . '|' . $item->kode_tipe_karyawan;
        })->map(function ($item) {
            return $item->pluck('id_template_pph')->unique()->values();
        });
    }

    ## Key mapping template PPh dari data karyawan saat ini
    private function mapping_template_pph_key($biodata)
    {
        $detail_perusahaan = $biodata->riwayat_detail_perusahaan->detail_perusahaan ?? null;

        return ($detail_perusahaan->kode_perusahaan ?? '') . '|' . ($detail_perusahaan->kode_lokasi ?? '') . '|' . ($biodata->riwayat_tipe_karyawan->kode_tipe_karyawan ?? '');
    }

    public function get_employee_kpp(Request $request)
    {
        $input = $request->all();

        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $trn_kpp_table = (new TrnKPPModel())->getTable();

        $data = BiodataModel::with([
            ## KPP yang berlaku sampai tanggal $date
            'trn_kpp' => function ($query) use ($date) {
                $query->with('kpp')->where('tanggal_awal', '<=', $date)->orderBy('tanggal_awal', 'desc')->orderBy('id', 'desc');
            },
            'riwayat_tingkat_jabatan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where(function ($query) use ($date) {
            $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00')->orWhere('tanggal_resign', '>=', $date);
        })->when(isset($input['text']), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
            });
        })->when(isset($input['kode_kpp']), function ($query) use ($input, $date, $trn_kpp_table) {
            ## Hanya cek KPP yang sedang berlaku, bukan riwayat sebelumnya
            $query->whereHas('trn_kpp', function ($query) use ($input, $date, $trn_kpp_table) {
                $query->where('kode_kpp', $input['kode_kpp'])
                    ->whereRaw(
                        'id = (SELECT t.id FROM ' . $trn_kpp_table . ' t WHERE t.nik = ' . $trn_kpp_table . '.nik AND t.tanggal_awal <= ? ORDER BY t.tanggal_awal DESC, t.id DESC LIMIT 1)',
                        [$date]
                    );
            });
        })->orderBy('nik')->paginate($input['limit'] ?? 10);

        $mapping_kpp = $this->mapping_kpp();

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($mapping_kpp) {
                $trn_kpp = $item->trn_kpp;
                $mapping = $mapping_kpp->get($this->mapping_kpp_key($item), collect());

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "kode_perusahaan" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_perusahaan ?? null,
                    "kode_lokasi_payroll" => $item->riwayat_detail_perusahaan->detail_perusahaan->kode_lokasi ?? null,
                    "kode_tingkat_jabatan" => $item->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? null,
                    "id_trn_kpp" => $trn_kpp->id ?? null,
                    "kode_kpp" => $trn_kpp->kode_kpp ?? null,
                    "nama_kpp" => $trn_kpp->kpp->nama ?? null,
                    "tanggal_awal" => $trn_kpp->tanggal_awal ?? null,
                    "kode_kpp_mapping" => $mapping->first(),
                    "sesuai_mapping" => isset($trn_kpp) && $mapping->contains($trn_kpp->kode_kpp)
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function update_employee_kpp(Request $request)
    {
        // the user, 12-12-2026: the KPP changes only through a PCN, a New Employee or the KPP mapping
        return $this->jsonFalse(['message' => 'The KPP changes only through a PCN, a New Employee or the KPP mapping.']);

        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_kpp = $input['kode_kpp'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        if ($kode_kpp === '') {
            $res['message'] = 'KPP is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnKPPModel::where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Employee KPP not found';
            return $this->jsonFalse($res);
        }

        if (!KPPModel::where('kode', $kode_kpp)->where('aktif', 1)->exists()) {
            $res['message'] = 'KPP not found';
            return $this->jsonFalse($res);
        }

        if ($model->kode_kpp == $kode_kpp) {
            $res['message'] = 'KPP is the same as the current one';
            return $this->jsonFalse($res);
        }

        ## KPP sudah dipakai di payroll yang diposting sejak tanggal_awal, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $model->nik)->whereNotNull('tanggal_posting')->where('tanggal_periode', '>=', $model->tanggal_awal)->exists()) {
            $res['message'] = 'KPP cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with([
            'riwayat_tingkat_jabatan',
            'riwayat_detail_perusahaan.detail_perusahaan'
        ])->where('nik', $model->nik)->first();

        $mapping = $this->mapping_kpp()->get($this->mapping_kpp_key($biodata), collect());

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        try {
            DB::beginTransaction();

            $model->kode_kpp = $kode_kpp;
            $model->updated_by = $nik;
            $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $model->save();

            ## KPP yang dipilih berbeda dari mapping mst_kpp_detail (perusahaan, lokasi payroll dan tingkat jabatan)
            if (!$mapping->contains($kode_kpp)) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping->first() ?? '-',
                    $kode_kpp,
                    $mapping->isEmpty() ? "Kode kpp has no matching mapping kpp" : "Kode kpp differs from mapping kpp"
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error($e);

            $res['message'] = 'Failed to update KPP';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'KPP updated successfully';
        return $this->jsonTrue($res);
    }

    ## Mapping KPP [kode_perusahaan|kode_lokasi|kode_tingkat_jabatan => kode kpp], sama seperti approve PCN di EmployeeController
    private function mapping_kpp()
    {
        return KPPDetailModel::where('aktif', 1)->whereHas('kpp', function ($query) {
            $query->where('aktif', 1);
        })->orderBy('id')->get()->groupBy(function ($item) {
            return $item->kode_perusahaan . '|' . $item->kode_lokasi . '|' . $item->kode_tingkat_jabatan;
        })->map(function ($item) {
            return $item->pluck('kode_kpp')->unique()->values();
        });
    }

    ## Key mapping KPP dari data karyawan saat ini
    private function mapping_kpp_key($biodata)
    {
        $detail_perusahaan = $biodata->riwayat_detail_perusahaan->detail_perusahaan ?? null;

        return ($detail_perusahaan->kode_perusahaan ?? '') . '|' . ($detail_perusahaan->kode_lokasi ?? '') . '|' . ($biodata->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? '');
    }

    public function get_employee_ptkp(Request $request)
    {
        $input = $request->all();

        $date = isset($input['date']) ? Carbon::parse($input['date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        $trn_ptkp_table = (new TrnPTKPModel())->getTable();

        $data = BiodataModel::with([
            ## PTKP yang berlaku sampai tanggal $date, tanggal_awal kosong dianggap sudah berlaku
            'trn_ptkp_one' => function ($query) use ($date) {
                $query->with('tipe_ptkp')->where(function ($query) use ($date) {
                    $query->whereNull('tanggal_awal')->orWhere('tanggal_awal', '<=', $date);
                })->orderBy('tanggal_awal', 'desc')->orderBy('id', 'desc');
            },
            'status_pernikahan',
            'keluarga'
        ])->where(function ($query) use ($date) {
            $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00')->orWhere('tanggal_resign', '>=', $date);
        })->when(isset($input['text']), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
            });
        })->when(isset($input['kode_tipe_ptkp']), function ($query) use ($input, $date, $trn_ptkp_table) {
            ## Hanya cek PTKP yang sedang berlaku, bukan riwayat sebelumnya
            $query->whereHas('trn_ptkp_one', function ($query) use ($input, $date, $trn_ptkp_table) {
                $query->where('kode_tipe_ptkp', $input['kode_tipe_ptkp'])
                    ->whereRaw(
                        'id = (SELECT t.id FROM ' . $trn_ptkp_table . ' t WHERE t.nik = ' . $trn_ptkp_table . '.nik AND (t.tanggal_awal IS NULL OR t.tanggal_awal <= ?) ORDER BY t.tanggal_awal DESC, t.id DESC LIMIT 1)',
                        [$date]
                    );
            });
        })->orderBy('nik')->paginate($input['limit'] ?? 10);

        $kode_belum_nikah = StatusPernikahanModel::where('nama', 'Belum Nikah')->pluck('kode');

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($kode_belum_nikah) {
                $trn_ptkp = $item->trn_ptkp_one;
                $jumlah_tanggungan = $this->jumlah_tanggungan_ptkp($item, $kode_belum_nikah);
                $mapping = $this->mapping_ptkp($item, $jumlah_tanggungan);

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "status_pernikahan" => $item->status_pernikahan->nama ?? null,
                    "jumlah_tanggungan" => $jumlah_tanggungan,
                    "id_trn_ptkp" => $trn_ptkp->id ?? null,
                    "kode_tipe_ptkp" => $trn_ptkp->kode_tipe_ptkp ?? null,
                    "nama_tipe_ptkp" => $trn_ptkp->tipe_ptkp->nama ?? null,
                    "tanggal_awal" => $trn_ptkp->tanggal_awal ?? null,
                    "kode_tipe_ptkp_mapping" => $mapping,
                    "sesuai_mapping" => isset($trn_ptkp) && $trn_ptkp->kode_tipe_ptkp == $mapping
                ];
            })
        );

        $res['data'] = $data;
        return $this->jsonTrue($res);
    }

    public function update_employee_ptkp(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_tipe_ptkp = $input['kode_tipe_ptkp'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        if ($kode_tipe_ptkp === '') {
            $res['message'] = 'PTKP type is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnPTKPModel::where('id', $id)->first();

        if (!isset($model)) {
            $res['message'] = 'Employee PTKP not found';
            return $this->jsonFalse($res);
        }

        if (!TipePTKPModel::where('kode', $kode_tipe_ptkp)->exists()) {
            $res['message'] = 'PTKP type not found';
            return $this->jsonFalse($res);
        }

        if ($model->kode_tipe_ptkp == $kode_tipe_ptkp) {
            $res['message'] = 'PTKP type is the same as the current one';
            return $this->jsonFalse($res);
        }

        ## PTKP sudah dipakai di payroll yang diposting sejak tanggal_awal, tidak boleh diubah
        if (TrnGajiFinalModel::where('nik', $model->nik)->whereNotNull('tanggal_posting')->when(isset($model->tanggal_awal), function ($query) use ($model) {
            $query->where('tanggal_periode', '>=', $model->tanggal_awal);
        })->exists()) {
            $res['message'] = 'PTKP cannot be changed, payroll has been posted';
            return $this->jsonFalse($res);
        }

        $biodata = BiodataModel::with(['status_pernikahan', 'keluarga'])->where('nik', $model->nik)->first();

        $mapping = $this->mapping_ptkp($biodata, $this->jumlah_tanggungan_ptkp($biodata, StatusPernikahanModel::where('nama', 'Belum Nikah')->pluck('kode')));

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        try {
            DB::beginTransaction();

            $model->kode_tipe_ptkp = $kode_tipe_ptkp;
            $model->updated_by = $nik;
            $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $model->save();

            ## PTKP yang dipilih berbeda dari status pernikahan dan jumlah tanggungan karyawan
            if ($mapping != $kode_tipe_ptkp) {
                TrnCNBDiaryModel::insert_trn_cnb_diary(
                    $model->nik,
                    class_basename($model),
                    $mapping ?? '-',
                    $kode_tipe_ptkp,
                    isset($mapping) ? "Kode ptkp differs from marital status and dependents" : "Kode ptkp has no marital status to compare"
                );
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error($e);

            $res['message'] = 'Failed to update PTKP';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'PTKP updated successfully';
        return $this->jsonTrue($res);
    }

    ## Jumlah tanggungan PTKP: anak yang masih hidup dan belum menikah, maksimal 3
    ## Orang tua tidak dihitung karena tidak ada data apakah ditanggung karyawan
    private function jumlah_tanggungan_ptkp($biodata, $kode_belum_nikah)
    {
        $jumlah = $biodata->keluarga->filter(function ($item) use ($kode_belum_nikah) {
            return $item->relasi == 'Anak' && $item->hidup == 1 && $kode_belum_nikah->contains($item->kode_status_pernikahan);
        })->count();

        return min($jumlah, 3);
    }

    ## PTKP seharusnya dari status pernikahan karyawan, K kalau Nikah selain itu TK, ditambah jumlah tanggungan, contoh K/2
    ## Null kalau karyawan belum punya status pernikahan
    private function mapping_ptkp($biodata, $jumlah_tanggungan)
    {
        if (!isset($biodata->status_pernikahan)) {
            return null;
        }

        return ($biodata->status_pernikahan->nama == 'Nikah' ? 'K' : 'TK') . '/' . $jumlah_tanggungan;
    }

    ## Upah dari mst_kriteria_gaji sesuai data karyawan saat ini, sama seperti update salary di EmployeeController
    ## Hanya kriteria gaji yang periodenya berlaku pada $tanggal, null = hari ini
    private function salary_criteria(?BiodataModel $biodata, ?string $tanggal): Collection
    {
        $kode_komponen_gaji = KriteriaGajiModel::where('aktif', 1)->pluck('kode_komponen_gaji')->unique()->toArray();

        return collect(KriteriaGajiModel::upah_by_kriteria($kode_komponen_gaji, [
            "kode_tingkat_jabatan" => $biodata->riwayat_tingkat_jabatan->kode_tingkat_jabatan ?? null,
            "kode_lokasi_fisik" => $biodata->riwayat_posisi->trn_posisi->trn_department->kode_lokasi ?? null,
            "kode_lokasi_payroll" => $biodata->riwayat_detail_perusahaan->detail_perusahaan->kode_lokasi ?? null,
            "kode_tipe_karyawan" => $biodata->riwayat_tipe_karyawan->kode_tipe_karyawan ?? null,
        ], $tanggal));
    }

    
}

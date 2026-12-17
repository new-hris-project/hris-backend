<?php

namespace App\Http\Controllers;

use App\Models\ActivityModel;
use App\Models\Compat\AgamaModel;
use App\Models\Compat\BiodataModel;
use App\Models\ExpenseModel;
use App\Models\Compat\GroupTingkatJabatanModel;
use App\Models\HotelModel;
use App\Models\KelasKamarModel;
use App\Models\Compat\KotaModel;
use App\Models\Compat\LokasiModel;
use App\Models\MedicalPlafonModel;
use App\Models\MedicalTypeModel;
use App\Models\MstDinasKelasMaskapaiModel;
use App\Models\MstDinasMediaModel;
use App\Models\MstDinasMetodePembayaranModel;
use App\Models\MstDinasRequestTypeModel;
use App\Models\MstDinasRoomTypeModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\MstDinasTripTypeModel;
use App\Models\MstHotelRoomTypeModel;
use App\Models\MstHotelStarsModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportLocationTypeModel;
use App\Models\MstTransportOperatorModel;
use App\Models\MstTransportTypeModel;
use App\Models\SaldoMedicalModel;
use App\Models\ShiftDetailModel;
use App\Models\ShiftModel;
use App\Models\Compat\StatusPernikahanModel;
use App\Models\TemplateMedicalAssignmentModel;
use App\Models\TemplateMedicalDetailModel;
use App\Models\TemplateMedicalExpenseModel;
use App\Models\TemplateMedicalKaryawanModel;
use App\Models\TemplateMedicalModel;
use App\Models\Compat\TingkatJabatanModel;
use App\Models\Compat\TipeKaryawanModel;
use App\Models\TrnIzinDetailModel;
use App\Models\TrnMedicalDetailModel;
use App\Models\TrnMedicalModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ESSInputController extends BaseController
{
    public function insert_ess_activity(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $kategori = $input['kategori'] ?? '';
        $jekel = $input['jekel'] ?? 'P/L';
        $kode_agama = $input['kode_agama'] ?? '';

        if ($kode === '' || $kategori === '') {
            $res['message'] = 'Kode and kategori required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($kategori, ['cuti', 'izin', 'kehadiran', 'dinas'])) {
            $res['message'] = 'Kategori is invalid!';
            return $this->jsonFalse($res);
        }
        if (!in_array($jekel, ['P', 'L', 'P/L'])) {
            $res['message'] = 'Jekel is invalid!';
            return $this->jsonFalse($res);
        }
        if (ActivityModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        // empty = every religion (ESS LeaveController reads null as all); several are split by ';' as ESS reads them
        if ($kode_agama !== '' && $kode_agama !== null && AgamaModel::whereIn('kode', array_filter(explode(';', (string) $kode_agama)))->count() !== count(array_unique(array_filter(explode(';', (string) $kode_agama))))) {
            $res['message'] = 'Agama not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new ActivityModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->is_married = $input['is_married'] ?? 0;
        $model->is_plafon_cuti = $input['is_plafon_cuti'] ?? 0;
        $model->is_cuti_tidak_dibayar = $input['is_cuti_tidak_dibayar'] ?? 0;
        $model->is_claim_dinas = $input['is_claim_dinas'] ?? 0;
        $model->is_late = $input['is_late'] ?? 0;
        $model->is_present = $input['is_present'] ?? 0;

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Activity created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_activity(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $kategori = $input['kategori'] ?? '';
        $jekel = $input['jekel'] ?? 'P/L';
        $kode_agama = $input['kode_agama'] ?? '';

        if ($kode === '' || $kategori === '') {
            $res['message'] = 'Kode and kategori is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($kategori, ['cuti', 'izin', 'kehadiran', 'dinas'])) {
            $res['message'] = 'Kategori is invalid!';
            return $this->jsonFalse($res);
        }
        if (!in_array($jekel, ['P', 'L', 'P/L'])) {
            $res['message'] = 'Jekel is invalid!';
            return $this->jsonFalse($res);
        }
        // empty = every religion (ESS LeaveController reads null as all); several are split by ';' as ESS reads them
        if ($kode_agama !== '' && $kode_agama !== null && AgamaModel::whereIn('kode', array_filter(explode(';', (string) $kode_agama)))->count() !== count(array_unique(array_filter(explode(';', (string) $kode_agama))))) {
            $res['message'] = 'Kode agama not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = ActivityModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Activity not found';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->jekel = $jekel;
        $model->is_married = $input['is_married'] ?? 0;
        $model->is_plafon_cuti = $input['is_plafon_cuti'] ?? 0;
        $model->is_cuti_tidak_dibayar = $input['is_cuti_tidak_dibayar'] ?? 0;
        $model->is_claim_dinas = $input['is_claim_dinas'] ?? 0;
        $model->is_late = $input['is_late'] ?? 0;
        $model->is_present = $input['is_present'] ?? 0;

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Activity updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_ess_expense(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        // mst_expense stores kode_medical_type (mst_medical_type has no id column)
        $kode_medical_type = $input['kode_medical_type'] ?? '';

        if ($kode === '' || $kode_medical_type === '') {
            $res['message'] = 'Kode and kode medical type is required!';
            return $this->jsonFalse($res);
        }
        if (ExpenseModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!MedicalTypeModel::where('kode', $kode_medical_type)->exists()) {
            $res['message'] = 'Kode medical type not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new ExpenseModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Expense created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_expense(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        // mst_expense stores kode_medical_type (mst_medical_type has no id column)
        $kode_medical_type = $input['kode_medical_type'] ?? '';

        if ($kode === '' || $kode_medical_type === '') {
            $res['message'] = 'Kode and kode medical type is required!';
            return $this->jsonFalse($res);
        }
        if (!MedicalTypeModel::where('kode', $kode_medical_type)->exists()) {
            $res['message'] = 'Kode medical type not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = ExpenseModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Expense not found';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Expense updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_ess_hotel(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $kode_kota = $input['kode_kota'] ?? '';
        $from_job_level = $input['from_job_level'] ?? '';
        $to_job_level = $input['to_job_level'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }
        if (HotelModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!KotaModel::where('kode', $kode_kota)->exists()) {
            $res['message'] = 'Kode kota not found!';
            return $this->jsonFalse($res);
        }
        // Job levels are optional, both empty = the hotel is open to every job level.
        if ($from_job_level !== '' && !TingkatJabatanModel::where('kode', $from_job_level)->exists()) {
            $res['message'] = 'From job level not found!';
            return $this->jsonFalse($res);
        }
        if ($to_job_level !== '' && !TingkatJabatanModel::where('kode', $to_job_level)->exists()) {
            $res['message'] = 'To job level not found!';
            return $this->jsonFalse($res);
        }

        if ($error = $this->hotel_email_error($input)) {
            return $this->jsonFalse(['message' => $error]);
        }

        // room_types not sent = every active room type.
        $room_types = $input['room_types'] ?? MstDinasRoomTypeModel::where('active', 1)->pluck('kode')->all();
        if ($error = $this->hotel_stars_room_types_error($input['kode_hotel_stars'] ?? '', $room_types)) {
            $res['message'] = $error;
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $model = new HotelModel();

        unset($input['room_types']);
        foreach (['from_job_level', 'to_job_level', 'kode_hotel_stars'] as $column) {
            if (array_key_exists($column, $input) && $input[$column] === '') {
                $input[$column] = null;
            }
        }
        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = $now;
        $model->updated_at = $now;
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $connection = DB::connection('ess_master');
        try {
            $connection->beginTransaction();
            $model->save();
            $this->replace_hotel_room_types($kode, $room_types, $nik, $now);
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to save hotel';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Hotel created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_hotel(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $kode_kota = $input['kode_kota'] ?? '';
        $from_job_level = $input['from_job_level'] ?? '';
        $to_job_level = $input['to_job_level'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }
        if ($kode_kota !== '' && !KotaModel::where('kode', $kode_kota)->exists()) {
            $res['message'] = 'Kode kota not found!';
            return $this->jsonFalse($res);
        }
        if ($from_job_level !== '' && !TingkatJabatanModel::where('kode', $from_job_level)->exists()) {
            $res['message'] = 'From job level not found!';
            return $this->jsonFalse($res);
        }
        if ($to_job_level !== '' && !TingkatJabatanModel::where('kode', $to_job_level)->exists()) {
            $res['message'] = 'To job level not found!';
            return $this->jsonFalse($res);
        }

        if ($error = $this->hotel_email_error($input)) {
            return $this->jsonFalse(['message' => $error]);
        }

        // room_types not sent = the current ones stay.
        $room_types = $input['room_types'] ?? null;
        if ($error = $this->hotel_stars_room_types_error($input['kode_hotel_stars'] ?? '', $room_types ?? [])) {
            $res['message'] = $error;
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = HotelModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Hotel not found';
            return $this->jsonFalse($res);
        }

        unset($input['room_types']);
        foreach (['from_job_level', 'to_job_level', 'kode_hotel_stars'] as $column) {
            if (array_key_exists($column, $input) && $input[$column] === '') {
                $input[$column] = null;
            }
        }
        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $model->active = $input['active'] ?? 1;
        $model->updated_by = $nik;
        $model->updated_at = $now;

        $connection = DB::connection('ess_master');
        try {
            $connection->beginTransaction();
            $model->save();
            if ($room_types !== null) {
                $this->replace_hotel_room_types($kode, $room_types, $nik, $now);
            }
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to save hotel';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Hotel updated successfully';
        return $this->jsonTrue($res);
    }

    /** Email addresses the Guarantee Letter goes to, separated by commas. Optional. */
    private function hotel_email_error(array &$input): ?string
    {
        if (! array_key_exists('email', $input)) {
            return null;
        }
        $list = is_string($input['email']) || $input['email'] === null ? \App\Services\DinasGlService::addresses((string) $input['email']) : [''];
        foreach ($list as $address) {
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return 'Email is not valid!';
            }
        }
        $input['email'] = $list === [] ? null : implode(', ', $list);

        return mb_strlen((string) $input['email']) > 255 ? 'Email is too long!' : null;
    }

    private function hotel_stars_room_types_error($kode_hotel_stars, $room_types): ?string
    {
        if ($kode_hotel_stars !== '' && $kode_hotel_stars !== null && !MstHotelStarsModel::where('kode', $kode_hotel_stars)->exists()) {
            return 'Hotel stars not found!';
        }
        if (!is_array($room_types)) {
            return 'Room types must be a list!';
        }
        foreach ($room_types as $kode_room_type) {
            if (!MstDinasRoomTypeModel::where('kode', $kode_room_type)->exists()) {
                return 'Room type not found!';
            }
        }
        return null;
    }

    ## The room types a hotel offers are replaced as a whole (delete + insert), call it inside a transaction.
    private function replace_hotel_room_types($kode_hotel, array $room_types, $nik, $now): void
    {
        MstHotelRoomTypeModel::where('kode_hotel', $kode_hotel)->delete();
        MstHotelRoomTypeModel::insert(array_map(fn($kode_room_type) => [
            'kode_hotel' => $kode_hotel,
            'kode_room_type' => $kode_room_type,
            'created_at' => $now,
            'updated_at' => $now,
            'created_by' => $nik,
            'updated_by' => $nik,
        ], array_values(array_unique($room_types))));
    }

    public function insert_ess_kelas_kamar(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $rank = $input['rank'] ?? '';

        if ($kode === '' || $rank === '') {
            $res['message'] = 'Kode and rank is required!';
            return $this->jsonFalse($res);
        }
        if (KelasKamarModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (KelasKamarModel::where('rank', $rank)->exists()) {
            $res['message'] = 'Rank already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new KelasKamarModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Kelas kamar created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_kelas_kamar(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $rank = $input['rank'] ?? '';

        if ($kode === '' || $rank === '') {
            $res['message'] = 'Kode and rank is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = KelasKamarModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Kelas kamar not found';
            return $this->jsonFalse($res);
        }
        if (KelasKamarModel::where('rank', $rank)->where('kode', '!=', $kode)->exists()) {
            $res['message'] = 'Rank already exists!';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Kelas kamar updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_ess_medical_plafon(Request $request)
    {
        $input = $request->all();

        $kode_medical = $input['kode_medical'] ?? '';
        $level = $input['level'] ?? '';
        $plafon = $input['plafon'] ?? '';
        $plafon_proporsional = $input['plafon_proporsional'] ?? '';
        $start_date = $input['start_date'] ?? '';

        if ($kode_medical === '' || $level === '' || $plafon === '' || $plafon_proporsional === '' || $start_date === '') {
            $res['message'] = 'Kode medical, level, plafon, plafon proporsional, and start date is required!';
            return $this->jsonFalse($res);
        }
        if (!MedicalTypeModel::where('kode', $kode_medical)->exists()) {
            $res['message'] = 'Kode medical not found!';
            return $this->jsonFalse($res);
        }
        if (!GroupTingkatJabatanModel::where('kode', $level)->exists()) {
            $res['message'] = 'Level not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new MedicalPlafonModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Medical plafon created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_medical_plafon(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_medical = $input['kode_medical'] ?? '';
        $level = $input['level'] ?? '';
        $plafon = $input['plafon'] ?? '';
        $plafon_proporsional = $input['plafon_proporsional'] ?? '';
        $start_date = $input['start_date'] ?? '';

        if ($id === '' || $kode_medical === '' || $level === '' || $plafon === '' || $plafon_proporsional === '' || $start_date === '') {
            $res['message'] = 'ID, kode medical, level, plafon, plafon proporsional, and start date is required!';
            return $this->jsonFalse($res);
        }
        if (!MedicalTypeModel::where('kode', $kode_medical)->exists()) {
            $res['message'] = 'Kode medical not found!';
            return $this->jsonFalse($res);
        }
        if (!GroupTingkatJabatanModel::where('kode', $level)->exists()) {
            $res['message'] = 'Level not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = MedicalPlafonModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Medical plafon not found';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Medical plafon updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_ess_medical_type(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $kode_format = $input['kode_format'] ?? '';
        $gender = $input['gender'] ?? 'P/L';

        if ($kode === '' || $kode_format === '') {
            $res['message'] = 'Kode and kode format is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($gender, ['P', 'L', 'P/L'])) {
            $res['message'] = 'Gender is invalid!';
            return $this->jsonFalse($res);
        }
        if (MedicalTypeModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new MedicalTypeModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->gender = $gender;
        $model->is_married = $input['is_married'] ?? 0;
        $model->is_propotional = $input['is_propotional'] ?? 0;
        $model->is_child = $input['is_child'] ?? 3;
        $model->is_spouse = $input['is_spouse'] ?? 0;
        $model->is_trn_plafon = $input['is_trn_plafon'] ?? 0;
        $model->limit_by_lifetime = $input['limit_by_lifetime'] ?? 0;
        $model->is_waiting = $input['is_waiting'] ?? 0;
        $model->is_many = $input['is_many'] ?? 0;

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Medical type created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_medical_type(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $kode_format = $input['kode_format'] ?? '';
        $gender = $input['gender'] ?? 'P/L';

        if ($kode === '' || $kode_format === '') {
            $res['message'] = 'Kode and kode format is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($gender, ['P', 'L', 'P/L'])) {
            $res['message'] = 'Gender is invalid!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = MedicalTypeModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Medical type not found';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->gender = $gender;
        $model->is_married = $input['is_married'] ?? 0;
        $model->is_propotional = $input['is_propotional'] ?? 0;
        $model->is_child = $input['is_child'] ?? 3;
        $model->is_spouse = $input['is_spouse'] ?? 0;
        $model->is_trn_plafon = $input['is_trn_plafon'] ?? 0;
        $model->limit_by_lifetime = $input['limit_by_lifetime'] ?? 0;
        $model->is_waiting = $input['is_waiting'] ?? 0;
        $model->is_many = $input['is_many'] ?? 0;

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Medical type updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_ess_shift(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        if (ShiftModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        if (!LokasiModel::where('kode', $kode_lokasi)->exists()) {
            $res['message'] = 'Kode lokasi not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new ShiftModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Shift created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_shift(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        if (!LokasiModel::where('kode', $kode_lokasi)->exists()) {
            $res['message'] = 'Kode lokasi not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = ShiftModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Shift not found';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Shift updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_ess_shift_detail(Request $request)
    {
        $input = $request->all();

        $kode_shift = $input['kode_shift'] ?? '';
        $hari = $input['hari'] ?? '';

        if ($kode_shift === '' || $hari === '') {
            $res['message'] = 'Kode shift and hari is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($hari, ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'])) {
            $res['message'] = 'Hari is invalid!';
            return $this->jsonFalse($res);
        }
        if (!ShiftModel::where('kode', $kode_shift)->exists()) {
            $res['message'] = 'Kode shift not found!';
            return $this->jsonFalse($res);
        }
        if (ShiftDetailModel::where('kode_shift', $kode_shift)->where('hari', $hari)->exists()) {
            $res['message'] = 'Shift detail for this day already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new ShiftDetailModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->hari = $hari;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Shift detail created successfully';
        return $this->jsonTrue($res);
    }

    public function update_ess_shift_detail(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_shift = $input['kode_shift'] ?? '';
        $hari = $input['hari'] ?? '';

        if ($id === '' || $kode_shift === '' || $hari === '') {
            $res['message'] = 'ID, kode shift, and hari is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($hari, ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'])) {
            $res['message'] = 'Hari is invalid!';
            return $this->jsonFalse($res);
        }
        if (!ShiftModel::where('kode', $kode_shift)->exists()) {
            $res['message'] = 'Kode shift not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = ShiftDetailModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Shift detail not found';
            return $this->jsonFalse($res);
        }
        if (ShiftDetailModel::where('kode_shift', $kode_shift)->where('hari', $hari)->where('id', '!=', $id)->exists()) {
            $res['message'] = 'Shift detail for this day already exists!';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->hari = $hari;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Shift detail updated successfully';
        return $this->jsonTrue($res);
    }

    ## Create a medical template, or save a new version of it (tanggal_efektif must be 1 Jan)
    ## Payload: kode, nama, tanggal_efektif, masa_berlaku_tahun, regenerate_pcn, regenerate_keluarga,
    ## assignment {lokasi, jenis_kelamin, status_pernikahan, grup_tingkat_jabatan, tipe_karyawan, kewarganegaraan (optional, WNI/WNA): [nilai or *]}, karyawan [nik],
    ## detail [{kode_medical, formula, max_amount, ..., expense [{kode_expense, max_amount, tipe_cap}]}]
    ## A version with the same tanggal_efektif is replaced while it has no balance yet, otherwise a later tanggal_efektif is needed
    public function save_ess_medical_template(Request $request)
    {
        $input = $request->all();

        $template = $this->validasi_template_medical($input, $error);
        if (!empty($error)) {
            $res['message'] = 'Medical template is not valid';
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $versi_lama = TemplateMedicalModel::where('kode', $template['kode'])->orderByDesc('tanggal_efektif')->get(['id', 'kode', 'tanggal_efektif', 'aktif']);
        $aktif = $versi_lama->isEmpty() ? 1 : $versi_lama->first()->aktif;

        ## the same tanggal_efektif replaces that version, also when it has balances: they are re-generated after saving
        $versi_sama = $versi_lama->firstWhere('tanggal_efektif', $template['tanggal_efektif']);

        ## an inactive kode is checked again when it is activated
        if ($aktif) {
            $tahun = (int)substr($template['tanggal_efektif'], 0, 4);

            $overlap = TemplateMedicalModel::overlap_template($template['assignment'], $template['kode'], $tahun);
            if (!empty($overlap)) {
                $res['message'] = 'Template overlaps with: ' . implode(', ', $overlap);
                return $this->jsonFalse($res);
            }

            $konflik = TemplateMedicalModel::nik_konflik($template['karyawan'], $template['kode'], $tahun);
            if (!empty($konflik)) {
                $res['message'] = 'Employee is already assigned to another template: ' . implode(', ', array_map(function ($nik, $kode) {
                    return $nik . ' (' . $kode . ')';
                }, array_keys($konflik), $konflik));
                return $this->jsonFalse($res);
            }
        }

        $nik = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $connection = DB::connection('ess_master');
        try {
            $connection->beginTransaction();

            if (isset($versi_sama)) {
                $model = TemplateMedicalModel::where('id', $versi_sama->id)->first();
                ## lines are updated in place per medical type so balances and claims keep their id_template_medical_detail
                $detail_lama = TemplateMedicalDetailModel::where('id_template_medical', $model->id)->get()->keyBy('kode_medical');
                TemplateMedicalExpenseModel::whereIn('id_template_medical_detail', $detail_lama->pluck('id')->all())->delete();
                TemplateMedicalAssignmentModel::where('id_template_medical', $model->id)->delete();
                TemplateMedicalKaryawanModel::where('id_template_medical', $model->id)->delete();
            } else {
                $detail_lama = collect();
                $model = new TemplateMedicalModel();
                $model->kode = $template['kode'];
                $model->tanggal_efektif = $template['tanggal_efektif'];
                $model->aktif = $aktif;
                $model->created_at = $now;
                $model->created_by = $nik;
            }

            $model->nama = $template['nama'];
            $model->masa_berlaku_tahun = $template['masa_berlaku_tahun'];
            $model->regenerate_pcn = $template['regenerate_pcn'];
            $model->regenerate_keluarga = $template['regenerate_keluarga'];
            $model->updated_at = $now;
            $model->updated_by = $nik;
            $model->save();

            $audit = ['created_at' => $now, 'created_by' => $nik, 'updated_at' => $now, 'updated_by' => $nik];

            $assignment = [];
            foreach ($template['assignment'] as $field => $nilai) {
                foreach ($nilai as $item) {
                    $assignment[] = ['id_template_medical' => $model->id, 'field' => $field, 'nilai' => $item] + $audit;
                }
            }
            TemplateMedicalAssignmentModel::insert($assignment);

            $karyawan = [];
            foreach ($template['karyawan'] as $item) {
                $karyawan[] = ['id_template_medical' => $model->id, 'nik' => $item] + $audit;
            }
            foreach (array_chunk($karyawan, 500) as $chunk) {
                TemplateMedicalKaryawanModel::insert($chunk);
            }

            ## detail is saved one by one for its id (an existing line of the same medical type keeps its id), expenses of every line are inserted at once
            $expense = [];
            $kode_dipakai = [];
            foreach ($template['detail'] as $row) {
                $detail = $detail_lama[$row['kolom']['kode_medical']] ?? null;
                if (!isset($detail)) {
                    $detail = new TemplateMedicalDetailModel();
                    $detail->created_at = $now;
                    $detail->created_by = $nik;
                }
                $kode_dipakai[$row['kolom']['kode_medical']] = true;
                foreach ($row['kolom'] as $key => $value) {
                    $detail->{$key} = $value;
                }
                $detail->id_template_medical = $model->id;
                $detail->updated_at = $now;
                $detail->updated_by = $nik;
                $detail->save();

                foreach ($row['expense'] as $item) {
                    $expense[] = ['id_template_medical_detail' => $detail->id] + $item + $audit;
                }
            }
            if (!empty($expense)) {
                TemplateMedicalExpenseModel::insert($expense);
            }

            ## lines of medical types the template no longer covers
            $id_dihapus = $detail_lama->filter(function ($item) use ($kode_dipakai) {
                return !isset($kode_dipakai[$item->kode_medical]);
            })->pluck('id')->all();
            if (!empty($id_dihapus)) {
                TemplateMedicalDetailModel::whereIn('id', $id_dihapus)->delete();
            }

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to save medical template';
            return $this->jsonFalse($res);
        }

        $res['message'] = $versi_lama->isEmpty() ? 'Medical template created successfully' : 'Medical template updated successfully';
        $res['id'] = $model->id;

        ## the version in force changed: balances are re-generated at once, old ones end yesterday and new ones start today
        if ($aktif) {
            $regenerate = TemplateMedicalModel::regenerate_template($template['kode'], $model->id, $nik, 'template:' . $model->id);
            if ($regenerate['jalan']) {
                $res['regenerate'] = [
                    'regenerated' => $regenerate['regenerated'],
                    'skipped' => $regenerate['skipped'],
                    'failed' => $regenerate['failed'],
                ];
                $res['message'] .= '. Medical balance re-generated for ' . count($regenerate['regenerated']) . ' employee(s)'
                    . (empty($regenerate['failed']) ? '' : ', ' . count($regenerate['failed']) . ' failed');
            }
        }

        return $this->jsonTrue($res);
    }

    ## Preview of a template payload before it is saved, nothing is written
    ## Returns the validation errors, overlapping templates, NIK conflicts, and every matched employee with the balances they would get
    ## Balances are calculated as generate would on the period start (or today when the period has started)
    public function ess_medical_template_return(Request $request)
    {
        $input = $request->all();

        $template = $this->validasi_template_medical($input, $error);

        $res['error'] = $error;
        $res['overlap'] = [];
        $res['nik_konflik'] = [];
        $res['karyawan'] = [];
        $res['total_karyawan'] = 0;

        ## matching and amounts need a valid header, assignment and detail
        if (!empty($error)) {
            $res['message'] = 'Medical template is not valid';
            return $this->jsonTrue($res);
        }

        $tahun = (int)substr($template['tanggal_efektif'], 0, 4);
        $res['overlap'] = TemplateMedicalModel::overlap_template($template['assignment'], $template['kode'], $tahun);
        $res['nik_konflik'] = TemplateMedicalModel::nik_konflik($template['karyawan'], $template['kode'], $tahun);

        $periode = [
            'mulai' => $template['tanggal_efektif'],
            'akhir' => ($tahun + $template['masa_berlaku_tahun'] - 1) . '-12-31',
        ];
        $tanggal_run = min(max(Carbon::today()->format('Y-m-d'), $periode['mulai']), $periode['akhir']);

        ## the unsaved template as a model, so the balance calculation is the same one generate uses
        $versi = new TemplateMedicalModel();
        $versi->id = null;
        $versi->kode = $template['kode'];
        $versi->masa_berlaku_tahun = $template['masa_berlaku_tahun'];
        $detail = collect();
        foreach ($template['detail'] as $row) {
            $item = new TemplateMedicalDetailModel();
            foreach ($row['kolom'] as $key => $value) {
                $item->{$key} = $value;
            }
            $item->id = null;
            $detail->push($item);
        }
        $versi->setRelation('detail', $detail);

        $field = TemplateMedicalModel::field_index_input($template['assignment']);
        $nik_list = array_fill_keys($template['karyawan'], true);
        $data = TemplateMedicalModel::data_karyawan(null, $tanggal_run);

        foreach ($data['karyawan'] as $karyawan) {
            $atribut = TemplateMedicalModel::atribut_karyawan($karyawan);

            if (isset($nik_list[$karyawan->nik])) {
                $melalui = 'nik';
            } else if (TemplateMedicalModel::field_match($field, $atribut)) {
                $melalui = 'assignment';
            } else {
                continue;
            }

            $skip = [];
            $saldo = TemplateMedicalModel::saldo_karyawan($versi, $karyawan, $atribut, $data, $periode, $tanggal_run, $skip);

            $res['karyawan'][] = [
                'nik' => $karyawan->nik,
                'nama' => $karyawan->nama,
                'melalui' => $melalui,
                'atribut' => $atribut,
                'saldo' => array_map(function ($row) {
                    return [
                        'kode_medical' => $row['kode_medical'],
                        'id_keluarga' => $row['id_keluarga'],
                        'amount' => $row['amount'],
                        'start_date' => $row['start_date'],
                        'exp_date' => $row['exp_date'],
                    ];
                }, $saldo),
                'skipped' => array_map(function ($row) {
                    return ['kode_medical' => $row['kode_medical'], 'reason' => $row['reason']];
                }, $skip),
            ];
        }

        $res['total_karyawan'] = count($res['karyawan']);
        $res['message'] = 'Medical template preview';
        return $this->jsonTrue($res);
    }

    ## Activate or deactivate a medical template, aktif is per kode so every version changes
    ## Activating checks the overlap and NIK assignment of the latest version again
    public function update_ess_medical_template_status(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $aktif = $input['aktif'] ?? '';

        if ($kode === '' || $aktif === '') {
            $res['message'] = 'Kode and aktif is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array((string)$aktif, ['0', '1'])) {
            $res['message'] = 'Aktif is invalid!';
            return $this->jsonFalse($res);
        }

        $versi = TemplateMedicalModel::with(['assignment', 'karyawan'])->where('kode', $kode)->orderByDesc('tanggal_efektif')->first();
        if (!$versi) {
            $res['message'] = 'Medical template not found';
            return $this->jsonFalse($res);
        }

        if ((string)$aktif === '1') {
            $tahun = (int)substr($versi->tanggal_efektif, 0, 4);

            $assignment = [];
            foreach ($versi->assignment as $item) {
                $assignment[$item->field][] = $item->nilai;
            }

            $overlap = TemplateMedicalModel::overlap_template($assignment, $kode, $tahun);
            if (!empty($overlap)) {
                $res['message'] = 'Template overlaps with: ' . implode(', ', $overlap);
                return $this->jsonFalse($res);
            }

            $konflik = TemplateMedicalModel::nik_konflik($versi->karyawan->pluck('nik')->all(), $kode, $tahun);
            if (!empty($konflik)) {
                $res['message'] = 'Employee is already assigned to another template: ' . implode(', ', array_map(function ($nik, $kode) {
                    return $nik . ' (' . $kode . ')';
                }, array_keys($konflik), $konflik));
                return $this->jsonFalse($res);
            }
        }

        $nik = $this->getNik($request->bearerToken());

        TemplateMedicalModel::where('kode', $kode)->update([
            'aktif' => (int)$aktif,
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            'updated_by' => $nik,
        ]);

        $res['message'] = 'Medical template updated successfully';
        return $this->jsonTrue($res);
    }

    ## Assigns NIKs to a medical template from 1 Jan of this year: added to the version in force and every later version
    ## A NIK on another active template's list is rejected. Balances already generated are not changed
    public function insert_ess_medical_template_assignment(Request $request)
    {
        $input = $request->all();

        $kode = trim((string)($input['kode'] ?? ''));
        $nik = $this->daftar_nik($input['nik'] ?? []);

        if ($kode === '' || empty($nik)) {
            $res['message'] = 'Kode and nik is required!';
            return $this->jsonFalse($res);
        }

        $tahun = Carbon::now()->year;
        $versi = TemplateMedicalModel::versi_assignment($kode, $tahun);
        if ($versi->isEmpty()) {
            $res['message'] = 'Medical template not found';
            return $this->jsonFalse($res);
        }

        $ada = BiodataModel::whereIn('nik', $nik)->pluck('nik')->map(function ($item) {
            return (string)$item;
        })->all();
        $salah = array_diff($nik, $ada);
        if (!empty($salah)) {
            $res['message'] = 'Nik not found: ' . implode(', ', $salah);
            return $this->jsonFalse($res);
        }

        if ($versi->first()->aktif) {
            $konflik = TemplateMedicalModel::nik_konflik($nik, $kode, $tahun);
            if (!empty($konflik)) {
                $res['message'] = 'Employee is already assigned to another template: ' . implode(', ', array_map(function ($nik, $kode) {
                    return $nik . ' (' . $kode . ')';
                }, array_keys($konflik), $konflik));
                return $this->jsonFalse($res);
            }
        }

        $sudah = TemplateMedicalKaryawanModel::whereIn('id_template_medical', $versi->pluck('id')->all())->whereIn('nik', $nik)
            ->get(['id_template_medical', 'nik'])
            ->map(function ($item) {
                return $item->id_template_medical . '|' . $item->nik;
            })->flip()->all();

        $by = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $baru = [];
        foreach ($versi as $item) {
            foreach ($nik as $row) {
                if (!isset($sudah[$item->id . '|' . $row])) {
                    $baru[] = ['id_template_medical' => $item->id, 'nik' => $row, 'created_at' => $now, 'created_by' => $by, 'updated_at' => $now, 'updated_by' => $by];
                }
            }
        }

        if (empty($baru)) {
            $res['message'] = 'Employee is already assigned to this template';
            return $this->jsonFalse($res);
        }

        foreach (array_chunk($baru, 500) as $chunk) {
            TemplateMedicalKaryawanModel::insert($chunk);
        }

        $res['message'] = 'Employee assigned successfully';
        return $this->jsonTrue($res);
    }

    ## Assigns every active employee whose 6 values match the latest version of a template, like insert_ess_medical_template_assignment
    ## NIKs already on another active template's list are skipped and returned in `dilewati`
    public function generate_ess_medical_template_assignment(Request $request)
    {
        $input = $request->all();

        $kode = trim((string)($input['kode'] ?? ''));
        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $tahun = Carbon::now()->year;
        $versi = TemplateMedicalModel::versi_assignment($kode, $tahun);
        if ($versi->isEmpty()) {
            $res['message'] = 'Medical template not found';
            return $this->jsonFalse($res);
        }

        $acuan = TemplateMedicalModel::with('assignment')->where('id', $versi->first()->id)->first();
        $nik = TemplateMedicalModel::nik_cocok($acuan, Carbon::today()->format('Y-m-d'));
        $konflik = TemplateMedicalModel::nik_konflik($nik, $kode, $tahun);

        $sudah = TemplateMedicalKaryawanModel::whereIn('id_template_medical', $versi->pluck('id')->all())->whereIn('nik', $nik)
            ->get(['id_template_medical', 'nik'])
            ->map(function ($item) {
                return $item->id_template_medical . '|' . $item->nik;
            })->flip()->all();

        $by = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $baru = [];
        $nik_baru = [];
        foreach ($nik as $row) {
            if (isset($konflik[$row])) {
                continue;
            }
            foreach ($versi as $item) {
                if (!isset($sudah[$item->id . '|' . $row])) {
                    $baru[] = ['id_template_medical' => $item->id, 'nik' => $row, 'created_at' => $now, 'created_by' => $by, 'updated_at' => $now, 'updated_by' => $by];
                    $nik_baru[$row] = true;
                }
            }
        }

        foreach (array_chunk($baru, 500) as $chunk) {
            TemplateMedicalKaryawanModel::insert($chunk);
        }

        $res['total_cocok'] = count($nik);
        $res['ditambahkan'] = count($nik_baru);
        $res['sudah_ada'] = count($nik) - count($nik_baru) - count($konflik);
        $res['dilewati'] = array_map(function ($nik, $kode) {
            return ['nik' => (string)$nik, 'kode' => $kode];
        }, array_keys($konflik), $konflik);
        $res['message'] = count($nik_baru) . ' employee(s) assigned, ' . $res['sudah_ada'] . ' already assigned, ' . count($konflik) . ' skipped (on another template)';
        return $this->jsonTrue($res);
    }

    ## Removes NIKs from a medical template: from the version in force this year and every later version
    public function delete_ess_medical_template_assignment(Request $request)
    {
        $input = $request->all();

        $kode = trim((string)($input['kode'] ?? ''));
        $nik = $this->daftar_nik($input['nik'] ?? []);

        if ($kode === '' || empty($nik)) {
            $res['message'] = 'Kode and nik is required!';
            return $this->jsonFalse($res);
        }

        $versi = TemplateMedicalModel::versi_assignment($kode, Carbon::now()->year);
        if ($versi->isEmpty()) {
            $res['message'] = 'Medical template not found';
            return $this->jsonFalse($res);
        }

        $hapus = TemplateMedicalKaryawanModel::whereIn('id_template_medical', $versi->pluck('id')->all())->whereIn('nik', $nik)->delete();
        if ($hapus === 0) {
            $res['message'] = 'Employee is not assigned to this template';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Employee removed successfully';
        return $this->jsonTrue($res);
    }

    ## Unique trimmed NIKs of a string or an array
    private function daftar_nik($nik)
    {
        return array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array)$nik)), function ($item) {
            return $item !== '';
        })));
    }

    ## NIK list of the latest version of $kode, used when a template payload has no karyawan key
    private function nik_template($kode)
    {
        $versi = TemplateMedicalModel::where('kode', $kode)->orderByDesc('tanggal_efektif')->first(['id']);
        if (!$versi) {
            return [];
        }
        return TemplateMedicalKaryawanModel::where('id_template_medical', $versi->id)->pluck('nik')->map(function ($item) {
            return (string)$item;
        })->all();
    }

    ## Validates and normalises a medical template payload, every problem is added to $error
    ## Master values are checked with one query per master, not one per value
    private function validasi_template_medical($input, &$error)
    {
        $error = [];

        $kode = trim((string)($input['kode'] ?? ''));
        $nama = trim((string)($input['nama'] ?? ''));
        $tanggal_efektif = $input['tanggal_efektif'] ?? '';
        $masa_berlaku_tahun = $input['masa_berlaku_tahun'] ?? 1;
        $regenerate_pcn = $input['regenerate_pcn'] ?? 0;
        $regenerate_keluarga = $input['regenerate_keluarga'] ?? 0;

        if ($kode === '' || $nama === '' || $tanggal_efektif === '') {
            $error[] = 'Kode, nama, and tanggal efektif is required!';
        }
        if (mb_strlen($kode) > 10) {
            $error[] = 'Kode must not be more than 10 characters';
        }
        if (mb_strlen($nama) > 100) {
            $error[] = 'Nama must not be more than 100 characters';
        }
        if ($tanggal_efektif !== '' && !preg_match('/^\d{4}-01-01$/', (string)$tanggal_efektif)) {
            $error[] = 'Tanggal efektif must be 1 January (YYYY-01-01)';
        }
        if (!$this->bilangan_bulat($masa_berlaku_tahun, 1)) {
            $error[] = 'Masa berlaku tahun must be a whole number of at least 1';
        }
        if (!in_array((string)$regenerate_pcn, ['0', '1'])) {
            $error[] = 'Regenerate PCN is invalid!';
        }
        if (!in_array((string)$regenerate_keluarga, ['0', '1'])) {
            $error[] = 'Regenerate keluarga is invalid!';
        }

        ## assignment: every field needs at least one value, * = every value
        $master = [
            'lokasi' => [LokasiModel::class, 'Lokasi'],
            'status_pernikahan' => [StatusPernikahanModel::class, 'Status pernikahan'],
            'grup_tingkat_jabatan' => [GroupTingkatJabatanModel::class, 'Grup tingkat jabatan'],
            'tipe_karyawan' => [TipeKaryawanModel::class, 'Tipe karyawan'],
        ];
        $assignment = [];
        foreach (TemplateMedicalModel::$fields as $field) {
            $nilai = $input['assignment'][$field] ?? [];
            $nilai = array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array)$nilai)), function ($item) {
                return $item !== '';
            })));

            if (empty($nilai) && in_array($field, TemplateMedicalModel::$fields_opsional)) {
                $assignment[$field] = ['*'];
                continue;
            }
            if (empty($nilai)) {
                $error[] = 'Assignment ' . str_replace('_', ' ', $field) . ' is required!';
                continue;
            }
            if (in_array('*', $nilai)) {
                $assignment[$field] = ['*'];
                continue;
            }

            if ($field === 'jenis_kelamin') {
                $salah = array_diff($nilai, ['L', 'P']);
            } elseif ($field === 'kewarganegaraan') {
                $salah = array_diff($nilai, array_keys(TemplateMedicalModel::$kewarganegaraan));
            } else {
                $ada = $master[$field][0]::whereIn('kode', $nilai)->pluck('kode')->all();
                $salah = array_diff($nilai, $ada);
            }
            if (!empty($salah)) {
                $label = ['jenis_kelamin' => 'Jenis kelamin', 'kewarganegaraan' => 'Kewarganegaraan'][$field] ?? $master[$field][1];
                $error[] = $label . ' not found: ' . implode(', ', $salah);
            }
            $assignment[$field] = $nilai;
        }

        ## NIK assignment, managed in ess_medical_template_assignment: without a karyawan key the NIK list of the latest version is kept
        $karyawan = array_key_exists('karyawan', $input)
            ? $this->daftar_nik($input['karyawan'] ?? [])
            : ($kode === '' ? [] : $this->nik_template($kode));
        if (!empty($karyawan) && array_key_exists('karyawan', $input)) {
            $ada = BiodataModel::whereIn('nik', $karyawan)->pluck('nik')->map(function ($item) {
                return (string)$item;
            })->all();
            $salah = array_diff($karyawan, $ada);
            if (!empty($salah)) {
                $error[] = 'Nik not found: ' . implode(', ', $salah);
            }
        }

        ## detail lines
        $detail_input = $input['detail'] ?? [];
        if (!is_array($detail_input) || count($detail_input) === 0) {
            $error[] = 'Detail is required!';
            $detail_input = [];
        }

        $kode_medical = [];
        $kode_expense = [];
        foreach ($detail_input as $row) {
            if (isset($row['kode_medical'])) {
                $kode_medical[] = (string)$row['kode_medical'];
            }
            foreach ((array)($row['expense'] ?? []) as $item) {
                if (isset($item['kode_expense'])) {
                    $kode_expense[] = (string)$item['kode_expense'];
                }
            }
        }
        $medical_type = MedicalTypeModel::whereIn('kode', array_unique($kode_medical))->get(['kode', 'medical_type', 'is_many', 'is_propotional'])->keyBy('kode');
        $tipe_karyawan = TipeKaryawanModel::pluck('kode')->map(function ($kode) {
            return (string)$kode;
        })->all();
        $expense_type = ExpenseModel::whereIn('kode', array_unique($kode_expense))->pluck('kode_medical_type', 'kode')->all();

        $detail = [];
        $kode_dipakai = [];
        foreach (array_values($detail_input) as $i => $row) {
            $baris = 'Detail ' . ($i + 1) . ': ';
            $kode_med = (string)($row['kode_medical'] ?? '');

            if ($kode_med === '') {
                $error[] = $baris . 'Kode medical is required!';
                continue;
            }
            if (!isset($medical_type[$kode_med])) {
                $error[] = $baris . 'Kode medical not found!';
                continue;
            }
            if ($medical_type[$kode_med]->is_many) {
                $error[] = $baris . 'Combined medical type ' . $kode_med . ' is not allowed, use its single types!';
                continue;
            }
            if (isset($kode_dipakai[$kode_med])) {
                $error[] = $baris . 'Kode medical ' . $kode_med . ' already exists!';
                continue;
            }
            $kode_dipakai[$kode_med] = true;

            $formula = trim((string)($row['formula'] ?? ''));
            if (!TemplateMedicalDetailModel::validate_formula($formula, $reason)) {
                $error[] = $baris . $reason;
            }

            $kolom = [
                'kode_medical' => $kode_med,
                'formula' => $formula,
                'max_amount' => $row['max_amount'] ?? null,
                'batas_biaya_kamar' => $row['batas_biaya_kamar'] ?? null,
                'min_masa_kerja_bulan' => $row['min_masa_kerja_bulan'] ?? 0,
                'prorate' => $row['prorate'] ?? 0,
                'max_klaim' => $row['max_klaim'] ?? null,
                'interval_bulan' => $row['interval_bulan'] ?? null,
                'mode_sharing' => $row['mode_sharing'] ?? 'pooled',
                'batas_hari_klaim' => $row['batas_hari_klaim'] ?? null,
                'allow_self' => $row['allow_self'] ?? 1,
                'allow_spouse' => $row['allow_spouse'] ?? 0,
                'allow_child' => $row['allow_child'] ?? 0,
                'klaim_keluarga_oleh' => $row['klaim_keluarga_oleh'] ?? 'laki_laki',
                ## employee types allowed to claim for the family, comma separated (or a list); empty = every type
                'tipe_karyawan_keluarga' => is_array($row['tipe_karyawan_keluarga'] ?? null)
                    ? implode(',', array_filter(array_map('trim', $row['tipe_karyawan_keluarga'])))
                    // sent empty (null after ConvertEmptyStringsToNull) = every type; PMN only when the field is left out (before: empty became PMN, 12-12-2026)
                    : (array_key_exists('tipe_karyawan_keluarga', $row) ? (string)($row['tipe_karyawan_keluarga'] ?? '') : 'PMN'),
                'pasangan_karyawan' => $row['pasangan_karyawan'] ?? 'suami',
                'max_anak' => $row['max_anak'] ?? null,
                'max_umur_anak' => $row['max_umur_anak'] ?? null,
                'anak_belum_menikah' => $row['anak_belum_menikah'] ?? 0,
                'anak_tidak_bekerja' => $row['anak_tidak_bekerja'] ?? 0,
                'anak_pelajar' => $row['anak_pelajar'] ?? 0,
            ];
            foreach ($kolom as $key => $value) {
                if ($value === '') {
                    $kolom[$key] = null;
                }
            }

            if (mb_strlen($formula) > 255) {
                $error[] = $baris . 'Formula must not be more than 255 characters';
            }
            if (isset($kolom['max_amount']) && (!is_numeric($kolom['max_amount']) || $kolom['max_amount'] < 0)) {
                $error[] = $baris . 'Max amount must be a number of at least 0';
            }
            ## room limit per day, only for a medical type with the inpatient prorate (is_propotional)
            if (isset($kolom['batas_biaya_kamar'])) {
                if (!is_numeric($kolom['batas_biaya_kamar']) || $kolom['batas_biaya_kamar'] <= 0) {
                    $error[] = $baris . 'Batas biaya kamar must be a number above 0';
                } elseif ($medical_type[$kode_med]->is_propotional != 1) {
                    $error[] = $baris . 'Batas biaya kamar is only for a medical type with the room prorate (Rawat Inap), not ' . $medical_type[$kode_med]->medical_type;
                }
            }
            if (!$this->bilangan_bulat($kolom['min_masa_kerja_bulan'], 0)) {
                $error[] = $baris . 'Min masa kerja bulan must be a whole number of at least 0';
            }
            foreach (['max_klaim' => 'Max klaim', 'interval_bulan' => 'Interval bulan', 'batas_hari_klaim' => 'Batas hari klaim', 'max_anak' => 'Max anak', 'max_umur_anak' => 'Max umur anak'] as $key => $label) {
                if (isset($kolom[$key]) && !$this->bilangan_bulat($kolom[$key], 1)) {
                    $error[] = $baris . $label . ' must be a whole number of at least 1';
                }
            }
            foreach (['prorate', 'allow_self', 'allow_spouse', 'allow_child', 'anak_belum_menikah', 'anak_tidak_bekerja', 'anak_pelajar'] as $key) {
                if (!in_array((string)$kolom[$key], ['0', '1'])) {
                    $error[] = $baris . str_replace('_', ' ', ucfirst($key)) . ' is invalid!';
                }
            }
            if (!in_array($kolom['mode_sharing'], ['pooled', 'per_person'])) {
                $error[] = $baris . 'Mode sharing is invalid!';
            }
            if (!array_key_exists((string)$kolom['pasangan_karyawan'], TemplateMedicalDetailModel::$pasangan_karyawan)) {
                $error[] = $baris . 'Pasangan karyawan is invalid!';
            }
            if (!array_key_exists((string)$kolom['klaim_keluarga_oleh'], TemplateMedicalDetailModel::$klaim_keluarga_oleh)) {
                $error[] = $baris . 'Klaim keluarga oleh is invalid!';
            } elseif (($kolom['allow_spouse'] || $kolom['allow_child'])
                && isset(TemplateMedicalDetailModel::$klaim_keluarga_oleh[$kolom['klaim_keluarga_oleh']], TemplateMedicalDetailModel::$pasangan_karyawan[$kolom['pasangan_karyawan']])
                && TemplateMedicalDetailModel::$klaim_keluarga_oleh[$kolom['klaim_keluarga_oleh']] !== TemplateMedicalDetailModel::$pasangan_karyawan[$kolom['pasangan_karyawan']]) {
                ## e.g. only male employees claim for the family, but the wife claims when both spouses work here: nobody could claim
                $error[] = $baris . 'Pasangan karyawan must match klaim keluarga oleh, or be masing_masing';
            }
            ## employee types allowed to claim for the family must exist in mst_tipe_karyawan
            $tipe_salah = array_diff(TemplateMedicalDetailModel::tipe_keluarga((object)$kolom), $tipe_karyawan);
            if (count($tipe_salah) > 0) {
                $error[] = $baris . 'Tipe karyawan keluarga ' . implode(', ', $tipe_salah) . ' not found!';
            }
            if (!$kolom['allow_self'] && !$kolom['allow_spouse'] && !$kolom['allow_child']) {
                $error[] = $baris . 'At least one of self, spouse, or child must be allowed';
            }

            $expense = [];
            $expense_dipakai = [];
            foreach (array_values((array)($row['expense'] ?? [])) as $item) {
                $kode_exp = (string)($item['kode_expense'] ?? '');
                $max_amount = ($item['max_amount'] ?? '') === '' ? null : $item['max_amount'];
                $tipe_cap = ($item['tipe_cap'] ?? '') === '' ? null : $item['tipe_cap'];

                if ($kode_exp === '') {
                    $error[] = $baris . 'Kode expense is required!';
                    continue;
                }
                if (($expense_type[$kode_exp] ?? null) !== $kode_med) {
                    $error[] = $baris . 'Expense ' . $kode_exp . ' is not an expense of ' . $kode_med;
                    continue;
                }
                if (isset($expense_dipakai[$kode_exp])) {
                    $error[] = $baris . 'Expense ' . $kode_exp . ' already exists!';
                    continue;
                }
                $expense_dipakai[$kode_exp] = true;

                if (isset($max_amount) !== isset($tipe_cap)) {
                    $error[] = $baris . 'Expense ' . $kode_exp . ': max amount and tipe cap must be filled together';
                } else if (isset($max_amount) && (!is_numeric($max_amount) || $max_amount < 0)) {
                    $error[] = $baris . 'Expense ' . $kode_exp . ': max amount must be a number of at least 0';
                } else if (isset($tipe_cap) && !in_array($tipe_cap, ['per_claim', 'per_day'])) {
                    $error[] = $baris . 'Expense ' . $kode_exp . ': tipe cap is invalid!';
                }

                $expense[] = ['kode_expense' => $kode_exp, 'max_amount' => $max_amount, 'tipe_cap' => $tipe_cap];
            }

            $detail[] = ['kolom' => $kolom, 'expense' => $expense];
        }

        return [
            'kode' => $kode,
            'nama' => $nama,
            'tanggal_efektif' => (string)$tanggal_efektif,
            'masa_berlaku_tahun' => (int)$masa_berlaku_tahun,
            'regenerate_pcn' => (int)$regenerate_pcn,
            'regenerate_keluarga' => (int)$regenerate_keluarga,
            'assignment' => $assignment,
            'karyawan' => $karyawan,
            'detail' => $detail,
        ];
    }

    private function bilangan_bulat($value, $min)
    {
        return (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value))) && (int)$value >= $min;
    }

    #### DINAS MASTERS ####
    public function insert_ess_dinas_trip_type(Request $request)
    {
        return $this->save_dinas_master($request, 'trip_type', false);
    }

    public function update_ess_dinas_trip_type(Request $request)
    {
        return $this->save_dinas_master($request, 'trip_type', true);
    }

    public function delete_ess_dinas_trip_type(Request $request)
    {
        return $this->delete_dinas_master($request, 'trip_type');
    }

    public function insert_ess_dinas_route_type(Request $request)
    {
        return $this->save_dinas_master($request, 'route_type', false);
    }

    public function update_ess_dinas_route_type(Request $request)
    {
        return $this->save_dinas_master($request, 'route_type', true);
    }

    public function delete_ess_dinas_route_type(Request $request)
    {
        return $this->delete_dinas_master($request, 'route_type');
    }

    public function insert_ess_dinas_request_type(Request $request)
    {
        return $this->save_dinas_master($request, 'request_type', false);
    }

    public function update_ess_dinas_request_type(Request $request)
    {
        return $this->save_dinas_master($request, 'request_type', true);
    }

    public function delete_ess_dinas_request_type(Request $request)
    {
        return $this->delete_dinas_master($request, 'request_type');
    }

    public function insert_ess_dinas_room_type(Request $request)
    {
        return $this->save_dinas_master($request, 'room_type', false);
    }

    public function update_ess_dinas_room_type(Request $request)
    {
        return $this->save_dinas_master($request, 'room_type', true);
    }

    public function delete_ess_dinas_room_type(Request $request)
    {
        return $this->delete_dinas_master($request, 'room_type');
    }

    public function insert_ess_transport_location_type(Request $request)
    {
        return $this->save_dinas_master($request, 'location_type', false);
    }

    public function update_ess_transport_location_type(Request $request)
    {
        return $this->save_dinas_master($request, 'location_type', true);
    }

    public function delete_ess_transport_location_type(Request $request)
    {
        return $this->delete_dinas_master($request, 'location_type');
    }

    public function insert_ess_transport_type(Request $request)
    {
        return $this->save_dinas_master($request, 'transport_type', false);
    }

    public function update_ess_transport_type(Request $request)
    {
        return $this->save_dinas_master($request, 'transport_type', true);
    }

    public function delete_ess_transport_type(Request $request)
    {
        return $this->delete_dinas_master($request, 'transport_type');
    }

    public function insert_ess_transport_location(Request $request)
    {
        return $this->save_dinas_master($request, 'location', false);
    }

    public function update_ess_transport_location(Request $request)
    {
        return $this->save_dinas_master($request, 'location', true);
    }

    public function delete_ess_transport_location(Request $request)
    {
        return $this->delete_dinas_master($request, 'location');
    }

    public function insert_ess_transport_operator(Request $request)
    {
        return $this->save_dinas_master($request, 'operator', false);
    }

    public function update_ess_transport_operator(Request $request)
    {
        return $this->save_dinas_master($request, 'operator', true);
    }

    public function delete_ess_transport_operator(Request $request)
    {
        return $this->delete_dinas_master($request, 'operator');
    }

    public function insert_ess_hotel_stars(Request $request)
    {
        return $this->save_dinas_master($request, 'hotel_stars', false);
    }

    public function update_ess_hotel_stars(Request $request)
    {
        return $this->save_dinas_master($request, 'hotel_stars', true);
    }

    public function delete_ess_hotel_stars(Request $request)
    {
        return $this->delete_dinas_master($request, 'hotel_stars');
    }

    public function insert_ess_dinas_kelas_maskapai(Request $request)
    {
        return $this->save_dinas_master($request, 'kelas_maskapai', false);
    }

    public function update_ess_dinas_kelas_maskapai(Request $request)
    {
        return $this->save_dinas_master($request, 'kelas_maskapai', true);
    }

    public function delete_ess_dinas_kelas_maskapai(Request $request)
    {
        return $this->delete_dinas_master($request, 'kelas_maskapai');
    }

    public function insert_ess_dinas_media(Request $request)
    {
        return $this->save_dinas_master($request, 'media', false);
    }

    public function update_ess_dinas_media(Request $request)
    {
        return $this->save_dinas_master($request, 'media', true);
    }

    public function delete_ess_dinas_media(Request $request)
    {
        return $this->delete_dinas_master($request, 'media');
    }

    public function insert_ess_dinas_metode_pembayaran(Request $request)
    {
        return $this->save_dinas_master($request, 'metode_pembayaran', false);
    }

    public function update_ess_dinas_metode_pembayaran(Request $request)
    {
        return $this->save_dinas_master($request, 'metode_pembayaran', true);
    }

    public function delete_ess_dinas_metode_pembayaran(Request $request)
    {
        return $this->delete_dinas_master($request, 'metode_pembayaran');
    }

    ## Per master: model class, label for messages, writable columns (besides kode) and a check on the row about to be saved
    ## (returns an error message or null). Flag columns must be 0 / 1 because the dinas rules read them.
    private function dinas_master_config(string $master): array
    {
        $flags = function (array $columns) {
            return function ($model) use ($columns) {
                foreach ($columns as $column) {
                    if (!in_array((string)$model->{$column}, ['0', '1'], true)) {
                        return ucfirst(str_replace('_', ' ', $column)) . ' must be 0 or 1!';
                    }
                }
                return null;
            };
        };

        return match ($master) {
            'trip_type' => [MstDinasTripTypeModel::class, 'Trip type', ['nama', 'is_international', 'active'],
                $flags(['is_international', 'active'])],
            'route_type' => [MstDinasRouteTypeModel::class, 'Route type',
                ['nama', 'is_round_trip', 'end_date_estimable', 'min_legs', 'must_return_to_origin', 'active'],
                function ($model) use ($flags) {
                    if ($error = $flags(['is_round_trip', 'end_date_estimable', 'must_return_to_origin', 'active'])($model)) {
                        return $error;
                    }
                    if (!$this->bilangan_bulat($model->min_legs, 1)) {
                        return 'Min legs must be a whole number of at least 1!';
                    }
                    if ($model->is_round_trip == 1 && $model->end_date_estimable == 1) {
                        return 'A round trip cannot have an estimable end date!';
                    }
                    return null;
                }],
            'request_type' => [MstDinasRequestTypeModel::class, 'Request type', ['nama', 'allow_hotel', 'allow_ticket', 'active'],
                function ($model) use ($flags) {
                    return $flags(['allow_hotel', 'allow_ticket', 'active'])($model);
                }],
            'room_type' => [MstDinasRoomTypeModel::class, 'Room type', ['nama', 'active'], $flags(['active'])],
            'location_type' => [MstTransportLocationTypeModel::class, 'Location type', ['nama', 'active'], $flags(['active'])],
            'transport_type' => [MstTransportTypeModel::class, 'Transport type', ['nama', 'is_intercity', 'kode_location_type', 'active'],
                function ($model) use ($flags) {
                    if ($error = $flags(['is_intercity', 'active'])($model)) {
                        return $error;
                    }
                    if ($model->kode_location_type !== null && !MstTransportLocationTypeModel::where('kode', $model->kode_location_type)->exists()) {
                        return 'Location type not found!';
                    }
                    return null;
                }],
            'location' => [MstTransportLocationModel::class, 'Transport location', ['nama', 'short_code', 'kode_location_type', 'kode_kota', 'active'],
                function ($model) use ($flags) {
                    if ($error = $flags(['active'])($model)) {
                        return $error;
                    }
                    if (!MstTransportLocationTypeModel::where('kode', $model->kode_location_type)->exists()) {
                        return 'Location type not found!';
                    }
                    if (!KotaModel::where('kode', $model->kode_kota)->exists()) {
                        return 'Kode kota not found!';
                    }
                    return null;
                }],
            'operator' => [MstTransportOperatorModel::class, 'Transport operator', ['nama', 'kode_transport_type', 'active'],
                function ($model) use ($flags) {
                    if ($error = $flags(['active'])($model)) {
                        return $error;
                    }
                    if ($model->kode_transport_type !== null && !MstTransportTypeModel::where('kode', $model->kode_transport_type)->exists()) {
                        return 'Transport type not found!';
                    }
                    return null;
                }],
            'hotel_stars' => [MstHotelStarsModel::class, 'Hotel stars', ['nama', 'bintang'],
                function ($model) {
                    if (strlen($model->kode) > 5) {
                        return 'Kode is at most 5 characters!';
                    }
                    if (!$this->bilangan_bulat($model->bintang, 1) || $model->bintang > 5) {
                        return 'Bintang must be a whole number from 1 to 5!';
                    }
                    if (MstHotelStarsModel::where('bintang', $model->bintang)->where('kode', '!=', $model->kode)->exists()) {
                        return 'Bintang already exists!';
                    }
                    return null;
                }],
            'kelas_maskapai' => [MstDinasKelasMaskapaiModel::class, 'Airline class', ['nama', 'active'], $flags(['active'])],
            'media' => [MstDinasMediaModel::class, 'Booking media', ['nama', 'active'], $flags(['active'])],
            'metode_pembayaran' => [MstDinasMetodePembayaranModel::class, 'Payment method', ['nama', 'active'], $flags(['active'])],
        };
    }

    ## kode is the key and cannot change. Only the configured columns are written; '' is stored as NULL. Update takes the
    ## columns that are sent, the check runs on the resulting row.
    private function save_dinas_master(Request $request, string $master, bool $is_update)
    {
        [$class, $label, $columns, $check] = $this->dinas_master_config($master);
        $input = $request->all();

        $kode = trim((string)($input['kode'] ?? ''));
        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }
        if (strlen($kode) > 10) {
            $res['message'] = 'Kode is at most 10 characters!';
            return $this->jsonFalse($res);
        }

        $model = $class::where('kode', $kode)->first();
        if ($is_update && !$model) {
            $res['message'] = $label . ' not found';
            return $this->jsonFalse($res);
        }
        if (!$is_update && $model) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!$is_update) {
            $model = new $class();
            $model->kode = $kode;
            if (in_array('active', $columns)) {
                $model->active = 1;
            }
        }

        foreach ($columns as $column) {
            if (array_key_exists($column, $input)) {
                $model->{$column} = $input[$column] === '' ? null : $input[$column];
            }
        }

        if (trim((string)$model->nama) === '') {
            $res['message'] = 'Nama is required!';
            return $this->jsonFalse($res);
        }
        if ($error = $check($model)) {
            $res['message'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());
        if (!$is_update) {
            $model->created_by = $nik;
        }
        $model->updated_by = $nik;

        try {
            $model->save();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to save ' . strtolower($label);
            return $this->jsonFalse($res);
        }

        $res['message'] = $label . ($is_update ? ' updated successfully' : ' created successfully');
        return $this->jsonTrue($res);
    }

    ## A row in use (any foreign key pointing at it) cannot be deleted, only deactivated (active = 0 through update).
    private function delete_dinas_master(Request $request, string $master)
    {
        [$class, $label] = $this->dinas_master_config($master);
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = $class::where('kode', $kode)->first();
        if (!$model) {
            $res['message'] = $label . ' not found';
            return $this->jsonFalse($res);
        }

        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = $label . ' is still used in ' . $used_in . ', deactivate it instead';
            return $this->jsonFalse($res);
        }

        try {
            $model->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete ' . strtolower($label);
            return $this->jsonFalse($res);
        }

        $res['message'] = $label . ' deleted successfully';
        return $this->jsonTrue($res);
    }
    #### DINAS MASTERS ####

    #### ESS MASTER DELETE ####
    public function delete_ess_activity(Request $request)
    {
        return $this->delete_ess_master($request, 'activity');
    }

    public function delete_ess_expense(Request $request)
    {
        return $this->delete_ess_master($request, 'expense');
    }

    public function delete_ess_hotel(Request $request)
    {
        return $this->delete_ess_master($request, 'hotel');
    }

    public function delete_ess_kelas_kamar(Request $request)
    {
        return $this->delete_ess_master($request, 'kelas_kamar');
    }

    public function delete_ess_medical_plafon(Request $request)
    {
        return $this->delete_ess_master($request, 'medical_plafon');
    }

    public function delete_ess_medical_type(Request $request)
    {
        return $this->delete_ess_master($request, 'medical_type');
    }

    public function delete_ess_shift(Request $request)
    {
        return $this->delete_ess_master($request, 'shift');
    }

    public function delete_ess_shift_detail(Request $request)
    {
        return $this->delete_ess_master($request, 'shift_detail');
    }

    ## Per master: model class, label for messages, key column in the request, links the database has no foreign key for
    ## ([model class, column, table name for the message]) and rows the master owns that go with it ([model class, column, table name]).
    ## Links that do have a foreign key are found by used_by_foreign_key().
    private function ess_master_delete_config(string $master): array
    {
        return match ($master) {
            'activity' => [ActivityModel::class, 'Activity', 'kode', [[TrnIzinDetailModel::class, 'kode_activity', 'trn_izin_detail']], null],
            // claims point at it without a foreign key in the _api databases: deleting it would leave them without the expense name
            'expense' => [ExpenseModel::class, 'Expense', 'kode', [
                [TemplateMedicalExpenseModel::class, 'kode_expense', 'mst_template_medical_expense'],
                [TrnMedicalDetailModel::class, 'kode_expense', 'trn_medical_detail'],
            ], null],
            'hotel' => [HotelModel::class, 'Hotel', 'kode', [], [MstHotelRoomTypeModel::class, 'kode_hotel', 'mst_hotel_room_type']],
            'kelas_kamar' => [KelasKamarModel::class, 'Kelas kamar', 'kode', [], null],
            'medical_plafon' => [MedicalPlafonModel::class, 'Medical plafon', 'id', [], null],
            'medical_type' => [MedicalTypeModel::class, 'Medical type', 'kode', [
                [TemplateMedicalDetailModel::class, 'kode_medical', 'mst_template_medical_detail'],
                [TrnMedicalModel::class, 'kode_medical_type', 'trn_medical'],
            ], null],
            'shift' => [ShiftModel::class, 'Shift', 'kode', [], [ShiftDetailModel::class, 'kode_shift', 'mst_shift_detail']],
            'shift_detail' => [ShiftDetailModel::class, 'Shift detail', 'id', [], null],
        };
    }

    ## A row that is still used anywhere cannot be deleted. The check runs before anything is deleted and does not count the
    ## owned rows. The owned rows and the master are then deleted in one transaction on the master's own connection (some of
    ## these models use the default connection, some ess_master, and an owned table always shares it with its master).
    private function delete_ess_master(Request $request, string $master): mixed
    {
        [$class, $label, $key, $used_by, $owned] = $this->ess_master_delete_config($master);
        $input = $request->all();

        $value = $input[$key] ?? '';
        if (!is_scalar($value) || trim((string)$value) === '') {
            $res['message'] = ucfirst($key) . ' is required!';
            return $this->jsonFalse($res);
        }
        $value = trim((string)$value);

        $model = $class::where($key, $value)->first();
        if (!$model) {
            $res['message'] = $label . ' not found';
            return $this->jsonFalse($res);
        }

        foreach ($used_by as [$used_class, $column, $table]) {
            if ($used_class::where($column, $value)->exists()) {
                $res['message'] = $label . ' is still used in ' . $table;
                return $this->jsonFalse($res);
            }
        }
        if ($used_in = $this->used_by_foreign_key($model, null, $owned[2] ?? null)) {
            $res['message'] = $label . ' is still used in ' . $used_in;
            return $this->jsonFalse($res);
        }

        $connection = $model->getConnection();
        try {
            $connection->beginTransaction();
            if ($owned) {
                [$owned_class, $owned_column] = $owned;
                $owned_class::where($owned_column, $value)->delete();
            }
            $model->delete();
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            Log::error($e);
            $res['message'] = 'Failed to delete ' . strtolower($label);
            return $this->jsonFalse($res);
        }

        $res['message'] = $label . ' deleted successfully';
        return $this->jsonTrue($res);
    }
    #### ESS MASTER DELETE ####
}

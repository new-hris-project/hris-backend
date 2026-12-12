<?php

namespace App\Http\Controllers;

use App\Models\AgamaModel;
use App\Models\BankModel;
use App\Models\BiodataModel;
use App\Models\DepartmentModel;
use App\Models\EtnisModel;
use App\Models\GrupBisnisModel;
use App\Models\InstitusiPendidikanModel;
use App\Models\JurusanPendidikanModel;
use App\Models\KotaModel;
use App\Models\LokasiGrupModel;
use App\Models\LokasiModel;
use App\Models\NegaraModel;
use App\Models\PelanggaranModel;
use App\Models\PenomoranModel;
use App\Models\PerusahaanModel;
use App\Models\SettingAttendanceModel;
use App\Models\PosisiDetailModel;
use App\Models\PosisiModel;
use App\Models\ProvinsiModel;
use App\Models\StatusPernikahanModel;
use App\Models\TerminasiModel;
use App\Models\TingkatJabatanModel;
use App\Models\TingkatPeringatanDetailModel;
use App\Models\TingkatPeringatanGrupBisnisModel;
use App\Models\TingkatPeringatanModel;
use App\Models\TipeAkunBankModel;
use App\Models\TipeKaryawanModel;
use App\Models\TipeLokasiModel;
use App\Models\TipeOrganisasiModel;
use App\Models\TipePTKPModel;
use App\Models\UnitBisnisModel;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

class HRMasterInputController extends BaseController
{
    public function insert_agama(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (AgamaModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new AgamaModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Agama created successfully';
        return $this->jsonTrue($res);
    }

    public function update_agama(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = AgamaModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Agama not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating agama is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Agama is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Agama updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_agama(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = AgamaModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Agama not found';
            return $this->jsonFalse($res);
        }

        ## Deleting agama is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Agama is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting agama is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Agama is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            AgamaModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete agama';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Agama deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_bank(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_bi = $input['kode_bi'] ?? '';

        if ($kode === '' || $nama === '' || $kode_bi === '') {
            $res['message'] = 'Kode, nama, and kode BI is required!';
            return $this->jsonFalse($res);
        }
        if (BankModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new BankModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Bank created successfully';
        return $this->jsonTrue($res);
    }

    public function update_bank(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_bi = $input['kode_bi'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $kode_bi === '') {
            $res['message'] = 'Kode, nama, and kode BI is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = BankModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Bank not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating bank is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Bank is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Bank updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_bank(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = BankModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Bank not found';
            return $this->jsonFalse($res);
        }

        ## Deleting bank is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Bank is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting bank is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Bank is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            BankModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete bank';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Bank deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_department(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_tipe_organisasi = $input['kode_tipe_organisasi'] ?? '';
        $parent = $input['parent'] ?? null;

        if ($kode === '' || $nama === '' || $kode_tipe_organisasi === '') {
            $res['message'] = 'Kode, nama, and kode tipe organisasi is required!';
            return $this->jsonFalse($res);
        }
        if (DepartmentModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!TipeOrganisasiModel::where('kode', $kode_tipe_organisasi)->exists()) {
            $res['message'] = "Tipe organisasi not found!";
            return $this->jsonFalse($res);
        }
        if ($parent !== '' && !DepartmentModel::where('kode', $parent)->exists()) {
            $res['message'] = "Parent department not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new DepartmentModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->parent = $parent;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Department created successfully';
        return $this->jsonTrue($res);
    }

    public function update_department(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_tipe_organisasi = $input['kode_tipe_organisasi'] ?? '';
        $parent = $input['parent'] ?? null;
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $kode_tipe_organisasi === '') {
            $res['message'] = 'Kode, nama, and kode BI is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = DepartmentModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Department not found';
            return $this->jsonFalse($res);
        }
        if (!TipeOrganisasiModel::where('kode', $kode_tipe_organisasi)->exists()) {
            $res['message'] = "Tipe organisasi not found!";
            return $this->jsonFalse($res);
        }

        if ($parent !== '') {
            if ($parent === $kode) {
                $res['message'] = 'Department cannot be its own parent!';
                return $this->jsonFalse($res);
            }

            if (!DepartmentModel::where('kode', $parent)->exists()) {
                $res['message'] = "Parent department not found!";
                return $this->jsonFalse($res);
            }
        }

        ## Inactivating department is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Department is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->parent = $parent;
        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Department updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_department(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = DepartmentModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Department not found';
            return $this->jsonFalse($res);
        }

        ## Deleting department is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Department is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting department is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Department is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            DepartmentModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete department';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Department deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_etnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (EtnisModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new EtnisModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Etnis created successfully';
        return $this->jsonTrue($res);
    }

    public function update_etnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = EtnisModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Etnis not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating etnis is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Etnis is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Etnis updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_etnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = EtnisModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Etnis not found';
            return $this->jsonFalse($res);
        }

        ## Deleting etnis is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Etnis is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting etnis is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Etnis is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            EtnisModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete etnis';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Etnis deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_unit_bisnis = $input['kode_unit_bisnis'] ?? '';

        if ($kode === '' || $nama === '' || $kode_unit_bisnis === '') {
            $res['message'] = 'Kode, nama, and kode unit bisnis is required!';
            return $this->jsonFalse($res);
        }
        if (GrupBisnisModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!UnitBisnisModel::where('kode', $kode_unit_bisnis)->exists()) {
            $res['message'] = "Unit bisnis not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new GrupBisnisModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Department created successfully';
        return $this->jsonTrue($res);
    }

    public function update_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_unit_bisnis = $input['kode_unit_bisnis'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $kode_unit_bisnis === '') {
            $res['message'] = 'Kode, nama, and kode unit bisnis is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = GrupBisnisModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Grup bisnis not found';
            return $this->jsonFalse($res);
        }
        if (!UnitBisnisModel::where('kode', $kode_unit_bisnis)->exists()) {
            $res['message'] = "Unit bisnis not found!";
            return $this->jsonFalse($res);
        }

        ## Inactivating grup bisnis is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Grup bisnis is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Grup bisnis updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = GrupBisnisModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Grup bisnis not found';
            return $this->jsonFalse($res);
        }

        ## Deleting grup bisnis is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Grup bisnis is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting grup bisnis is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Grup bisnis is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            GrupBisnisModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete grup bisnis';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Grup bisnis deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_institusi_pendidikan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_kota = $input['kode_kota'] ?? '';

        if ($kode === '' || $nama === '' || $kode_kota === '') {
            $res['message'] = 'Kode, nama, and kode kota is required!';
            return $this->jsonFalse($res);
        }
        if (InstitusiPendidikanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!KotaModel::where('kode', $kode_kota)->exists()) {
            $res['message'] = "Kota not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new InstitusiPendidikanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Institusi pendidikan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_institusi_pendidikan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_kota = $input['kode_kota'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $kode_kota === '') {
            $res['message'] = 'Kode, nama, and kode kota is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = InstitusiPendidikanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Institusi pendidikan not found';
            return $this->jsonFalse($res);
        }
        if (!KotaModel::where('kode', $kode_kota)->exists()) {
            $res['message'] = "Kota not found!";
            return $this->jsonFalse($res);
        }

        ## Inactivating institusi pendidikan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Institusi pendidikan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Institusi pendidikan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_institusi_pendidikan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = InstitusiPendidikanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Institusi pendidikan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting institusi pendidikan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Institusi pendidikan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting institusi pendidikan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Institusi pendidikan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            InstitusiPendidikanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete institusi pendidikan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Institusi pendidikan deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_jurusan_pendidikan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (JurusanPendidikanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new JurusanPendidikanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Jurusan pendidikan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_jurusan_pendidikan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = JurusanPendidikanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Jurusan pendidikan not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating jurusan pendidikan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Jurusan pendidikan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Jurusan pendidikan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_jurusan_pendidikan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = JurusanPendidikanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Jurusan pendidikan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting jurusan pendidikan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Jurusan pendidikan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting jurusan pendidikan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Jurusan pendidikan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            JurusanPendidikanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete jurusan pendidikan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Jurusan pendidikan deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_kota(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_provinsi = $input['kode_provinsi'] ?? '';

        if ($kode === '' || $nama === '' || $kode_provinsi === '') {
            $res['message'] = 'Kode, nama, and kode provinsi is required!';
            return $this->jsonFalse($res);
        }
        if (KotaModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!ProvinsiModel::where('kode', $kode_provinsi)->exists()) {
            $res['message'] = "Provinsi not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new KotaModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Kota created successfully';
        return $this->jsonTrue($res);
    }

    public function update_kota(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_provinsi = $input['kode_provinsi'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $kode_provinsi === '') {
            $res['message'] = 'Kode, nama, and kode provinsi is required!';
            return $this->jsonFalse($res);
        }
        if (!ProvinsiModel::where('kode', $kode_provinsi)->exists()) {
            $res['message'] = "Provinsi not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = KotaModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Kota not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating kota is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Kota is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Kota updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_kota(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = KotaModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Kota not found';
            return $this->jsonFalse($res);
        }

        ## Deleting kota is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Kota is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting kota is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Kota is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            KotaModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete kota';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Kota deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_lokasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_lokasi_grup = $input['kode_lokasi_grup'] ?? '';
        $kode_tipe_lokasi = $input['kode_tipe_lokasi'] ?? '';
        $kode_kota = $input['kode_kota'] ?? '';

        if ($kode === '' || $nama === '' || $kode_lokasi_grup === '' || $kode_tipe_lokasi === '' || $kode_kota
            === '') {
            $res['message'] = 'Kode, nama, kode lokasi grup, kode tipe lokasi, kode kota is required!';
            return $this->jsonFalse($res);
        }
        if (LokasiModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!LokasiGrupModel::where('kode', $kode_lokasi_grup)->exists()) {
            $res['message'] = "Lokasi grup not found!";
            return $this->jsonFalse($res);
        }
        if (!TipeLokasiModel::where('kode', $kode_tipe_lokasi)->exists()) {
            $res['message'] = "Tipe lokasi not found!";
            return $this->jsonFalse($res);
        }
        if (!KotaModel::where('kode', $kode_kota)->exists()) {
            $res['message'] = 'Kota not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new LokasiModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Lokasi created successfully';
        return $this->jsonTrue($res);
    }

    public function update_lokasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_lokasi_grup = $input['kode_lokasi_grup'] ?? '';
        $kode_tipe_lokasi = $input['kode_tipe_lokasi'] ?? '';
        $kode_kota = $input['kode_kota'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $kode_lokasi_grup === '' || $kode_tipe_lokasi === '' || $kode_kota
            === '') {
            $res['message'] = 'Kode, nama, kode lokasi grup, kode tipe lokasi, kode kota is required!';
            return $this->jsonFalse($res);
        }
        if (!LokasiGrupModel::where('kode', $kode_lokasi_grup)->exists()) {
            $res['message'] = "Lokasi grup not found!";
            return $this->jsonFalse($res);
        }
        if (!TipeLokasiModel::where('kode', $kode_tipe_lokasi)->exists()) {
            $res['message'] = "Tipe lokasi not found!";
            return $this->jsonFalse($res);
        }
        if (!KotaModel::where('kode', $kode_kota)->exists()) {
            $res['message'] = 'Kota not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = LokasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Lokasi not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating lokasi is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Lokasi is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Lokasi updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_lokasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = LokasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Lokasi not found';
            return $this->jsonFalse($res);
        }

        ## Deleting lokasi is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Lokasi is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting lokasi is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Lokasi is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            LokasiModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete lokasi';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Lokasi deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_lokasi_grup(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (LokasiGrupModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new LokasiGrupModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Lokasi grup created successfully';
        return $this->jsonTrue($res);
    }

    public function update_lokasi_grup(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = LokasiGrupModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Lokasi grup not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating lokasi grup is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Lokasi grup is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Lokasi grup updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_lokasi_grup(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = LokasiGrupModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Lokasi grup not found';
            return $this->jsonFalse($res);
        }

        ## Deleting lokasi grup is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Lokasi grup is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting lokasi grup is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Lokasi grup is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            LokasiGrupModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete lokasi grup';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Lokasi grup deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_negara(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (NegaraModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new NegaraModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Negara created successfully';
        return $this->jsonTrue($res);
    }

    public function update_negara(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = NegaraModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Negara not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating negara is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Negara is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Negara updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_negara(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = NegaraModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Negara not found';
            return $this->jsonFalse($res);
        }

        ## Deleting negara is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Negara is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting negara is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Negara is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            NegaraModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete negara';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Negara deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_pelanggaran(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (PelanggaranModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new PelanggaranModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Pelanggaran created successfully';
        return $this->jsonTrue($res);
    }

    public function update_pelanggaran(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = PelanggaranModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Pelanggaran not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating pelanggaran is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Pelanggaran is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Pelanggaran updated successfully';
        return $this->jsonTrue($res);
    }

    ## Change the policy of one numbering counter (mst_penomoran) by id. Only policy changes: the counter (nomor) carries on.
    ## A counter created later for a new period or company copies the policy of the latest row, so edit the latest row to change future numbers
    public function update_penomoran(Request $request): void
    {
        $input = $request->all();

        $id = $input['id'] ?? null;
        if (! is_scalar($id) || trim((string) $id) === '') {
            $this->jsonFalse(['message' => 'ID is required!']);

            return;
        }

        /** @var ?PenomoranModel $model */
        $model = PenomoranModel::find($id);
        if (! $model) {
            $this->jsonFalse(['message' => 'Numbering policy not found']);

            return;
        }

        $policy = is_scalar($input['policy'] ?? null) ? trim((string) $input['policy']) : '';
        $error = PenomoranModel::policy_errors(
            $policy,
            (string) $model->tabel,
            $model->bulan === null ? null : (int) $model->bulan,
            $model->inisial,
            (int) $model->nomor
        );
        if (count($error) > 0) {
            $this->jsonFalse(['message' => 'Numbering policy is not valid', 'error' => $error]);

            return;
        }

        $model->policy = $policy;
        $model->updated_by = $this->getNik($request->bearerToken());
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $tanggal = Carbon::create((int) $model->tahun, (int) ($model->bulan ?? 1), 1);
        $this->jsonTrue([
            'message' => 'Numbering policy updated successfully',
            'nomor_berikutnya' => PenomoranModel::render($policy, $tanggal, $model->inisial, (int) $model->nomor + 1),
        ]);
    }

    public function delete_pelanggaran(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = PelanggaranModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Pelanggaran not found';
            return $this->jsonFalse($res);
        }

        ## Deleting pelanggaran is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Pelanggaran is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting pelanggaran is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Pelanggaran is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            PelanggaranModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete pelanggaran';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Pelanggaran deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_perusahaan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $inisial = $input['inisial'] ?? '';
        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';

        if ($kode === '' || $nama === '' || $inisial === '' || $kode_grup_bisnis === '') {
            $res['message'] = 'Kode, nama, inisial, and kode grup bisnis is required!';
            return $this->jsonFalse($res);
        }
        if (PerusahaanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!GrupBisnisModel::where('kode', $kode_grup_bisnis)->exists()) {
            $res['message'] = "Grup bisnis not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new PerusahaanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Perusahaan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_perusahaan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $inisial = $input['inisial'] ?? '';
        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $inisial === '' || $kode_grup_bisnis === '') {
            $res['message'] = 'Kode, nama, inisial, and kode grup bisnis is required!';
            return $this->jsonFalse($res);
        }
        ## the company keeps its own initial: only another company with the same initial is a conflict
        if (PerusahaanModel::where('inisial', $inisial)->where('kode', '!=', $kode)->exists()) {
            $res['message'] = 'Inisial already exists!';
            return $this->jsonFalse($res);
        }
        if (!GrupBisnisModel::where('kode', $kode_grup_bisnis)->exists()) {
            $res['message'] = "Grup bisnis not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = PerusahaanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Perusahaan not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating perusahaan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Perusahaan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Perusahaan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_perusahaan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = PerusahaanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Perusahaan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting perusahaan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Perusahaan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting perusahaan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Perusahaan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            PerusahaanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete perusahaan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Perusahaan deleted successfully';
        return $this->jsonTrue($res);
    }

    ## Sets how many working days back an employee of this perusahaan may still apply attendance (0 = today only)
    public function update_perusahaan_backdate_absen(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $maks_hari = $input['maks_hari_kerja_backdate_absen'] ?? '';

        if ($kode === '' || $maks_hari === '') {
            $res['message'] = 'Kode and maks_hari_kerja_backdate_absen is required!';
            return $this->jsonFalse($res);
        }
        if (is_bool($maks_hari) || filter_var($maks_hari, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]) === false) {
            $res['message'] = 'Maks_hari_kerja_backdate_absen must be a whole number, 0 or more!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = \App\Models\Compat\PerusahaanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Perusahaan not found';
            return $this->jsonFalse($res);
        }

        ## Disimpan di ess_master.mst_setting_attendance (dibaca ESS create_attendance), bukan di mst_perusahaan
        $setting = SettingAttendanceModel::forPerusahaan($kode, (string)$nik);
        $setting->max_hari_mundur = (int)$maks_hari;
        $setting->updated_by = $nik;
        $setting->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $setting->save();

        $res['message'] = 'Perusahaan updated successfully';
        return $this->jsonTrue($res);
    }

    ## Sets on how many days per month an employee of this perusahaan may have a superior-approved attendance correction (null = no limit, 0 = none allowed)
    public function update_perusahaan_maks_koreksi_absen(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '' || !array_key_exists('maks_koreksi_absen_per_bulan', $input)) {
            $res['message'] = 'Kode and maks_koreksi_absen_per_bulan is required!';
            return $this->jsonFalse($res);
        }

        $maks_koreksi = $input['maks_koreksi_absen_per_bulan'];

        if (isset($maks_koreksi) && (is_bool($maks_koreksi) || filter_var($maks_koreksi, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]) === false)) {
            $res['message'] = 'Maks_koreksi_absen_per_bulan must be a whole number, 0 or more, or null for no limit!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = \App\Models\Compat\PerusahaanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Perusahaan not found';
            return $this->jsonFalse($res);
        }

        ## Disimpan di ess_master.mst_setting_attendance (dibaca ESS create_attendance), bukan di mst_perusahaan
        $setting = SettingAttendanceModel::forPerusahaan($kode, (string)$nik);
        $setting->max_revisi = isset($maks_koreksi) ? (int)$maks_koreksi : null;
        $setting->updated_by = $nik;
        $setting->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $setting->save();

        $res['message'] = 'Perusahaan updated successfully';
        return $this->jsonTrue($res);
    }

    public function insert_posisi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_tingkat_jabatan_awal = $input['kode_tingkat_jabatan_awal'] ?? '';
        $kode_tingkat_jabatan_akhir = $input['kode_tingkat_jabatan_akhir'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode dan nama is required!';
            return $this->jsonFalse($res);
        }
        if (PosisiModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!TingkatJabatanModel::where('kode', $kode_tingkat_jabatan_awal)->exists() || !TingkatJabatanModel::where('kode', $kode_tingkat_jabatan_akhir)->exists()) {
            $res['message'] = "Kode tingkat jabatan not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new PosisiModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Posisi created successfully';
        return $this->jsonTrue($res);
    }

    public function update_posisi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_tingkat_jabatan_awal = $input['kode_tingkat_jabatan_awal'] ?? '';
        $kode_tingkat_jabatan_akhir = $input['kode_tingkat_jabatan_akhir'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode dan nama is required!';
            return $this->jsonFalse($res);
        }
        if (!TingkatJabatanModel::where('kode', $kode_tingkat_jabatan_awal)->exists() || !TingkatJabatanModel::where('kode', $kode_tingkat_jabatan_akhir)->exists()) {
            $res['message'] = "Kode tingkat jabatan not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = PosisiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Posisi not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating posisi is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Posisi is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Posisi updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_posisi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = PosisiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Posisi not found';
            return $this->jsonFalse($res);
        }

        ## Deleting posisi is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Posisi is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting posisi is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Posisi is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            PosisiModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete posisi';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Posisi deleted successfully';
        return $this->jsonTrue($res);
    }

    ## Detail (job description) of a posisi, one posisi can have many details. Every field is plain text, e.g. "1. task 1\n2. task 2"
    public function insert_posisi_detail(Request $request)
    {
        $input = $request->all();

        $kode_posisi = $input['kode_posisi'] ?? '';

        if ($kode_posisi === '') {
            $res['message'] = 'Kode posisi is required!';
            return $this->jsonFalse($res);
        }
        if (!PosisiModel::where('kode', $kode_posisi)->exists()) {
            $res['message'] = 'Kode posisi not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new PosisiDetailModel();

        foreach ($input as $key => $value) {
            if ($key === 'id') {
                continue;
            }
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Posisi detail created successfully';
        return $this->jsonTrue($res);
    }

    public function update_posisi_detail(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = PosisiDetailModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Posisi detail not found';
            return $this->jsonFalse($res);
        }

        ## Id and kode posisi of an existing detail cannot be changed
        foreach ($input as $key => $value) {
            if ($key === 'id' || $key === 'kode_posisi') {
                continue;
            }
            $model->{$key} = $value;
        }

        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Posisi detail updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_posisi_detail(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $model = PosisiDetailModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Posisi detail not found';
            return $this->jsonFalse($res);
        }

        try {
            PosisiDetailModel::where('id', $id)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete posisi detail';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Posisi detail deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_provinsi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_negara = $input['kode_negara'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode dan nama is required!';
            return $this->jsonFalse($res);
        }
        if (ProvinsiModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }
        if (!NegaraModel::where('kode', $kode_negara)->exists()) {
            $res['message'] = "Kode negara not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new ProvinsiModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Provinsi created successfully';
        return $this->jsonTrue($res);
    }

    public function update_provinsi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $kode_negara = $input['kode_negara'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode dan nama is required!';
            return $this->jsonFalse($res);
        }
        if (!NegaraModel::where('kode', $kode_negara)->exists()) {
            $res['message'] = "Kode negara not found!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = ProvinsiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Provinsi not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating provinsi is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Provinsi is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Provinsi updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_provinsi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = ProvinsiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Provinsi not found';
            return $this->jsonFalse($res);
        }

        ## Deleting provinsi is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Provinsi is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting provinsi is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Provinsi is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            ProvinsiModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete provinsi';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Provinsi deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_status_pernikahan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (StatusPernikahanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new StatusPernikahanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Status pernikahan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_status_pernikahan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = StatusPernikahanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Status pernikahan not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating status pernikahan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Status pernikahan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Status pernikahan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_status_pernikahan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = StatusPernikahanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Status pernikahan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting status pernikahan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Status pernikahan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting status pernikahan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Status pernikahan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            StatusPernikahanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete status pernikahan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Status pernikahan deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_terminasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $category = $input['category'] ?? '';
        $alasan_terminasi_pph = $input['alasan_terminasi_pph'] ?? '';
        $rehiring = $input['rehiring'] ?? 0;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode dan nama is required!';
            return $this->jsonFalse($res);
        }
        if (TerminasiModel::where('kode', $kode)->exists()) {
            $res['message'] = "Kode already exists!";
            return $this->jsonFalse($res);
        }

        $valid_categories = ['Involuntary', 'Voluntary', 'Demosi', 'Training Term', 'Transfer Company'];
        if ($category !== '' && !in_array($category, $valid_categories)) {
            $res['message'] = 'Invalid category value!';
            return $this->jsonFalse($res);
        }

        $valid_alasan_terminasi_pph = ['Berhenti Biasa', 'Pensiun', 'Meninggal Dunia', 'Menjadi WNA'];
        if ($alasan_terminasi_pph !== '' && !in_array($alasan_terminasi_pph, $valid_alasan_terminasi_pph)) {
            $res['message'] = 'Invalid alasan terminasi PPH value!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TerminasiModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->category = $category !== '' ? $category : null;
        $model->alasan_terminasi_pph = $alasan_terminasi_pph !== '' ? $alasan_terminasi_pph : null;
        $model->rehiring = $rehiring;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Terminasi created successfully';
        return $this->jsonTrue($res);
    }

    public function update_terminasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $category = $input['category'] ?? '';
        $alasan_terminasi_pph = $input['alasan_terminasi_pph'] ?? '';
        $rehiring = $input['rehiring'] ?? 0;
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode dan nama is required!';
            return $this->jsonFalse($res);
        }

        $valid_categories = ['Involuntary', 'Voluntary', 'Demosi', 'Training Term', 'Transfer Company'];
        if ($category !== '' && !in_array($category, $valid_categories)) {
            $res['message'] = 'Invalid category value!';
            return $this->jsonFalse($res);
        }

        $valid_alasan_terminasi_pph = ['Berhenti Biasa', 'Pensiun', 'Meninggal Dunia', 'Menjadi WNA'];
        if ($alasan_terminasi_pph !== '' && !in_array($alasan_terminasi_pph, $valid_alasan_terminasi_pph)) {
            $res['message'] = 'Invalid alasan terminasi PPH value!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TerminasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Terminasi not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating terminasi is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Terminasi is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->category = $category !== '' ? $category : null;
        $model->alasan_terminasi_pph = $alasan_terminasi_pph !== '' ? $alasan_terminasi_pph : null;
        $model->rehiring = $rehiring;
        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Terminasi updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_terminasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TerminasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Terminasi not found';
            return $this->jsonFalse($res);
        }

        ## Deleting terminasi is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Terminasi is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting terminasi is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Terminasi is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TerminasiModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete terminasi';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Terminasi deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tingkat_jabatan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (TingkatJabatanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TingkatJabatanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tingkat jabatan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tingkat_jabatan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TingkatJabatanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tingkat jabatan not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tingkat jabatan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tingkat jabatan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tingkat jabatan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tingkat_jabatan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TingkatJabatanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tingkat jabatan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat jabatan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tingkat jabatan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat jabatan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Tingkat jabatan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TingkatJabatanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tingkat jabatan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tingkat jabatan deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tingkat_peringatan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $level = $input['level'] ?? 0;
        $period_month = $input['period_month'] ?? 0;

        if ($kode === '' || $nama === '' || $level === '' || $period_month === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (TingkatPeringatanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TingkatPeringatanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tingkat peringatan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tingkat_peringatan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $level = $input['level'] ?? 0;
        $period_month = $input['period_month'] ?? 0;
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $level === '' || $period_month === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TingkatPeringatanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tingkat peringatan not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tingkat peringatan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model, 'kode'))) {
            $res['message'] = 'Tingkat peringatan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tingkat peringatan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tingkat_peringatan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TingkatPeringatanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tingkat peringatan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat peringatan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tingkat peringatan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat peringatan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model, 'kode')) {
            $res['message'] = 'Tingkat peringatan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TingkatPeringatanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tingkat peringatan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tingkat peringatan deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tingkat_peringatan_detail(Request $request)
    {
        $input = $request->all();

        $kode_tingkat_peringatan = $input['kode_tingkat_peringatan'] ?? '';
        $kode_pelanggaran = $input['kode_pelanggaran'] ?? '';

        if ($kode_tingkat_peringatan === '' || $kode_pelanggaran === '') {
            $res['message'] = 'Kode tingkat peringatan and kode pelanggaran is required!';
            return $this->jsonFalse($res);
        }
        if (!TingkatPeringatanModel::where('kode', $kode_tingkat_peringatan)->exists()) {
            $res['message'] = 'Tingkat peringatan not found!';
            return $this->jsonFalse($res);
        }
        if (!PelanggaranModel::where('kode', $kode_pelanggaran)->exists()) {
            $res['message'] = 'Kode pelanggaran not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TingkatPeringatanDetailModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tingkat peringatan detail created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tingkat_peringatan_detail(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_tingkat_peringatan = $input['kode_tingkat_peringatan'] ?? '';
        $kode_pelanggaran = $input['kode_pelanggaran'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($id === '' || $kode_tingkat_peringatan === '' || $kode_pelanggaran === '') {
            $res['message'] = 'ID, kode tingkat peringatan, and kode pelanggaran is required!';
            return $this->jsonFalse($res);
        }
        if (!TingkatPeringatanModel::where('kode', $kode_tingkat_peringatan)->exists()) {
            $res['message'] = 'Tingkat peringatan not found!';
            return $this->jsonFalse($res);
        }
        if (!PelanggaranModel::where('kode', $kode_pelanggaran)->exists()) {
            $res['message'] = 'Kode pelanggaran not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TingkatPeringatanDetailModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Tingkat peringatan detail not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tingkat peringatan detail is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tingkat peringatan detail is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tingkat peringatan detail updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tingkat_peringatan_detail(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        $model = TingkatPeringatanDetailModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Tingkat peringatan detail not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat peringatan detail is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tingkat peringatan detail is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat peringatan detail is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Tingkat peringatan detail is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TingkatPeringatanDetailModel::where('id', $id)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tingkat peringatan detail';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tingkat peringatan detail deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tingkat_peringatan_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';
        $id_tingkat_peringatan_detail = $input['id_tingkat_peringatan_detail'] ?? '';

        if ($kode_grup_bisnis === '' || $id_tingkat_peringatan_detail === '') {
            $res['message'] = 'Kode grup bisnis and ID tingkat peringatan detail is required!';
            return $this->jsonFalse($res);
        }
        if (!PerusahaanModel::where('kode', $kode_grup_bisnis)->exists()) {
            $res['message'] = 'Kode grup bisnis not found!';
            return $this->jsonFalse($res);
        }
        if (!TingkatPeringatanDetailModel::where('id', $id_tingkat_peringatan_detail)->exists()) {
            $res['message'] = 'Tingkat peringatan detail not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TingkatPeringatanGrupBisnisModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tingkat peringatan grup bisnis created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tingkat_peringatan_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';
        $id_tingkat_peringatan_detail = $input['id_tingkat_peringatan_detail'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($id === '' || $kode_grup_bisnis === '' || $id_tingkat_peringatan_detail === '') {
            $res['message'] = 'ID, Kode grup bisnis, and ID tingkat peringatan detail is required!';
            return $this->jsonFalse($res);
        }
        if (!PerusahaanModel::where('kode', $kode_grup_bisnis)->exists()) {
            $res['message'] = 'Kode grup bisnis not found!';
            return $this->jsonFalse($res);
        }
        if (!TingkatPeringatanDetailModel::where('id', $id_tingkat_peringatan_detail)->exists()) {
            $res['message'] = 'Tingkat peringatan detail not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TingkatPeringatanGrupBisnisModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Tingkat peringatan grup bisnis not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tingkat peringatan grup bisnis is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tingkat peringatan grup bisnis is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tingkat peringatan grup bisnis updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tingkat_peringatan_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'ID is required!';
            return $this->jsonFalse($res);
        }

        $model = TingkatPeringatanGrupBisnisModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Tingkat peringatan grup bisnis not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat peringatan grup bisnis is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tingkat peringatan grup bisnis is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tingkat peringatan grup bisnis is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Tingkat peringatan grup bisnis is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TingkatPeringatanGrupBisnisModel::where('id', $id)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tingkat peringatan grup bisnis';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tingkat peringatan grup bisnis deleted successfully';
        return $this->jsonTrue($res);
    }

    ## web-hris Violation Level screen: same table as tingkat_peringatan_grup_bisnis, but it sends
    ## kode_pelanggaran + kode_tingkat_peringatan instead of id_tingkat_peringatan_detail
    public function insert_tingkat_pelanggaran(Request $request)
    {
        $input = $request->all();

        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';
        $kode_pelanggaran = $input['kode_pelanggaran'] ?? '';
        $kode_tingkat_peringatan = $input['kode_tingkat_peringatan'] ?? '';

        if ($kode_grup_bisnis === '' || $kode_pelanggaran === '' || $kode_tingkat_peringatan === '') {
            $res['message'] = 'Kode grup bisnis, kode pelanggaran, and kode tingkat peringatan is required!';
            return $this->jsonFalse($res);
        }
        if (!GrupBisnisModel::where('kode', $kode_grup_bisnis)->exists()) {
            $res['message'] = 'Kode grup bisnis not found!';
            return $this->jsonFalse($res);
        }

        $detail = TingkatPeringatanDetailModel::where('kode_tingkat_peringatan', $kode_tingkat_peringatan)
            ->where('kode_pelanggaran', $kode_pelanggaran)
            ->first();

        if (!$detail) {
            $res['message'] = 'Tingkat peringatan detail not found!';
            return $this->jsonFalse($res);
        }
        if (TingkatPeringatanGrupBisnisModel::where('kode_grup_bisnis', $kode_grup_bisnis)->where('id_tingkat_peringatan_detail', $detail->id)->exists()) {
            $res['message'] = 'Tingkat pelanggaran already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TingkatPeringatanGrupBisnisModel();

        ## Only the columns: kode_pelanggaran and kode_tingkat_peringatan are not columns of this table
        $model->kode_grup_bisnis = $kode_grup_bisnis;
        $model->id_tingkat_peringatan_detail = $detail->id;
        $model->aktif = $input['aktif'] ?? 1;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tingkat pelanggaran created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tingkat_pelanggaran(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $kode_grup_bisnis = $input['kode_grup_bisnis'] ?? '';
        $kode_pelanggaran = $input['kode_pelanggaran'] ?? '';
        $kode_tingkat_peringatan = $input['kode_tingkat_peringatan'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($id === '' || $kode_grup_bisnis === '' || $kode_pelanggaran === '' || $kode_tingkat_peringatan === '') {
            $res['message'] = 'ID, kode grup bisnis, kode pelanggaran, and kode tingkat peringatan is required!';
            return $this->jsonFalse($res);
        }
        if (!GrupBisnisModel::where('kode', $kode_grup_bisnis)->exists()) {
            $res['message'] = 'Kode grup bisnis not found!';
            return $this->jsonFalse($res);
        }

        $detail = TingkatPeringatanDetailModel::where('kode_tingkat_peringatan', $kode_tingkat_peringatan)
            ->where('kode_pelanggaran', $kode_pelanggaran)
            ->first();

        if (!$detail) {
            $res['message'] = 'Tingkat peringatan detail not found!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TingkatPeringatanGrupBisnisModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Tingkat pelanggaran not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tingkat pelanggaran is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tingkat pelanggaran is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        $model->kode_grup_bisnis = $kode_grup_bisnis;
        $model->id_tingkat_peringatan_detail = $detail->id;
        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tingkat pelanggaran updated successfully';
        return $this->jsonTrue($res);
    }

    ## Body is {id}, the same as tingkat_peringatan_grup_bisnis: only inactive rows can be deleted
    public function delete_tingkat_pelanggaran(Request $request)
    {
        return $this->delete_tingkat_peringatan_grup_bisnis($request);
    }

    public function insert_tipe_akun_bank(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode, nama, level, and period month is required!';
            return $this->jsonFalse($res);
        }
        if (TipeAkunBankModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TipeAkunBankModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tipe akun bank created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tipe_akun_bank(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $level = $input['level'] ?? 0;
        $period_month = $input['period_month'] ?? 0;
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $level === '' || $period_month === '') {
            $res['message'] = 'Kode, nama, level, and period month is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TipeAkunBankModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe akun bank not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tipe akun bank is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model, 'kode'))) {
            $res['message'] = 'Tipe akun bank is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tipe akun bank updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tipe_akun_bank(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TipeAkunBankModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe akun bank not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe akun bank is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tipe akun bank is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe akun bank is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model, 'kode')) {
            $res['message'] = 'Tipe akun bank is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TipeAkunBankModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tipe akun bank';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tipe akun bank deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tipe_karyawan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $bulan = $input['bulan'] ?? 0;

        if ($kode === '' || $nama === '' || $bulan === '') {
            $res['message'] = 'Kode, nama, and bulan is required!';
            return $this->jsonFalse($res);
        }
        if (TipeKaryawanModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TipeKaryawanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tipe karyawan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tipe_karyawan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $bulan = $input['bulan'] ?? 0;
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '' || $bulan === '') {
            $res['message'] = 'Kode, nama, and bulan is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TipeKaryawanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe karyawan not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tipe karyawan is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model, 'kode'))) {
            $res['message'] = 'Tipe karyawan is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tipe karyawan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tipe_karyawan(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TipeKaryawanModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe karyawan not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe karyawan is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tipe karyawan is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe karyawan is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model, 'kode')) {
            $res['message'] = 'Tipe karyawan is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TipeKaryawanModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tipe karyawan';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tipe karyawan deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tipe_lokasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (TipeLokasiModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TipeLokasiModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tipe lokasi created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tipe_lokasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TipeLokasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe lokasi not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tipe lokasi is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tipe lokasi is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tipe lokasi updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tipe_lokasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TipeLokasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe lokasi not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe lokasi is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tipe lokasi is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe lokasi is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Tipe lokasi is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TipeLokasiModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tipe lokasi';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tipe lokasi deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tipe_organisasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (TipeOrganisasiModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TipeOrganisasiModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tipe organisasi created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tipe_organisasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TipeOrganisasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe organisasi not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tipe organisasi is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tipe organisasi is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tipe organisasi updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tipe_organisasi(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TipeOrganisasiModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe organisasi not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe organisasi is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tipe organisasi is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe organisasi is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Tipe organisasi is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TipeOrganisasiModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tipe organisasi';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tipe organisasi deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_tipe_ptkp(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (TipePTKPModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new TipePTKPModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Tipe PTKP created successfully';
        return $this->jsonTrue($res);
    }

    public function update_tipe_ptkp(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = TipePTKPModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe PTKP not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating tipe ptkp is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'Tipe PTKP is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Tipe PTKP updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_tipe_ptkp(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = TipePTKPModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Tipe PTKP not found';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe ptkp is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Tipe PTKP is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting tipe ptkp is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'Tipe PTKP is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            TipePTKPModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete tipe ptkp';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Tipe PTKP deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_unit_bisnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }
        if (UnitBisnisModel::where('kode', $kode)->exists()) {
            $res['message'] = 'Kode already exists!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = new UnitBisnisModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Unit bisnis created successfully';
        return $this->jsonTrue($res);
    }

    public function update_unit_bisnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        $nama = $input['nama'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($kode === '' || $nama === '') {
            $res['message'] = 'Kode and nama is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $model = UnitBisnisModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Unit bisnis not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating unit bisnis is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model, 'kode'))) {
            $res['message'] = 'Unit bisnis is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->aktif = $aktif;
        $model->updated_by = $nik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'Unit bisnis updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_unit_bisnis(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';

        if ($kode === '') {
            $res['message'] = 'Kode is required!';
            return $this->jsonFalse($res);
        }

        $model = UnitBisnisModel::where('kode', $kode)->first();

        if (!$model) {
            $res['message'] = 'Unit bisnis not found';
            return $this->jsonFalse($res);
        }

        ## Deleting unit bisnis is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'Unit bisnis is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting unit bisnis is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model, 'kode')) {
            $res['message'] = 'Unit bisnis is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            UnitBisnisModel::where('kode', $kode)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete unit bisnis';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Unit bisnis deleted successfully';
        return $this->jsonTrue($res);
    }

    public function insert_user(Request $request)
    {
        $input = $request->all();

        $targetNik = $input['nik'] ?? '';
        $password = $input['password'] ?? '';
        $is_ess_mobile = $input['is_ess_mobile'] ?? 0;
        $is_hris_web = $input['is_hris_web'] ?? 0;

        if ($targetNik === '' || $password === '') {
            $res['message'] = 'NIK and password is required!';
            return $this->jsonFalse($res);
        }
        if (User::where('nik', $targetNik)->exists()) {
            $res['message'] = 'User for this NIK already exists!';
            return $this->jsonFalse($res);
        }
        if (!BiodataModel::where('nik', $targetNik)->exists()) {
            $res['message'] = "NIK '{$targetNik}' is not registered in Biodata master!";
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $userNik = $this->getNik($token);

        $model = new User();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->password = Hash::make($password);
        $model->is_ess_mobile = $is_ess_mobile;
        $model->is_hris_web = $is_hris_web;
        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $userNik;
        $model->updated_by = $userNik;

        $model->save();

        $res['message'] = 'User created successfully';
        return $this->jsonTrue($res);
    }

    public function update_user(Request $request)
    {
        $input = $request->all();

        $targetNik = $input['nik'] ?? '';
        $password = $input['password'] ?? '';
        $is_ess_mobile = $input['is_ess_mobile'] ?? 0;
        $is_hris_web = $input['is_hris_web'] ?? 0;
        $remember_token = $input['remember_token'] ?? '';
        $last_login_at = $input['last_login_at'] ?? '';
        $last_login_ip = $input['last_login_ip'] ?? '';
        $aktif = $input['aktif'] ?? 1;

        if ($targetNik === '' || $password === '') {
            $res['message'] = 'NIK and password is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $userNik = $this->getNik($token);

        $model = User::where('nik', $targetNik)->first();

        if (!$model) {
            $res['message'] = 'User not found';
            return $this->jsonFalse($res);
        }

        ## Inactivating user is only allowed when no table that has foreign key to it is using it
        if ($model->aktif == 1 && $aktif == 0 && ($used_in = $this->used_by_foreign_key($model))) {
            $res['message'] = 'User is still used in ' . $used_in . ', it cannot be inactivated';
            return $this->jsonFalse($res);
        }

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->is_ess_mobile = $is_ess_mobile;
        $model->is_hris_web = $is_hris_web;
        $model->remember_token = $remember_token;
        $model->last_login_at = $last_login_at;
        $model->last_login_ip = $last_login_ip;
        $model->aktif = $aktif;
        $model->updated_by = $userNik;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->save();

        $res['message'] = 'User updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_user(Request $request)
    {
        $input = $request->all();

        $targetNik = $input['nik'] ?? '';

        if ($targetNik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }

        $model = User::where('nik', $targetNik)->first();

        if (!$model) {
            $res['message'] = 'User not found';
            return $this->jsonFalse($res);
        }

        ## Deleting user is only allowed when it is inactive (aktif = 0)
        if ($model->aktif == 1) {
            $res['message'] = 'User is still active, inactivate it first before deleting';
            return $this->jsonFalse($res);
        }

        ## Deleting user is only allowed when no table that has foreign key to it is using it
        if ($used_in = $this->used_by_foreign_key($model)) {
            $res['message'] = 'User is still used in ' . $used_in . ', it cannot be deleted';
            return $this->jsonFalse($res);
        }

        try {
            User::where('nik', $targetNik)->delete();
        } catch (Throwable $e) {
            Log::error($e);
            $res['message'] = 'Failed to delete user';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'User deleted successfully';
        return $this->jsonTrue($res);
    }
}

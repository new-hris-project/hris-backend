<?php

namespace App\Http\Controllers;

use App\Models\ActivityModel;
use App\Models\Compat\BiodataModel;
use App\Models\ExpenseModel;
use App\Models\Compat\GroupTingkatJabatanModel;
use App\Models\HotelModel;
use App\Models\KelasKamarModel;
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
use App\Models\MstHotelStarsModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportLocationTypeModel;
use App\Models\MstTransportOperatorModel;
use App\Models\MstTransportTypeModel;
use App\Models\Compat\ProvinsiModel;
use App\Models\ShiftDetailModel;
use App\Models\ShiftModel;
use App\Models\Compat\StatusPernikahanModel;
use App\Models\SaldoMedicalUsageModel;
use App\Models\TemplateMedicalDetailModel;
use App\Models\TemplateMedicalKaryawanModel;
use App\Models\TemplateMedicalModel;
use App\Models\Compat\TipeKaryawanModel;
use App\Models\TrnAkomodasiModel;
use App\Models\TrnMedicalDetailModel;
use App\Models\TrnMedicalModel;
use App\Models\TrnPlafonCutiModel;
use App\Models\TrnTransportModel;
use App\Models\User;
use App\Services\MedicalDecisionNotice;
use App\Services\MedicalSaldoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ESSController extends BaseController
{
    public function get_ess_activity(Request $request)
    {
        $input = $request->all();

        $data = ActivityModel::with([
            'agama'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_agama'] = $item->agama?->nama ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_expense(Request $request)
    {
        $input = $request->all();

        $data = ExpenseModel::with([
            'medical_type'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_medical_type'] = $item->medical_type?->medical_type ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_hotel(Request $request)
    {
        $input = $request->all();

        $data = HotelModel::with([
            'kota',
            'from_jabatan',
            'to_jabatan',
            'stars',
            'room_types.room_type'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($q) use ($input) {
                $q->where("kode", "LIKE", "%" . $input["text"] . "%")
                    ->orWhere("nama", "LIKE", "%" . $input["text"] . "%")
                    ->orWhere("kode_kota", "LIKE", "%" . $input["text"] . "%")
                    ->orWhereIn("kode_kota", ProvinsiModel::where('nama', 'LIKE', '%' . $input["text"] . '%')->pluck('kode'));

                foreach (['kota', 'kota.provinsi', 'from_jabatan', 'to_jabatan', 'stars'] as $relation) {
                    $q->orWhereHrisHas($relation, fn($r) => $r->where('nama', 'LIKE', '%' . $input["text"] . '%'));
                }
            });
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_kota'] = $item->kota?->nama ?? null;
                $formatted['nama_from_jabatan'] = $item->from_jabatan?->nama ?? null;
                $formatted['nama_to_jabatan'] = $item->to_jabatan?->nama ?? null;
                $formatted['nama_hotel_stars'] = $item->stars?->nama ?? null;
                $formatted['bintang'] = $item->stars?->bintang ?? null;
                $formatted['room_types'] = $item->room_types->map(fn($link) => [
                    'kode' => $link->kode_room_type,
                    'nama' => $link->room_type?->nama ?? null,
                ])->values();

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_kelas_kamar(Request $request)
    {
        $input = $request->all();

        $data = KelasKamarModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_medical_plafon(Request $request)
    {
        $input = $request->all();

        $data = MedicalPlafonModel::with([
            'medical_type',
            'group_tingkat_jabatan'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode_medical", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("level", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } elseif (in_array($key, ['start_date', 'end_date'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_medical_type'] = $item->medical_type?->medical_type ?? null;
                $formatted['nama_group_jabatan'] = $item->group_tingkat_jabatan?->group_jabatan ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_medical_type(Request $request)
    {
        $input = $request->all();

        $data = MedicalTypeModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("medical_type", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                // the claim forms ask the diagnosis only for these types
                $formatted['butuh_diagnosa'] = $item->needs_diagnosis();

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_shift(Request $request)
    {
        $input = $request->all();

        $data = ShiftModel::with([
            'lokasi'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00' && $raw !== '0000-00-00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_lokasi'] = $item->lokasi?->nama ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_ess_shift_detail(Request $request)
    {
        $input = $request->all();

        $data = ShiftDetailModel::with([
            'shift'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode_shift", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("hari", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_shift'] = $item->shift?->nama ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function trn_transport(Request $request)
    {
        $input = $request->all();

        $trn_transport = TrnTransportModel::with([
            'departure',
            'arrival'
        ])->whereNull('canceled_at')->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($q) use ($input) {
                $q->where('id', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('nik', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('id_dinas', 'LIKE', '%' . $input["text"] . '%');
            });
        })->orderBy('created_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $trn_transport->setCollection(
            $trn_transport->getCollection()->map(function ($item) {
                $status = match (true) {
                    (bool)$item->canceled_at => "Canceled",
                    (bool)$item->issued_at => "Issued",
                    (bool)$item->confirmed_at => "Confirmed",
                    (bool)$item->rejected_at => "Rejected",
                    (bool)$item->booking_at => "Booked",
                    default => "Pending",
                };

                return array_merge($item->toArray(), [
                    "departure_city" => $item->departure?->city_name ?? null,
                    "arrival_city" => $item->arrival?->city_name ?? null,
                    "status" => $status,
                    "tiket_file_path" => $item->file_path,
                ]);
            })
        );

        $res["total_page"] = $trn_transport->lastPage();
        $res["current_page"] = $trn_transport->currentPage();
        $res["data"] = $trn_transport->items();

        return $this->jsonTrue($res);
    }

    public function trn_transport_ongoing(Request $request)
    {
        $input = $request->all();

        $data = TrnTransportModel::with([
            'departure',
            'arrival'
        ])->whereNull('canceled_at')->whereNull('issued_at')->where(function ($q) {
            $q->whereNull('id_dinas')->orWhereIn('id_dinas', $this->approved_dinas_ids());
        })->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($q) use ($input) {
                $q->where('id', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('nik', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('id_dinas', 'LIKE', '%' . $input["text"] . '%');
            });
        })->orderBy('updated_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $status = match (true) {
                    (bool)$item->canceled_at => "Canceled",
                    (bool)$item->issued_at => "Issued",
                    (bool)$item->confirmed_at => "Confirmed",
                    (bool)$item->rejected_at => "Rejected",
                    (bool)$item->booking_at => "Booked",
                    default => "Pending",
                };

                return array_merge($item->toArray(), [
                    "departure_city" => $item->departure?->city_name ?? null,
                    "arrival_city" => $item->arrival?->city_name ?? null,
                    "status" => $status,
                    "tiket_file_path" => $item->file_path,
                ]);
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function book_transport(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $file = $input['file'] ?? '';

        if ($id === '' || $file === '') {
            $res['message'] = 'Id transport and file are required!';
            return $this->jsonFalse($res);
        }

        $trn_transport = TrnTransportModel::where('id', $id)->first();
        if (!$trn_transport) {
            $res['message'] = 'Transport not found';
            return $this->jsonFalse($res);
        }
        if ($message = $this->cannot_book($trn_transport)) {
            $res['message'] = $message;
            return $this->jsonFalse($res);
        }

        $path = $this->replace_trn_file($file, $id, 'booked_transport_file', $trn_transport->booking_file_path);

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $trn_transport->booking_file_path = $path;
        $trn_transport->booking_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_transport->booking_by = $nik;
        $this->reset_confirmation($trn_transport);
        $trn_transport->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_transport->updated_by = $nik;
        $trn_transport->save();

        $res['message'] = 'Transport booked successfully!';
        return $this->jsonTrue($res);
    }

    public function issued_transport(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $file = $input['file'] ?? '';
        $harga_tiket = $input['harga_tiket'] ?? '';
        $nomor_tiket = $input['nomor_tiket'] ?? '';

        if ($id === '' || $file === '' || $harga_tiket === '' || $nomor_tiket === '') {
            $res['message'] = 'ID transport, file, harga tiket, and nomor tiket are required!';
            return $this->jsonFalse($res);
        }

        $trn_transport = TrnTransportModel::where('id', $id)->first();
        if (!$trn_transport) {
            $res['message'] = 'Transport not found';
            return $this->jsonFalse($res);
        }
        if ($trn_transport->canceled_at) {
            $res['message'] = 'Transport has been canceled';
            return $this->jsonFalse($res);
        }
        if (!$trn_transport->booking_at || !$trn_transport->confirmed_at) {
            $res['message'] = 'Transport must be booked and confirmed by the user';
            return $this->jsonFalse($res);
        }

        $path = $this->replace_trn_file($file, $id, 'issued_transport_file', $trn_transport->file_path);

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $trn_transport->file_path = $path;
        $trn_transport->issued_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_transport->issued_by = $nik;
        $trn_transport->harga_tiket = $harga_tiket;
        $trn_transport->nomor_tiket = $nomor_tiket;
        $trn_transport->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_transport->updated_by = $nik;
        $trn_transport->save();

        $res['message'] = 'Transport issued successfully';
        return $this->jsonTrue($res);
    }

    public function trn_akomodasi(Request $request)
    {
        $input = $request->all();

        $data = TrnAkomodasiModel::with([
            'hotel'
        ])->whereNull('canceled_at')->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($q) use ($input) {
                $q->where('id', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('nik', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('id_dinas', 'LIKE', '%' . $input["text"] . '%');
            });
        })->orderBy('created_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $status = match (true) {
                    (bool)$item->canceled_at => "Canceled",
                    (bool)$item->issued_at => "Issued",
                    (bool)$item->confirmed_at => "Confirmed",
                    (bool)$item->rejected_at => "Rejected",
                    (bool)$item->booking_at => "Booked",
                    default => "Pending",
                };

                return array_merge($item->toArray(), [
                    "id" => (string)$item->id,
                    "id_dinas" => $item->id_dinas ? (string)$item->id_dinas : null,
                    "id_hotel" => $item->hotel?->kode ? (string)$item->hotel->kode : null,
                    "nama_hotel" => $item->hotel?->nama ?? null,
                    "status" => $status,
                    "tiket_file_path" => $item->file_path,
                ]);
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function trn_akomodasi_ongoing(Request $request)
    {
        $input = $request->all();

        $data = TrnAkomodasiModel::with([
            'hotel'
        ])->whereNull('canceled_at')->whereNull('issued_at')->where(function ($q) {
            $q->whereNull('id_dinas')->orWhereIn('id_dinas', $this->approved_dinas_ids());
        })->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($q) use ($input) {
                $q->where('id', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('nik', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('id_dinas', 'LIKE', '%' . $input["text"] . '%');
            });
        })->orderBy('updated_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $status = match (true) {
                    (bool)$item->canceled_at => "Canceled",
                    (bool)$item->issued_at => "Issued",
                    (bool)$item->confirmed_at => "Confirmed",
                    (bool)$item->rejected_at => "Rejected",
                    (bool)$item->booking_at => "Booked",
                    default => "Pending",
                };

                return array_merge($item->toArray(), [
                    "id" => (string)$item->id,
                    "id_dinas" => $item->id_dinas ? (string)$item->id_dinas : null,
                    "id_hotel" => $item->hotel?->kode ? (string)$item->hotel->kode : null,
                    "nama_hotel" => $item->hotel?->nama ?? null,
                    "status" => $status,
                    "tiket_file_path" => $item->file_path,
                ]);
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function book_akomodasi(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $file = $input['file'] ?? '';

        if ($id === '' || $file === '') {
            $res['message'] = 'ID akomodasi and file are required!';
            return $this->jsonFalse($res);
        }

        $trn_akomodasi = TrnAkomodasiModel::with('hotel')->where('id', $id)->first();
        if (!$trn_akomodasi) {
            $res['message'] = 'Accommodation not found';
            return $this->jsonFalse($res);
        }
        if ($message = $this->cannot_book($trn_akomodasi)) {
            $res['message'] = $message;
            return $this->jsonFalse($res);
        }

        $path = $this->replace_trn_file($file, $id, 'booked_akomodasi_photo', $trn_akomodasi->booking_file_path);

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $trn_akomodasi->booking_file_path = $path;
        $trn_akomodasi->booking_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_akomodasi->booking_by = $nik;
        $this->reset_confirmation($trn_akomodasi);
        $trn_akomodasi->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_akomodasi->updated_by = $nik;
        $trn_akomodasi->save();

        $res['message'] = 'Accommodation booked successfully';
        return $this->jsonTrue($res);
    }

    public function issued_akomodasi(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $file = $input['file'] ?? '';
        // web mengirim harga_tiket; harga tetap diterima untuk pemanggil lama
        $harga = (string)($input['harga'] ?? $input['harga_tiket'] ?? '');
        $nomor_tiket = (string)($input['nomor_tiket'] ?? '');

        if ($id === '' || $file === '') {
            $res['message'] = 'ID akomodasi and file are required!';
            return $this->jsonFalse($res);
        }

        $trn_akomodasi = TrnAkomodasiModel::where('id', $id)->first();
        if (!$trn_akomodasi) {
            $res['message'] = 'Accommodation not found';
            return $this->jsonFalse($res);
        }
        // hotel partner cukup upload GL; hotel lain wajib nomor dan harga
        if (!$trn_akomodasi->kode_hotel && ($harga === '' || $nomor_tiket === '')) {
            $res['message'] = 'Harga and nomor tiket are required!';
            return $this->jsonFalse($res);
        }
        if ($trn_akomodasi->canceled_at) {
            $res['message'] = 'Accommodation has been canceled';
            return $this->jsonFalse($res);
        }
        // hotel partner maupun bukan: booking HR -> konfirmasi karyawan -> issue
        if (!$trn_akomodasi->booking_at || !$trn_akomodasi->confirmed_at) {
            $res['message'] = 'Accommodation must be booked and confirmed by the user';
            return $this->jsonFalse($res);
        }

        $path = $this->replace_trn_file($file, $id, 'issued_akomodasi_file', $trn_akomodasi->file_path);

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $trn_akomodasi->file_path = $path;
        $trn_akomodasi->harga_tiket = $harga === '' ? null : $harga;
        $trn_akomodasi->nomor_tiket = $nomor_tiket === '' ? null : $nomor_tiket;
        $trn_akomodasi->issued_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_akomodasi->issued_by = $nik;
        $trn_akomodasi->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $trn_akomodasi->updated_by = $nik;
        $trn_akomodasi->save();

        $res['message'] = 'Accommodation issued successfully';
        return $this->jsonTrue($res);
    }

    public function trn_medical(Request $request): void
    {
        $input = $request->all();
        $nik = trim((string) $this->getNik($request->bearerToken()));
        if ($nik === '') {
            $this->jsonFalse(['message' => 'Authentication is required']);
        }

        $data = TrnMedicalModel::with([
            'detail.expense',
            'image',
            'medical_type',
            'keluarga',
            'biodata.riwayat_detail_perusahaan.detail_perusahaan.perusahaan',
            'biodata.riwayat_tingkat_jabatan',
            'biodata.riwayat_posisi.trn_posisi.posisi'
        ])->where('nik', $nik)->whereNull('canceled_at')->where(function ($query) {
            $query->whereNotNull('approved_hrd_at')->orWhereNotNull('rejected_hrd_at');
        })->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($q) use ($input) {
                $q->where('id', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('nik', 'LIKE', '%' . $input["text"] . '%')
                    ->orWhere('id_dinas', 'LIKE', '%' . $input["text"] . '%');
            });
        })->orderBy('created_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        ## room limit per day of each claim's template line (inpatient prorate), for the detail view
        $batas_kamar = $this->batas_kamar_klaim($data->getCollection());
        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($batas_kamar) {
                $status = match (true) {
                    (bool)$item->canceled_at => "Canceled",
                    (bool)$item->rejected_hrd_at || (bool)$item->rejected_superior_at => "Rejected",
                    (bool)$item->approved_hrd_at => "Approved by HR",
                    (bool)$item->approved_superior_at => "Approved",
                    default => "Pending",
                };

                return array_merge($item->toArray(), [
                    "id" => (string)$item->id,
                    "id_medical_type" => (string)$item->kode_medical_type,
                    "medical_type" => $item->medical_type?->medical_type ?? null,
                    "id_keluarga" => $item->id_keluarga ? (string)$item->id_keluarga : null,
                    "nama_pasien" => $item->keluarga?->nama_keluarga ?? $item->biodata?->nama,
                    "hubungan_keluarga" => $item->keluarga?->relasi ?? null,
                    "nama_perusahaan" => $item->biodata?->riwayat_detail_perusahaan?->detail_perusahaan?->perusahaan?->nama ?? null,
                    "tingkat_jabatan" => $item->biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan ?? null,
                    "nama_jabatan" => $item->biodata?->riwayat_posisi?->trn_posisi?->posisi?->nama ?? null,
                    "batas_biaya_kamar" => $batas_kamar[(string)$item->id] ?? null,
                    "status" => $status,
                    "created_at" => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                    "detail" => $item->detail->map(function ($detailItem) {
                        return [
                            "id" => (string)$detailItem->id,
                            "id_expense" => (string)$detailItem->kode_expense,
                            "expense" => $detailItem->expense?->nama ?? null,
                            "jumlah_klaim" => (string)$detailItem->jumlah_klaim,
                            "deskripsi" => $detailItem->deskripsi,
                        ];
                    }),
                    "image" => $item->image->pluck('image_path'),
                ]);
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        $this->jsonTrue($res);
    }

    public function trn_medical_ongoing(Request $request)
    {
        $input = $request->all();

        $data = TrnMedicalModel::with([
            'detail.expense',
            'image',
            'medical_type',
            'keluarga',
            'biodata.riwayat_detail_perusahaan.detail_perusahaan.perusahaan',
            'biodata.riwayat_tingkat_jabatan',
            'biodata.riwayat_posisi.trn_posisi.posisi'
        ])->whereNull('canceled_at')
            ->whereNotNull("approved_superior_at")
            ->whereNull("approved_hrd_at")
            ->whereNull("rejected_hrd_at")
            ->when(isset($input["text"]), function ($query) use ($input) {
                $query->where(function ($q) use ($input) {
                    $q->where('id', 'LIKE', '%' . $input["text"] . '%')
                        ->orWhere('nik', 'LIKE', '%' . $input["text"] . '%')
                        ->orWhere('id_dinas', 'LIKE', '%' . $input["text"] . '%');
                });
            })->orderBy('updated_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        ## room limit per day of each claim's template line (inpatient prorate), for the detail view
        $batas_kamar = $this->batas_kamar_klaim($data->getCollection());
        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($batas_kamar) {
                $status = match (true) {
                    (bool)$item->canceled_at => "Canceled",
                    (bool)$item->rejected_hrd_at || (bool)$item->rejected_superior_at => "Rejected",
                    (bool)$item->approved_hrd_at => "Approved by HR",
                    (bool)$item->approved_superior_at => "Approved",
                    default => "Pending",
                };

                return array_merge($item->toArray(), [
                    "id" => (string)$item->id,
                    "id_medical_type" => (string)$item->kode_medical_type,
                    "medical_type" => $item->medical_type?->medical_type ?? null,
                    "id_keluarga" => $item->id_keluarga ? (string)$item->id_keluarga : null,
                    "nama_pasien" => $item->keluarga?->nama_keluarga ?? $item->biodata?->nama,
                    "hubungan_keluarga" => $item->keluarga?->relasi ?? null,
                    "nama_perusahaan" => $item->biodata?->riwayat_detail_perusahaan?->detail_perusahaan?->perusahaan?->nama ?? null,
                    "tingkat_jabatan" => $item->biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan ?? null,
                    "nama_jabatan" => $item->biodata?->riwayat_posisi?->trn_posisi?->posisi?->nama ?? null,
                    "batas_biaya_kamar" => $batas_kamar[(string)$item->id] ?? null,
                    "status" => $status,
                    "created_at" => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                    "detail" => $item->detail->map(function ($detailItem) {
                        return [
                            "id" => (string)$detailItem->id,
                            "id_expense" => (string)$detailItem->kode_expense,
                            "expense" => $detailItem->expense?->nama ?? null,
                            "jumlah_klaim" => (string)$detailItem->jumlah_klaim,
                            "deskripsi" => $detailItem->deskripsi,
                        ];
                    }),
                    "image" => $item->image->pluck('image_path'),
                ]);
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }


    // Copied from api-hris (ESSController, d91fdc6f) for the HRIS Medical module (the user, 10-12-2026), without the data scope of api-hris.
    /**
     * GET /report_medical_rekap?from=&to=&kode_perusahaan=&kode_department=&text= (Medical Recap, 2026-11-29): the "Rekap" sheet
     * of the monthly medical recap. Claims approved by HR (not canceled) REQUESTED (created_at) in [from, to] (default: the
     * payroll period, the 12th of last month to the 11th of this month). One row per employee and pembayaran muka (Employee /
     * Perusahaan), so the amount paid to the employee stays apart from what the company paid first: company, job level,
     * diagnoses, the paid amount (adjusted, else claimed) per medical type of mst_medical_type, and the total.
     * Rawat Jalan of an employee on a ship (location code starting with SS) goes to its own column "Rawat Jalan Shipping".
     * kode_perusahaan / kode_department filter on the employee's latest company and department; filter_options lists the
     * companies and departments found in the period before those filters.
     */
    public function report_medical_rekap(Request $request): void
    {
        $input = $request->all();
        $now = Carbon::now();
        $default_from = $now->copy()->subMonthNoOverflow()->day(12)->startOfDay();
        $from = isset($input['from']) && Carbon::hasFormat((string) $input['from'], 'Y-m-d')
            ? Carbon::parse($input['from'])->startOfDay() : $default_from;
        $to = isset($input['to']) && Carbon::hasFormat((string) $input['to'], 'Y-m-d')
            ? Carbon::parse($input['to'])->endOfDay() : $default_from->copy()->addMonthNoOverflow()->subDay()->endOfDay();
        $text = trim((string) ($input['text'] ?? ''));
        $company = trim((string) ($input['kode_perusahaan'] ?? ''));
        $department = trim((string) ($input['kode_department'] ?? ''));

        // columns: the medical types of the master, Rawat Jalan split for ship crews
        $types = collect();
        foreach (MedicalTypeModel::query()->orderBy('kode')->get(['kode', 'medical_type']) as $t) {
            $types->push(['kode' => $t->kode, 'nama' => $t->medical_type]);
            if (strtolower(trim((string) $t->medical_type)) === 'rawat jalan') {
                $types->push(['kode' => $t->kode.'_SS', 'nama' => $t->medical_type.' Shipping']);
            }
        }
        $keys = $types->pluck('kode')->all();

        $claims = TrnMedicalModel::query()
            ->whereNull('canceled_at')->whereNotNull('approved_hrd_at')
            ->whereBetween('created_at', [$from, $to])
            ->when($text !== '', function ($q) use ($text) {
                $like = '%'.$text.'%';
                $q->where(fn ($q) => $q->where('nik', 'like', $like)->orWhereHrisHas('biodata', fn ($b) => $b->where('nama', 'like', $like)));
            })
            ->with([
                'biodata.riwayat_detail_perusahaan.detail_perusahaan.perusahaan',
                'biodata.riwayat_tingkat_jabatan',
                'biodata.riwayat_posisi.trn_posisi.trn_department.department',
            ])
            ->orderBy('created_at')->get();

        $who = function ($m) {
            $dp = $m->biodata?->riwayat_detail_perusahaan?->detail_perusahaan;
            $dept = $m->biodata?->riwayat_posisi?->trn_posisi?->trn_department;

            return [
                'kode_perusahaan' => $dp?->kode_perusahaan,
                'perusahaan' => $dp?->perusahaan?->nama,
                'kode_lokasi' => $dp?->kode_lokasi,
                'kode_department' => $dept?->kode_department,
                'department' => $dept?->department?->nama,
            ];
        };

        $options = ['perusahaan' => [], 'department' => []];
        foreach ($claims as $m) {
            $w = $who($m);
            if ($w['kode_perusahaan']) $options['perusahaan'][$w['kode_perusahaan']] = $w['perusahaan'] ?? $w['kode_perusahaan'];
            if ($w['kode_department']) $options['department'][$w['kode_department']] = $w['department'] ?? $w['kode_department'];
        }

        $claims = $claims->filter(function ($m) use ($who, $company, $department) {
            $w = $who($m);

            return ($company === '' || $w['kode_perusahaan'] === $company) && ($department === '' || $w['kode_department'] === $department);
        });

        $totals = array_fill_keys($keys, 0);
        $rows = $claims->groupBy(fn ($m) => $m->nik.'|'.($m->pembayaran_muka ?? ''))->map(function ($items) use ($keys, $who, &$totals) {
            $first = $items->first();
            $w = $who($first);
            $per_type = array_fill_keys($keys, 0);
            foreach ($items as $m) {
                $paid = (int) ($m->klaim_total_penyesuaian ?? $m->klaim_total ?? 0);
                $key = $m->kode_medical_type;
                if (isset($per_type[$key.'_SS']) && str_starts_with(strtoupper((string) $who($m)['kode_lokasi']), 'SS')) {
                    $key .= '_SS';
                }
                $per_type[$key] = ($per_type[$key] ?? 0) + $paid;
                $totals[$key] = ($totals[$key] ?? 0) + $paid;
            }

            return [
                'nik' => (string) $first->nik,
                'nama' => $first->biodata?->nama,
                'perusahaan' => $w['perusahaan'],
                'department' => $w['department'],
                'gol' => $first->biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan,
                'diagnosa' => $items->pluck('diagnosa')->filter()->unique()->implode('; '),
                'pembayaran_muka' => $first->pembayaran_muka,
                'jumlah_klaim' => $items->count(),
                'per_type' => $per_type,
                'total' => array_sum($per_type),
            ];
        })->sortBy([['perusahaan', 'asc'], ['nama', 'asc'], ['pembayaran_muka', 'asc']])->values();

        asort($options['perusahaan']);
        asort($options['department']);
        $res['data'] = $rows->all();
        $res['types'] = $types->all();
        $res['totals'] = $totals;
        $res['grand_total'] = array_sum($totals);
        $res['from'] = $from->format('Y-m-d');
        $res['to'] = $to->format('Y-m-d');
        $res['filter_options'] = [
            'perusahaan' => collect($options['perusahaan'])->map(fn ($nama, $kode) => ['kode' => (string) $kode, 'nama' => $nama])->values(),
            'department' => collect($options['department'])->map(fn ($nama, $kode) => ['kode' => (string) $kode, 'nama' => $nama])->values(),
        ];

        $this->jsonTrue($res);
    }

    // Status of a medical claim for the HRIS lists: the key filters GET /medical_claim_list, same order as its timeline.
    private const MEDICAL_STATUSES = ['pending_superior', 'waiting_om', 'approved', 'rejected', 'canceled'];

    private function medical_status_scope($query, string $status)
    {
        return match ($status) {
            'pending_superior' => $query->whereNull('canceled_at')->whereNull('approved_superior_at')->whereNull('rejected_superior_at')->whereNull('rejected_hrd_at'),
            'waiting_om' => $query->whereNull('canceled_at')->whereNotNull('approved_superior_at')->whereNull('approved_hrd_at')->whereNull('rejected_hrd_at'),
            'approved' => $query->whereNull('canceled_at')->whereNotNull('approved_hrd_at'),
            'rejected' => $query->whereNull('canceled_at')->where(fn ($q) => $q->whereNotNull('rejected_superior_at')->orWhereNotNull('rejected_hrd_at')),
            'canceled' => $query->whereNotNull('canceled_at'),
            default => $query,
        };
    }

    /**
     * GET /medical_claim_list?status=&mine=&text=&page=&limit= (Medical Process and Medical Request, 2026-11-29).
     * status = one of MEDICAL_STATUSES or empty for all; mine=1 = claims the user submitted (created_by), else every claim.
     * Rows as trn_medical_ongoing plus nik, nama_karyawan, status_key and the people of the timeline. summary = count per
     * status and approved_month_total (adjusted claim approved this month) for the same mine / text.
     */
    public function medical_claim_list(Request $request): void
    {
        $input = $request->all();
        $nik = trim((string) $this->getNik($request->bearerToken()));
        $status = (string) ($input['status'] ?? '');
        if ($status !== '' && ! in_array($status, self::MEDICAL_STATUSES, true)) {
            $this->jsonFalse(['message' => 'Status must be one of: '.implode(', ', self::MEDICAL_STATUSES)]);
        }
        // Medical Request without Medical Process (ess_medical_claim.view) only sees the claims the user created.
        // HRIS (Hris\MedicalController) sends mine=1 when the user holds Medical Request without Medical Process.
        $mine = filter_var($input['mine'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // the server decides too (10-12-2026): a caller without Medical Process (ess_medical_claim.view) only gets the claims
        // it created, also when it calls this API directly instead of through HRIS (claims hold diagnoses)
        if (! $mine && ! app(\App\Services\AccessKeyService::class)->holds_any($nik, ['hris_web.ess.ess_medical_claim.view'])) {
            $mine = true;
        }
        $text = trim((string) ($input['text'] ?? ''));
        $limit = min(max((int) ($input['limit'] ?? 10), 1), 200);

        $base = fn () => TrnMedicalModel::query()
            ->when($mine, fn ($q) => $q->where('created_by', $nik))
            ->when($text !== '', function ($q) use ($text) {
                $like = '%'.$text.'%';
                $q->where(fn ($q) => $q->where('id', 'like', $like)->orWhere('nik', 'like', $like)
                    ->orWhereHrisHas('biodata', fn ($b) => $b->where('nama', 'like', $like)));
            });

        $data = $this->medical_status_scope($base(), $status)->with([
            'detail.expense',
            'image',
            'medical_type',
            'keluarga',
            'biodata.riwayat_detail_perusahaan.detail_perusahaan.perusahaan',
            'biodata.riwayat_tingkat_jabatan',
            'biodata.riwayat_posisi.trn_posisi.posisi',
        // Newest first everywhere (UAT 2026-12-04); a queue sorts by when the claim reached it (updated_at).
        ])->orderBy($status === 'waiting_om' || $status === 'pending_superior' ? 'updated_at' : 'created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($limit);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $batas_kamar = $this->batas_kamar_klaim($data->getCollection());
        $people = collect($data->items())->flatMap(fn ($m) => [$m->created_by, $m->approved_superior_by, $m->rejected_superior_by,
            $m->approved_hrd_by, $m->rejected_hrd_by, $m->canceled_by])->filter()->unique()->values();
        $names = $people->isEmpty() ? collect() : BiodataModel::whereIn('nik', $people)->pluck('nama', 'nik');
        $name = fn ($n) => $n ? ($names[$n] ?? $n) : null;

        $rows = collect($data->items())->map(function ($item) use ($batas_kamar, $name) {
            $status_key = match (true) {
                (bool) $item->canceled_at => 'canceled',
                (bool) $item->rejected_hrd_at || (bool) $item->rejected_superior_at => 'rejected',
                (bool) $item->approved_hrd_at => 'approved',
                (bool) $item->approved_superior_at => 'waiting_om',
                default => 'pending_superior',
            };

            return array_merge($item->toArray(), [
                'id' => (string) $item->id,
                'nik' => $item->nik,
                'nama_karyawan' => $item->biodata?->nama,
                'id_medical_type' => (string) $item->kode_medical_type,
                'medical_type' => $item->medical_type?->medical_type ?? null,
                'id_keluarga' => $item->id_keluarga ? (string) $item->id_keluarga : null,
                'nama_pasien' => $item->keluarga?->nama_keluarga ?? $item->biodata?->nama,
                'hubungan_keluarga' => $item->keluarga?->relasi ?? null,
                'nama_perusahaan' => $item->biodata?->riwayat_detail_perusahaan?->detail_perusahaan?->perusahaan?->nama ?? null,
                'tingkat_jabatan' => $item->biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan ?? null,
                'nama_jabatan' => $item->biodata?->riwayat_posisi?->trn_posisi?->posisi?->nama ?? null,
                'batas_biaya_kamar' => $batas_kamar[(string) $item->id] ?? null,
                'status' => match ($status_key) {
                    'canceled' => 'Canceled',
                    'rejected' => 'Rejected',
                    'approved' => 'Approved by HR',
                    'waiting_om' => 'Approved',
                    default => 'Pending',
                },
                'status_key' => $status_key,
                'nama_created_by' => $name($item->created_by),
                'nama_approved_superior_by' => $name($item->approved_superior_by),
                'nama_rejected_superior_by' => $name($item->rejected_superior_by),
                'nama_approved_hrd_by' => $name($item->approved_hrd_by),
                'nama_rejected_hrd_by' => $name($item->rejected_hrd_by),
                'nama_canceled_by' => $name($item->canceled_by),
                'created_at' => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                'detail' => $item->detail->map(fn ($d) => [
                    'id' => (string) $d->id,
                    'id_expense' => (string) $d->kode_expense,
                    'expense' => $d->expense?->nama ?? null,
                    'jumlah_klaim' => (string) $d->jumlah_klaim,
                    'deskripsi' => $d->deskripsi,
                ]),
                'image' => $item->image->pluck('image_path'),
            ]);
        });

        $summary = [];
        foreach (self::MEDICAL_STATUSES as $key) {
            $summary[$key] = $this->medical_status_scope($base(), $key)->count();
        }
        $month = Carbon::now()->startOfMonth();
        $summary['approved_month_total'] = (int) $this->medical_status_scope($base(), 'approved')
            ->where('approved_hrd_at', '>=', $month)->where('approved_hrd_at', '<', $month->copy()->addMonth())
            ->sum(DB::raw('COALESCE(klaim_total_penyesuaian, klaim_total)'));
        $summary['approved_month_count'] = $this->medical_status_scope($base(), 'approved')
            ->where('approved_hrd_at', '>=', $month)->where('approved_hrd_at', '<', $month->copy()->addMonth())->count();

        $res['data'] = $rows->values()->all();
        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['total'] = $data->total();
        $res['summary'] = $summary;

        $this->jsonTrue($res);
    }

    public function approved_medical(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $klaim_penyesuaian = $input['klaim_penyesuaian'] ?? '';

        if ($id === '' || $klaim_penyesuaian === '') {
            $res['message'] = 'ID medical and klaim penyesuaian are required!';
            return $this->jsonFalse($res);
        }

        $trn_medical = TrnMedicalModel::where('id', $id)->first();
        if (!$trn_medical) {
            $res['message'] = 'Medical not found';
            return $this->jsonFalse($res);
        }

        if (!is_numeric($klaim_penyesuaian) || $klaim_penyesuaian < 0) {
            $res['message'] = 'Klaim penyesuaian is invalid!';
            return $this->jsonFalse($res);
        }
        if ($this->medical_is_closed($trn_medical)) {
            $res['message'] = 'Medical has been canceled or rejected';
            return $this->jsonFalse($res);
        }

        if ($trn_medical->approved_hrd_at) {
            $res['message'] = 'Medical has already been approved';
            return $this->jsonFalse($res);
        }

        // the screen shows the decision only after the superior approved (16-12-2026)
        if (! $trn_medical->approved_superior_at) {
            $res['message'] = 'Medical is still waiting for the superior';
            return $this->jsonFalse($res);
        }

        // klaim dari saldo template: aturan dicek ulang (mis. anak sudah menikah sejak submit), gagal = approve diblokir dengan alasannya, klaim tidak otomatis ditolak
        $batas_klaim = $this->cek_ulang_klaim_template($trn_medical, $template, $reason);
        if ($template && $batas_klaim === null) {
            $res['message'] = 'Medical cannot be approved: ' . $reason;
            return $this->jsonFalse($res);
        }
        if ($template && $klaim_penyesuaian > $batas_klaim) {
            $res['message'] = 'Klaim penyesuaian exceeds the claim total after the template caps (' . $batas_klaim . ')';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $connection = DB::connection('ess_transaction');
        try {
            $connection->beginTransaction();

            $trn_medical->klaim_total_penyesuaian = $klaim_penyesuaian;
            $trn_medical->approved_hrd_at = Carbon::now()->format('Y-m-d H:i:s');
            $trn_medical->approved_hrd_by = $nik;
            $trn_medical->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $trn_medical->updated_by = $nik;
            $trn_medical->save();

            // saldo medical mengikuti klaim penyesuaian
            if (app(MedicalSaldoService::class)->adjust($trn_medical, (float)$klaim_penyesuaian, $nik) > 0) {
                $connection->rollBack();
                $res['message'] = 'Klaim penyesuaian exceeds the remaining medical plafon';
                return $this->jsonFalse($res);
            }

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to approve medical';
            return $this->jsonFalse($res);
        }

        MedicalDecisionNotice::send((string) $trn_medical->id, MedicalDecisionNotice::APPROVED, (string) $nik);
        $res['message'] = 'Medical approved successfully';
        return $this->jsonTrue($res);
    }

    public function rejected_medical(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $reason = $input['reason'] ?? '';

        if ($id === '' || $reason === '') {
            $res['message'] = 'ID medical and reason are required!';
            return $this->jsonFalse($res);
        }

        $trn_medical = TrnMedicalModel::where('id', $id)->first();
        if (!$trn_medical) {
            $res['message'] = 'Medical not found';
            return $this->jsonFalse($res);
        }

        // a screen that is not up to date must not reject a claim that is already decided: its balance was given back (16-12-2026)
        if ($this->medical_is_closed($trn_medical)) {
            $res['message'] = 'Medical has been canceled or rejected';
            return $this->jsonFalse($res);
        }
        if ($trn_medical->approved_hrd_at) {
            $res['message'] = 'Medical has already been approved';
            return $this->jsonFalse($res);
        }
        // the screen shows the decision only after the superior approved (16-12-2026)
        if (! $trn_medical->approved_superior_at) {
            $res['message'] = 'Medical is still waiting for the superior';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $connection = DB::connection('ess_transaction');
        try {
            $connection->beginTransaction();

            $trn_medical->rejected_hrd_at = Carbon::now()->format('Y-m-d H:i:s');
            $trn_medical->rejected_hrd_by = $nik;
            $trn_medical->rejected_hrd_reason = $reason;
            $trn_medical->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $trn_medical->updated_by = $nik;
            $trn_medical->save();

            // kembalikan saldo medical, sekaligus kosongkan last_claim Frame / Lens
            app(MedicalSaldoService::class)->release($trn_medical, $nik);

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to reject medical';
            return $this->jsonFalse($res);
        }

        MedicalDecisionNotice::send((string) $trn_medical->id, MedicalDecisionNotice::REJECTED, (string) $nik);
        $res['message'] = 'Medical rejected successfully';
        return $this->jsonTrue($res);
    }

    public function update_medical_detail(Request $request)
    {
        $input = $request->all();

        $data_items = $input['data'] ?? [];
        if (empty($data_items)) {
            $res['message'] = 'Data is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $connection = DB::connection('ess_transaction');
        try {
            $connection->beginTransaction();

            $id_trn_medical = null;

            foreach ($data_items as $data) {
                $data = (object)$data;
                $id = $data->id ?? '';

                if ($id === '') {
                    $connection->rollBack();
                    $res['message'] = 'Medical detail ID is required!';
                    return $this->jsonFalse($res);
                }

                $trn_medical_detail = TrnMedicalDetailModel::where('id', $id)->first();
                if (!$trn_medical_detail) {
                    $connection->rollBack();
                    $res['message'] = 'Medical detail not found';
                    return $this->jsonFalse($res);
                }

                $id_trn_medical = $trn_medical_detail->id_trn_medical;

                $trn_medical_detail->kode_expense = $data->id_expense ?? $trn_medical_detail->kode_expense;
                $trn_medical_detail->jumlah_klaim = $data->jumlah_klaim ?? $trn_medical_detail->jumlah_klaim;
                $trn_medical_detail->deskripsi = $data->deskripsi ?? $trn_medical_detail->deskripsi;
                $trn_medical_detail->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                $trn_medical_detail->updated_by = $nik;
                $trn_medical_detail->save();
            }

            $trn_medical = TrnMedicalModel::with('detail')->where('id', $id_trn_medical)->first();
            ## the HR approval fixed the amount (payroll pays it), lines can no longer change
            if ($trn_medical && isset($trn_medical->approved_hrd_at)) {
                $connection->rollBack();
                $res['message'] = 'Medical has already been approved by HR';
                return $this->jsonFalse($res);
            }
            if ($trn_medical) {
                $price = array_sum($trn_medical->detail->pluck("jumlah_klaim")->toArray());

                // klaim dari saldo template: expense harus tetap di whitelist dan total mengikuti cap per item
                if (!$this->medical_is_closed($trn_medical)) {
                    $batas_klaim = $this->cek_ulang_klaim_template($trn_medical, $template, $reason);
                    if ($template && $batas_klaim === null) {
                        $connection->rollBack();
                        $res['message'] = $reason;
                        return $this->jsonFalse($res);
                    }
                    if ($template) {
                        $price = $batas_klaim;
                    }
                }

                $trn_medical->klaim_total = $price;
                $trn_medical->klaim_total_penyesuaian = $price;
                $trn_medical->save();

                // saldo medical mengikuti total klaim yang baru, kecuali klaim yang sudah dibatalkan / ditolak (saldonya sudah dikembalikan)
                if (!$this->medical_is_closed($trn_medical) && app(MedicalSaldoService::class)->adjust($trn_medical, (float)$price, $nik) > 0) {
                    $connection->rollBack();
                    $res['message'] = 'Total klaim exceeds the remaining medical plafon';
                    return $this->jsonFalse($res);
                }
            }

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Update medical detail failed';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Medical detail updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_medical_detail(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        if ($id === '') {
            $res['message'] = 'Medical detail ID is required!';
            return $this->jsonFalse($res);
        }

        $token = $request->bearerToken();
        $nik = $this->getNik($token);

        $connection = DB::connection('ess_transaction');
        try {
            $connection->beginTransaction();

            $trn_medical_detail = TrnMedicalDetailModel::where('id', $id)->first();
            if (!$trn_medical_detail) {
                $connection->rollBack();
                $res['message'] = 'Medical detail not found';
                return $this->jsonFalse($res);
            }

            $id_trn_medical = $trn_medical_detail->id_trn_medical;
            $trn_medical_detail->delete();

            $trn_medical = TrnMedicalModel::with('detail')->where('id', $id_trn_medical)->first();
            ## the HR approval fixed the amount (payroll pays it), lines can no longer change
            if ($trn_medical && isset($trn_medical->approved_hrd_at)) {
                $connection->rollBack();
                $res['message'] = 'Medical has already been approved by HR';
                return $this->jsonFalse($res);
            }
            if ($trn_medical) {
                $price = array_sum($trn_medical->detail->pluck("jumlah_klaim")->toArray());

                // klaim dari saldo template: expense harus tetap di whitelist dan total mengikuti cap per item
                if (!$this->medical_is_closed($trn_medical)) {
                    $batas_klaim = $this->cek_ulang_klaim_template($trn_medical, $template, $reason);
                    if ($template && $batas_klaim === null) {
                        $connection->rollBack();
                        $res['message'] = $reason;
                        return $this->jsonFalse($res);
                    }
                    if ($template) {
                        $price = $batas_klaim;
                    }
                }

                $trn_medical->klaim_total = $price;
                $trn_medical->klaim_total_penyesuaian = $price;
                $trn_medical->save();

                // saldo medical mengikuti total klaim yang baru, kecuali klaim yang sudah dibatalkan / ditolak (saldonya sudah dikembalikan)
                if (!$this->medical_is_closed($trn_medical) && app(MedicalSaldoService::class)->adjust($trn_medical, (float)$price, $nik) > 0) {
                    $connection->rollBack();
                    $res['message'] = 'Total klaim exceeds the remaining medical plafon';
                    return $this->jsonFalse($res);
                }
            }

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to delete medical detail';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Medical detail deleted successfully';
        return $this->jsonTrue($res);
    }

    ## HR revises a claim before the HR approval (web-hris Medical Process): its lines (add / change / remove, at least one), days
    ## and room cost per day. Body: id, hari, actual_biaya_kamar, detail: [{id (empty = new line), id_expense, jumlah_klaim, deskripsi}];
    ## lines missing from detail are removed. The total is counted again with the template rules (expense whitelist, item caps, room
    ## prorate) and the medical balance follows it. Refused once HR approved, or when the claim is canceled / rejected
    public function revise_medical(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        $detail = $input['detail'] ?? [];
        if ($id === '' || !is_array($detail) || count($detail) === 0) {
            $res['message'] = 'ID medical and at least one detail line are required!';
            return $this->jsonFalse($res);
        }

        $trn_medical = TrnMedicalModel::with('detail')->where('id', $id)->first();
        if (!$trn_medical) {
            $res['message'] = 'Medical not found';
            return $this->jsonFalse($res);
        }
        if ($this->medical_is_closed($trn_medical)) {
            $res['message'] = 'Medical has been canceled or rejected';
            return $this->jsonFalse($res);
        }
        if (isset($trn_medical->approved_hrd_at)) {
            $res['message'] = 'Medical has already been approved by HR';
            return $this->jsonFalse($res);
        }

        $hari = ($input['hari'] ?? '') === '' ? null : $input['hari'];
        $biaya_kamar = ($input['actual_biaya_kamar'] ?? '') === '' ? null : $input['actual_biaya_kamar'];
        if (isset($hari) && !ctype_digit((string)$hari)) {
            $res['message'] = 'Total days must be a whole number';
            return $this->jsonFalse($res);
        }
        if (isset($biaya_kamar) && (!is_numeric($biaya_kamar) || $biaya_kamar < 0)) {
            $res['message'] = 'Room cost per day must be a number of at least 0';
            return $this->jsonFalse($res);
        }

        ## template line with a room limit (inpatient): days and room cost stay required, like on submit
        $saldo_klaim = app(MedicalSaldoService::class)->for_claim($trn_medical->nik, $trn_medical->kode_medical_type, $trn_medical->id_keluarga, $trn_medical->tgl_dokumen);
        if (TemplateMedicalDetailModel::plafon_kamar($saldo_klaim) > 0) {
            if (!isset($hari) || $hari <= 0) {
                $res['message'] = 'Total days is required';
                return $this->jsonFalse($res);
            }
            if (!isset($biaya_kamar) || $biaya_kamar <= 0) {
                $res['message'] = 'Room cost per day is required';
                return $this->jsonFalse($res);
            }
        }

        $expense = ExpenseModel::where('kode_medical_type', $trn_medical->kode_medical_type)->pluck('nama', 'kode');
        $existing = $trn_medical->detail->keyBy(function ($line) {
            return (string)$line->id;
        });
        $rows = [];
        foreach (array_values($detail) as $i => $row) {
            $baris = 'Line ' . ($i + 1) . ': ';
            $id_detail = (string)($row['id'] ?? '');
            $kode_expense = (string)($row['id_expense'] ?? '');
            $jumlah = $row['jumlah_klaim'] ?? '';
            if ($id_detail !== '' && !isset($existing[$id_detail])) {
                $res['message'] = $baris . 'detail is not part of this claim';
                return $this->jsonFalse($res);
            }
            if (!isset($expense[$kode_expense])) {
                $res['message'] = $baris . 'expense is not part of this medical type';
                return $this->jsonFalse($res);
            }
            if (!is_numeric($jumlah) || $jumlah <= 0) {
                $res['message'] = $baris . 'amount must be a number above 0';
                return $this->jsonFalse($res);
            }
            $rows[] = ['id' => $id_detail, 'kode_expense' => $kode_expense, 'jumlah_klaim' => $jumlah, 'deskripsi' => $row['deskripsi'] ?? null];
        }

        $nik = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $connection = DB::connection('ess_transaction');
        try {
            $connection->beginTransaction();

            $tetap = collect($rows)->pluck('id')->filter()->all();
            foreach ($existing as $id_detail => $line) {
                // keyBy turns a numeric id into an int key: compare as text, or every kept line was deleted (only the new lines stayed, 15-12-2026)
                if (!in_array((string)$id_detail, $tetap, true)) {
                    $line->delete();
                }
            }
            foreach ($rows as $row) {
                $line = $row['id'] !== '' ? $existing[$row['id']] : new TrnMedicalDetailModel();
                if ($row['id'] === '') {
                    $line->id_trn_medical = $trn_medical->id;
                    $line->created_at = $now;
                    $line->created_by = $nik;
                }
                $line->kode_expense = $row['kode_expense'];
                $line->jumlah_klaim = $row['jumlah_klaim'];
                $line->deskripsi = $row['deskripsi'];
                if ($line->isDirty()) {
                    $line->updated_at = $now;
                    $line->updated_by = $nik;
                    $line->save();
                }
            }

            $trn_medical->hari = $hari;
            $trn_medical->actual_biaya_kamar = $biaya_kamar;
            $trn_medical->save();

            ## counted again on the revised lines: template rules, or the plain sum for an old balance
            $price = array_sum(TrnMedicalDetailModel::where('id_trn_medical', $trn_medical->id)->pluck('jumlah_klaim')->all());
            $batas_klaim = $this->cek_ulang_klaim_template($trn_medical, $template, $reason);
            if ($template && $batas_klaim === null) {
                $connection->rollBack();
                $res['message'] = $reason;
                return $this->jsonFalse($res);
            }
            if ($template) {
                $price = $batas_klaim;
            }

            $trn_medical->klaim_total = $price;
            $trn_medical->klaim_total_penyesuaian = $price;
            $trn_medical->updated_at = $now;
            $trn_medical->updated_by = $nik;
            $trn_medical->save();

            if (app(MedicalSaldoService::class)->adjust($trn_medical, (float)$price, $nik) > 0) {
                $connection->rollBack();
                $res['message'] = 'Total klaim exceeds the remaining medical plafon';
                return $this->jsonFalse($res);
            }

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $res['message'] = 'Failed to revise medical';
            return $this->jsonFalse($res);
        }

        MedicalDecisionNotice::send((string) $trn_medical->id, MedicalDecisionNotice::REVISED, (string) $nik);
        $res['message'] = 'Medical revised successfully';
        $res['data'] = ['klaim_total' => $price];
        return $this->jsonTrue($res);
    }

    ## Room limit per day (batas_biaya_kamar of the template line) of each claim in $items, keyed by claim id; null = no limit
    private function batas_kamar_klaim($items)
    {
        $usages = SaldoMedicalUsageModel::with('saldo')->whereIn('id_trn_medical', collect($items)->pluck('id')->all())->get();
        if ($usages->isEmpty()) {
            return [];
        }
        $detail = TemplateMedicalDetailModel::whereIn('id', $usages->pluck('saldo.id_template_medical_detail')->filter()->unique()->values()->all())
            ->pluck('batas_biaya_kamar', 'id');

        return $usages->groupBy('id_trn_medical')->map(function ($rows) use ($detail) {
            $batas = $detail[$rows->first()->saldo?->id_template_medical_detail] ?? null;
            return $batas > 0 ? (float)$batas : null;
        })->all();
    }

    /** Id trip (trn_dinas) yang sudah di-approve dan tidak dibatalkan / ditolak. */
    private function approved_dinas_ids()
    {
        return DB::connection('ess_transaction')->table('trn_dinas')
            ->select('id')
            ->whereNotNull('approved_at')
            ->whereNull('canceled_at')
            ->whereNull('rejected_at');
    }

    /**
     * Alur: request (mobile) → approve (mobile) → booking (web) → konfirmasi (mobile) → issued (web).
     * Pesan error kalau transport / hotel belum boleh di-booking, null kalau boleh.
     */
    private function cannot_book($item): ?string
    {
        if ($item->canceled_at) return 'Request has been canceled';
        if ($item->issued_at) return 'Request has already been issued';
        if (!$item->id_dinas) return null; // transport / hotel tanpa trip
        $approved = DB::connection('ess_transaction')->table('trn_dinas')
            ->where('id', $item->id_dinas)
            ->whereNotNull('approved_at')
            ->whereNull('canceled_at')
            ->whereNull('rejected_at')
            ->exists();
        return $approved ? null : 'Business trip has not been approved yet';
    }

    /** Booking (ulang) harus dikonfirmasi lagi oleh karyawan; reject sebelumnya dihapus. */
    private function reset_confirmation($item): void
    {
        $item->confirmed_at = null;
        $item->confirmed_by = null;
        $item->rejected_at = null;
        $item->rejected_by = null;
    }

    /**
     * File booking / tiket / bukti (path dari kolom *_file_path) sebagai base64.
     * Path relatif dicari di storage api-hris lalu di storage api-employee-self-service.
     */
    public function ess_file(Request $request)
    {
        $path = $this->resolve_storage_file((string)$request->query('file_path', ''));
        if (!$path) {
            $res['message'] = 'File not found';
            return $this->jsonFalse($res);
        }

        $res['data'] = [
            'file_name' => basename($path),
            'mime_type' => mime_content_type($path) ?: 'application/octet-stream',
            'file' => base64_encode(file_get_contents($path)),
        ];
        return $this->jsonTrue($res);
    }

    // klaim yang sudah dibatalkan atau ditolak: saldonya sudah dikembalikan
    private function medical_is_closed($trn_medical)
    {
        return isset($trn_medical->canceled_at) || isset($trn_medical->rejected_superior_at) || isset($trn_medical->rejected_hrd_at);
    }

    // cek ulang aturan template untuk klaim yang sudah ada (approve HRD, ubah / hapus detail), dengan detail klaim yang sekarang di database
    // [template] = false untuk klaim dari saldo 2026 (aturan lama, tidak dicek ulang). Hasil total klaim setelah cap, atau null dan [reason] terisi
    private function cek_ulang_klaim_template($trn_medical, &$template, &$reason)
    {
        $reason = null;

        $saldo_klaim = app(MedicalSaldoService::class)->for_claim($trn_medical->nik, $trn_medical->kode_medical_type, $trn_medical->id_keluarga, $trn_medical->tgl_dokumen);
        $id_template_detail = $saldo_klaim->pluck('id_template_medical_detail')->filter()->first();
        $template = isset($id_template_detail);
        if (!$template) {
            return null;
        }

        $biodata = BiodataModel::where('nik', $trn_medical->nik)->first(['nik', 'jenis_kelamin']);
        if (!isset($biodata)) {
            $reason = 'Nik not found';
            return null;
        }

        $items = TrnMedicalDetailModel::where('id_trn_medical', $trn_medical->id)->get(['kode_expense', 'jumlah_klaim'])->map(function ($item) {
            return ['kode_expense' => $item->kode_expense, 'jumlah_klaim' => $item->jumlah_klaim];
        })->all();

        // batas hari kwitansi dihitung dari tanggal submit, bukan tanggal approve
        $tanggal_submit = Carbon::parse($trn_medical->created_at ?? Carbon::now())->format('Y-m-d');

        return TemplateMedicalDetailModel::total_klaim($id_template_detail, $saldo_klaim, $biodata, $trn_medical->kode_medical_type, $trn_medical->id_keluarga,
            $trn_medical->tgl_dokumen, $tanggal_submit, $items, $trn_medical->hari, $trn_medical->id, $reason, $trn_medical->actual_biaya_kamar);
    }

    ## Medical templates, the latest version per kode with counts, paginated. ?text= searches kode and nama
    ## ?kode= returns the full latest version of that kode, add history=1 for every version (newest first)
    public function get_ess_medical_template(Request $request)
    {
        $input = $request->all();

        $kode = $input['kode'] ?? '';
        if ($kode !== '') {
            $query = TemplateMedicalModel::with(['assignment', 'karyawan', 'detail.expense'])->where('kode', $kode)->orderByDesc('tanggal_efektif');
            $versi = ($input['history'] ?? '') == 1 ? $query->get() : $query->limit(1)->get();
            if ($versi->isEmpty()) {
                $res['message'] = 'Medical template not found';
                return $this->jsonFalse($res);
            }

            ## nama of every assigned NIK in one query
            $nama = BiodataModel::whereIn('nik', $versi->pluck('karyawan')->flatten()->pluck('nik')->unique()->values()->all())
                ->pluck('nama', 'nik')->all();

            $data = $versi->map(function ($item) use ($nama) {
                $assignment = array_fill_keys(TemplateMedicalModel::$fields, []);
                foreach ($item->assignment as $row) {
                    $assignment[$row->field][] = $row->nilai;
                }
                ## optional fields saved before they existed mean every value
                foreach (TemplateMedicalModel::$fields_opsional as $key) {
                    if (empty($assignment[$key])) {
                        $assignment[$key] = ['*'];
                    }
                }

                return [
                    'id' => $item->id,
                    'kode' => $item->kode,
                    'nama' => $item->nama,
                    'tanggal_efektif' => $item->tanggal_efektif,
                    'aktif' => $item->aktif,
                    'masa_berlaku_tahun' => $item->masa_berlaku_tahun,
                    'regenerate_pcn' => $item->regenerate_pcn,
                    'regenerate_keluarga' => $item->regenerate_keluarga,
                    'assignment' => $assignment,
                    'karyawan' => $item->karyawan->map(function ($row) use ($nama) {
                        return ['nik' => $row->nik, 'nama' => $nama[$row->nik] ?? null];
                    })->values(),
                    'detail' => $item->detail->map(function ($row) {
                        $detail = $row->getAttributes();
                        $detail['expense'] = $row->expense->map(function ($expense) {
                            return [
                                'kode_expense' => $expense->kode_expense,
                                'max_amount' => $expense->max_amount,
                                'tipe_cap' => $expense->tipe_cap,
                            ];
                        })->values();
                        return $detail;
                    })->values(),
                    'created_at' => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                    'updated_at' => $item->updated_at ? Carbon::parse($item->updated_at)->format('Y-m-d H:i:s') : null,
                    'created_by' => $item->created_by,
                    'updated_by' => $item->updated_by,
                ];
            });

            $res['data'] = ($input['history'] ?? '') == 1 ? $data : $data->first();
            return $this->jsonTrue($res);
        }

        $table = (new TemplateMedicalModel())->getTable();

        ## latest version per kode in SQL, so paginate counts kodes and not versions
        $data = TemplateMedicalModel::withCount(['detail', 'karyawan'])
            ->where('tanggal_efektif', function ($query) use ($table) {
                $query->selectRaw('MAX(versi.tanggal_efektif)')
                    ->from($table . ' as versi')
                    ->whereColumn('versi.kode', $table . '.kode');
            })
            ->when(isset($input['text']), function ($query) use ($input) {
                $query->where(function ($query) use ($input) {
                    $query->where('kode', 'LIKE', '%' . $input['text'] . '%')
                        ->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
                });
            })
            ->orderBy('kode')
            ->paginate($input['limit'] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                return [
                    'id' => $item->id,
                    'kode' => $item->kode,
                    'nama' => $item->nama,
                    'tanggal_efektif' => $item->tanggal_efektif,
                    'aktif' => $item->aktif,
                    'masa_berlaku_tahun' => $item->masa_berlaku_tahun,
                    'regenerate_pcn' => $item->regenerate_pcn,
                    'regenerate_keluarga' => $item->regenerate_keluarga,
                    'jumlah_detail' => $item->detail_count,
                    'jumlah_karyawan_nik' => $item->karyawan_count,
                    'updated_at' => $item->updated_at ? Carbon::parse($item->updated_at)->format('Y-m-d H:i:s') : null,
                    'updated_by' => $item->updated_by,
                ];
            })
        );

        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['data'] = $data->items();

        return $this->jsonTrue($res);
    }

    ## NIK assignments of medical templates, from the latest version per kode, paginated
    ## Filters: kode, text (NIK, employee name, template kode or nama)
    public function get_ess_medical_template_assignment(Request $request)
    {
        $input = $request->all();

        $table = (new TemplateMedicalModel())->getTable();
        $versi = TemplateMedicalModel::where('tanggal_efektif', function ($query) use ($table) {
            $query->selectRaw('MAX(versi.tanggal_efektif)')
                ->from($table . ' as versi')
                ->whereColumn('versi.kode', $table . '.kode');
        })
            ->when(($input['kode'] ?? '') !== '', function ($query) use ($input) {
                $query->where('kode', $input['kode']);
            })
            ->get(['id', 'kode', 'nama', 'tanggal_efektif', 'aktif'])
            ->keyBy('id');

        $text = trim((string)($input['text'] ?? ''));

        $data = TemplateMedicalKaryawanModel::whereIn('id_template_medical', $versi->keys()->all())
            ->when($text !== '', function ($query) use ($text, $versi) {
                $nik_nama = BiodataModel::where('nama', 'LIKE', '%' . $text . '%')->pluck('nik')->all();
                $id_template = $versi->filter(function ($item) use ($text) {
                    return stripos($item->kode, $text) !== false || stripos((string)$item->nama, $text) !== false;
                })->keys()->all();

                $query->where(function ($query) use ($text, $nik_nama, $id_template) {
                    $query->where('nik', 'LIKE', '%' . $text . '%')
                        ->orWhereIn('nik', $nik_nama)
                        ->orWhereIn('id_template_medical', $id_template);
                });
            })
            ->orderBy('nik')
            ->paginate($input['limit'] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $nama = BiodataModel::whereIn('nik', $data->getCollection()->pluck('nik')->unique()->values()->all())
            ->pluck('nama', 'nik')->all();

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($versi, $nama) {
                $template = $versi[$item->id_template_medical];
                return [
                    'id' => $item->id,
                    'nik' => $item->nik,
                    'nama' => $nama[$item->nik] ?? null,
                    'kode' => $template->kode,
                    'nama_template' => $template->nama,
                    'tanggal_efektif' => $template->tanggal_efektif,
                    'aktif' => $template->aktif,
                    'created_at' => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                    'created_by' => $item->created_by,
                ];
            })
        );

        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['data'] = $data->items();

        return $this->jsonTrue($res);
    }

    ## Templates that fit one employee for the assignment form: the employee's 6 values, the active templates
    ## in force this year whose 6 fields match them, and the templates the NIK is already assigned to
    public function get_ess_medical_template_match(Request $request)
    {
        $nik = trim((string)($request->input('nik') ?? ''));
        if ($nik === '') {
            $res['message'] = 'Nik is required!';
            return $this->jsonFalse($res);
        }

        $data = TemplateMedicalModel::data_karyawan([$nik], Carbon::today()->format('Y-m-d'));
        $karyawan = $data['karyawan']->first();
        if (!isset($karyawan)) {
            $res['message'] = 'Employee is not active';
            return $this->jsonFalse($res);
        }

        $atribut = TemplateMedicalModel::atribut_karyawan($karyawan);
        $index = TemplateMedicalModel::versi_tahun(Carbon::now()->year);

        $res['nik'] = $karyawan->nik;
        $res['nama'] = $karyawan->nama;
        $res['atribut'] = $atribut;
        $res['template'] = TemplateMedicalModel::template_cocok($atribut, $index);
        $res['assigned'] = array_map(function ($id) use ($index) {
            return ['kode' => $index['versi'][$id]->kode, 'nama' => $index['versi'][$id]->nama];
        }, $index['nik'][$karyawan->nik] ?? []);

        return $this->jsonTrue($res);
    }

    ## Form defaults and lookups for a medical template: master values for the 5 assignment fields,
    ## single medical types (combined types like Frame+Lens are not used) with their expenses, formula variables, and enum values
    public function ess_medical_template_template(Request $request)
    {
        $expense = ExpenseModel::orderBy('kode')->get(['kode', 'kode_medical_type', 'nama'])->groupBy('kode_medical_type');

        $res['assignment'] = [
            'lokasi' => LokasiModel::where('aktif', 1)->orderBy('kode')->get(['kode', 'nama']),
            'jenis_kelamin' => [['kode' => 'L', 'nama' => 'Laki-laki'], ['kode' => 'P', 'nama' => 'Perempuan']],
            'status_pernikahan' => StatusPernikahanModel::where('aktif', 1)->orderBy('kode')->get(['kode', 'nama']),
            'grup_tingkat_jabatan' => GroupTingkatJabatanModel::orderBy('kode')->get(['kode', 'nama']),
            'tipe_karyawan' => TipeKaryawanModel::where('aktif', 1)->orderBy('kode')->get(['kode', 'nama']),
            'kewarganegaraan' => collect(TemplateMedicalModel::$kewarganegaraan)->map(fn ($nama, $kode) => ['kode' => $kode, 'nama' => $nama])->values(),
        ];
        $res['semua_nilai'] = '*';
        $res['medical_type'] = MedicalTypeModel::where('is_many', 0)->orderBy('kode')->get(['kode', 'medical_type', 'is_propotional'])->map(function ($item) use ($expense) {
            return [
                'kode' => $item->kode,
                'medical_type' => $item->medical_type,
                ## room prorate (Rawat Inap): the line may have a batas_biaya_kamar
                'is_propotional' => (int)$item->is_propotional,
                'expense' => ($expense[$item->kode] ?? collect())->map(function ($row) {
                    return ['kode' => $row->kode, 'nama' => $row->nama];
                })->values(),
            ];
        });
        $res['formula_variables'] = TemplateMedicalDetailModel::$formula_variables;
        $res['mode_sharing'] = ['pooled', 'per_person'];
        $res['klaim_keluarga_oleh'] = array_keys(TemplateMedicalDetailModel::$klaim_keluarga_oleh);
        $res['pasangan_karyawan'] = array_keys(TemplateMedicalDetailModel::$pasangan_karyawan);
        $res['tipe_cap'] = ['per_claim', 'per_day'];
        $res['default'] = [
            'tanggal_efektif' => (Carbon::now()->year + 1) . '-01-01',
            'masa_berlaku_tahun' => 1,
            'regenerate_pcn' => 0,
            'regenerate_keluarga' => 0,
            'detail' => [
                'formula' => '',
                'max_amount' => null,
                'batas_biaya_kamar' => null,
                'min_masa_kerja_bulan' => 0,
                'prorate' => 0,
                'max_klaim' => null,
                'interval_bulan' => null,
                'mode_sharing' => 'pooled',
                'batas_hari_klaim' => null,
                'allow_self' => 1,
                'allow_spouse' => 0,
                'allow_child' => 0,
                'klaim_keluarga_oleh' => 'laki_laki',
                'tipe_karyawan_keluarga' => 'PMN',
                'pasangan_karyawan' => 'suami',
                'max_anak' => null,
                'max_umur_anak' => null,
                'anak_belum_menikah' => 0,
                'anak_tidak_bekerja' => 0,
                'anak_pelajar' => 0,
                'expense' => [],
            ],
        ];

        return $this->jsonTrue($res);
    }

    #### DINAS MASTERS ####
    public function get_ess_dinas_trip_type(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasTripTypeModel::query());
    }

    public function get_ess_dinas_route_type(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasRouteTypeModel::query());
    }

    public function get_ess_dinas_request_type(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasRequestTypeModel::query());
    }

    public function get_ess_dinas_room_type(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasRoomTypeModel::query());
    }

    public function get_ess_transport_location_type(Request $request)
    {
        return $this->dinas_master_list($request, MstTransportLocationTypeModel::query());
    }

    public function get_ess_transport_type(Request $request)
    {
        return $this->dinas_master_list(
            $request,
            MstTransportTypeModel::with('location_type'),
            ['kode_location_type', 'is_intercity'],
            fn($item) => ['nama_location_type' => $item->location_type?->nama ?? null],
            [],
            ['location_type']
        );
    }

    public function get_ess_transport_location(Request $request)
    {
        return $this->dinas_master_list(
            $request,
            MstTransportLocationModel::with(['location_type', 'kota']),
            ['kode_location_type', 'kode_kota'],
            fn($item) => [
                'nama_location_type' => $item->location_type?->nama ?? null,
                'nama_kota' => $item->kota?->nama ?? null,
            ],
            ['short_code', 'kode_kota', 'kode_location_type'],
            ['kota', 'kota.provinsi', 'location_type']
        );
    }

    public function get_ess_transport_operator(Request $request)
    {
        return $this->dinas_master_list(
            $request,
            MstTransportOperatorModel::with('transport_type'),
            ['kode_transport_type'],
            fn($item) => ['nama_transport_type' => $item->transport_type?->nama ?? null],
            [],
            ['transport_type']
        );
    }

    public function get_ess_hotel_stars(Request $request)
    {
        return $this->dinas_master_list($request, MstHotelStarsModel::query());
    }

    public function get_ess_dinas_kelas_maskapai(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasKelasMaskapaiModel::query());
    }

    public function get_ess_dinas_media(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasMediaModel::query());
    }

    public function get_ess_dinas_metode_pembayaran(Request $request)
    {
        return $this->dinas_master_list($request, MstDinasMetodePembayaranModel::query());
    }

    ## Paginated master list: text on kode / nama (and $text_columns, plus nama of each $text_relations), optional active and exact $filters, $names adds display names
    private function dinas_master_list(Request $request, $query, array $filters = [], ?callable $names = null, array $text_columns = [], array $text_relations = [])
    {
        $input = $request->all();

        $query->when(isset($input['text']), function ($query) use ($input, $text_columns, $text_relations) {
            $query->where(function ($q) use ($input, $text_columns, $text_relations) {
                foreach (array_merge(['kode', 'nama'], $text_columns) as $column) {
                    $q->orWhere($column, 'LIKE', '%' . $input['text'] . '%');
                }
                foreach ($text_relations as $relation) {
                    $q->orWhereHrisHas($relation, fn($r) => $r->where('nama', 'LIKE', '%' . $input['text'] . '%'));
                }
            });
        })->when(isset($input['active']), function ($query) use ($input) {
            $query->where('active', $input['active']);
        });

        foreach ($filters as $filter) {
            $query->when(isset($input[$filter]), function ($query) use ($input, $filter) {
                $query->where($filter, $input[$filter]);
            });
        }

        $data = $query->orderBy('nama')->paginate($input['limit'] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($names) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else {
                        $formatted[$key] = $item->{$key};
                    }
                }

                return $names ? array_merge($formatted, $names($item)) : $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }
    #### DINAS MASTERS ####
}

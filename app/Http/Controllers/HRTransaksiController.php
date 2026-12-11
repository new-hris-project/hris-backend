<?php

namespace App\Http\Controllers;

use App\Models\BiodataModel;
use App\Models\InstitusiPendidikanModel;
use App\Models\JurusanPendidikanModel;
use App\Models\LokasiModel;
use App\Models\PerusahaanModel;
use App\Models\PosisiModel;
use App\Models\StatusPernikahanModel;
use App\Models\TemplateMedicalModel;
use App\Models\TingkatJabatanModel;
use App\Models\TipeKaryawanModel;
use App\Models\TrnCNBDiaryModel;
use App\Models\TrnDepartmentModel;
use App\Models\TrnDetailPerusahaanModel;
use App\Models\TrnGajiFinalModel;
use App\Models\TrnHariLiburModel;
use App\Models\TrnKartuTandaPengenalModel;
use App\Models\TrnKeluargaModel;
use App\Models\TrnPCNModel;
use App\Models\TrnPelanggaranModel;
use App\Models\TrnPendidikanModel;
use App\Models\TrnPinjamanDetailModel;
use App\Models\TrnPinjamanModel;
use App\Models\TrnPosisiModel;
use App\Models\TrnRiwayatDetailPerusahaanModel;
use App\Models\TrnRiwayatJabatanModel;
use App\Models\TrnRiwayatPosisiModel;
use App\Models\TrnRiwayatTingkatJabatanModel;
use App\Models\TrnRiwayatTipeKaryawanModel;
use App\Models\TrnTunjanganModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class HRTransaksiController extends BaseController
{
    public function get_trn_detail_perusahaan(Request $request)
    {
        $input = $request->all();

        $data = TrnDetailPerusahaanModel::with([
            'perusahaan',
            'lokasi'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode_perusahaan", "LIKE", "%" . $input["text"] . "%")->orWhere("kode_lokasi", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "kode_perusahaan" => $item->kode_perusahaan,
                    "nama_perusahaan" => $item->perusahaan->nama,
                    "kode_lokasi" => $item->lokasi->kode,
                    "nama_lokasi" => $item->lokasi->nama,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_kartu_tanda_pengenal(Request $request)
    {
        $input = $request->all();

        $data = TrnKartuTandaPengenalModel::with([
            'biodata'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("tipe_kartu", "LIKE", "%" . $input["text"] . "%")->orWhere("nomor_kartu", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nama" => $item->biodata->nama,
                    "tipe_kartu" => $item->tipe_kartu,
                    "nomor_kartu" => $item->nomor_kartu,
                    "tanggal_expired" => $item->tanggal_kadaluarsa,
                    "file_path" => $item->file_path,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_keluarga(Request $request)
    {
        $input = $request->all();

        $data = TrnKeluargaModel::with([
            'biodata'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("relasi", "LIKE", "%" . $input["text"] . "%")->orWhere("nama_keluarga", "LIKE", "%" . $input["text"] . "%")
                ->orWhereHas('biodata', function ($query) use ($input) {
                    $query->where("nama", "LIKE", "%" . $input["text"] . "%");
                });
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nama_karyawan" => $item->biodata->nama,
                    "relasi" => $item->relasi,
                    "nama_keluarga" => $item->nama_keluarga,
                    "tanggal_lahir" => $item->tanggal_lahir,
                    "tanggal_nikah" => $item->tanggal_nikah,
                    "jenis_kelamin" => $item->jenis_kelamin,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_pelanggaran_open(Request $request)
    {
        $input = $request->all();

        $data = TrnPelanggaranModel::with([
            'biodata',
            'tingkat_peringatan_detail' => function ($query) {
                $query->with([
                    'tingkat_peringatan',
                    'pelanggaran'
                ]);
            }
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhereHas('tingkat_peringatan_detail', function ($query) use ($input) {
                    $query->whereHas('tingkat_peringatan', function ($query) use ($input) {
                        $query->where('kode', "LIKE", "%" . $input["text"] . "%")->orWhere('nama', "LIKE", "%" . $input["text"] . "%");
                    })->orWhereHas('pelanggaran', function ($query) use ($input) {
                        $query->where('kode', "LIKE", "%" . $input["text"] . "%")->orWhere('nama', "LIKE", "%" . $input["text"] . "%");
                    });
                });
            });
        })->whereNull('rejected_at')->whereNull('approved_at')->whereNull('canceled_at')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nomor_pelanggaran" => $item->nomor_pelanggaran,
                    "tanggal_peringatan" => $item->tanggal_peringatan,
                    "tanggal_mulai" => $item->tanggal_mulai,
                    "catatan" => $item->catatan,
                    "kode_pelanggaran" => $item->tingkat_peringatan_detail->pelanggaran->kode,
                    "nama_pelanggaran" => $item->tingkat_peringatan_detail->pelanggaran->nama,
                    "kode_tingkat_peringatan" => $item->tingkat_peringatan_detail->tingkat_peringatan->kode,
                    "nama_tingkat_peringatan" => $item->tingkat_peringatan_detail->tingkat_peringatan->nama,
                    "status" => $item->statusLabel(),
                    "approved_at" => $item->approved_at,
                    "approved_by" => $item->approved_by,
                    "rejected_at" => $item->rejected_at,
                    "rejected_by" => $item->rejected_by,
                    "rejected_reason" => $item->rejected_reason,
                    "canceled_at" => $item->canceled_at,
                    "canceled_by" => $item->canceled_by,
                    "canceled_reason" => $item->canceled_reason,
                    "deskripsi" => $item->deskripsi,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_pelanggaran_history(Request $request)
    {
        $input = $request->all();

        $data = TrnPelanggaranModel::with([
            'biodata',
            'tingkat_peringatan_detail' => function ($query) {
                $query->with([
                    'tingkat_peringatan',
                    'pelanggaran'
                ]);
            }
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhereHas('tingkat_peringatan_detail', function ($query) use ($input) {
                    $query->whereHas('tingkat_peringatan', function ($query) use ($input) {
                        $query->where('kode', "LIKE", "%" . $input["text"] . "%")->orWhere('nama', "LIKE", "%" . $input["text"] . "%");
                    })->orWhereHas('pelanggaran', function ($query) use ($input) {
                        $query->where('kode', "LIKE", "%" . $input["text"] . "%")->orWhere('nama', "LIKE", "%" . $input["text"] . "%");
                    });
                });
            });
        })->where(function ($query) {
            $query->whereNotNull('rejected_at')->orWhereNotNull('approved_at')->orWhereNotNull('canceled_at');
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nomor_pelanggaran" => $item->nomor_pelanggaran,
                    "tanggal_peringatan" => $item->tanggal_peringatan,
                    "tanggal_mulai" => $item->tanggal_mulai,
                    "catatan" => $item->catatan,
                    "kode_pelanggaran" => $item->tingkat_peringatan_detail->pelanggaran->kode,
                    "nama_pelanggaran" => $item->tingkat_peringatan_detail->pelanggaran->nama,
                    "kode_tingkat_peringatan" => $item->tingkat_peringatan_detail->tingkat_peringatan->kode,
                    "nama_tingkat_peringatan" => $item->tingkat_peringatan_detail->tingkat_peringatan->nama,
                    "status" => $item->statusLabel(),
                    "approved_at" => $item->approved_at,
                    "approved_by" => $item->approved_by,
                    "rejected_at" => $item->rejected_at,
                    "rejected_by" => $item->rejected_by,
                    "rejected_reason" => $item->rejected_reason,
                    "canceled_at" => $item->canceled_at,
                    "canceled_by" => $item->canceled_by,
                    "canceled_reason" => $item->canceled_reason,
                    "deskripsi" => $item->deskripsi,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_pendidikan(Request $request)
    {
        $input = $request->all();

        $data = TrnPendidikanModel::with([
            'biodata',
            'institusi_pendidikan',
            'jurusan_pendidikan'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("kode_institusi", "LIKE", "%" . $input["text"] . "%")->orWhere("kode_jurusan_pendidikan", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "kode_institusi_pendidikan" => isset($item->institusi_pendidikan) ? $item->institusi_pendidikan->kode : null,
                    "nama_institusi_pendidikan" => isset($item->institusi_pendidikan) ? $item->institusi_pendidikan->nama : null,
                    "kode_jurusan_pendidikan" => isset($item->jurusan_pendidikan) ? $item->jurusan_pendidikan->kode : null,
                    "nama_jurusan_pendidikan" => isset($item->jurusan_pendidikan) ? $item->jurusan_pendidikan->nama : null,
                    "tingkat_pendidikan" => $item->tingkat_pendidikan,
                    "nama_fakultas" => $item->nama_fakultas,
                    "nilai" => $item->nilai,
                    "gpa_score" => $item->gpa_score,
                    "tahun_mulai" => $item->tahun_mulai,
                    "tahun_akhir" => $item->tahun_akhir,
                    "is_last_education" => $item->is_last_education,
                    "deskripsi" => $item->deskripsi,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_posisi(Request $request)
    {
        $input = $request->all();

        $data = TrnPosisiModel::with([
            'trn_department.department',
            'posisi'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->whereHas('trn_department.department', function ($query) use ($input) {
                $query->where('nama', 'LIKE', '%' . $input['text'] . '%')->orWhere('kode', 'LIKE', '%' . $input['text'] . '%');
            })->orWhereHas('posisi', function ($query) use ($input) {
                $query->where('nama', 'LIKE', '%' . $input['text'] . '%')->orWhere('kode', 'LIKE', '%' . $input['text'] . '%');
            });
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $range = new \App\Services\Hris\JobLevelRange;
        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($range) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    // a row whose department or position is gone from the master shows empty instead of failing the whole page
                    "kode_department" => $item->trn_department?->department?->kode,
                    "nama_department" => $item->trn_department?->department?->nama,
                    "kode_posisi" => $item->posisi?->kode,
                    "nama_posisi" => $item->posisi?->nama,
                    // the level groups a slot of this position may have: the job level range of the job title (the user, 12-12-2026)
                    "level_groups" => $range->jobTitleGroups($item->posisi?->kode),
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_riwayat_detail_perusahaan(Request $request)
    {
        $input = $request->all();

        $data = TrnRiwayatDetailPerusahaanModel::with([
            'biodata',
            'detail_perusahaan' => function ($query) {
                $query->with([
                    'perusahaan',
                    'lokasi'
                ]);
            }
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->biodata->nik,
                    "nama" => $item->biodata->nama,
                    "id_detail_perusahaan" => $item->detail_perusahaan->id,
                    "kode_perusahaan" => $item->detail_perusahaan->perusahaan->kode,
                    "nama_perusahaan" => $item->detail_perusahaan->perusahaan->nama,
                    "kode_lokasi" => $item->detail_perusahaan->lokasi->kode,
                    "nama_lokasi" => $item->detail_perusahaan->lokasi->nama,
                    "tanggal_awal" => $item->tanggal_awal,
                    "tanggal_akhir" => $item->tanggal_akhir,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_template_trn_detail_perusahaan()
    {
        $spreadsheet = new Spreadsheet();
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Input Sheet');

        $row = [
            "kode_perusahaan",
            "kode_lokasi"
        ];

        $sheet1->fromArray($row, null, "A1");
        $cellRange = 'A1' . ':B1';
        $sheet1->getStyle($cellRange)->applyFromArray([
            'font' => [
                'bold' => true,
            ]
        ]);

        $writer = new Xlsx($spreadsheet);
        ob_start();

        $writer->save('php://output');
        $excelContent = ob_get_clean();
        $base64ExcelContent = base64_encode($excelContent);

        $res["file"] = $base64ExcelContent;
        $this->jsonTrue($res);
    }

    public function save_trn_detail_perusahaan(Request $request)
    {
        $input = $request->all();
        $filedata = base64_decode($input["file"]);

        $tempfile = tempnam(sys_get_temp_dir(), 'excel');
        file_put_contents($tempfile, $filedata);

        $spreadsheet = IOFactory::load($tempfile);
        $sheet = $spreadsheet->getActiveSheet();
        $data = $sheet->toArray();
        $key = array_shift($data);

        $key_row = [
            "kode_perusahaan",
            "kode_lokasi"
        ];

        foreach ($key as $k) {
            if (!in_array($k, $key_row)) {
                $res["message"] = "Wrong template has been used, please download the template for uploading data";
                $this->jsonFalse($res);
            }
        }

        $result = [];
        foreach ($data as $row) {
            $result[] = array_combine($key, $row);
        }

        try {
            foreach ($result as $index => $row) {

                DB::beginTransaction();

                $perusahaan = PerusahaanModel::where('kode', $row["kode_perusahaan"])->first();
                if (!isset($perusahaan)) {
                    $res["message"] = "Company not found in row " . $index + 2;
                    $this->jsonFalse($res);
                }

                $lokasi = LokasiModel::where('kode', $row["kode_lokasi"])->first();
                if (!isset($lokasi)) {
                    $res["message"] = "Location Type not found in row " . $index + 2;
                }

                $data = TrnDetailPerusahaanModel::where('kode_perusahaan', $row["kode_perusahaan"])->where('kode_lokasi', $row["kode_lokasi"])->first();

                $nik = $this->getNik($request->bearerToken());

                if (!$data) {
                    $data = new TrnDetailPerusahaanModel();
                    $data->created_at = Carbon::now();
                    $data->created_by = $nik;
                }

                foreach ($key as $k) {
                    $data->{$k} = $row[$k];
                }

                $data->updated_at = Carbon::now();
                $data->updated_by = $nik;
                $data->save();
            }

            DB::commit();

        } catch (Throwable $e) {
            Log::error($e);
            DB::rollback();
            $res["message"] = "There is an error inserting Department";
            $this->jsonFalse($res);
        }

        $res["message"] = "Data successfully inserted/updated";
        $this->jsonTrue($res);
    }

    public function save_trn_detail_perusahaan_form(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';

        $error = [];

        if ($kode_perusahaan === '') {
            $error[] = "Company must be inputted";
        } else if (!PerusahaanModel::where('kode', $kode_perusahaan)->exists()) {
            $error[] = "Company is not valid";
        }

        if ($kode_lokasi === '') {
            $error[] = "Location must be inputted";
        } else if (!LokasiModel::where('kode', $kode_lokasi)->exists()) {
            $error[] = "Location is not valid";
        }

        if (count($error) == 0 && TrnDetailPerusahaanModel::where('kode_perusahaan', $kode_perusahaan)->where('kode_lokasi', $kode_lokasi)->exists()) {
            $error[] = "Company and location already exists!";
        }

        if (count($error) > 0) {
            $res['message'] = "Detail perusahaan data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $model = new TrnDetailPerusahaanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Detail perusahaan created successfully';
        return $this->jsonTrue($res);
    }

    public function delete_trn_detail_perusahaan(Request $request)
    {
        $input = $request->all();

        $ids = $input['id'] ?? [];
        $ids = is_array($ids) ? $ids : [$ids];

        if (count($ids) == 0) {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $models = TrnDetailPerusahaanModel::whereIn('id', $ids)->get();

        if ($models->count() != count(array_unique($ids))) {
            $res['message'] = 'Detail perusahaan not found';
            return $this->jsonFalse($res);
        }

        $error = [];

        foreach ($models as $model) {
            if (
                TrnRiwayatDetailPerusahaanModel::where('id_detail_perusahaan', $model->id)->exists() ||
                TrnPCNModel::where('id_detail_perusahaan', $model->id)->exists() ||
                TrnPinjamanModel::where('id_detail_perusahaan', $model->id)->exists() ||
                TrnPinjamanDetailModel::where('id_detail_perusahaan', $model->id)->exists() ||
                TrnTunjanganModel::where('id_detail_perusahaan', $model->id)->exists() ||
                TrnGajiFinalModel::where('id_detail_perusahaan', $model->id)->exists()
            ) {
                $error[] = "Detail perusahaan " . $model->kode_perusahaan . " - " . $model->kode_lokasi . " is still used";
            }
        }

        if (count($error) > 0) {
            $res['message'] = "Detail perusahaan data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        TrnDetailPerusahaanModel::whereIn('id', $ids)->delete();

        $res['message'] = 'Detail perusahaan deleted successfully';
        return $this->jsonTrue($res);
    }

    /**
     * Normalize $input[$key] to Y-m-d with normalizeDate(), adding to $error when it is invalid.
     * A key that is not sent is left alone (an update keeps the stored value); '' or null is saved as null.
     */
    private function normalize_input_date(array &$input, string $key, string $label, bool $required, array &$error): void
    {
        $value = $input[$key] ?? '';

        if ($value === '' || $value === null) {
            if ($required) {
                $error[] = $label . " must be inputted";
            } else if (array_key_exists($key, $input)) {
                $input[$key] = null;
            }
            return;
        }

        $date = $this->normalizeDate($value, $date_reason);
        if ($date === false) {
            $error[] = $label . " has wrong format: " . $date_reason;
        } else {
            $input[$key] = $date;
        }
    }

    // Allowed MIME type => file extension for identity card scans.
    private $kartu_allowed_type = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    private $kartu_max_size = 2 * 1024 * 1024;

    /**
     * Validate the identity card form; returns the error list and normalizes tanggal_kadaluarsa in $input.
     */
    private function validate_kartu_tanda_pengenal(array &$input): array
    {
        $nik = $input['nik'] ?? '';
        $tipe_kartu = $input['tipe_kartu'] ?? '';
        $nomor_kartu = $input['nomor_kartu'] ?? '';
        $file_base64 = $input['file_base64'] ?? '';

        $error = [];

        if ($nik === '') {
            $error[] = "NIK must be inputted";
        } else if (!BiodataModel::where('nik', $nik)->exists()) {
            $error[] = "Biodata is not valid";
        }

        if ($tipe_kartu === '') {
            $error[] = "Card type must be inputted";
        } else if (!in_array($tipe_kartu, ['KTP', 'Kartu Keluarga', 'KITAS', 'Paspor'])) {
            $error[] = "Card type must be KTP / Kartu Keluarga / KITAS / Paspor";
        }

        if ($nomor_kartu === '') {
            $error[] = "Card number must be inputted";
        }

        $this->normalize_input_date($input, 'tanggal_kadaluarsa', 'Expired date', false, $error);

        if ($file_base64 !== '' && $file_base64 !== null) {
            $decoded_file = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $file_base64), true);
            if ($decoded_file === false) {
                $error[] = "File is not a valid base64 string";
            } else if (strlen($decoded_file) > $this->kartu_max_size) {
                $error[] = "File size exceeds the 2MB limit";
            } else {
                $file_type = finfo_buffer(finfo_open(), $decoded_file, FILEINFO_MIME_TYPE);
                if (!isset($this->kartu_allowed_type[$file_type])) {
                    $error[] = "File format " . $file_type . " is not supported, use png / jpg / webp / pdf";
                }
            }
        }

        return $error;
    }

    /**
     * Store the identity card scan under storage/kartu_tanda_pengenal/Y/m/ and return the path relative to storage/.
     */
    private function store_kartu_tanda_pengenal_file(string $file_base64, string $nik): string
    {
        $decoded_file = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $file_base64), true);
        $file_type = finfo_buffer(finfo_open(), $decoded_file, FILEINFO_MIME_TYPE);

        $dir = 'kartu_tanda_pengenal/' . Carbon::now()->format('Y') . '/' . Carbon::now()->format('m') . '/';
        if (!is_dir(storage_path($dir))) {
            mkdir(storage_path($dir), 0777, true);
        }
        $code = preg_replace('/[^a-zA-Z0-9_]+/', '_', $nik);
        $time = (int)round(microtime(true) * 1000000);
        $file_path = $dir . $code . '_' . $time . '.' . $this->kartu_allowed_type[$file_type];
        file_put_contents(storage_path($file_path), $decoded_file);

        return $file_path;
    }

    public function insert_trn_kartu_tanda_pengenal(Request $request)
    {
        $input = $request->all();
        unset($input['id']);

        $error = $this->validate_kartu_tanda_pengenal($input);

        if (count($error) > 0) {
            $res['message'] = "Kartu tanda pengenal data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $file_base64 = $input['file_base64'] ?? '';
        unset($input['file_base64']);

        $model = new TrnKartuTandaPengenalModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        if ($file_base64 !== '' && $file_base64 !== null) {
            $model->file_path = $this->store_kartu_tanda_pengenal_file($file_base64, $input['nik']);
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Kartu tanda pengenal created successfully';
        return $this->jsonTrue($res);
    }

    public function update_trn_kartu_tanda_pengenal(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnKartuTandaPengenalModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Kartu tanda pengenal not found';
            return $this->jsonFalse($res);
        }

        $error = $this->validate_kartu_tanda_pengenal($input);

        if (count($error) > 0) {
            $res['message'] = "Kartu tanda pengenal data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $file_base64 = $input['file_base64'] ?? '';
        unset($input['file_base64']);

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        if ($file_base64 !== '' && $file_base64 !== null) {
            $model->file_path = $this->store_kartu_tanda_pengenal_file($file_base64, $input['nik']);
        }

        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Kartu tanda pengenal updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_trn_kartu_tanda_pengenal(Request $request)
    {
        $input = $request->all();

        $ids = $input['id'] ?? [];
        $ids = is_array($ids) ? $ids : [$ids];

        if (count($ids) == 0) {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        if (TrnKartuTandaPengenalModel::whereIn('id', $ids)->count() != count(array_unique($ids))) {
            $res['message'] = 'Kartu tanda pengenal not found';
            return $this->jsonFalse($res);
        }

        TrnKartuTandaPengenalModel::whereIn('id', $ids)->delete();

        $res['message'] = 'Kartu tanda pengenal deleted successfully';
        return $this->jsonTrue($res);
    }

    /**
     * Validate the family form; returns the error list and normalizes the dates in $input.
     */
    private function validate_keluarga(array &$input): array
    {
        $nik = $input['nik'] ?? '';
        $relasi = $input['relasi'] ?? '';
        $nama_keluarga = $input['nama_keluarga'] ?? '';
        $jenis_kelamin = $input['jenis_kelamin'] ?? '';
        $kode_status_pernikahan = $input['kode_status_pernikahan'] ?? '';
        $hidup = $input['hidup'] ?? '';
        $nik_karyawan = $input['nik_karyawan'] ?? '';

        $error = [];

        if ($nik === '') {
            $error[] = "NIK must be inputted";
        } else if (!BiodataModel::where('nik', $nik)->exists()) {
            $error[] = "Biodata is not valid";
        }

        if ($relasi === '') {
            $error[] = "Relation must be inputted";
        } else if (!in_array($relasi, ['Istri', 'Suami', 'Ibu', 'Ayah', 'Anak'])) {
            $error[] = "Relation must be Istri / Suami / Ibu / Ayah / Anak";
        }

        if ($nama_keluarga === '') {
            $error[] = "Family name must be inputted";
        }

        if ($jenis_kelamin !== '' && $jenis_kelamin !== null && !in_array($jenis_kelamin, ['L', 'P'])) {
            $error[] = "Gender must be L / P";
        }

        $this->normalize_input_date($input, 'tanggal_lahir', 'Birth date', true, $error);
        $this->normalize_input_date($input, 'tanggal_nikah', 'Marriage date', false, $error);

        if ($kode_status_pernikahan === '') {
            $error[] = "Marital status must be inputted";
        } else if (!StatusPernikahanModel::where('kode', $kode_status_pernikahan)->exists()) {
            $error[] = "Marital status is not valid";
        }

        if ($hidup === '' || $hidup === null) {
            $error[] = "Alive status must be inputted";
        } else if (!in_array((string)$hidup, ['0', '1'], true)) {
            $error[] = "Alive status must be 1/0";
        }

        if ($nik_karyawan !== '' && $nik_karyawan !== null && !BiodataModel::where('nik', $nik_karyawan)->exists()) {
            $error[] = "Employee NIK of the family member is not valid";
        }

        // dipakai aturan keluarga template medical: anak tidak bekerja / pelajar
        foreach (['is_working' => 'Working status', 'is_student' => 'Student status'] as $key => $label) {
            if (isset($input[$key]) && $input[$key] === '') {
                $input[$key] = 0;
            } else if (isset($input[$key]) && !in_array((string)$input[$key], ['0', '1'], true)) {
                $error[] = $label . " must be 1/0";
            }
        }
        $this->normalize_input_date($input, 'student_until', 'Student until', false, $error);

        return $error;
    }

    public function insert_trn_keluarga(Request $request)
    {
        $input = $request->all();
        unset($input['id']);

        // pilihan HR untuk generate ulang medical, bukan kolom trn_keluarga
        $regenerate_medical = $this->ambil_regenerate_medical($input);

        $error = $this->validate_keluarga($input);

        if (count($error) > 0) {
            $res['message'] = "Keluarga data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $model = new TrnKeluargaModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        // anak baru mulai tanggal lahir, pasangan baru mulai tanggal nikah, selain itu (orang tua) tidak memengaruhi medical
        $tanggal_ubah = null;
        if ($model->relasi === 'Anak') {
            $tanggal_ubah = $model->tanggal_lahir ?? Carbon::today()->format('Y-m-d');
        } else if (in_array($model->relasi, ['Istri', 'Suami'])) {
            $tanggal_ubah = $model->tanggal_nikah ?? Carbon::today()->format('Y-m-d');
        }

        $res['message'] = 'Keluarga created successfully';
        if (isset($tanggal_ubah)) {
            $res['medical_regenerate'] = $this->regenerate_medical_keluarga($model->nik, $tanggal_ubah, $regenerate_medical, $nik, 'keluarga:' . $model->id);
        }
        return $this->jsonTrue($res);
    }

    public function update_trn_keluarga(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnKeluargaModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Keluarga not found';
            return $this->jsonFalse($res);
        }

        $regenerate_medical = $this->ambil_regenerate_medical($input);

        $error = $this->validate_keluarga($input);

        if (count($error) > 0) {
            $res['message'] = "Keluarga data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        // hanya perubahan yang memengaruhi aturan medical keluarga yang memicu generate ulang (bukan mis. salah ketik nama)
        $berubah = $model->isDirty(['nik', 'relasi', 'tanggal_lahir', 'tanggal_nikah', 'kode_status_pernikahan', 'hidup', 'nik_karyawan', 'is_working', 'is_student', 'student_until']);

        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = 'Keluarga updated successfully';
        if ($berubah && in_array($model->relasi, ['Istri', 'Suami', 'Anak'])) {
            $res['medical_regenerate'] = $this->regenerate_medical_keluarga($model->nik, Carbon::today()->format('Y-m-d'), $regenerate_medical, $nik, 'keluarga:' . $model->id);
        }
        return $this->jsonTrue($res);
    }

    public function delete_trn_keluarga(Request $request)
    {
        $input = $request->all();

        $ids = $input['id'] ?? [];
        $ids = is_array($ids) ? $ids : [$ids];

        if (count($ids) == 0) {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        if (TrnKeluargaModel::whereIn('id', $ids)->count() != count(array_unique($ids))) {
            $res['message'] = 'Keluarga not found';
            return $this->jsonFalse($res);
        }

        $regenerate_medical = $this->ambil_regenerate_medical($input);
        $terhapus = TrnKeluargaModel::whereIn('id', $ids)->whereIn('relasi', ['Istri', 'Suami', 'Anak'])->get(['id', 'nik']);

        TrnKeluargaModel::whereIn('id', $ids)->delete();

        // anggota keluarga dihapus: medical karyawannya di-generate ulang mulai hari ini, satu kali per karyawan
        $res['message'] = 'Keluarga deleted successfully';
        $nik_admin = $this->getNik($request->bearerToken());
        foreach ($terhapus->groupBy('nik') as $nik_karyawan => $rows) {
            $res['medical_regenerate'][$nik_karyawan] = $this->regenerate_medical_keluarga((string)$rows->first()->nik, Carbon::today()->format('Y-m-d'), $regenerate_medical, $nik_admin, 'keluarga:' . $rows->first()->id);
        }
        return $this->jsonTrue($res);
    }

    // pilihan HR [regenerate_medical] dari request (dihapus dari input supaya tidak ikut disalin ke trn_keluarga): null = ikut setting template
    private function ambil_regenerate_medical(array &$input)
    {
        $nilai = $input['regenerate_medical'] ?? '';
        unset($input['regenerate_medical']);

        return in_array((string)$nilai, ['0', '1'], true) ? (int)$nilai : null;
    }

    // medical template karyawan di-generate ulang setelah keluarganya berubah (setting regenerate_keluarga template, atau [paksa] dari HR)
    // keluarga sudah tersimpan, jadi gagal di sini hanya dilaporkan di response
    private function regenerate_medical_keluarga($nik, $tanggal_ubah, $paksa, $by, $referensi)
    {
        try {
            return TemplateMedicalModel::regenerate_karyawan($nik, Carbon::parse($tanggal_ubah)->format('Y-m-d'), 'keluarga', $paksa, $by, $referensi);
        } catch (\Throwable $e) {
            report($e);
            return ['status' => 'failed', 'reason' => 'Failed to re-generate medical', 'saldo' => []];
        }
    }

    /**
     * Validate the education form; returns the error list.
     */
    private function validate_pendidikan(array &$input): array
    {
        $nik = $input['nik'] ?? '';
        $kode_institusi = $input['kode_institusi'] ?? '';
        $kode_jurusan_pendidikan = $input['kode_jurusan_pendidikan'] ?? '';
        $tingkat_pendidikan = $input['tingkat_pendidikan'] ?? '';
        $nilai = $input['nilai'] ?? '';
        $gpa_score = $input['gpa_score'] ?? '';
        $tahun_mulai = $input['tahun_mulai'] ?? '';
        $tahun_akhir = $input['tahun_akhir'] ?? '';
        $is_last_education = $input['is_last_education'] ?? '';

        $error = [];

        if ($nik === '') {
            $error[] = "NIK must be inputted";
        } else if (!BiodataModel::where('nik', $nik)->exists()) {
            $error[] = "Biodata is not valid";
        }

        if ($kode_institusi === '') {
            $error[] = "Institution must be inputted";
        } else if (!InstitusiPendidikanModel::where('kode', $kode_institusi)->exists()) {
            $error[] = "Institution is not valid";
        }

        if ($kode_jurusan_pendidikan === '') {
            $error[] = "Major must be inputted";
        } else if (!JurusanPendidikanModel::where('kode', $kode_jurusan_pendidikan)->exists()) {
            $error[] = "Major is not valid";
        }

        $tingkat_list = ['PRIMARY SCHOOL', 'JUNIOR HIGH SCHOOL', 'SENIOR HIGH SCHOOL', 'DIPLOMA', 'BACHELOR', 'MASTER', 'DOCTORAL', 'CERTIFICATION'];
        if ($tingkat_pendidikan !== '' && $tingkat_pendidikan !== null && !in_array($tingkat_pendidikan, $tingkat_list)) {
            $error[] = "Education level must be " . implode(' / ', $tingkat_list);
        }

        if ($nilai !== '' && $nilai !== null && !in_array($nilai, ['LULUS', 'TIDAK LULUS', 'BELUM LULUS'])) {
            $error[] = "Result must be LULUS / TIDAK LULUS / BELUM LULUS";
        }

        if ($gpa_score !== '' && $gpa_score !== null && !is_numeric($gpa_score)) {
            $error[] = "GPA score must be a number";
        }

        $tahun_valid = true;
        foreach (['Start year' => $tahun_mulai, 'End year' => $tahun_akhir] as $label => $tahun) {
            if ($tahun === '' || $tahun === null) {
                $error[] = $label . " must be inputted";
                $tahun_valid = false;
            } else if (!preg_match('/^\d{4}$/', (string)$tahun)) {
                $error[] = $label . " must be a 4 digit year";
                $tahun_valid = false;
            }
        }
        if ($tahun_valid && (int)$tahun_akhir < (int)$tahun_mulai) {
            $error[] = "End year must not be before start year";
        }

        if ($is_last_education !== '' && $is_last_education !== null && !in_array((string)$is_last_education, ['0', '1'], true)) {
            $error[] = "Last education must be 1/0";
        }

        return $error;
    }

    /**
     * Only one row per employee can be the last education.
     */
    private function reset_last_education($model, string $updated_by): void
    {
        if ((string)$model->is_last_education !== '1') {
            return;
        }

        TrnPendidikanModel::where('nik', $model->nik)->where('id', '<>', $model->id)->where('is_last_education', 1)->update([
            'is_last_education' => 0,
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            'updated_by' => $updated_by,
        ]);
    }

    public function insert_trn_pendidikan(Request $request)
    {
        $input = $request->all();
        unset($input['id']);

        $error = $this->validate_pendidikan($input);

        if (count($error) > 0) {
            $res['message'] = "Pendidikan data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $model = new TrnPendidikanModel();

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->created_by = $nik;
        $model->updated_by = $nik;

        $model->save();

        $this->reset_last_education($model, $nik);

        $res['message'] = 'Pendidikan created successfully';
        return $this->jsonTrue($res);
    }

    public function update_trn_pendidikan(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $model = TrnPendidikanModel::where('id', $id)->first();

        if (!$model) {
            $res['message'] = 'Pendidikan not found';
            return $this->jsonFalse($res);
        }

        $error = $this->validate_pendidikan($input);

        if (count($error) > 0) {
            $res['message'] = "Pendidikan data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        foreach ($input as $key => $value) {
            $model->{$key} = $value;
        }

        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;

        $model->save();

        $this->reset_last_education($model, $nik);

        $res['message'] = 'Pendidikan updated successfully';
        return $this->jsonTrue($res);
    }

    public function delete_trn_pendidikan(Request $request)
    {
        $input = $request->all();

        $ids = $input['id'] ?? [];
        $ids = is_array($ids) ? $ids : [$ids];

        if (count($ids) == 0) {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        if (TrnPendidikanModel::whereIn('id', $ids)->count() != count(array_unique($ids))) {
            $res['message'] = 'Pendidikan not found';
            return $this->jsonFalse($res);
        }

        TrnPendidikanModel::whereIn('id', $ids)->delete();

        $res['message'] = 'Pendidikan deleted successfully';
        return $this->jsonTrue($res);
    }

    /**
     * Date correction for a history row (riwayat). Rows are created by New Employee, PCN and termination
     * approval, so only tanggal_awal / tanggal_akhir (and tanggal_akhir_kontrak for tipe karyawan) can change.
     */
    private function update_riwayat_date(Request $request, string $model_class, string $label, bool $has_kontrak)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';

        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }

        $model = $model_class::where('id', $id)->first();

        if (!$model) {
            $res['message'] = $label . ' not found';
            return $this->jsonFalse($res);
        }

        $error = [];

        $this->normalize_input_date($input, 'tanggal_awal', 'Start date', true, $error);
        $this->normalize_input_date($input, 'tanggal_akhir', 'End date', false, $error);
        if ($has_kontrak) {
            $this->normalize_input_date($input, 'tanggal_akhir_kontrak', 'Contract end date', false, $error);
        }

        if (count($error) == 0) {
            $tanggal_awal = $input['tanggal_awal'];
            // Not sent: keep the stored end date. Empty: open ended, stored as 2999-12-31 like the approval flows.
            $tanggal_akhir = array_key_exists('tanggal_akhir', $input) ? ($input['tanggal_akhir'] ?? '2999-12-31') : ($model->tanggal_akhir ?? '2999-12-31');
            $tanggal_akhir = Carbon::parse($tanggal_akhir)->format('Y-m-d');

            if ($tanggal_akhir < $tanggal_awal) {
                $error[] = "End date must not be before start date";
            } else if ($model_class::where('nik', $model->nik)->where('id', '<>', $model->id)
                ->whereDate('tanggal_awal', '<=', $tanggal_akhir)
                ->where(function ($query) use ($tanggal_awal) {
                    $query->whereNull('tanggal_akhir')->orWhereDate('tanggal_akhir', '>=', $tanggal_awal);
                })->exists()) {
                $error[] = "Date range overlaps another " . strtolower($label) . " of this employee";
            }
        }

        if (count($error) > 0) {
            $res['message'] = $label . " data is not valid";
            $res['error'] = $error;
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $model->tanggal_awal = $tanggal_awal;
        $model->tanggal_akhir = $tanggal_akhir;
        if ($has_kontrak && array_key_exists('tanggal_akhir_kontrak', $input)) {
            $model->tanggal_akhir_kontrak = $input['tanggal_akhir_kontrak'];
        }
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;

        $model->save();

        $res['message'] = $label . ' updated successfully';
        return $this->jsonTrue($res);
    }

    public function update_trn_riwayat_detail_perusahaan(Request $request)
    {
        return $this->update_riwayat_date($request, TrnRiwayatDetailPerusahaanModel::class, 'Riwayat detail perusahaan', false);
    }

    public function update_trn_riwayat_posisi(Request $request)
    {
        return $this->update_riwayat_date($request, TrnRiwayatPosisiModel::class, 'Riwayat posisi', false);
    }

    public function update_trn_riwayat_tingkat_jabatan(Request $request)
    {
        return $this->update_riwayat_date($request, TrnRiwayatTingkatJabatanModel::class, 'Riwayat tingkat jabatan', false);
    }

    public function update_trn_riwayat_tipe_karyawan(Request $request)
    {
        return $this->update_riwayat_date($request, TrnRiwayatTipeKaryawanModel::class, 'Riwayat tipe karyawan', true);
    }

    public function get_trn_riwayat_jabatan(Request $request)
    {
        $input = $request->all();

        $data = TrnRiwayatJabatanModel::with([
            'biodata',
            'jabatan'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("kode_jabatan", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->biodata->nik,
                    "nama" => $item->biodata->nama,
                    "kode_perusahaan" => $item->jabatan->kode,
                    "nama_perusahaan" => $item->jabatan->nama,
                    "tanggal_awal" => $item->tanggal_awal,
                    "tanggal_akhir" => $item->tanggal_akhir,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_riwayat_posisi(Request $request)
    {
        $input = $request->all();

        $data = TrnRiwayatPosisiModel::with([
            'trn_posisi' => function ($query) {
                $query->with([
                    'trn_department.department',
                    'posisi'
                ]);
            },
            'biodata'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where('nik', 'LIKE', '%' . $input['text'] . '%')->orWhereHas('trn_posisi.posisi', function ($query) use ($input) {
                    $query->where('kode', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
                })->orWhereHas('trn_posisi.trn_department.department', function ($query) use ($input) {
                    $query->where('kode', 'LIKE', '%' . $input['text'] . '%')->orWhere('nama', 'LIKE', '%' . $input['text'] . '%');
                });
            });
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nama" => $item->biodata->nama,
                    "kode_posisi" => $item->trn_posisi->posisi->kode,
                    "nama_posisi" => $item->trn_posisi->posisi->nama,
                    "kode_department" => $item->trn_posisi->trn_department->department->kode,
                    "nama_department" => $item->trn_posisi->trn_department->department->nama,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_template_trn_posisi()
    {
        $spreadsheet = new Spreadsheet();
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Input Sheet');

        $row = [
            "id_trn_department",
            "kode_posisi"
        ];

        $sheet1->fromArray($row, null, "A1");
        $cellRange = 'A1' . ':C1';
        $sheet1->getStyle($cellRange)->applyFromArray([
            'font' => [
                'bold' => true,
            ]
        ]);

        $writer = new Xlsx($spreadsheet);
        ob_start();

        $writer->save('php://output');
        $excelContent = ob_get_clean();
        $base64ExcelContent = base64_encode($excelContent);

        $res["file"] = $base64ExcelContent;
        $this->jsonTrue($res);
    }

    public function save_trn_posisi(Request $request)
    {
        $input = $request->all();
        $filedata = base64_decode($input["file"]);

        $tempfile = tempnam(sys_get_temp_dir(), 'excel');
        file_put_contents($tempfile, $filedata);

        $spreadsheet = IOFactory::load($tempfile);
        $sheet = $spreadsheet->getActiveSheet();
        $data = $sheet->toArray();
        $key = array_shift($data);

        $key_row = [
            "id_trn_department",
            "kode_posisi"
        ];

        foreach ($key as $k) {
            if (!in_array($k, $key_row)) {
                $res["message"] = "Wrong template has been used, please download the template for uploading data";
                $this->jsonFalse($res);
            }
        }

        $result = [];
        foreach ($data as $row) {
            $result[] = array_combine($key, $row);
        }

        try {
            DB::beginTransaction();
            foreach ($result as $index => $row) {

                $trn_department = TrnDepartmentModel::where('id', $row["id_trn_department"])->first();
                if (!isset($trn_department)) {
                    $res["message"] = "Detail perusahaan not found in row " . $index + 2;
                    $this->jsonFalse($res);
                }

                $posisi = PosisiModel::where('kode', $row["kode_posisi"])->first();
                if (!isset($posisi)) {
                    $res["message"] = "Position not found in row " . $index + 2;
                }

                $data = TrnPosisiModel::where('kode_posisi', $posisi->kode)->where('id_trn_department', $trn_department->id)->first();

                $nik = $this->getNik($request->bearerToken());

                if (!$data) {
                    $data = new TrnPosisiModel();
                    $data->created_at = Carbon::now();
                    $data->created_by = $nik;
                }

                foreach ($key as $k) {
                    $data->{$k} = $row[$k];
                }

                $data->updated_at = Carbon::now();
                $data->updated_by = $nik;
                $data->save();
            }

            DB::commit();

        } catch (Throwable $e) {
            Log::error($e);
            DB::rollback();
            $res["message"] = "There is an error inserting Position";
            $this->jsonFalse($res);
        }

        $res["message"] = "Data successfully inserted/updated";
        $this->jsonTrue($res);
    }

    public function get_trn_riwayat_tingkat_jabatan(Request $request)
    {
        $input = $request->all();

        $trnModel = new TrnRiwayatTingkatJabatanModel();
        $biodataModel = new BiodataModel();
        $tingkatJabatanModel = new TingkatJabatanModel();

        $data = TrnRiwayatTingkatJabatanModel::query()
            ->from($trnModel->getTable() . ' as trtj')
            ->join($biodataModel->getTable() . ' as mb', 'trtj.nik', '=', 'mb.nik')
            ->leftJoin($tingkatJabatanModel->getTable() . ' as mtj', 'trtj.kode_tingkat_jabatan', '=', 'mtj.kode')
            ->when(isset($input["text"]), function ($query) use ($input) {
                $query->where(function ($q) use ($input) {
                    $q->where('trtj.nik', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('mb.nama', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('trtj.kode_tingkat_jabatan', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('mtj.kode', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('mtj.nama', 'LIKE', "%" . $input["text"] . "%");
                });
            })
            ->select([
                'trtj.*',
                'mb.nama',
                'mtj.kode as kode_tingkat_jabatan',
                'mtj.nama as nama_tingkat_jabatan'
            ])
            ->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "kode_tingkat_jabatan" => $item->kode_tingkat_jabatan,
                    "nama_tingkat_jabatan" => $item->nama_tingkat_jabatan,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_trn_riwayat_tipe_karyawan(Request $request)
    {
        $input = $request->all();

        $trtkModel = new TrnRiwayatTipeKaryawanModel();
        $biodataModel = new BiodataModel();
        $tipeKaryawanModel = new TipeKaryawanModel();

        $data = TrnRiwayatTipeKaryawanModel::query()
            ->from($trtkModel->getTable() . ' as trtk')
            ->join($biodataModel->getTable() . ' as mb', 'trtk.nik', '=', 'mb.nik')
            ->join($tipeKaryawanModel->getTable() . ' as mtk', 'trtk.kode_tipe_karyawan', '=', 'mtk.kode')
            ->when(isset($input["text"]), function ($query) use ($input) {
                $query->where(function ($q) use ($input) {
                    $q->where('trtk.nik', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('mb.nama', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('trtk.kode_tipe_karyawan', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('mtk.kode', 'LIKE', "%" . $input["text"] . "%")
                        ->orWhere('mtk.nama', 'LIKE', "%" . $input["text"] . "%");
                });
            })
            ->select([
                'trtk.*',
                'mb.nama',
                'mtk.kode as kode_tipe_karyawan_master',
                'mtk.nama as nama_tipe_karyawan'
            ])
            ->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "kode_tipe_karyawan" => $item->tipe_karyawan->kode,
                    "nama_tipe_karyawan" => $item->tipe_karyawan->nama,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_transaksi_department(Request $request)
    {
        $input = $request->all();

        $data = TrnDepartmentModel::with([
            'lokasi',
            'department'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            ## Search by kode and nama of both lokasi and department, grouped so other filters are not OR'd
            $text = "%" . $input["text"] . "%";
            $query->where(function ($query) use ($text) {
                $query->where("kode_department", "LIKE", $text)
                    ->orWhere("kode_lokasi", "LIKE", $text)
                    ->orWhereHas("lokasi", fn ($q) => $q->where("nama", "LIKE", $text))
                    ->orWhereHas("department", fn ($q) => $q->where("nama", "LIKE", $text));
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

                $formatted['nama_lokasi'] = $item->lokasi?->nama ?? null;
                $formatted['nama_department'] = $item->department?->nama ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_transaksi_hari_libur(Request $request)
    {
        $input = $request->all();

        $data = TrnHariLiburModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("deskripsi", "LIKE", "%" . $input["text"] . "%")
                ->orWhere("date", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? \Carbon\Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } elseif ($key === 'date') {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00')
                            ? \Carbon\Carbon::parse($item->{$key})->format('Y-m-d')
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

    public function get_transaksi_posisi(Request $request)
    {
        $input = $request->all();

        $data = TrnPosisiModel::with([
            'trn_department',
            'posisi'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode_posisi", "LIKE", "%" . $input["text"] . "%");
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

                $formatted['kode_department'] = $item->trn_department->kode_department ?? null;
                $formatted['kode_lokasi'] = $item->trn_department->kode_lokasi ?? null;
                $formatted['nama_posisi'] = $item->posisi->nama ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_trn_cnb_diary(Request $request)
    {
        $input = $request->all();

        $data = TrnCNBDiaryModel::with([
            'biodata'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("model", "LIKE", "%" . $input["text"] . "%")->orWhere("deskripsi", "LIKE", "%" . $input["text"] . "%");
        })->orderBy("id", "desc")->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                return [
                    "id" => $item->id,
                    "nik" => $item->nik,
                    "nama" => isset($item->biodata) ? $item->biodata->nama : null,
                    "model" => $item->model,
                    "before_value" => $item->before_value,
                    "after_value" => $item->after_value,
                    "deskripsi" => $item->deskripsi,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }
}

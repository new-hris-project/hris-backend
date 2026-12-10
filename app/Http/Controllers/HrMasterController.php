<?php

namespace App\Http\Controllers;

use App\Models\AgamaModel;
use App\Models\BankModel;
use App\Models\BiodataModel;
use App\Models\BPJSKesehatanDetailModel;
use App\Models\BPJSKesehatanModel;
use App\Models\BPJSTKDetailModel;
use App\Models\BPJSTKModel;
use App\Models\DepartmentModel;
use App\Models\EtnisModel;
use App\Models\GrupBisnisModel;
use App\Models\InstitusiPendidikanModel;
use App\Models\JabatanModel;
use App\Models\JurusanPendidikanModel;
use App\Models\KotaModel;
use App\Models\KPPDetailModel;
use App\Models\KPPModel;
use App\Models\LokasiGrupModel;
use App\Models\LokasiModel;
use App\Models\NegaraModel;
use App\Models\NPPBPJSKesDetailModel;
use App\Models\NPPBPJSKesModel;
use App\Models\NPPBPJSTKDetailModel;
use App\Models\NPPBPJSTKModel;
use App\Models\PelanggaranModel;
use App\Models\PenomoranModel;
use App\Models\PerusahaanModel;
use App\Models\SettingAttendanceModel;
use App\Models\PosisiDetailModel;
use App\Models\PosisiModel;
use App\Models\PPHTemplateDetailKriteriaModel;
use App\Models\PPHTemplateModel;
use App\Models\ProvinsiModel;
use App\Models\PTKPModel;
use App\Models\StatusPernikahanModel;
use App\Models\TerminasiBpjsMapModel;
use App\Models\TerminasiModel;
use App\Models\TingkatJabatanModel;
use App\Models\TingkatPeringatanDetailModel;
use App\Models\TingkatPeringatanGrupBisnisModel;
use App\Models\TingkatPeringatanModel;
use App\Models\TipeAkunBankModel;
use App\Models\TipeKartuModel;
use App\Models\TipeKaryawanModel;
use App\Models\TipeLokasiModel;
use App\Models\TipeOrganisasiModel;
use App\Models\TipePTKPModel;
use App\Models\TrnBankPerusahaanModel;
use App\Models\TrnDepartmentModel;
use App\Models\TrnDetailPerusahaanModel;
use App\Models\TrnKartuTandaPengenalModel;
use App\Models\TrnKeluargaModel;
use App\Models\TrnPelanggaranModel;
use App\Models\TrnPendidikanModel;
use App\Models\TrnPosisiModel;
use App\Models\TrnRiwayatDetailPerusahaanModel;
use App\Models\TrnRiwayatJabatanModel;
use App\Models\TrnRiwayatPelanggaranModel;
use App\Models\TrnRiwayatPosisiModel;
use App\Models\TrnRiwayatTingkatJabatanModel;
use App\Models\TrnRiwayatTipeKaryawanModel;
use App\Models\UnitBisnisModel;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class HrMasterController extends BaseController
{

    public function get_agama(Request $request)
    {
        $input = $request->all();

        $data = AgamaModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_bank(Request $request)
    {
        $input = $request->all();

        $data = BankModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%")->orWhere("kode_bi", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "kode_bi" => $item->kode_bi,
                    "aktif" => $item->aktif,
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

    public function get_biodata(Request $request)
    {
        $input = $request->all();

        $data = BiodataModel::with([
            // 'status_pernikahan',
            'agama',
            'etnis',
            'riwayat_detail_perusahaan.detail_perusahaan.lokasi',
            'riwayat_posisi.trn_posisi' => function ($query) {
                $query->with([
                    'posisi',
                    'trn_department.department',
                    'trn_department.lokasi'
                ]);
            },
            'riwayat_tingkat_jabatan.tingkat_jabatan',
            'riwayat_tipe_karyawan.tipe_karyawan',
        ])->when(isset($input["text"]), function ($query) use ($input) {
            ## Grouped so the orWhere doesn't escape the status filter
            $query->where(function ($query) use ($input) {
                $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["status"]), function ($query) use ($input) {
            ## aktif: not resigned or resigns after today, resign: tanggal_resign is today or before, all: no filter
            $today = Carbon::now()->format('Y-m-d');

            if (strtolower($input["status"]) == "aktif") {
                $query->where(function ($query) use ($today) {
                    $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '>', $today);
                });
            } elseif (strtolower($input["status"]) == "resign") {
                $query->whereNotNull('tanggal_resign')->where('tanggal_resign', '<=', $today);
            }
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                $status = isset($item->tanggal_resign) && Carbon::parse($item->tanggal_resign)->lte(Carbon::now()->startOfDay()) ? "Inaktif" : "Aktif";

                ## Lokasi payroll from detail perusahaan, lokasi fisik from the department of the posisi
                $lokasiPayroll = $item->riwayat_detail_perusahaan?->detail_perusahaan?->lokasi;
                $trnPosisi = $item->riwayat_posisi?->trn_posisi;
                $department = $trnPosisi?->trn_department?->department;
                $lokasiFisik = $trnPosisi?->trn_department?->lokasi;
                $posisi = $trnPosisi?->posisi;
                $tingkatJabatan = $item->riwayat_tingkat_jabatan?->tingkat_jabatan;
                $tipeKaryawan = $item->riwayat_tipe_karyawan?->tipe_karyawan;

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_lahir" => $item->tanggal_lahir,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "status" => $status,
                    "jenis_kelamin" => $item->jenis_kelamin,
                    "kode_status_pernikahan" => $item->status_pernikahan->kode,
                    "nama_status_pernikahan" => $item->status_pernikahan->nama,
                    "kode_agama" => $item->agama->kode,
                    "nama_agama" => $item->agama->nama,
                    "kode_etnis" => isset($item->etnis) ? $item->etnis->kode : null,
                    "nama_etnis" => isset($item->etnis) ? $item->etnis->nama : null,
                    "email_kantor" => $item->email_kantor,
                    "email_pribadi" => $item->email_pribadi,
                    "no_telp_01" => $item->no_telp_01,
                    "no_telp_02" => $item->no_telp_02,
                    "alamat_ktp" => $item->alamat_ktp,
                    "alamat_domisili" => $item->alamat_domisili,
                    "kode_department" => $department?->kode,
                    "nama_department" => $department?->nama,
                    "kode_lokasi_payroll" => $lokasiPayroll?->kode,
                    "nama_lokasi_payroll" => $lokasiPayroll?->nama,
                    "kode_posisi" => $posisi?->kode,
                    "nama_posisi" => $posisi?->nama,
                    "kode_lokasi_fisik" => $lokasiFisik?->kode,
                    "nama_lokasi_fisik" => $lokasiFisik?->nama,
                    "kode_tingkat_jabatan" => $tingkatJabatan?->kode,
                    "nama_tingkat_jabatan" => $tingkatJabatan?->nama,
                    "kode_tipe_karyawan" => $tipeKaryawan?->kode,
                    "nama_tipe_karyawan" => $tipeKaryawan?->nama,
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

    public function get_personal_data_center(Request $request)
    {
        $this->jsonTrue($this->personal_data_center_page($request->all()));
    }

    ## Same list and row format as personal_data_center, but only employees who are active and not terminated
    public function get_personal_gaji_employee(Request $request)
    {
        $input = $request->all();
        $input["status"] = "active";

        $this->jsonTrue($this->personal_data_center_page($input));
    }

    private function personal_data_center_page(array $input): array
    {
        $normalizeFilter = function ($value) {
            if (!isset($value)) return null;
            return is_array($value) ? $value : explode(',', $value);
        };

        $groupBisnisFilter = $normalizeFilter($input["group_bisnis"] ?? null);
        $groupLokasiFilter = $normalizeFilter($input["group_lokasi"] ?? null);
        $lokasiFilter = $normalizeFilter($input["lokasi"] ?? null);
        $tipeOrganisasiFilter = $normalizeFilter($input["tipe_organisasi"] ?? null);
        $posisiFilter = $normalizeFilter($input["kode_posisi"] ?? null);

        $data = BiodataModel::with([
            'status_pernikahan',
            'agama',
            'etnis',
            'riwayat_detail_perusahaan.detail_perusahaan.perusahaan.grup_bisnis',
            'riwayat_detail_perusahaan.detail_perusahaan.lokasi.lokasi_grup',
            'riwayat_posisi.trn_posisi' => function ($query) {
                $query->with([
                    'posisi',
                    'trn_department.department.tipe_organisasi',
                    'trn_department.lokasi'
                ]);
            },
            'riwayat_tingkat_jabatan.tingkat_jabatan',
            'riwayat_tipe_karyawan.tipe_karyawan',
        ])->when(isset($input["text"]), function ($query) use ($input) {
            ## Grouped so the orWhere doesn't escape the other filters
            $query->where(function ($query) use ($input) {
                $query->where("nik", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when($groupBisnisFilter, function ($query) use ($groupBisnisFilter) {
            $query->whereHas('riwayat_detail_perusahaan.detail_perusahaan.perusahaan', function ($q) use ($groupBisnisFilter) {
                $q->whereIn('kode_grup_bisnis', $groupBisnisFilter);
            });
        })->when($groupLokasiFilter, function ($query) use ($groupLokasiFilter) {
            $query->whereHas('riwayat_detail_perusahaan.detail_perusahaan.lokasi', function ($q) use ($groupLokasiFilter) {
                $q->whereIn('kode_lokasi_grup', $groupLokasiFilter);
            });
        })->when($lokasiFilter, function ($query) use ($lokasiFilter) {
            $query->whereHas('riwayat_detail_perusahaan.detail_perusahaan.lokasi', function ($q) use ($lokasiFilter) {
                $q->whereIn('kode', $lokasiFilter);
            });
        })->when($tipeOrganisasiFilter, function ($query) use ($tipeOrganisasiFilter) {
            $query->whereHas('riwayat_posisi.trn_posisi.trn_department.department', function ($q) use ($tipeOrganisasiFilter) {
                $q->whereIn('kode_tipe_organisasi', $tipeOrganisasiFilter);
            });
        })->when($posisiFilter, function ($query) use ($posisiFilter) {
            $query->whereHas('riwayat_posisi.trn_posisi', function ($q) use ($posisiFilter) {
                $q->whereIn('kode_posisi', $posisiFilter);
            });
        })->when(isset($input["status"]), function ($query) use ($input) {
            $today = Carbon::now()->format('Y-m-d');

            $activeCondition = function ($q) use ($today) {
                $q->where('tanggal_awal', '<=', $today)
                    ->where('tanggal_awal', '!=', '0000-00-00')
                    ->where(function ($q2) use ($today) {
                        $q2->whereNull('tanggal_akhir')
                            ->orWhere('tanggal_akhir', '0000-00-00')
                            ->orWhere('tanggal_akhir', '>=', $today);
                    });
            };

            ## Terminated or resigned: tanggal_resign is set on termination approval, effective today or earlier
            $resignedCondition = function ($q) use ($today) {
                $q->whereNotNull('tanggal_resign')
                    ->where('tanggal_resign', '!=', '0000-00-00')
                    ->where('tanggal_resign', '<=', $today);
            };

            if (strtolower($input["status"]) == "active") {
                $query->whereHas('riwayat_tingkat_jabatan', $activeCondition)
                    ->whereNot($resignedCondition);
            } elseif (strtolower($input["status"]) == "inactive") {
                ## Exact complement of active, so every employee is in exactly one set
                $query->where(function ($q) use ($activeCondition, $resignedCondition) {
                    $q->whereDoesntHave('riwayat_tingkat_jabatan', $activeCondition)
                        ->orWhere($resignedCondition);
                });
            }
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        ## Position histories of the whole page in one query (was one query per employee for nama_jabatan)
        $riwayatPosisiPerNik = TrnRiwayatPosisiModel::with('trn_posisi.posisi')
            ->whereIn('nik', $data->getCollection()->pluck('nik')->all())
            ->orderBy('tanggal_awal', 'desc')
            ->orderBy('id', 'desc') ## same start date: the latest record (the former query picked one at random)
            ->get()
            ->groupBy('nik');

        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($riwayatPosisiPerNik) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                $detailPerusahaan = $item->riwayat_detail_perusahaan?->detail_perusahaan;
                $perusahaan = $detailPerusahaan?->perusahaan;
                $grupBisnis = $perusahaan?->grup_bisnis;
                $lokasi = $detailPerusahaan?->lokasi;
                $lokasiGrup = $lokasi?->lokasi_grup;

                ## Lokasi payroll from detail perusahaan, lokasi fisik from the department of the posisi
                $trnPosisi = $item->riwayat_posisi?->trn_posisi;
                $department = $trnPosisi?->trn_department?->department;
                $lokasiFisik = $trnPosisi?->trn_department?->lokasi;
                $posisi = $trnPosisi?->posisi;
                $tipeOrganisasi = $department?->tipe_organisasi;
                $tingkatJabatan = $item->riwayat_tingkat_jabatan?->tingkat_jabatan;
                $tipeKaryawan = $item->riwayat_tipe_karyawan?->tipe_karyawan;

                $riwayatTingkatJabatan = $item->riwayat_tingkat_jabatan;
                $today = Carbon::now()->startOfDay();
                $status = "Inactive";

                if (isset($riwayatTingkatJabatan)) {
                    $tanggalAwalRaw = $riwayatTingkatJabatan->getRawOriginal('tanggal_awal');
                    $tanggalAkhirRaw = $riwayatTingkatJabatan->getRawOriginal('tanggal_akhir');

                    $tanggalAwal = ($riwayatTingkatJabatan->tanggal_awal && $tanggalAwalRaw != '0000-00-00')
                        ? Carbon::parse($riwayatTingkatJabatan->tanggal_awal) : null;
                    $tanggalAkhir = ($riwayatTingkatJabatan->tanggal_akhir && $tanggalAkhirRaw != '0000-00-00')
                        ? Carbon::parse($riwayatTingkatJabatan->tanggal_akhir) : null;

                    if ($tanggalAwal && $tanggalAwal->lte($today) && (!$tanggalAkhir || $tanggalAkhir->gte($today))) {
                        $status = "Active";
                    }
                }

                ## Terminated or resigned on or before today is inactive, same rule as the status filter
                $tanggalResignRaw = $item->getRawOriginal('tanggal_resign');
                if ($tanggalResignRaw && $tanggalResignRaw != '0000-00-00' && Carbon::parse($tanggalResignRaw)->lte($today)) {
                    $status = "Inactive";
                }

                $namaJabatan = null;
                if (isset($riwayatTingkatJabatan)) {
                    ## Latest position that started inside the job level period (same as the former whereBetween; no end date matches nothing)
                    $awal = substr((string) $riwayatTingkatJabatan->getRawOriginal('tanggal_awal'), 0, 10);
                    $akhir = $riwayatTingkatJabatan->getRawOriginal('tanggal_akhir');
                    $akhir = $akhir === null ? null : substr((string) $akhir, 0, 10);
                    $riwayatPosisiSesuaiJabatan = $akhir === null ? null : ($riwayatPosisiPerNik->get($item->nik) ?? collect())
                        ->first(function ($riwayat) use ($awal, $akhir) {
                            $mulai = substr((string) $riwayat->getRawOriginal('tanggal_awal'), 0, 10);

                            return $mulai >= $awal && $mulai <= $akhir;
                        });

                    $namaJabatan = $riwayatPosisiSesuaiJabatan?->trn_posisi?->posisi?->nama;
                }

                ## Current staff type period, only for a staff type with a period (bulan > 0)
                $riwayatTipeKaryawan = $item->riwayat_tipe_karyawan;
                $tanggalAwalTipeRaw = $riwayatTipeKaryawan?->getRawOriginal('tanggal_awal');
                $tanggalAkhirKontrakRaw = $riwayatTipeKaryawan?->getRawOriginal('tanggal_akhir_kontrak');
                $punyaPeriode = isset($tipeKaryawan) && $tipeKaryawan->bulan > 0;
                $tanggalAwalTipe = $punyaPeriode && $tanggalAwalTipeRaw && $tanggalAwalTipeRaw != '0000-00-00'
                    ? Carbon::parse($tanggalAwalTipeRaw)->format('Y-m-d') : null;
                $tanggalAkhirKontrak = $punyaPeriode && $tanggalAkhirKontrakRaw && $tanggalAkhirKontrakRaw != '0000-00-00'
                    ? Carbon::parse($tanggalAkhirKontrakRaw)->format('Y-m-d') : null;

                return [
                    "nik" => $item->nik,
                    "nama" => $item->nama,
                    "tanggal_lahir" => $item->tanggal_lahir,
                    "tanggal_bergabung" => $item->tanggal_bergabung,
                    "tanggal_resign" => $item->tanggal_resign,
                    "status" => $status,
                    "jenis_kelamin" => $item->jenis_kelamin,
                    "kode_status_pernikahan" => $item->status_pernikahan?->kode,
                    "nama_status_pernikahan" => $item->status_pernikahan?->nama,
                    "kode_agama" => $item->agama?->kode,
                    "nama_agama" => $item->agama?->nama,
                    "kode_etnis" => $item->etnis?->kode,
                    "nama_etnis" => $item->etnis?->nama,
                    "email_kantor" => $item->email_kantor,
                    "email_pribadi" => $item->email_pribadi,
                    "no_telp_01" => $item->no_telp_01,
                    "no_telp_02" => $item->no_telp_02,
                    "alamat_ktp" => $item->alamat_ktp,
                    "alamat_domisili" => $item->alamat_domisili,
                    "kode_perusahaan" => $perusahaan?->kode,
                    "nama_perusahaan" => $perusahaan?->nama,
                    "kode_department" => $department?->kode,
                    "nama_department" => $department?->nama,
                    "kode_lokasi_payroll" => $lokasi?->kode,
                    "nama_lokasi_payroll" => $lokasi?->nama,
                    "kode_posisi" => $posisi?->kode,
                    "nama_posisi" => $posisi?->nama,
                    "kode_lokasi_fisik" => $lokasiFisik?->kode,
                    "nama_lokasi_fisik" => $lokasiFisik?->nama,
                    "kode_tingkat_jabatan" => $tingkatJabatan?->kode ?? $riwayatTingkatJabatan?->kode_tingkat_jabatan,
                    "nama_tingkat_jabatan" => $tingkatJabatan?->nama,
                    "kode_tipe_karyawan" => $tipeKaryawan?->kode,
                    "nama_tipe_karyawan" => $tipeKaryawan?->nama,
                    "tanggal_awal_tipe_karyawan" => $tanggalAwalTipe,
                    "tanggal_akhir_kontrak" => $tanggalAkhirKontrak,
                    "nama_jabatan" => $namaJabatan,
                    "kode_tipe_organisasi" => $tipeOrganisasi?->kode,
                    "nama_tipe_organisasi" => $tipeOrganisasi?->nama,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["total_data"] = $data->total();
        $res["data"] = $data->items();

        return $res;
    }

    public function get_department(Request $request)
    {
        $input = $request->all();

        $data = DepartmentModel::with([
            'tipe_organisasi'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "kode_tipe_organisasi" => $item->tipe_organisasi->kode,
                    "nama_tipe_organisasi" => $item->tipe_organisasi->nama,
                    "aktif" => $item->aktif,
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

    public function get_etnis(Request $request)
    {
        $input = $request->all();

        $data = EtnisModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_grup_bisnis(Request $request)
    {
        $input = $request->all();

        $data = GrupBisnisModel::with('grup_bisnis')->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {

                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "kode_unit_bisnis" => $item->grup_bisnis->kode,
                    "nama_grup_bisnis" => $item->grup_bisnis->nama,
                    "aktif" => $item->aktif,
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

    public function get_institusi_pendidikan(Request $request)
    {
        $input = $request->all();

        $data = InstitusiPendidikanModel::with('kota')->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "alamat" => $item->alamat,
                    "no_telp" => $item->no_telp,
                    "kode_kota" => $item->kota->kode,
                    "nama_kota" => $item->kota->nama,
                    "website" => $item->website,
                    "aktif" => $item->aktif,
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

    public function get_jabatan(Request $request)
    {
        $input = $request->all();

        $data = JabatanModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_jurusan_pendidikan(Request $request)
    {
        $input = $request->all();

        $data = JurusanPendidikanModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "tingkat_pendidikan" => $item->tingkat_pendidikan,
                    "nama_fakultas" => $item->nama_fakultas,
                    "aktif" => $item->aktif,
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

    public function get_kota(Request $request)
    {
        $input = $request->all();

        $kategori = $this->kategori_parts($input["kategori"] ?? []);

        ## summary=1 returns only the number of kota per group, needs kategori
        $summary = filter_var($input["summary"] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($summary && count($kategori) == 0) {
            $res["message"] = "Kategori is required for summary";
            return $this->jsonFalse($res);
        }

        ## Group filters, both optional, a single kode or a list
        $kode_provinsi = $input["kode_provinsi"] ?? '';
        $kode_negara = $input["kode_negara"] ?? '';

        ## city_only=1 hides the rows that are a whole province (config dinas.province_level_kota), for the Dinas city pickers
        // $city_only = filter_var($input["city_only"] ?? false, FILTER_VALIDATE_BOOLEAN);
        $city_only = true;

        ## domestic=1 keeps only the cities whose province is in Indonesia (config dinas.domestic_negara), for a Domestic trip
        $domestic = filter_var($input["domestic"] ?? false, FILTER_VALIDATE_BOOLEAN);

        ## area (business trip, same lists as api-employee-self-service GET get_city; from api-hris 72a54e7a): national = cities of a
        ## National Domestic trip (mst_kota.is_kota_besar = 1), regional (&kode_provinsi=) = cities of a Regional trip inside one
        ## province (mst_kota.tampil_regional = 1), international = the big cities of every country (is_kota_besar = 1).
        $area = strtolower(trim((string)($input["area"] ?? '')));
        $area = in_array($area, ['national', 'regional', 'international'], true) ? $area : '';
        $domestic = $domestic || in_array($area, ['national', 'regional'], true);

        $query = KotaModel::with('provinsi.negara')->when($city_only, function ($query) {
            $query->whereNotIn('kode', config('dinas.province_level_kota'));
        })->when($domestic, function ($query) {
            ## the Domestic picker lists active cities only (merged Jakarta sub-cities are aktif = 0); the admin list keeps them
            $query->where('aktif', 1)->whereHas('provinsi', function ($query) {
                $query->where('kode_negara', config('dinas.domestic_negara'));
            });
        })->when($area === 'national' || $area === 'international', function ($query) {
            $query->where('aktif', 1)->where('is_kota_besar', 1);
        })->when($area === 'regional', function ($query) {
            $query->where('aktif', 1)->where('tampil_regional', 1);
        })->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when($kode_provinsi !== '', function ($query) use ($kode_provinsi) {
            $query->whereIn('kode_provinsi', (array)$kode_provinsi);
        })->when($kode_negara !== '', function ($query) use ($kode_negara) {
            $query->whereHas('provinsi', function ($query) use ($kode_negara) {
                $query->whereIn('kode_negara', (array)$kode_negara);
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        });

        $map = function ($item) use ($domestic) {
            $createdRaw = $item->getRawOriginal('created_at');
            $updatedRaw = $item->getRawOriginal('updated_at');

            return [
                "kode" => $item->kode,
                ## a Domestic trip shows no trailing country code ("Jakarta Utara (ID)" -> "Jakarta Utara"); response only
                "nama" => $domestic ? (preg_replace('/\s*\([A-Z]{2}\)$/', '', (string) $item->nama) ?? $item->nama) : $item->nama,
                "kode_provinsi" => $item->provinsi->kode,
                "nama_provinsi" => $item->provinsi->nama,
                "kode_negara" => $item->provinsi->negara?->kode,
                "nama_negara" => $item->provinsi->negara?->nama,
                "aktif" => $item->aktif,
                "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
            ];
        };

        if (count($kategori) == 0) {
            $limit = (int)($input["limit"] ?? 0);
            $limit = $limit < 1 ? 20 : min($limit, 100);
            $data = $query->orderBy('nama')->orderBy('kode')->paginate($limit, ['*'], 'page', max((int)($input["page"] ?? 1), 1));

            /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
            $data->setCollection($data->getCollection()->map($map));

            $res["total_page"] = $data->lastPage();
            $res["last_page"] = $data->lastPage();
            $res["current_page"] = $data->currentPage();
            $res["total"] = $data->total();
            $res["per_page"] = $data->perPage();
            $res["has_more"] = $data->hasMorePages();
            $res["data"] = $data->items();
            $this->jsonTrue($res);
        }

        $allowed = ["kode_negara", "nama_negara", "kode_provinsi", "nama_provinsi"];
        $invalid = array_diff($kategori, $allowed);
        if (count($invalid) > 0) {
            $res["message"] = "Kategori " . implode(', ', $invalid) . " is not valid, use " . implode(', ', $allowed);
            return $this->jsonFalse($res);
        }

        ## Grouped view shows every kota, no pagination
        ## Negara / provinsi come from relations, so the rows are sorted after mapping, by the kategori in order
        $rows = $query->get()->map($map)->sortBy(array_merge(
            array_map(fn($key) => [$key, 'asc'], $kategori),
            [['kode', 'asc']]
        ))->values()->all();

        $res["data"] = $summary ? $this->summary_by_kategori($rows, $kategori) : $this->group_by_kategori($rows, $kategori);
        $this->jsonTrue($res);
    }

    public function get_lokasi(Request $request)
    {
        $input = $request->all();

        $kategori = $this->kategori_parts($input["kategori"] ?? []);

        $query = LokasiModel::with([
            'lokasi_grup',
            'tipe_lokasi',
            'kota'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        });

        $map = function ($item) {
            $createdRaw = $item->getRawOriginal('created_at');
            $updatedRaw = $item->getRawOriginal('updated_at');

            return [
                "kode" => $item->kode,
                "nama" => $item->nama,
                "kode_lokasi_grup" => isset($item->lokasi_grup) ? $item->lokasi_grup->kode : null,
                "nama_lokasi_grup" => isset($item->lokasi_grup) ? $item->lokasi_grup->nama : null,
                "kode_tipe_lokasi" => $item->tipe_lokasi->kode,
                "nama_tipe_lokasi" => $item->tipe_lokasi->nama,
                "kode_kota" => isset($item->kota) ? $item->kota->kode : null,
                "nama_kota" => isset($item->kota) ? $item->kota->nama : null,
                "aktif" => $item->aktif,
                "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
            ];
        };

        if (count($kategori) == 0) {
            $data = $query->paginate($input["limit"] ?? 10);

            /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
            $data->setCollection($data->getCollection()->map($map));

            $res["total_page"] = $data->lastPage();
            $res["current_page"] = $data->currentPage();
            $res["data"] = $data->items();
            $this->jsonTrue($res);
        }

        $allowed = ["kode_lokasi_grup", "nama_lokasi_grup", "kode_tipe_lokasi", "nama_tipe_lokasi", "kode_kota", "nama_kota"];
        $invalid = array_diff($kategori, $allowed);
        if (count($invalid) > 0) {
            $res["message"] = "Kategori " . implode(', ', $invalid) . " is not valid, use " . implode(', ', $allowed);
            return $this->jsonFalse($res);
        }

        ## Grouped view shows every lokasi, no pagination
        ## Lokasi grup / tipe lokasi come from relations, so the rows are sorted after mapping, by the kategori in order
        $rows = $query->get()->map($map)->sortBy(array_merge(
            array_map(fn($key) => [$key, 'asc'], $kategori),
            [['kode', 'asc']]
        ))->values()->all();

        $res["data"] = $this->group_by_kategori($rows, $kategori);
        $this->jsonTrue($res);
    }

    ## Lokasi of a company, mapping from trn_detail_perusahaan
    public function get_lokasi_by_perusahaan(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        if ($kode_perusahaan === '') {
            $res['message'] = 'Kode perusahaan is required!';
            return $this->jsonFalse($res);
        }

        $kode_lokasi = TrnDetailPerusahaanModel::where('kode_perusahaan', $kode_perusahaan)->select('kode_lokasi');

        return $this->lokasi_response(LokasiModel::whereIn('kode', $kode_lokasi), $input);
    }

    ## Company bank accounts (trn_bank_perusahaan), for choosing the company account of an employee's bank account.
    ## Optional text matches company name or code, account number or account name; without text, all accounts.
    public function get_bank_perusahaan(Request $request): void
    {
        $text = $request->input('text');
        $text = is_string($text) ? trim($text) : '';
        $kodePerusahaan = $request->input('kode_perusahaan');
        $kodePerusahaan = is_string($kodePerusahaan) ? trim($kodePerusahaan) : '';

        $data = TrnBankPerusahaanModel::with(['bank', 'perusahaan'])
            ->when($kodePerusahaan !== '', function ($query) use ($kodePerusahaan): void {
                $query->where('kode_perusahaan', $kodePerusahaan);
            })
            ->when($text !== '', function ($query) use ($text): void {
                $like = '%' . $text . '%';
                $query->where(function ($query) use ($like): void {
                    $query->where('kode_perusahaan', 'LIKE', $like)
                        ->orWhere('nomor_akun', 'LIKE', $like)
                        ->orWhere('nama_akun', 'LIKE', $like)
                        ->orWhereHas('perusahaan', function ($query) use ($like): void {
                            $query->where('nama', 'LIKE', $like);
                        });
                });
            })
            ->orderBy('id')->get()
            ->map(function (TrnBankPerusahaanModel $item): array {
                return [
                    "id" => $item->id,
                    "kode_perusahaan" => $item->kode_perusahaan,
                    "nama_perusahaan" => $item->perusahaan?->nama,
                    "kode_bank" => $item->kode_bank,
                    "nama_bank" => $item->bank?->nama,
                    "kode_tipe_bank" => $item->kode_tipe_bank,
                    "nomor_akun" => $item->nomor_akun,
                    "nama_akun" => $item->nama_akun,
                    "deskripsi" => $item->deskripsi,
                ];
            })->values();

        $this->jsonTrue(["data" => $data]);
    }

    ## Lokasi of a department, mapping from trn_department
    public function get_lokasi_by_department(Request $request)
    {
        $input = $request->all();

        $kode_department = $input['kode_department'] ?? '';
        if ($kode_department === '') {
            $res['message'] = 'Kode department is required!';
            return $this->jsonFalse($res);
        }

        $kode_lokasi = TrnDepartmentModel::where('kode_department', $kode_department)->select('kode_lokasi');

        return $this->lokasi_response(LokasiModel::whereIn('kode', $kode_lokasi), $input);
    }

    ## Same output as get_lokasi, $query is LokasiModel query that is already filtered by the mapping
    private function lokasi_response($query, $input)
    {
        $data = $query->with([
            'lokasi_grup',
            'tipe_lokasi'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "kode_lokasi_grup" => $item->lokasi_grup?->kode,
                    "nama_lokasi_grup" => $item->lokasi_grup?->nama,
                    "kode_tipe_lokasi" => $item->tipe_lokasi?->kode,
                    "nama_tipe_lokasi" => $item->tipe_lokasi?->nama,
                    "aktif" => $item->aktif,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        return $this->jsonTrue($res);
    }

    public function get_lokasi_grup(Request $request)
    {
        $input = $request->all();

        $data = LokasiGrupModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_negara(Request $request)
    {
        $input = $request->all();

        $data = NegaraModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_pelanggaran(Request $request)
    {
        $input = $request->all();
        $nik = $input["nik"] ?? '';

        ## nik: only the violations that have a level mapped for the employee's business group
        $kode_mapped = null;
        if ($nik !== '') {
            $biodata = BiodataModel::with([
                'riwayat_detail_perusahaan.detail_perusahaan.perusahaan.grup_bisnis',
            ])->where('nik', $nik)->first();
            if (!isset($biodata)) {
                $res["message"] = "Biodata not found";
                return $this->jsonFalse($res);
            }

            $kode_grup_bisnis = $biodata->riwayat_detail_perusahaan->detail_perusahaan->perusahaan->grup_bisnis->kode ?? null;
            $kode_mapped = TingkatPeringatanDetailModel::whereIn('id', TingkatPeringatanGrupBisnisModel::where('kode_grup_bisnis', $kode_grup_bisnis)->select('id_tingkat_peringatan_detail'))
                ->pluck('kode_pelanggaran');
        }

        $data = PelanggaranModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->when(isset($kode_mapped), function ($query) use ($kode_mapped) {
            $query->whereIn('kode', $kode_mapped);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "deskripsi" => $item->deskripsi,
                    "aktif" => $item->aktif,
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

    ## Numbering policies and counters (mst_penomoran), newest period first. Filters: tabel, tahun, bulan, inisial, limit.
    ## nomor_berikutnya is the number the next save of that counter will get
    public function get_penomoran(Request $request): void
    {
        $input = $request->all();

        $filters = [];
        foreach (['tabel', 'tahun', 'bulan', 'inisial'] as $key) {
            if (is_scalar($input[$key] ?? null) && trim((string) $input[$key]) !== '') {
                $filters[$key] = trim((string) $input[$key]);
            }
        }

        $data = PenomoranModel::where($filters)
            ->orderBy('tabel')->orderByDesc('tahun')->orderByDesc('bulan')->orderBy('inisial')
            ->paginate((int) ($input["limit"] ?? 10));

        $data->setCollection(
            $data->getCollection()->map(function (PenomoranModel $item): array {
                $tanggal = Carbon::create((int) $item->tahun, (int) ($item->bulan ?? 1), 1);

                return [
                    "id" => $item->id,
                    "tabel" => $item->tabel,
                    "policy" => $item->policy,
                    "tahun" => (int) $item->tahun,
                    "bulan" => $item->bulan === null ? null : (int) $item->bulan,
                    "inisial" => $item->inisial,
                    "nomor" => (int) $item->nomor,
                    "nomor_berikutnya" => PenomoranModel::render($item->policy, $tanggal, $item->inisial, (int) $item->nomor + 1),
                    "created_at" => $item->getRawOriginal('created_at'),
                    "updated_at" => $item->getRawOriginal('updated_at'),
                    "created_by" => $item->created_by,
                    "updated_by" => $item->updated_by,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        $this->jsonTrue($res);
    }

    public function get_perusahaan(Request $request)
    {
        $input = $request->all();

        $kategori = $this->kategori_parts($input["kategori"] ?? []);

        ## summary=1 returns only the number of perusahaan per group, needs kategori
        $summary = filter_var($input["summary"] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($summary && count($kategori) == 0) {
            $res["message"] = "Kategori is required for summary";
            return $this->jsonFalse($res);
        }

        ## Group filters, both optional, a single kode or a list
        $kode_grup_bisnis = $input["kode_grup_bisnis"] ?? '';
        $kode_unit_bisnis = $input["kode_unit_bisnis"] ?? '';

        $query = PerusahaanModel::with([
            'grup_bisnis.unit_bisnis',
            'detail_perusahaan.lokasi',
            'setting_attendance'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when($kode_grup_bisnis !== '', function ($query) use ($kode_grup_bisnis) {
            $query->whereIn('kode_grup_bisnis', (array)$kode_grup_bisnis);
        })->when($kode_unit_bisnis !== '', function ($query) use ($kode_unit_bisnis) {
            $query->whereHas('grup_bisnis', function ($query) use ($kode_unit_bisnis) {
                $query->whereIn('kode_unit_bisnis', (array)$kode_unit_bisnis);
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        });

        $map = function ($item) {
            $createdRaw = $item->getRawOriginal('created_at');
            $updatedRaw = $item->getRawOriginal('updated_at');

            return [
                "kode" => $item->kode,
                "nama" => $item->nama,
                "kode_grup_bisnis" => $item->grup_bisnis->kode,
                "nama_grup_bisnis" => $item->grup_bisnis->nama,
                "kode_unit_bisnis" => $item->grup_bisnis->unit_bisnis?->kode,
                "nama_unit_bisnis" => $item->grup_bisnis->unit_bisnis?->nama,
                ## Lokasi mapped to this perusahaan in trn_detail_perusahaan
                "lokasi" => $item->detail_perusahaan->sortBy('kode_lokasi')->map(function ($detail) {
                    return [
                        "id_detail_perusahaan" => $detail->id,
                        "kode_lokasi" => $detail->kode_lokasi,
                        "nama_lokasi" => $detail->lokasi?->nama,
                    ];
                })->values(),
                "aktif" => $item->aktif,
                ## Setting koreksi kehadiran ESS dari ess_master.mst_setting_attendance (nama field tetap untuk web-hris)
                "maks_hari_kerja_backdate_absen" => $item->setting_attendance?->max_hari_mundur ?? SettingAttendanceModel::DEFAULT_MAX_HARI_MUNDUR,
                "maks_koreksi_absen_per_bulan" => $item->setting_attendance?->max_revisi,
                "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
            ];
        };

        if (count($kategori) == 0) {
            $data = $query->paginate($input["limit"] ?? 10);

            /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
            $data->setCollection($data->getCollection()->map($map));

            $res["total_page"] = $data->lastPage();
            $res["current_page"] = $data->currentPage();
            $res["data"] = $data->items();
            $this->jsonTrue($res);
        }

        $allowed = ["kode_unit_bisnis", "nama_unit_bisnis", "kode_grup_bisnis", "nama_grup_bisnis"];
        $invalid = array_diff($kategori, $allowed);
        if (count($invalid) > 0) {
            $res["message"] = "Kategori " . implode(', ', $invalid) . " is not valid, use " . implode(', ', $allowed);
            return $this->jsonFalse($res);
        }

        ## Grouped view shows every perusahaan, no pagination
        ## Unit bisnis / grup bisnis come from relations, so the rows are sorted after mapping, by the kategori in order
        $rows = $query->get()->map($map)->sortBy(array_merge(
            array_map(fn($key) => [$key, 'asc'], $kategori),
            [['kode', 'asc']]
        ))->values()->all();

        $res["data"] = $summary ? $this->summary_by_kategori($rows, $kategori) : $this->group_by_kategori($rows, $kategori);
        $this->jsonTrue($res);
    }

    public function get_posisi(Request $request)
    {
        $input = $request->all();

        $data = PosisiModel::with('details')->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                ## A posisi can have many details, every field of them is merged into one text (separated by a new line)
                $detail = null;
                if ($item->details->isNotEmpty()) {
                    $merge = function ($column) use ($item) {
                        return $item->details->pluck($column)->filter(function ($value) {
                            return $value !== null && trim($value) !== '';
                        })->implode("\n");
                    };

                    $detail = [
                        "main_desc" => $merge('main_desc'),
                        "job_desc" => $merge('job_desc'),
                        "job_req" => [
                            "general" => $merge('job_req_general'),
                            "core" => $merge('job_req_core'),
                            "managerial" => $merge('job_req_managerial'),
                            "teknikal" => $merge('job_req_teknikal'),
                            "sertifikasi" => $merge('job_req_sertifikasi'),
                        ],
                    ];
                }

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
                    "detail" => $detail,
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

    ## Details of a posisi as they are stored (not merged), used to pick the one to update or delete
    public function get_posisi_detail(Request $request)
    {
        $input = $request->all();

        $kode_posisi = $input['kode_posisi'] ?? '';
        if ($kode_posisi === '') {
            $res['message'] = 'Kode posisi is required!';
            return $this->jsonFalse($res);
        }

        $data = PosisiDetailModel::where('kode_posisi', $kode_posisi)->orderBy('id')->get()->map(function ($item) {
            $createdRaw = $item->getRawOriginal('created_at');
            $updatedRaw = $item->getRawOriginal('updated_at');

            return [
                "id" => $item->id,
                "kode_posisi" => $item->kode_posisi,
                "main_desc" => $item->main_desc,
                "job_desc" => $item->job_desc,
                "job_req_general" => $item->job_req_general,
                "job_req_core" => $item->job_req_core,
                "job_req_managerial" => $item->job_req_managerial,
                "job_req_teknikal" => $item->job_req_teknikal,
                "job_req_sertifikasi" => $item->job_req_sertifikasi,
                "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
            ];
        });

        $res["data"] = $data;
        return $this->jsonTrue($res);
    }

    ## Posisi of a department in a work location (lokasi kerja), mapping from trn_posisi -> trn_department
    public function get_posisi_by_department_lokasi(Request $request)
    {
        $input = $request->all();

        $kode_department = $input['kode_department'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';
        if ($kode_department === '' || $kode_lokasi === '') {
            $res['message'] = 'Kode department and kode lokasi is required!';
            return $this->jsonFalse($res);
        }

        $data = TrnPosisiModel::with('posisi')->whereHas('trn_department', function ($query) use ($kode_department, $kode_lokasi) {
            $query->where('kode_department', $kode_department)->where('kode_lokasi', $kode_lokasi);
        })->whereHas('posisi', function ($query) use ($input) {
            $query->where('aktif', 1)->when(isset($input["text"]), function ($query) use ($input) {
                $query->where(function ($query) use ($input) {
                    $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
                });
            });
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->posisi->getRawOriginal('created_at');
                $updatedRaw = $item->posisi->getRawOriginal('updated_at');

                return [
                    "id_trn_posisi" => $item->id,
                    "id_trn_department" => $item->id_trn_department,
                    "kode" => $item->posisi->kode,
                    "nama" => $item->posisi->nama,
                    "kode_tingkat_jabatan_awal" => $item->posisi->kode_tingkat_jabatan_awal,
                    "kode_tingkat_jabatan_akhir" => $item->posisi->kode_tingkat_jabatan_akhir,
                    "aktif" => $item->posisi->aktif,
                    "created_at" => $item->posisi->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->posisi->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->posisi->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->posisi->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        return $this->jsonTrue($res);
    }

    public function get_ptkp(Request $request)
    {
        $input = $request->all();

        $data = PTKPModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_provinsi(Request $request)
    {
        $input = $request->all();

        $data = ProvinsiModel::with('negara')->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "kode_negara" => $item->negara->kode,
                    "nama_negara" => $item->negara->nama,
                    "aktif" => $item->aktif,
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

    public function get_status_pernikahan(Request $request)
    {
        $input = $request->all();

        $data = StatusPernikahanModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "tipe" => $item->tipe,
                    "aktif" => $item->aktif,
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

    public function get_terminasi(Request $request)
    {
        $input = $request->all();

        $data = TerminasiModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "kategori" => $item->kategori,
                    "alasan_terminasi_pph" => $item->alasan_terminasi_pph,
                    "rehiring" => $item->rehiring,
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

    ## The SEBAB NA picklist for the BPJS TK NA export: one entry per BPJS code (A1..A10, in numeric order),
    ## with the local termination kodes that map to it. Kept apart from get_terminasi on purpose.
    public function get_bpjs_tk_na_options(Request $request): void
    {
        $data = TerminasiBpjsMapModel::ordered()->groupBy("kode_na")->map(function ($group, $kodeNa) {
            return [
                "kode_na" => (string) $kodeNa,
                "sebab_na" => $group->first()->sebab_na,
                "kode_terminasi" => $group->pluck("kode_terminasi")->filter()->values()->all(),
            ];
        })->values()->all();

        $res["data"] = $data;
        $this->jsonTrue($res);
    }

    public function get_tingkat_jabatan(Request $request)
    {
        $input = $request->all();

        $data = TingkatJabatanModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    ## Job level of a posisi, every tingkat jabatan from kode_tingkat_jabatan_awal until kode_tingkat_jabatan_akhir
    ## Tingkat jabatan kode is ordered by its rank (A1 < A2 < ... < I2 < J), so the range is taken by kode
    public function get_tingkat_jabatan_by_posisi(Request $request)
    {
        $input = $request->all();

        $kode_posisi = $input['kode_posisi'] ?? '';
        if ($kode_posisi === '') {
            $res['message'] = 'Kode posisi is required!';
            return $this->jsonFalse($res);
        }

        $posisi = PosisiModel::where('kode', $kode_posisi)->first();
        if (!$posisi) {
            $res['message'] = 'Posisi not found';
            return $this->jsonFalse($res);
        }

        if (!isset($posisi->kode_tingkat_jabatan_awal) || !isset($posisi->kode_tingkat_jabatan_akhir)) {
            $res['message'] = 'Job level range of this posisi is not set';
            return $this->jsonFalse($res);
        }

        ## Range is swapped when awal is inputted higher than akhir
        $range = [$posisi->kode_tingkat_jabatan_awal, $posisi->kode_tingkat_jabatan_akhir];
        sort($range, SORT_STRING);

        $data = TingkatJabatanModel::whereBetween('kode', $range)->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->where('aktif', 1)->orderBy('kode')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        return $this->jsonTrue($res);
    }

    public function get_tingkat_pelanggaran(Request $request)
    {
        $input = $request->all();

        $data = TingkatPeringatanGrupBisnisModel::with([
            'grup_bisnis',
            'tingkat_peringatan_detail.tingkat_peringatan',
            'tingkat_peringatan_detail.pelanggaran'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->whereHas('grup_bisnis', function ($query) use ($input) {
                    $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
                })->orWhereHas('tingkat_peringatan_detail.tingkat_peringatan', function ($query) use ($input) {
                    $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
                })->orWhereHas('tingkat_peringatan_detail.pelanggaran', function ($query) use ($input) {
                    $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
                });
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                $detail = $item->tingkat_peringatan_detail;

                return [
                    "id" => $item->id,
                    "kode_grup_bisnis" => $item->grup_bisnis->kode ?? null,
                    "nama_grup_bisnis" => $item->grup_bisnis->nama ?? null,
                    "kode_tingkat_peringatan" => $detail->tingkat_peringatan->kode ?? null,
                    "nama_tingkat_peringatan" => $detail->tingkat_peringatan->nama ?? null,
                    "kode_pelanggaran" => $detail->pelanggaran->kode ?? null,
                    "nama_pelanggaran" => $detail->pelanggaran->nama ?? null,
                    "aktif" => $item->aktif,
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        return $this->jsonTrue($res);
    }

    public function get_tingkat_peringatan(Request $request)
    {
        $input = $request->all();
        $nik = $input["nik"] ?? '';
        $kode_pelanggaran = $input["kode_pelanggaran"] ?? '';

        ## nik + kode_pelanggaran: only the levels mapped to that violation for the employee's business group, lowest level first
        $kode_mapped = null;
        if ($nik !== '' || $kode_pelanggaran !== '') {
            if ($nik === '' || $kode_pelanggaran === '') {
                $res["message"] = "nik and kode_pelanggaran must be sent together";
                return $this->jsonFalse($res);
            }

            $biodata = BiodataModel::with([
                'riwayat_detail_perusahaan.detail_perusahaan.perusahaan.grup_bisnis',
            ])->where('nik', $nik)->first();
            if (!isset($biodata)) {
                $res["message"] = "Biodata not found";
                return $this->jsonFalse($res);
            }

            $kode_grup_bisnis = $biodata->riwayat_detail_perusahaan->detail_perusahaan->perusahaan->grup_bisnis->kode ?? null;
            $kode_mapped = TingkatPeringatanDetailModel::where('kode_pelanggaran', $kode_pelanggaran)
                ->whereIn('id', TingkatPeringatanGrupBisnisModel::where('kode_grup_bisnis', $kode_grup_bisnis)->select('id_tingkat_peringatan_detail'))
                ->pluck('kode_tingkat_peringatan');
        }

        $data = TingkatPeringatanModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->when(isset($kode_mapped), function ($query) use ($kode_mapped) {
            $query->whereIn('kode', $kode_mapped)->orderBy('level');
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "level" => $item->level,
                    "period_month" => $item->period_month,
                    "aktif" => $item->aktif,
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

    public function get_tipe_akun_bank(Request $request)
    {
        $input = $request->all();

        $data = TipeAkunBankModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_tipe_kartu(Request $request)
    {
        $input = $request->all();

        $data = TipeKartuModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "type" => $item->type,
                    "aktif" => $item->aktif,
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

    public function get_tipe_karyawan(Request $request)
    {
        $input = $request->all();

        $data = TipeKaryawanModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "bulan" => $item->bulan,
                    // Boleh dipilih sebagai "Kind of hire" di Form PTK (ESS MSS); diubah lewat PUT /tipe_karyawan {is_ptk}
                    "is_ptk" => (int) $item->is_ptk,
                    // PTK dengan jenis ini mengambil slot kosong SO (1) atau di luar budget SO, posisi di bawah peminta (0); diubah lewat PUT /tipe_karyawan {check_so}
                    "check_so" => (int) $item->check_so,
                    "aktif" => $item->aktif,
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

    public function get_tipe_lokasi(Request $request)
    {
        $input = $request->all();

        $data = TipeLokasiModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_tipe_organisasi(Request $request)
    {
        $input = $request->all();

        $data = TipeOrganisasiModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_tipe_ptkp(Request $request)
    {
        $input = $request->all();

        $data = TipePTKPModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    public function get_unit_bisnis(Request $request)
    {
        $input = $request->all();

        $data = UnitBisnisModel::when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode", "LIKE", "%" . $input["text"] . "%")->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->when(isset($input["aktif"]) && $input["aktif"] !== '', function ($query) use ($input) {
            $query->where('aktif', $input["aktif"]);
        })->paginate($input["limit"] ?? 10);

        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return [
                    "kode" => $item->kode,
                    "nama" => $item->nama,
                    "aktif" => $item->aktif,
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

    ## KPP of an employee criteria, mapping from mst_kpp_detail
    public function get_kpp_by_kriteria(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';
        $kode_tingkat_jabatan = $input['kode_tingkat_jabatan'] ?? '';
        if ($kode_perusahaan === '' || $kode_lokasi === '' || $kode_tingkat_jabatan === '') {
            $res['message'] = 'Kode perusahaan, kode lokasi and kode tingkat jabatan is required!';
            return $this->jsonFalse($res);
        }

        $kode_kpp = KPPDetailModel::where('kode_perusahaan', $kode_perusahaan)
            ->where('kode_lokasi', $kode_lokasi)
            ->where('kode_tingkat_jabatan', $kode_tingkat_jabatan)
            ->where('aktif', 1)
            ->select('kode_kpp');

        $query = KPPModel::whereIn('kode', $kode_kpp)->where('aktif', 1);

        return $this->kriteria_response($query, $input, ['kode', 'nama'], function ($item) {
            return [
                "kode" => $item->kode,
                "nama" => $item->nama,
                "alamat" => $item->alamat,
                "nomor_telp" => $item->nomor_telp,
                "aktif" => $item->aktif,
            ];
        });
    }

    ## PPh template of an employee criteria, mapping from mst_template_pph_detail_kriteria
    public function get_pph_template_by_kriteria(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';
        $kode_tipe_karyawan = $input['kode_tipe_karyawan'] ?? '';
        if ($kode_perusahaan === '' || $kode_lokasi === '' || $kode_tipe_karyawan === '') {
            $res['message'] = 'Kode perusahaan, kode lokasi and kode tipe karyawan is required!';
            return $this->jsonFalse($res);
        }

        $id_template_pph = PPHTemplateDetailKriteriaModel::where('kode_perusahaan', $kode_perusahaan)
            ->where('kode_lokasi', $kode_lokasi)
            ->where('kode_tipe_karyawan', $kode_tipe_karyawan)
            ->select('id_template_pph');

        $tanggal = $input['tanggal'] ?? '';
        if ($tanggal !== '' && (! is_string($tanggal) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || strtotime($tanggal) === false)) {
            $res['message'] = 'Tanggal must be in format YYYY-mm-dd';
            return $this->jsonFalse($res);
        }

        ## Optional tanggal: only templates valid on that date (tanggal_awal - tanggal_akhir)
        $query = PPHTemplateModel::whereIn('id', $id_template_pph)->where('aktif', 1)->when($tanggal !== '', function ($query) use ($tanggal) {
            $query->berlaku($tanggal);
        });

        ## text searches the template name or id (mst_template_pph has no kode column)
        return $this->kriteria_response($query, $input, ['id', 'nama'], function ($item) {
            return [
                "id" => $item->id,
                "nama" => $item->nama,
                "aktif" => $item->aktif,
            ];
        });
    }

    ## NPP BPJS TK of an employee criteria, perusahaan from mst_npp_bpjs_tk, lokasi and tingkat jabatan from mst_npp_bpjs_tk_detail
    public function get_npp_tk_by_kriteria(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';
        $kode_tingkat_jabatan = $input['kode_tingkat_jabatan'] ?? '';
        if ($kode_perusahaan === '' || $kode_lokasi === '' || $kode_tingkat_jabatan === '') {
            $res['message'] = 'Kode perusahaan, kode lokasi and kode tingkat jabatan is required!';
            return $this->jsonFalse($res);
        }

        $kode_npp = NPPBPJSTKDetailModel::where('kode_lokasi', $kode_lokasi)
            ->where('kode_tingkat_jabatan', $kode_tingkat_jabatan)
            ->select('kode_npp_bpjs_tk');

        $query = NPPBPJSTKModel::with('perusahaan')
            ->whereIn('kode', $kode_npp)
            ->where('kode_perusahaan', $kode_perusahaan)
            ->where('aktif', 1)
            ->when(isset($input['text']), function ($query) use ($input) {
                ## text searches the NPP kode, the NPP nama or the company name
                $query->where(function ($query) use ($input) {
                    $query->where('kode', 'LIKE', '%' . $input['text'] . '%')
                        ->orWhere('nama', 'LIKE', '%' . $input['text'] . '%')
                        ->orWhereHas('perusahaan', function ($query) use ($input) {
                            $query->where('nama', 'LIKE', '%' . $input['text'] . '%');
                        });
                });
            });

        ## Search columns empty: text is already applied on $query above
        return $this->kriteria_response($query, $input, [], function ($item) {
            return [
                "kode" => $item->kode,
                "kode_perusahaan" => $item->perusahaan?->kode,
                "nama_npp" => $item->nama,
                "aktif" => $item->aktif,
            ];
        });
    }

    ## BPJS TK template of an employee criteria, mapping from mst_bpjs_tk_detail
    ## Perusahaan and lokasi is stored as id_detail_perusahaan (trn_detail_perusahaan)
    public function get_template_bpjs_tk_by_kriteria(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $kode_lokasi = $input['kode_lokasi'] ?? '';
        $kode_tipe_karyawan = $input['kode_tipe_karyawan'] ?? '';
        if ($kode_perusahaan === '' || $kode_lokasi === '' || $kode_tipe_karyawan === '') {
            $res['message'] = 'Kode perusahaan, kode lokasi and kode tipe karyawan is required!';
            return $this->jsonFalse($res);
        }

        $id_detail_perusahaan = TrnDetailPerusahaanModel::where('kode_perusahaan', $kode_perusahaan)
            ->where('kode_lokasi', $kode_lokasi)
            ->select('id');

        $kode_bpjs_tk = BPJSTKDetailModel::whereIn('id_detail_perusahaan', $id_detail_perusahaan)
            ->where('kode_tipe_karyawan', $kode_tipe_karyawan)
            ->select('kode_bpjs_tk');

        ## Only BPJS TK valid on tanggal (e.g. the employee's start date), today when it's not sent or invalid
        $tanggal = $this->normalizeDate($input['tanggal'] ?? null) ?: Carbon::now()->format('Y-m-d');

        $query = BPJSTKModel::whereIn('kode', $kode_bpjs_tk)->where('aktif', 1)->berlaku($tanggal);

        return $this->kriteria_response($query, $input, ['kode'], function ($item) {
            return [
                "kode" => $item->kode,
                "formula" => $item->formula,
                "tipe_bpjs" => $item->tipe_bpjs,
                "tanggal_awal" => $item->tanggal_awal,
                "tanggal_akhir" => $item->tanggal_akhir,
                "aktif" => $item->aktif,
            ];
        });
    }

    ## NPP BPJS Kesehatan of an employee criteria, perusahaan from mst_npp_bpjs_kes, tingkat jabatan from mst_npp_bpjs_kes_detail
    public function get_npp_bpjs_kes_by_kriteria(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $kode_tingkat_jabatan = $input['kode_tingkat_jabatan'] ?? '';
        if ($kode_perusahaan === '' || $kode_tingkat_jabatan === '') {
            $res['message'] = 'Kode perusahaan and kode tingkat jabatan is required!';
            return $this->jsonFalse($res);
        }

        $kode_npp = NPPBPJSKesDetailModel::where('kode_tingkat_jabatan', $kode_tingkat_jabatan)
            ->select('kode_npp_bpjs_kes');

        $query = NPPBPJSKesModel::with('perusahaan')
            ->whereIn('kode', $kode_npp)
            ->where('kode_perusahaan', $kode_perusahaan)
            ->where('aktif', 1)
            ->when(isset($input['text']), function ($query) use ($input) {
                ## text searches the NPP kode, the NPP nama or the company name
                $query->where(function ($query) use ($input) {
                    $query->where('kode', 'LIKE', '%' . $input['text'] . '%')
                        ->orWhere('nama', 'LIKE', '%' . $input['text'] . '%')
                        ->orWhereHas('perusahaan', function ($query) use ($input) {
                            $query->where('nama', 'LIKE', '%' . $input['text'] . '%');
                        });
                });
            });

        ## Search columns empty: text is already applied on $query above
        return $this->kriteria_response($query, $input, [], function ($item) {
            return [
                "kode" => $item->kode,
                "kode_perusahaan" => $item->perusahaan?->kode,
                "nama_npp" => $item->nama,
                "aktif" => $item->aktif,
            ];
        });
    }

    ## BPJS Kesehatan template of an employee criteria, mapping from mst_bpjs_kes_detail
    ## mst_bpjs_kes has no perusahaan column, so it can only be filtered by tingkat jabatan
    public function get_template_bpjs_kes_by_kriteria(Request $request)
    {
        $input = $request->all();

        $kode_tingkat_jabatan = $input['kode_tingkat_jabatan'] ?? '';
        if ($kode_tingkat_jabatan === '') {
            $res['message'] = 'Kode tingkat jabatan is required!';
            return $this->jsonFalse($res);
        }

        $kode_bpjs_kes = BPJSKesehatanDetailModel::where('kode_tingkat_jabatan', $kode_tingkat_jabatan)
            ->select('kode_bpjs_kes');

        ## premi_maks, perusahaan, karyawan and min_gaji are the rate that applies today from mst_bpjs_kes_detail_date
        $query = BPJSKesehatanModel::with('bpjs_kes_detail_date_active')->whereIn('kode', $kode_bpjs_kes)->where('aktif', 1);

        return $this->kriteria_response($query, $input, ['kode', 'nama'], function ($item) {
            $detail_date = $item->bpjs_kes_detail_date_active;

            return [
                "kode" => $item->kode,
                "nama" => $item->nama,
                "id_detail_date" => $detail_date?->id,
                "tanggal_efektif" => $detail_date?->tanggal_efektif,
                "tanggal_akhir" => $detail_date?->tanggal_akhir,
                "tahun" => $detail_date ? Carbon::parse($detail_date->tanggal_efektif)->year : null,
                "premi_maks" => $detail_date?->premi_maks,
                "perusahaan" => $detail_date?->perusahaan,
                "karyawan" => $detail_date?->karyawan,
                "min_gaji" => $detail_date?->min_gaji,
                "tipe_bpjs" => $item->tipe_bpjs,
                "aktif" => $item->aktif,
            ];
        });
    }

    ## Paginated output for the *_by_kriteria getters, $query is already filtered by the mapping
    ## $map returns the item fields, created_at and updated_at is appended here
    private function kriteria_response($query, $input, $search_columns, $map)
    {
        $data = $query->when(isset($input["text"]), function ($query) use ($input, $search_columns) {
            $query->where(function ($query) use ($input, $search_columns) {
                foreach ($search_columns as $column) {
                    $query->orWhere($column, "LIKE", "%" . $input["text"] . "%");
                }
            });
        })->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($map) {
                $createdRaw = $item->getRawOriginal('created_at');
                $updatedRaw = $item->getRawOriginal('updated_at');

                return array_merge($map($item), [
                    "created_at" => $item->created_at && $createdRaw != '0000-00-00 00:00:00' ? $item->created_at->format('Y-m-d H:i:s') : null,
                    "updated_at" => $item->updated_at && $updatedRaw != '0000-00-00 00:00:00' ? $item->updated_at->format('Y-m-d H:i:s') : null,
                ]);
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();
        return $this->jsonTrue($res);
    }

    public function get_template_department()
    {
        $spreadsheet = new Spreadsheet();
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Input Sheet');

        $row = [
            "kode",
            "nama",
            "kode_tipe_organisasi",
            "parent"
        ];

        $sheet1->fromArray($row, null, "A1");
        $cellRange = 'A1' . ':D1';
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

    public function save_department(Request $request)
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
            "kode",
            "nama",
            "kode_tipe_organisasi",
            "parent"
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

                $tipe_organisasi = TipeOrganisasiModel::where('kode', $row["kode_tipe_organisasi"])->first();
                if (!isset($tipe_organisasi)) {
                    $res["message"] = "Department Type not found in row " . $index + 2;
                }

                $data = DepartmentModel::where('kode', $row["kode"])->where('aktif', 1)->first();

                $nik = $this->getNik($request->bearerToken());

                if (!$data) {
                    $data = new DepartmentModel();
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

    public function get_users(Request $request)
    {
        $input = $request->all();

        $data = User::with([
            'biodata'
        ])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where("nik", "LIKE", "%" . $input["text"] . "%");
        })->where('aktif', 1)->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                $formatted = [];

                foreach ($item->getAttributes() as $key => $value) {
                    if (in_array($key, ['created_at', 'updated_at', 'last_login_at'])) {
                        $raw = $item->getRawOriginal($key);
                        $formatted[$key] = ($item->{$key} && $raw !== '0000-00-00 00:00:00')
                            ? Carbon::parse($item->{$key})->format('Y-m-d H:i:s')
                            : null;
                    } else if (!in_array($key, ['password', 'remember_token'])) {
                        $formatted[$key] = $item->{$key};
                    }
                }

                $formatted['nama_posisi'] = $item->posisi->nama ?? null;

                return $formatted;
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }
}

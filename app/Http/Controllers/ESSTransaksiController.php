<?php

namespace App\Http\Controllers;

use App\Models\Compat\BiodataModel;
use App\Models\ExpenseModel;
use App\Models\Compat\GroupTingkatJabatanModel;
use App\Models\LogGenerateMedicalModel;
use App\Models\LogGenerateMedicalTemplateModel;
use App\Models\MedicalTypeModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\SaldoMedicalModel;
use App\Models\TemplateMedicalDetailModel;
use App\Models\TemplateMedicalModel;
use App\Models\TrnBatasPlafonCutiDetailModel;
use App\Models\TrnBatasPlafonCutiModel;
use App\Models\TrnCutiDetailModel;
use App\Models\Compat\TrnKeluargaModel;
use App\Models\TrnActivityModel;
use App\Models\TrnMedicalDetailModel;
use App\Models\TrnMedicalImageModel;
use App\Models\TrnMedicalModel;
use App\Models\TrnPlafonCutiModel;
use App\Models\TrnPlafonMedicalModel;
use App\Services\MedicalSaldoService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ESSTransaksiController extends BaseController
{
    public function generate_cuti(Request $request)
    {
        $input = $request->all();

        $tahun_berjalan = (int)Carbon::now()->format('Y');
        $tahun = $input['tahun'] ?? '';
        if ($tahun === '') {
            $tahun = $tahun_berjalan;
        } else if (!preg_match('/^\d{4}$/', (string)$tahun)) {
            $res['message'] = 'Tahun is invalid!';
            return $this->jsonFalse($res);
        }
        $tahun = (int)$tahun;
        if ($tahun > $tahun_berjalan) {
            $res['message'] = 'Tahun has not started yet!';
            return $this->jsonFalse($res);
        }

        // nik (opsional): generate cuti satu karyawan saja, kosong = semua karyawan
        $nik_karyawan = $input['nik'] ?? '';
        if ($nik_karyawan !== '' && !BiodataModel::where('nik', $nik_karyawan)->exists()) {
            $res['message'] = 'Nik not found';
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $hasil = $this->proses_generate_cuti($tahun, $nik, $nik_karyawan !== '' ? (string)$nik_karyawan : null);
        if (!$hasil['berhasil']) {
            $res['message'] = $hasil['message'];
            return $this->jsonFalse($res);
        }

        $res = $hasil['res'];
        return $this->jsonTrue($res);
    }

    // jatah cuti tahun [tahun] untuk semua karyawan aktif, dipakai tombol generate_cuti dan cron 1 Jan (artisan cuti:generate)
    // [by] = NIK HR, atau null dari cron (created_by trn_plafon_cuti punya foreign key ke mst_biodata). Hasil: ['berhasil' => bool, 'message' => ..., 'res' => response]
    // [nik_karyawan] = generate satu karyawan saja (null = semua karyawan aktif), karyawan resign / terminasi dilaporkan di skipped_invalid
    public function proses_generate_cuti($tahun, $by, $nik_karyawan = null)
    {
        // $tahun = tahun saldo mulai berlaku (1 Jan), jatahnya dihitung dari tahun kerja sebelumnya
        $tahun_jatah = $tahun - 1;
        $tanggal_mulai = Carbon::create($tahun, 1, 1)->startOfDay();
        $akhir_tahun = Carbon::create($tahun_jatah, 12, 31)->endOfDay();

        $existing = TrnPlafonCutiModel::where('date', $tanggal_mulai->format('Y-m-d'))
            ->when(isset($nik_karyawan), function ($query) use ($nik_karyawan) {
                $query->where('nik', $nik_karyawan);
            })->get()->keyBy('nik')->all();

        // regulasi jumlah cuti per perusahaan: yang sudah berlaku pada tanggal_mulai, lalu yang paling baru dibuat
        $regulasi = TrnBatasPlafonCutiModel::with('detail')
            ->whereDate('tanggal_awal', '<=', $tanggal_mulai->format('Y-m-d'))
            ->orderByDesc('id')->get()
            ->groupBy('kode_perusahaan')->map(function ($item) {
                return $item->first();
            })->all();

        $karyawan = BiodataModel::with([
            'riwayat_tingkat_jabatan.tingkat_jabatan',
            'riwayat_detail_perusahaan.detail_perusahaan',
            'trn_terminasi' => function ($query) {
                $query->whereNotNull('approved_at');
            },
        ])->when(isset($nik_karyawan), function ($query) use ($nik_karyawan) {
            $query->where('nik', $nik_karyawan);
        }, function ($query) {
            $query->whereNull('tanggal_resign');
        })->get();

        $success_list = [];
        $skipped_existing = 0;
        $skipped_existing_list = [];
        $skipped_invalid = [];

        foreach ($karyawan as $item) {
            if (isset($item->trn_terminasi) || isset($item->tanggal_resign)) {
                // semua karyawan: yang resign / terminasi dilewati tanpa laporan, satu karyawan: dilaporkan supaya HR tahu alasannya
                if (isset($nik_karyawan)) {
                    $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'Employee has resigned or been terminated'];
                }
                continue;
            }
            if (isset($existing[$item->nik])) {
                $skipped_existing++;
                $skipped_existing_list[] = [
                    'nik' => $item->nik,
                    'amount' => $existing[$item->nik]->amount,
                    'date' => $existing[$item->nik]->date,
                    'exp_date' => $existing[$item->nik]->exp_date,
                ];
                continue;
            }

            $tanggal_bergabung = Carbon::parse($item->tanggal_bergabung)->startOfDay();
            if ($tanggal_bergabung->gt($akhir_tahun)) {
                $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'Join date is after the leave year'];
                continue;
            }

            $grup = $item->riwayat_tingkat_jabatan?->tingkat_jabatan?->kode_grup_tingkat_jabatan;
            if (!isset($grup)) {
                $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'Tingkat jabatan not found'];
                continue;
            }

            // hak cuti setahun hanya dari regulasi perusahaan karyawan (trn_batas_plafon_cuti) sesuai grup tingkat jabatan dan masa kerja (tahun), tidak ada nilai default
            $kode_perusahaan = $item->riwayat_detail_perusahaan?->detail_perusahaan?->kode_perusahaan;
            if (!isset($kode_perusahaan)) {
                $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'Company not found'];
                continue;
            }
            if (!isset($regulasi[$kode_perusahaan])) {
                $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'Leave regulation not found for company ' . $kode_perusahaan];
                continue;
            }

            $masa_kerja = $tanggal_bergabung->diff($tanggal_mulai)->y;
            $hak_cuti = $this->hitung_hak_cuti($regulasi[$kode_perusahaan], $grup, $masa_kerja);
            if (!isset($hak_cuti)) {
                $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'Leave regulation has no row for grade group ' . $grup . ' and ' . $masa_kerja . ' year(s) of service'];
                continue;
            }
            $id_batas_plafon_cuti = $regulasi[$kode_perusahaan]->id;

            if ($tanggal_bergabung->year === $tahun_jatah) {
                // tahun masuk: prorata per bulan, bulan masuk dihitung jika masuk tanggal 15 ke bawah
                $bulan = 12 - $tanggal_bergabung->month + ($tanggal_bergabung->day <= 15 ? 1 : 0);
                $jumlah = (int)round($hak_cuti * $bulan / 12);
            } else {
                $jumlah = $hak_cuti;
            }

            if ($jumlah <= 0) {
                $skipped_invalid[] = ['nik' => $item->nik, 'reason' => 'No leave quota for the join month'];
                continue;
            }

            // saldo berlaku sesuai durasi_berlaku (bulan) regulasi perusahaan, expired di hari terakhir masa berlaku
            $durasi_berlaku = (int)$regulasi[$kode_perusahaan]->durasi_berlaku;
            $tanggal_expired = $tanggal_mulai->copy()->addMonthsNoOverflow($durasi_berlaku)->addDays(-1);

            $success_list[] = [
                'nik' => $item->nik,
                'jumlah' => $jumlah,
                'tanggal_mulai' => $tanggal_mulai->format('Y-m-d'),
                'tanggal_expired' => $tanggal_expired->format('Y-m-d'),
                'kode_perusahaan' => $kode_perusahaan,
                'id_batas_plafon_cuti' => $id_batas_plafon_cuti,
                'durasi_berlaku' => $durasi_berlaku,
            ];
        }

        try {
            DB::beginTransaction();

            foreach ($success_list as $index => $row) {
                $model = new TrnPlafonCutiModel();
                $model->nik = $row['nik'];
                $model->date = $row['tanggal_mulai'];
                $model->amount = $row['jumlah'];
                $model->exp_date = $row['tanggal_expired'];
                $model->created_at = Carbon::now()->format('Y-m-d H:i:s');
                $model->created_by = $by;
                $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                $model->updated_by = $by;
                $model->save();

                // amount tetap jatah penuh, hutang pinjam cuti dilunasi dengan menghubungkan hari pinjamnya ke plafon baru
                $success_list[$index]['pinjam_dilunasi'] = $this->lunasi_pinjam_cuti($model, $by);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            // uq_trn_plafon_cuti_nik_date: generate lain (tombol HR / cron) sedang jalan atau sudah membuat jatah yang sama
            if ($e instanceof QueryException && (($e->errorInfo[1] ?? null) == 1062)) {
                return ['berhasil' => false, 'message' => 'Cuti is being generated by another run, please try again'];
            }
            return ['berhasil' => false, 'message' => 'Failed to generate cuti'];
        }

        $res['message'] = 'Cuti generated successfully';
        $res['tahun'] = $tahun;
        $res['tahun_jatah'] = $tahun_jatah;
        $res['generated'] = count($success_list);
        $res['success_list'] = $success_list;
        $res['skipped_existing'] = $skipped_existing;
        $res['skipped_existing_list'] = $skipped_existing_list;
        $res['skipped_invalid'] = $skipped_invalid;
        return ['berhasil' => true, 'res' => $res];
    }

    public function generate_medical(Request $request)
    {
        $input = $request->all();

        $tahun_berjalan = (int)Carbon::now()->format('Y');
        $tahun = $input['tahun'] ?? '';
        if ($tahun === '') {
            $tahun = $tahun_berjalan;
        } else if (!preg_match('/^\d{4}$/', (string)$tahun)) {
            $res['message'] = 'Tahun is invalid!';
            return $this->jsonFalse($res);
        }
        $tahun = (int)$tahun;
        if ($tahun > $tahun_berjalan) {
            $res['message'] = 'Tahun has not started yet!';
            return $this->jsonFalse($res);
        }

        // nik (opsional): generate medical satu karyawan saja, kosong = semua karyawan
        $nik_karyawan = $input['nik'] ?? '';
        if ($nik_karyawan !== '' && !BiodataModel::where('nik', $nik_karyawan)->exists()) {
            $res['message'] = 'Nik not found';
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $hasil = $this->proses_generate_medical($tahun, $nik, 'manual', $nik_karyawan !== '' ? (string)$nik_karyawan : null);
        if (!$hasil['berhasil']) {
            $res['message'] = $hasil['message'];
            return $this->jsonFalse($res);
        }

        $res = $hasil['res'];
        return $this->jsonTrue($res);
    }

    // saldo medical per karyawan yang berlaku di [tahun] (start_date <= 31 Des dan exp_date >= 1 Jan), dipaginasi per karyawan
    // filter text: NIK atau nama karyawan. Tiap karyawan berisi semua saldonya beserta template, pemegang (karyawan / keluarga), dan sisa
    public function get_saldo_medical(Request $request)
    {
        $input = $request->all();

        $tahun = $input['tahun'] ?? '';
        if ($tahun === '') {
            $tahun = Carbon::now()->year;
        } else if (!preg_match('/^\d{4}$/', (string)$tahun)) {
            $res['message'] = 'Tahun is invalid!';
            return $this->jsonFalse($res);
        }
        $awal = $tahun . '-01-01';
        $akhir = $tahun . '-12-31';
        $text = trim((string)($input['text'] ?? ''));

        $nik_page = SaldoMedicalModel::where('start_date', '<=', $akhir)->where('exp_date', '>=', $awal)
            ->when($text !== '', function ($query) use ($text) {
                $nik_nama = BiodataModel::where('nama', 'LIKE', '%' . $text . '%')->pluck('nik')->all();
                $query->where(function ($query) use ($text, $nik_nama) {
                    $query->where('nik', 'LIKE', '%' . $text . '%')->orWhereIn('nik', $nik_nama);
                });
            })
            ->select('nik')->groupBy('nik')->orderBy('nik')
            ->paginate($input['limit'] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $nik_page */
        $nik = collect($nik_page->items())->pluck('nik')->map(function ($item) {
            return (string)$item;
        })->all();

        $saldo = SaldoMedicalModel::where('start_date', '<=', $akhir)->where('exp_date', '>=', $awal)->whereIn('nik', $nik)
            ->orderBy('kode_medical')->orderBy('id_keluarga')->get();

        $nama = BiodataModel::whereIn('nik', $nik)->pluck('nama', 'nik')->all();
        $template = TemplateMedicalModel::whereIn('id', $saldo->pluck('id_template_medical')->filter()->unique()->values()->all())
            ->get(['id', 'kode', 'nama'])->keyBy('id');
        $medical_type = MedicalTypeModel::whereIn('kode', $saldo->pluck('kode_medical')->unique()->values()->all())
            ->pluck('medical_type', 'kode')->all();
        $keluarga = TrnKeluargaModel::whereIn('id', $saldo->pluck('id_keluarga')->filter()->unique()->values()->all())
            ->get(['id', 'relasi', 'nama_keluarga'])->keyBy('id');

        $by_nik = $saldo->groupBy(function ($item) {
            return (string)$item->nik;
        });
        $data = [];
        foreach ($nik as $item) {
            $rows = $by_nik[$item] ?? collect();
            $kode_template = [];
            $baris = [];
            foreach ($rows as $row) {
                $versi = $template[$row->id_template_medical] ?? null;
                if (isset($versi)) {
                    $kode_template[$versi->kode] = $versi->nama;
                }
                $anggota = isset($row->id_keluarga) ? ($keluarga[$row->id_keluarga] ?? null) : null;
                $baris[] = [
                    'id' => $row->id,
                    'kode_medical' => $row->kode_medical,
                    'medical_type' => $medical_type[$row->kode_medical] ?? null,
                    'kode_template' => $versi?->kode,
                    'id_keluarga' => $row->id_keluarga,
                    'relasi' => $anggota?->relasi,
                    'nama_keluarga' => $anggota?->nama_keluarga,
                    'amount' => $row->amount,
                    'used' => $row->used,
                    'sisa' => $row->amount - $row->used,
                    'start_date' => $row->start_date,
                    'exp_date' => $row->exp_date,
                    'sumber' => $row->sumber,
                ];
            }

            $data[] = [
                'nik' => $item,
                'nama' => $nama[$item] ?? null,
                'template' => array_map(function ($kode, $nama) {
                    return ['kode' => $kode, 'nama' => $nama];
                }, array_keys($kode_template), $kode_template),
                'total_amount' => $rows->sum('amount'),
                'total_used' => $rows->sum('used'),
                'total_sisa' => $rows->sum('amount') - $rows->sum('used'),
                'saldo' => $baris,
            ];
        }

        $res['tahun'] = (int)$tahun;
        $res['total_page'] = $nik_page->lastPage();
        $res['current_page'] = $nik_page->currentPage();
        $res['total_karyawan'] = $nik_page->total();
        $res['data'] = $data;

        return $this->jsonTrue($res);
    }

    // generate ulang medical satu karyawan secara manual, mis. kalau generate ulang saat approve PCN / ubah keluarga gagal karena generate lain sedang jalan
    // [jenis] pcn / keluarga menentukan setting template yang dipakai, [regenerate_medical] 0 / 1 = pilihan HR (kosong = ikut setting)
    // jenis karyawan_baru: ulang generate medical karyawan baru yang gagal saat approve, [tanggal_ubah] = tanggal bergabung
    public function regenerate_medical(Request $request)
    {
        $input = $request->all();

        $nik_karyawan = $input['nik'] ?? '';
        $tanggal_ubah = $input['tanggal_ubah'] ?? '';
        $jenis = $input['jenis'] ?? '';
        $regenerate_medical = $input['regenerate_medical'] ?? '';
        $referensi = $input['referensi'] ?? '';

        if ($nik_karyawan === '' || $tanggal_ubah === '' || $jenis === '') {
            $res['message'] = 'Nik, tanggal ubah, and jenis is required!';
            return $this->jsonFalse($res);
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_ubah) || Carbon::createFromFormat('Y-m-d', $tanggal_ubah)->format('Y-m-d') !== $tanggal_ubah) {
            $res['message'] = 'Tanggal ubah is invalid!';
            return $this->jsonFalse($res);
        }
        if (!in_array($jenis, ['pcn', 'keluarga', 'karyawan_baru'])) {
            $res['message'] = 'Jenis is invalid!';
            return $this->jsonFalse($res);
        }
        if ($regenerate_medical !== '' && !in_array((string)$regenerate_medical, ['0', '1'], true)) {
            $res['message'] = 'Regenerate medical is invalid!';
            return $this->jsonFalse($res);
        }
        if (!BiodataModel::where('nik', $nik_karyawan)->exists()) {
            $res['message'] = 'Nik not found';
            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $hasil = TemplateMedicalModel::regenerate_karyawan($nik_karyawan, $tanggal_ubah, $jenis, $regenerate_medical === '' ? null : (int)$regenerate_medical,
            $nik, $referensi !== '' ? (string)$referensi : 'manual:' . $nik_karyawan);
        if ($hasil['status'] === 'failed') {
            $res['message'] = $hasil['reason'];
            return $this->jsonFalse($res);
        }

        $res = $hasil;
        $res['message'] = $hasil['status'] === 'regenerated' ? 'Medical re-generated successfully' : 'Medical not re-generated: ' . $hasil['reason'];
        return $this->jsonTrue($res);
    }

    // log generate medical, terbaru dulu dengan versi template yang dipakai per run. ?id= untuk satu run, ?tahun= untuk filter
    public function get_log_generate_medical(Request $request)
    {
        $input = $request->all();

        $format = function ($item) {
            return [
                'id' => $item->id,
                'trigger' => $item->trigger,
                'tahun' => $item->tahun,
                'status' => $item->status,
                'pesan' => $item->pesan,
                'generated' => $item->generated,
                'skipped_existing' => $item->skipped_existing,
                'skipped_invalid' => $item->skipped_invalid,
                'no_template' => $item->no_template,
                'referensi' => $item->referensi,
                'unposted_at' => $item->unposted_at ? Carbon::parse($item->unposted_at)->format('Y-m-d H:i:s') : null,
                'unposted_by' => $item->unposted_by,
                // generate ulang (PCN / keluarga): saldo lama -> saldo baru, id_saldo_baru 0 = ditutup tanpa pengganti
                'lanjutan' => $item->lanjutan->map(function ($row) {
                    return [
                        'id_saldo_lama' => $row->id_saldo_lama,
                        'id_saldo_baru' => $row->id_saldo_baru,
                        'exp_date_lama' => $row->exp_date_lama,
                        'dipotong' => $row->dipotong,
                        'diganti_di_tempat' => $row->id_saldo_baru == $row->id_saldo_lama,
                    ];
                })->values(),
                'template' => $item->template->map(function ($row) {
                    return [
                        'id_template_medical' => $row->id_template_medical,
                        'kode_template' => $row->kode_template,
                        'tanggal_efektif' => $row->tanggal_efektif,
                        'jumlah_karyawan' => $row->jumlah_karyawan,
                        'jumlah_saldo' => $row->jumlah_saldo,
                    ];
                })->values(),
                'created_at' => $item->created_at ? Carbon::parse($item->created_at)->format('Y-m-d H:i:s') : null,
                'updated_at' => $item->updated_at ? Carbon::parse($item->updated_at)->format('Y-m-d H:i:s') : null,
                'created_by' => $item->created_by,
            ];
        };

        $id = $input['id'] ?? '';
        if ($id !== '') {
            $log = LogGenerateMedicalModel::with(['template', 'lanjutan'])->where('id', $id)->first();
            if (!$log) {
                $res['message'] = 'Log generate medical not found';
                return $this->jsonFalse($res);
            }

            $res['data'] = $format($log);
            return $this->jsonTrue($res);
        }

        $data = LogGenerateMedicalModel::with(['template', 'lanjutan'])
            ->when(isset($input['tahun']), function ($query) use ($input) {
                $query->where('tahun', $input['tahun']);
            })
            ->orderByDesc('id')
            ->paginate($input['limit'] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection($data->getCollection()->map($format));

        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['data'] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_plafon_cuti(Request $request)
    {
        $input = $request->all();

        $nik = $input['nik'] ?? '';
        if ($nik === '') {
            $res['message'] = 'Nik is required!';
            return $this->jsonFalse($res);
        }
        if (!BiodataModel::where('nik', $nik)->exists()) {
            $res['message'] = 'Nik not found';
            return $this->jsonFalse($res);
        }

        $today = Carbon::today()->format('Y-m-d');
        $plafon = TrnPlafonCutiModel::with('detail.trn_cuti')->where('nik', $nik)->orderByDesc('date')->get();

        $saldo_aktif = 0;
        $data = $plafon->map(function ($item) use ($today, &$saldo_aktif) {
            // cuti yang dibatalkan atau ditolak tidak mengurangi saldo
            $terpakai = $item->detail->filter(function ($detail) {
                return isset($detail->trn_cuti) && !isset($detail->trn_cuti->canceled_at) && !isset($detail->trn_cuti->rejected_at);
            })->count();
            $sisa = $item->amount - $terpakai;

            if ($item->date > $today) {
                $status = 'upcoming';
            } else if ($item->exp_date < $today) {
                $status = 'expired';
            } else {
                $status = 'active';
                $saldo_aktif += $sisa;
            }

            return [
                'id' => $item->id,
                'nik' => $item->nik,
                'date' => $item->date,
                'exp_date' => $item->exp_date,
                'amount' => $item->amount,
                'terpakai' => $terpakai,
                'sisa' => $sisa,
                'status' => $status,
            ];
        })->values()->all();

        $res['nik'] = $nik;
        $res['saldo_aktif'] = $saldo_aktif;
        $res['data'] = $data;

        return $this->jsonTrue($res);
    }

    public function get_medical(Request $request)
    {
        $input = $request->all();

        $today = Carbon::today()->format('Y-m-d');
        // tipe gabungan (is_many, misal Frame+Lens) tidak dipakai lagi karena Frame dan Lens sudah dipisah
        $medical_type = MedicalTypeModel::where('is_many', 0)->orderBy('kode')->get();

        $nik = $input['nik'] ?? '';
        if ($nik !== '') {
            $biodata = BiodataModel::with(['riwayat_tingkat_jabatan', 'status_pernikahan'])->where('nik', $nik)->first();
            if (!isset($biodata)) {
                $res['message'] = 'Nik not found';
                return $this->jsonFalse($res);
            }

            $kode_tingkat_jabatan = $biodata->riwayat_tingkat_jabatan?->kode_tingkat_jabatan;
            if (!isset($kode_tingkat_jabatan)) {
                $res['message'] = 'Tingkat jabatan not found';
                return $this->jsonFalse($res);
            }

            // last_claim diisi saat karyawan submit request dan dikosongkan lagi saat dibatalkan
            $last_claim = TrnPlafonMedicalModel::where('nik', $nik)->pluck('last_claim', 'kode_medical');

            $saldo = app(MedicalSaldoService::class)->active([$nik], $today)[$nik] ?? collect();

            $res['nik'] = $nik;
            $res['nama'] = $biodata->nama;
            $res['kode_tingkat_jabatan'] = $kode_tingkat_jabatan;
            $res['level'] = substr($kode_tingkat_jabatan, 0, 1);
            $res['template'] = $this->template_medical_karyawan($nik, $saldo, $today);
            $res['data'] = $this->hitung_medical($biodata, $medical_type, $last_claim, $saldo, $today, $this->data_template_medical($saldo, [$nik]));

            return $this->jsonTrue($res);
        }

        // tanpa nik: daftar karyawan aktif dengan paginasi
        $data = BiodataModel::with([
            'riwayat_tingkat_jabatan',
            'status_pernikahan',
        ])->whereNull('tanggal_resign')->whereDoesntHave('trn_terminasi', function ($query) {
            $query->whereNotNull('approved_at');
        })->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("nik", "LIKE", "%" . $input["text"] . "%")
                    ->orWhere("nama", "LIKE", "%" . $input["text"] . "%");
            });
        })->orderBy('nik')->paginate($input["limit"] ?? 10);

        $last_claim = TrnPlafonMedicalModel::whereIn('nik', $data->pluck('nik'))->get()->groupBy('nik');
        $saldo = app(MedicalSaldoService::class)->active($data->pluck('nik'), $today);
        // baris template dan klaim satu halaman dimuat sekali, bukan per karyawan
        $template = $this->data_template_medical($saldo, $data->pluck('nik'));

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) use ($medical_type, $last_claim, $saldo, $today, $template) {
                $kode_tingkat_jabatan = $item->riwayat_tingkat_jabatan?->kode_tingkat_jabatan;

                return [
                    'nik' => $item->nik,
                    'nama' => $item->nama,
                    'kode_tingkat_jabatan' => $kode_tingkat_jabatan,
                    'level' => isset($kode_tingkat_jabatan) ? substr($kode_tingkat_jabatan, 0, 1) : null,
                    'medical' => isset($kode_tingkat_jabatan)
                        ? $this->hitung_medical($item, $medical_type, ($last_claim[$item->nik] ?? collect())->pluck('last_claim', 'kode_medical'), $saldo[$item->nik] ?? collect(), $today, $template)
                        : [],
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function get_employees(Request $request)
    {
        $input = $request->all();

        // karyawan aktif: belum resign dan tidak ada terminasi yang sudah di-approve
        $query = BiodataModel::with([
            'riwayat_posisi.trn_posisi.posisi',
        ])->whereNull('tanggal_resign')->whereDoesntHave('trn_terminasi', function ($query) {
            $query->whereNotNull('approved_at');
        })->orderBy('nik');

        $format = function ($item) {
            return [
                'nik' => $item->nik,
                'nama' => $item->nama,
                'jabatan' => $item->riwayat_posisi?->trn_posisi?->posisi?->nama ?? null,
            ];
        };

        // dengan search: semua yang cocok, tanpa paginasi
        $search = $input['search'] ?? '';
        if ($search !== '') {
            $res['data'] = $query->where(function ($query) use ($search) {
                $query->where('nik', 'LIKE', '%' . $search . '%')
                    ->orWhere('nama', 'LIKE', '%' . $search . '%');
            })->get()->map($format)->values()->all();

            return $this->jsonTrue($res);
        }

        $data = $query->paginate($input['limit'] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection($data->getCollection()->map($format));

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function create_medical(Request $request)
    {
        $input = $request->all();

        $nik = $input['nik'] ?? '';
        $kode_medical_type = $input['kode_medical_type'] ?? '';
        $tgl_dokumen = $input['tgl_dokumen'] ?? '';
        $pembayaran_muka = $input['pembayaran_muka'] ?? '';
        $diagnosa = trim((string) ($input['diagnosa'] ?? ''));
        $id_keluarga = ($input['id_keluarga'] ?? '') === '' ? null : $input['id_keluarga'];
        $detail = $input['detail'] ?? [];
        $image = $input['image'] ?? [];

        if ($nik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }
        if ($kode_medical_type === '') {
            $res['message'] = 'Kode_medical_type is required!';
            return $this->jsonFalse($res);
        }
        if ($tgl_dokumen === '') {
            $res['message'] = 'Tgl_dokumen is required!';
            return $this->jsonFalse($res);
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_dokumen) || Carbon::createFromFormat('Y-m-d', $tgl_dokumen)->format('Y-m-d') !== $tgl_dokumen) {
            $res['message'] = 'Tgl_dokumen is invalid!';
            return $this->jsonFalse($res);
        }
        if ($pembayaran_muka === '') {
            $res['message'] = 'Pembayaran_muka is required!';
            return $this->jsonFalse($res);
        }
        if (!in_array($pembayaran_muka, ['Perusahaan', 'Employee'])) {
            $res['message'] = 'Pembayaran_muka is invalid!';
            return $this->jsonFalse($res);
        }
        if (!is_array($detail) || count($detail) === 0) {
            $res['message'] = 'Detail is required!';
            return $this->jsonFalse($res);
        }
        if (!is_array($image)) {
            $res['message'] = 'Image is invalid!';
            return $this->jsonFalse($res);
        }

        $total_klaim = 0;
        foreach ($detail as $row) {
            $kode_expense = $row['kode_expense'] ?? $row['id_expense'] ?? '';
            if ($kode_expense === '') {
                $res['message'] = 'Kode_expense is required!';
                return $this->jsonFalse($res);
            }
            if (!ExpenseModel::where('kode', $kode_expense)->exists()) {
                $res['message'] = 'Expense not found';
                return $this->jsonFalse($res);
            }
            if (!isset($row['jumlah_klaim']) || !is_numeric($row['jumlah_klaim']) || $row['jumlah_klaim'] <= 0) {
                $res['message'] = 'Jumlah_klaim is invalid!';
                return $this->jsonFalse($res);
            }
            $total_klaim += $row['jumlah_klaim'];
        }

        $biodata = BiodataModel::with(['riwayat_tingkat_jabatan', 'status_pernikahan'])->where('nik', $nik)->first();
        if (!isset($biodata)) {
            $res['message'] = 'Nik not found';
            return $this->jsonFalse($res);
        }

        $today = Carbon::today()->format('Y-m-d');
        // tipe gabungan (is_many) tidak dipakai lagi karena Frame dan Lens sudah dipisah
        $medical_type = MedicalTypeModel::where('is_many', 0)->orderBy('kode')->get();

        $type = $medical_type->firstWhere('kode', $kode_medical_type);
        if (!isset($type)) {
            $res['message'] = 'Medical type not found';
            return $this->jsonFalse($res);
        }
        // only outpatient and inpatient claims need a diagnosis; trn_medical.diagnosa is NOT NULL, so the others store ''
        if ($type->needs_diagnosis() && $diagnosa === '') {
            $res['message'] = 'Diagnosa is required!';
            return $this->jsonFalse($res);
        }

        // saldo dipilih dari tanggal kwitansi dan pasien. Saldo dari template (2027 dst) memakai aturan baris templatenya, saldo 2026 memakai aturan lama
        $saldo_klaim = app(MedicalSaldoService::class)->for_claim($nik, $kode_medical_type, $id_keluarga, $tgl_dokumen);
        $id_template_detail = $saldo_klaim->pluck('id_template_medical_detail')->filter()->first();

        $hari = $input['hari'] ?? null;
        $actual_biaya_kamar = $input['actual_biaya_kamar'] ?? null;

        if (isset($id_template_detail)) {
            ## template line with a room limit (inpatient): days and room cost per day are required for the prorate
            if (TemplateMedicalDetailModel::plafon_kamar($saldo_klaim) > 0) {
                if (!is_numeric($hari) || $hari <= 0) {
                    $res['message'] = 'Total days is required';
                    return $this->jsonFalse($res);
                }
                if (!is_numeric($actual_biaya_kamar) || $actual_biaya_kamar <= 0) {
                    $res['message'] = 'Room cost per day is required';
                    return $this->jsonFalse($res);
                }
            }
            $total_klaim = TemplateMedicalDetailModel::total_klaim($id_template_detail, $saldo_klaim, $biodata, $kode_medical_type, $id_keluarga, $tgl_dokumen, $today, $detail, $hari, null, $reason, $actual_biaya_kamar);
            if ($total_klaim === null) {
                $res['message'] = $reason;
                return $this->jsonFalse($res);
            }
        } else {
            $total_klaim = $this->hitung_klaim_lama($biodata, $medical_type, $type, $nik, $id_keluarga, $saldo_klaim, $today, $total_klaim, $hari, $actual_biaya_kamar, $reason);
            if ($total_klaim === null) {
                $res['message'] = $reason;
                return $this->jsonFalse($res);
            }
        }

        ## one active claim (not canceled / rejected) per medical type, patient and receipt date, whatever the amount. Same as api-ess
        $duplicate = TrnMedicalModel::where('nik', $nik)
            ->where('kode_medical_type', $kode_medical_type)
            ->whereDate('tgl_dokumen', $tgl_dokumen)
            ->when(!isset($id_keluarga), function ($query) {
                $query->whereNull('id_keluarga');
            }, function ($query) use ($id_keluarga) {
                $query->where('id_keluarga', $id_keluarga);
            })
            ->whereNull('canceled_at')->whereNull('rejected_superior_at')->whereNull('rejected_hrd_at')
            ->first();
        if (isset($duplicate)) {
            $res['message'] = 'A claim for this medical type, patient and receipt date was already submitted (No. ' . $duplicate->id . '). Cancel it first to submit again.';
            return $this->jsonFalse($res);
        }

        $created_by = $this->getNik($request->bearerToken());

        // file diunggah dulu karena file yang tidak valid menghentikan proses sebelum ada data yang ditulis
        $image_path = [];
        foreach (array_values($image) as $index => $file) {
            $image_path[] = $this->validate_upload_path($file, $nik . '_' . Carbon::now()->format('Y_m_d_H_i_s_v') . '_' . ($index + 1), 'medical');
        }

        $connection = DB::connection('ess_transaction');
        try {
            $connection->beginTransaction();

            $now = Carbon::now()->format('Y-m-d H:i:s');
            $id = $this->generate_id_medical($type->kode_format);

            $trn_medical = new TrnMedicalModel();
            $trn_medical->id = $id;
            $trn_medical->nik = $nik;
            $trn_medical->id_keluarga = $id_keluarga;
            $trn_medical->kode_medical_type = $kode_medical_type;
            $trn_medical->tgl_dokumen = $tgl_dokumen;
            $trn_medical->pembayaran_muka = $pembayaran_muka;
            $trn_medical->diagnosa = $diagnosa;
            $trn_medical->hari = $hari;
            $trn_medical->actual_biaya_kamar = $actual_biaya_kamar;
            $trn_medical->klaim_total = $total_klaim;
            $trn_medical->klaim_total_penyesuaian = $total_klaim;
            $trn_medical->created_at = $now;
            $trn_medical->created_by = $created_by;
            $trn_medical->updated_at = $now;
            $trn_medical->updated_by = $created_by;
            $trn_medical->save();

            foreach ($detail as $row) {
                $trn_medical_detail = new TrnMedicalDetailModel();
                $trn_medical_detail->id_trn_medical = $id;
                $trn_medical_detail->kode_expense = $row['kode_expense'] ?? $row['id_expense'];
                $trn_medical_detail->jumlah_klaim = $row['jumlah_klaim'];
                $trn_medical_detail->deskripsi = $row['deskripsi'] ?? null;
                $trn_medical_detail->created_at = $now;
                $trn_medical_detail->created_by = $created_by;
                $trn_medical_detail->updated_at = $now;
                $trn_medical_detail->updated_by = $created_by;
                $trn_medical_detail->save();
            }

            foreach ($image_path as $path) {
                $trn_medical_image = new TrnMedicalImageModel();
                $trn_medical_image->id_trn_medical = $id;
                $trn_medical_image->image_path = $path;
                $trn_medical_image->created_at = $now;
                $trn_medical_image->created_by = $created_by;
                $trn_medical_image->updated_at = $now;
                $trn_medical_image->updated_by = $created_by;
                $trn_medical_image->save();
            }

            // potong saldo medical karyawan
            $not_taken = app(MedicalSaldoService::class)->consume($trn_medical, $total_klaim, $created_by);
            if ($not_taken > 0) {
                $connection->rollBack();
                foreach ($image_path as $path) {
                    \App\Support\FileStorage::delete($path);
                }
                $res['message'] = 'Medical plafon has changed, please try again';
                return $this->jsonFalse($res);
            }

            // cooldown Frame dan Lens dimulai saat request di-submit. Saldo template memakai interval_bulan dari klaim yang sudah di-approve, bukan last_claim
            if (!isset($id_template_detail) && $type->is_trn_plafon == 1 && $type->limit_by_lifetime == 1) {
                $trn_plafon = TrnPlafonMedicalModel::where('nik', $nik)->where('kode_medical', $kode_medical_type)->first();
                if (!isset($trn_plafon)) {
                    $trn_plafon = new TrnPlafonMedicalModel();
                    $trn_plafon->nik = $nik;
                    $trn_plafon->kode_medical = $kode_medical_type;
                    $trn_plafon->created_at = $now;
                    $trn_plafon->created_by = $created_by;
                }
                $trn_plafon->last_claim = $today;
                $trn_plafon->updated_at = $now;
                $trn_plafon->updated_by = $created_by;
                $trn_plafon->save();
            }

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            foreach ($image_path as $path) {
                \App\Support\FileStorage::delete($path);
            }
            $res['message'] = 'Failed to create medical';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Medical created successfully';
        $res['id'] = $id;
        $res['klaim_total'] = $total_klaim;
        return $this->jsonTrue($res);
    }

    public function get_family_member(Request $request)
    {
        $input = $request->all();

        $nik = $input['nik'] ?? '';
        if ($nik === '') {
            $res['message'] = 'NIK is required!';
            return $this->jsonFalse($res);
        }
        $biodata = BiodataModel::where('nik', $nik)->first();
        if (!isset($biodata)) {
            $res['message'] = 'Nik not found';
            return $this->jsonFalse($res);
        }

        // pasien yang boleh diklaim: untuk tipe tertentu jika kode_medical_type dikirim, selain itu untuk rawat jalan/inap (pria: istri dan anak, wanita: tidak ada)
        $kode_medical_type = $input['kode_medical_type'] ?? '';
        if ($kode_medical_type !== '') {
            $type = MedicalTypeModel::where('kode', $kode_medical_type)->where('is_many', 0)->first();
            if (!isset($type)) {
                $res['message'] = 'Medical type not found';
                return $this->jsonFalse($res);
            }

            // saldo template pada tanggal kwitansi (default hari ini): keluarga mengikuti aturan baris templatenya
            $tanggal = $input['tgl_dokumen'] ?? Carbon::today()->format('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
                $res['message'] = 'Tgl_dokumen is invalid!';
                return $this->jsonFalse($res);
            }
            $id_template_detail = SaldoMedicalModel::where('nik', $nik)->where('kode_medical', $kode_medical_type)
                ->whereDate('start_date', '<=', $tanggal)->whereDate('exp_date', '>=', $tanggal)
                ->whereNotNull('id_template_medical_detail')->value('id_template_medical_detail');
            if (isset($id_template_detail)) {
                $detail = TemplateMedicalDetailModel::where('id', $id_template_detail)->first();
                $data = TemplateMedicalModel::data_karyawan([$nik], $tanggal);
                ## tipe_karyawan_keluarga: e.g. only permanent employees claim for the family, the others only for themselves
                $tanggung_keluarga = TemplateMedicalDetailModel::tipe_boleh_keluarga($detail, $nik, $tanggal)
                    && TemplateMedicalDetailModel::tanggung_keluarga($detail, $nik, $biodata->jenis_kelamin, $data['keluarga'], $data['aktif']);
                $berhak = TemplateMedicalDetailModel::keluarga_berhak($detail, $data['keluarga'][$nik] ?? null, $tanggal, $tanggung_keluarga);

                $res['nik'] = $nik;
                $res['data'] = array_map(function ($item) {
                    return [
                        'id' => $item->id,
                        'nama_lengkap' => $item->nama_keluarga,
                        'hubungan' => $item->relasi,
                    ];
                }, $berhak);

                return $this->jsonTrue($res);
            }

            $pasien = $this->pasien_medical($type, $biodata->jenis_kelamin);
        } else {
            $pasien = $biodata->jenis_kelamin == 'L' ? ['Istri', 'Anak'] : [];
        }

        $keluarga = $this->daftar_keluarga($nik)->filter(function ($item) use ($pasien) {
            return in_array($item['hubungan'] === 'Anak' ? 'Anak' : 'Istri', $pasien);
        })->values()->all();

        $res['nik'] = $nik;
        $res['data'] = $keluarga;

        return $this->jsonTrue($res);
    }

    public function get_batas_plafon_cuti(Request $request)
    {
        $input = $request->all();

        $data = TrnBatasPlafonCutiModel::with([
            'perusahaan',
            'detail',
        ])->when(isset($input["id"]), function ($query) use ($input) {
            $query->where("id", $input["id"]);
        })->when(!isset($input["id"]) && ($input["history"] ?? 0) != 1, function ($query) {
            // regulasi yang berlaku adalah record yang paling baru dibuat per perusahaan, history=1 menampilkan semua versi
            $query->whereIn('id', function ($query) {
                $query->selectRaw('max(id)')->from((new TrnBatasPlafonCutiModel())->getTable())->groupBy('kode_perusahaan');
            });
        })->when(isset($input["kode_perusahaan"]), function ($query) use ($input) {
            $query->where("kode_perusahaan", $input["kode_perusahaan"]);
        })->when(isset($input["text"]), function ($query) use ($input) {
            $query->where(function ($query) use ($input) {
                $query->where("kode_perusahaan", "LIKE", "%" . $input["text"] . "%")
                    ->orWhereHrisHas('perusahaan', function ($query) use ($input) {
                        $query->where("nama", "LIKE", "%" . $input["text"] . "%");
                    });
            });
        })->orderBy('kode_perusahaan')->orderByDesc('id')->paginate($input["limit"] ?? 10);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $data */
        $data->setCollection(
            $data->getCollection()->map(function ($item) {
                return [
                    'id' => $item->id,
                    'kode_perusahaan' => $item->kode_perusahaan,
                    'nama_perusahaan' => $item->perusahaan?->nama,
                    'tanggal_awal' => Carbon::parse($item->tanggal_awal)->format('Y-m-d H:i:s'),
                    'durasi_berlaku' => $item->durasi_berlaku,
                    'detail' => $item->detail->map(function ($detail) {
                        return [
                            'id' => $detail->id,
                            'kode_grup_tingkat_jabatan' => $detail->kode_grup_tingkat_jabatan,
                            'length_of_service' => $detail->length_of_service,
                            'batas_plafon' => $detail->batas_plafon,
                        ];
                    })->values()->all(),
                    'created_at' => $item->created_at,
                    'updated_at' => $item->updated_at,
                ];
            })
        );

        $res["total_page"] = $data->lastPage();
        $res["current_page"] = $data->currentPage();
        $res["data"] = $data->items();

        return $this->jsonTrue($res);
    }

    public function insert_batas_plafon_cuti(Request $request)
    {
        $input = $request->all();

        $kode_perusahaan = $input['kode_perusahaan'] ?? '';
        $tanggal_awal = $input['tanggal_awal'] ?? '';
        $detail = $input['detail'] ?? [];
        $tanggal_awal = $this->validasi_batas_plafon_cuti($kode_perusahaan, $tanggal_awal, $detail);

        // durasi_berlaku (bulan) kosong berarti 18 bulan
        $durasi_berlaku = $this->validasi_durasi_berlaku(($input['durasi_berlaku'] ?? '') === '' ? 18 : $input['durasi_berlaku']);

        $nik = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();

            $model = new TrnBatasPlafonCutiModel();
            $model->kode_perusahaan = $kode_perusahaan;
            $model->tanggal_awal = $tanggal_awal;
            $model->durasi_berlaku = $durasi_berlaku;
            $model->created_at = $now;
            $model->created_by = $nik;
            $model->updated_at = $now;
            $model->updated_by = $nik;
            $model->save();

            $this->simpan_detail_batas_plafon_cuti($model->id, $detail, $nik, $now);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $res['message'] = 'Failed to create Batas plafon cuti';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Batas plafon cuti created successfully';
        $res['id'] = $model->id;
        return $this->jsonTrue($res);
    }

    public function update_batas_plafon_cuti(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }
        $model = TrnBatasPlafonCutiModel::where('id', $id)->first();
        if (!isset($model)) {
            $res['message'] = 'Batas plafon cuti not found';
            return $this->jsonFalse($res);
        }

        $kode_perusahaan = ($input['kode_perusahaan'] ?? '') === '' ? $model->kode_perusahaan : $input['kode_perusahaan'];
        if ($kode_perusahaan !== $model->kode_perusahaan) {
            $res['message'] = 'Kode_perusahaan cannot be changed!';
            return $this->jsonFalse($res);
        }
        $tanggal_awal = $input['tanggal_awal'] ?? '';
        $detail = $input['detail'] ?? [];
        $tanggal_awal = $this->validasi_batas_plafon_cuti($kode_perusahaan, $tanggal_awal, $detail);

        // durasi_berlaku (bulan) kosong berarti sama dengan record yang diubah
        $durasi_berlaku = $this->validasi_durasi_berlaku(($input['durasi_berlaku'] ?? '') === '' ? $model->durasi_berlaku : $input['durasi_berlaku']);

        $nik = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();

            // regulasi tidak diubah, tetapi dibuat record baru supaya riwayatnya tersimpan. Record yang paling baru dibuat yang berlaku
            $baru = new TrnBatasPlafonCutiModel();
            $baru->kode_perusahaan = $kode_perusahaan;
            $baru->tanggal_awal = $tanggal_awal;
            $baru->durasi_berlaku = $durasi_berlaku;
            $baru->created_at = $now;
            $baru->created_by = $nik;
            $baru->updated_at = $now;
            $baru->updated_by = $nik;
            $baru->save();

            $this->simpan_detail_batas_plafon_cuti($baru->id, $detail, $nik, $now);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $res['message'] = 'Failed to update Batas plafon cuti';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Batas plafon cuti updated successfully';
        $res['id'] = $baru->id;
        return $this->jsonTrue($res);
    }

    public function delete_batas_plafon_cuti(Request $request)
    {
        $input = $request->all();

        $id = $input['id'] ?? '';
        if ($id === '') {
            $res['message'] = 'Id is required!';
            return $this->jsonFalse($res);
        }
        $model = TrnBatasPlafonCutiModel::where('id', $id)->first();
        if (!isset($model)) {
            $res['message'] = 'Batas plafon cuti not found';
            return $this->jsonFalse($res);
        }

        try {
            DB::beginTransaction();

            TrnBatasPlafonCutiDetailModel::where('id_batas_plafon_cuti', $model->id)->delete();
            $model->delete();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $res['message'] = 'Failed to delete Batas plafon cuti';
            return $this->jsonFalse($res);
        }

        $res['message'] = 'Batas plafon cuti deleted successfully';
        return $this->jsonTrue($res);
    }

    public function attendance_template()
    {
        $spreadsheet = new Spreadsheet();

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Attendance');

        $sheet->setCellValue('A1', 'Catatan :');
        $sheet->setCellValue('A2', 'waktu_masuk dan waktu_keluar harus diisi dengan format YYYY-MM-DD HH:mm:ss dengan tipe cell text');

        $sheet->getStyle('A1:A2')->applyFromArray([
            'font' => [
                'bold' => true
            ]
        ]);

        $row = [
            "nik",
            "waktu_masuk",
            "waktu_keluar",
        ];

        $col = 'A';

        foreach ($row as $r) {
            $sheet->setCellValue($col . '4', $r);
            $sheet->getStyle($col . '4')->applyFromArray([
                'font' => [
                    'bold' => true
                ]
            ]);
            // set kolom sebagai text agar format waktu tidak diubah excel
            $sheet->getStyle($col . '5:' . $col . '1000')->getNumberFormat()->setFormatCode('@');
            $sheet->getColumnDimension($col)->setAutoSize(true);
            $col++;
        }

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $excelContent = ob_get_clean();

        $res["file"] = base64_encode($excelContent);
        return $this->jsonTrue($res);
    }

    // upload kehadiran dari attendance_template. tanggal diambil dari waktu_masuk, satu nik hanya punya satu trn_activity per tanggal:
    // jika sudah ada, time_in/time_out diupdate (kode_activity tetap), jika belum ada diinsert sebagai ACT001 (Hadir)
    public function upload_attendance(Request $request)
    {
        $input = $request->all();
        $nik_admin = $this->getNik($request->bearerToken());

        if (!isset($input["file"])) {
            $res["message"] = "File is required!";
            return $this->jsonFalse($res);
        }

        $tempfile = tempnam(sys_get_temp_dir(), 'excel');
        file_put_contents($tempfile, base64_decode($input["file"]));

        try {
            $spreadsheet = IOFactory::load($tempfile);
        } catch (\Exception $e) {
            $res["message"] = "File is not a valid excel file";
            return $this->jsonFalse($res);
        } finally {
            @unlink($tempfile);
        }

        $sheet = $spreadsheet->getSheetByName('Attendance');
        if (!isset($sheet)) {
            $res["message"] = "Template is not valid";
            return $this->jsonFalse($res);
        }

        // nilai mentah (tanpa format) agar cell bertipe tanggal terbaca sebagai serial excel, bukan teks hasil format lokal
        $data = array_slice($sheet->toArray(null, true, false), 3);
        $headers = array_map(fn($h) => trim((string)$h), array_slice(array_shift($data) ?? [], 0, 3));

        $template = [
            "nik",
            "waktu_masuk",
            "waktu_keluar",
        ];

        if ($headers != $template) {
            $res["message"] = "Template is not valid";
            return $this->jsonFalse($res);
        }

        $rows = [];
        foreach ($data as $index => $row) {
            $row_number = $index + 5;
            $row = array_combine($template, array_pad(array_slice($row, 0, 3), 3, null));
            $row = array_map(fn($v) => is_string($v) ? trim($v) : $v, $row);

            // baris kosong dilewati
            if (($row["nik"] ?? '') === '' && ($row["waktu_masuk"] ?? '') === '' && ($row["waktu_keluar"] ?? '') === '') {
                continue;
            }

            if (($row["nik"] ?? '') === '') {
                $res["message"] = "NIK must be inputted in row " . $row_number;
                return $this->jsonFalse($res);
            }

            if (($row["waktu_masuk"] ?? '') === '') {
                $res["message"] = "Waktu_masuk must be inputted in row " . $row_number;
                return $this->jsonFalse($res);
            }
            $waktu_masuk = $this->parse_waktu_attendance($row["waktu_masuk"]);
            if ($waktu_masuk === false) {
                $res["message"] = "Waktu_masuk is not valid in row " . $row_number . ": use YYYY-MM-DD HH:mm:ss (got '" . $row["waktu_masuk"] . "')";
                return $this->jsonFalse($res);
            }

            if (($row["waktu_keluar"] ?? '') === '') {
                $res["message"] = "Waktu_keluar must be inputted in row " . $row_number;
                return $this->jsonFalse($res);
            }
            $waktu_keluar = $this->parse_waktu_attendance($row["waktu_keluar"]);
            if ($waktu_keluar === false) {
                $res["message"] = "Waktu_keluar is not valid in row " . $row_number . ": use YYYY-MM-DD HH:mm:ss (got '" . $row["waktu_keluar"] . "')";
                return $this->jsonFalse($res);
            }

            if ($waktu_keluar->lte($waktu_masuk)) {
                $res["message"] = "Waktu_keluar must be after waktu_masuk in row " . $row_number;
                return $this->jsonFalse($res);
            }

            $nik = (string)$row["nik"];
            $date = $waktu_masuk->format('Y-m-d');
            $key = $nik . '|' . $date;

            if (isset($rows[$key])) {
                $res["message"] = "Duplicate NIK " . $nik . " on " . $date . " in row " . $rows[$key]["row_number"] . " and " . $row_number;
                return $this->jsonFalse($res);
            }

            $rows[$key] = [
                "row_number" => $row_number,
                "nik" => $nik,
                "date" => $date,
                "time_in" => $waktu_masuk->format('H:i:s'),
                "time_out" => $waktu_keluar->format('H:i:s'),
            ];
        }

        if (empty($rows)) {
            $res["message"] = "No attendance data to upload";
            return $this->jsonFalse($res);
        }

        $nik_valid = BiodataModel::whereIn('nik', array_unique(array_column($rows, 'nik')))->pluck('nik')->map(fn($n) => (string)$n)->flip();
        foreach ($rows as $item) {
            if (!isset($nik_valid[$item["nik"]])) {
                $res["message"] = "NIK " . $item["nik"] . " is not found in row " . $item["row_number"];
                return $this->jsonFalse($res);
            }
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $inserted = 0;
        $updated = 0;

        try {
            DB::connection('ess_transaction')->beginTransaction();

            $existing = TrnActivityModel::whereIn('nik', array_unique(array_column($rows, 'nik')))
                ->whereIn('date', array_unique(array_column($rows, 'date')))
                ->lockForUpdate()->get()
                ->keyBy(fn($item) => $item->nik . '|' . Carbon::parse($item->date)->format('Y-m-d'));

            foreach ($rows as $key => $item) {
                $model = $existing->get($key);
                if (!isset($model)) {
                    $model = new TrnActivityModel();
                    $model->nik = $item["nik"];
                    $model->kode_activity = 'ACT001';
                    $model->date = $item["date"];
                    $model->created_at = $now;
                    $model->created_by = $nik_admin;
                    $inserted++;
                } else {
                    $updated++;
                }
                $model->time_in = $item["time_in"];
                $model->time_out = $item["time_out"];
                $model->updated_at = $now;
                $model->updated_by = $nik_admin;
                $model->save();
            }

            DB::connection('ess_transaction')->commit();
        } catch (\Exception $e) {
            DB::connection('ess_transaction')->rollBack();
            $res["message"] = "Failed to upload attendance";
            return $this->jsonFalse($res);
        }

        $res["message"] = "Attendance uploaded successfully";
        $res["inserted"] = $inserted;
        $res["updated"] = $updated;
        return $this->jsonTrue($res);
    }

    // waktu attendance dari cell excel: serial tanggal excel atau teks YYYY-MM-DD HH:mm(:ss). false jika tidak valid
    private function parse_waktu_attendance($value)
    {
        if (is_int($value) || is_float($value)) {
            // serial tanpa pecahan berarti hanya tanggal tanpa jam
            if ($value < 3654 || $value > 2958465 || floor($value) == $value) {
                return false;
            }
            return Carbon::instance(ExcelDate::excelToDateTimeObject($value))->roundSecond();
        }

        $value = (string)$value;
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            if (!preg_match($format === 'Y-m-d H:i:s' ? '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/' : '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
                continue;
            }
            try {
                $waktu = Carbon::createFromFormat($format, $value);
            } catch (\Exception $e) {
                return false;
            }
            // tolak tanggal/jam yang di-overflow carbon, misal 2026-02-30 atau 25:00
            return $waktu !== false && $waktu->format($format) === $value ? $waktu : false;
        }

        return false;
    }

    // total klaim dengan aturan lama (saldo 2026 dari mst_medical_plafon): pasien dari daftar_keluarga, syarat dari mst_medical_type, Rawat Inap proporsional
    // [saldo_klaim] adalah saldo pada tanggal kwitansi. Hasil total, atau null dan [reason] terisi
    private function hitung_klaim_lama($biodata, $medical_type, $type, $nik, $id_keluarga, $saldo_klaim, $today, $total_klaim, $hari, $actual_biaya_kamar, &$reason)
    {
        $reason = null;

        if (!isset($biodata->riwayat_tingkat_jabatan)) {
            $reason = 'Tingkat jabatan not found';
            return null;
        }

        // pasien: sendiri (id_keluarga kosong) atau anggota keluarga karyawan ini, dan harus termasuk yang boleh diklaim untuk tipe dan jenis kelamin karyawan
        $pasien = 'Sendiri';
        if (isset($id_keluarga)) {
            $keluarga = $this->daftar_keluarga($nik)->firstWhere('id', (int)$id_keluarga);
            if (!isset($keluarga)) {
                $reason = 'Family member not found';
                return null;
            }
            $pasien = $keluarga['hubungan'] === 'Anak' ? 'Anak' : 'Istri';
        }
        if (!in_array($pasien, $this->pasien_medical($type, $biodata->jenis_kelamin))) {
            $reason = 'Patient is not allowed for this medical type!';
            return null;
        }

        if ($type->is_propotional == 1) {
            if (!isset($hari) || !is_numeric($hari) || $hari <= 0) {
                $reason = 'Hari is required!';
                return null;
            }
            if (!isset($actual_biaya_kamar) || !is_numeric($actual_biaya_kamar) || $actual_biaya_kamar <= 0) {
                $reason = 'Actual_biaya_kamar is required!';
                return null;
            }
        }

        // syarat klaim dan plafon sama dengan get_medical, dengan saldo pada tanggal kwitansi
        $last_claim = TrnPlafonMedicalModel::where('nik', $nik)->pluck('last_claim', 'kode_medical');
        $saldo = [$type->kode => $saldo_klaim];
        $plafon = collect($this->hitung_medical($biodata, $medical_type, $last_claim, $saldo, $today))->firstWhere('kode', $type->kode);
        if (!$plafon['is_eligible']) {
            $reason = $plafon['reason'] === 'There is Rp.0 left for claim' ? $plafon['reason'] : 'Medical plafon criteria is not met: ' . $plafon['reason'];
            return null;
        }

        $sisa_plafon = $plafon['sisa_plafon'];

        if ($type->is_propotional == 1) {
            $total_klaim = $total_klaim * $plafon['plafon_proporsional'] / $actual_biaya_kamar;
        }
        if ($total_klaim > $sisa_plafon) {
            $total_klaim = $sisa_plafon;
        }

        return (int)round($total_klaim);
    }

    // template medical karyawan: versi yang membuat saldo aktifnya, atau kalau belum ada saldo dari template, versi yang cocok untuk tahun ini
    // [saldo]: [kode_medical => Collection saldo] dari MedicalSaldoService::active. Hasil null kalau tidak ada template
    private function template_medical_karyawan($nik, $saldo, $today)
    {
        $id_versi = collect($saldo)->flatten()->pluck('id_template_medical')->filter()->first();
        $sumber = 'saldo';

        if (!isset($id_versi)) {
            $index = TemplateMedicalModel::versi_tahun((int)substr($today, 0, 4));
            $data = TemplateMedicalModel::data_karyawan([$nik], $today);
            $karyawan = $data['karyawan']->first();
            if (!isset($karyawan)) {
                return null;
            }

            $id_versi = TemplateMedicalModel::cocokkan_template($karyawan->nik, TemplateMedicalModel::atribut_karyawan($karyawan), $index, $reason);
            $sumber = 'assignment';
            if (!isset($id_versi)) {
                return ['kode' => null, 'reason' => $reason];
            }
        }

        $versi = TemplateMedicalModel::with('detail.expense')->where('id', $id_versi)->first();
        if (!$versi) {
            return null;
        }

        return [
            'id' => $versi->id,
            'kode' => $versi->kode,
            'nama' => $versi->nama,
            'tanggal_efektif' => $versi->tanggal_efektif,
            'masa_berlaku_tahun' => $versi->masa_berlaku_tahun,
            'sumber' => $sumber,
            'detail' => $versi->detail->map(function ($row) {
                $detail = $row->getAttributes();
                $detail['expense'] = $row->expense->pluck('kode_expense')->values();
                return $detail;
            })->values(),
        ];
    }

    // jatah medical satu karyawan dari saldo yang aktif hari ini (trn_saldo_medical). [saldo]: [kode_medical => Collection saldo]
    // [template] dari data_template_medical: tipe dengan saldo template memakai aturan baris templatenya, selain itu aturan lama (mst_medical_type)
    private function hitung_medical($biodata, $medical_type, $last_claim, $saldo, $today, $template = null)
    {
        return $medical_type->map(function ($item) use ($biodata, $today, $last_claim, $saldo, $template) {
            $item_saldo = $saldo[$item->kode] ?? collect();

            $id_template_detail = $item_saldo->pluck('id_template_medical_detail')->filter()->first();
            $detail = isset($id_template_detail) ? ($template['detail'][$id_template_detail] ?? null) : null;
            if (isset($detail)) {
                return $this->hitung_medical_template($biodata, $item, $item_saldo, $detail, $template['klaim'][$biodata->nik][$item->kode] ?? collect(), $today);
            }

            // semua tipe, termasuk Frame dan Lens: plafon yang tersedia = saldo - yang sudah terpakai
            $total_plafon = $item_saldo->sum('amount');
            $total_terpakai = $item_saldo->sum('used');
            $sisa_plafon = max(0, $total_plafon - $total_terpakai);

            // cooldown hanya untuk tipe yang dibatasi per periode (Frame 3 tahun, Lens 1 tahun)
            $claim_terakhir = null;
            $claim_berikutnya = null;
            if ($item->is_trn_plafon == 1 && $item->limit_by_lifetime == 1 && !empty($last_claim[$item->kode])) {
                $claim_terakhir = Carbon::parse($last_claim[$item->kode])->format('Y-m-d');
                $claim_berikutnya = Carbon::parse($claim_terakhir)->addYears($item->plafon_lifetime)->format('Y-m-d');
            }

            $reason = null;
            if (!in_array($biodata->jenis_kelamin, explode('/', $item->gender))) {
                $reason = 'Gender is not eligible';
            } else if ($item->is_married == 1 && $biodata->status_pernikahan?->nama != 'Nikah') {
                $reason = 'Marital status is not eligible';
            } else if (Carbon::parse($biodata->tanggal_bergabung)->gt(Carbon::now()->subYears($item->is_waiting))) {
                $reason = 'Waiting period is not met';
            } else if ($item_saldo->isEmpty()) {
                $reason = 'Saldo medical has not been generated';
            } else if (isset($claim_berikutnya) && $claim_berikutnya > $today) {
                $reason = 'Cooldown until ' . $claim_berikutnya;
            } else if ($sisa_plafon <= 0) {
                $reason = 'There is Rp.0 left for claim';
            }

            return [
                'kode' => $item->kode,
                'medical_type' => $item->medical_type,
                'plafon_lifetime' => $item->plafon_lifetime,
                'pasien' => $this->pasien_medical($item, $biodata->jenis_kelamin),
                'plafon' => $total_plafon,
                'terpakai' => $total_terpakai,
                'sisa_plafon' => $sisa_plafon,
                'plafon_proporsional' => $item_saldo->first()?->plafon_proporsional ?? 0,
                'last_claim' => $claim_terakhir,
                'next_claim_date' => $claim_berikutnya,
                'is_eligible' => !isset($reason),
                'reason' => $reason,
            ];
        })->values()->all();
    }

    // baris template dan klaim yang dihitung frekuensinya untuk saldo [saldo] ([nik => [kode => Collection]] atau [kode => Collection]), 2 query untuk satu halaman karyawan
    private function data_template_medical($saldo, $niks)
    {
        $ids = collect($saldo)->flatten()->pluck('id_template_medical_detail')->filter()->unique()->values()->all();
        if (empty($ids)) {
            return ['detail' => [], 'klaim' => []];
        }

        return [
            'detail' => TemplateMedicalDetailModel::with('expense')->whereIn('id', $ids)->get()->keyBy('id')->all(),
            'klaim' => TemplateMedicalDetailModel::klaim_medical(collect($niks)->all()),
        ];
    }

    // jatah satu tipe dari saldo template hari ini: eligible kalau saldo masih ada dan jumlah / interval klaim baris templatenya terpenuhi
    // [klaim] dari TemplateMedicalDetailModel::klaim_medical, jadi tidak ada query di sini
    private function hitung_medical_template($biodata, $type, $item_saldo, $detail, $klaim, $today)
    {
        $total_plafon = $item_saldo->sum('amount');
        $total_terpakai = $item_saldo->sum('used');
        $sisa_plafon = max(0, $total_plafon - $total_terpakai);

        // jumlah klaim dihitung dari saldo karyawan / pooled (id_keluarga kosong), atau saldo pertama kalau hanya ada saldo keluarga
        $saldo_utama = $item_saldo->whereNull('id_keluarga')->first() ?? $item_saldo->first();
        TemplateMedicalDetailModel::cek_frekuensi($detail, $saldo_utama, $biodata->nik, $type->kode, null, $today, null, $reason_frekuensi, $klaim, $berikutnya);

        $reason = null;
        if ($sisa_plafon <= 0) {
            $reason = 'There is Rp.0 left for claim';
        } else if (isset($reason_frekuensi)) {
            $reason = $reason_frekuensi;
        }

        $pasien = [];
        if ($detail->allow_self) {
            $pasien[] = 'Sendiri';
        }
        if ($detail->allow_spouse) {
            $pasien[] = $biodata->jenis_kelamin == 'L' ? 'Istri' : 'Suami';
        }
        if ($detail->allow_child) {
            $pasien[] = 'Anak';
        }

        $hasil = [
            'kode' => $type->kode,
            'medical_type' => $type->medical_type,
            'plafon_lifetime' => $type->plafon_lifetime,
            'pasien' => $pasien,
            'plafon' => $total_plafon,
            'terpakai' => $total_terpakai,
            'sisa_plafon' => $sisa_plafon,
            ## room limit per day of the template line (inpatient prorate), 0 when there is none
            'plafon_proporsional' => (float)($detail->batas_biaya_kamar ?? 0),
            'last_claim' => null,
            'next_claim_date' => $berikutnya,
            'is_eligible' => !isset($reason),
            'reason' => $reason,
            'id_template_medical' => $item_saldo->first()->id_template_medical,
            'mode_sharing' => $detail->mode_sharing,
            'max_klaim' => $detail->max_klaim,
            'interval_bulan' => $detail->interval_bulan,
            'batas_hari_klaim' => $detail->batas_hari_klaim,
            'expense' => $detail->expense->pluck('kode_expense')->values()->all(),
        ];

        // per orang: saldo dirinci per pemegang (id_keluarga kosong = karyawan)
        if ($detail->mode_sharing === 'per_person') {
            $hasil['saldo_per_orang'] = $item_saldo->groupBy(function ($saldo) {
                return (string)$saldo->id_keluarga;
            })->map(function ($rows) {
                $amount = $rows->sum('amount');
                $used = $rows->sum('used');
                return [
                    'id_keluarga' => $rows->first()->id_keluarga,
                    'plafon' => $amount,
                    'terpakai' => $used,
                    'sisa_plafon' => max(0, $amount - $used),
                ];
            })->values()->all();
        }

        return $hasil;
    }

    // pasien yang boleh diklaim untuk satu tipe medical: Frame dan Lens hanya sendiri, persalinan pria untuk istri dan wanita sendiri, selain itu pria sendiri dan keluarga (sesuai is_spouse dan is_child) dan wanita sendiri
    private function pasien_medical($type, $jenis_kelamin)
    {
        if ($type->is_trn_plafon == 1) {
            return ['Sendiri'];
        }
        if ($type->is_married == 1) {
            return $jenis_kelamin == 'L' ? ($type->is_spouse == 1 ? ['Istri'] : []) : ['Sendiri'];
        }
        if ($jenis_kelamin != 'L') {
            return ['Sendiri'];
        }

        $pasien = ['Sendiri'];
        if ($type->is_spouse == 1) {
            $pasien[] = 'Istri';
        }
        if ($type->is_child > 0) {
            $pasien[] = 'Anak';
        }

        return $pasien;
    }

    // anggota keluarga yang bisa menjadi pasien: satu pasangan yang masih hidup dan anak di bawah 23 tahun yang belum menjadi karyawan
    private function daftar_keluarga($nik)
    {
        $pasangan = TrnKeluargaModel::where('nik', $nik)->whereIn('relasi', ['Istri', 'Suami', 'Suami/Istri'])->where('hidup', 1)->orderBy('tanggal_nikah', 'asc')->first();
        $anak = TrnKeluargaModel::where('nik', $nik)->where('relasi', 'Anak')->where('hidup', 1)->orderBy('tanggal_lahir', 'asc')->get();

        $keluarga = collect();
        if (isset($pasangan)) {
            $keluarga->push([
                'id' => $pasangan->id,
                'nama_lengkap' => $pasangan->nama_keluarga,
                'hubungan' => $pasangan->relasi,
            ]);
        }
        foreach ($anak as $item) {
            if (Carbon::parse($item->tanggal_lahir)->age < 23 && !isset($item->nik_karyawan)) {
                $keluarga->push([
                    'id' => $item->id,
                    'nama_lengkap' => $item->nama_keluarga,
                    'hubungan' => $item->relasi,
                ]);
            }
        }

        return $keluarga;
    }

    // hubungkan hari pinjam cuti karyawan yang belum dilunasi (tipe pinjam, ACT004, id_plafon kosong, pengajuan tidak ditolak / dibatalkan)
    // ke plafon baru, paling lama dulu dan paling banyak sejumlah amount plafon; sisanya tetap hutang sampai generate berikutnya.
    // loan_amount = jumlah hari yang dilunasi. Dipanggil di dalam DB transaction generate_cuti
    private function lunasi_pinjam_cuti(TrnPlafonCutiModel $plafon, $nik_admin)
    {
        $pinjam = TrnCutiDetailModel::where('tipe', 'pinjam')->where('kode_activity', 'ACT004')->whereNull('id_plafon')
            ->whereHas('trn_cuti', function ($query) use ($plafon) {
                $query->where('nik', $plafon->nik)->whereNull('rejected_at')->whereNull('canceled_at');
            })->orderBy('date')->orderBy('id')->limit(max((int)$plafon->amount, 0))->lockForUpdate()->pluck('id');

        if ($pinjam->isNotEmpty()) {
            TrnCutiDetailModel::whereIn('id', $pinjam->all())->update([
                'id_plafon' => $plafon->id,
                'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
                'updated_by' => $nik_admin,
            ]);
        }

        $plafon->loan_amount = $pinjam->count();
        $plafon->save();

        return $pinjam->count();
    }

    // hak cuti (hari) dari regulasi: untuk grup tingkat jabatan karyawan, baris dengan length_of_service tertinggi yang masih <= masa kerja (tahun), null jika tidak ada yang cocok
    private function hitung_hak_cuti($regulasi, $grup, $masa_kerja)
    {
        if (!isset($regulasi)) {
            return null;
        }

        $tingkat = $regulasi->detail->where('kode_grup_tingkat_jabatan', $grup)->where('length_of_service', '<=', $masa_kerja)->sortByDesc('length_of_service')->first();

        return isset($tingkat) ? (int)$tingkat->batas_plafon : null;
    }

    // validasi insert dan update batas plafon cuti, keluar dengan jsonFalse jika tidak valid, mengembalikan tanggal_awal (Y-m-d H:i:s)
    private function validasi_batas_plafon_cuti($kode_perusahaan, $tanggal_awal, $detail)
    {
        if ($kode_perusahaan === '') {
            $res['message'] = 'Kode_perusahaan is required!';
            return $this->jsonFalse($res);
        }
        if (!PerusahaanModel::where('kode', $kode_perusahaan)->exists()) {
            $res['message'] = 'Kode_perusahaan not found';
            return $this->jsonFalse($res);
        }

        if ($tanggal_awal === '') {
            $res['message'] = 'Tanggal_awal is required!';
            return $this->jsonFalse($res);
        }
        $format = strlen((string)$tanggal_awal) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s';
        try {
            $tanggal = preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', (string)$tanggal_awal) ? Carbon::createFromFormat($format, $tanggal_awal) : false;
        } catch (\Exception $e) {
            $tanggal = false;
        }
        if ($tanggal === false || $tanggal->format($format) !== $tanggal_awal) {
            $res['message'] = 'Tanggal_awal is invalid!';
            return $this->jsonFalse($res);
        }
        if ($format === 'Y-m-d') {
            $tanggal->startOfDay();
        }

        if (!is_array($detail) || count($detail) === 0) {
            $res['message'] = 'Detail is required!';
            return $this->jsonFalse($res);
        }
        $tingkat = [];
        foreach ($detail as $row) {
            $grup = $row['kode_grup_tingkat_jabatan'] ?? '';
            $los = $row['length_of_service'] ?? '';
            $batas = $row['batas_plafon'] ?? '';
            if ($grup === '') {
                $res['message'] = 'Kode_grup_tingkat_jabatan is required!';
                return $this->jsonFalse($res);
            }
            if (!GroupTingkatJabatanModel::where('kode', $grup)->exists()) {
                $res['message'] = 'Kode_grup_tingkat_jabatan not found';
                return $this->jsonFalse($res);
            }
            if (!is_numeric($los) || (int)$los != $los || $los < 0) {
                $res['message'] = 'Length_of_service is invalid!';
                return $this->jsonFalse($res);
            }
            if (!is_numeric($batas) || (int)$batas != $batas || $batas < 1) {
                $res['message'] = 'Batas_plafon is invalid!';
                return $this->jsonFalse($res);
            }
            if (in_array($grup . '|' . (int)$los, $tingkat)) {
                $res['message'] = 'Kode_grup_tingkat_jabatan and length_of_service is duplicated!';
                return $this->jsonFalse($res);
            }
            $tingkat[] = $grup . '|' . (int)$los;
        }

        return $tanggal->format('Y-m-d H:i:s');
    }

    // durasi berlaku saldo cuti dalam bulan, bilangan bulat 1 atau lebih
    private function validasi_durasi_berlaku($durasi_berlaku)
    {
        if (!is_numeric($durasi_berlaku) || (int)$durasi_berlaku != $durasi_berlaku || $durasi_berlaku < 1) {
            $res['message'] = 'Durasi_berlaku is invalid!';
            return $this->jsonFalse($res);
        }

        return (int)$durasi_berlaku;
    }

    private function simpan_detail_batas_plafon_cuti($id_batas_plafon_cuti, $detail, $nik, $now)
    {
        foreach ($detail as $row) {
            $model = new TrnBatasPlafonCutiDetailModel();
            $model->id_batas_plafon_cuti = $id_batas_plafon_cuti;
            $model->kode_grup_tingkat_jabatan = $row['kode_grup_tingkat_jabatan'];
            $model->length_of_service = (int)$row['length_of_service'];
            $model->batas_plafon = (int)$row['batas_plafon'];
            $model->created_at = $now;
            $model->created_by = $nik;
            $model->updated_at = $now;
            $model->updated_by = $nik;
            $model->save();
        }
    }

    // generate saldo medical dari template untuk periode yang mencakup 1 Jan [tahun], dipakai tombol generate_medical dan cron 1 Jan (artisan medical:generate)
    // [by] = NIK HR, atau null dari cron (saldo created_by null karena foreign key ke mst_biodata, log ditulis SYSTEM), [trigger] = manual / cron. Hasil: ['berhasil' => bool, 'message' => ..., 'res' => response]
    // jumlah query tetap (tidak per karyawan): versi template, data karyawan, saldo yang sudah ada, lalu insert massal per 500 baris
    public function proses_generate_medical($tahun, $by, $trigger, $nik_karyawan = null)
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');

        // lock: lock_key unique, run kedua gagal insert selama run pertama belum selesai
        $log = new LogGenerateMedicalModel();
        $log->trigger = $trigger;
        $log->tahun = $tahun;
        $log->referensi = isset($nik_karyawan) ? 'nik:' . $nik_karyawan : null;
        $log->status = 'running';
        $log->lock_key = 'medical';
        $log->created_at = $now;
        $log->updated_at = $now;
        $log->created_by = $by ?? 'SYSTEM';
        try {
            $log->save();
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) == 1062) {
                return ['berhasil' => false, 'message' => 'Generate is already running'];
            }
            return ['berhasil' => false, 'message' => 'Failed to generate medical'];
        }

        // log sudah tersimpan sebelum transaksi, jadi tetap ada walaupun saldo di-rollback
        $connection = DB::connection('ess_transaction');
        try {
            $hasil = $this->hitung_generate_medical($tahun, $by, $now, $nik_karyawan);

            $connection->beginTransaction();

            foreach (array_chunk($hasil['rows'], 500) as $chunk) {
                SaldoMedicalModel::insert($chunk);
            }

            $log_template = [];
            foreach ($hasil['template'] as $item) {
                $log_template[] = $item + ['id_log_generate_medical' => $log->id, 'created_at' => $now];
            }
            foreach (array_chunk($log_template, 500) as $chunk) {
                LogGenerateMedicalTemplateModel::insert($chunk);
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

            return ['berhasil' => false, 'message' => 'Failed to generate medical'];
        }

        $log->status = 'success';
        $log->generated = count($hasil['rows']);
        $log->skipped_existing = count($hasil['skipped_existing_list']);
        $log->skipped_invalid = count($hasil['skipped_invalid']);
        $log->no_template = count($hasil['no_template']);
        $log->lock_key = null;
        $log->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $log->save();

        $success_list = array_map(function ($row) use ($hasil) {
            return [
                'nik' => $row['nik'],
                'kode_medical' => $row['kode_medical'],
                'id_keluarga' => $row['id_keluarga'],
                'kode_template' => $hasil['kode_template'][$row['id_template_medical']],
                'id_template_medical' => $row['id_template_medical'],
                'amount' => $row['amount'],
                'start_date' => $row['start_date'],
                'exp_date' => $row['exp_date'],
            ];
        }, $hasil['rows']);

        $res['message'] = 'Medical generated successfully';
        $res['id_log_generate_medical'] = $log->id;
        $res['tahun'] = (int)$tahun;
        $res['generated'] = count($hasil['rows']);
        $res['success_list'] = $success_list;
        $res['skipped_existing'] = count($hasil['skipped_existing_list']);
        $res['skipped_existing_list'] = $hasil['skipped_existing_list'];
        $res['skipped_invalid'] = $hasil['skipped_invalid'];
        $res['no_template'] = $hasil['no_template'];
        $res['templates_used'] = array_map(function ($item) {
            return [
                'kode' => $item['kode_template'],
                'tanggal_efektif' => $item['tanggal_efektif'],
                'jumlah_karyawan' => $item['jumlah_karyawan'],
                'jumlah_saldo' => $item['jumlah_saldo'],
            ];
        }, $hasil['template']);

        return ['berhasil' => true, 'res' => $res];
    }

    // baris saldo yang akan di-insert untuk generate [tahun], tanpa menulis apa pun ke database
    private function hitung_generate_medical($tahun, $by, $now, $nik_karyawan = null)
    {
        // tanggal untuk cek masa kerja dan gaji pokok: hari ini, atau 31 Des untuk tahun yang sudah lewat
        $tanggal_run = min(Carbon::today()->format('Y-m-d'), $tahun . '-12-31');
        $awal_tahun = $tahun . '-01-01';

        $index = TemplateMedicalModel::versi_tahun($tahun);
        $data = TemplateMedicalModel::data_karyawan($nik_karyawan, $tanggal_run);

        // saldo yang bisa bertabrakan dengan periode ini: belum expired per 1 Jan [tahun] dan mulai paling lambat 31 Des [tahun]
        $existing = SaldoMedicalModel::select('id', 'nik', 'kode_medical', 'id_keluarga', 'id_template_medical', 'amount', 'used', 'start_date', 'exp_date')
            ->where('exp_date', '>=', $awal_tahun)->where('start_date', '<=', $tahun . '-12-31')
            ->when(isset($nik_karyawan), function ($query) use ($nik_karyawan) {
                $query->where('nik', $nik_karyawan);
            })
            ->get();
        $existing_by_key = $existing->groupBy(function ($item) {
            return $item->nik . '|' . $item->kode_medical . '|' . $item->id_keluarga;
        })->all();

        // periode multi tahun yang masih berjalan per karyawan dan kode template, dari saldo yang sudah ada
        $versi_existing = TemplateMedicalModel::whereIn('id', $existing->pluck('id_template_medical')->filter()->unique()->values()->all())
            ->get(['id', 'kode', 'masa_berlaku_tahun'])->keyBy('id');
        $periode_berjalan = [];
        foreach ($existing as $saldo) {
            $versi = $versi_existing[$saldo->id_template_medical] ?? null;
            if (!isset($versi)) {
                continue;
            }
            $key = $saldo->nik . '|' . $versi->kode;
            if (!isset($periode_berjalan[$key]) || $saldo->exp_date > $periode_berjalan[$key]['akhir']) {
                $periode_berjalan[$key] = [
                    'mulai' => ((int)substr($saldo->exp_date, 0, 4) - $versi->masa_berlaku_tahun + 1) . '-01-01',
                    'akhir' => $saldo->exp_date,
                ];
            }
        }

        $rows = [];
        $skipped_existing_list = [];
        $skipped_invalid = [];
        $no_template = [];
        $template = [];

        foreach ($data['karyawan'] as $karyawan) {
            // key keyBy('nik') menjadi int karena NIK berupa angka, NIK diambil dari model supaya tetap string
            $nik = $karyawan->nik;
            $atribut = TemplateMedicalModel::atribut_karyawan($karyawan);
            $id_versi = TemplateMedicalModel::cocokkan_template($nik, $atribut, $index, $reason);
            if (!isset($id_versi)) {
                $no_template[] = ['nik' => $nik, 'reason' => $reason];
                continue;
            }
            $versi = $index['versi'][$id_versi];

            if (!isset($template[$id_versi])) {
                $template[$id_versi] = [
                    'id_template_medical' => $id_versi,
                    'kode_template' => $versi->kode,
                    'tanggal_efektif' => $versi->tanggal_efektif,
                    'jumlah_karyawan' => 0,
                    'jumlah_saldo' => 0,
                ];
            }
            $template[$id_versi]['jumlah_karyawan']++;

            // lanjutkan periode template yang masih berjalan, selain itu periode baru mulai 1 Jan [tahun]
            $periode = $periode_berjalan[$nik . '|' . $versi->kode] ?? [
                'mulai' => $awal_tahun,
                'akhir' => ($tahun + $versi->masa_berlaku_tahun - 1) . '-12-31',
            ];
            $saldo_baru = TemplateMedicalModel::saldo_karyawan($versi, $karyawan, $atribut, $data, $periode, $tanggal_run, $skipped_invalid);

            foreach ($saldo_baru as $row) {
                // idempoten: saldo orang dan tipe yang sama dengan periode yang bertabrakan tidak dibuat lagi
                $bentrok = null;
                foreach ($existing_by_key[$nik . '|' . $row['kode_medical'] . '|' . $row['id_keluarga']] ?? [] as $saldo) {
                    if ($saldo->start_date <= $row['exp_date'] && $saldo->exp_date >= $row['start_date']) {
                        $bentrok = $saldo;
                        break;
                    }
                }
                if (isset($bentrok)) {
                    $skipped_existing_list[] = [
                        'nik' => $nik,
                        'kode_medical' => $row['kode_medical'],
                        'id_keluarga' => $row['id_keluarga'],
                        'amount' => $bentrok->amount,
                        'used' => $bentrok->used,
                        'start_date' => $bentrok->start_date,
                        'exp_date' => $bentrok->exp_date,
                    ];
                    continue;
                }

                $rows[] = $row + [
                    'id_medical_plafon' => null,
                    'id_saldo_medical_sebelumnya' => null,
                    'sumber' => 'generate',
                    'plafon_proporsional' => 0,
                    'used' => 0,
                    'created_at' => $now,
                    'created_by' => $by,
                    'updated_at' => $now,
                    'updated_by' => $by,
                ];
                $template[$id_versi]['jumlah_saldo']++;
            }
        }

        $kode_template = [];
        foreach ($template as $id => $item) {
            $kode_template[$id] = $item['kode_template'];
        }

        return [
            'rows' => $rows,
            'skipped_existing_list' => $skipped_existing_list,
            'skipped_invalid' => $skipped_invalid,
            'no_template' => $no_template,
            'template' => array_values($template),
            'kode_template' => $kode_template,
        ];
    }

    // id medical: tahun/bulan/kode_format/nomor urut 6 digit, urutan per bulan dan per kode_format
    private function generate_id_medical($kode_format)
    {
        $prefix = Carbon::now()->format('Y/m') . '/' . $kode_format . '/';
        $last = TrnMedicalModel::where('id', 'LIKE', $prefix . '%')->orderByDesc('id')->lockForUpdate()->first();
        $urutan = isset($last) ? (int)substr($last->id, -6) + 1 : 1;

        return $prefix . str_pad($urutan, 6, '0', STR_PAD_LEFT);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Compat\BiodataModel;
use App\Models\MstDevelopmentTypeModel;
use App\Models\MstKompetensiModel;
use App\Models\TrnIdpModel;
use App\Models\TrnIdpTargetModel;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class IdpController extends BaseController
{
    private $tipe_idp_list = ['Management Associate', 'Staff < 2y LOS', 'High Potential', 'Tidak Dibatasi', 'Acting', 'Training'];

    private $periode_list = ['daily', 'weekly', 'monthly', 'adhoc'];

    // Allowed MIME type => file extension used when storing the upload.
    private $upload_allowed_type = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/webp' => 'webp',
        'image/apng' => 'apng',
        'image/avif' => 'avif',
        'image/gif' => 'gif',
        'image/svg+xml' => 'svg',
        'image/bmp' => 'bmp',
        'image/x-icon' => 'ico',
        'image/tiff' => 'tiff',
        'application/pdf' => 'pdf',
        'application/octet-stream' => 'bin',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    private $upload_max_size = 2 * 1024 * 1024;

    //### LOOKUP ####

    public function get_kompetensi_mentoring(Request $request)
    {
        $kompetensi = MstKompetensiModel::where('active', 1)
            ->orderBy('group_kompetensi')
            ->orderBy('nama')
            ->orderBy('urutan')
            ->get();

        $res['data'] = $kompetensi->map(function ($item) {
            return [
                'kode_kompetensi' => (string) $item->kode,
                'nama_kompetensi' => (string) $item->nama,
                'keterangan_kompetensi' => (string) $item->keterangan,
                'group_kompetensi' => (string) $item->group_kompetensi,
                'jenis_test' => (string) $item->jenis_test,
                'min_score' => '1',
                'max_score' => '10',
            ];
        });
        $res['message'] = 'Kompetensi retrieved successfully';

        return $this->jsonTrue($res);
    }

    public function get_development_type(Request $request)
    {
        $development_type = MstDevelopmentTypeModel::where('active', 1)->orderBy('nama')->get();

        $res['data'] = $development_type->map(function ($item) {
            return [
                'kode_development' => (string) $item->kode,
                'nama_development' => (string) $item->nama,
            ];
        });
        $res['message'] = 'Development type retrieved successfully';

        return $this->jsonTrue($res);
    }

    public function search_employee(Request $request)
    {
        $input = $request->all();

        $text = $input['text'] ?? '';

        if ($text === '') {
            $res['message'] = 'Text is required!';

            return $this->jsonFalse($res);
        }

        $employee = BiodataModel::with('riwayat_posisi.trn_posisi.posisi')
            ->where(function ($query) {
                $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00');
            })
            ->where(function ($query) use ($text) {
                $query->where('nik', 'like', "%$text%")->orWhere('nama', 'like', "%$text%");
            })
            ->orderBy('nama')
            ->get();

        $res['data'] = $employee->map(function ($item) {
            return [
                'nik' => (string) $item->nik,
                'nama_lengkap' => (string) $item->nama,
                'nama_jabatan' => (string) ($item->riwayat_posisi?->trn_posisi?->posisi?->nama ?? ''),
            ];
        });
        $res['message'] = "Employee by text '$text' retrieved successfully";

        return $this->jsonTrue($res);
    }

    //### LOOKUP ####

    //### IDP ####

    public function get_idp(Request $request)
    {
        $input = $request->all();

        $page = $input['page'] ?? '';
        $limit = max((int) ($input['limit'] ?? $this->defaultPerPagePagination), 1);
        $text = $input['text'] ?? '';
        $mentor = $input['mentor'] ?? '';
        $mentee = $input['mentee'] ?? '';
        $type = $input['type'] ?? '';
        $start_date = $input['start_date'] ?? '';
        $end_date = $input['end_date'] ?? '';

        $start_month = $this->to_month($start_date);
        $end_month = $this->to_month($end_date);
        if (($start_date !== '' && ! $start_month) || ($end_date !== '' && ! $end_month)) {
            $res['message'] = 'Start date and end date must use format Y-m or Y-m-d!';

            return $this->jsonFalse($res);
        }

        $builder = $this->idp_builder();

        if ($text !== '') {
            $builder->where(function ($query) use ($text) {
                $query->whereHrisHas('staff', function ($query) use ($text) {
                    $query->where('nama', 'like', "%$text%");
                })->orWhereHrisHas('leader', function ($query) use ($text) {
                    $query->where('nama', 'like', "%$text%");
                })->orWhere('tipe_idp', 'like', "%$text%");
            });
        }
        if ($mentor !== '') {
            $builder->whereHrisHas('leader', function ($query) use ($mentor) {
                $query->where('nama', 'like', "%$mentor%");
            });
        }
        if ($mentee !== '') {
            $builder->whereHrisHas('staff', function ($query) use ($mentee) {
                $query->where('nama', 'like', "%$mentee%");
            });
        }
        if ($type !== '') {
            $builder->where('tipe_idp', $type);
        }
        if ($start_month) {
            $builder->whereYear('tgl_mulai', $start_month->format('Y'))
                ->whereMonth('tgl_mulai', $start_month->format('m'));
        }
        if ($end_month) {
            $builder->whereYear('tgl_selesai', $end_month->format('Y'))
                ->whereMonth('tgl_selesai', $end_month->format('m'));
        }

        $total_data = (clone $builder)->count();

        $builder = $this->with_idp_detail($builder)->orderByDesc('trn_idp.id');
        if ($page !== '') {
            $builder->forPage((int) $page, $limit);
        }
        $idp = $builder->get();

        $res['total_data'] = $total_data;
        $res['total_pages'] = (int) ceil($total_data / $limit);
        $res['data'] = $idp->map(fn ($item) => $this->map_idp($item));
        $res['message'] = 'IDP retrieved successfully';

        return $this->jsonTrue($res);
    }

    public function get_idp_by_id(Request $request, $id)
    {
        $idp = $this->find_idp($id);

        if (! $idp) {
            $res['message'] = 'IDP not found';

            return $this->jsonFalse($res);
        }

        $res['data'] = $this->map_idp($idp);
        $res['message'] = 'IDP retrieved successfully';

        return $this->jsonTrue($res);
    }

    public function insert_idp(Request $request)
    {
        $input = $request->all();

        $header = $this->validate_idp_header($input);
        $targets = $this->validate_idp_targets($input, $header);

        $exists = TrnIdpModel::where($header)->whereNull('canceled_at')->exists();
        if ($exists) {
            $res['message'] = 'IDP already exists for this period!';

            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();

            $idp_id = $this->generate_idp_id();

            $model = new TrnIdpModel();
            $model->id = $idp_id;
            foreach ($header as $key => $value) {
                $model->{$key} = $value;
            }
            $model->created_at = $now;
            $model->updated_at = $now;
            $model->created_by = $nik;
            $model->updated_by = $nik;
            $model->save();

            foreach ($targets as $target) {
                $this->insert_idp_target($target, $idp_id, $nik, $now);
            }

            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();
            $res['message'] = 'Failed to create IDP. '.$th->getMessage();

            return $this->jsonFalse($res);
        }

        $res['data'] = $this->map_idp($this->find_idp($idp_id));
        $res['message'] = 'IDP created successfully';

        return $this->jsonTrue($res);
    }

    public function update_idp(Request $request, $id)
    {
        $input = $request->all();

        $model = TrnIdpModel::where('id', $id)->whereNull('canceled_at')->first();
        if (! $model) {
            $res['message'] = 'IDP not found';

            return $this->jsonFalse($res);
        }

        $header = $this->validate_idp_header($input);
        $targets = $this->validate_idp_targets($input, $header);

        $old_targets = TrnIdpTargetModel::withCount('idpActuals')->where('idp_id', $id)->get()->keyBy('id');
        $sent_ids = [];
        foreach ($targets as $target) {
            if ($target['id'] === '') {
                continue;
            }
            $old_target = $old_targets->get($target['id']);
            if (! $old_target) {
                $res['message'] = "IDP target {$target['id']} not found";

                return $this->jsonFalse($res);
            }
            if ($old_target->idp_actuals_count > 0 && ! $this->is_same_target($old_target, $target)) {
                $res['message'] = "Cannot update IDP target {$target['id']} that already has actual data";

                return $this->jsonFalse($res);
            }
            $sent_ids[] = $target['id'];
        }

        $deleted_ids = $old_targets->keys()->diff($sent_ids)->values();
        foreach ($deleted_ids as $deleted_id) {
            if ($old_targets->get($deleted_id)->idp_actuals_count > 0) {
                $res['message'] = "Cannot delete IDP target $deleted_id that already has actual data";

                return $this->jsonFalse($res);
            }
        }

        $nik = $this->getNik($request->bearerToken());
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();

            foreach ($header as $key => $value) {
                $model->{$key} = $value;
            }
            $model->updated_at = $now;
            $model->updated_by = $nik;
            $model->save();

            foreach ($targets as $target) {
                if ($target['id'] === '') {
                    $this->insert_idp_target($target, $id, $nik, $now);

                    continue;
                }

                $target_model = $old_targets->get($target['id']);
                foreach ($target as $key => $value) {
                    if ($key === 'id') {
                        continue;
                    }
                    $target_model->{$key} = $value;
                }
                unset($target_model->idp_actuals_count);
                $target_model->updated_at = $now;
                $target_model->updated_by = $nik;
                $target_model->save();
            }

            if ($deleted_ids->isNotEmpty()) {
                TrnIdpTargetModel::whereIn('id', $deleted_ids)->delete();
            }

            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();
            $res['message'] = 'Failed to update IDP. '.$th->getMessage();

            return $this->jsonFalse($res);
        }

        $res['data'] = $this->map_idp($this->find_idp($id));
        $res['message'] = 'IDP updated successfully';

        return $this->jsonTrue($res);
    }

    public function cancel_idp(Request $request, $id)
    {
        $input = $request->all();

        $cancel_reason = $input['cancel_reason'] ?? '';

        if ($cancel_reason === '') {
            $res['message'] = 'Cancel reason is required!';

            return $this->jsonFalse($res);
        }

        $model = TrnIdpModel::where('id', $id)->whereNull('canceled_at')->first();
        if (! $model) {
            $res['message'] = 'IDP not found';

            return $this->jsonFalse($res);
        }

        $nik = $this->getNik($request->bearerToken());

        $model->cancel_reason = $cancel_reason;
        $model->canceled_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->canceled_by = $nik;
        $model->save();

        $res['message'] = 'IDP canceled successfully';

        return $this->jsonTrue($res);
    }

    /** GET idp_file/{id}: the file of the IDP; with ?actual=<entry id>&n=<index> a file of that progress entry (made in mobile ESS). */
    public function idp_file(Request $request, $id)
    {
        $idp = $this->idp_builder()->where('trn_idp.id', $id)->first();
        $stored = $idp?->file_idp;
        if ($idp && $request->filled('actual')) {
            $stored = \App\Models\TrnIdpActualModel::where('id', $request->input('actual'))->whereHas('idpTarget', fn ($q) => $q->where('idp_id', $id))
                ->first()?->idpActualFiles->values()->get((int) $request->input('n'))?->file_path;
        }

        return $this->stored_file($stored);
    }

    public function upload_file_idp(Request $request, $id)
    {
        $input = $request->all();

        $file_idp_base64 = $input['file_idp_base64'] ?? '';

        if ($file_idp_base64 === '') {
            $res['message'] = 'File idp base64 is required!';

            return $this->jsonFalse($res);
        }

        $model = TrnIdpModel::where('id', $id)->whereNull('canceled_at')->first();
        if (! $model) {
            $res['message'] = 'IDP not found';

            return $this->jsonFalse($res);
        }

        $encoded_file = preg_replace('/^data:[^;]+;base64,/', '', $file_idp_base64);
        $decoded_file = base64_decode($encoded_file, true);
        if ($decoded_file === false) {
            $res['message'] = 'File idp base64 is not a valid base64 string!';

            return $this->jsonFalse($res);
        }
        if (strlen($decoded_file) > $this->upload_max_size) {
            $res['message'] = 'File size exceeds the 2MB limit!';

            return $this->jsonFalse($res);
        }

        $file_type = finfo_buffer(finfo_open(), $decoded_file, FILEINFO_MIME_TYPE);
        if (! isset($this->upload_allowed_type[$file_type])) {
            $res['message'] = "File format $file_type is not supported!";

            return $this->jsonFalse($res);
        }

        // Only the path relative to FILE_STORAGE_PATH is saved, so it does not depend on the machine that stored it.
        $dir = 'idp/'.Carbon::now()->format('Y').'/'.Carbon::now()->format('m').'/';
        if (! is_dir(\App\Support\FileStorage::path($dir))) {
            mkdir(\App\Support\FileStorage::path($dir), 0777, true);
        }
        $code = preg_replace('/[^a-zA-Z0-9_]+/', '_', "FILE$id");
        $time = (int) round(microtime(true) * 1000000);
        $file_path = $dir.$code.'_'.$time.'.'.$this->upload_allowed_type[$file_type];
        file_put_contents(\App\Support\FileStorage::path($file_path), $decoded_file);

        $nik = $this->getNik($request->bearerToken());

        $model->file_idp = $file_path;
        $model->updated_at = Carbon::now()->format('Y-m-d H:i:s');
        $model->updated_by = $nik;
        $model->save();

        $res['data'] = $file_path;
        $res['message'] = 'IDP file uploaded successfully';

        return $this->jsonTrue($res);
    }

    //### IDP ####

    //### IDP REPORT ####

    public function get_idp_report(Request $request)
    {
        $input = $request->all();

        $type = $input['type'] ?? '';
        $text = $input['text'] ?? '';
        $page = $input['page'] ?? '';

        $builder = $this->report_builder($type, $text)
            ->whereHas('idp', function ($query) {
                $query->whereNull('canceled_at');
            });

        return $this->report_response($builder, $page, 10);
    }

    public function get_idp_report_expired(Request $request)
    {
        $input = $request->all();

        $type = $input['type'] ?? '';
        $text = $input['text'] ?? '';
        $page = $input['page'] ?? '';
        $today = Carbon::now()->format('Y-m-d');

        $builder = $this->report_builder($type, $text)
            ->whereHas('idpActuals')
            ->whereHas('idp', function ($query) use ($today) {
                $query->whereNull('canceled_at')->whereDate('tgl_selesai', '<', $today);
            });

        return $this->report_response($builder, $page, 10);
    }

    public function get_idp_all(Request $request)
    {
        $input = $request->all();

        $text = $input['text'] ?? '';
        $limit = $input['limit'] ?? 10;
        $page = $input['page'] ?? '';
        $today = Carbon::now()->format('Y-m-d');

        $builder = $this->report_builder('', $text)
            ->whereHas('idp', function ($query) use ($today) {
                $query->whereNull('canceled_at')
                    ->whereDate('tgl_mulai', '<=', $today)
                    ->whereDate('tgl_selesai', '>=', $today);
            });

        return $this->report_response($builder, $page, (int) $limit);
    }

    //### IDP REPORT ####

    private function idp_builder()
    {
        return TrnIdpModel::whereNull('canceled_at')
            ->whereHrisHas('staff', function ($query) {
                $query->where(function ($query) {
                    $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00');
                });
            });
    }

    private function with_idp_detail($builder)
    {
        $reviewer = 'riwayat_posisi.trn_posisi.posisi';

        return $builder->withJobAtRegistration()->with([
            'biodata_create',
            'idpTargets' => function ($query) use ($reviewer) {
                $query->withJobAtRegistration()->with([
                    'kompetensi',
                    'developmentType',
                    'pic',
                    'idpActuals' => function ($query) use ($reviewer) {
                        $query->with([
                            'idpActualFiles',
                            'created_nik',
                            'idpActualReviews' => function ($query) use ($reviewer) {
                                $query->with("created_nik.$reviewer")->orderBy('created_at', 'desc');
                            },
                        ])->orderBy('actual_date');
                    },
                ]);
            },
        ]);
    }

    private function find_idp($id)
    {
        return $this->with_idp_detail($this->idp_builder())->where('trn_idp.id', $id)->first();
    }

    private function map_idp($idp)
    {
        return [
            'id' => (string) $idp->id,
            'nik_leader' => (string) $idp->nik_leader,
            'jabatan_leader' => (string) ($idp->leader_job->nama_jabatan ?? ''),
            'nama_leader' => (string) ($idp->leader_job->nama ?? ''),
            'nik_staff' => (string) $idp->nik_staff,
            'jabatan_staff' => (string) ($idp->staff_job->nama_jabatan ?? ''),
            'nama_staff' => (string) ($idp->staff_job->nama ?? ''),
            'tgl_mulai' => (string) $idp->tgl_mulai,
            'tgl_selesai' => (string) $idp->tgl_selesai,
            'tipe_idp' => (string) $idp->tipe_idp,
            'keterangan_idp' => (string) $idp->keterangan_idp,
            'file_idp' => (string) $idp->file_idp,
            'created_by_name' => (string) ($idp->biodata_create->nama ?? ''),
            'idp_targets' => $idp->idpTargets->map(fn ($item) => $this->map_idp_target($item)),
        ];
    }

    private function map_idp_target($target)
    {
        return [
            'id' => (string) $target->id,
            'kode_kompetensi' => (string) $target->kode_kompetensi,
            'nama_kompetensi' => (string) ($target->kompetensi->nama ?? ''),
            'group_kompetensi' => (string) ($target->kompetensi->group_kompetensi ?? ''),
            'target' => (string) $target->target,
            'quantity' => (int) $target->quantity,
            'uom' => (string) $target->uom,
            'due_date' => (string) $target->due_date,
            'kode_development' => (string) $target->kode_development,
            'nama_development' => (string) ($target->developmentType->nama ?? ''),
            'nik_pic' => (string) $target->nik_pic,
            'jabatan_pic' => (string) ($target->pic_job->nama_jabatan ?? ''),
            'nama_pic' => (string) ($target->pic->nama ?? ''),
            'keterangan_target' => (string) $target->keterangan_target,
            'periode' => (string) $target->periode,
            'allow_mentor' => $target->allow_mentor == 1,
            'allow_mentee' => $target->allow_mentee == 1,
            'allow_pic' => $target->allow_pic == 1,
            'nilai' => $this->target_nilai($target),
            'idp_actuals' => $target->idpActuals->map(fn ($item) => $this->map_idp_actual($item)),
        ];
    }

    private function map_idp_actual($actual)
    {
        return [
            'id' => (string) $actual->id,
            'actual_date' => (string) $actual->actual_date,
            'actual_value' => (int) $actual->actual_value,
            'keterangan_actual' => (string) $actual->keterangan_actual,
            'created_by_name' => (string) ($actual->created_nik->nama ?? ''),
            'file_actual' => $actual->idpActualFiles->pluck('file_path')->values(),
            'idp_actual_reviews' => $actual->idpActualReviews->map(function ($review) {
                return [
                    'id' => (string) $review->id,
                    'people_comment' => (string) $review->people_comment,
                    'review' => (string) $review->review,
                    'creator_name' => (string) ($review->created_nik->nama ?? ''),
                    'creator_job_title' => (string) ($review->created_nik?->riwayat_posisi?->trn_posisi?->posisi?->nama ?? ''),
                    'created_at' => (string) $review->created_at,
                ];
            }),
        ];
    }

    // Achievement of a target in percent: total actual_value / quantity * 100, capped at 100. Needs idpActuals loaded.
    private function target_nilai($target)
    {
        $quantity = (int) $target->quantity;
        if ($quantity <= 0) {
            return 0;
        }

        return round(min($target->idpActuals->sum('actual_value') / $quantity * 100, 100), 2);
    }

    private function validate_idp_header($input)
    {
        $nik_leader = $input['nik_leader'] ?? '';
        $nik_staff = $input['nik_staff'] ?? '';
        $tipe_idp = $input['tipe_idp'] ?? '';
        $tgl_mulai = $input['tgl_mulai'] ?? '';
        $tgl_selesai = $input['tgl_selesai'] ?? '';
        $keterangan_idp = $input['keterangan_idp'] ?? '';
        $idp_targets = $input['idp_targets'] ?? null;

        if ($nik_leader === '' || $nik_staff === '' || $tipe_idp === '' || $tgl_mulai === '' || $tgl_selesai === '') {
            $res['message'] = 'Nik leader, nik staff, tipe idp, tgl mulai, and tgl selesai is required!';

            return $this->jsonFalse($res);
        }
        if (! is_array($idp_targets)) {
            $res['message'] = 'Idp targets must be an array!';

            return $this->jsonFalse($res);
        }
        if (count($idp_targets) === 0) {
            $res['message'] = 'Add at least one development target!';

            return $this->jsonFalse($res);
        }
        if (! in_array($tipe_idp, $this->tipe_idp_list)) {
            $res['message'] = "Tipe idp must be one of: '".implode("', '", $this->tipe_idp_list)."'";

            return $this->jsonFalse($res);
        }
        if (! $this->is_valid_date($tgl_mulai) || ! $this->is_valid_date($tgl_selesai)) {
            $res['message'] = 'Tgl mulai and tgl selesai must use format Y-m-d!';

            return $this->jsonFalse($res);
        }
        if ($tgl_mulai > $tgl_selesai) {
            $res['message'] = 'Tgl mulai must be before tgl selesai!';

            return $this->jsonFalse($res);
        }
        // the mentor reviews the mentee's progress in mobile ESS My Task: one person cannot be both (as Talent Development, QA 11-12-2026)
        if ($nik_leader === $nik_staff) {
            $res['message'] = 'The mentee and the mentor must be different employees.';

            return $this->jsonFalse($res);
        }
        if (! $this->is_active_employee($nik_leader)) {
            $res['message'] = 'Nik leader not found';

            return $this->jsonFalse($res);
        }
        if (! $this->is_active_employee($nik_staff)) {
            $res['message'] = 'Nik staff not found';

            return $this->jsonFalse($res);
        }

        return [
            'nik_leader' => $nik_leader,
            'nik_staff' => $nik_staff,
            'tgl_mulai' => $tgl_mulai,
            'tgl_selesai' => $tgl_selesai,
            'tipe_idp' => $tipe_idp,
            'keterangan_idp' => $keterangan_idp === '' ? null : $keterangan_idp,
        ];
    }

    private function validate_idp_targets($input, $header)
    {
        $targets = [];

        foreach ($input['idp_targets'] as $index => $value) {
            $row = $index + 1;
            $value = (array) $value;

            $target = [
                'id' => (string) ($value['id'] ?? ''),
                'kode_kompetensi' => $value['kode_kompetensi'] ?? '',
                'target' => $value['target'] ?? '',
                'quantity' => $value['quantity'] ?? '',
                'uom' => $value['uom'] ?? '',
                'due_date' => $value['due_date'] ?? '',
                'kode_development' => $value['kode_development'] ?? '',
                'nik_pic' => $value['nik_pic'] ?? '',
                'keterangan_target' => $value['keterangan_target'] ?? '',
                'periode' => $value['periode'] ?? '',
                'allow_mentor' => $this->to_flag($value['allow_mentor'] ?? null),
                'allow_mentee' => $this->to_flag($value['allow_mentee'] ?? null),
                'allow_pic' => $this->to_flag($value['allow_pic'] ?? null),
            ];

            if ($target['kode_kompetensi'] === '' || $target['target'] === '' || $target['quantity'] === '' || $target['uom'] === ''
                || $target['due_date'] === '' || $target['kode_development'] === '' || $target['nik_pic'] === '' || $target['periode'] === '') {
                $res['message'] = "Target $row: kode kompetensi, target, quantity, uom, due date, kode development, nik pic, and periode is required!";

                return $this->jsonFalse($res);
            }
            if (! is_numeric($target['quantity']) || (int) $target['quantity'] <= 0) {
                $res['message'] = "Target $row: quantity must be greater than 0!";

                return $this->jsonFalse($res);
            }
            if (strlen($target['uom']) > 50) {
                $res['message'] = "Target $row: uom may not be greater than 50 characters!";

                return $this->jsonFalse($res);
            }
            if (! $this->is_valid_date($target['due_date'])) {
                $res['message'] = "Target $row: due date must use format Y-m-d!";

                return $this->jsonFalse($res);
            }
            if ($target['due_date'] < $header['tgl_mulai'] || $target['due_date'] > $header['tgl_selesai']) {
                $res['message'] = "Target $row: due date must be between {$header['tgl_mulai']} and {$header['tgl_selesai']}!";

                return $this->jsonFalse($res);
            }
            if (! in_array($target['periode'], $this->periode_list)) {
                $res['message'] = "Target $row: periode must be one of: '".implode("', '", $this->periode_list)."'";

                return $this->jsonFalse($res);
            }
            if ($target['allow_mentor'] === null || $target['allow_mentee'] === null || $target['allow_pic'] === null) {
                $res['message'] = "Target $row: allow mentor, allow mentee, and allow pic must be 0 or 1!";

                return $this->jsonFalse($res);
            }
            if (! MstKompetensiModel::where('kode', $target['kode_kompetensi'])->exists()) {
                $res['message'] = "Target $row: kompetensi not found";

                return $this->jsonFalse($res);
            }
            if (! MstDevelopmentTypeModel::where('kode', $target['kode_development'])->exists()) {
                $res['message'] = "Target $row: development type not found";

                return $this->jsonFalse($res);
            }
            if (! $this->is_active_employee($target['nik_pic'])) {
                $res['message'] = "Target $row: nik pic not found";

                return $this->jsonFalse($res);
            }

            $target['quantity'] = (int) $target['quantity'];
            $target['keterangan_target'] = $target['keterangan_target'] === '' ? null : $target['keterangan_target'];
            $targets[] = $target;
        }

        return $targets;
    }

    private function insert_idp_target($target, $idp_id, $nik, $now)
    {
        $model = new TrnIdpTargetModel();
        foreach ($target as $key => $value) {
            $model->{$key} = $value;
        }
        $model->id = (string) Str::uuid();
        $model->idp_id = $idp_id;
        $model->created_at = $now;
        $model->updated_at = $now;
        $model->created_by = $nik;
        $model->updated_by = $nik;
        $model->save();
    }

    // A target that already has actual data may only change its PIC.
    private function is_same_target($old_target, $target)
    {
        $fields = ['kode_kompetensi', 'target', 'quantity', 'uom', 'due_date', 'kode_development', 'keterangan_target', 'periode', 'allow_mentor', 'allow_mentee', 'allow_pic'];

        foreach ($fields as $field) {
            if ((string) $old_target->{$field} !== (string) $target[$field]) {
                return false;
            }
        }

        return true;
    }

    private function generate_idp_id()
    {
        $prefix = 'IDP'.Carbon::now()->format('Ym');

        $last_id = TrnIdpModel::where('id', 'like', "$prefix%")->orderBy('id', 'desc')->value('id');
        $number = $last_id ? ((int) substr($last_id, strlen($prefix))) + 1 : 1;

        if ($number > 999) {
            throw new Exception('IDP number for this month has reached the limit (999)');
        }

        return $prefix.str_pad($number, 3, '0', STR_PAD_LEFT);
    }

    private function report_builder($type, $text)
    {
        $builder = TrnIdpTargetModel::with(['idpActuals', 'idp.leader', 'idp.staff']);

        if ($type !== '') {
            $builder->where('periode', $type);
        }
        if ($text !== '') {
            $names = array_map('trim', explode('&', $text));
            $name_filter = function ($query) use ($names) {
                $query->where(function ($query) use ($names) {
                    foreach ($names as $name) {
                        $query->orWhere('nama', 'like', "%$name%");
                    }
                });
            };
            $builder->whereHas('idp', function ($query) use ($name_filter) {
                $query->where(function ($query) use ($name_filter) {
                    $query->whereHrisHas('leader', $name_filter)->orWhereHrisHas('staff', $name_filter);
                });
            });
        }

        return $builder->orderBy(
            TrnIdpModel::select('nik_leader')->whereColumn('trn_idp.id', 'trn_idp_target.idp_id')
        );
    }

    // Pagination keys (perPage always 10, "tota_data") are kept exactly as the old talent acquisition API.
    private function report_response($builder, $page, $limit)
    {
        if ($page !== '') {
            $paginator = $builder->paginate(max($limit, 1), ['*'], 'page', (int) $page);
            $idp_target = collect($paginator->items());
            $res['perPage'] = 10;
            $res['currentPage'] = (int) $page;
            $res['tota_data'] = $paginator->total();
            $res['total_page'] = $paginator->lastPage();
        } else {
            $idp_target = $builder->get();
        }

        $res['data'] = $idp_target->map(function ($item) {
            return [
                'id' => (string) $item->id,
                'nama_leader' => (string) ($item->idp->leader->nama ?? ''),
                'nama_staff' => (string) ($item->idp->staff->nama ?? ''),
                'type' => (string) $item->periode,
                'target' => (string) $item->target,
                'actual' => $item->idpActuals->pluck('actual_date')->unique()->values(),
            ];
        });
        $res['message'] = 'IDP report retrieved successfully';

        return $this->jsonTrue($res);
    }

    private function is_active_employee($nik)
    {
        return BiodataModel::where('nik', $nik)
            ->where(function ($query) {
                $query->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00');
            })
            ->exists();
    }

    private function is_valid_date($date)
    {
        $parsed = date_create_from_format('Y-m-d', (string) $date);

        return $parsed && $parsed->format('Y-m-d') === $date;
    }

    // Month filter: accepts Y-m or Y-m-d, returns null when empty or invalid.
    private function to_month($date)
    {
        if ($this->is_valid_date($date)) {
            return Carbon::createFromFormat('Y-m-d', $date);
        }

        $parsed = date_create_from_format('!Y-m', (string) $date);
        if ($parsed && $parsed->format('Y-m') === $date) {
            return Carbon::instance($parsed);
        }

        return null;
    }

    private function to_flag($value)
    {
        if (in_array($value, [true, 1, '1', 'true'], true)) {
            return 1;
        }
        if (in_array($value, [false, 0, '0', 'false'], true)) {
            return 0;
        }

        return null;
    }
}

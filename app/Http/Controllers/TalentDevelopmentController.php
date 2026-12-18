<?php

namespace App\Http\Controllers;

use App\Models\Compat\BiodataModel;
use App\Models\TrnTalentDevelopmentModel;
use App\Models\TrnTalentDevelopmentTargetModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Talent Development (the user, 10-12-2026: a feature of its own, not the IDP): the programs of the tables
 * talent_development.trn_talent_development{,_target,_actual,_actual_file,_actual_review}. HRIS makes the program
 * (leader, staff, description, targets) as the old Talent Acquisition app did (api-talent-acquisition
 * TalentDevelopmentController); the progress, photos and reviews are made in mobile ESS (My Task, api-ess).
 * Differences from the old app: the people are NIKs (nik_leader / nik_staff, the columns of talent_development),
 * no rating (the user: "tidak perlu penilaian dulu"), and a target can be added or removed while it has no entry.
 */
class TalentDevelopmentController extends BaseController
{
    private const PERIODS = ['daily', 'weekly', 'monthly', 'yearly'];

    private const MAX_TARGETS = 50;

    /** GET talent_development_file/{id}?actual=<entry id>&n=<index>: a photo of a progress entry, made in mobile ESS. */
    public function file(Request $request, $id)
    {
        $actual = \App\Models\TrnTalentDevelopmentActualModel::where('id', (string) $request->query('actual', ''))
            ->whereHas('tdTarget', fn ($q) => $q->where('talent_development_id', $id))->first();

        return $this->stored_file($actual?->tdActualFiles->values()->get((int) $request->query('n'))?->file_path);
    }

    // GET talent_development?page&limit&text&status=active|canceled|all
    public function index(Request $request)
    {
        $page = max((int) $request->query('page', 1), 1);
        $limit = min(max((int) $request->query('limit', $this->defaultPerPagePagination), 1), 100);
        $text = trim((string) $request->query('text', ''));
        $status = (string) $request->query('status', 'active');

        $builder = TrnTalentDevelopmentModel::query();
        if ($status === 'canceled') {
            $builder->whereNotNull('canceled_at');
        } elseif ($status !== 'all') {
            $builder->whereNull('canceled_at');
        }
        if ($text !== '') {
            $builder->where(function ($query) use ($text) {
                $query->where('trn_talent_development.id', 'like', "%$text%")
                    ->orWhere('trn_talent_development.nik_staff', 'like', "%$text%")
                    ->orWhere('trn_talent_development.nik_leader', 'like', "%$text%")
                    ->orWhereHrisHas('staff', fn ($q) => $q->where('nama', 'like', "%$text%"))
                    ->orWhereHrisHas('leader', fn ($q) => $q->where('nama', 'like', "%$text%"));
            });
        }

        $total = (clone $builder)->count();
        $rows = $this->with_detail($builder)
            ->orderByDesc('trn_talent_development.created_at')->orderByDesc('trn_talent_development.id')
            ->forPage($page, $limit)->get();

        $res['total_data'] = $total;
        $res['total_pages'] = (int) ceil($total / $limit);
        $res['page'] = $page;
        $res['data'] = $rows->map(fn ($td) => $this->map_td($td, false));
        $res['message'] = 'Talent development retrieved successfully';

        return $this->jsonTrue($res);
    }

    // GET talent_development/{id}: the program with its targets, entries, photos and reviews
    public function show($id)
    {
        $td = $this->find($id);
        if (! $td) {
            return $this->jsonFalse('Talent development not found', 404);
        }

        $res['data'] = $this->map_td($td, true);
        $res['message'] = 'Talent development retrieved successfully';

        return $this->jsonTrue($res);
    }

    // POST talent_development {nik_leader, nik_staff, deskripsi, talent_development_targets: [{target, deskripsi, periode, due_date}]}
    public function store(Request $request)
    {
        $input = $request->all();
        $header = $this->check_header($input);
        $targets = $this->check_targets($input);
        $nik = $this->getNik($request->bearerToken()) ?: null;
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();
            $id = $this->new_id();
            $td = new TrnTalentDevelopmentModel;
            $td->id = $id;
            foreach ($header as $k => $v) {
                $td->{$k} = $v;
            }
            $td->created_at = $now;
            $td->updated_at = $now;
            $td->created_by = $this->biodata_nik($nik);
            $td->updated_by = $td->created_by;
            $td->save();
            foreach (array_values($targets) as $i => $t) {
                $this->insert_target($id, $i + 1, $t, $td->created_by, $now);
            }
            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();

            return $this->jsonFalse('Failed to save the talent development. '.$th->getMessage());
        }

        $res['data'] = $this->map_td($this->find($id), true);
        $res['message'] = 'Talent development saved';

        return $this->jsonTrue($res);
    }

    // PUT talent_development/{id}: same body; a target with an entry from mobile ESS cannot be changed or removed
    public function update(Request $request, $id)
    {
        $td = $this->find($id);
        if (! $td) {
            return $this->jsonFalse('Talent development not found', 404);
        }
        if ($td->canceled_at) {
            return $this->jsonFalse('A canceled talent development cannot be changed');
        }

        $input = $request->all();
        $header = $this->check_header($input);
        $targets = $this->check_targets($input);
        $old = $td->tdTargets->keyBy(fn ($t) => (string) $t->id);
        $used = $old->filter(fn ($t) => $t->tdActuals->isNotEmpty());

        if ($used->isNotEmpty() && $header['nik_staff'] !== (string) $td->nik_staff) {
            return $this->jsonFalse('The staff cannot be changed: the staff already logged progress in mobile ESS');
        }
        $sent = collect($targets)->pluck('id')->filter()->map(fn ($v) => (string) $v);
        foreach ($sent as $tid) {
            if (! $old->has($tid)) {
                return $this->jsonFalse("Target $tid is not part of this talent development");
            }
        }
        foreach ($used as $tid => $t) {
            if (! $sent->contains($tid)) {
                return $this->jsonFalse('Target "'.$t->target.'" already has progress from mobile ESS and cannot be removed');
            }
        }
        foreach ($targets as $t) {
            $o = $t['id'] !== '' ? $used->get($t['id']) : null;
            if ($o && ! $this->same_target($o, $t)) {
                return $this->jsonFalse('Target "'.$o->target.'" already has progress from mobile ESS and cannot be changed');
            }
        }

        $nik = $this->biodata_nik($this->getNik($request->bearerToken()) ?: null);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();
            foreach ($header as $k => $v) {
                $td->{$k} = $v;
            }
            $td->updated_at = $now;
            $td->updated_by = $nik;
            unset($td->leader_job, $td->staff_job);
            $td->save();

            $keep = $sent->all();
            foreach ($old as $tid => $t) {
                if (! in_array($tid, $keep, true)) {
                    TrnTalentDevelopmentTargetModel::where('id', $tid)->delete();
                }
            }
            $seq = $old->keys()->map(fn ($k) => (int) substr($k, strrpos($k, '-') + 1))->max() ?? 0;
            foreach ($targets as $t) {
                if ($t['id'] === '') {
                    $this->insert_target($td->id, ++$seq, $t, $nik, $now);

                    continue;
                }
                $o = $old->get($t['id']);
                if ($this->same_target($o, $t)) {
                    continue;
                }
                TrnTalentDevelopmentTargetModel::where('id', $t['id'])->update([
                    'target' => $t['target'], 'deskripsi' => $t['deskripsi'], 'periode' => $t['periode'], 'due_date' => $t['due_date'],
                    'updated_at' => $now, 'updated_by' => $nik,
                ]);
            }
            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();

            return $this->jsonFalse('Failed to save the talent development. '.$th->getMessage());
        }

        $res['data'] = $this->map_td($this->find($td->id), true);
        $res['message'] = 'Talent development saved';

        return $this->jsonTrue($res);
    }

    // PUT cancel_talent_development/{id} {cancel_reason}
    public function cancel(Request $request, $id)
    {
        $td = TrnTalentDevelopmentModel::find($id);
        if (! $td) {
            return $this->jsonFalse('Talent development not found', 404);
        }
        if ($td->canceled_at) {
            return $this->jsonFalse('This talent development is already canceled');
        }
        $reason = trim((string) $request->input('cancel_reason', ''));
        if ($reason === '') {
            return $this->jsonFalse('Cancel reason is required');
        }
        if (mb_strlen($reason) > 1000) {
            return $this->jsonFalse('Cancel reason may not be longer than 1000 characters');
        }

        $td->canceled_reason = $reason;
        $td->canceled_at = Carbon::now()->format('Y-m-d H:i:s');
        $td->canceled_by = $this->biodata_nik($this->getNik($request->bearerToken()) ?: null);
        $td->save();

        return $this->jsonTrue('Talent development canceled');
    }

    private function with_detail($builder)
    {
        return $builder->withJobAtRegistration()->with([
            'biodata_create', 'biodata_cancel',
            'tdTargets' => fn ($q) => $q->orderBy('created_at')->orderBy('id')->with([
                'tdActuals' => fn ($q) => $q->orderByDesc('actual_date')->orderByDesc('created_at')->with([
                    'tdActualFiles', 'created_nik',
                    'tdActualReviews' => fn ($q) => $q->with('created_nik')->orderByDesc('created_at'),
                ]),
            ]),
        ]);
    }

    private function find($id)
    {
        return $this->with_detail(TrnTalentDevelopmentModel::query())->where('trn_talent_development.id', $id)->first();
    }

    private function map_td($td, bool $detail): array
    {
        $targets = $td->tdTargets;
        $actuals = $targets->flatMap(fn ($t) => $t->tdActuals);
        $row = [
            'id' => (string) $td->id,
            'nik_leader' => (string) $td->nik_leader,
            'nama_leader' => (string) ($td->leader_job->nama ?? ''),
            'jabatan_leader' => (string) ($td->leader_job->nama_jabatan ?? ''),
            'nik_staff' => (string) $td->nik_staff,
            'nama_staff' => (string) ($td->staff_job->nama ?? ''),
            'jabatan_staff' => (string) ($td->staff_job->nama_jabatan ?? ''),
            'deskripsi' => (string) $td->deskripsi,
            'created_at' => (string) $td->created_at,
            'created_by_name' => (string) ($td->biodata_create->nama ?? ''),
            'cancel' => $td->canceled_at !== null,
            'canceled_reason' => (string) $td->canceled_reason,
            'canceled_at' => (string) $td->canceled_at,
            'canceled_by_name' => (string) ($td->biodata_cancel->nama ?? ''),
            'targets_count' => $targets->count(),
            'actuals_count' => $actuals->count(),
            'last_actual_date' => (string) ($actuals->max('actual_date') ?? ''),
            'periods' => $targets->pluck('periode')->unique()->values(),
        ];
        $row['talent_development_targets'] = $targets->map(fn ($t) => [
            'id' => (string) $t->id,
            'target' => (string) $t->target,
            'deskripsi' => (string) $t->deskripsi,
            'periode' => (string) $t->periode,
            'due_date' => (string) $t->due_date,
            'actuals_count' => $t->tdActuals->count(),
            'last_actual_date' => (string) ($t->tdActuals->max('actual_date') ?? ''),
        ] + ($detail ? ['talent_development_actuals' => $t->tdActuals->map(fn ($a) => [
            'id' => (string) $a->id,
            'actual_date' => (string) $a->actual_date,
            'deskripsi' => (string) $a->deskripsi,
            'created_by_name' => (string) ($a->created_nik->nama ?? ''),
            'created_at' => (string) $a->created_at,
            'files_count' => $a->tdActualFiles->count(),
            'talent_development_actual_reviews' => $a->tdActualReviews->map(fn ($r) => [
                'id' => (string) $r->id,
                'review' => (string) $r->review,
                'people_comment' => (string) $r->people_comment,
                'creator_name' => (string) ($r->created_nik->nama ?? ''),
                'created_at' => (string) $r->created_at,
            ])->values(),
        ])->values()] : []))->values();

        return $row;
    }

    private function check_header(array $input): array
    {
        $leader = trim((string) ($input['nik_leader'] ?? ''));
        $staff = trim((string) ($input['nik_staff'] ?? ''));
        $desc = trim((string) ($input['deskripsi'] ?? ''));

        if ($leader === '' || $staff === '') {
            $this->jsonFalse('Leader and staff are required');
        }
        if ($leader === $staff) {
            $this->jsonFalse('Leader and staff must be different employees');
        }
        if (! $this->is_active_employee($leader)) {
            $this->jsonFalse('Leader is not an active employee');
        }
        if (! $this->is_active_employee($staff)) {
            $this->jsonFalse('Staff is not an active employee');
        }
        if ($desc === '') {
            $this->jsonFalse('Description is required');
        }
        if (mb_strlen($desc) > 5000) {
            $this->jsonFalse('Description may not be longer than 5000 characters');
        }

        return ['nik_leader' => $leader, 'nik_staff' => $staff, 'deskripsi' => $desc];
    }

    private function check_targets(array $input): array
    {
        $list = $input['talent_development_targets'] ?? null;
        if (! is_array($list) || count($list) === 0) {
            $this->jsonFalse('Add at least one target');
        }
        if (count($list) > self::MAX_TARGETS) {
            $this->jsonFalse('At most '.self::MAX_TARGETS.' targets');
        }

        $out = [];
        foreach (array_values($list) as $i => $t) {
            $n = $i + 1;
            if (! is_array($t)) {
                $this->jsonFalse("Target $n is not valid");
            }
            $target = trim((string) ($t['target'] ?? ''));
            $periode = (string) ($t['periode'] ?? '');
            $due = (string) ($t['due_date'] ?? '');
            $desc = trim((string) ($t['deskripsi'] ?? ''));
            if ($target === '') {
                $this->jsonFalse("Target $n: target is required");
            }
            if (mb_strlen($target) > 100) {
                $this->jsonFalse("Target $n: target may not be longer than 100 characters");
            }
            if (! in_array($periode, self::PERIODS, true)) {
                $this->jsonFalse("Target $n: periode must be one of ".implode(', ', self::PERIODS));
            }
            $date = date_create_from_format('!Y-m-d', $due);
            if (! $date || $date->format('Y-m-d') !== $due) {
                $this->jsonFalse("Target $n: due date must use format Y-m-d");
            }
            if (mb_strlen($desc) > 5000) {
                $this->jsonFalse("Target $n: description may not be longer than 5000 characters");
            }
            $out[] = ['id' => (string) ($t['id'] ?? ''), 'target' => $target, 'deskripsi' => $desc === '' ? null : $desc, 'periode' => $periode, 'due_date' => $due];
        }

        return $out;
    }

    private function same_target($old, array $t): bool
    {
        return (string) $old->target === $t['target'] && (string) $old->deskripsi === (string) $t['deskripsi']
            && (string) $old->periode === $t['periode'] && substr((string) $old->due_date, 0, 10) === $t['due_date'];
    }

    private function insert_target(string $tdId, int $seq, array $t, ?string $nik, string $now): void
    {
        $m = new TrnTalentDevelopmentTargetModel;
        $m->id = $tdId.'-'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
        $m->talent_development_id = $tdId;
        $m->target = $t['target'];
        $m->deskripsi = $t['deskripsi'];
        $m->periode = $t['periode'];
        $m->due_date = $t['due_date'];
        $m->created_at = $now;
        $m->updated_at = $now;
        $m->created_by = $nik;
        $m->updated_by = $nik;
        $m->save();
    }

    // TD + yyyymm + 4 digits = 12 characters (varchar(12)); the target ids are {id}-nn (varchar(19))
    private function new_id(): string
    {
        $prefix = 'TD'.Carbon::now()->format('Ym');
        $last = TrnTalentDevelopmentModel::where('id', 'like', "$prefix%")->lockForUpdate()->orderByDesc('id')->value('id');
        $n = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;
        if ($n > 9999) {
            throw new \RuntimeException('The talent development number of this month has reached the limit (9999)');
        }

        return $prefix.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    // created_by / updated_by / canceled_by refer to mst_biodata: a HRIS user without an employee record leaves them empty
    private function biodata_nik(?string $nik): ?string
    {
        return $nik && BiodataModel::where('nik', $nik)->exists() ? $nik : null;
    }

    private function is_active_employee(string $nik): bool
    {
        return BiodataModel::where('nik', $nik)
            ->where(fn ($q) => $q->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00'))
            ->exists();
    }
}

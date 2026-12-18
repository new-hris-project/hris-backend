<?php

namespace App\Http\Controllers;

use App\Services\Hris\EssOnBehalf;
use App\Services\HRISEmailService;
use App\Support\AfterResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mobil Pool (the user, 18-12-2026): the company cars of a location (master, menu Mobil Pool) and the requests of employees,
 * from a business trip or from the menu Mobil Pool of mobile ESS (api-ess MobilPoolService), which Office Management processes
 * (picks the cars, one description each) or rejects (menu Mobil Pool Request).
 *
 * - GET/POST/PUT/DELETE ess_mobil_pool: the master (shape of the other Business Trip masters)
 * - GET   mobil_pool_request?status=&kode_lokasi=&date_from=&date_to=&text=&id_dinas=&page=&limit=
 * - GET   mobil_pool_request_cars?id=: the active cars of the request's location, with the request each one is already used for
 * - PATCH mobil_pool_request_approve {id, units: [{kode_mobil, deskripsi}]} at least 1, at most jumlah_mobil
 * - PATCH mobil_pool_request_reject {id, alasan}
 *
 * The status: a request of a trip that is canceled or rejected is canceled (read, never written: the trip services are shared with
 * api-ess). A request of a trip reaches OM only once the superior approved the trip. Keep the rules the same as api-ess.
 */
class MobilPoolController extends BaseController
{
    private const STATUS_SQL = "CASE WHEN p.status IN ('pending','approved') AND d.id IS NOT NULL AND (d.canceled_at IS NOT NULL OR d.rejected_at IS NOT NULL) THEN 'canceled' ELSE p.status END";

    private function trn()
    {
        return DB::connection('ess_transaction');
    }

    private function cars()
    {
        return DB::connection('ess_master')->table('mst_mobil_pool');
    }

    /* ---------- master ---------- */

    public function master_list(Request $request)
    {
        $q = $this->cars();
        if (($t = trim((string) $request->input('text', ''))) !== '') {
            // the location is searched by its code and its HRIS name too (the list shows both)
            $loc = array_keys(array_filter($this->location_names($this->cars()->distinct()->pluck('kode_lokasi')->all()),
                fn ($n, $k) => mb_stripos((string) $n, $t) !== false || mb_stripos((string) $k, $t) !== false, ARRAY_FILTER_USE_BOTH));
            $q->where(fn ($w) => $w->where('kode', 'like', "%$t%")->orWhere('tipe_kendaraan', 'like', "%$t%")->orWhere('plat_nomor', 'like', "%$t%")
                ->orWhereIn('kode_lokasi', $loc));
        }
        if ($request->filled('active')) {
            $q->where('active', (int) $request->input('active'));
        }
        if ($request->filled('kode_lokasi')) {
            $q->where('kode_lokasi', $request->input('kode_lokasi'));
        }
        $p = $q->orderBy('kode_lokasi')->orderBy('tipe_kendaraan')->orderBy('plat_nomor')->paginate(min(max((int) $request->input('limit', 10), 1), 500));
        $names = $this->location_names(collect($p->items())->pluck('kode_lokasi')->all());
        $rows = array_map(fn ($r) => (array) $r + ['nama_lokasi' => $names[$r->kode_lokasi] ?? null], $p->items());

        return $this->jsonTrue(['total_page' => $p->lastPage(), 'current_page' => $p->currentPage(), 'total' => $p->total(), 'data' => $rows]);
    }

    public function master_insert(Request $request)
    {
        return $this->master_save($request, false);
    }

    public function master_update(Request $request)
    {
        return $this->master_save($request, true);
    }

    private function master_save(Request $request, bool $edit)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $v = ['kode' => trim((string) $request->input('kode')), 'tipe_kendaraan' => trim((string) $request->input('tipe_kendaraan')),
            'plat_nomor' => strtoupper(preg_replace('/\s+/', ' ', trim((string) $request->input('plat_nomor')))), 'kode_lokasi' => trim((string) $request->input('kode_lokasi')),
            'active' => $request->input('active', 1) ? 1 : 0];
        if ($v['kode'] === '' || mb_strlen($v['kode']) > 10 || ! preg_match('/^[A-Za-z0-9._-]+$/', $v['kode'])) {
            return $this->jsonFalse('Kode is required: at most 10 letters, numbers, - _ .');
        }
        if ($v['tipe_kendaraan'] === '' || mb_strlen($v['tipe_kendaraan']) > 100) {
            return $this->jsonFalse('Vehicle Type is required (at most 100 characters)');
        }
        if ($v['plat_nomor'] === '' || mb_strlen($v['plat_nomor']) > 20) {
            return $this->jsonFalse('Plate Number is required (at most 20 characters)');
        }
        if ($v['kode_lokasi'] === '' || ! DB::connection('hris')->table('master_records')->where('collection', '/lokasi')->where('record_key', $v['kode_lokasi'])->exists()) {
            return $this->jsonFalse('Please select a Location from the HRIS location master');
        }
        $old = $this->cars()->where('kode', $v['kode'])->first();
        if ($edit ? ! $old : (bool) $old) {
            return $this->jsonFalse($edit ? 'This car is not found' : 'Kode '.$v['kode'].' is already used');
        }
        if ($this->cars()->where('plat_nomor', $v['plat_nomor'])->where('kode', '<>', $v['kode'])->exists()) {
            return $this->jsonFalse('Plate Number '.$v['plat_nomor'].' is already used by another car');
        }
        // a car promised to a coming request keeps its location and stays active until that request is moved to another car
        if ($edit && ($v['kode_lokasi'] !== $old->kode_lokasi || ! $v['active']) && ($use = $this->coming_use($v['kode']))) {
            return $this->jsonFalse('This car is used by Mobil Pool request #'.$use->id.' on '.Carbon::parse($use->tanggal)->format('d-m-Y')
                .'. Its location cannot change and it cannot be set inactive until that request is over or canceled.');
        }
        $now = Carbon::now()->format('Y-m-d H:i:s');
        if ($edit) {
            $this->cars()->where('kode', $v['kode'])->update($v + ['updated_at' => $now, 'updated_by' => $nik]);
        } else {
            $this->cars()->insert($v + ['created_at' => $now, 'updated_at' => $now, 'created_by' => $nik, 'updated_by' => $nik]);
        }

        return $this->jsonTrue('Data saved successfully');
    }

    public function master_delete(Request $request)
    {
        $kode = trim((string) $request->input('kode'));
        if (! $this->cars()->where('kode', $kode)->exists()) {
            return $this->jsonFalse('This car is not found');
        }
        // a car that was ever lent stays in the history: it can only be set inactive
        if ($this->trn()->table('trn_mobil_pool_unit')->where('kode_mobil', $kode)->exists()) {
            return $this->jsonFalse('This car was already used by a Mobil Pool request and cannot be deleted. Set it to Inactive instead.');
        }
        $this->cars()->where('kode', $kode)->delete();

        return $this->jsonTrue('Data deleted successfully');
    }

    /* ---------- requests (Office Management) ---------- */

    public function list(Request $request)
    {
        $q = $this->query();
        if ($request->filled('kode_lokasi')) {
            $q->where('p.kode_lokasi', $request->input('kode_lokasi'));
        }
        if ($request->filled('id_dinas')) {
            $q->where('p.id_dinas', $request->input('id_dinas'));
        }
        if (preg_match('/^\d{4}-\d\d-\d\d$/', (string) $request->input('date_from'))) {
            $q->where('p.tanggal', '>=', $request->input('date_from'));
        }
        if (preg_match('/^\d{4}-\d\d-\d\d$/', (string) $request->input('date_to'))) {
            $q->where('p.tanggal', '<=', $request->input('date_to'));
        }
        if (($t = trim((string) $request->input('text', ''))) !== '') {
            $niks = DB::connection('hris')->table('employees')->where('full_name', 'like', "%$t%")->limit(500)->pluck('employee_no')->all();
            $q->where(fn ($w) => $w->where('p.tujuan', 'like', "%$t%")->orWhere('p.nik', 'like', "%$t%")->orWhere('p.id_dinas', 'like', "%$t%")->orWhereIn('p.nik', $niks));
        }
        // the numbers on the status tabs follow the other filters (location, dates, search), so a tab never promises rows it does not show
        $counts = (clone $q)->selectRaw(self::STATUS_SQL.' as s, COUNT(*) as n')->groupBy('s')->pluck('n', 's')->all();
        if (in_array($s = $request->input('status'), ['pending', 'approved', 'rejected', 'canceled'], true)) {
            $q->whereRaw(self::STATUS_SQL.' = ?', [$s]);
        }
        $p = $q->orderByRaw("CASE WHEN ".self::STATUS_SQL." = 'pending' THEN 0 ELSE 1 END")->orderBy('p.tanggal')->orderBy('p.jam_mulai')->orderByDesc('p.id')
            ->paginate(min(max((int) $request->input('limit', 25), 1), 200));

        return $this->jsonTrue(['total_page' => $p->lastPage(), 'current_page' => $p->currentPage(), 'total' => $p->total(),
            'counts' => ['pending' => (int) ($counts['pending'] ?? 0), 'approved' => (int) ($counts['approved'] ?? 0), 'rejected' => (int) ($counts['rejected'] ?? 0), 'canceled' => (int) ($counts['canceled'] ?? 0)],
            'locations' => $this->pool_locations(), 'data' => $this->present($p->items())]);
    }

    public function cars_for(Request $request)
    {
        $p = $this->find((int) $request->input('id'));
        if ($p === null) {
            return $this->jsonFalse('This Mobil Pool request is not found', 404);
        }
        $cars = $this->cars()->where('kode_lokasi', $p->kode_lokasi)->where(fn ($w) => $w->where('active', 1)
            ->orWhereIn('kode', $this->trn()->table('trn_mobil_pool_unit')->where('id_mobil_pool', $p->id)->pluck('kode_mobil')->all()))
            ->orderBy('tipe_kendaraan')->orderBy('plat_nomor')->get();
        $busy = $this->busy($p, $cars->pluck('kode')->all());

        return $this->jsonTrue(['data' => $cars->map(fn ($c) => ['kode' => $c->kode, 'tipe_kendaraan' => $c->tipe_kendaraan, 'plat_nomor' => $c->plat_nomor,
            'active' => (int) $c->active, 'busy' => $busy[$c->kode] ?? null])->values()->all()]);
    }

    public function approve(Request $request)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $id = (int) $request->input('id');
        $units = collect((array) $request->input('units', []))->map(fn ($u) => ['kode_mobil' => trim((string) ($u['kode_mobil'] ?? '')),
            'deskripsi' => trim((string) ($u['deskripsi'] ?? ''))])->filter(fn ($u) => $u['kode_mobil'] !== '')->values();
        $db = $this->trn();
        $db->beginTransaction();
        try {
            // the requests of that day and location are locked: two OMs cannot give one car twice for the same hours
            $p = $this->find($id, true);
            $refusal = $this->approve_refusal($p, $units);
            if ($refusal !== null) {
                $db->rollBack();

                return $this->jsonFalse($refusal);
            }
            $now = Carbon::now()->format('Y-m-d H:i:s');
            foreach ($units as $u) {
                $db->table('trn_mobil_pool_unit')->insert(['id_mobil_pool' => $id, 'kode_mobil' => $u['kode_mobil'],
                    'deskripsi' => $u['deskripsi'] === '' ? null : mb_substr($u['deskripsi'], 0, 500), 'created_at' => $now, 'created_by' => $nik]);
            }
            $db->table('trn_mobil_pool')->where('id', $id)->update(['status' => 'approved', 'diproses_at' => $now, 'diproses_by' => $nik, 'updated_at' => $now, 'updated_by' => $nik]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        $row = $this->present([$this->find($id)])[0];
        $this->tell($row, $nik, 'Mobil Pool approved', 'Your Mobil Pool request #'.$id.' ('.$this->when($row).') is approved: '
            .implode(', ', array_map(fn ($m) => $m['tipe_kendaraan'].' '.$m['plat_nomor'].($m['deskripsi'] ? ' ('.$m['deskripsi'].')' : ''), $row['mobil'])).'.');

        return $this->jsonTrue(['message' => 'Mobil Pool request approved', 'data' => $row]);
    }

    public function reject(Request $request)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $id = (int) $request->input('id');
        $reason = trim((string) $request->input('alasan', ''));
        if ($reason === '') {
            return $this->jsonFalse('Please fill in the reason');
        }
        $p = $this->find($id);
        if ($p === null) {
            return $this->jsonFalse('This Mobil Pool request is not found', 404);
        }
        if ($p->status_now !== 'pending' || ($p->id_dinas && ! $p->trip_approved_at)) {
            return $this->jsonFalse('Only a request that waits for Office Management can be rejected');
        }
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $this->trn()->table('trn_mobil_pool')->where('id', $id)->where('status', 'pending')
            ->update(['status' => 'rejected', 'alasan_tolak' => mb_substr($reason, 0, 2000), 'diproses_at' => $now, 'diproses_by' => $nik, 'updated_at' => $now, 'updated_by' => $nik]);
        $row = $this->present([$this->find($id)])[0];
        $this->tell($row, $nik, 'Mobil Pool rejected', 'Your Mobil Pool request #'.$id.' ('.$this->when($row).') is rejected by Office Management: '.$reason);

        return $this->jsonTrue(['message' => 'Mobil Pool request rejected', 'data' => $row]);
    }

    /** null = allowed */
    private function approve_refusal(?object $p, $units): ?string
    {
        if ($p === null) {
            return 'This Mobil Pool request is not found';
        }
        if ($p->status_now !== 'pending' || ($p->id_dinas && ! $p->trip_approved_at)) {
            return 'Only a request that waits for Office Management can be approved';
        }
        if (Carbon::parse($p->tanggal.' '.$p->jam_selesai)->isPast()) {
            return 'This request is already over. Reject it instead.';
        }
        if ($units->isEmpty()) {
            return 'Pick at least one car';
        }
        if ($units->count() > (int) $p->jumlah_mobil) {
            return 'Pick at most '.$p->jumlah_mobil.' car(s): the number requested';
        }
        if ($units->pluck('kode_mobil')->unique()->count() !== $units->count()) {
            return 'A car can be picked only once';
        }
        $cars = $this->cars()->whereIn('kode', $units->pluck('kode_mobil')->all())->get()->keyBy('kode');
        foreach ($units as $u) {
            $c = $cars[$u['kode_mobil']] ?? null;
            if (! $c || ! $c->active) {
                return 'Car '.$u['kode_mobil'].' is not found or inactive';
            }
            if ($c->kode_lokasi !== $p->kode_lokasi) {
                return 'Car '.$c->plat_nomor.' is not at the location of this request';
            }
            if (mb_strlen($u['deskripsi']) > 500) {
                return 'The description of '.$c->plat_nomor.' is too long (at most 500 characters)';
            }
        }
        foreach ($this->busy($p, $units->pluck('kode_mobil')->all()) as $kode => $b) {
            return 'Car '.$cars[$kode]->plat_nomor.' is already used by request #'.$b['id'].' on '.Carbon::parse($b['tanggal'])->format('d-m-Y').' '.$b['jam_mulai'].'-'.$b['jam_selesai'];
        }

        return null;
    }

    /** the cars of $kodes already given to another approved request whose hours overlap: kode => that request */
    private function busy(object $p, array $kodes): array
    {
        if (! $kodes) {
            return [];
        }
        $rows = $this->query()->join('trn_mobil_pool_unit as u', 'u.id_mobil_pool', '=', 'p.id')->whereIn('u.kode_mobil', $kodes)->where('p.id', '<>', $p->id)
            ->where('p.tanggal', $p->tanggal)->where('p.jam_mulai', '<', $p->jam_selesai)->where('p.jam_selesai', '>', $p->jam_mulai)
            ->whereRaw(self::STATUS_SQL." = 'approved'")->addSelect('u.kode_mobil')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->kode_mobil] ??= ['id' => (int) $r->id, 'tanggal' => (string) $r->tanggal, 'jam_mulai' => substr((string) $r->jam_mulai, 0, 5), 'jam_selesai' => substr((string) $r->jam_selesai, 0, 5)];
        }

        return $out;
    }

    /** the next approved request a car is given to (today or later) */
    private function coming_use(string $kode): ?object
    {
        return $this->query()->join('trn_mobil_pool_unit as u', 'u.id_mobil_pool', '=', 'p.id')->where('u.kode_mobil', $kode)
            ->where('p.tanggal', '>=', Carbon::today()->toDateString())->whereRaw(self::STATUS_SQL." = 'approved'")->orderBy('p.tanggal')->first();
    }

    private function query()
    {
        return $this->trn()->table('trn_mobil_pool as p')->leftJoin('trn_dinas_new as d', 'd.id', '=', 'p.id_dinas')
            // a request of a trip waits for the superior: OM sees it once the trip is approved
            ->where(fn ($w) => $w->whereNull('p.id_dinas')->orWhereNotNull('d.approved_at'))
            ->select('p.*', 'd.approved_at as trip_approved_at', 'd.start_date as trip_start', 'd.end_date as trip_end')->selectRaw(self::STATUS_SQL.' as status_now');
    }

    private function find(int $id, bool $lock = false): ?object
    {
        if ($lock) {
            $p = $this->trn()->table('trn_mobil_pool')->where('id', $id)->first();
            if ($p) {
                $this->trn()->table('trn_mobil_pool')->where('tanggal', $p->tanggal)->where('kode_lokasi', $p->kode_lokasi)->lockForUpdate()->get(['id']);
            }
        }

        return $this->query()->where('p.id', $id)->first();
    }

    /** @return array<string, string> location code => name (HRIS master) */
    private function location_names(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', $codes))));

        return $codes ? DB::connection('hris')->table('master_records')->where('collection', '/lokasi')->whereIn('record_key', $codes)->pluck('name', 'record_key')->all() : [];
    }

    /** the locations that have pool cars (the filter of the list) */
    private function pool_locations(): array
    {
        $rows = $this->cars()->selectRaw('kode_lokasi, SUM(active) aktif, COUNT(*) n')->groupBy('kode_lokasi')->get();
        $names = $this->location_names($rows->pluck('kode_lokasi')->all());

        return $rows->map(fn ($r) => ['kode_lokasi' => $r->kode_lokasi, 'nama_lokasi' => $names[$r->kode_lokasi] ?? $r->kode_lokasi, 'jumlah_mobil' => (int) $r->aktif])
            ->sortBy('nama_lokasi')->values()->all();
    }

    private function present(array $rows): array
    {
        if (! $rows) {
            return [];
        }
        $units = $this->trn()->table('trn_mobil_pool_unit')->whereIn('id_mobil_pool', array_map(fn ($r) => $r->id, $rows))->orderBy('id')->get();
        $cars = $this->cars()->whereIn('kode', $units->pluck('kode_mobil')->unique()->all())->get()->keyBy('kode');
        $units = $units->groupBy('id_mobil_pool');
        $people = array_values(array_unique(array_filter(array_merge(...array_map(fn ($r) => [$r->nik, $r->diproses_by, $r->canceled_by], $rows)))));
        $names = $people ? DB::connection('hris')->table('employees')->whereIn('employee_no', $people)->pluck('full_name', 'employee_no')->all() : [];
        $loc = $this->location_names(array_map(fn ($r) => $r->kode_lokasi, $rows));

        return array_map(fn ($r) => [
            'id' => (int) $r->id, 'id_dinas' => $r->id_dinas, 'trip_start' => $r->trip_start ?? null, 'trip_end' => $r->trip_end ?? null,
            'nik' => $r->nik, 'nama' => $names[$r->nik] ?? null, 'kode_lokasi' => $r->kode_lokasi, 'nama_lokasi' => $loc[$r->kode_lokasi] ?? $r->kode_lokasi,
            'tanggal' => (string) $r->tanggal, 'jam_mulai' => substr((string) $r->jam_mulai, 0, 5), 'jam_selesai' => substr((string) $r->jam_selesai, 0, 5),
            'tujuan' => $r->tujuan, 'jumlah_penumpang' => (int) $r->jumlah_penumpang, 'jumlah_mobil' => (int) $r->jumlah_mobil, 'status' => $r->status_now,
            'alasan_tolak' => $r->alasan_tolak, 'diproses_at' => $r->diproses_at, 'diproses_by' => $r->diproses_by, 'nama_diproses_by' => $names[$r->diproses_by] ?? null,
            'canceled_at' => $r->canceled_at, 'canceled_by' => $r->canceled_by, 'created_at' => $r->created_at,
            'mobil' => ($units[$r->id] ?? collect())->map(fn ($u) => ['kode' => $u->kode_mobil, 'tipe_kendaraan' => $cars[$u->kode_mobil]->tipe_kendaraan ?? null,
                'plat_nomor' => $cars[$u->kode_mobil]->plat_nomor ?? null, 'deskripsi' => $u->deskripsi])->values()->all(),
        ], $rows);
    }

    private function when(array $r): string
    {
        return Carbon::parse($r['tanggal'])->format('d-m-Y').' '.$r['jam_mulai'].'-'.$r['jam_selesai'].', '.$r['nama_lokasi'];
    }

    /** the requester is told by email and by a notification (list + push) after the answer; a failure is only logged */
    private function tell(array $row, string $by, string $subject, string $text): void
    {
        $nik = (string) $row['nik'];
        $context = $row['id_dinas'] ? ['context' => 'dinas_request', 'context_id' => $row['id_dinas']] : ['context' => 'mobil_pool', 'context_id' => (string) $row['id']];
        AfterResponse::run(function () use ($nik, $by, $subject, $text, $context): void {
            try {
                (new HRISEmailService())->send([$nik], $subject, $text, [], ['source' => 'mobil_pool']);
            } catch (Throwable $e) {
                Log::error('Mobil Pool email failed', ['nik' => $nik, 'error' => $e->getMessage()]);
            }
            try {
                app(EssOnBehalf::class)->call('POST', 'push', '', [], ['niks' => [$nik], 'title' => $subject, 'body' => $text, 'data' => $context, 'inbox' => true, 'by' => $by]);
            } catch (Throwable $e) {
                Log::error('Mobil Pool push failed', ['nik' => $nik, 'error' => $e->getMessage()]);
            }
        });
    }
}

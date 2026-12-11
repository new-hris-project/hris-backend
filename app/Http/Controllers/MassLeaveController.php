<?php

namespace App\Http\Controllers;

use App\Models\MstMassLeaveDetailModel;
use App\Models\MstMassLeaveExceptionModel;
use App\Models\MstMassLeaveModel;
use App\Models\MstMassLeaveTanggalModel;
use App\Services\MassLeaveInput;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Mass leave (cuti bersama), ESS > Configuration > Mass Leave in web-hris. Tables in ess_master (docs/sql/2026-11-25-mst-mass-leave.sql).
 * api-employee-self-service reads them: on a potong_cuti = 0 row the dates are a holiday for the employees of that perusahaan + lokasi
 * (except the exception list) and annual leave on those dates is refused; a potong_cuti = 1 row is a record only.
 * A mass leave whose first date has passed is locked. The caller is the NIK from the token (request attribute), never from the body.
 */
class MassLeaveController extends BaseController
{
    /** GET /ess_mass_leave?page=&limit=&text=&tahun= — mass leaves, newest first date first, with counts and the locked flag. */
    public function index(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $limit = max(1, min(100, (int)$request->query('limit', 10)));
            $page = max(1, (int)$request->query('page', 1));
            $text = trim((string)$request->query('text', ''));
            $tahun = (int)$request->query('tahun', 0);

            $query = MstMassLeaveModel::with(['tanggal', 'detail.exception']);
            if ($text !== '') $query->where('nama', 'like', '%' . $text . '%');
            if ($tahun > 0) $query->whereHas('tanggal', fn($q) => $q->whereYear('tanggal', $tahun));

            $tanggal = (new MstMassLeaveTanggalModel())->getTable();
            $query->orderByDesc(DB::raw("(SELECT MIN(t.tanggal) FROM $tanggal t WHERE t.id_mass_leave = " . (new MstMassLeaveModel())->getTable() . '.id)'))
                ->orderByDesc('id');

            $total = (clone $query)->count();
            $rows = $query->skip(($page - 1) * $limit)->take($limit)->get();
            $today = Carbon::today()->format('Y-m-d');

            return [
                'message' => 'OK',
                'total_page' => (int)ceil($total / $limit),
                'current_page' => $page,
                'total_data' => $total,
                'data' => $rows->map(fn(MstMassLeaveModel $row): array => $this->summary($row, $today))->all(),
            ];
        });
    }

    /** GET /ess_mass_leave_detail?id= — one mass leave with its dates and every perusahaan + lokasi row, names and exceptions included. */
    public function show(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $row = $this->find($request->query('id'));
            $row->load(['detail.perusahaan', 'detail.lokasi', 'detail.exception.biodata']);
            $today = Carbon::today()->format('Y-m-d');
            $counts = $this->employeeCounts($row->detail->map(fn($d) => [$d->kode_perusahaan, $d->kode_lokasi])->all());

            $data = $this->summary($row, $today);
            $data['detail'] = $row->detail->sortBy(fn($d) => $d->kode_perusahaan . '|' . $d->kode_lokasi)->values()->map(fn($d): array => [
                'id' => (int)$d->id,
                'kode_perusahaan' => $d->kode_perusahaan,
                'nama_perusahaan' => $d->perusahaan?->nama,
                'kode_lokasi' => $d->kode_lokasi,
                'nama_lokasi' => $d->lokasi?->nama,
                'potong_cuti' => (int)$d->potong_cuti === 1,
                'jumlah_karyawan' => $counts[$d->kode_perusahaan . '|' . $d->kode_lokasi] ?? 0,
                'exception' => $d->exception->map(fn($e): array => ['nik' => (string)$e->nik, 'nama' => $e->biodata?->nama])->values()->all(),
            ])->all();

            return ['message' => 'OK', 'data' => $data];
        });
    }

    /**
     * GET /ess_mass_leave_option?kode_perusahaan= — the perusahaan + lokasi pairs (trn_detail_perusahaan) of an active perusahaan that
     * have at least one active employee, with that number. The Generate button of the form fills the detail rows from it.
     */
    public function options(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $kode = trim((string)$request->query('kode_perusahaan', ''));
            $query = DB::table($this->hrTrn() . 'trn_detail_perusahaan as d')
                ->join($this->hrMst() . 'mst_perusahaan as p', 'p.kode', '=', 'd.kode_perusahaan')
                ->leftJoin($this->hrMst() . 'mst_lokasi as l', 'l.kode', '=', 'd.kode_lokasi')
                ->where('p.aktif', 1)
                ->select('d.kode_perusahaan', 'p.nama as nama_perusahaan', 'd.kode_lokasi', 'l.nama as nama_lokasi')
                ->distinct()
                ->orderBy('d.kode_perusahaan')->orderBy('l.nama');
            if ($kode !== '') $query->where('d.kode_perusahaan', $kode);

            $rows = $query->get();
            $counts = $this->employeeCounts($rows->map(fn($r) => [$r->kode_perusahaan, $r->kode_lokasi])->all());

            // A location without active employees would only be an empty row in the form
            $rows = $rows->filter(fn($r) => ($counts[$r->kode_perusahaan . '|' . $r->kode_lokasi] ?? 0) > 0);

            return ['message' => 'OK', 'data' => $rows->map(fn($r): array => [
                'kode_perusahaan' => $r->kode_perusahaan,
                'nama_perusahaan' => $r->nama_perusahaan,
                'kode_lokasi' => $r->kode_lokasi,
                'nama_lokasi' => $r->nama_lokasi,
                'jumlah_karyawan' => $counts[$r->kode_perusahaan . '|' . $r->kode_lokasi] ?? 0,
            ])->values()->all()];
        });
    }

    /** GET /ess_mass_leave_employee?kode_perusahaan=&kode_lokasi=&text= — active employees of one perusahaan + lokasi, for the exception picker (max 50). */
    public function employees(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $perusahaan = trim((string)$request->query('kode_perusahaan', ''));
            $lokasi = trim((string)$request->query('kode_lokasi', ''));
            if ($perusahaan === '' || $lokasi === '') {
                throw ValidationException::withMessages(['kode_perusahaan' => 'kode_perusahaan and kode_lokasi are required']);
            }
            $text = trim((string)$request->query('text', ''));

            $query = $this->employeeQuery([[$perusahaan, $lokasi]])->orderBy('b.nama')->limit(50);
            if ($text !== '') {
                $query->where(fn(Builder $q) => $q->where('b.nik', 'like', '%' . $text . '%')->orWhere('b.nama', 'like', '%' . $text . '%'));
            }

            return ['message' => 'OK', 'data' => $query->get()->map(fn($r): array => ['nik' => (string)$r->nik, 'nama' => $r->nama])->all()];
        });
    }

    /**
     * POST /ess_mass_leave_check — same body as POST / PUT (+ id on an edit). Validates it and lists the annual leave (pending or approved)
     * that employees of the potong_cuti = 0 rows (exceptions left out) already have on the dates. The form shows them as a warning;
     * saving is still allowed and the employees cancel the leave themselves.
     */
    public function check(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $id = $request->input('id');
            if ($id !== null && $id !== '') $this->editable($this->find($id));
            $input = $this->validated($request, $id !== null && $id !== '' ? (int)$id : null);
            $conflicts = $this->leaveConflicts($input);

            return [
                'message' => $conflicts ? count($conflicts) . ' annual leave request(s) fall on the mass leave dates' : 'OK',
                'data' => ['conflicts' => $conflicts],
            ];
        });
    }

    /** POST /ess_mass_leave — {nama, keterangan?, tanggal: [], detail: [{kode_perusahaan, kode_lokasi, potong_cuti, exception: []}]}. */
    public function store(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $input = $this->validated($request, null);
            $nik = $this->actor($request);

            $id = DB::transaction(function () use ($input, $nik): int {
                $row = new MstMassLeaveModel();
                $row->created_by = $nik;
                $this->fill($row, $input, $nik);

                return (int)$row->id;
            });

            return ['message' => 'Mass leave created successfully', 'data' => ['id' => $id]];
        });
    }

    /** PUT /ess_mass_leave — {id, ...same as POST}. Replaces the dates and the perusahaan + lokasi rows. Refused once the first date has passed. */
    public function update(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $row = $this->find($request->input('id'));
            $this->editable($row);
            $input = $this->validated($request, (int)$row->id);
            $nik = $this->actor($request);

            DB::transaction(function () use ($row, $input, $nik): void {
                MstMassLeaveTanggalModel::where('id_mass_leave', $row->id)->delete();
                // Exceptions go with their row (ON DELETE CASCADE)
                MstMassLeaveDetailModel::where('id_mass_leave', $row->id)->delete();
                $this->fill($row, $input, $nik);
            });

            return ['message' => 'Mass leave updated successfully', 'data' => ['id' => (int)$row->id]];
        });
    }

    /** DELETE /ess_mass_leave — {id}. Refused once the first date has passed. */
    public function destroy(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $row = $this->find($request->input('id'));
            $this->editable($row);
            // Dates, rows and exceptions go with the header (ON DELETE CASCADE)
            $row->delete();

            return ['message' => 'Mass leave deleted successfully'];
        });
    }

    /** @param array{nama: string, keterangan: ?string, tanggal: list<string>, detail: list<array<string, mixed>>} $input */
    private function fill(MstMassLeaveModel $row, array $input, string $nik): void
    {
        $row->nama = $input['nama'];
        $row->keterangan = $input['keterangan'];
        $row->updated_by = $nik;
        $row->save();

        MstMassLeaveTanggalModel::insert(array_map(fn(string $d): array => ['id_mass_leave' => $row->id, 'tanggal' => $d], $input['tanggal']));

        foreach ($input['detail'] as $item) {
            $detail = new MstMassLeaveDetailModel();
            $detail->id_mass_leave = $row->id;
            $detail->kode_perusahaan = $item['kode_perusahaan'];
            $detail->kode_lokasi = $item['kode_lokasi'];
            $detail->potong_cuti = $item['potong_cuti'];
            $detail->save();

            if ($item['exception']) {
                MstMassLeaveExceptionModel::insert(array_map(fn(string $n): array => ['id_mass_leave_detail' => $detail->id, 'nik' => $n], $item['exception']));
            }
        }
    }

    /**
     * Body checks (MassLeaveInput) plus the database ones: every perusahaan + lokasi exists, every exception is an active employee of
     * its row, and no perusahaan + lokasi is in another mass leave on the same date.
     *
     * @return array{nama: string, keterangan: ?string, tanggal: list<string>, detail: list<array{kode_perusahaan: string, kode_lokasi: string, potong_cuti: int, exception: list<string>}>}
     */
    private function validated(Request $request, ?int $id): array
    {
        $input = (new MassLeaveInput())->validated($request->all(), Carbon::today()->format('Y-m-d'));
        $pairs = array_map(fn(array $d): array => [$d['kode_perusahaan'], $d['kode_lokasi']], $input['detail']);
        $errors = [];

        $known = DB::table($this->hrTrn() . 'trn_detail_perusahaan as d')
            ->where(fn(Builder $q) => $this->wherePairs($q, $pairs))
            ->get(['d.kode_perusahaan', 'd.kode_lokasi'])
            ->map(fn($r) => $r->kode_perusahaan . '|' . $r->kode_lokasi)->flip();
        $unknown = array_filter($pairs, fn(array $p): bool => !isset($known[$p[0] . '|' . $p[1]]));
        if ($unknown) {
            $errors['detail'] = 'Perusahaan + lokasi not found: ' . implode(', ', array_map(fn(array $p): string => $p[0] . ' / ' . $p[1], $unknown));
        }

        foreach ($input['detail'] as $i => $item) {
            if (!$item['exception']) continue;
            $members = $this->employeeQuery([[$item['kode_perusahaan'], $item['kode_lokasi']]])
                ->whereIn('b.nik', $item['exception'])->pluck('b.nik')->map(fn($n) => (string)$n)->all();
            $outside = array_diff($item['exception'], $members);
            if ($outside) {
                $errors["detail.$i.exception"] = 'Not an active employee of ' . $item['kode_perusahaan'] . ' / ' . $item['kode_lokasi'] . ': ' . implode(', ', $outside);
            }
        }

        $overlap = MstMassLeaveDetailModel::with(['mass_leave.tanggal'])
            ->where(fn($q) => $this->wherePairs($q, $pairs, ''))
            ->whereHas('mass_leave.tanggal', fn($q) => $q->whereIn('tanggal', $input['tanggal']))
            ->when($id !== null, fn($q) => $q->where('id_mass_leave', '!=', $id))
            ->get();
        if ($overlap->isNotEmpty()) {
            $errors['tanggal'] = 'Already in another mass leave on the same date: ' . $overlap->map(function ($d) use ($input): string {
                $dates = $d->mass_leave->tanggal->pluck('tanggal')->map(fn($t) => substr((string)$t, 0, 10))->intersect($input['tanggal'])->implode(', ');

                return $d->kode_perusahaan . ' / ' . $d->kode_lokasi . ' (' . $d->mass_leave->nama . ': ' . $dates . ')';
            })->unique()->implode('; ');
        }

        if ($errors) throw ValidationException::withMessages($errors);

        return $input;
    }

    /**
     * Annual leave (trn_cuti_detail of an annual leave activity, or a plafon / pinjam day) not rejected or canceled, on the mass leave
     * dates, of the employees the potong_cuti = 0 rows send on holiday.
     *
     * @param array{tanggal: list<string>, detail: list<array{kode_perusahaan: string, kode_lokasi: string, potong_cuti: int, exception: list<string>}>} $input
     * @return list<array{nik: string, nama: ?string, kode_perusahaan: string, kode_lokasi: string, tanggal: string, status: string}>
     */
    private function leaveConflicts(array $input): array
    {
        $rows = array_values(array_filter($input['detail'], fn(array $d): bool => $d['potong_cuti'] === 0));
        if (!$rows) return [];

        $exception = [];
        foreach ($rows as $d) {
            foreach ($d['exception'] as $n) $exception[$d['kode_perusahaan'] . '|' . $d['kode_lokasi'] . '|' . $n] = true;
        }

        $employees = $this->employeeQuery(array_map(fn(array $d): array => [$d['kode_perusahaan'], $d['kode_lokasi']], $rows))
            ->get(['b.nik', 'b.nama', 'd.kode_perusahaan', 'd.kode_lokasi'])
            ->filter(fn($e) => !isset($exception[$e->kode_perusahaan . '|' . $e->kode_lokasi . '|' . $e->nik]))
            ->keyBy(fn($e) => (string)$e->nik);
        if ($employees->isEmpty()) return [];

        $result = [];
        foreach ($employees->keys()->chunk(1000) as $chunk) {
            $details = DB::table($this->essTrn() . 'trn_cuti_detail as cd')
                ->join($this->essTrn() . 'trn_cuti as c', 'c.id', '=', 'cd.id_header')
                ->leftJoin($this->essMst() . 'mst_activity as a', 'a.kode', '=', 'cd.kode_activity')
                ->whereIn('c.nik', $chunk->all())
                ->whereIn('cd.date', $input['tanggal'])
                ->whereNull('c.rejected_at')->whereNull('c.canceled_at')
                ->where(fn(Builder $q) => $q->whereIn('cd.tipe', ['plafon', 'pinjam'])->orWhere('a.is_plafon_cuti', 1))
                ->orderBy('c.nik')->orderBy('cd.date')
                ->get(['c.nik', 'cd.date', 'c.approved_at', 'c.approved_final_at']);

            foreach ($details as $cd) {
                $e = $employees[(string)$cd->nik];
                $result[] = [
                    'nik' => (string)$cd->nik,
                    'nama' => $e->nama,
                    'kode_perusahaan' => $e->kode_perusahaan,
                    'kode_lokasi' => $e->kode_lokasi,
                    'tanggal' => substr((string)$cd->date, 0, 10),
                    'status' => isset($cd->approved_final_at) ? 'Approved' : (isset($cd->approved_at) ? 'Approved Leader' : 'Pending'),
                ];
            }
        }

        return $result;
    }

    /**
     * Active employees (no tanggal_resign, no approved termination) whose latest trn_riwayat_detail_perusahaan is one of the pairs —
     * the same "current workplace" api-employee-self-service uses. Columns: b.nik, b.nama, d.kode_perusahaan, d.kode_lokasi.
     *
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function employeeQuery(array $pairs): Builder
    {
        $latest = DB::table($this->hrTrn() . 'trn_riwayat_detail_perusahaan')->selectRaw('nik, MAX(id) AS id')->groupBy('nik');

        return DB::table($this->hrTrn() . 'trn_riwayat_detail_perusahaan as r')
            ->joinSub($latest, 'lr', 'lr.id', '=', 'r.id')
            ->join($this->hrTrn() . 'trn_detail_perusahaan as d', 'd.id', '=', 'r.id_detail_perusahaan')
            ->join($this->hrMst() . 'mst_biodata as b', 'b.nik', '=', 'r.nik')
            ->whereNull('b.tanggal_resign')
            ->whereNotExists(fn(Builder $q) => $q->selectRaw('1')->from($this->hrTrn() . 'trn_terminasi as t')
                ->whereColumn('t.nik', 'b.nik')->whereNotNull('t.approved_at'))
            ->where(fn(Builder $q) => $this->wherePairs($q, $pairs))
            ->select('b.nik', 'b.nama', 'd.kode_perusahaan', 'd.kode_lokasi');
    }

    /**
     * Active employees per pair, keyed "perusahaan|lokasi".
     *
     * @param list<array{0: string, 1: string}> $pairs
     * @return array<string, int>
     */
    private function employeeCounts(array $pairs): array
    {
        if (!$pairs) return [];

        return $this->employeeQuery($pairs)
            ->reorder()->groupBy('d.kode_perusahaan', 'd.kode_lokasi')
            ->select('d.kode_perusahaan', 'd.kode_lokasi', DB::raw('COUNT(*) AS jumlah'))
            ->get()
            ->mapWithKeys(fn($r) => [$r->kode_perusahaan . '|' . $r->kode_lokasi => (int)$r->jumlah])
            ->all();
    }

    /**
     * (kode_perusahaan = ? AND kode_lokasi = ?) OR ... ; no pair matches nothing.
     *
     * @param mixed $query a query or Eloquent builder
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function wherePairs(mixed $query, array $pairs, string $alias = 'd.'): void
    {
        if (!$pairs) {
            $query->whereRaw('1 = 0');

            return;
        }
        foreach ($pairs as [$perusahaan, $lokasi]) {
            $query->orWhere(fn($q) => $q->where($alias . 'kode_perusahaan', $perusahaan)->where($alias . 'kode_lokasi', $lokasi));
        }
    }

    /** List row: header, dates, counts, locked. */
    private function summary(MstMassLeaveModel $row, string $today): array
    {
        $tanggal = $row->tanggal->pluck('tanggal')->map(fn($t) => substr((string)$t, 0, 10))->values()->all();
        $detail = $row->detail;

        return [
            'id' => (int)$row->id,
            'nama' => $row->nama,
            'keterangan' => $row->keterangan,
            'tanggal' => $tanggal,
            'tanggal_awal' => $tanggal[0] ?? null,
            'tanggal_akhir' => $tanggal ? $tanggal[count($tanggal) - 1] : null,
            'jumlah_lokasi' => $detail->count(),
            'jumlah_tidak_potong_cuti' => $detail->where('potong_cuti', 0)->count(),
            'jumlah_potong_cuti' => $detail->where('potong_cuti', 1)->count(),
            'jumlah_exception' => $detail->sum(fn($d) => $d->exception->count()),
            'locked' => MassLeaveInput::locked($tanggal, $today),
            'created_at' => $row->created_at?->format('Y-m-d H:i:s'),
            'created_by' => $row->created_by,
            'updated_at' => $row->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => $row->updated_by,
        ];
    }

    private function find(mixed $id): MstMassLeaveModel
    {
        if (!is_numeric($id) || (int)$id <= 0) throw ValidationException::withMessages(['id' => 'id is required']);
        /** @var ?MstMassLeaveModel $row */
        $row = MstMassLeaveModel::with(['tanggal', 'detail.exception'])->find((int)$id);
        if (!$row) throw new HttpException(404, 'Mass leave not found');

        return $row;
    }

    private function editable(MstMassLeaveModel $row): void
    {
        $tanggal = $row->tanggal->pluck('tanggal')->all();
        if (MassLeaveInput::locked($tanggal, Carbon::today()->format('Y-m-d'))) {
            throw new HttpException(409, 'This mass leave has started, it can no longer be changed or deleted');
        }
    }

    private function actor(Request $request): string
    {
        $nik = (string)$request->attributes->get('nik', '');
        if ($nik === '') throw new HttpException(401, 'Authentication is required');

        return $nik;
    }

    private function hrTrn(): string
    {
        return resolve('db_prefix') . resolve('db_hr_transaksi');
    }

    private function hrMst(): string
    {
        return resolve('db_prefix') . resolve('db_hr_master');
    }

    private function essTrn(): string
    {
        return resolve('db_prefix') . resolve('db_ess_transaction');
    }

    private function essMst(): string
    {
        return resolve('db_prefix') . resolve('db_ess_master');
    }

    private function respond(callable $work): void
    {
        try {
            $payload = $work();
        } catch (ValidationException $e) {
            $this->jsonFalse(['message' => implode(' ', array_merge(...array_values($e->errors()))), 'errors' => $e->errors()], 422);

            return;
        } catch (HttpExceptionInterface $e) {
            $this->jsonFalse($e->getMessage(), $e->getStatusCode());

            return;
        } catch (Throwable $e) {
            report($e);
            $this->jsonFalse('Something went wrong, please try again', 500);

            return;
        }
        $this->jsonTrue($payload);
    }
}

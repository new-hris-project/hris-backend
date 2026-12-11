<?php

namespace App\Http\Controllers;

use App\Models\Compat\LokasiModel;
use App\Models\ShiftAssignmentModel;
use App\Models\ShiftDetailModel;
use App\Models\ShiftModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Shift Setting, ESS > Master > Shift Setting in web-hris: a shift (mst_shift, kode + nama), its hours per day (mst_shift_detail, all 7 days,
 * an off day has no hours) and the locations that use it (mst_shift_assignment, one shift per location) are read and saved together.
 * Approving a new employee gives them the shift of their physical location (EmployeeController). DELETE /ess_shift stays in
 * ESSInputController; it is refused while the shift still has locations or employees.
 * The caller is the NIK from the token (request attribute), never from the body.
 */
class ShiftController extends BaseController
{
    private const HARI = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** GET /ess_shift?page=&limit=&text= — shifts with their 7 days and their locations. text matches kode, nama and the locations. */
    public function index(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $limit = max(1, min(100, (int)$request->query('limit', 10)));
            $text = trim((string)$request->query('text', ''));

            $data = ShiftModel::with(['shift_detail', 'shift_assignment.lokasi'])
                ->when($text !== '', function (Builder $query) use ($text): void {
                    $like = '%' . $text . '%';
                    $query->where(fn(Builder $q) => $q->where('kode', 'like', $like)
                        ->orWhere('nama', 'like', $like)
                        ->orWhereHas('shift_assignment', fn(Builder $a) => $a->where('kode_lokasi', 'like', $like)
                            ->orWhereHrisHas('lokasi', fn(Builder $l) => $l->where('nama', 'like', $like))));
                })
                ->orderBy('kode')
                ->paginate($limit);

            return [
                'total_page' => $data->lastPage(),
                'current_page' => $data->currentPage(),
                'data' => collect($data->items())->map(fn(ShiftModel $row): array => $this->row($row))->all(),
            ];
        });
    }

    /** GET /ess_shift_assignment — every location that has a shift, for the location picker (a location already used elsewhere is shown greyed out). */
    public function assignments(Request $request): void
    {
        $this->respond(function (): array {
            $rows = ShiftAssignmentModel::with('shift')->orderBy('kode_lokasi')->get();

            return ['data' => $rows->map(fn(ShiftAssignmentModel $a): array => [
                'kode_lokasi' => $a->kode_lokasi,
                'kode_shift' => $a->kode_shift,
                'nama_shift' => $a->shift?->nama,
            ])->all()];
        });
    }

    /** POST /ess_shift — {kode, nama, detail: [{hari, waktu_masuk, waktu_keluar}] (all 7 days), lokasi: [kode_lokasi]}. */
    public function store(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $input = $this->validated($request, true);
            $nik = $this->actor($request);

            DB::transaction(function () use ($input, $nik): void {
                $row = new ShiftModel();
                $row->kode = $input['kode'];
                $row->created_at = Carbon::now();
                $row->created_by = $nik;
                $this->fill($row, $input, $nik);
            });

            return ['message' => 'Shift created successfully'];
        });
    }

    /** PUT /ess_shift — same body as POST. kode picks the shift and cannot change; the days and the locations are replaced. */
    public function update(Request $request): void
    {
        $this->respond(function () use ($request): array {
            $input = $this->validated($request, false);
            $nik = $this->actor($request);
            /** @var ShiftModel $row */
            $row = ShiftModel::where('kode', $input['kode'])->first();

            DB::transaction(function () use ($row, $input, $nik): void {
                $this->fill($row, $input, $nik);
            });

            return ['message' => 'Shift updated successfully'];
        });
    }

    /** @param array{kode: string, nama: string, detail: array<string, array{0: ?string, 1: ?string}>, lokasi: list<string>} $input */
    private function fill(ShiftModel $row, array $input, string $nik): void
    {
        $now = Carbon::now();
        $row->nama = $input['nama'];
        $row->updated_at = $now;
        $row->updated_by = $nik;
        $row->save();

        // One row per day (unique kode_shift + hari): existing rows keep their id
        foreach ($input['detail'] as $hari => [$masuk, $keluar]) {
            /** @var ?ShiftDetailModel $detail */
            $detail = ShiftDetailModel::where('kode_shift', $row->kode)->where('hari', $hari)->first();
            if (!$detail) {
                $detail = new ShiftDetailModel();
                $detail->kode_shift = $row->kode;
                $detail->hari = $hari;
                $detail->created_at = $now;
                $detail->created_by = $nik;
            }
            $detail->waktu_masuk = $masuk;
            $detail->waktu_keluar = $keluar;
            $detail->updated_at = $now;
            $detail->updated_by = $nik;
            $detail->save();
        }

        // A location taken off only affects later hires: employees keep their trn_shift
        ShiftAssignmentModel::where('kode_shift', $row->kode)->whereNotIn('kode_lokasi', $input['lokasi'])->delete();
        $kept = ShiftAssignmentModel::where('kode_shift', $row->kode)->pluck('kode_lokasi')->all();
        foreach (array_diff($input['lokasi'], $kept) as $kode_lokasi) {
            $assignment = new ShiftAssignmentModel();
            $assignment->kode_shift = $row->kode;
            $assignment->kode_lokasi = $kode_lokasi;
            $assignment->created_at = $now;
            $assignment->updated_at = $now;
            $assignment->created_by = $nik;
            $assignment->updated_by = $nik;
            $assignment->save();
        }
    }

    /**
     * kode (max 3, letters / digits / - _), nama (max 50), all 7 days once each with both hours or none (an off day), and locations that exist
     * and have no other shift. On create the kode must be new, on update it must exist.
     *
     * @return array{kode: string, nama: string, detail: array<string, array{0: ?string, 1: ?string}>, lokasi: list<string>}
     */
    private function validated(Request $request, bool $create): array
    {
        $errors = [];

        $kode = $request->input('kode');
        $kode = is_scalar($kode) ? trim((string)$kode) : '';
        if ($kode === '') {
            $errors['kode'] = 'Kode is required';
        } elseif (strlen($kode) > 3 || !preg_match('/^[A-Za-z0-9_-]+$/', $kode)) {
            $errors['kode'] = 'Kode is at most 3 letters or numbers';
        } else {
            $exists = ShiftModel::where('kode', $kode)->exists();
            if ($create && $exists) $errors['kode'] = 'Kode ' . $kode . ' already exists';
            if (!$create && !$exists) throw new HttpException(404, 'Shift not found');
        }

        $nama = $request->input('nama');
        $nama = is_scalar($nama) ? trim((string)$nama) : '';
        if ($nama === '') {
            $errors['nama'] = 'Nama is required';
        } elseif (mb_strlen($nama) > 50) {
            $errors['nama'] = 'Nama is at most 50 characters';
        }

        $detail = [];
        $raw_detail = $request->input('detail');
        foreach (is_array($raw_detail) ? $raw_detail : [] as $item) {
            $hari = is_array($item) && is_string($item['hari'] ?? null) ? $item['hari'] : '';
            if (!in_array($hari, self::HARI, true)) {
                $errors['detail'] = 'Hari is invalid';
                continue;
            }
            if (isset($detail[$hari])) {
                $errors['detail'] = $hari . ' is sent twice';
                continue;
            }
            $masuk = $this->time($item['waktu_masuk'] ?? null);
            $keluar = $this->time($item['waktu_keluar'] ?? null);
            if ($masuk === false || $keluar === false) {
                $errors["detail.$hari"] = $hari . ': time must be HH:mm';
            } elseif (($masuk === null) !== ($keluar === null)) {
                $errors["detail.$hari"] = $hari . ': fill both clock-in and clock-out, or neither for a day off';
            } elseif ($masuk !== null && $masuk === $keluar) {
                $errors["detail.$hari"] = $hari . ': clock-in and clock-out cannot be the same';
            }
            $detail[$hari] = [$masuk ?: null, $keluar ?: null];
        }
        $missing = array_diff(self::HARI, array_keys($detail));
        if ($missing && !isset($errors['detail'])) $errors['detail'] = 'Every day is needed, missing: ' . implode(', ', $missing);

        $raw_lokasi = $request->input('lokasi');
        if ($raw_lokasi !== null && !is_array($raw_lokasi)) $errors['lokasi'] = 'Lokasi must be a list';
        $lokasi = [];
        foreach (is_array($raw_lokasi) ? $raw_lokasi : [] as $value) {
            $value = is_scalar($value) ? trim((string)$value) : '';
            if ($value !== '' && !in_array($value, $lokasi, true)) $lokasi[] = $value;
        }
        if ($lokasi) {
            $known = LokasiModel::whereIn('kode', $lokasi)->pluck('kode')->all();
            $unknown = array_diff($lokasi, $known);
            if ($unknown) $errors['lokasi'] = 'Lokasi not found: ' . implode(', ', $unknown);

            $taken = ShiftAssignmentModel::with('shift')->whereIn('kode_lokasi', $lokasi)->where('kode_shift', '!=', $kode)->get();
            if ($taken->isNotEmpty()) {
                $errors['lokasi_taken'] = 'Already assigned to another shift (one shift per location): '
                    . $taken->map(fn(ShiftAssignmentModel $a): string => $a->kode_lokasi . ' → ' . $a->kode_shift . ($a->shift?->nama ? ' ' . $a->shift->nama : ''))->implode(', ');
            }
        }

        if ($errors) throw ValidationException::withMessages($errors);

        return ['kode' => $kode, 'nama' => $nama, 'detail' => $detail, 'lokasi' => $lokasi];
    }

    /** '08:00' / '08:00:00' → '08:00:00'; empty → null; anything else → false. */
    private function time(mixed $value): string|false|null
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:([0-5]\d))?$/', $value, $m)) return false;

        return $m[1] . ':' . $m[2] . ':' . ($m[4] ?? '00');
    }

    /** @return array<string, mixed> */
    private function row(ShiftModel $row): array
    {
        $days = $row->shift_detail->keyBy('hari');

        return [
            'kode' => $row->kode,
            'nama' => $row->nama,
            'detail' => array_map(fn(string $hari): array => [
                'hari' => $hari,
                'waktu_masuk' => $days[$hari]->waktu_masuk ?? null,
                'waktu_keluar' => $days[$hari]->waktu_keluar ?? null,
            ], self::HARI),
            'lokasi' => $row->shift_assignment->sortBy('kode_lokasi')->values()->map(fn(ShiftAssignmentModel $a): array => [
                'kode_lokasi' => $a->kode_lokasi,
                'nama_lokasi' => $a->lokasi?->nama,
            ])->all(),
            'created_at' => $this->dateTime($row->getRawOriginal('created_at')),
            'updated_at' => $this->dateTime($row->getRawOriginal('updated_at')),
            'created_by' => $row->created_by,
            'updated_by' => $row->updated_by,
        ];
    }

    private function dateTime(mixed $raw): ?string
    {
        if (!$raw || str_starts_with((string)$raw, '0000-00-00')) return null;

        return Carbon::parse($raw)->format('Y-m-d H:i:s');
    }

    private function actor(Request $request): string
    {
        $nik = (string)$request->attributes->get('nik', '');
        if ($nik === '') throw new HttpException(401, 'Authentication is required');

        return $nik;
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

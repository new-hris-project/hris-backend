<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Validates the body of POST / PUT /ess_mass_leave and POST /ess_mass_leave_check (MassLeaveController). No database: whether the
 * perusahaan + lokasi and the exception NIKs exist is checked by the controller.
 *
 * Body: {nama, keterangan?, tanggal: [Y-m-d, ...], detail: [{kode_perusahaan, kode_lokasi, potong_cuti, exception?: [nik, ...]}]}
 */
class MassLeaveInput
{
    /**
     * @param array<string, mixed> $input
     * @param string $today Y-m-d; every date must be today or later
     * @return array{nama: string, keterangan: ?string, tanggal: list<string>, detail: list<array{kode_perusahaan: string, kode_lokasi: string, potong_cuti: int, exception: list<string>}>}
     * @throws ValidationException
     */
    public function validated(array $input, string $today): array
    {
        $validator = Validator::make($input, [
            'nama' => ['required', 'string', 'max:100'],
            'keterangan' => ['nullable', 'string', 'max:255'],
            'tanggal' => ['required', 'array', 'min:1'],
            'tanggal.*' => ['required', 'date_format:Y-m-d', 'distinct'],
            'detail' => ['required', 'array', 'min:1'],
            'detail.*.kode_perusahaan' => ['required', 'string'],
            'detail.*.kode_lokasi' => ['required', 'string'],
            'detail.*.potong_cuti' => ['required', 'boolean'],
            'detail.*.exception' => ['nullable', 'array'],
            'detail.*.exception.*' => ['nullable', 'string'],
        ], [
            // Own messages: this repo has no lang/*/validation.php, so the framework ones can come out as raw keys
            'required' => 'The :attribute field is required.',
            'string' => 'The :attribute must be text.',
            'max' => 'The :attribute may not be longer than :max characters.',
            'array' => 'The :attribute must be a list.',
            'boolean' => 'The :attribute must be true or false.',
            'date_format' => 'The :attribute must be a date (YYYY-MM-DD).',
            'distinct' => 'The :attribute is listed more than once.',
            'tanggal.required' => 'Add at least one date.',
            'tanggal.min' => 'Add at least one date.',
            'detail.required' => 'Add at least one perusahaan and lokasi.',
            'detail.min' => 'Add at least one perusahaan and lokasi.',
        ]);
        $validator->validate();

        $tanggal = array_values(array_unique(array_map(fn(mixed $d): string => (string)$d, $input['tanggal'])));
        sort($tanggal);
        $errors = [];

        $past = array_values(array_filter($tanggal, fn(string $d): bool => $d < $today));
        if ($past) $errors['tanggal'] = 'A date cannot be before today: ' . implode(', ', $past);

        $detail = [];
        $seen = [];
        foreach (array_values($input['detail']) as $i => $row) {
            $perusahaan = trim((string)$row['kode_perusahaan']);
            $lokasi = trim((string)$row['kode_lokasi']);
            $potong = filter_var($row['potong_cuti'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            $exception = array_values(array_unique(array_filter(array_map(fn(mixed $n): string => trim((string)$n), (array)($row['exception'] ?? [])), fn(string $n): bool => $n !== '')));

            $pair = $perusahaan . '|' . $lokasi;
            if (isset($seen[$pair])) {
                $errors["detail.$i"] = "Perusahaan $perusahaan lokasi $lokasi is listed more than once.";
            }
            $seen[$pair] = true;

            if ($potong === 1 && $exception) {
                $errors["detail.$i.exception"] = "Perusahaan $perusahaan lokasi $lokasi deducts annual leave, so it cannot have exception employees.";
            }

            $detail[] = ['kode_perusahaan' => $perusahaan, 'kode_lokasi' => $lokasi, 'potong_cuti' => $potong, 'exception' => $exception];
        }

        if ($errors) throw ValidationException::withMessages($errors);

        $keterangan = isset($input['keterangan']) ? trim((string)$input['keterangan']) : '';

        return [
            'nama' => trim((string)$input['nama']),
            'keterangan' => $keterangan === '' ? null : $keterangan,
            'tanggal' => $tanggal,
            'detail' => $detail,
        ];
    }

    /** A mass leave is locked (no edit, no delete) once its first date has passed. */
    public static function locked(array $tanggal, string $today): bool
    {
        if (!$tanggal) return false;

        return min(array_map(fn(mixed $d): string => substr((string)$d, 0, 10), $tanggal)) < $today;
    }
}

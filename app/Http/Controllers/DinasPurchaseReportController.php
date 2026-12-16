<?php

namespace App\Http\Controllers;

use App\Models\Compat\BiodataModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasTransportPassengerModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Laporan pembelian tiket dan hotel business trip (Office Management, 2026-11-28), kolom sama dengan
 * "Laporan Pembelian Tiket 2026.xlsx" (sheet Tiket dan Hotel). Hanya baris yang sudah realisasi (tanggal_realisasi
 * terisi, lihat DinasRealizationController): satu baris per penumpang (tiket) atau per tamu (hotel). Gol, PT dan Dept
 * diambil dari data karyawan saat ini (riwayat terakhir), seperti VLOOKUP di file Excel; tamu memakai PT pemesan.
 */
class DinasPurchaseReportController extends BaseController
{
    private const MAX_LIMIT = 5000;

    /** GET /report_dinas_ticket?from=&to=&text=&page=&limit= (from / to = tanggal realisasi, Y-m-d). */
    public function ticket(Request $request)
    {
        return $this->report($request, 'transport');
    }

    /** GET /report_dinas_hotel?from=&to=&text=&page=&limit= */
    public function hotel(Request $request)
    {
        return $this->report($request, 'hotel');
    }

    private function report(Request $request, string $relation)
    {
        $class = $relation === 'transport' ? TrnDinasTransportPassengerModel::class : TrnDinasHotelPassengerModel::class;
        $number = $relation === 'transport' ? 'nomor_tiket' : 'nomor_booking';
        $table = (new $class())->getTable();
        $from = $this->date_or_null($request->input('from'));
        $to = $this->date_or_null($request->input('to'));
        $text = trim((string) $request->input('text', ''));
        $limit = min(max((int) $request->input('limit', 10), 1), self::MAX_LIMIT);
        $page = max((int) $request->input('page', 1), 1);

        $query = $class::query()
            ->whereNotNull("$table.issued_at")
            ->whereNotNull("$table.tanggal_realisasi")
            ->when($from, fn ($q) => $q->whereDate("$table.tanggal_realisasi", '>=', $from))
            ->when($to, fn ($q) => $q->whereDate("$table.tanggal_realisasi", '<=', $to))
            ->when($text !== '', function ($q) use ($text, $relation, $number, $table) {
                $like = '%'.$text.'%';
                $q->where(function ($q) use ($like, $relation, $number, $table) {
                    $q->where("$table.$number", 'like', $like)
                        ->orWhereHas($relation.'.leg', fn ($leg) => $leg->where('id_dinas', 'like', $like))
                        ->orWhereHas('passenger', fn ($p) => $p->where('nik', 'like', $like)
                            ->orWhere('guest_name', 'like', $like)
                            ->orWhereHrisHas('biodata', fn ($b) => $b->where('nama', 'like', $like)));
                });
            })
            ->with(array_merge(
                [$relation.'.leg.dinas.requester', 'passenger.biodata', 'media', 'metode_pembayaran'],
                $relation === 'transport'
                    ? ['transport.operator', 'transport.origin_loc', 'transport.destination_loc', 'kelas_maskapai']
                    : ['hotel.hotel.stars', 'hotel.room_type', 'hotel.rooms.room_type']
            ))
            ->orderBy("$table.tanggal_realisasi")
            ->orderBy("$table.id");

        $data = $query->paginate($limit, ['*'], 'page', $page);
        $lines = collect($data->items());
        $people = $this->people($lines->flatMap(fn ($rp) => [$rp->passenger?->nik, $rp->{$relation}?->leg?->dinas?->created_by]));

        $laundry = $relation === 'hotel' ? (new \App\Services\DinasGlService())->laundry_labels($lines->pluck('hotel')) : [];
        $res['data'] = $lines->map(fn ($rp) => $relation === 'transport'
            ? $this->ticket_line($rp, $people)
            : $this->hotel_line($rp, $people, $laundry[$rp->id_hotel] ?? 'Personal Charge'))->values()->all();
        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['total'] = $data->total();
        $res['total_biaya'] = (int) (clone $query)->reorder()->sum("$table.harga")
            + (int) (clone $query)->reorder()->sum($table.($relation === 'hotel' ? '.biaya_laundry' : '.harga_tambahan'));

        return $this->jsonTrue($res);
    }

    /** One row of sheet Tiket. */
    private function ticket_line($rp, Collection $people): array
    {
        $row = $rp->transport;
        $trip = $row?->leg?->dinas;
        $who = $this->who($rp, $trip, $people);
        $airline = $row?->operator?->nama ?: $row?->operator_text;
        $class = $rp->kelas_maskapai?->nama;
        $place = fn ($loc, $text) => $loc?->short_code ?: ($loc?->nama ?: $text);
        $returns = (bool) $row?->return_at;

        return [
            'id' => $rp->id,
            'id_dinas' => $row?->leg?->id_dinas,
            'tanggal_pemesanan' => $this->date($row?->tanggal_pesan ?: $row?->booking_at),
            'media_pemesanan' => $rp->media?->nama,
            'nik_pemesan' => $trip?->created_by,
            'nama_pemesan' => $trip?->requester?->nama,
            'nik_penumpang' => $who['nik'],
            'gender' => $who['gender'],
            'nama' => $who['nama'],
            'gol' => $who['gol'],
            'perusahaan' => $who['perusahaan'],
            'status' => $who['status'],
            'rute' => $place($row?->origin_loc, $row?->origin_text).' - '.$place($row?->destination_loc, $row?->destination_text),
            'tgl_berangkat' => $this->date($row?->departure_at),
            'maskapai_keberangkatan' => $airline,
            'kelas_keberangkatan' => $class,
            // satu baris transport pulang-pergi: maskapai dan kelas pulang sama dengan berangkat
            'tgl_kepulangan' => $this->date($row?->return_at),
            'maskapai_kepulangan' => $returns ? $airline : null,
            'kelas_kepulangan' => $returns ? $class : null,
            'payment_method' => $rp->metode_pembayaran?->nama,
            'no_ticket' => $rp->nomor_tiket,
            // the additional price of a rental car is part of its cost
            'biaya' => $rp->harga === null ? null : (int) $rp->harga + (int) $rp->harga_tambahan,
            'tgl_realisasi' => $this->date($rp->tanggal_realisasi),
            'dept' => $who['dept'],
            'coa' => $rp->coa,
            'refund' => $rp->biaya_refund,
            'keterangan' => $rp->catatan_biaya,
        ];
    }

    /** One row of sheet Hotel (per guest; HRIS does not record which guest sleeps in which room). */
    private function hotel_line($rp, Collection $people, string $laundry): array
    {
        $row = $rp->hotel;
        $trip = $row?->leg?->dinas;
        $who = $this->who($rp, $trip, $people);
        $nights = $row?->check_in && $row?->check_out
            ? max((int) Carbon::parse($row->check_in)->startOfDay()->diffInDays(Carbon::parse($row->check_out)->startOfDay()), 0) : null;
        $rooms = $row?->rooms ?? collect();
        $room_type = $row?->room_type?->nama
            ?: $rooms->map(fn ($r) => $r->room_type?->nama)->filter()->unique()->implode(', ');
        $smoking = $rooms->isNotEmpty() ? $rooms->contains(fn ($r) => (int) $r->smoking_room === 1) : (int) $row?->smoking_requested === 1;

        return [
            'id' => $rp->id,
            'id_dinas' => $row?->leg?->id_dinas,
            'tanggal_pemesanan' => $this->date($row?->tanggal_pesan ?: $row?->booking_at),
            'nomor_gl' => $row?->no_gl,
            'nama_hotel' => $row?->hotel?->nama ?: $row?->hotel_lainnya,
            'bintang' => $row?->hotel?->stars?->nama,
            'tipe_kamar' => $room_type ?: null,
            'smoking' => $smoking ? 'Smoking' : 'Non Smoking',
            'jumlah_kamar' => $row?->jumlah_kamar ?? ($rooms->count() ?: null),
            'nik_pemesan' => $trip?->created_by,
            'nama_pemesan' => $trip?->requester?->nama,
            'nik_tamu' => $who['nik'],
            'gender' => $who['gender'],
            'nama_tamu' => $who['nama'],
            'gol_tamu' => $who['gol'],
            'pt' => $who['perusahaan'],
            'status' => $who['status'],
            'no_order' => $rp->nomor_booking,
            'check_in' => $this->date($row?->check_in),
            'check_out' => $this->date($row?->check_out),
            'day' => $nights,
            'biaya_kamar' => $rp->harga,
            'laundry' => $rp->biaya_laundry,
            'total' => $rp->harga === null ? null : (int) $rp->harga + (int) $rp->biaya_laundry,
            'tgl_realisasi' => $this->date($rp->tanggal_realisasi),
            // pilihan di Guarantee Letter; tanpa GL: aturan Excel, menginap ≥ 3 malam ditanggung perusahaan
            'cover_laundry' => $laundry,
            'dept' => $who['dept'],
            'keterangan' => $rp->catatan_biaya,
        ];
    }

    /** NIK, nama, gender, gol, PT, dept and Karyawan / Tamu of the passenger; a guest takes the PT and dept of the requester. */
    private function who($rp, $trip, Collection $people): array
    {
        $passenger = $rp->passenger;
        $employee = $passenger?->passenger_type === 'employee';
        $person = $employee ? ($people[$passenger->nik] ?? null) : null;
        $requester = $people[$trip?->created_by] ?? null;
        $gender = $employee ? $passenger?->biodata?->jenis_kelamin : $passenger?->guest_gender;

        return [
            'nik' => $employee ? $passenger?->nik : null,
            'nama' => $employee ? $passenger?->biodata?->nama : $passenger?->guest_name,
            'gender' => match (strtoupper((string) $gender)) {
                'L', 'M', 'MALE' => 'Male',
                'P', 'F', 'FEMALE' => 'Female',
                default => null,
            },
            'gol' => $person['gol'] ?? null,
            'perusahaan' => $person['perusahaan'] ?? ($requester['perusahaan'] ?? null),
            'dept' => $person['dept'] ?? ($requester['dept'] ?? null),
            'status' => $employee ? 'Karyawan' : 'Tamu',
        ];
    }

    /** nik => [gol, perusahaan, dept] from the latest job history rows. */
    private function people(Collection $niks): Collection
    {
        $niks = $niks->filter()->unique()->values();
        if ($niks->isEmpty()) {
            return collect();
        }

        return BiodataModel::with([
            'riwayat_tingkat_jabatan',
            'riwayat_detail_perusahaan.detail_perusahaan.perusahaan',
            'riwayat_posisi.trn_posisi.trn_department.department',
        ])->whereIn('nik', $niks)->get()->mapWithKeys(fn ($b) => [$b->nik => [
            'gol' => $b->riwayat_tingkat_jabatan?->kode_tingkat_jabatan,
            'perusahaan' => $b->riwayat_detail_perusahaan?->detail_perusahaan?->perusahaan?->nama,
            'dept' => $b->riwayat_posisi?->trn_posisi?->trn_department?->department?->nama,
        ]]);
    }

    private function date($value): ?string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d') : null;
    }

    private function date_or_null($value): ?string
    {
        return is_string($value) && Carbon::hasFormat(trim($value), 'Y-m-d') ? trim($value) : null;
    }
}

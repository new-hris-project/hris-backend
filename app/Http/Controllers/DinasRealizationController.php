<?php

namespace App\Http\Controllers;

use App\Services\DinasRefusal;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Realisasi business trip (Office Management, 2026-11-28): OM hands the final cost of an issued ticket (per passenger) or
 * hotel booking (per guest) to finance. Realised = tanggal_realisasi filled; those lines make the ticket / hotel purchase
 * report. Changes go through DinasBookingRoundService::adjust_fees like the fee endpoint, so the booking round history keeps
 * them. GET is the work list, PATCH realises (one or many lines at once), PATCH _cancel clears tanggal_realisasi again.
 */
class DinasRealizationController extends DinasOMController
{
    /** type => [link model, relation to the transport / hotel row, booking number column]. */
    private const TYPES = [
        'transport' => [TrnDinasTransportPassengerModel::class, 'transport', 'nomor_tiket'],
        'hotel' => [TrnDinasHotelPassengerModel::class, 'hotel', 'nomor_booking'],
    ];

    private const MAX_ITEMS = 200;

    /**
     * GET /dinas_realization?type=transport|hotel&status=pending|realized&from=&to=&text=&page=&limit=
     * Issued lines of the current booking rounds. from / to (Y-m-d) filter tanggal_realisasi for realized, the issue date for
     * pending. text matches the trip id, the passenger NIK / name and the ticket / booking number.
     */
    public function index(Request $request)
    {
        [$class, $relation, $number] = $this->type_of($request->input('type'));
        $status = $request->input('status', 'pending');
        if (! in_array($status, ['pending', 'realized'], true)) {
            return $this->jsonFalse(['message' => 'Status must be pending or realized']);
        }
        $from = $this->date_or_null($request->input('from'));
        $to = $this->date_or_null($request->input('to'));
        $text = trim((string) $request->input('text', ''));
        $limit = min(max((int) $request->input('limit', 10), 1), 500);
        $page = max((int) $request->input('page', 1), 1);
        $table = (new $class())->getTable();
        $date_column = $status === 'realized' ? 'tanggal_realisasi' : 'issued_at';

        $query = $class::query()
            ->whereNotNull("$table.issued_at")
            ->when($status === 'realized', fn ($q) => $q->whereNotNull("$table.tanggal_realisasi"))
            ->when($status === 'pending', fn ($q) => $q->whereNull("$table.tanggal_realisasi"))
            ->when($from, fn ($q) => $q->whereDate("$table.$date_column", '>=', $from))
            ->when($to, fn ($q) => $q->whereDate("$table.$date_column", '<=', $to))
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
                [$relation.'.leg.dinas.employee', $relation.'.leg.dinas.requester', $relation.'.leg.dinas.perusahaan',
                    'passenger.biodata', 'media', 'metode_pembayaran'],
                $relation === 'transport'
                    ? ['transport.operator', 'transport.transport_type', 'transport.origin_loc', 'transport.destination_loc', 'kelas_maskapai']
                    : ['hotel.hotel']
            ))
            ->orderBy("$table.$date_column", $status === 'realized' ? 'desc' : 'asc')
            ->orderBy("$table.id");

        $data = $query->paginate($limit, ['*'], 'page', $page);
        $laundry = $relation === 'hotel' ? (new \App\Services\DinasGlService())->laundry_labels(collect($data->items())->pluck('hotel')) : [];
        $res['data'] = collect($data->items())->map(fn ($rp) => $this->line($rp, $relation, $number) + ($relation === 'hotel' ? ['cover_laundry' => $laundry[$rp->id_hotel] ?? null] : []))->values()->all();
        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['total'] = $data->total();

        return $this->jsonTrue($res);
    }

    /**
     * PATCH /dinas_realization {type, items: [{id, tanggal_realisasi, harga?, kode_dinas_metode_pembayaran?, catatan_biaya?,
     * coa? (transport), biaya_laundry? (hotel)}]}. All or nothing. A field left out stays; '' clears an optional one.
     */
    public function realize(Request $request)
    {
        [$class, $relation] = $this->type_of($request->input('type'));
        $items = $this->items_of($request);
        $nik = $this->getNik($request->bearerToken());
        $service = new DinasBookingService();
        $this->answer_refusal(fn () => $service->refuse_unless_om($nik));

        $changes = [];
        foreach ($items as $i => $item) {
            $row = $i + 1;
            $date = is_string($item['tanggal_realisasi'] ?? null) ? trim($item['tanggal_realisasi']) : '';
            if ($date === '' || ! Carbon::hasFormat($date, 'Y-m-d')) {
                return $this->jsonFalse(['message' => "Line $row: realisation date is required (YYYY-MM-DD)"]);
            }
            $change = $this->answer_refusal(fn () => $service->finance_changes(
                array_intersect_key($item, array_flip(['kode_dinas_metode_pembayaran', 'tanggal_realisasi'])),
                $relation === 'transport'
            ));
            foreach ($relation === 'transport' ? ['harga'] : ['harga', 'biaya_laundry'] as $money) {
                if (! array_key_exists($money, $item)) {
                    continue;
                }
                $value = is_string($item[$money]) ? trim($item[$money]) : $item[$money];
                if ($value === '' || $value === null) {
                    if ($money === 'harga') {
                        return $this->jsonFalse(['message' => "Line $row: the price is required"]);
                    }
                    $change[$money] = null;
                } elseif (is_scalar($value) && preg_match('/^\d+$/', (string) $value)) {
                    $change[$money] = (int) $value;
                } else {
                    return $this->jsonFalse(['message' => "Line $row: ".str_replace('_', ' ', $money).' must be a whole number of at least 0']);
                }
            }
            foreach ($relation === 'transport' ? ['catatan_biaya' => 500, 'coa' => 30] : ['catatan_biaya' => 500] as $column => $max) {
                if (! array_key_exists($column, $item)) {
                    continue;
                }
                $value = is_scalar($item[$column]) ? trim((string) $item[$column]) : null;
                if ($value !== null && mb_strlen($value) > $max) {
                    return $this->jsonFalse(['message' => "Line $row: ".str_replace('_', ' ', $column)." may not be longer than $max characters"]);
                }
                $change[$column] = $value === '' ? null : $value;
            }
            $changes[] = [$item['id'], $change];
        }

        $this->in_transaction(function () use ($class, $relation, $changes, $nik) {
            foreach ($changes as [$id, $change]) {
                [$rp] = $this->find_row_passenger($class, $relation, $id, true);
                if (! $rp->issued_at) {
                    throw DinasRefusal::key('fee_needs_issued_item');
                }
                // A partner hotel is issued before its price is known (the invoice follows): no realisation without a price.
                if (array_key_exists('harga', $change) ? $change['harga'] === null : $rp->harga === null) {
                    throw DinasRefusal::key('price_before_realisation', ['name' => $relation === 'hotel' ? ($rp->hotel->hotel?->nama ?? $rp->hotel->hotel_lainnya ?? 'hotel') : (DinasBookingService::direct_issue($rp->transport) ? 'rental car' : 'ticket')]);
                }
                (new DinasBookingRoundService())->adjust_fees($rp->{$relation}, $rp, $rp->{$relation}->id_current_booking_round, $change, null, $nik);
            }
        }, 'Failed to save the realisation');

        return $this->jsonTrue(['message' => count($changes) === 1 ? 'Realisation saved' : count($changes).' lines realised']);
    }

    /** PATCH /dinas_realization_cancel {type, ids: [...]}: the lines go back to the pending list and out of the report. */
    public function cancel(Request $request)
    {
        [$class, $relation] = $this->type_of($request->input('type'));
        $ids = $request->input('ids');
        if (! is_array($ids) || $ids === [] || count($ids) > self::MAX_ITEMS || array_filter($ids, fn ($id) => ! is_scalar($id) || $id === '')) {
            return $this->jsonFalse(['message' => 'Ids must be a list of 1 to '.self::MAX_ITEMS.' line ids']);
        }
        $nik = $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($nik));

        $this->in_transaction(function () use ($class, $relation, $ids, $nik) {
            foreach (array_unique($ids) as $id) {
                [$rp] = $this->find_row_passenger($class, $relation, $id, true);
                if ($rp->tanggal_realisasi === null) {
                    continue;
                }
                (new DinasBookingRoundService())->adjust_fees($rp->{$relation}, $rp, $rp->{$relation}->id_current_booking_round, ['tanggal_realisasi' => null], null, $nik);
            }
        }, 'Failed to cancel the realisation');

        return $this->jsonTrue(['message' => 'Realisation canceled']);
    }

    /** One line of the work list. */
    private function line($rp, string $relation, string $number): array
    {
        $row = $rp->{$relation};
        $trip = $row?->leg?->dinas;
        $passenger = $rp->passenger;
        $base = [
            'id' => $rp->id,
            'type' => $relation,
            'id_dinas' => $row?->leg?->id_dinas,
            'trip_status' => $trip?->status,
            'nik_requester' => $trip?->created_by,
            'nama_requester' => $trip?->requester?->nama,
            'nama_perusahaan' => $trip?->perusahaan?->nama,
            'passenger_type' => $passenger?->passenger_type,
            'nik_passenger' => $passenger?->nik,
            'nama_passenger' => $passenger?->passenger_type === 'employee' ? $passenger?->biodata?->nama : $passenger?->guest_name,
            'item_canceled' => (bool) $row?->canceled_at,
            $number => $rp->{$number},
            'harga' => $rp->harga,
            'harga_tambahan' => $relation === 'transport' ? $rp->harga_tambahan : null,
            'biaya_reschedule' => $rp->biaya_reschedule,
            'biaya_refund' => $rp->biaya_refund,
            'harga_refund' => $rp->harga_refund,
            'catatan_biaya' => $rp->catatan_biaya,
            'kode_dinas_media' => $rp->kode_dinas_media,
            'nama_dinas_media' => $rp->media?->nama,
            'kode_dinas_metode_pembayaran' => $rp->kode_dinas_metode_pembayaran,
            'nama_dinas_metode_pembayaran' => $rp->metode_pembayaran?->nama,
            'issued_at' => $rp->issued_at,
            'tanggal_realisasi' => $rp->tanggal_realisasi,
        ];
        if ($relation === 'transport') {
            $place = fn ($loc, $text) => $loc?->short_code ?: ($loc?->nama ?: $text);

            return $base + [
                'nama_transport_type' => $row?->transport_type?->nama,
                'nama_operator' => $row?->operator?->nama ?: $row?->operator_text,
                'flight_number' => $row?->flight_number,
                'origin' => $place($row?->origin_loc, $row?->origin_text),
                'destination' => $place($row?->destination_loc, $row?->destination_text),
                'departure_at' => $row?->departure_at,
                'return_at' => $row?->return_at,
                'nama_dinas_kelas_maskapai' => $rp->kelas_maskapai?->nama,
                'coa' => $rp->coa,
            ];
        }

        return $base + [
            'nama_hotel' => $row?->hotel?->nama ?: $row?->hotel_lainnya,
            'no_gl' => $row?->no_gl,
            'check_in' => $row?->check_in,
            'check_out' => $row?->check_out,
            'nights' => $row?->check_in && $row?->check_out
                ? max((int) Carbon::parse($row->check_in)->startOfDay()->diffInDays(Carbon::parse($row->check_out)->startOfDay()), 0) : null,
            'biaya_laundry' => $rp->biaya_laundry,
        ];
    }

    /** [model, relation, number column] of type; answers the request when it is not transport or hotel. */
    private function type_of($type): array
    {
        if (! is_string($type) || ! isset(self::TYPES[$type])) {
            $this->jsonFalse(['message' => 'Type must be transport or hotel']);
        }

        return self::TYPES[$type];
    }

    /** The items of PATCH /dinas_realization; answers the request when the list is not valid. */
    private function items_of(Request $request): array
    {
        $items = $request->input('items');
        if (! is_array($items) || $items === [] || count($items) > self::MAX_ITEMS) {
            $this->jsonFalse(['message' => 'Items must be a list of 1 to '.self::MAX_ITEMS.' lines']);
        }
        foreach ($items as $item) {
            if (! is_array($item) || ! is_scalar($item['id'] ?? null) || ($item['id'] ?? '') === '') {
                $this->jsonFalse(['message' => 'Every line needs its id']);
            }
        }

        return array_values($items);
    }

    private function date_or_null($value): ?string
    {
        return is_string($value) && Carbon::hasFormat(trim($value), 'Y-m-d') ? trim($value) : null;
    }
}

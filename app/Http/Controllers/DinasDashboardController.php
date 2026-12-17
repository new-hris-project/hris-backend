<?php

namespace App\Http\Controllers;

use App\Models\MstTransportOperatorModel;
use App\Models\TrnDinasCancellationModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasRescheduleRequestModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasListQueryService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Business Trip Dashboard (Office Management, 2026-11-29). GET /dashboard_dinas?from=&to=&kode_perusahaan= (Y-m-d, default
 * this month). Two kinds of numbers:
 *  - now (not tied to the period): trips on the road today, the OM work queues, departures in the next 7 days, lines issued
 *    and not realised yet;
 *  - the period: trips that start in it (pipeline), and money: every issued ticket / hotel guest whose issued_at is in it
 *    (harga, plus laundry for hotels and the additional price of a rental car; harga is the final price once realised, like the Purchase Report).
 * Same trips as the O.M. list. Copied from api-hris 20be3777 without its data scope filter (hris-backend has none).
 */
class DinasDashboardController extends BaseController
{
    public function show(Request $request)
    {
        $from = $this->day($request->input('from')) ?? Carbon::now()->startOfMonth();
        $to = ($this->day($request->input('to')) ?? $from->copy()->endOfMonth())->endOfDay();
        $company = trim((string) $request->input('kode_perusahaan', ''));

        $base = TrnDinasNewModel::query();
        // hris-backend has no data scope gate (api-hris has one): every trip, access is the HRIS user group's menu
        if ($company !== '') {
            $base->where('kode_perusahaan', $company);
        }
        $tripIds = (clone $base)->select($base->getModel()->getTable().'.id');

        $issued = $this->issued_lines($tripIds, $from, $to);

        $res['from'] = $from->format('Y-m-d');
        $res['to'] = $to->format('Y-m-d');
        $res['kpi'] = $this->kpi($base, $tripIds, $issued);
        $res['queues'] = $this->queues($base);
        $res['pipeline'] = $this->pipeline($base, $from, $to);
        $res['spend_trend'] = $this->spend_trend($tripIds, $to);
        $res['by_company'] = $this->by_company($issued);
        $res['travellers'] = $this->travellers($issued);
        $res['guest_requesters'] = $this->guest_requesters($issued);
        $res['departures'] = $this->departures($base);
        $res['top_routes'] = $this->top_routes($issued);
        $res['top_hotels'] = $this->top_hotels($issued);
        $res['channels'] = $this->channels($issued);
        $res['finance'] = $this->finance($tripIds, $from, $to);
        $res['filter_options'] = ['perusahaan' => $this->companies()];

        return $this->jsonTrue($res);
    }

    private function day($value): ?Carbon
    {
        return is_string($value) && Carbon::hasFormat($value, 'Y-m-d') ? Carbon::parse($value)->startOfDay() : null;
    }

    /**
     * Every issued ticket (per passenger) and hotel guest of these trips issued in the period, with what the dashboard groups by.
     *
     * @return Collection<int, object>
     */
    private function issued_lines($tripIds, Carbon $from, Carbon $to): Collection
    {
        $trip = (new TrnDinasNewModel())->getTable();
        $leg = (new TrnDinasDestinationModel())->getTable();
        $passenger = (new TrnDinasPassengerModel())->getTable();
        $agent = (new MstTransportOperatorModel())->getTable();
        $lines = collect();
        foreach (['ticket' => [TrnDinasTransportModel::class, TrnDinasTransportPassengerModel::class, 'id_transport'],
            'hotel' => [TrnDinasHotelModel::class, TrnDinasHotelPassengerModel::class, 'id_hotel']] as $kind => [$rowClass, $linkClass, $fk]) {
            $row = (new $rowClass())->getTable();
            $link = (new $linkClass())->getTable();
            $select = [
                "$link.id", "$link.harga", "$link.issued_at", "$link.tanggal_realisasi", "$row.kode_travel_agent",
                "$agent.nama as nama_travel_agent", "$row.travel_agent_text", "$leg.id_dinas", "$leg.origin_city", "$leg.destination_city",
                "$trip.kode_perusahaan", "$trip.employee_travels", "$trip.kode_candidate", "$trip.nik as trip_nik",
                "$trip.approved_final_at", "$passenger.passenger_type", "$passenger.is_candidate", "$passenger.id_candidate_family",
                "$passenger.id as id_passenger",
            ];
            $select = array_merge($select, $kind === 'ticket'
                ? ["$row.departure_at", "$row.origin_location", "$row.destination_location", "$row.origin_text", "$row.destination_text",
                    DB::raw('0 as biaya_laundry'), "$link.harga_tambahan", DB::raw('null as kode_hotel'), DB::raw('null as hotel_lainnya'),
                    DB::raw('null as check_in'), DB::raw('null as check_out')]
                : [DB::raw('null as departure_at'), DB::raw('null as origin_location'), DB::raw('null as destination_location'),
                    DB::raw('null as origin_text'), DB::raw('null as destination_text'), "$link.biaya_laundry", DB::raw('0 as harga_tambahan'), "$row.kode_hotel",
                    "$row.hotel_lainnya", "$row.check_in", "$row.check_out"]);
            $rows = DB::connection('ess_transaction')->table($link)
                ->join($row, "$row.id", '=', "$link.$fk")
                ->join($leg, "$leg.id", '=', "$row.id_destination")
                ->join($trip, "$trip.id", '=', "$leg.id_dinas")
                ->join($passenger, "$passenger.id", '=', "$link.id_passenger")
                ->leftJoin($agent, "$agent.kode", '=', "$row.kode_travel_agent")
                ->whereIn("$leg.id_dinas", $tripIds->toBase())
                ->whereNotNull("$link.issued_at")
                ->whereBetween("$link.issued_at", [$from, $to])
                ->get($select);
            foreach ($rows as $r) {
                $r->kind = $kind;
                $r->amount = (int) $r->harga + (int) $r->biaya_laundry + (int) $r->harga_tambahan;
                $r->traveller = $r->kode_candidate !== null ? 'candidate' : ((int) $r->employee_travels === 0 ? 'guest' : 'employee');
                $lines->push($r);
            }
        }

        return $lines;
    }

    private function kpi(Builder $base, $tripIds, Collection $issued): array
    {
        $today = Carbon::today()->toDateString();
        $onTrip = (clone $base)->whereStatus(TrnDinasNewModel::STATUS_APPROVED)
            ->where('start_date', '<=', $today)->where('end_date', '>=', $today);
        $tripsToday = (clone $onTrip)->pluck('id');
        $people = TrnDinasPassengerModel::query()->whereIn('id_dinas', $tripsToday)->whereNull('canceled_at')->count();
        $soon = Carbon::today()->addDays(7)->toDateString();
        $notBooked = (new DinasListQueryService())->not_arranged(
            (clone $base)->where('start_date', '>=', $today)->where('start_date', '<=', $soon)
        )->count();
        $spendTrips = $issued->pluck('id_dinas')->unique()->count();
        $ticket = (int) $issued->where('kind', 'ticket')->sum('amount');
        $hotel = (int) $issued->where('kind', 'hotel')->sum('amount');

        return [
            'on_trip_today' => ['trips' => $tripsToday->count(), 'people' => $people],
            'waiting_om' => array_sum($this->queue_counts($base)),
            'leaving_soon_not_booked' => $notBooked,
            'spend' => ['total' => $ticket + $hotel, 'ticket' => $ticket, 'hotel' => $hotel],
            'avg_per_trip' => $spendTrips ? intdiv($ticket + $hotel, $spendTrips) : 0,
        ];
    }

    private ?array $queueCounts = null;

    private function queue_counts(Builder $base): array
    {
        return $this->queueCounts ??= (new DinasListQueryService())->queue_counts(clone $base);
    }

    /** OM work queues with the oldest trip in each (days since it was approved, the first moment OM could act). */
    private function queues(Builder $base): array
    {
        $lists = new DinasListQueryService();
        $out = [];
        foreach ($this->queue_counts($base) as $queue => $count) {
            $oldest = $count ? $lists->queue(clone $base, $queue)->min('approved_final_at') : null;
            $out[] = [
                'key' => $queue,
                'count' => $count,
                'oldest_days' => $oldest ? (int) abs(Carbon::parse($oldest)->startOfDay()->diffInDays(Carbon::today())) : null,
            ];
        }

        return $out;
    }

    /** Trips that start in the period, by status; approved trips split by how far booking got. */
    private function pipeline(Builder $base, Carbon $from, Carbon $to): array
    {
        $inPeriod = (clone $base)->whereBetween('start_date', [$from->toDateString(), $to->toDateString()]);
        $count = fn (string $status): int => (clone $inPeriod)->whereStatus($status)->count();
        $approved = (new DinasListQueryService())->with_counts((clone $inPeriod)->whereStatus(TrnDinasNewModel::STATUS_APPROVED))->get();
        $toBook = $booking = $issued = 0;
        foreach ($approved as $t) {
            $active = (int) $t->active_transport_count + (int) $t->active_hotel_count;
            $booked = (int) $t->booked_transport_count + (int) $t->booked_hotel_count;
            $done = (int) $t->issued_transport_count + (int) $t->issued_hotel_count;
            if ($active > 0 && $done === $active) {
                $issued++;
            } elseif ($booked > 0) {
                $booking++;
            } else {
                $toBook++;
            }
        }
        $finished = (clone $inPeriod)->whereStatus(TrnDinasNewModel::STATUS_FINISHED)->pluck('id');
        $realised = $finished->isEmpty() ? 0 : $finished->filter(fn ($id) => ! $this->has_unrealised($id))->count();

        // From approval to the first ticket or voucher issued, and tickets issued at least 3 days before they leave.
        $link = (new TrnDinasTransportPassengerModel())->getTable();
        $row = (new TrnDinasTransportModel())->getTable();
        $leg = (new TrnDinasDestinationModel())->getTable();
        $trip = (new TrnDinasNewModel())->getTable();
        $tickets = DB::connection('ess_transaction')->table($link)
            ->join($row, "$row.id", '=', "$link.id_transport")
            ->join($leg, "$leg.id", '=', "$row.id_destination")
            ->join($trip, "$trip.id", '=', "$leg.id_dinas")
            ->whereIn("$leg.id_dinas", (clone $inPeriod)->select($trip.'.id')->toBase())
            ->whereNotNull("$link.issued_at")
            ->get(["$leg.id_dinas", "$link.issued_at", "$row.departure_at", "$trip.approved_final_at"]);
        $firstIssue = $tickets->groupBy('id_dinas')->map(fn ($g) => [$g->min('issued_at'), $g->first()->approved_final_at])
            ->filter(fn ($p) => $p[1] !== null);
        $days = $firstIssue->map(fn ($p) => Carbon::parse($p[1])->floatDiffInDays(Carbon::parse($p[0]), true));
        $early = $tickets->filter(fn ($t) => $t->departure_at && Carbon::parse($t->issued_at)->lte(Carbon::parse($t->departure_at)->subDays(3)))->count();

        return [
            'waiting_superior' => $count(TrnDinasNewModel::STATUS_PENDING_SUPERIOR) + $count(TrnDinasNewModel::STATUS_PENDING_OM),
            'to_book' => $toBook,
            'booking' => $booking,
            'issued' => $issued,
            'finished' => $finished->count() - $realised,
            'realised' => $realised,
            'rejected' => $count(TrnDinasNewModel::STATUS_REJECTED),
            'canceled' => $count(TrnDinasNewModel::STATUS_CANCELED),
            'approval_to_issue_days' => $days->isEmpty() ? null : round($days->avg(), 1),
            'issued_3_days_before_pct' => $tickets->isEmpty() ? null : (int) round($early / $tickets->count() * 100),
        ];
    }

    private function has_unrealised(string $tripId): bool
    {
        foreach ([[TrnDinasTransportPassengerModel::class, 'transport'], [TrnDinasHotelPassengerModel::class, 'hotel']] as [$class, $rel]) {
            if ($class::query()->whereNotNull('issued_at')->whereNull('tanggal_realisasi')
                ->whereHas($rel.'.leg', fn ($q) => $q->where('id_dinas', $tripId))->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Ticket and hotel spend of the 12 months ending with the period's last month. */
    private function spend_trend($tripIds, Carbon $to): array
    {
        $start = $to->copy()->startOfMonth()->subMonths(11);
        $lines = $this->issued_lines($tripIds, $start, $to->copy()->endOfMonth());
        $out = [];
        for ($m = $start->copy(); $m->lte($to); $m->addMonth()) {
            $key = $m->format('Y-m');
            $month = $lines->filter(fn ($l) => substr((string) $l->issued_at, 0, 7) === $key);
            $out[] = [
                'month' => $key,
                'ticket' => (int) $month->where('kind', 'ticket')->sum('amount'),
                'hotel' => (int) $month->where('kind', 'hotel')->sum('amount'),
            ];
        }

        return $out;
    }

    private function by_company(Collection $issued): array
    {
        $names = $this->company_names($issued->pluck('kode_perusahaan')->filter()->unique()->all());

        return $issued->groupBy(fn ($l) => $l->kode_perusahaan ?? '')->map(fn ($g, $kode) => [
            'kode' => (string) $kode,
            'nama' => $names[$kode] ?? ($kode ?: '-'),
            'amount' => (int) $g->sum('amount'),
            'trips' => $g->pluck('id_dinas')->unique()->count(),
        ])->sortByDesc('amount')->values()->all();
    }

    /** Employee, guest and candidate (relocation) trips with the people who travelled and what was spent. */
    private function travellers(Collection $issued): array
    {
        $out = [];
        foreach (['employee', 'guest', 'candidate'] as $kind) {
            $g = $issued->where('traveller', $kind);
            $people = $g->pluck('id_passenger')->unique();
            $row = [
                'trips' => $g->pluck('id_dinas')->unique()->count(),
                'people' => $people->count(),
                'amount' => (int) $g->sum('amount'),
            ];
            if ($kind === 'guest') {
                $row['requesters'] = $g->pluck('trip_nik')->filter()->unique()->count();
            }
            if ($kind === 'candidate') {
                $row['candidates'] = $g->where('is_candidate', 1)->pluck('id_passenger')->unique()->count();
                $row['family'] = $g->whereNotNull('id_candidate_family')->pluck('id_passenger')->unique()->count();
            }
            $out[$kind] = $row;
        }

        return $out;
    }

    /** Employees who requested guest trips (trip nik = the requester on a guest trip). */
    private function guest_requesters(Collection $issued): array
    {
        $guest = $issued->where('traveller', 'guest');
        $people = $this->people($guest->pluck('trip_nik')->filter()->unique()->all());
        $names = $this->company_names($guest->pluck('kode_perusahaan')->filter()->unique()->all());

        return $guest->groupBy('trip_nik')->map(fn ($g, $nik) => [
            'nik' => (string) $nik,
            'nama' => $people[$nik] ?? (string) $nik,
            'perusahaan' => $names[$g->first()->kode_perusahaan] ?? null,
            'trips' => $g->pluck('id_dinas')->unique()->count(),
            'guests' => $g->pluck('id_passenger')->unique()->count(),
            'amount' => (int) $g->sum('amount'),
        ])->sortByDesc('amount')->take(5)->values()->all();
    }

    /** Approved trips leaving today to 7 days from now, the ones with work left first. */
    private function departures(Builder $base): array
    {
        $today = Carbon::today();
        $trips = (new DinasListQueryService())->with_counts(
            (clone $base)->whereStatus(TrnDinasNewModel::STATUS_APPROVED)
                ->whereBetween('start_date', [$today->toDateString(), $today->copy()->addDays(7)->toDateString()])
        )->with(['employee:nik,nama', 'destinations'])->orderBy('start_date')->limit(50)->get();
        $guests = TrnDinasPassengerModel::query()->whereIn('id_dinas', $trips->pluck('id'))->whereNull('canceled_at')
            ->where('passenger_type', 'guest')->get(['id_dinas', 'guest_name'])->groupBy('id_dinas');
        $state = function (int $active, int $booked, int $issued): string {
            if ($active === 0) {
                return 'none';
            }
            if ($issued === $active) {
                return 'issued';
            }

            return $booked > 0 ? 'booking' : 'not_booked';
        };
        $rows = $trips->map(function ($t) use ($guests, $state, $today) {
            $legs = $t->destinations->whereNull('canceled_at')->sortBy('seq');
            $g = $guests->get($t->id, collect());

            return [
                'id' => $t->id,
                'who' => $t->kode_candidate !== null ? 'Candidate trip'
                    : ((int) $t->employee_travels === 0
                        ? $g->count().' '.($g->count() === 1 ? 'guest' : 'guests').' · requested by '.($t->employee?->nama ?? $t->nik)
                        : ($t->employee?->nama ?? $t->nik)),
                'route' => $legs->map(fn ($l) => $l->origin_city)->push($legs->last()?->destination_city)->filter()->implode(' - '),
                'start_date' => $t->start_date,
                'days_left' => (int) abs(Carbon::parse($t->start_date)->startOfDay()->diffInDays($today, true)),
                'transport' => $state((int) $t->active_transport_count, (int) $t->booked_transport_count, (int) $t->issued_transport_count),
                'hotel' => $state((int) $t->active_hotel_count, (int) $t->booked_hotel_count, (int) $t->issued_hotel_count),
            ];
        });
        $weight = ['not_booked' => 0, 'booking' => 1, 'issued' => 2, 'none' => 3];

        return $rows->sortBy(fn ($r) => [min($weight[$r['transport']], $weight[$r['hotel']]), $r['start_date']])->values()->take(10)->all();
    }

    private function top_routes(Collection $issued): array
    {
        $tickets = $issued->where('kind', 'ticket');
        $codes = $tickets->flatMap(fn ($l) => [$l->origin_location, $l->destination_location])->filter()->unique()->all();
        $locations = $codes ? DB::connection('ess_master')->table((new \App\Models\MstTransportLocationModel())->getTable())
            ->whereIn('kode', $codes)->get(['kode', 'short_code', 'nama'])->keyBy('kode') : collect();
        $place = fn ($code, $text) => $code ? ($locations[$code]->short_code ?? $locations[$code]->nama ?? $code) : ($text ?: '?');

        return $tickets->groupBy(fn ($l) => $place($l->origin_location, $l->origin_text).' - '.$place($l->destination_location, $l->destination_text))
            ->map(fn ($g, $route) => ['route' => $route, 'count' => $g->count(), 'amount' => (int) $g->sum('amount')])
            ->sortByDesc('count')->take(5)->values()->all();
    }

    private function top_hotels(Collection $issued): array
    {
        $hotels = $issued->where('kind', 'hotel');
        $codes = $hotels->pluck('kode_hotel')->filter()->unique()->all();
        $names = $codes ? DB::connection('ess_master')->table((new \App\Models\HotelModel())->getTable())
            ->whereIn('kode', $codes)->pluck('nama', 'kode') : collect();
        $nights = fn ($l) => $l->check_in && $l->check_out ? max((int) abs(Carbon::parse($l->check_in)->diffInDays(Carbon::parse($l->check_out))), 1) : 1;

        return $hotels->groupBy(fn ($l) => $l->kode_hotel ? ($names[$l->kode_hotel] ?? $l->kode_hotel) : ($l->hotel_lainnya ?: 'Other hotel'))
            ->map(fn ($g, $nama) => ['nama' => $nama, 'nights' => (int) $g->sum($nights), 'amount' => (int) $g->sum('amount')])
            ->sortByDesc('nights')->take(5)->values()->all();
    }

    /** Where tickets were bought and hotels booked: the travel agent recorded at booking/issue (master name, else the typed name); none = "Not recorded". */
    private function channels(Collection $issued): array
    {
        $nights = fn ($l) => $l->check_in && $l->check_out ? max((int) abs(Carbon::parse($l->check_in)->diffInDays(Carbon::parse($l->check_out))), 1) : 1;
        $group = fn (Collection $g, bool $hotel) => $g->groupBy(fn ($l) => $l->nama_travel_agent ?: (trim((string) $l->travel_agent_text) ?: 'Not recorded'))
            ->map(fn ($x, $nama) => ['nama' => $nama, 'count' => $hotel ? (int) $x->sum($nights) : $x->count(), 'amount' => (int) $x->sum('amount')])
            ->sortByDesc('amount')->values()->all();

        return [
            'ticket' => $group($issued->where('kind', 'ticket'), false),
            'hotel' => $group($issued->where('kind', 'hotel'), true),
        ];
    }

    /** Lines to hand to finance, cancellations and reschedules. */
    private function finance($tripIds, Carbon $from, Carbon $to): array
    {
        $open = collect();
        foreach ([[TrnDinasTransportPassengerModel::class, 'transport'], [TrnDinasHotelPassengerModel::class, 'hotel']] as [$class, $rel]) {
            $open = $open->concat($class::query()->whereNotNull('issued_at')->whereNull('tanggal_realisasi')
                ->whereHas($rel.'.leg', fn ($q) => $q->whereIn('id_dinas', $tripIds->toBase()))
                ->get($rel === 'transport' ? ['issued_at', 'harga', 'harga_tambahan'] : ['issued_at', 'harga']));
        }
        $oldest = $open->min('issued_at');
        $cancel = TrnDinasCancellationModel::query()->whereIn('id_dinas', $tripIds->toBase())
            ->whereBetween('created_at', [$from, $to])->get();
        $refund = (int) TrnDinasTransportPassengerModel::query()->whereNotNull('biaya_refund')
            ->whereHas('transport.leg', fn ($q) => $q->whereIn('id_dinas', $tripIds->toBase()))
            ->whereBetween('updated_at', [$from, $to])->sum('biaya_refund')
            + (int) TrnDinasHotelPassengerModel::query()->whereNotNull('biaya_refund')
                ->whereHas('hotel.leg', fn ($q) => $q->whereIn('id_dinas', $tripIds->toBase()))
                ->whereBetween('updated_at', [$from, $to])->sum('biaya_refund');
        $reschedules = TrnDinasRescheduleRequestModel::query()->whereIn('id_dinas', $tripIds->toBase())
            ->whereBetween('created_at', [$from, $to])->get(['status', 'biaya_reschedule']);

        return [
            'not_realised' => [
                'lines' => $open->count(),
                'amount' => (int) $open->sum('harga') + (int) $open->sum('harga_tambahan'),
                'oldest_days' => $oldest ? (int) abs(Carbon::parse($oldest)->startOfDay()->diffInDays(Carbon::today())) : null,
            ],
            'cancellations' => [
                'count' => $cancel->count(),
                'pending' => $cancel->whereNull('decided_at')->count(),
                'refund' => $refund,
            ],
            'reschedules' => [
                'count' => $reschedules->count(),
                'waiting_superior' => $reschedules->where('status', 'waiting_superior')->count(),
                'with_om' => $reschedules->whereIn('status', ['waiting_om', 'booking', 'issuing'])->count(),
                'fee' => (int) $reschedules->sum('biaya_reschedule'),
            ],
        ];
    }

    /** @return array<string, string> kode => nama */
    private function company_names(array $codes): array
    {
        if (! $codes) {
            return [];
        }

        return \App\Models\Compat\PerusahaanModel::query()->whereIn('kode', $codes)->pluck('nama', 'kode')->all();
    }

    private function companies(): array
    {
        return \App\Models\Compat\PerusahaanModel::query()->orderBy('nama')->get(['kode', 'nama'])
            ->map(fn ($p) => ['kode' => (string) $p->kode, 'nama' => $p->nama])->values()->all();
    }

    /** @return array<string, string> nik => nama */
    private function people(array $niks): array
    {
        if (! $niks) {
            return [];
        }

        return \App\Models\Compat\BiodataModel::query()->whereIn('nik', $niks)->pluck('nama', 'nik')->all();
    }
}

<?php

namespace App\Services;

use App\Models\MstDinasKelasMaskapaiModel;
use App\Models\MstDinasMediaModel;
use App\Models\MstDinasMetodePembayaranModel;
use App\Models\MstDinasRoomTypeModel;
use App\Models\MstHotelRoomTypeModel;
use App\Models\MstTransportOperatorModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelRoomModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Models\TrnDinasHotelPassengerModel;
use Carbon\Carbon;

// Keep in sync with api-employee-self-service/app/Services/DinasBookingService.php

// OM booking and per-passenger issuing, shared by transport and hotel rows (spec "Approach A"). Guards throw DinasRefusal.
class DinasBookingService
{
    // Office Management = holds a working action of the HRIS web Accommodation & Transport (role, not the organization
    // structure; the user, 10-12-2026). Same keys as api-ess DinasBookingService::OM_KEYS. In HRIS the keys are the User Group buttons.
    public const OM_KEYS = [
        'hris_web.om.ess_transport_accommodation.book',
        'hris_web.om.ess_transport_accommodation.issue',
        'hris_web.om.ess_transport_accommodation.edit',
        'hris_web.om.ess_transport_accommodation.cancel',
        'hris_web.om.ess_transport_accommodation.create_room',
        'hris_web.om.ess_transport_accommodation.cancel_trip',
        'hris_web.om.ess_transport_accommodation.close_trip',
    ];

    public function is_om(string $nik): bool
    {
        return app(AccessKeyService::class)->holds_any($nik, self::OM_KEYS);
    }

    // Only OM may upload booking and ticket files.
    public function refuse_unless_om(string $nik): void
    {
        if (! $this->is_om($nik)) {
            throw DinasRefusal::key('om_only');
        }
    }

    // Booking needs the current revision approved by OM (spec "Statuses"), an active trip and a live row on a live leg.
    public function refuse_unless_bookable(TrnDinasNewModel $trip, $row): void
    {
        (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
        if ($trip->canceled_at || $trip->rejected_at) {
            throw DinasRefusal::key($trip->canceled_at ? 'trip_canceled' : 'trip_rejected');
        }
        if (! $trip->approved_final_at) {
            throw DinasRefusal::key('trip_not_approved');
        }
        if ($row->canceled_at || $row->leg->canceled_at) {
            throw DinasRefusal::key('item_canceled', ['item' => $this->label($row)]);
        }
    }

    /**
     * A rental car has no Book step (UAT OM, 15-12-2026): once the trip is approved Office Management issues it at once, the requester
     * does not answer an offer, and the booking file, ticket file and number are optional.
     */
    public static function direct_issue(TrnDinasTransportModel|TrnDinasHotelModel|null $row): bool
    {
        return $row instanceof TrnDinasTransportModel && $row->kode_transport_type === 'RENTAL';
    }

    /**
     * A partner hotel is one picked from the Hotel master; a typed "other hotel" is not (the user, 15-12-2026). A partner hotel is booked
     * by the Guarantee Letter Office Management sends to it: no traveller confirmation, and the price follows from its invoice.
     */
    public static function partner_hotel(TrnDinasTransportModel|TrnDinasHotelModel|null $row): bool
    {
        return $row instanceof TrnDinasHotelModel && ($row->kode_hotel ?? '') !== '';
    }

    // Issuing also needs the row booked (a rental car is booked by its first issue) and the passenger still on the trip.
    public function refuse_unless_issuable(TrnDinasNewModel $trip, $row, $row_passenger): void
    {
        $this->refuse_unless_bookable($trip, $row);
        if (! $row->booking_at && ! self::direct_issue($row)) {
            throw DinasRefusal::key('book_item_first', ['item' => $this->label($row)]);
        }
        if ($row_passenger->passenger->canceled_at) {
            throw DinasRefusal::key('passenger_removed');
        }
    }

    // Final operator for a transport row: the given one, else the current final one, else the requester's pick.
    public function operator_for(TrnDinasTransportModel $row, ?string $kode_operator): ?string
    {
        $kode_operator = ($kode_operator ?? '') === '' ? ($row->operator_text ? null : ($row->kode_operator ?? $row->kode_operator_requested)) : $kode_operator;
        if ($kode_operator === null) {
            return null;
        }
        $operator = MstTransportOperatorModel::where('kode', $kode_operator)->first();
        if (! $operator) {
            throw DinasRefusal::key('operator_not_found');
        }
        if ($operator->kode_transport_type !== null && $operator->kode_transport_type !== $row->kode_transport_type) {
            throw DinasRefusal::key('operator_wrong_transport_type', ['operator' => $operator->nama, 'type' => $row->transport_type?->nama ?? $row->kode_transport_type]);
        }

        return $kode_operator;
    }

    public const TRAVEL_AGENT_TEXT_MAX = 150;

    // Travel agent of a row as [code, typed text]: a typed name replaces the code, a master pick replaces the text, and neither
    // sent keeps the current pair (clear it through the OM edit). An agent is an active operator with no transport type.
    // Both sent is refused: web sends one or the other. Issue passes $recheck_current = false: an agent saved at Book that has since been
    // deactivated must not block Issue when OM leaves the field alone.
    /** @return array{0: ?string, 1: ?string} */
    public function agent_pair(TrnDinasTransportModel|TrnDinasHotelModel $row, ?string $kode_travel_agent, ?string $travel_agent_text, bool $recheck_current = true): array
    {
        $code = $kode_travel_agent ?? '';
        $text = trim($travel_agent_text ?? '');
        if ($code !== '' && $text !== '') {
            throw DinasRefusal::key('travel_agent_conflict');
        }
        if ($text !== '') {
            if (mb_strlen($text) > self::TRAVEL_AGENT_TEXT_MAX) {
                throw DinasRefusal::key('travel_agent_text_too_long', ['max' => self::TRAVEL_AGENT_TEXT_MAX]);
            }

            return [null, $text];
        }
        if ($code !== '') {
            $this->check_agent($code);

            return [$code, null];
        }
        if ($recheck_current) {
            $this->check_agent($row->kode_travel_agent);
        }

        return [$row->kode_travel_agent, $row->travel_agent_text];
    }

    public function check_agent(?string $kode_travel_agent): void
    {
        if ($kode_travel_agent !== null && ! MstTransportOperatorModel::where('kode', $kode_travel_agent)->where('active', 1)
            ->whereNull('kode_transport_type')->exists()) {
            throw DinasRefusal::key('travel_agent_not_found');
        }
    }

    // The order date OM enters at Book or Re-Book (tanggal_pesan): empty means none, anything else must be a real Y-m-d date.
    public function order_date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = is_string($value) ? trim($value) : '';
        $date = \DateTime::createFromFormat('!Y-m-d', $text);
        if (! $date || $date->format('Y-m-d') !== $text) {
            throw DinasRefusal::key('tanggal_pesan_invalid');
        }

        return $text;
    }

    // The airport / station / port the requester left empty ("Any"): Office Management sets it at Book and Book again (QA 11-12-2026),
    // because every later OM edit of the trip checks the rules with both locations required. $input: origin_location /
    // destination_location; only an empty one is filled (a set one changes through Edit). Refuses while this row still lacks one or
    // a given one does not fit the type and the leg's cities. Other rows of the trip do not block it.
    public function fill_booking_locations(TrnDinasTransportModel $row, array $input): void
    {
        foreach (['origin_location', 'destination_location'] as $key) {
            $value = $input[$key] ?? null;
            if ($value !== null && ! is_string($value)) {
                throw new DinasRefusal($key.' must be text');
            }
            if (is_string($value) && trim($value) !== '' && ($row->{$key} ?? '') === '') {
                $row->{$key} = trim($value);
            }
        }
        if ($refusal = (new DinasRuleService())->booking_location_refusal($row)) {
            throw $refusal;
        }
    }

    // Flight number of an airplane row: empty means none, at most 20 characters. Other transport types have no flight number, so a
    // value sent for one is ignored (the OM form only shows the field for an airplane).
    public function flight_number_for(TrnDinasTransportModel $row, mixed $value): ?string
    {
        if ($row->kode_transport_type !== 'AIRPLANE' || $value === null || $value === '') {
            return null;
        }
        $text = is_string($value) ? trim($value) : null;
        if ($text === null || mb_strlen($text) > 20) {
            throw DinasRefusal::key('flight_number_invalid');
        }

        return $text === '' ? null : $text;
    }

    // Provider typed at Issue for a non-airplane transport row (an airplane keeps its Book-time airline). Returns the new name, or null
    // to keep the current one: nothing sent, empty, unchanged from the prefilled Book value, or an airplane. The name is checked like at Book.
    public function provider_text_for(TrnDinasTransportModel $row, mixed $value): ?string
    {
        if ($row->kode_transport_type === 'AIRPLANE' || ! is_string($value) || trim($value) === '') {
            return null;
        }
        // The form prefills the name shown for the row (typed, master or requested); sending that back is no change.
        $shown = array_filter([$row->operator_text, $row->operator?->nama, $row->operator_requested_text, $row->operator_requested?->nama]);
        if (in_array(mb_strtolower(trim($value)), array_map(fn (string $name): string => mb_strtolower(trim($name)), $shown), true)) {
            return null;
        }
        $probe = clone $row;
        $probe->operator_text = $value;
        $probe->kode_operator = null;
        (new DinasProviderService())->validate($probe);

        return $probe->operator_text;
    }

    // Booking media of a hotel row (mst_dinas_media, e.g. Agoda or an agency; optional). $sent = the request carried the key: a key that
    // is not sent keeps the current value, a sent '' / null clears it.
    public function media_for(TrnDinasHotelModel $row, bool $sent, ?string $kode_dinas_media): ?string
    {
        $kode_dinas_media = $sent ? (($kode_dinas_media ?? '') === '' ? null : $kode_dinas_media) : $row->kode_dinas_media;
        $this->check_media($kode_dinas_media);

        return $kode_dinas_media;
    }

    public function check_media(?string $kode_dinas_media): void
    {
        if ($kode_dinas_media !== null && ! MstDinasMediaModel::where('kode', $kode_dinas_media)->where('active', 1)->exists()) {
            throw DinasRefusal::key('media_not_found');
        }
    }

    // Booking a hotel row needs every room to exist and have a room type. $incoming = the rooms about to be assigned in the same
    // request ([{id, kode_room_type, ...}]); a room with a room type in it counts as typed.
    public function refuse_unless_rooms_typed(TrnDinasHotelModel $row, array $incoming = []): void
    {
        $rooms = $row->rooms()->get();
        $given = collect($incoming)
            ->filter(fn ($item) => is_array($item) && is_scalar($item['id'] ?? null) && ($item['kode_room_type'] ?? '') !== '')
            ->map(fn ($item) => (string) $item['id'])->all();
        $untyped = $rooms->filter(fn ($room) => $room->kode_room_type === null && ! in_array((string) $room->id, $given, true));

        if ($rooms->count() < (int) $row->jumlah_kamar || $untyped->isNotEmpty()) {
            throw DinasRefusal::key('rooms_need_type');
        }
    }

    // Creates the missing empty room rows of a hotel row (jumlah_kamar minus the rooms it already has), so calling it twice adds nothing.
    // OM fills in room type, smoking and breakfast later. Old rows without rooms get jumlah_kamar (1) rooms.
    public function ensure_rooms(TrnDinasHotelModel $row, string $by): void
    {
        $missing = (int) $row->jumlah_kamar - $row->rooms()->count();
        for ($i = 0; $i < $missing; $i++) {
            $this->add_room($row, $by);
        }
    }

    // One new empty room (no room type, breakfast unknown, smoking copied from the requester's preference, 0 when it was never asked);
    // the caller keeps jumlah_kamar in step.
    public function add_room(TrnDinasHotelModel $row, string $by): TrnDinasHotelRoomModel
    {
        $now = Carbon::now();
        $room = new TrnDinasHotelRoomModel();
        $room->id_hotel = $row->id;
        $room->smoking_room = (int) ($row->smoking_requested ?? 0);
        $room->created_at = $now;
        $room->created_by = $by;
        $room->updated_at = $now;
        $room->updated_by = $by;
        $room->save();

        return $room;
    }

    // Checks OM's room input [{id, kode_room_type, smoking_room, breakfast_included}] against the rooms the hotel row has now and
    // returns the room models with the new values set (not saved). A key that is not sent (or '' / null) keeps the current value;
    // every room id must belong to this hotel row. Guard step, so it can run before a file upload.
    public function room_changes(TrnDinasHotelModel $row, array $rooms): array
    {
        $own = $row->rooms()->get()->keyBy('id');
        $changed = [];
        foreach ($rooms as $item) {
            $room = is_array($item) && is_scalar($item['id'] ?? null) ? $own->get($item['id']) : null;
            if (! $room) {
                throw DinasRefusal::key('room_not_in_hotel');
            }
            $kode_room_type = $item['kode_room_type'] ?? null;
            if ($kode_room_type !== null && $kode_room_type !== '') {
                if (! is_string($kode_room_type) || ! MstDinasRoomTypeModel::where('kode', $kode_room_type)->where('active', 1)->exists()) {
                    throw DinasRefusal::key('room_type_not_found');
                }
                if (! MstHotelRoomTypeModel::offers($row->kode_hotel, $kode_room_type)) {
                    throw DinasRefusal::key('hotel_room_type_not_offered');
                }
                $room->kode_room_type = $kode_room_type;
            }
            foreach (['smoking_room', 'breakfast_included'] as $column) {
                $value = is_bool($item[$column] ?? null) ? (int) $item[$column] : ($item[$column] ?? null);
                if ($value === null || $value === '') {
                    continue;
                }
                if (! in_array((string) $value, ['0', '1'], true)) {
                    throw DinasRefusal::key('room_flag_invalid', ['field' => ucfirst(str_replace('_', ' ', $column))], ['field' => $column]);
                }
                $room->{$column} = (int) $value;
            }
            $changed[] = $room;
        }

        return $changed;
    }

    // OM fills in the rooms of a hotel row. Missing empty rooms are created first, so an empty $rooms only creates them.
    public function assign_rooms(TrnDinasHotelModel $row, array $rooms, string $by): void
    {
        (new DinasBookingRoundService())->refuse_offer_change($row);
        $this->ensure_rooms($row, $by);
        $now = Carbon::now();
        foreach ($this->room_changes($row, $rooms) as $room) {
            if (! $room->isDirty()) {
                continue;
            }
            $room->updated_at = $now;
            $room->updated_by = $by;
            $room->save();
        }
    }

    // GL number for the email to the hotel: "<no_gl_urut>/<company inisial>-OM/<roman month>/<year>", e.g. 12/FRL-OM/XI/2026. Made once and
    // never changed, so a repeat call returns the stored one. no_gl_urut is one global counter (never resets, cancelled rows keep
    // theirs): the current max row is locked until the transaction ends so two OMs cannot take the same number (the unique key
    // is the backstop). The caller holds the lock on $row and runs this inside a transaction.
    public function generate_gl(TrnDinasHotelModel $row, TrnDinasNewModel $trip, string $by): array
    {
        $rounds = new DinasBookingRoundService();
        $rounds->refuse_if_booking_pending($row);
        $round = $rounds->ensure_round($row, $by);
        if ($round->canceled_at) {
            throw DinasRefusal::key('rebook_before_new_gl');
        }
        if ($round->no_gl) {
            return ['no_gl' => $round->no_gl, 'no_gl_urut' => $round->no_gl_urut];
        }
        $this->refuse_unless_rooms_typed($row);
        $inisial = PerusahaanModel::where('kode', $trip->kode_perusahaan)->value('inisial');
        // full-api: the HRIS company master has no initials yet; LegacySync filled mst_perusahaan.inisial with the company
        // code, so the code is used (the same as the portal), until HRIS keeps initials of its own
        if (($inisial === null || $inisial === '') && PerusahaanModel::where('kode', $trip->kode_perusahaan)->exists()) {
            $inisial = (string) $trip->kode_perusahaan;
        }
        if ($inisial === null || $inisial === '') {
            throw DinasRefusal::key('company_initials_missing');
        }
        // The singleton exists from SQL installation, so even the first allocation has a real row to lock.
        $counter = \App\Models\TrnDinasGlCounterModel::where('nama', 'hotel_gl')->lockForUpdate()->first();
        if (! $counter) {
            throw DinasRefusal::key('gl_counter_missing');
        }
        $counter->last_value++;
        $counter->updated_at = Carbon::now();
        $counter->save();
        $round->no_gl_urut = $counter->last_value;
        $round->no_gl = $round->no_gl_urut.'/'.$inisial.'-OM/'.$this->roman_month((int) Carbon::now()->format('n')).'/'.Carbon::now()->format('Y');
        $round->gl_at = Carbon::now();
        $round->gl_by = $by;
        $round->updated_by = $by;
        $round->save();
        $rounds->project($row, $round);

        return ['no_gl' => $round->no_gl, 'no_gl_urut' => $round->no_gl_urut];
    }

    // Only a partner hotel has a Guarantee Letter. The GL number is made as soon as every room has a type. A refusal here (rooms still untyped, company without initials) must not
    // fail the room change that triggered it; generate_gl_dinas_hotel still answers with the reason.
    public function generate_gl_when_ready(TrnDinasHotelModel $row, TrnDinasNewModel $trip, string $by): void
    {
        if (! self::partner_hotel($row)) {
            return;
        }
        try {
            $this->generate_gl($row, $trip, $by);
        } catch (DinasRefusal) {
            return;
        }
    }

    // OM enters the arrival time with the supplier's details. Empty leaves the stored value alone.
    public function set_arrival(TrnDinasTransportModel $row, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $date = is_string($value) ? \DateTime::createFromFormat('!Y-m-d H:i:s', $value) : false;
        if (! $date || $date->format('Y-m-d H:i:s') !== $value || $value <= (string) $row->departure_at) {
            throw DinasRefusal::key('arrival_time_invalid');
        }
        $row->arrival_at = $value;
        $row->save();
    }

    private function roman_month(int $month): string
    {
        return ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$month - 1];
    }

    // First supplier booking publishes a pending offer. Replacement is a distinct guarded operation.
    public function book(TrnDinasTransportModel|TrnDinasHotelModel $row, string $path, string $by, ?string $kode_operator = null, ?string $kode_travel_agent = null,
        ?string $tanggal_pesan = null, ?string $kode_dinas_media = null, ?string $operator_text = null, ?string $flight_number = null, ?string $travel_agent_text = null): void
    {
        $service = new DinasBookingRoundService();
        $service->refuse_offer_change($row);
        $round = $service->ensure_round($row, $by);
        if ($round->booking_at || $round->canceled_at) {
            throw DinasRefusal::key('round_already_booked');
        }
        if ($row instanceof TrnDinasTransportModel) {
            $row->kode_operator = $kode_operator;
            $row->operator_text = $operator_text;
            (new DinasProviderService())->validate($row);
            $round->kode_operator = $kode_operator;
            $round->operator_text = $operator_text;
            $round->kode_travel_agent = $kode_travel_agent;
            $round->travel_agent_text = $travel_agent_text;
            $round->tanggal_pesan = $tanggal_pesan;
            $round->flight_number = $flight_number;
        } else {
            $this->check_agent($kode_travel_agent);
            $round->kode_travel_agent = $kode_travel_agent;
            $round->travel_agent_text = $travel_agent_text;
            $round->tanggal_pesan = $tanggal_pesan;
            $round->kode_dinas_media = $kode_dinas_media;
        }
        $round->booking_file_path = $path;
        $round->booking_at = Carbon::now();
        $round->booking_by = $by;
        $round->confirmation_status = 'pending';
        $round->updated_by = $by;
        $round->save();
        $service->project($row, $round);
        $service->event($row, $round, 'offer', $by);
    }

    /**
     * The Guarantee Letter of a partner hotel was sent: the hotel is booked today, every guest is issued at once and nobody answers an
     * offer (legacy_exempt = no confirmation needed). The price stays empty until the invoice. A booking of the earlier flow that nobody
     * issued yet is replaced (a new offer version). $path is the PDF of the letter.
     */
    public function book_by_gl(TrnDinasHotelModel $row, string $path, string $by): TrnDinasBookingRoundModel
    {
        $rounds = new DinasBookingRoundService();
        $rounds->refuse_offer_change($row);
        (new DinasRowChangeRequestService())->refuse_if_pending($row);
        $guests = $row->passengers()->whereHas('passenger', fn ($q) => $q->whereNull('canceled_at'))->get();
        if ($guests->isEmpty()) {
            throw DinasRefusal::key('gl_needs_guest');
        }
        $round = $rounds->ensure_round($row, $by);
        if ($round->canceled_at) {
            throw DinasRefusal::key('rebook_before_new_gl');
        }
        if ($round->booking_at) {
            $round->offer_version++;
        }
        $round->forceFill(['kode_travel_agent' => null, 'travel_agent_text' => null, 'kode_dinas_media' => null,
            'tanggal_pesan' => Carbon::today()->toDateString(), 'booking_file_path' => $path, 'booking_at' => Carbon::now(), 'booking_by' => $by,
            'confirmation_status' => 'legacy_exempt', 'confirmed_at' => null, 'confirmed_by' => null, 'confirmation_note' => null, 'updated_by' => $by])->save();
        $rounds->project($row, $round);
        foreach ($guests as $guest) {
            $guest->forceFill(['issued_at' => Carbon::now(), 'issued_by' => $by, 'updated_at' => Carbon::now(), 'updated_by' => $by])->save();
        }

        return $round;
    }

    /** The letter of a hotel that is already booked by letter was sent again: the newest PDF is the booking file. A guest added since is issued too. */
    public function resend_gl(TrnDinasHotelModel $row, string $path, string $by): TrnDinasBookingRoundModel
    {
        $rounds = new DinasBookingRoundService();
        $rounds->refuse_if_booking_pending($row);
        $round = $rounds->current_round($row);
        if (! $round || ! $round->booking_at || $round->canceled_at) {
            throw DinasRefusal::key('rebook_before_new_gl');
        }
        $round->forceFill(['booking_file_path' => $path, 'updated_by' => $by])->save();
        $rounds->project($row, $round);
        foreach ($row->passengers()->whereNull('issued_at')->whereHas('passenger', fn ($q) => $q->whereNull('canceled_at'))->get() as $guest) {
            $guest->forceFill(['issued_at' => Carbon::now(), 'issued_by' => $by, 'updated_at' => Carbon::now(), 'updated_by' => $by])->save();
        }

        return $round;
    }

    // $number_column: nomor_tiket (transport) or nomor_booking (hotel). $path null keeps the current file.
    // $kode_travel_agent / $travel_agent_text: the travel agent OM chose or typed at Issue (see agent_pair); empty keeps the one saved at Book.
    // $harga null: a rental car issued before its price is known; the realisation then asks for it (the user, 16-12-2026).
    public function issue(TrnDinasTransportPassengerModel|TrnDinasHotelPassengerModel $row_passenger, string $number_column, string $number, ?int $harga, ?string $path, string $by, array $finance = [], ?string $kode_travel_agent = null, ?string $travel_agent_text = null, ?string $operator_text = null, ?string $kode_operator = null): void
    {
        $parent = $row_passenger instanceof TrnDinasTransportPassengerModel ? $row_passenger->transport : $row_passenger->hotel;
        if ((new DinasRescheduleService())->active($parent)) {
            (new DinasRescheduleService())->stage_issue($row_passenger, $number_column, $number, $harga, $path, $by, $finance, $kode_travel_agent, $travel_agent_text, $operator_text, $kode_operator);

            return;
        }
        if (! $parent->booking_at && self::direct_issue($parent)) {
            $this->open_direct($parent, $by);
        }
        $now = Carbon::now();
        foreach ($finance as $column => $value) {
            $row_passenger->{$column} = $value;
        }
        $row_passenger->{$number_column} = $number === '' ? null : $number;
        $row_passenger->harga = $harga;
        $this->recompute_harga_refund($row_passenger);
        if ($path !== null) {
            $row_passenger->file_path = $path;
        }
        $row_passenger->issued_at = $now;
        $row_passenger->issued_by = $by;
        $row_passenger->updated_at = $now;
        $row_passenger->updated_by = $by;
        $row_passenger->save();
        $row = $number_column === 'nomor_tiket' ? $row_passenger->transport : $row_passenger->hotel;
        $rounds = new DinasBookingRoundService();
        $round = $rounds->current_round($row);
        [$agent_code, $agent_text] = $this->agent_pair($row, $kode_travel_agent, $travel_agent_text, false);
        $provider = $row instanceof TrnDinasTransportModel ? $this->provider_for_issue($row, $operator_text, $kode_operator) : null;
        if ($agent_code !== $row->kode_travel_agent || $agent_text !== $row->travel_agent_text || $provider !== null) {
            $round->kode_travel_agent = $agent_code;
            $round->travel_agent_text = $agent_text;
            if ($provider !== null) {
                [$round->kode_operator, $round->operator_text] = $provider;
            }
            $round->updated_by = $by;
            $round->save();
            $rounds->project($row, $round);
        }
        $rounds->event($row, $round, 'issued', $by);
    }

    // The round of a rental car that is issued without a Book step: booked now by the same OM, with the provider the requester asked for
    // (the Issue form may replace it) and nothing to accept (legacy_exempt = no confirmation needed). Issue itself logs the event.
    private function open_direct(TrnDinasTransportModel $row, string $by): void
    {
        $rounds = new DinasBookingRoundService();
        $round = $rounds->ensure_round($row, $by);
        if ($round->canceled_at) {
            throw DinasRefusal::key('round_already_booked');
        }
        (new DinasProviderService())->final_values($row, []);
        $round->kode_operator = $row->kode_operator;
        $round->operator_text = $row->operator_text;
        $round->booking_at = Carbon::now();
        $round->booking_by = $by;
        $round->confirmation_status = 'legacy_exempt';
        $round->updated_by = $by;
        $round->save();
        $rounds->project($row, $round);
    }

    /**
     * The provider entered at Issue as [code, typed name], or null to keep the current one. Only a rental car takes a code here: the
     * other types chose it at Book.
     *
     * @return array{0: ?string, 1: ?string}|null
     */
    public function provider_for_issue(TrnDinasTransportModel $row, mixed $operator_text, ?string $kode_operator): ?array
    {
        if (self::direct_issue($row) && ($kode_operator ?? '') !== '') {
            $code = $this->operator_for($row, $kode_operator);

            return $code === $row->kode_operator && ! $row->operator_text ? null : [$code, null];
        }
        $text = $this->provider_text_for($row, $operator_text);

        return $text === null ? null : [null, $text];
    }

    // Money the company gets back = harga - biaya_refund (never below 0); NULL until both are known.
    public function recompute_harga_refund($row_passenger): void
    {
        $row_passenger->harga_refund = $row_passenger->harga === null || $row_passenger->biaya_refund === null
            ? null
            : max((int) $row_passenger->harga - (int) $row_passenger->biaya_refund, 0);
    }

    // Finance fields OM may send: a sent field replaces the value, '' clears it, an unsent field stays. Hotel has no airline class.
    public function finance_changes(array $input, bool $is_transport): array
    {
        $masters = [
            'kode_dinas_media' => MstDinasMediaModel::class,
            'kode_dinas_metode_pembayaran' => MstDinasMetodePembayaranModel::class,
        ];
        if ($is_transport) {
            $masters['kode_dinas_kelas_maskapai'] = MstDinasKelasMaskapaiModel::class;
        }

        $changes = [];
        foreach ($masters as $column => $class) {
            if (! array_key_exists($column, $input)) {
                continue;
            }
            $value = is_string($input[$column]) ? trim($input[$column]) : $input[$column];
            if ($value === '' || $value === null) {
                $changes[$column] = null;
            } elseif (is_string($value) && $class::where('kode', $value)->where('active', 1)->exists()) {
                $changes[$column] = $value;
            } else {
                throw DinasRefusal::key('finance_master_invalid', ['field' => ucfirst(str_replace('_', ' ', $column))], ['field' => $column]);
            }
        }
        if (array_key_exists('tanggal_realisasi', $input)) {
            $value = is_string($input['tanggal_realisasi']) ? trim($input['tanggal_realisasi']) : $input['tanggal_realisasi'];
            if ($value === '' || $value === null) {
                $changes['tanggal_realisasi'] = null;
            } elseif (is_string($value) && Carbon::hasFormat($value, 'Y-m-d')) {
                $changes['tanggal_realisasi'] = $value;
            } else {
                throw DinasRefusal::key('tanggal_realisasi_invalid');
            }
        }

        return $changes;
    }

    private function label($row): string
    {
        return $row instanceof TrnDinasTransportModel ? 'transport' : 'hotel';
    }
}

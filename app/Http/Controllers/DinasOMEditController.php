<?php

namespace App\Http\Controllers;

use App\Services\DinasProviderService;

use App\Models\ActivityModel;
use App\Models\HotelModel;
use App\Models\Compat\KotaModel;
use App\Models\MstDinasRequestTypeModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\MstDinasTripTypeModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportOperatorModel;
use App\Models\MstTransportTypeModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasHotelRoomModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasActivitySync;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasCancellationService;
use App\Services\DinasCandidateService;
use App\Services\DinasRefusal;
use App\Services\DinasRuleService;
use App\Services\DinasTripFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * OM full edit of a new dinas trip (rule G5): header, guests, legs, transport and hotel rows at any status, booked rows included.
 * Every write re-checks rules B-E on the saved graph (a failure rolls it back), never triggers re-approval (A5 is for requester
 * edits) and re-syncs trn_activity. The employee (nik) never changes. Issued data is edited through the issued_* endpoints.
 */
class DinasOMEditController extends DinasOMController
{
    private const HEADER = ['start_date', 'end_date', 'end_date_estimated', 'purpose', 'deskripsi', 'kode_activity', 'kode_trip_type',
        'kode_route_type', 'kode_request_type', 'kode_perusahaan'];

    private const GUEST = ['guest_name', 'guest_ktp', 'guest_phone', 'guest_gender', 'guest_birth_date', 'passport_number', 'passport_expiry'];

    private const PASSPORT = ['passport_number', 'passport_expiry'];

    private const LEG = ['seq', 'origin_city', 'destination_city', 'departure_date', 'return_date'];

    private const TRANSPORT = ['kode_transport_type', 'kode_operator_requested', 'operator_requested_text', 'operator_text', 'is_extra', 'kode_operator', 'kode_travel_agent', 'travel_agent_text', 'origin_location', 'destination_location',
        'origin_text', 'destination_text', 'departure_at', 'arrival_at', 'return_at', 'deskripsi'];

    private const HOTEL = ['kode_hotel', 'hotel_lainnya', 'jumlah_kamar', 'breakfast_requested', 'smoking_requested', 'kode_dinas_media',
        'check_in', 'check_out', 'deskripsi'];

    private const DATES = ['start_date', 'end_date', 'guest_birth_date', 'passport_expiry', 'departure_date', 'return_date', 'check_in', 'check_out'];

    private const DATETIMES = ['departure_at', 'arrival_at', 'return_at'];

    // On a candidate trip these follow the transports and hotels (DinasCandidateService::sync_dates), or are fixed.
    private const CANDIDATE_HEADER_FIXED = ['start_date', 'end_date', 'end_date_estimated', 'kode_route_type'];

    private const CANDIDATE_LEG_FIXED = ['seq', 'departure_date', 'return_date'];

    //### HEADER ####
    public function update_dinas_header(Request $request)
    {
        return $this->edit_trip($request->input('id', ''), function (TrnDinasNewModel $trip) use ($request) {
            $this->set_fields($trip, $request->all(), $trip->kode_candidate === null ? self::HEADER : array_diff(self::HEADER, self::CANDIDATE_HEADER_FIXED));
            if (! in_array((string) $trip->end_date_estimated, ['0', '1'], true)) {
                throw DinasRefusal::key('end_date_estimated_must_be_0_or_1');
            }
            $this->must_exist(MstDinasTripTypeModel::class, $trip->kode_trip_type, 'Trip type');
            $this->must_exist(MstDinasRouteTypeModel::class, $trip->kode_route_type, 'Route type');
            $this->must_exist(MstDinasRequestTypeModel::class, $trip->kode_request_type, 'Request type');
            $this->must_exist(PerusahaanModel::class, $trip->kode_perusahaan, 'Perusahaan');
            if (! ActivityModel::where('kode', $trip->kode_activity)->where('kategori', 'dinas')->where('is_claim_dinas', 1)->exists()) {
                throw DinasRefusal::key('activity_not_dinas');
            }
            $trip->save();
        }, 'Dinas updated successfully');
    }

    //### PASSENGERS ####
    public function insert_dinas_passenger(Request $request)
    {
        return $this->edit_trip($request->input('id_dinas', ''), function (TrnDinasNewModel $trip, string $nik) use ($request) {
            $guest = new TrnDinasPassengerModel();
            $guest->id_dinas = $trip->id;
            $guest->passenger_type = 'guest';
            if ($trip->kode_candidate === null) {
                $this->set_fields($guest, $request->all(), self::GUEST);
            } else {
                // Only a relative from the family list, no free-typed guest.
                $candidates = new DinasCandidateService();
                $candidates->refuse_if_add_closed($trip);
                $candidates->fill_relative($guest, $trip, $request->input('id_candidate_family'));
                $this->set_fields($guest, $request->all(), self::PASSPORT);
            }
            $guest->created_by = $nik;
            $guest->updated_by = $nik;
            $guest->save();
        }, 'Guest added successfully');
    }

    // Guests: every guest column; the employee row: passport only (identity comes from biodata).
    public function update_dinas_passenger(Request $request)
    {
        $passenger = $this->child(TrnDinasPassengerModel::class, $request->input('id', ''), 'Passenger');

        return $this->edit_trip($passenger->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($request, $passenger) {
            $passenger = TrnDinasPassengerModel::find($passenger->id);
            if ($passenger->canceled_at) {
                throw DinasRefusal::key('guest_removed');
            }
            $this->set_fields($passenger, $request->all(), $passenger->passenger_type === 'employee' ? self::PASSPORT : self::GUEST);
            $passenger->updated_by = $nik;
            $passenger->save();
        }, 'Passenger updated successfully');
    }

    // Removes a guest. Their issued tickets / bookings stay as history; links that were not issued yet are dropped.
    public function delete_dinas_passenger(Request $request)
    {
        $passenger = $this->child(TrnDinasPassengerModel::class, $request->input('id', ''), 'Passenger');

        return $this->edit_trip($passenger->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($passenger) {
            $passenger = TrnDinasPassengerModel::find($passenger->id);
            if ($passenger->passenger_type === 'employee') {
                throw DinasRefusal::key('employee_cannot_be_removed');
            }
            if ($passenger->is_candidate) {
                throw DinasRefusal::key('candidate_cannot_be_removed');
            }
            if ($passenger->canceled_at) {
                throw DinasRefusal::key('this_guest_has_already_been_removed');
            }
            foreach ($trip->destinations as $leg) {
                foreach ($leg->hotels->concat($leg->transports) as $row) {
                    if (! $row->canceled_at && $row->booking_at && $row->passengers->contains('id_passenger', $passenger->id)) {
                        throw DinasRefusal::key('cancel_booking_before_removal', [], data: ['id' => $row->id, 'id_round' => $row->id_current_booking_round]);
                    }
                }
            }
            $passenger->canceled_at = Carbon::now();
            $passenger->canceled_by = $nik;
            $passenger->updated_by = $nik;
            $passenger->save();

            TrnDinasTransportPassengerModel::where('id_passenger', $passenger->id)->whereNull('issued_at')->delete();
            TrnDinasHotelPassengerModel::where('id_passenger', $passenger->id)->whereNull('issued_at')->delete();
        }, 'Guest removed successfully');
    }

    //### DESTINATIONS ####
    // seq empty = after the last leg.
    public function insert_dinas_destination(Request $request)
    {
        return $this->edit_trip($request->input('id_dinas', ''), function (TrnDinasNewModel $trip, string $nik) use ($request) {
            $this->refuse_on_candidate_trip($trip);
            $leg = new TrnDinasDestinationModel();
            $leg->id_dinas = $trip->id;
            $this->set_fields($leg, $request->all(), self::LEG);
            $leg->seq ??= (int) TrnDinasDestinationModel::where('id_dinas', $trip->id)->max('seq') + 1;
            $this->check_leg($leg);
            $leg->created_by = $nik;
            $leg->updated_by = $nik;
            $leg->save();
        }, 'Destination added successfully');
    }

    public function update_dinas_destination(Request $request)
    {
        $leg = $this->child(TrnDinasDestinationModel::class, $request->input('id', ''), 'Destination');

        return $this->edit_trip($leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($request, $leg) {
            $leg = TrnDinasDestinationModel::find($leg->id);
            $this->refuse_canceled($leg, 'destination');
            $this->set_fields($leg, $request->all(), $trip->kode_candidate === null ? self::LEG : array_diff(self::LEG, self::CANDIDATE_LEG_FIXED));
            $this->check_leg($leg);
            $leg->updated_by = $nik;
            $leg->save();
        }, 'Destination updated successfully');
    }

    // Cancels the leg and its rows that are still live.
    public function delete_dinas_destination(Request $request)
    {
        $leg = $this->child(TrnDinasDestinationModel::class, $request->input('id', ''), 'Destination');
        $reason = $this->reason($request);

        return $this->edit_trip($leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($leg, $reason) {
            $this->refuse_on_candidate_trip($trip);
            $leg = TrnDinasDestinationModel::find($leg->id);
            $this->refuse_canceled($leg, 'destination');
            $this->cancel($leg, $nik, $reason);
            foreach (TrnDinasTransportModel::where('id_destination', $leg->id)->whereNull('canceled_at')->get() as $row) {
                $this->cancel($row, $nik, $reason);
            }
            foreach (TrnDinasHotelModel::where('id_destination', $leg->id)->whereNull('canceled_at')->get() as $row) {
                $this->cancel($row, $nik, $reason);
            }
        }, 'Destination canceled successfully');
    }

    //### TRANSPORTS ####
    public function insert_dinas_transport(Request $request)
    {
        $leg = $this->child(TrnDinasDestinationModel::class, $request->input('id_destination', ''), 'Destination');

        return $this->edit_trip($leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($request, $leg) {
            $this->refuse_canceled(TrnDinasDestinationModel::find($leg->id), 'destination');
            (new DinasCandidateService())->refuse_if_add_closed($trip);
            $row = new TrnDinasTransportModel();
            $row->id_destination = $leg->id;
            $this->set_transport($row, $request->all());
            $row->created_by = $nik;
            $row->updated_by = $nik;
            $row->save();
            $this->set_row_passengers($row, TrnDinasTransportPassengerModel::class, 'id_transport', $request->input('passengers'), $trip, $nik, true);
        }, 'Transport added successfully');
    }

    public function update_dinas_transport(Request $request)
    {
        $row = $this->child(TrnDinasTransportModel::class, $request->input('id', ''), 'Transport', 'leg');

        return $this->edit_trip($row->leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($request, $row) {
            $row = TrnDinasTransportModel::find($row->id);
            $this->refuse_canceled($row, 'transport');
            $this->set_transport($row, $request->all());
            $row->updated_by = $nik;
            $row->save();
            $this->set_row_passengers($row, TrnDinasTransportPassengerModel::class, 'id_transport', $request->input('passengers'), $trip, $nik, false);
        }, 'Transport updated successfully');
    }

    public function delete_dinas_transport(Request $request)
    {
        $row = $this->child(TrnDinasTransportModel::class, $request->input('id', ''), 'Transport', 'leg');
        $reason = $this->reason($request);

        return $this->edit_trip($row->leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($row, $reason) {
            $row = TrnDinasTransportModel::find($row->id);
            $this->refuse_canceled($row, 'transport');
            $this->cancel($row, $nik, $reason);
        }, 'Transport canceled successfully');
    }

    //### HOTELS ####
    public function insert_dinas_hotel(Request $request)
    {
        $leg = $this->child(TrnDinasDestinationModel::class, $request->input('id_destination', ''), 'Destination');

        return $this->edit_trip($leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($request, $leg) {
            $this->refuse_canceled(TrnDinasDestinationModel::find($leg->id), 'destination');
            (new DinasCandidateService())->refuse_if_add_closed($trip);
            $row = new TrnDinasHotelModel();
            $row->id_destination = $leg->id;
            $this->set_hotel($row, $request->all());
            $row->created_by = $nik;
            $row->updated_by = $nik;
            $row->save();
            $this->set_row_passengers($row, TrnDinasHotelPassengerModel::class, 'id_hotel', $request->input('passengers'), $trip, $nik, true);
            if ($trip->approved_final_at) {
                (new DinasBookingService())->ensure_rooms($row, $nik);
            }
        }, 'Hotel added successfully');
    }

    public function update_dinas_hotel(Request $request)
    {
        $row = $this->child(TrnDinasHotelModel::class, $request->input('id', ''), 'Hotel', 'leg');

        return $this->edit_trip($row->leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($request, $row) {
            $row = TrnDinasHotelModel::find($row->id);
            $this->refuse_canceled($row, 'hotel');
            $this->set_hotel($row, $request->all());
            $row->updated_by = $nik;
            $row->save();
            $this->set_row_passengers($row, TrnDinasHotelPassengerModel::class, 'id_hotel', $request->input('passengers'), $trip, $nik, false);
        }, 'Hotel updated successfully');
    }

    public function delete_dinas_hotel(Request $request)
    {
        $row = $this->child(TrnDinasHotelModel::class, $request->input('id', ''), 'Hotel', 'leg');
        $reason = $this->reason($request);

        return $this->edit_trip($row->leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($row, $reason) {
            $row = TrnDinasHotelModel::find($row->id);
            $this->refuse_canceled($row, 'hotel');
            $this->cancel($row, $nik, $reason);
        }, 'Hotel canceled successfully');
    }

    //### HOTEL ROOMS ####
    // OM adds / deletes single rooms after approval (before that the requester's jumlah_kamar rules); jumlah_kamar follows the room
    // count. Room type, smoking and breakfast go through assign_dinas_hotel_rooms.
    public function insert_dinas_hotel_room(Request $request)
    {
        $row = $this->child(TrnDinasHotelModel::class, $request->input('id_hotel', ''), 'Hotel', 'leg');

        return $this->edit_trip($row->leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($row) {
            $row = TrnDinasHotelModel::find($row->id);
            $this->refuse_canceled($row, 'hotel');
            if (! $trip->approved_final_at) {
                throw DinasRefusal::key('trip_not_approved');
            }
            $service = new DinasBookingService();
            $service->ensure_rooms($row, $nik);
            if ($row->rooms()->count() >= 50) {
                throw DinasRefusal::key('hotel_room_limit');
            }
            $service->add_room($row, $nik);
            $row->jumlah_kamar = $row->rooms()->count();
            $row->updated_by = $nik;
            $row->save();
        }, 'Hotel room added successfully');
    }

    public function delete_dinas_hotel_room(Request $request)
    {
        $room = $this->child(TrnDinasHotelRoomModel::class, $request->input('id', ''), 'Room', 'hotel.leg');

        return $this->edit_trip($room->hotel->leg->id_dinas, function (TrnDinasNewModel $trip, string $nik) use ($room) {
            $room = TrnDinasHotelRoomModel::find($room->id);
            if (! $room) {
                throw DinasRefusal::key('room_not_found');
            }
            $row = TrnDinasHotelModel::find($room->id_hotel);
            $this->refuse_canceled($row, 'hotel');
            if ($row->booking_at) {
                throw DinasRefusal::key('booked_hotel_rooms_locked');
            }
            if ($row->rooms()->count() <= 1) {
                throw DinasRefusal::key('hotel_needs_a_room');
            }
            $room->delete();
            $row->jumlah_kamar = $row->rooms()->count();
            $row->updated_by = $nik;
            $row->save();
            // The removed room may have been the last one without a type.
            (new \App\Services\DinasBookingService())->generate_gl_when_ready($row, $trip, $nik);
        }, 'Hotel room deleted successfully');
    }

    //### HELPERS ####
    // One OM edit in a transaction: lock the trip, $change($trip, $nik) saves, then on the reloaded graph origin_city follows the
    // first leg, rules B-E must hold (else rollback) and trn_activity is re-synced.
    protected function edit_trip($id, callable $change, string $message)
    {
        $nik = $this->getNik(request()->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($nik));

        $this->in_transaction(function () use ($id, $change, $nik) {
            $trip = $this->lock_trip($id);
            $this->refuse_if_closed($trip);
            (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
            $rounds = new DinasBookingRoundService();
            $before_offers = $rounds->offer_inventory($trip);
            $change($trip, $nik);

            $trip = TrnDinasNewModel::with(array_merge(DinasTripFormatter::DETAIL_WITH, [
                'destinations.transports.passengers.passenger', 'destinations.hotels.passengers.passenger',
            ]))->find($trip->id);
            if ($trip->kode_candidate !== null) {
                (new DinasCandidateService())->sync_dates($trip);
            }
            $rules = new DinasRuleService();
            $first = $rules->legs($trip)->first();
            if ($first) {
                $trip->origin_city = $first->origin_city;
            }
            $trip->updated_at = Carbon::now();
            $trip->updated_by = $nik;
            $trip->save();

            if ($error = $rules->check($trip, om: true)) {
                throw $error;
            }
            $rounds->reconcile_offers($trip, $before_offers, $nik);
            (new DinasActivitySync())->sync($trip, $nik);
        }, 'Failed to update dinas');

        $res['message'] = $message;

        return $this->jsonTrue($res);
    }

    // A candidate trip is one destination, all the way.
    private function refuse_on_candidate_trip(TrnDinasNewModel $trip): void
    {
        if ($trip->kode_candidate !== null) {
            throw DinasRefusal::key('candidate_single_destination');
        }
    }

    // A child row by id (outside the transaction, to find its trip), or a jsonFalse exit.
    private function child(string $class, $id, string $label, ?string $with = null)
    {
        if ($id === '' || $id === null) {
            $this->jsonFalse(['message' => 'Id is required!']);
        }
        $row = $class::with($with ? [$with] : [])->where('id', $id)->first();
        if (! $row) {
            $this->jsonFalse(['message' => $label.' not found']);
        }

        return $row;
    }

    // Copies the sent $columns ('' = NULL); dates must be Y-m-d, datetimes Y-m-d H:i[:s].
    private function set_fields($model, array $input, array $columns): void
    {
        foreach ($columns as $column) {
            if (! array_key_exists($column, $input)) {
                continue;
            }
            $value = is_string($input[$column]) ? trim($input[$column]) : $input[$column];
            $value = $value === '' ? null : $value;

            if ($value !== null && in_array($column, self::DATES, true)) {
                $date = \DateTime::createFromFormat('!Y-m-d', (string) $value);
                if (! $date || $date->format('Y-m-d') !== $value) {
                    throw DinasRefusal::key('field_must_be_date', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
                }
            }
            if ($value !== null && in_array($column, self::DATETIMES, true)) {
                if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', (string) $value) || ! strtotime((string) $value)) {
                    throw DinasRefusal::key('field_must_be_datetime', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
                }
                $value = Carbon::parse($value)->format('Y-m-d H:i:s');
            }
            if ($column === 'seq' && $value !== null && ! preg_match('/^\d+$/', (string) $value)) {
                throw DinasRefusal::key('seq_must_be_whole_number');
            }
            $model->{$column} = $value;
        }
    }

    private function set_transport(TrnDinasTransportModel $row, array $input): void
    {
        $this->set_fields($row, $input, self::TRANSPORT);
        (new DinasProviderService())->validate($row);
        $this->must_exist(MstTransportTypeModel::class, $row->kode_transport_type, 'Transport type');
        $this->must_exist(MstTransportOperatorModel::class, $row->kode_operator_requested, 'Operator', true);
        $this->must_exist(MstTransportOperatorModel::class, $row->kode_operator, 'Operator', true);
        $this->settle_travel_agent($row, $input);
        $this->must_exist(MstTransportLocationModel::class, $row->origin_location, 'Origin location', true);
        $this->must_exist(MstTransportLocationModel::class, $row->destination_location, 'Destination location', true);
        if (! $row->departure_at) {
            throw DinasRefusal::key('departure_time_is_required');
        }
    }

    // A typed agent and a master agent exclude each other: the one sent in this edit wins, '' on both clears the agent.
    private function settle_travel_agent(TrnDinasTransportModel $row, array $input): void
    {
        $text_sent = array_key_exists('travel_agent_text', $input);
        $code_sent = array_key_exists('kode_travel_agent', $input);
        if ($row->kode_travel_agent !== null && $row->travel_agent_text !== null) {
            if ($code_sent && $text_sent) {
                throw DinasRefusal::key('travel_agent_conflict');
            }
            if ($text_sent) {
                $row->kode_travel_agent = null;
            } else {
                $row->travel_agent_text = null;
            }
        }
        if ($row->travel_agent_text !== null && mb_strlen($row->travel_agent_text) > DinasBookingService::TRAVEL_AGENT_TEXT_MAX) {
            throw DinasRefusal::key('travel_agent_text_too_long', ['max' => DinasBookingService::TRAVEL_AGENT_TEXT_MAX]);
        }
        (new DinasBookingService())->check_agent($row->kode_travel_agent);
    }

    private function set_hotel(TrnDinasHotelModel $row, array $input): void
    {
        $this->set_fields($row, $input, self::HOTEL);
        $this->must_exist(HotelModel::class, $row->kode_hotel, 'Hotel', true);
        $this->check_room_types($row);
        (new DinasBookingService())->check_media($row->kode_dinas_media);
        if (! $row->exists && $row->smoking_requested === null) {
            $row->smoking_requested = 0;
        }
        if (! $row->check_in || ! $row->check_out) {
            throw DinasRefusal::key('check_in_and_check_out_are_required');
        }
    }

    // Room count is a whole number 1..50 and is frozen once rooms exist (OM then adds / deletes single rooms);
    // breakfast and smoking flags are 0 or 1 (booleans accepted); a new hotel without a smoking preference gets 0, an old one keeps NULL. Room types are set per room, not on the hotel row.
    private function check_room_types(TrnDinasHotelModel $row): void
    {
        $rooms = filter_var($row->jumlah_kamar, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($rooms === false) {
            throw DinasRefusal::key('jumlah_kamar_invalid');
        }
        if ($row->exists && $row->isDirty('jumlah_kamar') && $row->rooms()->exists()) {
            throw DinasRefusal::key('jumlah_kamar_locked_edit_rooms');
        }
        $row->jumlah_kamar = $rooms;
        foreach (['breakfast_requested', 'smoking_requested'] as $column) {
            $value = is_bool($row->{$column}) ? (int) $row->{$column} : $row->{$column};
            if ($value !== null && ! in_array((string) $value, ['0', '1'], true)) {
                throw DinasRefusal::key('field_must_be_0_or_1', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
            }
            $row->{$column} = $value === null ? null : (int) $value;
        }
    }

    private function check_leg(TrnDinasDestinationModel $leg): void
    {
        $this->must_exist(KotaModel::class, $leg->origin_city, 'Origin city');
        $this->must_exist(KotaModel::class, $leg->destination_city, 'Destination city');
        // Only a city the leg is newly given: an old trip that still holds an inactive city (Jakarta Utara) stays editable.
        if (! $leg->exists || $leg->isDirty('origin_city')) {
            $this->must_be_active_city($leg->origin_city, 'Origin city');
        }
        if (! $leg->exists || $leg->isDirty('destination_city')) {
            $this->must_be_active_city($leg->destination_city, 'Destination city');
        }
        if (! $leg->departure_date) {
            throw DinasRefusal::key('departure_date_is_required');
        }
    }

    // $ids: trip passenger ids. Required on insert; on update only when sent. Dropping an issued passenger is refused (cancel
    // the row instead).
    private function set_row_passengers($row, string $class, string $foreign_key, $ids, TrnDinasNewModel $trip, string $nik, bool $required): void
    {
        if ($ids === null && ! $required) {
            return;
        }
        if (! is_array($ids) || ! $ids) {
            throw DinasRefusal::key('passengers_required');
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $on_trip = TrnDinasPassengerModel::where('id_dinas', $trip->id)->whereNull('canceled_at')->whereIn('id', $ids)->pluck('id')->all();
        if (count($on_trip) !== count($ids)) {
            throw DinasRefusal::key('passengers_must_be_on_trip');
        }

        $current = $class::where($foreign_key, $row->id)->get()->keyBy('id_passenger');
        // Putting someone new on a row counts as adding, so the 30-day limit cannot be bypassed through an existing row.
        if (collect($ids)->diff($current->keys())->isNotEmpty()) {
            (new DinasCandidateService())->refuse_if_add_closed($trip);
        }
        foreach ($current as $id_passenger => $link) {
            if (! in_array($id_passenger, $ids, true)) {
                if ($row->booking_at && ! $row->canceled_at) {
                    throw DinasRefusal::key('cancel_booking_before_removal', [], data: ['id_round' => $row->id_current_booking_round]);
                }
                if ($link->issued_at) {
                    throw DinasRefusal::key('issued_passenger_cannot_leave_row');
                }
                $link->delete();
            }
        }
        foreach ($ids as $id_passenger) {
            if (! isset($current[$id_passenger])) {
                $link = new $class();
                $link->{$foreign_key} = $row->id;
                $link->id_passenger = $id_passenger;
                $link->created_by = $nik;
                $link->updated_by = $nik;
                $link->save();
            }
        }
    }

    private function must_exist(string $class, $kode, string $label, bool $nullable = false): void
    {
        if ($kode === null && $nullable) {
            return;
        }
        if ($kode === null || ! $class::where('kode', $kode)->exists()) {
            throw DinasRefusal::key('lookup_not_found', ['arg1' => $label]);
        }
    }

    private function refuse_canceled($model, string $label): void
    {
        if ($model->canceled_at) {
            throw DinasRefusal::key('item_canceled', ['item' => $label]);
        }
    }

    private function cancel($model, string $nik, ?string $reason): void
    {
        if ($model instanceof TrnDinasTransportModel || $model instanceof TrnDinasHotelModel) {
            (new DinasCancellationService())->refuse_removal($model, $nik, $reason);
        }
        $model->canceled_at = Carbon::now();
        $model->canceled_by = $nik;
        $model->canceled_reason = $reason;
        $model->updated_by = $nik;
        $model->save();
    }

    private function reason(Request $request): ?string
    {
        $reason = trim((string) $request->input('reason', ''));

        return $reason === '' ? null : $reason;
    }
}

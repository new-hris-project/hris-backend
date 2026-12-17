<?php

// Keep in sync with api-employee-self-service/app/Services/DinasRuleService.php

namespace App\Services;

use App\Models\Compat\BiodataModel;
use App\Models\HotelModel;
use App\Models\Compat\KotaModel;
use App\Models\Compat\ProvinsiModel;
use App\Models\MstTransportLocationCityModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportOperatorModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasHotelModel;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Structural rules B-E of the new dinas flow (docs/superpowers/specs/2026-10-31-dinas-flow-baru-design.md, "Rules"), plus the
 * passenger rules. Pure checks: nothing is written. Rule F (clashes) lives in DinasBlockService, rule G (who may edit what) in the
 * controllers.
 *
 * Graph contract: the trip carries its header columns and the relations route_type, trip_type, request_type, passengers,
 * destinations, destinations.transports (+ transport_type, passengers.passenger) and destinations.hotels (+ passengers.passenger).
 * Saved trips may lazy-load them; a trip being created sets them with setRelation(), and its passenger rows are matched by object
 * (they have no id yet). Canceled legs, rows and removed guests are ignored.
 */
class DinasRuleService
{
    private const INDONESIA = 'INA';
    private const NO_COUNTRY = '000';

    public const NATIONAL = 'NATIONAL';

    public const REGIONAL = 'REGIONAL';

    /** Returns the first broken rule as a message, or null when the trip is valid. $is_create adds the create-only checks. */
    public function check(TrnDinasNewModel $trip, bool $is_create = false, bool $om = false, array $existing_dates = []): ?DinasRefusal
    {
        return $this->check_header($trip, $is_create)
            ?? $this->check_passengers($trip)
            ?? $this->check_candidate_trip($trip)
            ?? $this->check_legs($trip, $is_create)
            ?? $this->check_trip_type($trip)
            ?? $this->check_domestic_area($trip)
            ?? ($is_create ? $this->check_international_cities($trip) : null)
            ?? $this->check_request_type($trip)
            ?? $this->check_transports($trip, $om, $existing_dates)
            ?? $this->check_hotels($trip, $om, $existing_dates);
    }

    /** Preserve only already-saved OM-wide dates, never newly proposed requester dates. */
    public function preserved_date_windows(TrnDinasNewModel $trip): array
    {
        $preserved = [];
        $legs = $this->legs($trip);
        foreach ($legs as $index => $leg) {
            foreach ($this->transports($leg)->concat($this->hotels($leg)) as $row) {
                $dates = $this->row_dates($row);
                $calendarDates = array_filter(array_map(fn (mixed $value): ?string => $this->date($value), $dates));
                if ($row->exists && ! $this->out_of_range($row, $trip) && $calendarDates !== []
                    && (min($calendarDates) < $this->date($leg->departure_date) || max($calendarDates) > $this->window_end($legs, $index, $trip))) {
                    $preserved[$this->date_key($row)] = $dates;
                }
            }
        }

        return $preserved;
    }

    private function date_key(TrnDinasTransportModel|TrnDinasHotelModel $row): string
    {
        return ($row instanceof TrnDinasTransportModel ? 'transport:' : 'hotel:').$row->id;
    }

    private function row_dates(TrnDinasTransportModel|TrnDinasHotelModel $row): array
    {
        return $row instanceof TrnDinasTransportModel ? [$row->departure_at, $row->return_at] : [$row->check_in, $row->check_out];
    }

    private function uses_trip_dates(TrnDinasTransportModel|TrnDinasHotelModel $row, bool $om, array $existing): bool
    {
        return $om || (isset($existing[$this->date_key($row)]) && $existing[$this->date_key($row)] === $this->row_dates($row));
    }

    /** Rule G3: a transport / hotel row with dates outside start_date..end_date (shown to OM, never refused). */
    public function out_of_range($row, TrnDinasNewModel $trip): bool
    {
        $start = $this->date($trip->start_date);
        $end = $this->date($trip->end_date);

        $dates = isset($row->check_in)
            ? [$this->date($row->check_in), $this->date($row->check_out)]
            : [$this->date($row->departure_at), $this->date($row->return_at)];

        foreach (array_filter($dates) as $date) {
            if ($date < $start || $date > $end) {
                return true;
            }
        }
        return false;
    }

    /** Non-canceled legs ordered by seq. */
    public function legs(TrnDinasNewModel $trip): Collection
    {
        return $trip->destinations->whereNull('canceled_at')->sortBy('seq')->values();
    }

    /** Passengers not removed from the trip. */
    public function passengers(TrnDinasNewModel $trip): Collection
    {
        return $trip->passengers->whereNull('canceled_at')->values();
    }

    // True when the KTP number (digits only) is on file for an employee who has not resigned.
    private function ktp_of_active_employee(string $ktp): bool
    {
        $ktp = preg_replace('/\D/', '', $ktp);
        if ($ktp === '') {
            return false;
        }
        // full-api: the KTP of HRIS (employee_details id_card, number kept as a hash), employee not resigned
        $hash = app(\App\Services\Hris\SensitiveData::class)->hash('employee:id_card', $ktp);

        return \Illuminate\Support\Facades\DB::connection('hris')->table('employee_details as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where('d.section', 'id_card')->where('d.is_active', true)->where('d.number_hash', $hash)->whereRaw('LOWER(d.type_code) = ?', ['ktp'])
            ->whereNull('e.resign_date')->exists();
    }

    /** Job level as a number, same math as ESS get_hotel: A1 = 101, C5 = 305, J = 1000. */
    public function job_level_value(?string $kode): ?int
    {
        if ($kode === null || $kode === '') {
            return null;
        }
        return (ord(strtoupper($kode)[0]) - 64) * 100 + intval(substr($kode, 1));
    }

    // E7: a hotel with no job levels at all is open to everyone, one with a single level set (or a range) must contain the employee's level.
    public function hotel_fits_level(HotelModel $hotel, int $level): bool
    {
        $from = $this->job_level_value($hotel->from_job_level);
        $to = $this->job_level_value($hotel->to_job_level);
        if ($from === null && $to === null) {
            return true;
        }
        return $from !== null && $to !== null && $level >= $from && $level <= $to;
    }

    private function check_header(TrnDinasNewModel $trip, bool $is_create): ?DinasRefusal
    {
        $route = $trip->route_type;
        if (!$route || !$trip->trip_type || !$trip->request_type) {
            return DinasRefusal::key('trip_type_route_type_and_request_type_are_required');
        }
        if ($is_create && (!$route->active || !$trip->trip_type->active || !$trip->request_type->active)) {
            return DinasRefusal::key('trip_type_route_type_or_request_type_is_no_longer_active');
        }

        $start = $this->date($trip->start_date);
        $end = $this->date($trip->end_date);
        if (!$start || !$end) {
            return DinasRefusal::key('start_date_and_end_date_are_required_2');
        }
        if ($start > $end) {
            return DinasRefusal::key('start_date_must_not_be_after_end_date');
        }
        if ($trip->end_date_estimated && !$route->end_date_estimable) {
            return DinasRefusal::key('end_date_can_only_be_estimated_for_route_type_value', ['arg1' => ($route->nama)]);
        }
        if (trim((string)$trip->purpose) === '') {
            return DinasRefusal::key('purpose_is_required_2');
        }
        return null;
    }

    private function check_passengers(TrnDinasNewModel $trip): ?DinasRefusal
    {
        $employees = $trip->passengers->where('passenger_type', 'employee');
        $guests = $this->passengers($trip)->where('passenger_type', 'guest');
        if ($trip->employee_travels === 0) {
            // Guest trip: nik is the sponsor, only guests travel.
            if ($employees->isNotEmpty()) {
                return DinasRefusal::key('a_guest_trip_has_no_employee_passenger');
            }
            if ($guests->isEmpty()) {
                return DinasRefusal::key('a_guest_trip_needs_at_least_one_guest');
            }
        } else {
            if ($employees->count() !== 1) {
                return DinasRefusal::key('a_trip_has_exactly_one_employee_passenger');
            }
            $employee = $employees->first();
            if ($employee->nik !== $trip->nik) {
                return DinasRefusal::key('the_employee_passenger_must_be_the_travelling_employee');
            }
            if ($employee->canceled_at) {
                return DinasRefusal::key('the_employee_cannot_be_removed_from_the_trip');
            }
            if ($guests->isNotEmpty()) {
                return DinasRefusal::key('guests_are_only_allowed_on_a_guest_trip');
            }
        }

        $is_candidate_trip = $trip->kode_candidate !== null;
        foreach ($guests as $guest) {
            $name = trim((string)$guest->guest_name);
            if ($name === '') {
                return DinasRefusal::key('guest_name_is_required');
            }
            // A candidate trip tracks only the candidate, and once their NIK is posted their own KTP belongs to an employee.
            if (!$is_candidate_trip) {
                if (trim((string)$guest->guest_ktp) === '') {
                    return DinasRefusal::key('guest_value_ktp_number_is_required', ['arg1' => ($name)]);
                }
                if (trim((string)$guest->guest_phone) === '') {
                    return DinasRefusal::key('guest_value_phone_number_is_required', ['arg1' => ($name)]);
                }
                if ($this->ktp_of_active_employee((string)$guest->guest_ktp)) {
                    return DinasRefusal::key('guest_value_the_ktp_number_belongs_to_an_employee_create_the', ['arg1' => ($name)]);
                }
            }
            if ($guest->nik) {
                return DinasRefusal::key('guest_value_cannot_have_a_nik', ['arg1' => ($name)]);
            }
            if ($guest->guest_gender !== null && !in_array($guest->guest_gender, ['P', 'L'], true)) {
                return DinasRefusal::key('guest_value_gender_must_be_p_or_l', ['arg1' => ($name)]);
            }
        }

        if ($trip->trip_type->is_international) {
            $flight_passengers = $this->legs($trip)->flatMap(fn ($leg) => $this->transports($leg))
                ->filter(fn ($row) => $row->kode_transport_type === 'AIRPLANE')
                ->flatMap(fn ($row) => $this->row_passengers($row)->pluck('passenger'));
            foreach ($flight_passengers as $passenger) {
                $name = $this->passenger_name($passenger);
                if (trim((string) $passenger->passport_number) === '' || ! $this->date($passenger->passport_expiry)) {
                    return DinasRefusal::key('flight_passport_required', ['name' => $name]);
                }
                if ($this->date($passenger->passport_expiry) < $this->date($trip->end_date)) {
                    return DinasRefusal::key('flight_passport_expired', ['name' => $name]);
                }
            }
        }

        foreach ($trip->passengers as $passenger) {
            if (!in_array($passenger->passenger_type, ['employee', 'guest'], true)) {
                return DinasRefusal::key('passenger_type_must_be_employee_or_guest');
            }
        }
        return null;
    }

    // One-way relocation for the candidate and/or existing recruitment relatives. The flag also drives the candidate's unique key.
    private function check_candidate_trip(TrnDinasNewModel $trip): ?DinasRefusal
    {
        if ($trip->kode_candidate === null) {
            return null;
        }
        $candidate_travels = ($trip->candidate_travels ?? 1) === 1;
        $passengers = $this->passengers($trip);
        if ($passengers->where('is_candidate', 1)->count() !== ($candidate_travels ? 1 : 0)) {
            return DinasRefusal::key('candidate_passengers_must_match_candidate_travels');
        }
        if ($passengers->isEmpty() || $passengers->contains(fn (mixed $passenger): bool => ! $passenger->is_candidate && ! $passenger->id_candidate_family)) {
            return DinasRefusal::key('candidate_trip_only_recruitment_passengers');
        }
        if ($trip->route_type->kode !== 'SINGLE') {
            return DinasRefusal::key('a_candidate_trip_must_be_a_single_trip');
        }
        $legs = $this->legs($trip);
        if ($legs->count() !== 1) {
            return DinasRefusal::key('a_candidate_trip_has_exactly_one_destination');
        }
        $has_transport = $this->transports($legs->first())->contains(fn (mixed $row): bool => (bool) $row->transport_type?->is_intercity
            && $this->row_passengers($row)->contains(fn (mixed $row_passenger): bool => $candidate_travels
                ? (bool) $row_passenger->passenger->is_candidate : (bool) $row_passenger->passenger->id_candidate_family));
        if (!$has_transport) {
            return $candidate_travels ? DinasRefusal::key('the_candidate_must_keep_an_intercity_transport_change_its_date')
                : DinasRefusal::key('family_must_keep_intercity_transport');
        }
        return null;
    }

    // Rule B.
    private function check_legs(TrnDinasNewModel $trip, bool $is_create): ?DinasRefusal
    {
        $route = $trip->route_type;
        $legs = $this->legs($trip);
        $start = $this->date($trip->start_date);
        $end = $this->date($trip->end_date);

        if ($legs->count() < max(1, (int)$route->min_legs)) {
            return DinasRefusal::key('route_type_value_needs_at_least_value_destination_s', ['arg1' => ($route->nama), 'arg2' => (max(1, (int)$route->min_legs))]);
        }
        if ($legs->pluck('seq')->unique()->count() !== $legs->count()) {
            return DinasRefusal::key('destination_order_seq_must_be_unique');
        }
        if ($legs->first()->origin_city !== $trip->origin_city) {
            return DinasRefusal::key('the_first_destination_must_start_from_the_origin_city');
        }

        $previous = null;
        foreach ($legs as $leg) {
            $label = __('domain.destination_value_5fa13c', ['arg1' => ($leg->seq)]);
            $departure = $this->date($leg->departure_date);
            if (!$leg->origin_city || !$leg->destination_city || !$departure) {
                return DinasRefusal::key('value_origin_city_destination_city_and_departure_date_are', ['arg1' => (rtrim($label))]);
            }
            if ($leg->origin_city === $leg->destination_city) {
                return DinasRefusal::key('value_origin_and_destination_city_must_differ', ['arg1' => (rtrim($label))]);
            }
            if ($departure < $start || $departure > $end) {
                return DinasRefusal::key('value_departure_date_must_be_inside_the_trip_dates', ['arg1' => (rtrim($label))]);
            }
            if ($previous) {
                if ($previous->destination_city !== $leg->origin_city) {
                    return DinasRefusal::key('value_must_start_where_the_previous_destination_ends', ['arg1' => (rtrim($label))]);
                }
                if ($departure < $this->date($previous->departure_date)) {
                    return DinasRefusal::key('value_departure_date_must_not_be_before_the_previous_destination', ['arg1' => (rtrim($label))]);
                }
                // Multi trip: the previous destination's end date (return_date), when given, is the earliest next departure.
                $previous_end = $this->date($previous->return_date);
                if ($previous_end && $departure < $previous_end) {
                    return DinasRefusal::key('value_departure_date_must_not_be_before_the_previous_end_date', ['arg1' => (rtrim($label))]);
                }
            }

            if ($route->is_round_trip) {
                $return = $this->date($leg->return_date);
                if (!$return) {
                    return DinasRefusal::key('value_return_date_is_required_for_a_round_trip', ['arg1' => (rtrim($label))]);
                }
                if ($return < $departure || $return > $end) {
                    return DinasRefusal::key('value_return_date_must_be_between_the_departure_date_and_the', ['arg1' => (rtrim($label))]);
                }
            } elseif ($leg->return_date) {
                // Multi trip (2026-11-23): every destination may have an end date, except one back at the origin city (the way home).
                $is_multi = (int) $route->min_legs > 1;
                if (!$is_multi || $leg->destination_city === $trip->origin_city) {
                    return DinasRefusal::key('value_return_date_is_only_for_a_round_trip', ['arg1' => (rtrim($label))]);
                }
                $return = $this->date($leg->return_date);
                if ($return < $departure || $return > $end) {
                    return DinasRefusal::key('value_return_date_must_be_between_the_departure_date_and_the', ['arg1' => (rtrim($label))]);
                }
            }
            $previous = $leg;
        }

        if ($route->is_round_trip) {
            if ($legs->count() !== 1) {
                return DinasRefusal::key('a_round_trip_has_exactly_one_destination');
            }
            if ($this->date($legs->first()->return_date) !== $end) {
                return DinasRefusal::key('a_round_trip_ends_on_its_return_date');
            }
        }
        if ($is_create && $route->must_return_to_origin && $legs->last()->destination_city !== $trip->origin_city) {
            return DinasRefusal::key('route_type_value_must_end_back_at_the_origin_city', ['arg1' => ($route->nama)]);
        }
        return null;
    }

    // Rule C: country of a city = mst_kota.kode_provinsi -> mst_provinsi.kode_negara; no province / country 000 = domestic.
    private function check_trip_type(TrnDinasNewModel $trip): ?DinasRefusal
    {
        $cities = $this->legs($trip)->flatMap(fn($leg) => [$leg->origin_city, $leg->destination_city])->unique()->values();
        $kota = $this->kota($cities->all());

        foreach ($cities as $city) {
            if (!isset($kota[$city])) {
                return DinasRefusal::key('city_value_not_found', ['arg1' => ($city)]);
            }
        }

        $abroad = $cities->contains(function ($city) use ($kota) {
            $negara = $kota[$city]->kode_negara;
            return $negara !== null && $negara !== self::INDONESIA && $negara !== self::NO_COUNTRY;
        });

        if ($trip->trip_type->is_international && !$abroad) {
            return DinasRefusal::key('an_international_trip_needs_at_least_one_destination_outside');
        }
        if (!$trip->trip_type->is_international && $abroad) {
            return DinasRefusal::key('a_domestic_trip_cannot_have_a_destination_outside_indonesia');
        }
        return null;
    }

    // Rule C2: domestic area (docs/sql/2026-11-16-dinas-domestic-area.sql). NATIONAL: every city is offered on a National trip
    // (mst_kota.is_kota_besar) and the trip does not stay inside one province. REGIONAL: every city is in one province and offered on
    // a Regional trip (mst_kota.tampil_regional). NULL: no area rules (trips from before the column, clients that do not send it).
    private function check_domestic_area(TrnDinasNewModel $trip): ?DinasRefusal
    {
        $area = $trip->domestic_area;
        if ($area === null || $area === '') {
            return null;
        }
        if ($trip->trip_type->is_international) {
            return DinasRefusal::key('an_international_trip_has_no_domestic_area');
        }
        if (!in_array($area, [self::NATIONAL, self::REGIONAL], true)) {
            return DinasRefusal::key('domestic_area_must_be_national_or_regional');
        }

        /** @var Collection<int, string> $cities */
        $cities = $this->legs($trip)->flatMap(fn($leg) => [$leg->origin_city, $leg->destination_city])->filter()->unique()->values();
        $kota = $this->kota($cities->all());
        $provinces = $cities->map(fn(string $city): ?string => $kota[$city]->kode_provinsi ?? null)->unique()->values();

        foreach ($cities as $city) {
            $row = $kota[$city] ?? null;
            if ($area === self::NATIONAL && (int)($row->is_kota_besar ?? 0) !== 1) {
                return DinasRefusal::key('city_value_is_not_offered_on_a_national_trip', ['arg1' => ($row->nama ?? $city)]);
            }
            if ($area === self::REGIONAL && (int)($row->tampil_regional ?? 0) !== 1) {
                return DinasRefusal::key('city_value_is_not_offered_on_a_regional_trip', ['arg1' => ($row->nama ?? $city)]);
            }
        }
        if ($area === self::NATIONAL && $provinces->count() === 1) {
            return DinasRefusal::key('a_national_trip_cannot_stay_inside_one_province');
        }
        if ($area === self::REGIONAL && $provinces->count() > 1) {
            return DinasRefusal::key('a_regional_trip_stays_inside_one_province');
        }
        return null;
    }

    // Rule C3 (2026-11-23): a new International trip only uses big cities (mst_kota.is_kota_besar), in Indonesia and abroad,
    // the same list GET get_city?area=international offers. Create only: trips made before keep their cities when edited.
    private function check_international_cities(TrnDinasNewModel $trip): ?DinasRefusal
    {
        if (!$trip->trip_type->is_international) {
            return null;
        }
        $cities = $this->legs($trip)->flatMap(fn($leg) => [$leg->origin_city, $leg->destination_city])->filter()->unique()->values();
        $kota = $this->kota($cities->all());
        foreach ($cities as $city) {
            $row = $kota[$city] ?? null;
            if ((int)($row->is_kota_besar ?? 0) !== 1) {
                return DinasRefusal::key('city_value_is_not_offered_on_an_international_trip', ['arg1' => ($row->nama ?? $city)]);
            }
        }
        return null;
    }

    // Rule D.
    private function check_request_type(TrnDinasNewModel $trip): ?DinasRefusal
    {
        $type = $trip->request_type;
        $legs = $this->legs($trip);

        if (!$type->allow_ticket && $legs->contains(fn($leg) => $this->transports($leg)->isNotEmpty())) {
            return DinasRefusal::key('request_type_value_does_not_allow_transport', ['arg1' => ($type->nama)]);
        }
        if (!$type->allow_hotel && $legs->contains(fn($leg) => $this->hotels($leg)->isNotEmpty())) {
            return DinasRefusal::key('request_type_value_does_not_allow_hotels', ['arg1' => ($type->nama)]);
        }
        return null;
    }

    // Rule E1: a location is in a leg's city when that is its home city (kode_kota) or one of the cities linked to it.
    // An airport, station or port also serves every city in its home city's province (they are often filed under a neighbouring city).
    // A missing province ('', '(none)', null) never matches anything.
    private function serves_city(MstTransportLocationModel $location, Collection $linked_cities, ?string $city, ?string $location_province, ?string $city_province): bool
    {
        if ($city === null || $city === '') {
            return false;
        }
        if ($location->kode_kota === $city || $linked_cities->contains($city)) {
            return true;
        }
        $has_province = fn(?string $province): bool => $province !== null && $province !== '' && $province !== '(none)';

        return in_array($location->kode_location_type, ['AIRPORT', 'STATION', 'PORT'], true) && $has_province($location_province) && $location_province === $city_province;
    }

    // Rule E1 for one transport row whose type uses locations (airport / station / port). $om: Office Management books the ticket, so
    // both locations are required; a location that is given must be of the type's kind and serve the leg's city.
    private function location_refusal($row, $leg, $type, string $label, bool $om, Collection $locations, Collection $linked_cities, Collection $kota): ?DinasRefusal
    {
        if ($om && (($row->origin_location ?? '') === '' || ($row->destination_location ?? '') === '')) {
            return DinasRefusal::key('value_origin_and_destination_location_are_required', ['arg1' => (rtrim($label))]);
        }
        foreach ([['origin_location', $leg->origin_city, true], ['destination_location', $leg->destination_city, false]] as [$column, $city, $is_origin]) {
            if ($row->{$column} === null || $row->{$column} === '') {
                continue;
            }
            $location = $locations[$row->{$column}] ?? null;
            if (!$location) {
                return DinasRefusal::key('lookup_not_found', ['arg1' => ($is_origin ? __('domain.origin_location_6aa031') : __('domain.destination_location_ff3b9d'))]);
            }
            if ($location->kode_location_type !== $type->kode_location_type) {
                return DinasRefusal::key('value_locations_must_be_of_the_type_used_by_value', ['arg1' => (rtrim($label)), 'arg2' => ($type->nama)]);
            }
            if (! $this->serves_city($location, $linked_cities[$location->kode] ?? collect(), $city, $kota[$location->kode_kota]->kode_provinsi ?? null, $kota[$city]->kode_provinsi ?? null)) {
                return DinasRefusal::key($is_origin ? 'valuevalue_is_not_in_the_origin_city_or_province_of_this_destination' : 'valuevalue_is_not_in_the_destination_city_or_province_of_this_destination', ['arg1' => ($label), 'arg2' => ($location->nama)]);
            }
        }

        return null;
    }

    // Office Management books a transport row (QA 11-12-2026): a requester may leave the airport / station / port empty ("Any"), but
    // every later OM edit of the trip runs check(om: true), which needs both on booked rows. So Book asks for them and checks only this row here,
    // other rows of the trip do not block it. null when the row's type uses no locations or both are set and valid.
    public function booking_location_refusal(TrnDinasTransportModel $row): ?DinasRefusal
    {
        $type = $row->transport_type;
        $leg = $row->leg;
        if (!$type || !$type->kode_location_type || !$leg) {
            return null;
        }
        $label = __('domain.destination_value_value_8d2938', ['arg1' => ($leg->seq), 'arg2' => ($type->nama)]);
        $codes = collect([$row->origin_location, $row->destination_location])->filter()->unique()->values();
        $locations = MstTransportLocationModel::whereIn('kode', $codes)->get()->keyBy('kode');
        $linked_cities = MstTransportLocationCityModel::whereIn('kode_location', $codes)->get()
            ->groupBy('kode_location')->map(fn(Collection $links): Collection => $links->pluck('kode_kota'));
        $kota = $this->kota($locations->pluck('kode_kota')->merge([$leg->origin_city, $leg->destination_city])->filter()->unique()->values()->all());

        return $this->location_refusal($row, $leg, $type, $label, true, $locations, $linked_cities, $kota);
    }

    // Rules E1-E3.
    private function check_transports(TrnDinasNewModel $trip, bool $om = false, array $existing_dates = []): ?DinasRefusal
    {
        $legs = $this->legs($trip);
        $rows = $legs->flatMap(fn($leg) => $this->transports($leg));
        $location_codes = $rows->flatMap(fn($r) => [$r->origin_location, $r->destination_location])->filter()->unique()->values();
        $locations = MstTransportLocationModel::whereIn('kode', $location_codes)->get()->keyBy('kode');
        // location kode => the other city codes it serves (besides its home kode_kota), for rule E1.
        $linked_cities = MstTransportLocationCityModel::whereIn('kode_location', $location_codes)->get()
            ->groupBy('kode_location')->map(fn(Collection $links): Collection => $links->pluck('kode_kota'));
        // city kode => {kode_provinsi, ...} for the locations' home cities and the legs' cities, for the province part of rule E1.
        $kota = $this->kota($locations->pluck('kode_kota')->merge($legs->flatMap(fn($leg) => [$leg->origin_city, $leg->destination_city]))->filter()->unique()->values()->all());
        $operators = MstTransportOperatorModel::whereIn('kode', $rows->flatMap(fn($r) => [$r->kode_operator_requested, $r->kode_operator])->filter()->unique()->values())
            ->get()->keyBy('kode');
        $is_round_trip = (bool)$trip->route_type->is_round_trip;

        foreach ($legs as $index => $leg) {
            $window_end = $om ? $this->date($trip->end_date) : $this->window_end($legs, $index, $trip);
            $intercity = [];

            foreach ($this->transports($leg) as $row) {
                $type = $row->transport_type;
                if (!$type) {
                    return DinasRefusal::key('destination_value_transport_transport_type_not_found', ['arg1' => ($leg->seq)]);
                }
                $label = __('domain.destination_value_value_8d2938', ['arg1' => ($leg->seq), 'arg2' => ($type->nama)]);
                $wide_dates = $this->uses_trip_dates($row, $om, $existing_dates);
                $row_window_end = $wide_dates ? $this->date($trip->end_date) : $window_end;

                try {
                    (new DinasProviderService())->validate($row);
                } catch (DinasRefusal $e) {
                    return new DinasRefusal($label.$e->getMessage(), $e->data, $e->refusal_code);
                }
                $extra = (bool) $row->is_extra;
                // A rental car keeps return_at as its drop-off time (when the car goes back to the agent), main or extra.
                $rental = $type->kode === 'RENTAL';
                if ($extra && ($type->kode === 'AIRPLANE' || ($row->return_at && ! $rental))) {
                    return DinasRefusal::key('extra_transport_must_be_non_airplane_and_one_way', ['arg1' => (rtrim($label))]);
                }

                if ($type->kode_location_type) {
                    // A location is optional (2026-11-17): when the airport / station / port is not in the list the requester leaves it
                    // empty or types it (origin_text / destination_text), and Office Management sets it when booking: required for OM ($om).
                    // A location that is given must be of the type's kind and serve the leg's city (rule E1).
                    // Office Management ($om) sets both when booking (booking_location_refusal); a row that still waits for its booking
                    // must not block another edit of the trip (adding a rental car, editing the header).
                    if ($refusal = $this->location_refusal($row, $leg, $type, $label, $om && $row->booking_at !== null, $locations, $linked_cities, $kota)) {
                        return $refusal;
                    }
                } else {
                    if ($row->origin_location || $row->destination_location) {
                        return DinasRefusal::key('value_uses_free_text_not_locations', ['arg1' => (rtrim($label))]);
                    }
                    if (trim((string)$row->origin_text) === '' || trim((string)$row->destination_text) === '') {
                        return DinasRefusal::key('value_origin_and_destination_are_required', ['arg1' => (rtrim($label))]);
                    }
                }

                foreach (['kode_operator_requested', 'kode_operator'] as $column) {
                    if ($row->{$column} === null) {
                        continue;
                    }
                    $operator = $operators[$row->{$column}] ?? null;
                    if (!$operator) {
                        return DinasRefusal::key('value_operator_not_found', ['arg1' => (rtrim($label))]);
                    }
                    if ($operator->kode_transport_type !== null && $operator->kode_transport_type !== $type->kode) {
                        return DinasRefusal::key('valuevalue_does_not_serve_value', ['arg1' => ($label), 'arg2' => ($operator->nama), 'arg3' => ($type->nama)]);
                    }
                }

                $departure = $this->date($row->departure_at);
                if (!$departure) {
                    return DinasRefusal::key('value_departure_time_is_required', ['arg1' => (rtrim($label))]);
                }
                if ($departure < $this->date($wide_dates ? $trip->start_date : $leg->departure_date) || $departure > $row_window_end) {
                    return DinasRefusal::key('departure_must_be_within_the_permitted_dates', ['arg1' => (rtrim($label)), 'arg2' => ($row_window_end)]);
                }

                if ($row->return_at && $rental) {
                    if (Carbon::parse($row->return_at) <= Carbon::parse($row->departure_at)) {
                        return DinasRefusal::key('value_return_time_must_be_after_the_departure_time', ['arg1' => (rtrim($label))]);
                    }
                    if ($this->date($row->return_at) > $row_window_end) {
                        return DinasRefusal::key('value_drop_off_must_be_within_the_permitted_dates', ['arg1' => (rtrim($label)), 'arg2' => ($row_window_end)]);
                    }
                } elseif ($row->return_at) {
                    if (!$is_round_trip || !$type->is_intercity) {
                        return DinasRefusal::key('value_return_time_is_only_for_an_intercity_ticket_on_a_round', ['arg1' => (rtrim($label))]);
                    }
                    if (Carbon::parse($row->return_at) <= Carbon::parse($row->departure_at)) {
                        return DinasRefusal::key('value_return_time_must_be_after_the_departure_time', ['arg1' => (rtrim($label))]);
                    }
                    // The return ticket may leave before the return date (2026-11-17), never after it.
                    if ($this->date($row->return_at) > $this->date($wide_dates ? $trip->end_date : $leg->return_date)) {
                        return DinasRefusal::key('value_return_time_must_be_on_the_return_date', ['arg1' => (rtrim($label))]);
                    }
                } elseif ($is_round_trip && $type->is_intercity && ! $extra) {
                    return DinasRefusal::key('value_return_time_is_required_for_a_round_trip_ticket', ['arg1' => (rtrim($label))]);
                }

                if ($error = $this->check_row_passengers($trip, $row, $label)) {
                    return $error;
                }

                if ($type->kode === 'AIRPLANE') {
                    foreach ($this->row_passengers($row) as $row_passenger) {
                        $key = $this->passenger_key($row_passenger->passenger);
                        if (isset($intercity[$key])) {
                            return DinasRefusal::key('value_already_has_a_flight_on_this_destination', ['arg1' => ($label), 'arg2' => ($this->passenger_name($row_passenger->passenger))]);
                        }
                        $intercity[$key] = true;
                    }
                }
            }
        }
        return null;
    }

    // Rules E3-E7.
    private function check_hotels(TrnDinasNewModel $trip, bool $om = false, array $existing_dates = []): ?DinasRefusal
    {
        $legs = $this->legs($trip);
        $rows = $legs->flatMap(fn($leg) => $this->hotels($leg));
        $hotels = HotelModel::whereIn('kode', $rows->pluck('kode_hotel')->filter()->unique()->values())->get()->keyBy('kode');
        $kota = $this->kota($legs->pluck('destination_city')->merge($hotels->pluck('kode_kota'))->filter()->unique()->values()->all());
        $nights = [];
        $job_level = null;

        foreach ($legs as $index => $leg) {
            $window_end = $om ? $this->date($trip->end_date) : $this->window_end($legs, $index, $trip);

            foreach ($this->hotels($leg) as $row) {
                $label = __('domain.destination_value_hotel_61eadc', ['arg1' => ($leg->seq)]);
                $wide_dates = $this->uses_trip_dates($row, $om, $existing_dates);
                $row_window_end = $wide_dates ? $this->date($trip->end_date) : $window_end;
                $has_master = $row->kode_hotel !== null && $row->kode_hotel !== '';
                $has_other = trim((string)$row->hotel_lainnya) !== '';
                if ($has_master === $has_other) {
                    return DinasRefusal::key('value_choose_a_hotel_or_fill_in_another_hotel_not_both', ['arg1' => (rtrim($label))]);
                }

                if ($has_master) {
                    $hotel = $hotels[$row->kode_hotel] ?? null;
                    if (!$hotel) {
                        return DinasRefusal::key('value_hotel_not_found', ['arg1' => (rtrim($label))]);
                    }
                    $label = __('domain.destination_value_value_8d2938', ['arg1' => ($leg->seq), 'arg2' => ($hotel->nama)]);

                    // E4: a hotel in the destination city, in another city of its province (GET dinas_request/hotels offers the whole
                    // province, own city first), or filed under the province code.
                    $province = $kota[$leg->destination_city]->kode_provinsi ?? null;
                    $hotel_province = $kota[$hotel->kode_kota]->kode_provinsi ?? null;
                    $same_province = !in_array($province, [null, '', '(none)'], true) && $hotel_province === $province;
                    if ($hotel->kode_kota !== $leg->destination_city && $hotel->kode_kota !== $province && !$same_province) {
                        return DinasRefusal::key('value_hotel_is_not_in_the_destination_city', ['arg1' => (rtrim($label))]);
                    }

                    // E7: always the employee's level, also on rows that hold only guests. A candidate has no level, OM picks any hotel.
                    if ($trip->kode_candidate === null) {
                        $job_level ??= $this->employee_job_level($trip->nik);
                        if ($job_level === null) {
                            return DinasRefusal::key('the_employee_has_no_job_level_hotels_from_the_list_cannot_be');
                        }
                        if (!$this->hotel_fits_level($hotel, $job_level)) {
                            return DinasRefusal::key('value_hotel_does_not_match_the_employee_s_job_level', ['arg1' => (rtrim($label))]);
                        }
                    }
                } else {
                    $label = __('domain.destination_value_value_8d2938', ['arg1' => ($leg->seq), 'arg2' => (trim($row->hotel_lainnya))]);
                }

                // E5.
                $check_in = $this->date($row->check_in);
                $check_out = $this->date($row->check_out);
                if (!$check_in || !$check_out) {
                    return DinasRefusal::key('value_check_in_and_check_out_are_required', ['arg1' => (rtrim($label))]);
                }
                if ($check_in >= $check_out) {
                    return DinasRefusal::key('value_check_out_must_be_after_check_in', ['arg1' => (rtrim($label))]);
                }
                if ($check_in < $this->date($wide_dates ? $trip->start_date : $leg->departure_date) || $check_out > $row_window_end) {
                    return DinasRefusal::key('stay_must_be_within_the_permitted_dates', ['arg1' => (rtrim($label)), 'arg2' => ($row_window_end)]);
                }

                if ($error = $this->check_row_passengers($trip, $row, $label)) {
                    return $error;
                }

                // E6: a passenger's nights never overlap (check-out day = next check-in day is fine).
                foreach ($this->row_passengers($row) as $row_passenger) {
                    $key = $this->passenger_key($row_passenger->passenger);
                    foreach ($nights[$key] ?? [] as [$in, $out]) {
                        if ($check_in < $out && $in < $check_out) {
                            return DinasRefusal::key('valuevalue_already_has_a_hotel_on_these_nights', ['arg1' => ($label), 'arg2' => ($this->passenger_name($row_passenger->passenger))]);
                        }
                    }
                    $nights[$key][] = [$check_in, $check_out];
                }
            }
        }
        return null;
    }

    // E3: each passenger belongs to this trip, none twice, at least one not removed. A removed guest may stay on a row as
    // history (issued ticket / booking); they are skipped by the other row checks.
    private function check_row_passengers(TrnDinasNewModel $trip, $row, string $label): ?DinasRefusal
    {
        $on_trip = $trip->passengers->mapWithKeys(fn($p) => [$this->passenger_key($p) => true]);
        $seen = [];
        foreach ($row->passengers as $row_passenger) {
            $passenger = $row_passenger->passenger;
            $key = $passenger ? $this->passenger_key($passenger) : null;
            if ($key === null || !isset($on_trip[$key])) {
                return DinasRefusal::key('value_passenger_is_not_on_this_trip', ['arg1' => (rtrim($label))]);
            }
            if (isset($seen[$key])) {
                return DinasRefusal::key('valuevalue_is_listed_twice', ['arg1' => ($label), 'arg2' => ($this->passenger_name($passenger))]);
            }
            $seen[$key] = true;
        }
        if ($this->row_passengers($row)->isEmpty()) {
            return DinasRefusal::key('value_at_least_one_passenger_is_required', ['arg1' => (rtrim($label))]);
        }
        return null;
    }

    // Row passengers whose trip passenger is not removed.
    private function row_passengers($row): Collection
    {
        return $row->passengers->filter(fn($rp) => $rp->passenger && !$rp->passenger->canceled_at)->values();
    }

    // Last allowed date for rows of leg $index: the next leg's departure date, else the trip end date.
    private function window_end(Collection $legs, int $index, TrnDinasNewModel $trip): string
    {
        $next = $legs->get($index + 1);
        return $next ? $this->date($next->departure_date) : $this->date($trip->end_date);
    }

    private function transports($leg): Collection
    {
        return $leg->transports->whereNull('canceled_at')->values();
    }

    private function hotels($leg): Collection
    {
        return $leg->hotels->whereNull('canceled_at')->values();
    }

    // Saved passengers by id; passengers of a trip being created (no id yet) by object.
    private function passenger_key($passenger): string
    {
        return $passenger->id ? 'id' . $passenger->id : 'obj' . spl_object_id($passenger);
    }

    private function passenger_name($passenger): string
    {
        return $passenger->passenger_type === 'employee' ? __('domain.the_employee_5e3097') : trim((string)$passenger->guest_name);
    }

    private function employee_job_level(string $nik): ?int
    {
        $biodata = BiodataModel::with('riwayat_tingkat_jabatan')->where('nik', $nik)->first();
        return $this->job_level_value($biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan);
    }

    // kode => {kode, nama, kode_provinsi, kode_negara, is_kota_besar, tampil_regional}. Reads mst_provinsi next to mst_kota.
    private function kota(array $codes): Collection
    {
        if (!$codes) {
            return collect();
        }
        // full-api: the city and province masters of HRIS (master_records) through the Compat views, not a raw table
        $kota = KotaModel::query()->whereIn('kode', $codes)->get();
        $negara = ProvinsiModel::query()->whereIn('kode', $kota->pluck('kode_provinsi')->filter()->unique()->values()->all())
            ->pluck('kode_negara', 'kode');

        return $kota->map(function ($k) use ($negara) {
            $row = (object) $k->getAttributes();
            $row->kode_negara = $negara[$k->kode_provinsi] ?? null;

            return $row;
        })->keyBy('kode');
    }

    // 'Y-m-d' from a date / datetime value, null when empty or invalid.
    private function date($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}

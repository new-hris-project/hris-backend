<?php

namespace App\Http\Controllers;

use App\Models\Compat\KotaModel;
use App\Models\TrnDinasFileModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasActivitySync;
use App\Services\DinasApprovalService;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasCancellationService;
use App\Services\DinasCandidateService;
use App\Services\DinasFileService;
use App\Services\DinasRefusal;
use App\Services\DinasTripFormatter;
use App\Services\DinasProviderService;
use App\Services\DinasNotificationService;
use App\Services\DinasRescheduleService;
use App\Services\DinasListQueryService;
use Carbon\Carbon;
use DateTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// Office Management side of the new dinas flow (docs/superpowers/specs/2026-10-31-dinas-flow-baru-design.md, "API / OM").
class DinasOMController extends BaseController
{
    public function trn_dinas(Request $request): void
    {
        $input = $request->all();
        $statuses = [
            TrnDinasNewModel::STATUS_PENDING_SUPERIOR, TrnDinasNewModel::STATUS_PENDING_OM, TrnDinasNewModel::STATUS_APPROVED,
            TrnDinasNewModel::STATUS_FINISHED, TrnDinasNewModel::STATUS_REJECTED, TrnDinasNewModel::STATUS_CANCELED,
        ];

        if (isset($input['status']) && ! in_array($input['status'], $statuses, true)) {
            $res['message'] = 'Status must be one of: '.implode(', ', $statuses);

            $this->jsonFalse($res);
        }

        $lists = new DinasListQueryService();
        $base = TrnDinasNewModel::query();
        $summary = $lists->summary(clone $base);
        $query = $this->answer_refusal(fn () => $lists->apply($base, $input));
        $data = $lists->with_counts($query)->with(array_merge(DinasTripFormatter::LIST_WITH, DinasTripFormatter::LIST_BOOKING_WITH))
            ->when(isset($input['status']), fn ($query) => $query->whereStatus($input['status']))
            ->when(isset($input['text']), function ($query) use ($input) {
                $text = '%'.$input['text'].'%';
                $query->where(function ($q) use ($text) {
                    $q->where('id', 'LIKE', $text)
                        ->orWhere('nik', 'LIKE', $text)
                        ->orWhere('kode_candidate', 'LIKE', $text)
                        ->orWhereHrisHas('employee', fn ($e) => $e->where('nama', 'LIKE', $text))
                        ->orWhereHas('passengers', fn ($p) => $p->where('guest_name', 'LIKE', $text));
                });
            })
            // Trips overlapping from..to.
            ->when(isset($input['from']), fn ($query) => $query->where('end_date', '>=', $input['from']))
            ->when(isset($input['to']), fn ($query) => $query->where('start_date', '<=', $input['to']))
            // A work queue shows the soonest departure first; the plain list stays newest first.
            ->when(isset($input['queue']), fn ($query) => $query->orderBy('start_date')->orderBy('id'), fn ($query) => $query->orderBy('created_at', 'desc'))
            ->paginate($input['limit'] ?? 10);

        $res['total_page'] = $data->lastPage();
        $res['summary'] = $summary;
        $res['is_office_management'] = (new DinasBookingService())->is_om((string) $this->getNik($request->bearerToken()));
        $res['current_page'] = $data->currentPage();
        $res['data'] = (new DinasCandidateService())->with_candidate((new DinasTripFormatter())->list($data->getCollection()));

        $this->jsonTrue($res);
    }

    public function trn_dinas_detail(Request $request)
    {
        $trip = $this->find_trip($request->query('id', ''));
        $nik = (string) $this->getNik($request->bearerToken());

        $res['is_office_management'] = (new DinasBookingService())->is_om($nik);
        $res['data'] = (new DinasCandidateService())->with_candidate_detail((new DinasTripFormatter())->detail($trip, $nik), $trip);

        return $this->jsonTrue($res);
    }

    // Approval step 2 (rule A2): only after step 1, for the current revision.
    public function approve_dinas(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($nik));

        $this->in_transaction(function () use ($request, $nik) {
            $trip = $this->lock_trip($request->input('id', ''));
            $this->refuse_unless_pending_om($trip);

            $trip->approved_final_at = Carbon::now();
            $trip->approved_final_by = $nik;
            $trip->updated_at = Carbon::now();
            $trip->updated_by = $nik;
            $trip->save();

            $booking = new DinasBookingService();
            foreach ($trip->destinations->whereNull('canceled_at') as $leg) {
                foreach ($leg->hotels->whereNull('canceled_at') as $hotel) {
                    $booking->ensure_rooms($hotel, $nik);
                }
            }

            (new DinasApprovalService())->log($trip, 'om', 'approved', $nik);
            (new DinasActivitySync())->sync($trip, $nik);
            app(DinasNotificationService::class)->approved($trip->id);
        }, 'Failed to approve dinas');

        $res['message'] = 'Dinas approved successfully';

        return $this->jsonTrue($res);
    }

    // A reject is final for the whole trip (also in a re-approval round); bookings are handled by OM by hand.
    public function reject_dinas(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($nik));
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            $res['message'] = 'Reason is required!';

            return $this->jsonFalse($res);
        }

        $this->in_transaction(function () use ($request, $nik, $reason) {
            $trip = $this->lock_trip($request->input('id', ''));
            $this->refuse_unless_pending_om($trip);

            $trip->rejected_at = Carbon::now();
            $trip->rejected_by = $nik;
            $trip->rejected_reason = $reason;
            $trip->updated_at = Carbon::now();
            $trip->updated_by = $nik;
            $trip->save();

            (new DinasApprovalService())->log($trip, 'om', 'rejected', $nik, $reason);
            (new DinasActivitySync())->sync($trip, $nik);
        }, 'Failed to reject dinas');

        $res['message'] = 'Dinas rejected successfully';

        return $this->jsonTrue($res);
    }

    // Rule F4 "Selesaikan dinas": coming home without a company ticket. Only for a trip that reached final approval (also while
    // waiting for re-approval, so it stops blocking), from its start date on (same rule as the mobile finish); dates after
    // actual_return_date leave the calendar.
    public function finish_dinas(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($nik));
        $actual = trim((string) $request->input('actual_return_date', ''));
        $date = \DateTime::createFromFormat('!Y-m-d', $actual);
        if (! $date || $date->format('Y-m-d') !== $actual) {
            $res['message'] = 'Actual return date is required (YYYY-MM-DD)!';

            return $this->jsonFalse($res);
        }

        $this->in_transaction(function () use ($request, $nik, $actual) {
            $trip = $this->lock_trip($request->input('id', ''));
            $this->refuse_if_closed($trip);
            $today = Carbon::today()->format('Y-m-d');

            if (! $trip->ever_approved_final) {
                throw DinasRefusal::key('finish_needs_approved_trip');
            }
            if ($trip->finished_at) {
                throw DinasRefusal::key('trip_already_finished');
            }
            if ($actual < $trip->start_date || $actual > $today) {
                throw DinasRefusal::key('actual_return_date_must_be_between_the_start_date_and_today');
            }

            $trip->finished_at = Carbon::now();
            $trip->finished_by = $nik;
            $trip->actual_return_date = $actual;
            $trip->updated_at = Carbon::now();
            $trip->updated_by = $nik;
            $trip->save();

            (new DinasActivitySync())->sync($trip, $nik);
        }, 'Failed to finish dinas');

        $res['message'] = 'Dinas finished successfully';

        return $this->jsonTrue($res);
    }

    // Book a transport row (file + final operator, default = current final or requested) or a hotel row (file). Rebooking
    // replaces the file.
    public function book_dinas_transport(Request $request)
    {
        return $this->book_row($request, TrnDinasTransportModel::class);
    }

    public function book_dinas_hotel(Request $request)
    {
        return $this->book_row($request, TrnDinasHotelModel::class);
    }

    // OM sets room type, smoking and breakfast per room any time after approval, before booking / the GL email. Body: id (hotel row),
    // rooms [{id, kode_room_type, smoking_room, breakfast_included}]. An empty rooms list only creates the missing empty rooms
    // (a trip approved before rooms existed has none yet, and OM needs their ids).
    public function assign_dinas_hotel_rooms(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());
        $id = $request->input('id', '');
        $rooms = $request->input('rooms');
        $service = new DinasBookingService();

        $this->answer_refusal(fn () => $service->refuse_unless_om($nik));
        if (! is_array($rooms)) {
            $res['message'] = 'Rooms is required!';

            return $this->jsonFalse($res);
        }

        $this->in_transaction(function () use ($id, $rooms, $service, $nik) {
            [$row, $trip] = $this->find_row(TrnDinasHotelModel::class, $id, true);
            $service->refuse_unless_bookable($trip, $row);
            $rounds = new DinasBookingRoundService();
            $before = $rounds->snapshot($row);
            $service->assign_rooms($row, $rooms, $nik);
            if ($row->booking_at && $before['rooms'] !== $rounds->snapshot($row)['rooms']) {
                $rounds->publish_offer($row, $nik, 'Room assignment changed');
            }
            $service->generate_gl_when_ready($row, $trip, $nik);
        }, 'Failed to assign hotel rooms');

        $res['message'] = 'Hotel rooms assigned successfully';

        return $this->jsonTrue($res);
    }

    // GL number for the email to the hotel (see DinasBookingService::generate_gl). Needs every room typed, not a booking: the hotel is
    // emailed first, its confirmation becomes the booking file. Body: id (hotel row). Returns {no_gl, no_gl_urut}.
    // TODO: send the email to the hotel here once mst_hotel has an email column (it has none, and the app has no mail code yet).
    public function generate_gl_dinas_hotel(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());
        $id = $request->input('id', '');
        $service = new DinasBookingService();

        $this->answer_refusal(fn () => $service->refuse_unless_om($nik));

        $gl = [];
        $this->in_transaction(function () use ($id, $service, $nik, &$gl) {
            [$row, $trip] = $this->find_row(TrnDinasHotelModel::class, $id, true);
            $service->refuse_unless_bookable($trip, $row);
            $gl = $service->generate_gl($row, $trip, $nik);
        }, 'Failed to generate GL number');

        $res['message'] = 'GL number generated successfully';
        $res['data'] = $gl;

        return $this->jsonTrue($res);
    }

    // Issue one passenger of a booked row: number, price and file (file optional when one is already stored).
    public function issued_dinas_transport_passenger(Request $request)
    {
        return $this->issue_passenger($request, TrnDinasTransportPassengerModel::class, 'transport', 'nomor_tiket');
    }

    public function issued_dinas_hotel_passenger(Request $request)
    {
        return $this->issue_passenger($request, TrnDinasHotelPassengerModel::class, 'hotel', 'nomor_booking');
    }

    // Show the booking file of a row or the ticket file of a passenger. The client sends type + id, never a path: the path comes
    // from the row, and must stay inside storage/.
    public function dinas_file(Request $request)
    {
        $input = $request->all();
        $type = $input['type'] ?? '';
        $id = $input['id'] ?? '';
        $sources = [
            'booked_transport' => [TrnDinasTransportModel::class, 'booking_file_path'],
            'booked_hotel' => [TrnDinasHotelModel::class, 'booking_file_path'],
            'issued_transport' => [TrnDinasTransportPassengerModel::class, 'file_path'],
            'issued_hotel' => [TrnDinasHotelPassengerModel::class, 'file_path'],
            // The file Office Management attached when it completed a supplier cancellation (refund proof).
            'booking_cancellation' => [\App\Models\TrnDinasBookingCancellationModel::class, 'cancellation_file_path'],
        ];

        if (! isset($sources[$type])) {
            $res['message'] = 'Type must be one of: '.implode(', ', array_keys($sources));

            return $this->jsonFalse($res);
        }
        if ($id === '') {
            $res['message'] = 'Id is required!';

            return $this->jsonFalse($res);
        }

        [$class, $column] = $sources[$type];
        $row = $class::where('id', $id)->first();
        if (! $row && isset($input['id_round']) && str_starts_with($type, 'issued_')) {
            $archived_round = \App\Models\TrnDinasBookingRoundModel::find($input['id_round']);
            $foreign = str_contains($type, 'transport') ? 'id_transport' : 'id_hotel';
            if ($archived_round && $archived_round->{$foreign}) {
                $data = $this->answer_refusal(fn () => (new DinasBookingRoundService())->historical_passenger($archived_round, $id));
                $row = new $class();
                $row->setRawAttributes($data);
            }
        }
        if (! $row) {
            $res['message'] = 'File not found';

            return $this->jsonFalse($res);
        }

        $stored_path = $row->{$column};
        if (! isset($input['id_round']) && isset($input['file_path'])) {
            // One of several files of this booking / passenger: only a path recorded for exactly this owner is served.
            $owner_type = match ($type) {
                'booked_transport', 'booked_hotel' => TrnDinasFileModel::OWNER_ROUND,
                'issued_transport' => TrnDinasFileModel::OWNER_TRANSPORT_PASSENGER,
                'booking_cancellation' => TrnDinasFileModel::OWNER_CANCELLATION,
                default => TrnDinasFileModel::OWNER_HOTEL_PASSENGER,
            };
            $owner_id = $owner_type === TrnDinasFileModel::OWNER_ROUND ? $row->id_current_booking_round : $row->id;
            if (! is_string($input['file_path']) || ! $owner_id
                || ! TrnDinasFileModel::where('owner_type', $owner_type)->where('owner_id', $owner_id)->where('file_path', $input['file_path'])->exists()) {
                return $this->jsonFalse(['message' => 'File not found']);
            }
            $stored_path = $input['file_path'];
        }
        if (isset($input['id_round'])) {
            $round = \App\Models\TrnDinasBookingRoundModel::with('events')->find($input['id_round']);
            $is_transport = str_contains($type, 'transport');
            $foreign = $is_transport ? 'id_transport' : 'id_hotel';
            $parent_id = str_starts_with($type, 'issued_') ? $row->{$foreign} : $row->id;
            if (! $round || (int) $round->{$foreign} !== (int) $parent_id) {
                return $this->jsonFalse(['message' => 'Round does not belong to this booking']);
            }
            $rounds = new DinasBookingRoundService();
            $stored_path = $round->booking_file_path;
            if (str_starts_with($type, 'issued_')) {
                $archived = $this->answer_refusal(fn () => $rounds->historical_passenger($round, $row->id));
                $stored_path = $archived['file_path'] ?? null;
            }
            $stored_path = $input['file_path'] ?? $stored_path;
            if (! in_array($stored_path, $rounds->round_files($round), true)) {
                return $this->jsonFalse(['message' => 'File not found in this round']);
            }
        }
        $own = realpath(\App\Support\FileStorage::root());
        $file = $stored_path && $own ? \App\Support\FileStorage::resolve($stored_path, [$own]) : null;
        if (! $file) {
            $res['message'] = 'File not found';

            return $this->jsonFalse($res);
        }

        return response()->file($file);
    }

    // Reschedule / refund fees of an issued ticket or hotel booking. Allowed on a closed trip, a canceled row and a removed
    // passenger too: refunds usually happen then.
    public function fee_dinas_transport_passenger(Request $request)
    {
        return $this->fee_passenger($request, TrnDinasTransportPassengerModel::class, 'transport');
    }

    public function fee_dinas_hotel_passenger(Request $request)
    {
        return $this->fee_passenger($request, TrnDinasHotelPassengerModel::class, 'hotel');
    }

    private const MAX_FILES_PER_UPLOAD = 10;

    /**
     * The files of a request: `files` as [{file, file_name}], or the old single base64 `file`. Exits with jsonFalse on bad input.
     *
     * @return array<int, array{file: string, name: ?string}>
     */
    protected function upload_list(Request $request): array
    {
        $input = $request->input('files');
        if ($input === null) {
            $file = $request->input('file', '');
            if (! is_string($file) || $file === '') {
                $this->jsonFalse(['message' => 'File is required!']);
            }

            return [['file' => $file, 'name' => null]];
        }
        if (! is_array($input) || $input === [] || count($input) > self::MAX_FILES_PER_UPLOAD) {
            $this->jsonFalse(['message' => 'Files must be a list of 1 to '.self::MAX_FILES_PER_UPLOAD.' files']);
        }
        $list = [];
        foreach (array_values($input) as $item) {
            $file = is_array($item) ? ($item['file'] ?? '') : '';
            $name = is_array($item) ? ($item['file_name'] ?? null) : null;
            if (! is_string($file) || $file === '' || ($name !== null && ! is_string($name))) {
                $this->jsonFalse(['message' => 'Every file needs a base64 file and an optional text file_name']);
            }
            $list[] = ['file' => $file, 'name' => $name === null ? null : mb_substr($name, 0, 255)];
        }

        return $list;
    }

    /**
     * Saves each file as {dinas suffix}_{seq}.{ext} under $folder (see DinasFileService). Only writes to disk; the rows are
     * recorded by record_upload_list() inside the transaction.
     *
     * @param  array<int, array{file: string, name: ?string}>  $files
     * @return array<int, array{seq: int, path: string, name: ?string}>
     */
    protected function store_upload_list(array $files, string $id_dinas, string $owner_type, string $folder): array
    {
        $service = new DinasFileService();
        $seq = $service->next_seq($id_dinas, $owner_type);
        $stored = [];
        foreach ($files as $item) {
            $path = $this->replace_trn_file($item['file'], $service->file_id($id_dinas, $seq), $folder, null);
            $stored[] = ['seq' => $seq, 'path' => $path, 'name' => $item['name']];
            $seq++;
        }

        return $stored;
    }

    /**
     * Records the files of a booking on the row's current round. Call it after DinasBookingService::book().
     *
     * @param  array<int, array{seq: int, path: string, name: ?string}>  $stored
     */
    protected function record_upload_list(string $id_dinas, TrnDinasTransportModel|TrnDinasHotelModel $row, array $stored, string $by): void
    {
        $round = (new DinasBookingRoundService())->current_round($row);
        if (! $round) {
            throw DinasRefusal::key('round_not_in_booking');
        }
        $service = new DinasFileService();
        foreach ($stored as $file) {
            $service->record($id_dinas, (int) $round->id, TrnDinasFileModel::OWNER_ROUND, (int) $round->id, $file['seq'], $file['path'], $file['name'], $by);
        }
    }

    /**
     * Ticket files are PDF only. Checks the real content, not the name, before anything is stored.
     *
     * @param  array<int, array{file: string, name: ?string}>  $files
     */
    private function refuse_unless_pdf(array $files): void
    {
        foreach ($files as $item) {
            $decoded = base64_decode((string) preg_replace('/^data:[^;]+;base64,/', '', $item['file']), true);
            if ($decoded === false || $decoded === '' || finfo_buffer(finfo_open(), $decoded, FILEINFO_MIME_TYPE) !== 'application/pdf') {
                $this->jsonFalse(['message' => 'The ticket file must be a PDF']);
            }
        }
    }

    private function book_row(Request $request, string $class): void
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $id = $request->input('id', '');
        $kode_operator = $request->input('kode_operator');
        $kode_travel_agent = $request->input('kode_travel_agent');
        $travel_agent_text = $request->input('travel_agent_text');
        $media_sent = $request->has('kode_dinas_media');
        $kode_dinas_media = $request->input('kode_dinas_media');
        $tanggal_pesan = $request->input('tanggal_pesan', '');
        if (! is_string($tanggal_pesan) || ! is_scalar($id)) {
            $this->jsonFalse(['message' => 'Booking id and booking date must be scalar values']);
        }
        $tanggal_pesan = trim($tanggal_pesan);
        foreach (['kode_operator' => $kode_operator, 'kode_travel_agent' => $kode_travel_agent, 'travel_agent_text' => $travel_agent_text, 'kode_dinas_media' => $kode_dinas_media] as $key => $value) {
            if ($value !== null && ! is_string($value)) {
                $this->jsonFalse(['message' => $key.' must be text']);
            }
        }
        $rooms = $request->input('rooms', []);
        $prices = $request->has('prices') ? $request->input('prices') : null;
        if ($request->has('prices') && ! is_array($prices)) {
            $this->jsonFalse(['message' => 'Prices must be a list']);
        }
        $is_transport = $class === TrnDinasTransportModel::class;
        $label = $is_transport ? 'Transport' : 'Hotel';
        $service = new DinasBookingService();

        $this->answer_refusal(fn () => $service->refuse_unless_om($nik));
        $files = $this->upload_list($request);
        if (! $is_transport) {
            // The order date of a hotel is the day it is booked (the user, 15-12-2026); an older client may still send one.
            $tanggal_pesan = $tanggal_pesan === '' ? Carbon::today()->toDateString() : $tanggal_pesan;
            $date = DateTime::createFromFormat('!Y-m-d', $tanggal_pesan);
            if (! $date || $date->format('Y-m-d') !== $tanggal_pesan) {
                $res['message'] = 'Tanggal pesan is required (YYYY-MM-DD)!';

                $this->jsonFalse($res);
            }
            if (! is_array($rooms)) {
                $res['message'] = 'Rooms must be a list!';

                $this->jsonFalse($res);
            }
        }

        // Guards before the upload (replace_trn_file exits on a bad file), and again on the locked trip inside the transaction.
        [$row, $trip] = $this->answer_refusal(fn () => $this->find_row($class, $id, false));
        $this->answer_refusal(function () use ($row): void {
            if (DinasBookingService::partner_hotel($row)) {
                throw DinasRefusal::key('partner_hotel_uses_gl');
            }
        });
        if ((new DinasRescheduleService())->active($row)) {
            // The offer snapshot keeps the first file path; every file is also recorded on the round, like Book.
            $stored = $this->store_upload_list($files, $trip->id, TrnDinasFileModel::OWNER_ROUND, $is_transport ? 'booked_dinas_transport_file' : 'booked_dinas_hotel_file');
            $path = $stored[0]['path'];
            $this->in_transaction(function () use ($class, $id, $path, $stored, $request, $nik): void {
                [$locked, $trip] = $this->find_row($class, $id, true);
                (new DinasRescheduleService())->book($locked, $path, $request->all(), $nik);
                $this->record_upload_list($trip->id, $locked, $stored, $nik);
                app(DinasNotificationService::class)->booked($trip->id);
            }, 'Failed to book reschedule');
            $this->jsonTrue(['message' => 'Reschedule offer booked']);
        }
        $provider_input = $request->only(['kode_operator', 'operator_text']);
        $arrival_at = $request->input('arrival_at');
        $flight_number = $request->input('flight_number');
        // The airport / station / port the requester left empty ("Any"): OM sets it when booking (QA 11-12-2026).
        $location_input = $request->only(['origin_location', 'destination_location']);
        $this->answer_refusal(function () use ($service, $trip, $row, $is_transport, $kode_operator, $kode_travel_agent, $travel_agent_text, $media_sent, $kode_dinas_media, $rooms, $provider_input, $tanggal_pesan, $flight_number, $location_input) {
            $service->refuse_unless_bookable($trip, $row);
            if ($row->booking_at || $row->canceled_at) {
                throw DinasRefusal::key('round_already_booked');
            }
            if (DinasBookingService::direct_issue($row)) {
                throw DinasRefusal::key('rental_has_no_book_step');
            }
            if ($is_transport) {
                $service->fill_booking_locations($row, $location_input);
                (new DinasProviderService())->final_values($row, $provider_input);
                $service->operator_for($row, $kode_operator);
                $service->agent_pair($row, $kode_travel_agent, $travel_agent_text);
                $service->order_date($tanggal_pesan);
                $service->flight_number_for($row, $flight_number);
            } else {
                $service->agent_pair($row, $kode_travel_agent, $travel_agent_text);
                $service->media_for($row, $media_sent, $kode_dinas_media);
                $service->room_changes($row, $rooms);
                $service->refuse_unless_rooms_typed($row, $rooms);
            }
        });

        $stored = $this->store_upload_list($files, $trip->id, TrnDinasFileModel::OWNER_ROUND, $is_transport ? 'booked_dinas_transport_file' : 'booked_dinas_hotel_file');
        $path = $stored[0]['path'];

        $this->in_transaction(function () use ($class, $id, $service, $path, $stored, $nik, $is_transport, $arrival_at, $kode_operator, $kode_travel_agent, $travel_agent_text, $media_sent, $kode_dinas_media, $tanggal_pesan, $rooms, $prices, $provider_input, $flight_number, $location_input) {
            [$row, $trip] = $this->find_row($class, $id, true);
            $service->refuse_unless_bookable($trip, $row);
            if ($is_transport) {
                $service->fill_booking_locations($row, $location_input);
                if ($row->isDirty(['origin_location', 'destination_location'])) {
                    $row->updated_by = $nik;
                    $row->save();
                }
            }
            if ($prices !== null) {
                (new DinasBookingRoundService())->quote_prices($row, $prices, $nik);
            }
            app(DinasNotificationService::class)->booked($trip->id);
            if ($is_transport) {
                (new DinasProviderService())->final_values($row, $provider_input);
                $service->set_arrival($row, $arrival_at);
                [$agent_code, $agent_text] = $service->agent_pair($row, $kode_travel_agent, $travel_agent_text);
                $service->book($row, $path, $nik, $service->operator_for($row, $kode_operator), $agent_code,
                    tanggal_pesan: $service->order_date($tanggal_pesan), operator_text: $row->operator_text, flight_number: $service->flight_number_for($row, $flight_number), travel_agent_text: $agent_text);
                $this->record_upload_list($trip->id, $row, $stored, $nik);

                return;
            }
            $service->assign_rooms($row, $rooms, $nik);
            $service->refuse_unless_rooms_typed($row);
            [$agent_code, $agent_text] = $service->agent_pair($row, $kode_travel_agent, $travel_agent_text);
            $service->book($row, $path, $nik, null, $agent_code, $tanggal_pesan, $service->media_for($row, $media_sent, $kode_dinas_media), travel_agent_text: $agent_text);
            $this->record_upload_list($trip->id, $row, $stored, $nik);
        }, 'Failed to book '.strtolower($label));

        $res['message'] = $label.' booked successfully';

        $this->jsonTrue($res);
    }

    private function issue_passenger(Request $request, string $class, string $row_relation, string $number_column): void
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $id = $request->input('id', '');
        $id_round = $request->all()['id_round'] ?? '';
        $offer_version = $request->all()['offer_version'] ?? '';
        // An empty number reaches here as null (ConvertEmptyStringsToNull); it is optional for a rental car.
        $number = $request->input($number_column) ?? '';
        if (! is_string($number) || ! is_scalar($id)) {
            $this->jsonFalse(['message' => 'Passenger id and ticket number must be scalar values']);
        }
        $number = trim($number);
        $harga = $request->input('harga', '');
        $file = $request->input('file', '');
        // Travel agent OM changed at Issue; the picker starts with the agent saved at Book, so empty keeps it.
        $kode_travel_agent = $request->input('kode_travel_agent');
        $travel_agent_text = $request->input('travel_agent_text');
        // Provider typed at Issue (Bus, Train, Ship, Taxi); the airplane keeps its Book-time airline and ignores it.
        $operator_text = $request->input('operator_text');
        // Provider picked from the master at Issue: a rental car only (no Book step, UAT OM 15-12-2026); file and number are optional for it.
        $kode_operator = $request->input('kode_operator');
        $direct = $row_relation === 'transport' && DinasBookingService::direct_issue(TrnDinasTransportPassengerModel::with('transport')->find($id)?->transport);
        foreach (['kode_travel_agent' => $kode_travel_agent, 'travel_agent_text' => $travel_agent_text, 'operator_text' => $operator_text, 'kode_operator' => $kode_operator] as $key => $value) {
            if ($value !== null && ! is_string($value)) {
                $this->jsonFalse(['message' => $key.' must be text']);
            }
        }
        $service = new DinasBookingService();

        $this->answer_refusal(fn () => $service->refuse_unless_om($nik));
        $finance = $this->answer_refusal(fn () => $service->finance_changes($request->all(), $row_relation === 'transport'));
        if ($number === '' && ! $direct) {
            $res['message'] = ucfirst(str_replace('_', ' ', $number_column)).' is required!';

            $this->jsonFalse($res);
        }
        // The price of a rental car is optional at Issue; it must be there before the realisation (the user, 16-12-2026).
        $harga = $direct && ($harga === null || $harga === '') ? null : $harga;
        if ($harga !== null && (! is_scalar($harga) || ! preg_match('/^\d+$/', (string) $harga) || (float) $harga > 2147483647)) {
            $res['message'] = 'Harga must be a whole number of at least 0!';

            $this->jsonFalse($res);
        }
        $harga = $harga === null ? null : (int) $harga;
        if ($direct) {
            $finance += $this->rental_fields($request);
        }

        [$row_passenger, $trip] = $this->answer_refusal(fn () => $this->find_row_passenger($class, $row_relation, $id, false));
        $this->answer_refusal(function () use ($service, $trip, $row_passenger, $row_relation, $id_round, $offer_version, $harga, $kode_travel_agent, $travel_agent_text, $operator_text, $kode_operator) {
            if (DinasBookingService::partner_hotel($row_passenger->{$row_relation})) {
                throw DinasRefusal::key('partner_hotel_uses_gl');
            }
            $service->refuse_unless_issuable($trip, $row_passenger->{$row_relation}, $row_passenger);
            (new DinasBookingRoundService())->refuse_unless_confirmed($row_passenger->{$row_relation}, $id_round, $offer_version, $row_passenger, $harga);
            $service->agent_pair($row_passenger->{$row_relation}, $kode_travel_agent, $travel_agent_text, false);
            if ($row_relation === 'transport') {
                $service->provider_for_issue($row_passenger->transport, $operator_text, $kode_operator);
            }
        });
        if ($file !== null && ! is_string($file)) {
            $this->jsonFalse(['message' => 'File must be a base64 string']);
        }
        $payment = array_key_exists('kode_dinas_metode_pembayaran', $finance) ? $finance['kode_dinas_metode_pembayaran'] : $row_passenger->kode_dinas_metode_pembayaran;
        if (! $payment) {
            $this->jsonFalse(['message' => 'Payment method is required at Issue']);
        }
        // `files` ([{file, file_name}]) or the old single `file`. No file at all keeps the ticket the passenger already has.
        $files = $request->input('files') !== null || ! in_array($file, ['', null], true) ? $this->upload_list($request) : [];
        // A hotel has no file here: its voucher is uploaded at Book, where a partner hotel gets its Guarantee Letter (the user, 15-12-2026).
        if ($files === [] && ! $row_passenger->file_path && ! $direct && $row_relation === 'transport') {
            $res['message'] = 'File is required!';

            $this->jsonFalse($res);
        }
        $this->refuse_unless_pdf($files);

        // While a reschedule is active the file is staged in the offer as one path, so only one file and no trn_dinas_file row yet.
        $staged = (new DinasRescheduleService())->active($row_passenger->{$row_relation});
        if ($staged && count($files) > 1) {
            $this->jsonFalse(['message' => 'A reschedule takes one ticket file for now']);
        }
        $owner_type = $row_relation === 'transport' ? TrnDinasFileModel::OWNER_TRANSPORT_PASSENGER : TrnDinasFileModel::OWNER_HOTEL_PASSENGER;
        $stored = $files === [] ? [] : $this->store_upload_list($files, $trip->id, $owner_type, 'issued_dinas_'.$row_relation.'_file');
        // New files are added to the old ones. The old path column stays the first file, so it is only set when empty (or staged).
        $path = $stored === [] || ($row_passenger->file_path && ! $staged) ? null : $stored[0]['path'];

        $this->in_transaction(function () use ($class, $row_relation, $id, $service, $number_column, $number, $harga, $path, $stored, $staged, $owner_type, $nik, $finance, $id_round, $offer_version, $kode_travel_agent, $travel_agent_text, $operator_text, $kode_operator) {
            [$row_passenger, $trip] = $this->find_row_passenger($class, $row_relation, $id, true);
            $payment = array_key_exists('kode_dinas_metode_pembayaran', $finance) ? $finance['kode_dinas_metode_pembayaran'] : $row_passenger->kode_dinas_metode_pembayaran;
            if (! $payment) {
                throw DinasRefusal::key('payment_method_required');
            }
            if ($harga === null && $row_passenger->tanggal_realisasi !== null && ! $staged) {
                throw DinasRefusal::key('price_before_realisation', ['name' => 'rental car']);
            }
            $service->refuse_unless_issuable($trip, $row_passenger->{$row_relation}, $row_passenger);
            (new DinasBookingRoundService())->refuse_unless_confirmed($row_passenger->{$row_relation}, $id_round, $offer_version, $row_passenger, $harga);
            $service->issue($row_passenger, $number_column, $number, $harga, $path, $nik, $finance, $kode_travel_agent, $travel_agent_text, $operator_text, $kode_operator);
            if (! $staged && $stored !== []) {
                $round = (new DinasBookingRoundService())->current_round($row_passenger->{$row_relation});
                if (! $round) {
                    throw DinasRefusal::key('round_not_in_booking');
                }
                $files_service = new DinasFileService();
                foreach ($stored as $file) {
                    $files_service->record($trip->id, (int) $round->id, $owner_type, (int) $row_passenger->id, $file['seq'], $file['path'], $file['name'], $nik);
                }
            }
            app(DinasNotificationService::class)->issued($trip->id, $row_relation, (int) $row_passenger->{$row_relation}->id);
        }, 'Failed to issue');

        $res['message'] = ($direct ? 'Rental car' : ($row_relation === 'transport' ? 'Ticket' : 'Hotel booking')).' issued successfully';

        $this->jsonTrue($res);
    }

    /**
     * Car and driver of a rental car, free text: everything is required except the notes (the user, 16-12-2026).
     *
     * @return array<string, ?string>
     */
    private function rental_fields(Request $request): array
    {
        $fields = [];
        foreach (['rental_tipe_mobil' => ['Car type', 100], 'rental_plat_nomor' => ['Car plate number', 30], 'rental_nama_driver' => ['Driver name', 100],
            'rental_hp_driver' => ['Driver phone number', 50], 'rental_email' => ['Rental email', 100], 'rental_catatan' => ['Notes', 500]] as $column => [$label, $max]) {
            $value = $request->input($column);
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value === '' && $column !== 'rental_catatan') {
                $this->jsonFalse(['message' => $label.' is required', 'field' => $column]);
            }
            if (mb_strlen($value) > $max) {
                $this->jsonFalse(['message' => "$label may not be longer than $max characters", 'field' => $column]);
            }
            if ($column === 'rental_email' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $this->jsonFalse(['message' => 'Invalid email address', 'field' => $column]);
            }
            // the traveller calls the driver with this number; two numbers may be given ("0812… / 0813…")
            if ($column === 'rental_hp_driver' && (strlen((string) preg_replace('/\D/', '', $value)) < 8 || preg_match('/[^\d\s+()\/,.-]/', $value))) {
                $this->jsonFalse(['message' => 'Invalid phone number', 'field' => $column]);
            }
            $fields[$column] = $value === '' ? null : $value;
        }

        return $fields;
    }

    // A sent field replaces the value, '' clears it, an unsent field stays. At least one field is required.
    private function fee_passenger(Request $request, string $class, string $row_relation)
    {
        $nik = $this->getNik($request->bearerToken());
        $id = $request->input('id', '');
        $input = $request->all();

        $changes = [];
        // harga_tambahan: the additional price of an issued rental car (the user, 16-12-2026)
        foreach (array_merge(['biaya_reschedule', 'biaya_refund', 'catatan_biaya'], $row_relation === 'transport' ? ['harga_tambahan'] : []) as $column) {
            if (! array_key_exists($column, $input)) {
                continue;
            }
            $value = is_string($input[$column]) ? trim($input[$column]) : $input[$column];
            $value = $value === '' ? null : $value;
            if ($value !== null && ! is_scalar($value)) {
                $res['message'] = ucfirst(str_replace('_', ' ', $column)).' is not valid!';

                return $this->jsonFalse($res);
            }
            if ($value !== null && $column !== 'catatan_biaya' && (! preg_match('/^\d+$/', (string) $value) || (float) $value > 2147483647)) {
                $res['message'] = ($column === 'harga_tambahan' ? 'Additional price' : ucfirst(str_replace('_', ' ', $column))).' must be a whole number of at least 0!';

                return $this->jsonFalse($res);
            }
            $changes[$column] = $value === null ? null : ($column === 'catatan_biaya' ? (string) $value : (int) $value);
        }
        $service = new DinasBookingService();
        $this->answer_refusal(fn () => $service->refuse_unless_om($nik));
        $finance = $this->answer_refusal(fn () => $service->finance_changes($input, $row_relation === 'transport'));
        if (! $changes && ! $finance) {
            $res['message'] = 'Biaya reschedule, biaya refund, catatan biaya or a finance field is required!';

            return $this->jsonFalse($res);
        }
        $changes += $finance;

        $id_round = $input['id_round'] ?? null;
        $key = $input['idempotency_key'] ?? null;
        if (($id_round !== null && ! is_scalar($id_round)) || ($key !== null && (! is_string($key) || strlen($key) > 64))) {
            return $this->jsonFalse(['message' => 'Invalid round or idempotency key']);
        }
        $this->in_transaction(function () use ($class, $row_relation, $id, $changes, $nik, $id_round, $key) {
            [$row_passenger] = $this->find_row_passenger($class, $row_relation, $id, true, $id_round);
            if (array_key_exists('harga_tambahan', $changes) && ! DinasBookingService::direct_issue($row_passenger->{$row_relation})) {
                throw new DinasRefusal('Only a rental car has an additional price');
            }
            (new DinasBookingRoundService())->adjust_fees($row_passenger->{$row_relation}, $row_passenger, $id_round, $changes, $key, $nik);
        }, 'Failed to save the fees');

        $res['message'] = array_key_exists('harga_tambahan', $changes) ? 'Additional price saved' : 'Fees saved successfully';

        return $this->jsonTrue($res);
    }

    // [row with leg, trip] for a transport / hotel row id; $lock locks the trip row (inside a transaction).
    protected function find_row(string $class, $id, bool $lock): array
    {
        if ($id === '' || $id === null) {
            throw DinasRefusal::key('id_is_required');
        }
        if ($lock) {
            return (new DinasBookingRoundService())->lock_booking($class, $id);
        }
        $row = $class::with($class === TrnDinasTransportModel::class ? ['leg', 'transport_type'] : ['leg'])->where('id', $id)->first();
        if (! $row) {
            throw DinasRefusal::key('item_not_found', ['item' => $class === TrnDinasTransportModel::class ? 'Transport' : 'Hotel']);
        }

        return [$row, $this->trip_of($row->leg->id_dinas, $lock)];
    }

    // [row passenger with its row (+ leg) and passenger, trip].
    protected function find_row_passenger(string $class, string $row_relation, $id, bool $lock, $historical_round = null): array
    {
        if ($id === '' || $id === null) {
            throw DinasRefusal::key('id_is_required');
        }
        $row_passenger = $class::with([$row_relation.'.leg', 'passenger'])->where('id', $id)->first();
        if (! $row_passenger && $lock && $historical_round) {
            $round = \App\Models\TrnDinasBookingRoundModel::find($historical_round);
            $foreign = 'id_'.$row_relation;
            if (! $round || ! $round->{$foreign}) {
                throw DinasRefusal::key('historical_passenger_not_found');
            }
            [$parent, $trip] = (new DinasBookingRoundService())->lock_booking(
                $row_relation === 'transport' ? TrnDinasTransportModel::class : TrnDinasHotelModel::class,
                $round->{$foreign}
            );
            if ((int) $parent->id_current_booking_round === (int) $round->id) {
                throw DinasRefusal::key('current_passenger_link_not_found');
            }
            $round = \App\Models\TrnDinasBookingRoundModel::where('id', $round->id)->lockForUpdate()->firstOrFail();
            $data = (new DinasBookingRoundService())->historical_passenger($round, $id);
            $archived = new $class();
            $archived->setRawAttributes($data);
            $archived->setRelation($row_relation, $parent);

            return [$archived, $trip];
        }
        if (! $row_passenger) {
            throw DinasRefusal::key('passenger_not_on_item', ['item' => $row_relation]);
        }
        if ($lock) {
            [$parent, $trip] = (new DinasBookingRoundService())->lock_booking(
                $row_relation === 'transport' ? TrnDinasTransportModel::class : TrnDinasHotelModel::class,
                $row_passenger->{$row_relation}->id
            );
            $row_passenger = $class::where('id', $id)->lockForUpdate()->firstOrFail()->load('passenger');
            $row_passenger->setRelation($row_relation, $parent);

            return [$row_passenger, $trip];
        }

        return [$row_passenger, $this->trip_of($row_passenger->{$row_relation}->leg->id_dinas, $lock)];
    }

    protected function trip_of(string $id, bool $lock): TrnDinasNewModel
    {
        return TrnDinasNewModel::where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    // Runs $check outside a transaction; a refusal answers with its message.
    protected function answer_refusal(callable $check)
    {
        try {
            return $check();
        } catch (DinasRefusal $e) {
            $this->jsonFalse($e->payload());
        }
    }

    private function refuse_unless_pending_om(TrnDinasNewModel $trip): void
    {
        $this->refuse_if_closed($trip);
        if (! $trip->approved_at) {
            throw DinasRefusal::key('trip_waiting_superior');
        }
        if ($trip->approved_final_at) {
            throw DinasRefusal::key('trip_already_approved');
        }
    }

    protected function refuse_if_closed(TrnDinasNewModel $trip): void
    {
        (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
        if ($trip->canceled_at || $trip->rejected_at) {
            throw DinasRefusal::key($trip->canceled_at ? 'trip_canceled' : 'trip_rejected');
        }
    }

    // Runs $work in one ess_transaction transaction (jsonFalse exits the process, so never call it inside $work: throw
    // DinasRefusal). A refusal answers with its message, any other error is logged and answered with $failure.
    protected function in_transaction(callable $work, string $failure): void
    {
        $db = DB::connection('ess_transaction');
        $db->beginTransaction();
        try {
            $work();
            $db->commit();
        } catch (DinasRefusal $e) {
            $db->rollBack();
            $this->jsonFalse($e->payload());
        } catch (Throwable $e) {
            $db->rollBack();
            Log::error($e);
            $this->jsonFalse(['message' => $failure]);
        }
    }

    // Trip row locked for the transaction, with the detail graph.
    protected function lock_trip($id): TrnDinasNewModel
    {
        if ($id === '' || $id === null) {
            throw DinasRefusal::key('trip_id_required');
        }
        $trip = TrnDinasNewModel::where('id', $id)->lockForUpdate()->first();
        if (! $trip) {
            throw DinasRefusal::key('trip_not_found');
        }
        (new DinasBookingRoundService())->lock_parents($trip);

        return $trip->load(DinasTripFormatter::DETAIL_WITH);
    }

    // Trip with the detail graph, or a jsonFalse exit.
    protected function find_trip($id): TrnDinasNewModel
    {
        if ($id === '' || $id === null) {
            $this->jsonFalse(['message' => 'Id dinas is required!']);
        }
        $trip = TrnDinasNewModel::with(DinasTripFormatter::DETAIL_WITH)->where('id', $id)->first();
        if (! $trip) {
            $this->jsonFalse(['message' => 'Dinas not found']);
        }

        return $trip;
    }

    // Refuses a city that is no longer on offer (mst_kota.aktif = 0, such as the merged Jakarta sub-cities). Call after must_exist.
    protected function must_be_active_city(?string $kode, string $label): void
    {
        if ($kode !== null && KotaModel::where('kode', $kode)->where('aktif', 0)->exists()) {
            throw DinasRefusal::key('city_no_longer_available', ['arg1' => $label]);
        }
    }
}

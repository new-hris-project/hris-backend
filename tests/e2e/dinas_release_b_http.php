<?php

// Full authenticated HTTP smoke against HRIS :8001 and ESS :8002. Uses the documented dummy login.
// E2E_PASSWORD is required; tokens never appear in output. All trip/OM/file fixtures are removed.
$argv[1] = 'helpers';
require __DIR__.'/dinas_release_b_races.php';

function wire(string $method, string $url, ?array $body = null, ?string $token = null): array
{
    $ch = curl_init($url);
    $headers = ['User-Agent: PostmanRuntime/ReleaseB', 'Accept: application/json'];
    if ($token) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $transport_error = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode((string) $raw, true);

    return ['code' => $code, 'data' => $data, 'raw' => $raw, 'transport_error' => $transport_error];
}
function succeeds(array $r): bool
{
    return in_array($r['data']['success'] ?? false, [true, 'true'], true);
}
function api_check(string $name, array $r, bool $expected): array
{
    if (succeeds($r) !== $expected || $r['code'] === 0 || $r['code'] >= 500) {
        throw new RuntimeException('FAIL '.$name.': '.$r['code'].' '.substr((string) $r['raw'], 0, 600));
    }
    echo 'PASS '.$name."\n";

    return $r['data']['data'] ?? [];
}
$h = 'http://127.0.0.1:8001/api/';
$e = 'http://127.0.0.1:8002/api/';
$tokens = [];
$paths = [];
$seat = null;
try {
    $password = getenv('E2E_PASSWORD');
    if (! $password) {
        throw new RuntimeException('Set E2E_PASSWORD');
    }
    $users = rtrim(env('USERS_API_URL'), '/').'/api/login';
    foreach (['hris_web', 'ess_mobile'] as $application) {
        $login = wire('POST', $users, ['nik' => $by, 'password' => $password, 'app_name' => $application, 'notification_id' => '']);
        $tokens[$application] = $login['data']['remember_token'] ?? null;
        if (! is_string($tokens[$application]) || $tokens[$application] === '') {
            throw new RuntimeException('Authentication failed: HTTP '.$login['code'].' '.($login['data']['message'] ?? $login['transport_error']));
        }
        check(true, 'authenticated '.$application);
    }
    [$trip, $hotel, $link] = fixture(true);
    $trip->created_by = $by;
    $trip->save();
    api_check('non-OM cannot book', wire('PATCH', $h.'book_dinas_hotel', ['id' => $hotel->id, 'file' => 'invalid'], $tokens['hris_web']), false);
    $seat = new \App\Models\DinasOmAssignmentModel();
    $seat->id_so_detail = 47;
    $seat->nik = $by;
    $seat->start_date = '2026-01-01';
    $seat->save();
    $file = base64_encode("%PDF-1.4\nRelease B test\n%%EOF\n");
    $book = ['id' => $hotel->id, 'file' => $file, 'tanggal_pesan' => '2026-11-03', 'prices' => [['id' => $link->id, 'harga' => 250000]]];
    api_check('OM books quoted hotel offer', wire('PATCH', $h.'book_dinas_hotel', $book, $tokens['hris_web']), true);
    $round = (new \App\Services\DinasBookingRoundService())->current_round($hotel->fresh());
    api_check('repeat booking refuses', wire('PATCH', $h.'book_dinas_hotel', $book, $tokens['hris_web']), false);
    api_check('employee sees capabilities', wire('GET', $e.'dinas_request/detail?id='.urlencode($trip->id), null, $tokens['ess_mobile']), true);
    api_check('pending offer cannot issue', wire('PATCH', $h.'issued_dinas_hotel_passenger', ['id' => $link->id, 'id_round' => $round->id, 'offer_version' => 1, 'nomor_booking' => 'TEST', 'harga' => 250000, 'file' => $file], $tokens['hris_web']), false);
    $confirm = ['id' => $hotel->id, 'id_round' => $round->id, 'offer_version' => 1, 'decision' => 'accept'];
    api_check('employee confirms own offer', wire('PATCH', $e.'dinas_request/hotel/confirm', $confirm, $tokens['ess_mobile']), true);
    $replace = ['id' => $hotel->id, 'id_round' => $round->id, 'offer_version' => 1, 'reason' => 'Corrected supplier offer', 'file' => $file, 'prices' => [['id' => $link->id, 'harga' => 260000]]];
    api_check('OM publishes replacement in same round', wire('PATCH', $h.'replace_dinas_hotel_offer', $replace, $tokens['hris_web']), true);
    api_check('stale confirmation refuses', wire('PATCH', $e.'dinas_request/hotel/confirm', $confirm, $tokens['ess_mobile']), false);
    $confirm['offer_version'] = 2;
    api_check('employee confirms revised price', wire('PATCH', $e.'dinas_request/hotel/confirm', $confirm, $tokens['ess_mobile']), true);
    $issue = ['id' => $link->id, 'id_round' => $round->id, 'offer_version' => 2, 'nomor_booking' => 'TEST', 'harga' => 260000, 'file' => $file];
    api_check('OM issues accepted price', wire('PATCH', $h.'issued_dinas_hotel_passenger', $issue, $tokens['hris_web']), true);
    api_check('booked DELETE refuses cancellation bypass', wire('DELETE', $h.'dinas_hotel', ['id' => $hotel->id, 'reason' => 'Must request'], $tokens['hris_web']), false);
    $cancellation = api_check('requester asks supplier cancellation', wire('POST', $e.'dinas_request/hotel/cancellation', ['id' => $hotel->id, 'id_round' => $round->id, 'reason' => 'Supplier cancel'], $tokens['ess_mobile']), true);
    api_check('pending supplier cancellation blocks issue', wire('PATCH', $h.'issued_dinas_hotel_passenger', $issue, $tokens['hris_web']), false);
    api_check('OM completes supplier cancellation', wire('PATCH', $h.'complete_dinas_booking_cancellation', ['id' => $cancellation['id'], 'id_round' => $round->id, 'reason' => 'Supplier reference HTTP-1'], $tokens['hris_web']), true);
    api_check('OM rebooks explicitly', wire('POST', $h.'rebook_dinas_hotel', ['id' => $hotel->id, 'id_round' => $round->id, 'reason' => 'New supplier attempt'], $tokens['hris_web']), true);
    api_check('old round fee stays available', wire('PATCH', $h.'dinas_hotel_passenger_fee', ['id' => $link->id, 'id_round' => $round->id, 'biaya_refund' => 50000, 'idempotency_key' => 'http-fee-1'], $tokens['hris_web']), true);
    $history = api_check('employee reads round history', wire('GET', $e.'dinas_request/booking/history?id_dinas='.urlencode($trip->id), null, $tokens['ess_mobile']), true);
    $oldpath = $round->fresh()->booking_file_path;
    api_check('employee reads archived booking file', wire('GET', $e.'dinas_request/file?id='.urlencode($trip->id).'&id_round='.$round->id.'&file_path='.urlencode($oldpath), null, $tokens['ess_mobile']), true);
    // Separate open trip: superior decision is keyed to the cancellation request, not the original approval.
    [$superior_trip, $unused] = fixture();
    $superior_trip->nik = $requester;
    $superior_trip->created_by = $requester;
    $superior_trip->save();
    $pending = (new \App\Services\DinasCancellationService())->request_trip($superior_trip->load(\App\Services\DinasTripFormatter::DETAIL_WITH), $superior_trip->revision, 'Superior HTTP test', $requester);
    api_check('pending trip cancellation freezes finish', wire('POST', $h.'finish_dinas', ['id' => $superior_trip->id, 'actual_return_date' => '2026-11-03'], $tokens['hris_web']), false);
    api_check('superior sees cancellation inbox', wire('GET', $e.'dinas_request/cancellation/inbox', null, $tokens['ess_mobile']), true);
    api_check('designated superior approves cancellation', wire('PATCH', $e.'dinas_request/cancellation/approve', ['id' => $pending->id, 'revision' => $superior_trip->revision], $tokens['ess_mobile']), true);
    // Same login is an outsider to this fixture; its API keys must not grant ownership.
    [$outsider_trip, $outsider_hotel, $outsider_link] = fixture();
    $outsider_trip->nik = $requester;
    $outsider_trip->created_by = '9800000001';
    $outsider_trip->approver_nik = '2020040015';
    $outsider_trip->save();
    (new \App\Services\DinasBookingService())->book($outsider_hotel, 'http-fake-offer.pdf', $by);
    $outsider_round = (new \App\Services\DinasBookingRoundService())->current_round($outsider_hotel);
    api_check('outsider cannot confirm', wire('PATCH', $e.'dinas_request/hotel/confirm', ['id' => $outsider_hotel->id, 'id_round' => $outsider_round->id, 'offer_version' => 1, 'decision' => 'accept'], $tokens['ess_mobile']), false);
    api_check('outsider cannot cancel booking', wire('POST', $e.'dinas_request/hotel/cancellation', ['id' => $outsider_hotel->id, 'id_round' => $outsider_round->id, 'reason' => 'Outsider'], $tokens['ess_mobile']), false);
    [$candidate, $candidate_hotel] = fixture();
    $candidate->nik = null;
    $candidate->approver_nik = null;
    $candidate->kode_candidate = \App\Models\TrnCandidateModel::value('kode');
    $candidate->save();
    (new \App\Services\DinasBookingService())->book($candidate_hotel, 'http-candidate-offer.pdf', $by);
    $candidate_round = (new \App\Services\DinasBookingRoundService())->current_round($candidate_hotel);
    // since 09-12-2026 the requester of a candidate trip confirms OM's offer, as on an employee trip; OM may no longer record it
    api_check('OM cannot record a candidate confirmation', wire('PATCH', $h.'confirm_dinas_candidate_offer', ['type' => 'hotel', 'id' => $candidate_hotel->id, 'id_round' => $candidate_round->id, 'offer_version' => 1, 'reason' => 'Candidate confirmed by phone'], $tokens['hris_web']), false);
    api_check('candidate offer waits for the requester', ['code' => 200, 'raw' => '', 'data' => ['success' => $candidate_round->fresh()->confirmation_status === 'pending']], true);
    echo "HTTP role and lifecycle smoke completed.\n";
} finally {
    foreach ($trips as $id) {
        foreach (\App\Models\TrnDinasBookingRoundModel::where('id_dinas', $id)->with('events')->get() as $round) {
            $paths = array_merge($paths, (new \App\Services\DinasBookingRoundService())->round_files($round));
        }
    }
    foreach (array_unique($paths) as $path) {
        $absolute = realpath(storage_path($path));
        if ($absolute && is_file($absolute) && str_starts_with($absolute, realpath(storage_path()).DIRECTORY_SEPARATOR)) {
            unlink($absolute);
        }
    }
    $seat?->delete();
    $cleanup = proc_open([PHP_BINARY, __DIR__.'/dinas_release_b_races.php', 'recover'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
    if (is_resource($cleanup)) {
        fclose($pipes[0]);
        proc_close($cleanup);
    }
    echo "HTTP fixtures and referenced uploads removed.\n";
}

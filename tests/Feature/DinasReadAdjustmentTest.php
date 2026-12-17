<?php

namespace Tests\Feature;

use App\Http\Controllers\ESSController;
use App\Http\Controllers\DinasOMCreateController;
use App\Services\DinasListQueryService;
use App\Models\TrnDinasNewModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\DinasDatabaseTestCase;

class DinasReadAdjustmentTest extends DinasDatabaseTestCase
{
    public function test_medical_query_cannot_broaden_authenticated_nik(): void
    {
        $this->table('trn_medical', ['nik', 'approved_hrd_at', 'rejected_hrd_at', 'approved_superior_at', 'rejected_superior_at', 'canceled_at', 'kode_medical_type', 'id_keluarga', 'id_dinas'], true);
        $this->table('trn_medical_detail', ['id_trn_medical']);
        $this->table('trn_medical_image', ['id_trn_medical']);
        $this->table('trn_saldo_medical_usage', ['id_trn_medical', 'id_saldo_medical', 'amount']);
        DB::table('trn_medical')->insert([
            ['id' => 'M1', 'nik' => 'EMP', 'approved_hrd_at' => '2026-11-05'],
            ['id' => 'M2', 'nik' => 'OTHER', 'approved_hrd_at' => '2026-11-05'],
        ]);
        $controller = new class extends ESSController {
            public array $payload = [];
            public function getNik(mixed $token): string { return 'EMP'; }
            public function jsonTrue(mixed $param = false, mixed $code = false): never { $this->payload = $param; throw new ReadResponse(); }
        };
        try {
            $controller->trn_medical(new Request(['nik' => 'OTHER']));
        } catch (ReadResponse) {
        }
        $this->assertSame(['M1'], array_column($controller->payload['data'], 'id'));
    }

    public function test_candidate_hotel_lookup_without_nik_includes_city_and_province(): void
    {
        $this->table('trn_candidate', ['kode', 'active']);
        $this->table('mst_hotel', ['kode', 'nama', 'kode_kota', 'active', 'from_job_level', 'to_job_level', 'kode_hotel_stars']);
        $this->table('mst_hotel_room_type', ['kode_hotel', 'kode_room_type']);
        DB::table('trn_candidate')->insert(['kode' => 'CANDIDATE', 'active' => 1]);
        $this->master('/kota', ['kode' => 'CITY', 'kode_provinsi' => 'PROVINCE']);
        DB::table('mst_hotel')->insert([
            ['kode' => 'H1', 'nama' => 'City hotel', 'kode_kota' => 'CITY', 'active' => 1, 'from_job_level' => 'J'],
            ['kode' => 'H2', 'nama' => 'Province hotel', 'kode_kota' => 'PROVINCE', 'active' => 1, 'from_job_level' => 'J'],
            ['kode' => 'H3', 'nama' => 'Inactive hotel', 'kode_kota' => 'CITY', 'active' => 0, 'from_job_level' => 'J'],
        ]);
        $controller = new class extends DinasOMCreateController {
            public array $payload = [];
            public function jsonTrue(mixed $param = false, mixed $code = false): never { $this->payload = $param; throw new ReadResponse(); }
            public function jsonFalse(mixed $param = false, mixed $code = false): never { throw new RuntimeException(json_encode($param)); }
        };
        try {
            $controller->dinas_hotels(new Request(['kode_candidate' => 'CANDIDATE', 'kode_kota' => 'CITY']));
        } catch (ReadResponse) {
        }
        $this->assertSame(['H1', 'H2'], array_column($controller->payload['data']->all(), 'kode'));
    }

    public function test_exact_nik_filter_and_summary_are_independent(): void
    {
        [$row] = $this->bookedTransport();
        $trip = new TrnDinasNewModel();
        $trip->forceFill(['id' => 'WAITING', 'nik' => 'OTHER', 'start_date' => '2027-01-01', 'end_date' => '2027-01-10'])->save();
        $this->table('trn_dinas_hotel', ['id_destination', 'booking_at', 'canceled_at', 'id_current_booking_round']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'issued_at']);
        $service = new DinasListQueryService();
        $summary = $service->summary(TrnDinasNewModel::query());
        $filtered = $service->apply(TrnDinasNewModel::query(), ['nik' => 'EMP'])->pluck('id')->all();
        $this->assertSame(['TEST-TRIP'], $filtered);
        $this->assertSame(1, $summary['waiting']);
        $this->assertSame(1, $summary['coming_up']);
        // The booked transport is offered and waits for the requester's answer; the unapproved trip is in no queue.
        $this->assertSame(['needs_booking' => 0, 'waiting_acceptance' => 1, 'ready_to_issue' => 0, 'needs_new_offer' => 0, 'supplier_follow_up' => 0, 'reschedule_to_process' => 0], $summary['queues']);
    }

    public function test_booking_filter_and_counts_work_without_loading_individual_trip_rows(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('trn_dinas_hotel', ['id_destination', 'booking_at', 'canceled_at', 'id_current_booking_round']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'issued_at']);
        $this->table('trn_dinas_change_log', ['id_dinas', 'seen_by_om_at']);
        $service = new DinasListQueryService();
        $query = $service->apply(TrnDinasNewModel::query(), ['has_booking' => 1]);
        $trip = $service->with_counts($query)->firstOrFail();
        $this->assertSame(1, $trip->active_transport_count);
        $this->assertSame(1, $trip->booked_transport_count);
        $this->assertSame(0, $trip->issued_transport_count);
        $this->assertSame(0, $trip->unseen_changes);
    }
}

class ReadResponse extends RuntimeException {}

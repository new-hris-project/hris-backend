<?php

namespace Tests\Feature;

use App\Services\DinasChangeLogService;
use App\Models\TrnDinasNewApprovalModel;
use App\Models\TrnDinasChangeLogModel;
use App\Models\TrnDinasPassengerModel;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

class DinasChangeLogTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->table('trn_dinas_change_log', ['id_dinas', 'item_type', 'item_id', 'action', 'changes', 'reason', 'reapproval', 'seen_by_om_at', 'seen_by_om_by', 'created_by', 'notification_pending']);
    }

    public function test_changes_are_logged_only_after_first_approval_and_identity_numbers_are_redacted(): void
    {
        [$row] = $this->bookedTransport();
        $trip = $row->leg->dinas;
        $trip->setRelation('approvals', collect());
        $service = new DinasChangeLogService();
        $service->record_item($trip, 'passenger', 1, ['guest_name' => 'Before', 'passport_number' => 'SECRET123'], ['guest_name' => 'After', 'passport_number' => 'SECRET456'], 'EMP', false);
        $this->assertSame(0, TrnDinasChangeLogModel::count());
        $approval = new TrnDinasNewApprovalModel();
        $approval->forceFill(['step' => 'superior', 'action' => 'approved']);
        $trip->setRelation('approvals', collect([$approval]));
        $service->record_item($trip, 'passenger', 1, ['guest_name' => 'Before', 'passport_number' => 'SECRET123'], ['guest_name' => 'After', 'passport_number' => 'SECRET456'], 'EMP', false);
        $log = TrnDinasChangeLogModel::firstOrFail();
        $this->assertSame(['old' => 'Before', 'new' => 'After'], $log->changes['guest_name']);
        $this->assertStringNotContainsString('SECRET', json_encode($log->changes));
    }

    public function test_a_rolled_back_edit_cannot_leave_a_change_log(): void
    {
        [$row] = $this->bookedTransport();
        $trip = $row->leg->dinas;
        $approval = new TrnDinasNewApprovalModel();
        $approval->forceFill(['step' => 'superior', 'action' => 'approved']);
        $trip->setRelation('approvals', collect([$approval]));
        DB::connection('ess_transaction')->beginTransaction();
        (new DinasChangeLogService())->record_item($trip, 'transport', $row->id, ['deskripsi' => 'Before'], ['deskripsi' => 'After'], 'EMP', false);
        DB::connection('ess_transaction')->rollBack();
        $this->assertSame(0, TrnDinasChangeLogModel::count());
    }

    public function test_log_presentation_returns_actor_and_master_names(): void
    {
        $this->person(['nik' => 'EMP', 'nama' => 'Employee Name']);
        DB::table('mst_transport_operator')->insert(['kode' => 'GA', 'nama' => 'Garuda Indonesia', 'active' => 1]);
        $log = new TrnDinasChangeLogModel();
        $log->forceFill(['created_by' => 'EMP', 'changes' => ['kode_operator_requested' => ['old' => null, 'new' => 'GA']]]);
        $output = (new DinasChangeLogService())->present(collect([$log]));
        $this->assertSame('Employee Name', $output[0]['nama_created_by']);
        $this->assertSame('Garuda Indonesia', $output[0]['changes']['kode_operator_requested']['new']);
        $this->assertSame('GA', $output[0]['changes']['kode_operator_requested']['new_code']);
        $guest = new TrnDinasPassengerModel();
        $guest->forceFill(['id_dinas' => 'TEST-TRIP', 'passenger_type' => 'guest', 'guest_name' => 'Guest Name'])->save();
        $log->changes = ['passengers' => ['old' => [], 'new' => [$guest->id]]];
        $output = (new DinasChangeLogService())->present(collect([$log]));
        $this->assertSame('Guest Name', $output[0]['changes']['passengers']['new'][0]['nama']);
    }
}

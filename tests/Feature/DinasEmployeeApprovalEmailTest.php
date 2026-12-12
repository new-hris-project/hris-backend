<?php

namespace Tests\Feature;

use App\Models\TrnDinasNewModel;
use App\Services\ApprovalEmailService;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use App\Mail\ApprovalRequestEmail;
use App\Models\TrnApprovalEmailTokenModel;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DinasEmployeeApprovalEmailTest extends TestCase
{
    public function test_approval_email_can_render_its_links(): void
    {
        $mail = new ApprovalRequestEmail('Approval needed', 'Business trip', 'Superior', ['Employee' => 'Target'],
            'https://ess.test/approval/approve-token', 'https://ess.test/approval/reject-token', null, '7 Nov 2026');
        $html = $mail->render();
        $this->assertStringContainsString('https://ess.test/approval/approve-token', $html);
        $this->assertStringContainsString('https://ess.test/approval/reject-token', $html);
    }

    public function test_token_model_is_loadable_without_database_access(): void
    {
        $model = new TrnApprovalEmailTokenModel();
        // full-api: the table lives in ess_transaction_api (connection ess_transaction), where api-ess reads the emailed link
        $this->assertSame('approval_email_token', $model->getTable());
        $this->assertSame('ess_transaction', $model->getConnectionName());
        $this->assertSame('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', $model->hash_token('abc'));
    }

    public function test_superiorless_golden_trip_sends_no_mail(): void
    {
        $this->assertTrue(class_exists(ApprovalEmailService::class));
        Mail::fake();
        $trip = new TrnDinasNewModel();
        $trip->nik = 'TARGET';
        $trip->approved_at = '2026-11-04 10:00:00';
        $trip->approved_final_at = $trip->approved_at;
        $service = new class($trip) extends ApprovalEmailService {
            public function __construct(private TrnDinasNewModel $trip) {}
            protected function trip_for_email(string $id): ?TrnDinasNewModel { return $this->trip; }
        };
        $service->send_dinas_superior('TRIP');
        Mail::assertNothingSent();
    }
}

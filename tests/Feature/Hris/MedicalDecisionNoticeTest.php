<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\EssOnBehalf;
use App\Services\MedicalDecisionNotice;
use RuntimeException;

/** The employee of a medical claim is told of the decision of Medical Process through api-ess (17-12-2026). */
class MedicalDecisionNoticeTest extends HrisTestCase
{
    public function test_the_decision_is_sent_to_ess_with_the_one_who_decided(): void
    {
        $ess = \Mockery::mock(EssOnBehalf::class);
        $ess->shouldReceive('call')->once()->with('POST', 'medical_decided', '', [], ['id' => '2026/12/RJ/1', 'event' => 'approved', 'by' => 'E001'])->andReturn([200, ['success' => true]]);
        $this->app->instance(EssOnBehalf::class, $ess);
        MedicalDecisionNotice::send('2026/12/RJ/1', MedicalDecisionNotice::APPROVED, 'E001');
    }

    public function test_ess_not_reachable_does_not_break_the_decision(): void
    {
        $ess = \Mockery::mock(EssOnBehalf::class);
        $ess->shouldReceive('call')->once()->andThrow(new RuntimeException('down'));
        $this->app->instance(EssOnBehalf::class, $ess);
        MedicalDecisionNotice::send('2026/12/RJ/1', MedicalDecisionNotice::REJECTED, 'E001');
        $this->addToAssertionCount(1);
    }
}

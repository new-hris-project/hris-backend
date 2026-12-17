<?php

namespace App\Services\Hris;

/**
 * The rights of the recruitment portal for a HRIS user (the user, 08-12-2026): HR grants menus and buttons in User Group as for
 * every HRIS menu; this map turns them into the action keys of the old recruitment app (hris_web.recruitment.<feature>.<action>),
 * which the portal and the recruitment screens of HRIS still check (recruiter scope, OD, C&B, onboarding, shortlist).
 * A key is [menu, button]: the button null means the menu may be opened. "See every recruiter's data" (view_all) is the Approve
 * button of Recruitment Process for every feature (the user's call, 08-12-2026).
 */
class RecruitmentAccess
{
    public const PROCESS = '/recruitment_process';

    public const CNB_PROPOSAL = '/recruitment_cnb_proposal';

    /** key (without hris_web.recruitment.) => [HRIS menu, button or null] */
    public const MAP = [
        'recruitment_dashboard.view' => ['/recruitment_dashboard', null],

        'recruitment_employee_request.view' => ['/recruitment_employee_request', null],
        'recruitment_employee_request.create' => ['/recruitment_employee_request', 'Add'],
        'recruitment_employee_request.view_all' => [self::PROCESS, 'Approve'],
        'recruitment_employee_request.od_verify' => ['/recruitment_employee_request', 'Approve'],
        'recruitment_employee_request.assign_recruiter' => ['/recruitment_employee_request', 'Edit'],
        'recruitment_employee_request.edit_flags' => ['/recruitment_employee_request', 'Edit'],
        'recruitment_employee_request.post_vacancy' => ['/recruitment_employee_request', 'Post'],

        'recruitment_job_vacancy.view' => ['/recruitment_job_vacancy', null],
        'recruitment_job_vacancy.view_all' => [self::PROCESS, 'Approve'],
        'recruitment_job_vacancy.edit' => ['/recruitment_job_vacancy', 'Edit'],
        'recruitment_job_vacancy.export' => ['/recruitment_job_vacancy', 'Export'],

        'recruitment_candidate_database.view' => ['/recruitment_candidate_database', null],
        'recruitment_candidate_database.view_all' => [self::PROCESS, 'Approve'],
        'recruitment_candidate_database.start_process' => ['/recruitment_candidate_database', 'Add'],
        'recruitment_candidate_database.shortlist' => ['/recruitment_candidate_database', 'Edit'],
        'recruitment_candidate_database.add_to_pool' => ['/recruitment_candidate_database', 'Edit'],
        'recruitment_candidate_database.reject' => ['/recruitment_candidate_database', 'Delete'],
        'recruitment_candidate_database.blacklist' => ['/recruitment_candidate_database', 'Approve'],
        'recruitment_candidate_database.unblacklist' => ['/recruitment_candidate_database', 'Approve'],

        'recruitment_candidate_personal_data_center.view' => ['/recruitment_candidate_personal_data_center', null],
        'recruitment_candidate_personal_data_center.view_all' => [self::PROCESS, 'Approve'],
        'recruitment_candidate_personal_data_center.edit' => ['/recruitment_candidate_personal_data_center', 'Edit'],

        'recruitment_process.view' => [self::PROCESS, null],
        'recruitment_process.view_all' => [self::PROCESS, 'Approve'],
        'recruitment_process.approve_screening' => [self::PROCESS, 'Approve'],
        'recruitment_process.approve_retest' => [self::PROCESS, 'Approve'],
        'recruitment_process.post_any' => [self::PROCESS, 'Approve'],
        'recruitment_process.create' => [self::PROCESS, 'Add'],
        'recruitment_process.edit_profile' => [self::PROCESS, 'Edit'],
        'recruitment_process.confirm_form' => [self::PROCESS, 'Edit'],
        'recruitment_process.reject_form' => [self::PROCESS, 'Edit'],
        'recruitment_process.schedule_interview' => [self::PROCESS, 'Edit'],
        'recruitment_process.reschedule_interview' => [self::PROCESS, 'Edit'],
        'recruitment_process.add_interviewer' => [self::PROCESS, 'Edit'],
        'recruitment_process.score_interview' => [self::PROCESS, 'Edit'],
        'recruitment_process.assign_test' => [self::PROCESS, 'Edit'],
        'recruitment_process.generate_account' => [self::PROCESS, 'Edit'],
        'recruitment_process.schedule_mcu' => [self::PROCESS, 'Edit'],
        'recruitment_process.record_mcu_result' => [self::PROCESS, 'Edit'],
        'recruitment_process.issue_mcu_letter' => [self::PROCESS, 'Edit'],
        'recruitment_process.mcu_second_opinion' => [self::PROCESS, 'Edit'],
        'recruitment_process.upload_document' => [self::PROCESS, 'Edit'],
        'recruitment_process.approve_document' => [self::PROCESS, 'Edit'],
        'recruitment_process.reject_document' => [self::PROCESS, 'Edit'],
        'recruitment_process.edit_onboarding' => [self::PROCESS, 'Edit'],
        'recruitment_process.remove_interviewer' => [self::PROCESS, 'Delete'],
        'recruitment_process.pass_step' => [self::PROCESS, 'Post'],
        'recruitment_process.fail_step' => [self::PROCESS, 'Post'],
        'recruitment_process.fail_documents' => [self::PROCESS, 'Post'],
        'recruitment_process.issue_contract_letter' => [self::PROCESS, 'Post'],
        'recruitment_process.fill_new_employee' => [self::PROCESS, 'Post'],
        'recruitment_process.cancel_mcu' => [self::PROCESS, 'Unpost'],
        'recruitment_process.cancel_offering' => [self::PROCESS, 'Unpost'],
        // payroll's onboarding work is on its C&B Proposal menu: payroll does not open Recruitment Process (it would see as a recruiter)
        'recruitment_process.post_onboarding' => [self::CNB_PROPOSAL, 'Post'],
        'recruitment_process.cancel_onboarding' => [self::CNB_PROPOSAL, 'Unpost'],

        'recruitment_cnb_proposal.view' => [self::CNB_PROPOSAL, null],
        'recruitment_cnb_proposal.create' => [self::CNB_PROPOSAL, 'Edit'],
        'recruitment_cnb_proposal.upload_internal_equity' => [self::CNB_PROPOSAL, 'Upload'],
        // the sheet of a C&B proposal is calculated and duplicated by payroll (keys of the portal routes, 09-12-2026)
        'recruitment_cnb_proposal.calculate' => [self::CNB_PROPOSAL, 'Edit'],
        'recruitment_cnb_proposal.duplicate' => [self::CNB_PROPOSAL, 'Edit'],

        'recruitment_cnb_approval.view' => ['/recruitment_cnb_approval', null],
        'recruitment_cnb_approval.approve' => ['/recruitment_cnb_approval', 'Approve'],

        'recruitment_shortlist.view' => ['/recruitment_shortlist', null],
        'recruitment_shortlist.approve' => ['/recruitment_shortlist', 'Approve'],

        'recruitment_contract_letter.view' => ['/recruitment_contract_letter', null],
        'recruitment_contract_letter.download' => ['/recruitment_contract_letter', 'Export'],

        // Failed Candidates opens with Recruitment Process in the old app; it has its own menu in HRIS
        'recruitment_failed_candidate.view' => ['/recruitment_failed_candidate', null],
    ];

    public function __construct(private AccessService $access)
    {
    }

    /** @return string[] the keys the user holds, without the prefix hris_web.recruitment. */
    public function keys(object $user): array
    {
        $menus = $this->access->menus($user);
        $out = [];
        foreach (self::MAP as $key => [$menu, $button]) {
            if ($menus === null || (array_key_exists($menu, $menus) && ($button === null || in_array($button, $menus[$menu], true)))) {
                $out[] = $key;
            }
        }

        return $out;
    }

    public function holds(object $user, string $key): bool
    {
        return in_array($key, $this->keys($user), true);
    }
}

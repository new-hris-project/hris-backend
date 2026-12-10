<?php

namespace App\Services\Hris;

/**
 * The rights of Medical for a HRIS user (the user, 10-12-2026: the module works as in the old HRIS app, on the ESS data).
 * Menus of the old app: Medical Dashboard, Medical Request, Medical Process, Medical Recap (OM); Medical Template, Template
 * Assignment, Generate Medical Balance, Generate Medical Log (Configuration); Medical Type, Medical Limit, Medical Room Type (Master).
 */
class MedicalAccess extends LegacyModuleAccess
{
    public const REQUEST = '/ess_medical_request';

    public const PROCESS = '/ess_medical_claim';

    public const MASTERS = [
        'ess_medical_type' => '/ess_medical_type', 'ess_medical_plafon' => '/ess_medical_plafon', 'ess_kelas_kamar' => '/ess_kelas_kamar',
    ];

    public const MENUS = ['/ess_medical_dashboard', self::REQUEST, self::PROCESS, '/ess_medical_recap', '/ess_medical_template',
        '/ess_medical_template_assignment', '/generate_medical', '/log_generate_medical'];

    public const ACTIONS = [
        'hris_web.om.ess_medical_dashboard.view' => ['/ess_medical_dashboard', null],
        'hris_web.om.ess_medical_recap.view' => ['/ess_medical_recap', null],
        'hris_web.om.ess_medical_recap.export' => ['/ess_medical_recap', 'Export'],

        // Medical Request: a claim for anyone (an employee without ESS, a ship crew), the user's own requests
        'hris_web.ess.ess_medical_request.view' => [self::REQUEST, null],
        'hris_web.ess.ess_medical_request.create' => [self::REQUEST, 'Add'],
        'hris_web.ess.ess_medical_request.edit' => [self::REQUEST, 'Edit'],

        // Medical Process: HR / OM decides the claims approved by the superior
        'hris_web.ess.ess_medical_claim.view' => [self::PROCESS, null],
        'hris_web.ess.ess_medical_claim.create' => [self::PROCESS, 'Add'],
        'hris_web.ess.ess_medical_claim.revise' => [self::PROCESS, 'Edit'],
        'hris_web.ess.ess_medical_claim.approve' => [self::PROCESS, 'Approve'],
        'hris_web.ess.ess_medical_claim.reject' => [self::PROCESS, 'Approve'],

        'hris_web.ess.ess_medical_template.view' => ['/ess_medical_template', null],
        'hris_web.ess.ess_medical_template.create' => ['/ess_medical_template', 'Add'],
        'hris_web.ess.ess_medical_template.activate' => ['/ess_medical_template', 'Edit'],
        'hris_web.ess.ess_medical_template.deactivate' => ['/ess_medical_template', 'Edit'],
        'hris_web.ess.ess_medical_template_assignment.view' => ['/ess_medical_template_assignment', null],
        'hris_web.ess.ess_medical_template_assignment.create' => ['/ess_medical_template_assignment', 'Add'],
        'hris_web.ess.ess_medical_template_assignment.delete' => ['/ess_medical_template_assignment', 'Delete'],
        'hris_web.ess.generate_medical.view' => ['/generate_medical', null],
        'hris_web.ess.generate_medical.generate' => ['/generate_medical', 'Add'],
        'hris_web.ess.generate_medical.export' => ['/generate_medical', 'Export'],
        'hris_web.ess.log_generate_medical.view' => ['/log_generate_medical', null],
    ];
}

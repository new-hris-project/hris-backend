<?php

// The fields of New Employee. The lists (family, education, cards, emergency contacts, work experience) have the same
// fields as in config/hris_employee.php. A field with "secret" is stored encrypted and is only shown masked.
$employee = require __DIR__.'/hris_employee.php';
$ref = fn (string $master, bool $required = true) => ['type' => 'ref', 'ref' => $master, 'required' => $required];
$date = ['type' => 'date'];
$number = ['type' => 'text', 'max' => 50, 'secret' => true];

return [
    'type' => '/new_employee',

    // these have the same name and the same rules as the columns of the employee
    'same' => ['full_name', 'gender', 'birth_date', 'marital_status_code', 'religion_code', 'ethnicity_code', 'nationality_code', 'blood_type', 'is_foreign_worker',
        'work_email', 'personal_email', 'phone_1', 'phone_2', 'id_card_address', 'domicile_address'],

    'profile' => array_intersect_key($employee['fields'], array_flip(['full_name', 'gender', 'birth_date', 'marital_status_code', 'religion_code', 'ethnicity_code',
        'blood_type', 'is_foreign_worker', 'work_email', 'personal_email', 'phone_1', 'phone_2', 'id_card_address'])) + [
            'recruitment_type' => ['type' => 'sel', 'options' => ['New Hire', 'Rehire'], 'required' => true],
            'employee_no' => ['type' => 'text', 'max' => 30, 'pattern' => '/^[A-Za-z0-9._-]+$/', 'message' => 'Use letters, digits, dots, dashes or underscores.'],
            'previous_employee_no' => ['type' => 'text', 'max' => 30],
            'nationality_code' => $ref('/negara'),
            'birth_city_code' => $ref('/kota'),
            'domicile_address' => ['type' => 'area', 'required' => true],
            'company_code' => $ref('/perusahaan'),
            'physical_location_code' => $ref('/lokasi'),
            'payroll_location_code' => $ref('/lokasi'),
            'department_code' => $ref('/department'),
            'job_title_code' => $ref('/posisi'),
            'job_level_code' => $ref('/tingkat_jabatan'),
            'employee_type_code' => $ref('/tipe_karyawan'),
            'join_date' => $date + ['required' => true],
            'start_date' => $date,
            'contract_start' => $date,
            'contract_end' => $date,
            // a province or a city: see NewEmployeeService
            'point_of_hire_code' => ['type' => 'text', 'max' => 50, 'required' => true],
            'is_fresh_graduate' => ['type' => 'bool', 'required' => true],
        ],

    // part => fields of one record
    'parts' => [
        'salary' => [
            'template' => $ref('/template_gaji', false),
            'salary_items' => ['type' => 'items', 'required' => true],
            // Salary Effective Date (the user, 17-12-2026): empty = the join date; not before it. Months from it without a payroll
            // result are back-paid by Monthly Salary (Engine::backPay), e.g. join 01-10, entered in December
            'effective_from' => $date,
        ],
        'bank' => [
            'bank_code' => $ref('/bank', false),
            'account' => ['pattern' => '/^\d{1,50}$/', 'message' => 'Use digits only.'] + $number,
            'account_holder' => ['type' => 'text'],
            // TAB / CASH from the master Bank Account Type; the code is saved (the column is enum TAB, CASH)
            'account_type' => $ref('/bank_account_type', false),
        ],
        'tax' => [
            'ptkp' => ['type' => 'sel', 'options' => ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3']],
            'pph_template' => $ref('/pph_template', false),
            'kpp' => $ref('/kpp', false),
            'tax_number' => $employee['fields']['tax_number'],
            // KTP as NPWP: the server takes the 16 digits of the KTP as the NPWP (New Hire notes, 15-12-2026)
            'ktp_as_npwp' => ['type' => 'sel', 'options' => ['No', 'Yes']],
            'effective_from' => $date,
        ],
        'bpjs_health' => [
            // the BPJS Kesehatan template (as the C&B proposal of a candidate); empty = the first active one (the user, 09-12-2026)
            'template' => $ref('/bpjs_kesehatan', false),
            'is_member' => ['type' => 'bool'],
            'reason_code' => $ref('/bpjs_kes_reason', false),
            'registration_code' => $ref('/npp_bpjs_kes', false),
            'member_no' => $number,
            'effective_from' => $date,
        ],
        'bpjs_employment' => [
            'template' => $ref('/bpjs_tk', false),
            'registration_code' => $ref('/npp_bpjs_tk', false),
            'member_no' => $number,
            'effective_from' => $date,
        ],
        // the last SPT income of an employee who moves in mid-year (all three or none); posting adds it to Last SPT (/employee_last_spt),
        // as the old api-hris draft did (the user, 09-12-2026)
        'last_spt' => [
            'spt_process_date' => $date,
            'spt_13' => ['type' => 'money'],
            'spt_18' => ['type' => 'money'],
        ],
    ],

    // part.field => what the number is encrypted for; the same as in the tables of the employee, so posting only copies it
    'secrets' => [
        'bank.account' => 'employee:bank_account', 'tax.tax_number' => 'employee:tax_number',
        'bpjs_health.member_no' => 'employee:BPJS_HEALTH', 'bpjs_employment.member_no' => 'employee:BPJS_EMPLOYMENT',
    ],

    // assignments of an employee that are changed directly: type => menu and fields. The salary template changes with a
    // salary decision and the location with a PCN.
    'assignments' => [
        'PTKP' => ['menu' => '/employee_ptkp', 'fields' => ['code' => ['type' => 'sel', 'options' => ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3'], 'required' => true]]],
        'KPP' => ['menu' => '/employee_kpp', 'fields' => ['code' => $ref('/kpp')]],
        'PPH_TEMPLATE' => ['menu' => '/employee_template_pph', 'fields' => ['code' => $ref('/pph_template')]],
        // Link to Payroll of PPh-21 Employee Define (UAT 09-12-2026): Yes = the months of the PPh-21 Income Master count from it, not from the salary process
        'LINK_PAYROLL' => ['menu' => '/employee_ptkp', 'fields' => ['code' => ['type' => 'sel', 'options' => ['Yes', 'No'], 'required' => true]]],
        'BPJS_HEALTH' => ['menu' => '/employee_bpjs_kesehatan', 'fields' => ['is_member' => ['type' => 'bool', 'required' => true], 'code' => $ref('/bpjs_kesehatan', false),
            'registration_code' => $ref('/npp_bpjs_kes', false), 'member_no' => $number, 'reason_code' => $ref('/bpjs_kes_reason', false)]],
        'BPJS_EMPLOYMENT' => ['menu' => '/employee_bpjs_tk', 'fields' => ['is_member' => ['type' => 'bool', 'required' => true], 'code' => $ref('/bpjs_tk', false),
            'registration_code' => $ref('/npp_bpjs_tk', false), 'member_no' => $number]],
    ],
    'period' => ['effective_from' => $date + ['required' => true], 'effective_to' => $date],
    // BPJS Kesehatan additional members (BpjsFamilyController): the relation comes from the Family Relation master
    'bpjs_family' => ['name' => ['type' => 'text', 'max' => 150, 'required' => true], 'relation_code' => $ref('/family_relation'),
        'effective_from' => $date + ['required' => true], 'effective_to' => $date, 'note' => ['type' => 'text', 'max' => 300]],
    'bank_menu' => '/employee_bank_account',
    'bank' => [
        'bank_code' => $ref('/bank', false),
        'account' => ['pattern' => '/^\d{1,50}$/', 'message' => 'Use digits only.'] + $number,
        'account_holder' => ['type' => 'text'],
        'account_type' => $ref('/bank_account_type'),
    ],
];

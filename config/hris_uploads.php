<?php

// Server uploads of the screens that save through a form of their own (the user, 15-12-2026: "Dibuatkan saja"; the Upload
// button of the menu in User Access decides who may use them). One entry per upload: the menu, the form it saves through
// (handler) and the sheets of the template with their columns in the order of the form. A column is
// key => [title, type, required, master]. Types: emp (Employee ID), text, date (dd-mm-yyyy), num, money, yesno, ref (code
// or name of the master: the code is sent to the form), sel (a value of the master by code or name: the form takes both),
// opt (one of the fixed words of the form), year, month (1-12). Fields that the system fills are not in a template.
// UploadController reads the file rows, turns them into the request of the form and sends every row through the form's own
// action: the rules, the status (Open, then approval) and the audit are those of the form. One bad row: nothing is saved.

$emp = ['Employee ID', 'emp', true];

return [
    'max_rows' => 3000,

    'bpjs-tk' => [
        'menu' => '/employee_bpjs_tk', 'title' => 'BPJS TK Membership', 'handler' => 'record', 'kind' => 'BPJS_EMPLOYMENT',
        'notes' => ['One row per new membership. It is saved as a Personal Data Change, waiting for approval, like the form.',
            'Template and NPP empty: they come from the mapping of the employee, as in the form. A new membership ends the one in force on the day before.'],
        'sheets' => ['Upload' => ['columns' => [
            'employee_no' => $emp,
            'is_member' => ['Member (Yes/No)', 'yesno', true],
            'code' => ['Template', 'ref', false, '/bpjs_tk'],
            'registration_code' => ['NPP', 'ref', false, '/npp_bpjs_tk'],
            'member_no' => ['Member No', 'text', false],
            'effective_from' => ['Start of Membership', 'date', true],
            'effective_to' => ['End of Membership', 'date', false],
        ]]],
    ],

    'bpjs-kes' => [
        'menu' => '/employee_bpjs_kesehatan', 'title' => 'BPJS Kesehatan Membership', 'handler' => 'record', 'kind' => 'BPJS_HEALTH',
        'notes' => ['One row per new membership. It is saved as a Personal Data Change, waiting for approval, like the form.',
            'Template and BU (Provider) empty: they come from the mapping of the employee, as in the form. Member = No needs the Reason when not a member.'],
        'sheets' => ['Upload' => ['columns' => [
            'employee_no' => $emp,
            'is_member' => ['Member (Yes/No)', 'yesno', true],
            'code' => ['Template', 'ref', false, '/bpjs_kesehatan'],
            'registration_code' => ['BU (Provider)', 'ref', false, '/npp_bpjs_kes'],
            'member_no' => ['Member No', 'text', false],
            'effective_from' => ['Start of Membership', 'date', true],
            'effective_to' => ['End of Membership', 'date', false],
            'reason_code' => ['Reason when not a member', 'ref', false, '/bpjs_kes_reason'],
        ]]],
    ],

    'bank' => [
        'menu' => '/employee_bank_account', 'title' => 'Employee Bank Account', 'handler' => 'record', 'kind' => 'BANK',
        'notes' => ['One row per new bank account. It is saved as a Personal Data Change, waiting for approval, like the form.'],
        'sheets' => ['Upload' => ['columns' => [
            'employee_no' => $emp,
            'bank_code' => ['Bank', 'ref', false, '/bank'],
            'account' => ['Account No.', 'text', false],
            'account_holder' => ['Account Holder', 'text', false],
            'account_type' => ['Account Type', 'ref', true, '/bank_account_type'],
            'effective_from' => ['Start Date', 'date', true],
            'effective_to' => ['End Date', 'date', false],
        ]]],
    ],

    'cnb-diary' => [
        'menu' => '/cnb_exception', 'title' => 'C&B Diary', 'handler' => 'module', 'collection' => '/cnb_exception',
        'notes' => ['One row per exception. It is saved as Open and needs the approval of the C&B Diary, like the form.',
            'Type Not paid or Fixed amount: fill Salary Item (an item by criteria only) and Amount for Fixed amount; Prorate Yes or No (empty = No). Type KPP, NPP BPJS TK, NPP BPJS Kesehatan, PPh 21 Template, BPJS TK Template or BPJS Kesehatan Template: fill Value with a code or name of its master (the user, 17-12-2026).'],
        'sheets' => ['Upload' => ['columns' => [
            'employee_no' => $emp,
            'type' => ['Type', 'opt', true],
            'code' => ['Salary Item', 'ref', false, '/komponen_gaji'],
            'value' => ['Value', 'cnbvalue', false],
            'amount' => ['Amount', 'money', false],
            // Prorate Yes / No (the user, 16/17-12-2026)
            'prorate' => ['Prorate', 'opt', false],
            'from' => ['From', 'date', true],
            'to' => ['To', 'date', false],
            'reason' => ['Reason', 'text', true],
        ]]],
    ],

    // Performance Allowance Rate (Exceptions): one rate per employee and month, Open until approved (the user, 15-12-2026)
    'tp-ik-rate' => [
        'menu' => '/tp_ik_rate', 'title' => 'Performance Allowance Rate (Exceptions)', 'handler' => 'module', 'collection' => '/tp_ik_rate',
        'notes' => ['One row per employee and month. It is saved as Open and needs the approval of the menu, like the form.'],
        'sheets' => ['Upload' => ['columns' => [
            'employee_no' => $emp,
            'period' => ['Period (yyyy-mm)', 'period', true],
            'tp_rate' => ['TP Rate (%)', 'num', true],
            'ik_rate' => ['IK Rate (%)', 'num', true],
        ]]],
    ],

    'pph-income' => [
        'menu' => '/pph_income_master', 'title' => 'PPh-21 Income Master', 'handler' => 'pph_income',
        'notes' => ['One row per amount: employee, year, month, method and PPh item. The rows of one employee and year are one record, Open, waiting for approval, like the form.',
            'An Open record of that employee and year keeps its other amounts; the file changes only the months and items in it. KPP empty: the KPP of the employee in that month.'],
        'sheets' => ['Upload' => ['columns' => [
            'employee_no' => $emp,
            'year' => ['Year', 'year', true],
            'month' => ['Month (1-12)', 'month', true],
            'method' => ['Method (Netto / Gross Up)', 'opt', true],
            'item' => ['PPh Item', 'ref', true, '/komponen_pph'],
            'amount' => ['Amount', 'money', true],
            'kpp' => ['KPP', 'ref', false, '/kpp'],
            'reason' => ['Reason', 'text', false],
        ]]],
    ],

    // Personal Data Center: the fields and lists that its form changes directly; every save is a Personal Data Change waiting
    // for approval (the user, 11-12-2026). Name, gender, birth date, marital status, religion and nationality go through the
    // Personal Data Change menu; job data through a PCN: they are not here. Files (scans) cannot come from Excel.
    'pdc' => [
        'menu' => '/personal_data_center', 'title' => 'Personal Data Center', 'handler' => 'pdc',
        'notes' => ['All rows of one employee become one Personal Data Change, waiting for approval, like a save of the form.',
            'Sheets Contact & Address and Personal: one row per employee; an empty cell does not change the field.',
            'The other sheets: each row adds a new row to that list of the employee. Scans and files are added in the screen.'],
        'sheets' => [
            'Contact & Address' => ['section' => 'employee', 'columns' => [
                'employee_no' => $emp,
                'work_email' => ['Office Email', 'text', false], 'personal_email' => ['Personal Email', 'text', false],
                'phone_1' => ['Phone 1', 'text', false], 'phone_2' => ['Phone 2', 'text', false], 'home_phone' => ['Home Phone', 'text', false],
                'id_card_address' => ['ID Card Address', 'text', false], 'domicile_address' => ['Domicile Address', 'text', false],
                'postal_code' => ['Postal Code', 'text', false],
                'physical.tinggi' => ['Height (cm)', 'num', false], 'physical.berat' => ['Weight (kg)', 'num', false],
            ]],
            'Personal' => ['section' => 'employee', 'columns' => [
                'employee_no' => $emp,
                'birth_place' => ['Birth Place', 'text', false], 'ethnicity_code' => ['Ethnic', 'ref', false, '/etnis'],
                'blood_type' => ['Blood Type', 'sel', false, '/golongan_darah'], 'previous_employee_no' => ['Previous Employee ID', 'text', false],
                'tax_number' => ['NPWP', 'text', false],
            ]],
            'Family' => ['section' => 'family', 'columns' => [
                'employee_no' => $emp,
                'rel' => ['Relation', 'sel', true, '/family_relation'], 'nama' => ['Name', 'text', true], 'jk' => ['Gender (Male/Female)', 'opt', false],
                'tmp' => ['Birth Place', 'text', false], 'tgl' => ['Birth Date', 'date', false], 'hidup' => ['Still Living (Yes/No)', 'yesno', false],
                'tgl_wafat' => ['Date of Death', 'date', false], 'kawin' => ['Marital Status', 'sel', false, '/status_pernikahan'],
                'kerja' => ['Employment Status', 'sel', false, '/family_work_status'], 'pek' => ['Occupation', 'text', false], 'pers' => ['Company', 'text', false],
                'pend' => ['Education', 'sel', false, '/jenjang_pendidikan'], 'siswa' => ['Student (Yes/No)', 'yesno', false], 'telp' => ['Phone', 'text', false],
                'tanggungan' => ['Tax/Medical Dependent (Yes/No)', 'yesno', false],
            ]],
            'Education' => ['section' => 'education', 'columns' => [
                'employee_no' => $emp,
                'tipe' => ['Type (Formal/Non Formal)', 'opt', true], 'jenjang' => ['Education Level', 'sel', true, '/jenjang_pendidikan'], 'jurusan' => ['Major', 'text', false],
                'inst' => ['Institution', 'text', true], 'kota' => ['City', 'text', false], 'mulai_th' => ['Start Year', 'text', false], 'lulus' => ['Graduation Year', 'text', false],
                'ijazah' => ['Certificate No.', 'text', false], 'hasil' => ['Result', 'sel', false, '/education_result'], 'gelar_depan' => ['Front Title', 'text', false],
                'gelar_belakang' => ['End Title', 'text', false], 'terakhir' => ['Highest Education (Yes/No)', 'yesno', false],
            ]],
            'Identity Card' => ['section' => 'id_card', 'columns' => [
                'employee_no' => $emp,
                'tipe' => ['Card Type', 'sel', true, '/id_card_type'], 'no' => ['Card Number', 'text', true], 'terbit' => ['Issued Date', 'date', false],
                'seumur' => ['Valid for Life (Yes/No)', 'yesno', false], 'exp' => ['Expiry Date', 'date', false],
            ]],
            'Emergency Contact' => ['section' => 'emergency', 'columns' => [
                'employee_no' => $emp,
                'nama' => ['Name', 'text', true], 'rel' => ['Relation', 'sel', false, '/family_relation'], 'telp' => ['Phone', 'text', false],
            ]],
            'Work Experience' => ['section' => 'job_experience', 'columns' => [
                'employee_no' => $emp,
                'pers' => ['Company', 'text', true], 'jab' => ['Job Title', 'text', false], 'mulai' => ['Start Date', 'date', false], 'akhir' => ['End Date', 'date', false],
                'gaji_awal' => ['First Salary', 'money', false], 'gaji_akhir' => ['Last Salary', 'money', false], 'alasan' => ['Termination Reason', 'text', false],
                'kota' => ['City', 'text', false], 'alamat' => ['Company Address', 'text', false], 'telp' => ['Phone', 'text', false],
            ]],
            'Training' => ['section' => 'training', 'columns' => [
                'employee_no' => $emp,
                'nama' => ['Training Name', 'text', true], 'tgl' => ['Record Date', 'date', true], 'hasil' => ['Result', 'text', false], 'nilai' => ['Score', 'num', false],
                'grade' => ['Grade', 'text', false], 'sumber' => ['Record Source', 'text', false], 'kebutuhan' => ['Needs By', 'text', false],
                'mulai' => ['Program Start', 'date', false], 'selesai' => ['Program End', 'date', false], 'ikatan' => ['Bond Type', 'text', false],
                'ikatan_akhir' => ['Bond End', 'date', false], 'ket' => ['Description', 'text', false],
            ]],
            'Language' => ['section' => 'language', 'columns' => [
                'employee_no' => $emp,
                'bahasa' => ['Language', 'sel', true, '/language'], 'baca' => ['Reading', 'sel', false, '/language_level'],
                'tulis' => ['Writing', 'sel', false, '/language_level'], 'bicara' => ['Speaking', 'sel', false, '/language_level'],
            ]],
            'Skill' => ['section' => 'skill', 'columns' => [
                'employee_no' => $emp,
                'skill' => ['Skill', 'text', true], 'grup' => ['Skill Group', 'sel', false, '/skill_group'], 'grade' => ['Grade', 'sel', false, '/skill_grade'],
            ]],
            'Organization' => ['section' => 'ex_organization', 'columns' => [
                'employee_no' => $emp,
                'org' => ['Organization', 'text', true], 'jab' => ['Position', 'text', false], 'mulai' => ['Start Date', 'date', false], 'akhir' => ['End Date', 'date', false],
            ]],
            'Other Attribute' => ['section' => 'other_attribute', 'columns' => [
                'employee_no' => $emp,
                'kat' => ['Category', 'sel', true, '/other_attribute_type'], 'attr' => ['Attribute', 'text', true], 'qty' => ['Qty', 'num', false],
                'uom' => ['UOM', 'text', false], 'ket' => ['Remark', 'text', false],
            ]],
            'Other Status' => ['section' => 'other_status', 'columns' => [
                'employee_no' => $emp,
                'st' => ['Status', 'sel', true, '/other_status_type'], 'nilai' => ['Value', 'text', false], 'mulai' => ['Start Date', 'date', true],
                'akhir' => ['End Date', 'date', false], 'ket' => ['Description', 'text', false],
            ]],
            'Document' => ['section' => 'document', 'columns' => [
                'employee_no' => $emp,
                'nama' => ['Document Name', 'text', true], 'no' => ['Document No.', 'text', false], 'rev' => ['Revision', 'text', false],
                'tgl' => ['Issued Date', 'date', false], 'exp' => ['Expiry Date', 'date', false],
            ]],
        ],
    ],
];

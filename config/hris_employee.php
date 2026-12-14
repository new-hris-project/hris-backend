<?php

// Fields of an employee that are changed directly. Company, organization, job, level, type, location, salary, contract and
// resignation only change through a transaction (PCN, SK, termination …), so they are not in this list.
// UAT New Employee (11-12-2026): a phone number has at least 10 digits
$phone = ['type' => 'text', 'max' => 30, 'pattern' => '/^\+?(?:[ ().-]*[0-9]){10,15}[ ().-]*$/', 'message' => 'Use 10 to 15 digits, with an optional + at the start.'];
$year = ['type' => 'text', 'pattern' => '/^(19|20)\d\d$/', 'message' => 'Use a year of 4 digits.'];
$yesNo = ['type' => 'bool'];
$relation = ['type' => 'sel', 'options_from' => '/family_relation'];
$education = ['type' => 'sel', 'options_from' => '/jenjang_pendidikan'];
$level = ['type' => 'sel', 'options_from' => '/language_level'];

return [
    'menu' => '/personal_data_center',
    'salary_menu' => '/current_salary',

    'fields' => [
        // UAT New Employee (11-12-2026): letters; one symbol (. , ' -) may follow a letter: "Muh. Andi. Budiman", not "Muh… Andi"
        'full_name' => ['type' => 'text', 'required' => true, 'pattern' => "/^\\p{L}+(?:(?:[.,'’-]\\s*|\\s+)\\p{L}+)*[.,'’-]?$/u",
            'message' => "Use letters only. One symbol (. , ' -) may follow a letter, e.g. Muh. Andi. Budiman."],
        'gender' => ['type' => 'sel', 'options' => ['Male', 'Female'], 'required' => true],
        'birth_date' => ['type' => 'date', 'required' => true, 'past' => true],
        'birth_place' => ['type' => 'text'],
        'marital_status_code' => ['type' => 'ref', 'ref' => '/status_pernikahan', 'required' => true],
        'religion_code' => ['type' => 'ref', 'ref' => '/agama', 'required' => true],
        'ethnicity_code' => ['type' => 'ref', 'ref' => '/etnis'],
        'nationality_code' => ['type' => 'ref', 'ref' => '/negara'],
        'blood_type' => ['type' => 'sel', 'options_from' => '/golongan_darah'],
        'is_foreign_worker' => $yesNo + ['required' => true],
        'ktp_as_npwp' => $yesNo,
        'previous_employee_no' => ['type' => 'text', 'max' => 30],
        'work_email' => ['type' => 'email'],
        'personal_email' => ['type' => 'email'],
        'phone_1' => $phone,
        'phone_2' => $phone,
        'home_phone' => $phone,
        'id_card_address' => ['type' => 'area'],
        'domicile_address' => ['type' => 'area'],
        'postal_code' => ['type' => 'text', 'max' => 10],
        'tax_number' => ['type' => 'text', 'secret' => true, 'pattern' => '/^(?:[ .-]*[0-9]){15,16}[ .-]*$/', 'message' => 'Use 15 or 16 digits.'],
    ],

    // name, type, from, to = the field that is also kept in its own column; number = the protected number;
    // single = only one active row may have this value
    'sections' => [
        'family' => ['name' => 'nama', 'type' => 'rel', 'fields' => [
            'rel' => $relation + ['required' => true],
            'nama' => ['type' => 'text', 'required' => true],
            'jk' => ['type' => 'sel', 'options' => ['Male', 'Female']],
            'tmp' => ['type' => 'text'],
            'tgl' => ['type' => 'date', 'past' => true],
            'hidup' => $yesNo,
            'tgl_wafat' => ['type' => 'date', 'past' => true],
            // UAT New Hire II (11-12-2026): no marriage date; the marital status comes from the master (belum nikah, nikah, duda,
            // janda), and the Employee ID when the family member also works for the company
            'kawin' => ['type' => 'sel', 'options_from' => '/status_pernikahan'],
            'nik_karyawan' => ['type' => 'emp'],
            // BPC counts a child who is Belum Nikah and Not Working (the user, 12-12-2026); the migrated rows have Yes for working
            'kerja' => ['type' => 'sel', 'options_from' => '/family_work_status', 'alias' => ['Yes' => 'WRK', '1' => 'WRK', 'No' => 'NWRK', '0' => 'NWRK']],
            'pek' => ['type' => 'text'],
            'pers' => ['type' => 'text'],
            'pend' => $education,
            'siswa' => $yesNo,
            'telp' => $phone,
            'tanggungan' => $yesNo,
            'kes' => $yesNo,
        ]],
        'education' => ['name' => 'inst', 'type' => 'jenjang', 'single' => ['terakhir', 'Yes'], 'fields' => [
            'tipe' => ['type' => 'sel', 'options' => ['Formal', 'Non Formal'], 'required' => true],
            'jenjang' => $education + ['required' => true],
            'jurusan' => ['type' => 'text'],
            // the faculty (the old api-hris education had it, the user 09-12-2026)
            'fakultas' => ['type' => 'text'],
            'inst' => ['type' => 'text', 'required' => true],
            'kota' => ['type' => 'text'],
            'mulai_th' => $year,
            'lulus' => $year,
            'ipk' => ['type' => 'text', 'max' => 20],
            'ijazah' => ['type' => 'text'],
            'hasil' => ['type' => 'sel', 'options_from' => '/education_result'],
            'gelar_depan' => ['type' => 'text', 'max' => 50],
            'gelar_belakang' => ['type' => 'text', 'max' => 50],
            'terakhir' => $yesNo,
            // the certificate scan, like the identity card (QA, 08-12-2026: every new education was refused)
            'file' => ['type' => 'text', 'max' => 255],
        ]],
        'id_card' => ['type' => 'tipe', 'from' => 'terbit', 'to' => 'exp', 'number' => 'no', 'fields' => [
            'tipe' => ['type' => 'sel', 'options_from' => '/id_card_type', 'required' => true],
            'no' => ['type' => 'text', 'max' => 50, 'secret' => true, 'required' => true],
            // UAT New Employee (11-12-2026): Issued By is letters; Valid Until is later than today and after the Issue Date
            'penerbit' => ['type' => 'text', 'max' => 100, 'pattern' => "/^\\p{L}+(?:[\\s.,'’()\\/-]+\\p{L}+)*[.)]?$/u", 'message' => 'Use letters only.'],
            'terbit' => ['type' => 'date', 'past' => true],
            'seumur' => $yesNo,
            'exp' => ['type' => 'date', 'future' => true],
            // the scan: "name · size · #attachment id", stored first by POST attachments (QA, 08-12-2026: it was refused)
            'file' => ['type' => 'text', 'max' => 255],
        ]],
        'emergency' => ['name' => 'nama', 'type' => 'rel', 'fields' => [
            'nama' => ['type' => 'text', 'required' => true],
            // the form of Contact & Address offers Parent, Relative, Other …: a family relation becomes its name, other words are kept (QA, 08-12-2026)
            // relation and phone are optional there, like on the form
            'rel' => $relation + ['free' => true, 'max' => 50],
            'telp' => $phone,
        ]],
        'job_experience' => ['name' => 'pers', 'from' => 'mulai', 'to' => 'akhir', 'fields' => [
            'pers' => ['type' => 'text', 'required' => true],
            'jab' => ['type' => 'text'],
            'mulai' => ['type' => 'date'],
            'akhir' => ['type' => 'date'],
            'alasan' => ['type' => 'text'],
            // the rest of the form (QA, 08-12-2026: every new work experience was refused for these fields)
            'gaji_awal' => ['type' => 'money'],
            'gaji_akhir' => ['type' => 'money'],
            'kota' => ['type' => 'text'],
            'alamat' => ['type' => 'area', 'max' => 2000],
            'telp' => $phone,
        ]],
        // the other lists of Personal Data Center; before (QA, 08-12-2026) they said "saved" but stayed in the browser only
        'training' => ['name' => 'nama', 'from' => 'mulai', 'to' => 'selesai', 'fields' => [
            'nama' => ['type' => 'text', 'required' => true],
            'tgl' => ['type' => 'date', 'required' => true],
            'hasil' => ['type' => 'text', 'max' => 50],
            'nilai' => ['type' => 'num'],
            'grade' => ['type' => 'text', 'max' => 20],
            'sumber' => ['type' => 'text', 'max' => 50],
            'kebutuhan' => ['type' => 'text', 'max' => 50],
            'mulai' => ['type' => 'date'],
            'selesai' => ['type' => 'date'],
            'ikatan' => ['type' => 'text'],
            'ikatan_akhir' => ['type' => 'date'],
            'ket' => ['type' => 'area', 'max' => 2000],
        ]],
        'language' => ['name' => 'bahasa', 'fields' => [
            // language, levels, skill group and grade come from their masters (the user, 11-12-2026)
            'bahasa' => ['type' => 'sel', 'options_from' => '/language', 'required' => true],
            'baca' => $level,
            'tulis' => $level,
            'bicara' => $level,
        ]],
        'skill' => ['name' => 'skill', 'type' => 'grup', 'fields' => [
            'skill' => ['type' => 'text', 'required' => true],
            'grup' => ['type' => 'sel', 'options_from' => '/skill_group'],
            'grade' => ['type' => 'sel', 'options_from' => '/skill_grade'],
        ]],
        'ex_organization' => ['name' => 'org', 'from' => 'mulai', 'to' => 'akhir', 'fields' => [
            'org' => ['type' => 'text', 'required' => true],
            'jab' => ['type' => 'text'],
            'mulai' => ['type' => 'date'],
            'akhir' => ['type' => 'date'],
        ]],
        'other_attribute' => ['name' => 'attr', 'type' => 'kat', 'fields' => [
            // the category comes from the master Other Attribute Type (the user, 11-12-2026: no fixed lists)
            'kat' => ['type' => 'sel', 'options_from' => '/other_attribute_type', 'required' => true],
            'attr' => ['type' => 'text', 'required' => true],
            'qty' => ['type' => 'num'],
            'uom' => ['type' => 'text', 'max' => 20],
            'ket' => ['type' => 'text'],
        ]],
        'other_status' => ['type' => 'st', 'from' => 'mulai', 'to' => 'akhir', 'fields' => [
            // the status comes from the master Other Status Type
            'st' => ['type' => 'sel', 'options_from' => '/other_status_type', 'required' => true],
            'nilai' => ['type' => 'text'],
            'mulai' => ['type' => 'date', 'required' => true],
            'akhir' => ['type' => 'date'],
            'ket' => ['type' => 'text'],
        ]],
        // height and weight of Contact & Address, one row (QA, 08-12-2026: they were never saved)
        'physical' => ['fields' => [
            'tinggi' => ['type' => 'num'],
            'berat' => ['type' => 'num'],
        ]],
        'document' => ['name' => 'nama', 'from' => 'tgl', 'to' => 'exp', 'fields' => [
            'nama' => ['type' => 'text', 'required' => true],
            'no' => ['type' => 'text', 'max' => 100],
            'rev' => ['type' => 'text', 'max' => 20],
            'tgl' => ['type' => 'date'],
            'exp' => ['type' => 'date'],
            'file' => ['type' => 'text', 'max' => 255],
        ]],
    ],

    // a family card is shared by a family; every other card number belongs to one employee
    'shared_card' => '/keluarga|family card|^KK$/i',
];

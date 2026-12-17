<?php

use App\Services\Hris\Transactions;

// What the server does with the fields of a transaction. The fields themselves are in resources/hris/schema.json.
//   date, effective, to, period, reason, description = the field that is also kept in its own column
//   line      = the amount row: item, amount, quantity, from, to; a module with lines() makes its own rows
//   number    = [policy, setting] of the automatic number; without it the transaction has no number
//   posting   = [policy, setting] that says whether approving also posts
//   order     = [first, last]: the last date is not before the first
//   positive  = amounts and numbers above 0; whole = numbers without decimals
//   module    = the rules and the posting of this type; without it the transaction cannot be posted
//   resigned  = also for an employee who is not active any more
//   payroll   = [from field, to field]: the payroll months that use it; a processed or posted month refuses Post and Unpost
//               (findings 11-12-2026). The warning deduction works its months out itself (ViolationModule).
return [
    '/employee_movement' => [
        'module' => Transactions\MovementModule::class, 'payroll' => ['tanggal_efektif'],
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['same' => ['tanggal_efektif'], 'label' => ['effective date']],
        'date' => 'tanggal_efektif', 'effective' => 'tanggal_efektif', 'reason' => 'tipe_pcn', 'description' => 'deskripsi',
        'number' => ['emp', 'pcn'], 'posting' => ['emp', 'post_pcn'],
        'order' => [['kontrak_mulai', 'kontrak_selesai']], 'positive' => ['kontrak_bulan'], 'whole' => ['kontrak_bulan'],
    ],
    '/employee_termination' => [
        'module' => Transactions\TerminationModule::class, 'payroll' => ['tanggal_efektif'],
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['one' => true, 'field' => 'tanggal_efektif'],
        'date' => 'tanggal_efektif', 'effective' => 'tanggal_efektif', 'reason' => 'kode_terminasi', 'description' => 'deskripsi',
        'number' => ['trm', 'trm'], 'posting' => ['trm', 'post_trm'],
    ],
    '/trn_pelanggaran' => [
        // a record of a date on or before the resign date may still be added for an employee who left
        'until_resign' => true,
        'module' => Transactions\ViolationModule::class,
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['same' => ['kode_peringatan', 'kode_pelanggaran', 'tanggal_mulai'], 'label' => ['level', 'violation', 'start date'], 'field' => 'tanggal_mulai'],
        'date' => 'tanggal_peringatan', 'effective' => 'tanggal_mulai', 'to' => 'tanggal_akhir', 'reason' => 'kode_peringatan', 'description' => 'catatan',
        'number' => ['emp', 'vio'], 'posting' => ['emp', 'post_va'],
        'order' => [['tanggal_mulai', 'tanggal_akhir']],
    ],
    '/award_entry' => [
        // a record of a date on or before the resign date may still be added for an employee who left
        'until_resign' => true,
        'module' => Transactions\AwardModule::class,
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['same' => ['kode_award', 'tanggal_award'], 'label' => ['award', 'date']],
        'date' => 'tanggal_award', 'reason' => 'kode_award', 'description' => 'catatan',
        'number' => ['emp', 'awd'], 'posting' => ['emp', 'post_va'],
    ],
    '/ScreenSalaryAdjustment' => [
        'module' => Transactions\OtherIncomeModule::class, 'payroll' => ['periode', 'periode'],
        // one employee cannot have it twice (the user, 04-12-2026)
        // the same item can come more than once a month (only the performance allowance is once), so only an exact copy is refused
        'unique' => ['same' => ['kode_komponen_gaji', 'periode', 'upah', 'deskripsi'], 'label' => ['salary item', 'month', 'amount', 'description']],
        'date' => 'periode', 'period' => 'periode', 'description' => 'deskripsi',
        'posting' => ['pay', 'post_oi'], 'resigned' => true,
        'line' => ['item' => 'kode_komponen_gaji', 'amount' => 'upah'],
    ],
    // Mantan Pegawai: Pasal 17 x bruto, BP 21 (the user, 12-12-2026); not a payroll month, so no 'payroll' key
    '/mantan_pegawai' => [
        'module' => Transactions\FormerEmployeeModule::class,
        'unique' => ['same' => ['kode_komponen_gaji', 'periode', 'upah', 'tanggal'], 'label' => ['salary item', 'tax period', 'amount', 'date']],
        'date' => 'tanggal', 'period' => 'periode', 'description' => 'deskripsi',
        'number' => ['pay', 'bp21'], 'posting' => ['pay', 'post_oi'], 'positive' => ['upah'], 'resigned' => true,
        'line' => ['item' => 'kode_komponen_gaji', 'amount' => 'upah'],
    ],
    '/salary_by_schedule' => [
        // a record of a date on or before the resign date may still be added for an employee who left
        'until_resign' => true,
        'module' => Transactions\ScheduleModule::class, 'payroll' => ['tanggal_awal', 'tanggal_akhir'],
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['same' => ['kode_komponen_gaji'], 'overlap' => ['tanggal_awal', 'tanggal_akhir'], 'field' => 'tanggal_awal'],
        'date' => 'tanggal_awal', 'effective' => 'tanggal_awal', 'to' => 'tanggal_akhir',
        'posting' => ['pay', 'post_oi'],
        'order' => [['tanggal_awal', 'tanggal_akhir']], 'positive' => ['interval_per_periode', 'upah_per_periode'], 'whole' => ['interval_per_periode'],
        'line' => ['item' => 'kode_komponen_gaji', 'amount' => 'upah_per_periode', 'quantity' => 'interval_per_periode', 'from' => 'tanggal_awal', 'to' => 'tanggal_akhir'],
    ],
    '/trn_personal_salary' => [
        'module' => Transactions\SalaryDecisionModule::class, 'payroll' => ['tanggal_efektif'],
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['same' => ['tanggal_efektif'], 'label' => ['effective date']],
        'date' => 'tanggal_efektif', 'effective' => 'tanggal_efektif', 'description' => 'deskripsi',
        // a basic salary of 0 is allowed (the user, 12-12-2026: trainees and interns get only their allowance); the money type refuses below 0
        'number' => ['pay', 'sk'], 'posting' => ['pay', 'post_sk'],
    ],
    '/employee_loan' => [
        'module' => Transactions\LoanModule::class, 'payroll' => ['effective_date'],
        // one employee cannot have it twice (the user, 04-12-2026)
        // more loans follow the Loan Policy, so only an exact copy is refused: same employee + loan type + loan amount + effective date (the user, 17-12-2026)
        'unique' => ['same' => ['loan_type', 'total', 'effective_date'], 'label' => ['loan type', 'loan amount', 'effective date']],
        'date' => 'effective_date', 'effective' => 'effective_date', 'reason' => 'loan_type',
        'number' => ['loan', 'loan'], 'posting' => ['loan', 'post_loan'],
        'positive' => ['total', 'tenor', 'amount_per_month'], 'whole' => ['tenor'],
    ],
    '/loan_sparepart' => [
        // SPH Returned or Extend of the spare part of a posted loan (the user, 10-12-2026); loan_id = the loan transaction
        'module' => Transactions\LoanSparepartModule::class, 'payroll' => ['tanggal'],
        // the same loan, action and date twice is refused (the user, 14-12-2026)
        'unique' => ['same' => ['loan_id', 'action', 'tanggal'], 'label' => ['loan', 'action', 'date']],
        'date' => 'tanggal', 'effective' => 'tanggal', 'reason' => 'loan_id', 'description' => 'keterangan',
        'posting' => ['loan', 'post_loan'],
    ],
    '/leave_schedule' => [
        // a record of a date on or before the resign date may still be added for an employee who left
        'until_resign' => true,
        'module' => Transactions\LeaveModule::class,
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['overlap' => ['mulai', 'akhir'], 'halves' => 'hari'],
        'date' => 'mulai', 'effective' => 'mulai', 'to' => 'akhir', 'reason' => 'jenis', 'description' => 'ket',
        'number' => ['lv', 'lv'], 'posting' => ['lv', 'post_lv'], 'order' => [['mulai', 'akhir']],
    ],
    '/leave_adjust' => [
        // a record of a date on or before the resign date may still be added for an employee who left
        'until_resign' => true,
        'module' => Transactions\LeaveAdjustModule::class,
        // one employee cannot have it twice (the user, 04-12-2026)
        'unique' => ['same' => ['tgl', 'tahun'], 'label' => ['date', 'year']],
        'date' => 'tgl', 'description' => 'ket', 'posting' => ['lv', 'post_lv'],
    ],
    '/ptkp_change' => [
        // PTKP Changes as in Blue (PH 003): a Start Year, once a year, posted after the December payroll of the year before (the user, 04-12-2026)
        // no Reason any more; a PTKP changes only once a tax year (the user, 15-12-2026)
        'module' => Transactions\PtkpChangeModule::class, 'payroll' => ['tanggal'],
        'unique' => ['same' => ['tahun'], 'label' => ['start year'], 'message' => 'A PTKP can change only once a year. This employee already has a PTKP change for :tahun: :record. Cancel that record first.'],
        'date' => 'tanggal', 'effective' => 'tanggal', 'reason' => 'kode_ptkp',
        'number' => ['emp', 'ptkp'], 'posting' => ['emp', 'post_ptkp'],
    ],
];

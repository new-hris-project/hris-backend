<?php

// Menus of the reports that use posted payroll => the other lists that the report needs (see ReportData). Each report
// needs its own menu right. A report with "identity" or "tax_numbers" gets full ID or tax numbers, so it also needs the Export button.
return [
    '/bpjs_tk_report' => ['tk', 'identity', 'basic'],
    '/bupot_a1' => ['kpp', 'ptkp', 'terminations', 'identity', 'tax_numbers'],
    '/bupot_bulanan' => ['kpp', 'identity', 'tax_numbers'],
    '/report_final' => ['kpp'],
    '/report_ter' => ['kpp'],
    '/rpt_astek' => ['tk', 'units_tk'],
    '/rpt_bpjs_kes' => ['kes', 'units_kes'],
    '/rpt_jamsostek' => ['tk', 'units_tk'],
    '/rpt_loan_memo' => ['loans', 'terminations'],
    '/rpt_loan_monthly' => ['loans'],
    '/rpt_nonupah' => [],
    '/rpt_pph_rekap' => ['kpp', 'tax_numbers'],
    '/rpt_upah' => [],
    '/salary_analysis' => ['kpp', 'identity'],
    '/salary_slip' => ['ptkp'],
    '/thr_analysis' => ['ptkp', 'kpp', 'religion'],
    '/pph_21' => ['ptkp', 'kpp', 'terminations'],
    '/tax_check' => ['ptkp', 'kpp', 'terminations'],
    '/tax_simulation' => ['ptkp'],
    '/bpjs_premium' => ['tk', 'kes'],
    '/report_builder' => [],
    '/rpt_facecard' => ['identity', 'appraisal'],
    '/pdc_report_builder' => ['identity', 'details', 'ptkp', 'kpp', 'tk', 'kes'],
];

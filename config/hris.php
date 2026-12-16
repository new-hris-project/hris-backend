<?php

return [
    // monthly salary goes month by month: a new month opens after the bank transfer of the month before (the user, 15-12-2026).
    // Off only in the tests that are not about this order (phpunit.xml).
    'payroll_in_order' => env('HRIS_PAYROLL_IN_ORDER', 'on') === 'on',
    // true = every database connection must be on this computer; the application does not start otherwise
    'local_only' => env('HRIS_LOCAL_ONLY', false),

    // true = the temporary UAT mode: the screens calculate and the server only keeps the data (needs local_only)
    'uat_mode' => env('HRIS_UAT_MODE', false),

    // true = the old API of the team (routes/api.php, routes/web.php) is also served. HRIS does not use it: off unless needed
    'legacy_api' => env('HRIS_LEGACY_API', false),

    // on = the Business Trip screens of HRIS use the old routes of the ESS data inside this process (BusinessTripController); outside
    // callers still get 404 while legacy_api is off (Middleware\Hris\LegacyInternalOnly, the user 09-12-2026)
    'business_trip' => filter_var(env('HRIS_BUSINESS_TRIP', false), FILTER_VALIDATE_BOOLEAN) || env('HRIS_BUSINESS_TRIP') === 'on',

    // address of the HRIS screens, e.g. https://hris.company.com; other websites may not send requests
    'origin' => env('HRIS_ORIGIN', env('APP_URL')),

    // only false for http on this computer
    'cookie_secure' => env('HRIS_COOKIE_SECURE', true),

    // name of the session cookie; a second HRIS on the same computer (port 3300) needs its own, else signing in there ends the session of port 3200
    'cookie_name' => env('HRIS_COOKIE_NAME', 'hris_session'),

    // key of the audit chain; keep it with the backups, the chain cannot be checked without it
    'audit_key' => env('HRIS_AUDIT_KEY'),

    // 32-byte keys (base64) for identity, tax, bank and member numbers. Keep a backup of both apart from the database:
    // without data_key the numbers cannot be opened any more, without hash_key equal numbers are not found
    'data_key' => env('HRIS_DATA_KEY'),
    // salary amounts have their own key; older keys (separated by a comma) still open the audit and older backups
    'salary_key' => env('HRIS_SALARY_KEY'),
    'salary_old_keys' => env('HRIS_SALARY_OLD_KEYS', ''),
    'hash_key' => env('HRIS_HASH_KEY'),

    // computer of the application as the database sees it; used for the database rights
    'app_host' => env('HRIS_APP_HOST', '127.0.0.1'),

    'session_hours' => 12,
    'lock_minutes' => 15,
    // wrong logins per minute from one address; all logins per minute from one address
    'login_per_minute' => 30,
    'login_all_per_minute' => 600,

    // backups: folder and dump tool (read here so that they still work after php artisan config:cache)
    'backup_dir' => env('HRIS_BACKUP_DIR'),
    'dump_bin' => env('HRIS_DUMP_BIN'),

    // the most employees of one Post, Unpost or Ungenerate request; a larger payroll goes in parts
    'payroll_part' => 1000,

    // the same names as the Security Policy page of HRIS: minimum length, complexity, wrong passwords before the
    // account is locked, password lifetime in days (0 = no limit), minutes without activity
    // hist = a new password differs from the last hist passwords; warn = days before the expiry a warning shows; lockmin = minutes of a lock;
    // weak = passwords HR calls weak (Blue: Weak Password), refused besides the built-in list
    'security_default' => ['min' => 8, 'complex' => 'Yes', 'lock' => 5, 'exp' => 90, 'sess' => 30, 'hist' => 5, 'warn' => 14, 'lockmin' => 15, 'weak' => [], 'admins' => 3],

    // what HRIS uses when a setting of a policy was never saved
    'policy_default' => [
        'loan' => ['multi' => 'Yes'],
        // penalty_div: Attendance Penalty divides the base item by this number of days for every employee (UAT 14-12-2026)
        'pay' => ['prorate' => 'Calendar days', 'round' => 'None', 'cutoff' => 16, 'penalty_div' => 25, 'defer_leave' => 'Paid next month', 'pr_comp' => 'Basic salary and recurring allowances',
            'tp_code' => 'I31', 'ik_code' => 'I30', 'tp_method' => 'Year-balanced', 'tp_rate_base' => 'Amount of the month (prorated)', 'tp_settle' => 'December and termination month',
            'sp_scope' => 'Warning month only', 'sp_start' => 'By the cut-off day', 'sp_tp_start' => 'Running payroll month or the next', 'sp_apply' => 'Both items',
            'bpc_code' => 'I15', 'bpc_month' => 1, 'bpc_min' => 12, 'bpc_reset' => 'Yes', 'bpc_persons' => 'Employee only', 'bpc_resign' => 'No', 'bpc_basis' => 'Province',
            'thr_multi' => 'Yes', 'thr_join_day' => 0, 'thr_min_mos' => 0, 'thr_min_days' => 0],
        'pph' => ['def' => 'PPh Gross', 'per_emp' => 'Yes', 'death_prorate' => 'No', 'bj_months' => 'From the join month'],
        'lv' => ['days' => 12, 'elig' => 12, 'half' => 'Yes', 'notice' => 0],
    ],

    // fields with salary amounts in the transactions and the audit; they are always stored encrypted
    'salary_fields' => ['base_salary', 'amount', 'previous_amount', 'rate', 'principal_amount', 'installment_amount', 'eliminated_amount',
        'upah', 'upah_per_periode', 'total', 'amount_per_month', 'amounts', 'amount_txt', 'hist', 'upah_baru', 'sk_items', 'salary_items'],

    // masters that hold salaries; other masters, such as the minimum wage, are general rules
    'salary_masters' => ['/kriteria_gaji' => ['amounts', 'amount_txt', 'hist']],

    // codes of the basic salary
    'basic_items' => ['I01', 'GP', 'KG003'],

    // the menus of payroll data (Payroll, PPh 21, BPJS, Loan): a user with Payroll = No does not get them (User Access as in Crystal)
    'payroll_menus' => ['/payroll_process', '/bonus_thr', '/payroll_closing', '/payroll_compare', '/ess_medical_claims', '/current_salary', '/trn_personal_salary',
        '/ScreenSalaryAdjustment', '/salary_slip', '/salary_analysis', '/rpt_upah', '/rpt_nonupah', '/rpt_employee_movement', '/rpt_fund_request', '/rpt_wage_recap', '/rpt_salary_payment', '/report_ter', '/report_final', '/thr_analysis', '/trn_cnb_diary',
        '/payroll_rule_check', '/policy_payroll', '/group_komponen_gaji', '/komponen_gaji', '/kategori_komponen_gaji', '/template_gaji', '/labor_cost_setup', '/kriteria_gaji',
        '/salary_by_schedule', '/tp_rate_annual', '/bpc_rate', '/thr_setup', '/umr', '/employee_bank_account', '/cnb_exception',
        '/pph_21', '/pph_income_master', '/pph_correction', '/pph_display_monthly', '/pph_display_annual', '/pph_ptkp_changes', '/ptkp_change', '/employee_ptkp', '/employee_last_spt',
        '/tax_simulation', '/rpt_pph_rekap', '/bupot_bulanan', '/bupot_a1', '/tax_check', '/policy_pph', '/ptkp', '/pph_pajak', '/pph_ter', '/biaya_jabatan', '/pph_pesangon', '/pph_template',
        '/komponen_pph', '/kpp', '/npwp_perusahaan', '/bpjs_premium', '/employee_bpjs_kesehatan', '/employee_bpjs_tk', '/rpt_jamsostek', '/rpt_astek', '/rpt_bpjs_kes', '/bpjs_tk_report',
        '/policy_bpjs', '/bpjs_kesehatan', '/npp_bpjs_kes', '/bpjs_kes_reason', '/bpjs_tk', '/npp_bpjs_tk', '/employee_loan', '/loan_sparepart', '/loan_elimination', '/rpt_loan_monthly', '/rpt_loan_memo',
        '/policy_loan', '/tipe_pinjaman', '/pinjaman_komponen_gaji', '/labor_cost', '/payroll_journal'],
    'buttons' => ['Add', 'Edit', 'Delete', 'Approve', 'Post', 'Unpost', 'Upload', 'Export'],
];

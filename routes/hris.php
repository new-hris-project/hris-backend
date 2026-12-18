<?php

use App\Http\Controllers\Hris\AccessGroupController;
use App\Http\Controllers\Hris\AttachmentController;
use App\Http\Controllers\Hris\AuditController;
use App\Http\Controllers\Hris\AuthController;
use App\Http\Controllers\Hris\BpjsFamilyController;
use App\Http\Controllers\Hris\DraftController;
use App\Http\Controllers\Hris\LaborCostController;
use App\Http\Controllers\Hris\LetterTemplateController;
use App\Http\Controllers\Hris\EmployeeController;
use App\Http\Controllers\Hris\EmployeeRecordController;
use App\Http\Controllers\Hris\MassLeaveController;
use App\Http\Controllers\Hris\MasterController;
use App\Http\Controllers\Hris\ModuleController;
use App\Http\Controllers\Hris\OffboardingController;
use App\Http\Controllers\Hris\BankAccountController;
use App\Http\Controllers\Hris\NewEmployeeController;
use App\Http\Controllers\Hris\PayrollController;
use App\Http\Controllers\Hris\PayrollSetupController;
use App\Http\Controllers\Hris\PolicyController;
use App\Http\Controllers\Hris\DashboardController;
use App\Http\Controllers\Hris\TransactionDeleteController;
use App\Http\Controllers\Hris\SettingValueController;
use App\Http\Controllers\Hris\MedicalClaimPayrollController;
use App\Http\Controllers\Hris\MedicalController;
use App\Http\Controllers\Hris\PersonalDataChangeController;
use App\Http\Controllers\Hris\ReminderController;
use App\Http\Controllers\Hris\ReportController;
use App\Http\Controllers\Hris\RecruitmentPortalController;
use App\Http\Controllers\Hris\SecurityController;
use App\Http\Controllers\Hris\SystemController;
use App\Http\Controllers\Hris\TimeController;
use App\Http\Controllers\Hris\TransactionController;
use App\Http\Controllers\Hris\UatController;
use App\Http\Controllers\Hris\UserController;
use App\Http\Controllers\Hris\WlkpController;
use Illuminate\Support\Facades\Route;

// HRIS API (prefix: hris-api). Separate from the routes and the login of the team in routes/api.php.

Route::post('auth/login', [AuthController::class, 'login']);
// the logo and the name of the company, also on the sign-in page
Route::get('brand', [SettingValueController::class, 'brand']);

Route::middleware('hris.session')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    // the HR endpoints of the candidate portal, for the signed-in user (config/hris_portal.php)
    Route::get('recruitment-recruiters', [RecruitmentPortalController::class, 'recruiters']);
    Route::get('recruitment-signers/{role}', [RecruitmentPortalController::class, 'signers'])->whereIn('role', ['mcu', 'contract']);
    Route::get('recruitment-psikotes-report/{candidate}', [RecruitmentPortalController::class, 'psikotesReport'])->where('candidate', '[A-Za-z0-9_-]{1,40}');
    // Business Trip: the old API of the ESS data, for the signed-in user (BusinessTripController, the user 09-12-2026)
    Route::get('business-trip-employees', [\App\Http\Controllers\Hris\BusinessTripController::class, 'employees']);
    Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'business-trip/{path}', [\App\Http\Controllers\Hris\BusinessTripController::class, 'forward'])->where('path', '[A-Za-z0-9/_.-]+');
    Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'medical-ess/{path}', [\App\Http\Controllers\Hris\MedicalEssController::class, 'forward'])->where('path', '[A-Za-z0-9/_.-]+');
    Route::get('time-ess-grade-groups', [\App\Http\Controllers\Hris\TimeEssController::class, 'gradeGroups']);
    Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'time-ess/{path}', [\App\Http\Controllers\Hris\TimeEssController::class, 'forward'])->where('path', '[A-Za-z0-9/_.-]+');
    // Leave Administration > Request Leave: leave in ESS for an employee HR picks, as in mobile ESS (LeaveRequestController, the user 10-12-2026)
    Route::get('leave-request', [\App\Http\Controllers\Hris\LeaveRequestController::class, 'index']);
    Route::get('leave-request/employees', [\App\Http\Controllers\Hris\LeaveRequestController::class, 'employees']);
    Route::get('leave-request/{nik}', [\App\Http\Controllers\Hris\LeaveRequestController::class, 'show']);
    Route::post('leave-request/{nik}', [\App\Http\Controllers\Hris\LeaveRequestController::class, 'store']);
    Route::post('leave-request/{nik}/cancel', [\App\Http\Controllers\Hris\LeaveRequestController::class, 'cancel']);
    Route::get('leave-request/{nik}/file', [\App\Http\Controllers\Hris\LeaveRequestController::class, 'file']);
    // IDP and Talent Development on the talent_development database, as the old HRIS app (the user, 10-12-2026)
    Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'development/{path}', [\App\Http\Controllers\Hris\DevelopmentController::class, 'forward'])->where('path', '[A-Za-z0-9/_.-]+');
    Route::match(['GET', 'POST', 'PATCH'], 'organization/{path}', [\App\Http\Controllers\Hris\OrganizationController::class, 'forward'])->where('path', '[A-Za-z0-9/_.-]+');
    Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'recruitment-portal/{path}', [RecruitmentPortalController::class, 'forward'])->where('path', '[A-Za-z0-9/_.@+-]+');
    Route::post('auth/password', [AuthController::class, 'changePassword']);
    Route::post('auth/confirm', [AuthController::class, 'confirmPassword']);
    // two-step sign-in (2FA) of the user who is signed in
    Route::post('auth/2fa/setup', [AuthController::class, 'twoFactorSetup']);
    Route::post('auth/2fa/enable', [AuthController::class, 'twoFactorEnable']);
    Route::post('auth/2fa/disable', [AuthController::class, 'twoFactorDisable']);
    Route::post('auth/logout', [AuthController::class, 'logout']);

    // Audit Trail: All Activity needs /audit_trail, the C&B Diary tab (tab=cnb) needs /trn_cnb_diary; AuditController checks them
    Route::get('audit-logs', [AuditController::class, 'index']);

    Route::middleware(['hris.uat:only', 'hris.access:admin'])->group(function () {
        Route::get('uat/state', [UatController::class, 'state']);
        Route::get('uat/records', [UatController::class, 'records']);
        Route::post('uat/save', [UatController::class, 'save']);
    });

    Route::middleware('hris.uat:never')->group(function () {
        // the menu and button depend on the list, so MasterController checks them
        Route::get('policies', [PolicyController::class, 'index']);
        Route::get('policies/numbers', [PolicyController::class, 'numbers']);
        Route::get('dashboard', DashboardController::class);
        Route::get('settings/values', [SettingValueController::class, 'index']);
        Route::get('medical/balances', [MedicalController::class, 'balances']);
        Route::get('medical/runs', [MedicalController::class, 'runs']);
        Route::get('medical/recap', [MedicalController::class, 'recap']);
        // ESS Medical Claims paid through the payroll, read only (the user, 05-12-2026)
        Route::get('medical/claims-payroll', [MedicalClaimPayrollController::class, 'index']);
        // Contract, document and certificate reminders (the user, 04-12-2026)
        Route::get('reminders', [ReminderController::class, 'index']);
        // the employee checks of the Payroll Closing Checklist and Compare with Last Month in HRIS, read only (the user, 15-12-2026)
        Route::get('payroll/pre-check', [\App\Http\Controllers\Hris\PayrollInsightController::class, 'check']);
        Route::get('payroll/month-compare', [\App\Http\Controllers\Hris\PayrollInsightController::class, 'compare']);
        Route::get('payroll/month-compare/employees', [\App\Http\Controllers\Hris\PayrollInsightController::class, 'compareEmployees']);
        // WLKP manpower report for Disnaker (the user, 04-12-2026)
        Route::get('reports/wlkp', [WlkpController::class, 'index']);
        Route::post('medical/generate', [MedicalController::class, 'generate']);
        Route::post('medical/claims-payroll/post', [MedicalClaimPayrollController::class, 'post']);
        Route::post('medical/claims-payroll/unpost', [MedicalClaimPayrollController::class, 'unpost']);
        Route::post('medical/runs/{id}/unpost', [MedicalController::class, 'unpost'])->whereNumber('id');
        Route::get('data-changes', [PersonalDataChangeController::class, 'index']);
        Route::post('data-changes', [PersonalDataChangeController::class, 'store']);
        Route::post('data-changes/{id}/{action}', [PersonalDataChangeController::class, 'action'])->whereNumber('id')->whereIn('action', ['approve', 'unapprove', 'cancel', 'post', 'unpost']);
        // Schedule Leave & Absence: take the approved leave of ESS now, and the interval of the automatic run (U-20, the user 18-12-2026)
        Route::get('ess-pull', [\App\Http\Controllers\Hris\PullFromEssController::class, 'show']);
        Route::post('ess-pull', [\App\Http\Controllers\Hris\PullFromEssController::class, 'run']);
        // Mass Leave (Cuti Bersama): menu and button are checked in MassLeaveController
        Route::get('mass-leaves', [MassLeaveController::class, 'index']);
        Route::post('mass-leaves/check', [MassLeaveController::class, 'check']);
        Route::post('mass-leaves', [MassLeaveController::class, 'store']);
        Route::post('mass-leaves/{id}/cancel', [MassLeaveController::class, 'cancel'])->whereNumber('id');
        Route::put('settings/values/{key}', [SettingValueController::class, 'update'])->where('key', '[A-Za-z]+');
        Route::put('policies/{key}', [PolicyController::class, 'update'])->where('key', '[a-z]+');
        Route::get('masters/collections', [MasterController::class, 'collections']);
        Route::get('masters/bundle', [MasterController::class, 'bundle']);
        Route::get('masters/lookup', [MasterController::class, 'lookup']);
        Route::get('masters', [MasterController::class, 'index']);
        Route::post('masters', [MasterController::class, 'store']);
        Route::put('masters/{id}', [MasterController::class, 'update'])->whereNumber('id');
        Route::post('masters/{id}/delete', [MasterController::class, 'destroy'])->whereNumber('id');
        Route::post('masters/{id}/rates', [MasterController::class, 'newRates'])->whereNumber('id');
        Route::post('masters/{id}/pph-items', [MasterController::class, 'pphItems'])->whereNumber('id');
        Route::post('masters/{id}/reveal', [MasterController::class, 'reveal'])->whereNumber('id');

        // menu, button and data scope are checked in EmployeeController
        Route::get('employees', [EmployeeController::class, 'index']);
        Route::get('salaries', [EmployeeController::class, 'salaries']);
        Route::get('employees/options', [EmployeeController::class, 'options']);
        Route::get('employees/details', [EmployeeController::class, 'allDetails']);
        Route::get('employees/assignments', [EmployeeRecordController::class, 'current']);
        // BPJS Kesehatan additional members (the rights of BPJS Kesehatan Membership)
        Route::get('employees/bpjs-family-counts', [BpjsFamilyController::class, 'counts']);
        Route::get('employees/{id}/bpjs-family', [BpjsFamilyController::class, 'index'])->whereNumber('id');
        Route::post('employees/{id}/bpjs-family', [BpjsFamilyController::class, 'store'])->whereNumber('id');
        Route::put('employees/{id}/bpjs-family/{member}', [BpjsFamilyController::class, 'update'])->whereNumber(['id', 'member']);
        Route::get('employees/assignment-history', [EmployeeRecordController::class, 'history']);
        Route::whereNumber(['id', 'detail'])->group(function () {
            Route::get('employees/{id}', [EmployeeController::class, 'show']);
            Route::get('employees/{id}/salary-package', [EmployeeController::class, 'package']);
            Route::put('employees/{id}', [EmployeeController::class, 'update']);
            Route::post('employees/{id}/reveal', [EmployeeController::class, 'reveal']);
            Route::post('employees/{id}/details', [EmployeeController::class, 'addDetail']);
            Route::post('employees/{id}/check-card', [EmployeeController::class, 'checkCard']);
            Route::post('employees/{id}/changes', [EmployeeController::class, 'saveChanges']);
            Route::put('employees/{id}/details/{detail}', [EmployeeController::class, 'updateDetail']);
            Route::post('employees/{id}/details/{detail}/reveal', [EmployeeController::class, 'reveal']);
        });

        Route::get('reports/payroll', [ReportController::class, 'payroll']);
        // the same read with a long list of employees in the body
        Route::post('reports/payroll', [ReportController::class, 'payroll']);
        Route::get('reports/data', [ReportController::class, 'data']);
        // Rekap & Detail Upah / Non Upah one page at a time, made on the server (the user, 15-12-2026)
        Route::get('reports/wage', [ReportController::class, 'wage']);
        // the reports per wage type: Recap, Detail, Fund Request and Employee Movement (the user, 16-12-2026)
        Route::get('reports/wage-type', [\App\Http\Controllers\Hris\WageTypeReportController::class, 'recap']);
        Route::get('reports/employee-movement', [\App\Http\Controllers\Hris\WageTypeReportController::class, 'movement']);
        // Severance Pay Editor (A4-31): the severance per item of a termination; menu and button are checked in SeveranceController
        Route::get('severance/editor', [\App\Http\Controllers\Hris\SeveranceController::class, 'index']);
        Route::get('severance/editor/{id}', [\App\Http\Controllers\Hris\SeveranceController::class, 'show'])->whereNumber('id');
        Route::put('severance/editor/{id}', [\App\Http\Controllers\Hris\SeveranceController::class, 'update'])->whereNumber('id');
        // Salary Payment, Payroll Report TER and Final one page at a time with their filters, made on the server (the user, 16-12-2026)
        Route::get('reports/pay', [\App\Http\Controllers\Hris\PayReportController::class, 'index']);

        // the rights are those of the employee or the transaction
        Route::get('attachments', [AttachmentController::class, 'index']);
        Route::post('attachments', [AttachmentController::class, 'store']);
        Route::get('attachments/{id}', [AttachmentController::class, 'show'])->whereNumber('id');
        Route::post('attachments/{id}/remove', [AttachmentController::class, 'remove'])->whereNumber('id');

        // Letter Templates: menu and button are checked in LetterTemplateController; printing needs the rights of the transaction
        Route::get('letter-templates', [LetterTemplateController::class, 'index']);
        Route::get('letter-templates/fields', [LetterTemplateController::class, 'fields']);
        Route::get('letter-templates/choices', [LetterTemplateController::class, 'choices']);
        Route::post('letter-templates/detect', [LetterTemplateController::class, 'detect']);
        Route::post('letter-templates/preview', [LetterTemplateController::class, 'preview']);
        Route::post('letter-templates', [LetterTemplateController::class, 'store']);
        Route::get('letter-templates/{id}', [LetterTemplateController::class, 'download'])->whereNumber('id');
        Route::put('letter-templates/{id}', [LetterTemplateController::class, 'update'])->whereNumber('id');
        Route::post('letter-templates/{id}/status', [LetterTemplateController::class, 'status'])->whereNumber('id');
        Route::post('letter-templates/{id}/delete', [LetterTemplateController::class, 'destroy'])->whereNumber('id');
        Route::post('letter-templates/{id}/post', [LetterTemplateController::class, 'post'])->whereNumber('id');
        Route::post('letter-templates/{id}/unpost', [LetterTemplateController::class, 'unpost'])->whereNumber('id');
        Route::post('letters', [LetterTemplateController::class, 'print']);

        // menu, button and data scope are checked in PayrollSetupController
        Route::get('payroll/rates', [PayrollSetupController::class, 'rates']);
        Route::post('payroll/rates', [PayrollSetupController::class, 'saveRate']);
        Route::post('payroll/rates/{id}/delete', [PayrollSetupController::class, 'deleteRate'])->whereNumber('id');
        Route::post('payroll/rates/{id}/post', [PayrollSetupController::class, 'postRate'])->whereNumber('id');
        Route::post('payroll/rates/{id}/{action}', [PayrollSetupController::class, 'approveRate'])->whereNumber('id')->whereIn('action', ['approve', 'unapprove']);
        Route::get('payroll/loans', [PayrollSetupController::class, 'loans']);
        // End Schedule of Salary by Schedule (the user, 11-12-2026)
        Route::post('payroll/schedules/{id}/end', [\App\Http\Controllers\Hris\ScheduleEndController::class, 'end'])->whereNumber('id');
        Route::post('payroll/schedules/{id}/extend', [\App\Http\Controllers\Hris\ScheduleEndController::class, 'extend'])->whereNumber('id');
        // C&B Diary: Extend / Close and the records in force of an employee (the user, 16-12-2026)
        Route::post('payroll/cnb-diary/{id}/end', [\App\Http\Controllers\Hris\CnbDiaryController::class, 'end'])->whereNumber('id');
        Route::get('payroll/cnb-diary/in-force', [\App\Http\Controllers\Hris\CnbDiaryController::class, 'inForce']);
        // Mass Salary Changes: one SK for many employees (the user, 11-12-2026); rights and policies of Individual Salary Changes
        Route::get('payroll/mass-salary', [\App\Http\Controllers\Hris\MassSalaryController::class, 'index']);
        Route::get('payroll/mass-salary/{id}', [\App\Http\Controllers\Hris\MassSalaryController::class, 'show'])->whereNumber('id');
        Route::post('payroll/mass-salary', [\App\Http\Controllers\Hris\MassSalaryController::class, 'store']);
        Route::put('payroll/mass-salary/{id}', [\App\Http\Controllers\Hris\MassSalaryController::class, 'update'])->whereNumber('id');
        Route::post('payroll/mass-salary/{id}/{action}', [\App\Http\Controllers\Hris\MassSalaryController::class, 'action'])->whereNumber('id')->whereIn('action', ['approve', 'unapprove', 'post', 'unpost', 'cancel']);
        Route::post('payroll/loans/{id}/eliminate', [PayrollSetupController::class, 'eliminate'])->whereNumber('id');
        Route::post('payroll/loans/{id}/undo', [PayrollSetupController::class, 'undoElimination'])->whereNumber('id');
        Route::get('payroll/statutory', [PayrollSetupController::class, 'statutory']);
        Route::post('payroll/statutory', [PayrollSetupController::class, 'saveStatutory']);

        // menu, button and data scope are checked in TimeController
        Route::get('leave/balances', [TimeController::class, 'balances']);
        Route::post('leave/generate', [TimeController::class, 'generate']);
        Route::get('attendance/taps', [TimeController::class, 'taps']);
        Route::post('attendance/taps', [TimeController::class, 'upload']);
        Route::post('attendance/taps/machine', [TimeController::class, 'uploadMachine']);
        Route::get('attendance/days', [TimeController::class, 'days']);
        // Time Management (11-12-2026): menu, button and data scope are checked in TimeManagementController
        Route::get('time/attendance', [\App\Http\Controllers\Hris\TimeManagementController::class, 'attendance']);
        Route::get('time/daily-setup', [\App\Http\Controllers\Hris\TimeManagementController::class, 'setup']);
        Route::post('time/daily-setup/item', [\App\Http\Controllers\Hris\TimeManagementController::class, 'saveItem']);
        Route::post('time/daily-setup/cutoff', [\App\Http\Controllers\Hris\TimeManagementController::class, 'saveCutoff']);
        // Time Management › Attendance Penalty (the user, 14-12-2026)
        Route::get('time/penalty-setup', [\App\Http\Controllers\Hris\AttendancePenaltyController::class, 'index']);
        Route::post('time/penalty-setup', [\App\Http\Controllers\Hris\AttendancePenaltyController::class, 'save']);
        Route::get('time/daily-wages/employees', [\App\Http\Controllers\Hris\TimeManagementController::class, 'calcEmployees']);
        Route::post('time/daily-wages/calculate', [\App\Http\Controllers\Hris\TimeManagementController::class, 'calculate']);
        Route::get('time/daily-wages', [\App\Http\Controllers\Hris\TimeManagementController::class, 'wagesReport']);
        Route::get('time/daily-wages/{no}', [\App\Http\Controllers\Hris\TimeManagementController::class, 'wagesDetail'])->where('no', '[A-Za-z0-9._-]+');
        Route::get('time/schedule', [\App\Http\Controllers\Hris\TimeManagementController::class, 'schedule']);
        Route::post('time/schedule', [\App\Http\Controllers\Hris\TimeManagementController::class, 'changeShift']);

        // menu, button, data scope and status are checked in ModuleController
        Route::get('modules', [ModuleController::class, 'types']);
        Route::get('modules/records', [ModuleController::class, 'index']);
        Route::post('modules/records', [ModuleController::class, 'store']);
        Route::put('modules/records/{id}', [ModuleController::class, 'update'])->whereNumber('id');
        Route::post('modules/records/{id}/status', [ModuleController::class, 'status'])->whereNumber('id');
        Route::post('modules/records/{id}/delete', [ModuleController::class, 'destroy'])->whereNumber('id');
        Route::get('offboarding/hold', [OffboardingController::class, 'hold']);
        Route::get('offboarding/missing', [OffboardingController::class, 'missing']);
        Route::post('offboarding/make', [OffboardingController::class, 'make']);
        Route::get('exit-interview/reasons', [OffboardingController::class, 'reasons']);
        Route::get('exit-interview/analysis', [OffboardingController::class, 'analysis']);
        Route::post('offboarding/{id}/items', [OffboardingController::class, 'items'])->whereNumber('id');
        Route::post('offboarding/{id}/submit', [OffboardingController::class, 'submit'])->whereNumber('id');
        Route::post('exit-interview/{id}/answers', [OffboardingController::class, 'answers'])->whereNumber('id');

        // menu, button, data scope and status are checked in PayrollController and its services
        // Save as Draft: only the own drafts, only with access to the menu (DraftController)
        Route::get('drafts', [DraftController::class, 'index']);
        Route::post('drafts', [DraftController::class, 'save']);
        Route::delete('drafts/{id}', [DraftController::class, 'destroy'])->whereNumber('id');

        // Labor Costing: menu, button and data scope are checked in LaborCostController
        Route::get('labor/setup', [LaborCostController::class, 'setup']);
        Route::post('labor/accounts', [LaborCostController::class, 'saveAccount']);
        Route::put('labor/accounts/{id}', [LaborCostController::class, 'saveAccount'])->whereNumber('id');
        Route::post('labor/cost-centers', [LaborCostController::class, 'saveCostCenter']);
        Route::put('labor/cost-centers/{id}', [LaborCostController::class, 'saveCostCenter'])->whereNumber('id');
        Route::post('labor/accounts/{id}/delete', [LaborCostController::class, 'deleteAccount'])->whereNumber('id');
        Route::post('labor/cost-centers/{id}/delete', [LaborCostController::class, 'deleteCostCenter'])->whereNumber('id');
        Route::put('labor/mappings', [LaborCostController::class, 'saveMappings']);
        Route::get('labor/allocations', [LaborCostController::class, 'allocations']);
        Route::post('labor/allocations', [LaborCostController::class, 'saveAllocations']);
        Route::get('labor/allocations/employee/{employee}', [LaborCostController::class, 'history'])->whereNumber('employee');
        Route::post('labor/allocations/{id}/cancel', [LaborCostController::class, 'cancelAllocation'])->whereNumber('id');
        Route::get('labor/report', [LaborCostController::class, 'report']);
        Route::get('labor/report/employees', [LaborCostController::class, 'employees']);
        Route::get('labor/journal', [LaborCostController::class, 'journal']);

        // the employees that Loan Sparepart may choose (the user, 10-12-2026)
        Route::get('loans/sparepart-employees', [\App\Http\Controllers\Hris\LoanSparepartController::class, 'employees']);
        // Send Payslip to e-mail, part of Salary Slip (the user, 10-12-2026)
        Route::get('payroll/payslip-email', [\App\Http\Controllers\Hris\PayslipEmailController::class, 'index']);
        Route::post('payroll/payslip-email', [\App\Http\Controllers\Hris\PayslipEmailController::class, 'send']);
        Route::get('payroll/runs', [PayrollController::class, 'index']);
        Route::get('payroll/candidates', [PayrollController::class, 'candidates']);
        Route::get('payroll/tax-year', [PayrollController::class, 'taxYear']);
        // PPh 21 by the PPh items of the 1721-A1 (UAT 11-12-2026)
        Route::get('pph/detail', [\App\Http\Controllers\Hris\PphController::class, 'detail']);
        Route::get('pph/items', [\App\Http\Controllers\Hris\PphController::class, 'items']);
        Route::post('pph/info', [\App\Http\Controllers\Hris\PphController::class, 'info']);
        Route::get('pph/template/{code}', [\App\Http\Controllers\Hris\PphController::class, 'template']);
        // PPh-21 Income Master per employee, year and month (UAT 11-12-2026)
        Route::get('pph/income', [\App\Http\Controllers\Hris\PphIncomeController::class, 'index']);
        Route::get('pph/income/months', [\App\Http\Controllers\Hris\PphIncomeController::class, 'approved']);
        Route::get('pph/income/export', [\App\Http\Controllers\Hris\PphIncomeController::class, 'export']);
        Route::get('pph/income/one', [\App\Http\Controllers\Hris\PphIncomeController::class, 'show']);
        Route::post('pph/income', [\App\Http\Controllers\Hris\PphIncomeController::class, 'save']);
        Route::post('pph/income/{id}/{action}', [\App\Http\Controllers\Hris\PphIncomeController::class, 'act'])->whereNumber('id')->where('action', 'approve|unapprove|cancel');
        Route::get('payroll/criteria', [PayrollController::class, 'criteria']);
        Route::get('payroll/rule-check', [PayrollController::class, 'ruleCheck']);
        Route::post('payroll/generate', [PayrollController::class, 'generate']);
        // Monthly Salary Terminated Employee (the user, 12-12-2026)
        Route::get('payroll/terminated', [PayrollController::class, 'terminatedList']);
        Route::get('payroll/terminated/tax', [PayrollController::class, 'terminatedTax']);
        Route::post('payroll/terminated/{action}', [PayrollController::class, 'terminatedProcess'])->whereIn('action', ['process', 'ungenerate', 'cancel']);
        // Mantan Pegawai: PPh 21 Pasal 17 x bruto and the BP 21 PDF (the user, 12-12-2026)
        Route::post('payroll/former/preview', [\App\Http\Controllers\Hris\FormerEmployeeController::class, 'preview']);
        Route::get('payroll/former/report', [\App\Http\Controllers\Hris\FormerEmployeeController::class, 'report']);
        Route::get('payroll/former/profile', [\App\Http\Controllers\Hris\FormerEmployeeController::class, 'profile']);
        Route::get('payroll/former/list', [\App\Http\Controllers\Hris\FormerEmployeeController::class, 'list']);
        Route::get('payroll/former/{id}', [\App\Http\Controllers\Hris\FormerEmployeeController::class, 'show'])->whereNumber('id');
        Route::get('payroll/former/{id}/pdf', [\App\Http\Controllers\Hris\FormerEmployeeController::class, 'pdf'])->whereNumber('id');
        Route::get('payroll/final', [PayrollController::class, 'finalResults']);
        Route::get('payroll/final/cases', [PayrollController::class, 'finalCases']);
        Route::post('payroll/final', [PayrollController::class, 'finalProcess']);
        Route::whereNumber(['id', 'result'])->group(function () {
            Route::get('payroll/runs/{id}/results', [PayrollController::class, 'results']);
            Route::get('payroll/runs/{id}/results/{result}', [PayrollController::class, 'show']);
            Route::get('payroll/runs/{id}/bank-file', [PayrollController::class, 'bankFile']);
            Route::get('payroll/runs/{id}/unpaid', [BankAccountController::class, 'unpaid'])->whereNumber('id');
            Route::post('payroll/payments/{payment}/pay', [BankAccountController::class, 'pay'])->whereNumber('payment');
            Route::get('bank-accounts', [BankAccountController::class, 'index']);
            Route::post('payroll/runs/{id}/{action}', [PayrollController::class, 'action'])
                ->whereIn('action', ['post', 'unpost', 'ungenerate', 'recalculate', 'transfer', 'cancel-transfer', 'pay', 'cancel-payment']);
            Route::post('payroll/final/{result}/cancel', [PayrollController::class, 'finalCancel']);
        });

        // the menu depends on the kind of record: see EmployeeRecordController
        Route::where(['id' => '[0-9]+', 'record' => '[0-9]+', 'kind' => '[A-Z_]+'])->group(function () {
            Route::get('employees/{id}/records/{kind}', [EmployeeRecordController::class, 'index']);
            Route::get('employees/{id}/records/{kind}/months', [EmployeeRecordController::class, 'months']);
            // what a waiting Personal Data Change changes in PPh-21 Employee Define (UAT 16-12-2026)
            Route::get('employees/{id}/records-pending', [EmployeeRecordController::class, 'pending']);
            // the BU / NPP and template of a BPJS membership by the mapping (UAT 13-12-2026)
            Route::get('employees/{id}/records/{kind}/mapping', [EmployeeRecordController::class, 'mapping']);
            Route::post('employees/{id}/records/{kind}', [EmployeeRecordController::class, 'store']);
            Route::put('employees/{id}/records/{kind}/{record}', [EmployeeRecordController::class, 'update']);
            Route::post('employees/{id}/records/{kind}/{record}/reveal', [EmployeeRecordController::class, 'reveal']);
            Route::post('employees/{id}/records/{kind}/{record}/delete', [EmployeeRecordController::class, 'destroy']);
        });

        // Uploads through the forms (the user, 15-12-2026): the Upload button of the menu is checked in UploadController
        Route::get('uploads/{target}/template', [\App\Http\Controllers\Hris\UploadController::class, 'template'])->where('target', '[a-z-]+');
        Route::post('uploads/{target}', [\App\Http\Controllers\Hris\UploadController::class, 'upload'])->where('target', '[a-z-]+');

        // menu, button, data scope and status are checked in NewEmployeeController
        Route::get('new-employees', [NewEmployeeController::class, 'index']);
        Route::post('new-employees', [NewEmployeeController::class, 'store']);
        Route::post('new-employees/check-cards', [NewEmployeeController::class, 'checkCards']);
        Route::get('new-employees/{id}', [NewEmployeeController::class, 'show'])->whereNumber('id');
        Route::put('new-employees/{id}', [NewEmployeeController::class, 'update'])->whereNumber('id');
        Route::post('new-employees/{id}/{action}', [NewEmployeeController::class, 'action'])->whereNumber('id')
            ->whereIn('action', ['approve', 'unapprove', 'cancel', 'post', 'unpost']);

        // menu, button, data scope and status are checked in TransactionController
        Route::get('transactions/types', [TransactionController::class, 'types']);
        Route::get('transactions/hint', [TransactionController::class, 'hint']);
        Route::post('transactions/effects', [TransactionController::class, 'effects']);
        Route::get('transactions', [TransactionController::class, 'index']);
        Route::post('transactions', [TransactionController::class, 'store']);
        Route::get('transactions/{id}', [TransactionController::class, 'show'])->whereNumber('id');
        Route::put('transactions/{id}', [TransactionController::class, 'update'])->whereNumber('id');
        Route::post('transactions/{id}/delete', TransactionDeleteController::class)->whereNumber('id');
        Route::post('transactions/{id}/{action}', [TransactionController::class, 'action'])->whereNumber('id')
            ->whereIn('action', ['approve', 'unapprove', 'cancel', 'post', 'unpost']);
    });

    // an Administrator, or a user who administers some user groups: UserController keeps the latter to those groups
    Route::middleware('hris.access:useradmin')->group(function () {
        Route::get('users', [UserController::class, 'index']);
        Route::get('users/groups', [UserController::class, 'groups']);
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{id}', [UserController::class, 'update'])->whereNumber('id');
        Route::post('users/{id}/reset-password', [UserController::class, 'resetPassword'])->whereNumber('id');
        Route::post('users/{id}/reset-2fa', [UserController::class, 'resetTwoFactor'])->whereNumber('id');
        Route::post('users/{id}/unblock', [UserController::class, 'unblock'])->whereNumber('id');
    });

    // accounts and rights decide what everyone can do, so only an Administrator manages the groups
    Route::middleware('hris.access:admin')->group(function () {
        Route::get('access-groups', [AccessGroupController::class, 'index']);
        Route::post('access-groups', [AccessGroupController::class, 'store']);
        Route::put('access-groups/{id}', [AccessGroupController::class, 'update'])->whereNumber('id');
        Route::post('access-groups/{id}/delete', [AccessGroupController::class, 'destroy'])->whereNumber('id');
        Route::get('access-groups/{id}/members', [AccessGroupController::class, 'members'])->whereNumber('id');

        Route::get('settings/security', [SecurityController::class, 'show']);
        Route::get('system/info', [SystemController::class, 'info']);
        Route::post('system/backup', [SystemController::class, 'backup']);
        Route::get('system/backups/{name}', [SystemController::class, 'download'])->where('name', '[A-Za-z0-9_.]+');
        Route::put('settings/security', [SecurityController::class, 'update']);
    });
});

<?php

use App\Http\Controllers\Hris\Api\V1Controller as V1;
use App\Http\Middleware\Hris\ApiClientKey as K;
use Illuminate\Support\Facades\Route;

// API v1 for the other applications (docs/KONTRAK-API-FULL-API.md). One key per application; the scope is named per route.
$no = '[A-Za-z0-9._-]{1,30}';
Route::post('employees/batch', [V1::class, 'batch'])->middleware(K::class.':employees.batch');
// Evan team (12-12-2026): general data the public applications need (PublicDataController)
Route::post('employees/by-id-card', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'byIdCard'])->middleware(K::class.':employees.id-card');
Route::get('payroll/periods', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'payrollPeriods'])->middleware(K::class.':payroll.periods');
Route::get('payroll/cutoff', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'payrollCutoff'])->middleware(K::class.':payroll.periods');
Route::post('payroll/criteria-amounts', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'criteriaAmounts'])->middleware(K::class.':payroll.criteria');
Route::post('payroll/memberships', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'memberships'])->middleware(K::class.':payroll.criteria');
// Evan team (12-12-2026): the data of the Face Card of mobile ESS, which api-ess builds
Route::get('employees/{no}/visible', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'visible'])->where('no', $no)->middleware(K::class.':employees.visible');
Route::post('employees/job-history', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'jobHistory'])->middleware(K::class.':employees.history');
Route::post('employees/appraisals', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'appraisals'])->middleware(K::class.':employees.appraisals');
Route::post('employees/details', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'detailRows'])->middleware(K::class.':employees.details');
Route::post('employees/ptkp', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'ptkp'])->middleware(K::class.':employees.ptkp');
Route::get('report-settings', [\App\Http\Controllers\Hris\Api\PublicDataController::class, 'reportSettings'])->middleware(K::class.':settings.report');
Route::get('employees', [V1::class, 'search'])->middleware(K::class.':employees.search');
Route::get('employees/{no}', [V1::class, 'employee'])->where('no', $no)->middleware(K::class.':employees.read');
Route::get('employees/{no}/status', [V1::class, 'status'])->where('no', $no)->middleware(K::class.':employees.status');
Route::get('employees/{no}/superiors', [V1::class, 'superiors'])->where('no', $no)->middleware(K::class.':employees.superiors');
Route::get('employees/{no}/subordinates', [V1::class, 'subordinates'])->where('no', $no)->middleware(K::class.':employees.subordinates');
Route::get('employees/{no}/{type}', [V1::class, 'details'])->where(['no' => $no, 'type' => 'family|education|work-experience|id-cards'])
    ->middleware(K::class.':employees.details');
Route::get('masters', [V1::class, 'masterList'])->middleware(K::class.':masters.read');
// several whole masters in one answer: one call instead of one per master and per 500 rows (Evan team, 17-12-2026)
Route::get('masters-bundle', [V1::class, 'masterBundle'])->middleware(K::class.':masters.read');
Route::get('masters/{name}', [V1::class, 'master'])->where('name', '[a-z-]{2,40}')->middleware(K::class.':masters.read');
Route::get('masters/{name}/{code}', [V1::class, 'masterRecord'])->where(['name' => '[a-z-]{2,40}', 'code' => '[A-Za-z0-9._ -]{1,60}'])
    ->middleware(K::class.':masters.read');

// organization structure (part 4); ptk-approvers waits for the rule of the PTK approvers (open item)
Route::get('org/structure', [\App\Http\Controllers\Hris\Api\OrgController::class, 'structure'])->middleware(K::class.':org.read');
Route::get('org/slots', [\App\Http\Controllers\Hris\Api\OrgController::class, 'slots'])->middleware(K::class.':org.read');
Route::get('org/report-to', [\App\Http\Controllers\Hris\Api\OrgController::class, 'reportTo'])->middleware(K::class.':org.read');
Route::get('org/role-holders', [\App\Http\Controllers\Hris\Api\OrgController::class, 'roleHolders'])->middleware(K::class.':org.read');

// what ESS sends to HRIS (part 5): the same rules and answers as hris-ess/personal-data-changes (HR approves and posts)
Route::get('personal-data-changes', [\App\Http\Controllers\Hris\Bridge\EssPersonalDataChangeController::class, 'index'])->middleware(K::class.':pdc.read');
Route::post('personal-data-changes', [\App\Http\Controllers\Hris\Bridge\EssPersonalDataChangeController::class, 'store'])->middleware(K::class.':pdc.write');

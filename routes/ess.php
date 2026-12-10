<?php

use App\Http\Controllers\Hris\Bridge\EssOffboardingController;
use App\Http\Controllers\Hris\Bridge\EssFaceCardController;
use App\Http\Controllers\Hris\Bridge\EssPayslipController;
use Illuminate\Support\Facades\Route;

// ESS (prefix: hris-ess), with the ESS login of api-users-new (app ess_mobile): the tasks of an employee (the user, 05-12-2026)
// ESS asks before each use whether the employee may still use ESS: the bridge refuses a leaver (403) (the user, 05-12-2026)
Route::get('access', [EssOffboardingController::class, 'access']);
Route::get('offboarding/tasks', [EssOffboardingController::class, 'tasks']);
Route::post('offboarding/clearance/{id}/submit', [EssOffboardingController::class, 'submit'])->whereNumber('id');
Route::post('offboarding/clearance/{id}/confirm', [EssOffboardingController::class, 'confirm'])->whereNumber('id');
Route::post('offboarding/interview/{id}/answers', [EssOffboardingController::class, 'answers'])->whereNumber('id');
// the own payslip: the salaries stay encrypted in HRIS and are not copied to trn_gaji_final (the user, 08-12-2026)
Route::get('payslip', [EssPayslipController::class, 'show']);
// the Face Card of mobile ESS, the same data as the HRIS report Facecard; no longer the informance database (the user, 10-12-2026)
Route::get('facecard', [EssFaceCardController::class, 'show']);

<?php

use App\Http\Controllers\Hris\Bridge\RecruitmentBridgeController;
use Illuminate\Support\Facades\Route;

// The bridge for the apps of the other team (prefix: hris-bridge), with the api-users-new login (the user, 04-12-2026).
// The recruitment portal: HRIS_API_URL = <HRIS>/hris-bridge
Route::post('new_employee_form_validation_stage_{stage}', [RecruitmentBridgeController::class, 'stage'])->whereIn('stage', ['1', '2']);
Route::post('new_employee_form', [RecruitmentBridgeController::class, 'store']);
Route::get('new_employee/{id}', [RecruitmentBridgeController::class, 'show']);
// the placement of a C&B proposal, checked before the candidate agrees (the user, 15-12-2026)
Route::post('recruitment_placement_check', [RecruitmentBridgeController::class, 'placement']);

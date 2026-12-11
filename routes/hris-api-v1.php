<?php

use App\Http\Controllers\Hris\Api\V1Controller as V1;
use App\Http\Middleware\Hris\ApiClientKey as K;
use Illuminate\Support\Facades\Route;

// API v1 for the other applications (docs/KONTRAK-API-FULL-API.md). One key per application; the scope is named per route.
$no = '[A-Za-z0-9._-]{1,30}';
Route::post('employees/batch', [V1::class, 'batch'])->middleware(K::class.':employees.batch');
Route::get('employees', [V1::class, 'search'])->middleware(K::class.':employees.search');
Route::get('employees/{no}', [V1::class, 'employee'])->where('no', $no)->middleware(K::class.':employees.read');
Route::get('employees/{no}/status', [V1::class, 'status'])->where('no', $no)->middleware(K::class.':employees.status');
Route::get('employees/{no}/superiors', [V1::class, 'superiors'])->where('no', $no)->middleware(K::class.':employees.superiors');
Route::get('employees/{no}/subordinates', [V1::class, 'subordinates'])->where('no', $no)->middleware(K::class.':employees.subordinates');
Route::get('employees/{no}/{type}', [V1::class, 'details'])->where(['no' => $no, 'type' => 'family|education|work-experience|id-cards'])
    ->middleware(K::class.':employees.details');
Route::get('masters', [V1::class, 'masterList'])->middleware(K::class.':masters.read');
Route::get('masters/{name}', [V1::class, 'master'])->where('name', '[a-z-]{2,40}')->middleware(K::class.':masters.read');
Route::get('masters/{name}/{code}', [V1::class, 'masterRecord'])->where(['name' => '[a-z-]{2,40}', 'code' => '[A-Za-z0-9._ -]{1,60}'])
    ->middleware(K::class.':masters.read');

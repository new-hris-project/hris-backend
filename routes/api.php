<?php

use App\Http\Controllers\CronController;
use App\Http\Controllers\DinasEmployeeRequestEditController;

use App\Http\Controllers\DinasEmployeeRequestController;

use App\Http\Controllers\DinasAccessController;
use App\Http\Controllers\DinasChangeLogController;
use App\Http\Controllers\DinasClaimController;
use App\Http\Controllers\DinasNotificationController;
use App\Http\Controllers\DinasRowChangeController;
use App\Http\Controllers\DinasRescheduleController;
use App\Http\Controllers\DinasEmployeeBookingController;

use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\ESSInputController;
use App\Http\Controllers\HrMasterController;
use App\Http\Controllers\HRMasterInputController;
use App\Http\Controllers\HRTransaksiInputController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PdcReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\HRTransaksiController;
use App\Http\Controllers\IdpController;
use App\Http\Controllers\TalentDevelopmentController;
use App\Http\Controllers\PdrController;
use App\Http\Controllers\ESSController;
use App\Http\Controllers\ESSTransaksiController;
use App\Http\Controllers\MassLeaveController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\DinasOMCandidateController;
use App\Http\Controllers\DinasOMController;
use App\Http\Controllers\DinasOMCreateController;
use App\Http\Controllers\DinasOMEditController;
use App\Http\Controllers\PayrollInputController;
use App\Http\Controllers\PayrollTransactionController;
use App\Http\Controllers\SOController;
use App\Http\Controllers\TalentRequestRuleController;
use App\Http\Middleware\CaptureUserAgent;
use App\Http\Middleware\CheckAccess;
use App\Http\Middleware\CorsAuth;
use App\Http\Middleware\ValidateBearerToken;
use Carbon\Carbon;
use Illuminate\Support\Facades\Route;


// HRIS: the old routes of the team are served only with HRIS_LEGACY_API=true (pen test 03-12-2026)
if (! config('hris.legacy_api') && ! config('hris.business_trip')) {
    return;
}

Route::get('/', function () {
    $format = 'Y-m-d H:i:s.u\Z';
    $utc = gmdate($format);
    $date = Carbon::parse($utc)->setTimezone('Asia/Jakarta')->toDateTimeString();

    return "$date";
});

Route::get('/expired', function () {
    $res = [
        "success" => false,
        "expired_token" => true,
        "data" => [],
        "message" => 'Token Expired, Please Re login'
    ];

    return response()->json($res);
});

Route::middleware([CorsAuth::class, CaptureUserAgent::class])->group(function () {
    // Local sign-in for testing on localhost only (APP_ENV=local and DEV_LOGIN=true). Not registered on dev or prod.
    if (app()->environment('local') && filter_var(env('DEV_LOGIN', false), FILTER_VALIDATE_BOOLEAN)) {
        Route::post('/dev_login', [\App\Http\Controllers\DevLoginController::class, 'login']);
    }

    // Server cron triggers: no employee token, the header X-Cron-Secret is checked in CronController
    Route::prefix('cron')->group(function () {
        Route::post('/dinas_remind_unbooked', [CronController::class, 'dinas_remind_unbooked']);
    });

    Route::middleware([ValidateBearerToken::class, CheckAccess::class])->group(function () {
        // Employee-owned dinas; OM endpoints below keep their existing permissions.
        Route::get('/dinas_request/types', [DinasEmployeeRequestController::class, 'types']);
        Route::get('/dinas_request/locations', [DinasEmployeeRequestController::class, 'locations']);
        Route::get('/dinas_request/operators', [DinasEmployeeRequestController::class, 'operators']);
        Route::get('/dinas_request/hotels', [DinasEmployeeRequestController::class, 'hotels']);
        Route::get('/dinas_request/companies', [DinasEmployeeRequestController::class, 'companies']);
        Route::post('/dinas_request', [DinasEmployeeRequestController::class, 'create']);
        Route::get('/dinas_request', [DinasEmployeeRequestController::class, 'list']);
        Route::get('/dinas_request/detail', [DinasEmployeeRequestController::class, 'detail']);
        Route::get('/dinas_request/file', [DinasEmployeeRequestController::class, 'file']);
        Route::put('/dinas_request/header', [DinasEmployeeRequestEditController::class, 'update_header']);
        Route::post('/dinas_request/guest', [DinasEmployeeRequestEditController::class, 'insert_guest']);
        Route::delete('/dinas_request/guest', [DinasEmployeeRequestEditController::class, 'delete_guest']);
        Route::put('/dinas_request/passenger', [DinasEmployeeRequestEditController::class, 'update_passenger']);
        Route::post('/dinas_request/destination', [DinasEmployeeRequestEditController::class, 'insert_destination']);
        Route::put('/dinas_request/destination', [DinasEmployeeRequestEditController::class, 'update_destination']);
        Route::delete('/dinas_request/destination', [DinasEmployeeRequestEditController::class, 'delete_destination']);
        Route::post('/dinas_request/transport', [DinasEmployeeRequestEditController::class, 'insert_transport']);
        Route::put('/dinas_request/transport', [DinasEmployeeRequestEditController::class, 'update_transport']);
        Route::delete('/dinas_request/transport', [DinasEmployeeRequestEditController::class, 'delete_transport']);
        Route::post('/dinas_request/hotel', [DinasEmployeeRequestEditController::class, 'insert_hotel']);
        Route::put('/dinas_request/hotel', [DinasEmployeeRequestEditController::class, 'update_hotel']);
        Route::post('/dinas_request/transport/reschedule', [DinasRescheduleController::class, 'transport']);
        Route::post('/dinas_request/hotel/reschedule', [DinasRescheduleController::class, 'hotel']);
        Route::get('/dinas_request/reschedule/approvals', [DinasRescheduleController::class, 'inbox']);
        Route::patch('/dinas_request/reschedule/decision', [DinasRescheduleController::class, 'decide']);
        Route::patch('/dinas_request/transport/confirm', [DinasEmployeeBookingController::class, 'confirm_transport']);
        Route::patch('/dinas_request/hotel/confirm', [DinasEmployeeBookingController::class, 'confirm_hotel']);
        Route::post('/dinas_request/transport/cancellation', [DinasEmployeeBookingController::class, 'request_transport_cancellation']);
        Route::post('/dinas_request/hotel/cancellation', [DinasEmployeeBookingController::class, 'request_hotel_cancellation']);
        Route::patch('/dinas_request/cancel', [DinasEmployeeRequestEditController::class, 'cancel_trip']);
        Route::patch('/dinas_request/finish', [DinasEmployeeRequestEditController::class, 'finish_trip']);
        Route::patch('/process_dinas_reschedule', [DinasRescheduleController::class, 'process']);
        Route::patch('/dinas_request/transport/change/withdraw', [DinasRowChangeController::class, 'withdraw_transport']);
        Route::patch('/dinas_request/hotel/change/withdraw', [DinasRowChangeController::class, 'withdraw_hotel']);
        Route::patch('/decline_dinas_transport_change', [DinasRowChangeController::class, 'decline_transport']);
        Route::patch('/decline_dinas_hotel_change', [DinasRowChangeController::class, 'decline_hotel']);
        Route::delete('/dinas_request/hotel', [DinasEmployeeRequestEditController::class, 'delete_hotel']);

        Route::get('/employee_option', [DinasAccessController::class, 'employee_option']);
        // Dinas configuration: action keys are also enforced inside the controller.
        // The URL keeps its old name (dinas_target_access) for client compatibility; the table is mst_dinas_special_access.
        Route::match(['get', 'post'], '/dinas_target_access', [DinasAccessController::class, 'special_access']);
        Route::match(['get', 'put', 'delete'], '/dinas_target_access/{id}', [DinasAccessController::class, 'special_access'])->whereNumber('id');
        Route::match(['get', 'post'], '/dinas_golden_ticket', [DinasAccessController::class, 'golden_ticket']);
        Route::match(['get', 'put', 'delete'], '/dinas_golden_ticket/{id}', [DinasAccessController::class, 'golden_ticket'])->whereNumber('id');


        #### HR MASTER ####
        Route::get('/agama', [HrMasterController::class, 'get_agama']);

        Route::get('/biodata', [HrMasterController::class, 'get_biodata']);
        Route::post('/personal_data_center', [HrMasterController::class, 'get_personal_data_center']);
        Route::post('/personal_gaji_employee', [HrMasterController::class, 'get_personal_gaji_employee']);
        Route::get('/bank', [HrMasterController::class, 'get_bank']);
        Route::get('/bank_perusahaan', [HrMasterController::class, 'get_bank_perusahaan']);
        Route::get('/department', [HrMasterController::class, 'get_department']);
        Route::get('/template_department', [HrMasterController::class, 'get_template_department']);
        Route::post('/department', [HrMasterController::class, 'save_department']);
        Route::get('/etnis', [HrMasterController::class, 'get_etnis']);
        Route::get('/grup_bisnis', [HrMasterController::class, 'get_grup_bisnis']);
        Route::get('/institusi_pendidikan', [HrMasterController::class, 'get_institusi_pendidikan']);
        Route::get('/jurusan_pendidikan', [HrMasterController::class, 'get_jurusan_pendidikan']);
        Route::get('/kota', [HrMasterController::class, 'get_kota']);
        Route::get('/lokasi', [HrMasterController::class, 'get_lokasi']);
        Route::get('/lokasi_by_perusahaan', [HrMasterController::class, 'get_lokasi_by_perusahaan']);
        Route::get('/lokasi_by_department', [HrMasterController::class, 'get_lokasi_by_department']);
        Route::get('/lokasi_grup', [HrMasterController::class, 'get_lokasi_grup']);
        Route::get('/negara', [HrMasterController::class, 'get_negara']);
        Route::get('/pelanggaran', [HrMasterController::class, 'get_pelanggaran']);
        Route::get('/penomoran', [HrMasterController::class, 'get_penomoran']);
        Route::get('/perusahaan', [HrMasterController::class, 'get_perusahaan']);
        Route::get('/posisi', [HrMasterController::class, 'get_posisi']);
        Route::get('/posisi_detail', [HrMasterController::class, 'get_posisi_detail']);
        Route::get('/posisi_by_department_lokasi', [HrMasterController::class, 'get_posisi_by_department_lokasi']);
        Route::get('/provinsi', [HrMasterController::class, 'get_provinsi']);
        Route::get('/tipe_ptkp', [HrMasterController::class, 'get_tipe_ptkp']);
        Route::get('/status_pernikahan', [HrMasterController::class, 'get_status_pernikahan']);
        Route::get('/terminasi', [HrMasterController::class, 'get_terminasi']);
        Route::get('/bpjs_tk_na_options', [HrMasterController::class, 'get_bpjs_tk_na_options']);
        Route::get('/tingkat_jabatan', [HrMasterController::class, 'get_tingkat_jabatan']);
        Route::get('/tingkat_jabatan_by_posisi', [HrMasterController::class, 'get_tingkat_jabatan_by_posisi']);
        Route::get('/tingkat_pelanggaran', [HrMasterController::class, 'get_tingkat_pelanggaran']);
        Route::get('/tingkat_peringatan', [HrMasterController::class, 'get_tingkat_peringatan']);
        Route::get('/tipe_akun_bank', [HrMasterController::class, 'get_tipe_akun_bank']);
        Route::get('/tipe_karyawan', [HrMasterController::class, 'get_tipe_karyawan']);
        Route::get('/tipe_lokasi', [HrMasterController::class, 'get_tipe_lokasi']);
        Route::get('/tipe_organisasi', [HrMasterController::class, 'get_tipe_organisasi']);
        Route::get('/unit_bisnis', [HrMasterController::class, 'get_unit_bisnis']);
        Route::get('/users', [HrMasterController::class, 'get_users']);
        Route::get('/kpp_by_kriteria', [HrMasterController::class, 'get_kpp_by_kriteria']);
        Route::get('/pph_template_by_kriteria', [HrMasterController::class, 'get_pph_template_by_kriteria']);
        Route::get('/npp_tk_by_kriteria', [HrMasterController::class, 'get_npp_tk_by_kriteria']);
        Route::get('/template_bpjs_tk_by_kriteria', [HrMasterController::class, 'get_template_bpjs_tk_by_kriteria']);
        Route::get('/npp_bpjs_kes_by_kriteria', [HrMasterController::class, 'get_npp_bpjs_kes_by_kriteria']);
        Route::get('/template_bpjs_kes_by_kriteria', [HrMasterController::class, 'get_template_bpjs_kes_by_kriteria']);

        #### HR MASTER ####

        #### HR MASTER INPUT ####
        Route::post('/agama', [HRMasterInputController::class, 'insert_agama']);
        Route::put('/agama', [HRMasterInputController::class, 'update_agama']);
        Route::delete('/agama', [HRMasterInputController::class, 'delete_agama']);

        Route::post('/bank', [HRMasterInputController::class, 'insert_bank']);
        Route::put('/bank', [HRMasterInputController::class, 'update_bank']);
        Route::delete('/bank', [HRMasterInputController::class, 'delete_bank']);

        Route::post('/department_form', [HRMasterInputController::class, 'insert_department']);
        Route::put('/department_form', [HRMasterInputController::class, 'update_department']);
        Route::delete('/department_form', [HRMasterInputController::class, 'delete_department']);

        Route::post('/etnis', [HRMasterInputController::class, 'insert_etnis']);
        Route::put('/etnis', [HRMasterInputController::class, 'update_etnis']);
        Route::delete('/etnis', [HRMasterInputController::class, 'delete_etnis']);

        Route::post('/grup_bisnis', [HRMasterInputController::class, 'insert_grup_bisnis']);
        Route::put('/grup_bisnis', [HRMasterInputController::class, 'update_grup_bisnis']);
        Route::delete('/grup_bisnis', [HRMasterInputController::class, 'delete_grup_bisnis']);

        Route::post('/institusi_pendidikan', [HRMasterInputController::class, 'insert_institusi_pendidikan']);
        Route::put('/institusi_pendidikan', [HRMasterInputController::class, 'update_institusi_pendidikan']);
        Route::delete('/institusi_pendidikan', [HRMasterInputController::class, 'delete_institusi_pendidikan']);

        Route::post('/jurusan_pendidikan', [HRMasterInputController::class, 'insert_jurusan_pendidikan']);
        Route::put('/jurusan_pendidikan', [HRMasterInputController::class, 'update_jurusan_pendidikan']);
        Route::delete('/jurusan_pendidikan', [HRMasterInputController::class, 'delete_jurusan_pendidikan']);

        Route::post('/kota', [HRMasterInputController::class, 'insert_kota']);
        Route::put('/kota', [HRMasterInputController::class, 'update_kota']);
        Route::delete('/kota', [HRMasterInputController::class, 'delete_kota']);

        Route::post('/lokasi', [HRMasterInputController::class, 'insert_lokasi']);
        Route::put('/lokasi', [HRMasterInputController::class, 'update_lokasi']);
        Route::delete('/lokasi', [HRMasterInputController::class, 'delete_lokasi']);

        Route::post('/lokasi_grup', [HRMasterInputController::class, 'insert_lokasi_grup']);
        Route::put('/lokasi_grup', [HRMasterInputController::class, 'update_lokasi_grup']);
        Route::delete('/lokasi_grup', [HRMasterInputController::class, 'delete_lokasi_grup']);

        Route::post('/negara', [HRMasterInputController::class, 'insert_negara']);
        Route::put('/negara', [HRMasterInputController::class, 'update_negara']);
        Route::delete('/negara', [HRMasterInputController::class, 'delete_negara']);

        Route::post('/pelanggaran', [HRMasterInputController::class, 'insert_pelanggaran']);
        Route::put('/pelanggaran', [HRMasterInputController::class, 'update_pelanggaran']);
        Route::delete('/pelanggaran', [HRMasterInputController::class, 'delete_pelanggaran']);
        Route::put('/penomoran', [HRMasterInputController::class, 'update_penomoran']);

        Route::post('/perusahaan', [HRMasterInputController::class, 'insert_perusahaan']);
        Route::put('/perusahaan', [HRMasterInputController::class, 'update_perusahaan']);
        Route::delete('/perusahaan', [HRMasterInputController::class, 'delete_perusahaan']);
        Route::put('/perusahaan_backdate_absen', [HRMasterInputController::class, 'update_perusahaan_backdate_absen']);
        Route::put('/perusahaan_maks_koreksi_absen', [HRMasterInputController::class, 'update_perusahaan_maks_koreksi_absen']);

        // PTK rule per company (approver count, levels above, lowest requester group), read by ESS and the recruitment portal
        Route::get('/talent_request_rule', [TalentRequestRuleController::class, 'index']);
        Route::post('/talent_request_rule', [TalentRequestRuleController::class, 'store']);
        Route::put('/talent_request_rule', [TalentRequestRuleController::class, 'update']);
        Route::delete('/talent_request_rule', [TalentRequestRuleController::class, 'destroy']);

        Route::post('/posisi', [HRMasterInputController::class, 'insert_posisi']);
        Route::put('/posisi', [HRMasterInputController::class, 'update_posisi']);
        Route::delete('/posisi', [HRMasterInputController::class, 'delete_posisi']);

        Route::post('/posisi_detail', [HRMasterInputController::class, 'insert_posisi_detail']);
        Route::put('/posisi_detail', [HRMasterInputController::class, 'update_posisi_detail']);
        Route::delete('/posisi_detail', [HRMasterInputController::class, 'delete_posisi_detail']);

        Route::post('/provinsi', [HRMasterInputController::class, 'insert_provinsi']);
        Route::put('/provinsi', [HRMasterInputController::class, 'update_provinsi']);
        Route::delete('/provinsi', [HRMasterInputController::class, 'delete_provinsi']);

        Route::post('/status_pernikahan', [HRMasterInputController::class, 'insert_status_pernikahan']);
        Route::put('/status_pernikahan', [HRMasterInputController::class, 'update_status_pernikahan']);
        Route::delete('/status_pernikahan', [HRMasterInputController::class, 'delete_status_pernikahan']);

        Route::post('/terminasi', [HRMasterInputController::class, 'insert_terminasi']);
        Route::put('/terminasi', [HRMasterInputController::class, 'update_terminasi']);
        Route::delete('/terminasi', [HRMasterInputController::class, 'delete_terminasi']);

        Route::post('/tingkat_jabatan', [HRMasterInputController::class, 'insert_tingkat_jabatan']);
        Route::put('/tingkat_jabatan', [HRMasterInputController::class, 'update_tingkat_jabatan']);
        Route::delete('/tingkat_jabatan', [HRMasterInputController::class, 'delete_tingkat_jabatan']);

        Route::post('/tingkat_peringatan', [HRMasterInputController::class, 'insert_tingkat_peringatan']);
        Route::put('/tingkat_peringatan', [HRMasterInputController::class, 'update_tingkat_peringatan']);
        Route::delete('/tingkat_peringatan', [HRMasterInputController::class, 'delete_tingkat_peringatan']);

        Route::post('/tingkat_peringatan_detail', [HRMasterInputController::class, 'insert_tingkat_peringatan_detail']);
        Route::put('/tingkat_peringatan_detail', [HRMasterInputController::class, 'update_tingkat_peringatan_detail']);
        Route::delete('/tingkat_peringatan_detail', [HRMasterInputController::class, 'delete_tingkat_peringatan_detail']);

        Route::post('/tingkat_peringatan_grup_bisnis', [HRMasterInputController::class, 'insert_tingkat_peringatan_grup_bisnis']);
        Route::put('/tingkat_peringatan_grup_bisnis', [HRMasterInputController::class, 'update_tingkat_peringatan_grup_bisnis']);
        Route::delete('/tingkat_peringatan_grup_bisnis', [HRMasterInputController::class, 'delete_tingkat_peringatan_grup_bisnis']);

        Route::post('/tingkat_pelanggaran', [HRMasterInputController::class, 'insert_tingkat_pelanggaran']);
        Route::put('/tingkat_pelanggaran', [HRMasterInputController::class, 'update_tingkat_pelanggaran']);
        Route::delete('/tingkat_pelanggaran', [HRMasterInputController::class, 'delete_tingkat_pelanggaran']);

        Route::post('/tipe_akun_bank', [HRMasterInputController::class, 'insert_tipe_akun_bank']);
        Route::put('/tipe_akun_bank', [HRMasterInputController::class, 'update_tipe_akun_bank']);
        Route::delete('/tipe_akun_bank', [HRMasterInputController::class, 'delete_tipe_akun_bank']);

        Route::post('/tipe_karyawan', [HRMasterInputController::class, 'insert_tipe_karyawan']);
        Route::put('/tipe_karyawan', [HRMasterInputController::class, 'update_tipe_karyawan']);
        Route::delete('/tipe_karyawan', [HRMasterInputController::class, 'delete_tipe_karyawan']);

        Route::post('/tipe_lokasi', [HRMasterInputController::class, 'insert_tipe_lokasi']);
        Route::put('/tipe_lokasi', [HRMasterInputController::class, 'update_tipe_lokasi']);
        Route::delete('/tipe_lokasi', [HRMasterInputController::class, 'delete_tipe_lokasi']);

        Route::post('/tipe_organisasi', [HRMasterInputController::class, 'insert_tipe_organisasi']);
        Route::put('/tipe_organisasi', [HRMasterInputController::class, 'update_tipe_organisasi']);
        Route::delete('/tipe_organisasi', [HRMasterInputController::class, 'delete_tipe_organisasi']);

        Route::post('/tipe_ptkp', [HRMasterInputController::class, 'insert_tipe_ptkp']);
        Route::put('/tipe_ptkp', [HRMasterInputController::class, 'update_tipe_ptkp']);
        Route::delete('/tipe_ptkp', [HRMasterInputController::class, 'delete_tipe_ptkp']);

        Route::post('/unit_bisnis', [HRMasterInputController::class, 'insert_unit_bisnis']);
        Route::put('/unit_bisnis', [HRMasterInputController::class, 'update_unit_bisnis']);
        Route::delete('/unit_bisnis', [HRMasterInputController::class, 'delete_unit_bisnis']);

        Route::post('/users', [HRMasterInputController::class, 'insert_user']);
        Route::put('/users', [HRMasterInputController::class, 'update_user']);
        Route::delete('/users', [HRMasterInputController::class, 'delete_user']);
        #### HR MASTER INPUT ####

        #### HR TRANSAKSI ####

        Route::get('/trn_detail_perusahaan', [HRTransaksiController::class, 'get_trn_detail_perusahaan']);
        Route::get('/template_trn_detail_perusahaan', [HRTransaksiController::class, 'get_template_trn_detail_perusahaan']);
        Route::post('/trn_detail_perusahaan', [HRTransaksiController::class, 'save_trn_detail_perusahaan']);
        Route::post('/trn_detail_perusahaan_form', [HRTransaksiController::class, 'save_trn_detail_perusahaan_form']);
        Route::delete('/trn_detail_perusahaan', [HRTransaksiController::class, 'delete_trn_detail_perusahaan']);
        Route::get('/trn_kartu_tanda_pengenal', [HRTransaksiController::class, 'get_trn_kartu_tanda_pengenal']);
        Route::post('/trn_kartu_tanda_pengenal', [HRTransaksiController::class, 'insert_trn_kartu_tanda_pengenal']);
        Route::put('/trn_kartu_tanda_pengenal', [HRTransaksiController::class, 'update_trn_kartu_tanda_pengenal']);
        Route::delete('/trn_kartu_tanda_pengenal', [HRTransaksiController::class, 'delete_trn_kartu_tanda_pengenal']);
        Route::get('/trn_keluarga', [HRTransaksiController::class, 'get_trn_keluarga']);
        Route::post('/trn_keluarga', [HRTransaksiController::class, 'insert_trn_keluarga']);
        Route::put('/trn_keluarga', [HRTransaksiController::class, 'update_trn_keluarga']);
        Route::delete('/trn_keluarga', [HRTransaksiController::class, 'delete_trn_keluarga']);
        Route::get('/trn_pelanggaran_open', [HRTransaksiController::class, 'get_trn_pelanggaran_open']);
        Route::get('/trn_pelanggaran_history', [HRTransaksiController::class, 'get_trn_pelanggaran_history']);
        Route::get('/trn_pendidikan', [HRTransaksiController::class, 'get_trn_pendidikan']);
        Route::post('/trn_pendidikan', [HRTransaksiController::class, 'insert_trn_pendidikan']);
        Route::put('/trn_pendidikan', [HRTransaksiController::class, 'update_trn_pendidikan']);
        Route::delete('/trn_pendidikan', [HRTransaksiController::class, 'delete_trn_pendidikan']);
        Route::get('/trn_posisi', [HRTransaksiController::class, 'get_trn_posisi']);
        Route::get('/template_trn_posisi', [HRTransaksiController::class, 'get_template_trn_posisi']);
        Route::post('/trn_posisi', [HRTransaksiController::class, 'save_trn_posisi']);
        Route::get('/trn_riwayat_detail_perusahaan', [HRTransaksiController::class, 'get_trn_riwayat_detail_perusahaan']);
        Route::get('/trn_riwayat_posisi', [HRTransaksiController::class, 'get_trn_riwayat_posisi']);
        Route::get('/trn_riwayat_tingkat_jabatan', [HRTransaksiController::class, 'get_trn_riwayat_tingkat_jabatan']);
        Route::get('/trn_riwayat_tipe_karyawan', [HRTransaksiController::class, 'get_trn_riwayat_tipe_karyawan']);
        Route::put('/trn_riwayat_detail_perusahaan', [HRTransaksiController::class, 'update_trn_riwayat_detail_perusahaan']);
        Route::put('/trn_riwayat_posisi', [HRTransaksiController::class, 'update_trn_riwayat_posisi']);
        Route::put('/trn_riwayat_tingkat_jabatan', [HRTransaksiController::class, 'update_trn_riwayat_tingkat_jabatan']);
        Route::put('/trn_riwayat_tipe_karyawan', [HRTransaksiController::class, 'update_trn_riwayat_tipe_karyawan']);
        Route::get('/trn_department', [HRTransaksiController::class, 'get_transaksi_department']);
        Route::get('/trn_hari_libur', [HRTransaksiController::class, 'get_transaksi_hari_libur']);
        Route::get('/trn_cnb_diary', [HRTransaksiController::class, 'get_trn_cnb_diary']);
        #### HR TRANSAKSI ####

        #### HR TRANSAKSI INPUT ####
        Route::post('/trn_department', [HRTransaksiInputController::class, 'insert_transaksi_department']);
        Route::put('/trn_department', [HRTransaksiInputController::class, 'update_transaksi_department']);
        Route::delete('/trn_department', [HRTransaksiInputController::class, 'delete_transaksi_department']);

        Route::post('/trn_hari_libur', [HRTransaksiInputController::class, 'insert_transaksi_hari_libur']);
        Route::put('/trn_hari_libur', [HRTransaksiInputController::class, 'update_transaksi_hari_libur']);
        Route::delete('/trn_hari_libur', [HRTransaksiInputController::class, 'delete_transaksi_hari_libur']);

        Route::post('/trn_posisi_form', [HRTransaksiInputController::class, 'insert_transaksi_posisi']);
        Route::put('/trn_posisi_form', [HRTransaksiInputController::class, 'update_transaksi_posisi']);
        Route::delete('/trn_posisi_form', [HRTransaksiInputController::class, 'delete_transaksi_posisi']);
        Route::delete('/trn_posisi', [HRTransaksiInputController::class, 'delete_transaksi_posisi']);
        #### HR TRANSAKSI INPUT ####

        #### ESS MASTER ####
        Route::get('/ess_activity', [ESSController::class, 'get_ess_activity']);
        Route::get('/ess_expense', [ESSController::class, 'get_ess_expense']);
        Route::get('/ess_hotel', [ESSController::class, 'get_ess_hotel']);
        Route::get('/ess_kelas_kamar', [ESSController::class, 'get_ess_kelas_kamar']);
        Route::get('/ess_medical_plafon', [ESSController::class, 'get_ess_medical_plafon']);
        Route::get('/ess_medical_type', [ESSController::class, 'get_ess_medical_type']);
        Route::get('/ess_medical_template', [ESSController::class, 'get_ess_medical_template']);
        Route::get('/ess_medical_template_template', [ESSController::class, 'ess_medical_template_template']);
        Route::get('/ess_medical_template_assignment', [ESSController::class, 'get_ess_medical_template_assignment']);
        Route::get('/ess_medical_template_match', [ESSController::class, 'get_ess_medical_template_match']);
        // Shift Setting (shift + 7 days + locations), copied from api-hris 3abf04d2 (11-12-2026)
        Route::get('/ess_shift', [ShiftController::class, 'index']);
        Route::get('/ess_shift_assignment', [ShiftController::class, 'assignments']);
        Route::get('/ess_shift_detail', [ESSController::class, 'get_ess_shift_detail']);
        Route::get('/ess_dinas_trip_type', [ESSController::class, 'get_ess_dinas_trip_type']);
        Route::get('/ess_dinas_route_type', [ESSController::class, 'get_ess_dinas_route_type']);
        Route::get('/ess_dinas_request_type', [ESSController::class, 'get_ess_dinas_request_type']);
        Route::get('/ess_dinas_room_type', [ESSController::class, 'get_ess_dinas_room_type']);
        Route::get('/ess_transport_location_type', [ESSController::class, 'get_ess_transport_location_type']);
        Route::get('/ess_transport_type', [ESSController::class, 'get_ess_transport_type']);
        Route::get('/ess_transport_location', [ESSController::class, 'get_ess_transport_location']);
        Route::get('/ess_transport_operator', [ESSController::class, 'get_ess_transport_operator']);
        Route::get('/ess_hotel_stars', [ESSController::class, 'get_ess_hotel_stars']);
        Route::get('/ess_dinas_kelas_maskapai', [ESSController::class, 'get_ess_dinas_kelas_maskapai']);
        Route::get('/ess_dinas_media', [ESSController::class, 'get_ess_dinas_media']);
        Route::get('/ess_dinas_metode_pembayaran', [ESSController::class, 'get_ess_dinas_metode_pembayaran']);
        #### ESS MASTER ####

        #### ESS MASTER INPUT ####
        Route::post('/ess_activity', [ESSInputController::class, 'insert_ess_activity']);
        Route::put('/ess_activity', [ESSInputController::class, 'update_ess_activity']);
        Route::delete('/ess_activity', [ESSInputController::class, 'delete_ess_activity']);

        Route::post('/ess_expense', [ESSInputController::class, 'insert_ess_expense']);
        Route::put('/ess_expense', [ESSInputController::class, 'update_ess_expense']);
        Route::delete('/ess_expense', [ESSInputController::class, 'delete_ess_expense']);

        Route::post('/ess_hotel', [ESSInputController::class, 'insert_ess_hotel']);
        Route::put('/ess_hotel', [ESSInputController::class, 'update_ess_hotel']);
        Route::delete('/ess_hotel', [ESSInputController::class, 'delete_ess_hotel']);

        Route::post('/ess_kelas_kamar', [ESSInputController::class, 'insert_ess_kelas_kamar']);
        Route::put('/ess_kelas_kamar', [ESSInputController::class, 'update_ess_kelas_kamar']);
        Route::delete('/ess_kelas_kamar', [ESSInputController::class, 'delete_ess_kelas_kamar']);

        Route::post('/ess_medical_plafon', [ESSInputController::class, 'insert_ess_medical_plafon']);
        Route::put('/ess_medical_plafon', [ESSInputController::class, 'update_ess_medical_plafon']);
        Route::delete('/ess_medical_plafon', [ESSInputController::class, 'delete_ess_medical_plafon']);

        Route::post('/ess_medical_type', [ESSInputController::class, 'insert_ess_medical_type']);
        Route::put('/ess_medical_type', [ESSInputController::class, 'update_ess_medical_type']);
        Route::delete('/ess_medical_type', [ESSInputController::class, 'delete_ess_medical_type']);

        Route::post('/ess_medical_template_return', [ESSInputController::class, 'ess_medical_template_return']);
        Route::post('/ess_medical_template', [ESSInputController::class, 'save_ess_medical_template']);
        Route::put('/ess_medical_template_status', [ESSInputController::class, 'update_ess_medical_template_status']);
        Route::post('/ess_medical_template_assignment', [ESSInputController::class, 'insert_ess_medical_template_assignment']);
        Route::delete('/ess_medical_template_assignment', [ESSInputController::class, 'delete_ess_medical_template_assignment']);
        Route::post('/ess_medical_template_generate_assignment', [ESSInputController::class, 'generate_ess_medical_template_assignment']);

        Route::post('/ess_shift', [ShiftController::class, 'store']);
        Route::put('/ess_shift', [ShiftController::class, 'update']);
        Route::delete('/ess_shift', [ESSInputController::class, 'delete_ess_shift']);

        Route::post('/ess_shift_detail', [ESSInputController::class, 'insert_ess_shift_detail']);
        Route::put('/ess_shift_detail', [ESSInputController::class, 'update_ess_shift_detail']);
        Route::delete('/ess_shift_detail', [ESSInputController::class, 'delete_ess_shift_detail']);

        Route::post('/ess_dinas_trip_type', [ESSInputController::class, 'insert_ess_dinas_trip_type']);
        Route::put('/ess_dinas_trip_type', [ESSInputController::class, 'update_ess_dinas_trip_type']);
        Route::delete('/ess_dinas_trip_type', [ESSInputController::class, 'delete_ess_dinas_trip_type']);

        Route::post('/ess_dinas_route_type', [ESSInputController::class, 'insert_ess_dinas_route_type']);
        Route::put('/ess_dinas_route_type', [ESSInputController::class, 'update_ess_dinas_route_type']);
        Route::delete('/ess_dinas_route_type', [ESSInputController::class, 'delete_ess_dinas_route_type']);

        Route::post('/ess_dinas_request_type', [ESSInputController::class, 'insert_ess_dinas_request_type']);
        Route::put('/ess_dinas_request_type', [ESSInputController::class, 'update_ess_dinas_request_type']);
        Route::delete('/ess_dinas_request_type', [ESSInputController::class, 'delete_ess_dinas_request_type']);

        Route::post('/ess_dinas_room_type', [ESSInputController::class, 'insert_ess_dinas_room_type']);
        Route::put('/ess_dinas_room_type', [ESSInputController::class, 'update_ess_dinas_room_type']);
        Route::delete('/ess_dinas_room_type', [ESSInputController::class, 'delete_ess_dinas_room_type']);

        Route::post('/ess_transport_location_type', [ESSInputController::class, 'insert_ess_transport_location_type']);
        Route::put('/ess_transport_location_type', [ESSInputController::class, 'update_ess_transport_location_type']);
        Route::delete('/ess_transport_location_type', [ESSInputController::class, 'delete_ess_transport_location_type']);

        Route::post('/ess_transport_type', [ESSInputController::class, 'insert_ess_transport_type']);
        Route::put('/ess_transport_type', [ESSInputController::class, 'update_ess_transport_type']);
        Route::delete('/ess_transport_type', [ESSInputController::class, 'delete_ess_transport_type']);

        Route::post('/ess_transport_location', [ESSInputController::class, 'insert_ess_transport_location']);
        Route::put('/ess_transport_location', [ESSInputController::class, 'update_ess_transport_location']);
        Route::delete('/ess_transport_location', [ESSInputController::class, 'delete_ess_transport_location']);

        Route::post('/ess_transport_operator', [ESSInputController::class, 'insert_ess_transport_operator']);
        Route::put('/ess_transport_operator', [ESSInputController::class, 'update_ess_transport_operator']);
        Route::delete('/ess_transport_operator', [ESSInputController::class, 'delete_ess_transport_operator']);

        Route::post('/ess_hotel_stars', [ESSInputController::class, 'insert_ess_hotel_stars']);
        Route::put('/ess_hotel_stars', [ESSInputController::class, 'update_ess_hotel_stars']);
        Route::delete('/ess_hotel_stars', [ESSInputController::class, 'delete_ess_hotel_stars']);

        Route::post('/ess_dinas_kelas_maskapai', [ESSInputController::class, 'insert_ess_dinas_kelas_maskapai']);
        Route::put('/ess_dinas_kelas_maskapai', [ESSInputController::class, 'update_ess_dinas_kelas_maskapai']);
        Route::delete('/ess_dinas_kelas_maskapai', [ESSInputController::class, 'delete_ess_dinas_kelas_maskapai']);

        Route::post('/ess_dinas_media', [ESSInputController::class, 'insert_ess_dinas_media']);
        Route::put('/ess_dinas_media', [ESSInputController::class, 'update_ess_dinas_media']);
        Route::delete('/ess_dinas_media', [ESSInputController::class, 'delete_ess_dinas_media']);

        Route::post('/ess_dinas_metode_pembayaran', [ESSInputController::class, 'insert_ess_dinas_metode_pembayaran']);
        Route::put('/ess_dinas_metode_pembayaran', [ESSInputController::class, 'update_ess_dinas_metode_pembayaran']);
        Route::delete('/ess_dinas_metode_pembayaran', [ESSInputController::class, 'delete_ess_dinas_metode_pembayaran']);
        #### ESS MASTER INPUT ####

        #### ESS TRANSAKSI ####
        Route::get('/plafon_cuti', [ESSTransaksiController::class, 'get_plafon_cuti']);
        Route::post('/cron/generate_cuti', [ESSTransaksiController::class, 'generate_cuti']);
        Route::post('/cron/generate_medical', [ESSTransaksiController::class, 'generate_medical']);
        // the Generate button of the HRIS app (Generate Medical Balance) posts here; key 'POST generate_medical' (10-12-2026)
        Route::post('/generate_medical', [ESSTransaksiController::class, 'generate_medical']);
        Route::get('/saldo_medical', [ESSTransaksiController::class, 'get_saldo_medical']);
        Route::get('/log_generate_medical', [ESSTransaksiController::class, 'get_log_generate_medical']);
        Route::post('/regenerate_medical', [ESSTransaksiController::class, 'regenerate_medical']);
        // Mass Leave (cuti bersama) of ESS, copied from api-hris 908d53e4 (the user, 11-12-2026: HRIS uses the ESS mass leave the app reads)
        Route::get('/ess_mass_leave', [MassLeaveController::class, 'index']);
        Route::get('/ess_mass_leave_detail', [MassLeaveController::class, 'show']);
        Route::get('/ess_mass_leave_option', [MassLeaveController::class, 'options']);
        Route::get('/ess_mass_leave_employee', [MassLeaveController::class, 'employees']);
        Route::post('/ess_mass_leave_check', [MassLeaveController::class, 'check']);
        Route::post('/ess_mass_leave', [MassLeaveController::class, 'store']);
        Route::put('/ess_mass_leave', [MassLeaveController::class, 'update']);
        Route::delete('/ess_mass_leave', [MassLeaveController::class, 'destroy']);
        Route::get('/batas_plafon_cuti', [ESSTransaksiController::class, 'get_batas_plafon_cuti']);
        Route::post('/batas_plafon_cuti', [ESSTransaksiController::class, 'insert_batas_plafon_cuti']);
        Route::put('/batas_plafon_cuti', [ESSTransaksiController::class, 'update_batas_plafon_cuti']);
        Route::delete('/batas_plafon_cuti', [ESSTransaksiController::class, 'delete_batas_plafon_cuti']);
        Route::get('/medical', [ESSTransaksiController::class, 'get_medical']);
        Route::post('/medical', [ESSTransaksiController::class, 'create_medical']);
        Route::get('/family_member', [ESSTransaksiController::class, 'get_family_member']);
        Route::get('/employees', [ESSTransaksiController::class, 'get_employees']);
        Route::get('/attendance_template', [ESSTransaksiController::class, 'attendance_template']);
        Route::post('/upload_attendance', [ESSTransaksiController::class, 'upload_attendance']);
        #### ESS TRANSAKSI ####

        #### OM ####
        Route::get('/trn_transport', [ESSController::class, 'trn_transport']);
        Route::get('/trn_transport_ongoing', [ESSController::class, 'trn_transport_ongoing']);
        Route::patch('/book_transport', [ESSController::class, 'book_transport']);
        Route::patch('/issued_transport', [ESSController::class, 'issued_transport']);

        Route::get('/trn_akomodasi', [ESSController::class, 'trn_akomodasi']);
        Route::get('/trn_akomodasi_ongoing', [ESSController::class, 'trn_akomodasi_ongoing']);
        Route::patch('/book_akomodasi', [ESSController::class, 'book_akomodasi']);
        Route::patch('/issued_akomodasi', [ESSController::class, 'issued_akomodasi']);
        Route::get('/ess_file', [ESSController::class, 'ess_file']);

        Route::get('/trn_medical', [ESSController::class, 'trn_medical']);
        Route::get('/trn_medical_ongoing', [ESSController::class, 'trn_medical_ongoing']);
        Route::get('/medical_claim_list', [ESSController::class, 'medical_claim_list']);
        Route::get('/report_medical_rekap', [ESSController::class, 'report_medical_rekap']);
        Route::post('/approved_medical', [ESSController::class, 'approved_medical']);
        Route::post('/rejected_medical', [ESSController::class, 'rejected_medical']);
        Route::put('/update_medical_detail', [ESSController::class, 'update_medical_detail']);
        Route::delete('/delete_medical_detail', [ESSController::class, 'delete_medical_detail']);
        Route::put('/revise_medical', [ESSController::class, 'revise_medical']);

        Route::get('/trn_dinas', [DinasOMController::class, 'trn_dinas']);
        Route::get('/dinas_change_log', [DinasChangeLogController::class, 'index']);
        Route::patch('/dinas_change_log/seen', [DinasChangeLogController::class, 'seen']);
        Route::get('/dinas_notification', [DinasNotificationController::class, 'index']);
        Route::patch('/dinas_notification/read', [DinasNotificationController::class, 'read']);
        Route::patch('/dinas_request/claim', [DinasClaimController::class, 'claim']);
        Route::get('/trn_dinas_detail', [DinasOMController::class, 'trn_dinas_detail']);
        Route::get('/dinas_file', [DinasOMController::class, 'dinas_file']);
        Route::post('/approve_dinas', [DinasOMController::class, 'approve_dinas']);
        Route::post('/reject_dinas', [DinasOMController::class, 'reject_dinas']);
        Route::post('/finish_dinas', [DinasOMController::class, 'finish_dinas']);
        Route::patch('/book_dinas_transport', [DinasOMController::class, 'book_dinas_transport']);
        Route::post('/rebook_dinas_transport', [\App\Http\Controllers\DinasLifecycleController::class, 'rebook_transport']);
        Route::post('/rebook_dinas_hotel', [\App\Http\Controllers\DinasLifecycleController::class, 'rebook_hotel']);
        Route::patch('/replace_dinas_transport_offer', [\App\Http\Controllers\DinasLifecycleController::class, 'replace_transport_offer']);
        Route::patch('/replace_dinas_hotel_offer', [\App\Http\Controllers\DinasLifecycleController::class, 'replace_hotel_offer']);
        Route::post('/dinas_transport_cancellation', [\App\Http\Controllers\DinasLifecycleController::class, 'request_transport_cancellation']);
        Route::post('/dinas_hotel_cancellation', [\App\Http\Controllers\DinasLifecycleController::class, 'request_hotel_cancellation']);
        Route::patch('/complete_dinas_booking_cancellation', [\App\Http\Controllers\DinasLifecycleController::class, 'complete_booking_cancellation']);
        Route::patch('/reject_dinas_booking_cancellation', [\App\Http\Controllers\DinasLifecycleController::class, 'reject_booking_cancellation']);
        Route::patch('/confirm_dinas_candidate_offer', [\App\Http\Controllers\DinasLifecycleController::class, 'confirm_candidate_offer']);
        Route::get('/dinas_booking_history', [\App\Http\Controllers\DinasLifecycleController::class, 'history']);
        Route::patch('/book_dinas_hotel', [DinasOMController::class, 'book_dinas_hotel']);
        Route::patch('/assign_dinas_hotel_rooms', [DinasOMController::class, 'assign_dinas_hotel_rooms']);
        Route::get('/dinas_hotel_gl', [\App\Http\Controllers\DinasGlController::class, 'form']);
        Route::post('/dinas_hotel_gl_preview', [\App\Http\Controllers\DinasGlController::class, 'preview']);
        Route::post('/dinas_hotel_gl_send', [\App\Http\Controllers\DinasGlController::class, 'send']);
        Route::patch('/dinas_hotel_price', [\App\Http\Controllers\DinasGlController::class, 'price']);
        Route::patch('/generate_gl_dinas_hotel', [DinasOMController::class, 'generate_gl_dinas_hotel']);
        Route::patch('/issued_dinas_transport_passenger', [DinasOMController::class, 'issued_dinas_transport_passenger']);
        Route::patch('/issued_dinas_hotel_passenger', [DinasOMController::class, 'issued_dinas_hotel_passenger']);
        Route::patch('/dinas_transport_passenger_fee', [DinasOMController::class, 'fee_dinas_transport_passenger']);
        Route::patch('/dinas_hotel_passenger_fee', [DinasOMController::class, 'fee_dinas_hotel_passenger']);
        // copied from api-hris 20be3777 / ead9e057 / 5a2968bb: realisation for finance, the purchase reports and the dashboards
        Route::get('/dinas_realization', [\App\Http\Controllers\DinasRealizationController::class, 'index']);
        Route::patch('/dinas_realization', [\App\Http\Controllers\DinasRealizationController::class, 'realize']);
        Route::patch('/dinas_realization_cancel', [\App\Http\Controllers\DinasRealizationController::class, 'cancel']);
        Route::get('/dashboard_dinas', [\App\Http\Controllers\DinasDashboardController::class, 'show']);
        Route::get('/report_dinas_ticket', [\App\Http\Controllers\DinasPurchaseReportController::class, 'ticket']);
        Route::get('/report_dinas_hotel', [\App\Http\Controllers\DinasPurchaseReportController::class, 'hotel']);
        Route::get('/dashboard_medical', [\App\Http\Controllers\MedicalDashboardController::class, 'show']);
        // Mobil Pool (18-12-2026): the cars of a location and the requests Office Management processes
        Route::get('/ess_mobil_pool', [\App\Http\Controllers\MobilPoolController::class, 'master_list']);
        Route::post('/ess_mobil_pool', [\App\Http\Controllers\MobilPoolController::class, 'master_insert']);
        Route::put('/ess_mobil_pool', [\App\Http\Controllers\MobilPoolController::class, 'master_update']);
        Route::delete('/ess_mobil_pool', [\App\Http\Controllers\MobilPoolController::class, 'master_delete']);
        Route::get('/mobil_pool_request', [\App\Http\Controllers\MobilPoolController::class, 'list']);
        Route::get('/mobil_pool_request_cars', [\App\Http\Controllers\MobilPoolController::class, 'cars_for']);
        Route::patch('/mobil_pool_request_approve', [\App\Http\Controllers\MobilPoolController::class, 'approve']);
        Route::patch('/mobil_pool_request_reject', [\App\Http\Controllers\MobilPoolController::class, 'reject']);
        Route::put('/dinas_header', [DinasOMEditController::class, 'update_dinas_header']);
        Route::post('/dinas_passenger', [DinasOMEditController::class, 'insert_dinas_passenger']);
        Route::put('/dinas_passenger', [DinasOMEditController::class, 'update_dinas_passenger']);
        Route::delete('/dinas_passenger', [DinasOMEditController::class, 'delete_dinas_passenger']);
        Route::post('/dinas_destination', [DinasOMEditController::class, 'insert_dinas_destination']);
        Route::put('/dinas_destination', [DinasOMEditController::class, 'update_dinas_destination']);
        Route::delete('/dinas_destination', [DinasOMEditController::class, 'delete_dinas_destination']);
        Route::post('/dinas_transport', [DinasOMEditController::class, 'insert_dinas_transport']);
        Route::put('/dinas_transport', [DinasOMEditController::class, 'update_dinas_transport']);
        Route::delete('/dinas_transport', [DinasOMEditController::class, 'delete_dinas_transport']);
        Route::post('/dinas_hotel', [DinasOMEditController::class, 'insert_dinas_hotel']);
        Route::put('/dinas_hotel', [DinasOMEditController::class, 'update_dinas_hotel']);
        Route::delete('/dinas_hotel', [DinasOMEditController::class, 'delete_dinas_hotel']);
        Route::post('/dinas_hotel_room', [DinasOMEditController::class, 'insert_dinas_hotel_room']);
        Route::delete('/dinas_hotel_room', [DinasOMEditController::class, 'delete_dinas_hotel_room']);
        Route::post('/trn_dinas', [DinasOMCreateController::class, 'create_dinas']);
        Route::get('/dinas_types', [DinasOMCreateController::class, 'dinas_types']);
        Route::get('/dinas_locations', [DinasOMCreateController::class, 'dinas_locations']);
        Route::get('/dinas_operators', [DinasOMCreateController::class, 'dinas_operators']);
        Route::get('/dinas_hotels', [DinasOMCreateController::class, 'dinas_hotels']);
        Route::get('/dinas_companies', [DinasOMCreateController::class, 'dinas_companies']);
        Route::get('/dinas_employees', [DinasOMCreateController::class, 'dinas_employees']);
        Route::get('/dinas_candidates', [DinasOMCandidateController::class, 'dinas_candidates']);
        Route::get('/dinas_candidate_family', [DinasOMCandidateController::class, 'dinas_candidate_family']);
        Route::post('/dinas_candidate', [DinasOMCandidateController::class, 'create_dinas_candidate']);
        Route::patch('/cancel_dinas_candidate', [DinasOMCandidateController::class, 'cancel_dinas_candidate']);
        #### OM #####


        #### PAYROLL MASTER & TRANSAKSI ####

        Route::get('/biaya_jabatan', [PayrollController::class, 'get_biaya_jabatan']);
        Route::get('/bpjs_kesehatan', [PayrollController::class, 'get_bpjs_kesehatan']);
        Route::get('/bpjs_kesehatan_detail', [PayrollController::class, 'get_bpjs_kesehatan_detail']);
        Route::get('/bpjs_kesehatan_formula', [PayrollController::class, 'get_bpjs_kesehatan_formula']);
        Route::get('/bpjs_tk', [PayrollController::class, 'get_bpjs_tk']);
        Route::get('/bpjs_tk_detail', [PayrollController::class, 'get_bpjs_tk_detail']);
        Route::get('/bpjs_tk_formula', [PayrollController::class, 'get_bpjs_tk_formula']);
        Route::get('/eliminasi_pinjaman', [PayrollController::class, 'get_eliminasi_pinjaman']);
        Route::get('/grup_komponen_gaji', [PayrollController::class, 'get_grup_komponen_gaji']);
        Route::get('/grup_tunjangan', [PayrollController::class, 'get_grup_tunjangan']);
        Route::get('/komponen_gaji', [PayrollController::class, 'get_komponen_gaji']);
        Route::get('/komponen_pph', [PayrollController::class, 'get_komponen_pph']);
        Route::get('/kpp', [PayrollController::class, 'get_kpp']);
        Route::get('/kpp_detail', [PayrollController::class, 'get_kpp_detail']);
        Route::get('/kpp_detail_by_header', [PayrollController::class, 'get_kpp_detail_by_header']);
        Route::get('/kriteria_gaji', [PayrollController::class, 'get_kriteria_gaji']);
        Route::get('/kriteria_gaji_detail', [PayrollController::class, 'get_kriteria_gaji_detail']);
        Route::get('/npp_bpjs_kesehatan', [PayrollController::class, 'get_npp_bpjs_kes']);
        Route::get('/npp_bpjs_kesehatan_detail', [PayrollController::class, 'get_npp_bpjs_kes_detail']);
        Route::get('/npp_bpjs_tk', [PayrollController::class, 'get_npp_bpjs_tk']);
        Route::get('/npp_bpjs_tk_detail', [PayrollController::class, 'get_npp_bpjs_tk_detail']);
        Route::get('/npwp_perusahaan', [PayrollController::class, 'get_npwp_perusahaan']);
        Route::get('/pinjaman_komponen_gaji', [PayrollController::class, 'get_pinjaman_komponen_gaji']);
        Route::get('/pelanggaran_komponen_gaji', [PayrollController::class, 'get_pelanggaran_komponen_gaji']);
        Route::get('/pph_pajak', [PayrollController::class, 'get_pph_pajak']);
        Route::get('/pph_pesangon', [PayrollController::class, 'get_pph_pesangon']);
        Route::get('/pph_template', [PayrollController::class, 'get_pph_template']);
        Route::get('/pph_template_detail', [PayrollController::class, 'get_pph_template_detail']);
        Route::get('/pph_template_detail_by_header', [PayrollController::class, 'get_pph_template_detail_by_header']);
        Route::get('/pph_ter', [PayrollController::class, 'get_pph_ter']);
        Route::get('/ptkp', [PayrollController::class, 'get_ptkp']);
        Route::patch('/update_ptkp', [PayrollTransactionController::class, 'update_ptkp']);
        Route::get('/last_spt', [PayrollTransactionController::class, 'get_last_spt']);
        Route::get('/last_spt_detail', [PayrollTransactionController::class, 'get_last_spt_detail']);
        Route::post('/last_spt', [PayrollTransactionController::class, 'insert_last_spt']);
        Route::patch('/update_last_spt', [PayrollTransactionController::class, 'update_last_spt']);
        Route::delete('/last_spt', [PayrollTransactionController::class, 'delete_last_spt']);
        Route::patch('/approve_last_spt', [PayrollTransactionController::class, 'approve_last_spt']);
        Route::patch('/cancel_last_spt', [PayrollTransactionController::class, 'cancel_last_spt']);
        Route::get('/employee_template_gaji', [PayrollTransactionController::class, 'get_employee_template_gaji']);
        Route::patch('/update_employee_template_gaji', [PayrollTransactionController::class, 'update_employee_template_gaji']);
        Route::get('/komponen_gaji_by_nik', [PayrollTransactionController::class, 'get_komponen_gaji_by_nik']);
        Route::patch('/update_gaji', [PayrollTransactionController::class, 'update_gaji']);
        Route::get('/employee_bpjs_kes', [PayrollTransactionController::class, 'get_employee_bpjs_kes']);
        Route::patch('/update_employee_bpjs_kes', [PayrollTransactionController::class, 'update_employee_bpjs_kes']);
        Route::get('/employee_bpjs_kes_detail', [PayrollTransactionController::class, 'get_employee_bpjs_kes_detail']);
        Route::post('/employee_bpjs_kes_detail', [PayrollTransactionController::class, 'insert_employee_bpjs_kes_detail']);
        Route::patch('/update_employee_bpjs_kes_detail', [PayrollTransactionController::class, 'update_employee_bpjs_kes_detail']);
        Route::get('/employee_bpjs_tk', [PayrollTransactionController::class, 'get_employee_bpjs_tk']);
        Route::patch('/update_employee_bpjs_tk', [PayrollTransactionController::class, 'update_employee_bpjs_tk']);
        Route::get('/export_employee_bpjs_kes', [PayrollTransactionController::class, 'export_employee_bpjs_kes']);
        Route::get('/export_employee_bpjs_tk', [PayrollTransactionController::class, 'export_employee_bpjs_tk']);
        Route::get('/export_employee_npp_bpjs_kes', [PayrollTransactionController::class, 'export_employee_npp_bpjs_kes']);
        Route::get('/export_employee_npp_bpjs_tk', [PayrollTransactionController::class, 'export_employee_npp_bpjs_tk']);
        Route::get('/employee_template_pph', [PayrollTransactionController::class, 'get_employee_template_pph']);
        Route::patch('/update_employee_template_pph', [PayrollTransactionController::class, 'update_employee_template_pph']);
        Route::get('/employee_kpp', [PayrollTransactionController::class, 'get_employee_kpp']);
        Route::patch('/update_employee_kpp', [PayrollTransactionController::class, 'update_employee_kpp']);
        Route::get('/employee_ptkp', [PayrollTransactionController::class, 'get_employee_ptkp']);
        Route::patch('/update_employee_ptkp', [PayrollTransactionController::class, 'update_employee_ptkp']);
        Route::get('/template_gaji', [PayrollController::class, 'get_template_gaji']);
        Route::post('/template_gaji_komponen', [PayrollController::class, 'get_template_gaji_komponen']);
        Route::get('/template_gaji_all_komponen', [PayrollController::class, 'get_template_gaji_all_komponen']);
        Route::get('/tipe_pinjaman', [PayrollController::class, 'get_tipe_pinjaman']);
        Route::get('/umr', [PayrollController::class, 'get_umr']);
        Route::get('/umr_by_date', [PayrollController::class, 'get_umr_by_date']);

        Route::get('/payment_type', [PayrollController::class, 'payment_type']);

        #### PAYROLL MASTER & TRANSAKSI ####

        #### PAYROLL MASTER INPUT ####
        Route::post('/biaya_jabatan', [PayrollInputController::class, 'insert_payroll_biaya_jabatan']);
        Route::put('/biaya_jabatan', [PayrollInputController::class, 'update_payroll_biaya_jabatan']);

        Route::post('/bpjs_kes', [PayrollInputController::class, 'insert_payroll_bpjs_kes']);
        Route::put('/bpjs_kes', [PayrollInputController::class, 'update_payroll_bpjs_kes']);
        Route::post('/bpjs_kes_detail_date', [PayrollInputController::class, 'insert_payroll_bpjs_kes_detail_date']);
        Route::put('/bpjs_kes_detail_date', [PayrollInputController::class, 'update_payroll_bpjs_kes_detail_date']);

        Route::post('/bpjs_kes_detail', [PayrollInputController::class, 'insert_payroll_bpjs_kes_detail']);
        Route::put('/bpjs_kes_detail', [PayrollInputController::class, 'update_payroll_bpjs_kes_detail']);

        Route::post('/bpjs_kes_formula', [PayrollInputController::class, 'insert_payroll_bpjs_kes_formula']);
        Route::put('/bpjs_kes_formula', [PayrollInputController::class, 'update_payroll_bpjs_kes_formula']);

        Route::post('/bpjs_komponen_gaji', [PayrollInputController::class, 'insert_payroll_bpjs_komponen_gaji']);
        Route::put('/bpjs_komponen_gaji', [PayrollInputController::class, 'update_payroll_bpjs_komponen_gaji']);

        Route::post('/bpjs_tk', [PayrollInputController::class, 'insert_payroll_bpjs_tk']);
        Route::put('/bpjs_tk', [PayrollInputController::class, 'update_payroll_bpjs_tk']);

        Route::post('/bpjs_tk_detail', [PayrollInputController::class, 'insert_payroll_bpjs_tk_detail']);
        Route::put('/bpjs_tk_detail', [PayrollInputController::class, 'update_payroll_bpjs_tk_detail']);

        Route::post('/bpjs_tk_detail_date', [PayrollInputController::class, 'insert_payroll_bpjs_tk_detail_date']);
        Route::put('/bpjs_tk_detail_date', [PayrollInputController::class, 'update_payroll_bpjs_tk_detail_date']);

        Route::post('/bpjs_tk_formula', [PayrollInputController::class, 'insert_payroll_bpjs_tk_formula']);
        Route::put('/bpjs_tk_formula', [PayrollInputController::class, 'update_payroll_bpjs_tk_formula']);

        Route::post('/bpjs_tk_job_level', [PayrollInputController::class, 'insert_payroll_bpjs_tk_job_level']);
        Route::put('/bpjs_tk_job_level', [PayrollInputController::class, 'update_payroll_bpjs_tk_job_level']);

        Route::post('/eliminasi_pinjaman', [PayrollInputController::class, 'insert_payroll_eliminasi_pinjaman']);
        Route::put('/eliminasi_pinjaman', [PayrollInputController::class, 'update_payroll_eliminasi_pinjaman']);

        Route::post('/grup_komponen_gaji', [PayrollInputController::class, 'insert_payroll_grup_komponen_gaji']);
        Route::put('/grup_komponen_gaji', [PayrollInputController::class, 'update_payroll_grup_komponen_gaji']);
        Route::delete('/grup_komponen_gaji', [PayrollInputController::class, 'delete_payroll_grup_komponen_gaji']);

        Route::post('/grup_tunjangan', [PayrollInputController::class, 'insert_payroll_grup_tunjangan']);
        Route::put('/grup_tunjangan', [PayrollInputController::class, 'update_payroll_grup_tunjangan']);

        Route::post('/komponen_gaji', [PayrollInputController::class, 'insert_payroll_komponen_gaji']);
        Route::put('/komponen_gaji', [PayrollInputController::class, 'update_payroll_komponen_gaji']);
        Route::delete('/komponen_gaji', [PayrollInputController::class, 'delete_payroll_komponen_gaji']);

        Route::post('/komponen_pph', [PayrollInputController::class, 'insert_payroll_komponen_pph']);
        Route::put('/komponen_pph', [PayrollInputController::class, 'update_payroll_komponen_pph']);
        Route::delete('/komponen_pph', [PayrollInputController::class, 'delete_payroll_komponen_pph']);

        Route::post('/komponen_tunjangan', [PayrollInputController::class, 'insert_payroll_komponen_tunjangan']);
        Route::put('/komponen_tunjangan', [PayrollInputController::class, 'update_payroll_komponen_tunjangan']);

        Route::post('/kpp', [PayrollInputController::class, 'insert_payroll_kpp']);
        Route::put('/kpp', [PayrollInputController::class, 'update_payroll_kpp']);
        Route::delete('/kpp', [PayrollInputController::class, 'delete_payroll_kpp']);

        Route::post('/kpp_detail', [PayrollInputController::class, 'insert_payroll_kpp_detail']);
        Route::put('/kpp_detail', [PayrollInputController::class, 'update_payroll_kpp_detail']);

        Route::post('/kriteria_gaji', [PayrollInputController::class, 'insert_payroll_kriteria_gaji']);
        Route::put('/kriteria_gaji', [PayrollInputController::class, 'update_payroll_kriteria_gaji']);

        Route::post('/kriteria_gaji_detail', [PayrollInputController::class, 'insert_payroll_kriteria_gaji_detail']);
        Route::put('/kriteria_gaji_detail', [PayrollInputController::class, 'update_payroll_kriteria_gaji_detail']);

        Route::post('/kriteria_template_gaji', [PayrollInputController::class, 'insert_payroll_kriteria_template_gaji']);
        Route::put('/kriteria_template_gaji', [PayrollInputController::class, 'update_payroll_kriteria_template_gaji']);

        Route::post('/kriteria_tunjangan', [PayrollInputController::class, 'insert_payroll_kriteria_tunjangan']);
        Route::put('/kriteria_tunjangan', [PayrollInputController::class, 'update_payroll_kriteria_tunjangan']);

        Route::post('/npp_bpjs_kes', [PayrollInputController::class, 'insert_payroll_npp_bpjs_kes']);
        Route::put('/npp_bpjs_kes', [PayrollInputController::class, 'update_payroll_npp_bpjs_kes']);
        Route::post('/npp_bpjs_kesehatan', [PayrollInputController::class, 'insert_payroll_npp_bpjs_kesehatan']);
        Route::put('/npp_bpjs_kesehatan', [PayrollInputController::class, 'update_payroll_npp_bpjs_kesehatan']);

        Route::post('/npp_bpjs_kes_detail', [PayrollInputController::class, 'insert_payroll_npp_bpjs_kes_detail']);
        Route::put('/npp_bpjs_kes_detail', [PayrollInputController::class, 'update_payroll_npp_bpjs_kes_detail']);
        Route::post('/npp_bpjs_kesehatan_detail', [PayrollInputController::class, 'insert_payroll_npp_bpjs_kesehatan_detail']);
        Route::put('/npp_bpjs_kesehatan_detail', [PayrollInputController::class, 'update_payroll_npp_bpjs_kesehatan_detail']);

        Route::post('/npp_bpjs_tk', [PayrollInputController::class, 'insert_payroll_npp_bpjs_tk']);
        Route::put('/npp_bpjs_tk', [PayrollInputController::class, 'update_payroll_npp_bpjs_tk']);

        Route::post('/npp_bpjs_tk_detail', [PayrollInputController::class, 'insert_payroll_npp_bpjs_tk_detail']);
        Route::put('/npp_bpjs_tk_detail', [PayrollInputController::class, 'update_payroll_npp_bpjs_tk_detail']);

        Route::post('/npwp_perusahaan', [PayrollInputController::class, 'insert_payroll_npwp_perusahaan']);
        Route::put('/npwp_perusahaan', [PayrollInputController::class, 'update_payroll_npwp_perusahaan']);

        Route::post('/pinjaman_komponen_gaji', [PayrollInputController::class, 'insert_payroll_pinjaman_komponen_gaji']);
        Route::put('/pinjaman_komponen_gaji', [PayrollInputController::class, 'update_payroll_pinjaman_komponen_gaji']);
        Route::post('/pelanggaran_komponen_gaji', [PayrollInputController::class, 'insert_payroll_pelanggaran_komponen_gaji']);
        Route::put('/pelanggaran_komponen_gaji', [PayrollInputController::class, 'update_payroll_pelanggaran_komponen_gaji']);
        Route::delete('/pelanggaran_komponen_gaji', [PayrollInputController::class, 'delete_payroll_pelanggaran_komponen_gaji']);

        Route::post('/pph_pajak', [PayrollInputController::class, 'insert_payroll_pph_pajak']);
        Route::put('/pph_pajak', [PayrollInputController::class, 'update_payroll_pph_pajak']);

        Route::post('/pph_pesangon', [PayrollInputController::class, 'insert_payroll_pph_pesangon']);
        Route::put('/pph_pesangon', [PayrollInputController::class, 'update_payroll_pph_pesangon']);

        Route::post('/pph_ter', [PayrollInputController::class, 'insert_payroll_pph_ter']);
        Route::put('/pph_ter', [PayrollInputController::class, 'update_payroll_pph_ter']);

        Route::post('/ptkp', [PayrollInputController::class, 'insert_payroll_ptkp']);
        Route::put('/ptkp', [PayrollInputController::class, 'update_payroll_ptkp']);

        Route::post('/template_gaji', [PayrollInputController::class, 'insert_payroll_template_gaji']);
        Route::put('/template_gaji', [PayrollInputController::class, 'update_payroll_template_gaji']);
        Route::delete('/template_gaji', [PayrollInputController::class, 'delete_payroll_template_gaji']);

        Route::post('/template_gaji_detail', [PayrollInputController::class, 'insert_payroll_template_gaji_detail']);
        Route::put('/template_gaji_detail', [PayrollInputController::class, 'update_payroll_template_gaji_detail']);

        Route::post('/template_pph', [PayrollInputController::class, 'insert_payroll_template_pph']);
        Route::put('/template_pph', [PayrollInputController::class, 'update_payroll_template_pph']);
        Route::post('/pph_template', [PayrollInputController::class, 'insert_payroll_template_pph']);
        Route::put('/pph_template', [PayrollInputController::class, 'update_payroll_template_pph']);

        Route::post('/template_pph_detail_gaji', [PayrollInputController::class, 'insert_payroll_template_pph_detail_gaji']);
        Route::put('/template_pph_detail_gaji', [PayrollInputController::class, 'update_payroll_template_pph_detail_gaji']);
        Route::post('/pph_template_detail', [PayrollInputController::class, 'insert_payroll_template_pph_detail_gaji']);
        Route::put('/pph_template_detail', [PayrollInputController::class, 'update_payroll_template_pph_detail_gaji']);

        Route::post('/template_pph_detail_kriteria', [PayrollInputController::class, 'insert_payroll_template_pph_detail_kriteria']);
        Route::put('/template_pph_detail_kriteria', [PayrollInputController::class, 'update_payroll_template_pph_detail_kriteria']);

        Route::post('/tipe_pinjaman', [PayrollInputController::class, 'insert_payroll_tipe_pinjaman']);
        Route::put('/tipe_pinjaman', [PayrollInputController::class, 'update_payroll_tipe_pinjaman']);
        Route::delete('/tipe_pinjaman', [PayrollInputController::class, 'delete_payroll_tipe_pinjaman']);

        Route::post('/tunjangan', [PayrollInputController::class, 'insert_payroll_tunjangan']);
        Route::put('/tunjangan', [PayrollInputController::class, 'update_payroll_tunjangan']);

        Route::post('/tunjangan_prestasi', [PayrollInputController::class, 'insert_payroll_tunjangan_prestasi']);
        Route::put('/tunjangan_prestasi', [PayrollInputController::class, 'update_payroll_tunjangan_prestasi']);

        Route::post('/umr', [PayrollInputController::class, 'insert_payroll_umr']);
        Route::put('/umr', [PayrollInputController::class, 'update_payroll_umr']);
        #### PAYROLL MASTER INPUT ####

        #### NEW EMPLOYEE ####
        Route::get('/new_employee', [EmployeeController::class, 'get_new_employee']);
        Route::get('/new_employee_nik_check', [EmployeeController::class, 'new_employee_nik_check']);
        Route::get('/new_employee/{id}', [EmployeeController::class, 'get_new_employee_by_id']);

        Route::get('/new_employee_template', [EmployeeController::class, 'new_employee_template']);
        Route::post('/new_employee', [EmployeeController::class, 'new_employee']);
        Route::delete('/new_employee', [EmployeeController::class, 'delete_new_employee']);
        Route::post('/new_employee_return', [EmployeeController::class, 'new_employee_return']);
        Route::post('/new_employee_form', [EmployeeController::class, 'new_employee_form']);
        Route::put('/new_employee_form', [EmployeeController::class, 'update_new_employee_form']);
        Route::post('/new_employee_form_validation_stage_1', [EmployeeController::class, 'new_employee_form_validation_stage_1']);
        Route::post('/new_employee_form_validation_stage_2', [EmployeeController::class, 'new_employee_form_validation_stage_2']);
        Route::post('/new_employee_form_validation_stage_3', [EmployeeController::class, 'new_employee_form_validation_stage_3']);

        Route::patch('/approve_employee', [EmployeeController::class, 'approve_employee']);
        Route::post('/unposting_employee', [EmployeeController::class, 'unposting_employee']);
        Route::patch('/cancel_employee', [EmployeeController::class, 'cancel_employee']);
        #### NEW EMPLOYEE ####

        #### EMPLOYEE WORKFORCE ####
        Route::get('/employee_workforce', [EmployeeController::class, 'employee_workforce']);
        Route::get('/employee_workforce_pcn/{nik}/{id}', [EmployeeController::class, 'user_pcn_detail']);
        #### EMPLOYEE WORKFORCE ####

        #### VIOLATION ####

        Route::get('/violation_template', [EmployeeController::class, 'violation_template']);
        Route::post('/violation_return', [EmployeeController::class, 'violation_return']);
        Route::post('/save_violation', [EmployeeController::class, 'save_violation']);
        Route::post('/save_violation_form', [EmployeeController::class, 'save_violation_form']);
        Route::get('/violation', [EmployeeController::class, 'get_violation']);
        Route::get('/violation_end_date', [EmployeeController::class, 'get_violation_end_date']);
        Route::get('/violation_pelanggaran', [EmployeeController::class, 'get_violation_pelanggaran']);

        Route::post('/approve_violation', [EmployeeController::class, 'approve_violation']);
        Route::post('/unposting_violation', [EmployeeController::class, 'unposting_violation']);
        Route::post('/reject_violation', [EmployeeController::class, 'reject_violation']);
        Route::patch('/cancel_violation', [EmployeeController::class, 'cancel_violation']);
        Route::put('/update_violation', [EmployeeController::class, 'update_violation']);
        Route::delete('/delete_violation', [EmployeeController::class, 'delete_violation']);

        #### VIOLATION ####

        #### TERMINATION ####

        Route::get('/termination_template', [EmployeeController::class, 'termination_template']);
        Route::post('/termination', [EmployeeController::class, 'termination']);
        Route::get('/termination_open', [EmployeeController::class, 'get_termination_open']);
        Route::get('/termination_history', [EmployeeController::class, 'get_termination_history']);
        Route::post('/save_termination', [EmployeeController::class, 'save_termination']);
        Route::post('/reject_termination', [EmployeeController::class, 'reject_termination']);
        Route::post('/export_bpjs_tk_na', [EmployeeController::class, 'export_bpjs_tk_na']);
        Route::post('/export_bpjs_tk_lanjutan', [EmployeeController::class, 'export_bpjs_tk_lanjutan']);
        Route::post('/export_bpjs_tk_baru', [EmployeeController::class, 'export_bpjs_tk_baru']);
        Route::post('/approve_termination', [EmployeeController::class, 'approve_termination']);
        Route::post('/unposting_termination', [EmployeeController::class, 'unposting_termination']);
        Route::patch('/cancel_termination', [EmployeeController::class, 'cancel_termination']);
        Route::put('/update_termination', [EmployeeController::class, 'update_termination']);
        Route::delete('/delete_termination', [EmployeeController::class, 'delete_termination']);
        Route::post('/save_termination_form', [EmployeeController::class, 'save_termination_form']);

        #### TERMINATION ####

        #### PCN ####

        Route::get('/pcn_template', [EmployeeController::class, 'pcn_template']);
        Route::post('/pcn_return', [EmployeeController::class, 'pcn_return']);
        Route::get('/pcn_open', [EmployeeController::class, 'pcn_open']);
        Route::get('/pcn_history', [EmployeeController::class, 'pcn_history']);
        Route::post('/save_pcn', [EmployeeController::class, 'save_pcn']);
        Route::post('/save_pcn_form', [EmployeeController::class, 'save_pcn_form']);
        Route::put('/update_pcn', [EmployeeController::class, 'update_pcn']);
        Route::delete('/delete_pcn', [EmployeeController::class, 'delete_pcn']);
        Route::post('/cancel_pcn', [EmployeeController::class, 'cancel_pcn']);
        Route::post('/approve_pcn', [EmployeeController::class, 'approve_pcn']);
        Route::post('/unposting_pcn', [EmployeeController::class, 'unposting_pcn']);
        Route::get('/user_profile_by_nik/{nik}', [EmployeeController::class, 'user_profile_by_nik']);
        Route::put('/update_personal_data', [EmployeeController::class, 'update_personal_data']);
        Route::put('/update_contact_information', [EmployeeController::class, 'update_contact_information']);
        Route::put('/update_family', [EmployeeController::class, 'update_family']);
        Route::put('/update_identity_information', [EmployeeController::class, 'update_identity_information']);
        Route::put('/update_emergency_contact', [EmployeeController::class, 'update_emergency_contact']);
        Route::post('/add_family', [EmployeeController::class, 'add_family']);
        Route::post('/add_identity_information', [EmployeeController::class, 'add_identity_information']);
        Route::post('/add_emergency_contact', [EmployeeController::class, 'add_emergency_contact']);
        Route::delete('/delete_emergency_contact', [EmployeeController::class, 'delete_emergency_contact']);
        Route::post('/add_job_experience', [EmployeeController::class, 'add_job_experience']);
        Route::put('/update_job_experience', [EmployeeController::class, 'update_job_experience']);
        Route::delete('/delete_job_experience', [EmployeeController::class, 'delete_job_experience']);
        Route::post('/add_trn_pendidikan', [EmployeeController::class, 'add_trn_pendidikan']);
        Route::get('/user_employee_data/{nik}', [EmployeeController::class, 'user_employee_data']);
        Route::get('/job_history_detail/{nik}', [EmployeeController::class, 'job_history_detail']);
        Route::get('/user_compensation/{nik}', [EmployeeController::class, 'user_compensation']);
        Route::get('/poh_by_nik/{nik}', [EmployeeController::class, 'poh_by_nik']);
        Route::put('/update_poh', [EmployeeController::class, 'update_poh']);
        Route::delete('/delete_poh', [EmployeeController::class, 'delete_poh']);

        #### PCN ####

        #### LOAN ####

        Route::get('/loan_template', [PayrollController::class, 'loan_template']);
        Route::post('/save_loan', [PayrollController::class, 'save_loan']);
        Route::post('/save_loan_form', [PayrollController::class, 'save_loan_form']);
        Route::get('/loan_header', [PayrollController::class, 'get_loan']);
        Route::get('/loan_sub_header', [PayrollController::class, 'get_loan_sub_header']);
        Route::post('/eliminate_loan', [PayrollController::class, 'eliminate_loan']);
        Route::post('/approve_loan', [PayrollController::class, 'approve_loan']);
        Route::post('/reject_loan', [PayrollController::class, 'reject_loan']);
        Route::post('/unapprove_loan', [PayrollController::class, 'unapprove_loan']);
        Route::patch('/cancel_loan', [PayrollController::class, 'cancel_loan']);
        Route::put('/update_loan', [PayrollController::class, 'update_loan']);
        Route::delete('/delete_loan', [PayrollController::class, 'delete_loan']);

        #### LOAN ####

        #### ITEM BY SCHEDULE ####
        Route::get('/trn_jadwal_gaji', [PayrollController::class, 'get_jadwal_gaji']);
        Route::get('/trn_jadwal_gaji_open', [PayrollController::class, 'get_jadwal_gaji_open']);
        Route::get('/trn_jadwal_gaji_history', [PayrollController::class, 'get_jadwal_gaji_history']);
        Route::get('/jadwal_gaji_template', [PayrollController::class, 'jadwal_gaji_template']);
        Route::post('/save_jadwal_gaji', [PayrollController::class, 'save_jadwal_gaji']);
        Route::post('/save_jadwal_gaji_form', [PayrollController::class, 'save_jadwal_gaji_form']);
        Route::post('/eliminate_jadwal_gaji', [PayrollController::class, 'eliminate_jadwal_gaji']);
        Route::delete('/delete_jadwal_gaji', [PayrollController::class, 'delete_jadwal_gaji']);
        Route::post('/approve_jadwal_gaji', [PayrollController::class, 'approve_jadwal_gaji']);
        Route::post('/reject_jadwal_gaji', [PayrollController::class, 'reject_jadwal_gaji']);

        #### ITEM BY SCHEDULE ####

        #### PENYESUAIAN GAJI ####

        Route::get('/penyesuaian_gaji_template', [PayrollController::class, 'penyesuaian_gaji_template']);
        Route::post('/save_penyesuaian_gaji', [PayrollController::class, 'save_penyesuaian_gaji']);
        Route::post('/save_penyesuaian_gaji_form', [PayrollController::class, 'save_penyesuaian_gaji_form']);
        Route::get('/penyesuaian_gaji', [PayrollController::class, 'get_penyesuaian_gaji']);
        Route::get('/penyesuaian_gaji_komponen', [PayrollController::class, 'get_penyesuaian_gaji_komponen']);
        Route::put('/penyesuaian_gaji', [PayrollController::class, 'update_penyesuaian_gaji']);
        Route::delete('/penyesuaian_gaji', [PayrollController::class, 'delete_penyesuaian_gaji']);

        #### PENYESUAIAN GAJI ####

        #### PPH-21 & PAYROLL ####

        Route::post('/generate_gaji', [PayrollController::class, 'generate_gaji']);
        Route::post('/ungenerate_gaji', [PayrollController::class, 'ungenerate_gaji']);
        Route::post('/posting_gaji', [PayrollController::class, 'posting_gaji']);
        Route::post('/generate_pph21_final', [PayrollController::class, 'generate_pph21_final']);
        Route::post('/pph_21_final', [PayrollController::class, 'pph_21_final']);
        Route::post('/save_pph_21_final', [PayrollController::class, 'save_pph_21_final']);
        Route::get('/pph_21_final', [PayrollController::class, 'get_pph_21_final']);
        Route::post('/pph_income_master_non_staff_return', [PayrollController::class, 'pph_income_master_non_staff_return']);
        Route::post('/pph_income_master_non_staff', [PayrollController::class, 'pph_income_master_non_staff']);
        Route::get('/pph_income_master_non_staff', [PayrollController::class, 'get_pph_income_master_non_staff']);
        Route::post('/approved_pph_income_master_non_staff', [PayrollController::class, 'approved_pph_income_master_non_staff']);
        Route::post('/cancel_pph_income_master_non_staff', [PayrollController::class, 'cancel_pph_income_master_non_staff']);
        Route::post('/unposting_gaji', [PayrollController::class, 'unposting_gaji']);
        Route::post('/payment_gaji', [PayrollController::class, 'payment_gaji']);
        Route::post('/unposting_payment_gaji', [PayrollController::class, 'unposting_payment_gaji']);

        Route::post('/posting_bonus_thr', [PayrollController::class, 'posting_bonus_thr']);
        Route::post('/unposting_bonus_thr', [PayrollController::class, 'unposting_bonus_thr']);
        Route::post('/payment_bonus_thr', [PayrollController::class, 'payment_bonus_thr']);

        Route::get('/bonus_thr', [PayrollController::class, 'trn_tunjangan']);
        Route::get('/bonus_thr_detail', [PayrollController::class, 'trn_tunjangan_detail']);
        Route::get('/generate_bonus_thr', [PayrollController::class, 'generate_bonus_thr']);
        Route::post('/save_bonus_thr', [PayrollController::class, 'save_bonus_thr']);
        Route::post('/ungenerate_bonus_thr', [PayrollController::class, 'ungenerate_bonus_thr']);

        Route::get('/trn_gaji_final', [PayrollController::class, 'trn_gaji_final']);
        Route::get('/trn_gaji_final_detail', [PayrollController::class, 'trn_gaji_final_detail']);
        Route::post('/save_gaji', [PayrollController::class, 'save_gaji_final']);

        Route::get('/perusahaan_generate_gaji_final', [PayrollController::class, 'perusahaan_generate_gaji_final']);
        Route::get('/perusahaan_posting_gaji_final', [PayrollController::class, 'perusahaan_posting_gaji_final']);

        #### PPH-21 & PAYROLL ####

        #### UPDATE SALARY ####

        ## ini update individual gaji
        Route::get('/update_salary_template', [EmployeeController::class, 'update_salary_template']);
        Route::post('/update_salary_return', [EmployeeController::class, 'update_salary_return']);
        Route::post('/update_salary_return_form', [EmployeeController::class, 'update_salary_return_form']);
        Route::post('/save_update_salary', [EmployeeController::class, 'save_update_salary']);
        Route::post('/save_update_salary_form', [EmployeeController::class, 'save_update_salary_form']);
        Route::post('/approve_update_salary', [EmployeeController::class, 'approve_update_salary']);
        Route::post('/unapprove_update_salary', [EmployeeController::class, 'unapprove_update_salary']);
        Route::put('/edit_update_salary', [EmployeeController::class, 'edit_update_salary']);
        Route::delete('/delete_update_salary', [EmployeeController::class, 'delete_update_salary']);

        Route::get('/current_salary_by_nik', [PayrollTransactionController::class, 'get_current_salary_by_nik']);

        #### UPDATE SALARY ####

        #### EMPLOYEE CARD ####

        Route::get('/employee_card', [EmployeeController::class, 'employee_card']);
        Route::get('/personal_data', [EmployeeController::class, 'personal_data']);
        Route::get('/personal_current_salary', [EmployeeController::class, 'personal_current_salary']);

        #### EMPLOYEE CARD ####

        #### CUTOFF PAYROLL ####

        Route::get('/cutoff_check', [PayrollController::class, 'cutoff_check']);
        Route::post('/save_cutoff', [PayrollController::class, 'save_cutoff']);

        #### CUTOFF PAYROLL ####

        #### REPORT ####

        Route::get('/report_gaji_final', [ReportController::class, 'report_gaji_final']);
        Route::get('/report_gaji_final_return', [ReportController::class, 'report_gaji_final_return']);
        Route::get('/bonus_thr_analysis', [ReportController::class, 'bonus_thr_analysis']);
        Route::get('/report_payment', [ReportController::class, 'report_payment']);
        Route::get('/report_ter', [ReportController::class, 'report_ter']);
        Route::get('/report_final', [ReportController::class, 'report_final']);
        Route::get('/report_final_by_kpp', [ReportController::class, 'report_final_by_kpp']);
        Route::post('/get_report_tree', [ReportController::class, 'get_report_tree']);
        Route::post('/report_preview', [ReportController::class, 'report_preview']);
        Route::get('/get_template_report', [ReportController::class, 'get_template_report']);
        Route::get('/get_template_report_detail', [ReportController::class, 'get_template_report_detail']);
        Route::post('/insert_template_report', [ReportController::class, 'insert_template_report']);
        Route::post('/update_template_report', [ReportController::class, 'update_template_report']);
        Route::post('/delete_template_report', [ReportController::class, 'delete_template_report']);
        Route::post('/save_template_report_sql', [ReportController::class, 'save_template_report_sql']);

        #### REPORT ####

        #### PDC REPORT ####

        Route::get('/get_pdc_report_catalog', [PdcReportController::class, 'get_pdc_report_catalog']);
        Route::post('/pdc_report_preview', [PdcReportController::class, 'pdc_report_preview']);
        Route::get('/get_template_pdc_report', [PdcReportController::class, 'get_template_pdc_report']);
        Route::get('/get_template_pdc_report_detail', [PdcReportController::class, 'get_template_pdc_report_detail']);
        Route::post('/insert_template_pdc_report', [PdcReportController::class, 'insert_template_pdc_report']);
        Route::post('/update_template_pdc_report', [PdcReportController::class, 'update_template_pdc_report']);
        Route::post('/delete_template_pdc_report', [PdcReportController::class, 'delete_template_pdc_report']);

        #### PDC REPORT ####

        #### STRUKTUR ORGANISASI ####
        Route::get('/struktur_organisasi', [SOController::class, 'struktur_organisasi']);
        Route::get('/list_department', [SOController::class, 'list_department']);
        Route::patch('/so_history/{id}', [SOController::class, 'so_history']);

        Route::post('/change_request', [SOController::class, 'change_request']);
        Route::post('/submit_draft/{id}', [SOController::class, 'submit_draft']);
        Route::get('/approval_list', [SOController::class, 'approval_list']);
        Route::get('/so_jabatan', [SOController::class, 'so_jabatan']);
        Route::post('/approved_so/{id}', [SOController::class, 'approved_so']);
        Route::post('/rejected_so/{id}', [SOController::class, 'rejected_so']);

        Route::post('/create_people', [SOController::class, 'create_people']);
        Route::patch('/remove_people', [SOController::class, 'remove_people']);
        #### STRUKTUR ORGANISASI ####

        #### IDP ####

        Route::get('/kompetensi_mentoring', [IdpController::class, 'get_kompetensi_mentoring']);
        Route::get('/developmentType', [IdpController::class, 'get_development_type']);
        Route::get('/searchEmployee', [IdpController::class, 'search_employee']);

        Route::get('/idp', [IdpController::class, 'get_idp']);
        Route::get('/idp/{id}', [IdpController::class, 'get_idp_by_id']);
        Route::post('/idp', [IdpController::class, 'insert_idp']);
        Route::put('/idp/{id}', [IdpController::class, 'update_idp']);
        Route::put('/cancel_idp/{id}', [IdpController::class, 'cancel_idp']);
        Route::put('/upload_file_idp/{id}', [IdpController::class, 'upload_file_idp']);
        Route::get('/idp_file/{id}', [IdpController::class, 'idp_file']);

        Route::get('/idp_report', [IdpController::class, 'get_idp_report']);
        Route::get('/idp_report_expired', [IdpController::class, 'get_idp_report_expired']);
        Route::get('/idp_all', [IdpController::class, 'get_idp_all']);

        #### IDP ####

        #### TALENT DEVELOPMENT (talent_development.trn_talent_development*, not the IDP) ####
        Route::get('/talent_development', [TalentDevelopmentController::class, 'index']);
        Route::get('/talent_development/{id}', [TalentDevelopmentController::class, 'show']);
        Route::get('/talent_development_file/{id}', [TalentDevelopmentController::class, 'file']);
        Route::post('/talent_development', [TalentDevelopmentController::class, 'store']);
        Route::put('/talent_development/{id}', [TalentDevelopmentController::class, 'update']);
        Route::put('/cancel_talent_development/{id}', [TalentDevelopmentController::class, 'cancel']);
        #### PEOPLE DEVELOPMENT REVIEW (talent_development.trn_pdr, trn_pdr_detail) ####
        Route::get('/pdr_kompetensi', [PdrController::class, 'kompetensi']);
        Route::get('/pdr', [PdrController::class, 'index']);
        Route::get('/pdr/{id}', [PdrController::class, 'show']);
        Route::post('/pdr', [PdrController::class, 'store']);
        Route::put('/pdr/{id}', [PdrController::class, 'update']);
        Route::delete('/pdr/{id}', [PdrController::class, 'destroy']);
        #### TALENT DEVELOPMENT ####

        // New web-hris: one route file per screen group (routes/web-hris/<group>.php), access keys in config/access_routes/<group>.php
        foreach (glob(__DIR__ . '/web-hris/*.php') ?: [] as $file) {
            require $file;
        }
    });
});

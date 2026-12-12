<?php

use App\Http\Controllers\ESSTransaksiController;
use App\Models\TrnGajiFinalDetailModel;
use App\Models\TrnGajiFinalModel;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

## Medical balances of [tahun] (default the current year) from the medical templates, same as the HR button generate_medical
## Run by the scheduler at 00:00 on 1 January (Asia/Jakarta). Balances get created_by null (foreign key to mst_biodata), the log says SYSTEM
Artisan::command('medical:generate {tahun?}', function ($tahun = null) {
    $tahun = $tahun ?? Carbon::now()->year;
    if (!preg_match('/^\d{4}$/', (string)$tahun)) {
        $this->error('Tahun is invalid!');
        return 1;
    }

    $hasil = app(ESSTransaksiController::class)->proses_generate_medical((int)$tahun, null, 'cron');
    if (!$hasil['berhasil']) {
        $this->error($hasil['message']);
        return 1;
    }

    $res = $hasil['res'];
    $this->info('Medical ' . $tahun . ': ' . $res['generated'] . ' generated, ' . $res['skipped_existing'] . ' already existed, '
        . count($res['skipped_invalid']) . ' skipped, ' . count($res['no_template']) . ' employees without template (log ' . $res['id_log_generate_medical'] . ')');
    return 0;
})->purpose('Generate medical balances from the medical templates');

## Leave quotas of [tahun] (default the current year), same as the HR button generate_cuti
## Run by the scheduler at 00:00 on 1 January (Asia/Jakarta). Quotas get created_by null (foreign key to mst_biodata)
Artisan::command('cuti:generate {tahun?}', function ($tahun = null) {
    $tahun = $tahun ?? Carbon::now()->year;
    if (!preg_match('/^\d{4}$/', (string)$tahun)) {
        $this->error('Tahun is invalid!');
        return 1;
    }

    $hasil = app(ESSTransaksiController::class)->proses_generate_cuti((int)$tahun, null);
    if (!$hasil['berhasil']) {
        $this->error($hasil['message']);
        return 1;
    }

    $res = $hasil['res'];
    $this->info('Cuti ' . $tahun . ': ' . $res['generated'] . ' generated, ' . $res['skipped_existing'] . ' already existed, ' . count($res['skipped_invalid']) . ' skipped');
    return 0;
})->purpose('Generate leave quotas');

## Reminds OM of approved trips leaving within [days] (default 3) that still need booking; the claimer gets it when the trip is claimed
Artisan::command('dinas:remind-unbooked {days=3}', function ($days) {
    if (!preg_match('/^\d{1,3}$/', (string)$days)) {
        $this->error('Days is invalid!');
        return 1;
    }

    $this->info(app(\App\Services\DinasNotificationService::class)->remind_unbooked((int)$days) . ' reminders sent');
    return 0;
})->purpose('Remind Office Management of unbooked trips that leave soon');

## One-time cleanup of generated salary rows that were saved twice for the same NIK and month (old save_gaji bug).
## Keeps the posted or paid copy; with none, the newest (MAX id); with more than one posted or paid copy the group is skipped for a manual fix.
## Without --dry-run it deletes in ONE transaction, detail rows (id_trn_gaji) first. Run with --dry-run first and have the list approved
Artisan::command('gaji:clean-duplicates {--dry-run}', function () {
    $dry_run = (bool)$this->option('dry-run');

    $groups = TrnGajiFinalModel::selectRaw("nik, DATE_FORMAT(tanggal_periode, '%Y-%m') AS periode")
        ->groupBy('nik', 'periode')->havingRaw('COUNT(*) > 1')
        ->orderBy('periode')->orderBy('nik')->get();

    $delete_ids = [];
    $skipped = 0;
    foreach ($groups as $group) {
        $rows = TrnGajiFinalModel::with('detail')
            ->where('nik', $group->nik)->whereRaw("DATE_FORMAT(tanggal_periode, '%Y-%m') = ?", [$group->periode])
            ->orderBy('id')->get();

        $protected = $rows->filter(function ($row) {
            return isset($row->tanggal_posting) || $row->detail->whereNotNull('tanggal_bayar')->count() > 0;
        });

        if ($protected->count() > 1) {
            $skipped++;
            $this->warn($group->nik . ' ' . $group->periode . ': SKIPPED, more than one posted or paid copy (ids ' . $protected->pluck('id')->implode(', ') . '), fix by hand');
            continue;
        }

        $keep = $protected->count() === 1 ? $protected->first() : $rows->sortByDesc('id')->first();
        $delete = $rows->where('id', '!=', $keep->id)->pluck('id')->all();
        $delete_ids = array_merge($delete_ids, $delete);
        $this->line($group->nik . ' ' . $group->periode . ': keep ' . $keep->id . ($protected->count() === 1 ? ' (posted or paid)' : ' (newest)') . ', delete ' . implode(', ', $delete));
    }

    $this->info(count($groups) . ' duplicate groups, ' . count($delete_ids) . ' rows to delete, ' . $skipped . ' groups skipped');
    if ($dry_run || count($delete_ids) === 0) {
        $this->info($dry_run ? 'Dry run, nothing deleted' : 'Nothing to delete');
        return 0;
    }

    try {
        DB::beginTransaction();
        TrnGajiFinalDetailModel::whereIn('id_trn_gaji', $delete_ids)->delete();
        TrnGajiFinalModel::whereIn('id', $delete_ids)->delete();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();
        $this->error('Cleanup failed, nothing deleted: ' . $e->getMessage());
        return 1;
    }

    $this->info(count($delete_ids) . ' rows deleted');
    return 0;
})->purpose('Delete duplicate generated salary rows (use --dry-run first)');

## The server needs one cron line: * * * * * cd /path/to/api-hris && php artisan schedule:run >> /dev/null 2>&1
## withoutOverlapping stops a second scheduled run; the HR buttons are guarded by the medical lock (lock_key) and the cuti unique key
Schedule::command('medical:generate')->yearlyOn(1, 1, '00:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('dinas:remind-unbooked')->dailyAt('08:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('cuti:generate')->yearlyOn(1, 1, '00:00')->timezone('Asia/Jakarta')->withoutOverlapping();
## PCNs posted before their effective date change the employee on that date (the user, 12-12-2026)
Schedule::command('hris:pcn-apply-due')->dailyAt('00:05')->timezone('Asia/Jakarta')->withoutOverlapping();

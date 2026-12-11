<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasNewModel.php

namespace App\Models;

use App\Models\Compat\BiodataModel;
use App\Models\Compat\KotaModel;
use App\Models\Compat\PerusahaanModel;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

// New dinas header (docs/superpowers/specs/2026-10-31-dinas-flow-baru-design.md). The old trn_dinas is not touched.
class TrnDinasNewModel extends ParentModel
{
    const STATUS_PENDING_SUPERIOR = 'Pending Superior';

    const STATUS_PENDING_OM = 'Pending OM';

    const STATUS_APPROVED = 'Approved';

    const STATUS_FINISHED = 'Finished';

    const STATUS_REJECTED = 'Rejected';

    const STATUS_CANCELED = 'Canceled';

    protected $connection = 'ess_transaction';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $casts = [
        'revision' => 'integer',
        'end_date_estimated' => 'integer',
        'employee_travels' => 'integer',
        'candidate_travels' => 'integer',
    ];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn.'trn_dinas_new';
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'nik', 'nik');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'created_by', 'nik');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'approver_nik', 'nik');
    }

    public function approved_by_biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'approved_by', 'nik');
    }

    public function approved_final_by_biodata(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'approved_final_by', 'nik');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'rejected_by', 'nik');
    }

    public function canceler(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'canceled_by', 'nik');
    }

    public function finisher(): BelongsTo
    {
        return $this->belongsTo(BiodataModel::class, 'finished_by', 'nik');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(ActivityModel::class, 'kode_activity', 'kode');
    }

    public function trip_type(): BelongsTo
    {
        return $this->belongsTo(MstDinasTripTypeModel::class, 'kode_trip_type', 'kode');
    }

    public function route_type(): BelongsTo
    {
        return $this->belongsTo(MstDinasRouteTypeModel::class, 'kode_route_type', 'kode');
    }

    public function request_type(): BelongsTo
    {
        return $this->belongsTo(MstDinasRequestTypeModel::class, 'kode_request_type', 'kode');
    }

    public function perusahaan(): BelongsTo
    {
        return $this->belongsTo(PerusahaanModel::class, 'kode_perusahaan', 'kode');
    }

    public function origin_kota(): BelongsTo
    {
        return $this->belongsTo(KotaModel::class, 'origin_city', 'kode');
    }

    public function passengers(): HasMany
    {
        return $this->hasMany(TrnDinasPassengerModel::class, 'id_dinas', 'id');
    }

    public function employee_passenger(): HasOne
    {
        return $this->hasOne(TrnDinasPassengerModel::class, 'id_dinas', 'id')->where('passenger_type', 'employee');
    }

    public function destinations(): HasMany
    {
        return $this->hasMany(TrnDinasDestinationModel::class, 'id_dinas', 'id')->orderBy('seq');
    }

    public function transports(): HasManyThrough
    {
        return $this->hasManyThrough(TrnDinasTransportModel::class, TrnDinasDestinationModel::class, 'id_dinas', 'id_destination', 'id', 'id')
            ->whereNull((new TrnDinasDestinationModel())->getTable().'.canceled_at');
    }

    public function hotels(): HasManyThrough
    {
        return $this->hasManyThrough(TrnDinasHotelModel::class, TrnDinasDestinationModel::class, 'id_dinas', 'id_destination', 'id', 'id')
            ->whereNull((new TrnDinasDestinationModel())->getTable().'.canceled_at');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(TrnDinasChangeLogModel::class, 'id_dinas', 'id');
    }

    public function reschedule_requests(): HasMany
    {
        return $this->hasMany(TrnDinasRescheduleRequestModel::class, 'id_dinas', 'id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(TrnDinasNewApprovalModel::class, 'id_dinas', 'id')->orderBy('id');
    }

    public function pending_cancellation(): HasOne
    {
        return $this->hasOne(TrnDinasCancellationModel::class, 'pending_id_dinas', 'id');
    }

    public function latest_cancellation(): HasOne
    {
        return $this->hasOne(TrnDinasCancellationModel::class, 'id_dinas', 'id')->latestOfMany();
    }

    // Not rejected and not canceled.
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('rejected_at')->whereNull('canceled_at');
    }

    // Current revision approved by OM (booking allowed).
    public function scopeApprovedFinal(Builder $query): Builder
    {
        return $query->active()->whereNotNull('approved_final_at');
    }

    // Approved by OM in some revision (rule F2), also while waiting for re-approval.
    public function scopeEverApprovedFinal(Builder $query): Builder
    {
        return $query->whereHas('approvals', function (Builder $q): void {
            $q->whereIn('step', ['superior', 'om'])->where('action', 'approved');
        });
    }

    // SQL twin of is_finished (rule F3), for trips ever approved by OM: finished_at, or the last non-canceled leg is back at
    // origin_city (round trip: its return_date) before today.
    public function scopeFinished(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNotNull('finished_at')->orWhere(fn ($q) => $q->everApprovedFinal()->whereRaw($this->route_done_sql(), $this->route_done_bindings())));
    }

    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereNull('finished_at')->whereRaw('NOT '.$this->route_done_sql(), $this->route_done_bindings());
    }

    // Same values as the status accessor.
    public function scopeWhereStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            self::STATUS_CANCELED => $query->whereNotNull('canceled_at'),
            self::STATUS_REJECTED => $query->whereNull('canceled_at')->whereNotNull('rejected_at'),
            self::STATUS_FINISHED => $query->active()->where(fn ($q) => $q->whereNotNull('finished_at')
                ->orWhere(fn ($q) => $q->whereNotNull('approved_final_at')->whereRaw($this->route_done_sql(), $this->route_done_bindings()))),
            self::STATUS_APPROVED => $query->active()->whereNotNull('approved_final_at')->unfinished(),
            self::STATUS_PENDING_OM => $query->active()->whereNull('finished_at')->whereNotNull('approved_at')->whereNull('approved_final_at'),
            self::STATUS_PENDING_SUPERIOR => $query->active()->whereNull('finished_at')->whereNull('approved_at'),
            default => $query->whereRaw('1 = 0'),
        };
    }

    private function route_done_sql(): string
    {
        $trip = $this->getTable();
        $leg = (new TrnDinasDestinationModel())->getTable();
        $route = (new MstDinasRouteTypeModel())->getTable();

        return "EXISTS (SELECT 1 FROM $leg dd WHERE dd.id_dinas = $trip.id AND dd.canceled_at IS NULL"
            ." AND dd.seq = (SELECT MAX(d2.seq) FROM $leg d2 WHERE d2.id_dinas = $trip.id AND d2.canceled_at IS NULL)"
            ." AND IF((SELECT rt.is_round_trip FROM $route rt WHERE rt.kode = $trip.kode_route_type) = 1,"
            ." dd.return_date < ?, dd.destination_city = $trip.origin_city AND dd.departure_date < ?))";
    }

    private function route_done_bindings(): array
    {
        $today = Carbon::today()->format('Y-m-d');

        return [$today, $today];
    }

    public function getEverApprovedFinalAttribute(): bool
    {
        return $this->approvals->contains(fn (mixed $a): bool => in_array($a->step, ['superior', 'om'], true) && $a->action === 'approved');
    }

    // Last day that counts as business trip in attendance: the earlier of the estimated end date and the actual return date
    // (a late return leaves the days after the estimate absent).
    public function getAttendanceEndAttribute(): string
    {
        $end = Carbon::parse($this->end_date)->format('Y-m-d');
        $actual = $this->actual_return_date ? Carbon::parse($this->actual_return_date)->format('Y-m-d') : $end;

        return min($end, $actual);
    }

    // How many days after the estimated end date the traveller came back; 0 when on time, early or not finished.
    public function getLateReturnDaysAttribute(): int
    {
        if (! $this->actual_return_date) {
            return 0;
        }

        return max(0, (int) Carbon::parse($this->end_date)->startOfDay()->diffInDays(Carbon::parse($this->actual_return_date)->startOfDay(), false));
    }

    // Rule F3: manual finish, or the route is back at origin_city and that end date has passed.
    public function getIsFinishedAttribute(): bool
    {
        if ($this->finished_at) {
            return true;
        }
        if ($this->rejected_at || $this->canceled_at || ! $this->ever_approved_final) {
            return false;
        }

        $last = $this->destinations->whereNull('canceled_at')->sortBy('seq')->last();
        if (! $last) {
            return false;
        }

        $today = Carbon::today()->format('Y-m-d');
        if ($this->route_type && $this->route_type->is_round_trip) {
            return $last->return_date !== null && $last->return_date < $today;
        }

        return $last->destination_city === $this->origin_city && $last->departure_date < $today;
    }

    public function getStatusAttribute(): string
    {
        if ($this->canceled_at) {
            return self::STATUS_CANCELED;
        }
        if ($this->rejected_at) {
            return self::STATUS_REJECTED;
        }
        if ($this->finished_at || ($this->approved_final_at && $this->is_finished)) {
            return self::STATUS_FINISHED;
        }
        if ($this->approved_final_at) {
            return self::STATUS_APPROVED;
        }
        if ($this->approved_at) {
            return self::STATUS_PENDING_OM;
        }

        return self::STATUS_PENDING_SUPERIOR;
    }
}

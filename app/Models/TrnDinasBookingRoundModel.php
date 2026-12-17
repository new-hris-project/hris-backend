<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasBookingRoundModel.php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TrnDinasBookingRoundModel extends ParentModel
{
    protected $connection = 'ess_transaction';

    protected $casts = ['round_no' => 'integer', 'offer_version' => 'integer', 'no_gl_urut' => 'integer'];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn.'trn_dinas_booking_round';
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(TrnDinasNewModel::class, 'id_dinas', 'id');
    }

    public function transport(): BelongsTo
    {
        return $this->belongsTo(TrnDinasTransportModel::class, 'id_transport', 'id');
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(TrnDinasHotelModel::class, 'id_hotel', 'id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TrnDinasBookingEventModel::class, 'id_round', 'id');
    }

    public function reschedules(): HasMany
    {
        return $this->hasMany(TrnDinasRescheduleRequestModel::class, 'id_round', 'id');
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(TrnDinasBookingCancellationModel::class, 'id_round', 'id');
    }

    public function completed_cancellation(): HasOne
    {
        return $this->hasOne(TrnDinasBookingCancellationModel::class, 'id_round', 'id')->where('status', 'completed')->latestOfMany();
    }

    /** The last supplier cancellation (refund) asked for this booking, whatever its status. */
    public function latest_cancellation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TrnDinasBookingCancellationModel::class, 'id_round', 'id')->latestOfMany();
    }

    public function pending_cancellation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TrnDinasBookingCancellationModel::class, 'pending_id_round', 'id');
    }
}

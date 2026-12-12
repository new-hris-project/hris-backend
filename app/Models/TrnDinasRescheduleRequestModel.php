<?php

// Keep in sync with api-employee-self-service/app/Models/TrnDinasRescheduleRequestModel.php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class TrnDinasRescheduleRequestModel extends ParentModel
{
    protected $connection = 'ess_transaction';

    protected $casts = ['requested_values' => 'array', 'original_values' => 'array', 'offer' => 'array', 'offer_version' => 'integer', 'biaya_reschedule' => 'integer'];

    public function __construct()
    {
        parent::__construct();
        $this->table = $this->ess_trn.'trn_dinas_reschedule_request';
    }

    public function items(): HasMany
    {
        return $this->hasMany(TrnDinasRescheduleItemModel::class, 'id_request', 'id');
    }

    // Events holding the superior's / OM's note when they turn a request down; the request's own reason stays the requester's.
    public const DECISION_EVENTS = ['reschedule_superior_rejected', 'reschedule_unavailable'];

    // The superior's / OM's note on this request (latest decision event of its round after it was made), null when none.
    public function decision_note(): ?string
    {
        if (! $this->id_round) {
            return null;
        }

        return TrnDinasBookingEventModel::where('id_round', $this->id_round)->whereIn('tipe', self::DECISION_EVENTS)
            ->where('created_at', '>=', $this->created_at)->orderByDesc('id')->value('alasan');
    }

    public function booking(): TrnDinasTransportModel|TrnDinasHotelModel
    {
        $class = $this->item_type === 'transport' ? TrnDinasTransportModel::class : TrnDinasHotelModel::class;

        return $class::findOrFail($this->item_id);
    }
}

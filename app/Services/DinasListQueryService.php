<?php

// Keep in sync with api-employee-self-service/app/Services/DinasListQueryService.php

namespace App\Services;

use App\Models\TrnDinasTransportModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class DinasListQueryService
{
    public const QUEUES = ['needs_booking', 'waiting_acceptance', 'ready_to_issue', 'needs_new_offer', 'supplier_follow_up', 'reschedule_to_process'];

    /** Queue name => the row state that puts a trip in it. supplier_follow_up is not a row state, see queue(). */
    private const QUEUE_STATE = ['needs_booking' => 'not_booked', 'waiting_acceptance' => 'waiting_acceptance',
        'ready_to_issue' => 'accepted_awaiting_issue', 'needs_new_offer' => 'needs_new_offer'];

    public function apply(Builder $query, array $input): Builder
    {
        $booked = fn (Builder $q): Builder => $q->whereNotNull($q->qualifyColumn('booking_at'))->whereNull($q->qualifyColumn('canceled_at'));
        if (array_key_exists('nik', $input)) {
            if (! is_string($input['nik'])) {
                throw DinasRefusal::key('nik_must_be_text');
            }
            $query->where('nik', trim($input['nik']));
        }
        if (isset($input['after_issue'])) {
            if (! in_array($input['after_issue'], ['refund', 'reschedule'], true)) {
                throw DinasRefusal::key('after_issue_must_be_refund_or_reschedule');
            }
            if ($input['after_issue'] === 'reschedule') {
                $query->whereHas('reschedule_requests', fn (Builder $q): Builder => $q->whereNotNull('pending_key')->whereIn('status', ['waiting_om', 'booking', 'issuing']));
            } else {
                $query->where(fn (Builder $q): Builder => $q->whereHas('transports.current_round.pending_cancellation')
                    ->orWhereHas('hotels.current_round.pending_cancellation'));
            }
        }
        if (array_key_exists('claimed_by', $input)) {
            if (! is_string($input['claimed_by'])) {
                throw DinasRefusal::key('claimed_by_must_be_text');
            }
            // 'none' = nobody has claimed the trip, anything else is the nik of the OM who did.
            $input['claimed_by'] === 'none' ? $query->whereNull('claimed_by') : $query->where('claimed_by', trim($input['claimed_by']));
        }
        if (isset($input['queue'])) {
            if (! is_string($input['queue'])) {
                throw DinasRefusal::key('queue_must_be_text');
            }
            $this->queue($query, $input['queue']);
        }
        if (array_key_exists('has_booking', $input)) {
            if (! in_array($input['has_booking'], [0, 1, '0', '1', false, true], true)) {
                throw DinasRefusal::key('has_booking_must_be_0_or_1');
            }
            $method = (bool) $input['has_booking'] ? 'whereHas' : 'whereDoesntHave';
            if ((bool) $input['has_booking']) {
                $query->where(fn (Builder $q): Builder => $q->whereHas('transports', $booked)->orWhereHas('hotels', $booked));
            } else {
                $query->{$method}('transports', $booked)->{$method}('hotels', $booked);
            }
        }

        return $query;
    }

    /** Supply an authorization-constrained base query, before optional user filters. */
    public function summary(Builder $base): array
    {
        $open = (clone $base)->whereNull('canceled_at')->whereNull('rejected_at')->whereNull('finished_at');

        return ['waiting' => (clone $open)->whereNull('approved_final_at')->count(),
            'coming_up' => (clone $open)->whereNotNull('approved_final_at')->where('start_date', '>', Carbon::today()->toDateString())->count(),
            'queues' => $this->queue_counts($base)];
    }

    /**
     * Trips in one OM work queue. A trip can be in several at once (transport issued, hotel still to book). Runs in SQL so a
     * paginated page never hides work. All but supplier_follow_up need an approved, still open trip.
     */
    public function queue(Builder $trip, string $queue): Builder
    {
        if (! in_array($queue, self::QUEUES, true)) {
            throw DinasRefusal::key('queue_invalid', ['queues' => implode(', ', self::QUEUES)]);
        }
        if ($queue === 'supplier_follow_up') {
            // Also on canceled trips: a live supplier booking still has to be cancelled with the supplier.
            return $trip->where(fn (Builder $q): Builder => $q->whereHas('transports.current_round.pending_cancellation')
                ->orWhereHas('hotels.current_round.pending_cancellation'));
        }
        if ($queue === 'reschedule_to_process') {
            // The superior approved a reschedule and OM still has to check it with the agent, book it or issue it. An active row only.
            $state = fn (Builder $row): Builder => $row->whereNull($row->getModel()->getTable().'.canceled_at')
                ->whereHas('active_reschedule', fn (Builder $r): Builder => $r->whereIn('status', ['waiting_om', 'booking', 'issuing']));
        } else {
            $state = fn (Builder $row): Builder => $this->row_state($row, self::QUEUE_STATE[$queue]);
        }

        return $this->open_with($trip, $state);
    }

    /** Approved, open trips with a transport or hotel nobody arranged yet: not booked, or a rental car that is not issued. */
    public function not_arranged(Builder $trip): Builder
    {
        return $this->open_with($trip, fn (Builder $row): Builder => $this->row_state($row, 'not_arranged'));
    }

    private function open_with(Builder $trip, \Closure $state): Builder
    {
        return $trip->whereNotNull('approved_final_at')->whereNull('canceled_at')->whereNull('rejected_at')->whereNull('finished_at')
            ->where(fn (Builder $q): Builder => $q->whereHas('transports', $state)->orWhereHas('hotels', $state));
    }

    /** @return array<string, int> */
    public function queue_counts(Builder $base): array
    {
        $counts = [];
        foreach (self::QUEUES as $queue) {
            $counts[$queue] = $this->queue(clone $base, $queue)->count();
        }

        return $counts;
    }

    /**
     * One active transport or hotel row in one state that a queue uses. Keep in step with DinasTripFormatter::row_state(), which computes the same
     * states in PHP for the list rows. A booked row with no current round is an old booking, treated as already accepted.
     */
    private function row_state(Builder $row, string $state): Builder
    {
        $table = $row->getModel()->getTable();
        $row->whereNull($table.'.canceled_at');
        // a rental car has no Book step: not booked yet = ready to issue
        $rental = $row->getModel() instanceof TrnDinasTransportModel;
        if ($state === 'not_booked') {
            return $row->whereNull($table.'.booking_at')->when($rental, fn (Builder $q): Builder => $q
                ->where(fn (Builder $w): Builder => $w->whereNull($table.'.kode_transport_type')->orWhere($table.'.kode_transport_type', '!=', 'RENTAL')));
        }
        if ($state === 'not_arranged') {
            return $row->whereNull($table.'.booking_at');
        }
        if ($state === 'accepted_awaiting_issue' && $rental) {
            return $row->where(fn (Builder $q): Builder => $q
                ->where(fn (Builder $w): Builder => $w->whereNull($table.'.booking_at')->where($table.'.kode_transport_type', 'RENTAL'))
                ->orWhere(fn (Builder $w): Builder => $this->booked_state($w, $table, $state)));
        }

        return $this->booked_state($row, $table, $state);
    }

    private function booked_state(Builder $row, string $table, string $state): Builder
    {
        $row->whereNotNull($table.'.booking_at');
        $round = fn (string ...$status): \Closure => fn (Builder $q): Builder => $q->whereHas('current_round', fn (Builder $r): Builder => $r->whereIn('confirmation_status', $status));
        if ($state === 'waiting_acceptance') {
            return $row->where($round('pending'));
        }
        if ($state === 'needs_new_offer') {
            return $row->where($round('rejected', 'needs_offer'));
        }
        $row->where(fn (Builder $q): Builder => $q->whereHas('current_round', fn (Builder $r): Builder => $r->whereIn('confirmation_status', ['confirmed', 'legacy_exempt']))
            ->orWhereDoesntHave('current_round'));
        $active = fn (Builder $p): Builder => $p->whereHas('passenger', fn (Builder $t): Builder => $t->whereNull('canceled_at'));
        $unissued = fn (Builder $p): Builder => $active($p)->whereNull('issued_at');
        // Ready to issue = confirmed, and not "issued" (an active passenger and none left to issue), which the list shows in PHP.

        return $row->where(fn (Builder $q): Builder => $q->whereDoesntHave('passengers', $active)->orWhereHas('passengers', $unissued));
    }

    public function with_counts(Builder $query): Builder
    {
        $active = fn (Builder $q): Builder => $q->whereNull($q->getModel()->getTable().'.canceled_at');
        $booked = fn (Builder $q): Builder => $active($q)->whereNotNull('booking_at');
        $issued = fn (Builder $q): Builder => $booked($q)
            ->whereHas('passengers', fn (Builder $p): Builder => $p->whereHas('passenger', fn (Builder $t): Builder => $t->whereNull('canceled_at')))
            ->whereDoesntHave('passengers', fn (Builder $p): Builder => $p->whereNull('issued_at')->whereHas('passenger', fn (Builder $t): Builder => $t->whereNull('canceled_at')));

        // A superior's rejected reschedule blocks that item only; DinasTripFormatter::badges() shows it while the item is active.
        $rescheduleRejected = fn (Builder $q): Builder => $active($q)->whereHas('rejected_reschedule');

        // For a canceled trip's chips: still active, or booked at some point. A row removed before it was booked is not counted.
        $kept = fn (Builder $q): Builder => $q->where(fn (Builder $w): Builder => $w->whereNull($q->getModel()->getTable().'.canceled_at')
            ->orWhereNotNull($q->getModel()->getTable().'.booking_at'));

        return $query->withCount(['transports as active_transport_count' => $active, 'hotels as active_hotel_count' => $active,
            'transports as kept_transport_count' => $kept, 'hotels as kept_hotel_count' => $kept,
            'transports as rejected_reschedule_transport_count' => $rescheduleRejected, 'hotels as rejected_reschedule_hotel_count' => $rescheduleRejected,
            'transports as booked_transport_count' => $booked, 'hotels as booked_hotel_count' => $booked,
            'transports as issued_transport_count' => $issued, 'hotels as issued_hotel_count' => $issued,
            'changes as unseen_changes' => fn (Builder $q): Builder => $q->whereNull('seen_by_om_at')]);
    }
}

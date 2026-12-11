<?php

// Keep in sync with api-employee-self-service/app/Services/DinasChangeLogService.php

namespace App\Services;

use App\Models\TrnDinasChangeLogModel;
use App\Models\TrnDinasNewModel;
use App\Models\Compat\BiodataModel;
use App\Models\HotelModel;
use App\Models\Compat\KotaModel;
use App\Models\MstTransportOperatorModel;
use App\Models\MstTransportTypeModel;
use App\Models\MstTransportLocationModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\MstDinasTripTypeModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\MstDinasRequestTypeModel;
use App\Models\MstDinasRoomTypeModel;
use App\Models\MstDinasMediaModel;
use App\Models\MstDinasMetodePembayaranModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\ActivityModel;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DinasChangeLogService
{
    private const IGNORED = ['created_at', 'updated_at', 'created_by', 'updated_by', 'approved_at', 'approved_by', 'approved_final_at', 'approved_final_by', 'revision'];

    public function snapshot(TrnDinasNewModel $trip): array
    {
        $items = ['trip:'.$trip->id => $trip->getAttributes()];
        foreach ($trip->passengers as $passenger) {
            $items['passenger:'.$passenger->id] = $passenger->getAttributes();
        }
        foreach ($trip->destinations as $leg) {
            $items['destination:'.$leg->id] = $leg->getAttributes();
            foreach (['transport' => $leg->transports, 'hotel' => $leg->hotels] as $type => $rows) {
                foreach ($rows as $row) {
                    $attributes = $row->getAttributes();
                    $attributes['passengers'] = $row->passengers->map->getAttributes()->all();
                    $items[$type.':'.$row->id] = $attributes;
                }
            }
        }

        return $items;
    }

    public function record(TrnDinasNewModel $trip, array $before, string $by, bool $reapproval, ?string $reason = null): void
    {
        $after = $this->snapshot($trip);
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            [$type, $id] = explode(':', $key, 2);
            $this->record_item($trip, $type, $type === 'trip' ? null : (int) $id, $before[$key] ?? [], $after[$key] ?? [], $by, $reapproval, $reason);
        }
    }

    public function record_item(TrnDinasNewModel $trip, string $type, ?int $id, array $before, array $after, string $by, bool $reapproval, ?string $reason = null): void
    {
        if (! $trip->ever_approved_final) {
            return;
        }
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (in_array($key, self::IGNORED, true) || ($before[$key] ?? null) === ($after[$key] ?? null)) {
                continue;
            }
            $old = $this->redact($key, $before[$key] ?? null);
            $new = $this->redact($key, $after[$key] ?? null);
            $changes[$key] = ['old' => $old, 'new' => $new];
        }
        if ($changes === []) {
            return;
        }
        $log = new TrnDinasChangeLogModel();
        $log->forceFill(['id_dinas' => $trip->id, 'item_type' => $type, 'item_id' => $id,
            'action' => $before === [] ? 'add' : ($after === [] || (! ($before['canceled_at'] ?? null) && ($after['canceled_at'] ?? null)) ? 'remove' : 'edit'),
            'changes' => $changes, 'reason' => $reason, 'reapproval' => $reapproval,
            'notification_pending' => true, 'created_at' => Carbon::now(), 'created_by' => $by])->save();
    }

    private function redact(string $key, mixed $value): mixed
    {
        if (preg_match('/ktp|passport_number|nomor_kartu|identity/i', $key)) {
            return $value === null ? null : '[redacted]';
        }
        if (is_array($value)) {
            foreach ($value as $child => $data) {
                $value[$child] = $this->redact((string) $child, $data);
            }
        }

        return $value;
    }

    public function present(Collection $logs): array
    {
        $actors = BiodataModel::whereIn('nik', $logs->pluck('created_by')->filter()->unique())->pluck('nama', 'nik');
        $models = ['kode_operator_requested' => MstTransportOperatorModel::class, 'kode_operator' => MstTransportOperatorModel::class,
            'kode_travel_agent' => MstTransportOperatorModel::class, 'kode_hotel' => HotelModel::class,
            'origin_city' => KotaModel::class, 'destination_city' => KotaModel::class,
            'kode_transport_type' => MstTransportTypeModel::class, 'origin_location' => MstTransportLocationModel::class,
            'destination_location' => MstTransportLocationModel::class, 'kode_trip_type' => MstDinasTripTypeModel::class,
            'kode_route_type' => MstDinasRouteTypeModel::class, 'kode_request_type' => MstDinasRequestTypeModel::class,
            'kode_room_type' => MstDinasRoomTypeModel::class, 'kode_room_type_requested' => MstDinasRoomTypeModel::class,
            'kode_dinas_media' => MstDinasMediaModel::class, 'kode_dinas_metode_pembayaran' => MstDinasMetodePembayaranModel::class,
            'kode_perusahaan' => PerusahaanModel::class, 'kode_activity' => ActivityModel::class];
        $codes = [];
        $passengerIds = [];
        foreach ($logs as $log) {
            foreach ($log->changes ?? [] as $column => $change) {
                if ($column === 'passengers') {
                    foreach (['old', 'new'] as $side) {
                        foreach (is_array($change[$side] ?? null) ? $change[$side] : [] as $passenger) {
                            $id = is_array($passenger) ? ($passenger['id_passenger'] ?? null) : $passenger;
                            if (is_scalar($id)) { $passengerIds[] = $id; }
                        }
                    }
                }
                if (isset($models[$column])) {
                    foreach (['old', 'new'] as $side) {
                        if (is_string($change[$side] ?? null) && $change[$side] !== '') {
                            $codes[$models[$column]][] = $change[$side];
                        }
                    }
                }
            }
        }
        $names = [];
        foreach ($codes as $class => $values) {
            $names[$class] = $class::whereIn('kode', array_unique($values))->pluck('nama', 'kode')->all();
        }
        $passengerNames = $passengerIds === [] ? [] : TrnDinasPassengerModel::with('biodata')->whereIn('id', array_unique($passengerIds))
            ->get(['id', 'nik', 'guest_name', 'passenger_type'])->mapWithKeys(fn (TrnDinasPassengerModel $person): array => [$person->id => $person->guest_name ?: $person->biodata?->nama])->all();

        return $logs->map(function (TrnDinasChangeLogModel $log) use ($actors, $models, $names, $passengerNames): array {
            $output = $log->toArray();
            unset($output['notification_pending']);
            $output['nama_created_by'] = $actors[$log->created_by] ?? null;
            $changes = $output['changes'] ?? [];
            foreach ($changes as $column => &$change) {
                if ($column === 'passengers') {
                    foreach (['old', 'new'] as $side) {
                        if (is_array($change[$side] ?? null)) {
                            $change[$side] = array_map(function (mixed $person) use ($passengerNames): array {
                                $id = is_array($person) ? ($person['id_passenger'] ?? null) : $person;

                                return ['id' => $id, 'nama' => is_scalar($id) ? ($passengerNames[$id] ?? null) : null];
                            }, $change[$side]);
                        }
                    }
                }
                if (! isset($models[$column])) {
                    continue;
                }
                foreach (['old', 'new'] as $side) {
                    $value = $change[$side] ?? null;
                    if (is_string($value) && isset($names[$models[$column]][$value])) {
                        $change[$side.'_code'] = $value;
                        $change[$side] = $names[$models[$column]][$value];
                    }
                }
            }
            unset($change);
            $output['changes'] = $changes;

            return $output;
        })->values()->all();
    }
}

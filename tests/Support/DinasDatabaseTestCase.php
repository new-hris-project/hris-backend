<?php

namespace Tests\Support;

use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Every connection is replaced before fixtures are written; no configured server is contacted. */
abstract class DinasDatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        }
        config(['database.default' => 'ess_transaction']);
        // No test may reach api-ess (which sends the pushes): a test that checks a push replaces this with its own mock.
        app()->instance(\App\Services\Hris\EssOnBehalf::class, \Mockery::mock(\App\Services\Hris\EssOnBehalf::class)->shouldReceive('call')->andReturn([])->getMock());
        $pdo = DB::connection('ess_transaction')->getPdo();
        foreach (array_keys(config('database.connections')) as $name) {
            DB::connection($name)->setPdo($pdo)->setReadPdo($pdo);
        }
        foreach (['db_prefix', 'db_hr_transaksi', 'db_hr_master', 'db_ess_master', 'db_payroll', 'db_ess_transaction', 'db_talent_development', 'db_talent_recruitment'] as $binding) {
            app()->instance($binding, '');
        }
        $this->table('trn_dinas_new', ['nik', 'created_by', 'updated_by', 'approver_nik', 'approved_by', 'approved_final_by', 'kode_candidate', 'employee_travels', 'start_date', 'end_date', 'approved_at', 'approved_final_at', 'canceled_at', 'rejected_at', 'rejected_reason', 'finished_at', 'revision', 'status', 'claimed_by', 'claimed_at'], true);
        $this->table('trn_dinas_notification', ['event_key', 'id_dinas', 'kind', 'audience', 'recipient_nik', 'item_type', 'item_id', 'change_text', 'next_action']);
        DB::connection('ess_transaction')->statement('CREATE UNIQUE INDEX uq_dinas_notification_key ON trn_dinas_notification (event_key)');
        DB::connection('ess_transaction')->getSchemaBuilder()->create('trn_dinas_notification_read', function (Blueprint $table): void {
            $table->unsignedBigInteger('id_notification');
            $table->string('nik');
            $table->dateTime('read_at');
            $table->primary(['id_notification', 'nik']);
        });
        $this->table('trn_dinas_destination', ['id_dinas', 'seq', 'origin_city', 'destination_city', 'departure_date', 'return_date', 'canceled_at', 'created_by', 'updated_by']);
        $this->table('trn_dinas_passenger', ['id_dinas', 'passenger_type', 'nik', 'is_candidate', 'guest_name', 'canceled_at']);
        $rowFields = ['id_destination', 'id_current_booking_round', 'kode_transport_type', 'kode_operator_requested', 'operator_requested_text', 'kode_operator', 'operator_text', 'is_extra', 'origin_text', 'destination_text', 'origin_location', 'destination_location', 'departure_at', 'return_at', 'deskripsi', 'kode_travel_agent', 'travel_agent_text', 'tanggal_pesan', 'flight_number', 'booking_file_path', 'booking_at', 'booking_by', 'canceled_at', 'canceled_by', 'canceled_reason', 'updated_by'];
        $this->table('trn_dinas_transport', $rowFields);
        $this->table('trn_dinas_transport_passenger', ['id_transport', 'id_passenger', 'harga', 'nomor_tiket', 'file_path', 'issued_at', 'issued_by', 'updated_by', 'biaya_reschedule', 'biaya_refund', 'catatan_biaya', 'kode_dinas_media', 'kode_dinas_kelas_maskapai', 'kode_dinas_metode_pembayaran', 'tanggal_realisasi', 'harga_refund',
            ...\App\Services\DinasBookingRoundService::RENTAL_FIELDS]);
        $this->table('trn_dinas_booking_round', ['id_dinas', 'id_transport', 'id_hotel', 'round_no', 'offer_version', 'confirmation_status', 'confirmed_at', 'confirmed_by', 'confirmation_note', 'created_by', 'updated_by', 'booking_at', 'booking_by', 'booking_file_path', 'kode_operator', 'operator_text', 'kode_travel_agent', 'travel_agent_text', 'tanggal_pesan', 'flight_number', 'canceled_at', 'canceled_by', 'canceled_reason']);
        $this->table('trn_dinas_booking_event', ['id_round', 'tipe', 'offer_version', 'alasan', 'snapshot', 'idempotency_key', 'created_by']);
        $this->table('trn_dinas_booking_cancellation', ['id_round', 'pending_id_round', 'id_cancellation', 'status', 'requested_by', 'requested_reason', 'requested_at', 'created_by', 'updated_by', 'decided_at', 'decided_by', 'decided_reason', 'refund_option', 'kode_dinas_metode_pembayaran', 'cancellation_file_path']);
        $this->table('trn_dinas_cancellation', ['id_dinas', 'pending_id_dinas', 'status', 'decided_reason']);
        // the people and masters of HRIS (App\Models\Compat reads employees and master_records on the connection "hris")
        $this->table('employees', ['employee_no', 'full_name', 'manager_employee_id', 'birth_date', 'birth_place', 'join_date', 'resign_date', 'gender', 'marital_status_code', 'religion_code', 'ethnicity_code',
            'nationality_code', 'work_email', 'personal_email', 'phone_1', 'phone_2', 'id_card_address', 'domicile_address', 'tax_address', 'employment_status', 'company_code', 'physical_location_code',
            'department_code', 'job_title_code', 'job_level_code', 'employee_type_code']);
        $this->table('master_records', ['collection', 'record_key', 'name', 'status', 'data']);
        // SQLite has JSON_EXTRACT (already unquoted) but no JSON_UNQUOTE
        $pdo->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value, 1);
        $this->table((new \App\Models\GoldenTicketModel())->getTable(), ['nik', 'active', 'for_dinas', 'for_leave', 'for_medical']);
        $this->person(['nik' => 'EMP', 'nik_superior_01' => 'SUPERIOR']);
        $this->table('mst_transport_operator', ['kode', 'nama', 'active', 'kode_transport_type']);
        $this->table('mst_transport_location', ['kode', 'nama', 'kode_kota', 'kode_location_type']);
        $this->table('mst_transport_location_city', ['kode_location', 'kode_kota']);
        $this->table('trn_dinas_row_change_request', ['id_dinas', 'item_type', 'item_id', 'id_round', 'offer_version', 'pending_key', 'requested_values', 'original_values', 'status', 'reason', 'created_by', 'updated_by', 'decided_by', 'decided_at']);
        $this->table('trn_dinas_new_approval', ['id_dinas', 'revision', 'step', 'action', 'reason', 'is_auto', 'created_by']);
        $this->table('trn_dinas_reschedule_request', ['id_dinas', 'item_type', 'item_id', 'id_round', 'pending_key', 'status', 'approver_nik', 'requested_values', 'original_values', 'offer', 'offer_version', 'reason', 'biaya_reschedule', 'created_by', 'updated_by', 'decided_by', 'decided_at']);
        $this->table('trn_dinas_reschedule_item', ['id_request', 'id_passenger_link', 'original_values', 'issued_values']);
        $this->table('trn_dinas_file', ['id_dinas', 'id_round', 'owner_type', 'owner_id', 'seq', 'file_path', 'file_name', 'created_by']);
    }

    protected function table(string $name, array $columns, bool $stringId = false): void
    {
        // A test may replace a shared fixture table with its own columns.
        DB::connection('ess_transaction')->getSchemaBuilder()->dropIfExists($name);
        DB::connection('ess_transaction')->getSchemaBuilder()->create($name, function (Blueprint $table) use ($columns, $stringId): void {
            $stringId ? $table->string('id')->primary() : $table->increments('id');
            foreach ($columns as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamps();
        });
    }

    /**
     * One or more employees of HRIS, given with the old column names (nik, nama, email_kantor, email_pribadi, nik_superior_01).
     * An employee that exists already only gets the given values.
     *
     * @param array<string, mixed>|array<int, array<string, mixed>> $people
     */
    protected function person(array $people): void
    {
        $columns = ['nama' => 'full_name', 'email_kantor' => 'work_email', 'email_pribadi' => 'personal_email'];
        foreach (isset($people['nik']) ? [$people] : $people as $row) {
            $values = [];
            foreach (array_diff_key($row, ['nik' => 1]) as $key => $value) {
                if ($key === 'nik_superior_01') {
                    $values['manager_employee_id'] = $value === null ? null : $this->employeeId((string) $value);
                } else {
                    $values[$columns[$key]] = $value;
                }
            }
            DB::connection('hris')->table('employees')->where('id', $this->employeeId((string) $row['nik']))->update($values + ['employment_status' => 'Active']);
        }
    }

    private function employeeId(string $nik): int
    {
        $employees = DB::connection('hris')->table('employees');

        return (int) ((clone $employees)->where('employee_no', $nik)->value('id') ?? $employees->insertGetId(['employee_no' => $nik, 'full_name' => $nik, 'employment_status' => 'Active']));
    }

    /**
     * Records of a HRIS master, e.g. '/kota'; every key other than kode and nama goes to data.
     *
     * @param array<string, mixed>|array<int, array<string, mixed>> $records
     */
    protected function master(string $collection, array $records): void
    {
        foreach (isset($records['kode']) ? [$records] : $records as $row) {
            DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $row['kode'], 'name' => $row['nama'] ?? $row['kode'],
                'status' => 'Active', 'data' => json_encode(array_diff_key($row, ['kode' => 1, 'nama' => 1]), JSON_FORCE_OBJECT)]);
        }
    }

    // OM is a role (the working actions of Accommodation & Transport), not an OM seat of the organization structure (10-12-2026)
    protected function seedOm(string ...$niks): void
    {
        $niks = $niks ?: ['OM'];
        foreach ($niks as $nik) {
            \Illuminate\Support\Facades\Cache::put('access_keys:'.$nik, \App\Services\DinasBookingService::OM_KEYS, 3600);
        }
        \Illuminate\Support\Facades\Cache::put('access_holders:'.\App\Services\Hris\RoleHolders::OM_EMAIL_KEY, $niks, 3600);
    }

    /** @return array{TrnDinasTransportModel, TrnDinasTransportPassengerModel, TrnDinasBookingRoundModel} */
    protected function bookedTransport(): array
    {
        $trip = new TrnDinasNewModel();
        $trip->forceFill(['id' => 'TEST-TRIP', 'nik' => 'EMP', 'created_by' => 'EMP', 'start_date' => '2027-01-01', 'end_date' => '2027-01-10', 'approved_final_at' => '2026-11-05 10:00:00'])->save();
        $leg = new TrnDinasDestinationModel();
        $leg->forceFill(['id_dinas' => $trip->id, 'seq' => 1])->save();
        $passenger = new TrnDinasPassengerModel();
        $passenger->forceFill(['id_dinas' => $trip->id, 'nik' => 'EMP', 'passenger_type' => 'employee'])->save();
        $row = new TrnDinasTransportModel();
        $row->forceFill(['id_destination' => $leg->id, 'booking_at' => '2026-11-05 10:00:00'])->save();
        $link = new TrnDinasTransportPassengerModel();
        $link->forceFill(['id_transport' => $row->id, 'id_passenger' => $passenger->id])->save();
        $round = new TrnDinasBookingRoundModel();
        $round->forceFill(['id_dinas' => $trip->id, 'id_transport' => $row->id, 'round_no' => 1, 'offer_version' => 1, 'confirmation_status' => 'pending', 'booking_at' => $row->booking_at])->save();
        $row->id_current_booking_round = $round->id;
        $row->save();

        return [$row->fresh(), $link, $round];
    }
}

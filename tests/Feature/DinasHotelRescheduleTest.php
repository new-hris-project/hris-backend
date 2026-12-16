<?php

namespace Tests\Feature;

use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Services\DinasRescheduleService;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

class DinasHotelRescheduleTest extends DinasDatabaseTestCase
{
    public function test_hotel_replacement_stages_booking_date_medium_and_room_configuration(): void
    {
        $this->seedOm();
        [$transport, $person] = $this->bookedTransport();
        $transport->leg->dinas->forceFill(['employee_travels' => 1, 'approver_nik' => 'SUPERIOR'])->save();
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'check_in', 'check_out', 'jumlah_kamar', 'kode_hotel', 'booking_at', 'booking_by', 'booking_file_path', 'kode_travel_agent', 'kode_dinas_media', 'tanggal_pesan', 'no_gl', 'no_gl_urut', 'canceled_at', 'canceled_by', 'canceled_reason', 'updated_by']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'nomor_booking', 'harga', 'file_path', 'issued_at', 'issued_by', 'updated_by', 'biaya_reschedule', 'biaya_refund', 'harga_refund']);
        $this->table('trn_dinas_hotel_room', ['id_hotel', 'kode_room_type', 'smoking_room', 'breakfast_included', 'updated_by']);
        $this->table('mst_dinas_media', ['kode', 'nama', 'active']);
        $this->table('mst_dinas_room_type', ['kode', 'nama', 'active']);
        DB::table('mst_dinas_media')->insert(['kode' => 'NEW', 'nama' => 'New channel', 'active' => 1]);
        DB::table('mst_dinas_room_type')->insert(['kode' => 'DELUXE', 'nama' => 'Deluxe', 'active' => 1]);
        DB::connection('ess_transaction')->getSchemaBuilder()->table('trn_dinas_booking_round', function (Blueprint $table): void {
            foreach (['kode_dinas_media', 'no_gl', 'no_gl_urut'] as $field) { $table->text($field)->nullable(); }
        });
        $hotel = new TrnDinasHotelModel();
        $hotel->forceFill(['id_destination' => $transport->id_destination, 'check_in' => '2027-01-01', 'check_out' => '2027-01-03', 'jumlah_kamar' => 1,
            'booking_at' => '2026-11-05 10:00:00', 'tanggal_pesan' => '2026-11-05', 'kode_dinas_media' => 'OLD', 'no_gl' => 'GL-KEEP', 'no_gl_urut' => 99])->save();
        $link = new TrnDinasHotelPassengerModel();
        $link->forceFill(['id_hotel' => $hotel->id, 'id_passenger' => $person->id_passenger, 'issued_at' => '2026-11-05 10:00:00', 'nomor_booking' => 'OLD-BOOKING'])->save();
        DB::table('trn_dinas_hotel_room')->insert(['id' => 1, 'id_hotel' => $hotel->id, 'kode_room_type' => 'STANDARD', 'smoking_room' => 0]);
        $round = new TrnDinasBookingRoundModel();
        $round->forceFill(['id_dinas' => $transport->leg->id_dinas, 'id_hotel' => $hotel->id, 'round_no' => 1, 'offer_version' => 1, 'confirmation_status' => 'confirmed', 'booking_at' => $hotel->booking_at, 'no_gl' => 'GL-KEEP', 'no_gl_urut' => 99])->save();
        $hotel->id_current_booking_round = $round->id;
        $hotel->save();
        $service = new DinasRescheduleService();
        $request = $service->request($hotel, ['id_round' => $round->id, 'check_in' => '2027-01-02', 'check_out' => '2027-01-04', 'reason' => 'Moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, '', 0, 'OM');
        $service->book($hotel, 'new-booking.pdf', ['tanggal_pesan' => '2026-11-06', 'kode_dinas_media' => 'NEW', 'rooms' => [['id' => 1, 'kode_room_type' => 'DELUXE']]], 'OM');
        $this->assertSame('OLD', $hotel->fresh()->kode_dinas_media);
        $this->assertSame('STANDARD', DB::table('trn_dinas_hotel_room')->value('kode_room_type'));
        $this->assertSame('NEW', $request->fresh()->offer['kode_dinas_media']);
        (new DinasBookingRoundService())->confirm($hotel, $round->id, 2, true, null, 'EMP');
        (new DinasBookingService())->issue($link, 'nomor_booking', 'NEW-BOOKING', 500, null, 'OM'); // no file: the voucher came with the new offer
        $this->assertSame('NEW', $hotel->fresh()->kode_dinas_media);
        $this->assertSame('2026-11-06', $hotel->fresh()->tanggal_pesan);
        $this->assertSame('DELUXE', DB::table('trn_dinas_hotel_room')->value('kode_room_type'));
        $this->assertSame('GL-KEEP', $hotel->fresh()->no_gl);
    }
}

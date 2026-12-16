<?php

namespace Tests\Feature;

use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Services\DinasBookingService;
use App\Services\DinasGlService;
use App\Services\DinasRefusal;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

// The user, 15-12-2026: a hotel of the master is booked by its Guarantee Letter, without traveller confirmation, and the price follows.
class DinasPartnerHotelTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOm();
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'check_in', 'check_out', 'jumlah_kamar', 'kode_hotel', 'hotel_lainnya', 'booking_at', 'booking_by', 'booking_file_path', 'kode_travel_agent', 'travel_agent_text', 'kode_dinas_media', 'tanggal_pesan', 'no_gl', 'no_gl_urut', 'canceled_at', 'canceled_by', 'canceled_reason', 'updated_by']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'nomor_booking', 'harga', 'file_path', 'issued_at', 'issued_by', 'updated_by', 'biaya_reschedule', 'biaya_refund', 'harga_refund', 'catatan_biaya', 'kode_dinas_metode_pembayaran', 'tanggal_realisasi']);
        $this->table('trn_dinas_hotel_room', ['id_hotel', 'kode_room_type', 'smoking_room', 'breakfast_included', 'updated_by']);
        DB::connection('ess_transaction')->getSchemaBuilder()->table('trn_dinas_booking_round', function (Blueprint $table): void {
            foreach (['kode_dinas_media', 'no_gl', 'no_gl_urut'] as $field) {
                $table->text($field)->nullable();
            }
        });
    }

    /** @return array{TrnDinasHotelModel, TrnDinasHotelPassengerModel} */
    private function hotel(?string $code = 'HT047'): array
    {
        [$transport, $person] = $this->bookedTransport();
        $transport->leg->dinas->forceFill(['employee_travels' => 1, 'approver_nik' => 'SUPERIOR'])->save();
        $hotel = new TrnDinasHotelModel();
        $hotel->forceFill(['id_destination' => $transport->id_destination, 'check_in' => '2027-01-01', 'check_out' => '2027-01-03', 'jumlah_kamar' => 1,
            'kode_hotel' => $code, 'hotel_lainnya' => $code ? null : 'Typed hotel'])->save();
        $link = new TrnDinasHotelPassengerModel();
        $link->forceFill(['id_hotel' => $hotel->id, 'id_passenger' => $person->id_passenger])->save();

        return [$hotel->fresh(), $link->fresh()];
    }

    public function test_only_a_hotel_of_the_master_is_a_partner_hotel(): void
    {
        $this->assertTrue(DinasBookingService::partner_hotel((new TrnDinasHotelModel())->forceFill(['kode_hotel' => 'HT047'])));
        $typed = (new TrnDinasHotelModel())->forceFill(['kode_hotel' => null, 'hotel_lainnya' => 'Typed hotel']);
        $this->assertFalse(DinasBookingService::partner_hotel($typed));
        $this->expectException(DinasRefusal::class);
        (new DinasGlService())->refuse_unless_partner($typed);
    }

    public function test_the_gl_number_has_the_company_and_the_month_of_the_request(): void
    {
        $trip = (new \App\Models\TrnDinasNewModel())->forceFill(['kode_perusahaan' => 'J05', 'created_at' => '2026-12-31 23:30:00']);
        Carbon::setTestNow('2027-01-02 08:00:00');
        try {
            $this->assertSame('22/J05-OM/XII/2026', DinasBookingService::gl_number('22', $trip));
            $trip->created_at = '2027-04-01 00:00:00';
            $this->assertSame('23/J05-OM/IV/2027', DinasBookingService::gl_number('23', $trip));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_the_letter_books_and_issues_without_confirmation_or_price(): void
    {
        [$hotel, $link] = $this->hotel();

        $round = (new DinasBookingService())->book_by_gl($hotel, 'gl.pdf', 'OM');

        $hotel->refresh();
        $link->refresh();
        $this->assertSame('legacy_exempt', $round->fresh()->confirmation_status);
        $this->assertSame(Carbon::today()->toDateString(), $hotel->tanggal_pesan);
        $this->assertSame('gl.pdf', $hotel->booking_file_path);
        $this->assertNotNull($hotel->booking_at);
        $this->assertNotNull($link->issued_at);
        $this->assertNull($link->harga);
        $this->assertSame('resend', (new DinasGlService())->mode($hotel));

        (new DinasBookingService())->resend_gl($hotel, 'gl-2.pdf', 'OM');
        $this->assertSame('gl-2.pdf', $hotel->fresh()->booking_file_path);
        $this->assertSame(1, TrnDinasBookingRoundModel::where('id_hotel', $hotel->id)->count());
    }

    public function test_the_laundry_of_the_letter_wins_over_the_rule_of_the_nights(): void
    {
        [$hotel] = $this->hotel();
        $gl = new DinasGlService();
        $this->assertSame('Personal Charge', $gl->laundry_labels([$hotel])[$hotel->id]);
        $round = (new DinasBookingService())->book_by_gl($hotel, 'gl.pdf', 'OM');
        $gl->record($hotel->fresh(), $round, ['laundry' => 'company', 'email' => 'a@b.test'], 'gl.pdf', 'book', 'OM');
        $this->assertSame('Company Charge', $gl->laundry_labels([$hotel->fresh()])[$hotel->id]);
        $this->assertCount(1, $gl->sent($hotel->fresh()));
    }

    public function test_the_form_is_checked(): void
    {
        $gl = new DinasGlService();
        $input = ['email' => 'a@b.test; c@d.test', 'no_hp' => '0812', 'laundry' => 'personal'];
        $this->assertSame('a@b.test, c@d.test', $gl->input($input, true)['email']);
        foreach ([['email' => 'nope'], ['email' => ''], ['no_hp' => ''], ['laundry' => 'x']] as $bad) {
            try {
                $gl->input($bad + $input, true);
                $this->fail('accepted '.json_encode($bad));
            } catch (DinasRefusal) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('Dua Puluh Satu', DinasGlService::spell(21));
        $this->assertSame('15 Desember 2026', DinasGlService::date('2026-12-15'));
    }
}

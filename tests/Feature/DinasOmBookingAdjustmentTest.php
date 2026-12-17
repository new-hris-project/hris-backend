<?php

namespace Tests\Feature;

use App\Http\Controllers\DinasOMController;
use App\Services\DinasBookingRoundService;
use App\Models\TrnDinasNewModel;
use App\Services\DinasFileService;
use App\Services\DinasRefusal;
use App\Services\DinasTripFormatter;
use ReflectionMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Support\DinasDatabaseTestCase;

class DinasOmBookingAdjustmentTest extends DinasDatabaseTestCase
{
    public function test_book_endpoint_accepts_no_prices_and_issue_records_actual_amount_and_payment(): void
    {
        $this->seedOm();
        $this->table('mst_dinas_metode_pembayaran', ['kode', 'nama', 'active']);
        $this->table('trn_dinas_file', ['id_dinas', 'id_round', 'owner_type', 'owner_id', 'seq', 'file_path', 'file_name', 'created_by']);
        DB::table('mst_dinas_metode_pembayaran')->insert(['kode' => 'TRANSFER', 'active' => 1]);
        [$row, $passenger, $round] = $this->bookedTransport();
        $row->booking_at = null;
        $row->save();
        $round->booking_at = null;
        $round->save();
        Mail::fake();
        $controller = new DinasOmBookingAdjustmentHarness();
        $this->invoke(fn () => $controller->book_dinas_transport(new Request(['id' => $row->id, 'file' => 'base64-booking'])));
        $this->assertNotNull($row->fresh()->booking_at);
        $this->assertNull($passenger->fresh()->harga);
        (new DinasBookingRoundService())->confirm($row->fresh(), $round->id, 1, true, null, 'EMP');
        $this->invoke(fn () => $controller->issued_dinas_transport_passenger(new Request(['id' => $passenger->id, 'id_round' => $round->id, 'offer_version' => 1,
            'nomor_tiket' => 'ACTUAL-TICKET', 'harga' => 123456, 'file' => $this->pdf(), 'kode_dinas_metode_pembayaran' => 'TRANSFER'])));
        $this->assertSame(123456, $passenger->fresh()->harga);
        $this->assertSame('TRANSFER', $passenger->fresh()->kode_dinas_metode_pembayaran);
    }

    public function test_booking_and_ticket_take_several_files_named_after_the_dinas_suffix(): void
    {
        $this->seedOm();
        $this->table('mst_dinas_metode_pembayaran', ['kode', 'nama', 'active']);
        $this->table('trn_dinas_file', ['id_dinas', 'id_round', 'owner_type', 'owner_id', 'seq', 'file_path', 'file_name', 'created_by']);
        DB::table('mst_dinas_metode_pembayaran')->insert(['kode' => 'TRANSFER', 'active' => 1]);
        [$row, $passenger, $round] = $this->bookedTransport();
        $row->booking_at = null;
        $row->save();
        $round->booking_at = null;
        $round->save();
        Mail::fake();
        $controller = new DinasOmBookingAdjustmentHarness();

        $this->invoke(fn () => $controller->book_dinas_transport(new Request(['id' => $row->id,
            'files' => [['file' => 'a', 'file_name' => 'one.pdf'], ['file' => 'b']]])));
        $booked = DB::table('trn_dinas_file')->where('owner_type', 'round')->orderBy('seq')->get();
        $this->assertSame([1, 2], $booked->pluck('seq')->map(fn ($seq) => (int) $seq)->all());
        $this->assertSame(['booked_dinas_transport_file/TEST-TRIP_1.pdf', 'booked_dinas_transport_file/TEST-TRIP_2.pdf'], $booked->pluck('file_path')->all());
        $this->assertSame('one.pdf', $booked[0]->file_name);
        $this->assertSame((int) $round->id, (int) $booked[0]->owner_id);
        $this->assertSame('booked_dinas_transport_file/TEST-TRIP_1.pdf', $row->fresh()->booking_file_path);

        (new DinasBookingRoundService())->confirm($row->fresh(), $round->id, 1, true, null, 'EMP');
        $issue = ['id' => $passenger->id, 'id_round' => $round->id, 'offer_version' => 1, 'nomor_tiket' => 'T-1', 'harga' => 1, 'kode_dinas_metode_pembayaran' => 'TRANSFER'];
        try {
            $this->invoke(fn () => $controller->issued_dinas_transport_passenger(new Request($issue + ['files' => [['file' => base64_encode('not a pdf')]]])));
            $this->fail('A non-PDF ticket must be refused');
        } catch (DinasRefusal $e) {
            $this->assertSame('The ticket file must be a PDF', $e->getMessage());
        }
        $this->assertSame(0, DB::table('trn_dinas_file')->where('owner_type', 'transport_passenger')->count());

        $this->invoke(fn () => $controller->issued_dinas_transport_passenger(new Request($issue + ['files' => [['file' => $this->pdf()], ['file' => $this->pdf()]]])));
        $tickets = DB::table('trn_dinas_file')->where('owner_type', 'transport_passenger')->orderBy('seq')->pluck('file_path')->all();
        $this->assertSame(['issued_dinas_transport_file/TEST-TRIP_1.pdf', 'issued_dinas_transport_file/TEST-TRIP_2.pdf'], $tickets);
        $this->assertSame($tickets[0], $passenger->fresh()->file_path);
        // Every file, booking and ticket, belongs to the round it was made in; the allowed-file checks read them from there.
        $this->assertSame(4, DB::table('trn_dinas_file')->where('id_round', $round->id)->count());
        $this->assertEqualsCanonicalizing(
            array_merge($booked->pluck('file_path')->all(), $tickets),
            (new DinasFileService())->round_paths((int) $round->id)
        );

        // A re-issue adds to the old tickets; the old path column stays the first file.
        $this->invoke(fn () => $controller->issued_dinas_transport_passenger(new Request($issue + ['files' => [['file' => $this->pdf()]]])));
        $this->assertSame(3, DB::table('trn_dinas_file')->where('owner_type', 'transport_passenger')->count());
        $this->assertSame($tickets[0], $passenger->fresh()->file_path);

        // The detail lists them per owner and round; a row saved before the table falls back to its old path column.
        $trip = TrnDinasNewModel::find('TEST-TRIP');
        $files_of = new ReflectionMethod(DinasTripFormatter::class, 'files_of');
        $formatter = new DinasTripFormatter();
        $booking = $files_of->invoke($formatter, $trip, 'round', $round->id, 'old/path.pdf');
        $this->assertSame(['one.pdf', 'TEST-TRIP_2.pdf'], array_column($booking, 'file_name'));
        $this->assertCount(3, $files_of->invoke($formatter, $trip, 'transport_passenger', $passenger->id, $passenger->fresh()->file_path, $round->id));
        $this->assertSame([], $files_of->invoke($formatter, $trip, 'transport_passenger', $passenger->id, null, $round->id + 1));
        $legacy = $files_of->invoke(new DinasTripFormatter(), $trip, 'round', 999, 'old/path.pdf');
        $this->assertSame([['id' => null, 'file_path' => 'old/path.pdf', 'file_name' => 'path.pdf', 'seq' => 1, 'mime_type' => 'application/pdf', 'available' => false]], $legacy);
    }

    private function pdf(): string
    {
        return base64_encode("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    private function invoke(callable $action): void
    {
        try {
            $action();
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'Response captured') {
                throw $e;
            }
        }
    }
}

class DinasOmBookingAdjustmentHarness extends DinasOMController
{
    public function getNik(mixed $token): string { return 'OM'; }
    public function replace_trn_file(mixed $base64File, string $id, string $folder, ?string $old_path): string { return $folder.'/'.$id.'.pdf'; }
    public function jsonTrue(mixed $param = false, mixed $code = false): never { throw new RuntimeException('Response captured'); }
    public function jsonFalse(mixed $param = false, mixed $code = false): never { throw new DinasRefusal(is_array($param) ? $param['message'] : (string) $param); }
}

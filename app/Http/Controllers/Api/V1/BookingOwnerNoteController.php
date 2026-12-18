<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class BookingOwnerNoteController extends Controller
{
    private function snapshot(int $booking): JsonResponse
    {
        $record = DB::table('booking_owner_notes')->where('booking_id', $booking)->first();
        return response()->json(['success' => true, 'data' => [
            'contract_version' => 1,
            'booking_id' => $booking,
            'note' => $record?->note ?? '',
            'version' => (int) ($record?->version ?? 0),
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, int $booking): JsonResponse
    {
        BookingFlow::user($request, 'owner');
        abort_unless(Schema::hasTable('booking_owner_notes'), 503, 'owner_notes_migration_required');
        abort_unless(DB::table('clinic_booking_requests')->where('id', $booking)->exists(), 404);
        return $this->snapshot($booking);
    }

    public function store(Request $request, int $booking): JsonResponse
    {
        $owner = BookingFlow::user($request, 'owner');
        abort_unless(Schema::hasTable('booking_owner_notes'), 503, 'owner_notes_migration_required');
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'note' => ['required', 'string', 'max:2000'],
        ]);

        return DB::transaction(function () use ($owner, $booking, $data) {
            abort_unless(DB::table('clinic_booking_requests')->where('id', $booking)->lockForUpdate()->first(), 404);
            $current = DB::table('booking_owner_notes')->where('booking_id', $booking)->first();
            $version = (int) ($current?->version ?? 0);
            abort_unless($version === (int) $data['version'], 409, 'owner_note_changed');
            $values = [
                'note' => $data['note'],
                'version' => $version + 1,
                'owner_id' => $owner->id,
                'updated_at' => now(),
            ];
            if ($current) {
                DB::table('booking_owner_notes')->where('booking_id', $booking)->update($values);
            } else {
                DB::table('booking_owner_notes')->insert($values + ['booking_id' => $booking, 'created_at' => now()]);
            }
            return $this->snapshot($booking);
        }, 3);
    }
}

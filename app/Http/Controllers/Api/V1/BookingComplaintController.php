<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class BookingComplaintController extends Controller
{
    public function customer(Request $request, int $booking): JsonResponse
    {
        $user = BookingFlow::user($request, 'customer');
        $this->ready();

        $bookingScope = DB::table('clinic_booking_requests')->where('id', $booking)
            ->where('user_id', $user->id);
        $complaints = DB::table('booking_complaints')->where('booking_id', $booking);
        if ($request->isMethod('post')) {
            $data = $request->validate(['message' => ['required','string','min:3','max:2000']]);
            DB::transaction(function () use ($bookingScope, $complaints, $data, $booking) {
                abort_unless($bookingScope->lockForUpdate()->first(), 404);
                $existing = (clone $complaints)->first();
                if ($existing) {
                    abort_unless($existing->message === $data['message'], 409, 'complaint_already_exists');
                    return;
                }
                DB::table('booking_complaints')->insert([
                    'booking_id' => $booking, 'message' => $data['message'], 'status' => 'open',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        }
        abort_unless($bookingScope->exists(), 404);
        return $this->response(['complaint' => $complaints->first([
            'id','booking_id','message','status','response','created_at','updated_at',
        ])]);
    }

    public function index(Request $request): JsonResponse
    {
        BookingFlow::user($request, 'owner');
        $this->ready();
        $data = $request->validate([
            'status' => ['nullable','in:open,in_review,resolved'],
            'page' => ['sometimes','integer','min:1'],
        ]);
        $query = DB::table('booking_complaints as q')
            ->join('clinic_booking_requests as b', 'b.id', '=', 'q.booking_id')
            ->join('clinics as c', 'c.id', '=', 'b.clinic_id');
        if (!empty($data['status'])) $query->where('q.status', $data['status']);
        $page = $query->orderByDesc('q.id')->paginate(25, [
            'q.id','q.booking_id','q.message','q.status','q.response','q.version','q.created_at','c.name as clinic_name',
        ], 'page', $data['page'] ?? 1);

        return $this->response(['rows' => $page->items(), 'has_more' => $page->hasMorePages()]);
    }

    public function update(Request $request, int $complaint): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $this->ready();
        $data = $request->validate([
            'status' => ['required','in:in_review,resolved'],
            'response' => ['required_if:status,resolved','nullable','string','max:2000'],
            'version' => ['required','integer','min:0'],
        ]);
        $updated = DB::transaction(function () use ($data, $complaint, $actor) {
            $query = DB::table('booking_complaints')->where('id', $complaint);
            $row = (clone $query)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if((int) $row->version !== (int) $data['version'] || $row->status === 'resolved', 409, 'complaint_changed');
            $query->update([
                'status' => $data['status'], 'response' => $data['response'] ?? $row->response,
                'version' => $row->version + 1, 'updated_by' => $actor->id, 'updated_at' => now(),
            ]);
            return (clone $query)->first(['id','status','version']);
        }, 3);
        return $this->response(['complaint' => $updated]);
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('booking_complaints'), 503, 'booking_complaints_not_ready');
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store, private');
    }
}

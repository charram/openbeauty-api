<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\User;
use App\Support\SuperAdminAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    private function owner(Request $request): void
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_unless(SuperAdminAccess::allows(User::find($user->getAuthIdentifier())), 403);
    }

    public function trend(Request $request)
    {
        $this->owner($request);
        $input = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'clinic_id' => ['nullable', 'integer', 'exists:clinics,id'],
        ]);
        $start = CarbonImmutable::parse($input['start'], 'Asia/Bangkok')->startOfDay();
        $end = CarbonImmutable::parse($input['end'], 'Asia/Bangkok')->startOfDay();
        abort_if($start->diffInDays($end) > 365, 422, 'Maximum date range is 366 days.');
        // Appointment dates are calendar dates, not UTC timestamps. Keep date boundaries exact.
        $query = DB::table('clinic_booking_requests')->whereBetween('appointment_date', [$input['start'], $input['end']]);
        if (isset($input['clinic_id'])) { $query->where('clinic_id', $input['clinic_id']); }
        $counts = $query->select('appointment_date')->selectRaw('COUNT(*) AS total')
            ->groupBy('appointment_date')->get()->keyBy('appointment_date');
        $points = [];
        for ($date = $start; $date->lte($end); $date = $date->addDay()) {
            $key = $date->format('Y-m-d');
            $points[] = ['date' => $key, 'bookings' => (int) ($counts->get($key)->total ?? 0), 'revenue' => null];
        }
        return response()->json(['success' => true, 'data' => [
            'start' => $input['start'], 'end' => $input['end'], 'clinic_id' => $input['clinic_id'] ?? null,
            'basis' => 'appointment_date_all_statuses', 'timezone' => 'Asia/Bangkok',
            'points' => $points, 'bookings_total' => array_sum(array_column($points, 'bookings')),
            'payments_connected' => false, 'platform_revenue' => null,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function records(Request $request)
    {
        $this->owner($request);
        $input = $request->validate([
            'kind' => ['required', 'in:clinics,customers,bookings'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $kind = $input['kind'];
        $query = match ($kind) {
            'clinics' => Clinic::query()->select(['id', 'name', 'province', 'is_active', 'created_at']),
            'customers' => User::query()->where('role', 'customer')->select(['id', 'name', 'created_at']),
            'bookings' => DB::table('clinic_booking_requests')->select(['id', 'clinic_id', 'offer_name', 'appointment_date', 'appointment_time', 'status']),
        };
        $page = $query->orderByDesc('id')->paginate(20);
        return response()->json(['success' => true, 'data' => [
            'records' => $page->items(), 'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            ],
        ]])->header('Cache-Control', 'no-store, private');
    }
}

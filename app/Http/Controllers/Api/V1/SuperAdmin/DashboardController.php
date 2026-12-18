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

    public function queues(Request $request)
    {
        $this->owner($request);
        $pending = 0;
        foreach (DB::table('clinics')->whereNotNull('upload_content')
            ->select(['id', 'upload_content'])->lazyById(200) as $clinic) {
            $content = json_decode($clinic->upload_content, true);
            if (!is_array($content)) continue;
            foreach (\App\Support\ClinicCatalogModeration::KINDS as $kind) {
                foreach (\App\Support\ClinicCatalogModeration::items($content, $kind) as $item) {
                    if (($item['_moderation']['state'] ?? null) === 'pending') $pending++;
                }
            }
        }
        $complaints = \Illuminate\Support\Facades\Schema::hasTable('booking_complaints')
            ? DB::table('booking_complaints')->whereIn('status', ['open', 'in_review'])->count() : null;
        return response()->json(['success' => true, 'data' => [
            'clinics_unpublished' => DB::table('clinics')->where('is_active', false)->count(),
            'catalog_pending' => $pending,
            'complaints_unresolved' => $complaints,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function popularServices(Request $request)
    {
        $this->owner($request);
        $input = $request->validate(['days' => ['required', 'integer', 'in:7,30,90']]);
        $end = CarbonImmutable::now('Asia/Bangkok')->startOfDay();
        $start = $end->subDays((int) $input['days'] - 1);
        $scope = DB::table('clinic_booking_requests')->where('offer_kind', 'services')
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->whereBetween('appointment_date', [$start->toDateString(), $end->toDateString()]);
        $rows = (clone $scope)->select('offer_name')->selectRaw('COUNT(*) AS total')
            ->groupBy('offer_name')->orderByDesc('total')->orderBy('offer_name')->limit(8)->get()
            ->map(static fn ($row) => ['name' => $row->offer_name, 'total' => (int) $row->total]);

        return response()->json(['success' => true, 'data' => [
            'rows' => $rows, 'total' => $scope->count(), 'basis' => 'appointment_date',
        ]])->header('Cache-Control', 'no-store, private');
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
        if ($kind === 'bookings') {
            return $this->bookings($request);
        }
        $query = match ($kind) {
            'clinics' => Clinic::query()->select(['id', 'name', 'province', 'is_active', 'created_at']),
            'customers' => User::query()->where('role', 'customer')->select(['id', 'name', 'created_at']),
        };
        $page = $query->orderByDesc('id')->paginate(20);
        return response()->json(['success' => true, 'data' => [
            'records' => $page->items(), 'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            ],
        ]])->header('Cache-Control', 'no-store, private');
    }

    private function bookings(Request $request)
    {
        $input = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'clinic_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:64'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = DB::table('clinic_booking_requests as booking')
            ->leftJoin('clinics as clinic', 'clinic.id', '=', 'booking.clinic_id');
        if (isset($input['clinic_id'])) {
            $query->where('booking.clinic_id', $input['clinic_id']);
        }
        if (isset($input['date'])) {
            $query->where('booking.appointment_date', $input['date']);
        }

        $counts = (clone $query)->select('booking.status')
            ->selectRaw('COUNT(*) AS total')->groupBy('booking.status')
            ->orderBy('booking.status')->get()->map(fn ($row) => [
                'status' => $row->status,
                'total' => (int) $row->total,
            ]);
        if (isset($input['status'])) {
            $query->where('booking.status', $input['status']);
        }
        $page = $query->orderByDesc('booking.id')->paginate(20, [
            'booking.id', 'booking.clinic_id', 'clinic.name as clinic_name',
            'booking.offer_name', 'booking.appointment_date', 'booking.appointment_time',
            'booking.status',
        ]);

        return response()->json(['success' => true, 'data' => [
            'records' => $page->items(),
            'status_counts' => $counts,
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]])->header('Cache-Control', 'no-store, private');
    }
}

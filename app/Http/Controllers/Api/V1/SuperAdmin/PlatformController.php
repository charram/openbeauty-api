<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\Admin\ClinicContentController;
use App\Models\Clinic;
use App\Models\User;
use App\Support\SuperAdminAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlatformController extends Controller
{
    private function authorizeOwner(Request $request): void
    {
        $authenticated = $request->user();
        abort_unless($authenticated, 401);
        abort_unless(SuperAdminAccess::allows(User::find($authenticated->getAuthIdentifier())), 403);
    }

    public function overview(Request $request)
    {
        $this->authorizeOwner($request);
        $roles = User::query()->select('role')->selectRaw('COUNT(*) AS total')->groupBy('role')->get()
            ->mapWithKeys(fn ($row) => [$row->role => (int) $row->total]);
        $statuses = DB::table('clinic_booking_requests')->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->get()->mapWithKeys(fn ($row) => [$row->status => (int) $row->total]);
        return response()->json(['success' => true, 'data' => [
            'as_of' => now()->toIso8601String(),
            'scope' => 'all_time',
            'clinics_total' => Clinic::count(),
            'clinics_published' => Clinic::where('is_active', true)->count(),
            'clinics_unpublished' => Clinic::where('is_active', false)->count(),
            'customers_total' => $roles->get('customer', 0),
            'clinic_admins_total' => $roles->get('clinic_admin', 0),
            'super_admins_total' => $roles->get('super_admin', 0),
            'bookings_total' => $statuses->sum(),
            'bookings_by_status' => (object) $statuses->all(),
            'payments_connected' => false,
            'platform_revenue' => null,
            'currency' => 'THB',
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function clinics(Request $request)
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'publication' => ['nullable', 'in:all,published,unpublished'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $query = Clinic::query();
        $publication = $data['publication'] ?? 'all';
        if ($publication !== 'all') { $query->where('is_active', $publication === 'published'); }
        $term = trim($data['q'] ?? '');
        if ($term !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
            $query->where(function ($q) use ($pattern) {
                foreach (['name', 'province', 'district'] as $index => $column) {
                    $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                    $q->$method("LOWER(COALESCE($column, '')) LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }
        $page = $query->select(['id', 'name', 'description', 'logo', 'cover_image', 'phone', 'email',
                'province', 'district', 'address', 'is_active', 'is_verified', 'content_version', 'created_at', 'updated_at'])
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));
        $ids = $page->getCollection()->pluck('id');
        $bookings = DB::table('clinic_booking_requests')->whereIn('clinic_id', $ids)->select('clinic_id')
            ->selectRaw('COUNT(*) AS total')->groupBy('clinic_id')->get()->keyBy('clinic_id');
        $rows = $page->getCollection()->map(function ($clinic) use ($bookings) {
            $row = $clinic->toArray();
            $row['is_active'] = (bool) $clinic->is_active;
            $row['is_verified'] = (bool) $clinic->is_verified;
            $row['content_version'] = (int) $clinic->content_version;
            $row['bookings_total'] = (int) ($bookings->get($clinic->id)->total ?? 0);
            $row['platform_revenue'] = null;
            return $row;
        })->values();
        return response()->json(['success' => true, 'data' => [
            'clinics' => $rows,
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function clinic(Request $request, Clinic $clinic)
    {
        $this->authorizeOwner($request);
        // Reuse the installed content serialization; no new parallel clinic store.
        return app(ClinicContentController::class)->show($request, $clinic)
            ->header('Cache-Control', 'no-store, private');
    }

    public function publication(Request $request, Clinic $clinic)
    {
        $this->authorizeOwner($request);
        // Existing optimistic version + row lock protects concurrent Clinic Admin edits.
        return app(ClinicContentController::class)->publish($request, $clinic)
            ->header('Cache-Control', 'no-store, private');
    }
}

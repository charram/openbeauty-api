<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\User;
use App\Support\BookingFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ClinicEngagementController extends Controller
{
    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'no-store, private');
    }

    private function favorites(int $user, int $clinic)
    {
        return DB::table('favorites')
            ->where('user_id', $user)
            ->where('clinic_id', $clinic)
            ->whereNull('service_id');
    }

    public function favoriteIndex(Request $request): JsonResponse
    {
        $user = BookingFlow::user($request, 'customer');
        abort_unless(Schema::hasTable('favorites'), 503, 'favorites_unavailable');
        $input = $request->validate(['page' => ['sometimes','integer','min:1']]);
        $rows = Clinic::query()->where('is_active', true)
            ->whereIn('id', DB::table('favorites')->select('clinic_id')
                ->where('user_id', $user->id)->whereNull('service_id'))
            ->orderBy('name')->orderBy('id')
            ->paginate(20, ['id','name','logo','cover_image','district','province'], 'page', $input['page'] ?? 1);

        return $this->response([
            'clinics' => $rows->items(),
            'pagination' => ['last_page' => $rows->lastPage()],
        ]);
    }

    public function favorite(Request $request, int $clinic): JsonResponse
    {
        $user = BookingFlow::user($request, 'customer');
        Clinic::whereKey($clinic)->where('is_active', true)->firstOrFail();
        abort_unless(Schema::hasTable('favorites'), 503, 'favorites_unavailable');
        return $this->response([
            'clinic_id' => $clinic,
            'favorite' => $this->favorites($user->id, $clinic)->exists(),
        ]);
    }

    public function saveFavorite(Request $request, int $clinic): JsonResponse
    {
        $user = BookingFlow::user($request, 'customer');
        abort_unless(Schema::hasTable('favorites'), 503, 'favorites_unavailable');
        $favorite = $request->validate(['favorite' => ['required', 'boolean']])['favorite'];
        $value = DB::transaction(function () use ($user, $clinic, $favorite) {
            // Lock a stable row to serialize save/remove requests for the same user.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            Clinic::whereKey($clinic)->where('is_active', true)->firstOrFail();
            $query = $this->favorites($user->id, $clinic);

            if (!$favorite) {
                $query->delete();
                return false;
            }
            if (!$query->exists()) {
                DB::table('favorites')->insert([
                    'user_id' => $user->id,
                    'clinic_id' => $clinic,
                    'service_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            return true;
        }, 3);

        return $this->response(['clinic_id' => $clinic, 'favorite' => $value]);
    }

    public function publicReviews(Request $request, int $clinic): JsonResponse
    {
        Clinic::whereKey($clinic)->where('is_active', true)->firstOrFail();
        return $this->readReviews($request, $clinic, true);
    }

    public function clinicReviews(Request $request, int $clinic): JsonResponse
    {
        BookingFlow::user($request, 'clinic', $clinic);
        return $this->readReviews($request, $clinic, false);
    }

    public function ownerReviews(Request $request, int $clinic): JsonResponse
    {
        BookingFlow::user($request, 'owner');
        Clinic::whereKey($clinic)->firstOrFail();

        return $this->readReviews($request, $clinic, false);
    }

    public function ownerReviewIndex(Request $request): JsonResponse
    {
        BookingFlow::user($request, 'owner');

        $filters = $request->validate(['clinic_id' => ['sometimes', 'integer', 'min:1']]);
        $clinic = isset($filters['clinic_id']) ? (int) $filters['clinic_id'] : null;

        return $this->readReviews($request, $clinic, false, includeClinic: true);
    }

    public function moderateReview(Request $request, int $review): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        abort_unless(Schema::hasColumn('reviews', 'moderation_hidden_at'), 503, 'review_moderation_not_ready');
        $input = $request->validate(['hidden' => ['required', 'boolean']]);
        $hidden = (bool) $input['hidden'];
        DB::transaction(function () use ($review, $actor, $hidden) {
            $scope = DB::table('reviews')->where('id', $review);
            $row = (clone $scope)->lockForUpdate()->first();
            abort_unless($row, 404);
            if (($row->moderation_hidden_at !== null) === $hidden) return;
            $scope->update([
                'moderation_hidden_at' => $hidden ? now()->utc() : null,
                'moderated_by' => $actor->id,
                'updated_at' => now()->utc(),
            ]);
            \App\Support\PlatformActivity::record((int) $actor->id, $review, $hidden ? 'review.hidden' : 'review.restored');
        }, 3);
        return $this->response(['id' => $review, 'hidden' => $hidden]);
    }

    private function readReviews(Request $request, ?int $clinic, bool $verifiedOnly, bool $includeClinic = false): JsonResponse
    {
        abort_unless(Schema::hasTable('reviews'), 503, 'reviews_unavailable');
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $columns = ['id', 'clinic_id', 'rating', 'comment', 'is_verified', 'created_at'];
        if (Schema::hasColumn('reviews', 'media')) {
            $columns[] = 'media';
        }
        if ($verifiedOnly) {
            \App\Support\CommunitySafety::ready();
            $columns[]='community_media_consent_at';
        }
        $canModerate = Schema::hasColumn('reviews', 'moderation_hidden_at');
        if ($canModerate) $columns[] = 'moderation_hidden_at';
        $rows = DB::table('reviews')
            ->when(Schema::hasColumn('reviews', 'booking_id'), function ($query) {
                $query->where(function ($scope) {
                    $scope->whereNull('reviews.booking_id')->orWhereExists(function ($booking) {
                        $booking->selectRaw('1')->from('clinic_booking_requests as visit')
                            ->whereColumn('visit.id', 'reviews.booking_id')
                            ->whereColumn('visit.clinic_id', 'reviews.clinic_id')
                            ->whereColumn('visit.user_id', 'reviews.user_id');
                    });
                });
            })
            ->when($verifiedOnly && $canModerate, fn ($query) => $query->whereNull('moderation_hidden_at'))
            ->when($clinic !== null, fn ($query) => $query->where('clinic_id', $clinic))
            ->whereBetween('rating', [1, 5])
            ->when($verifiedOnly, function ($query) use ($request) {
                $query->where('is_verified',true);
                \App\Support\CommunitySafety::filterReviewAuthors($query,$request->user('sanctum'),'reviews.user_id');
                \App\Support\CommunitySafety::filterClinics($query,$request->user('sanctum'),'reviews.clinic_id');
            })
            ->orderByDesc('id')
            ->paginate(20, $columns, 'page', $input['page'] ?? 1);

        $clinicNames = $includeClinic || $clinic === null
            ? Clinic::whereIn('id', $rows->getCollection()->pluck('clinic_id')->unique())->pluck('name', 'id')
            : collect();

        return $this->response([
            'clinic_id' => $clinic,
            'moderation_available' => $canModerate,
            'reviews' => $rows->getCollection()->map(fn ($row) => [
                'id' => (int) $row->id,
                'clinic_id' => (int) $row->clinic_id,
                ...(($includeClinic || $clinic === null) ? ['clinic_name' => $clinicNames->get($row->clinic_id)] : []),
                'rating' => (int) $row->rating,
                'hidden' => ($row->moderation_hidden_at ?? null) !== null,
                'comment' => $row->comment,
                'media' => (!$verifiedOnly || ($row->community_media_consent_at??null)!==null) ? (json_decode($row->media ?? '[]', true) ?? []) : [],
                'verified' => (bool) $row->is_verified,
                'created_at' => $row->created_at,
            ])->values()->all(),
            'page' => $rows->currentPage(),
            'has_more' => $rows->hasMorePages(),
            'total' => $rows->total(),
        ]);
    }
}

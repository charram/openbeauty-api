<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class NotificationCenterController extends Controller
{
    private const CATEGORIES = [
        'booking', 'payment', 'refund', 'complaint', 'dispute',
        'review', 'moderation', 'account', 'system',
    ];

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'category' => 'nullable|in:'.implode(',', self::CATEGORIES),
            'page' => 'sometimes|integer|min:1',
        ]);
        $query = $this->withReads((int) $request->user()->id);
        $summary = (clone $query)->selectRaw('events.category, count(*) as total, count(*) - count(COALESCE(fr.read_at, br.read_at)) as unread')
            ->groupBy('events.category')->get()->keyBy('category');
        $category = $input['category'] ?? null;
        if ($category !== null) {
            $query->where('events.category', $category);
        }
        $page = $query->orderByDesc('events.created_at')->orderByDesc('events.event_id')
            ->paginate(20, ['events.*', DB::raw('COALESCE(fr.read_at, br.read_at) as read_at')]);

        $counts = [];
        $unread = 0;
        foreach (self::CATEGORIES as $key) {
            $counts[$key] = (int) ($summary[$key]->total ?? 0);
            if ($category === null || $category === $key) {
                $unread += (int) ($summary[$key]->unread ?? 0);
            }
        }
        return $this->json([
            'contract_version' => 1,
            'counts' => $counts,
            'unread_total' => $unread,
            'events' => array_map(fn ($event) => [
                'event_id' => (int) $event->event_id,
                'booking_id' => $event->booking_id === null ? null : (int) $event->booking_id,
                'clinic_id' => $event->clinic_id === null ? null : (int) $event->clinic_id,
                'action' => $event->action,
                'category' => $event->category,
                'reference' => $event->reference,
                'occurred_at' => CarbonImmutable::parse($event->created_at, 'UTC')->toIso8601String(),
                'read_at' => $event->read_at,
                'requires_attention' => in_array($event->action, ['transfer_evidence_submitted', 'complaint.created', 'gateway_payment_review'], true),
            ], $page->items()),
            'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            ],
        ]);
    }

    public function read(Request $request, int $event): JsonResponse
    {
        $row = $this->withReads((int) $request->user()->id)->where('events.event_id', $event)->first(['events.*']);
        abort_unless($row, 404);
        $values = ['user_id' => $request->user()->id, 'read_at' => now()->utc()];
        if ($row->finance_id !== null) {
            DB::table('finance_activity_reads')->insertOrIgnore($values + ['event_id' => $row->finance_id]);
        } else {
            DB::table('booking_flow_reads')->insertOrIgnore($values + ['event_key' => $row->read_key]);
        }

        return $this->json(['event_id' => $event, 'read' => true]);
    }

    private function withReads(int $user): Builder
    {
        abort_unless(Schema::hasTable('finance_activity_reads') && Schema::hasTable('booking_flow_reads'), 503);
        $query = DB::query()->fromSub($this->events(), 'events')
            ->leftJoin('finance_activity_reads as fr', fn ($join) => $join->on('fr.event_id', '=', 'events.finance_id')->where('fr.user_id', $user))
            ->leftJoin('booking_flow_reads as br', function ($join) use ($user) {
                $join->where('br.user_id', $user)->whereRaw(
                    "br.event_key = COALESCE(events.read_key, 'finance_' || events.finance_id)"
                );
            });
        if (Schema::hasColumn('booking_flow_reads', 'dismissed_at')) {
            $query->whereNull('br.dismissed_at');
        }
        return $query;
    }

    private function events(): Builder
    {
        // Columns have a common type across the PostgreSQL UNION, including nullable IDs.
        $finance = DB::table('finance_order_events as e')
            ->join('finance_orders as f', 'f.id', '=', 'e.finance_order_id')
            ->whereIn('e.action', [
                'order_created', 'draft_terms_updated', 'order_repriced_after_agreement',
                'transfer_evidence_submitted', 'bank_credit_manually_verified', 'transfer_evidence_rejected',
                'refund_case_requested', 'refund_case_approved', 'refund_case_rejected', 'refund_case_recorded',
            ])
            ->selectRaw("e.id * 10 + 1 as event_id, e.id as finance_id, CAST(NULL AS text) as read_key,
                e.action, e.created_at, f.booking_id, f.clinic_id, CAST(f.reference AS text) as reference,
                CASE WHEN e.action LIKE 'refund_case_%' THEN 'refund' ELSE 'payment' END as category");

        $finance->unionAll(DB::table('booking_flow_events as e')
            ->join('clinic_booking_requests as b', 'b.id', '=', 'e.booking_id')
            ->whereNotIn('e.kind', ['visit_review_submitted'])
            ->selectRaw("e.id * 10 + 2, CAST(NULL AS bigint), e.event_key, e.kind, e.created_at,
                e.booking_id, b.clinic_id, '#' || e.booking_id,
                CASE WHEN e.kind = 'gateway_payment_review' THEN 'dispute'
                     WHEN e.kind LIKE 'gateway_%' OR e.kind LIKE 'clinic_transfer_%' OR e.kind = 'receipt_issued'
                       THEN 'payment' ELSE 'booking' END"));

        if (Schema::hasTable('booking_complaints')) {
            $finance->unionAll(DB::table('booking_complaints as c')
                ->join('clinic_booking_requests as b', 'b.id', '=', 'c.booking_id')
                ->selectRaw("c.id * 10 + 3, CAST(NULL AS bigint), 'center_complaint_' || c.id,
                    'complaint.created', c.created_at, c.booking_id, b.clinic_id, '#' || c.id, 'complaint'"));
        }
        if (Schema::hasTable('reviews')) {
            $finance->unionAll(DB::table('reviews as r')
                ->selectRaw("r.id * 10 + 4, CAST(NULL AS bigint), 'center_review_' || r.id,
                    'review.created', r.created_at, CAST(NULL AS bigint), r.clinic_id, '#' || r.id, 'review'"));
        }
        if (Schema::hasTable('clinic_access_events')) {
            $finance->unionAll(DB::table('clinic_access_events as a')
                ->selectRaw("a.id * 10 + 5, CAST(NULL AS bigint), 'center_access_' || a.id,
                    a.action, a.created_at, CAST(NULL AS bigint), a.clinic_id, '#' || a.user_id, 'account'"));
        }
        if (Schema::hasTable('platform_activity_events')) {
            $finance->unionAll(DB::table('platform_activity_events as p')
                ->selectRaw("p.id * 10 + 6, CAST(NULL AS bigint), 'center_platform_' || p.id,
                    p.action, p.created_at, CAST(NULL AS bigint), CAST(NULL AS bigint), '#' || p.record_id,
                    CASE WHEN p.action = 'review.hidden' OR (p.action LIKE 'catalog.%' AND p.action LIKE '%.reject%') THEN 'moderation'
                         WHEN p.action LIKE 'review.%' THEN 'review'
                         WHEN p.action LIKE 'clinic_invitation.%' OR p.action LIKE 'platform_owner.%' THEN 'account'
                         ELSE 'system' END"));
        }

        return $finance;
    }

    private function json(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }
}

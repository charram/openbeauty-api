<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\ClinicPushController;
use App\Support\BookingFlow;
use App\Support\ClinicPushControl;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OperationalConsoleController extends Controller
{
    public function roleAccess(Request $request): JsonResponse
    {
        BookingFlow::user($request, 'owner');

        $scopes = [
            'customer' => 'own_bookings',
            'clinic_admin' => 'active_clinic_membership',
            'super_admin' => 'platform_owner_only',
        ];
        $counts = User::query()->whereIn('role', array_keys($scopes))
            ->selectRaw('role, count(*) as total')->groupBy('role')->pluck('total', 'role');

        $roles = [];
        foreach ($scopes as $role => $scope) {
            $roles[] = [
                'role' => $role,
                'booking_scope' => $scope,
                'accounts' => (int) ($counts[$role] ?? 0),
                'super_admin_access' => $role === 'super_admin' ? 'owner_only' : 'denied',
            ];
        }

        return $this->respond(['roles' => $roles]);
    }

    public function users(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['nullable','string','max:100'],
            'role' => ['nullable','in:customer,clinic_admin,super_admin'],
            'page' => ['sometimes','integer','min:1'],
        ]);
        $query = User::query();
        if (!empty($input['role'])) {
            $query->where('role', $input['role']);
        }
        $term = trim($input['q'] ?? '');
        if ($term !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
            $query->where(function ($filter) use ($pattern, $term) {
                foreach (['name', 'email'] as $column) {
                    $filter->orWhereRaw("lower(coalesce($column, '')) LIKE ? ESCAPE '!'", [$pattern]);
                }
                if (ctype_digit($term) && (int) $term >= 1 && strlen($term) <= 18) {
                    $filter->orWhere('id', (int) $term);
                }
            });
        }
        $page = $query->orderByDesc('id')->paginate(
            25, ['id','name','email','role','created_at'], 'page', $input['page'] ?? 1
        );
        return $this->respond([
            'rows' => $page->getCollection()->map(fn ($user) => $user->only(['id','name','email','role','created_at']))->values(),
            'total' => $page->total(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    public function audit(Request $request): JsonResponse
    {
        $input = $request->validate([
            'source' => ['required','in:booking,finance,access,platform'],
            'page' => ['sometimes','integer','min:1'],
        ]);
        $booking = $input['source'] === 'booking';
        $access = $input['source'] === 'access';
        $table = match ($input['source']) {
            'booking' => 'booking_flow_events',
            'finance' => 'finance_order_events',
            'access' => 'clinic_access_events',
            'platform' => 'platform_activity_events',
        };
        abort_unless(Schema::hasTable($table), 503, 'event_log_not_ready');
        $page = DB::table($table)->orderByDesc('id')->paginate(30, [
            'id', $booking ? 'booking_id as record_id' : ($access ? 'clinic_id as record_id' : ($input['source'] === 'platform' ? 'record_id' : 'finance_order_id as record_id')),
            ...($access ? ['user_id','actor_id'] : ($input['source'] === 'platform' ? ['actor_id'] : [])),
            $booking ? 'kind as action' : 'action', 'created_at',
        ], 'page', $input['page'] ?? 1);

        return $this->respond([
            'rows' => $page->items(), 'total' => $page->total(), 'has_more' => $page->hasMorePages(),
        ]);
    }

    public function updatePush(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $data = $request->validate([
            'paused' => ['required', 'boolean'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        ClinicPushControl::save((int) $actor->id, (bool) $data['paused'], (int) $data['version']);

        return $this->settings();
    }

    public function updateBookingControl(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $data = $request->validate([
            'paused' => ['required', 'boolean'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        abort_unless(Schema::hasTable('platform_booking_control'), 503, 'booking_control_not_ready');
        DB::transaction(function () use ($actor, $data) {
            $scope = DB::table('platform_booking_control')->where('id', 1);
            $current = (clone $scope)->lockForUpdate()->first();
            abort_unless($current, 503, 'booking_control_not_ready');
            $paused = (bool) $data['paused'];
            if ((bool) $current->paused === $paused) {
                return;
            }
            abort_if((int) $current->version !== (int) $data['version'], 409, 'booking_control_changed');
            $scope->update(['paused' => $paused, 'version' => (int) $current->version + 1]);
            \App\Support\PlatformActivity::record((int) $actor->id, 1, $paused ? 'new_bookings.paused' : 'new_bookings.resumed');
        }, 3);
        return $this->settings();
    }

    public function updateFinanceControl(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $data = $request->validate([
            'field' => ['required', 'in:gateway_checkout_paused,booking_fee_enabled'],
            'value' => ['required', 'boolean'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        \App\Support\FinanceRuntimeControl::save((int) $actor->id, $data['field'],
            (bool) $data['value'], (int) $data['version']);
        return $this->settings();
    }

    public function readiness(): JsonResponse
    {
        $tables = [
            'booking_owner_notes', 'clinic_push_subscriptions', 'clinic_chat_messages',
            'booking_complaints', 'clinic_access_events', 'clinic_admin_invitations',
            'platform_activity_events', 'clinic_reference_options',
            'finance_bank_receipts', 'finance_gateway_receipts', 'finance_manual_clinic_payouts',
            'customer_saved_cards', 'service_categories',
        ];
        $columns = [
            'reviews' => ['booking_id', 'media', 'moderation_hidden_at'],
            'clinic_booking_requests' => ['customer_archived_at'],
            'payment_gateway_sessions' => ['saved_card_id'],
        ];
        $checks = [];
        foreach ($tables as $table) {
            $checks[] = ['name' => $table, 'ready' => Schema::hasTable($table)];
        }
        foreach ($columns as $table => $fields) {
            $exists = Schema::hasTable($table);
            foreach ($fields as $field) {
                $checks[] = ['name' => $table.'.'.$field, 'ready' => $exists && Schema::hasColumn($table, $field)];
            }
        }
        foreach (['platform_booking_control', 'clinic_push_control', 'finance_runtime_control'] as $table) {
            $checks[] = ['name' => $table, 'ready' => Schema::hasTable($table)
                && DB::table($table)->where('id', 1)->exists()];
        }
        $migrations = [
            'booking_owner_notes' => '2026_12_17_100000_create_booking_owner_notes.php',
            'reviews.booking_id' => '2026_12_17_110000_link_reviews_to_booking_visits.php',
            'clinic_push_subscriptions' => '2026_12_17_120000_create_clinic_push_subscriptions.php',
            'reviews.media' => '2026_12_17_130000_add_media_to_reviews.php',
            'clinic_booking_requests.customer_archived_at' => '2026_12_18_000000_add_customer_archive_to_bookings.php',
            'clinic_chat_messages' => '2026_12_18_010000_create_clinic_chat_messages.php',
            'booking_complaints' => '2026_12_18_020000_create_booking_complaints.php',
            'clinic_access_events' => '2026_12_18_030000_create_clinic_access_events.php',
            'clinic_push_control' => '2026_12_18_040000_create_clinic_push_control.php',
            'clinic_admin_invitations' => '2026_12_18_050000_add_clinic_invitations_and_review_moderation.php',
            'reviews.moderation_hidden_at' => '2026_12_18_050000_add_clinic_invitations_and_review_moderation.php',
            'platform_activity_events' => '2026_12_18_060000_create_platform_activity_events.php',
            'platform_booking_control' => '2026_12_18_060000_create_platform_activity_events.php',
            'clinic_reference_options' => '2026_12_18_070000_create_clinic_reference_options.php',
        ];
        return $this->respond(['checks' => array_map(static fn ($check) => [
            ...$check, 'migration' => $migrations[$check['name']] ?? null,
        ], $checks)]);
    }

    public function settings(): JsonResponse
    {
        $state = ClinicPushControl::state();
        $paused = (bool) ($state?->paused ?? false);
        $providerReady = ClinicPushController::providerConfigured();
        $finance = \App\Support\FinanceRuntimeControl::state();
        $booking = Schema::hasTable('platform_booking_control')
            ? DB::table('platform_booking_control')->where('id', 1)->first() : null;
        return $this->respond([
            'timezone' => config('app.timezone'),
            'payment_gateway_enabled' => config('payment_gateway.enabled') === true,
            'payment_gateway_mode' => config('payment_gateway.mode') === 'live' ? 'live' : 'sandbox',
            'clinic_push_enabled' => $providerReady && !$paused,
            'clinic_push_provider_ready' => $providerReady,
            'clinic_push_paused' => $paused,
            'clinic_push_version' => $state ? (int) $state->version : null,
            'new_bookings_paused' => (bool) ($booking?->paused ?? false),
            'booking_control_version' => $booking ? (int) $booking->version : null,
            'booking_fee_enabled' => \App\Support\FinanceRuntimeControl::feeEnabled($finance),
            'gateway_checkout_paused' => (bool) ($finance?->gateway_checkout_paused ?? false),
            'finance_control_version' => $finance ? (int) $finance->version : null,
        ]);
    }

    private function respond(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control','no-store, private');
    }
}

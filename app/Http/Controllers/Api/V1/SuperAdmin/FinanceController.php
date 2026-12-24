<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\FinanceMoney;
use App\Support\SuperAdminAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FinanceController extends Controller
{
    private function authorize(Request $request): void
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_unless(SuperAdminAccess::allows(User::find($user->getAuthIdentifier())), 403);
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('finance_orders') && Schema::hasTable('finance_order_events'), 503, 'finance_schema_not_ready');
    }

    private function keys(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->all()), $allowed)) {
            throw ValidationException::withMessages(['request' => 'unsupported_finance_fields']);
        }
    }

    private function response(array $data, int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data], $status)->header('Cache-Control', 'no-store, private');
    }

    private function row(object $row): array
    {
        $result = (array) $row;
        foreach (['id', 'booking_id', 'user_id', 'clinic_id', 'amount_satang', 'commission_basis_points', 'commission_satang', 'gateway_fee_satang', 'clinic_payable_satang', 'version', 'created_by'] as $key) {
            $result[$key] = $result[$key] === null ? null : (int) $result[$key];
        }
        foreach (['created_at', 'updated_at'] as $key) {
            $result[$key] = CarbonImmutable::parse($row->$key, 'UTC')->toIso8601String();
        }
        $result['pricing_snapshot'] = json_decode($row->pricing_snapshot, true, 512, JSON_THROW_ON_ERROR);
        // No provider has been integrated. A draft is never evidence of paid money.
        $result['payout_approval_available'] = false;
        $result['clinic_paid_satang'] = isset($row->clinic_paid_satang) ? (int) $row->clinic_paid_satang : null;
        $result['payment_channel'] = $row->gateway_provider ?? (isset($row->bank_receipt_id) ? 'bank' : null);
        return $result;
    }

    private function event(int $order, int $actor, string $action, ?array $before, array $after): void
    {
        DB::table('finance_order_events')->insert([
            'finance_order_id' => $order, 'actor_id' => $actor, 'action' => $action,
            'before_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_values' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now()->utc(),
        ]);
    }

    public function overview(Request $request)
    {
        $this->authorize($request);
        $this->ready();
        return $this->response([
            'as_of' => now()->toIso8601String(), 'currency' => 'THB', 'unit' => 'satang',
            'scope' => 'finance_order_drafts', 'funds_flow' => 'company_receives_then_pays_clinic',
            'provider_connected' => false, 'collection_enabled' => false, 'payout_enabled' => false,
            'orders_total' => DB::table('finance_orders')->count(),
            'unpaid_orders_total' => DB::table('finance_orders')->where('payment_status', 'unpaid')->count(),
            'unpaid_quoted_amount_satang' => (int) DB::table('finance_orders')->where('payment_status', 'unpaid')->sum('amount_satang'),
            'orders_missing_terms' => DB::table('finance_orders')->whereNull('commission_basis_points')->whereNull('commission_satang')->count(),
            'received_amount_satang' => null, 'bank_received_amount_satang' => null,
            'platform_revenue_satang' => null, 'clinic_paid_amount_satang' => null,
        ]);
    }

    public function index(Request $request)
    {
        $this->authorize($request);
        $this->ready();
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'clinic_id' => ['nullable', 'integer', 'exists:clinics,id'],
            'q' => ['nullable', 'string', 'max:100'],
            'needs_review' => ['sometimes', 'boolean'],
            'payout_scope' => ['nullable', 'in:awaiting,recorded'],
            'channel' => ['nullable', 'in:all,bank,omise,paypal'],
            'status' => ['nullable', 'in:all,unpaid,pending,paid,failed,refunded'],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $query = DB::table('finance_orders')->leftJoin('clinics', 'clinics.id', '=', 'finance_orders.clinic_id')
            ->select('finance_orders.*', 'clinics.name as clinic_name');
        $scope = $data['payout_scope'] ?? null;
        $channel = $data['channel'] ?? 'all';
        $payoutsReady = Schema::hasTable('finance_manual_clinic_payouts');
        $gatewayReady = Schema::hasTable('finance_gateway_receipts');
        $bankReady = Schema::hasTable('finance_bank_receipts');
        if ($payoutsReady) {
            $query->leftJoin('finance_manual_clinic_payouts as payout', function ($join) {
                $join->on('payout.finance_order_id', '=', 'finance_orders.id')
                    ->on('payout.clinic_id', '=', 'finance_orders.clinic_id');
            })->addSelect('payout.status as clinic_payout_status', 'payout.amount_satang as clinic_paid_satang');
        } elseif ($scope !== null) {
            abort(503, 'manual_payout_schema_required');
        }
        if ($gatewayReady) {
            $query->leftJoin('finance_gateway_receipts as gateway_receipt', 'gateway_receipt.finance_order_id', '=', 'finance_orders.id')
                ->addSelect('gateway_receipt.provider as gateway_provider');
        }
        if ($bankReady) {
            $query->leftJoinSub(DB::table('finance_bank_receipts')->select('finance_order_id')->selectRaw('MAX(id) as receipt_id, SUM(amount_satang) as total_satang')->groupBy('finance_order_id'),'bank_totals','bank_totals.finance_order_id','=','finance_orders.id')->leftJoin('finance_bank_receipts as bank_receipt','bank_receipt.id','=','bank_totals.receipt_id')
                ->addSelect('bank_receipt.id as bank_receipt_id');
        }
        if ($channel === 'bank') {
            abort_unless($bankReady, 503, 'bank_receipts_not_ready');
            $query->whereNotNull('bank_receipt.id');
        } elseif ($channel !== 'all') {
            abort_unless($gatewayReady, 503, 'gateway_receipts_not_ready');
            $query->where('gateway_receipt.provider', $channel);
        }
        if ($scope === 'recorded') {
            $query->whereIn('payout.status', ['transfer_recorded', 'clinic_confirmed_received']);
        }
        if ($scope === 'awaiting') {
            abort_unless($bankReady && $gatewayReady
                && Schema::hasTable('finance_transfer_evidence')
                && Schema::hasTable('clinic_payout_accounts'), 503, 'payout_queue_not_ready');
            $query->join('clinic_booking_requests as booking', function ($join) {
                $join->on('booking.id', '=', 'finance_orders.booking_id')
                    ->on('booking.clinic_id', '=', 'finance_orders.clinic_id')
                    ->on('booking.user_id', '=', 'finance_orders.user_id');
            })->where('booking.status', 'confirmed')
                ->where('finance_orders.payment_status', 'paid')
                ->where('finance_orders.currency', 'THB')
                ->where('finance_orders.amount_satang', '>', 0)
                ->whereNull('payout.id')
                ->whereExists(fn ($account) => $account->selectRaw('1')->from('clinic_payout_accounts as account')
                    ->whereColumn('account.clinic_id', 'finance_orders.clinic_id'))
                ->where(function ($money) {
                    $money->where(function ($gateway) {
                        $gateway->where('gateway_receipt.status', 'captured')
                            ->whereNotNull('gateway_receipt.settled_at')
                            ->where('gateway_receipt.currency', 'THB')
                            ->whereColumn('gateway_receipt.amount_satang', 'finance_orders.amount_satang');
                    })->orWhere(function ($bank) {
                        $bank->whereNull('gateway_receipt.id')
                            ->whereNotNull('bank_receipt.credited_at')
                            ->whereNotNull('bank_receipt.verified_at')
                            ->whereColumn('bank_totals.total_satang', 'finance_orders.amount_satang')
                            ->whereExists(function ($proof) {
                                $proof->selectRaw('1')->from('finance_transfer_evidence as proof')
                                    ->whereColumn('proof.finance_order_id', 'finance_orders.id')
                                    ->whereColumn('proof.id', 'bank_receipt.evidence_id')
                                    ->whereColumn('proof.recipient_fingerprint', 'bank_receipt.account_fingerprint')
                                    ->where('proof.status', 'approved')
                                    ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('finance_transfer_evidence as newer')
                                        ->whereColumn('newer.finance_order_id', 'proof.finance_order_id')
                                        ->whereColumn('newer.id', '>', 'proof.id'));
                            });
                    });
                });
            if (Schema::hasTable('finance_refund_cases')) {
                $query->whereNotExists(fn ($refund) => $refund->selectRaw('1')->from('finance_refund_cases as refund')
                    ->whereColumn('refund.finance_order_id', 'finance_orders.id')
                    ->whereIn('refund.status', ['requested', 'approved', 'recorded']));
            }
        }

        $needsReview = (bool) ($data['needs_review'] ?? false);
        if ($needsReview) {
            abort_unless(Schema::hasTable('finance_gateway_receipts')
                && Schema::hasTable('payment_gateway_sessions'), 503, 'gateway_review_not_ready');
            $query->where(function ($scope) {
                $scope->whereExists(function ($receipts) {
                    $receipts->selectRaw('1')->from('finance_gateway_receipts as receipt')
                        ->whereColumn('receipt.finance_order_id', 'finance_orders.id')
                        ->where('receipt.status', 'needs_review');
                })->orWhereExists(function ($sessions) {
                    $sessions->selectRaw('1')->from('payment_gateway_sessions as gateway_session')
                        ->whereColumn('gateway_session.finance_order_id', 'finance_orders.id')
                        ->where('gateway_session.mode', 'live')
                        ->where('gateway_session.state', 'needs_review');
                });
            });
        }
        if (isset($data['clinic_id'])) { $query->where('finance_orders.clinic_id', $data['clinic_id']); }
        if (($data['status'] ?? 'all') !== 'all') { $query->where('finance_orders.payment_status', $data['status']); }
        if (isset($data['from'], $data['to'])) {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], 'Asia/Bangkok')->utc();
            $to = CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], 'Asia/Bangkok')->addDay()->utc();
            $query->where('finance_orders.created_at', '>=', $from->format('Y-m-d H:i:s'))
                ->where('finance_orders.created_at', '<', $to->format('Y-m-d H:i:s'));
        }
        $term = mb_strtolower(trim($data['q'] ?? ''));
        if ($term !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
            $offer = match (DB::connection()->getDriverName()) {
                'pgsql' => "(finance_orders.pricing_snapshot::jsonb ->> 'offer_name')",
                'sqlite' => "json_extract(finance_orders.pricing_snapshot, '$.offer_name')",
                default => throw new \RuntimeException('Unsupported finance database'),
            };
            $query->where(function ($q) use ($pattern, $offer) {
                $q->whereRaw("LOWER(COALESCE(CAST(finance_orders.reference AS text), '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(clinics.name, '')) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE($offer, '')) LIKE ? ESCAPE '!'", [$pattern]);
            });
        }
        $page = $query->orderByDesc('finance_orders.id')->paginate((int) ($data['per_page'] ?? 20));
        return $this->response([
            'orders' => array_map(fn ($row) => $this->row($row), $page->items()),
            'needs_review' => $needsReview,
            'payout_scope' => $scope,
            'channel' => $channel,
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, int $order)
    {
        $this->authorize($request);
        $this->ready();
        $row = DB::table('finance_orders')->where('id', $order)->first();
        abort_unless($row, 404);
        $events = DB::table('finance_order_events')->where('finance_order_id', $order)->orderByDesc('id')->limit(100)->get()->map(function ($event) {
            return ['id' => (int) $event->id, 'actor_id' => (int) $event->actor_id, 'action' => $event->action,
                'before_values' => $event->before_values === null ? null : json_decode($event->before_values, true, 512, JSON_THROW_ON_ERROR),
                'after_values' => json_decode($event->after_values, true, 512, JSON_THROW_ON_ERROR), 'created_at' => $event->created_at];
        });
        return $this->response(['order' => $this->row($row), 'events' => $events]);
    }

    public function store(Request $request)
    {
        $this->authorize($request);
        $this->ready();
        $this->keys($request, ['booking_id']);
        $data = $request->validate(['booking_id' => ['required', 'integer', 'exists:clinic_booking_requests,id']]);
        [$row, $created] = DB::transaction(function () use ($data, $request) {
            // Every concurrent create for this booking serializes on the same existing row.
            $booking = DB::table('clinic_booking_requests')->where('id', $data['booking_id'])->lockForUpdate()->first();
            abort_unless($booking, 404);
            $existing = DB::table('finance_orders')->where('booking_id', $booking->id)->first();
            if ($existing) { return [$existing, false]; }
            if(\App\Support\BookingFlow::enabled()){abort(409,'customer_agreement_required');}
            abort_if(in_array($booking->status, ['cancelled', 'rejected'], true), 409, 'booking_not_payable');
            $amount = FinanceMoney::fromBookingPrice($booking->quoted_price);
            // Historical bookings only saved a final quote. Never invent missing discount details.
            $snapshot = [
                'basis' => 'saved_booking_quote', 'booking_id' => (int) $booking->id,
                'clinic_id' => (int) $booking->clinic_id, 'user_id' => (int) $booking->user_id,
                'offer_kind' => $booking->offer_kind, 'offer_id' => (string) $booking->offer_id,
                'offer_name' => $booking->offer_name, 'quoted_price_baht' => (string) $booking->quoted_price,
                'amount_satang' => $amount, 'currency' => 'THB',
                'discount_breakdown' => null, 'original_list_price_satang' => null,
            ];
            $id = DB::table('finance_orders')->insertGetId([
                'reference' => (string) Str::uuid(), 'booking_id' => $booking->id, 'user_id' => $booking->user_id,
                'clinic_id' => $booking->clinic_id, 'currency' => 'THB', 'amount_satang' => $amount,
                'pricing_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'payment_status' => 'unpaid',
                'version' => 0, 'created_by' => $request->user()->id, 'created_at' => now()->utc(), 'updated_at' => now()->utc(),
            ]);
            $this->event($id, (int) $request->user()->id, 'order_created', null, $snapshot);
            return [DB::table('finance_orders')->where('id', $id)->first(), true];
        });
        return $this->response(['order' => $this->row($row), 'created' => $created], $created ? 201 : 200);
    }

    public function terms(Request $request, int $order)
    {
        $this->authorize($request);
        $this->ready();
        $this->keys($request, ['version', 'commission_basis_points', 'gateway_fee_payer']);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'commission_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
            'gateway_fee_payer' => ['required', 'in:platform,clinic'],
        ]);
        $row = DB::transaction(function () use ($request, $order, $data) {
            $row = DB::table('finance_orders')->where('id', $order)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if(\App\Support\FixedBookingFee::fromSnapshot(json_decode($row->pricing_snapshot,true))!==null,409,'fixed_fee_terms_locked_reoffer_required');
            abort_if($row->payment_status !== 'unpaid', 409, 'paid_order_terms_are_locked');
            abort_if((int) $row->version !== (int) $data['version'], 409, 'finance_order_changed');
            $fields = ['commission_basis_points', 'commission_satang', 'gateway_fee_payer', 'version'];
            $before = array_intersect_key($this->row($row), array_flip($fields));
            $after = [
                'commission_basis_points' => (int) $data['commission_basis_points'],
                'commission_satang' => FinanceMoney::commission((int) $row->amount_satang, (int) $data['commission_basis_points']),
                'gateway_fee_payer' => $data['gateway_fee_payer'], 'version' => (int) $row->version + 1,
            ];
            $changed = DB::table('finance_orders')->where('id', $order)->where('version', $data['version'])
                ->update($after + ['updated_at' => now()->utc()]);
            abort_unless($changed === 1, 409, 'finance_order_changed');
            $this->event($order, (int) $request->user()->id, 'draft_terms_updated', $before, $after);
            return DB::table('finance_orders')->where('id', $order)->first();
        });
        return $this->response(['order' => $this->row($row)]);
    }
}

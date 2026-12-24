<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use App\Support\ProviderRefundCases;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RefundCaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->ready();
        $input = $request->validate([
            'status' => 'nullable|in:requested,approved,rejected,recorded',
            'page' => 'sometimes|integer|min:1',
        ]);
        $page = DB::table('finance_refund_cases as cases')
            ->join('finance_orders as orders', 'orders.id', '=', 'cases.finance_order_id')
            ->when($input['status'] ?? null, fn ($query, $status) => $query->where('cases.status', $status))
            ->orderByDesc('cases.id')
            ->paginate(20, ['cases.*', 'orders.reference as order_reference', 'orders.booking_id']);

        return $this->result([
            'rows' => $page->items(), 'page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $this->ready();
        $input = $request->validate([
            'order_reference' => 'required|uuid',
            'reason' => 'required|string|min:3|max:500',
        ]);
        $id = DB::transaction(function () use ($input, $actor) {
            $order = DB::table('finance_orders')->where('reference', trim($input['order_reference']))->lockForUpdate()->first();
            abort_unless($order, 404, 'finance_order_not_found');

            $existing = DB::table('finance_refund_cases')->where('finance_order_id', $order->id)->first();
            if ($existing) {
                abort_unless($existing->reason === $input['reason'], 409, 'refund_case_already_exists');
                return $existing->id;
            }

            abort_unless($order->payment_status === 'paid' && $order->currency === 'THB' && $order->amount_satang > 0, 409, 'paid_order_required');
            $gateway = Schema::hasTable('finance_gateway_receipts')
                ? DB::table('finance_gateway_receipts')->where('finance_order_id', $order->id)->first() : null;
            $bank = Schema::hasTable('finance_bank_receipts')
                ? DB::table('finance_bank_receipts')->where('finance_order_id', $order->id)->selectRaw('SUM(amount_satang) as amount_satang')->havingRaw('COUNT(*) > 0')->first() : null;
            abort_unless(($gateway !== null) !== ($bank !== null), 409, 'verified_receipt_required');
            $channel = $gateway?->provider ?? 'bank';
            $receipt = $gateway ?? $bank;
            abort_unless(in_array($channel, ['omise', 'paypal', 'bank'], true)
                && (int) $receipt->amount_satang >= (int) $order->amount_satang, 409, 'receipt_mismatch');

            $id = DB::table('finance_refund_cases')->insertGetId([
                'finance_order_id' => $order->id, 'amount_satang' => $receipt->amount_satang,
                'channel' => $channel, 'status' => 'requested', 'reason' => $input['reason'],
                'created_at' => now()->utc(), 'updated_at' => now()->utc(),
            ]);
            $this->audit((int) $order->id, (int) $actor->id, (int) $id, null, 'requested');
            return $id;
        }, 3);

        return $this->result(['case_id' => (int) $id]);
    }

    public function transition(Request $request, int $case): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $this->ready();
        if (in_array($request->input('status'), ['provider_submit', 'provider_sync'], true)) {
            abort_unless(Schema::hasColumn('finance_refund_cases', 'provider_operation_id'),
                503, 'provider_refund_schema_required');
            $providerInput = $request->validate([
                'status' => 'required|in:provider_submit,provider_sync',
                'provider_refund_id' => 'prohibited_unless:status,provider_sync|nullable|string|max:100',
            ]);

            return $this->result($providerInput['status'] === 'provider_submit'
                ? ProviderRefundCases::submit($case, (int) $actor->id)
                : ProviderRefundCases::sync($case, (int) $actor->id, $providerInput['provider_refund_id'] ?? null));
        }

        $input = $request->validate([
            'status' => 'required|in:approved,rejected,recorded',
            'decision_note' => 'required_if:status,rejected|prohibited_unless:status,rejected|nullable|string|min:3|max:500',
            'refund_reference' => 'required_if:status,recorded|prohibited_unless:status,recorded|nullable|string|max:100|regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/D',
        ]);
        try {
            DB::transaction(function () use ($input, $case, $actor) {
                $query = DB::table('finance_refund_cases')->where('id', $case);
                $hint = (clone $query)->first(['finance_order_id']);
                abort_unless($hint, 404);
                // Serialize finance decisions with the manual clinic payout writer.
                $order = DB::table('finance_orders')->where('id', $hint->finance_order_id)->lockForUpdate()->first();
                abort_unless($order, 404);
                $row = (clone $query)->lockForUpdate()->first();
                abort_unless($row, 404);
                $status = $input['status'];
                $note = $input['decision_note'] ?? null;
                $reference = $input['refund_reference'] ?? null;
                if ($row->status === $status && $row->decision_note === $note && $row->refund_reference === $reference) {
                    return;
                }
                $from = $status === 'recorded' ? 'approved' : 'requested';
                abort_unless($row->status === $from, 409, 'refund_case_status_changed');
                if ($status === 'approved') {
                    abort_unless($order->payment_status === 'paid', 409, 'paid_order_required');
                    $hasPayout = Schema::hasTable('finance_manual_clinic_payouts')
                        && DB::table('finance_manual_clinic_payouts')
                            ->where('finance_order_id', $order->id)->exists();
                    abort_if($hasPayout, 409, 'recorded_payout_requires_refund_reconciliation');
                }
                abort_if($status === 'recorded' && ($row->provider_operation_id ?? null) !== null,
                    409, 'provider_refund_verification_required');
                $query->update([
                    'status' => $status, 'decision_note' => $note, 'refund_reference' => $reference,
                    'updated_at' => now()->utc(),
                ]);
                $this->audit((int) $row->finance_order_id, (int) $actor->id, $case, $from, $status);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'refund_reference_already_recorded');
        }

        return $this->result(['case_id' => $case]);
    }

    private function audit(int $order, int $actor, int $case, ?string $from, string $status): void
    {
        DB::table('finance_order_events')->insert([
            'finance_order_id' => $order, 'actor_id' => $actor, 'action' => 'refund_case_'.$status,
            'before_values' => $from === null ? null : json_encode(['status' => $from], JSON_THROW_ON_ERROR),
            'after_values' => json_encode(['refund_case_id' => $case, 'status' => $status], JSON_THROW_ON_ERROR),
            'created_at' => now()->utc(),
        ]);
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('finance_refund_cases'), 503, 'refund_cases_schema_required');
    }

    private function result(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }
}

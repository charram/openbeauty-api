<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProviderRefundCases
{
    public static function submit(int $caseId, int $actorId): array
    {
        [$receipt, $operation] = self::locked($caseId, function ($order, $case, $receipt) {
            abort_if($case->provider_operation_id !== null, 409, 'check_existing_refund_before_retry');
            abort_unless(GatewayPayments::mode() === 'live' && GatewayPayments::ready($receipt->provider),
                503, 'live_refund_provider_not_ready');
            $operation = (string) Str::uuid();
            DB::table('finance_refund_cases')->where('id', $case->id)->update([
                'provider_operation_id' => $operation,
                'updated_at' => now()->utc(),
            ]);
            return [$receipt, $operation];
        });

        $id = ProviderRefunds::submit($receipt, $operation);

        self::locked($caseId, function ($order, $case) use ($operation, $id) {
            abort_unless($case->provider_operation_id === $operation
                && ($case->provider_refund_id === null || $case->provider_refund_id === $id),
                409, 'refund_operation_changed');
            DB::table('finance_refund_cases')->where('id', $case->id)->update([
                'provider_refund_id' => $id,
                'updated_at' => now()->utc(),
            ]);
        });

        return self::sync($caseId, $actorId);
    }

    public static function sync(int $caseId, int $actorId, ?string $reference = null): array
    {
        [$receipt, $operation, $id] = self::locked($caseId, function ($order, $case, $receipt) use ($reference) {
            abort_unless(is_string($case->provider_operation_id), 409, 'refund_not_submitted');
            abort_if($reference !== null && $case->provider_refund_id !== null
                && $reference !== $case->provider_refund_id, 409, 'refund_reference_mismatch');
            $id = $case->provider_refund_id ?? $reference;
            abort_unless(is_string($id), 409, 'provider_refund_reference_required');
            return [$receipt, $case->provider_operation_id, $id];
        });

        $status = ProviderRefunds::verify($receipt, $id, $operation);

        return self::locked($caseId, function ($order, $case) use ($status, $operation, $id, $actorId) {
            abort_unless($case->provider_operation_id === $operation
                && ($case->provider_refund_id === null || $case->provider_refund_id === $id),
                409, 'refund_operation_changed');
            $changes = ['provider_refund_id' => $id, 'updated_at' => now()->utc()];
            if ($status === 'confirmed') {
                $changes += ['status' => 'recorded', 'refund_reference' => $id];
                DB::table('finance_orders')->where('id', $order->id)->update([
                    'payment_status' => 'refunded',
                    'version' => (int) $order->version + 1,
                    'updated_at' => now()->utc(),
                ]);
                DB::table('finance_gateway_receipts')->where('finance_order_id', $order->id)->update([
                    'status' => 'refunded',
                    'updated_at' => now()->utc(),
                ]);
                DB::table('finance_order_events')->insert([
                    'finance_order_id' => $order->id,
                    'actor_id' => $actorId,
                    'action' => 'refund_case_recorded',
                    'before_values' => json_encode(['status' => 'approved'], JSON_THROW_ON_ERROR),
                    'after_values' => json_encode([
                        'status' => 'recorded', 'refund_case_id' => $case->id,
                        'amount_satang' => $case->amount_satang, 'provider_refund_id' => $id,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now()->utc(),
                ]);
            }
            DB::table('finance_refund_cases')->where('id', $case->id)->update($changes);
            return ['case_id' => $case->id, 'provider_status' => $status, 'provider_refund_id' => $id];
        });
    }

    private static function locked(int $caseId, Closure $action): mixed
    {
        return DB::transaction(function () use ($caseId, $action) {
            $query = DB::table('finance_refund_cases')->where('id', $caseId);
            $orderId = (clone $query)->value('finance_order_id');
            abort_unless($orderId !== null, 404);
            $order = DB::table('finance_orders')->where('id', $orderId)->lockForUpdate()->first();
            $case = $query->lockForUpdate()->first();
            abort_unless($case && $order && $case->status === 'approved'
                && $order->payment_status === 'paid' && $order->currency === 'THB',
                409, 'approved_paid_refund_case_required');
            $receipt = GatewayLedger::receipt((int) $orderId);
            abort_unless($receipt && $receipt->provider === $case->channel
                && in_array($case->channel, ['omise', 'paypal'], true)
                && (int) $case->amount_satang === (int) $receipt->amount_satang
                && (int) $case->amount_satang === (int) $order->amount_satang
                && (int) $case->amount_satang > 0,
                409, 'gateway_refund_receipt_mismatch');
            return $action($order, $case, $receipt);
        }, 3);
    }
}

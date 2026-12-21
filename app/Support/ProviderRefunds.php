<?php

namespace App\Support;

final class ProviderRefunds
{
    /**
     * The caller must persist the operation ID and reserve the order before
     * issuing this request. An ambiguous Omise request must be reconciled.
     */
    public static function submit(object $receipt, string $operationId): string
    {
        self::validateReceipt($receipt);
        $capture = rawurlencode($receipt->capture_id);
        if ($receipt->provider === 'omise') {
            $refund = GatewayPayments::omise('charges/'.$capture.'/refunds', [
                'amount' => (int) $receipt->amount_satang,
                'metadata' => ['openbeauty_refund_operation' => $operationId],
            ]);
        } else {
            $refund = GatewayPayments::paypal('v2/payments/captures/'.$capture.'/refund', [
                'amount' => [
                    'currency_code' => 'THB',
                    'value' => self::decimal((int) $receipt->amount_satang),
                ],
                'invoice_id' => $operationId,
            ], $operationId);
        }

        $id = $refund['id'] ?? null;
        abort_unless(is_string($id) && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $id) === 1,
            502, 'provider_refund_reference_unconfirmed');

        return $id;
    }

    public static function verify(object $receipt, string $id, string $operationId): string
    {
        self::validateReceipt($receipt);
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $id) === 1, 422, 'invalid_refund_reference');
        if ($receipt->provider === 'omise') {
            $refund = GatewayPayments::omise(
                'charges/'.rawurlencode($receipt->capture_id).'/refunds/'.rawurlencode($id),
            );
            $charge = $refund['charge'] ?? null;
            $chargeId = is_array($charge) ? ($charge['id'] ?? null) : $charge;
            abort_unless(($refund['id'] ?? null) === $id
                && ($refund['livemode'] ?? null) === true
                && $chargeId === $receipt->capture_id
                && ($refund['currency'] ?? null) === 'THB'
                && ($refund['amount'] ?? null) === (int) $receipt->amount_satang
                && ($refund['metadata']['openbeauty_refund_operation'] ?? null) === $operationId,
                409, 'provider_refund_mismatch');

            return ($refund['status'] ?? null) === 'closed' ? 'confirmed' : 'unconfirmed';
        }

        $refund = GatewayPayments::paypal('v2/payments/refunds/'.rawurlencode($id));
        $captureUrl = 'https://api-m.paypal.com/v2/payments/captures/'.rawurlencode($receipt->capture_id);
        $captureMatched = false;
        foreach ($refund['links'] ?? [] as $link) {
            if (($link['rel'] ?? null) === 'up' && (
                ($link['href'] ?? null) === $captureUrl
                || ($link['href'] ?? null) === str_replace('https://api-m.paypal.com/', 'https://api.paypal.com/', $captureUrl)
            )) {
                $captureMatched = true;
                break;
            }
        }
        abort_unless($captureMatched
            && ($refund['id'] ?? null) === $id
            && ($refund['invoice_id'] ?? null) === $operationId
            && ($refund['amount']['currency_code'] ?? null) === 'THB'
            && ($refund['amount']['value'] ?? null) === self::decimal((int) $receipt->amount_satang),
            409, 'provider_refund_mismatch');

        return match ($refund['status'] ?? null) {
            'COMPLETED' => 'confirmed',
            'FAILED', 'CANCELLED' => 'failed',
            default => 'unconfirmed',
        };
    }

    private static function validateReceipt(object $receipt): void
    {
        abort_unless(GatewayPayments::mode() === 'live', 409, 'live_receipt_requires_live_provider');
        abort_unless(in_array($receipt->provider, ['omise', 'paypal'], true)
            && is_string($receipt->capture_id) && $receipt->capture_id !== ''
            && $receipt->currency === 'THB' && (int) $receipt->amount_satang > 0,
            409, 'verified_gateway_receipt_required');
    }

    private static function decimal(int $satang): string
    {
        return sprintf('%d.%02d', intdiv($satang, 100), $satang % 100);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use App\Support\GatewayLedger;
use App\Support\GatewayPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class PaymentDisputeController extends Controller
{
    public function paypalIndex(Request $request, int $order): JsonResponse
    {
        $capture = $this->paypalCapture($request, $order);
        $query = http_build_query(['disputed_transaction_id' => $capture]);
        $response = GatewayPayments::paypal('v1/customer/disputes?'.$query);
        $ids = array_column($response['items'] ?? [], 'dispute_id');

        return $this->result(['dispute_ids' => $ids]);
    }

    public function paypalShow(Request $request, int $order, string $dispute): JsonResponse
    {
        $capture = $this->paypalCapture($request, $order);
        $details = $this->paypalDetails($capture, $dispute);

        return $this->result([
            'dispute_id' => $details['dispute_id'],
            'status' => $details['status'] ?? null,
            'reason' => $details['reason'] ?? null,
            'seller_response_due_date' => $details['seller_response_due_date'] ?? null,
            'dispute_amount' => $details['dispute_amount'] ?? null,
            'text_evidence_types' => $this->textEvidenceTypes($details),
        ]);
    }

    public function paypalEvidence(Request $request, int $order, string $dispute): JsonResponse
    {
        $capture = $this->paypalCapture($request, $order);
        $input = $request->validate([
            'evidence_type' => 'required|in:OTHER,PROOF_OF_FULFILLMENT',
            'notes' => 'required|string|max:1000',
        ]);
        $details = $this->paypalDetails($capture, $dispute);
        abort_unless(in_array($input['evidence_type'], $this->textEvidenceTypes($details), true), 409, 'provider_evidence_not_requested');

        GatewayPayments::paypal(
            'v1/customer/disputes/'.rawurlencode($dispute).'/provide-evidence',
            ['evidences' => [$input]],
        );

        return $this->result(['submitted' => true, 'dispute_id' => $dispute]);
    }

    public function omiseIndex(Request $request, int $order): JsonResponse
    {
        $chargeId = $this->omiseCapture($request, $order);
        $charge = GatewayPayments::omise('charges/'.rawurlencode($chargeId));
        abort_unless(($charge['id'] ?? null) === $chargeId && ($charge['livemode'] ?? null) === true,
            502, 'provider_charge_mismatch');
        $dispute = $charge['dispute'] ?? null;
        $id = is_array($dispute) ? ($dispute['id'] ?? null) : $dispute;

        return $this->result(['dispute_ids' => is_string($id) ? [$id] : []]);
    }

    public function omiseShow(Request $request, int $order, string $dispute): JsonResponse
    {
        $details = $this->omiseDetails($request, $order, $dispute);

        return $this->result([
            'dispute_id' => $details['id'],
            'status' => $details['status'] ?? null,
            'reason' => $details['reason_code'] ?? null,
            'amount_satang' => $details['amount'] ?? null,
            'currency' => $details['currency'] ?? null,
            'document_count' => $details['documents']['total'] ?? null,
            'closed_at' => $details['closed_at'] ?? null,
        ]);
    }

    public function omiseEvidence(Request $request, int $order, string $dispute): JsonResponse
    {
        $details = $this->omiseDetails($request, $order, $dispute);
        abort_unless(($details['status'] ?? null) === 'open', 409, 'provider_dispute_not_open');
        $input = $request->validate([
            'kind' => 'required|in:cardholder_details,details_of_purchase,proof_of_receipt,proof_of_acceptance',
            'file' => 'required|file|mimes:pdf,png,jpg,jpeg|max:10240',
        ]);
        $file = $input['file'];
        $stream = fopen($file->getPathname(), 'rb');
        abort_unless(is_resource($stream), 422, 'evidence_file_unreadable');

        try {
            $response = Http::connectTimeout(10)->timeout(45)->withoutRedirecting()
                ->withBasicAuth(config('payment_gateway.omise_secret'), '')
                ->acceptJson()
                ->attach('file', $stream, 'evidence.'.$file->extension())
                ->post('https://api.omise.co/disputes/'.rawurlencode($dispute).'/documents', [
                    'kind' => $input['kind'],
                ]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $document = $response->json();
        abort_unless($response->successful() && is_string($document['id'] ?? null), 502, 'provider_document_upload_unconfirmed');

        return $this->result(['document_id' => $document['id'], 'dispute_id' => $dispute]);
    }

    private function omiseDetails(Request $request, int $order, string $dispute): array
    {
        $chargeId = $this->omiseCapture($request, $order);
        abort_unless(preg_match('/\Adspt_[a-z0-9]{1,60}\z/', $dispute) === 1, 404);
        $details = GatewayPayments::omise('disputes/'.rawurlencode($dispute));
        $charge = $details['charge'] ?? null;
        $disputedChargeId = is_array($charge) ? ($charge['id'] ?? null) : $charge;
        abort_unless(($details['id'] ?? null) === $dispute && ($details['livemode'] ?? null) === true
            && $disputedChargeId === $chargeId, 404, 'dispute_not_found_for_order');

        return $details;
    }

    private function omiseCapture(Request $request, int $order): string
    {
        BookingFlow::user($request, 'owner');
        $receipt = GatewayLedger::receipt($order);
        abort_unless($receipt?->provider === 'omise' && is_string($receipt->capture_id) && $receipt->capture_id !== '', 404, 'omise_receipt_not_found');
        abort_unless(GatewayPayments::mode() === 'live', 409, 'live_receipt_requires_live_provider');

        return $receipt->capture_id;
    }

    private function paypalCapture(Request $request, int $order): string
    {
        BookingFlow::user($request, 'owner');
        $receipt = GatewayLedger::receipt($order);
        abort_unless($receipt?->provider === 'paypal' && is_string($receipt->capture_id) && $receipt->capture_id !== '', 404, 'paypal_receipt_not_found');
        abort_unless(GatewayPayments::mode() === 'live', 409, 'live_receipt_requires_live_provider');

        return $receipt->capture_id;
    }

    private function paypalDetails(string $capture, string $dispute): array
    {
        abort_unless(preg_match('/\A[A-Za-z0-9-]{1,50}\z/', $dispute) === 1, 404);
        $details = GatewayPayments::paypal('v1/customer/disputes/'.rawurlencode($dispute));
        $transactions = $details['disputed_transactions'] ?? [];
        abort_unless(($details['dispute_id'] ?? null) === $dispute
            && in_array($capture, array_column($transactions, 'seller_transaction_id'), true), 404, 'dispute_not_found_for_order');

        return $details;
    }

    private function textEvidenceTypes(array $details): array
    {
        $actions = array_column($details['links'] ?? [], 'rel');
        if (!in_array('provide_evidence', $actions, true)) {
            return [];
        }

        $types = [];
        foreach ($details['evidences'] ?? [] as $evidence) {
            $type = $evidence['evidence_type'] ?? null;
            if (($evidence['source'] ?? null) === 'REQUESTED_FROM_SELLER'
                && in_array($type, ['OTHER', 'PROOF_OF_FULFILLMENT'], true)) {
                $types[] = $type;
            }
        }

        return array_values(array_unique($types));
    }

    private function result(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }
}

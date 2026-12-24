<?php
namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only projection of saved bookings, immutable order quotes and verified evidence. */
class FinanceWorkspace {
    private ?bool $manualReceipts = null;
    public function ready(): void {
        abort_unless(Schema::hasTable('finance_orders') && Schema::hasTable('finance_order_events'), 503, 'finance_schema_not_ready');
    }
    public function hasManualReceipts(): bool {
        return $this->manualReceipts ??= (Schema::hasTable('finance_bank_receipts') && Schema::hasTable('finance_transfer_evidence'));
    }
    public function rows(): Builder {
        $query = DB::table('clinic_booking_requests as b')
            ->join('clinics as c', 'c.id', '=', 'b.clinic_id')
            ->join('users as u', 'u.id', '=', 'b.user_id')
            ->leftJoin('finance_orders as f', function ($join) {
                $join->on('f.booking_id','=','b.id')->on('f.user_id','=','b.user_id')->on('f.clinic_id','=','b.clinic_id');
            })
            ->select('b.id as booking_id','b.user_id as customer_id','b.clinic_id','b.offer_kind','b.offer_id','b.offer_name','b.quoted_price',
                'b.appointment_date','b.appointment_time','b.status as booking_status','c.name as clinic_name','u.name as customer_name',
                'f.id as order_id','f.reference','f.amount_satang','f.currency','f.pricing_snapshot','f.payment_status','f.version as order_version',
                'f.commission_basis_points','f.commission_satang','f.gateway_fee_payer','f.gateway_fee_satang','f.clinic_payable_satang');
        if ($this->hasManualReceipts()) {
            // One SQL snapshot prevents a new receipt being combined with an old order status.
            $latest = DB::table('finance_transfer_evidence')->select('finance_order_id')->selectRaw('MAX(id) as latest_id')->groupBy('finance_order_id');
            $query->leftJoinSub($latest,'latest_proof','latest_proof.finance_order_id','=','f.id')
                ->leftJoin('finance_transfer_evidence as p','p.id','=','latest_proof.latest_id')
                ->leftJoinSub(DB::table('finance_bank_receipts')->select('finance_order_id')->selectRaw('MAX(id) as receipt_id, SUM(amount_satang) as total_satang')->groupBy('finance_order_id'),'receipt_totals','receipt_totals.finance_order_id','=','f.id')
                ->leftJoin('finance_bank_receipts as r','r.id','=','receipt_totals.receipt_id')
                ->addSelect('p.id as proof_id','p.status as proof_status','p.recipient_fingerprint','r.id as receipt_id',
                    'r.evidence_id as receipt_evidence_id','receipt_totals.total_satang as receipt_amount_satang','r.account_fingerprint',
                    'r.credited_at','r.verified_at');
        }
        return $query;
    }
    public function scope(Builder $query, string $audience, int $user, ?int $clinic): Builder {
        if ($audience === 'customer') { $query->where('b.user_id',$user); }
        if ($audience === 'clinic') {
            $query->where('b.clinic_id',$clinic)->whereExists(function ($membership) use ($user) {
                $membership->selectRaw('1')->from('clinic_user')->whereColumn('clinic_user.clinic_id','b.clinic_id')
                    ->where('clinic_user.user_id',$user)->where('clinic_user.is_active',true);
            });
        }
        return $query;
    }
    private function quotedSatang($price): ?int {
        if (!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D',(string) $price,$match)) { return null; }
        return (int) $match[1]*100+(int) str_pad($match[2]??'',2,'0');
    }
    private function utc($value): ?string {
        return $value === null ? null : CarbonImmutable::parse($value,'UTC')->toIso8601String();
    }
    public function present(object $row, string $audience): array {
        $hasOrder = $row->order_id !== null;
        $snapshot = $hasOrder ? json_decode($row->pricing_snapshot,true) : null;
        $invalidSnapshot = $hasOrder && (!is_array($snapshot) || ($snapshot['amount_satang']??null) !== (int) $row->amount_satang || $row->currency !== 'THB');
        $quote = $hasOrder ? (int) $row->amount_satang : $this->quotedSatang($row->quoted_price);
        $recorded = $hasOrder ? (string) $row->payment_status : null;
        $manual = $this->hasManualReceipts();
        $verified = $manual && $hasOrder && $recorded === 'paid' && !$invalidSnapshot
            && $row->receipt_id !== null && $row->proof_id !== null && $row->proof_status === 'approved'
            && (int) $row->receipt_evidence_id === (int) $row->proof_id
            && (int) $row->receipt_amount_satang >= $quote && $quote > 0
            && $row->credited_at !== null && $row->verified_at !== null
            && is_string($row->recipient_fingerprint) && is_string($row->account_fingerprint)
            && hash_equals($row->recipient_fingerprint,$row->account_fingerprint);
        $gateway=$hasOrder?GatewayLedger::receipt((int)$row->order_id):null;
        $gatewayVerified=$gateway&&$gateway->status==='captured'&&!$invalidSnapshot&&$recorded==='paid'
            &&(int)$gateway->amount_satang===$quote&&$gateway->currency==='THB';
        if($gatewayVerified)$verified=true;
        $issue = $invalidSnapshot ? 'invalid_order_snapshot' : (($recorded === 'paid' && !$verified) ? 'paid_without_verified_receipt' : ($recorded === 'refunded' ? 'refund_verification_not_connected' : null));
        // A receipt attached to a non-paid order must also be reviewed, never ignored.
        if ($manual && $hasOrder && $row->receipt_id !== null && !$verified && !in_array($recorded,['unpaid','pending'],true)) { $issue ??= 'receipt_order_mismatch'; }
        $status = $issue ? 'needs_review' : ($verified ? 'paid_verified' : ($recorded ?? ($quote === 0 ? 'not_required' : 'not_created')));
        $proof = $manual && $hasOrder ? $row->proof_status : null;
        $fixedFee=FixedBookingFee::fromSnapshot(is_array($snapshot)?$snapshot:null);
        $configuredTerms = $hasOrder && $row->commission_basis_points !== null && $row->commission_satang !== null
            && in_array($row->gateway_fee_payer,['platform','clinic'],true);
        $manualConfigured = class_exists(\App\Http\Controllers\Api\V1\ManualTransferController::class) && ManualTransferSupport::account()!==null;
        $agreementAllowed = BookingFlow::acceptedForOrder((int)$row->booking_id,(int)($row->order_id??0),$snapshot);
        $canSubmit = $agreementAllowed && $manual && $manualConfigured && !$issue && $row->booking_status === 'confirmed' && $recorded === 'unpaid' && ($configuredTerms || BookingFlow::enabled());
        $result = [
            'booking' => ['id'=>(int) $row->booking_id,'status'=>$row->booking_status,'appointment_date'=>$row->appointment_date,'appointment_time'=>$row->appointment_time],
            'clinic' => ['id'=>(int) $row->clinic_id,'name'=>$row->clinic_name],
            'customer' => ['id'=>(int) $row->customer_id,'name'=>$row->customer_name],
            'offer' => ['kind'=>$hasOrder ? ($snapshot['offer_kind']??null) : $row->offer_kind,
                'id'=>$hasOrder ? ($snapshot['offer_id']??null) : $row->offer_id,
                'name'=>$hasOrder ? ($snapshot['offer_name']??null) : $row->offer_name],
            'order' => $hasOrder ? ['id'=>(int) $row->order_id,'reference'=>$row->reference,'version'=>(int) $row->order_version] : null,
            'payment' => ['status'=>$status,'recorded_status'=>$recorded,'evidence_status'=>$proof,'verified'=>$verified,
                'verification_method'=>$verified ? ($gatewayVerified?'gateway_verified_capture':'owner_verified_bank_credit') : null,
                'amount_satang'=>$invalidSnapshot ? null : $quote,'currency'=>'THB','price_source'=>$hasOrder ? 'saved_order_snapshot' : 'saved_booking_quote',
                'original_list_price_satang'=>$hasOrder ? ($snapshot['original_list_price_satang']??null) : null,
                'discount_breakdown'=>$hasOrder ? ($snapshot['discount_breakdown']??null) : null,
                'received_satang'=>$manual&&$hasOrder?(int)($row->receipt_amount_satang??0):0, 'outstanding_satang'=>max(0,(int)$quote-(int)($row->receipt_amount_satang??0)), 'excess_satang'=>max(0,(int)($row->receipt_amount_satang??0)-(int)$quote), 'integrity_issue'=>$issue],
            'company_receipt' => ['status'=>$verified ? ($gatewayVerified?($gateway->settled_at?'gateway_settled':'gateway_captured'):'manually_verified') : 'not_verified',
                'amount_satang'=>$verified ? ($gatewayVerified?(int)$gateway->amount_satang:(int)$row->receipt_amount_satang) : null,
                'credited_at'=>$verified ? $this->utc($gatewayVerified?$gateway->captured_at:$row->credited_at) : null],
            'gateway_payment'=>$gateway?['verified'=>(bool)$gatewayVerified,'amount_satang'=>(int)$gateway->amount_satang,'provider'=>$gateway->provider,'settled'=>$gateway->settled_at!==null&&$gateway->status==='captured',
                'settled_at'=>$this->utc($gateway->settled_at),'bank_credit_satang'=>$gateway->bank_credit_satang===null?null:(int)$gateway->bank_credit_satang,
                'platform_topup_satang'=>$gateway->platform_topup_satang===null?null:(int)$gateway->platform_topup_satang]:null,
            'clinic_payout' => ['status'=>'not_connected','amount_satang'=>null,'paid_at'=>null],
            'actions' => ['qr_payment_available'=>false,'manual_evidence_submission_available'=>(bool) $canSubmit,'clinic_payout_available'=>false],
        ];
        if ($audience !== 'customer') {
            $result['clinic_fee']=$fixedFee;
            $result['finance'] = ['configured_commission_basis_points'=>$hasOrder ? ($row->commission_basis_points===null ? null : (int) $row->commission_basis_points) : null,
                'configured_commission_satang'=>$hasOrder ? ($row->commission_satang===null ? null : (int) $row->commission_satang) : null,
                'terms_status'=>($configuredTerms||$fixedFee!==null) ? 'configured_not_tax_approved' : 'not_configured',
                'gateway_fee_payer'=>$hasOrder ? $row->gateway_fee_payer : null,
                'actual_gateway_fee_satang'=>$hasOrder && $row->gateway_fee_satang!==null ? (int) $row->gateway_fee_satang : null,
                'recognized_platform_revenue_satang'=>null,'clinic_net_payable_satang'=>$fixedFee['net_satang']??null,
                'accounting_policy_status'=>'not_configured'];
        }
        return $result;
    }
    public function capabilities(): array {
        return ['financial_data_read_only'=>true,'qr_provider_connected'=>false,'payout_connected'=>false,'manual_receipt_schema_available'=>$this->hasManualReceipts(),
            'accounting_policy_configured'=>false,'activity_source'=>'saved_finance_order_events','push_notifications_connected'=>false];
    }
}

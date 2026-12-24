<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use App\Support\ClinicPayoutAccounts;
use App\Support\FinanceWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/** Records an externally executed transfer. Never initiates a bank transfer. */
final class ManualClinicPayoutController extends Controller {
    private function ready():void {abort_unless(Schema::hasTable('finance_manual_clinic_payouts'),503,'manual_payout_schema_required');}
    private function json(array $d){return response()->json(['success'=>true,'data'=>$d])->header('Cache-Control','no-store, private');}
    private function keys(Request $r,array $keys):void {if(array_diff(array_keys($r->all()),$keys))throw ValidationException::withMessages(['request'=>'unsupported_fields']);}
    private function refundBlocksPayout(int $order): bool
    {
        return Schema::hasTable('finance_refund_cases')
            && DB::table('finance_refund_cases')->where('finance_order_id', $order)
                ->whereIn('status', ['requested', 'approved', 'recorded'])->exists();
    }

    private function projection(int $order):array {
        $s=new FinanceWorkspace();$s->ready();$row=$s->rows()->where('f.id',$order)->first();abort_unless($row,404);
        return $s->present($row,'owner');
    }
    private function record(object $p):array {
        $d=json_decode(Crypt::decryptString($p->encrypted_destination),true,512,JSON_THROW_ON_ERROR);
        $order=DB::table('finance_orders')->find($p->finance_order_id);
        $fee=$order?\App\Support\FixedBookingFee::fromSnapshot(json_decode($order->pricing_snapshot,true)):null;
        return ['clinic_fee'=>$fee,'id'=>(int)$p->id,'order_id'=>(int)$p->finance_order_id,'clinic_id'=>(int)$p->clinic_id,'version'=>(int)$p->version,
            'gross_satang'=>(int)$p->gross_satang,'amount_satang'=>(int)$p->amount_satang,'deduction_satang'=>(int)$p->deduction_satang,
            'deduction_note'=>$p->deduction_note,'status'=>$p->status,'bank_reference'=>$p->bank_reference,
            'transferred_at'=>CarbonImmutable::parse($p->transferred_at,'UTC')->toIso8601String(),
            'confirmed_at'=>$p->confirmed_at?CarbonImmutable::parse($p->confirmed_at,'UTC')->toIso8601String():null,
            'destination'=>['bank_name'=>$d['bank_name'],'account_name'=>$d['account_name'],'account_last4'=>substr($d['account_number'],-4)],
            'bank_api_verified'=>false,'bank_transfer_initiated'=>false];
    }
    public function ownerShow(Request $r,int $order){
        BookingFlow::user($r,'owner');$this->ready();
        $gateway=\App\Support\GatewayLedger::receipt($order);
        if($gateway){
            $session=DB::table('payment_gateway_sessions')->find($gateway->session_id);
            app(GatewayPaymentController::class)->reconcile($session);
        }
        $record=$this->projection($order);
        $p=DB::table('finance_manual_clinic_payouts')->where('finance_order_id',$order)->first();
        $bank=ClinicPayoutAccounts::privateProfile($record['clinic']['id']);
        return $this->json(['contract_version'=>1,'order_id'=>$order,'clinic_id'=>$record['clinic']['id'],
            'order_version'=>$record['order']['version'],'reference'=>$record['order']['reference'],
            'eligible'=>$record['payment']['verified']===true&&(($record['gateway_payment']??null)===null||$record['gateway_payment']['settled']===true)&&$record['booking']['status']==='confirmed'&&$bank['configured']&&!$p&&!$this->refundBlocksPayout($order),
            'clinic_fee'=>$record['clinic_fee']??null,'verified_received_satang'=>$record['company_receipt']['amount_satang'],'bank'=>$bank,
            'payout'=>$p?$this->record($p):null,'bank_transfer_initiated'=>false]);
    }
    public function store(Request $r,int $order){
        $actor=BookingFlow::user($r,'owner');$this->ready();
        $this->keys($r,['order_version','account_version','amount','deduction_note','bank_reference','transferred_at','image_base64','confirmed_external_transfer']);
        $d=$r->validate(['order_version'=>['required','integer','min:0'],'account_version'=>['required','integer','min:1'],
            'amount'=>['required','string','regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],'deduction_note'=>['required','string','min:5','max:500'],
            'bank_reference'=>['required','string','regex:/\A[A-Za-z0-9][A-Za-z0-9\-]{4,99}\z/'],
            'transferred_at'=>['required','date'],'image_base64'=>['required','string','max:2796204'],'confirmed_external_transfer'=>['required','accepted']]);
        $amount=BookingFlow::satang($d['amount'],'amount');abort_unless($amount>0,422,'positive_amount_required');
        abort_unless(preg_match('/(?:Z|[+\-][0-9]{2}:[0-9]{2})\z/',$d['transferred_at']),422,'timezone_required');
        $at=CarbonImmutable::parse($d['transferred_at']);abort_if($at->isFuture(),422,'future_transfer');
        $bytes=base64_decode($d['image_base64'],true);$image=$bytes===false?false:@getimagesizefromstring($bytes);
        abort_unless($bytes!==false&&strlen($bytes)<=2097152&&$image&&in_array($image['mime']??'',['image/png','image/jpeg'],true)&&$image[0]<=6000&&$image[1]<=6000&&$image[0]*$image[1]<=20000000,422,'valid_png_or_jpeg_under_2mb_required');
        try{$id=DB::transaction(function()use($r,$actor,$order,$d,$amount,$at,$bytes,$image){
            $hint=DB::table('finance_orders')->find($order);abort_unless($hint,404);
            // Same lock ordering as company-credit review and account updates.
            DB::table('clinics')->where('id',$hint->clinic_id)->lockForUpdate()->first();
            $booking=DB::table('clinic_booking_requests')->where('id',$hint->booking_id)->lockForUpdate()->first();
            $o=DB::table('finance_orders')->where('id',$order)->lockForUpdate()->first();
            BookingFlow::user($r,'owner');$current=$this->projection($order);
            abort_if($this->refundBlocksPayout($order), 409, 'refund_case_blocks_clinic_payout');
            abort_unless($booking&&$current['payment']['verified']===true&&$booking->status==='confirmed',409,'verified_company_credit_required');
            abort_unless((int)$o->version===(int)$d['order_version'],409,'order_changed');
            abort_if(DB::table('finance_manual_clinic_payouts')->where('finance_order_id',$order)->exists(),409,'payout_already_recorded_do_not_transfer_again');
            $account=ClinicPayoutAccounts::latest((int)$o->clinic_id);abort_unless($account&&(int)$account->version===(int)$d['account_version'],409,'clinic_bank_changed');
            abort_unless(($current['gateway_payment']??null)===null||$current['gateway_payment']['settled']===true,409,'gateway_settlement_not_verified');
            if(($current['gateway_payment']??null)!==null)
                abort_unless($at->gte(CarbonImmutable::parse($current['gateway_payment']['settled_at'],'UTC')),422,'payout_before_bank_settlement');
            $fee=\App\Support\FixedBookingFee::fromSnapshot(json_decode($o->pricing_snapshot,true));
            if($fee){
                abort_unless($amount===$fee['net_satang'],422,'fixed_fee_net_amount_mismatch');
                abort_unless($o->commission_basis_points===null&&(int)$o->commission_satang===$fee['fee_satang']
                    &&(int)$o->clinic_payable_satang===$fee['net_satang'],409,'fixed_fee_order_integrity_error');
            }
            $gross=$current['company_receipt']['amount_satang'];abort_unless($gross===(int)$o->amount_satang,409,'excess_requires_reconciliation');abort_unless($amount<=$gross,422,'payout_exceeds_verified_receipt');
            abort_unless($at->gte(CarbonImmutable::parse($current['company_receipt']['credited_at'])),422,'payout_before_company_credit');
            if($o->clinic_payable_satang!==null)abort_unless($amount===(int)$o->clinic_payable_satang,422,'saved_net_payable_mismatch');
            abort_if(DB::table('finance_transfer_evidence')->where('sha256',hash('sha256',$bytes))->exists(),409,'customer_slip_cannot_be_reused_as_payout');
            // An explicit net amount and deduction explanation are recorded; no fee or commission is invented.
            $ref=strtoupper($d['bank_reference']);$id=DB::table('finance_manual_clinic_payouts')->insertGetId([
                'finance_order_id'=>$order,'clinic_id'=>$o->clinic_id,'account_id'=>$account->id,'gross_satang'=>$gross,'amount_satang'=>$amount,
                'deduction_satang'=>$gross-$amount,'deduction_note'=>$d['deduction_note'],'encrypted_destination'=>$account->encrypted_profile,
                'encrypted_image'=>Crypt::encryptString(base64_encode($bytes)),'image_sha256'=>hash('sha256',$bytes),'mime'=>$image['mime'],
                'bank_reference'=>$ref,'bank_reference_hash'=>hash('sha256','KASIKORN|'.$ref),'transferred_at'=>$at->utc(),'recorded_by'=>$actor->id,
                'status'=>'transfer_recorded','version'=>0,'created_at'=>now()->utc(),'updated_at'=>now()->utc()]);
            BookingFlow::event($booking,(int)$actor->id,'clinic_transfer_recorded','clinic_transfer_'.$id,
                ['manual_payout_id'=>$id,'amount_satang'=>$amount,'bank_api_verified'=>false]);
            return $id;
        },3);}catch(QueryException $e){if(in_array((string)$e->getCode(),['23000','23505'],true))abort(409,'duplicate_order_reference_or_slip_do_not_transfer_again');throw $e;}
        return $this->json(['contract_version'=>1,'payout'=>$this->record(DB::table('finance_manual_clinic_payouts')->find($id)),'bank_transfer_initiated'=>false]);
    }
    public function clinicIndex(Request $r,int $clinic){
        BookingFlow::user($r,'clinic',$clinic);$this->ready();$this->keys($r,['page']);$d=$r->validate(['page'=>['nullable','integer','min:1']]);
        $p=DB::table('finance_manual_clinic_payouts')->where('clinic_id',$clinic)->orderByDesc('id')->paginate(20);
        return $this->json(['contract_version'=>1,'clinic_id'=>$clinic,'records'=>array_map(fn($row)=>$this->record($row),$p->items()),
            'pagination'=>['current_page'=>$p->currentPage(),'last_page'=>$p->lastPage(),'total'=>$p->total()],
            'summary'=>['transfer_recorded_satang'=>(int)DB::table('finance_manual_clinic_payouts')->where('clinic_id',$clinic)->where('status','transfer_recorded')->sum('amount_satang'),
            'clinic_confirmed_received_satang'=>(int)DB::table('finance_manual_clinic_payouts')->where('clinic_id',$clinic)->where('status','clinic_confirmed_received')->sum('amount_satang')],
            'bank_transfer_initiated'=>false]);
    }
    public function confirm(Request $r,int $clinic,int $payout){
        $actor=BookingFlow::user($r,'clinic',$clinic);$this->ready();$this->keys($r,['version','confirmed_received']);
        $d=$r->validate(['version'=>['required','integer','min:0'],'confirmed_received'=>['required','accepted']]);
        DB::transaction(function()use($r,$actor,$clinic,$payout,$d){
            DB::table('clinics')->where('id',$clinic)->lockForUpdate()->first();BookingFlow::user($r,'clinic',$clinic);
            $p=DB::table('finance_manual_clinic_payouts')->where('id',$payout)->where('clinic_id',$clinic)->lockForUpdate()->first();abort_unless($p,404);
            abort_unless($p->status==='transfer_recorded'&&(int)$p->version===(int)$d['version'],409,'payout_changed');
            DB::table('finance_manual_clinic_payouts')->where('id',$payout)->update(['status'=>'clinic_confirmed_received','version'=>(int)$p->version+1,
                'confirmed_by'=>$actor->id,'confirmed_at'=>now()->utc(),'updated_at'=>now()->utc()]);
            $order=DB::table('finance_orders')->find($p->finance_order_id);$booking=DB::table('clinic_booking_requests')->find($order->booking_id);
            BookingFlow::event($booking,(int)$actor->id,'clinic_transfer_received','clinic_received_'.$payout,['manual_payout_id'=>$payout,'amount_satang'=>(int)$p->amount_satang,'bank_api_verified'=>false]);
        },3);
        return $this->json(['contract_version'=>1,'payout'=>$this->record(DB::table('finance_manual_clinic_payouts')->find($payout)),'bank_transfer_initiated'=>false]);
    }
    public function ownerImage(Request $r,int $payout){BookingFlow::user($r,'owner');return $this->image($payout,null);}
    public function clinicImage(Request $r,int $clinic,int $payout){BookingFlow::user($r,'clinic',$clinic);return $this->image($payout,$clinic);}
    private function image(int $id,?int $clinic){
        $this->ready();$q=DB::table('finance_manual_clinic_payouts')->where('id',$id);if($clinic!==null)$q->where('clinic_id',$clinic);
        $p=$q->first();abort_unless($p,404);
        return $this->json(['contract_version'=>1,'payout_id'=>$id,'clinic_id'=>(int)$p->clinic_id,'mime'=>$p->mime,'image_base64'=>Crypt::decryptString($p->encrypted_image)]);
    }
}

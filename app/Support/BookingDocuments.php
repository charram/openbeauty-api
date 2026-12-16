<?php
namespace App\Support;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;

final class BookingDocuments {
    public static function issuer(): ?object { return DB::table('finance_receipt_issuers')->orderByDesc('version')->first(); }
    public static function availability(object $b,?object $a,array $finance): array {
        return ['voucher_available'=>$b->status==='confirmed'&&BookingFlow::status($a)==='accepted',
            'receipt_available'=>$finance['payment']['verified']===true,
            'receipt_issuer_configured'=>self::issuer()!==null,
            'issuer_version'=>(int)(self::issuer()->version??0)];
    }
    public static function prepare(object $b,string $role): array {
        return DB::transaction(function()use($b,$role){
            $b=DB::table('clinic_booking_requests')->where('id',$b->id)->lockForUpdate()->first();
            $a=BookingFlow::latest($b->id);$service=new FinanceWorkspace();
            $row=$service->rows()->where('b.id',$b->id)->first();$finance=$service->present($row,$role);
            $flags=self::availability($b,$a,$finance);$terms=$a?json_decode($a->terms,true,512,JSON_THROW_ON_ERROR):null;
            $common=['booking_id'=>(int)$b->id,'clinic_name'=>$finance['clinic']['name'],'customer_name'=>$finance['customer']['name'],
                'offer_name'=>$finance['offer']['name'],'offer_kind'=>$finance['offer']['kind'],
                'appointment_date'=>$b->appointment_date,'appointment_time'=>$b->appointment_time,'location'=>$terms['location']??null,
                'reference'=>$finance['order']['reference']??null];
            $voucher=$flags['voucher_available']?array_merge($common,[
                'document_type'=>'booking_confirmation','number'=>'OBV-'.$b->id.'-'.$a->revision,
                'agreement_revision'=>(int)$a->revision,'terms'=>$terms,'payment_status'=>$finance['payment']['status'],
                'bank_credit_verified'=>$finance['payment']['verified'],
                'directions_url'=>'https://www.google.com/maps/search/?api=1&query='.rawurlencode(($terms['location']??'').' '.$finance['clinic']['name']),
            ]):null;
            $receipt=null;
            if($flags['receipt_available']&&$flags['receipt_issuer_configured']){
                $order=DB::table('finance_orders')->where('id',$finance['order']['id'])->lockForUpdate()->first();
                $stored=DB::table('finance_payment_receipts')->where('finance_order_id',$order->id)->first();
                if(!$stored){
                    // Re-read the verified projection after locking the order; no raw "paid" flag is sufficient.
                    $verified=$service->present($service->rows()->where('b.id',$b->id)->first(),$role);
                    abort_unless($verified['payment']['verified']===true&&$verified['company_receipt']['amount_satang']===(int)$order->amount_satang,409,'bank_credit_not_verified');
                    $issuer=self::issuer();$number='OBR-'.now()->utc()->format('Ymd').'-'.$order->id;
                    $snapshot=array_merge($common,[
                        'document_type'=>'payment_receipt','number'=>$number,
                        'issuer'=>array_intersect_key(json_decode($issuer->profile,true,512,JSON_THROW_ON_ERROR),array_flip(['legal_name','address','tax_id','phone','email'])),
                        'amount_satang'=>(int)$order->amount_satang,'currency'=>'THB',
                        'bank_credit_time'=>isset($verified['gateway_payment'])?($verified['gateway_payment']['settled_at']??null):$verified['company_receipt']['credited_at'],
                        'payment_received_at'=>$verified['company_receipt']['credited_at'],
                        'issued_at'=>now()->utc()->toIso8601String(),'payment_status'=>'paid_verified',
                        'payment_method'=>$verified['payment']['verification_method'],
                        'agreement_revision'=>$a?(int)$a->revision:null,
                    ]);
                    DB::table('finance_payment_receipts')->insert(['finance_order_id'=>$order->id,'issuer_id'=>$issuer->id,'number'=>$number,
                        'amount_satang'=>$order->amount_satang,'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'created_at'=>now()->utc()]);
                    $stored=DB::table('finance_payment_receipts')->where('finance_order_id',$order->id)->first();
                    BookingFlow::event($b,(int)$issuer->actor_id,'receipt_issued','receipt_'.$order->id,['number'=>$number,'amount_satang'=>(int)$order->amount_satang]);
                }
                $receipt=json_decode($stored->snapshot,true,512,JSON_THROW_ON_ERROR);
            }
            return ['clinic_fee'=>$role==='customer'?null:($finance['clinic_fee']??null),'flow_version'=>1,'voucher'=>$voucher,'receipt'=>$receipt,'availability'=>$flags,
                'money_changed'=>false,'tax_invoice_issued'=>false];
        });
    }
}

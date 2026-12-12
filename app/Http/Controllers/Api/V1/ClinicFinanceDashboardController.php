<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\BookingDocuments;
use App\Support\FinanceWorkspace;
use App\Support\ManualTransferSupport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ClinicFinanceDashboardController extends Controller {
    public function show(Request $r,int $clinic) {
        $actor=BookingFlow::user($r,'clinic',$clinic);
        if(array_diff(array_keys($r->query()),['date','q','page','payment_status']))throw ValidationException::withMessages(['request'=>'unsupported_query_fields']);
        $d=$r->validate(['date'=>['nullable','date_format:Y-m-d'],'q'=>['nullable','string','max:100'],'page'=>['nullable','integer','min:1'],
            'payment_status'=>['nullable','in:all,not_created,not_required,unpaid,pending,paid_verified,needs_review,failed']]);
        $selected=CarbonImmutable::createFromFormat('!Y-m-d',$d['date']??CarbonImmutable::now('Asia/Bangkok')->toDateString(),'Asia/Bangkok');
        $from=$selected->startOfMonth();$until=$from->addMonth();$first=$from->toDateString();$last=$until->subDay()->toDateString();
        $service=new FinanceWorkspace();$service->ready();
        $query=$service->scope($service->rows(),'clinic',(int)$actor->id,$clinic);
        $manual=$service->hasManualReceipts();
        $query->where(function($q)use($first,$last,$from,$until,$manual){
            $q->whereBetween('b.appointment_date',[$first,$last]);
            if($manual)$q->orWhere(function($credit)use($from,$until){$credit->where('r.credited_at','>=',$from->utc())->where('r.credited_at','<',$until->utc());});
        });
        if(($d['q']??'')!==''){
            $term='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$d['q']).'%';
            $op=DB::getDriverName()==='pgsql'?'ilike':'like';
            $query->where(function($q)use($term,$op){$q->where('u.name',$op,$term)->orWhere('b.offer_name',$op,$term)->orWhere('f.reference',$op,$term)->orWhereRaw('CAST(b.id AS TEXT) LIKE ?',[$term]);});
        }
        $summary=['booking_count'=>0,'quoted_amount_satang'=>0,'awaiting_agreement_count'=>0,'verified_received_satang'=>0,
            'selected_day_verified_satang'=>0,'verified_receipt_count'=>0,'outstanding_amount_satang'=>0,'pending_review_count'=>0,'needs_review_count'=>0,
            'clinic_paid_satang'=>null,'clinic_net_payable_satang'=>null,'expense_satang'=>null,'profit_satang'=>null];
        $days=[];for($day=$from;$day<$until;$day=$day->addDay())$days[$day->toDateString()]=0;
        $services=[];$records=[];$matched=0;$page=(int)($d['page']??1);$per=20;$offset=($page-1)*$per;$unknownQuote=false;
        $filter=$d['payment_status']??'all';
        // One scoped SQL cursor produces both totals and page records from the same projection.
        foreach($query->orderByDesc('b.id')->cursor() as $row){
            $record=$service->present($row,'clinic');$payment=$record['payment'];
            if($filter!=='all'&&$payment['status']!==$filter)continue;
            $inBooking=$row->appointment_date>=$first&&$row->appointment_date<=$last;
            $a=BookingFlow::enabled()?BookingFlow::latest((int)$row->booking_id):null;
            $agreed=BookingFlow::enabled()?BookingFlow::status($a)==='accepted':true;
            if($row->order_id!==null)$agreed=$agreed&&BookingFlow::acceptedForOrder((int)$row->booking_id,(int)$row->order_id,json_decode($row->pricing_snapshot,true));
            if($inBooking){
                $summary['booking_count']++;
                if(!in_array($row->booking_status,['rejected','cancelled'],true)){
                    if(is_int($payment['amount_satang']))$summary['quoted_amount_satang']+=$payment['amount_satang'];else $unknownQuote=true;
                    if(!$agreed)$summary['awaiting_agreement_count']++;
                    if($agreed&&$row->order_id!==null&&$row->booking_status==='confirmed'&&in_array($payment['status'],['unpaid','pending','failed'],true)&&is_int($payment['amount_satang']))$summary['outstanding_amount_satang']+=$payment['amount_satang'];
                }
            }
            if($payment['status']==='pending')$summary['pending_review_count']++;
            if($payment['status']==='needs_review')$summary['needs_review_count']++;
            $credit=$record['company_receipt'];$creditDate=$credit['credited_at']?CarbonImmutable::parse($credit['credited_at'])->setTimezone('Asia/Bangkok')->toDateString():null;
            $inCredit=$payment['verified']===true&&$creditDate!==null&&isset($days[$creditDate]);
            if($inCredit){
                $amount=$credit['amount_satang'];$summary['verified_received_satang']+=$amount;$summary['verified_receipt_count']++;$days[$creditDate]+=$amount;
                if($creditDate===$selected->toDateString())$summary['selected_day_verified_satang']+=$amount;
                $key=json_encode([$record['offer']['kind'],$record['offer']['id'],$record['offer']['name']],JSON_THROW_ON_ERROR);
                $services[$key]??=['name'=>$record['offer']['name'],'amount_satang'=>0];$services[$key]['amount_satang']+=$amount;
            }
            $record['agreement_status']=$a?BookingFlow::status($a):'no_agreement';
            $record['in_booking_period']=$inBooking;$record['in_credit_period']=$inCredit;
            if($matched>=$offset&&count($records)<$per)$records[]=$record;
            $matched++;
        }
        if($unknownQuote)$summary['quoted_amount_satang']=null;
        $issuer=BookingFlow::enabled()?BookingDocuments::issuer():null;
        $profile=$issuer?json_decode($issuer->profile,true):[];
        $number=$profile['bank_account_number']??'';
        $receiver=['company_name'=>$profile['legal_name']??null,'bank'=>'KASIKORN',
            'account_last4'=>is_string($number)&&preg_match('/^[0-9]{6,20}$/D',$number)?substr($number,-4):null,
            'manual_transfer_enabled'=>ManualTransferSupport::account()!==null,'bank_api_connected'=>false];
        return response()->json(['success'=>true,'data'=>['contract_version'=>1,'clinic'=>['id'=>$clinic,'name'=>Clinic::findOrFail($clinic)->name],
            'period'=>['selected_date'=>$selected->toDateString(),'from'=>$first,'to'=>$last,'timezone'=>'Asia/Bangkok','receipt_basis'=>'verified_bank_credit_time','booking_basis'=>'appointment_date','summary_scope'=>'same_month_search_and_payment_filter'],
            'summary'=>$summary,'daily_verified_receipts'=>array_map(fn($day,$amount)=>['date'=>$day,'amount_satang'=>$amount],array_keys($days),array_values($days)),
            'service_verified_receipts'=>array_values($services),'records'=>$records,
            'pagination'=>['current_page'=>$page,'last_page'=>max(1,(int)ceil($matched/$per)),'per_page'=>$per,'total'=>$matched],
            'receiver'=>$receiver,'clinic_payout_account'=>\App\Support\ClinicPayoutAccounts::summary($clinic),'capabilities'=>['bank_api_connected'=>false,'clinic_payout_connected'=>false,'refund_connected'=>false,'expenses_connected'=>false],
            'generated_at'=>now()->utc()->toIso8601String(),'financial_records_changed'=>false]])->header('Cache-Control','no-store, private');
    }
}

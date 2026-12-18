<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\ClinicPresentation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ClinicBookingController extends Controller {
 private function clinicAccess(Request $r,Clinic $clinic): void {abort_unless($r->user()&&$r->user()->canManageClinic($clinic),403);}
 private function rows(){return DB::table('clinic_booking_requests as b')->join('clinics as c','c.id','=','b.clinic_id')->select('b.*','c.name as clinic_name');}
 public function mine(Request $r){return response()->json(['success'=>true,'data'=>$this->rows()->where('b.user_id',$r->user()->id)->orderByDesc('b.id')->paginate(50)]);}
 public function clinic(Request $r,Clinic $clinic){
  $this->clinicAccess($r,$clinic);
  // booking-profile-photos-v1: only after clinic ownership authorization.
  $page=$this->rows()->join('users as u','u.id','=','b.user_id')->addSelect('u.name as customer_name','u.phone as customer_phone')->where('b.clinic_id',$clinic->id)->orderByDesc('b.id')->paginate(50);
  $people=\App\Models\User::whereIn('id',$page->getCollection()->pluck('user_id')->unique())->get()->keyBy('id');
  $page->getCollection()->transform(function($row)use($people){
    $person=$people->get($row->user_id);
    $path=$person?->avatar_path;
    $row->customer_avatar_url=null;
    if(is_string($path)&&$path!==''){
      try{$row->customer_avatar_url=url(\Illuminate\Support\Facades\Storage::disk(str_starts_with($path,'supabase-avatars/')?'supabase':'public')->url($path));}
      catch(\Throwable $error){$row->customer_avatar_url=null;}
    }
    return $row;
  });
  return response()->json(['success'=>true,'data'=>$page]);
 }
 private function resolve(Clinic $clinic,string $kind,string $id): array {
  abort_unless($clinic->is_active,404,'clinic_unavailable');
  $content=ClinicPresentation::publicContent($clinic->upload_content);
  $items=$kind==='services'?($content['services']??[]):($content['presentation'][$kind]??[]);
  $offer=collect($items)->first(fn($v)=>(string)($v['id']??'')===$id&&($v['active']??true));
  if(!$offer){throw ValidationException::withMessages(['offer_id'=>'offer_unavailable']);}
  $services=$kind==='services'?[$offer]:array_values(array_filter($content['services']??[],fn($s)=>in_array($s['id']??null,$offer['service_ids']??[],true)));
  $duration=0;
  foreach($services as $service){if(preg_match('/^\s*(\d+)\s*(?:นาที|min(?:ute)?s?)?\s*$/iu',(string)($service['duration']??''),$m)){$duration+=(int)$m[1];}}
  if($duration===0&&preg_match('/^\s*(\d+)\s*(?:นาที|min(?:ute)?s?)?\s*$/iu',(string)($offer['details']['duration']??''),$m)){$duration=(int)$m[1];}
  $price=$offer['price']??null;
  if(!is_numeric($price)||!is_finite((float)$price)||(float)$price<0){throw ValidationException::withMessages(['offer_id'=>'invalid_offer_price']);}
  return [$offer,$duration>0?min($duration,1440):null];
 }
 private function timeValid(Clinic $clinic,array $data,?int $duration,?string $offerEnd=null): CarbonImmutable {
  $when=CarbonImmutable::createFromFormat('!Y-m-d H:i',$data['appointment_date'].' '.substr($data['appointment_time'],0,5),'Asia/Bangkok');
  $end=$when->addMinutes($duration??1);
  if($when->isPast()||($offerEnd&&$data['appointment_date']>$offerEnd)||$end->toDateString()!==$when->toDateString()){
   throw ValidationException::withMessages(['appointment_date'=>'invalid_booking_time']);
  }
  $open=substr((string)$clinic->open_time,0,5);$close=substr((string)$clinic->close_time,0,5);
  if(preg_match('/^\d{2}:\d{2}$/',$open)&&preg_match('/^\d{2}:\d{2}$/',$close)&&$close>$open){
   if($when->format('H:i')<$open||$end->format('H:i')>$close){throw ValidationException::withMessages(['appointment_time'=>'outside_clinic_hours']);}
  }
  return $when;
 }
 public function store(Request $r){
  abort_unless($r->user()?->isCustomer(),403,'customer_required');
  $data=$r->validate(['clinic_id'=>['required','integer','exists:clinics,id'], ...$this->bookingRules()]);
  return $this->createBooking($data, (int) $r->user()->id, (int) $r->user()->id);
 }
 private function bookingRules(): array {
  return ['offer_kind'=>['required','in:services,promotions,packages'],'offer_id'=>['required','string','max:100'],'request_key'=>['required','string','regex:/^[a-zA-Z0-9_-]{1,100}$/'],'appointment_date'=>['required','date_format:Y-m-d'],'appointment_time'=>['required','date_format:H:i'],'note'=>['nullable','string','max:2000']];
 }
 public function createForClinic(Request $r,Clinic $clinic) {
  $actor=BookingFlow::user($r,'clinic',(int)$clinic->id);
  $data=$r->validate(['customer_id'=>['required','integer','min:1'], ...$this->bookingRules()]);
  $data['clinic_id']=(int)$clinic->id;
  return $this->createBooking($data,(int)$data['customer_id'],(int)$actor->id,$r);
 }
 private function createBooking(array $data,int $customerId,int $actorId,?Request $adminRequest=null) {
  $row=DB::transaction(function()use($data,$customerId,$actorId,$adminRequest){
   $customer=DB::table('users')->where('id',$customerId)->lockForUpdate()->first();
   abort_unless($customer && $customer->role==='customer',404,'customer_unavailable');
   if($adminRequest!==null){
    BookingFlow::user($adminRequest,'clinic',(int)$data['clinic_id']);
    abort_unless(DB::table('clinic_booking_requests')->where('clinic_id',$data['clinic_id'])
     ->where('user_id',$customerId)->exists(),404,'customer_unavailable');
   }
   $existing=DB::table('clinic_booking_requests')->where('user_id',$customerId)->where('request_key',$data['request_key'])->first();
   if($existing){
    foreach(['clinic_id','offer_kind','offer_id','appointment_date'] as $key){abort_if((string)$existing->$key!==(string)$data[$key],409,'request_key_conflict');}
    abort_if(substr($existing->appointment_time,0,5)!==$data['appointment_time'],409,'request_key_conflict');return $existing;
   }
   $clinic=Clinic::whereKey($data['clinic_id'])->lockForUpdate()->firstOrFail();
   [$offer,$duration]=$this->resolve($clinic,$data['offer_kind'],$data['offer_id']);
   $this->timeValid($clinic,$data,$duration,$offer['end_date']??null);
   $same=DB::table('clinic_booking_requests')->where('user_id',$customerId)->where('clinic_id',$clinic->id)->where('offer_kind',$data['offer_kind'])->where('offer_id',$data['offer_id'])->where('appointment_date',$data['appointment_date'])->where('appointment_time',$data['appointment_time'].':00')->first();
   if($same){return $same;}
   if (\Illuminate\Support\Facades\Schema::hasTable('platform_booking_control')) {
    $control = DB::table('platform_booking_control')->where('id', 1)->sharedLock()->first();
    abort_if((bool) ($control?->paused ?? false), 503, 'new_bookings_paused');
   }
   $id=DB::table('clinic_booking_requests')->insertGetId(['user_id'=>$customerId,'clinic_id'=>$clinic->id,'request_key'=>$data['request_key'],'offer_kind'=>$data['offer_kind'],'offer_id'=>$offer['id'],'offer_name'=>$offer['name'],'quoted_price'=>$offer['price'],'duration_minutes'=>$duration,'appointment_date'=>$data['appointment_date'],'appointment_time'=>$data['appointment_time'].':00','note'=>$data['note']??null,'status'=>'pending','version'=>0,'created_at'=>now(),'updated_at'=>now()]);
   $saved=DB::table('clinic_booking_requests')->where('id',$id)->first();
   BookingFlow::requested($saved,$actorId,$offer);
   if($adminRequest!==null && BookingFlow::enabled()){
    BookingFlow::event($saved,$actorId,'clinic_booking_requested','clinic_request_'.$saved->id);
   }
   return $saved;
  });
  return response()->json(['success'=>true,'data'=>$row],201);
 }
 public function decide(Request $r,Clinic $clinic,int $booking){
  $this->clinicAccess($r,$clinic);
  if(BookingFlow::enabled()){BookingFlow::user($r,'clinic',(int)$clinic->id);abort_if($r->input('status')==='confirmed',409,'customer_agreement_required');}
  $data=$r->validate(['status'=>['required','in:confirmed,rejected'],'version'=>['required','integer','min:0'],'decision_note'=>['nullable','string','max:2000']]);
  $row=DB::transaction(function()use($r,$clinic,$booking,$data){
   $locked=Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();$this->clinicAccess($r,$locked);
   $row=DB::table('clinic_booking_requests')->where('id',$booking)->where('clinic_id',$clinic->id)->lockForUpdate()->first();abort_unless($row,404);
   if($row->status===$data['status']){return $row;}
   abort_if($row->status!=='pending'||(int)$row->version!==$data['version'],409,'booking_changed');
   if($data['status']==='confirmed'){
    [$offer,$resolvedDuration]=$this->resolve($locked,$row->offer_kind,$row->offer_id);
    $duration=$row->duration_minutes??$resolvedDuration;abort_unless($duration,422,'duration_required');
    $start=$this->timeValid($locked,(array)$row,$duration,$offer['end_date']??null);
    $end=$start->addMinutes($duration);
    $others=DB::table('clinic_booking_requests')->where('clinic_id',$clinic->id)->where('appointment_date',$row->appointment_date)->where('status','confirmed')->get();
    foreach($others as $other){
     $s=CarbonImmutable::createFromFormat('!Y-m-d H:i',$other->appointment_date.' '.substr($other->appointment_time,0,5),'Asia/Bangkok');$e=$s->addMinutes($other->duration_minutes??1);
     abort_if($start<$e&&$end>$s,409,'slot_already_confirmed');
    }
   }
   DB::table('clinic_booking_requests')->where('id',$row->id)->update(['status'=>$data['status'],'duration_minutes'=>$duration??$row->duration_minutes,'version'=>$row->version+1,'decision_note'=>$data['decision_note']??null,'decided_by'=>$r->user()->id,'decided_at'=>now(),'updated_at'=>now()]);
   $saved=DB::table('clinic_booking_requests')->where('id',$row->id)->first();
   if(BookingFlow::enabled()&&$data['status']==='rejected'){BookingFlow::event($saved,(int)$r->user()->id,'booking_rejected','reject_'.$row->id.'_'.$saved->version,['reason'=>$data['decision_note']??null]);}
   return $saved;
  });
  return response()->json(['success'=>true,'data'=>$row]);
 }
}

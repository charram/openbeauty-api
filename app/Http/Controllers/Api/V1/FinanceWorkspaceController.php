<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\FinanceWorkspace;
use App\Support\SuperAdminAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class FinanceWorkspaceController extends Controller {
    private function audience(Request $r, string $audience, ?int $clinic): User {
        $user=$r->user() ? User::find($r->user()->getAuthIdentifier()) : null;
        abort_unless($user,401);
        if($audience==='owner'){abort_unless(SuperAdminAccess::allows($user),403);}
        elseif($audience==='customer'){abort_unless($user->role==='customer',403);}
        else {
            abort_unless($user->role==='clinic_admin',403);
            abort_unless(Schema::hasTable('clinic_user') && DB::table('clinic_user')->where('user_id',$user->id)->where('clinic_id',$clinic)->where('is_active',true)->exists(),403);
        }
        return $user;
    }
    private function keys(Request $r,array $allowed): void {
        if(array_diff(array_keys($r->query()),$allowed)){throw ValidationException::withMessages(['request'=>'unsupported_query_fields']);}
    }
    private function json(array $data) {return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','no-store, private');}
    private function listing(Request $r,string $audience,?int $clinic=null,?int $booking=null) {
        $user=$this->audience($r,$audience,$clinic);$service=new FinanceWorkspace();$service->ready();
        $this->keys($r,$booking===null?['page','per_page','booking_status']:[]);
        $data=$r->validate(['page'=>['nullable','integer','min:1'],'per_page'=>['nullable','integer','min:1','max:50'],
            'booking_status'=>['nullable','in:pending,confirmed,rejected,cancelled']]);
        $query=$service->scope($service->rows(),$audience,(int)$user->id,$clinic);
        if($booking!==null){$row=$query->where('b.id',$booking)->first();abort_unless($row,404);return $this->json(['contract_version'=>1,'record'=>$service->present($row,$audience),'capabilities'=>$service->capabilities()]);}
        if(isset($data['booking_status'])){$query->where('b.status',$data['booking_status']);}
        $page=$query->orderByDesc('b.id')->paginate((int)($data['per_page']??20));
        return $this->json(['contract_version'=>1,'records'=>array_map(fn($row)=>$service->present($row,$audience),$page->items()),
            'pagination'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'per_page'=>$page->perPage(),'total'=>$page->total()],
            'capabilities'=>$service->capabilities()]);
    }
    private function activityQuery(FinanceWorkspace $service,string $audience,int $user,?int $clinic) {
        $actions=['order_created','transfer_evidence_submitted','bank_credit_manually_verified','transfer_evidence_rejected'];
        if($audience==='owner'){$actions[]='draft_terms_updated';}
        return $service->scope(DB::table('finance_order_events as e')->join('finance_orders as f','f.id','=','e.finance_order_id')
            ->join('clinic_booking_requests as b',function($join){$join->on('b.id','=','f.booking_id')->on('b.user_id','=','f.user_id')->on('b.clinic_id','=','f.clinic_id');}),$audience,$user,$clinic)
            ->whereIn('e.action',$actions);
    }
    private function activity(Request $r,string $audience,?int $clinic=null) {
        $user=$this->audience($r,$audience,$clinic);$service=new FinanceWorkspace();$service->ready();
        abort_unless(Schema::hasTable('finance_activity_reads'),503,'finance_activity_schema_not_ready');
        $this->keys($r,['page','per_page','unread_only']);
        $d=$r->validate(['page'=>['nullable','integer','min:1'],'per_page'=>['nullable','integer','min:1','max:100'],'unread_only'=>['nullable','boolean']]);
        $unread=(bool)($d['unread_only']??true);
        $query=$this->activityQuery($service,$audience,(int)$user->id,$clinic)
            ->leftJoin('finance_activity_reads as ar',function($join)use($user){$join->on('ar.event_id','=','e.id')->where('ar.user_id',$user->id);});
        if($unread){$query->whereNull('ar.id');}
        $page=$query->orderBy('e.id',$unread?'asc':'desc')->paginate((int)($d['per_page']??50),
            ['e.id','e.action','e.created_at','f.reference','f.id as order_id','b.id as booking_id','b.clinic_id','ar.read_at']);
        // No audit payload, internal notes, image, actor identity, bank account or bank reference.
        $items=array_map(function($e)use($audience){return ['event_id'=>(int)$e->id,'event_key'=>'finance_event_'.$e->id,
            'action'=>$e->action,'order_id'=>(int)$e->order_id,'reference'=>$e->reference,'booking_id'=>(int)$e->booking_id,'clinic_id'=>(int)$e->clinic_id,
            'occurred_at'=>\Carbon\CarbonImmutable::parse($e->created_at,'UTC')->toIso8601String(),
            'read_at'=>$e->read_at===null?null:\Carbon\CarbonImmutable::parse($e->read_at,'UTC')->toIso8601String(),
            'requires_attention'=>$audience==='owner' ? $e->action==='transfer_evidence_submitted' : ($audience==='clinic' ? $e->action==='bank_credit_manually_verified' : $e->action==='transfer_evidence_rejected')];},$page->items());
        return $this->json(['contract_version'=>1,'events'=>$items,'unread_only'=>$unread,
            'pagination'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total()],
            'delivery_channel'=>'in_app_poll','push_delivered'=>false]);
    }
    private function readEvent(Request $r,string $audience,int $event,?int $clinic=null) {
        $user=$this->audience($r,$audience,$clinic);$service=new FinanceWorkspace();$service->ready();
        abort_unless(Schema::hasTable('finance_activity_reads'),503,'finance_activity_schema_not_ready');
        if(count($r->all())>0){throw ValidationException::withMessages(['request'=>'no_fields_allowed']);}
        $visible=$this->activityQuery($service,$audience,(int)$user->id,$clinic)->where('e.id',$event)->exists();
        abort_unless($visible,404);
        DB::table('finance_activity_reads')->insertOrIgnore(['event_id'=>$event,'user_id'=>$user->id,'read_at'=>now()->utc()]);
        return $this->json(['event_id'=>$event,'read'=>true,'financial_records_changed'=>false]);
    }
    public function customerIndex(Request $r){return $this->listing($r,'customer');}
    public function customerShow(Request $r,int $booking){return $this->listing($r,'customer',null,$booking);}
    public function customerActivity(Request $r){return $this->activity($r,'customer');}
    public function customerRead(Request $r,int $event){return $this->readEvent($r,'customer',$event);}
    public function clinicIndex(Request $r,int $clinic){return $this->listing($r,'clinic',$clinic);}
    public function clinicShow(Request $r,int $clinic,int $booking){return $this->listing($r,'clinic',$clinic,$booking);}
    public function clinicActivity(Request $r,int $clinic){return $this->activity($r,'clinic',$clinic);}
    public function clinicRead(Request $r,int $clinic,int $event){return $this->readEvent($r,'clinic',$event,$clinic);}
    public function ownerIndex(Request $r){return $this->listing($r,'owner');}
    public function ownerShow(Request $r,int $booking){return $this->listing($r,'owner',null,$booking);}
    public function ownerActivity(Request $r){return $this->activity($r,'owner');}
    public function ownerRead(Request $r,int $event){return $this->readEvent($r,'owner',$event);}
}

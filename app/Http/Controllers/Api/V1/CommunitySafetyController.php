<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use App\Support\CommunitySafety;
use App\Support\PlatformActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CommunitySafetyController extends Controller
{
    private const TYPES = ['review','review_reply','showcase','chat'];
    private const REASONS = ['abuse','harassment','spam','privacy','misleading','other'];
    private function ok(array $data) {
        return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','no-store, private');
    }

    private function target(string $type, int $id, bool $lock = false): ?object {
        $q=match($type) {
            'review'=>DB::table('reviews')->where('id',$id),
            'review_reply'=>DB::table('clinic_review_replies')->where('review_id',$id),
            'showcase'=>DB::table('clinic_showcases')->where('id',$id),
            'chat'=>DB::table('clinic_chat_messages')->where('id',$id),
        };
        return ($lock?$q->lockForUpdate():$q)->first();
    }

    private function publicReview(int $id): bool {
        return DB::table('reviews as r')->join('clinics as c','c.id','=','r.clinic_id')
            ->where('r.id',$id)->where('c.is_active',true)->where('r.is_verified',true)
            ->whereNull('r.moderation_hidden_at')->whereBetween('r.rating',[1,5])
            ->where(function($q){
                $q->whereNull('r.booking_id')->orWhereExists(function($b){
                    $b->selectRaw('1')->from('clinic_booking_requests as b')
                        ->whereColumn('b.id','r.booking_id')->whereColumn('b.user_id','r.user_id')
                        ->whereColumn('b.clinic_id','r.clinic_id');
                });
            })->exists();
    }

    // The caller never supplies the report's subject owner or scope.
    public function report(Request $r) {
        CommunitySafety::ready();
        $d=$r->validate(['type'=>['required',Rule::in(self::TYPES)],
            'id'=>['required','integer','min:1'],'reason'=>['required',Rule::in(self::REASONS)],
            'details'=>['nullable','string','max:1000']]);
        $actor=$r->user();
        abort_unless($actor,401);
        BookingFlow::user($r,$actor->role==='clinic_admin'?'clinic':'customer',
            $actor->role==='clinic_admin'?(int)($this->target($d['type'],(int)$d['id'])?->clinic_id??0):null);
        $key=['reporter_id'=>$actor->id,'target_type'=>$d['type'],'target_id'=>(int)$d['id']];
        $previous=DB::table('community_reports')->where($key)->first();
        if($previous)return $this->ok(['report_id'=>(int)$previous->id,'status'=>$previous->status]);
        $type=$d['type']; $id=(int)$d['id']; $row=$this->target($type,$id);
        abort_unless($row,404);
        $clinic=(int)$row->clinic_id;
        if ($type==='chat') {
            if ($actor->role==='customer') {
                BookingFlow::user($r,'customer');
                abort_unless((int)$row->customer_id===(int)$actor->id && $row->sender==='clinic',404);
            } else {
                BookingFlow::user($r,'clinic',$clinic);
                abort_unless($row->sender==='customer',404);
            }
            abort_if($row->moderation_hidden_at!==null,409,'content_already_hidden');
        } elseif ($actor->role==='clinic_admin') {
            BookingFlow::user($r,'clinic',$clinic);
            abort_unless($type==='review',403);
        } else {
            BookingFlow::user($r,'customer');
            abort_unless(DB::table('clinics')->where('id',$clinic)->where('is_active',true)->exists(),404);
            if ($type==='showcase') abort_unless($row->state==='published' && $row->consent && $row->community_consent_at!==null,404);
            else {
                abort_unless($this->publicReview($id),404);
                if ($type==='review') abort_if((int)$row->user_id===(int)$actor->id,422,'cannot_report_self');
                else abort_if($row->moderation_hidden_at!==null,404);
            }
        }
        $key=['reporter_id'=>$actor->id,'target_type'=>$type,'target_id'=>$id];
        DB::table('community_reports')->insertOrIgnore($key+[
            'clinic_id'=>$clinic,'reason'=>$d['reason'],'details'=>$d['details']??null,
            'target_version'=>$row->version??null,'status'=>'pending','created_at'=>now(),'updated_at'=>now(),
        ]);
        $report=DB::table('community_reports')->where($key)->first();
        return $this->ok(['report_id'=>(int)$report->id,'status'=>$report->status]);
    }

    public function reviewBlock(Request $r) {
        CommunitySafety::ready();
        $u=BookingFlow::user($r,'customer');
        $id=(int)$r->validate(['review_id'=>['required','integer','min:1']])['review_id'];
        $row=$this->target('review',$id);
        abort_unless($row && $this->publicReview($id),404);
        abort_if((int)$row->user_id===(int)$u->id,422,'cannot_block_self');
        DB::table('community_review_blocks')->insertOrIgnore([
            'user_id'=>$u->id,'blocked_user_id'=>$row->user_id,'source_review_id'=>$id,'created_at'=>now(),
        ]);
        return $this->ok(['blocked'=>true]);
    }

    public function chatBlock(Request $r) {
        CommunitySafety::ready();
        $d=$r->validate(['clinic_id'=>['required','integer','min:1'],
            'customer_id'=>['nullable','integer','min:1'],'blocked'=>['required','boolean']]);
        $clinic=(int)$d['clinic_id'];
        if ($r->user()?->role==='customer') {
            $actor=BookingFlow::user($r,'customer'); $customer=(int)$actor->id; $side='customer';
            if ($d['blocked']) abort_unless(DB::table('clinics')->where('id',$clinic)->where('is_active',true)->exists(),404);
        } else {
            BookingFlow::user($r,'clinic',$clinic); $customer=(int)($d['customer_id']??0); $side='clinic';
            abort_unless(DB::table('clinic_chat_messages')->where('clinic_id',$clinic)->where('customer_id',$customer)->exists(),404);
        }
        return $this->ok(CommunitySafety::setChatBlock($clinic,$customer,$side,(bool)$d['blocked']));
    }

    public function blocks(Request $r) {
        CommunitySafety::ready(); $u=BookingFlow::user($r,'customer');
        $p=$r->validate(['page'=>['sometimes','integer','min:1']])['page']??1;
        $reviews=DB::table('community_review_blocks')->where('user_id',$u->id)->orderByDesc('id')->paginate(30,['id','source_review_id','created_at'],'page',$p);
        $clinics=DB::table('community_chat_blocks as b')->join('clinics as c','c.id','=','b.clinic_id')
            ->where('b.customer_id',$u->id)->where('b.blocked_by','customer')->orderByDesc('b.id')
            ->paginate(30,['b.id','b.clinic_id','c.name','b.created_at'],'page',$p);
        return $this->ok(['reviews'=>$reviews->items(),'clinics'=>$clinics->items(),
            'has_more'=>$reviews->hasMorePages()||$clinics->hasMorePages()]);
    }
    public function mine(Request $r) {
        CommunitySafety::ready();
        $actor=$r->user(); abort_unless($actor,401);
        abort_unless(in_array($actor->role,['customer','clinic_admin'],true),403);
        $page=$r->validate(['page'=>['sometimes','integer','min:1']])['page']??1;
        $rows=DB::table('community_reports')->where('reporter_id',$actor->id)->orderByDesc('id')
            ->paginate(30,['id','target_type','target_id','status','resolution','created_at','resolved_at'],'page',$page);
        return $this->ok(['reports'=>$rows->items(),'has_more'=>$rows->hasMorePages()]);
    }
    public function unblock(Request $r) {
        CommunitySafety::ready(); $u=BookingFlow::user($r,'customer');
        $d=$r->validate(['type'=>['required',Rule::in(['review','clinic'])],'id'=>['required','integer','min:1']]);
        if ($d['type']==='review') {
            $scope=DB::table('community_review_blocks')->where('id',$d['id'])->where('user_id',$u->id);
            abort_unless((clone $scope)->exists(),404);
            $scope->delete();
        }
        else {
            $row=DB::table('community_chat_blocks')->where('id',$d['id'])->where('customer_id',$u->id)->where('blocked_by','customer')->first();
            abort_unless($row,404);
            CommunitySafety::setChatBlock((int)$row->clinic_id,(int)$u->id,'customer',false);
        }
        return $this->ok(['unblocked'=>true]);
    }

    public function index(Request $r) {
        CommunitySafety::ready(); BookingFlow::user($r,'owner');
        $d=$r->validate(['status'=>['nullable',Rule::in(['pending','hidden','dismissed'])],'page'=>['sometimes','integer','min:1']]);
        $rows=DB::table('community_reports')->where('status',$d['status']??'pending')->orderByDesc('id')->paginate(20,['*'],'page',$d['page']??1);
        return $this->ok(['reports'=>$rows->getCollection()->map(function($report) {
            $target=$this->target($report->target_type,(int)$report->target_id);
            $report->target_exists=$target!==null;
            $report->current_version=$target?->version??null;
            $report->content=match($report->target_type) {
                'review'=>$target?->comment,'review_reply'=>$target?->body,
                'showcase'=>$target?->title."\n".($target?->description??''),'chat'=>$target?->message,
            };
            // Only the Super Admin sees the specific reported item's content; no full conversation is returned.
            $report->media=in_array($report->target_type,['review','showcase'],true)&&$target
                ? array_values(array_map(fn($m)=>array_intersect_key($m,array_flip(['type','url','role'])),
                    array_filter(json_decode($target->media??'[]',true)?:[],fn($m)=>is_array($m)&&is_string($m['url']??null)&&parse_url($m['url'],PHP_URL_SCHEME)==='https')))
                : [];
            return $report;
        })->values(),'has_more'=>$rows->hasMorePages()]);
    }

    public function resolve(Request $r,int $report) {
        CommunitySafety::ready(); $actor=BookingFlow::user($r,'owner');
        $d=$r->validate(['decision'=>['required',Rule::in(['hide','dismiss'])],
            'reason'=>['required','string','min:3','max:1000'],'target_version'=>['nullable','integer','min:1']]);
        abort_unless(mb_strlen(trim($d['reason']))>=3,422,'moderation_reason_required');
        $status=DB::transaction(function() use($actor,$report,$d) {
            $q=DB::table('community_reports')->where('id',$report);
            $item=(clone $q)->lockForUpdate()->first(); abort_unless($item,404);
            abort_unless($item->status==='pending',409,'report_already_resolved');
            if ($d['decision']==='hide') {
                $target=$this->target($item->target_type,(int)$item->target_id,true);
                abort_unless($target && (int)$target->clinic_id===(int)$item->clinic_id,409,'target_changed');
                if (isset($target->version)) abort_unless((int)$target->version===(int)($d['target_version']??0),409,'content_changed_reload');
                $now=now()->utc();
                match($item->target_type) {
                    'review'=>DB::table('reviews')->where('id',$target->id)->update(['moderation_hidden_at'=>$now,'moderated_by'=>$actor->id,'updated_at'=>$now]),
                    'review_reply'=>DB::table('clinic_review_replies')->where('id',$target->id)->update(['moderation_hidden_at'=>$now,'version'=>$target->version+1,'updated_at'=>$now]),
                    'chat'=>DB::table('clinic_chat_messages')->where('id',$target->id)->update(['moderation_hidden_at'=>$now]),
                    'showcase'=>DB::table('clinic_showcases')->where('id',$target->id)->update(['state'=>'rejected','moderation_reason'=>$d['reason'],'moderated_by'=>$actor->id,'published_at'=>null,'version'=>$target->version+1,'updated_at'=>$now]),
                };
            }
            $status=$d['decision']==='hide'?'hidden':'dismissed';
            $q->update(['status'=>$status,'moderator_id'=>$actor->id,'resolution'=>$d['reason'],'resolved_at'=>now(),'updated_at'=>now()]);
            CommunitySafety::audit((int)$actor->id,$item->target_type,(int)$item->target_id,
                'report.'.$status,$d['reason'],(int)$item->id,null,['target_version'=>$d['target_version']??null]);
            PlatformActivity::record((int)$actor->id,$report,'community.report.'.$status);
            return $status;
        },3);
        return $this->ok(['status'=>$status]);
    }

    public function restrictAccount(Request $r,int $report) {
        CommunitySafety::ready(); $actor=BookingFlow::user($r,'owner');
        $d=$r->validate(['action'=>['required',Rule::in(['suspend','resume'])],
            'version'=>['required','integer','min:0'],'reason'=>['required','string','min:3','max:1000']]);
        abort_unless(mb_strlen(trim($d['reason']))>=3,422,'moderation_reason_required');
        return $this->ok(DB::transaction(function()use($actor,$report,$d) {
            $item=DB::table('community_reports')->where('id',$report)->lockForUpdate()->first();
            abort_unless($item,404);
            $target=$this->target($item->target_type,(int)$item->target_id,true);
            abort_unless($target && (int)$target->clinic_id===(int)$item->clinic_id,409,'target_changed');
            $subject=match($item->target_type) {
                'review'=>(int)$target->user_id,
                'chat'=>$target->sender==='customer'?(int)$target->customer_id:0,
                default=>0,
            };
            $user=$subject?DB::table('users')->where('id',$subject)->lockForUpdate()->first():null;
            abort_unless($user && $user->role==='customer' && $subject!==(int)$actor->id,422,'customer_author_required');
            $scope=DB::table('community_account_restrictions')->where('user_id',$subject);
            $current=(clone $scope)->lockForUpdate()->first();
            $version=(int)($current?->version??0);
            abort_unless($version===(int)$d['version'],409,'restriction_changed_reload');
            $suspended=$d['action']==='suspend';
            if($current && (bool)$current->suspended===$suspended)return ['user_id'=>$subject,'suspended'=>$suspended,'version'=>$version];
            $values=['suspended'=>$suspended,'version'=>$version+1,'moderator_id'=>$actor->id,'reason'=>$d['reason'],'updated_at'=>now()->utc()];
            if($current)$scope->update($values);
            else DB::table('community_account_restrictions')->insert($values+['user_id'=>$subject,'created_at'=>now()->utc()]);
            CommunitySafety::audit((int)$actor->id,'account',$subject,'account.'.$d['action'],$d['reason'],
                $report,$subject,['from_version'=>$version,'to_version'=>$version+1,'scope'=>'community_content_write']);
            PlatformActivity::record((int)$actor->id,$subject,'community.account.'.$d['action']);
            return ['user_id'=>$subject,'suspended'=>$suspended,'version'=>$version+1];
        },3));
    }
}

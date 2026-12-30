<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\SuperAdminAccess;
use App\Support\CommunitySafety;
use App\Support\ClinicCatalogModeration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ReviewStudioController extends Controller {
    private function ok(array $data) { return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','no-store, private'); }
    private function clinic(Request $r,int $id): Clinic {
        $c=Clinic::findOrFail($id); $u=$r->user();
        abort_unless($u && ($u->isClinicAdmin() || SuperAdminAccess::allows($u)),403);
        if (!SuperAdminAccess::allows($u)) abort_unless($c->users()->where('users.id',$u->id)->wherePivot('is_active',true)->exists(),403);
        return $c;
    }
    private function services(Clinic $c): array {
        $raw=$c->upload_content;
        $content=is_array($raw)?$raw:(json_decode($raw??'{}',true)?:[]);
        return array_values(array_filter($content['services']??[],fn($s)=>is_array($s)&&isset($s['id'],$s['name'])));
    }
    private function page(Request $r): int { return (int)($r->validate(['page'=>['sometimes','integer','min:1']])['page']??1); }
    private function visibleReviews(?int $clinic=null) {
        return DB::table('reviews as r')->when($clinic!==null,fn($q)=>$q->where('r.clinic_id',$clinic))->where('r.is_verified',true)
            ->whereNull('r.moderation_hidden_at')->whereBetween('r.rating',[1,5])
            ->where(function($q) {
                $q->whereNull('r.booking_id')->orWhereExists(function($b){$b->selectRaw('1')->from('clinic_booking_requests as b')
                    ->whereColumn('b.id','r.booking_id')->whereColumn('b.user_id','r.user_id')->whereColumn('b.clinic_id','r.clinic_id');});
            });
    }
    private function safeMedia($raw): array {
        $list=is_array($raw)?$raw:(json_decode($raw??'[]',true)?:[]);
        return array_values(array_map(fn($m)=>array_intersect_key($m,array_flip(['id','type','role','url'])),array_filter($list,fn($m)=>is_array($m)&&in_array($m['type']??'', ['image','video'],true)&&is_string($m['url']??null)&&filter_var($m['url'],FILTER_VALIDATE_URL)&&parse_url($m['url'],PHP_URL_SCHEME)==='https')));
    }
    private function post(object $row): array {
        $c=Clinic::find($row->clinic_id);
        $service=null;
        if($c) foreach($this->services($c) as $s) if((string)$s['id']===(string)$row->service_id){$service=$s;break;}
        return ['id'=>(int)$row->id,'clinic_id'=>(int)$row->clinic_id,'clinic_name'=>$c?->name,'clinic_logo'=>$c?->logo,
            'content_review_flags'=>CommunitySafety::contentIssues($row->title.' '.$row->description),
            'service_id'=>$row->service_id,'service_name'=>$service&&ClinicCatalogModeration::isPublic($service)?$service['name']:null,'service_available'=>$service!==null&&ClinicCatalogModeration::isPublic($service),
            'title'=>$row->title,'description'=>$row->description,'category'=>$row->category,'kind'=>$row->kind,
            'tags'=>json_decode($row->tags,true)?:[],'media'=>$this->safeMedia($row->media),'cover_index'=>(int)$row->cover_index,
            'consent'=>(bool)$row->consent,'consent_confirmed'=>$row->community_consent_at!==null,'state'=>$row->state,'version'=>(int)$row->version,
            'moderation_reason'=>$row->moderation_reason,'published_at'=>$row->published_at];
    }
    private function listed($q,int $page): array {
        $p=$q->orderByDesc('id')->paginate(8,['*'],'page',$page);
        return ['posts'=>$p->getCollection()->map(fn($v)=>$this->post($v))->values(),'page'=>$p->currentPage(),'has_more'=>$p->hasMorePages()];
    }
    public function publicIndex(Request $r) {
        $d=$r->validate(['kind'=>['nullable',Rule::in(['before_after','influencer','showcase','tips'])],
            'clinic_id'=>['nullable','integer','min:1'],'category'=>['nullable','string','max:100'],'exclude'=>['nullable','integer','min:1']]);
        CommunitySafety::ready();
        $q=DB::table('clinic_showcases')->where('state','published')->where('consent',true)
            ->whereNotNull('community_consent_at')->whereIn('clinic_id',Clinic::where('is_active',true)->select('id'));
        CommunitySafety::filterClinics($q,$r->user('sanctum'));
        foreach(['kind','clinic_id','category'] as $k) if(isset($d[$k])) $q->where($k,$d[$k]);
        if(isset($d['exclude']))$q->where('id','!=',$d['exclude']);
        return $this->ok($this->listed($q,$this->page($r)));
    }
    public function publicShow(Request $r,int $post) {
        CommunitySafety::ready();
        $q=DB::table('clinic_showcases')->where('id',$post)->where('state','published')->where('consent',true)
            ->whereNotNull('community_consent_at')->whereIn('clinic_id',Clinic::where('is_active',true)->select('id'));
        $row=CommunitySafety::filterClinics($q,$r->user('sanctum'))->first();
        abort_unless($row,404); return $this->ok(['post'=>$this->post($row)]);
    }
    public function dashboard(Request $r,int $clinic) {
        $c=$this->clinic($r,$clinic); $base=$this->visibleReviews($clinic);
        $pending=$this->invitations($clinic)->whereNull('rv.id')->count();
        return $this->ok(['clinic'=>['id'=>$c->id,'name'=>$c->name,'logo'=>$c->logo],
            'services'=>array_map(fn($s)=>array_intersect_key($s,array_flip(['id','name','category'])),$this->services($c)),
            'stats'=>['rating'=>(clone $base)->count()>0?round((float)(clone $base)->avg('r.rating'),2):null,'review_count'=>(clone $base)->count(),
                'published_count'=>DB::table('clinic_showcases')->where('clinic_id',$clinic)->where('state','published')->count(),
                'awaiting_review'=>$pending]]);
    }
    public function clinicPosts(Request $r,int $clinic) {
        $this->clinic($r,$clinic);
        return $this->ok($this->listed(DB::table('clinic_showcases')->where('clinic_id',$clinic),$this->page($r)));
    }
    public function save(Request $r,int $clinic,?int $post=null) {
        $this->clinic($r,$clinic);
        $r->validate(['payload'=>['required','json','max:20000'],'files'=>['sometimes','array','max:7'],
            'files.*'=>['file','mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/quicktime','max:51200']]);
        $d=validator(json_decode($r->input('payload'),true),[
            'request_key'=>['required','uuid'],
            'title'=>['required','string','max:180'],'description'=>['required','string','max:10000'],
            'service_id'=>['required','string','max:100'],'category'=>['required','string','max:100'],
            'kind'=>['required',Rule::in(['before_after','influencer','showcase','tips'])],
            'tags'=>['present','array','max:8'],'tags.*'=>['string','max:40'],
            'consent'=>['required','boolean'],'terms_version'=>['nullable','string','max:40'],'version'=>['required','integer','min:0'],
            'retain'=>['present','array','max:7'],'retain.*'=>['string','distinct'],
            'roles'=>['present','array','max:7'],'roles.*'=>[Rule::in(['image','before','after','video'])],
            'cover_index'=>['required','integer','min:0','max:6'],
        ])->validate();
        CommunitySafety::requireTerms((int)$r->user()->id,$d['terms_version']??null);
        $files=$r->file('files',[]); abort_if($files!==[] && !$d['consent'],422,'media_consent_required'); $stored=[]; $removed=[];
        $hash=hash('sha256',json_encode($d,JSON_THROW_ON_ERROR).implode(';',array_map(fn($f)=>hash_file('sha256',$f->getRealPath()),$files)));
        try {
            $result=DB::transaction(function()use($r,$clinic,$post,$d,$files,$hash,&$stored,&$removed){
                Clinic::whereKey($clinic)->lockForUpdate()->firstOrFail();
                $c=$this->clinic($r,$clinic);
                if(!$post){
                    $retry=DB::table('clinic_showcases')->where('clinic_id',$clinic)->where('request_key',$d['request_key'])->first();
                    if($retry){abort_unless(hash_equals($retry->request_hash,$hash),409,'request_already_saved_reload');return $retry;}
                }
                $service=collect($this->services($c))->first(fn($s)=>(string)$s['id']===$d['service_id']);
                abort_unless($service,422,'service_not_in_clinic');
                abort_unless(trim($d['title'])!==''&&trim($d['description'])!==''&&trim($d['category'])!=='',422,'empty_content');
                $row=$post?DB::table('clinic_showcases')->where('clinic_id',$clinic)->where('id',$post)->lockForUpdate()->first():null;
                if($post)abort_unless($row,404);
                abort_unless(($row?(int)$row->version:0)===$d['version'],409,'content_changed_reload');
                $old=$row?json_decode($row->media,true):[];
                $media=[];
                $removed=array_values(array_filter($old,fn($m)=>!in_array($m['id'],$d['retain'],true)));
                foreach($d['retain'] as $id){$m=collect($old)->firstWhere('id',$id);abort_unless($m,422,'invalid_retained_media');$media[]=$m;}
                abort_unless(count($files)===count($d['roles']),422,'media_roles_mismatch');
                abort_unless(count($media)+count($files)<=7,422,'too_many_media');
                $videoCount=count(array_filter($media,fn($m)=>$m['type']==='video'));
                foreach($files as $i=>$file){
                    $video=str_starts_with($file->getMimeType(),'video/');
                    if($video)$videoCount++;
                    abort_unless($video?($d['roles'][$i]==='video'):($d['roles'][$i]!=='video'&&$file->getSize()<=5*1024*1024),422,'invalid_media_role_or_size');
                }
                abort_unless($videoCount<=1,422,'too_many_videos');
                foreach($files as $i=>$file){
                    $video=str_starts_with($file->getMimeType(),'video/'); $role=$d['roles'][$i];
                    abort_unless($video?($role==='video'):($role!=='video'&&$file->getSize()<=5*1024*1024),422,'invalid_media_role_or_size');
                    $path=$file->store('clinic-showcases/'.$clinic,'supabase');abort_unless(is_string($path)&&$path!=='',503,'upload_failed');$stored[]=$path;
                    $url=Storage::disk('supabase')->url($path);abort_unless(parse_url($url,PHP_URL_SCHEME)==='https',503,'https_storage_required');
                    $media[]=['id'=>(string)Str::uuid(),'type'=>$video?'video':'image','role'=>$role,'url'=>$url,'path'=>$path,'sha256'=>hash_file('sha256',$file->getRealPath())];
                }
                abort_unless(count($media)<=7&&count(array_filter($media,fn($m)=>$m['type']==='video'))<=1,422,'too_many_media');
                abort_unless($media===[]?$d['cover_index']===0:isset($media[$d['cover_index']]),422,'invalid_cover');
                $values=array_intersect_key($d,array_flip(['title','description','service_id','category','kind','consent','cover_index']));
                $values+=['community_consent_at'=>$d['consent']?now()->utc():null,'community_consent_by'=>$d['consent']?$r->user()->id:null,'tags'=>json_encode($d['tags'],JSON_THROW_ON_ERROR),'media'=>json_encode($media,JSON_THROW_ON_ERROR),
                    'state'=>'draft','moderation_reason'=>null,'moderated_by'=>null,'published_at'=>null,'version'=>$d['version']+1,'updated_at'=>now()];
                if($row) DB::table('clinic_showcases')->where('id',$post)->update($values);
                else $post=DB::table('clinic_showcases')->insertGetId($values+['clinic_id'=>$clinic,'request_key'=>$d['request_key'],'request_hash'=>$hash,'created_at'=>now()]);
                return DB::table('clinic_showcases')->where('id',$post)->first();
            },1);
        }catch(\Throwable $e){foreach($stored as $path){try{Storage::disk('supabase')->delete($path);}catch(\Throwable $cleanup){report($cleanup);}}throw $e;}
        foreach($removed as $m){if(\App\Support\OwnedMediaPath::allows($m['path'] ?? null, 'clinic-showcases/'.$clinic))try{Storage::disk('supabase')->delete($m['path']);}catch(\Throwable $e){report($e);}}
        return $this->ok(['post'=>$this->post($result)]);
    }
    public function state(Request $r,int $clinic,int $post) {
        $this->clinic($r,$clinic);
        $d=$r->validate(['version'=>['required','integer','min:1'],'action'=>['required',Rule::in(['submit','withdraw'])]]);
        $row=DB::transaction(function()use($r,$clinic,$post,$d){
            Clinic::whereKey($clinic)->lockForUpdate()->firstOrFail();$c=$this->clinic($r,$clinic);
            $row=DB::table('clinic_showcases')->where('clinic_id',$clinic)->where('id',$post)->lockForUpdate()->first();abort_unless($row,404);
            abort_unless((int)$row->version===(int)$d['version'],409,'content_changed_reload');
            if($d['action']==='submit'){
                CommunitySafety::requireTerms((int)$r->user()->id,$r->input('terms_version'));
                abort_unless(in_array($row->state,['draft','rejected'],true),409,'invalid_state');
                abort_unless($row->consent && $row->community_consent_at!==null,422,'consent_required');$media=json_decode($row->media,true);
                abort_unless(CommunitySafety::validShowcaseMedia($media,$row->kind),422,'invalid_before_after_media');
                abort_unless(collect($this->services($c))->contains(fn($s)=>(string)$s['id']===$row->service_id&&ClinicCatalogModeration::isPublic($s)),422,'service_unavailable');
                if($row->kind==='before_after')abort_unless(collect($media)->contains('role','before')&&collect($media)->contains('role','after'),422,'before_after_pair_required');
            }
            DB::table('clinic_showcases')->where('id',$post)->update(['state'=>$d['action']==='submit'?'pending':'draft',
                'published_at'=>null,'moderation_reason'=>null,'version'=>$row->version+1,'updated_at'=>now()]);
            return DB::table('clinic_showcases')->where('id',$post)->first();
        });return $this->ok(['post'=>$this->post($row)]);
    }
    public function ownerPosts(Request $r) {
        abort_unless(SuperAdminAccess::allows($r->user()),403);
        $state=$r->validate(['state'=>['nullable',Rule::in(['pending','published','rejected','draft'])]])['state']??'pending';
        return $this->ok($this->listed(DB::table('clinic_showcases')->where('state',$state),$this->page($r)));
    }
    public function moderate(Request $r,int $post) {
        CommunitySafety::ready();
        abort_unless(SuperAdminAccess::allows($r->user()),403);
        $d=$r->validate(['version'=>['required','integer','min:1'],'decision'=>['required',Rule::in(['published','rejected'])],
            'reason'=>['nullable','string','max:2000',Rule::requiredIf($r->input('decision')==='rejected')]]);
        $existing=DB::table('clinic_showcases')->where('id',$post)->first();abort_unless($existing,404);
        $row=DB::transaction(function()use($r,$post,$d,$existing){
            $c=Clinic::whereKey($existing->clinic_id)->lockForUpdate()->firstOrFail();
            $row=DB::table('clinic_showcases')->where('id',$post)->lockForUpdate()->first();abort_unless($row,404);
            abort_unless((int)$row->version===(int)$d['version'],409,'content_changed_reload');
            abort_unless(in_array($row->state,['pending','published'],true),409,'invalid_state');
            if($d['decision']==='published'){
                $issues=CommunitySafety::contentIssues($row->title.' '.$row->description);
                abort_if($issues!==[] && mb_strlen(trim($d['reason']??''))<3,422,'content_claims_require_review_reason');
                abort_unless($row->consent && $row->community_consent_at!==null &&
                    CommunitySafety::validShowcaseMedia(json_decode($row->media,true)?:[],$row->kind),422,'invalid_publication');
                abort_unless(collect($this->services($c))->contains(fn($s)=>(string)$s['id']===$row->service_id&&ClinicCatalogModeration::isPublic($s)),422,'service_unavailable');
            }
            DB::table('clinic_showcases')->where('id',$post)->update(['state'=>$d['decision'],'moderation_reason'=>$d['reason']??null,
                'moderated_by'=>$r->user()->id,'published_at'=>$d['decision']==='published'?now():null,'version'=>$row->version+1,'updated_at'=>now()]);
            CommunitySafety::audit((int)$r->user()->id,'showcase',$post,'showcase.'.$d['decision'],
                $d['reason']??'Consent, media and publication prerequisites reviewed.',null,null,
                ['version'=>$row->version,'content_review_flags'=>CommunitySafety::contentIssues($row->title.' '.$row->description)]);
            return DB::table('clinic_showcases')->where('id',$post)->first();
        });return $this->ok(['post'=>$this->post($row)]);
    }
    public function reviews(Request $r,int $clinic) {
        $this->clinic($r,$clinic);$p=$this->visibleReviews($clinic)
            ->leftJoin('clinic_review_replies as reply','reply.review_id','=','r.id')
            ->leftJoin('clinic_booking_requests as b','b.id','=','r.booking_id')
            ->orderByDesc('r.id')->paginate(8,['r.id','r.rating','r.comment','r.media','r.created_at','b.offer_name',
                'reply.body as reply','reply.version as reply_version'],'page',$this->page($r));
        return $this->ok(['clinic_id'=>$clinic,'reviews'=>$p->getCollection()->map(function($r){$r->media=$this->safeMedia($r->media);$r->verified=true;return $r;})->values(),
            'page'=>$p->currentPage(),'has_more'=>$p->hasMorePages()]);
    }
    public function reply(Request $r,int $clinic,int $review) {
        $this->clinic($r,$clinic);$d=$r->validate(['body'=>['required','string','max:2000'],'version'=>['required','integer','min:0']]);
        abort_unless(trim($d['body'])!=='',422,'empty_reply');
        CommunitySafety::requireTerms((int)$r->user()->id,$r->input('terms_version'));
        DB::transaction(function()use($r,$clinic,$review,$d){
            Clinic::whereKey($clinic)->lockForUpdate()->firstOrFail();$this->clinic($r,$clinic);
            abort_unless($this->visibleReviews($clinic)->where('r.id',$review)->lockForUpdate()->first(),404);
            $old=DB::table('clinic_review_replies')->where('review_id',$review)->first();
            abort_unless(($old?(int)$old->version:0)===(int)$d['version'],409,'reply_changed_reload');
            abort_if($old && $old->moderation_hidden_at!==null,409,'reply_hidden_by_moderator');
            $values=['clinic_id'=>$clinic,'actor_id'=>$r->user()->id,'body'=>$d['body'],'version'=>$d['version']+1,'updated_at'=>now()];
            if($old)DB::table('clinic_review_replies')->where('review_id',$review)->update($values);
            else DB::table('clinic_review_replies')->insert($values+['review_id'=>$review,'created_at'=>now()]);
        });return $this->ok(['saved'=>true]);
    }
    public function publicReviews(Request $r,int $clinic) {
        Clinic::whereKey($clinic)->where('is_active',true)->firstOrFail();
        CommunitySafety::ready();
        $base=CommunitySafety::filterReviewAuthors($this->visibleReviews($clinic),$r->user('sanctum'));
        CommunitySafety::filterClinics($base,$r->user('sanctum'),'r.clinic_id');
        $p=$base->leftJoin('clinic_review_replies as reply',function($j){$j->on('reply.review_id','=','r.id')->whereNull('reply.moderation_hidden_at');})
            ->leftJoin('clinic_booking_requests as b','b.id','=','r.booking_id')->orderByDesc('r.id')
            ->paginate(8,['r.id','r.rating','r.comment','r.media','r.community_media_consent_at','r.created_at','b.offer_name','reply.body as reply'],'page',$this->page($r));
        return $this->ok(['clinic_id'=>$clinic,'reviews'=>$p->getCollection()->map(function($r){$r->media=$r->community_media_consent_at!==null?$this->safeMedia($r->media):[];unset($r->community_media_consent_at);$r->verified=true;return $r;})->values(),
            'page'=>$p->currentPage(),'has_more'=>$p->hasMorePages()]);
    }
    public function publicFeedback(Request $r) {
        CommunitySafety::ready();
        $base=CommunitySafety::filterReviewAuthors($this->visibleReviews(),$r->user('sanctum'));
        CommunitySafety::filterClinics($base,$r->user('sanctum'),'r.clinic_id');
        $p=$base->join('clinics as c','c.id','=','r.clinic_id')->where('c.is_active',true)
            ->leftJoin('clinic_review_replies as reply',function($j){$j->on('reply.review_id','=','r.id')->whereNull('reply.moderation_hidden_at');})
            ->leftJoin('clinic_booking_requests as b','b.id','=','r.booking_id')->orderByDesc('r.id')
            ->paginate(8,['r.id','r.clinic_id','c.name as clinic_name','r.rating','r.comment','r.media','r.community_media_consent_at','r.created_at','b.offer_name','reply.body as reply'],'page',$this->page($r));
        return $this->ok(['reviews'=>$p->getCollection()->map(function($r){$r->media=$r->community_media_consent_at!==null?$this->safeMedia($r->media):[];unset($r->community_media_consent_at);$r->verified=true;return $r;})->values(),
            'page'=>$p->currentPage(),'has_more'=>$p->hasMorePages()]);
    }
    private function invitations(int $clinic) {
        return DB::table('booking_flow_events as e')->join('clinic_booking_requests as b','b.id','=','e.booking_id')
            ->leftJoin('reviews as rv',function($j){$j->on('rv.booking_id','=','b.id')->on('rv.user_id','=','b.user_id')->on('rv.clinic_id','=','b.clinic_id');})
            ->leftJoin('booking_flow_reads as rd',function($j){$j->on('rd.event_key','=','e.event_key')->on('rd.user_id','=','b.user_id');})
            ->where('b.clinic_id',$clinic)->where('e.kind','visit_completed');
    }
    public function invites(Request $r,int $clinic) {
        $this->clinic($r,$clinic);$p=$this->invitations($clinic)->orderByDesc('e.id')->paginate(8,
            ['b.id as booking_id','b.offer_name','e.created_at','rv.id as review_id','rd.read_at'],'page',$this->page($r));
        return $this->ok(['invitations'=>$p->getCollection()->map(fn($i)=>['booking_id'=>(int)$i->booking_id,'offer_name'=>$i->offer_name,
            'created_at'=>$i->created_at,'status'=>$i->review_id?'reviewed':($i->read_at?'read':'awaiting_review')])->values(),
            'page'=>$p->currentPage(),'has_more'=>$p->hasMorePages(),'delivery'=>'existing_in_app_event']);
    }
    public function invite(Request $r,int $clinic,int $booking) {
        $this->clinic($r,$clinic);
        $row=DB::table('clinic_booking_requests')->where('clinic_id',$clinic)->where('id',$booking)->first();abort_unless($row,404);
        abort_unless(DB::table('booking_flow_events')->where('booking_id',$booking)->where('kind','visit_completed')->exists(),409,'complete_visit_first');
        abort_if(DB::table('reviews')->where('booking_id',$booking)->exists(),409,'already_reviewed');
        // A completed visit already owns one persistent invitation; never create duplicate reminders.
        return $this->ok(['booking_id'=>$booking,'already_sent'=>true,'delivery'=>'existing_in_app_event']);
    }
}

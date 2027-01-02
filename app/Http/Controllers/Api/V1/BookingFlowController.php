<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\BookingDocuments;
use App\Support\FinanceWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class BookingFlowController extends Controller {
    private function ready(): void { abort_unless(BookingFlow::enabled(),503,'booking_flow_migration_required'); }
    private function json(array $value,int $status=200) { return response()->json(['success'=>true,'data'=>$value],$status)->header('Cache-Control','no-store, private'); }
    private function keys(Request $r,array $allowed): void { if(array_diff(array_keys($r->all()),$allowed)) throw ValidationException::withMessages(['request'=>'unsupported_fields']); }
    private function booking(Request $r,int $id,string $role,?int $clinic=null): object {
        $user=BookingFlow::user($r,$role,$clinic);$this->ready();
        $q=DB::table('clinic_booking_requests')->where('id',$id);
        if($role==='customer')$q->where('user_id',$user->id);
        if($role==='clinic')$q->where('clinic_id',$clinic);
        $b=$q->first();abort_unless($b,404);return $b;
    }
    private function completedVisit(int $booking): ?object
    {
        return DB::table('booking_flow_events')->where('booking_id', $booking)
            ->where('event_key', 'visit_completed_'.$booking)->first(['created_at']);
    }

    private function visitCanClose(object $booking, string $agreementStatus): bool
    {
        if ($booking->status !== 'confirmed' || $agreementStatus !== 'accepted' ||
            !$booking->appointment_date || !$booking->appointment_time) {
            return false;
        }

        $local = $booking->appointment_date.' '.substr($booking->appointment_time, 0, 5);
        return CarbonImmutable::createFromFormat('!Y-m-d H:i', $local, 'Asia/Bangkok')->lte(CarbonImmutable::now());
    }

    public function completeVisit(Request $request, int $clinic, int $booking)
    {
        $actor = BookingFlow::user($request, 'clinic', $clinic);
        $this->ready();
        $this->keys($request, ['booking_version']);
        $data = $request->validate(['booking_version' => ['required', 'integer', 'min:0']]);

        $row = DB::transaction(function () use ($actor, $request, $clinic, $booking, $data) {
            Clinic::whereKey($clinic)->lockForUpdate()->firstOrFail();
            BookingFlow::user($request, 'clinic', $clinic);
            $row = DB::table('clinic_booking_requests')->where('id', $booking)
                ->where('clinic_id', $clinic)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($this->completedVisit($booking)) return $row;

            abort_unless((int) $row->version === (int) $data['booking_version'], 409, 'booking_changed');
            abort_unless($this->visitCanClose($row, BookingFlow::status(BookingFlow::latest($booking))), 409, 'visit_not_ready');
            BookingFlow::event($row, (int) $actor->id, 'visit_completed', 'visit_completed_'.$booking);

            return $row;
        }, 3);

        return $this->json($this->view($row, 'clinic'));
    }

    public function submitVisitReview(Request $request, int $booking)
    {
        $actor = BookingFlow::user($request, 'customer');
        $this->ready();
        abort_unless(Schema::hasColumn('reviews', 'booking_id'), 503, 'visit_reviews_migration_required');
        $this->keys($request, ['rating', 'comment', 'photos', 'video', 'terms_version', 'media_consent']);
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'terms_version' => ['nullable','string','max:40'],
            'media_consent' => ['sometimes','accepted'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'photos' => ['sometimes', 'array', 'max:2'],
            'photos.*' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:2048'],
            'video' => ['sometimes', 'required', 'file', 'mimetypes:video/mp4,video/quicktime', 'max:8192'],
        ]);

        $files = array_map(fn ($file) => ['image', $file], $request->file('photos', []));
        if ($request->hasFile('video')) {
            $files[] = ['video', $request->file('video')];
        }
        \App\Support\CommunitySafety::requireTerms((int)$actor->id,$data['terms_version']??null);
        abort_if($files !== [] && !$request->boolean('media_consent'),422,'media_consent_required');
        $stored = [];
        try {
            $row = DB::transaction(function () use ($actor, $booking, $data, $files, &$stored) {
                \App\Support\CommunitySafety::requireTerms((int)$actor->id,$data['terms_version']??null);
                $row = DB::table('clinic_booking_requests')->where('id', $booking)
                    ->where('user_id', $actor->id)->lockForUpdate()->first();
                abort_unless($row, 404);
                abort_unless($this->completedVisit($booking), 409, 'visit_not_completed');
                // review-studio-review-complete-v1: the existing transaction also consumes the invitation.
                // Scope mismatch or upload errors still roll back this read together with the review.
                DB::table('booking_flow_reads')->insertOrIgnore([
                    'event_key'=>'visit_completed_'.$booking, 'user_id'=>$actor->id, 'read_at'=>now()->utc(),
                ]);
                $existing = DB::table('reviews')->where('booking_id', $booking)->first();
                if ($existing !== null) {
                    abort_unless(
                        (int) $existing->user_id === (int) $row->user_id
                        && (int) $existing->clinic_id === (int) $row->clinic_id,
                        409,
                        'visit_review_scope_mismatch'
                    );
                    return $row;
                }

                $media = [];
                if ($files !== []) {
                    abort_unless(Schema::hasColumn('reviews', 'media'), 503, 'review_media_migration_required');
                    $disk = \Illuminate\Support\Facades\Storage::disk('supabase');
                    foreach ($files as [$type, $file]) {
                        $path = $file->store('review-media/'.$booking, 'supabase');
                        abort_unless(is_string($path) && $path !== '', 503, 'review_media_upload_failed');
                        $stored[] = $path;
                        $url = $disk->url($path);
                        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https', 503, 'review_media_storage_unavailable');
                        $media[] = ['type' => $type, 'url' => $url];
                    }
                }
                DB::table('reviews')->insert([
                    'booking_id' => $booking,
                    'user_id' => $actor->id,
                    'clinic_id' => $row->clinic_id,
                    'rating' => (int) $data['rating'],
                    'comment' => $data['comment'] ?? null,
                    'is_verified' => true,
                    ...($media === [] ? [] : ['media' => json_encode($media, JSON_THROW_ON_ERROR), 'community_media_consent_at'=>now()->utc()]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                BookingFlow::event($row, (int) $actor->id, 'visit_review_submitted', 'visit_review_'.$booking);

                return $row;
            }, $files === [] ? 3 : 1);
        } catch (\Throwable $error) {
            foreach ($stored as $path) {
                try {
                    \Illuminate\Support\Facades\Storage::disk('supabase')->delete($path);
                } catch (\Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $error;
        }

        return $this->json($this->view($row, 'customer'));
    }

    private function view(object $b,string $role): array {
        $a=BookingFlow::latest((int)$b->id);$state=BookingFlow::status($a);
        $terms=$a?json_decode($a->terms,true,512,JSON_THROW_ON_ERROR):null;
        $clinic=Clinic::findOrFail($b->clinic_id);
        $s=new FinanceWorkspace();$s->ready();$financial=$s->rows()->where('b.id',$b->id)->first();
        $payment=$s->present($financial,$role);
        $order=DB::table('finance_orders')->where('booking_id',$b->id)->first();
        $locked=$order && $order->payment_status!=='unpaid';
        if($order&&\Illuminate\Support\Facades\Schema::hasTable('finance_transfer_evidence'))$locked=$locked||DB::table('finance_transfer_evidence')->where('finance_order_id',$order->id)->exists();
        $closed=in_array($b->status,['cancelled','rejected'],true);
        $completed=$this->completedVisit((int)$b->id);
        $reviewEnabled=Schema::hasColumn('reviews','booking_id');
        $reviewColumns = $role === 'owner' ? ['rating', 'comment'] : ['rating'];
        if ($role === 'owner' && $reviewEnabled && Schema::hasColumn('reviews', 'media')) {
            $reviewColumns[] = 'media';
        }
        $review=$completed&&$reviewEnabled ? DB::table('reviews')->where('booking_id',$b->id)->where('clinic_id',$b->clinic_id)->where('user_id',$b->user_id)->first($reviewColumns) : null;
        return [
            'flow_version'=>1,
            'fee_policy_enabled'=>\App\Support\FinanceRuntimeControl::feeEnabled(),
            'booking'=>['id'=>(int)$b->id,'version'=>(int)$b->version,'status'=>$b->status,'appointment_date'=>$b->appointment_date,'appointment_time'=>$b->appointment_time,'note'=>$b->note,'decision_note'=>$b->decision_note],
            'clinic'=>['id'=>(int)$b->clinic_id,'name'=>$clinic->name],
            'customer'=>['id'=>(int)$b->user_id,'name'=>DB::table('users')->where('id',$b->user_id)->value('name')],
            'offer'=>['kind'=>$b->offer_kind,'id'=>$b->offer_id,'name'=>$b->offer_name],
            'quoted_amount_satang'=>BookingFlow::satang($b->quoted_price,'quote'),
            'agreement'=>$a?['revision'=>(int)$a->revision,'status'=>$state,'terms_hash'=>$a->terms_hash,'terms'=>$terms,
                'offered_at'=>CarbonImmutable::parse($a->offered_at,'UTC')->toIso8601String(),'expires_at'=>CarbonImmutable::parse($a->expires_at,'UTC')->toIso8601String(),
                'accepted_at'=>$a->accepted_at?CarbonImmutable::parse($a->accepted_at,'UTC')->toIso8601String():null]:null,
            'workflow_status'=>$closed?$b->status:(!$a&&$b->status==='confirmed'?'legacy_confirmation_requires_agreement':$state),
            'clinic_fee'=>$role==='customer'?null:(
                \App\Support\FixedBookingFee::fromTerms($terms)
                ?? ($a===null&&\App\Support\FinanceRuntimeControl::feeEnabled()
                    ? \App\Support\FixedBookingFee::quote(BookingFlow::satang($b->quoted_price,'quote'))+['estimate'=>true] : null)),
            'service_visit'=>[
                'completed_at'=>$completed?CarbonImmutable::parse($completed->created_at,'UTC')->toIso8601String():null,
                'rating'=>$review?(int)$review->rating:null,
                ...($role==='owner' ? ['review_comment'=>$review?->comment, 'review_media'=>json_decode($review->media ?? '[]', true) ?? []] : []),
            ],
            'payment'=>$payment,
            'actions'=>['can_propose'=>$role==='clinic'&&!$closed&&!$locked&&!$completed,
                'can_complete_visit'=>$role==='clinic'&&!$completed&&$this->visitCanClose($b,$state),
                'can_review_visit'=>$role==='customer'&&(bool)$completed&&$reviewEnabled&&!$review,
                'can_accept'=>$role==='customer'&&!$closed&&$state==='awaiting_customer',
                'can_decline'=>$role==='customer'&&!$closed&&$state==='awaiting_customer',
                'can_cancel'=>$role==='customer'&&!$closed&&!$order&&$state!=='accepted'],
            'documents'=>array_merge(BookingDocuments::availability($b,$a,$payment),$role==='owner'?['issuer_profile'=>BookingDocuments::issuer()?json_decode(BookingDocuments::issuer()->profile,true):null]:[]),
        ];
    }
    public function show(Request $r,int $booking){return $this->json($this->view($this->booking($r,$booking,'customer'),'customer'));}
    public function clinicShow(Request $r,int $clinic,int $booking){return $this->json($this->view($this->booking($r,$booking,'clinic',$clinic),'clinic'));}
    public function ownerShow(Request $r,int $booking){return $this->json($this->view($this->booking($r,$booking,'owner'),'owner'));}
    public function propose(Request $r,int $clinic,int $booking) {
        $actor=BookingFlow::user($r,'clinic',$clinic);$this->ready();
        $this->keys($r,['booking_version','agreement_revision','details','sessions','location','total','original','discount','appointment_date','appointment_time','duration_minutes','expires_at','reschedule_terms','cancellation_terms','refund_terms','additional_cost_terms','fee_policy']);
        $d=$r->validate([
            'booking_version'=>['required','integer','min:0'],'agreement_revision'=>['required','integer','min:0'],
            'details'=>['required','string','max:6000'],'sessions'=>['required','integer','min:1','max:999'],
            'location'=>['required','string','max:1000'],'total'=>['required','string','max:13'],
            'original'=>['nullable','string','max:13'],'discount'=>['nullable','string','max:13'],
            'appointment_date'=>['required','date_format:Y-m-d'],'appointment_time'=>['required','date_format:H:i'],
            'duration_minutes'=>['required','integer','min:1','max:1440'],'expires_at'=>['required','date'],
            'reschedule_terms'=>['required','string','max:3000'],'cancellation_terms'=>['required','string','max:3000'],
            'refund_terms'=>['required','string','max:3000'],'additional_cost_terms'=>['required','string','max:3000'],
        ]);
        $feeEnabled = \App\Support\FinanceRuntimeControl::feeEnabled();
        if($feeEnabled)
            abort_unless($r->input('fee_policy')==='fixed_booking_fee_v1',422,'fee_policy_acknowledgement_required');
        $row=DB::transaction(function()use($r,$actor,$clinic,$booking,$d,$feeEnabled){
            $c=Clinic::whereKey($clinic)->lockForUpdate()->firstOrFail();BookingFlow::user($r,'clinic',$clinic);
            abort_unless($c->is_active,409,'clinic_unavailable');
            $b=DB::table('clinic_booking_requests')->where('id',$booking)->where('clinic_id',$clinic)->lockForUpdate()->first();abort_unless($b,404);
            abort_if($this->completedVisit($booking),409,'visit_already_completed');
            $order=BookingFlow::mutable($b);$previous=BookingFlow::latest($booking);
            abort_unless((int)$b->version===(int)$d['booking_version']&&(int)($previous->revision??0)===(int)$d['agreement_revision'],409,'booking_changed');
            $total=BookingFlow::satang($d['total'],'total');
            $original=isset($d['original'])?BookingFlow::satang($d['original'],'original'):null;
            $discount=isset($d['discount'])?BookingFlow::satang($d['discount'],'discount'):null;
            if(($original===null)!==($discount===null)||($original!==null&&($discount>$original||$original-$discount!==$total)))throw ValidationException::withMessages(['discount'=>'amounts_do_not_match']);
            $terms=['offer_kind'=>$b->offer_kind,'offer_id'=>$b->offer_id,'offer_name'=>$b->offer_name,'clinic_name'=>$c->name,
                'details'=>$d['details'],'sessions'=>(int)$d['sessions'],'location'=>$d['location'],
                'total_satang'=>$total,'original_satang'=>$original,'discount_satang'=>$discount,'currency'=>'THB','payment_mode'=>'full',
                'appointment_date'=>$d['appointment_date'],'appointment_time'=>$d['appointment_time'],'duration_minutes'=>(int)$d['duration_minutes'],
                'reschedule_terms'=>$d['reschedule_terms'],'cancellation_terms'=>$d['cancellation_terms'],'refund_terms'=>$d['refund_terms'],'additional_cost_terms'=>$d['additional_cost_terms']];
            if($feeEnabled)
                $terms['clinic_fee']=\App\Support\FixedBookingFee::quote($total);
            BookingFlow::checkTime($c,$terms,$booking,false);
            $expiry=CarbonImmutable::parse($d['expires_at'])->utc();
            $visit=CarbonImmutable::createFromFormat('!Y-m-d H:i',$terms['appointment_date'].' '.$terms['appointment_time'],'Asia/Bangkok')->utc();
            abort_if($expiry->isPast()||$expiry>$visit,422,'invalid_offer_expiry');
            if($previous)DB::table('booking_agreements')->where('id',$previous->id)->update(['superseded_at'=>now()->utc()]);
            $revision=(int)($previous->revision??0)+1;$json=json_encode($terms,JSON_THROW_ON_ERROR);
            DB::table('booking_agreements')->insert(['booking_id'=>$booking,'revision'=>$revision,'terms'=>$json,'terms_hash'=>hash('sha256',$json),'offered_by'=>$actor->id,'offered_at'=>now()->utc(),'expires_at'=>$expiry]);
            DB::table('clinic_booking_requests')->where('id',$booking)->update(['status'=>'pending','version'=>(int)$b->version+1,'updated_at'=>now()->utc()]);
            if($order)DB::table('finance_orders')->where('id',$order->id)->update(['version'=>(int)$order->version+1,'updated_at'=>now()->utc()]);
            $b=DB::table('clinic_booking_requests')->where('id',$booking)->first();
            BookingFlow::event($b,$actor->id,'terms_offered','proposal_'.$booking.'_'.$revision,['agreement_revision'=>$revision,'terms'=>$terms]);
            return $b;
        });
        return $this->json($this->view($row,'clinic'),201);
    }
    public function respond(Request $r,int $booking) {
        $actor=BookingFlow::user($r,'customer');$this->ready();$this->keys($r,['revision','terms_hash','decision']);
        $d=$r->validate(['revision'=>['required','integer','min:1'],'terms_hash'=>['required','string','size:64'],'decision'=>['required','in:accept,decline']]);
        $owned=$this->booking($r,$booking,'customer');
        $row=DB::transaction(function()use($r,$actor,$owned,$booking,$d){
            $c=Clinic::whereKey($owned->clinic_id)->lockForUpdate()->firstOrFail();BookingFlow::user($r,'customer');
            $b=DB::table('clinic_booking_requests')->where('id',$booking)->where('user_id',$actor->id)->lockForUpdate()->first();abort_unless($b,404);
            $a=BookingFlow::latest($booking);abort_unless($a&&(int)$a->revision===(int)$d['revision']&&hash_equals($a->terms_hash,$d['terms_hash']),409,'agreement_changed');
            abort_if(in_array($b->status,['cancelled','rejected'],true),409,'booking_closed');
            if(($d['decision']==='accept'&&$a->accepted_at!==null)||($d['decision']==='decline'&&$a->declined_at!==null))return $b;
            abort_unless(BookingFlow::status($a)==='awaiting_customer',409,'agreement_not_open');
            abort_unless(hash_equals($a->terms_hash,hash('sha256',$a->terms)),409,'agreement_integrity_error');
            BookingFlow::mutable($b);
            if($d['decision']==='decline') {
                DB::table('booking_agreements')->where('id',$a->id)->update(['declined_by'=>$actor->id,'declined_at'=>now()->utc()]);
                BookingFlow::event($b,$actor->id,'terms_declined','declined_'.$a->id,['agreement_revision'=>(int)$a->revision]);return $b;
            }
            abort_unless($c->is_active,409,'clinic_unavailable');
            $terms=json_decode($a->terms,true,512,JSON_THROW_ON_ERROR);BookingFlow::checkTime($c,$terms,$booking,true);
            DB::table('clinic_booking_requests')->where('id',$booking)->update([
                'quoted_price'=>BookingFlow::baht($terms['total_satang']),'appointment_date'=>$terms['appointment_date'],
                'appointment_time'=>$terms['appointment_time'].':00','duration_minutes'=>$terms['duration_minutes'],
                'status'=>'confirmed','version'=>(int)$b->version+1,'decided_by'=>$a->offered_by,'decided_at'=>$a->offered_at,'updated_at'=>now()->utc(),
            ]);
            DB::table('booking_agreements')->where('id',$a->id)->update(['accepted_by'=>$actor->id,'accepted_at'=>now()->utc()]);
            $b=DB::table('clinic_booking_requests')->where('id',$booking)->first();
            $order=BookingFlow::prepareOrder($b,$a,$terms,$actor->id);
            BookingFlow::event($b,$actor->id,'terms_accepted','accepted_'.$a->id,['agreement_revision'=>(int)$a->revision,'terms'=>$terms,'reference'=>$order?->reference]);
            return $b;
        });
        return $this->json($this->view($row,'customer'));
    }
    public function cancel(Request $r,int $booking) {
        $actor=BookingFlow::user($r,'customer');$this->ready();$this->keys($r,['booking_version']);$d=$r->validate(['booking_version'=>['required','integer','min:0']]);
        $owned=$this->booking($r,$booking,'customer');
        $b=DB::transaction(function()use($r,$actor,$owned,$booking,$d){
            Clinic::whereKey($owned->clinic_id)->lockForUpdate()->firstOrFail();BookingFlow::user($r,'customer');
            $b=DB::table('clinic_booking_requests')->where('id',$booking)->where('user_id',$actor->id)->lockForUpdate()->first();abort_unless($b,404);
            if($b->status==='cancelled')return $b;
            abort_unless($b->status==='pending'&&(int)$b->version===(int)$d['booking_version']&&!DB::table('finance_orders')->where('booking_id',$booking)->exists(),409,'cancellation_requires_review');
            DB::table('clinic_booking_requests')->where('id',$booking)->update(['status'=>'cancelled','version'=>(int)$b->version+1,'updated_at'=>now()->utc()]);
            $b=DB::table('clinic_booking_requests')->where('id',$booking)->first();BookingFlow::event($b,$actor->id,'booking_cancelled','cancel_'.$booking);return $b;
        });return $this->json($this->view($b,'customer'));
    }
    private function eventsQuery(string $role,int $user,?int $clinic) {
        $flow=DB::table('booking_flow_events')->selectRaw("event_key, booking_id, kind, created_at, details");
        $finance=DB::table('finance_order_events as e')->join('finance_orders as f','f.id','=','e.finance_order_id')->join('clinic_booking_requests as fb',function($join){$join->on('fb.id','=','f.booking_id')->on('fb.user_id','=','f.user_id')->on('fb.clinic_id','=','f.clinic_id');})
            ->whereIn('e.action',['order_created','order_repriced_after_agreement','transfer_evidence_submitted','bank_credit_manually_verified','transfer_evidence_rejected','gateway_payment_captured','gateway_payment_review','gateway_funds_available'])
            ->selectRaw("'finance_' || e.id as event_key, f.booking_id, e.action as kind, e.created_at, e.after_values as details");
        $query=DB::query()->fromSub($flow->unionAll($finance),'event')
            ->join('clinic_booking_requests as b','b.id','=','event.booking_id')->join('clinics as c','c.id','=','b.clinic_id');
        if($role==='customer')$query->where('b.user_id',$user);
        if($role==='clinic')$query->where('b.clinic_id',$clinic)->whereExists(function($q)use($user){$q->selectRaw('1')->from('clinic_user')->whereColumn('clinic_user.clinic_id','b.clinic_id')->where('clinic_user.user_id',$user)->where('clinic_user.is_active',true);});
        $allowed=match($role){
            'customer'=>['clinic_booking_requested','visit_completed','visit_review_submitted','terms_offered','terms_accepted','booking_rejected','booking_cancelled','order_created','order_repriced_after_agreement','transfer_evidence_submitted','bank_credit_manually_verified','transfer_evidence_rejected','gateway_payment_captured','gateway_payment_review','gateway_funds_available'],
            'clinic'=>['visit_completed','visit_review_submitted','receipt_issued','terms_offered','clinic_transfer_recorded','clinic_transfer_received','booking_requested','terms_accepted','terms_declined','booking_cancelled','transfer_evidence_submitted','bank_credit_manually_verified','transfer_evidence_rejected','gateway_payment_captured','gateway_payment_review','gateway_funds_available'],
            default=>['visit_completed','visit_review_submitted','clinic_transfer_recorded','clinic_transfer_received','booking_cancelled','terms_accepted','order_created','order_repriced_after_agreement','transfer_evidence_submitted','bank_credit_manually_verified','transfer_evidence_rejected','gateway_payment_captured','gateway_payment_review','gateway_funds_available'],
        };
        return $query->whereIn('event.kind',$allowed);
    }
    private function events(Request $r,string $role,?int $clinic=null) {
        $user=BookingFlow::user($r,$role,$clinic);$this->ready();$this->keys($r,['page','unread_only']);
        $d=$r->validate(['page'=>['nullable','integer','min:1'],'unread_only'=>['nullable','boolean']]);
        $q=$this->eventsQuery($role,$user->id,$clinic)->leftJoin('booking_flow_reads as read',function($join)use($user){$join->on('read.event_key','=','event.event_key')->where('read.user_id',$user->id);});
        if ($role === 'owner' && \Illuminate\Support\Facades\Schema::hasColumn('booking_flow_reads', 'dismissed_at')) {
            $q->whereNull('read.dismissed_at');
        }
        $sharedReads=\Illuminate\Support\Facades\Schema::hasTable('finance_activity_reads');
        if($sharedReads)$q->leftJoin('finance_activity_reads as ar',function($join)use($user){$join->whereRaw("('finance_' || ar.event_id) = event.event_key")->where('ar.user_id',$user->id);});
        if($d['unread_only']??false){$q->whereNull('read.id');if($sharedReads)$q->whereNull('ar.id');}
        $readColumn=$sharedReads?DB::raw('COALESCE(read.read_at, ar.read_at) as read_at'):'read.read_at';
        $page=$q->orderByDesc('event.created_at')->orderByDesc('event.event_key')->paginate(20,['event.*','b.offer_name','b.clinic_id','b.quoted_price','c.name as clinic_name',$readColumn]);
        // Review eligibility is independent of notification read state.
        $reviewEnabled = $role === 'customer' && Schema::hasColumn('reviews', 'booking_id');
        $reviewed = [];
        if ($reviewEnabled) {
            $reviewed = DB::table('reviews as rv')
                ->join('clinic_booking_requests as rb', function ($join) {
                    $join->on('rb.id', '=', 'rv.booking_id')
                        ->on('rb.user_id', '=', 'rv.user_id')
                        ->on('rb.clinic_id', '=', 'rv.clinic_id');
                })
                ->where('rv.user_id', $user->id)
                ->whereIn('rv.booking_id', array_map(fn ($e) => $e->booking_id, $page->items()))
                ->pluck('rv.booking_id')->map(fn ($id) => (int) $id)->all();
        }
        $items=array_map(fn($e)=>['event_key'=>$e->event_key,'kind'=>$e->kind,'booking_id'=>(int)$e->booking_id,'clinic_id'=>(int)$e->clinic_id,
            'clinic_name'=>$e->clinic_name,'offer_name'=>$e->offer_name,'amount_satang'=>(json_decode($e->details,true)['terms']['total_satang']??json_decode($e->details,true)['amount_satang']??json_decode($e->details,true)['quoted_amount_satang']??null),
            'clinic_fee'=>$role==='customer'?null:(json_decode($e->details,true)['clinic_fee']??json_decode($e->details,true)['agreement_terms']['clinic_fee']??null),
            'occurred_at'=>CarbonImmutable::parse($e->created_at,'UTC')->toIso8601String(),'read_at'=>$e->read_at,
            ...($role === 'customer' && $e->kind === 'visit_completed' ? ['can_review_visit' => $reviewEnabled && !in_array((int) $e->booking_id, $reviewed, true)] : [])],$page->items());
        return $this->json(['flow_version'=>1,'events'=>$items,'pagination'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total()],
            'delivery_channel'=>'in_app_poll','push_delivered'=>false]);
    }
    private function read(Request $r,string $role,string $event,?int $clinic=null) {
        $u=BookingFlow::user($r,$role,$clinic);$this->ready();$this->keys($r,[]);
        abort_unless($this->eventsQuery($role,$u->id,$clinic)->where('event.event_key',$event)->exists(),404);
        DB::transaction(function()use($event,$u){
            DB::table('booking_flow_reads')->insertOrIgnore(['event_key'=>$event,'user_id'=>$u->id,'read_at'=>now()->utc()]);
            if(preg_match('/^finance_([0-9]+)$/D',$event,$m)&&\Illuminate\Support\Facades\Schema::hasTable('finance_activity_reads')){
                DB::table('finance_activity_reads')->insertOrIgnore(['event_id'=>(int)$m[1],'user_id'=>$u->id,'read_at'=>now()->utc()]);
            }
        });
        return $this->json(['event_key'=>$event,'read'=>true,'financial_records_changed'=>false]);
    }
    public function customerArchive(Request $request, int $booking)
    {
        $user = BookingFlow::user($request, 'customer');
        $this->keys($request, ['archived']);
        $data = $request->validate(['archived' => ['required', 'boolean']]);
        abort_unless(Schema::hasColumn('clinic_booking_requests', 'customer_archived_at'), 503, 'booking_archive_not_ready');
        $scope = DB::table('clinic_booking_requests')->where('id', $booking)->where('user_id', $user->id);
        abort_unless((clone $scope)->exists(), 404);
        $scope->update(['customer_archived_at' => $data['archived'] ? now()->utc() : null]);

        return $this->json(['booking_id' => $booking, 'archived' => (bool) $data['archived']]);
    }

    public function customerReadAll(Request $request)
    {
        $user = BookingFlow::user($request, 'customer');
        $this->ready();
        $this->keys($request, []);
        $events = $this->eventsQuery('customer', $user->id, null);
        $now = now()->utc();
        DB::transaction(function () use ($events, $user, $now) {
            $flow = (clone $events)->select('event.event_key')
                ->selectRaw('? as user_id, ? as read_at', [$user->id, $now]);
            DB::table('booking_flow_reads')->insertOrIgnoreUsing(['event_key','user_id','read_at'], $flow);
            if (Schema::hasTable('finance_activity_reads')) {
                $finance = (clone $events)
                    ->whereIn('event.kind', [
                        'order_created','order_repriced_after_agreement','transfer_evidence_submitted',
                        'bank_credit_manually_verified','transfer_evidence_rejected','gateway_payment_captured',
                        'gateway_payment_review','gateway_funds_available',
                    ])
                    ->whereRaw("substr(event.event_key, 1, 8) = 'finance_'")
                    ->selectRaw('CAST(substr(event.event_key, 9) AS BIGINT) as event_id, ? as user_id, ? as read_at',
                        [$user->id, $now]);
                DB::table('finance_activity_reads')->insertOrIgnoreUsing(['event_id','user_id','read_at'], $finance);
            }
        });

        return $this->json(['read' => true, 'financial_records_changed' => false]);
    }

    public function customerEvents(Request $r){return $this->events($r,'customer');}
    public function clinicEvents(Request $r,int $clinic){return $this->events($r,'clinic',$clinic);}
    public function ownerEvents(Request $r){return $this->events($r,'owner');}
    public function customerRead(Request $r,string $event){return $this->read($r,'customer',$event);}
    public function clinicRead(Request $r,int $clinic,string $event){return $this->read($r,'clinic',$event,$clinic);}
    public function ownerDismiss(Request $request, string $event)
    {
        $actor = BookingFlow::user($request, 'owner', null);
        $this->ready();
        $this->keys($request, []);
        abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('booking_flow_reads', 'dismissed_at'), 503);
        abort_unless($this->eventsQuery('owner', $actor->id, null)->where('event.event_key', $event)->exists(), 404);

        $now = now()->utc();
        DB::table('booking_flow_reads')->upsert([
            ['event_key' => $event, 'user_id' => $actor->id, 'read_at' => $now, 'dismissed_at' => $now],
        ], ['event_key', 'user_id'], ['dismissed_at']);

        return $this->json(['event_key' => $event, 'dismissed' => true]);
    }
    public function ownerRead(Request $r,string $event){return $this->read($r,'owner',$event);}
    public function issuerShow(Request $r) {
        BookingFlow::user($r,'owner');$this->ready();$this->keys($r,[]);
        $issuer=BookingDocuments::issuer();
        $profile=$issuer?json_decode($issuer->profile,true,512,JSON_THROW_ON_ERROR):null;
        return $this->json(['flow_version'=>1,'issuer_version'=>(int)($issuer->version??0),
            'configured'=>$issuer!==null,'profile'=>$profile,
            'manual_transfer_enabled'=>\App\Support\ManualTransferSupport::account()!==null,
            'bank_api_connected'=>false,'payout_connected'=>false]);
    }
    public function issuer(Request $r) {
        $actor=BookingFlow::user($r,'owner');$this->ready();
        $this->keys($r,['version','legal_name','address','tax_id','phone','email','manual_payment_enabled','bank_account_name','bank_account_number']);
        $d=$r->validate(['version'=>['required','integer','min:0'],'legal_name'=>['required','string','max:255'],
            'address'=>['required','string','max:2000'],'tax_id'=>['nullable','string','regex:/^[0-9]{13}$/'],
            'phone'=>['nullable','string','max:100'],'email'=>['nullable','email','max:255'],
            'manual_payment_enabled'=>['nullable','boolean'],'bank_account_name'=>['required_if:manual_payment_enabled,true','nullable','string','max:255'],
            'bank_account_number'=>['required_if:manual_payment_enabled,true','nullable','string','regex:/^[0-9]{6,20}$/D']]);
        $version=DB::transaction(function()use($r,$actor,$d){
            DB::table('users')->where('id',$actor->id)->lockForUpdate()->first();BookingFlow::user($r,'owner');
            $previous=BookingDocuments::issuer();abort_unless((int)($previous->version??0)===(int)$d['version'],409,'issuer_profile_changed');
            $version=(int)($previous->version??0)+1;$profile=$d;unset($profile['version']);
            DB::table('finance_receipt_issuers')->insert(['version'=>$version,'profile'=>json_encode($profile,JSON_THROW_ON_ERROR),'actor_id'=>$actor->id,'created_at'=>now()->utc()]);
            return $version;
        });
        return $this->json(['flow_version'=>1,'issuer_version'=>$version,'configured'=>true,'previous_receipts_changed'=>false]);
    }
    private function documents(Request $r,int $booking,string $role,?int $clinic=null) {
        $b=$this->booking($r,$booking,$role,$clinic);$this->keys($r,[]);
        return $this->json(BookingDocuments::prepare($b,$role));
    }
    public function customerDocuments(Request $r,int $booking){return $this->documents($r,$booking,'customer');}
    public function clinicDocuments(Request $r,int $clinic,int $booking){return $this->documents($r,$booking,'clinic',$clinic);}
    public function ownerDocuments(Request $r,int $booking){return $this->documents($r,$booking,'owner');}
}

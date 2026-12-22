<?php
namespace App\Support;

use App\Models\Clinic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BookingFlow {
    public static function enabled(): bool {
        return Schema::hasTable('booking_agreements') && Schema::hasTable('booking_flow_events')
            && Schema::hasTable('booking_flow_requests') && Schema::hasTable('booking_flow_reads');
    }
    public static function user($request, string $audience, ?int $clinic = null): User {
        $user = $request->user() ? User::find($request->user()->getAuthIdentifier()) : null;
        abort_unless($user,401);
        if ($audience === 'owner') { abort_unless(SuperAdminAccess::allows($user),403); }
        elseif ($audience === 'customer') { abort_unless($user->role === 'customer',403); }
        else {
            abort_unless($user->role === 'clinic_admin' && $clinic !== null && DB::table('clinic_user')
                ->where('clinic_id',$clinic)->where('user_id',$user->id)->where('is_active',true)->exists(),403);
        }
        return $user;
    }
    public static function latest(int $booking): ?object {
        return DB::table('booking_agreements')->where('booking_id',$booking)->orderByDesc('revision')->first();
    }
    public static function status(?object $agreement): string {
        if (!$agreement) return 'awaiting_clinic';
        if ($agreement->superseded_at !== null) return 'superseded';
        if ($agreement->accepted_at !== null) return 'accepted';
        if ($agreement->declined_at !== null) return 'declined';
        if (CarbonImmutable::parse($agreement->expires_at,'UTC')->isPast()) return 'expired';
        return 'awaiting_customer';
    }
    public static function satang(mixed $value, string $field): int {
        $text = (string) $value;
        if (!preg_match('/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/',$text,$m)) {
            throw ValidationException::withMessages([$field=>'invalid_decimal_amount']);
        }
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    }
    public static function baht(int $amount): string { return intdiv($amount,100).'.'.str_pad((string)($amount%100),2,'0',STR_PAD_LEFT); }
    public static function event(object $booking, int $actor, string $kind, string $key, array $extra=[]): void {
        $clinic = DB::table('clinics')->where('id',$booking->clinic_id)->value('name');
        $customer = DB::table('users')->where('id',$booking->user_id)->value('name');
        $details = [
            'booking_id'=>(int)$booking->id,'clinic_id'=>(int)$booking->clinic_id,'clinic_name'=>$clinic,
            'customer_name'=>$customer,'offer_kind'=>$booking->offer_kind,'offer_name'=>$booking->offer_name,
            'appointment_date'=>$booking->appointment_date,'appointment_time'=>$booking->appointment_time,
            'booking_status'=>$booking->status,'quoted_amount_satang'=>self::satang($booking->quoted_price,'quote'),
        ] + $extra;
        $fee=FixedBookingFee::fromTerms($extra['terms']??null);
        if(!$fee){
            $o=DB::table('finance_orders')->where('booking_id',$booking->id)->first();
            if($o)$fee=FixedBookingFee::fromSnapshot(json_decode($o->pricing_snapshot,true));
        }
        if(!$fee){
            $last=self::latest((int)$booking->id);
            if($last)$fee=FixedBookingFee::fromTerms(json_decode($last->terms,true));
        }
        if(!$fee&&!self::latest((int)$booking->id)&&FinanceRuntimeControl::feeEnabled())
            $fee=FixedBookingFee::quote(self::satang($booking->quoted_price,'quote'))+['estimate'=>true];
        if($fee)$details['clinic_fee']=$fee;
        $inserted = DB::table('booking_flow_events')->insertOrIgnore([
            'booking_id'=>$booking->id,'event_key'=>$key,'kind'=>$kind,'actor_id'=>$actor,
            'details'=>json_encode($details,JSON_THROW_ON_ERROR),'created_at'=>now()->utc(),
        ]);
        if ($inserted && config('customer_push.enabled') &&
            in_array($kind, \App\Jobs\SendCustomerBookingPush::KINDS, true)) {
            $userId = (int) $booking->user_id;
            DB::afterCommit(static function () use ($userId, $key): void {
                try {
                    \App\Jobs\SendCustomerBookingPush::dispatch($userId, $key);
                } catch (\Throwable) {
                    logger()->warning('Could not queue customer booking push.');
                }
            });
        }
    }
    public static function requested(object $booking, int $actor, array $offer): void {
        if (!self::enabled()) return;
        $snapshot = [
            'offer_kind'=>$booking->offer_kind,'offer_id'=>$booking->offer_id,'offer_name'=>$booking->offer_name,
            'amount_satang'=>self::satang($booking->quoted_price,'quote'),'offer'=>$offer,
            'appointment_date'=>$booking->appointment_date,'appointment_time'=>$booking->appointment_time,
        ];
        DB::table('booking_flow_requests')->insertOrIgnore(['booking_id'=>$booking->id,
            'request_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'created_at'=>now()->utc()]);
        self::event($booking,$actor,'booking_requested','request_'.$booking->id);
    }
    public static function mutable(object $booking): ?object {
        abort_if(in_array($booking->status,['rejected','cancelled'],true),409,'booking_closed');
        $order=DB::table('finance_orders')->where('booking_id',$booking->id)->lockForUpdate()->first();
        if ($order) {
            abort_unless((int)$order->user_id===(int)$booking->user_id&&(int)$order->clinic_id===(int)$booking->clinic_id,409,'finance_order_identity_mismatch');
            abort_unless($order->payment_status==='unpaid',409,'payment_requires_manual_review');
            if (Schema::hasTable('finance_transfer_evidence')) {
                abort_if(DB::table('finance_transfer_evidence')->where('finance_order_id',$order->id)->exists(),409,'payment_requires_manual_review');
            }
            if (Schema::hasTable('finance_bank_receipts')) {
                abort_if(DB::table('finance_bank_receipts')->where('finance_order_id',$order->id)->exists(),409,'payment_requires_manual_review');
            }
        }
        return $order;
    }
    public static function checkTime(Clinic $clinic, array $terms, int $booking, bool $availability): void {
        $start=CarbonImmutable::createFromFormat('!Y-m-d H:i',$terms['appointment_date'].' '.substr($terms['appointment_time'],0,5),'Asia/Bangkok');
        $end=$start->addMinutes($terms['duration_minutes']);
        abort_if($start->isPast() || $end->toDateString()!==$start->toDateString(),422,'invalid_booking_time');
        $open=substr((string)$clinic->open_time,0,5);$close=substr((string)$clinic->close_time,0,5);
        if (preg_match('/^\d{2}:\d{2}$/',$open)&&preg_match('/^\d{2}:\d{2}$/',$close)&&$close>$open) {
            abort_if($start->format('H:i')<$open||$end->format('H:i')>$close,422,'outside_clinic_hours');
        }
        if (!$availability) return;
        foreach (DB::table('clinic_booking_requests')->where('clinic_id',$clinic->id)->where('id','!=',$booking)
            ->where('status','confirmed')->where('appointment_date',$terms['appointment_date'])->get() as $other) {
            $s=CarbonImmutable::createFromFormat('!Y-m-d H:i',$other->appointment_date.' '.substr($other->appointment_time,0,5),'Asia/Bangkok');
            abort_if($start<$s->addMinutes($other->duration_minutes??1)&&$end>$s,409,'slot_already_confirmed');
        }
    }
    public static function acceptedForOrder(int $booking, int $order, ?array $snapshot): bool {
        if (!self::enabled()) return true;
        $latest=self::latest($booking);
        $terms=$latest?json_decode($latest->terms,true):null;
        return $latest && self::status($latest)==='accepted' && (int)$latest->finance_order_id===$order
            && ($snapshot['agreement_id']??null)===(int)$latest->id
            && ($snapshot['terms_hash']??null)===$latest->terms_hash
            && hash_equals($latest->terms_hash,hash('sha256',$latest->terms))
            && ($snapshot['amount_satang']??null)===($terms['total_satang']??null);
    }
    public static function prepareOrder(object $booking, object $agreement, array $terms, int $actor): ?object {
        if ($terms['total_satang']===0) return null;
        $existing=DB::table('finance_orders')->where('booking_id',$booking->id)->lockForUpdate()->first();
        $snapshot=[
            'basis'=>'accepted_booking_agreement','agreement_id'=>(int)$agreement->id,'agreement_revision'=>(int)$agreement->revision,
            'terms_hash'=>$agreement->terms_hash,'booking_id'=>(int)$booking->id,'clinic_id'=>(int)$booking->clinic_id,'user_id'=>(int)$booking->user_id,
            'offer_kind'=>$booking->offer_kind,'offer_id'=>(string)$booking->offer_id,'offer_name'=>$booking->offer_name,
            'quoted_price_baht'=>self::baht($terms['total_satang']),'amount_satang'=>$terms['total_satang'],'currency'=>'THB',
            'original_list_price_satang'=>$terms['original_satang'],'discount_breakdown'=>$terms['discount_satang']===null?null:[['amount_satang'=>$terms['discount_satang']]],
            'agreement_terms'=>$terms,
        ];
        $fixedFee=FixedBookingFee::fromTerms($terms);
        if ($existing) {
            abort_unless((int)$existing->user_id===(int)$booking->user_id&&(int)$existing->clinic_id===(int)$booking->clinic_id,409,'finance_order_identity_mismatch');
            abort_unless($existing->payment_status==='unpaid',409,'payment_requires_manual_review');
            $fields=['amount_satang'=>$terms['total_satang'],'pricing_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
                'version'=>(int)$existing->version+1,'updated_at'=>now()->utc()];
            if($fixedFee) {
                $fields['commission_basis_points']=null;
                $fields['commission_satang']=$fixedFee['fee_satang'];
                $fields['clinic_payable_satang']=$fixedFee['net_satang'];
            } elseif ($existing->commission_basis_points!==null) {
                $fields['commission_satang']=FinanceMoney::commission($terms['total_satang'],(int)$existing->commission_basis_points);
            }
            DB::table('finance_orders')->where('id',$existing->id)->update($fields);
            $id=$existing->id;$action='order_repriced_after_agreement';
        } else {
            $id=DB::table('finance_orders')->insertGetId([
                'reference'=>(string)Str::uuid(),'booking_id'=>$booking->id,'user_id'=>$booking->user_id,'clinic_id'=>$booking->clinic_id,
                'currency'=>'THB','amount_satang'=>$terms['total_satang'],'pricing_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
                'commission_satang'=>$fixedFee['fee_satang']??null,'clinic_payable_satang'=>$fixedFee['net_satang']??null,
                'payment_status'=>'unpaid','version'=>0,'created_by'=>$actor,'created_at'=>now()->utc(),'updated_at'=>now()->utc(),
            ]);$action='order_created';
        }
        DB::table('finance_order_events')->insert(['finance_order_id'=>$id,'actor_id'=>$actor,'action'=>$action,
            'before_values'=>null,'after_values'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'created_at'=>now()->utc()]);
        DB::table('booking_agreements')->where('id',$agreement->id)->update(['finance_order_id'=>$id]);
        return DB::table('finance_orders')->where('id',$id)->first();
    }
}

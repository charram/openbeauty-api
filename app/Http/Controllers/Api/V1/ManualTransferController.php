<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SuperAdminAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ManualTransferController extends Controller {
    private function owner(Request $r): bool {
        return $r->user() && SuperAdminAccess::allows(User::find($r->user()->getAuthIdentifier()));
    }
    private function admin(Request $r): void { abort_unless($this->owner($r), 403); }
    private function ready(): void {
        abort_unless(Schema::hasTable('finance_transfer_evidence') && Schema::hasTable('finance_bank_receipts'), 503, 'transfer_schema_not_ready');
    }
    private function account(): array {
        $account=\App\Support\ManualTransferSupport::account();
        abort_unless($account,503,'company_bank_not_configured');return $account;
    }
    private function lockedOrder(int $id): object {
        $hint=DB::table('finance_orders')->find($id);abort_unless($hint,404);
        DB::table('clinics')->where('id',$hint->clinic_id)->lockForUpdate()->first();
        $b=DB::table('clinic_booking_requests')->where('id',$hint->booking_id)->lockForUpdate()->first();
        $o=DB::table('finance_orders')->where('id',$id)->lockForUpdate()->first();
        abort_unless($b&&$o&&(int)$o->booking_id===(int)$b->id&&(int)$o->clinic_id===(int)$b->clinic_id&&(int)$o->user_id===(int)$b->user_id,409,'order_identity_mismatch');
        return $o;
    }
    private function keys(Request $r, array $allowed): void {
        if (array_diff(array_keys($r->all()), $allowed)) { throw ValidationException::withMessages(['request' => 'unsupported_fields']); }
    }
    private function json(array $data, int $status = 200) {
        return response()->json(['success' => true, 'data' => $data], $status)->header('Cache-Control', 'no-store, private');
    }
    private function customer(Request $r): int {
        $u = $r->user() ? User::find($r->user()->getAuthIdentifier()) : null;
        abort_unless($u && $u->role === 'customer', 403);
        return (int) $u->id;
    }
    private function event(int $order, int $actor, string $action, array $data): void {
        $o=DB::table('finance_orders')->find($order);
        $fee=$o?\App\Support\FixedBookingFee::fromSnapshot(json_decode($o->pricing_snapshot,true)):null;
        if($fee)$data['clinic_fee']=$fee;
        DB::table('finance_order_events')->insert(['finance_order_id' => $order, 'actor_id' => $actor,
            'action' => $action, 'before_values' => null, 'after_values' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now()->utc()]);
    }
    private function received(int $id): int { return (int) DB::table('finance_bank_receipts')->where('finance_order_id',$id)->sum('amount_satang'); }
    private function evidence(object $e): array {
        return ['id' => (int) $e->id, 'order_id' => (int) $e->finance_order_id, 'submitted_by' => (int) $e->submitted_by,
            'status' => $e->status, 'version' => (int) $e->version, 'mime' => $e->mime,
            'created_at' => CarbonImmutable::parse($e->created_at, 'UTC')->toIso8601String(),
            'reviewed_by' => $e->reviewed_by === null ? null : (int) $e->reviewed_by, 'review_note' => $e->review_note];
    }
    public function instructions(Request $r) {
        $this->customer($r); $this->ready();
        return $this->json(['recipient' => $this->account(), 'currency' => 'THB', 'automatic_verification' => false, 'promptpay_available' => \App\Support\PromptPayControl::enabled(), 'max_image_bytes' => 2097152]);
    }
    public function promptPay(Request $r, int $order) {
        $user=$this->customer($r); $this->ready();
        $data=$r->validate(['version'=>['required','integer','min:0']]);
        abort_unless(\App\Support\PromptPayControl::enabled(),503,'promptpay_disabled');
        abort_unless(DB::table('finance_orders')->where('id',$order)->where('user_id',$user)->exists(),404);
        return DB::transaction(function() use($order,$user,$data) {
            $o=$this->lockedOrder($order);
            abort_unless((int)$o->user_id===$user,404);
            $b=DB::table('clinic_booking_requests')->find($o->booking_id);
            $snapshot=json_decode($o->pricing_snapshot,true);
            abort_unless($b && $b->status==='confirmed' && $o->payment_status==='unpaid' && $o->currency==='THB' && (int)$o->version===(int)$data['version'] && is_array($snapshot) && \App\Support\BookingFlow::acceptedForOrder((int)$o->booking_id,(int)$o->id,$snapshot),409,'order_not_payable');
            $account=$this->account();
            $issuer=\App\Support\BookingDocuments::issuer();
            $profile=$issuer?json_decode($issuer->profile,true):[];
            $tax=(string)($profile['tax_id']??'');
            abort_unless(preg_match('/^[0-9]{13}$/D',$tax) && hash_equals((string)config('promptpay_qr.verified_tax_id'),$tax) && hash_equals((string)config('promptpay_qr.verified_account'),$account['account_number']),503,'promptpay_recipient_not_verified');
            $amount=max(0,(int)$o->amount_satang-$this->received((int)$o->id));
            abort_unless($amount>0 && $amount<=99999999999,422,'invalid_amount');
            return $this->json(['payload'=>\App\Support\PromptPayQr::payload($tax,$amount),'order_id'=>(int)$o->id,'version'=>(int)$o->version,'amount_satang'=>$amount,'recipient'=>$account,'automatic_verification'=>false]);
        },3);
    }
    public function mine(Request $r) {
        $user = $this->customer($r); $this->ready();
        $data = $r->validate(['page' => ['nullable', 'integer', 'min:1']]);
        $page = DB::table('finance_orders')->where('user_id', $user)->orderByDesc('id')->paginate(20, ['id','reference','booking_id','amount_satang','currency','payment_status','version']);
        return $this->json(['orders' => array_map(function ($o) {
            foreach (['id','booking_id','amount_satang','version'] as $key) { $o->$key = (int) $o->$key; }
            return $o;
        }, $page->items()), 'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }
    public function submit(Request $r, int $order) {
        $owner = $this->owner($r);
        if (!$owner) { $this->customer($r); }
        $this->ready(); $account = $this->account(); $this->keys($r, ['version', 'image_base64']);
        $data = $r->validate(['version' => ['required','integer','min:0'], 'image_base64' => ['required','string','max:2796204']]);
        // Do not decode or retain another customer's upload.
        $visible = DB::table('finance_orders')->where('id', $order);
        if (!$owner) { $visible->where('user_id', $r->user()->id); }
        abort_unless($visible->exists(), 404);
        $bytes = base64_decode($data['image_base64'], true);
        $image = $bytes === false ? false : @getimagesizefromstring($bytes);
        if ($bytes === false || strlen($bytes) > 2097152 || !$image || !in_array($image['mime'] ?? '', ['image/jpeg','image/png'], true) || $image[0] > 6000 || $image[1] > 6000 || $image[0] * $image[1] > 20000000) {
            throw ValidationException::withMessages(['image_base64' => 'valid_png_or_jpeg_under_2mb_required']);
        }
        $hash = hash('sha256', $bytes);
        try {
            $id = DB::transaction(function () use ($r, $order, $owner, $data, $bytes, $image, $hash, $account) {
                $o = $this->lockedOrder($order);
                abort_unless($o && ($owner || (int) $o->user_id === (int) $r->user()->id), 404);
                $booking = DB::table('clinic_booking_requests')->where('id', $o->booking_id)->lockForUpdate()->first();
                abort_unless($booking && $booking->status === 'confirmed', 409, 'confirmed_booking_required');
                if(!\App\Support\BookingFlow::enabled())abort_unless($o->commission_basis_points !== null && in_array($o->gateway_fee_payer, ['platform','clinic'], true), 409, 'set_order_terms_before_submission');
                $snapshot=json_decode($o->pricing_snapshot,true);
                abort_unless(is_array($snapshot)&&\App\Support\BookingFlow::acceptedForOrder((int)$o->booking_id,(int)$o->id,$snapshot),409,'customer_agreement_required');
                abort_unless($o->payment_status === 'unpaid' && (int) $o->version === (int) $data['version'], 409, 'order_changed');
                abort_if(DB::table('finance_transfer_evidence')->where('sha256', $hash)->exists(), 409, 'evidence_already_used');
                abort_if(DB::table('finance_transfer_evidence')->where('finance_order_id', $order)->where('status', 'submitted')->exists(), 409, 'review_already_pending');
                $id = DB::table('finance_transfer_evidence')->insertGetId(['finance_order_id' => $order, 'submitted_by' => $r->user()->id,
                    'sha256' => $hash, 'mime' => $image['mime'], 'recipient_fingerprint' => hash('sha256', $account['account_number']), 'recipient_last4' => substr($account['account_number'], -4), 'recipient_name' => $account['account_name'], 'encrypted_image' => Crypt::encryptString(base64_encode($bytes)),
                    'status' => 'submitted', 'version' => 0, 'created_at' => now()->utc(), 'updated_at' => now()->utc()]);
                DB::table('finance_orders')->where('id', $order)->update(['payment_status' => 'pending', 'version' => (int) $o->version + 1, 'updated_at' => now()->utc()]);
                $this->event($order, (int) $r->user()->id, 'transfer_evidence_submitted', ['evidence_id' => $id, 'amount_satang'=>(int)$o->amount_satang, 'payment_status' => 'pending', 'submission_source' => $owner ? 'owner_on_behalf' : 'customer']);
                return $id;
            }, 3);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000','23505'], true)) { abort(409, 'duplicate_evidence'); }
            throw $e;
        }
        return $this->json(['evidence' => $this->evidence(DB::table('finance_transfer_evidence')->find($id)), 'payment_status' => 'pending', 'received_funds' => false], 201);
    }
    public function queue(Request $r) {
        $this->admin($r); $this->ready();
        $data = $r->validate(['page' => ['nullable','integer','min:1','max:99999999999'], 'status' => ['nullable','in:submitted,approved,rejected']]);
        $page = DB::table('finance_transfer_evidence as e')->join('finance_orders as o','o.id','=','e.finance_order_id')
            ->where('e.status', $data['status'] ?? 'submitted')->orderByDesc('e.id')
            ->paginate(10, ['e.id','e.finance_order_id','e.submitted_by','e.mime','e.status','e.version','e.created_at','e.reviewed_by','e.review_note','o.reference','o.amount_satang','o.version as order_version']);
        return $this->json(['evidence' => array_map(function ($e) {
            foreach (['id','finance_order_id','submitted_by','version','amount_satang','order_version'] as $key) { $e->$key = (int) $e->$key; }
            if ($e->reviewed_by !== null) { $e->reviewed_by = (int) $e->reviewed_by; }
            return $e;
        }, $page->items()), 'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'manual_received_amount_satang' => (int) DB::table('finance_bank_receipts')->sum('amount_satang'), 'payout_enabled' => false]);
    }
    public function detail(Request $r, int $evidence) {
        $this->admin($r); $this->ready();
        $e = DB::table('finance_transfer_evidence')->find($evidence); abort_unless($e, 404);
        $o = DB::table('finance_orders')->find($e->finance_order_id); abort_unless($o, 404);
        return $this->json(['evidence' => $this->evidence($e), 'image_base64' => Crypt::decryptString($e->encrypted_image),
            'booking_id'=>(int)$o->booking_id,
            'clinic_name'=>DB::table('clinics')->where('id',$o->clinic_id)->value('name'),
            'customer_name'=>DB::table('users')->where('id',$o->user_id)->value('name'),
            'offer_name'=>DB::table('clinic_booking_requests')->where('id',$o->booking_id)->value('offer_name'),
            'order' => ['id' => (int) $o->id, 'reference' => $o->reference, 'amount_satang' => (int) $o->amount_satang, 'received_satang'=>$this->received((int)$o->id), 'version' => (int) $o->version, 'payment_status' => $o->payment_status],
            'recipient' => ['bank' => 'KASIKORN', 'account_name' => $e->recipient_name, 'account_last4' => $e->recipient_last4],
            'receipt' => DB::table('finance_bank_receipts')->where('evidence_id', $evidence)->first()]);
    }
    public function decide(Request $r, int $evidence) {
        $this->admin($r); $this->ready();
        $this->keys($r, ['decision','version','order_version','note','amount_satang','bank_reference','credited_at','account_last4','bank_credit_checked']);
        $d = $r->validate(['decision' => ['required','in:approve,reject'], 'version' => ['required','integer','min:0'], 'order_version' => ['required','integer','min:0'],
            'note' => ['required','string','min:3','max:500'],
            'amount_satang' => ['required_if:decision,approve','integer','min:1','max:99999999999'],
            'bank_reference' => ['required_if:decision,approve','string','regex:/^[A-Za-z0-9-]{6,100}$/D'],
            'credited_at' => ['required_if:decision,approve','date','after:2000-01-01','before_or_equal:now'],
            'account_last4' => ['required_if:decision,approve','string','regex:/^[0-9]{4}$/D'],
            'bank_credit_checked' => ['required_if:decision,approve','in:I_VERIFIED_BANK_CREDIT']]);
        $account=$d['decision']==='approve'?$this->account():[];
        if ($d['decision'] === 'approve') {
            abort_unless(hash_equals(substr($account['account_number'], -4), $d['account_last4']), 422, 'wrong_receiving_account');
            if (!preg_match('/(Z|[+-][0-9]{2}:[0-9]{2})$/D', $d['credited_at'])) { throw ValidationException::withMessages(['credited_at' => 'explicit_timezone_required']); }
        }
        try {
            [$bookingId,$status,$received]=DB::transaction(function () use ($r,$evidence,$d,$account) {
                // Match agreement changes: clinic, booking, order, then evidence.
                $existing = DB::table('finance_transfer_evidence')->find($evidence); abort_unless($existing, 404);
                $o = $this->lockedOrder((int)$existing->finance_order_id); abort_unless($o, 404);
                $e = DB::table('finance_transfer_evidence')->where('id', $evidence)->lockForUpdate()->first();
                abort_unless($e->status === 'submitted' && (int) $e->version === (int) $d['version'] && $o->payment_status === 'pending' && (int) $o->version === (int) $d['order_version'], 409, 'review_changed');
                $approved = $d['decision'] === 'approve';
                if ($approved) {
                    $booking = DB::table('clinic_booking_requests')->where('id', $o->booking_id)->lockForUpdate()->first();
                    abort_unless($booking && $booking->status === 'confirmed', 409, 'booking_no_longer_confirmed');
                    $snapshot=json_decode($o->pricing_snapshot,true);abort_unless(is_array($snapshot)&&\App\Support\BookingFlow::acceptedForOrder((int)$o->booking_id,(int)$o->id,$snapshot),409,'customer_agreement_required');
                    abort_unless(hash_equals($e->recipient_fingerprint, hash('sha256', $account['account_number'])), 409, 'receiving_account_changed');
                    abort_if(\App\Support\GatewayLedger::receipt((int)$o->id)!==null,409,'gateway_receipt_exists');
                    $ref = strtoupper($d['bank_reference']);
                    abort_if(DB::table('finance_bank_receipts')->where('bank','KASIKORN')->where('bank_reference',$ref)->exists(), 409, 'bank_reference_already_used');
                    DB::table('finance_bank_receipts')->insert(['finance_order_id' => $o->id, 'evidence_id' => $evidence, 'bank' => 'KASIKORN', 'bank_reference' => $ref,
                        'account_fingerprint' => hash('sha256',$account['account_number']), 'account_last4' => substr($account['account_number'],-4),
                        'amount_satang' => (int) $d['amount_satang'], 'credited_at' => CarbonImmutable::parse($d['credited_at'])->utc(), 'verified_by' => $r->user()->id, 'verified_at' => now()->utc()]);
                }
                DB::table('finance_transfer_evidence')->where('id',$evidence)->update(['status' => $approved ? 'approved' : 'rejected', 'version' => (int) $e->version + 1,
                    'reviewed_by' => $r->user()->id, 'reviewed_at' => now()->utc(), 'review_note' => $d['note'], 'updated_at' => now()->utc()]);
                $received=$this->received((int)$o->id);
                $status=$received >= (int)$o->amount_satang ? 'paid' : 'unpaid';
                DB::table('finance_orders')->where('id',$o->id)->update(['payment_status' => $status, 'version' => (int) $o->version + 1, 'updated_at' => now()->utc()]);
                $this->event((int) $o->id,(int) $r->user()->id,$approved ? 'bank_credit_manually_verified' : 'transfer_evidence_rejected',
                    ['evidence_id' => $evidence, 'payment_status' => $status, 'amount_satang'=>(int)$o->amount_satang,'note' => $d['note'], 'automatic_verification' => false]);
                return [(int)$o->booking_id,$status,$received];
            }, 3);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000','23505'], true)) { abort(409, 'bank_receipt_already_used'); }
            throw $e;
        }
        $documentReceipt=null;
        if($status==='paid'&&$d['decision']==='approve'&&\App\Support\BookingFlow::enabled()){
            try{$docs=\App\Support\BookingDocuments::prepare(DB::table('clinic_booking_requests')->find($bookingId),'owner');$documentReceipt=$docs['receipt']['number']??null;}
            catch(\Throwable $error){report($error);} // Credit remains verified; document issuance can be retried independently.
        }
        return $this->json(['evidence' => $this->evidence(DB::table('finance_transfer_evidence')->find($evidence)), 'payment_status' => $status, 'received_satang'=>$received, 'payout_enabled' => false,'receipt_number'=>$documentReceipt,'receipt_pending'=>$status==='paid'&&$d['decision']==='approve'&&$documentReceipt===null]);
    }
}

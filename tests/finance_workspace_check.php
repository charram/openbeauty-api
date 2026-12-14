<?php
// Standalone HTTP integration checks. ALL database connections are replaced before boot.
use App\Models\User;
use App\Models\Clinic;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

$report = ['mode' => 'SQLite :memory: HTTP kernel', 'checks' => [], 'failures' => [], 'production_data_changed' => false];
$check = function ($name, $pass) use (&$report) {
    $report['checks'][] = ['check' => $name, 'pass' => (bool) $pass];
    if (!$pass) { $report['failures'][] = $name; }
};
try {
    if (!extension_loaded('pdo_sqlite')) { throw new RuntimeException('pdo_sqlite is required'); }
    $root = dirname(__DIR__);
    foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE'] as $key) {
        $value = sys_get_temp_dir().'/super_admin_test_'.bin2hex(random_bytes(12)).'.php';
        putenv($key.'='.$value); $_ENV[$key] = $value; $_SERVER[$key] = $value;
    }
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
        $app['config']->set('booking_fee.enabled',false);$app['config']->set('database.default', 'super_test');
        $app['config']->set('database.connections', ['super_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('logging.default', 'stderr');
        $app['config']->set('app.debug', false);
        $app['config']->set('hashing.bcrypt.rounds', 4);
    });
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    if (DB::getDefaultConnection() !== 'super_test' || config('database.connections.super_test.database') !== ':memory:') {
        throw new RuntimeException('Database isolation failed');
    }
    Schema::create('users', function (Blueprint $t) {
        $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
        $t->string('role')->default('customer'); $t->timestamp('email_verified_at')->nullable();
        $t->string('phone')->nullable(); $t->timestamp('phone_verified_at')->nullable();
        $t->rememberToken(); $t->timestamps();
    });
    Schema::create('personal_access_tokens', function (Blueprint $t) {
        $t->id(); $t->morphs('tokenable'); $t->text('name'); $t->string('token', 64)->unique();
        $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable();
        $t->timestamp('expires_at')->nullable(); $t->timestamps();
    });
    Schema::create('clinics', function (Blueprint $t) {
        $t->id(); $t->string('name'); $t->text('description')->nullable();
        foreach (['logo','cover_image','phone','email','province','district','address','country','subdistrict','postcode','website','line_id','open_time','close_time'] as $column) { $t->string($column)->nullable(); }
        $t->boolean('is_active'); $t->boolean('is_verified')->default(false);
        $t->integer('content_version')->default(0); $t->text('upload_content')->nullable(); $t->timestamps();
    });
    Schema::create('clinic_booking_requests', function (Blueprint $t) { $t->id(); $t->integer('clinic_id'); $t->string('status'); $t->string('offer_name')->nullable(); $t->integer('user_id')->nullable(); $t->string('offer_kind')->nullable(); $t->string('offer_id')->nullable(); $t->decimal('quoted_price',12,2)->nullable(); $t->date('appointment_date')->nullable(); $t->time('appointment_time')->nullable(); });
    foreach ([[201,'Alpha clinic',true],[202,'Beta clinic',false]] as [$id,$name,$active]) {
        DB::table('clinics')->insert(['id'=>$id,'name'=>$name,'is_active'=>$active,'is_verified'=>false,'content_version'=>0,'upload_content'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    }
    DB::table('clinic_booking_requests')->insert([['clinic_id'=>201,'status'=>'confirmed'],['clinic_id'=>202,'status'=>'pending']]);
    $users = [];
    foreach (['super_admin', 'clinic_admin', 'customer'] as $role) {
        $u = new User(); $u->id = match ($role) { 'super_admin' => 9, 'clinic_admin' => 51, default => 52 };
        $u->name = 'Synthetic '.$role;
        $u->email = $role === 'super_admin' ? \App\Support\SuperAdminAccess::EMAIL : $role.'@example.test';
        $u->password = Hash::make('Synthetic-password-123'); $u->role = $role;
        $u->email_verified_at = now(); $u->save(); $users[$role] = $u;
    }
    $call = function ($method, $path, $token = null, $body = []) use ($app, $kernel) {
        Auth::forgetGuards();
        $request = Request::create($path, $method, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
        ], json_encode($body));
        if ($token) { $request->headers->set('Authorization', 'Bearer '.$token); }
        $app->instance('request', $request);
        $response = $kernel->handle($request);
        $data = json_decode($response->getContent(), true);
        $kernel->terminate($request, $response);
        return [$response->getStatusCode(), $data, $response];
    };

    $ownerToken=$users['super_admin']->createToken('finance-owner')->plainTextToken;
    $customerToken=$users['customer']->createToken('finance-customer')->plainTextToken;
    $clinicToken=$users['clinic_admin']->createToken('finance-clinic')->plainTextToken;
    $other=new User();$other->id=10;$other->name='Foreign owner';$other->email='foreign@example.test';
    $other->role='super_admin';$other->password=Hash::make('Synthetic-password-123');$other->email_verified_at=now();$other->save();
    $otherToken=$other->createToken('finance-other')->plainTextToken;
    $base='/api/v1/super-admin/finance';
    foreach ([['GET','/overview'],['GET','/orders'],['POST','/orders'],['GET','/orders/1'],['PUT','/orders/1/terms']] as [$method,$path]) {
        foreach ([null=>401,$customerToken=>403,$clinicToken=>403,$otherToken=>403] as $token=>$expected) {
            [$status]=$call($method,$base.$path,$token ?: null);
            $check($method.' '.$path.' rejects '.($token ? substr(hash('sha256',$token),0,6) : 'anonymous'),$status===$expected);
        }
    }
    [$status]=$call('GET',$base.'/overview',$ownerToken);
    $check('Missing finance tables fail explicitly instead of displaying fake zero',$status===503);
    $migration=require $root.'/database/migrations/2026_12_09_210000_create_finance_order_foundation.php';
    $migration->up();
    DB::table('clinic_booking_requests')->where('clinic_id',201)->update(['user_id'=>52,'offer_kind'=>'services','offer_id'=>'a','offer_name'=>'Historical service','quoted_price'=>'1234.56']);
    DB::table('clinic_booking_requests')->where('clinic_id',202)->update(['user_id'=>52,'offer_kind'=>'packages','offer_id'=>'b','offer_name'=>'Historical package','quoted_price'=>'2500.00']);
    $booking=(int) DB::table('clinic_booking_requests')->where('clinic_id',201)->value('id');
    [$status,$response]=$call('GET',$base.'/overview',$ownerToken);
    $d=$response['data']??[];
    $check('Provider and payouts are explicitly disconnected',$status===200&&$d['provider_connected']===false&&$d['payout_enabled']===false);
    $check('Actual received funds and revenue remain unknown',$d['received_amount_satang']===null&&$d['platform_revenue_satang']===null);
    $check('No orders are fabricated from bookings',DB::table('finance_orders')->count()===0);
    [$status]=$call('POST',$base.'/orders',$ownerToken,['booking_id'=>$booking,'amount_satang'=>1,'payment_status'=>'paid']);
    $check('Request cannot set amount or claim payment',$status===422&&DB::table('finance_orders')->count()===0);
    [$status,$response]=$call('POST',$base.'/orders',$ownerToken,['booking_id'=>$booking]);
    $order=$response['data']['order']??[];$id=$order['id']??0;
    $check('Order price comes from saved booking quote',$status===201&&($order['amount_satang']??null)===123456&&($order['payment_status']??null)==='unpaid');
    $check('Unknown commission and gateway fees stay null',$order['commission_basis_points']===null&&$order['commission_satang']===null&&$order['gateway_fee_satang']===null&&$order['clinic_payable_satang']===null);
    $check('Unknown historical discounts are not invented',$order['pricing_snapshot']['discount_breakdown']===null&&$order['pricing_snapshot']['original_list_price_satang']===null);
    $check('Approval is not enabled by creating an order',$order['payout_approval_available']===false);
    [$status,$again]=$call('POST',$base.'/orders',$ownerToken,['booking_id'=>$booking]);
    $check('Duplicate creation returns same order and no duplicate audit',$status===200&&$again['data']['order']['id']===$id&&DB::table('finance_order_events')->count()===1);
    DB::table('clinic_booking_requests')->where('id',$booking)->update(['quoted_price'=>'9999.99','offer_name'=>'Changed later']);
    [$status,$detail]=$call('GET',$base.'/orders/'.$id,$ownerToken);
    $check('Later price changes cannot alter historical order',$detail['data']['order']['amount_satang']===123456&&$detail['data']['order']['pricing_snapshot']['offer_name']==='Historical service');
    $check('Detail includes append-only creation history',count($detail['data']['events'])===1&&$detail['data']['events'][0]['action']==='order_created');
    $terms=['version'=>0,'commission_basis_points'=>500,'gateway_fee_payer'=>'platform'];
    [$status,$response]=$call('PUT',$base.'/orders/'.$id.'/terms',$ownerToken,$terms);
    $check('Explicit per-order commission is computed using integer satang',$status===200&&$response['data']['order']['commission_satang']===6173&&$response['data']['order']['version']===1);
    $check('Terms do not invent received funds or net clinic payout',$response['data']['order']['payment_status']==='unpaid'&&$response['data']['order']['clinic_payable_satang']===null);
    [$status]=$call('PUT',$base.'/orders/'.$id.'/terms',$ownerToken,$terms);
    $check('Stale terms version rejected without duplicate audit',$status===409&&DB::table('finance_order_events')->count()===2);
    [$status]=$call('PUT',$base.'/orders/'.$id.'/terms',$ownerToken,['version'=>1,'commission_basis_points'=>10001,'gateway_fee_payer'=>'clinic']);
    $check('Out of range commission rejected',$status===422);
    [$status]=$call('PUT',$base.'/orders/'.$id.'/terms',$ownerToken,['version'=>1,'commission_basis_points'=>0,'gateway_fee_payer'=>'platform','amount_satang'=>1]);
    $check('Terms cannot change immutable order amount',$status===422);
    [$status,$response]=$call('GET',$base.'/orders?per_page=1&clinic_id=201',$ownerToken);
    $check('Finance list uses real pagination and clinic filter',$status===200&&$response['data']['pagination']['total']===1&&count($response['data']['orders'])===1);
    [$status]=$call('GET',$base.'/orders?per_page=999',$ownerToken);
    $check('Unbounded pagination rejected',$status===422);
    [$status,$response]=$call('GET',$base.'/overview',$ownerToken);
    $check('Unpaid quote total is not recorded as revenue',$response['data']['unpaid_quoted_amount_satang']===123456&&$response['data']['platform_revenue_satang']===null&&$response['data']['received_amount_satang']===null);

    $packageBooking=(int) DB::table('clinic_booking_requests')->where('clinic_id',202)->value('id');
    DB::table('clinic_booking_requests')->where('id',$packageBooking)->update(['status'=>'rejected']);
    [$status]=$call('POST',$base.'/orders',$ownerToken,['booking_id'=>$packageBooking]);
    $check('Rejected booking cannot create a payable draft',$status===409);
    DB::table('clinic_booking_requests')->where('id',$packageBooking)->update(['status'=>'confirmed','quoted_price'=>'0.00']);
    [$status]=$call('POST',$base.'/orders',$ownerToken,['booking_id'=>$packageBooking]);
    $check('Free booking creates no payment order',$status===422&&DB::table('finance_orders')->count()===1);
    DB::table('clinic_booking_requests')->where('id',$packageBooking)->update(['quoted_price'=>'2500.00']);
    [$status,$package]=$call('POST',$base.'/orders',$ownerToken,['booking_id'=>$packageBooking]);
    $packageId=$package['data']['order']['id']??0;
    $check('Package has its own saved price and identity',$status===201&&$package['data']['order']['amount_satang']===250000&&$package['data']['order']['pricing_snapshot']['offer_kind']==='packages');
    [$status,$package]=$call('PUT',$base.'/orders/'.$packageId.'/terms',$ownerToken,['version'=>0,'commission_basis_points'=>350,'gateway_fee_payer'=>'clinic']);
    $check('Different systems can have different per-order commission rules',$status===200&&$package['data']['order']['commission_satang']===8750&&(int) DB::table('finance_orders')->where('id',$id)->value('commission_basis_points')===500);
    [$status]=$call('POST',$base.'/payouts',$ownerToken,['order_id'=>$id]);
    $check('No endpoint can transfer real money in foundation mode',$status===404||$status===405);
    [$status]=$call('PUT',$base.'/orders/'.$id,$ownerToken,['payment_status'=>'paid']);
    $check('No endpoint allows manually claiming a paid order',$status===404||$status===405);
    DB::table('finance_orders')->where('id',$id)->update(['payment_status'=>'paid']);
    [$status]=$call('PUT',$base.'/orders/'.$id.'/terms',$ownerToken,['version'=>1,'commission_basis_points'=>100,'gateway_fee_payer'=>'clinic']);
    $check('Paid terms cannot be edited even by owner',$status===409);
    $check('Satang conversion is exact',\App\Support\FinanceMoney::fromBookingPrice('0.01')===1&&\App\Support\FinanceMoney::fromBookingPrice('1234.56')===123456);
    $check('Maximum booking amount and rate do not overflow',\App\Support\FinanceMoney::commission(999999999999,10000)===999999999999);
    $check('Half-satang rounds consistently',\App\Support\FinanceMoney::commission(1,5000)===1);
    foreach (['-1.00','1.001','1e3','0','0.00'] as $invalid) {
        $rejected=false;try{\App\Support\FinanceMoney::fromBookingPrice($invalid);}catch(\Illuminate\Validation\ValidationException){$rejected=true;}
        $check('Invalid or free price rejected: '.$invalid,$rejected);
    }
    $check('No production connection or data touched',DB::connection()->getDatabaseName()===':memory:');

    // Finance workspace checks extend the existing isolated fixtures only.
    $tc=function($method,$path,$token=null,$body=[])use($call){\Illuminate\Support\Facades\Cache::flush();return $call($method,$path,$token,$body);};
    $customerBase='/api/v1/finance';$clinicBase='/api/v1/admin/clinics/201/finance';$ownerBase='/api/v1/super-admin/finance';
    Schema::create('clinic_user',function(Blueprint $t){$t->id();$t->integer('clinic_id');$t->integer('user_id');$t->boolean('is_active');$t->timestamps();});
    DB::table('clinic_user')->insert(['clinic_id'=>201,'user_id'=>51,'is_active'=>true]);
    foreach ([['GET',$customerBase.'/bookings',null,401],['GET',$customerBase.'/bookings',$clinicToken,403],['GET',$ownerBase.'/bookings',$customerToken,403],['GET',$ownerBase.'/bookings',$otherToken,403],['GET',$clinicBase.'/bookings',$otherToken,403],['GET',$clinicBase.'/bookings',$customerToken,403],['GET','/api/v1/admin/clinics/202/finance/bookings',$clinicToken,403]] as [$method,$path,$token,$expected]){
        [$status]=$tc($method,$path,$token);$check('Workspace role and clinic boundary: '.$path,$status===$expected);
    }
    [$status,$mine]=$tc('GET',$customerBase.'/bookings',$customerToken);
    $check('Customers see their real bookings including saved finance linkage',$status===200&&$mine['data']['pagination']['total']===2&&$mine['data']['contract_version']===1);
    $row=collect($mine['data']['records'])->firstWhere('booking.id',$booking);
    $check('Paid flag without verified receipt is not claimed as received money',$row['payment']['status']==='needs_review'&&$row['payment']['verified']===false&&$row['company_receipt']['amount_satang']===null);
    $check('Immutable order price and service survive catalog changes',$row['payment']['amount_satang']===123456&&$row['offer']['name']==='Historical service'&&$row['payment']['discount_breakdown']===null);
    $check('Customer contract omits internal commission and fee terms',!array_key_exists('finance',$row)&&!isset($row['pricing_snapshot'])&&!isset($row['bank_reference']));
    [$status,$clinicRows]=$tc('GET',$clinicBase.'/bookings',$clinicToken);
    $check('Clinic sees only its own booking and real configured commission',$status===200&&$clinicRows['data']['pagination']['total']===1&&$clinicRows['data']['records'][0]['clinic']['id']===201&&$clinicRows['data']['records'][0]['finance']['configured_commission_satang']===6173);
    [$status]=$tc('GET',$clinicBase.'/bookings/'.$packageBooking,$clinicToken);$check('Clinic cannot read another clinic booking by guessing ID',$status===404);
    DB::table('clinic_user')->where('user_id',51)->update(['is_active'=>false]);
    [$status]=$tc('GET',$clinicBase.'/bookings',$clinicToken);$check('Revoked clinic membership rejects existing token immediately',$status===403);
    DB::table('clinic_user')->where('user_id',51)->update(['is_active'=>true]);
    $outsider=new User();$outsider->id=53;$outsider->name='Other customer';$outsider->email='workspace-other@example.test';$outsider->password=Hash::make('Synthetic-password-123');$outsider->role='customer';$outsider->save();$outsiderToken=$outsider->createToken('workspace-other')->plainTextToken;
    [$status]=$tc('GET',$customerBase.'/bookings/'.$booking,$outsiderToken);$check('Customer cannot read another customer booking',$status===404);
    [$status,$empty]=$tc('GET',$customerBase.'/bookings',$outsiderToken);$check('Empty customer gets real empty list not a fabricated order',$status===200&&$empty['data']['records']===[]&&$empty['data']['pagination']['total']===0);
    [$status]=$tc('GET',$customerBase.'/bookings?per_page=10000',$customerToken);$check('Unbounded booking pagination rejected',$status===422);
    [$status]=$tc('GET',$customerBase.'/bookings?user_id=53',$customerToken);$check('Client cannot supply a different user scope',$status===422);
    [$status,$all]=$tc('GET',$ownerBase.'/bookings',$ownerToken);
    $check('Owner sees full scope with unknown revenue and payout left blank',$status===200&&$all['data']['pagination']['total']===2&&$all['data']['records'][0]['finance']['recognized_platform_revenue_satang']===null&&$all['data']['records'][0]['clinic_payout']['amount_satang']===null&&$all['data']['capabilities']['qr_provider_connected']===false);
    $check('Workspace read endpoints changed no financial rows',DB::table('finance_orders')->count()===2&&DB::table('finance_order_events')->where('action','workspace_read')->count()===0);
    // Bookings need not already have an order to appear. A free booking is not a paid receipt.
    $withoutOrder=DB::table('clinic_booking_requests')->insertGetId(['clinic_id'=>201,'user_id'=>52,'status'=>'confirmed','offer_kind'=>'services','offer_id'=>'free','offer_name'=>'Free consultation','quoted_price'=>'0.00']);
    [$status,$free]=$tc('GET',$customerBase.'/bookings/'.$withoutOrder,$customerToken);
    $check('Free service has no invented order or bank receipt',$status===200&&$free['data']['record']['order']===null&&$free['data']['record']['payment']['status']==='not_required'&&$free['data']['record']['payment']['amount_satang']===0&&$free['data']['record']['company_receipt']['amount_satang']===null);
    // A private activity inbox is persistent until this specific user marks it read.
    [$status]=$tc('GET',$customerBase.'/activity',$customerToken);$check('Missing read-marker schema is explicit',$status===503);
    $migration=require $root.'/database/migrations/2026_12_10_160000_create_finance_activity_reads.php';$migration->up();
    [$status,$feed]=$tc('GET',$customerBase.'/activity',$customerToken);
    $event=$feed['data']['events'][0]['event_id']??0;
    $check('Customer inbox starts with its actual saved events',$status===200&&$event>0&&$feed['data']['push_delivered']===false&&$feed['data']['pagination']['total']===2);
    $check('Customer activity never leaks commission edits or raw payloads',!in_array('draft_terms_updated',array_column($feed['data']['events'],'action'),true)&&!array_key_exists('after_values',$feed['data']['events'][0])&&!array_key_exists('actor_id',$feed['data']['events'][0]));
    [$status]=$tc('POST',$customerBase.'/activity/'.$event.'/read',$outsiderToken);$check('Other customer cannot acknowledge private activity',$status===404);
    [$status,$read]=$tc('POST',$customerBase.'/activity/'.$event.'/read',$customerToken);$check('Reading activity marks only this user and changes no money',$status===200&&$read['data']['financial_records_changed']===false&&DB::table('finance_activity_reads')->count()===1);
    [$status]=$tc('POST',$customerBase.'/activity/'.$event.'/read',$customerToken);$check('Repeated read acknowledgment is idempotent',$status===200&&DB::table('finance_activity_reads')->count()===1);
    [$status,$feed]=$tc('GET',$customerBase.'/activity',$customerToken);$check('Read item no longer appears in unread queue',$status===200&&!in_array($event,array_column($feed['data']['events'],'event_id'),true));
    [$status,$history]=$tc('GET',$customerBase.'/activity?unread_only=0',$customerToken);$check('Read events remain in retrievable history',$status===200&&in_array($event,array_column($history['data']['events'],'event_id'),true));
    [$status,$otherFeed]=$tc('GET',$ownerBase.'/activity',$ownerToken);$check('Customer reading an event does not mark owner event read',$status===200&&in_array($event,array_column($otherFeed['data']['events'],'event_id'),true));
    [$status]=$tc('POST',$customerBase.'/activity/'.$event.'/read',$customerToken,['payment_status'=>'paid']);$check('Acknowledgment cannot mutate financial state',$status===422);
    // These minimal isolated fixtures model the separate Manual Transfer schema without installing or enabling it in production.
    Schema::create('finance_transfer_evidence',function(Blueprint $t){$t->id();$t->integer('finance_order_id');$t->string('status');$t->string('recipient_fingerprint');});
    Schema::create('finance_bank_receipts',function(Blueprint $t){$t->id();$t->integer('finance_order_id');$t->integer('evidence_id');$t->bigInteger('amount_satang');$t->string('account_fingerprint');$t->timestamp('credited_at')->nullable();$t->timestamp('verified_at')->nullable();});
    $fp=hash('sha256','synthetic-account-only');
    $proofId=DB::table('finance_transfer_evidence')->insertGetId(['finance_order_id'=>$id,'status'=>'approved','recipient_fingerprint'=>$fp]);
    DB::table('finance_bank_receipts')->insert(['finance_order_id'=>$id,'evidence_id'=>$proofId,'amount_satang'=>123456,'account_fingerprint'=>$fp,'credited_at'=>'2026-12-10 00:00:00','verified_at'=>'2026-12-10 01:00:00']);
    [$status,$verified]=$tc('GET',$customerBase.'/bookings/'.$booking,$customerToken);$row=$verified['data']['record'];
    $check('Verified manual credit is separate from clinic payout',$status===200&&$row['payment']['status']==='paid_verified'&&$row['payment']['verified']===true&&$row['company_receipt']['amount_satang']===123456&&$row['clinic_payout']['status']==='not_connected'&&$row['clinic_payout']['amount_satang']===null);
    $check('Manual bank credit is never described as an automatic provider result',$row['payment']['verification_method']==='owner_verified_bank_credit'&&$row['actions']['qr_payment_available']===false);
    DB::table('finance_bank_receipts')->where('finance_order_id',$id)->update(['amount_satang'=>123455]);
    [$status,$wrong]=$tc('GET',$customerBase.'/bookings/'.$booking,$customerToken);$check('Mismatched receipt amount fails closed',$status===200&&$wrong['data']['record']['payment']['status']==='needs_review'&&$wrong['data']['record']['company_receipt']['amount_satang']===null);
    DB::table('finance_bank_receipts')->where('finance_order_id',$id)->update(['amount_satang'=>123456]);
    $creditEvent=DB::table('finance_order_events')->insertGetId(['finance_order_id'=>$id,'actor_id'=>9,'action'=>'bank_credit_manually_verified','before_values'=>null,'after_values'=>json_encode(['bank_reference'=>'PRIVATE-REFERENCE','note'=>'PRIVATE-NOTE']),'created_at'=>now()->utc()]);
    [$status,$clinicFeed]=$tc('GET',$clinicBase.'/activity',$clinicToken);
    $item=collect($clinicFeed['data']['events'])->firstWhere('event_id',$creditEvent);
    $check('Clinic has a persistent attention event for its own verified payment',$status===200&&$item&&$item['requires_attention']===true&&$item['booking_id']===$booking);
    $serialized=json_encode($clinicFeed);$check('Private bank reference and internal note stay out of clinic notifications',!str_contains($serialized,'PRIVATE-REFERENCE')&&!str_contains($serialized,'PRIVATE-NOTE'));
    [$status]=$tc('POST',$clinicBase.'/activity/'.$creditEvent.'/read',$clinicToken);$check('Clinic can mark its own payment notification read',$status===200);
    DB::table('clinic_user')->where('user_id',51)->update(['is_active'=>false]);
    [$status]=$tc('GET',$clinicBase.'/activity',$clinicToken);$check('Revoked clinic membership also blocks activity',$status===403);
    $check('Shared workspace checks never use production database',DB::connection()->getDatabaseName()===':memory:');
    DB::disconnect('super_test');
    $report['result']=$report['failures']?'FAIL':'PASS';
} catch (Throwable $error) {
    $report['result']='STOPPED';$report['error_class']=get_class($error);
    $report['message']='Isolated finance checks stopped. Production connections remain disabled.';
    $report['test_location']=basename($error->getFile()).':'.$error->getLine();
}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($report['result']==='PASS'?0:1);

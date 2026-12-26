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

    // Continue in the same isolated :memory: connection; no env/production configuration writes.
    $migration = require $root.'/database/migrations/2026_12_10_080000_create_finance_transfer_evidence.php'; $migration->up();
    config(['finance_manual.enabled'=>true,'finance_manual.account_name'=>'Synthetic Company','finance_manual.account_number'=>'1234567890', 'app.key'=>'base64:'.base64_encode(random_bytes(32))]);
    $tc = function ($method,$path,$token=null,$body=[]) use ($call) { \Illuminate\Support\Facades\Cache::flush(); return $call($method,$path,$token,$body); };
    $review='/api/v1/super-admin/finance/transfer-evidence';
    foreach([null,$customerToken,$clinicToken,$otherToken] as $t) {
        [$status]=$tc('GET',$review,$t); $check('Private bank review queue denies unauthorized role',$status===($t===null?401:403));
    }
    foreach ([['GET',$review.'/1'],['POST',$review.'/1/decision'],['POST','/api/v1/super-admin/finance/orders/1/transfer-evidence']] as [$method,$path]) {
        foreach ([null,$customerToken,$clinicToken,$otherToken] as $token) {
            [$status]=$tc($method,$path,$token); $check('Review and owner-upload operations reject unauthorized callers',$status===($token===null?401:403));
        }
    }
    $other=new User();$other->id=53;$other->name='Other customer';$other->email='other@example.test';$other->password=Hash::make('Synthetic-password-123');$other->role='customer';$other->save();$otherToken=$other->createToken('other')->plainTextToken;
    [$status,$own]=$tc('GET','/api/v1/finance/orders',$otherToken);
    $check('Another customer cannot see owner orders',$status===200&&count($own['data']['orders'])===0);
    $upload='/api/v1/finance/orders/'.$packageId.'/transfer-evidence';
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGO8c+cOAwMDEwMDAwMDAwAfGgKYD0CQvAAAAABJRU5ErkJggg==');
    $payload=['version'=>1,'image_base64'=>base64_encode($png)];
    [$status]=$tc('POST',$upload,$otherToken,$payload);$check('Customer cannot attach proof to another order',$status===404);
    [$status]=$tc('POST',$upload,$clinicToken,$payload);$check('Clinic admin cannot submit payment proof',$status===403);
    config(['finance_manual.enabled'=>false]);
    [$status]=$tc('POST',$upload,$customerToken,$payload);$check('Disabled or unconfigured receiving account fails closed',$status===503);
    config(['finance_manual.enabled'=>true]);
    [$status]=$tc('POST',$upload,$customerToken,['version'=>1,'image_base64'=>base64_encode('<script>not a receipt</script>')]);$check('Non-image proof rejected',$status===422);
    [$status]=$tc('POST',$upload,$customerToken,$payload+['payment_status'=>'paid']);$check('Submission cannot claim paid status',$status===422);
    [$status,$proof]=$tc('POST',$upload,$customerToken,$payload);$proofId=$proof['data']['evidence']['id']??0;
    $check('Proof submits as pending and never marks paid',$status===201&&$proof['data']['received_funds']===false&&DB::table('finance_orders')->where('id',$packageId)->value('payment_status')==='pending'&&DB::table('finance_bank_receipts')->count()===0);
    $stored=DB::table('finance_transfer_evidence')->find($proofId);
    $check('Evidence is encrypted in database and omitted from queue fields',$stored&&$stored->encrypted_image!==base64_encode($png)&&\Illuminate\Support\Facades\Crypt::decryptString($stored->encrypted_image)===base64_encode($png));
    [$status,$queue]=$tc('GET',$review,$ownerToken);$check('Owner sees actual paginated review queue',$status===200&&$queue['data']['pagination']['total']===1&&!isset($queue['data']['evidence'][0]['encrypted_image']));
    [$status]=$tc('GET',$review.'/'.$proofId,$customerToken);$check('Proof images are private to the owner review endpoint',$status===403);
    [$status,$detail]=$tc('GET',$review.'/'.$proofId,$ownerToken);$check('Owner retrieves matching proof and server amount',$status===200&&$detail['data']['image_base64']===base64_encode($png)&&$detail['data']['order']['amount_satang']===250000);
    [$status]=$tc('PUT',$base.'/orders/'.$packageId.'/terms',$ownerToken,['version'=>2,'commission_basis_points'=>900,'gateway_fee_payer'=>'clinic']);$check('Terms locked while receipt review is pending',$status===409);
    [$status]=$tc('POST',$upload,$customerToken,['version'=>2,'image_base64'=>base64_encode($png)]);$check('Duplicate submission does not duplicate audit or evidence',$status===409&&DB::table('finance_transfer_evidence')->count()===1);
    $approve=['decision'=>'approve','version'=>0,'order_version'=>2,'note'=>'Bank credit checked by synthetic reviewer','amount_satang'=>250000,'bank_reference'=>'KBANK-TEST-001','credited_at'=>now()->utc()->subMinute()->toIso8601String(),'account_last4'=>'7890','bank_credit_checked'=>'I_VERIFIED_BANK_CREDIT'];
    foreach([['amount_satang'=>0],['account_last4'=>'0000'],['bank_credit_checked'=>'no']] as $invalid){[$status]=$tc('POST',$review.'/'.$proofId.'/decision',$ownerToken,array_replace($approve,$invalid));$check('Approval requires positive bank amount, correct account and explicit attestation',$status===422&&DB::table('finance_bank_receipts')->count()===0);}
    [$status]=$tc('POST',$review.'/'.$proofId.'/decision',$customerToken,$approve);$check('Customer cannot approve own proof',$status===403);
    DB::table('clinic_booking_requests')->where('id',$packageBooking)->update(['status'=>'cancelled']);
    [$status]=$tc('POST',$review.'/'.$proofId.'/decision',$ownerToken,$approve);$check('Cancelled booking cannot be approved',$status===409);
    DB::table('clinic_booking_requests')->where('id',$packageBooking)->update(['status'=>'confirmed']);
    config(['finance_manual.account_number'=>'9999997890']);
    [$status]=$tc('POST',$review.'/'.$proofId.'/decision',$ownerToken,$approve);$check('Changed recipient with same last four digits cannot be approved',$status===409);
    config(['finance_manual.account_number'=>'1234567890']);
    [$status,$decision]=$tc('POST',$review.'/'.$proofId.'/decision',$ownerToken,$approve);
    $check('Explicit verified credit creates one immutable receipt and paid status',$status===200&&$decision['data']['payment_status']==='paid'&&$decision['data']['payout_enabled']===false&&DB::table('finance_bank_receipts')->count()===1&&(int) DB::table('finance_bank_receipts')->value('amount_satang')===250000);
    [$status]=$tc('POST',$review.'/'.$proofId.'/decision',$ownerToken,$approve);$check('Repeated approval fails without double receipt',$status===409&&DB::table('finance_bank_receipts')->count()===1);
    // Use a separate order for rejection/resubmission and reused bank reference checks.
    DB::table('finance_orders')->where('id',$id)->update(['payment_status'=>'unpaid']);
    $v=(int) DB::table('finance_orders')->where('id',$id)->value('version');
    [$status,$p2]=$tc('POST','/api/v1/finance/orders/'.$id.'/transfer-evidence',$customerToken,['version'=>$v,'image_base64'=>base64_encode($png.'proof2')]);$p2id=$p2['data']['evidence']['id']??0;
    [$status]=$tc('POST',$review.'/'.$p2id.'/decision',$ownerToken,['decision'=>'reject','version'=>0,'order_version'=>$v+1,'note'=>'No matching credit found in bank account']);
    $check('Rejected proof returns order to unpaid and retains history',$status===200&&DB::table('finance_orders')->where('id',$id)->value('payment_status')==='unpaid'&&DB::table('finance_transfer_evidence')->where('id',$p2id)->value('status')==='rejected');
    [$status,$p3]=$tc('POST','/api/v1/finance/orders/'.$id.'/transfer-evidence',$customerToken,['version'=>$v+2,'image_base64'=>base64_encode($png.'proof3')]);$p3id=$p3['data']['evidence']['id']??0;
    [$status]=$tc('POST',$review.'/'.$p3id.'/decision',$ownerToken,array_replace($approve,['order_version'=>$v+3,'amount_satang'=>123456]));
    $check('Bank reference cannot settle two orders',$status===409&&DB::table('finance_bank_receipts')->count()===1);
    $check('Approval does not invent gateway fees or clinic payouts',DB::table('finance_orders')->where('id',$packageId)->value('gateway_fee_satang')===null&&DB::table('finance_orders')->where('id',$packageId)->value('clinic_payable_satang')===null);
    [$status,$own]=$tc('GET','/api/v1/finance/orders',$customerToken);
    $check('Customer order response never exposes commission or reviewer data',$status===200&&!array_key_exists('commission_basis_points',$own['data']['orders'][0])&&!array_key_exists('verified_by',$own['data']['orders'][0]));
    // Apply the real Fix8 migration to the isolated test database.
    if (DB::connection()->getDriverName() !== 'sqlite'
        || DB::connection()->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('Unsafe test database');
    }

    $multipleReceiptsMigration = require database_path(
        'migrations/2026_12_24_140000_allow_multiple_bank_receipts.php'
    );
    $multipleReceiptsMigration->up();

    // Fix8: verified partial payment must not mark the order paid.
    [$status,$partial]=$tc('POST',$review.'/'.$p3id.'/decision',$ownerToken,array_replace($approve,[
        'order_version'=>$v+3,
        'amount_satang'=>1,
        'bank_reference'=>'KBANK-PARTIAL-002'
    ]));
    $check('Verified partial credit is recorded without paid status',
        $status===200
        && ($partial['data']['payment_status']??null)==='unpaid'
        && (int)DB::table('finance_bank_receipts')->where('finance_order_id',$id)->sum('amount_satang')===1
        && DB::table('finance_orders')->where('id',$id)->value('payment_status')==='unpaid');

    $nextVersion=(int)DB::table('finance_orders')->where('id',$id)->value('version');
    [$status,$nextProof]=$tc('POST','/api/v1/finance/orders/'.$id.'/transfer-evidence',$customerToken,[
        'version'=>$nextVersion,
        'image_base64'=>base64_encode($png.'proof4')
    ]);
    $nextProofId=$nextProof['data']['evidence']['id']??0;
    $check('Additional payment evidence is accepted',$status===201&&$nextProofId>0);

    $remaining=(int)DB::table('finance_orders')->where('id',$id)->value('amount_satang')-1;
    [$status,$settled]=$tc('POST',$review.'/'.$nextProofId.'/decision',$ownerToken,array_replace($approve,[
        'order_version'=>$nextVersion+1,
        'amount_satang'=>$remaining,
        'bank_reference'=>'KBANK-PARTIAL-003'
    ]));
    $check('Multiple verified receipts settle order only when cumulative amount is complete',
        $status===200
        && ($settled['data']['payment_status']??null)==='paid'
        && DB::table('finance_bank_receipts')->where('finance_order_id',$id)->count()===2
        && (int)DB::table('finance_bank_receipts')->where('finance_order_id',$id)->sum('amount_satang')===$remaining+1);

    $check('Manual transfer checks remain isolated',DB::connection()->getDatabaseName()===':memory:');
    DB::disconnect('super_test');
    $report['result']=$report['failures']?'FAIL':'PASS';
} catch (Throwable $error) {
    $report['result']='STOPPED';$report['error_class']=get_class($error);
    $report['message']='Isolated finance checks stopped. Production connections remain disabled.';
    $report['test_location']=basename($error->getFile()).':'.$error->getLine();
}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($report['result']==='PASS'?0:1);

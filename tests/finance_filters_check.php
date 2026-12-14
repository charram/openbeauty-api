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

    DB::table('finance_orders')->where('id',$id)->update(['payment_status'=>'unpaid','created_at'=>'2026-12-08 17:00:00','pricing_snapshot'=>json_encode(['offer_name'=>'บริการราคาเดิม'],JSON_THROW_ON_ERROR)]);
    DB::table('finance_orders')->where('id',$packageId)->update(['created_at'=>'2026-12-08 16:59:59']);
    [$status,$response]=$call('GET',$base.'/orders?from=2026-12-09&to=2026-12-09',$ownerToken);
    $check('Bangkok date boundary includes midnight and excludes previous day',$status===200&&$response['data']['pagination']['total']===1&&$response['data']['orders'][0]['id']===$id);
    [$status,$response]=$call('GET',$base.'/orders?q='.rawurlencode('บริการราคาเดิม'),$ownerToken);
    $check('Thai service search reads snapshot JSON correctly',$status===200&&$response['data']['pagination']['total']===1);
    [$status,$response]=$call('GET',$base.'/orders?q=Beta',$ownerToken);
    $check('Clinic search applies across the full server dataset',$status===200&&$response['data']['pagination']['total']===1&&$response['data']['orders'][0]['id']===$packageId);
    [$status,$response]=$call('GET',$base.'/orders?status=paid',$ownerToken);
    $check('Payment status filter does not fabricate paid transactions',$status===200&&$response['data']['pagination']['total']===0);
    [$status]=$call('GET',$base.'/orders?from=2026-12-10&to=2026-12-09',$ownerToken);
    $check('Reversed finance dates rejected',$status===422);
    [$status]=$call('GET',$base.'/orders?status=made_up',$ownerToken);
    $check('Invalid finance status rejected',$status===422);
    DB::disconnect('super_test');
    $report['result']=$report['failures']?'FAIL':'PASS';
} catch (Throwable $error) {
    $report['result']='STOPPED';$report['error_class']=get_class($error);
    $report['message']='Isolated finance checks stopped. Production connections remain disabled.';
    $report['test_location']=basename($error->getFile()).':'.$error->getLine();
}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($report['result']==='PASS'?0:1);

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
        $app['config']->set('database.default', 'super_test');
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
    Schema::create('clinic_booking_requests', function (Blueprint $t) { $t->id(); $t->integer('clinic_id'); $t->string('status'); $t->string('offer_name')->nullable(); $t->date('appointment_date')->nullable(); $t->time('appointment_time')->nullable(); });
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
    $path = '/api/v1/super-admin/session';
    [$status] = $call('GET', $path);
    $check('Anonymous request is rejected by Sanctum', $status === 401);
    [$status] = $call('GET', $path, 'invalid-token');
    $check('Invalid token is rejected', $status === 401);
    foreach (['customer', 'clinic_admin'] as $role) {
        $token = $users[$role]->createToken('test')->plainTextToken;
        [$status] = $call('GET', $path, $token);
        $check($role.' cannot access SuperAdmin session', $status === 403);
    }
    $other = new User(); $other->id = 10; $other->name = 'Other SuperAdmin';
    $other->email = 'another-super@example.test'; $other->password = Hash::make('Synthetic-password-123');
    $other->role = 'super_admin'; $other->email_verified_at = now(); $other->save();
    $otherToken = $other->createToken('test')->plainTextToken;
    [$status] = $call('GET', $path, $otherToken);
    $check('Another SuperAdmin account is denied despite its role', $status === 403);
    [$status] = $call('GET', $path, $otherToken, ['id' => 9, 'role' => 'super_admin']);
    $check('Request fields cannot impersonate owner ID 9', $status === 403);
    $u = $users['super_admin'];
    [$status] = $call('POST', '/api/v1/auth/login', null, [
        'email' => $u->email, 'password' => 'Wrong-password-123',
    ]);
    $check('Owner account cannot log in with a wrong password', $status === 422);

    [$status, $data] = $call('POST', '/api/v1/auth/login', null, [
        'email' => $u->email, 'password' => 'Synthetic-password-123',
    ]);
    $token = $data['data']['token'] ?? '';
    $check('Existing verified email/password login issues a token', $status === 200 && $token !== '');
    [$status, $data, $response] = $call('GET', $path, $token);
    $check('SuperAdmin receives own server identity', $status === 200 && ($data['data']['user']['id'] ?? null) === $u->id && ($data['data']['user']['role'] ?? null) === 'super_admin');
    $check('Session response omits password and token', !isset($data['data']['user']['password']) && !isset($data['data']['user']['token']));
    $check('Session response is not cached', str_contains($response->headers->get('Cache-Control', ''), 'no-store'));
    DB::table('users')->where('id', $u->id)->update(['email' => 'changed@example.test']);
    [$status] = $call('GET', $path, $token);
    $check('Owner ID with a different email is denied', $status === 403);
    DB::table('users')->where('id', $u->id)->update(['email' => \App\Support\SuperAdminAccess::EMAIL]);
    DB::table('users')->where('id', $u->id)->update(['role' => 'customer']);
    [$status] = $call('GET', $path, $token);
    $check('Revoking role rejects the same existing token', $status === 403);
    DB::table('users')->where('id', $u->id)->update(['role' => 'super_admin']);
    [$status] = $call('POST', '/api/v1/auth/logout', $token);
    $check('Existing logout succeeds', $status === 200);
    [$status] = $call('GET', $path, $token);
    $check('Logged-out token cannot be used again', $status === 401);
    $ownerToken = $u->createToken('platform-check')->plainTextToken;
    foreach (['overview','clinics','clinics/201'] as $endpoint) {
        [$code] = $call('GET', '/api/v1/super-admin/'.$endpoint);
        $check('Anonymous denied on '.$endpoint, $code === 401);
        foreach (['customer','clinic_admin'] as $role) {
            $deniedToken = $users[$role]->createToken('denied')->plainTextToken;
            [$code] = $call('GET', '/api/v1/super-admin/'.$endpoint, $deniedToken);
            $check($role.' denied on '.$endpoint, $code === 403);
        }
        [$code] = $call('GET', '/api/v1/super-admin/'.$endpoint, $otherToken);
        $check('Foreign SuperAdmin denied on '.$endpoint, $code === 403);
    }
    [$code,$overview] = $call('GET','/api/v1/super-admin/overview',$ownerToken);
    $d = $overview['data'] ?? [];
    $check('Overview computes actual records', $code === 200 && ($d['clinics_total'] ?? null) === 2 && ($d['clinics_published'] ?? null) === 1 && ($d['customers_total'] ?? null) === 1 && ($d['bookings_total'] ?? null) === 2);
    $check('No simulated payment revenue is returned', array_key_exists('platform_revenue',$d) && $d['platform_revenue'] === null && $d['payments_connected'] === false);
    [$code,$list] = $call('GET','/api/v1/super-admin/clinics?per_page=1',$ownerToken);
    $check('Clinic list uses real server pagination', $code === 200 && count($list['data']['clinics'] ?? []) === 1 && ($list['data']['pagination']['total'] ?? null) === 2);
    [$code,$list] = $call('GET','/api/v1/super-admin/clinics?q=Alpha&publication=published',$ownerToken);
    $check('Clinic search and publication filters apply', $code === 200 && ($list['data']['pagination']['total'] ?? null) === 1 && ($list['data']['clinics'][0]['id'] ?? null) === 201 && $list['data']['clinics'][0]['bookings_total'] === 1);
    [$code] = $call('GET','/api/v1/super-admin/clinics?per_page=999',$ownerToken);
    $check('Unbounded page size is rejected', $code === 422);
    [$code] = $call('PUT','/api/v1/super-admin/clinics/201/publication',$otherToken,['is_active'=>false,'version'=>0]);
    $check('Foreign SuperAdmin cannot change publication', $code === 403 && (bool) Clinic::find(201)->is_active);
    [$code] = $call('PUT','/api/v1/super-admin/clinics/201/publication',$ownerToken,['is_active'=>false,'version'=>0]);
    $check('Owner updates actual publication through existing controller', $code === 200 && !(bool) Clinic::find(201)->is_active && (int) Clinic::find(201)->content_version === 1);
    [$code] = $call('PUT','/api/v1/super-admin/clinics/201/publication',$ownerToken,['is_active'=>true,'version'=>0]);
    $check('Stale publication request is rejected', $code === 409 && !(bool) Clinic::find(201)->is_active);
    $check('Other clinic content is unchanged', !(bool) Clinic::find(202)->is_active && (int) Clinic::find(202)->content_version === 0);

    DB::table('clinic_booking_requests')->where('clinic_id',201)->update(['appointment_date'=>'2026-12-07','offer_name'=>'Actual service']);
    DB::table('clinic_booking_requests')->where('clinic_id',202)->update(['appointment_date'=>'2026-12-08','offer_name'=>'Other service']);
    $trend='/api/v1/super-admin/dashboard/trend?start=2026-12-06&end=2026-12-08';
    foreach ([$trend, '/api/v1/super-admin/dashboard/records?kind=customers'] as $endpoint) {
        [$code]=$call('GET',$endpoint);
        $check('Dashboard rejects anonymous '.$endpoint,$code===401);
        foreach (['customer','clinic_admin'] as $role) {
            [$code]=$call('GET',$endpoint,$users[$role]->createToken('dashboard-denied')->plainTextToken);
            $check('Dashboard denies '.$role.' '.$endpoint,$code===403);
        }
        [$code]=$call('GET',$endpoint,$otherToken);
        $check('Dashboard denies foreign SuperAdmin '.$endpoint,$code===403);
    }
    [$code,$response]=$call('GET',$trend,$ownerToken);
    $points=$response['data']['points']??[];
    $check('Trend contains real daily bookings and genuine zero days',$code===200&&array_column($points,'bookings')===[0,1,1]);
    $check('Revenue remains null for every day',array_column($points,'revenue')===[null,null,null]);
    [$code,$response]=$call('GET',$trend.'&clinic_id=201',$ownerToken);
    $check('Clinic filter excludes other clinic bookings',$code===200&&array_column($response['data']['points']??[],'bookings')===[0,1,0]);
    [$code]=$call('GET','/api/v1/super-admin/dashboard/trend?start=2026-12-08&end=2026-12-06',$ownerToken);
    $check('Reversed dates rejected',$code===422);
    [$code]=$call('GET','/api/v1/super-admin/dashboard/trend?start=2020-01-01&end=2026-12-06',$ownerToken);
    $check('Unbounded date ranges rejected',$code===422);
    [$code]=$call('GET',$trend.'&clinic_id=999999',$ownerToken);
    $check('Missing clinic rejected',$code===422);
    [$code,$response]=$call('GET','/api/v1/super-admin/dashboard/records?kind=customers',$ownerToken);
    $records=$response['data']['records']??[];
    $check('Customer records exclude privileged accounts and credentials',$code===200&&count($records)===1&&!array_key_exists('password',$records[0])&&!array_key_exists('email',$records[0]));
    [$code,$response]=$call('GET','/api/v1/super-admin/dashboard/records?kind=bookings',$ownerToken);
    $check('Booking records are actual records',$code===200&&($response['data']['pagination']['total']??null)===2);
    [$code]=$call('GET','/api/v1/super-admin/dashboard/records?kind=invalid',$ownerToken);
    $check('Unknown record type rejected',$code===422);
    $guarded = new User();
    $check('Ordinary mass assignment cannot set role', !$guarded->isFillable('role'));
    $check('No test can grant a production account', DB::connection()->getDatabaseName() === ':memory:');
    DB::disconnect('super_test');
    $report['result'] = $report['failures'] ? 'FAIL' : 'PASS';
} catch (Throwable $e) {
    $report['result'] = 'STOPPED'; $report['error_class'] = get_class($e);
    $report['message'] = 'Isolated checks stopped. No production connection is configured.';
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($report['result'] === 'PASS' ? 0 : 1);

<?php

use App\Http\Middleware\EnforceApiBoundary;
use App\Models\User;
use App\Support\OwnedMediaPath;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (!extension_loaded('pdo_sqlite')) throw new RuntimeException('pdo_sqlite required');
foreach (['APP_CONFIG_CACHE','APP_ROUTES_CACHE'] as $key) {
    $v = sys_get_temp_dir().'/fix12_'.bin2hex(random_bytes(12)).'.php';
    putenv($key.'='.$v); $_ENV[$key]=$v; $_SERVER[$key]=$v;
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
    $app['config']->set('database.default','fix12_test');
    $app['config']->set('database.connections', ['fix12_test'=>[
        'driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true,
    ]]);
    $app['config']->set('cache.default','array');
    $app['config']->set('session.driver','array');
    $app['config']->set('queue.default','sync');
    $app['config']->set('logging.default','stderr');
});
$app->make(Kernel::class)->bootstrap();
if (DB::getDefaultConnection() !== 'fix12_test' || config('database.connections.fix12_test.database') !== ':memory:') {
    throw new RuntimeException('Isolation failed');
}
Schema::create('clinics', fn (Blueprint $t) => $t->id());
Schema::create('clinic_user', function(Blueprint $t) {
    $t->unsignedBigInteger('clinic_id'); $t->unsignedBigInteger('user_id');
    $t->boolean('is_active'); $t->timestamps();
});
DB::table('clinics')->insert([['id'=>10],['id'=>20]]);
DB::table('clinic_user')->insert([['clinic_id'=>10,'user_id'=>2,'is_active'=>true],
    ['clinic_id'=>20,'user_id'=>2,'is_active'=>false]]);
$customer = new User(); $customer->forceFill(['id'=>1,'role'=>'customer']);
$clinic = new User(); $clinic->forceFill(['id'=>2,'role'=>'clinic_admin']);
$fakeOwner = new User(); $fakeOwner->forceFill(['id'=>999,'role'=>'super_admin','email'=>'wrong@example.test']);
$checks = 0;
function check(bool $ok, string $name): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: '.$name);
    $checks++; echo "PASS: $name\n";
}
function boundary(string $path, ?User $user, ?int $clinicId=null): int {
    $r=Request::create($path);
    $r->setUserResolver(fn($guard=null) => $user);
    if ($clinicId !== null) {
        $route=new \Illuminate\Routing\Route('GET','api/v1/admin/clinics/{clinic}',fn()=>null);
        $route->bind($r);
        $route->setParameter('clinic', $clinicId);
        $r->setRouteResolver(fn()=>$route);
    }
    try { return (new EnforceApiBoundary)->handle($r,fn()=>response('ok'))->getStatusCode(); }
    catch(HttpExceptionInterface $e) { return $e->getStatusCode(); }
}
check(boundary('/api/v1/admin/clinics',null)===401,'guest admin denied');
check(boundary('/api/v1/finance/orders',null)===401,'guest finance denied');
check(boundary('/api/v1/super-admin/session',null)===401,'guest owner denied');
check(boundary('/api/v1/admin/clinics',$customer)===403,'customer cannot enter clinic admin');
check(boundary('/api/v1/admin/clinics/10',$clinic,10)===200,'active membership allowed');
check(boundary('/api/v1/admin/clinics/20',$clinic,20)===403,'inactive membership denied');
check(boundary('/api/v1/admin/clinics/30',$clinic,30)===403,'other clinic denied');
check(boundary('/api/v1/super-admin/session',$fakeOwner)===403,'unassigned super admin denied');
check(boundary('/api/v1/finance/orders',$clinic)===403,'clinic cannot enter customer finance');
check(boundary('/api/v1/finance/orders',$customer)===200,'customer finance allowed');
check(boundary('/api/v1/clinics',null)===200,'public discovery remains');
check(OwnedMediaPath::allows('clinic-showcases/10/abc123.jpg','clinic-showcases/10'),'own generated object');
foreach(['clinic-showcases/20/a.jpg','clinic-showcases/10/../20/a.jpg',
    'clinic-showcases/10/%2e%2e.jpg','https://example.test/a.jpg',
    'clinic-showcases/10/sub/a.jpg'] as $p) {
    check(!OwnedMediaPath::allows($p,'clinic-showcases/10'),'unsafe path denied: '.$p);
}
check((int) config('sanctum.expiration')===43200,'Sanctum expiry');

$kernel=$app->make(\Illuminate\Contracts\Http\Kernel::class);
foreach (['/api/v1/admin/clinics','/api/v1/super-admin/session','/api/v1/finance/orders'] as $uri) {
    $request=Request::create($uri,'GET');
    $request->headers->set('Accept','application/json');
    $response=$kernel->handle($request);
    check($response->getStatusCode()===401,'HTTP guest denied: '.$uri);
    check(str_contains((string)$response->headers->get('Cache-Control'),'no-store'),'HTTP no-store: '.$uri);
    $kernel->terminate($request,$response);
}
echo "FIX12 ISOLATED SECURITY CHECKS PASSED ($checks)\n";

<?php
// Only connects to the exact isolated Docker PostgreSQL database. No .env
// database, provider credentials, production data, or external calls are used.
use App\Models\User;
use App\Support\AccountErasure;
use App\Http\Controllers\Api\V1\AccountErasureController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$pass=getenv('OPENBEAUTY_TEST_DB_PASSWORD');
if (!is_string($pass) || $pass==='') { fwrite(STDERR,"Set OPENBEAUTY_TEST_DB_PASSWORD for local Docker test only.\n"); exit(2); }
$root=dirname(__DIR__);
foreach (['APP_CONFIG_CACHE','APP_ROUTES_CACHE'] as $key) {
    $path=sys_get_temp_dir().'/erasure_test_'.bin2hex(random_bytes(10)).'.php';
    putenv($key.'='.$path); $_ENV[$key]=$path; $_SERVER[$key]=$path;
}
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
$app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,function($app) use ($pass) {
    $config=$app['config'];
    $config->set('database.default','erasure_test');
    $config->set('database.connections',['erasure_test'=>[
        'driver'=>'pgsql','host'=>'127.0.0.1','port'=>55432,'database'=>'openbeauty_test',
        'username'=>'openbeauty_test','password'=>$pass,'charset'=>'utf8','prefix'=>'',
        'search_path'=>'public','sslmode'=>'disable',
    ]]);
    $config->set('cache.default','array');
    $config->set('session.driver','array');
    $config->set('queue.default','sync');
    $config->set('mail.default','array');
    $config->set('account_erasure.enabled',false);
    $config->set('account_erasure.web_enabled',false);
});
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::getDefaultConnection()!=='erasure_test' || DB::selectOne('select current_database() as db')->db!=='openbeauty_test') {
    throw new RuntimeException('Isolation check failed.');
}
$check=function(string $name,bool $ok) {
    echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;
    if (!$ok) throw new RuntimeException($name);
};
$http=function(callable $fn) {
    try { return $fn(); } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { return $e->getStatusCode(); }
};
$fail=false;
DB::beginTransaction();
try {
    $email='erasure-'.bin2hex(random_bytes(10)).'@example.test';
    $user=User::create(['name'=>'Synthetic erasure test','email'=>$email,'password'=>'synthetic-test-only']);
    $user->role='customer'; $user->email_verified_at=now(); $user->save();
    $req=Request::create('/api/v1/profile/deletion-request','POST',['confirmation'=>'DELETE']);
    $req->setUserResolver(fn()=>$user);
    $controller=app(AccountErasureController::class);
    $first=$controller->store($req)->getData(true); $id=$first['request_id'];
    $check('duplicate request is idempotent',$controller->store($req)->getData(true)['request_id']===$id);
    $check('customer cannot execute',$http(fn()=>$controller->execute($req,$id))===403);
    $service=app(AccountErasure::class);
    $check('default execution is blocked',$http(fn()=>$service->execute($id))===409);
    $check('pending review blocks deletion',in_array('review_required',$service->inspect(DB::table('account_erasure_requests')->find($id),DB::table('users')->find($user->id))['blockers'],true));
    DB::table('account_erasure_requests')->where('id',$id)->update(['status'=>'under_review']);
    DB::table('favorites')->insert(['user_id'=>$user->id,'created_at'=>now(),'updated_at'=>now()]);
    $user->createToken('synthetic-test');
    $plan=$service->inspect(DB::table('account_erasure_requests')->find($id),DB::table('users')->find($user->id));
    $check('favorite is supported, not a blocker',$plan['blockers']===[] && $plan['counts']['favorites']===1 && $plan['external']===[]);
    config(['account_erasure.enabled'=>true,'account_erasure.web_enabled'=>true]);
    $service->execute($id);
    $check('customer deleted',!DB::table('users')->where('id',$user->id)->exists());
    $check('favorite deleted',!DB::table('favorites')->where('user_id',$user->id)->exists());
    $check('Sanctum tokens revoked',!DB::table('personal_access_tokens')->where('tokenable_type',User::class)->where('tokenable_id',$user->id)->exists());
    $row=DB::table('account_erasure_requests')->find($id);
    $check('request completed only after delete',$row->status==='completed' && $row->user_id===null && $row->contact===null);
    $service->execute($id);
    $check('retry after completion succeeds',true);
    // Unknown FK must be reported, not cascaded. The table and fixtures
    // are inside the test transaction, which is always rolled back.
    $other=User::create(['name'=>'Synthetic protected test','email'=>'protected-'.bin2hex(random_bytes(10)).'@example.test','password'=>'synthetic-test-only']);
    $other->role='customer'; $other->save();
    $otherId=DB::table('account_erasure_requests')->insertGetId(['user_id'=>$other->id,'status'=>'under_review','created_at'=>now(),'updated_at'=>now()]);
    DB::statement('CREATE TABLE public.erasure_test_unknown_reference (id bigint generated by default as identity primary key, user_id bigint references public.users(id) on delete cascade)');
    DB::table('erasure_test_unknown_reference')->insert(['user_id'=>$other->id]);
    $check('unknown cascading foreign key blocks deletion',$http(fn()=>$service->execute($otherId))===409);
    $check('protected user still exists',DB::table('users')->where('id',$other->id)->exists());
} catch (\Throwable $e) { fwrite(STDERR,'Test failed: '.get_class($e).' '.$e->getMessage().PHP_EOL); $fail=true; }
finally { while(DB::transactionLevel()>0) DB::rollBack(); }
echo "All synthetic rows and schema changes rolled back. No external calls.\n";
exit($fail?1:0);

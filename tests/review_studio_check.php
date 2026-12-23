<?php
// Isolated executable integration checks. Never uses the configured application database.
use App\Models\User;
use App\Http\Controllers\Api\V1\ReviewStudioController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
$report=['mode'=>'SQLite :memory: only','checks'=>[],'production_data_changed'=>false];
$fail=0;
$check=function($name,$ok)use(&$report,&$fail){$report['checks'][]=['name'=>$name,'pass'=>(bool)$ok];if(!$ok)$fail++;};
try {
    if(!extension_loaded('pdo_sqlite'))throw new RuntimeException('pdo_sqlite required');
    $root=dirname(__DIR__);
    foreach(['APP_CONFIG_CACHE','APP_ROUTES_CACHE'] as $key){$v=sys_get_temp_dir().'/studio_'.bin2hex(random_bytes(10)).'.php';putenv($key.'='.$v);$_ENV[$key]=$v;$_SERVER[$key]=$v;}
    require $root.'/vendor/autoload.php';$app=require $root.'/bootstrap/app.php';
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,function($app){
        $app['config']->set('database.default','studio_test');
        $app['config']->set('database.connections',['studio_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true]]);
        $app['config']->set('cache.default','array');$app['config']->set('queue.default','sync');$app['config']->set('session.driver','array');$app['config']->set('logging.default','stderr');
    });$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if(DB::getDefaultConnection()!=='studio_test'||config('database.connections.studio_test.database')!==':memory:')throw new RuntimeException('isolation_failed');
    Schema::create('users',function(Blueprint $t){$t->id();$t->string('name');$t->string('role');$t->string('email');});
    Schema::create('clinics',function(Blueprint $t){$t->id();$t->string('name');$t->string('logo')->nullable();$t->boolean('is_active');$t->text('upload_content');});
    Schema::create('clinic_user',function(Blueprint $t){$t->id();$t->integer('user_id');$t->integer('clinic_id');$t->boolean('is_active');$t->timestamps();});
    Schema::create('clinic_booking_requests',function(Blueprint $t){$t->id();$t->integer('user_id');$t->integer('clinic_id');$t->string('offer_name');});
    Schema::create('reviews',function(Blueprint $t){$t->id();$t->integer('user_id');$t->integer('clinic_id');$t->integer('booking_id')->nullable();$t->integer('rating');$t->text('comment')->nullable();$t->boolean('is_verified');$t->text('media')->nullable();$t->timestamp('moderation_hidden_at')->nullable();$t->timestamps();});
    Schema::create('booking_flow_events',function(Blueprint $t){$t->id();$t->integer('booking_id');$t->string('kind');$t->string('event_key')->unique();$t->timestamps();});
    Schema::create('booking_flow_reads',function(Blueprint $t){$t->id();$t->string('event_key');$t->integer('user_id');$t->timestamp('read_at');});
    $migration=require $root.'/database/migrations/2026_12_23_120000_create_review_studio.php';$migration->up();
    foreach([[9,'super_admin',\App\Support\SuperAdminAccess::EMAIL],[10,'super_admin','other@example.test'],[501,'customer','a@example.test'],[502,'customer','b@example.test'],[601,'clinic_admin','c@example.test'],[602,'clinic_admin','d@example.test']] as [$id,$role,$email])DB::table('users')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'role'=>$role,'email'=>$email]);
    foreach([901,902] as $id)DB::table('clinics')->insert(['id'=>$id,'name'=>'Clinic '.$id,'is_active'=>true,'upload_content'=>json_encode(['services'=>[['id'=>'s'.$id,'name'=>'Service '.$id,'category'=>'Skin']]])]);
    DB::table('clinic_user')->insert([['user_id'=>601,'clinic_id'=>901,'is_active'=>true],['user_id'=>602,'clinic_id'=>902,'is_active'=>true]]);
    Storage::fake('supabase',['url'=>'https://media.example.test']);
    $call=function($user,$method,$args=[],$data=[]) {
        $r=Request::create('/api/v1/check','POST',$data);$r->headers->set('Accept','application/json');$r->setUserResolver(fn()=>User::find($user));
        try{$v=(new ReviewStudioController)->$method($r,...$args);return [$v->getStatusCode(),$v->getData(true)];}
        catch(\Illuminate\Validation\ValidationException $e){return [422,['message'=>'validation']];}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),['message'=>$e->getMessage()]];}
    };
    $payload=['request_key'=>(string)\Illuminate\Support\Str::uuid(),'title'=>'Clinic case','description'=>'Actual case description','service_id'=>'s901','category'=>'Skin','kind'=>'before_after','tags'=>['Skin'],
        'consent'=>false,'version'=>0,'retain'=>[],'roles'=>[],'cover_index'=>0];
    [$code,$result]=$call(601,'save',[901],['payload'=>json_encode($payload)]);$id=$result['data']['post']['id']??0;
    $check('Clinic creates own draft',$code===200&&$id>0&&$result['data']['post']['state']==='draft');
    [$retryCode,$retry]=$call(601,'save',[901],['payload'=>json_encode($payload)]);
    $check('Create retry is idempotent',$retryCode===200&&$retry['data']['post']['id']===$id&&DB::table('clinic_showcases')->count()===1);
    [$code]=$call(602,'save',[901],['payload'=>json_encode($payload)]);$check('Other clinic cannot create or edit', $code===403);
    [$code]=$call(501,'dashboard',[901]);$check('Customer cannot use clinic dashboard',$code===403);
    [$code,$list]=$call(0,'publicIndex');$check('Draft absent from public feed',$code===200&&count($list['data']['posts'])===0);
    [$code]=$call(601,'save',[901,$id],['payload'=>json_encode($payload)]);$check('Stale version rejected',$code===409);
    [$code]=$call(601,'state',[901,$id],['version'=>1,'action'=>'submit']);$check('Missing publication consent rejected',$code===422);
    $media=[['id'=>'before-id','type'=>'image','role'=>'before','url'=>'https://media.example.test/a.png','path'=>'private/a.png'],
        ['id'=>'after-id','type'=>'image','role'=>'after','url'=>'https://media.example.test/b.png','path'=>'private/b.png']];
    DB::table('clinic_showcases')->where('id',$id)->update(['media'=>json_encode($media)]);
    $payload['version']=1;$payload['consent']=true;$payload['retain']=['before-id','after-id'];
    [$code,$saved]=$call(601,'save',[901,$id],['payload'=>json_encode($payload)]);$check('Retained media stays owned and draft version increments',$code===200&&$saved['data']['post']['version']===2);
    $spoof=$payload;$spoof['version']=2;$spoof['retain']=['foreign-file-id'];
    [$code]=$call(601,'save',[901,$id],['payload'=>json_encode($spoof)]);$check('Foreign retained attachment rejected',$code===422);
    $foreign=$payload;$foreign['version']=2;$foreign['service_id']='s902';
    [$code]=$call(601,'save',[901,$id],['payload'=>json_encode($foreign)]);$check('Service from another clinic rejected',$code===422);
    [$code]=$call(601,'state',[901,$id],['version'=>2,'action'=>'submit']);$check('Complete case submitted for approval',$code===200);
    [$code]=$call(601,'moderate',[$id],['version'=>3,'decision'=>'published']);$check('Clinic cannot approve own case',$code===403);
    [$code]=$call(10,'moderate',[$id],['version'=>3,'decision'=>'published']);$check('Non-owner Super Admin cannot approve',$code===403);
    [$code]=$call(9,'moderate',[$id],['version'=>3,'decision'=>'published']);$check('Owner approves current revision',$code===200);
    [$code,$list]=$call(0,'publicIndex');$post=$list['data']['posts'][0]??[];
    $check('Published case includes actual clinic and linked service',$code===200&&($post['clinic_id']??0)===901&&($post['service_id']??'')==='s901');
    $check('Public media omits storage paths',!str_contains(json_encode($post),'private/'));
    [$code,$filtered]=$call(0,'publicIndex',[],['kind'=>'tips']);$check('Content group filter returns matching posts only',$code===200&&count($filtered['data']['posts'])===0);
    DB::table('clinics')->where('id',901)->update(['is_active'=>false]);
    [$code]=$call(0,'publicShow',[$id]);$check('Inactive clinic case inaccessible',$code===404);
    DB::table('clinics')->where('id',901)->update(['is_active'=>true]);
    $payload['version']=4;
    [$code]=$call(601,'save',[901,$id],['payload'=>json_encode($payload)]);
    [$hidden]=$call(0,'publicShow',[$id]);$check('Editing published case removes it until reapproval',$code===200&&$hidden===404);
    [$code]=$call(9,'moderate',[$id],['version'=>4,'decision'=>'published']);$check('Old approval cannot publish modified content',$code===409);
    DB::table('clinic_booking_requests')->insert([['id'=>701,'user_id'=>501,'clinic_id'=>901,'offer_name'=>'Service 901'],['id'=>702,'user_id'=>502,'clinic_id'=>901,'offer_name'=>'Service 901']]);
    foreach([[1,501,701,null],[2,501,702,null],[3,501,701,now()]] as [$rid,$uid,$bid,$hidden])DB::table('reviews')->insert(['id'=>$rid,'user_id'=>$uid,'clinic_id'=>901,'booking_id'=>$bid,'rating'=>4,'comment'=>'Real feedback','is_verified'=>true,'media'=>'[]','moderation_hidden_at'=>$hidden,'created_at'=>now(),'updated_at'=>now()]);
    [$code,$reviews]=$call(601,'reviews',[901]);$check('Review list excludes mismatched and hidden reviews',$code===200&&count($reviews['data']['reviews'])===1);
    [$code]=$call(601,'reply',[901,1],['body'=>'Thank you','version'=>0]);$check('Clinic reply saved',$code===200);
    [$code]=$call(602,'reply',[901,1],['body'=>'Foreign reply','version'=>1]);$check('Foreign clinic cannot reply',$code===403);
    [$code]=$call(601,'reply',[901,1],['body'=>'Stale reply','version'=>0]);$check('Stale reply cannot overwrite',$code===409);
    [$code,$reviews]=$call(0,'publicReviews',[901]);$check('Public feedback contains saved clinic reply',$code===200&&$reviews['data']['reviews'][0]['reply']==='Thank you');
    [$code,$feed]=$call(0,'publicFeedback');$check('Global customer feed includes actual clinic and saved reply',$code===200&&count($feed['data']['reviews'])===1&&$feed['data']['reviews'][0]['clinic_name']==='Clinic 901'&&$feed['data']['reviews'][0]['reply']==='Thank you');
    foreach([701,702] as $booking)DB::table('booking_flow_events')->insert(['booking_id'=>$booking,'kind'=>'visit_completed','event_key'=>'visit_completed_'.$booking,'created_at'=>now(),'updated_at'=>now()]);
    [$code,$invites]=$call(601,'invites',[901]);$check('Invitation status comes from submitted review',$code===200&&$invites['data']['invitations'][1]['status']==='reviewed'&&$invites['data']['invitations'][0]['status']==='awaiting_review');
    $call(601,'invite',[901,702]);$call(601,'invite',[901,702]);$check('Repeated invitation checks do not spam events',DB::table('booking_flow_events')->count()===2);
    [$code]=$call(601,'invite',[901,701]);$check('Already reviewed visit not invited again',$code===409);
    $check('Isolated connection retained',DB::getDefaultConnection()==='studio_test');
} catch(\Throwable $e) { $fail++; $report['error']=get_class($e).': '.$e->getMessage(); }
$report['passed']=$fail===0; echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;exit($fail===0?0:1);

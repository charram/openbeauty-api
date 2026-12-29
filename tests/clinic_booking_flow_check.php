<?php
// Isolated integration checks against installed controllers. No production connection.
$report=['mode'=>'SQLite :memory:','checks'=>[],'failures'=>[],'production_data_changed'=>false];
if(!extension_loaded('pdo_sqlite')){echo json_encode(['result'=>'SQLITE_EXTENSION_REQUIRED']);exit(2);}
$root=$argv[1]??dirname(__DIR__);require $root.'/vendor/autoload.php';
use App\Models\User;use App\Models\Clinic;use App\Http\Controllers\Api\V1\ClinicBookingController;
use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Schema;use Illuminate\Database\Schema\Blueprint;use Illuminate\Http\Request;
$check=function($name,$pass)use(&$report){$report['checks'][]=['check'=>$name,'pass'=>(bool)$pass];if(!$pass){$report['failures'][]=$name;}};
$call=function($user,$method,$body=[],?int $clinic=null,?int $id=null){
 $r=Request::create('/isolated-booking','POST',$body);$r->setUserResolver(fn()=>$user);
 try{$c=app(ClinicBookingController::class);$response=match($method){'store'=>$c->store($r),'mine'=>$c->mine($r),'clinic'=>$c->clinic($r,Clinic::findOrFail($clinic)),'decide'=>$c->decide($r,Clinic::findOrFail($clinic),$id)};return [$response->getStatusCode(),$response->getData(true)];}
 catch(\Illuminate\Validation\ValidationException $e){return [422,[]];}
 catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),[]];}
};
try{
 $app=require $root.'/bootstrap/app.php';
 $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,function($app){$app['config']->set('database.default','booking_test');$app['config']->set('database.connections',['booking_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true]]);$app['config']->set('cache.default','array');$app['config']->set('session.driver','array');$app['config']->set('queue.default','sync');});
 $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
 if(DB::getDefaultConnection()!=='booking_test'||config('database.connections.booking_test.database')!==':memory:'){throw new RuntimeException('isolation');}
 \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-06 09:00','Asia/Bangkok'));\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-06 09:00','Asia/Bangkok'));
 // Match the booking controller's exact HTTP methods and paths. Finance endpoints
 // also contain /bookings, so a substring count cannot verify these four routes.
 $expectedRoutes=[
  'GET api/v1/bookings'=>ClinicBookingController::class.'@mine',
  'POST api/v1/bookings'=>ClinicBookingController::class.'@store',
  'GET api/v1/admin/clinics/{clinic}/bookings'=>ClinicBookingController::class.'@clinic',
  'POST api/v1/admin/clinics/{clinic}/bookings'=>ClinicBookingController::class.'@createForClinic',
  'PATCH api/v1/admin/clinics/{clinic}/bookings/{booking}'=>ClinicBookingController::class.'@decide',
 ];
 $actualRoutes=[];$protected=true;$duplicates=false;
 foreach($app['router']->getRoutes() as $route){
  $action=$route->getActionName();
  if(!str_starts_with($action,ClinicBookingController::class.'@'))continue;
  $protected=$protected&&in_array('auth:sanctum',$route->gatherMiddleware(),true);
  foreach($route->methods() as $method){
   if($method==='HEAD')continue;
   $key=$method.' '.$route->uri();
   if(isset($actualRoutes[$key]))$duplicates=true;
   $actualRoutes[$key]=$action;
  }
 }
 ksort($expectedRoutes);ksort($actualRoutes);
 $check('All five booking routes require Sanctum',!$duplicates&&$protected&&$actualRoutes===$expectedRoutes);

 Schema::create('users',function(Blueprint $t){$t->id();$t->string('name');$t->string('role');$t->string('phone')->nullable();});
 Schema::create('clinics',function(Blueprint $t){$t->id();$t->string('name');$t->boolean('is_active');$t->text('upload_content');$t->time('open_time')->nullable();$t->time('close_time')->nullable();});
 Schema::create('clinic_user',function(Blueprint $t){$t->id();$t->integer('user_id');$t->integer('clinic_id');$t->boolean('is_active');$t->timestamps();});
 (require $root.'/database/migrations/2026_12_06_000001_create_clinic_booking_requests_table.php')->up();
 foreach([[501,'customer'],[502,'customer'],[601,'clinic_admin'],[602,'clinic_admin']] as [$id,$role]){DB::table('users')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'role'=>$role,'phone'=>null]);}
 foreach([901,902] as $id){DB::table('clinics')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'is_active'=>true,'open_time'=>'10:00:00','close_time'=>'18:00:00','upload_content'=>json_encode(['services'=>[['id'=>'service-'.$id,'name'=>'Actual service '.$id,'price'=>990,'duration'=>30]],'presentation'=>['promotions'=>[['id'=>'promo-'.$id,'name'=>'Actual promo','price'=>699,'active'=>true,'end_date'=>'2026-12-31','service_ids'=>['service-'.$id]]]]])]);}
 DB::table('clinic_user')->insert([['user_id'=>601,'clinic_id'=>901,'is_active'=>true],['user_id'=>601,'clinic_id'=>902,'is_active'=>false],['user_id'=>602,'clinic_id'=>902,'is_active'=>true]]);
 $a=User::findOrFail(501);$b=User::findOrFail(502);$admin=User::findOrFail(601);$foreign=User::findOrFail(602);
 $body=['clinic_id'=>901,'offer_kind'=>'services','offer_id'=>'service-901','request_key'=>'first','appointment_date'=>'2026-12-07','appointment_time'=>'10:00','quoted_price'=>1,'status'=>'confirmed','user_id'=>502];
 [$code,$r]=$call($a,'store',$body);$id=$r['data']['id']??0;
 $check('Customer request saved pending using server price and identity',$code===201&&$r['data']['status']==='pending'&&(float)$r['data']['quoted_price']===990.0&&$r['data']['user_id']===501);
 [$code,$retry]=$call($a,'store',$body);$check('Retry does not duplicate request',$code===201&&($retry['data']['id']??null)===$id&&DB::table('clinic_booking_requests')->count()===1);
 [$code,$retry]=$call($a,'store',array_replace($body,['request_key'=>'second-key']));$check('Same visit with new key is deduplicated',($retry['data']['id']??null)===$id);
 [$code]=$call($a,'store',array_replace($body,['appointment_time'=>'11:00']));$check('Reusing key for different booking is rejected',$code===409);
 [$code,$r2]=$call($b,'store',array_replace($body,['request_key'=>'other-customer','appointment_time'=>'10:15']));$id2=$r2['data']['id']??0;
 $check('Other customer can request time pending approval',$code===201);
 [$code]=$call($admin,'store',array_replace($body,['request_key'=>'admin']));$check('Clinic admin cannot create customer request',$code===403);
 [$code]=$call($a,'store',array_replace($body,['request_key'=>'foreign-offer','offer_id'=>'service-902']));$check('Offer must belong to selected clinic',$code===422);
 [$code]=$call($a,'store',array_replace($body,['request_key'=>'past','appointment_date'=>'2020-01-01']));$check('Past date rejected',$code===422);
 [$code]=$call($a,'store',array_replace($body,['request_key'=>'closed','appointment_time'=>'09:00']));$check('Configured opening hours enforced',$code===422);
 [$code]=$call($foreign,'clinic',[],901);$check('Foreign admin cannot list requests',$code===403);
 [$code]=$call($admin,'clinic',[],902);$check('Inactive membership cannot list requests',$code===403);
 [$code]=$call($a,'clinic',[],901);$check('Customer cannot list clinic requests',$code===403);
 [$code]=$call($foreign,'decide',['status'=>'confirmed','version'=>0],901,$id);$check('Foreign admin cannot decide',$code===403);
 [$otherCode,$other]=$call($a,'store',array_replace($body,['clinic_id'=>902,'offer_id'=>'service-902','request_key'=>'other-clinic']));
 [$code]=$call($admin,'decide',['status'=>'confirmed','version'=>0],901,$other['data']['id']);$check('Booking ID cannot bypass URL clinic ownership',$otherCode===201&&$code===404);
 [$code]=$call($admin,'decide',['status'=>'confirmed','version'=>0],902,$other['data']['id']);$check('Inactive membership cannot decide',$code===403);
 [$code,$mine]=$call($a,'mine');$check('Customer list contains only own requests',count($mine['data']['data']??[])===2&&collect($mine['data']['data']??[])->every(fn($row)=>$row['user_id']===501));
 [$code,$clinic]=$call($admin,'clinic',[],901);$check('Own admin sees actual customer requests',$code===200&&count($clinic['data']['data'])===2);
 [$code,$accepted]=$call($admin,'decide',['status'=>'confirmed','version'=>0],901,$id);$check('Own admin confirms pending request',$code===200&&$accepted['data']['status']==='confirmed'&&$accepted['data']['version']===1);
 [$code]=$call($admin,'decide',['status'=>'confirmed','version'=>0],901,$id);$check('Repeated confirmation is idempotent',$code===200);
 [$code]=$call($admin,'decide',['status'=>'confirmed','version'=>0],901,$id2);$check('Overlapping confirmed appointment rejected',$code===409);
 [$code,$rejected]=$call($admin,'decide',['status'=>'rejected','version'=>0,'decision_note'=>'Choose another time'],901,$id2);$check('Own admin can decline with reply',$code===200&&$rejected['data']['status']==='rejected');
 [$code]=$call($admin,'decide',['status'=>'rejected','version'=>0],901,$id);$check('Confirmed request cannot be overwritten by stale decision',$code===409);
 DB::table('clinic_user')->where('user_id',601)->where('clinic_id',901)->update(['is_active'=>false]);
 [$code]=$call($admin,'clinic',[],901);$check('Revoked membership immediately loses request access',$code===403);
 $promoBody=array_replace($body,[
    'offer_kind'=>'promotions',
    'offer_id'=>'promo-901',
    'request_key'=>'active-promo-test',
    'appointment_date'=>'2026-12-30',
    'appointment_time'=>'11:00'
 ]);

 [$code,$promo]=$call($a,'store',$promoBody);
 $check('Active promotion can be booked',$code===201);

 [$code]=$call($a,'store',array_replace($promoBody,[
    'request_key'=>'after-expiry-date',
    'appointment_date'=>'2027-01-02'
 ]));
 $check('Appointment after promotion end date rejected',$code===422);

 \Carbon\Carbon::setTestNow(
    \Carbon\Carbon::parse('2027-01-01 09:00','Asia/Bangkok')
 );
 \Carbon\CarbonImmutable::setTestNow(
    \Carbon\CarbonImmutable::parse('2027-01-01 09:00','Asia/Bangkok')
 );

 $before=DB::table('clinic_booking_requests')->count();

 [$code]=$call($a,'store',array_replace($promoBody,[
    'request_key'=>'expired-promo-test',
    'appointment_date'=>'2027-01-02'
 ]));

 $check('Expired promotion rejected',
    $code===422 &&
    DB::table('clinic_booking_requests')->count()===$before
 );

 $report['result']=$report['failures']?'FAIL':'PASS';DB::disconnect('booking_test');
}catch(\Throwable $e){$report['result']='TEST_STOPPED';$report['error_class']=get_class($e);$report['message']='Isolated test stopped; no production connection is configured.';}
echo json_encode($report,JSON_PRETTY_PRINT).PHP_EOL;exit($report['result']==='PASS'?0:1);

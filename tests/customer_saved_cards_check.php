<?php
use App\Models\User;use App\Models\Clinic;
use App\Http\Controllers\Api\V1\ClinicBookingController;
use App\Http\Controllers\Api\V1\BookingFlowController;
use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;use Illuminate\Http\Request;
$report=['mode'=>'SQLite :memory: isolated agreement/payment/documents','checks'=>[],'failures'=>[],'production_data_changed'=>false];
$check=function($name,$ok)use(&$report){$report['checks'][]=['check'=>$name,'pass'=>(bool)$ok];if(!$ok)$report['failures'][]=$name;};
try {
    if(!extension_loaded('pdo_sqlite'))throw new RuntimeException('pdo_sqlite required');
    $root=dirname(__DIR__);
    foreach(['APP_CONFIG_CACHE','APP_ROUTES_CACHE'] as $key){$path=sys_get_temp_dir().'/booking_flow_'.bin2hex(random_bytes(10)).'.php';putenv($key.'='.$path);$_ENV[$key]=$path;$_SERVER[$key]=$path;}
    require $root.'/vendor/autoload.php';$app=require $root.'/bootstrap/app.php';
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,function($app){
        $app['config']->set('booking_fee.enabled',false);$app['config']->set('database.default','flow_test');$app['config']->set('database.connections',['flow_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true]]);
        $app['config']->set('cache.default','array');$app['config']->set('session.driver','array');$app['config']->set('queue.default','sync');$app['config']->set('logging.default','stderr');
    });$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if(DB::getDefaultConnection()!=='flow_test'||config('database.connections.flow_test.database')!==':memory:')throw new RuntimeException('isolation');
    \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-12 09:00','Asia/Bangkok'));
    \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-12 09:00','Asia/Bangkok'));
    Schema::create('users',function(Blueprint $t){$t->id();$t->string('name');$t->string('role');$t->string('email');$t->string('phone')->nullable();});
    Schema::create('clinics',function(Blueprint $t){$t->id();$t->string('name');$t->boolean('is_active');$t->text('upload_content');$t->time('open_time')->nullable();$t->time('close_time')->nullable();});
    Schema::create('clinic_user',function(Blueprint $t){$t->id();$t->integer('user_id');$t->integer('clinic_id');$t->boolean('is_active');$t->timestamps();});
    foreach([[9,'super_admin',\App\Support\SuperAdminAccess::EMAIL],[10,'super_admin','foreign@example.test'],[501,'customer','a@example.test'],[502,'customer','b@example.test'],[601,'clinic_admin','c@example.test'],[602,'clinic_admin','d@example.test']] as [$id,$role,$email])DB::table('users')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'role'=>$role,'email'=>$email]);
    foreach([901,902] as $id)DB::table('clinics')->insert(['id'=>$id,'name'=>'Clinic '.$id,'is_active'=>true,'open_time'=>'09:00','close_time'=>'18:00','upload_content'=>json_encode(['services'=>[['id'=>'s'.$id,'name'=>'Service '.$id,'price'=>990,'duration'=>30]]])]);
    DB::table('clinic_user')->insert([['user_id'=>601,'clinic_id'=>901,'is_active'=>true],['user_id'=>602,'clinic_id'=>902,'is_active'=>true]]);
    foreach(['2026_12_06_000001_create_clinic_booking_requests_table.php','2026_12_09_210000_create_finance_order_foundation.php','2026_12_12_070000_create_booking_agreements_and_events.php'] as $m)(require $root.'/database/migrations/'.$m)->up();
    $call=function($actor,$method,$args=[],$body=[])use($app){
        $r=Request::create('/synthetic','POST',$body);$r->setUserResolver(fn()=>$actor?User::find($actor):null);
        try{$controller=in_array($method,['store','decide'],true)?app(ClinicBookingController::class):app(BookingFlowController::class);
            $result=$controller->$method($r,...$args);return [$result->getStatusCode(),$result->getData(true)];
        }catch(\Illuminate\Validation\ValidationException $e){return [422,['errors'=>$e->errors()]];}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),['message'=>$e->getMessage()]];}
    };
    $routes=0;$auth=true;foreach($app['router']->getRoutes() as $route){if(str_contains($route->uri(),'booking-flow')){$routes++;$auth=$auth&&in_array('auth:sanctum',$route->gatherMiddleware(),true);}}
    $check('All workflow endpoints require Sanctum',$routes>=15&&$auth);
    $body=['clinic_id'=>901,'offer_kind'=>'services','offer_id'=>'s901','request_key'=>'flow-one','appointment_date'=>'2026-12-13','appointment_time'=>'11:00'];
    (require $root.'/database/migrations/2026_12_18_060000_create_platform_activity_events.php')->up();
    $control = function (int $id, bool $paused, int $version) {
        $request = Request::create('/synthetic', 'POST', ['paused' => $paused, 'version' => $version]);
        $request->setUserResolver(fn () => User::find($id));
        try {
            return app(\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class)
                ->updateBookingControl($request)->getStatusCode();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return $e->getStatusCode();
        }
    };
    $check('Booking setting requires the designated owner', $control(601, true, 0) === 403);
    $check('Owner can pause new appointments', $control(9, true, 0) === 200);
    [$blocked] = $call(501, 'store', [], $body);
    $check('New booking is blocked while paused', $blocked === 503 && DB::table('clinic_booking_requests')->count() === 0);
    $check('Stale setting write is rejected', $control(9, false, 0) === 409);
    $check('Owner can resume new appointments', $control(9, false, 1) === 200);
    $check('Setting changes are logged', DB::table('platform_activity_events')->count() === 2);
    [$code,$response]=$call(501,'store',[],$body);$booking=$response['data']['id']??0;
    $check('Initial booking stores request and atomic notification',$code===201&&DB::table('booking_flow_events')->where('kind','booking_requested')->count()===1&&DB::table('booking_flow_requests')->count()===1);
    $call(501,'store',[],$body);$check('Retry does not duplicate booking notification',DB::table('clinic_booking_requests')->count()===1&&DB::table('booking_flow_events')->count()===1);
    [$code]=$call(601,'decide',[Clinic::find(901),$booking],['status'=>'confirmed','version'=>0]);$check('Old confirm endpoint cannot bypass customer agreement',$code===409);
    [$code]=$call(502,'show',[$booking]);$check('Other customer cannot read agreement',$code===404);
    [$code]=$call(602,'clinicShow',[901,$booking]);$check('Foreign clinic cannot read agreement',$code===403);
    [$code]=$call(10,'ownerShow',[$booking]);$check('Foreign SuperAdmin cannot read agreement',$code===403);
    $proposal=['booking_version'=>0,'agreement_revision'=>0,'details'=>'Saved treatment details','sessions'=>1,'location'=>'Clinic location supplied by clinic','total'=>'990.00','appointment_date'=>'2026-12-13','appointment_time'=>'11:00','duration_minutes'=>30,'expires_at'=>'2026-12-12T18:00:00+07:00','reschedule_terms'=>'Contact clinic first','cancellation_terms'=>'Before confirmation','refund_terms'=>'Review according to agreement','additional_cost_terms'=>'No additional cost without consent'];
    [$code]=$call(501,'propose',[901,$booking],$proposal);$check('Customer cannot impersonate clinic proposal',$code===403);
    [$code]=$call(601,'propose',[901,$booking],$proposal+['payment_status'=>'paid']);$check('Proposal cannot inject paid state',$code===422);
    [$code,$result]=$call(601,'propose',[901,$booking],$proposal);$agreement=$result['data']['agreement']??[];
    $check('Clinic proposal waits for explicit customer acceptance',$code===201&&($agreement['status']??null)==='awaiting_customer'&&DB::table('finance_orders')->count()===0);
    $decision=['revision'=>$agreement['revision']??0,'terms_hash'=>$agreement['terms_hash']??'','decision'=>'accept'];
    [$code]=$call(502,'respond',[$booking],$decision);$check('Foreign customer cannot accept quote',$code===404);
    [$code]=$call(501,'respond',[$booking],$decision+['total'=>1]);$check('Customer cannot alter price while accepting',$code===422);
    [$code,$result]=$call(501,'respond',[$booking],$decision);$order=$result['data']['payment']['order']??[];
    $check('Acceptance atomically confirms and creates saved-price unpaid order',$code===200&&($result['data']['booking']['status']??null)==='confirmed'&&($result['data']['payment']['payment']['status']??null)==='unpaid'&&DB::table('finance_orders')->count()===1&&DB::table('finance_orders')->value('amount_satang')==99000);
    $call(501,'respond',[$booking],$decision);$check('Repeated acceptance creates one order and one event',DB::table('finance_orders')->count()===1&&DB::table('booking_flow_events')->where('kind','terms_accepted')->count()===1);
    $check('No fabricated commission or receipt',DB::table('finance_orders')->value('commission_satang')===null&&DB::table('finance_payment_receipts')->count()===0);
    [$code,$docs]=$call(501,'customerDocuments',[$booking]);$check('Unpaid booking has voucher but no receipt',$code===200&&$docs['data']['voucher']!==null&&$docs['data']['receipt']===null&&$docs['data']['voucher']['bank_credit_verified']===false);
    // An updated price requires a new customer decision and cannot charge against the old agreement.
    $current=DB::table('clinic_booking_requests')->where('id',$booking)->first();
    [$code,$next]=$call(601,'propose',[901,$booking],array_replace($proposal,['booking_version'=>$current->version,'agreement_revision'=>1,'total'=>'1200.00']));
    $check('Price change supersedes agreement and returns to awaiting customer',$code===201&&$next['data']['agreement']['revision']===2&&$next['data']['agreement']['status']==='awaiting_customer');
    [$code]=$call(501,'respond',[$booking],$decision);$check('Stale accepted version is rejected',$code===409);
    $newDecision=['revision'=>2,'terms_hash'=>$next['data']['agreement']['terms_hash'],'decision'=>'accept'];
    [$code,$accepted]=$call(501,'respond',[$booking],$newDecision);
    $check('Re-agreement updates same order using new saved quote',$code===200&&DB::table('finance_orders')->count()===1&&DB::table('finance_orders')->value('amount_satang')==120000);
    // Competing customer cannot reserve the same confirmed slot.
    [$code,$other]=$call(502,'store',[],array_replace($body,['request_key'=>'flow-other']));$second=$other['data']['id'];
    [$code,$otherOffer]=$call(601,'propose',[901,$second],$proposal);
    [$code]=$call(502,'respond',[$second],['revision'=>1,'terms_hash'=>$otherOffer['data']['agreement']['terms_hash'],'decision'=>'accept']);
    $check('Slot overlap is checked at final agreement',$code===409&&DB::table('clinic_booking_requests')->where('id',$second)->value('status')==='pending');
    [$code,$events]=$call(601,'clinicEvents',[901]);$event=$events['data']['events'][0]['event_key']??'';
    $check('Clinic notification includes actual booking and quote',$code===200&&count($events['data']['events'])>0&&$events['data']['push_delivered']===false);
    [$code]=$call(601,'clinicRead',[901,$event]);$check('Read marker persists without changing payment',$code===200&&DB::table('booking_flow_reads')->count()===1&&DB::table('finance_orders')->value('payment_status')==='unpaid');
    [$code]=$call(602,'clinicRead',[902,$event]);$check('Foreign clinic cannot mark another clinic event read',$code===404);
    DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>false]);[$code]=$call(601,'clinicEvents',[901]);$check('Revoked clinic membership loses inbox access',$code===403);DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>true]);
    // A bare paid flag never issues a receipt.
    DB::table('finance_orders')->update(['payment_status'=>'paid']);[$code,$docs]=$call(501,'customerDocuments',[$booking]);
    $check('Raw paid flag without verified bank credit cannot issue receipt',$code===200&&$docs['data']['receipt']===null);
    DB::table('finance_orders')->update(['payment_status'=>'unpaid']);
    (require $root.'/database/migrations/2026_12_10_080000_create_finance_transfer_evidence.php')->up();
    config(['app.key'=>'base64:'.base64_encode(random_bytes(32))]);
    $manual=function($actor,$method,$args=[],$body=[]){
        $r=Request::create('/synthetic','POST',$body);$r->setUserResolver(fn()=>User::find($actor));
        try{$result=app(\App\Http\Controllers\Api\V1\ManualTransferController::class)->$method($r,...$args);return [$result->getStatusCode(),$result->getData(true)];}
        catch(\Illuminate\Validation\ValidationException $e){return [422,['errors'=>$e->errors()]];}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),['message'=>$e->getMessage()]];}
    };
    [$code]=$manual(501,'instructions');$check('Unconfigured company account prevents collecting payment',$code===503);
    [$code]=$call(9,'issuer',[],['version'=>0,'legal_name'=>'Synthetic issuer','address'=>'Synthetic address','manual_payment_enabled'=>true,'bank_account_name'=>'Synthetic Company','bank_account_number'=>'1234567890']);$check('Only designated owner configures real receipt issuer and receiving account',$code===200);
    [$code,$public]=$call(501,'show',[$booking]);$check('Customer cannot read private bank configuration from agreement',$code===200&&!isset($public['data']['documents']['issuer_profile'])&&$public['data']['payment']['actions']['manual_evidence_submission_available']===true);
    foreach([null,501,601,10] as $outsider){[$code]=$call($outsider,'issuerShow');$check('Shared finance profile denies non-owner access',$code===($outsider===null?401:403));}
    [$code,$central]=$call(9,'issuerShow');
    [$code2,$instructions]=$manual(501,'instructions');
    $check('Company tab and customer payment use the same saved account',$code===200&&$code2===200&&$central['data']['profile']['bank_account_number']===$instructions['data']['recipient']['account_number']&&$central['data']['manual_transfer_enabled']===true&&$central['data']['bank_api_connected']===false);
    $check('Reading shared account does not change payment',DB::table('finance_orders')->value('payment_status')==='unpaid');
    $oid=DB::table('finance_orders')->value('id');$version=DB::table('finance_orders')->value('version');
    $upload=['version'=>$version,'image_base64'=>'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGO8c+cOAwMDEwMDAwMDAwAfGgKYD0CQvAAAAABJRU5ErkJggg=='];
    [$code]=$manual(502,'submit',[$oid],$upload);$check('Foreign customer cannot attach evidence',$code===404);
    [$code,$proof]=$manual(501,'submit',[$oid],$upload);$proofId=$proof['data']['evidence']['id']??0;
    $check('Agreed price accepts evidence without inventing commission and remains pending',$code===201&&DB::table('finance_orders')->value('payment_status')==='pending'&&DB::table('finance_orders')->value('commission_satang')===null&&DB::table('finance_payment_receipts')->count()===0);
    [$code,$pending]=$call(601,'clinicShow',[901,$booking]);$check('Clinic sees pending review before bank verification',$code===200&&$pending['data']['payment']['payment']['status']==='pending');
    $approve=['decision'=>'approve','version'=>0,'order_version'=>DB::table('finance_orders')->value('version'),'note'=>'Synthetic bank statement verification','amount_satang'=>120000,'bank_reference'=>'SYNTHETIC1200','credited_at'=>'2026-12-12T08:30:00+07:00','account_last4'=>'7890','bank_credit_checked'=>'I_VERIFIED_BANK_CREDIT'];
    [$code]=$manual(601,'decide',[$proofId],$approve);$check('Clinic cannot verify company bank credit',$code===403);
    [$code]=$manual(9,'decide',[$proofId],array_replace($approve,['amount_satang'=>1]));$check('Wrong bank credit amount cannot issue receipt',$code===422&&DB::table('finance_payment_receipts')->count()===0);
    [$code,$verified]=$manual(9,'decide',[$proofId],$approve);$check('Verified exact bank credit automatically issues one receipt',$code===200&&$verified['data']['receipt_number']!==null&&$verified['data']['receipt_pending']===false&&DB::table('finance_payment_receipts')->count()===1);
    [$code,$paid]=$call(601,'clinicShow',[901,$booking]);$check('Clinic sees verified paid status and matching amount',$code===200&&$paid['data']['payment']['payment']['status']==='paid_verified'&&$paid['data']['payment']['company_receipt']['amount_satang']===120000);
    [$code,$docs]=$call(501,'customerDocuments',[$booking]);$number=$docs['data']['receipt']['number']??null;
    $call(501,'customerDocuments',[$booking]);$check('Verified receipt has unique immutable order snapshot',$number!==null&&DB::table('finance_payment_receipts')->count()===1&&$docs['data']['receipt']['amount_satang']===120000&&$docs['data']['tax_invoice_issued']===false&&!isset($docs['data']['receipt']['issuer']['bank_account_number']));
    $dashboard=function($actor,$clinic,$query=[]){
        $r=Request::create('/synthetic-finance','GET',$query);$r->setUserResolver(fn()=>$actor?User::find($actor):null);
        try{$result=app(\App\Http\Controllers\Api\V1\ClinicFinanceDashboardController::class)->show($r,$clinic);return [$result->getStatusCode(),$result->getData(true)];}
        catch(\Illuminate\Validation\ValidationException $e){return [422,['errors'=>$e->errors()]];}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),['message'=>$e->getMessage()]];}
    };
    foreach([null,501,9,602] as $outsider){[$code]=$dashboard($outsider,901,['date'=>'2026-12-12']);$check('Finance dashboard rejects missing, wrong-role and foreign-clinic identities',$code===($outsider===null?401:403));}
    [$code,$created]=$call(501,'store',[],array_replace($body,['request_key'=>'dashboard-unpaid','appointment_time'=>'13:00']));$unpaidBooking=$created['data']['id'];
    [$code,$offer]=$call(601,'propose',[901,$unpaidBooking],array_replace($proposal,['appointment_time'=>'13:00']));
    [$code]=$call(501,'respond',[$unpaidBooking],['revision'=>1,'terms_hash'=>$offer['data']['agreement']['terms_hash'],'decision'=>'accept']);
    [$code,$dashboardData]=$dashboard(601,901,['date'=>'2026-12-12']);$data=$dashboardData['data']??[];$sum=$data['summary']??[];
    $check('Dashboard totals all matching actual bookings and separates company bank receipts from clinic payouts',$code===200&&$sum['booking_count']===3&&$sum['verified_received_satang']===120000&&$sum['selected_day_verified_satang']===120000&&$sum['outstanding_amount_satang']===99000&&$sum['clinic_paid_satang']===null&&$sum['expense_satang']===null&&$sum['profit_satang']===null);
    $check('Saved quote and pending agreement are not mislabelled received funds',$sum['quoted_amount_satang']===318000&&$sum['awaiting_agreement_count']===1&&$sum['verified_receipt_count']===1);
    $check('Clinic uses masked shared receiver without full private account',$data['receiver']['account_last4']==='7890'&&$data['receiver']['manual_transfer_enabled']===true&&!array_key_exists('account_number',$data['receiver'])&&!array_key_exists('bank_account_number',$data['receiver']));
    $daily=array_sum(array_column($data['daily_verified_receipts'],'amount_satang'));$byService=array_sum(array_column($data['service_verified_receipts'],'amount_satang'));
    $check('Charts derive from same verified receipt total',$daily===120000&&$byService===120000);
    [$code,$nextDay]=$dashboard(601,901,['date'=>'2026-12-13']);$check('Daily credit uses bank credit date rather than future appointment date',$code===200&&$nextDay['data']['summary']['selected_day_verified_satang']===0&&$nextDay['data']['summary']['verified_received_satang']===120000);
    [$code,$filtered]=$dashboard(601,901,['date'=>'2026-12-12','payment_status'=>'unpaid']);$check('Payment filter scopes both totals and complete result count',$code===200&&$filtered['data']['pagination']['total']===1&&$filtered['data']['summary']['outstanding_amount_satang']===99000&&$filtered['data']['summary']['verified_received_satang']===0);
    [$code,$empty]=$dashboard(601,901,['date'=>'2027-01-01']);$check('Empty month returns real zero without invented receipt rows',$code===200&&$empty['data']['records']===[]&&$empty['data']['summary']['verified_received_satang']===0);
    [$code,$empty]=$dashboard(601,901,['date'=>'2026-12-12','q'=>'no matching synthetic service']);$check('Search applies globally to totals and records',$code===200&&$empty['data']['pagination']['total']===0&&$empty['data']['summary']['verified_received_satang']===0);
    [$code]=$dashboard(601,901,['date'=>'2026-12-12','user_id'=>502]);$check('Dashboard rejects client scope injection',$code===422);
    [$code]=$dashboard(601,901,['date'=>'2026-12-12','page'=>0]);$check('Dashboard validates pagination',$code===422);
    DB::table('finance_orders')->where('booking_id',$unpaidBooking)->update(['payment_status'=>'paid']);
    [$code,$unverified]=$dashboard(601,901,['date'=>'2026-12-12']);$check('Bare paid flag never increases cash chart or total',$code===200&&$unverified['data']['summary']['verified_received_satang']===120000&&$unverified['data']['summary']['needs_review_count']===1);
    DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>false]);[$code]=$dashboard(601,901,['date'=>'2026-12-12']);$check('Revoked membership immediately denies dashboard',$code===403);DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>true]);
    for($i=0;$i<25;$i++)DB::table('clinic_booking_requests')->insert(['user_id'=>502,'clinic_id'=>902,'request_key'=>'finance-page-'.$i,'offer_kind'=>'services','offer_id'=>'s902','offer_name'=>'Second clinic service','quoted_price'=>'100.00','duration_minutes'=>30,'appointment_date'=>'2026-12-14','appointment_time'=>sprintf('10:%02d:00',$i),'status'=>'pending','version'=>0,'created_at'=>now(),'updated_at'=>now()]);
    [$code,$pageOne]=$dashboard(602,902,['date'=>'2026-12-12']);[$code2,$pageTwo]=$dashboard(602,902,['date'=>'2026-12-12','page'=>2]);
    $check('Pagination retains whole-filter totals and never leaks another clinic',$code===200&&$code2===200&&count($pageOne['data']['records'])===20&&count($pageTwo['data']['records'])===5&&$pageOne['data']['summary']['quoted_amount_satang']===250000&&$pageTwo['data']['summary']===$pageOne['data']['summary']&&$pageOne['data']['summary']['verified_received_satang']===0);
    $route=$app['router']->getRoutes()->match(Request::create('/api/v1/admin/clinics/901/finance/dashboard','GET'));
    $check('Finance dashboard HTTP route requires Sanctum',in_array('auth:sanctum',$route->gatherMiddleware(),true)&&str_ends_with($route->getActionName(),'ClinicFinanceDashboardController@show'));
    $call(9,'issuer',[],['version'=>1,'legal_name'=>'Updated issuer','address'=>'Updated address']);[$code,$docs]=$call(501,'customerDocuments',[$booking]);
    $check('Issuer changes never rewrite issued receipt',$docs['data']['receipt']['issuer']['legal_name']==='Synthetic issuer'&&$docs['data']['receipt']['number']===$number);
    [$code,$central]=$call(9,'issuerShow');
    $check('Company profile shows latest version while issued receipt stays immutable',$code===200&&$central['data']['issuer_version']===2&&$central['data']['profile']['legal_name']==='Updated issuer'&&$docs['data']['receipt']['issuer']['legal_name']==='Synthetic issuer');
    [$code]=$manual(501,'instructions');$check('Disabling central bank profile stops new transfers consistently',$code===503&&$central['data']['manual_transfer_enabled']===false);
    [$code]=$call(501,'issuer',[],['version'=>2,'legal_name'=>'Impersonation','address'=>'x']);$check('Customer cannot change receipt issuer',$code===403);
    $bank=function($actor,$method,$clinic,$body=[]){
        $r=Request::create('/synthetic-clinic-bank',$method==='save'?'POST':'GET',$body);$r->setUserResolver(fn()=>$actor?User::find($actor):null);
        try{$result=app(\App\Http\Controllers\Api\V1\ClinicPayoutAccountController::class)->$method($r,$clinic);return [$result->getStatusCode(),$result->getData(true)];}
        catch(\Illuminate\Validation\ValidationException $e){return [422,['errors'=>$e->errors()]];}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),['message'=>$e->getMessage()]];}
    };
    [$code]=$bank(601,'show',901);$check('Clinic account requires explicit additive schema rather than fake defaults',$code===503);
    (require $root.'/database/migrations/2026_12_12_230000_create_clinic_payout_accounts.php')->up();
    foreach([null,501,602,9,10] as $outsider){[$code]=$bank($outsider,'show',901);$check('Full clinic account denies missing, wrong-role and foreign-clinic access',$code===($outsider===null?401:403));}
    [$code,$missing]=$bank(601,'show',901);$check('No saved clinic bank reports unconfigured and no account number',$code===200&&$missing['data']['configured']===false&&$missing['data']['profile']===null&&$missing['data']['version']===0);
    $companyBefore=DB::table('finance_receipt_issuers')->orderByDesc('version')->value('profile');$paymentBefore=DB::table('finance_orders')->orderBy('id')->get()->toJson();
    $profile=['version'=>0,'bank_name'=>'Synthetic Bank','account_name'=>'Synthetic Clinic 901','account_number'=>'1234567890','branch'=>'Synthetic Branch'];
    [$code]=$bank(602,'save',901,$profile);$check('Clinic cannot save another clinic beneficiary',$code===403&&DB::table('clinic_payout_accounts')->count()===0);
    [$code]=$bank(601,'save',901,$profile+['payout_connected'=>true]);$check('Clinic cannot inject payout activation or money state',$code===422&&DB::table('clinic_payout_accounts')->count()===0);
    [$code]=$bank(601,'save',901,array_replace($profile,['account_number'=>'not an account']));$check('Invalid account number is rejected before saving',$code===422);
    [$code,$saved]=$bank(601,'save',901,$profile);$row=DB::table('clinic_payout_accounts')->first();
    $check('Own active clinic saves a versioned beneficiary without claiming bank verification',$code===200&&$saved['data']['version']===1&&$saved['data']['profile']['account_number']==='1234567890'&&$saved['data']['bank_verification_status']==='not_verified'&&$saved['data']['payout_connected']===false&&$saved['data']['financial_records_changed']===false);
    $decrypted=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->encrypted_profile),true);
    $check('Bank profile is encrypted at rest with actor and last-four audit',$row->encrypted_profile!==json_encode($decrypted)&&(int)$row->updated_by===601&&$row->account_last4==='7890'&&$decrypted['account_number']==='1234567890');
    [$code]=$bank(601,'save',901,$profile);$check('Stale beneficiary version cannot overwrite current account',$code===409&&DB::table('clinic_payout_accounts')->count()===1);
    [$code,$saved]=$bank(601,'save',901,array_replace($profile,['version'=>1,'account_number'=>'0987654321']));
    $check('Bank changes preserve prior encrypted version and increment current version',$code===200&&$saved['data']['version']===2&&DB::table('clinic_payout_accounts')->count()===2&&json_decode(\Illuminate\Support\Facades\Crypt::decryptString(DB::table('clinic_payout_accounts')->where('version',1)->value('encrypted_profile')),true)['account_number']==='1234567890');
    [$code,$ownerBank]=$bank(9,'ownerShow',901);$check('Designated owner can inspect actual clinic beneficiary',$code===200&&$ownerBank['data']['profile']['account_number']==='0987654321');
    foreach([501,601,10] as $outsider){[$code]=$bank($outsider,'ownerShow',901);$check('Clinic beneficiary owner endpoint requires designated owner',$code===403);}
    [$code,$otherBank]=$bank(602,'show',902);$check('Another clinic remains unconfigured after first clinic saves',$code===200&&$otherBank['data']['configured']===false);
    [$code,$reportBank]=$dashboard(601,901,['date'=>'2026-12-12']);$accountSummary=$reportBank['data']['clinic_payout_account'];
    $check('Clinic dashboard reuses masked beneficiary and never claims payouts',$code===200&&$accountSummary['account_last4']==='4321'&&!array_key_exists('account_number',$accountSummary)&&$reportBank['data']['summary']['clinic_paid_satang']===null);
    DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>false]);[$code]=$bank(601,'show',901);[$code2]=$bank(601,'save',901,array_replace($profile,['version'=>2]));$check('Revoked clinic member cannot read or change beneficiary',$code===403&&$code2===403);DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>true]);
    $check('Clinic account setup never changes company receiver or payment records',DB::table('finance_receipt_issuers')->orderByDesc('version')->value('profile')===$companyBefore&&DB::table('finance_orders')->orderBy('id')->get()->toJson()===$paymentBefore);
    $bankRoutes=0;$bankAuth=true;foreach($app['router']->getRoutes() as $route){if(str_ends_with($route->uri(),'finance/payout-account')){$bankRoutes++;$bankAuth=$bankAuth&&in_array('auth:sanctum',$route->gatherMiddleware(),true);}}$check('All clinic beneficiary read/write and owner routes require Sanctum',$bankRoutes===3&&$bankAuth);
    (require $root.'/database/migrations/2026_12_13_010000_create_manual_clinic_payouts.php')->up();
    $payoutCall=function($actor,$method,$args=[],$body=[]){
        $r=Request::create('/synthetic-manual-payout','POST',$body);$r->setUserResolver(fn()=>$actor?User::find($actor):null);
        try{$res=app(\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class)->$method($r,...$args);return [$res->getStatusCode(),$res->getData(true)];}
        catch(\Illuminate\Validation\ValidationException $e){return [422,['errors'=>$e->errors()]];}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),['message'=>$e->getMessage()]];}
    };
    foreach([null,501,601,10] as $outsider){[$code]=$payoutCall($outsider,'ownerShow',[$oid]);$check('Manual payouts require designated owner',$code===($outsider===null?401:403));}
    [$code,$instruction]=$payoutCall(9,'ownerShow',[$oid]);
    $check('Manual instruction binds verified receipt and current clinic account',$code===200&&$instruction['data']['eligible']===true&&$instruction['data']['verified_received_satang']===120000&&$instruction['data']['bank']['version']===2&&$instruction['data']['bank']['profile']['account_number']==='0987654321'&&$instruction['data']['bank_transfer_initiated']===false);
    $paymentBefore=DB::table('finance_orders')->orderBy('id')->get()->toJson();$receiptBefore=DB::table('finance_payment_receipts')->get()->toJson();
    $payoutBody=['order_version'=>$instruction['data']['order_version'],'account_version'=>2,'amount'=>'1000.00','deduction_note'=>'Explicit synthetic clinic agreement deduction 200 baht','bank_reference'=>'PAYOUT-TEST-0001','transferred_at'=>'2026-12-12T08:45:00+07:00','image_base64'=>base64_encode(base64_decode($upload['image_base64']).'synthetic-payout-1'),'confirmed_external_transfer'=>true];
    [$code]=$payoutCall(601,'store',[$oid],$payoutBody);$check('Clinic cannot submit owner transfer records',$code===403);
    [$code]=$payoutCall(9,'store',[$oid],$payoutBody+['payment_status'=>'paid']);$check('Manual payout rejects payment status injection',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['account_version'=>1]));$check('Changed clinic account blocks stale transfer record',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['order_version'=>999]));$check('Changed payment order blocks stale transfer record',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['amount'=>'1200.01']));$check('Cannot record more than verified company credit',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['transferred_at'=>'2026-12-12T09:10:00+07:00']));$check('Future external transfer time rejected',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['transferred_at'=>'2026-12-12T08:00:00+07:00']));$check('Payout before verified company credit rejected',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['image_base64'=>$upload['image_base64']]));$check('Customer slip cannot serve as outgoing transfer proof',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['image_base64'=>base64_encode('not an image')]));$check('Invalid payout image rejected',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['confirmed_external_transfer'=>false]));$check('Explicit already-transferred confirmation is required',$code===422);
    $unpaidOrder=DB::table('finance_orders')->where('booking_id',$unpaidBooking)->value('id');
    [$code]=$payoutCall(9,'store',[$unpaidOrder],array_replace($payoutBody,['order_version'=>(int)DB::table('finance_orders')->where('id',$unpaidOrder)->value('version')]));$check('Unverified paid flag cannot authorize clinic transfer record',$code===409);
    [$code,$recorded]=$payoutCall(9,'store',[$oid],$payoutBody);$payoutId=$recorded['data']['payout']['id']??0;
    $check('External transfer stays recorded pending clinic confirmation',$code===200&&$payoutId>0&&$recorded['data']['payout']['status']==='transfer_recorded'&&$recorded['data']['payout']['amount_satang']===100000&&$recorded['data']['payout']['deduction_satang']===20000&&$recorded['data']['payout']['bank_api_verified']===false&&$recorded['data']['bank_transfer_initiated']===false);
    [$code]=$payoutCall(9,'store',[$oid],$payoutBody);$check('Duplicate request cannot record or trigger second transfer',$code===409&&DB::table('finance_manual_clinic_payouts')->count()===1);
    $stored=DB::table('finance_manual_clinic_payouts')->find($payoutId);
    $check('Outgoing evidence and original beneficiary are encrypted snapshots',!str_contains($stored->encrypted_destination,'0987654321')&&\Illuminate\Support\Facades\Crypt::decryptString($stored->encrypted_image)===$payoutBody['image_base64']&&json_decode(\Illuminate\Support\Facades\Crypt::decryptString($stored->encrypted_destination),true)['account_number']==='0987654321');
    [$code,$ownPayouts]=$payoutCall(601,'clinicIndex',[901]);[$code2,$foreignPayouts]=$payoutCall(602,'clinicIndex',[902]);
    $check('Clinic list is scoped and hides full recipient number',$code===200&&$code2===200&&count($ownPayouts['data']['records'])===1&&count($foreignPayouts['data']['records'])===0&&!str_contains(json_encode($ownPayouts),'0987654321'));
    [$code]=$payoutCall(602,'clinicImage',[902,$payoutId]);$check('Foreign clinic cannot read payout slip',$code===404);
    [$code,$slip]=$payoutCall(601,'clinicImage',[901,$payoutId]);$check('Own clinic can inspect outgoing proof before confirmation',$code===200&&$slip['data']['image_base64']===$payoutBody['image_base64']);
    [$code]=$payoutCall(602,'confirm',[902,$payoutId],['version'=>0,'confirmed_received'=>true]);$check('Another clinic cannot confirm receipt',$code===404);
    [$code]=$payoutCall(9,'confirm',[901,$payoutId],['version'=>0,'confirmed_received'=>true]);$check('Owner cannot impersonate receiving clinic',$code===403);
    [$code]=$payoutCall(601,'confirm',[901,$payoutId],['version'=>0,'confirmed_received'=>false]);$check('Clinic must explicitly confirm bank credit',$code===422);
    [$code,$received]=$payoutCall(601,'confirm',[901,$payoutId],['version'=>0,'confirmed_received'=>true]);
    $check('Active clinic confirms actual bank receipt once',$code===200&&$received['data']['payout']['status']==='clinic_confirmed_received'&&$received['data']['payout']['version']===1&&$received['data']['payout']['confirmed_at']!==null);
    [$code]=$payoutCall(601,'confirm',[901,$payoutId],['version'=>0,'confirmed_received'=>true]);$check('Repeated clinic confirmation conflicts without mutation',$code===409);
    DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>false]);[$code]=$payoutCall(601,'clinicImage',[901,$payoutId]);$check('Revoked clinic cannot read private outgoing evidence',$code===403);DB::table('clinic_user')->where('user_id',601)->update(['is_active'=>true]);
    [$code,$customerEvents]=$call(501,'customerEvents');[$code2,$clinicEvents]=$call(601,'clinicEvents',[901]);[$code3,$ownerEvents]=$call(9,'ownerEvents');
    $contains=function($events,$kind){foreach(($events['data']['events']??[]) as $e)if($e['kind']===$kind)return true;return false;};
    $check('Clinic identity stays a named object without notification values',array_keys($paid['data']['clinic'])===['id','name']);
    $check('Outgoing transfer notifications reach clinic and owner but not customer',$code===200&&$code2===200&&$code3===200&&!$contains($customerEvents,'clinic_transfer_recorded')&&$contains($clinicEvents,'clinic_transfer_recorded')&&$contains($ownerEvents,'clinic_transfer_received'));
    $check('Payout ledger never rewrites customer payment or issued receipt',$paymentBefore===DB::table('finance_orders')->orderBy('id')->get()->toJson()&&$receiptBefore===DB::table('finance_payment_receipts')->get()->toJson());
    $count=0;$auth=true;foreach($app['router']->getRoutes() as $route){if(str_contains($route->getActionName(),'ManualClinicPayoutController@')){$count++;$auth=$auth&&in_array('auth:sanctum',$route->gatherMiddleware(),true);}}$check('Every manual clinic payout route requires Sanctum',$count===6&&$auth);
    // All provider requests below are mocked. Production connections remain replaced.
    (require $root.'/database/migrations/2026_12_15_000000_create_gateway_payments.php')->up();
    (require $root.'/database/migrations/2026_12_16_200000_create_customer_saved_cards.php')->up();
    config(['payment_gateway.enabled'=>false,'payment_gateway.mode'=>'sandbox','payment_gateway.public_url'=>'https://api.example.test',
      'payment_gateway.omise_public'=>'pkey_test_synthetic','payment_gateway.omise_secret'=>'skey_test_synthetic',
      'payment_gateway.paypal_client'=>'synthetic_client','payment_gateway.paypal_secret'=>'synthetic_secret',
      'payment_gateway.paypal_merchant'=>'MERCHANT_TEST']);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    $sg=function($actor,$method,$args=[],$body=[]) {
      $r=Request::create('/synthetic-payment-sandbox','POST',$body);
      $r->setUserResolver(fn()=>$actor?User::find($actor):null);
      try{$res=app(\App\Http\Controllers\Api\V1\GatewayPaymentController::class)->$method($r,...$args);return [$res->getStatusCode(),method_exists($res,'getData')?$res->getData(true):null];}
      catch(\Illuminate\Validation\ValidationException $e){return [422,[]];}
      catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),[]];}
    };
    [$c]=$sg(501,'create',[$unpaidBooking],['provider'=>'omise']);$check('Gateway is disabled until explicitly configured',$c===503);
    config(['payment_gateway.enabled'=>true]);
    config(['payment_gateway.omise_secret'=>'skey_live_forbidden']);$check('Omise live keys cannot enable sandbox',!\App\Support\GatewayPayments::ready('omise'));
    config(['payment_gateway.omise_secret'=>'skey_test_synthetic']);
    DB::table('finance_orders')->where('booking_id',$unpaidBooking)->update(['payment_status'=>'unpaid']);
    $liveBefore=DB::table('finance_orders')->orderBy('id')->get()->toJson();
    $receiptsBefore=DB::table('finance_payment_receipts')->get()->toJson();
    $payoutsBefore=DB::table('finance_manual_clinic_payouts')->get()->toJson();
    [$c]=$sg(502,'create',[$unpaidBooking],['provider'=>'omise']);$check('Foreign customer cannot start checkout',$c===404);
    [$c]=$sg(501,'create',[$unpaidBooking],['provider'=>'omise','amount'=>1]);$check('Customer cannot override checkout amount',$c===422);
    [$c,$out]=$sg(501,'create',[$unpaidBooking],['provider'=>'omise','language'=>'th']);
    $sid=$out['data']['session_id']??null;
    $check('Owned accepted booking creates test-only session with server amount',$c===200&&$sid!==null&&$out['data']['amount_satang']===99000&&$out['data']['order_changed']===false);
    [$c,$again]=$sg(501,'create',[$unpaidBooking],['provider'=>'omise']);$check('Checkout retries reuse the same session',$c===200&&$again['data']['session_id']===$sid&&DB::table('payment_gateway_sessions')->count()===1);
    [$c]=$sg(501,'create',[$unpaidBooking],['provider'=>'paypal']);$check('Second provider cannot create parallel test checkout for same order',$c===409);
    $session=DB::table('payment_gateway_sessions')->find($sid);$access=\Illuminate\Support\Facades\Crypt::decryptString($session->encrypted_token);
    [$c]=$sg(null,'page',[$sid],['access'=>'bad']);$check('Public checkout rejects invalid capability',$c===404);
    [$c]=$sg(null,'page',[$sid],['access'=>$access]);$check('Hosted sandbox page renders with a valid short-lived capability',$c===200);
    foreach(['credit_card','promptpay','mobile_banking_kbank','mobile_banking_bbl','mobile_banking_scb','mobile_banking_ktb','mobile_banking_bay'] as $selected){
      $request=Request::create('/checkout','GET',['access'=>$access,'method'=>$selected]);
      $response=app(\App\Http\Controllers\Api\V1\GatewayPaymentController::class)->page($request,$sid);
      $html=$response->getContent();
      $check('Direct payment selection reaches hosted checkout '.$selected,
        $response->getStatusCode()===200&&str_contains($html,'defaultPaymentMethod: '.json_encode($selected)));
    }
    $c=200;
    try{app(\App\Http\Controllers\Api\V1\GatewayPaymentController::class)->page(Request::create('/checkout','GET',['access'=>$access,'method'=>'arbitrary_injected_method']),$sid);}
    catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){$c=$e->getStatusCode();}
    $check('Checkout rejects unsupported method instead of using unchecked provider input',$c===422);
    // Render real Blade output for every language/mode/provider/state combination.
    foreach(['sandbox','live'] as $viewMode)foreach(['omise','paypal'] as $viewProvider)
      foreach(['created','pending'] as $viewState)foreach(['th','en','ja','zh','ar','fr'] as $viewLanguage){
        $vs=clone $session;$vs->mode=$viewMode;$vs->provider=$viewProvider;$vs->state=$viewState;$vs->language=$viewLanguage;
        $html=view('gateway-checkout',['s'=>$vs,'action'=>'https://api.example.test/checkout',
          'publicKey'=>'pkey_test_synthetic','amount'=>'990.00'])->render();
        $expectedLocale=in_array($viewLanguage,['th','en','ja'],true)?$viewLanguage:'en';
        $ok=str_contains($html,'990.00 THB')&&str_contains($html,'lang="'.$viewLanguage.'"')
          &&!str_contains($html,'@json(')&&!str_contains($html,'@php');
        if($viewProvider==='omise'&&$viewState==='created'){
          $ok=$ok&&preg_match('/amount:\s*99000/', $html)===1
            &&str_contains($html,'locale: '.json_encode($expectedLocale));
        }
        $check('Blade checkout renders '.$viewMode.' '.$viewProvider.' '.$viewState.' '.$viewLanguage,$ok);
      }
    $mismatch=false;
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(function($r)use($sid,&$mismatch){
      $payload=['id'=>'chrg_test_synthetic','livemode'=>false,'amount'=>$mismatch?1:99000,'currency'=>'THB',
        'status'=>'successful','paid'=>true,'captured'=>true,'refunded_amount'=>0,'metadata'=>['checkout_session'=>$sid]];
      return \Illuminate\Support\Facades\Http::response($payload,200);
    });
    [$c]=$sg(null,'start',[$sid],['access'=>$access,'omiseToken'=>'tokn_test_synthetic']);
    $check('Omise checkout uses test charge endpoint',$c===302&&DB::table('payment_gateway_sessions')->find($sid)->provider_id==='chrg_test_synthetic');
    [$c]=$sg(null,'start',[$sid],['access'=>$access,'omiseToken'=>'tokn_test_synthetic']);$check('Repeated submit cannot issue another charge',$c===409);
    [$c]=$sg(502,'check',[$sid]);$check('Foreign customer cannot query or capture another session',$c===404);
    [$c,$out]=$sg(501,'check',[$sid]);$check('Server retrieves and verifies Omise test payment',$c===200&&$out['data']['status']==='paid'&&$out['data']['clinic_payout_authorized']===false);
    $mismatch=true;[$c]=$sg(501,'check',[$sid]);$check('Wrong provider amount cannot be recorded as test paid',$c===409);
    $check('Sandbox never marks live order paid or issues real receipt or payout',
      DB::table('finance_orders')->orderBy('id')->get()->toJson()===$liveBefore
      &&DB::table('finance_payment_receipts')->get()->toJson()===$receiptsBefore
      &&DB::table('finance_manual_clinic_payouts')->get()->toJson()===$payoutsBefore);
    // Fresh independent booking for PayPal.
    [$c,$new]=$call(501,'store',[],array_replace($body,['request_key'=>'paypal-sandbox','appointment_time'=>'15:00']));
    $pb=$new['data']['id'];
    [$c,$off]=$call(601,'propose',[901,$pb],array_replace($proposal,['appointment_time'=>'15:00']));
    [$c]=$call(501,'respond',[$pb],['revision'=>1,'terms_hash'=>$off['data']['agreement']['terms_hash'],'decision'=>'accept']);
    [$c,$out]=$sg(501,'create',[$pb],['provider'=>'paypal']);$pid=$out['data']['session_id'];
    $ps=DB::table('payment_gateway_sessions')->find($pid);$pa=\Illuminate\Support\Facades\Crypt::decryptString($ps->encrypted_token);
    $captured=false;$captureCalls=0;$wrongMerchant=false;
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(function($r)use($pid,&$captured,&$captureCalls,&$wrongMerchant){
      abort_unless(str_starts_with($r->url(),'https://api-m.sandbox.paypal.com/'),500,'live_paypal_forbidden');
      if(str_ends_with($r->url(),'/token'))return \Illuminate\Support\Facades\Http::response(['access_token'=>'synthetic_access']);
      if(str_ends_with($r->url(),'/capture')){$captureCalls++;$captured=true;return \Illuminate\Support\Facades\Http::response(['status'=>'COMPLETED']);}
      $unit=['custom_id'=>$pid,'payee'=>['merchant_id'=>$wrongMerchant?'FOREIGN':'MERCHANT_TEST'],'amount'=>['currency_code'=>'THB','value'=>'990.00']];
      if($captured)$unit['payments']=['captures'=>[['id'=>'CAPTURE_TEST_01','status'=>'COMPLETED','final_capture'=>true,'amount'=>['currency_code'=>'THB','value'=>'990.00']]]];
      return \Illuminate\Support\Facades\Http::response(['id'=>'PAYPAL_TEST_01','status'=>$captured?'COMPLETED':'APPROVED','purchase_units'=>[$unit],
        'links'=>[['rel'=>'payer-action','href'=>'https://www.sandbox.paypal.com/checkoutnow?token=PAYPAL_TEST_01']]]);
    });
    [$c]=$sg(null,'start',[$pid],['access'=>$pa]);$check('PayPal creates an order only on sandbox host',$c===302&&$captureCalls===0);
    $wrongMerchant=true;[$c]=$sg(501,'check',[$pid]);$check('PayPal rejects wrong merchant before capture',$c===409&&$captureCalls===0);
    $wrongMerchant=false;[$c,$out]=$sg(501,'check',[$pid]);
    $check('PayPal captures once and checks completed capture',$c===200&&$out['data']['status']==='paid'&&$captureCalls===1);
    [$c]=$sg(501,'check',[$pid]);$check('Repeated result check never captures twice',$c===200&&$captureCalls===1);
    $check('PayPal test cannot authorize real clinic payout',
      DB::table('finance_orders')->where('booking_id',$pb)->value('payment_status')==='unpaid'
      &&DB::table('finance_payment_receipts')->get()->toJson()===$receiptsBefore
      &&DB::table('finance_manual_clinic_payouts')->get()->toJson()===$payoutsBefore);
    $report['sandbox_payment_scope']='Mocked provider integration. No real provider credentials used or real money moved.';

    // Exercise the actual live-mode code against faked providers and an in-memory DB.
    config(['payment_gateway.mode'=>'live','payment_gateway.omise_public'=>'pkey_live_synthetic','payment_gateway.omise_secret'=>'skey_live_synthetic']);
    config(['booking_fee.enabled'=>true]);
    [$c,$new]=$call(501,'store',[],array_replace($body,['request_key'=>'gateway-live-journey','appointment_time'=>'16:00']));
    $lb=$new['data']['id'];
    [$c,$off]=$call(601,'propose',[901,$lb],array_replace($proposal,[
      'fee_policy'=>'fixed_booking_fee_v1','total'=>'2500.00','appointment_time'=>'16:00']));
    [$c]=$call(501,'respond',[$lb],['revision'=>1,'terms_hash'=>$off['data']['agreement']['terms_hash'],'decision'=>'accept']);
    [$c,$live]=$sg(501,'create',[$lb],['provider'=>'omise']);
    $lsid=$live['data']['session_id'];$ls=DB::table('payment_gateway_sessions')->find($lsid);
    $lt=\Illuminate\Support\Facades\Crypt::decryptString($ls->encrypted_token);
    $lo=(int)$ls->finance_order_id;
    $check('Live checkout reserves pending order to prevent simultaneous manual payment',
      $c===200&&$live['data']['mode']==='live'&&DB::table('finance_orders')->where('id',$lo)->value('payment_status')==='pending');
    $refund=false;$reads=0;
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(function($r)use($lsid,&$refund,&$reads){
      if(str_contains($r->url(),'/events/'))return \Illuminate\Support\Facades\Http::response([
        'id'=>'evnt_synthetic','livemode'=>true,'data'=>['id'=>'chrg_live_synthetic','object'=>'charge']]);
      $reads++;
      return \Illuminate\Support\Facades\Http::response(['id'=>'chrg_live_synthetic','livemode'=>true,'amount'=>250000,
        'currency'=>'THB','status'=>'successful','paid'=>true,'captured'=>true,'refunded_amount'=>$refund?1:0,
        'metadata'=>['checkout_session'=>$lsid]]);
    });
    [$c]=$sg(null,'start',[$lsid],['access'=>$lt,'omiseToken'=>'tokn_synthetic']);
    $check('Creating live charge alone does not issue receipt or mark order paid',
      $c===302&&DB::table('finance_orders')->where('id',$lo)->value('payment_status')==='pending'
      &&DB::table('finance_gateway_receipts')->where('finance_order_id',$lo)->count()===0);
    [$c,$paidLive]=$sg(501,'check',[$lsid]);
    $check('Verified live provider capture marks paid and creates a single gross receipt',
      $c===200&&$paidLive['data']['status']==='paid'
      &&DB::table('finance_orders')->where('id',$lo)->value('payment_status')==='paid'
      &&DB::table('finance_gateway_receipts')->where('finance_order_id',$lo)->count()===1
      &&DB::table('finance_payment_receipts')->where('finance_order_id',$lo)->value('amount_satang')===250000);
    [$c]=$sg(501,'check',[$lsid]);
    $check('Repeat capture reconciliation cannot duplicate live receipt',
      $c===200&&DB::table('finance_gateway_receipts')->where('finance_order_id',$lo)->count()===1
      &&DB::table('finance_payment_receipts')->where('finance_order_id',$lo)->count()===1);
    [$c]=$sg(null,'webhook',['omise'],['id'=>'evnt_synthetic','data'=>['id'=>'FORGED']]);
    $check('Webhook ignores submitted charge data and retrieves canonical merchant event and payment',
      $c===200&&DB::table('finance_gateway_receipts')->where('finance_order_id',$lo)->count()===1);
    [$c,$instruction]=$payoutCall(9,'ownerShow',[$lo]);
    $check('Captured provider payment remains ineligible for clinic payout until actual bank settlement',
      $c===200&&$instruction['data']['eligible']===false);
    $settlement=function($actor,$method,$order,$data=[]) {
      $r=Request::create('/synthetic-settlement','POST',$data);$r->setUserResolver(fn()=>$actor?User::find($actor):null);
      try{$res=app(\App\Http\Controllers\Api\V1\GatewaySettlementController::class)->$method($r,$order);return [$res->getStatusCode(),$res->getData(true)];}
      catch(\Illuminate\Validation\ValidationException $e){return [422,[]];}
      catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),[]];}
    };
    $sd=['bank_credit'=>'2450.00','platform_topup'=>'0.00','bank_reference'=>'GATEWAY-SETTLEMENT-TEST',
      'credited_at'=>'2026-12-12T09:00:00+07:00','note'=>'Synthetic statement verified with available bank funds','confirmed_available_funds'=>true];
    [$c]=$settlement(601,'settle',$lo,$sd);$check('Clinic cannot approve company gateway bank settlement',$c===403);
    [$c]=$settlement(9,'settle',$lo,array_replace($sd,['bank_credit'=>'100.00']));
    $check('Insufficient settlement cannot unlock fixed clinic net payout',$c===422);
    [$c]=$settlement(9,'settle',$lo,$sd);$check('Owner verifies actual bank funds separately from captured amount',$c===200);
    [$c]=$settlement(9,'settle',$lo,$sd);$check('Settlement cannot be confirmed twice',$c===409);
    $financeReport = function (int $actor, int $clinic, string $date) {
        $request = Request::create('/synthetic-report', 'GET', [
            'start' => $date, 'end' => $date, 'clinic_id' => $clinic,
        ]);
        $request->setUserResolver(fn () => User::find($actor));
        try {
            $response = app(\App\Http\Controllers\Api\V1\SuperAdmin\FinanceReportController::class)($request);
            return [$response->getStatusCode(), $response->getData(true)['data']];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            return [$error->getStatusCode(), []];
        }
    };
    [$restricted] = $financeReport(601, 901, '2026-12-12');
    $check('Finance reporting remains owner-only', $restricted === 403);
    [$reportCode, $reportData] = $financeReport(9, 901, '2026-12-12');
    $check('Finance report separates received bank cash, live capture and settlement',
        $reportCode === 200 && ($reportData['totals']['bank_received'] ?? 0) === 120000
        && ($reportData['totals']['gateway_captured'] ?? 0) === 250000
        && ($reportData['totals']['gateway_bank_credit'] ?? 0) === 245000);
    [, $otherClinicReport] = $financeReport(9, 902, '2026-12-12');
    [, $priorDayReport] = $financeReport(9, 901, '2026-12-11');
    $check('Finance report scopes by clinic and Bangkok calendar date',
        ($otherClinicReport['totals']['gateway_captured'] ?? null) === 0
        && ($priorDayReport['totals']['bank_received'] ?? null) === 0);

    [$c,$instruction]=$payoutCall(9,'ownerShow',[$lo]);
    $check('Verified settlement unlocks exact saved clinic net amount',
      $c===200&&$instruction['data']['eligible']===true&&$instruction['data']['clinic_fee']['fee_satang']===30000
      &&$instruction['data']['clinic_fee']['net_satang']===220000);
    $pb=['order_version'=>$instruction['data']['order_version'],'account_version'=>2,'amount'=>'2200.00',
      'deduction_note'=>'Fixed fee 300 THB; processing costs borne by platform','bank_reference'=>'GATEWAY-CLINIC-PAYOUT-TEST',
      'transferred_at'=>'2026-12-12T09:00:00+07:00','image_base64'=>base64_encode(base64_decode($upload['image_base64']).'gateway-live-payout'),'confirmed_external_transfer'=>true];
    [$c,$p]=$payoutCall(9,'store',[$lo],$pb);$lp=$p['data']['payout']['id']??0;
    $check('Live-mode journey records exact 2200 clinic payout against 2500 gross and 300 fixed fee',
      $c===200&&$p['data']['payout']['amount_satang']===220000&&$p['data']['payout']['deduction_satang']===30000);
    [$c]=$payoutCall(601,'confirm',[901,$lp],['version'=>0,'confirmed_received'=>true]);
    $check('Live-mode journey ends with clinic-confirmed receipt without rewriting gross payment',
      $c===200&&DB::table('finance_manual_clinic_payouts')->find($lp)->status==='clinic_confirmed_received'
      &&DB::table('finance_orders')->where('id',$lo)->value('amount_satang')===250000);
    // Read the same booking across all three inboxes, including additional pages.
    $eventsForBooking=function($actor,$method,$args)use($call,$lb){
      $events=[];
      for($page=1;;$page++){
        [$status,$response]=$call($actor,$method,$args,['page'=>$page]);
        if($status!==200)throw new RuntimeException('Could not read role inbox');
        foreach($response['data']['events'] as $event){
          if($event['booking_id']===(int)$lb)$events[$event['kind']]=$event;
        }
        if($page>=$response['data']['pagination']['last_page'])return $events;
      }
    };
    $customerGatewayEvents=$eventsForBooking(501,'customerEvents',[]);
    $clinicGatewayEvents=$eventsForBooking(601,'clinicEvents',[901]);
    $ownerGatewayEvents=$eventsForBooking(9,'ownerEvents',[]);
    $check('Same gateway payment reaches customer, clinic and owner inboxes',
      ($customerGatewayEvents['gateway_payment_captured']['amount_satang']??null)===250000
      &&($clinicGatewayEvents['gateway_payment_captured']['amount_satang']??null)===250000
      &&($ownerGatewayEvents['gateway_payment_captured']['amount_satang']??null)===250000);
    $check('Bank settlement and payout use the saved clinic terms in authorized inboxes',
      ($clinicGatewayEvents['gateway_funds_available']['clinic_fee']['net_satang']??null)===220000
      &&($clinicGatewayEvents['clinic_transfer_recorded']['amount_satang']??null)===220000
      &&($ownerGatewayEvents['clinic_transfer_received']['amount_satang']??null)===220000
      &&!isset($customerGatewayEvents['clinic_transfer_recorded'])
      &&($customerGatewayEvents['gateway_payment_captured']['clinic_fee']??null)===null);
    $refund=true;[$c]=$sg(501,'check',[$lsid]);
    $check('Provider reversal flags receipt and blocks further payout eligibility',
      $c===200&&DB::table('finance_gateway_receipts')->where('finance_order_id',$lo)->value('status')==='needs_review');
    $report['live_mode_journey']=['provider_http_mocked'=>true,'real_money_moved'=>false,'gross_satang'=>250000,'fee_satang'=>30000,'clinic_satang'=>220000,'clinic_confirmed'=>true];


    // Card enrollment is isolated from charging; all provider traffic is mocked.
    $cards=function($actor,$method,$id=null,$body=[]) {
      $r=Request::create('/synthetic-cards',$method==='page'?'GET':'POST',$body);$r->setUserResolver(fn()=>$actor?User::find($actor):null);
      try{$controller=app(\App\Http\Controllers\Api\V1\CustomerSavedCardController::class);
        $res=$id===null?$controller->$method($r):$controller->$method($r,$id);
        return [$res->getStatusCode(),method_exists($res,'getData')?$res->getData(true):$res];
      }catch(\Illuminate\Validation\ValidationException $e){return [422,[]];}
       catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return [$e->getStatusCode(),[]];}
    };
    [$c]=$cards(601,'index');$check('Clinic cannot list customer cards',$c===403);
    [$c]=$cards(501,'create',null,['language'=>'en','number'=>'4242424242424242']);$check('Card registration API rejects raw PAN',$c===422);
    [$c,$reg]=$cards(501,'create',null,['language'=>'en']);$id=$reg['data']['id']??'';
    parse_str(parse_url($reg['data']['url']??'',PHP_URL_QUERY)??'',$params);$cap=$params['access']??'';
    $check('Registration creates capability without charging',$c===200&&$reg['data']['payment_taken']===false&&strlen($cap)===64);
    [$c]=$cards(502,'remove',$id);$check('Foreign customer cannot remove a registration',$c===404);
    [$c]=$cards(null,'page',$id,['access'=>'incorrect']);$check('Hosted card form rejects invalid capability',$c===404);
    foreach(['th','en','ja','zh','ar','fr'] as $lang){
      [$c,$view]=$cards(null,'page',$id,['access'=>$cap,'language'=>$lang]);$html=$c===200?$view->getContent():'';
      $check('Secure tokenization form renders '.$lang,$c===200&&str_contains($html,'Omise.createToken')&&!preg_match('/name=["\x27](?:number|security_code|cvv)["\x27]/i',$html));
    }
    [$c]=$cards(null,'complete',$id,['access'=>$cap,'card_token'=>'tokn_savedtest','consent'=>false]);$check('Saving requires consent',$c===422);
    [$c]=$cards(null,'complete',$id,['access'=>$cap,'card_token'=>'tokn_savedtest','consent'=>true,'cvv'=>'123']);$check('Completion rejects raw CVV',$c===422);
    $remote=['id'=>'cust_savedtest','livemode'=>true,'metadata'=>['openbeauty_card'=>$id],
      'cards'=>['data'=>[['id'=>'card_savedtest','livemode'=>true,'brand'=>'Visa','last_digits'=>'4242','expiration_month'=>12,'expiration_year'=>2035]]]];
    $calls=0;$deleted=false;
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(function($req)use(&$calls,&$deleted,$remote){
      $calls++;
      if($req->method()==='DELETE'){$deleted=true;return \Illuminate\Support\Facades\Http::response(['id'=>'card_savedtest','deleted'=>true]);}
      $value=$remote;if($deleted)$value['cards']['data']=[];
      return \Illuminate\Support\Facades\Http::response($value);
    });
    $receipts=DB::table('finance_gateway_receipts')->count();
    [$c]=$cards(null,'complete',$id,['access'=>$cap,'card_token'=>'tokn_savedtest','consent'=>true]);
    $check('Real provider contract attaches masked card without charge',$c===303&&DB::table('customer_saved_cards')->find($id)->status==='active'&&DB::table('finance_gateway_receipts')->count()===$receipts);
    $before=$calls;[$c]=$cards(null,'complete',$id,['access'=>$cap,'card_token'=>'tokn_savedtest','consent'=>true]);
    $check('Repeated enrollment cannot reuse token or call provider',$c===409&&$calls===$before);
    [$c,$list]=$cards(501,'index');$encoded=json_encode($list);
    $check('Owner sees masked card only',$c===200&&str_contains($encoded,'4242')&&!str_contains($encoded,'cust_savedtest')&&!str_contains($encoded,'card_savedtest')&&!str_contains($encoded,'consumed_token_hash'));
    [$c,$list]=$cards(502,'index');$check('Other account sees no card',$c===200&&$list['data']['cards']===[]);

    [$c,$new]=$call(501,'store',[],array_replace($body,['request_key'=>'saved-card-live-journey','appointment_time'=>'17:00']));$cb=$new['data']['id'];
    [$c,$off]=$call(601,'propose',[901,$cb],array_replace($proposal,['fee_policy'=>'fixed_booking_fee_v1','total'=>'2500.00','appointment_time'=>'17:00']));
    [$c]=$call(501,'respond',[$cb],['revision'=>1,'terms_hash'=>$off['data']['agreement']['terms_hash'],'decision'=>'accept']);
    [$c]=$sg(502,'create',[$cb],['provider'=>'omise','saved_card_id'=>$id]);$check('Foreign customer cannot pay with saved card',$c===404);
    [$c,$checkout]=$sg(501,'create',[$cb],['provider'=>'omise','saved_card_id'=>$id]);$csid=$checkout['data']['session_id'];
    $cs=DB::table('payment_gateway_sessions')->find($csid);$ct=\Illuminate\Support\Facades\Crypt::decryptString($cs->encrypted_token);
    $check('Checkout binds owned card to saved order amount',$c===200&&$cs->saved_card_id===$id&&(int)$cs->amount_satang===250000);
    [$c]=$cards(501,'remove',$id);$check('Pending checkout prevents deleting its card',$c===409);
    [$c]=$sg(null,'start',[$csid],['access'=>$ct]);$check('Saved card charge requires explicit confirmation',$c===422);
    $chargePosts=0;$wrong=false;
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());\Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(function($req)use($remote,$csid,&$chargePosts,&$wrong,&$deleted){
      if(str_contains($req->url(),'/charges')){
        if($req->method()==='POST'){
          $chargePosts++;
          if($req['customer']!=='cust_savedtest'||$req['card']!=='card_savedtest'||$req['amount']!==250000)throw new RuntimeException('incorrect saved-card charge body');
        }
        return \Illuminate\Support\Facades\Http::response(['id'=>'chrg_savedtest','livemode'=>true,'amount'=>250000,'currency'=>'THB',
          'metadata'=>['checkout_session'=>$csid],'customer'=>'cust_savedtest','card'=>['id'=>$wrong?'card_other':'card_savedtest'],
          'status'=>'successful','paid'=>true,'captured'=>true,'refunded_amount'=>0]);
      }
      if($req->method()==='DELETE'){$deleted=true;return \Illuminate\Support\Facades\Http::response(['id'=>'card_savedtest','deleted'=>true]);}
      $value=$remote;if($deleted)$value['cards']['data']=[];return \Illuminate\Support\Facades\Http::response($value);
    });
    [$c]=$sg(null,'start',[$csid],['access'=>$ct,'confirmed_saved_card'=>'yes']);
    $check('Confirmed saved card creates exactly one provider charge',$c===302&&$chargePosts===1);
    [$c]=$sg(null,'start',[$csid],['access'=>$ct,'confirmed_saved_card'=>'yes']);$check('Repeated saved card submission cannot double charge',$c===409&&$chargePosts===1);
    $wrong=true;[$c]=$sg(501,'check',[$csid]);$check('Wrong canonical card cannot mark order paid',$c===409);
    $wrong=false;[$c,$paid]=$sg(501,'check',[$csid]);
    $check('Canonical saved-card charge confirms real ledger receipt',$c===200&&$paid['data']['status']==='paid'&&DB::table('finance_gateway_receipts')->where('finance_order_id',$cs->finance_order_id)->count()===1);
    $receipts=DB::table('finance_gateway_receipts')->count();

    [$c]=$cards(501,'remove',$id);$check('Removal confirms deletion at provider',$c===200&&$deleted&&DB::table('customer_saved_cards')->find($id)->status==='removed');
    [$c,$list]=$cards(501,'index');$check('Deleted card no longer selectable',$c===200&&$list['data']['cards']===[]);
    $check('Removal creates no additional payment receipt',DB::table('finance_gateway_receipts')->count()===$receipts);


    // Existing clinic UI reads authenticated favorites and scoped review data.
    Schema::create('services', function(Blueprint $t){$t->id();});
    foreach([
      '2026_07_22_105342_create_reviews_table.php',
      '2026_07_22_105348_create_favorites_table.php',
      '2026_12_17_100000_create_booking_owner_notes.php',
      '2026_12_17_110000_link_reviews_to_booking_visits.php',
      '2026_12_17_130000_add_media_to_reviews.php',
      '2026_12_18_010000_create_clinic_chat_messages.php',
      '2026_12_18_050000_add_clinic_invitations_and_review_moderation.php',
      '2026_12_23_120000_create_review_studio.php',
      '2026_12_26_080000_create_community_safety.php',
    ] as $migration)(require $root.'/database/migrations/'.$migration)->up();
    $engagement=function(?int $id,string $method,int $key,array $body=[],bool $notes=false){
      $request=Request::create('/synthetic-engagement', $body===[]?'GET':'POST',$body);
      $request->setUserResolver(fn()=>$id?User::find($id):null);
      $controller=$notes
        ?app(\App\Http\Controllers\Api\V1\BookingOwnerNoteController::class)
        :app(\App\Http\Controllers\Api\V1\ClinicEngagementController::class);
      try {
        $response=$controller->$method($request,$key);
        return [$response->getStatusCode(),$response->getData(true)['data']];
      } catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
        return [$error->getStatusCode(),[]];
      }
    };
    [$status]=$engagement(null,'favorite',901);
    $check('Favorite data requires customer sign-in',$status===401);
    foreach([true,true] as $favorite)[$status,$favoriteData]=$engagement(501,'saveFavorite',901,['favorite'=>$favorite]);
    [$foreignStatus,$foreignFavorite]=$engagement(502,'favorite',901);
    $check('Favorite is scoped and repeated save produces exactly one row',
      $status===200&&$favoriteData['favorite']===true&&$foreignStatus===200&&$foreignFavorite['favorite']===false&&DB::table('favorites')->count()===1);
    [$status,$data]=$engagement(501,'saveFavorite',901,['favorite'=>false]);
    $check('Heart can remove the saved clinic',$status===200&&$data['favorite']===false&&DB::table('favorites')->count()===0);
    foreach([[901,5,true],[901,3,false],[902,4,true]] as [$clinicId,$rating,$verified]){
      DB::table('reviews')->insert(['user_id'=>501,'clinic_id'=>$clinicId,'rating'=>$rating,'comment'=>'Synthetic review','is_verified'=>$verified,'created_at'=>now(),'updated_at'=>now()]);
    }
    [$status,$public]=$engagement(null,'publicReviews',901);
    [$clinicStatus,$clinicReviews]=$engagement(601,'clinicReviews',901);
    [$foreignStatus]=$engagement(602,'clinicReviews',901);
    $check('Public reviews expose verified records without customer identifiers',
      $status===200&&$public['total']===1&&$public['reviews'][0]['rating']===5&&!array_key_exists('user_id',$public['reviews'][0]));
    $check('Clinic admin reviews include only its clinic and deny other clinics',
      $clinicStatus===200&&$clinicReviews['total']===2&&$foreignStatus===403);
    [$forbidden]=$engagement(601,'show',(int)$lb,[],true);
    [$wrongOwner]=$engagement(10,'show',(int)$lb,[],true);
    [$savedStatus,$savedNote]=$engagement(9,'store',(int)$lb,['note'=>'Synthetic private note','version'=>0],true);
    [$stale]=$engagement(9,'store',(int)$lb,['note'=>'Stale editor','version'=>0],true);
    [$readStatus,$readNote]=$engagement(9,'show',(int)$lb,[],true);
    [$bookingStatus,$visibleBooking]=$call(501,'show',[$lb]);
    $check('Only designated owner can read and save booking note, and stale writes conflict',
      $forbidden===403&&$wrongOwner===403&&$savedStatus===200&&$savedNote['version']===1&&$stale===409
      &&$readStatus===200&&$readNote['note']==='Synthetic private note'
      &&$bookingStatus===200&&!str_contains(json_encode($visibleBooking),'Synthetic private note'));

    $visitBooking=DB::table('clinic_booking_requests')->find($lb);
    $version=(int)$visitBooking->version;
    [$status]=$call(501,'submitVisitReview',[$lb],['terms_version'=>\App\Support\CommunitySafety::TERMS_VERSION,'rating'=>5]);
    [$futureStatus]=$call(601,'completeVisit',[901,$lb],['booking_version'=>$version]);
    $check('Reviews require a recorded visit and clinic cannot close a future appointment',
      $status===409&&$futureStatus===409);
    $visitTime=\Carbon\CarbonImmutable::parse(
      $visitBooking->appointment_date.' '.$visitBooking->appointment_time,'Asia/Bangkok'
    )->addHour();
    \Carbon\Carbon::setTestNow($visitTime);
    \Carbon\CarbonImmutable::setTestNow($visitTime);
    $beforeVisitMoney=DB::table('finance_orders')->where('booking_id',$lb)->first();
    [$foreign]=$call(602,'completeVisit',[901,$lb],['booking_version'=>$version]);
    [$clinicStatus,$clinicVisit]=$call(601,'completeVisit',[901,$lb],['booking_version'=>$version]);
    [$repeat]=$call(601,'completeVisit',[901,$lb],['booking_version'=>$version]);
    [$otherReview]=$call(502,'submitVisitReview',[$lb],['terms_version'=>\App\Support\CommunitySafety::TERMS_VERSION,'rating'=>5]);
    [$reviewStatus,$customerVisit]=$call(501,'submitVisitReview',[$lb],['terms_version'=>\App\Support\CommunitySafety::TERMS_VERSION,'rating'=>5,'comment'=>'Synthetic completed visit']);
    [$repeatReview]=$call(501,'submitVisitReview',[$lb],['terms_version'=>\App\Support\CommunitySafety::TERMS_VERSION,'rating'=>1]);
    [$ownerStatus,$ownerVisit]=$call(9,'ownerShow',[$lb]);
    foreach (['publicReviews'=>null,'clinicReviews'=>601,'ownerReviews'=>9] as $method=>$viewer) {
      [$reviewListStatus,$reviewList]=$engagement($viewer,$method,901);
      $check('Submitted visit review reaches '.$method,
        $reviewListStatus===200
        &&count(array_filter($reviewList['reviews'], fn ($item) =>
          $item['comment']==='Synthetic completed visit' && $item['rating']===5 && $item['verified']===true
        ))===1);
    }
    foreach ([null,501,601,10] as $viewer) {
      [$reviewListStatus]=$engagement($viewer,'ownerReviews',901);
      $check('Platform review listing enforces owner access', $reviewListStatus===($viewer===null?401:403));
    }

    $check('Visit completion is scoped to the clinic, visible to all three roles and idempotent',
      $foreign===403&&$clinicStatus===200&&$repeat===200&&$ownerStatus===200
      &&$clinicVisit['data']['service_visit']['completed_at']!==null
      &&$clinicVisit['data']['service_visit']['completed_at']===$customerVisit['data']['service_visit']['completed_at']
      &&$clinicVisit['data']['service_visit']['completed_at']===$ownerVisit['data']['service_visit']['completed_at']
      &&DB::table('booking_flow_events')->where('event_key','visit_completed_'.$lb)->count()===1);
    $check('Only visiting customer can submit one verified review, without modifying payment',
      $otherReview===404&&$reviewStatus===200&&$repeatReview===200
      &&$customerVisit['data']['service_visit']['rating']===5
      &&$ownerVisit['data']['service_visit']['rating']===5
      &&($ownerVisit['data']['service_visit']['review_comment']??null)==='Synthetic completed visit'
      &&!array_key_exists('review_comment',$customerVisit['data']['service_visit'])
      &&DB::table('reviews')->where('booking_id',$lb)->where('is_verified',true)->count()===1
      &&$beforeVisitMoney==DB::table('finance_orders')->where('booking_id',$lb)->first());

    (require $root.'/database/migrations/2026_07_14_160120_create_personal_access_tokens_table.php')->up();
    (require $root.'/database/migrations/2026_12_17_120000_create_clinic_push_subscriptions.php')->up();
    config(['clinic_push.enabled'=>true,'services.firebase.credentials'=>__FILE__,
      'clinic_push.vapid'=>str_repeat('A',87),'clinic_push.firebase'=>[
        'apiKey'=>'synthetic','projectId'=>'synthetic','messagingSenderId'=>'123','appId'=>'synthetic',
    ]]);
    $push=function(int $userId, int $clinicId, string $method,array $params){
      $user=User::findOrFail($userId);
      $session=\Laravel\Sanctum\PersonalAccessToken::where('tokenable_id',$userId)->first();
      if ($session) $user->withAccessToken($session);
      $request=Request::create('/synthetic-push',$method==='settings'?'GET':'POST',$params);
      $request->setUserResolver(fn()=>$user);
      try {
        $response=app(\App\Http\Controllers\Api\V1\ClinicPushController::class)->$method($request,$clinicId);
        return [$response->getStatusCode(),$response->getData(true)['data']];
      } catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
        return [$e->getStatusCode(),[]];
      }
    };
    $device='71f855b1-63b4-4d96-ab76-e12fbaf101ae';
    $token='synthetic_push_token_only_for_test';
    [$noSession]=$push(601,901,'settings',['device_id'=>$device]);
    $ownedSession=User::findOrFail(601)->createToken('synthetic-clinic')->accessToken;
    [$differentClinic]=$push(601,902,'update',['device_id'=>$device,'enabled'=>true,'token'=>$token]);
    [$saved,$pushData]=$push(601,901,'update',['device_id'=>$device,'enabled'=>true,'token'=>$token]);
    [$read,$settings]=$push(601,901,'settings',['device_id'=>$device]);
    $subscription=DB::table('clinic_push_subscriptions')->first();
    $check('Clinic push is scoped to a signed-in clinic session and never exposes the stored token',
       $noSession===403&&$differentClinic===403&&$saved===200&&$pushData['subscribed']===true&&
       $read===200&&$settings['subscribed']===true&&!str_contains(json_encode($settings),$token)&&
       $subscription&&$subscription->encrypted_token!==$token&&$subscription->session_id==$ownedSession->id);
    [$off,$offData]=$push(601,901,'update',['device_id'=>$device,'enabled'=>false]);
    $check('Clinic can turn off browser notifications',
       $off===200&&$offData['subscribed']===false&&DB::table('clinic_push_subscriptions')->count()===0);
    $push(601,901,'update',['device_id'=>$device,'enabled'=>true,'token'=>$token]);
    $ownedSession->delete();
    $check('Revoked session removes notification subscription',
       DB::table('clinic_push_subscriptions')->count()===0);
    $readinessRoute = collect(app('router')->getRoutes()->getRoutes())->first(
        fn ($route) => $route->uri() === 'api/v1/super-admin/runtime-settings/readiness'
    );
    $check('Release readiness endpoint uses designated owner middleware',
        $readinessRoute !== null && in_array(\App\Http\Middleware\RequireSuperAdminOwner::class,
            $readinessRoute->gatherMiddleware(), true));
    $readiness = app(\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class)
        ->readiness()->getData(true)['data']['checks'];
    $check('Release readiness distinguishes present and missing tables',
        collect($readiness)->firstWhere('name', 'customer_saved_cards')['ready'] === true
        && collect($readiness)->firstWhere('name', 'clinic_reference_options')['ready'] === false
        && collect($readiness)->firstWhere('name', 'clinic_reference_options')['migration']
            === '2026_12_18_070000_create_clinic_reference_options.php');
    Schema::table('users', function (Blueprint $table) {
        if (!Schema::hasColumn('users', 'password')) $table->string('password')->nullable();
        if (!Schema::hasColumn('users', 'email_verified_at')) $table->timestamp('email_verified_at')->nullable();
        if (!Schema::hasColumn('users', 'updated_at')) $table->timestamp('updated_at')->nullable();
    });
    $ownerPassword = 'synthetic-owner-password';
    foreach ([9,10] as $ownerId) {
        DB::table('users')->where('id', $ownerId)->update([
            'password' => \Illuminate\Support\Facades\Hash::make($ownerPassword),
            'email_verified_at' => now(),
        ]);
    }
    (require $root.'/database/migrations/2026_12_18_090000_create_platform_owner.php')->up();
    $profile = app(\App\Http\Controllers\Api\V1\SuperAdmin\OwnerProfileController::class);
    $profileRequest = Request::create('/synthetic-profile', 'POST', ['name' => 'Verified owner profile']);
    $profileRequest->setUserResolver(fn () => User::find(9));
    $profileResult = $profile->update($profileRequest)->getData(true)['data']['user'];
    $check('Owner profile reads and updates the authenticated owner',
        $profileResult['name'] === 'Verified owner profile'
        && User::find(9)->name === 'Verified owner profile'
        && !array_key_exists('password', $profileResult));
    $ownerAccount = User::find(9);
    $keptToken = $ownerAccount->createToken('synthetic-current')->accessToken;
    $otherToken = $ownerAccount->createToken('synthetic-other')->accessToken;
    $newPassword = 'new-synthetic-owner-password';
    $passwordRequest = Request::create('/synthetic-password', 'POST', [
        'current_password' => $ownerPassword, 'password' => $newPassword,
        'password_confirmation' => $newPassword,
    ]);
    $passwordRequest->setUserResolver(fn () => User::find(9)->withAccessToken($keptToken));
    $profile->password($passwordRequest);
    $check('Password update persists and revokes other sessions only',
        \Illuminate\Support\Facades\Hash::check($newPassword, User::find(9)->password)
        && DB::table('personal_access_tokens')->where('id', $keptToken->id)->exists()
        && !DB::table('personal_access_tokens')->where('id', $otherToken->id)->exists());
    $ownerPassword = $newPassword;
    $ownerTransfer = function (int $actor, string $password, int $target, string $email) {
        $request = Request::create('/synthetic-owner-transfer', 'POST', [
            'target_id' => $target, 'target_email' => $email,
            'current_password' => $password, 'version' => 0,
        ]);
        $request->setUserResolver(fn () => User::find($actor));
        try {
            return app(\App\Http\Controllers\Api\V1\SuperAdmin\PlatformOwnerController::class)
                ->transfer($request)->getStatusCode();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            return $error->getStatusCode();
        }
    };
    $check('Ownership transfer rejects a non-owner and incorrect password',
        $ownerTransfer(10, $ownerPassword, 9, \App\Support\SuperAdminAccess::EMAIL) === 403
        && $ownerTransfer(9, 'wrong', 10, 'foreign@example.test') === 403);
    $check('Ownership transfer does not promote a customer',
        $ownerTransfer(9, $ownerPassword, 501, 'a@example.test') === 422);
    $check('Verified Super Admin becomes the only owner after transfer',
        $ownerTransfer(9, $ownerPassword, 10, 'foreign@example.test') === 200
        && \App\Support\SuperAdminAccess::allows(User::find(10))
        && !\App\Support\SuperAdminAccess::allows(User::find(9))
        && DB::table('platform_activity_events')->where('action', 'platform_owner.transferred')->count() === 1);
    $report['result']=$report['failures']?'FAIL':'PASS';DB::disconnect('flow_test');
}catch(Throwable $e){$report['result']='TEST_STOPPED';$report['error_class']=get_class($e);$report['message']=$e->getMessage();$report['error_file']=str_replace($root??'', '[project]', $e->getFile());$report['error_line']=$e->getLine();}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit(($report['result']??'')==='PASS'?0:1);

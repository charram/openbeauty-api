<?php
use App\Models\User;use App\Models\Clinic;
use App\Http\Controllers\Api\V1\ClinicBookingController;
use App\Http\Controllers\Api\V1\BookingFlowController;
use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;use Illuminate\Http\Request;
$scenarioGross=(int)($argv[1]??120000);
$expectedFees=[99999=>0,100000=>30000,120000=>30000,499999=>30000,500000=>50000,500001=>50000];
if(!array_key_exists($scenarioGross,$expectedFees))throw new RuntimeException('unsupported_test_case');
$scenarioFee=$expectedFees[$scenarioGross];
$report=['mode'=>'SQLite :memory: isolated agreement/payment/documents','checks'=>[],'failures'=>[],'production_data_changed'=>false];
$check=function($name,$ok)use(&$report){$report['checks'][]=['check'=>$name,'pass'=>(bool)$ok];if(!$ok)$report['failures'][]=$name;};
try {
    if(!extension_loaded('pdo_sqlite'))throw new RuntimeException('pdo_sqlite required');
    $root=dirname(__DIR__);
    foreach(['APP_CONFIG_CACHE','APP_ROUTES_CACHE'] as $key){$path=sys_get_temp_dir().'/booking_flow_'.bin2hex(random_bytes(10)).'.php';putenv($key.'='.$path);$_ENV[$key]=$path;$_SERVER[$key]=$path;}
    require $root.'/vendor/autoload.php';$app=require $root.'/bootstrap/app.php';
    $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class,function($app){
        $app['config']->set('booking_fee.enabled',true);$app['config']->set('database.default','flow_test');$app['config']->set('database.connections',['flow_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true]]);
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

    foreach([[0,0],[99999,0],[100000,30000],[499999,30000],[500000,50000],[500001,50000],[1000000,50000]] as [$g,$expected]){
        $f=\App\Support\FixedBookingFee::quote($g);
        $check('Exact fixed fee boundary '.$g,$f['fee_satang']===$expected&&$f['net_satang']===$g-$expected);
    }

    $check('Legacy agreement remains without a retroactive fee',
        \App\Support\FixedBookingFee::fromTerms(['total_satang'=>120000])===null);
    $tampered=['total_satang'=>500000,'clinic_fee'=>\App\Support\FixedBookingFee::quote(500000)];
    $tampered['clinic_fee']['net_satang']=450001;
    $rejected=false;try{\App\Support\FixedBookingFee::fromTerms($tampered);}catch(\RuntimeException $e){$rejected=true;}
    $check('Tampered fee snapshot is rejected',$rejected);
    $body=['clinic_id'=>901,'offer_kind'=>'services','offer_id'=>'s901','request_key'=>'flow-one','appointment_date'=>'2026-12-13','appointment_time'=>'11:00'];
    [$code,$response]=$call(501,'store',[],$body);$booking=$response['data']['id']??0;
    $check('Initial booking stores request and atomic notification',$code===201&&DB::table('booking_flow_events')->where('kind','booking_requested')->count()===1&&DB::table('booking_flow_requests')->count()===1);
    $call(501,'store',[],$body);$check('Retry does not duplicate booking notification',DB::table('clinic_booking_requests')->count()===1&&DB::table('booking_flow_events')->count()===1);
    [$code]=$call(601,'decide',[Clinic::find(901),$booking],['status'=>'confirmed','version'=>0]);$check('Old confirm endpoint cannot bypass customer agreement',$code===409);
    [$code]=$call(502,'show',[$booking]);$check('Other customer cannot read agreement',$code===404);
    [$code]=$call(602,'clinicShow',[901,$booking]);$check('Foreign clinic cannot read agreement',$code===403);
    [$code]=$call(10,'ownerShow',[$booking]);$check('Foreign SuperAdmin cannot read agreement',$code===403);
    $proposal=['fee_policy'=>'fixed_booking_fee_v1','booking_version'=>0,'agreement_revision'=>0,'details'=>'Saved treatment details','sessions'=>1,'location'=>'Clinic location supplied by clinic','total'=>'990.00','appointment_date'=>'2026-12-13','appointment_time'=>'11:00','duration_minutes'=>30,'expires_at'=>'2026-12-12T18:00:00+07:00','reschedule_terms'=>'Contact clinic first','cancellation_terms'=>'Before confirmation','refund_terms'=>'Review according to agreement','additional_cost_terms'=>'No additional cost without consent'];
    [$code]=$call(501,'propose',[901,$booking],$proposal);$check('Customer cannot impersonate clinic proposal',$code===403);
    [$code]=$call(601,'propose',[901,$booking],$proposal+['payment_status'=>'paid']);$check('Proposal cannot inject paid state',$code===422);
    $oldClient=$proposal;unset($oldClient['fee_policy']);
    [$oldCode]=$call(601,'propose',[901,$booking],$oldClient);
    $check('Clinic must see and acknowledge current fee policy before proposing',$oldCode===422);
    [$code,$result]=$call(601,'propose',[901,$booking],$proposal);$agreement=$result['data']['agreement']??[];
    $check('Clinic proposal waits for explicit customer acceptance',$code===201&&($agreement['status']??null)==='awaiting_customer'&&DB::table('finance_orders')->count()===0);
    $decision=['revision'=>$agreement['revision']??0,'terms_hash'=>$agreement['terms_hash']??'','decision'=>'accept'];
    [$code]=$call(502,'respond',[$booking],$decision);$check('Foreign customer cannot accept quote',$code===404);
    [$code]=$call(501,'respond',[$booking],$decision+['total'=>1]);$check('Customer cannot alter price while accepting',$code===422);
    [$code,$result]=$call(501,'respond',[$booking],$decision);$order=$result['data']['payment']['order']??[];
    $check('Acceptance atomically confirms and creates saved-price unpaid order',$code===200&&($result['data']['booking']['status']??null)==='confirmed'&&($result['data']['payment']['payment']['status']??null)==='unpaid'&&DB::table('finance_orders')->count()===1&&DB::table('finance_orders')->value('amount_satang')==99000);
    $call(501,'respond',[$booking],$decision);$check('Repeated acceptance creates one order and one event',DB::table('finance_orders')->count()===1&&DB::table('booking_flow_events')->where('kind','terms_accepted')->count()===1);
    $check('Below 1000 has zero fixed fee and no receipt',DB::table('finance_orders')->value('commission_satang')===0&&DB::table('finance_payment_receipts')->count()===0);
    [$code,$docs]=$call(501,'customerDocuments',[$booking]);$check('Unpaid booking has voucher but no receipt',$code===200&&$docs['data']['voucher']!==null&&$docs['data']['receipt']===null&&$docs['data']['voucher']['bank_credit_verified']===false);
    // An updated price requires a new customer decision and cannot charge against the old agreement.
    $current=DB::table('clinic_booking_requests')->where('id',$booking)->first();
    [$code,$next]=$call(601,'propose',[901,$booking],array_replace($proposal,['booking_version'=>$current->version,'agreement_revision'=>1,'total'=>number_format($scenarioGross/100,2,'.','')]));
    $check('Price change supersedes agreement and returns to awaiting customer',$code===201&&$next['data']['agreement']['revision']===2&&$next['data']['agreement']['status']==='awaiting_customer');
    [$code]=$call(501,'respond',[$booking],$decision);$check('Stale accepted version is rejected',$code===409);
    $newDecision=['revision'=>2,'terms_hash'=>$next['data']['agreement']['terms_hash'],'decision'=>'accept'];
    [$code,$accepted]=$call(501,'respond',[$booking],$newDecision);
    $check('Re-agreement updates same order using new saved quote',$code===200&&DB::table('finance_orders')->count()===1&&DB::table('finance_orders')->value('amount_satang')==$scenarioGross);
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
    $check('Agreed price keeps fixed fee and remains pending',$code===201&&DB::table('finance_orders')->value('payment_status')==='pending'&&DB::table('finance_orders')->value('commission_satang')===$scenarioFee&&DB::table('finance_payment_receipts')->count()===0);
    [$code,$pending]=$call(601,'clinicShow',[901,$booking]);$check('Clinic sees pending review before bank verification',$code===200&&$pending['data']['payment']['payment']['status']==='pending');
    $approve=['decision'=>'approve','version'=>0,'order_version'=>DB::table('finance_orders')->value('version'),'note'=>'Synthetic bank statement verification','amount_satang'=>$scenarioGross,'bank_reference'=>'SYNTHETIC1200','credited_at'=>'2026-12-12T08:30:00+07:00','account_last4'=>'7890','bank_credit_checked'=>'I_VERIFIED_BANK_CREDIT'];
    [$code]=$manual(601,'decide',[$proofId],$approve);$check('Clinic cannot verify company bank credit',$code===403);
    [$code]=$manual(9,'decide',[$proofId],array_replace($approve,['amount_satang'=>1]));$check('Wrong bank credit amount cannot issue receipt',$code===422&&DB::table('finance_payment_receipts')->count()===0);
    [$code,$verified]=$manual(9,'decide',[$proofId],$approve);$check('Verified exact bank credit automatically issues one receipt',$code===200&&$verified['data']['receipt_number']!==null&&$verified['data']['receipt_pending']===false&&DB::table('finance_payment_receipts')->count()===1);
    [$code,$paid]=$call(601,'clinicShow',[901,$booking]);$check('Clinic sees verified paid status and matching amount',$code===200&&$paid['data']['payment']['payment']['status']==='paid_verified'&&$paid['data']['payment']['company_receipt']['amount_satang']===$scenarioGross);
    [$code,$docs]=$call(501,'customerDocuments',[$booking]);$number=$docs['data']['receipt']['number']??null;
    $call(501,'customerDocuments',[$booking]);$check('Verified receipt has unique immutable order snapshot',$number!==null&&DB::table('finance_payment_receipts')->count()===1&&$docs['data']['receipt']['amount_satang']===$scenarioGross&&$docs['data']['tax_invoice_issued']===false&&!isset($docs['data']['receipt']['issuer']['bank_account_number']));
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
    $check('Dashboard totals all matching actual bookings and separates company bank receipts from clinic payouts',$code===200&&$sum['booking_count']===3&&$sum['verified_received_satang']===$scenarioGross&&$sum['selected_day_verified_satang']===$scenarioGross&&$sum['outstanding_amount_satang']===99000&&$sum['clinic_paid_satang']===null&&$sum['expense_satang']===null&&$sum['profit_satang']===null);
    $check('Saved quote and pending agreement are not mislabelled received funds',$sum['quoted_amount_satang']===($scenarioGross+99000+99000)&&$sum['awaiting_agreement_count']===1&&$sum['verified_receipt_count']===1);
    $check('Clinic uses masked shared receiver without full private account',$data['receiver']['account_last4']==='7890'&&$data['receiver']['manual_transfer_enabled']===true&&!array_key_exists('account_number',$data['receiver'])&&!array_key_exists('bank_account_number',$data['receiver']));
    $daily=array_sum(array_column($data['daily_verified_receipts'],'amount_satang'));$byService=array_sum(array_column($data['service_verified_receipts'],'amount_satang'));
    $check('Charts derive from same verified receipt total',$daily===$scenarioGross&&$byService===$scenarioGross);
    [$code,$nextDay]=$dashboard(601,901,['date'=>'2026-12-13']);$check('Daily credit uses bank credit date rather than future appointment date',$code===200&&$nextDay['data']['summary']['selected_day_verified_satang']===0&&$nextDay['data']['summary']['verified_received_satang']===$scenarioGross);
    [$code,$filtered]=$dashboard(601,901,['date'=>'2026-12-12','payment_status'=>'unpaid']);$check('Payment filter scopes both totals and complete result count',$code===200&&$filtered['data']['pagination']['total']===1&&$filtered['data']['summary']['outstanding_amount_satang']===99000&&$filtered['data']['summary']['verified_received_satang']===0);
    [$code,$empty]=$dashboard(601,901,['date'=>'2027-01-01']);$check('Empty month returns real zero without invented receipt rows',$code===200&&$empty['data']['records']===[]&&$empty['data']['summary']['verified_received_satang']===0);
    [$code,$empty]=$dashboard(601,901,['date'=>'2026-12-12','q'=>'no matching synthetic service']);$check('Search applies globally to totals and records',$code===200&&$empty['data']['pagination']['total']===0&&$empty['data']['summary']['verified_received_satang']===0);
    [$code]=$dashboard(601,901,['date'=>'2026-12-12','user_id'=>502]);$check('Dashboard rejects client scope injection',$code===422);
    [$code]=$dashboard(601,901,['date'=>'2026-12-12','page'=>0]);$check('Dashboard validates pagination',$code===422);
    DB::table('finance_orders')->where('booking_id',$unpaidBooking)->update(['payment_status'=>'paid']);
    [$code,$unverified]=$dashboard(601,901,['date'=>'2026-12-12']);$check('Bare paid flag never increases cash chart or total',$code===200&&$unverified['data']['summary']['verified_received_satang']===$scenarioGross&&$unverified['data']['summary']['needs_review_count']===1);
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
    $check('Manual instruction binds verified receipt and current clinic account',$code===200&&$instruction['data']['eligible']===true&&$instruction['data']['verified_received_satang']===$scenarioGross&&$instruction['data']['bank']['version']===2&&$instruction['data']['bank']['profile']['account_number']==='0987654321'&&$instruction['data']['bank_transfer_initiated']===false);
    $paymentBefore=DB::table('finance_orders')->orderBy('id')->get()->toJson();$receiptBefore=DB::table('finance_payment_receipts')->get()->toJson();
    $payoutBody=['order_version'=>$instruction['data']['order_version'],'account_version'=>2,'amount'=>number_format(($scenarioGross-$scenarioFee)/100,2,'.',''),'deduction_note'=>'Explicit synthetic clinic agreement deduction 300 baht','bank_reference'=>'PAYOUT-TEST-0001','transferred_at'=>'2026-12-12T08:45:00+07:00','image_base64'=>base64_encode(base64_decode($upload['image_base64']).'synthetic-payout-1'),'confirmed_external_transfer'=>true];
    [$code]=$payoutCall(601,'store',[$oid],$payoutBody);$check('Clinic cannot submit owner transfer records',$code===403);
    [$code]=$payoutCall(9,'store',[$oid],$payoutBody+['payment_status'=>'paid']);$check('Manual payout rejects payment status injection',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['account_version'=>1]));$check('Changed clinic account blocks stale transfer record',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['order_version'=>999]));$check('Changed payment order blocks stale transfer record',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['amount'=>number_format(($scenarioGross+1)/100,2,'.','')]));$check('Cannot record more than verified company credit',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['transferred_at'=>'2026-12-12T09:10:00+07:00']));$check('Future external transfer time rejected',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['transferred_at'=>'2026-12-12T08:00:00+07:00']));$check('Payout before verified company credit rejected',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['image_base64'=>$upload['image_base64']]));$check('Customer slip cannot serve as outgoing transfer proof',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['image_base64'=>base64_encode('not an image')]));$check('Invalid payout image rejected',$code===422);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['confirmed_external_transfer'=>false]));$check('Explicit already-transferred confirmation is required',$code===422);
    $unpaidOrder=DB::table('finance_orders')->where('booking_id',$unpaidBooking)->value('id');
    [$code]=$payoutCall(9,'store',[$unpaidOrder],array_replace($payoutBody,['order_version'=>(int)DB::table('finance_orders')->where('id',$unpaidOrder)->value('version')]));$check('Unverified paid flag cannot authorize clinic transfer record',$code===409);
    [$code]=$payoutCall(9,'store',[$oid],array_replace($payoutBody,['amount'=>'1000.00']));
    $check('Fixed fee cannot be overridden by sending a different net payout',$code===422);
    [$code,$recorded]=$payoutCall(9,'store',[$oid],$payoutBody);$payoutId=$recorded['data']['payout']['id']??0;
    $check('External transfer stays recorded pending clinic confirmation',$code===200&&$payoutId>0&&$recorded['data']['payout']['status']==='transfer_recorded'&&$recorded['data']['payout']['amount_satang']===($scenarioGross-$scenarioFee)&&$recorded['data']['payout']['deduction_satang']===$scenarioFee&&$recorded['data']['payout']['bank_api_verified']===false&&$recorded['data']['bank_transfer_initiated']===false);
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

    $o=DB::table('finance_orders')->find($oid);
    $f=\App\Support\FixedBookingFee::fromSnapshot(json_decode($o->pricing_snapshot,true));
    $check('Fixed fee survives agreement, evidence, verified credit and final clinic confirmation',
       $f['gross_satang']===$scenarioGross&&$f['fee_satang']===$scenarioFee&&$f['net_satang']===($scenarioGross-$scenarioFee)
       &&(int)$o->commission_satang===$scenarioFee&&(int)$o->clinic_payable_satang===($scenarioGross-$scenarioFee)
       &&DB::table('finance_manual_clinic_payouts')->where('id',$payoutId)->value('status')==='clinic_confirmed_received');
    $check('Fee is attached to booking and payment notifications',
       DB::table('booking_flow_events')->where('kind','terms_accepted')->where('booking_id',$booking)->get()
          ->contains(fn($e)=>isset(json_decode($e->details,true)['clinic_fee']))
       &&DB::table('finance_order_events')->where('action','bank_credit_manually_verified')->where('finance_order_id',$oid)->get()
          ->contains(fn($e)=>isset(json_decode($e->after_values,true)['clinic_fee'])));
    $report['fee_journey']=['gross_satang'=>$f['gross_satang'],'fee_satang'=>$f['fee_satang'],'net_satang'=>$f['net_satang'],'clinic_received'=>true];
    $report['result']=$report['failures']?'FAIL':'PASS';DB::disconnect('flow_test');
}catch(Throwable $e){$report['result']='TEST_STOPPED';$report['error_class']=get_class($e);$report['message']=$e->getMessage();}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit(($report['result']??'')==='PASS'?0:1);

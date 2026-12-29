<?php
// No model queries, no migrations, no database writes.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Support\ClinicPresentation as Content;
use Illuminate\Validation\ValidationException;
function check($condition,$message) { if (!$condition) throw new RuntimeException($message); }
function rejected($input,$services=[]) {
    try { Content::validate($input,$services); } catch (ValidationException $e) { return true; }
    return false;
}
$offer=['id'=>'p1','name'=>'Test','price'=>990,'active'=>true,'normal_price'=>1500,'service_ids'=>['s1']];
$valid=Content::validate(['promotions'=>[$offer],'highlights'=>['aftercare'],'latitude'=>13.7,'longitude'=>100.5,'premium'=>true],[['id'=>'s1']]);
check(!array_key_exists('premium',$valid),'Unexpected badges retained.');
check(rejected(['highlights'=>['authenticReviews']]),'Fake review badge accepted.');
check(rejected(['latitude'=>13]),'Incomplete coordinate accepted.');
check(rejected(['latitude'=>91,'longitude'=>100]),'Latitude range not checked.');
check(rejected(['promotions'=>[array_replace($offer,['normal_price'=>900])]],[['id'=>'s1']]),'Invalid price accepted.');
check(rejected(['promotions'=>[$offer]]),'Unknown service accepted.');
check(rejected(['promotions'=>[array_replace($offer,['start_date'=>'2026-12-03','end_date'=>'2026-12-02'])]],[['id'=>'s1']]),'Date order not checked.');
check(rejected(['packages'=>[array_replace($offer,['service_ids'=>[],'sessions'=>0])]]),'Invalid sessions accepted.');
$today=now('Asia/Bangkok')->format('Y-m-d');
$items=[array_replace($offer,['id'=>'visible','start_date'=>$today,'end_date'=>$today]),array_replace($offer,['id'=>'hidden','active'=>false]),array_replace($offer,['id'=>'expired','end_date'=>'2000-01-01']),array_replace($offer,['id'=>'future','start_date'=>'2999-01-01'])];
$items[] = array_replace($offer, ['id'=>'pending','_moderation'=>['state'=>'pending']]);
$items[] = array_replace($offer, ['id'=>'rejected','_moderation'=>['state'=>'rejected']]);
$items[] = array_replace($offer, ['id'=>'missing_service','service_ids'=>['missing']]);
$items[0]['_moderation'] = ['state'=>'approved'];
$public=Content::publicContent(json_encode([
    'services'=>[['id'=>'s1','name'=>'Test service','active'=>true,'_moderation'=>['state'=>'approved']]],
    'presentation'=>['promotions'=>$items]
]));
check(array_column($public['presentation']['promotions'],'id')===['visible'],'Public visibility filter failed.');
$both=Content::validate(['promotions'=>[$offer,array_replace($offer,['id'=>'p2'])]],[['id'=>'s1']]);
check(count($both['promotions'])===2,'Same service cannot be linked to separate offers.');
$package=array_replace($offer,['sessions'=>3,'gallery'=>['new:0'],'details'=>['components'=>[['id'=>'s1','sessions'=>3,'interval_months'=>1,'required'=>true]],'valid_months'=>6,'refund_policy'=>'Uploaded refund policy']]);
$checked=Content::validate(['packages'=>[$package]],[['id'=>'s1']]);
check($checked['packages'][0]['details']['refund_policy']==='Uploaded refund policy','Original form details lost.');
check(rejected(['packages'=>[array_replace($package,['details'=>['components'=>[['id'=>'unknown','sessions'=>3,'interval_months'=>1,'required'=>true]]]])]],[['id'=>'s1']]),'Foreign service component accepted.');
echo "Clinic content checks passed (no database writes).\n";

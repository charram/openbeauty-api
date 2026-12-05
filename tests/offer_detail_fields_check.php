<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Support\ClinicPresentation;
$details=['result_time'=>'Clinic supplied result time','longevity'=>'Clinic supplied duration','reason_1_title'=>'Clinic supplied highlight','reason_1_body'=>'Clinic supplied explanation'];
$result=ClinicPresentation::validate(['promotions'=>[['id'=>'actual','name'=>'Actual','price'=>699,'active'=>true,'details'=>$details]]],[]);
foreach($details as $key=>$value){if(($result['promotions'][0]['details'][$key]??null)!==$value){throw new RuntimeException('Field was not retained: '.$key);}}
try{
    ClinicPresentation::validate(['promotions'=>[['id'=>'actual','name'=>'Actual','price'=>699,'active'=>true,'details'=>['reason_1_title'=>str_repeat('x',256)]]]],[]);
    throw new RuntimeException('Oversized highlight accepted');
}catch(\Illuminate\Validation\ValidationException $e){}
echo "Offer detail validation passed; no database writes.\n";

<?php
namespace App\Support;
final class ManualTransferSupport {
    public static function account(): ?array {
        if(BookingFlow::enabled()) {
            $issuer=BookingDocuments::issuer();$v=$issuer?json_decode($issuer->profile,true):[];
            $enabled=($v['manual_payment_enabled']??false)===true;
            $name=trim((string)($v['bank_account_name']??''));$number=trim((string)($v['bank_account_number']??''));
        } else {
            $enabled=config('finance_manual.enabled')===true;
            $name=trim((string)config('finance_manual.account_name'));$number=trim((string)config('finance_manual.account_number'));
        }
        return $enabled&&$name!==''&&preg_match('/^[0-9]{6,20}$/D',$number)?['bank'=>'KASIKORN','account_name'=>$name,'account_number'=>$number]:null;
    }
}

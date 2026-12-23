<?php
namespace App\Support;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
final class PromptPayControl {
    public static function state(): ?object {
        return Schema::hasTable('promptpay_control') ? DB::table('promptpay_control')->where('id',1)->first() : null;
    }
    public static function recipientMatches(): bool {
        $account=ManualTransferSupport::account();
        $issuer=BookingDocuments::issuer();
        $profile=$issuer?json_decode($issuer->profile,true):[];
        $tax=(string)($profile['tax_id']??'');
        return $account && preg_match('/^[0-9]{13}$/D',$tax) && hash_equals((string)config('promptpay_qr.verified_tax_id'),$tax) && hash_equals((string)config('promptpay_qr.verified_account'),$account['account_number']);
    }
    public static function ready(): bool {
        return config('promptpay_qr.enabled')===true && BookingFlow::enabled() && Schema::hasTable('finance_transfer_evidence') && Schema::hasTable('finance_bank_receipts') && self::recipientMatches();
    }
    public static function enabled(): bool {
        return (bool)(self::state()?->enabled??false) && self::ready();
    }
    public static function status(): array {
        $row=self::state();
        return ['schema_ready'=>$row!==null,'enabled'=>(bool)($row?->enabled??false),'version'=>(int)($row?->version??0),'server_ready'=>self::ready(),'available'=>self::enabled(),'automatic_verification'=>false];
    }
}

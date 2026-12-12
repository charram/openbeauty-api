<?php
namespace App\Support;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Crypt;
final class ClinicPayoutAccounts {
    public static function ready(): void {abort_unless(Schema::hasTable('clinic_payout_accounts'),503,'clinic_bank_schema_required');}
    public static function latest(int $clinic): ?object {
        self::ready();return DB::table('clinic_payout_accounts')->where('clinic_id',$clinic)->orderByDesc('version')->first();
    }
    public static function privateProfile(int $clinic): array {
        $row=self::latest($clinic);
        return ['contract_version'=>1,'clinic_id'=>$clinic,'configured'=>$row!==null,'version'=>(int)($row->version??0),
            'profile'=>$row?json_decode(Crypt::decryptString($row->encrypted_profile),true,512,JSON_THROW_ON_ERROR):null,
            'bank_verification_status'=>'not_verified','payout_connected'=>false,
            'updated_at'=>$row?\Carbon\CarbonImmutable::parse($row->created_at,'UTC')->toIso8601String():null,
            'financial_records_changed'=>false];
    }
    public static function summary(int $clinic): array {
        $ready=Schema::hasTable('clinic_payout_accounts');$row=$ready?self::latest($clinic):null;
        $profile=$row?json_decode(Crypt::decryptString($row->encrypted_profile),true,512,JSON_THROW_ON_ERROR):[];
        return ['schema_ready'=>$ready,'configured'=>$row!==null,'version'=>(int)($row->version??0),
            'bank_name'=>$profile['bank_name']??null,'account_name'=>$profile['account_name']??null,
            'account_last4'=>$row->account_last4??null,'bank_verification_status'=>'not_verified','payout_connected'=>false];
    }
}

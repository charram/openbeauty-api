<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\ClinicPayoutAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
final class ClinicPayoutAccountController extends Controller {
    private function json(array $data){return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','no-store, private');}
    public function show(Request $r,int $clinic){
        BookingFlow::user($r,'clinic',$clinic);
        if($r->all())throw ValidationException::withMessages(['request'=>'unsupported_fields']);
        return $this->json(ClinicPayoutAccounts::privateProfile($clinic));
    }
    public function ownerShow(Request $r,int $clinic){
        BookingFlow::user($r,'owner');Clinic::findOrFail($clinic);
        if($r->all())throw ValidationException::withMessages(['request'=>'unsupported_fields']);
        return $this->json(ClinicPayoutAccounts::privateProfile($clinic));
    }
    public function save(Request $r,int $clinic){
        $actor=BookingFlow::user($r,'clinic',$clinic);ClinicPayoutAccounts::ready();
        if(array_diff(array_keys($r->all()),['version','bank_name','account_name','account_number','branch']))throw ValidationException::withMessages(['request'=>'unsupported_fields']);
        $d=$r->validate(['version'=>['required','integer','min:0'],'bank_name'=>['required','string','max:100'],
            'account_name'=>['required','string','max:255'],'account_number'=>['required','string','regex:/^[0-9]{6,20}$/D'],
            'branch'=>['nullable','string','max:255']]);
        DB::transaction(function()use($r,$clinic,$actor,$d){
            Clinic::whereKey($clinic)->lockForUpdate()->firstOrFail();BookingFlow::user($r,'clinic',$clinic);
            $old=ClinicPayoutAccounts::latest($clinic);abort_unless((int)($old->version??0)===(int)$d['version'],409,'clinic_bank_changed');
            $profile=$d;unset($profile['version']);
            DB::table('clinic_payout_accounts')->insert(['clinic_id'=>$clinic,'version'=>(int)($old->version??0)+1,
                'encrypted_profile'=>Crypt::encryptString(json_encode($profile,JSON_THROW_ON_ERROR)),
                'account_last4'=>substr($d['account_number'],-4),'updated_by'=>$actor->id,'created_at'=>now()->utc()]);
        });
        return $this->json(ClinicPayoutAccounts::privateProfile($clinic));
    }
}

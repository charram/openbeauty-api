<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Support\PromptPayControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
final class PromptPayControlController extends Controller {
    public function show() { return response()->json(['success'=>true,'data'=>PromptPayControl::status()])->header('Cache-Control','no-store, private'); }
    public function save(Request $r) {
        $data=$r->validate(['enabled'=>['required','boolean'],'version'=>['required','integer','min:0']]);
        abort_unless(Schema::hasTable('promptpay_control') && Schema::hasTable('platform_activity_events'),503,'control_not_ready');
        DB::transaction(function() use($data,$r){
            $row=DB::table('promptpay_control')->where('id',1)->lockForUpdate()->first();
            abort_unless($row && (int)$row->version===(int)$data['version'],409,'control_changed');
            $enabled=(bool)$data['enabled'];
            abort_if($enabled && !PromptPayControl::ready(),503,'recipient_or_server_not_ready');
            DB::table('promptpay_control')->where('id',1)->update(['enabled'=>$enabled,'version'=>(int)$row->version+1]);
            \App\Support\PlatformActivity::record((int)$r->user()->id,1,'finance.promptpay.'.($enabled?'on':'off'));
        },3);
        return $this->show();
    }
}

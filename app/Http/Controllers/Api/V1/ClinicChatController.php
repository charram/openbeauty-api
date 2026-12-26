<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\CommunitySafety;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ClinicChatController extends Controller
{
    public function customer(Request $request, Clinic $clinic): JsonResponse
    {
        $actor = BookingFlow::user($request, 'customer');
        abort_unless($clinic->is_active, 404);

        return $this->thread($request, (int) $clinic->id, (int) $actor->id, 'customer');
    }

    public function clinic(Request $request, Clinic $clinic, int $customer): JsonResponse
    {
        BookingFlow::user($request, 'clinic', (int) $clinic->id);
        $this->ready();
        abort_unless($this->messages((int) $clinic->id, $customer)->exists(), 404);

        return $this->thread($request, (int) $clinic->id, $customer, 'clinic');
    }

    public function inbox(Request $request, Clinic $clinic): JsonResponse
    {
        BookingFlow::user($request, 'clinic', (int) $clinic->id);
        $this->ready();
        $input = $request->validate(['page' => ['sometimes','integer','min:1']]);
        $latest = DB::table('clinic_chat_messages')->where('clinic_id', $clinic->id)
            ->groupBy('customer_id')->selectRaw('MAX(id) as message_id');
        $page = DB::table('clinic_chat_messages as m')
            ->joinSub($latest, 'latest', fn ($join) => $join->on('latest.message_id', '=', 'm.id'))
            ->join('users as u', 'u.id', '=', 'm.customer_id')
            ->orderByDesc('m.id')->paginate(30, ['m.customer_id','u.name','m.message','m.created_at','m.moderation_hidden_at'], 'page', $input['page'] ?? 1);
        return $this->response(['threads' => array_map(function($row) { if ($row->moderation_hidden_at !== null) $row->message = '[removed]'; unset($row->moderation_hidden_at); return $row; }, $page->items()), 'has_more' => $page->hasMorePages()]);
    }

    private function thread(Request $request, int $clinic, int $customer, string $sender): JsonResponse
    {
        $this->ready();
        CommunitySafety::ready();
        $query = $this->messages($clinic, $customer);
        if ($request->isMethod('post')) {
            $request->merge(['message' => is_string($request->input('message')) ? trim($request->input('message')) : null]);
            $data = $request->validate([
                'message' => ['required','string','max:2000'],
                'request_key' => ['required','string','regex:/^[a-zA-Z0-9_-]{1,100}$/'],
                'terms_version' => ['nullable','string','max:40'],
            ]);
            DB::transaction(function() use ($request,$clinic,$customer,$sender,$data,$query) {
            abort_unless(DB::table('clinics')->where('id',$clinic)->lockForUpdate()->first(),404);
            abort_if(CommunitySafety::chatState($clinic,$customer,$sender)['chat_blocked'],409,'chat_blocked');
            CommunitySafety::requireTerms((int)$request->user()->id,$data['terms_version']??null);
            DB::table('clinic_chat_messages')->insertOrIgnore([
                'clinic_id' => $clinic, 'customer_id' => $customer,
                'sender' => $sender, 'request_key' => $data['request_key'],
                'message' => $data['message'], 'created_at' => now()->utc(),
            ]);
            $saved = (clone $query)->where('sender', $sender)->where('request_key', $data['request_key'])->first();
            abort_unless($saved && $saved->message === $data['message'], 409, 'chat_request_conflict');
            },3);
        }
        $cursor = $request->validate(['before' => ['sometimes','integer','min:1']])['before'] ?? null;
        if ($cursor !== null) $query->where('id', '<', $cursor);
        $rows = $query->orderByDesc('id')->limit(51)->get(['id','sender','message','created_at','moderation_hidden_at']);

        return $this->response([
            'messages' => $rows->take(50)->reverse()->map(function($row) {
                $row->hidden=$row->moderation_hidden_at!==null;
                if ($row->hidden) $row->message='[removed]';
                unset($row->moderation_hidden_at);
                return $row;
            })->values(),
            ...CommunitySafety::chatState($clinic,$customer,$sender),
            'terms_accepted'=>CommunitySafety::accepted((int)$request->user()->id),
            'has_older' => $rows->count() > 50,
        ]);
    }

    private function messages(int $clinic, int $customer)
    {
        return DB::table('clinic_chat_messages')->where('clinic_id', $clinic)->where('customer_id', $customer);
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('clinic_chat_messages'), 503, 'clinic_chat_not_ready');
        CommunitySafety::ready();
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true,'data' => $data])->header('Cache-Control','no-store, private');
    }
}

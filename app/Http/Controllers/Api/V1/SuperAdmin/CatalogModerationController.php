<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\ClinicCatalogModeration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CatalogModerationController extends Controller
{
    public function update(Request $request, Clinic $clinic): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $input = $request->validate([
            'kind' => ['required', Rule::in(ClinicCatalogModeration::KINDS)],
            'item_id' => ['required','string','max:100'],
            'decision' => ['required','in:approved,rejected'],
            'note' => ['nullable','string','max:500'],
            'version' => ['required','integer','min:0'],
        ]);
        $result = DB::transaction(function () use ($clinic, $input, $actor) {
            $row = Clinic::whereKey($clinic->id)->lockForUpdate()->firstOrFail();
            abort_if((int) $row->content_version !== (int) $input['version'], 409, 'clinic_changed');
            $raw = $row->upload_content;
            $content = is_array($raw) ? $raw : json_decode($raw ?? '{}', true);
            abort_unless(is_array($content), 404);
            $items = ClinicCatalogModeration::items($content, $input['kind']);
            $found = false;
            foreach ($items as &$item) {
                if ((string) ($item['id'] ?? '') !== $input['item_id']) continue;
                $item['_moderation'] = [
                    'state' => $input['decision'],
                    'note' => $input['note'] ?? null,
                    'by' => $actor->id,
                    'at' => now()->utc()->toIso8601String(),
                ];
                $found = true;
                break;
            }
            unset($item);
            abort_unless($found, 404, 'catalog_item_not_found');
            ClinicCatalogModeration::replace($content, $input['kind'], $items);
            $row->upload_content = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $row->content_version = (int) $row->content_version + 1;
            $row->save();
            \App\Support\PlatformActivity::record((int) $actor->id, (int) $row->id, 'catalog.'.$input['kind'].'.'.$input['decision']);

            return [
                'clinic_id' => (int) $row->id, 'item_id' => $input['item_id'],
                'state' => $input['decision'], 'version' => (int) $row->content_version,
            ];
        }, 3);

        return response()->json(['success' => true, 'data' => $result])->header('Cache-Control','no-store, private');
    }
}

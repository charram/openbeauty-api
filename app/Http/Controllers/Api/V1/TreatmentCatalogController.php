<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TreatmentCatalogController extends Controller
{
    private const CATEGORIES = [
        'botox' => ['botox', 'botulinum', 'โบท็อก', 'โบทอก'],
        'filler' => ['filler', 'ฟิลเลอร์'],
        'nose' => ['nose', 'rhinoplasty', 'จมูก'],
        'eyes' => ['eyes', 'eyelid', 'blepharoplasty', 'ตาสองชั้น', 'หนังตา', 'ดวงตา'],
        'face' => ['face', 'facial', 'ใบหน้า'],
        'lips' => ['lip', 'ริมฝีปาก', 'ปากกระจับ'],
        'lifting' => ['lifting', 'lift', 'ยกกระชับ', 'ร้อยไหม'],
        'body' => ['body', 'รูปร่าง', 'สัดส่วน', 'ผิวกาย'],
        'skin' => ['skin', 'facial', 'ผิว', 'ใบหน้า', 'สิว'],
        'laser' => ['laser', 'เลเซอร์', 'เลเซอ'],
        'hifu' => ['hifu', 'ไฮฟู'],
        'liposuction' => ['liposuction', 'ดูดไขมัน'],
        'hair' => ['hair', 'scalp', 'ปลูกผม', 'หนังศีรษะ', 'เส้นผม', 'ผมร่วง', 'กำจัดขน'],
        'dental' => ['dental', 'dentistry', 'orthodont', 'ทันต', 'ทำฟัน', 'จัดฟัน'],
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate([
            'category' => ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $category = $input['category'];
        $configured = Schema::hasTable('service_categories')
            ? DB::table('service_categories')->pluck('is_active', 'slug')->all() : [];
        $keys = array_values(array_unique([...array_keys(self::CATEGORIES), ...array_keys($configured)]));
        abort_unless(in_array($category, ['all', 'popular', ...$keys], true), 422, 'unknown_category');
        $inactive = array_keys(array_filter($configured, static fn ($active) => !(bool) $active));
        $query = DB::table('clinics')
            ->crossJoin(DB::raw("LATERAL jsonb_array_elements(CASE
                WHEN jsonb_typeof(clinics.upload_content::jsonb->'services') = 'array'
                THEN clinics.upload_content::jsonb->'services' ELSE '[]'::jsonb END)
                WITH ORDINALITY AS uploaded(service, position)"))
            ->where('clinics.is_active', true)
            ->whereRaw("coalesce(uploaded.service->'_moderation'->>'state', 'legacy') in ('legacy', 'approved')")
            ->whereRaw("coalesce(uploaded.service->>'active', 'true') <> 'false'")
            ->whereRaw("nullif(uploaded.service->>'id', '') IS NOT NULL")
            ->whereRaw("nullif(uploaded.service->>'name', '') IS NOT NULL");

        $categoryKey = DB::raw("lower(trim(coalesce(nullif(uploaded.service->>'category_key', ''), uploaded.service->>'category', '')))");
        if ($inactive !== []) {
            $query->whereNotIn($categoryKey, $inactive);
        }
        if (in_array($category, $inactive, true)) {
            $query->whereRaw('1 = 0');
        }
        if (in_array($category, $keys, true)) {
            $query->where(function ($match) use ($category, $categoryKey, $keys) {
                $match->where($categoryKey, '=', $category);
                if (!isset(self::CATEGORIES[$category])) {
                    return;
                }
                $match->orWhere(function ($legacy) use ($category, $categoryKey, $keys) {
                        $legacy->whereNotIn($categoryKey, $keys)
                            ->where(function ($keywords) use ($category) {
                                foreach (self::CATEGORIES[$category] as $term) {
                                    $keywords->orWhereRaw(
                                        "concat_ws(' ', uploaded.service->>'category', uploaded.service->>'name', uploaded.service->>'name_en') ILIKE ?",
                                        ['%'.$term.'%']
                                    );
                                }
                            });
                    });
            });
        }
        if ($category === 'popular') {
            $query->orderByDesc('clinics.review_count')->orderByDesc('clinics.rating');
        }
        $rows = $query->orderBy('clinics.name')->orderBy('clinics.id')->orderBy('uploaded.position')
            ->paginate(16, [
                'clinics.id as clinic_id', 'clinics.name as clinic_name',
                'clinics.logo', 'clinics.cover_image', 'clinics.district', 'clinics.province',
                DB::raw("clinics.upload_content::jsonb->'settings'->>'currency' AS currency"),
                DB::raw('uploaded.service::text AS service_json'),
            ], 'page', $input['page'] ?? 1);

        return response()->json(['success' => true, 'data' => [
            'items' => $rows->getCollection()->map(static function ($row) {
                $service = json_decode($row->service_json, true, 512, JSON_THROW_ON_ERROR);

                return [
                    'clinic' => [
                        'id' => (int) $row->clinic_id, 'name' => $row->clinic_name,
                        'logo' => $row->logo, 'cover_image' => $row->cover_image,
                        'district' => $row->district, 'province' => $row->province,
                        'upload_content' => ['settings' => ['currency' => $row->currency]],
                    ],
                    'service' => array_intersect_key($service, array_flip([
                        'id','name','name_en','category','price','normal_price','duration',
                        'description','terms','features','image',
                    ])),
                ];
            })->values()->all(),
            'page' => $rows->currentPage(),
            'has_more' => $rows->hasMorePages(),
        ]]);
    }
}

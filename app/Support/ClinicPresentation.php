<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/** Content only. It cannot grant verification, Premium or payment status. */
final class ClinicPresentation
{
    public const HIGHLIGHTS = ['specialistDoctors', 'modernEquipment', 'aftercare'];

    public static function publicContent($raw): array
    {
        $content = is_array($raw) ? $raw : (json_decode($raw ?? '{}',true) ?: []);
        if (!is_array($content)) $content = [];
        $today = now('Asia/Bangkok')->format('Y-m-d');
        foreach (['promotions','packages'] as $kind) {
            $items = $content['presentation'][$kind] ?? [];
            $content['presentation'][$kind] = array_values(array_filter($items, static function ($item) use ($today) {
                return ($item['active'] ?? false) &&
                    (empty($item['start_date']) || $item['start_date'] <= $today) &&
                    (empty($item['end_date']) || $item['end_date'] >= $today);
            }));
        }
        return $content;
    }

    public static function validate(array $input, array $services): array
    {
        $serviceIds = array_column($services, 'id');
        $rules = [
            'highlights' => ['sometimes','array','max:3'],
            'highlights.*' => ['string', 'distinct', Rule::in(self::HIGHLIGHTS)],
            'latitude' => ['nullable','numeric','between:-90,90'],
            'longitude' => ['nullable','numeric','between:-180,180'],
            'map_url' => ['nullable','url:https','max:2000'],
            'travel' => ['nullable','string','max:2000'],
            'branch_logo' => ['nullable','string','max:2000'],
            'map_image' => ['nullable','string','max:2000'],
            'video' => ['nullable','string','max:2000'],
            'video_caption' => ['nullable','string','max:500'],
            'gallery_order' => ['sometimes','array','max:20'],
            'gallery_order.*' => ['string','max:2000','distinct'],
            'gallery_captions' => ['sometimes','array','max:40'],
            'gallery_captions.*' => ['nullable','string','max:500'],
            'promotions' => ['sometimes','array','max:20'],
            'packages' => ['sometimes','array','max:20'],
        ];
        foreach (['promotions','packages'] as $kind) {
            $prefix = $kind.'.*.';
            $rules += [
                $prefix.'id' => ['required','string','regex:/^[a-zA-Z0-9_-]{1,100}$/','distinct'],
                $prefix.'name' => ['required','string','max:255'],
                $prefix.'name_en' => ['nullable','string','max:255'],
                $prefix.'description' => ['nullable','string','max:10000'],
                $prefix.'price' => ['required','numeric','min:0'],
                $prefix.'normal_price' => ['nullable','numeric','min:0'],
                $prefix.'terms' => ['nullable','string','max:5000'],
                $prefix.'image' => ['nullable','string','max:2000'],
                $prefix.'active' => ['required','boolean'],
                $prefix.'start_date' => ['nullable','date_format:Y-m-d'],
                $prefix.'end_date' => ['nullable','date_format:Y-m-d'],
                $prefix.'service_ids' => ['sometimes','array','max:50'],
                $prefix.'service_ids.*' => ['string','distinct',Rule::in($serviceIds)],
            ];
            if ($kind === 'packages') {
                $rules[$prefix.'sessions'] = ['required','integer','min:1','max:1000'];
                $rules[$prefix.'valid_days'] = ['nullable','integer','min:1','max:3650'];
            }
        }
        $data = validator($input, $rules)->validate();
        foreach ($data['gallery_captions'] ?? [] as $key => $caption) {
            validator(['key'=>$key,'caption'=>$caption],['key'=>['string','max:2000'],'caption'=>['nullable','string','max:500']])->validate();
        }
        // Filter even nested keys: the presentation cannot carry arbitrary badges.
        $data = array_intersect_key($data, array_flip([
            'highlights','latitude','longitude','map_url','travel','branch_logo','map_image',
            'video','video_caption','gallery_order','gallery_captions','promotions','packages',
        ]));
        foreach (['promotions','packages'] as $kind) {
            foreach ($data[$kind] ?? [] as $i => $item) {
                $v = validator($item, [
                    'end_date' => ['nullable', 'after_or_equal:'.($item['start_date'] ?? '1900-01-01')],
                    'normal_price' => ['nullable','numeric','gte:price'],
                    'price' => ['required','numeric','min:0'],
                ]);
                if ($v->fails()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'presentation.'.$kind.'.'.$i => $v->errors()->all(),
                    ]);
                }
                $allowed = ['id','name','name_en','description','price','normal_price','terms','image',
                    'active','start_date','end_date','service_ids'];
                if ($kind === 'packages') array_push($allowed,'sessions','valid_days');
                $data[$kind][$i] = array_intersect_key($item,array_flip($allowed));
            }
        }
        if ((($data['latitude'] ?? null) === null) !== (($data['longitude'] ?? null) === null)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'presentation.latitude' => 'Provide both latitude and longitude.',
            ]);
        }
        return $data;
    }
}

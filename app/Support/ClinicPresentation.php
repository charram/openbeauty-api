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
        $services = array_values(array_filter(ClinicCatalogModeration::items($content, 'services'),
            [ClinicCatalogModeration::class, 'isPublic']));
        $liveServiceIds = array_map('strval', array_column($services, 'id'));
        $content['services'] = array_map([ClinicCatalogModeration::class, 'withoutMetadata'], $services);
        $clock = now('Asia/Bangkok');
        $today = $clock->format('Y-m-d');
        $minute = $clock->format('H:i');
        foreach (['promotions','packages'] as $kind) {
            $items = ClinicCatalogModeration::items($content, $kind);
            $visible = array_values(array_filter($items, static function ($item) use ($today, $liveServiceIds, $minute, $kind) {
                return ClinicCatalogModeration::isPublic($item) && ($item['active'] ?? false)
                    && self::validPublicSchedule($item)
                    && is_numeric($item['price'] ?? null) && (float)$item['price'] >= 0
                    && is_array($item['service_ids'] ?? [])
                    && array_diff(array_map('strval', $item['service_ids'] ?? []), $liveServiceIds) === []
                    && (empty($item['start_date']) || $item['start_date'] <= $today)
                    && (empty($item['end_date']) || $item['end_date'] >= $today)
                    && ($kind !== 'promotions' ||
                        ((($item['start_date'] ?? null) !== $today || empty($item['start_time']) || $minute >= $item['start_time']) &&
                         (($item['end_date'] ?? null) !== $today || empty($item['end_time']) || $minute < $item['end_time'])));
            }));
            $content['presentation'][$kind] = array_map(static function ($item) use ($kind) {
                $item = ClinicCatalogModeration::withoutMetadata($item);
                if ($kind === 'promotions') {
                    foreach (['start', 'end'] as $edge) {
                        $date = $item[$edge.'_date'] ?? null;
                        $time = $item[$edge.'_time'] ?? null;
                        $item[$edge.'_at'] = null;
                        if ($date) {
                            $at = new \DateTimeImmutable($date.' '.($time ?: '00:00'), new \DateTimeZone('Asia/Bangkok'));
                            if ($edge === 'end' && !$time) $at = $at->modify('+1 day');
                            $item[$edge.'_at'] = $at->format(DATE_ATOM);
                        }
                    }
                    $item['status'] = 'active';
                    $normal = $item['normal_price'] ?? null;
                    $price = $item['price'] ?? null;
                    $item['discount_percent'] = is_numeric($normal) && is_numeric($price) && $normal > 0 && $normal > $price
                        ? (int) round(($normal - $price) / $normal * 100) : null;
                }
                return $item;
            }, $visible);
        }
        return $content;
    }

    private static function validPublicSchedule(array $item): bool
    {
        foreach (['start','end'] as $edge) {
            $date=$item[$edge.'_date']??null;
            $time=$item[$edge.'_time']??null;
            if ($date !== null && $date !== '') {
                if (!is_string($date)) return false;
                $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('Asia/Bangkok'));
                if (!$parsed || $parsed->format('Y-m-d')!==$date) return false;
            }
            if ($time !== null && $time !== '') {
                if (!$date || !is_string($time) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)) return false;
            }
        }
        return empty($item['start_date']) || empty($item['end_date']) || $item['start_date'] <= $item['end_date'];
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
                $prefix.'gallery' => ['sometimes','array','max:20'],
                $prefix.'gallery.*' => ['string','max:2000'],
                $prefix.'details' => ['sometimes','array'],
                $prefix.'active' => ['required','boolean'],
                $prefix.'start_date' => ['nullable','date_format:Y-m-d'],
                $prefix.'end_date' => ['nullable','date_format:Y-m-d'],
                $prefix.'service_ids' => ['sometimes','array','max:50'],
                $prefix.'service_ids.*' => ['string',Rule::in($serviceIds)],
            ];
            if ($kind === 'promotions') {
                foreach (['start', 'end'] as $edge) {
                    $rules[$prefix.$edge.'_time'] = ['nullable', 'date_format:H:i'];
                    $rules[$prefix.$edge.'_date'][] = 'required_with:'.$prefix.$edge.'_time';
                }
            }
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
                    'service_ids.*'=>['string','distinct',Rule::in($serviceIds)],
                    'gallery.*'=>['string','max:2000','distinct'],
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
                    'active','start_date','end_date','service_ids','gallery','details'];
                if ($kind === 'promotions') {
                    if (isset($item['start_date'], $item['end_date'], $item['end_time']) &&
                        $item['start_date'] === $item['end_date'] &&
                        ($item['start_time'] ?? '00:00') >= $item['end_time']) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'presentation.promotions.'.$i.'.end_time' => 'End time must be after start time.',
                        ]);
                    }
                    array_push($allowed, 'start_time', 'end_time');
                }
                if ($kind === 'packages') array_push($allowed,'sessions','valid_days');
                if (isset($item['details'])) {
                    $item['details'] = validator($item['details'],[
                        'result_time'=>['nullable','string','max:255'],
                        'longevity'=>['nullable','string','max:255'],
                        'reason_1_title'=>['nullable','string','max:255'],
                        'reason_1_body'=>['nullable','string','max:255'],
                        'reason_2_title'=>['nullable','string','max:255'],
                        'reason_2_body'=>['nullable','string','max:255'],
                        'reason_3_title'=>['nullable','string','max:255'],
                        'reason_3_body'=>['nullable','string','max:255'],
                        'reason_4_title'=>['nullable','string','max:255'],
                        'reason_4_body'=>['nullable','string','max:255'],
                        'code'=>['nullable','string','max:100'],'category'=>['nullable','string','max:255'],
                        'category_key'=>['nullable','string','max:100'],'suitable_key'=>['nullable','string','max:100'],
                        'aftercare_key'=>['nullable','string','max:100'],'package_age_key'=>['nullable','string','max:100'],
                        'duration'=>['nullable','string','max:100'],'suitable'=>['nullable','string','max:255'],
                        'aftercare'=>['nullable','string','max:255'],'package_age'=>['nullable','string','max:100'],
                        'include_vat'=>['sometimes','boolean'],'allow_installment'=>['sometimes','boolean'],
                        'allow_transfer'=>['sometimes','boolean'],'advance_booking'=>['sometimes','boolean'],
                        'is_promotion'=>['sometimes','boolean'],'booking_days'=>['nullable','integer','min:0','max:3650'],
                        'valid_months'=>['nullable','integer','min:1','max:120'],
                        'refund_policy'=>['nullable','string','max:5000'],
                        'components'=>['sometimes','array','max:50'],
                        'components.*.id'=>['required','string',Rule::in($serviceIds),'distinct'],
                        'components.*.sessions'=>['required','integer','min:1','max:1000'],
                        'components.*.interval_months'=>['required','integer','min:0','max:120'],
                        'components.*.required'=>['required','boolean'],
                    ])->validate();
                    foreach ($item['details']['components'] ?? [] as $j=>$component) $item['details']['components'][$j]=array_intersect_key($component,array_flip(['id','sessions','interval_months','required']));
                }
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

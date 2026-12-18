<?php

namespace App\Support;

final class ClinicCatalogModeration
{
    public const KINDS = ['services', 'packages', 'promotions'];

    public static function items(array $content, string $kind): array
    {
        $items = $kind === 'services'
            ? ($content['services'] ?? [])
            : ($content['presentation'][$kind] ?? []);

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    public static function replace(array &$content, string $kind, array $items): void
    {
        if ($kind === 'services') {
            $content['services'] = $items;
        } else {
            $content['presentation'][$kind] = $items;
        }
    }

    public static function state(array $item): string
    {
        $state = $item['_moderation']['state'] ?? null;
        return in_array($state, ['pending', 'approved', 'rejected'], true) ? $state : 'legacy';
    }

    public static function isPublic(array $item): bool
    {
        return in_array(self::state($item), ['legacy', 'approved'], true) && ($item['active'] ?? true);
    }

    public static function withoutMetadata(array $item): array
    {
        unset($item['_moderation']);
        return $item;
    }

    public static function prepare(array $new, array $current): array
    {
        foreach (self::KINDS as $kind) {
            $oldById = array_column(self::items($current, $kind), null, 'id');
            $updated = [];
            foreach (self::items($new, $kind) as $item) {
                $item = self::withoutMetadata($item);
                $previous = $oldById[$item['id'] ?? ''] ?? null;
                if ($previous !== null && self::sameContent($item, $previous)) {
                    if (isset($previous['_moderation'])) $item['_moderation'] = $previous['_moderation'];
                } else {
                    $item['_moderation'] = ['state' => 'pending', 'at' => now()->utc()->toIso8601String()];
                }
                $updated[] = $item;
            }
            self::replace($new, $kind, $updated);
        }
        return $new;
    }

    private static function sameContent(array $current, array $previous): bool
    {
        // Serialized editor values may change numeric types or omit empty fields.
        return self::normalize(self::withoutMetadata($current))
            === self::normalize(self::withoutMetadata($previous));
    }

    private static function normalize(array $value): array
    {
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) $item = self::normalize($item);
            if (!$list && ($item === null || $item === '' || $item === [])) {
                unset($value[$key]);
                continue;
            }
            if (in_array($key, ['price','normal_price','duration','sessions','valid_days'], true) && is_numeric($item)) {
                $item = (float) $item;
            }
            $value[$key] = $item;
        }
        if (!$list) ksort($value);
        return $value;
    }
}

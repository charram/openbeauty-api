<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ClinicPushControl
{
    public static function state(): ?object
    {
        return Schema::hasTable('clinic_push_control')
            ? DB::table('clinic_push_control')->where('id', 1)->first()
            : null;
    }

    public static function paused(): bool
    {
        return (bool) (self::state()?->paused ?? false);
    }

    public static function save(int $actor, bool $paused, int $version): void
    {
        abort_unless(Schema::hasTable('clinic_push_control'), 503, 'clinic_push_control_not_ready');
        DB::transaction(function () use ($actor, $paused, $version) {
            $scope = DB::table('clinic_push_control')->where('id', 1);
            $current = (clone $scope)->lockForUpdate()->first();
            abort_unless($current, 503, 'clinic_push_control_not_ready');
            if ((bool) $current->paused === $paused) return;
            abort_unless((int) $current->version === $version, 409, 'clinic_push_control_changed');
            $scope->update([
                'paused' => $paused,
                'version' => $version + 1,
                'updated_by' => $actor,
                'updated_at' => now(),
            ]);
            PlatformActivity::record($actor, 1, $paused ? 'clinic_push.paused' : 'clinic_push.resumed');
        }, 3);
    }
}

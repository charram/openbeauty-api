<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PlatformActivity
{
    public static function record(int $actor, int $subject, string $action): void
    {
        if (!Schema::hasTable('platform_activity_events')) {
            return;
        }
        DB::table('platform_activity_events')->insert([
            'actor_id' => $actor,
            'record_id' => $subject,
            'action' => $action,
            'created_at' => now(),
        ]);
    }
}

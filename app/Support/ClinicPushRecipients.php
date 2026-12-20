<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ClinicPushRecipients
{
    public static function eligible(): Builder
    {
        return DB::table('clinic_push_subscriptions')
            ->whereExists(function (Builder $session) {
                $session->selectRaw('1')->from('personal_access_tokens')
                    ->whereColumn('id', 'clinic_push_subscriptions.session_id')
                    ->where('tokenable_type', (new User())->getMorphClass())
                    ->whereColumn('tokenable_id', 'clinic_push_subscriptions.user_id')
                    ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));

                if ($expiration = config('sanctum.expiration')) {
                    $session->where('created_at', '>', now()->subMinutes((int) $expiration));
                }
            })
            ->whereExists(function (Builder $membership) {
                $membership->selectRaw('1')->from('clinic_user as m')
                    ->join('users as u', 'u.id', '=', 'm.user_id')
                    ->where('u.role', 'clinic_admin')
                    ->whereColumn('m.user_id', 'clinic_push_subscriptions.user_id')
                    ->whereColumn('m.clinic_id', 'clinic_push_subscriptions.clinic_id')
                    ->where('m.is_active', true);
            });
    }
}

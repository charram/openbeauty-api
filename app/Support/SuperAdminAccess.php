<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SuperAdminAccess
{
    public const USER_ID = 9;
    public const EMAIL = 'openbeauty.superadmin@gmail.com';

    public static function current(): ?object
    {
        return Schema::hasTable('platform_owner')
            ? DB::table('platform_owner')->where('id', 1)->first() : null;
    }

    public static function matches(?User $user, int $id, string $email): bool
    {
        return $user !== null && $user->isSuperAdmin() && (int) $user->getKey() === $id
            && strtolower((string) $user->email) === $email;
    }

    public static function allows(?User $user): bool
    {
        if (!$user?->isSuperAdmin()) return false;
        $owner = self::current();
        return self::matches($user, (int) ($owner?->user_id ?? self::USER_ID), $owner?->email ?? self::EMAIL);
    }
}

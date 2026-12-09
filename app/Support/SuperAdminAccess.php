<?php

namespace App\Support;

use App\Models\User;

final class SuperAdminAccess
{
    // Explicit owner account selected by the operator. These are identifiers, not secrets.
    public const USER_ID = 9;
    public const EMAIL = 'openbeauty.superadmin@gmail.com';

    public static function allows(?User $user): bool
    {
        return $user !== null
            && $user->isSuperAdmin()
            && (int) $user->getKey() === self::USER_ID
            && strtolower((string) $user->email) === self::EMAIL;
    }
}

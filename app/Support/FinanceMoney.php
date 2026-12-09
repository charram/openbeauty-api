<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class FinanceMoney
{
    // Existing booking decimal(12,2), represented as integer satang throughout finance.
    public static function fromBookingPrice(mixed $value): int
    {
        $text = (string) $value;
        if (!preg_match('/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/', $text, $matches)) {
            throw ValidationException::withMessages(['booking_id' => 'invalid_saved_booking_price']);
        }
        $satang = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
        if ($satang <= 0) {
            throw ValidationException::withMessages(['booking_id' => 'free_booking_does_not_require_payment']);
        }
        return $satang;
    }

    public static function commission(int $satang, int $basisPoints): int
    {
        if ($satang < 0 || $satang > 999999999999 || $basisPoints < 0 || $basisPoints > 10000) {
            throw new \InvalidArgumentException('Invalid finance amount or rate');
        }
        return intdiv($satang * $basisPoints + 5000, 10000);
    }
}

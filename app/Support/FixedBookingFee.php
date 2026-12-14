<?php
namespace App\Support;

/** Versioned per-booking fee. All monetary values are integer satang. */
final class FixedBookingFee {
    public static function quote(int $gross): array {
        if ($gross < 0) throw new \InvalidArgumentException('negative_gross');
        $fee=$gross<100000?0:($gross<500000?30000:50000);
        return ['policy'=>'fixed_booking_fee_v1','gross_satang'=>$gross,'fee_satang'=>$fee,
            'net_satang'=>$gross-$fee,'currency'=>'THB','basis'=>'per_booking_after_discount'];
    }
    public static function fromTerms(?array $terms): ?array {
        if (!is_array($terms)||!array_key_exists('clinic_fee',$terms)) return null;
        $fee=$terms['clinic_fee'];$gross=$terms['total_satang']??null;
        if(!is_int($gross)||!is_array($fee)||$fee!==self::quote($gross))
            throw new \RuntimeException('fixed_fee_snapshot_invalid');
        return $fee;
    }
    public static function fromSnapshot(?array $snapshot): ?array {
        return self::fromTerms($snapshot['agreement_terms']??null);
    }
}

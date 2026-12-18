<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FinanceRuntimeControl
{
    public static function state(): ?object
    {
        return Schema::hasTable('finance_runtime_control')
            ? DB::table('finance_runtime_control')->where('id', 1)->first()
            : null;
    }

    public static function feeEnabled(?object $state = null): bool
    {
        $configured = ($state ?? self::state())?->booking_fee_enabled;
        return $configured === null ? config('booking_fee.enabled', false) === true : (bool) $configured;
    }

    public static function checkoutPaused(): bool
    {
        return (bool) (self::state()?->gateway_checkout_paused ?? false);
    }

    public static function save(int $actor, string $field, bool $value, int $version): void
    {
        abort_unless(in_array($field, ['gateway_checkout_paused', 'booking_fee_enabled'], true), 422);
        abort_unless(Schema::hasTable('finance_runtime_control'), 503, 'finance_runtime_control_not_ready');
        DB::transaction(function () use ($actor, $field, $value, $version) {
            $scope = DB::table('finance_runtime_control')->where('id', 1);
            $row = (clone $scope)->lockForUpdate()->first();
            abort_unless($row, 503, 'finance_runtime_control_not_ready');
            abort_if((int) $row->version !== $version, 409, 'finance_runtime_control_changed');
            if ($row->{$field} !== null && (bool) $row->{$field} === $value) return;
            $scope->update([$field => $value, 'version' => $version + 1]);
            PlatformActivity::record($actor, 1, 'finance.'.$field.($value ? '.on' : '.off'));
        }, 3);
    }
}

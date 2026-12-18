<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\ClinicPushController;
use App\Models\User;
use App\Support\ClinicPushControl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;

final class DeliverClinicPush extends Command
{
    protected $signature = 'clinic:deliver-push';
    protected $description = 'Notify opted-in clinic browsers of new booking activity';

    public function handle(): int
    {
        if (!ClinicPushController::configured()) return self::SUCCESS;
        $messaging = (new Factory())->withServiceAccount(config('services.firebase.credentials'))->createMessaging();
        $devices = DB::table('clinic_push_subscriptions')->where(function ($query) {
            $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinute());
        })->orderBy('last_checked_at')->orderBy('id')->limit(100)->get();

        foreach ($devices as $device) {
            $row = DB::table('clinic_push_subscriptions')->where('id', $device->id)->where('updated_at', $device->updated_at);
            (clone $row)->update(['last_checked_at' => now()]);
            if (!$this->authorized($device)) {
                (clone $row)->delete();
                continue;
            }
            $booking = DB::table('booking_flow_events as e')
                ->join('clinic_booking_requests as b', 'b.id', '=', 'e.booking_id')
                ->where('b.clinic_id', $device->clinic_id)->where('e.id', '>', $device->booking_cursor)
                ->whereIn('e.kind', [
                    'booking_requested','terms_accepted','booking_cancelled','gateway_payment_captured',
                    'gateway_funds_available','gateway_payment_review','clinic_transfer_recorded','visit_review_submitted',
                ])->max('e.id');
            $finance = DB::table('finance_order_events as e')->join('finance_orders as o', 'o.id', '=', 'e.finance_order_id')
                ->where('o.clinic_id', $device->clinic_id)->where('e.id', '>', $device->finance_cursor)
                ->whereIn('e.action', ['bank_credit_manually_verified','transfer_evidence_rejected'])->max('e.id');
            if ($booking === null && $finance === null) continue;

            try {
                if (ClinicPushControl::paused()) break;
                if (!(clone $row)->exists() || !$this->authorized($device)) continue;
                $messaging->send(CloudMessage::fromArray([
                    'token' => Crypt::decryptString($device->encrypted_token),
                    'data' => ['kind' => 'clinic_activity'],
                    'webpush' => ['headers' => ['TTL' => '900', 'Topic' => 'open-beauty-clinic']],
                ]));
                (clone $row)->update([
                    'booking_cursor' => $booking ?? $device->booking_cursor,
                    'finance_cursor' => $finance ?? $device->finance_cursor,
                    'failures' => 0,
                ]);
            } catch (\Throwable $error) {
                $failures = min(10, (int) $device->failures + 1);
                (clone $row)->update(['failures' => $failures, 'last_checked_at' => now()->addMinutes($failures)]);
                Log::warning('Clinic push could not be sent', ['exception' => get_class($error)]);
            }
        }
        return self::SUCCESS;
    }

    private function authorized(object $device): bool
    {
        $session = DB::table('personal_access_tokens')->where('id', $device->session_id)
            ->where('tokenable_type', (new User())->getMorphClass())
            ->where('tokenable_id', $device->user_id)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        if ($expiration = config('sanctum.expiration')) {
            $session->where('created_at', '>', now()->subMinutes((int) $expiration));
        }
        return $session->exists() && DB::table('clinic_user as m')
            ->join('users as u','u.id','=','m.user_id')
            ->where('u.role','clinic_admin')->where('m.user_id',$device->user_id)
            ->where('m.clinic_id',$device->clinic_id)->where('m.is_active',true)->exists();
    }
}

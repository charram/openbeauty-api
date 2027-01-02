<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\Notification;

final class SendCustomerBookingPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public array $backoff = [30, 120];
    public const KINDS = ['terms_offered', 'terms_accepted', 'booking_rejected', 'booking_cancelled', 'visit_completed'];

    public function __construct(public int $userId, public string $eventKey)
    {
        $this->onConnection('database')->onQueue('customer-push')->afterCommit();
    }

    public function handle(): void
    {
        if (!config('customer_push.enabled')) {
            return;
        }

        $isReviewInvitation = str_starts_with($this->eventKey, 'visit_completed_');
        if ($isReviewInvitation) {
            $event = DB::table('booking_flow_events as e')
                ->join('clinic_booking_requests as b', 'b.id', '=', 'e.booking_id')
                ->where('e.event_key', $this->eventKey)
                ->where('e.kind', 'visit_completed')
                ->where('b.user_id', $this->userId)
                ->select('b.id')->first();
            if (!$event || DB::table('reviews')->where('booking_id', $event->id)->exists()) {
                return;
            }
        }

        $ownerType = (new User())->getMorphClass();
        $query = DB::table('customer_push_devices as d')
            ->join('personal_access_tokens as t', 't.id', '=', 'd.access_token_id')
            ->where('t.tokenable_type', $ownerType)
            ->where('t.tokenable_id', $this->userId)
            ->where(fn ($q) => $q->whereNull('t.expires_at')->orWhere('t.expires_at', '>', now()));
        if ($minutes = config('sanctum.expiration')) {
            $query->where('t.created_at', '>', now()->subMinutes((int) $minutes));
        }
        $tokens = $query->pluck('d.fcm_token')->all();
        if (!$tokens) {
            return;
        }

        try {
            $messaging = (new Factory())
                ->withServiceAccount(config('services.firebase.credentials'))
                ->createMessaging();
            $message = CloudMessage::new()
                ->withNotification(Notification::create('Open Beauty', $isReviewInvitation
                    ? 'ใช้บริการแล้วเป็นอย่างไรบ้าง? แตะเพื่อเขียนรีวิว'
                    : 'คุณมีอัปเดตการนัดหมายใหม่'))
                ->withData(['event_key' => $this->eventKey])
                ->withAndroidConfig(AndroidConfig::fromArray([
                    'priority' => 'high',
                    'ttl' => '3600s',
                    'notification' => [
                        'channel_id' => 'open_beauty_bookings',
                        'visibility' => 'private',
                        'tag' => $this->eventKey,
                    ],
                ]));
            foreach (array_chunk($tokens, 500) as $batch) {
                $report = $messaging->sendMulticast($message, $batch);
                $invalid = array_merge($report->invalidTokens(), $report->unknownTokens());
                if ($invalid) {
                    DB::table('customer_push_devices')->whereIn('token_hash', array_map(
                        fn (string $token) => hash('sha256', $token), $invalid
                    ))->delete();
                }
                if ($report->failures()->count() > count($invalid)) {
                    throw new \RuntimeException('FCM rejected one or more messages.');
                }
            }
        } catch (\Throwable) {
            // Avoid reporting token values or service-account details in queue logs.
            throw new \RuntimeException('Customer booking push delivery failed.');
        }
    }
}

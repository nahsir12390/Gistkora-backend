<?php

namespace App\Modules\Notifications;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class DeliverPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 75;

    public function __construct(public int $notification, public int $recipient)
    {
        $this->onConnection('database')->onQueue('push-notifications');
    }

    public function handle(NotificationInbox $inbox, NotificationPreferences $preferences, PushProvider $provider): void
    {
        if (! config('communications.push_enabled') || ! $preferences->get($this->recipient)['push']) {
            return;
        }
        $delay = 0;
        $devices = DB::table('push_devices')->where('user_id', $this->recipient)->limit(10)->pluck('id');
        Log::info('Push worker processing notice.', ['registered_devices' => $devices->count()]);
        foreach ($devices as $id) {
            $delay = max($delay, DB::transaction(fn () => $this->deliver($id, $inbox, $preferences, $provider)));
        }
        if ($delay > 0) {
            if ($this->attempts() >= $this->tries) {
                throw new \RuntimeException('Push retry budget exhausted.');
            }
            $this->release(max($delay, 60 * (2 ** max(0, $this->attempts() - 1))));
        }
    }

    private function deliver(int $id, NotificationInbox $inbox, NotificationPreferences $preferences, PushProvider $provider): int
    {
        $device = DB::table('push_devices')->where('id', $id)->where('user_id', $this->recipient)->lockForUpdate()->first();
        if ($device === null) {
            return 0;
        }
        $session = DB::table('personal_access_tokens')->where('id', $device->session_id)->first(['created_at', 'expires_at']);
        if ($session === null || ($session->expires_at !== null && now()->gte($session->expires_at))
            || now()->subMinutes(config('sanctum.expiration'))->gt($session->created_at)) {
            return 0;
        }
        $delivery = DB::table('push_deliveries')->where(['notification_id' => $this->notification, 'device_id' => $id]);
        $last = $delivery->first();
        if (($last && $last->outcome !== 'retry') || ! $preferences->get($this->recipient)['push']
            || ! $inbox->visible($this->recipient)->where('notice.id', $this->notification)->whereNull('notice.read_at')->exists()) {
            return 0;
        }
        try {
            $result = $provider->send(Crypt::decryptString($device->encrypted_token), $this->notification);
        } catch (DecryptException) {
            $result = new PushResult('invalid_token');
        }
        if ($result->outcome === 'invalid_token') {
            DB::table('push_devices')->where('id', $id)->delete();
            Log::info('Invalid push registration removed.', ['device' => $id]);

            return 0;
        }
        DB::table('push_deliveries')->updateOrInsert(['notification_id' => $this->notification, 'device_id' => $id],
            ['outcome' => $result->outcome, 'attempts' => ($last?->attempts ?? 0) + 1, 'updated_at' => now()]);
        if ($result->outcome === 'permanent_failure' || $result->outcome === 'not_configured') {
            Log::warning('Push delivery stopped.', ['outcome' => $result->outcome]);
        } else {
            Log::info('Push delivery result.', ['outcome' => $result->outcome]);
        }

        return $result->outcome === 'retry' ? max(1, $result->retryAfter) : 0;
    }
}

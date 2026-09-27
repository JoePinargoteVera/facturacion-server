<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

final class SendBusinessWebPush implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $notificationId) {}

    public function handle(): void
    {
        $notice = DB::table('business_notifications')->where('id', $this->notificationId)
            ->where('browser_push', true)->first();
        if (! $notice || ! config('services.web_push.public_key') || ! config('services.web_push.private_key')) return;

        $subscriptions = DB::table('web_push_subscriptions')
            ->where('company_id', $notice->company_id)->where('user_id', $notice->user_id)->get();
        if ($subscriptions->isEmpty()) return;

        $webPush = new WebPush(['VAPID' => [
            'subject' => config('services.web_push.subject'),
            'publicKey' => config('services.web_push.public_key'),
            'privateKey' => config('services.web_push.private_key'),
        ]], ['TTL' => 86400, 'contentType' => 'application/json']);
        $payload = json_encode(['title' => $notice->title, 'body' => $notice->body,
            'url' => '/notifications', 'id' => $notice->id], JSON_THROW_ON_ERROR);
        foreach ($subscriptions as $subscription) {
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $subscription->endpoint,
                'keys' => ['p256dh' => $subscription->p256dh, 'auth' => $subscription->auth],
            ]), $payload);
        }
        foreach ($webPush->flush() as $report) {
            if ($report->isSubscriptionExpired()) {
                DB::table('web_push_subscriptions')
                    ->where('endpoint_hash', hash('sha256', $report->getEndpoint()))->delete();
            }
        }
    }
}

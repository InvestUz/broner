<?php

namespace App\Domain\Notifications\Jobs;

use App\Domain\Notifications\Channels\ChannelSender;
use App\Domain\Notifications\Models\NotificationDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

class SendNotificationDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> seconds between attempts */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly int $deliveryId) {}

    public function handle(ChannelSender $sender): void
    {
        $delivery = NotificationDelivery::find($this->deliveryId);
        if (! $delivery || $delivery->status === 'sent') {
            return; // a retry after a successful send must not send again
        }

        $delivery->increment('attempts');
        try {
            $sender->send($delivery);
        } catch (Throwable $e) {
            $delivery->update(['last_error' => Str::limit($e->getMessage(), 250)]);
            throw $e; // let the queue retry with backoff
        }
        $delivery->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
    }

    public function failed(Throwable $e): void
    {
        NotificationDelivery::whereKey($this->deliveryId)->where('status', 'pending')
            ->update(['status' => 'failed', 'last_error' => Str::limit($e->getMessage(), 250)]);
    }
}

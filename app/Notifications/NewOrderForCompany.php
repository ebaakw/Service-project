<?php

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Channels\FcmChannel;
use App\Support\CompanyNotifiables;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class NewOrderForCompany extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order) {}

    /**
     * @return list<string|class-string>
     */
    public function via(object $notifiable): array
    {
        return ['database', FcmChannel::class];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $order = $this->order;

        return [
            'type' => 'new_order',
            'order_id' => $order->getKey(),
            'order_ulid' => $order->ulid,
            'order_number' => $order->order_number,
        ];
    }

    /**
     * @return array{title: string, body: string, data: array<string, mixed>}
     */
    public function toFcm(object $notifiable): array
    {
        $order = $this->order;

        return [
            'title' => 'New order',
            'body' => $order->order_number,
            'data' => [
                'type' => 'new_order',
                'order_id' => (string) $order->getKey(),
            ],
        ];
    }

    public static function notifyViewers(Order $order): void
    {
        $orderId = (int) $order->getKey();

        $dispatch = static function () use ($orderId): void {
            $fresh = Order::query()->find($orderId);
            if ($fresh === null) {
                return;
            }

            $recipients = CompanyNotifiables::orderViewers($fresh);
            if ($recipients->isEmpty()) {
                return;
            }

            NotificationFacade::send($recipients, new self($fresh));
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);

            return;
        }

        $dispatch();
    }
}

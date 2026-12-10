<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class BookingEscalatedToPlatform implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Order $order) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $order = $this->order;

        return [
            new PrivateChannel('company.'.$order->company_id),
            new PrivateChannel('order.'.$order->getKey()),
            new PrivateChannel('platform.orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'booking.escalated-to-platform';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $order = $this->order;

        return [
            'order_id' => $order->getKey(),
            'order_ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'company_id' => $order->company_id,
            'technician_id' => $order->technician_id,
            'status' => $order->status->value,
            'confirmation_state' => $order->confirmation_state?->value,
            'escalation_status' => $order->escalation_status?->value,
            'platform_escalated_at' => $order->platform_escalated_at?->toIso8601String(),
            'assigned_at' => $order->assigned_at?->toIso8601String(),
        ];
    }
}

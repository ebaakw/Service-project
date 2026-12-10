<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Events\OrderAwaitingAccept;
use App\Models\Order;
use App\Notifications\NewOrderForCompany;
use App\Notifications\OrderAssignedToTechnician;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class OrderAssignmentNotifier
{
    public function notifyPaidAssignment(Order $order): void
    {
        $order->refresh();

        if ($order->status !== OrderStatus::Assigned) {
            return;
        }

        $orderId = (int) $order->getKey();

        $dispatch = static function () use ($orderId): void {
            $fresh = Order::query()->with(['technician.user', 'company', 'customer.user'])->find($orderId);
            if ($fresh === null || $fresh->status !== OrderStatus::Assigned || $fresh->accepted_at !== null) {
                return;
            }

            NewOrderForCompany::notifyViewers($fresh);

            event(new OrderAwaitingAccept($fresh));

            $technicianUser = $fresh->technician?->user;
            if ($technicianUser !== null) {
                Notification::send($technicianUser, new OrderAssignedToTechnician($fresh));
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);

            return;
        }

        $dispatch();
    }
}

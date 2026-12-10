<?php

namespace App\Services\Orders;

use App\Enums\BookingConfirmationState;
use App\Enums\BookingEscalationStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Technician;
use App\Models\User;
use App\Notifications\OrderStatusForCustomer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

class OrderStateService
{
    public function __construct(
        private readonly TechnicianQueueService $technicianQueueService,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function transition(Order $order, OrderStatus $to, ?User $actor = null, ?string $note = null, array $context = []): void
    {
        DB::transaction(function () use ($order, $to, $actor, $note, $context): void {
            /** @var Order $order */
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $from = $order->status;

            if ($from === $to) {
                return;
            }

            if (! $this->canTransition($order, $from, $to, $context)) {
                throw new InvalidArgumentException(
                    sprintf('Illegal order status transition from %s to %s.', $from->value, $to->value)
                );
            }

            $this->applyLifecycleTimestamps($order, $to, $context);

            $leftActiveQueue = false;
            $technicianId = $order->technician_id;

            if (in_array($to, [OrderStatus::Completed, OrderStatus::Cancelled, OrderStatus::Expired], true)) {
                $order->queue_position = null;
                $order->estimated_duration_minutes = null;
                $order->scheduled_at = null;
                $order->schedule_note = null;
                $order->is_schedule_manual = false;
                $leftActiveQueue = true;
            }

            if ($to === OrderStatus::Assigned && $order->accepted_at === null) {
                $order->confirmation_state = BookingConfirmationState::AwaitingTechnician;
                $order->escalation_status = $order->escalation_status ?? BookingEscalationStatus::None;
            }

            $order->status = $to;
            $order->save();

            if ($leftActiveQueue && $technicianId !== null) {
                $technician = Technician::query()->find($technicianId);
                if ($technician !== null) {
                    $this->technicianQueueService->reindexActiveQueuePositions($technician);
                }
            }

            $this->recordHistory($order, $from, $to, $actor, $note);

            $orderId = (int) $order->getKey();
            $fromStatus = $from;
            $toStatus = $to;

            DB::afterCommit(function () use ($orderId, $fromStatus, $toStatus): void {
                $freshOrder = Order::query()->with(['customer.user'])->find($orderId);
                if ($freshOrder === null) {
                    return;
                }

                Event::dispatch(new OrderStatusChanged($freshOrder, $fromStatus, $toStatus));

                $customerUser = $freshOrder->customer?->user;
                if ($customerUser instanceof User) {
                    Notification::send(
                        $customerUser,
                        new OrderStatusForCustomer($freshOrder, $fromStatus, $toStatus),
                    );
                }
            });
        });
    }

    /**
     * Audit note without changing order status (e.g. booking escalation).
     */
    public function recordNote(Order $order, ?User $actor, string $noteKey, ?string $detail = null): void
    {
        $status = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;
        $note = $detail !== null && $detail !== ''
            ? $noteKey.': '.$detail
            : $noteKey;

        OrderStatusHistory::query()->create([
            'order_id' => $order->getKey(),
            'old_status' => $status,
            'new_status' => $status,
            'changed_by_user_id' => $actor?->getKey(),
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canTransition(Order $order, OrderStatus $from, OrderStatus $to, array $context = []): bool
    {
        if ($from === $to) {
            return true;
        }

        $map = $this->allowedTargets();

        if (! isset($map[$from->value]) || ! in_array($to, $map[$from->value], true)) {
            if ($from === OrderStatus::PaidInspection && $to === OrderStatus::Assigned && $order->technician_id !== null) {
                return true;
            }

            return false;
        }

        if ($to === OrderStatus::Started && $from === OrderStatus::WaitingCustomerPayment) {
            return $order->final_payment_status === PaymentStatus::Paid
                && $order->quote_accepted_at !== null;
        }

        if ($to === OrderStatus::Completed) {
            return $this->canComplete($order, $context);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function canComplete(Order $order, array $context): bool
    {
        if ($order->final_payment_status === PaymentStatus::Paid) {
            return true;
        }

        return ($context['force'] ?? false) === true
            && ($context['force_complete_authorized'] ?? false) === true;
    }

    /**
     * Statuses a technician may legally move this order to from its current state
     * (respects payment / quote gates; does not apply accepting-orders cancel lock).
     *
     * @return list<OrderStatus>
     */
    public function technicianAllowedNextStatuses(Order $order): array
    {
        $from = $order->status;
        if ($from === null) {
            return [];
        }

        $map = $this->allowedTargets();
        $candidates = $map[$from->value] ?? [];

        return array_values(array_filter(
            $candidates,
            function (OrderStatus $to) use ($order, $from): bool {
                // Phase 01: technician cannot reject/cancel a booking awaiting confirmation.
                if ($from === OrderStatus::Assigned && $to === OrderStatus::Cancelled) {
                    return false;
                }

                return $this->canTransition($order, $from, $to);
            },
        ));
    }

    /**
     * @return array<string, list<OrderStatus>>
     */
    private function allowedTargets(): array
    {
        return [
            OrderStatus::PendingPayment->value => [
                OrderStatus::PaidInspection,
                OrderStatus::Cancelled,
                OrderStatus::Expired,
            ],
            OrderStatus::PaidInspection->value => [
                OrderStatus::SearchingTechnician,
                OrderStatus::Cancelled,
                OrderStatus::Expired,
            ],
            OrderStatus::SearchingTechnician->value => [
                OrderStatus::Assigned,
                OrderStatus::Cancelled,
                OrderStatus::Expired,
            ],
            OrderStatus::Assigned->value => [
                OrderStatus::Accepted,
                OrderStatus::Cancelled,
            ],
            OrderStatus::Accepted->value => [
                OrderStatus::TechnicianOnWay,
                OrderStatus::Cancelled,
            ],
            OrderStatus::TechnicianOnWay->value => [
                OrderStatus::Arrived,
                OrderStatus::Cancelled,
            ],
            OrderStatus::Arrived->value => [
                OrderStatus::WaitingCustomerPayment,
                OrderStatus::Cancelled,
            ],
            OrderStatus::WaitingCustomerPayment->value => [
                OrderStatus::Started,
                OrderStatus::Cancelled,
            ],
            OrderStatus::Started->value => [
                OrderStatus::Completed,
                OrderStatus::Cancelled,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function applyLifecycleTimestamps(Order $order, OrderStatus $to, array $context): void
    {
        match ($to) {
            OrderStatus::Assigned => $order->assigned_at = now(),
            OrderStatus::Accepted => $order->accepted_at = now(),
            OrderStatus::TechnicianOnWay => $order->technician_on_way_at = now(),
            OrderStatus::Arrived => $order->arrived_at = now(),
            OrderStatus::Started => $order->started_at = now(),
            OrderStatus::Completed => $order->completed_at = now(),
            OrderStatus::Cancelled => $order->cancelled_at = now(),
            default => null,
        };

        if ($to === OrderStatus::Cancelled && array_key_exists('cancellation_reason', $context)) {
            $order->cancellation_reason = $context['cancellation_reason'] !== null
                ? (string) $context['cancellation_reason']
                : null;
        }
    }

    private function recordHistory(Order $order, OrderStatus $from, OrderStatus $to, ?User $actor, ?string $note): void
    {
        OrderStatusHistory::query()->create([
            'order_id' => $order->getKey(),
            'old_status' => $from->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->getKey(),
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /**
     * Record initial history row when an order is first persisted (optional).
     */
    public function recordInitialCreation(Order $order, ?User $actor = null): void
    {
        OrderStatusHistory::query()->create([
            'order_id' => $order->getKey(),
            'old_status' => null,
            'new_status' => $order->status->value,
            'changed_by_user_id' => $actor?->getKey(),
            'note' => null,
            'created_at' => now(),
        ]);
    }

    /**
     * Assert transition or throw HTTP-friendly exception.
     *
     * @param  array<string, mixed>  $context
     */
    public function transitionOrFail(Order $order, OrderStatus $to, ?User $actor = null, ?string $note = null, array $context = []): void
    {
        try {
            $this->transition($order, $to, $actor, $note, $context);
        } catch (InvalidArgumentException $e) {
            throw new AuthorizationException($e->getMessage(), previous: $e);
        }
    }
}

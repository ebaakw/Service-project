<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\Company;
use App\Models\Order;
use App\Models\Technician;
use App\Services\Settings\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TechnicianQueueService
{
    public const DEFAULT_JOB_DURATION_MINUTES = 60;

    public const DEFAULT_WORKING_MINUTES_PER_DAY = 480;

    public const DEFAULT_APPOINTMENT_HOUR = 10;

    /**
     * @return list<OrderStatus>
     */
    public function activeQueueStatuses(): array
    {
        return [
            OrderStatus::Assigned,
            OrderStatus::Accepted,
            OrderStatus::TechnicianOnWay,
            OrderStatus::Arrived,
            OrderStatus::WaitingCustomerPayment,
            OrderStatus::Started,
        ];
    }

    public function isActiveQueueStatus(?OrderStatus $status): bool
    {
        if ($status === null) {
            return false;
        }

        return in_array($status, $this->activeQueueStatuses(), true);
    }

    public function __construct(
        private readonly SettingsService $settings,
    ) {}

    public function workingMinutesPerDay(): int
    {
        $value = (int) $this->settings->getGlobal(
            'working_minutes_per_day',
            self::DEFAULT_WORKING_MINUTES_PER_DAY
        );

        return $value > 0 ? $value : self::DEFAULT_WORKING_MINUTES_PER_DAY;
    }

    public function workingDaysFromMinutes(int $minutes): int
    {
        if ($minutes <= 0) {
            return 0;
        }

        return (int) ceil($minutes / $this->workingMinutesPerDay());
    }

    public function formatBusyWorkingDaysLabel(int $workingDays): string
    {
        if ($workingDays <= 0) {
            return __('orders.queue.busy_none');
        }

        if ($workingDays === 1) {
            return __('orders.queue.busy_working_day');
        }

        if ($workingDays === 2) {
            return __('orders.queue.busy_working_days_dual');
        }

        return __('orders.queue.busy_working_days', ['count' => $workingDays]);
    }

    public function nextAvailableAtFromMinutes(int $minutesAhead): CarbonInterface
    {
        $daysAhead = $this->workingDaysFromMinutes($minutesAhead);
        $tz = config('app.timezone');
        $slot = now($tz)->startOfDay()->addDays($daysAhead)->setTime(self::DEFAULT_APPOINTMENT_HOUR, 0);

        if ($daysAhead === 0 && $slot->lessThan(now($tz))) {
            return now($tz)->addMinute()->seconds(0);
        }

        return $slot;
    }

    public function relativeDayLabel(CarbonInterface $at): string
    {
        $tz = config('app.timezone');
        $target = $at->copy()->timezone($tz)->startOfDay();
        $today = now($tz)->startOfDay();
        $diff = (int) $today->diffInDays($target, false);

        return match ($diff) {
            0 => __('orders.schedule.relative_today'),
            1 => __('orders.schedule.relative_tomorrow'),
            2 => __('orders.schedule.relative_day_after'),
            default => __('orders.schedule.relative_on_date', [
                'date' => $at->timezone($tz)->format('Y-m-d'),
            ]),
        };
    }

    public function resolveJobDurationMinutes(Technician $technician, ?Company $company = null): int
    {
        if ($technician->estimated_job_duration_minutes !== null && (int) $technician->estimated_job_duration_minutes > 0) {
            return (int) $technician->estimated_job_duration_minutes;
        }

        $company ??= $technician->company;
        if ($company !== null) {
            $companyValue = (int) $this->settings->getForCompany(
                'default_job_duration_minutes',
                $company,
                self::DEFAULT_JOB_DURATION_MINUTES
            );

            if ($companyValue > 0) {
                return $companyValue;
            }
        }

        $global = (int) $this->settings->getGlobal('default_job_duration_minutes', self::DEFAULT_JOB_DURATION_MINUTES);

        return $global > 0 ? $global : self::DEFAULT_JOB_DURATION_MINUTES;
    }

    /**
     * @return Builder<Order>
     */
    public function activeQueueQuery(Technician $technician): Builder
    {
        return Order::query()
            ->where('technician_id', $technician->getKey())
            ->whereIn('status', array_map(
                static fn (OrderStatus $status): string => $status->value,
                $this->activeQueueStatuses()
            ));
    }

    /**
     * Authoritative execution-queue order (also used to derive queue_position 1..N).
     *
     * Criteria:
     * 1) scheduled_at ASC, nulls last (orders without an appointment sit at the end)
     * 2) assigned_at ASC, nulls last (stable tie-break when appointments match)
     * 3) id ASC (final deterministic tie-break)
     *
     * Source of truth for work order is scheduled_at (+ tie-breakers). queue_position is the
     * dense rank of that order for active statuses only — never a second independent ranking.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function applyExecutionQueueOrdering(Builder $query): Builder
    {
        return $query
            ->orderByRaw('scheduled_at is null')
            ->orderBy('scheduled_at')
            ->orderByRaw('assigned_at is null')
            ->orderBy('assigned_at')
            ->orderBy('id');
    }

    public function queuedOrdersCount(Technician $technician): int
    {
        return (int) $this->activeQueueQuery($technician)->count();
    }

    /**
     * Estimated wait before a newly booked order would start (sum of active durations).
     */
    public function estimatedWaitMinutes(Technician $technician): int
    {
        return $this->sumActiveDurations($technician);
    }

    /**
     * @return array{
     *     queued_orders_count: int,
     *     estimated_wait_minutes: int,
     *     estimated_wait_label: string,
     *     estimated_wait_working_days: int,
     *     estimated_busy_label: string,
     *     estimated_next_available_at: string,
     *     estimated_next_available_relative_label: string,
     *     is_accepting_orders: bool,
     *     estimated_job_duration_minutes: int
     * }
     */
    public function queueSnapshot(Technician $technician): array
    {
        $count = $this->queuedOrdersCount($technician);
        $waitMinutes = $this->estimatedWaitMinutes($technician);

        return $this->buildSnapshotPayload(
            $count,
            $waitMinutes,
            (bool) $technician->is_accepting_orders,
            $this->resolveJobDurationMinutes($technician),
        );
    }

    public function formatWaitLabel(int $minutes): string
    {
        if ($minutes <= 0) {
            return __('orders.queue.wait_none');
        }

        if ($minutes < 60) {
            return __('orders.queue.wait_minutes', ['count' => $minutes]);
        }

        $hours = intdiv($minutes, 60);
        $remainder = $minutes % 60;

        if ($hours < 24) {
            if ($remainder === 0) {
                return __('orders.queue.wait_hours', ['count' => $hours]);
            }

            return __('orders.queue.wait_hours_minutes', [
                'hours' => $hours,
                'minutes' => $remainder,
            ]);
        }

        $days = intdiv($minutes, 1440);
        $dayRemainderMinutes = $minutes % 1440;
        $dayHours = intdiv($dayRemainderMinutes, 60);

        if ($dayHours === 0) {
            return __('orders.queue.wait_days', ['count' => $days]);
        }

        return __('orders.queue.wait_days_hours', [
            'days' => $days,
            'hours' => $dayHours,
        ]);
    }

    /**
     * @deprecated Prefer reindexActiveQueuePositions(); kept for callers that only need “next slot”.
     */
    public function nextQueuePosition(Technician $technician): int
    {
        return $this->queuedOrdersCount($technician) + 1;
    }

    /**
     * Assign unique dense ranks 1..N for this technician's active-queue orders.
     * Completed / cancelled / expired orders are excluded (queue_position stays null).
     */
    public function reindexActiveQueuePositions(Technician $technician): void
    {
        DB::transaction(function () use ($technician): void {
            $this->reindexActiveQueuePositionsLocked($technician);
        });
    }

    public function enqueueAssignedOrder(Order $order): void
    {
        if ($order->technician_id === null) {
            return;
        }

        $technician = $order->technician ?? Technician::query()->find($order->technician_id);
        if ($technician === null) {
            return;
        }

        DB::transaction(function () use ($order, $technician): void {
            $this->activeQueueQuery($technician)->lockForUpdate()->pluck('id');

            $duration = $order->estimated_duration_minutes;
            if ($duration === null || (int) $duration <= 0) {
                $duration = $this->resolveJobDurationMinutes($technician, $order->company);
            }

            $payload = [
                'estimated_duration_minutes' => $duration,
            ];

            if (! $order->is_schedule_manual) {
                $minutesAhead = $this->sumActiveDurations($technician, (int) $order->getKey());
                $payload['scheduled_at'] = $this->nextAvailableAtFromMinutes($minutesAhead);
            }

            $order->forceFill($payload)->save();

            $this->reindexActiveQueuePositionsLocked($technician);
        });
    }

    /**
     * Minutes of work queued strictly before the given position (for ETA).
     */
    public function minutesAheadOfPosition(Technician $technician, int $position, ?int $excludeOrderId = null): int
    {
        $fallback = $this->resolveJobDurationMinutes($technician);

        $query = $this->applyExecutionQueueOrdering(
            $this->activeQueueQuery($technician)->where('queue_position', '<', $position)
        );

        if ($excludeOrderId !== null) {
            $query->whereKeyNot($excludeOrderId);
        }

        $total = 0;
        foreach ($query->get(['id', 'estimated_duration_minutes']) as $ahead) {
            $minutes = $ahead->estimated_duration_minutes;
            $total += ($minutes !== null && (int) $minutes > 0) ? (int) $minutes : $fallback;
        }

        return $total;
    }

    /**
     * Recalculate scheduled_at for non-manual active-queue orders, then densify positions.
     */
    public function recalculateScheduledAts(Technician $technician): void
    {
        DB::transaction(function () use ($technician): void {
            $fallback = $this->resolveJobDurationMinutes($technician);

            /** @var Collection<int, Order> $orders */
            $orders = $this->applyExecutionQueueOrdering(
                $this->activeQueueQuery($technician)
            )->lockForUpdate()->get();

            $minutesAhead = 0;

            foreach ($orders as $order) {
                if (! $order->is_schedule_manual) {
                    $order->forceFill([
                        'scheduled_at' => $this->nextAvailableAtFromMinutes($minutesAhead),
                    ])->save();
                }

                $minutes = $order->estimated_duration_minutes;
                $minutesAhead += ($minutes !== null && (int) $minutes > 0) ? (int) $minutes : $fallback;
            }

            $this->reindexActiveQueuePositionsLocked($technician);
        });
    }

    /**
     * Update per-order duration and refresh ETAs for the technician queue.
     */
    public function updateOrderDuration(Order $order, int $durationMinutes): void
    {
        if ($durationMinutes <= 0) {
            return;
        }

        $order->forceFill([
            'estimated_duration_minutes' => $durationMinutes,
        ])->save();

        if ($order->technician_id === null) {
            return;
        }

        $technician = $order->technician ?? Technician::query()->find($order->technician_id);
        if ($technician === null) {
            return;
        }

        $this->recalculateScheduledAts($technician);
        $order->refresh();
    }

    public function clearQueueFields(Order $order): void
    {
        $technicianId = $order->technician_id;

        if ($order->queue_position === null
            && $order->estimated_duration_minutes === null
            && $order->scheduled_at === null
            && $order->schedule_note === null
            && ! $order->is_schedule_manual) {
            return;
        }

        $order->forceFill([
            'queue_position' => null,
            'estimated_duration_minutes' => null,
            'scheduled_at' => null,
            'schedule_note' => null,
            'is_schedule_manual' => false,
        ])->save();

        if ($technicianId === null) {
            return;
        }

        $technician = Technician::query()->find($technicianId);
        if ($technician !== null) {
            $this->reindexActiveQueuePositions($technician);
        }
    }

    /**
     * Sum estimated durations of active-queue orders (optionally excluding one).
     */
    public function sumActiveDurations(Technician $technician, ?int $excludeOrderId = null): int
    {
        $fallback = $this->resolveJobDurationMinutes($technician);

        $query = $this->activeQueueQuery($technician);
        if ($excludeOrderId !== null) {
            $query->whereKeyNot($excludeOrderId);
        }

        $total = 0;
        foreach ($query->get(['id', 'estimated_duration_minutes']) as $order) {
            $minutes = $order->estimated_duration_minutes;
            $total += ($minutes !== null && (int) $minutes > 0) ? (int) $minutes : $fallback;
        }

        return $total;
    }

    private function reindexActiveQueuePositionsLocked(Technician $technician): void
    {
        /** @var Collection<int, Order> $orders */
        $orders = $this->applyExecutionQueueOrdering(
            $this->activeQueueQuery($technician)
        )->lockForUpdate()->get(['id', 'queue_position']);

        $position = 1;
        foreach ($orders as $order) {
            if ((int) $order->queue_position !== $position) {
                $order->forceFill(['queue_position' => $position])->save();
            }
            $position++;
        }
    }

    /**
     * @param  Collection<int, Technician>|iterable<int, Technician>  $technicians
     * @return array<int, array{
     *     queued_orders_count: int,
     *     estimated_wait_minutes: int,
     *     estimated_wait_label: string,
     *     estimated_wait_working_days: int,
     *     estimated_busy_label: string,
     *     estimated_next_available_at: string,
     *     estimated_next_available_relative_label: string,
     *     is_accepting_orders: bool,
     *     estimated_job_duration_minutes: int
     * }>
     */
    public function snapshotsForMany(iterable $technicians): array
    {
        $collection = $technicians instanceof Collection
            ? $technicians
            : collect($technicians);

        if ($collection->isEmpty()) {
            return [];
        }

        $ids = $collection->map(static fn (Technician $t): int => (int) $t->getKey())->all();

        $statusValues = array_map(
            static fn (OrderStatus $status): string => $status->value,
            $this->activeQueueStatuses()
        );

        $orders = Order::query()
            ->whereIn('technician_id', $ids)
            ->whereIn('status', $statusValues)
            ->get(['id', 'technician_id', 'estimated_duration_minutes', 'queue_position', 'assigned_at']);

        $grouped = $orders->groupBy(static fn (Order $order): int => (int) $order->technician_id);

        $result = [];

        foreach ($collection as $technician) {
            $technicianId = (int) $technician->getKey();
            $techOrders = $grouped->get($technicianId, collect());
            $fallback = $this->resolveJobDurationMinutes($technician);
            $wait = 0;

            foreach ($techOrders as $order) {
                $minutes = $order->estimated_duration_minutes;
                $wait += ($minutes !== null && (int) $minutes > 0) ? (int) $minutes : $fallback;
            }

            $result[$technicianId] = $this->buildSnapshotPayload(
                $techOrders->count(),
                $wait,
                (bool) $technician->is_accepting_orders,
                $fallback,
            );
        }

        return $result;
    }

    public function attachSnapshotAttributes(Technician $technician): Technician
    {
        $snapshot = $this->queueSnapshot($technician);
        foreach ($snapshot as $key => $value) {
            if ($key === 'is_accepting_orders' || $key === 'estimated_job_duration_minutes') {
                continue;
            }
            $technician->setAttribute($key, $value);
        }

        return $technician;
    }

    /**
     * @return array{
     *     queued_orders_count: int,
     *     estimated_wait_minutes: int,
     *     estimated_wait_label: string,
     *     estimated_wait_working_days: int,
     *     estimated_busy_label: string,
     *     estimated_next_available_at: string,
     *     estimated_next_available_relative_label: string,
     *     is_accepting_orders: bool,
     *     estimated_job_duration_minutes: int
     * }
     */
    private function buildSnapshotPayload(
        int $count,
        int $waitMinutes,
        bool $isAcceptingOrders,
        int $jobDurationMinutes,
    ): array {
        $workingDays = $this->workingDaysFromMinutes($waitMinutes);
        $nextAt = $this->nextAvailableAtFromMinutes($waitMinutes);

        return [
            'queued_orders_count' => $count,
            'estimated_wait_minutes' => $waitMinutes,
            'estimated_wait_label' => $this->formatWaitLabel($waitMinutes),
            'estimated_wait_working_days' => $workingDays,
            'estimated_busy_label' => $this->formatBusyWorkingDaysLabel($workingDays),
            'estimated_next_available_at' => $nextAt->toIso8601String(),
            'estimated_next_available_relative_label' => $this->relativeDayLabel($nextAt),
            'is_accepting_orders' => $isAcceptingOrders,
            'estimated_job_duration_minutes' => $jobDurationMinutes,
        ];
    }
}

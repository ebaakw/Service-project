<?php

namespace App\Http\Controllers\Api\V1\Technician;

use App\Enums\OrderOfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Technician\ListOrdersRequest;
use App\Http\Requests\Api\V1\Technician\UpdateOrderStatusRequest;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use App\Models\OrderOffer;
use App\Services\Orders\BookingConfirmationService;
use App\Services\Orders\OrderStateService;
use App\Services\Orders\TechnicianQueueService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderStateService $orderStateService,
        private readonly TechnicianQueueService $technicianQueueService,
        private readonly BookingConfirmationService $bookingConfirmationService,
    ) {}

    public function index(ListOrdersRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isTechnician(), 403);

        $this->authorize('viewAny', Order::class);

        $technicianId = $user->technician?->getKey();
        abort_if($technicianId === null, 403);

        $scope = $request->scope();

        $orders = Order::query()
            ->where('inspection_payment_status', PaymentStatus::Paid)
            ->where(function ($q) use ($technicianId): void {
                $q->where('technician_id', $technicianId)
                    ->orWhereIn('id', OrderOffer::query()
                        ->where('technician_id', $technicianId)
                        ->select('order_id'));
            })
            ->with([
                'company',
                'customer.user',
                'customerAddress',
                'serviceCategory',
                'offers' => static fn ($q) => $q
                    ->where('technician_id', $technicianId)
                    ->where('status', OrderOfferStatus::Offered),
            ]);

        $this->applyScopeFilter($orders, $scope);
        $this->applyScheduledAtFilter($orders, $request);
        $this->applyScopeOrdering($orders, $scope);

        return OrderResource::collection($orders->paginate($request->perPage()))->response();
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isTechnician(), 403);

        $this->authorize('view', $order);

        $technicianId = $user->technician?->getKey();

        $order->load([
            'company',
            'customerAddress',
            'customer.user',
            'serviceCategory',
            'serviceProblem',
            'scheduleUpdatedBy',
            'confirmedBy',
            'items',
            'payments',
            'statusHistories.changedBy',
            'intakeAnswers',
            'offers' => static fn ($q) => $q
                ->where('technician_id', $technicianId)
                ->where('status', OrderOfferStatus::Offered),
        ]);

        return response()->json(['order' => new OrderResource($order)]);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isTechnician(), 403);

        $this->authorize('updateStatusTechnician', $order);

        $validated = $request->validated();

        $rawStatus = $validated['status'];
        $to = $rawStatus instanceof OrderStatus ? $rawStatus : OrderStatus::from((string) $rawStatus);

        // Phase 01: awaiting confirmation must use dedicated confirm/escalate endpoints.
        if ($order->status === OrderStatus::Assigned && $order->accepted_at === null) {
            if ($to === OrderStatus::Accepted) {
                throw ValidationException::withMessages([
                    'status' => __('orders.confirmation.use_confirm_endpoint'),
                ]);
            }

            if ($to === OrderStatus::Cancelled) {
                throw ValidationException::withMessages([
                    'status' => __('orders.confirmation.cancel_blocked_for_technician'),
                ]);
            }
        }

        $context = [];
        if ($to === OrderStatus::Cancelled) {
            $technician = $user->technician;
            if ($technician !== null && $technician->is_accepting_orders) {
                throw ValidationException::withMessages([
                    'status' => __('orders.queue.reject_blocked_while_accepting'),
                ]);
            }

            $context['cancellation_reason'] = $validated['cancellation_reason'] ?? null;
        }

        $this->orderStateService->transitionOrFail(
            $order,
            $to,
            $user,
            $validated['note'] ?? null,
            $context,
        );

        $order->refresh();

        if (array_key_exists('estimated_duration_minutes', $validated)
            && $validated['estimated_duration_minutes'] !== null
            && in_array($order->status, $this->technicianQueueService->activeQueueStatuses(), true)) {
            $this->technicianQueueService->updateOrderDuration(
                $order,
                (int) $validated['estimated_duration_minutes'],
            );
            $order->refresh();
        }

        $technicianId = $user->technician?->getKey();

        $order->load([
            'company',
            'customerAddress',
            'customer.user',
            'serviceCategory',
            'serviceProblem',
            'items',
            'payments',
            'statusHistories.changedBy',
            'intakeAnswers',
            'offers' => static fn ($q) => $q
                ->where('technician_id', $technicianId)
                ->where('status', OrderOfferStatus::Offered),
        ]);

        return response()->json([
            'order' => new OrderResource($order),
        ]);
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function applyScopeFilter(Builder $query, string $scope): void
    {
        if ($scope === 'waiting') {
            $query->whereIn(
                'status',
                array_map(
                    static fn (OrderStatus $status): string => $status->value,
                    $this->technicianQueueService->activeQueueStatuses(),
                ),
            );

            return;
        }

        if ($scope === 'completed') {
            $query->where('status', OrderStatus::Completed->value);
        }
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function applyScheduledAtFilter(Builder $query, ListOrdersRequest $request): void
    {
        $tz = (string) config('app.timezone');
        $validated = $request->validated();
        $period = $validated['period'] ?? null;

        if (is_string($period) && $period !== '') {
            [$from, $to] = $this->periodBounds($period, $tz);
            $query->whereBetween('scheduled_at', [$from, $to]);

            return;
        }

        $dateFrom = $validated['date_from'] ?? null;
        $dateTo = $validated['date_to'] ?? null;

        if (is_string($dateFrom) && $dateFrom !== '') {
            $query->where(
                'scheduled_at',
                '>=',
                Carbon::createFromFormat('Y-m-d', $dateFrom, $tz)->startOfDay(),
            );
        }

        if (is_string($dateTo) && $dateTo !== '') {
            $query->where(
                'scheduled_at',
                '<=',
                Carbon::createFromFormat('Y-m-d', $dateTo, $tz)->endOfDay(),
            );
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodBounds(string $period, string $tz): array
    {
        $now = Carbon::now($tz);

        return match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'tomorrow' => [
                $now->copy()->addDay()->startOfDay(),
                $now->copy()->addDay()->endOfDay(),
            ],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            default => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
        };
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function applyScopeOrdering(Builder $query, string $scope): void
    {
        if ($scope === 'waiting') {
            // Same criteria as TechnicianQueueService execution queue / queue_position ranks.
            $this->technicianQueueService->applyExecutionQueueOrdering($query);

            return;
        }

        if ($scope === 'completed') {
            $query->orderByRaw('completed_at is null')
                ->orderByDesc('completed_at')
                ->orderByRaw('scheduled_at is null')
                ->orderByDesc('scheduled_at')
                ->orderByDesc('updated_at')
                ->orderByDesc('id');

            return;
        }

        // scope=all (default): preserve legacy queue ordering for older clients.
        $query->orderByRaw('queue_position is null')
            ->orderBy('queue_position')
            ->orderBy('assigned_at')
            ->orderByDesc('id');
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Technician;

use App\Enums\BookingConfirmationState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Technician\EscalateBookingRequest;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use App\Services\Orders\BookingConfirmationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class BookingConfirmationController extends Controller
{
    public function __construct(
        private readonly BookingConfirmationService $bookingConfirmationService,
    ) {}

    public function awaitingResponse(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isTechnician(), 403);

        $technicianId = $user->technician?->getKey();
        abort_if($technicianId === null, 403);

        $this->authorize('viewAny', Order::class);

        $query = Order::query()
            ->where('technician_id', $technicianId)
            ->where('status', OrderStatus::Assigned)
            ->where('inspection_payment_status', PaymentStatus::Paid)
            ->whereNull('accepted_at');

        // Guard: production may briefly miss Phase 01 columns before migrate runs.
        // Filtering on a missing column caused HTTP 500; without the column we fall
        // back to status/payment predicates and refine via the service below.
        if (Schema::hasColumn('orders', 'confirmation_state')) {
            $query->where(function ($builder): void {
                $builder->whereNull('confirmation_state')
                    ->orWhere('confirmation_state', BookingConfirmationState::AwaitingTechnician->value);
            });
        }

        $orders = $query
            ->with([
                'company',
                'customer.user',
                'customerAddress',
                'serviceCategory',
            ])
            ->orderBy('assigned_at')
            ->orderBy('id')
            ->get()
            ->filter(
                fn (Order $order): bool => $this->bookingConfirmationService->isAwaitingTechnicianResponse($order),
            )
            ->values();

        return response()->json([
            'count' => $orders->count(),
            'awaiting_technician_response' => $orders->isNotEmpty(),
            // resolve() keeps a plain list (not {"data":[...]}) for mobile contract stability.
            'orders' => OrderResource::collection($orders)->resolve(),
        ]);
    }

    public function confirm(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isTechnician(), 403);
        $this->authorize('updateStatusTechnician', $order);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $order = $this->bookingConfirmationService->confirmByTechnician(
            $order,
            $user,
            $validated['note'] ?? null,
        );

        $order->load([
            'company',
            'customerAddress',
            'customer.user',
            'serviceCategory',
            'serviceProblem',
            'items',
            'payments',
            'statusHistories.changedBy',
            'confirmedBy',
            'intakeAnswers',
        ]);

        return response()->json([
            'order' => new OrderResource($order),
        ]);
    }

    public function escalate(EscalateBookingRequest $request, Order $order): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isTechnician(), 403);
        $this->authorize('updateStatusTechnician', $order);

        $order = $this->bookingConfirmationService->escalateToCompany(
            $order,
            $user,
            (string) $request->validated('reason'),
        );

        $order->load([
            'company',
            'customerAddress',
            'customer.user',
            'serviceCategory',
            'serviceProblem',
            'items',
            'payments',
            'statusHistories.changedBy',
            'confirmedBy',
            'intakeAnswers',
        ]);

        return response()->json([
            'order' => new OrderResource($order),
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Technician;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Technician\EscalateBookingRequest;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use App\Services\Orders\BookingConfirmationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        $orders = Order::query()
            ->where('technician_id', $technicianId)
            ->where('status', 'assigned')
            ->whereNull('accepted_at')
            ->where(function ($query): void {
                $query->whereNull('confirmation_state')
                    ->orWhere('confirmation_state', 'awaiting_technician');
            })
            ->with([
                'company',
                'customer.user',
                'customerAddress',
                'serviceCategory',
            ])
            ->orderBy('assigned_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'count' => $orders->count(),
            'awaiting_technician_response' => $orders->isNotEmpty(),
            'orders' => OrderResource::collection($orders),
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

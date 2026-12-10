<?php

namespace App\Http\Controllers\Company;

use App\Enums\BookingConfirmationState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\BookingConfirmationService;
use App\Services\Orders\TechnicianSlaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AwaitingAcceptAlertController extends Controller
{
    public function __construct(
        private readonly BookingConfirmationService $bookingConfirmationService,
        private readonly TechnicianSlaService $technicianSlaService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $company = current_company();
        abort_if($company === null, 403);

        $user = $request->user();
        abort_unless(
            $user !== null
            && $user->hasAnyPermission(['orders.view', 'reports.view'], $company->getKey()),
            403
        );

        $awaiting = Order::query()
            ->where('company_id', $company->getKey())
            ->where('status', OrderStatus::Assigned)
            ->where('inspection_payment_status', PaymentStatus::Paid)
            ->whereNull('accepted_at')
            ->where(function ($query): void {
                $query->whereNull('confirmation_state')
                    ->orWhere('confirmation_state', BookingConfirmationState::AwaitingTechnician->value);
            })
            ->orderByDesc('assigned_at')
            ->get([
                'id',
                'ulid',
                'order_number',
                'technician_id',
                'assigned_at',
                'status',
                'confirmation_state',
                'escalation_status',
            ]);

        $escalated = Order::query()
            ->where('company_id', $company->getKey())
            ->where('status', OrderStatus::Assigned)
            ->whereNull('accepted_at')
            ->where('confirmation_state', BookingConfirmationState::EscalatedToCompany->value)
            ->orderByDesc('escalated_at')
            ->get([
                'id',
                'ulid',
                'order_number',
                'technician_id',
                'assigned_at',
                'escalated_at',
                'escalation_reason',
                'status',
                'confirmation_state',
                'escalation_status',
            ]);

        $mapOrder = function (Order $order): array {
            return [
                'id' => $order->getKey(),
                'ulid' => $order->ulid,
                'order_number' => $order->order_number,
                'technician_id' => $order->technician_id,
                'assigned_at' => $order->assigned_at?->toIso8601String(),
                'escalated_at' => $order->escalated_at?->toIso8601String(),
                'escalation_reason' => $order->escalation_reason,
                'status' => $order->status->value,
                'confirmation_state' => $order->confirmation_state?->value,
                'waiting_seconds' => $this->bookingConfirmationService->waitingSeconds($order),
                'response_deadline_minutes' => $this->technicianSlaService->acceptSlaMinutesForOrder($order),
            ];
        };

        return response()->json([
            'count' => $awaiting->count() + $escalated->count(),
            'awaiting_confirmation_count' => $awaiting->count(),
            'escalated_count' => $escalated->count(),
            'awaiting_technician_response' => $awaiting->isNotEmpty(),
            'orders' => $awaiting->map($mapOrder)->values(),
            'escalated_orders' => $escalated->map($mapOrder)->values(),
        ]);
    }
}

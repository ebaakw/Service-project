<?php

namespace App\Http\Controllers\Platform;

use App\Enums\BookingConfirmationState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Orders\BookingConfirmationService;
use App\Services\Orders\TechnicianSlaService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly BookingConfirmationService $bookingConfirmationService,
        private readonly TechnicianSlaService $technicianSlaService,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Order::class);

        $search = trim((string) $request->string('search')->toString());
        $status = trim((string) $request->string('status')->toString());
        $confirmation = trim((string) $request->string('confirmation')->toString());
        $dateFrom = trim((string) $request->string('date_from')->toString());
        $dateTo = trim((string) $request->string('date_to')->toString());
        $hasMessages = $request->boolean('has_messages');

        $allowedStatuses = array_map(
            static fn (OrderStatus $case): string => $case->value,
            OrderStatus::cases(),
        );
        $status = in_array($status, $allowedStatuses, true) ? $status : '';
        $allowedConfirmation = ['awaiting_confirmation', 'escalated', 'platform_escalated'];
        $confirmation = in_array($confirmation, $allowedConfirmation, true) ? $confirmation : '';

        $perPageInput = (int) $request->integer('per_page', 10);
        $perPageAllowList = [10, 25, 50, 100];
        $perPage = in_array($perPageInput, $perPageAllowList, true) ? $perPageInput : 10;

        $ordersQuery = Order::query()
            ->with([
                'company:id,name,name_ar,name_en,slug,ulid',
                'customer.user:id,name,name_ar,name_en,email,phone',
                'technician.user:id,name,name_ar,name_en',
            ]);

        if ($search !== '') {
            $ordersQuery->where(function ($query) use ($search) {
                $query
                    ->where('order_number', 'like', "%{$search}%")
                    ->orWhereHas('company', function ($companyQuery) use ($search) {
                        $companyQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('name_ar', 'like', "%{$search}%")
                            ->orWhere('name_en', 'like', "%{$search}%")
                            ->orWhere('slug', 'like', "%{$search}%");
                    })
                    ->orWhereHas('customer.user', function ($userQuery) use ($search) {
                        $userQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('name_ar', 'like', "%{$search}%")
                            ->orWhere('name_en', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        if ($status !== '') {
            $ordersQuery->where('status', $status);
        }

        if ($confirmation === 'awaiting_confirmation') {
            $ordersQuery
                ->where('status', OrderStatus::Assigned)
                ->where('inspection_payment_status', PaymentStatus::Paid)
                ->whereNull('accepted_at')
                ->where(function ($query): void {
                    $query->whereNull('confirmation_state')
                        ->orWhere('confirmation_state', BookingConfirmationState::AwaitingTechnician->value);
                });
        } elseif ($confirmation === 'escalated') {
            $ordersQuery
                ->where('status', OrderStatus::Assigned)
                ->whereNull('accepted_at')
                ->where('confirmation_state', BookingConfirmationState::EscalatedToCompany->value);
        } elseif ($confirmation === 'platform_escalated') {
            $ordersQuery
                ->whereNull('accepted_at')
                ->whereNotNull('platform_escalated_at');
        }

        if ($dateFrom !== '') {
            $ordersQuery->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $ordersQuery->whereDate('created_at', '<=', $dateTo);
        }

        if ($hasMessages) {
            $ordersQuery
                ->whereNotNull('last_message_at')
                ->orderByDesc('last_message_at')
                ->orderByDesc('id');
        } elseif ($confirmation !== '') {
            $ordersQuery->orderBy('assigned_at')->orderBy('id');
        } else {
            $ordersQuery->orderByDesc('id');
        }

        $orders = $ordersQuery
            ->paginate($perPage)
            ->through(function (Order $order): Order {
                $order->setAttribute(
                    'waiting_seconds',
                    $this->bookingConfirmationService->waitingSeconds($order),
                );
                $order->setAttribute(
                    'response_deadline_minutes',
                    $this->technicianSlaService->acceptSlaMinutesForOrder($order),
                );

                return $order;
            })
            ->withQueryString();

        return Inertia::render('Platform/Orders/Index', [
            'orders' => $orders,
            'confirmationSummary' => [
                'awaiting_confirmation' => Order::query()
                    ->where('status', OrderStatus::Assigned)
                    ->where('inspection_payment_status', PaymentStatus::Paid)
                    ->whereNull('accepted_at')
                    ->where(function ($query): void {
                        $query->whereNull('confirmation_state')
                            ->orWhere('confirmation_state', BookingConfirmationState::AwaitingTechnician->value);
                    })
                    ->count(),
                'escalated' => Order::query()
                    ->where('status', OrderStatus::Assigned)
                    ->whereNull('accepted_at')
                    ->where('confirmation_state', BookingConfirmationState::EscalatedToCompany->value)
                    ->count(),
                'platform_escalated' => Order::query()
                    ->whereNull('accepted_at')
                    ->whereNotNull('platform_escalated_at')
                    ->count(),
            ],
            'filters' => [
                'search' => $search,
                'status' => $status,
                'confirmation' => $confirmation,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'has_messages' => $hasMessages,
                'per_page' => $perPage,
            ],
        ]);
    }

    public function show(Order $order): Response
    {
        $this->authorize('view', $order);

        $order->load([
            'company:id,name,name_ar,name_en,slug',
            'customer.user:id,name,email,phone',
            'customerAddress',
            'technician.user:id,name,email',
            'serviceCategory:id,name_ar,name_en',
            'serviceProblem:id,title_ar,title_en',
            'items',
            'payments',
            'invoices',
            'statusHistories.changedBy:id,name',
            'confirmedBy:id,name,name_ar,name_en',
        ]);

        $inspectionPayment = Payment::query()
            ->where('order_id', $order->getKey())
            ->where('payment_type', PaymentType::InspectionFee)
            ->orderByDesc('id')
            ->first();

        $order->setAttribute(
            'waiting_seconds',
            $this->bookingConfirmationService->waitingSeconds($order),
        );
        $order->setAttribute(
            'response_deadline_minutes',
            $this->technicianSlaService->acceptSlaMinutesForOrder($order),
        );
        $order->setAttribute(
            'company_processing_deadline_minutes',
            $this->bookingConfirmationService->companyConfirmationSlaMinutesForOrder($order),
        );

        return Inertia::render('Platform/Orders/Show', [
            'order' => $order,
            'inspectionPayment' => $inspectionPayment,
            'canReplyChat' => request()->user()?->can('replyToChat', $order) ?? false,
            'messagesIndexUrl' => route('platform.orders.messages.index', $order),
            'messagesStoreUrl' => route('platform.orders.messages.store', $order),
        ]);
    }
}

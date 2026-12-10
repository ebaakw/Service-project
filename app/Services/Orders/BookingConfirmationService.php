<?php

namespace App\Services\Orders;

use App\Enums\BookingConfirmationState;
use App\Enums\BookingConfirmedByRole;
use App\Enums\BookingEscalationStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Events\BookingConfirmed;
use App\Events\BookingEscalatedToCompany;
use App\Events\BookingEscalatedToPlatform;
use App\Models\Company;
use App\Models\Order;
use App\Models\User;
use App\Notifications\BookingEscalatedToCompanyNotification;
use App\Notifications\BookingEscalatedToPlatformNotification;
use App\Notifications\OrderAwaitingCompanyConfirmation;
use App\Services\Settings\SettingsService;
use App\Support\CompanyNotifiables;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class BookingConfirmationService
{
    public const DEFAULT_COMPANY_CONFIRMATION_SLA_MINUTES = 15;

    public function __construct(
        private readonly OrderStateService $orderStateService,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function confirmByTechnician(Order $order, User $actor, ?string $note = null): Order
    {
        $technician = $actor->technician;
        if ($technician === null || (int) $order->technician_id !== (int) $technician->getKey()) {
            throw new AuthorizationException('Only the assigned technician can confirm this booking.');
        }

        return $this->confirm($order, $actor, BookingConfirmedByRole::Technician, $note ?? 'booking_confirmed_by_technician');
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function confirmByCompany(Order $order, User $actor, ?string $note = null): Order
    {
        if (! $actor->isCompanyUser()) {
            throw new AuthorizationException('Only company staff can confirm this booking on behalf of the technician.');
        }

        return $this->confirm($order, $actor, BookingConfirmedByRole::Company, $note ?? 'booking_confirmed_by_company');
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function escalateToCompany(Order $order, User $actor, string $reason): Order
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('orders.confirmation.escalation_reason_required'),
            ]);
        }

        $result = DB::transaction(function () use ($order, $actor, $reason): array {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $this->assertAwaitingConfirmation($locked);

            $technician = $actor->technician;
            if ($technician === null || (int) $locked->technician_id !== (int) $technician->getKey()) {
                throw new AuthorizationException('Only the assigned technician can escalate this booking.');
            }

            if ($locked->confirmation_state === BookingConfirmationState::EscalatedToCompany
                && $locked->escalation_status === BookingEscalationStatus::PendingCompany) {
                $fresh = $locked->fresh([
                    'confirmedBy',
                    'customer.user',
                    'technician.user',
                    'company',
                ]) ?? $locked;

                return ['order' => $fresh, 'notify' => false];
            }

            $now = now();
            $locked->forceFill([
                'confirmation_state' => BookingConfirmationState::EscalatedToCompany,
                'escalated_at' => $locked->escalated_at ?? $now,
                'escalation_reason' => $reason,
                'escalation_status' => BookingEscalationStatus::PendingCompany,
                'escalation_handled_at' => null,
            ])->save();

            $this->orderStateService->recordNote(
                $locked,
                $actor,
                'booking_escalated_to_company',
                $reason,
            );

            $fresh = $locked->fresh([
                'confirmedBy',
                'customer.user',
                'technician.user',
                'company',
            ]) ?? $locked;

            return ['order' => $fresh, 'notify' => true];
        });

        if ($result['notify'] === true) {
            $this->afterCommit(function () use ($result): void {
                /** @var Order $fresh */
                $fresh = $result['order']->fresh([
                    'confirmedBy',
                    'customer.user',
                    'technician.user',
                    'company',
                ]) ?? $result['order'];

                event(new BookingEscalatedToCompany($fresh));

                $companyRecipients = CompanyNotifiables::orderViewers($fresh);
                if ($companyRecipients->isNotEmpty()) {
                    Notification::send($companyRecipients, new BookingEscalatedToCompanyNotification($fresh));
                }

                $customerUser = $fresh->customer?->user;
                if ($customerUser instanceof User) {
                    Notification::send($customerUser, new OrderAwaitingCompanyConfirmation($fresh));
                }
            });
        }

        return $result['order'];
    }

    /**
     * Escalate to platform only after the company processing deadline is exceeded.
     * Technician response deadline only alerts the company (via TechnicianSlaService).
     *
     * @return int Number of newly platform-escalated orders
     */
    public function escalateOverdueToPlatform(?CarbonInterface $now = null): int
    {
        $now = $now ?? now();
        $count = 0;

        $candidates = Order::query()
            ->with('company')
            ->where('status', OrderStatus::Assigned->value)
            ->where('inspection_payment_status', PaymentStatus::Paid->value)
            ->whereNull('accepted_at')
            ->whereNotNull('technician_id')
            ->whereNull('platform_escalated_at')
            ->where(function ($query): void {
                $query->where('confirmation_state', BookingConfirmationState::EscalatedToCompany->value)
                    ->orWhereNotNull('accept_sla_breached_at');
            })
            ->cursor();

        foreach ($candidates as $order) {
            /** @var Order $order */
            if (! $this->isCompanyProcessingLate($order, $now)) {
                continue;
            }

            $escalated = DB::transaction(function () use ($order, $now): ?Order {
                /** @var Order|null $locked */
                $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();
                if ($locked === null || $locked->accepted_at !== null || $locked->platform_escalated_at !== null) {
                    return null;
                }

                if (! $this->isCompanyProcessingLate($locked, $now)) {
                    return null;
                }

                $locked->forceFill([
                    'platform_escalated_at' => $now,
                    'escalation_status' => BookingEscalationStatus::EscalatedToPlatform,
                    'confirmation_state' => $locked->confirmation_state
                        ?? BookingConfirmationState::AwaitingTechnician,
                ])->save();

                $this->orderStateService->recordNote(
                    $locked,
                    null,
                    'booking_escalated_to_platform',
                    'company_processing_deadline_exceeded',
                );

                return $locked->fresh(['company', 'customer.user', 'technician.user']) ?? $locked;
            });

            if ($escalated === null) {
                continue;
            }

            $this->afterCommit(function () use ($escalated): void {
                $fresh = $escalated->fresh(['company', 'customer.user', 'technician.user']) ?? $escalated;
                event(new BookingEscalatedToPlatform($fresh));

                $platformAdmins = User::query()
                    ->where('type', UserType::PlatformAdmin)
                    ->where('status', UserStatus::Active)
                    ->get();

                if ($platformAdmins->isNotEmpty()) {
                    Notification::send($platformAdmins, new BookingEscalatedToPlatformNotification($fresh));
                }

                $companyRecipients = CompanyNotifiables::orderViewers($fresh);
                if ($companyRecipients->isNotEmpty()) {
                    Notification::send($companyRecipients, new BookingEscalatedToPlatformNotification($fresh));
                }
            });

            $count++;
        }

        return $count;
    }

    public function companyConfirmationSlaMinutes(?Company $company = null): int
    {
        $default = self::DEFAULT_COMPANY_CONFIRMATION_SLA_MINUTES;

        if ($company !== null) {
            $value = (int) $this->settings->getForCompany('company_confirmation_sla_minutes', $company, $default);
        } else {
            $value = (int) $this->settings->getGlobal('company_confirmation_sla_minutes', $default);
        }

        return max(1, $value);
    }

    public function companyConfirmationSlaMinutesForOrder(Order $order): int
    {
        $company = $order->relationLoaded('company')
            ? $order->company
            : $order->company()->first();

        return $this->companyConfirmationSlaMinutes($company);
    }

    public function isCompanyProcessingLate(Order $order, ?CarbonInterface $now = null): bool
    {
        if ($order->accepted_at !== null || $order->status !== OrderStatus::Assigned) {
            return false;
        }

        $anchor = $this->companyProcessingAnchor($order);
        if ($anchor === null) {
            return false;
        }

        $now = $now ?? now();
        $slaMinutes = $this->companyConfirmationSlaMinutesForOrder($order);

        return $anchor->lte($now->copy()->subMinutes($slaMinutes));
    }

    public function isAwaitingTechnicianResponse(Order $order): bool
    {
        if ($order->status !== OrderStatus::Assigned
            || $order->accepted_at !== null
            || $order->technician_id === null
            || $order->inspection_payment_status !== PaymentStatus::Paid) {
            return false;
        }

        // Stop sound/alert state as soon as the booking is confirmed or referred to company.
        if ($order->confirmation_state === BookingConfirmationState::Confirmed
            || $order->confirmation_state === BookingConfirmationState::EscalatedToCompany) {
            return false;
        }

        return true;
    }

    public function isEscalatedToCompany(Order $order): bool
    {
        return $order->status === OrderStatus::Assigned
            && $order->accepted_at === null
            && $order->confirmation_state === BookingConfirmationState::EscalatedToCompany;
    }

    public function waitingSeconds(Order $order, ?CarbonInterface $now = null): ?int
    {
        if ($order->assigned_at === null) {
            return null;
        }

        if ($order->accepted_at !== null) {
            return max(0, $order->assigned_at->diffInSeconds($order->accepted_at));
        }

        $now = $now ?? now();

        return max(0, $order->assigned_at->diffInSeconds($now));
    }

    /**
     * @throws ValidationException
     */
    private function confirm(Order $order, User $actor, BookingConfirmedByRole $role, string $note): Order
    {
        $result = DB::transaction(function () use ($order, $actor, $role, $note): array {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === OrderStatus::Accepted && $locked->accepted_at !== null) {
                $fresh = $locked->fresh([
                    'confirmedBy',
                    'customer.user',
                    'technician.user',
                    'company',
                    'statusHistories.changedBy',
                ]) ?? $locked;

                return ['order' => $fresh, 'notify' => false, 'role' => $role];
            }

            $this->assertAwaitingConfirmation($locked);

            $now = now();
            $responseSeconds = $locked->assigned_at !== null
                ? max(0, $locked->assigned_at->diffInSeconds($now))
                : null;

            $wasEscalated = $locked->confirmation_state === BookingConfirmationState::EscalatedToCompany
                || in_array($locked->escalation_status, [
                    BookingEscalationStatus::PendingCompany,
                    BookingEscalationStatus::EscalatedToPlatform,
                ], true);

            $locked->forceFill([
                'confirmation_state' => BookingConfirmationState::Confirmed,
                'confirmed_by_user_id' => $actor->getKey(),
                'confirmed_by_role' => $role,
                'confirmation_response_seconds' => $responseSeconds,
                'escalation_status' => $wasEscalated
                    ? BookingEscalationStatus::Resolved
                    : ($locked->escalation_status ?? BookingEscalationStatus::None),
                'escalation_handled_at' => $wasEscalated ? $now : $locked->escalation_handled_at,
            ])->save();

            $this->orderStateService->transition(
                $locked,
                OrderStatus::Accepted,
                $actor,
                $note,
            );

            $fresh = $locked->fresh([
                'confirmedBy',
                'customer.user',
                'technician.user',
                'company',
                'statusHistories.changedBy',
            ]) ?? $locked;

            return ['order' => $fresh, 'notify' => true, 'role' => $role];
        });

        if ($result['notify'] === true) {
            $this->afterCommit(function () use ($result): void {
                /** @var Order $fresh */
                $fresh = $result['order']->fresh([
                    'confirmedBy',
                    'customer.user',
                    'technician.user',
                    'company',
                    'statusHistories.changedBy',
                ]) ?? $result['order'];

                event(new BookingConfirmed($fresh, $result['role']));
            });
        }

        return $result['order'];
    }

    private function companyProcessingAnchor(Order $order): ?CarbonInterface
    {
        if ($order->confirmation_state === BookingConfirmationState::EscalatedToCompany
            && $order->escalated_at !== null) {
            return $order->escalated_at;
        }

        // After technician response deadline breach, company is expected to act.
        return $order->accept_sla_breached_at;
    }

    /**
     * @throws ValidationException
     */
    private function assertAwaitingConfirmation(Order $order): void
    {
        if ($order->inspection_payment_status !== PaymentStatus::Paid) {
            throw ValidationException::withMessages([
                'order' => __('orders.confirmation.inspection_not_paid'),
            ]);
        }

        if ($order->status !== OrderStatus::Assigned || $order->accepted_at !== null) {
            throw ValidationException::withMessages([
                'order' => __('orders.confirmation.not_awaiting'),
            ]);
        }

        if ($order->technician_id === null) {
            throw ValidationException::withMessages([
                'order' => __('orders.confirmation.no_technician'),
            ]);
        }
    }

    private function afterCommit(callable $callback): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($callback);

            return;
        }

        $callback();
    }
}

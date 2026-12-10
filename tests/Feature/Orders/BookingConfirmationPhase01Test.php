<?php

namespace Tests\Feature\Orders;

use App\Enums\BookingConfirmationState;
use App\Enums\BookingConfirmedByRole;
use App\Enums\BookingEscalationStatus;
use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\SettingValueType;
use App\Enums\SubscriptionStatus;
use App\Enums\TechnicianReviewStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Events\BookingConfirmed;
use App\Events\BookingEscalatedToCompany;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceCategory;
use App\Models\Technician;
use App\Models\User;
use App\Notifications\OrderAssignedToTechnician;
use App\Notifications\OrderAwaitingCompanyConfirmation;
use App\Notifications\OrderStatusForCustomer;
use App\Services\Orders\BookingConfirmationService;
use App\Services\Payments\PaymentProcessingService;
use App\Services\Settings\SettingsService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingConfirmationPhase01Test extends TestCase
{
    use RefreshDatabase;

    private function grantCompanyPermissions(User $user, Company $company, array $keys): void
    {
        $permissionIds = Permission::query()
            ->whereIn('key', $keys)
            ->pluck('id')
            ->all();

        $role = Role::factory()->create([
            'company_id' => $company->getKey(),
        ]);
        $role->permissions()->sync($permissionIds);
        $user->roles()->attach($role->getKey(), ['company_id' => $company->getKey()]);
    }

    /**
     * @return array{
     *     company: Company,
     *     category: ServiceCategory,
     *     technician: Technician,
     *     technicianUser: User,
     *     companyUser: User,
     *     customer: Customer,
     *     address: CustomerAddress,
     *     order: Order
     * }
     */
    private function seedAssignedOrder(): array
    {
        $this->seed(PermissionSeeder::class);

        $company = Company::factory()->create([
            'status' => CompanyStatus::Active,
            'subscription_status' => SubscriptionStatus::Active,
        ]);

        $category = ServiceCategory::factory()->create(['is_active' => true]);

        $technicianUser = User::factory()->technician()->create(['status' => UserStatus::Active]);
        $technician = Technician::factory()->create([
            'company_id' => $company->getKey(),
            'user_id' => $technicianUser->getKey(),
            'review_status' => TechnicianReviewStatus::Approved,
            'is_active' => true,
            'is_accepting_orders' => true,
        ]);

        $companyUser = User::factory()->companyUser()->create(['status' => UserStatus::Active]);
        CompanyMember::query()->create([
            'company_id' => $company->getKey(),
            'user_id' => $companyUser->getKey(),
            'status' => CompanyMemberStatus::Active,
            'joined_at' => now(),
        ]);
        $this->grantCompanyPermissions($companyUser, $company, ['orders.view', 'orders.manage']);

        $customerUser = User::factory()->customer()->create(['status' => UserStatus::Active]);
        $customer = Customer::factory()->create(['user_id' => $customerUser->getKey()]);
        $address = CustomerAddress::factory()->create(['customer_id' => $customer->getKey()]);

        $order = Order::factory()->create([
            'company_id' => $company->getKey(),
            'customer_id' => $customer->getKey(),
            'customer_address_id' => $address->getKey(),
            'technician_id' => $technician->getKey(),
            'service_category_id' => $category->getKey(),
            'status' => OrderStatus::Assigned,
            'inspection_payment_status' => PaymentStatus::Paid,
            'assigned_at' => now()->subMinutes(2),
            'accepted_at' => null,
            'confirmation_state' => BookingConfirmationState::AwaitingTechnician,
            'escalation_status' => BookingEscalationStatus::None,
            'queue_position' => 1,
        ]);

        return compact(
            'company',
            'category',
            'technician',
            'technicianUser',
            'companyUser',
            'customer',
            'address',
            'order',
        );
    }

    public function test_awaiting_confirmation_list_returns_200_when_empty(): void
    {
        $ctx = $this->seedAssignedOrder();
        $ctx['order']->forceFill([
            'status' => OrderStatus::Accepted,
            'accepted_at' => now(),
            'confirmation_state' => BookingConfirmationState::Confirmed,
        ])->save();

        Sanctum::actingAs($ctx['technicianUser']);

        $this->getJson('/api/v1/technician/orders/awaiting-confirmation')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('awaiting_technician_response', false)
            ->assertJsonPath('orders', []);
    }

    public function test_awaiting_confirmation_list_includes_assigned_unconfirmed_orders(): void
    {
        $ctx = $this->seedAssignedOrder();
        Sanctum::actingAs($ctx['technicianUser']);

        $response = $this->getJson('/api/v1/technician/orders/awaiting-confirmation')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('awaiting_technician_response', true)
            ->assertJsonPath('orders.0.id', $ctx['order']->getKey())
            ->assertJsonPath('orders.0.status', 'assigned')
            ->assertJsonPath('orders.0.can_accept', true)
            ->assertJsonPath('orders.0.can_escalate_to_company', true)
            ->assertJsonPath('orders.0.awaiting_technician_response', true)
            ->assertJsonPath('orders.0.confirmation.state', 'awaiting_technician');

        $this->assertIsInt($response->json('orders.0.confirmation.waiting_seconds'));
        $this->assertIsInt($response->json('orders.0.confirmation.response_deadline_minutes'));
        $this->assertNotEmpty($response->json('orders.0.confirmation.response_deadline_at'));
        $this->assertIsInt($response->json('orders.0.confirmation.company_processing_deadline_minutes'));

        // Escalated bookings leave the sound-alert list.
        $this->postJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/escalate-to-company', [
            'reason' => 'Overlapping emergency job',
        ])->assertOk();

        $this->getJson('/api/v1/technician/orders/awaiting-confirmation')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('awaiting_technician_response', false)
            ->assertJsonPath('orders', []);
    }

    public function test_technician_can_confirm_booking_and_records_identity(): void
    {
        $ctx = $this->seedAssignedOrder();
        Sanctum::actingAs($ctx['technicianUser']);

        $this->postJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/confirm')
            ->assertOk()
            ->assertJsonPath('order.status', 'accepted')
            ->assertJsonPath('order.confirmation.state', 'confirmed')
            ->assertJsonPath('order.confirmation.confirmed_by_role', 'technician')
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonPath('order.can_accept', false)
            ->assertJsonPath('order.can_escalate_to_company', false);

        $order = $ctx['order']->fresh();
        $this->assertSame(OrderStatus::Accepted, $order->status);
        $this->assertSame(BookingConfirmationState::Confirmed, $order->confirmation_state);
        $this->assertSame(BookingConfirmedByRole::Technician, $order->confirmed_by_role);
        $this->assertSame($ctx['technicianUser']->getKey(), $order->confirmed_by_user_id);
        $this->assertNotNull($order->accepted_at);
        $this->assertNotNull($order->confirmation_response_seconds);
    }

    public function test_status_api_cannot_bypass_confirmation_or_cancel_while_awaiting(): void
    {
        $ctx = $this->seedAssignedOrder();
        Sanctum::actingAs($ctx['technicianUser']);

        $this->patchJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/status', [
            'status' => 'accepted',
        ])->assertStatus(422);

        $this->patchJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/status', [
            'status' => 'cancelled',
        ])->assertStatus(422);

        $this->assertSame(OrderStatus::Assigned, $ctx['order']->fresh()->status);
        $this->assertTrue(app(BookingConfirmationService::class)->isAwaitingTechnicianResponse($ctx['order']->fresh()));
    }

    public function test_technician_can_escalate_to_company_and_sound_flag_stops(): void
    {
        Notification::fake();
        $ctx = $this->seedAssignedOrder();
        Sanctum::actingAs($ctx['technicianUser']);

        $this->postJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/escalate-to-company', [
            'reason' => 'Overlapping emergency job',
        ])
            ->assertOk()
            ->assertJsonPath('order.status', 'assigned')
            ->assertJsonPath('order.confirmation.state', 'escalated_to_company')
            ->assertJsonPath('order.confirmation.escalation_status', 'pending_company')
            ->assertJsonPath('order.confirmation.escalation_reason', 'Overlapping emergency job')
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonPath('order.can_escalate_to_company', false);

        $order = $ctx['order']->fresh();
        $this->assertSame($ctx['technician']->getKey(), $order->technician_id);
        $this->assertFalse(app(BookingConfirmationService::class)->isAwaitingTechnicianResponse($order));
    }

    public function test_customer_never_sees_internal_escalation_reason_via_api(): void
    {
        Notification::fake();
        $ctx = $this->seedAssignedOrder();
        $customerUser = $ctx['customer']->user;
        $this->assertNotNull($customerUser);

        Sanctum::actingAs($ctx['technicianUser']);
        $this->postJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/escalate-to-company', [
            'reason' => 'Overlapping emergency job',
        ])->assertOk();

        Sanctum::actingAs($customerUser);
        $response = $this->getJson('/api/v1/customer/orders/'.$ctx['order']->getKey())
            ->assertOk()
            ->assertJsonPath('order.confirmation.state', 'escalated_to_company')
            ->assertJsonPath('order.confirmation.escalation_status', 'pending_company')
            ->assertJsonPath('order.confirmation.escalation_reason', null)
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonMissingPath('order.confirmation.confirmed_by');

        $histories = collect($response->json('order.status_histories') ?? []);
        foreach ($histories as $history) {
            $note = (string) ($history['note'] ?? '');
            $this->assertStringNotContainsString(
                'Overlapping emergency job',
                $note,
                'Customer status history must not expose the internal escalation reason.',
            );
        }

        $payload = (new BookingEscalatedToCompany($ctx['order']->fresh()))->broadcastWith();
        $this->assertArrayNotHasKey('escalation_reason', $payload);
    }

    public function test_customer_contract_uses_trusted_paid_fields_and_root_confirmed_by(): void
    {
        Notification::fake();
        Event::fake([BookingConfirmed::class, BookingEscalatedToCompany::class]);

        $ctx = $this->seedAssignedOrder();
        $customerUser = $ctx['customer']->user;
        $this->assertNotNull($customerUser);

        Payment::query()->create([
            'order_id' => $ctx['order']->getKey(),
            'customer_id' => $ctx['customer']->getKey(),
            'company_id' => $ctx['company']->getKey(),
            'payment_type' => PaymentType::InspectionFee,
            'payment_status' => PaymentStatus::Paid,
            'provider' => 'fake',
            'amount' => $ctx['order']->inspection_fee,
            'currency' => 'KWD',
            'paid_at' => now(),
        ]);
        $ctx['order']->forceFill(['inspection_paid_at' => now()])->save();

        Sanctum::actingAs($customerUser);

        // awaiting_technician — customer must not use sound flag; payment via trusted fields only.
        $awaiting = $this->getJson('/api/v1/customer/orders/'.$ctx['order']->getKey())
            ->assertOk()
            ->assertJsonPath('order.inspection_payment_status', 'paid')
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonPath('order.confirmation.state', 'awaiting_technician')
            ->assertJsonPath('order.confirmed_by', null)
            ->assertJsonMissingPath('order.confirmation.confirmed_by');

        $this->assertNotNull($awaiting->json('order.inspection_paid_at'));
        $payments = collect($awaiting->json('order.payments') ?? []);
        $this->assertTrue(
            $payments->contains(
                static fn (array $payment): bool => ($payment['payment_type'] ?? null) === 'inspection_fee'
                    && ($payment['payment_status'] ?? null) === 'paid'
            ),
            'Customer order must expose a paid inspection_fee payment row.',
        );

        Sanctum::actingAs($ctx['technicianUser']);
        $this->postJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/escalate-to-company', [
            'reason' => 'Internal capacity conflict',
        ])->assertOk();

        Event::assertDispatched(BookingEscalatedToCompany::class, function (BookingEscalatedToCompany $event) use ($ctx): bool {
            $names = array_map(static fn ($channel): string => $channel->name, $event->broadcastOn());

            return in_array('private-customer.'.$ctx['customer']->getKey(), $names, true)
                && in_array('private-order.'.$ctx['order']->getKey(), $names, true)
                && $event->broadcastAs() === 'booking.escalated-to-company'
                && ! array_key_exists('escalation_reason', $event->broadcastWith());
        });

        Notification::assertSentTo($customerUser, OrderAwaitingCompanyConfirmation::class, function ($notification) use ($customerUser): bool {
            $fcm = $notification->toFcm($customerUser);

            return ($fcm['data']['type'] ?? null) === 'booking_awaiting_company_confirmation'
                && ! array_key_exists('escalation_reason', $fcm['data']);
        });

        Sanctum::actingAs($customerUser);
        $this->getJson('/api/v1/customer/orders/'.$ctx['order']->getKey())
            ->assertOk()
            ->assertJsonPath('order.confirmation.state', 'escalated_to_company')
            ->assertJsonPath('order.confirmation.escalation_reason', null)
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonPath('order.inspection_payment_status', 'paid');

        Sanctum::actingAs($ctx['technicianUser']);
        Notification::fake();
        Event::fake([BookingConfirmed::class]);

        $this->postJson('/api/v1/technician/orders/'.$ctx['order']->getKey().'/confirm')
            ->assertOk()
            ->assertJsonPath('order.confirmed_by.id', $ctx['technicianUser']->getKey())
            ->assertJsonPath('order.confirmed_by.role', 'technician')
            ->assertJsonMissingPath('order.confirmation.confirmed_by');

        Event::assertDispatched(BookingConfirmed::class, function (BookingConfirmed $event) use ($ctx): bool {
            $names = array_map(static fn ($channel): string => $channel->name, $event->broadcastOn());

            return in_array('private-customer.'.$ctx['customer']->getKey(), $names, true)
                && in_array('private-order.'.$ctx['order']->getKey(), $names, true)
                && $event->broadcastAs() === 'booking.confirmed';
        });

        Notification::assertSentTo($customerUser, OrderStatusForCustomer::class, function ($notification) use ($customerUser): bool {
            $fcm = $notification->toFcm($customerUser);

            return ($fcm['data']['type'] ?? null) === 'order_status'
                && ($fcm['data']['new_status'] ?? null) === 'accepted';
        });

        Sanctum::actingAs($customerUser);
        $this->getJson('/api/v1/customer/orders/'.$ctx['order']->getKey())
            ->assertOk()
            ->assertJsonPath('order.confirmation.state', 'confirmed')
            ->assertJsonPath('order.confirmed_by.id', $ctx['technicianUser']->getKey())
            ->assertJsonPath('order.confirmed_by.role', 'technician')
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonMissingPath('order.confirmation.confirmed_by')
            ->assertJsonPath('order.inspection_payment_status', 'paid');
    }

    public function test_company_can_confirm_on_behalf_of_technician_and_stops_awaiting_flag(): void
    {
        $ctx = $this->seedAssignedOrder();

        $this->actingAs($ctx['companyUser'])
            ->post(route('company.orders.confirm-booking', $ctx['order']))
            ->assertRedirect(route('company.orders.show', $ctx['order']));

        $order = $ctx['order']->fresh();
        $this->assertSame(OrderStatus::Accepted, $order->status);
        $this->assertSame(BookingConfirmedByRole::Company, $order->confirmed_by_role);
        $this->assertSame($ctx['companyUser']->getKey(), $order->confirmed_by_user_id);
        $this->assertFalse(app(BookingConfirmationService::class)->isAwaitingTechnicianResponse($order));
    }

    public function test_platform_confirm_route_is_removed(): void
    {
        $this->assertFalse(
            collect(Route::getRoutes())->contains(
                static fn ($route): bool => $route->getName() === 'platform.orders.confirm-booking'
            )
        );
    }

    public function test_technician_timeout_alerts_company_without_platform_escalation(): void
    {
        Notification::fake();
        $ctx = $this->seedAssignedOrder();

        User::factory()->create([
            'type' => UserType::PlatformAdmin,
            'status' => UserStatus::Active,
        ]);

        app(SettingsService::class)->setGlobal(
            'technician_accept_sla_minutes',
            1,
            SettingValueType::Number,
            'orders',
            'Accept SLA',
        );
        app(SettingsService::class)->setGlobal(
            'company_confirmation_sla_minutes',
            30,
            SettingValueType::Number,
            'orders',
            'Company SLA',
        );

        $ctx['order']->forceFill([
            'assigned_at' => now()->subMinutes(10),
            'accept_sla_breached_at' => null,
            'platform_escalated_at' => null,
        ])->save();

        $this->artisan('orders:detect-technician-delays')->assertSuccessful();

        $order = $ctx['order']->fresh();
        $this->assertNotNull($order->accept_sla_breached_at);
        $this->assertNull($order->platform_escalated_at);
    }

    public function test_company_processing_timeout_escalates_to_platform_once(): void
    {
        Notification::fake();
        $ctx = $this->seedAssignedOrder();

        User::factory()->create([
            'type' => UserType::PlatformAdmin,
            'status' => UserStatus::Active,
        ]);

        app(SettingsService::class)->setGlobal(
            'company_confirmation_sla_minutes',
            5,
            SettingValueType::Number,
            'orders',
            'Company SLA',
        );

        $ctx['order']->forceFill([
            'confirmation_state' => BookingConfirmationState::EscalatedToCompany,
            'escalation_status' => BookingEscalationStatus::PendingCompany,
            'escalated_at' => now()->subMinutes(20),
            'accept_sla_breached_at' => now()->subMinutes(30),
            'platform_escalated_at' => null,
        ])->save();

        $this->artisan('orders:detect-technician-delays')->assertSuccessful();

        $order = $ctx['order']->fresh();
        $this->assertNotNull($order->platform_escalated_at);
        $this->assertSame(BookingEscalationStatus::EscalatedToPlatform, $order->escalation_status);

        $firstEscalatedAt = $order->platform_escalated_at->toIso8601String();
        $this->artisan('orders:detect-technician-delays')->assertSuccessful();
        $this->assertSame($firstEscalatedAt, $ctx['order']->fresh()->platform_escalated_at?->toIso8601String());
    }

    public function test_duplicate_inspection_payment_does_not_reenqueue_or_renotify(): void
    {
        Notification::fake();
        $ctx = $this->seedAssignedOrder();

        $order = $ctx['order'];
        $order->forceFill([
            'status' => OrderStatus::PendingPayment,
            'inspection_payment_status' => PaymentStatus::Pending,
            'assigned_at' => null,
            'accepted_at' => null,
            'confirmation_state' => null,
            'queue_position' => null,
        ])->save();

        $payment = Payment::query()->create([
            'order_id' => $order->getKey(),
            'customer_id' => $order->customer_id,
            'company_id' => $order->company_id,
            'payment_type' => PaymentType::InspectionFee,
            'payment_status' => PaymentStatus::Pending,
            'provider' => 'fake',
            'amount' => $order->inspection_fee,
            'currency' => 'KWD',
        ]);

        $service = app(PaymentProcessingService::class);
        $service->markPaymentPaid($payment);
        $first = $order->fresh();

        $this->assertSame(OrderStatus::Assigned, $first->status);
        $this->assertSame(1, (int) $first->queue_position);
        Notification::assertSentTo($ctx['technicianUser'], OrderAssignedToTechnician::class);

        Notification::fake();
        $service->markPaymentPaid($payment->fresh());
        $second = $order->fresh();

        $this->assertSame(1, (int) $second->queue_position);
        $this->assertSame($first->assigned_at?->toIso8601String(), $second->assigned_at?->toIso8601String());
        Notification::assertNothingSent();
    }

    public function test_legacy_completed_orders_remain_unaffected_by_confirmation_fields(): void
    {
        $ctx = $this->seedAssignedOrder();
        $ctx['order']->forceFill([
            'status' => OrderStatus::Completed,
            'accepted_at' => now()->subDay(),
            'completed_at' => now()->subHour(),
            'confirmation_state' => null,
            'confirmed_by_user_id' => null,
            'confirmed_by_role' => null,
            'escalation_status' => null,
        ])->save();

        $order = $ctx['order']->fresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertNull($order->confirmation_state);
        $this->assertFalse(app(BookingConfirmationService::class)->isAwaitingTechnicianResponse($order));
    }

    public function test_concurrent_confirm_and_escalate_only_one_wins(): void
    {
        $ctx = $this->seedAssignedOrder();
        $service = app(BookingConfirmationService::class);

        $confirmed = $service->confirmByTechnician($ctx['order'], $ctx['technicianUser']);
        $this->assertSame(BookingConfirmationState::Confirmed, $confirmed->confirmation_state);

        try {
            $service->escalateToCompany($ctx['order']->fresh(), $ctx['technicianUser'], 'Too late');
            $this->fail('Expected escalation to fail after confirmation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order', $e->errors());
        }

        $order = $ctx['order']->fresh();
        $this->assertSame(OrderStatus::Accepted, $order->status);
        $this->assertNull($order->escalated_at);
    }

    public function test_company_isolation_blocks_foreign_confirm(): void
    {
        $ctx = $this->seedAssignedOrder();

        $otherCompany = Company::factory()->create([
            'status' => CompanyStatus::Active,
            'subscription_status' => SubscriptionStatus::Active,
        ]);
        $otherUser = User::factory()->companyUser()->create(['status' => UserStatus::Active]);
        CompanyMember::query()->create([
            'company_id' => $otherCompany->getKey(),
            'user_id' => $otherUser->getKey(),
            'status' => CompanyMemberStatus::Active,
            'joined_at' => now(),
        ]);
        $this->grantCompanyPermissions($otherUser, $otherCompany, ['orders.view', 'orders.manage']);

        $response = $this->actingAs($otherUser)
            ->post(route('company.orders.confirm-booking', $ctx['order']));

        $this->assertTrue(
            in_array($response->status(), [403, 404], true),
            'Expected 403/404 for cross-company confirm, got '.$response->status(),
        );

        $this->assertSame(OrderStatus::Assigned, $ctx['order']->fresh()->status);
    }
}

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
use App\Services\Orders\BookingConfirmationService;
use App\Services\Payments\PaymentProcessingService;
use App\Services\Settings\SettingsService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertJsonPath('order.awaiting_technician_response', false)
            ->assertJsonPath('order.can_escalate_to_company', false);

        $order = $ctx['order']->fresh();
        $this->assertSame($ctx['technician']->getKey(), $order->technician_id);
        $this->assertFalse(app(BookingConfirmationService::class)->isAwaitingTechnicianResponse($order));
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

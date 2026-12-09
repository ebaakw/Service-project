<?php

namespace Tests\Feature\Api\Technician;

use App\Enums\CompanyStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TechnicianReviewStatus;
use App\Enums\UserStatus;
use App\Http\Requests\Api\V1\Technician\ListOrdersRequest;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\ServiceCategory;
use App\Models\Technician;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TechnicianOrderListFilterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     company: Company,
     *     category: ServiceCategory,
     *     technician: Technician,
     *     technicianUser: User,
     *     customer: Customer,
     *     address: CustomerAddress
     * }
     */
    private function seedContext(): array
    {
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
        ]);

        $customerUser = User::factory()->customer()->create(['status' => UserStatus::Active]);
        $customer = Customer::factory()->create(['user_id' => $customerUser->getKey()]);
        $address = CustomerAddress::factory()->create(['customer_id' => $customer->getKey()]);

        return compact('company', 'category', 'technician', 'technicianUser', 'customer', 'address');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(array $ctx, array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'company_id' => $ctx['company']->getKey(),
            'customer_id' => $ctx['customer']->getKey(),
            'customer_address_id' => $ctx['address']->getKey(),
            'technician_id' => $ctx['technician']->getKey(),
            'service_category_id' => $ctx['category']->getKey(),
            'inspection_payment_status' => PaymentStatus::Paid,
        ], $overrides));
    }

    public function test_waiting_scope_includes_accepted_and_excludes_completed_cancelled(): void
    {
        $ctx = $this->seedContext();

        $accepted = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => now()->addHours(2),
            'accepted_at' => now(),
        ]);
        $completed = $this->createOrder($ctx, [
            'status' => OrderStatus::Completed,
            'scheduled_at' => now()->subDay(),
            'completed_at' => now()->subHour(),
        ]);
        $cancelled = $this->createOrder($ctx, [
            'status' => OrderStatus::Cancelled,
            'scheduled_at' => now()->addHour(),
            'cancelled_at' => now(),
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $waiting = $this->getJson('/api/v1/technician/orders?scope=waiting')->assertOk();
        $waitingIds = collect($waiting->json('data'))->pluck('id')->all();

        $this->assertContains($accepted->getKey(), $waitingIds);
        $this->assertNotContains($completed->getKey(), $waitingIds);
        $this->assertNotContains($cancelled->getKey(), $waitingIds);

        $acceptedRow = collect($waiting->json('data'))->firstWhere('id', $accepted->getKey());
        $this->assertSame('accepted', $acceptedRow['status']);
        $this->assertSame('waiting', $acceptedRow['status_group']);

        $completedList = $this->getJson('/api/v1/technician/orders?scope=completed')->assertOk();
        $completedIds = collect($completedList->json('data'))->pluck('id')->all();

        $this->assertContains($completed->getKey(), $completedIds);
        $this->assertNotContains($accepted->getKey(), $completedIds);
        $this->assertNotContains($cancelled->getKey(), $completedIds);

        $this->assertArrayHasKey('links', $waiting->json());
        $this->assertArrayHasKey('meta', $waiting->json());
        $this->assertSame(ListOrdersRequest::DEFAULT_PER_PAGE, $waiting->json('meta.per_page'));
    }

    public function test_waiting_orders_sorted_by_scheduled_at_ascending_nulls_last(): void
    {
        $ctx = $this->seedContext();

        $later = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => now()->addHours(5),
        ]);
        $earlier = $this->createOrder($ctx, [
            'status' => OrderStatus::Assigned,
            'scheduled_at' => now()->addHour(),
        ]);
        $noSchedule = $this->createOrder($ctx, [
            'status' => OrderStatus::Started,
            'scheduled_at' => null,
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $ids = collect(
            $this->getJson('/api/v1/technician/orders?scope=waiting')->assertOk()->json('data')
        )->pluck('id')->all();

        $this->assertSame(
            [(int) $earlier->getKey(), (int) $later->getKey(), (int) $noSchedule->getKey()],
            $ids,
        );
    }

    public function test_completed_orders_sorted_by_completed_at_descending(): void
    {
        $ctx = $this->seedContext();

        $older = $this->createOrder($ctx, [
            'status' => OrderStatus::Completed,
            'completed_at' => now()->subDays(2),
            'scheduled_at' => now()->subDays(3),
        ]);
        $newer = $this->createOrder($ctx, [
            'status' => OrderStatus::Completed,
            'completed_at' => now()->subHour(),
            'scheduled_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $ids = collect(
            $this->getJson('/api/v1/technician/orders?scope=completed')->assertOk()->json('data')
        )->pluck('id')->all();

        $this->assertSame([(int) $newer->getKey(), (int) $older->getKey()], $ids);
    }

    public function test_period_today_filters_scheduled_at_in_app_timezone_and_excludes_null(): void
    {
        config(['app.timezone' => 'Asia/Kuwait']);
        Carbon::setTestNow(Carbon::parse('2026-03-10 15:00:00', 'Asia/Kuwait'));

        $ctx = $this->seedContext();

        $today = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => Carbon::parse('2026-03-10 09:30:00', 'Asia/Kuwait'),
        ]);
        $tomorrow = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => Carbon::parse('2026-03-11 09:30:00', 'Asia/Kuwait'),
        ]);
        $noSchedule = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => null,
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $ids = collect(
            $this->getJson('/api/v1/technician/orders?scope=waiting&period=today')
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();

        $this->assertSame([(int) $today->getKey()], $ids);
        $this->assertNotContains($tomorrow->getKey(), $ids);
        $this->assertNotContains($noSchedule->getKey(), $ids);

        Carbon::setTestNow();
    }

    public function test_period_takes_priority_over_date_from_date_to(): void
    {
        config(['app.timezone' => 'UTC']);
        Carbon::setTestNow(Carbon::parse('2026-03-10 12:00:00', 'UTC'));

        $ctx = $this->seedContext();

        $today = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => Carbon::parse('2026-03-10 08:00:00', 'UTC'),
        ]);
        $inCustomRange = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => Carbon::parse('2026-03-15 08:00:00', 'UTC'),
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $ids = collect(
            $this->getJson('/api/v1/technician/orders?scope=waiting&period=today&date_from=2026-03-14&date_to=2026-03-16')
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();

        $this->assertContains($today->getKey(), $ids);
        $this->assertNotContains($inCustomRange->getKey(), $ids);

        Carbon::setTestNow();
    }

    public function test_date_from_date_to_filter_without_period(): void
    {
        config(['app.timezone' => 'UTC']);

        $ctx = $this->seedContext();

        $inside = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => Carbon::parse('2026-03-12 10:00:00', 'UTC'),
        ]);
        $outside = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'scheduled_at' => Carbon::parse('2026-03-20 10:00:00', 'UTC'),
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $ids = collect(
            $this->getJson('/api/v1/technician/orders?scope=waiting&date_from=2026-03-11&date_to=2026-03-13')
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();

        $this->assertSame([(int) $inside->getKey()], $ids);
        $this->assertNotContains($outside->getKey(), $ids);
    }

    public function test_default_scope_all_returns_pagination_and_mixed_statuses(): void
    {
        $ctx = $this->seedContext();

        $accepted = $this->createOrder($ctx, [
            'status' => OrderStatus::Accepted,
            'queue_position' => 1,
            'assigned_at' => now(),
        ]);
        $completed = $this->createOrder($ctx, [
            'status' => OrderStatus::Completed,
            'completed_at' => now(),
            'queue_position' => null,
        ]);

        Sanctum::actingAs($ctx['technicianUser']);

        $response = $this->getJson('/api/v1/technician/orders')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($accepted->getKey(), $ids);
        $this->assertContains($completed->getKey(), $ids);
        $this->assertSame(1, $response->json('meta.current_page'));
        $this->assertSame(ListOrdersRequest::DEFAULT_PER_PAGE, $response->json('meta.per_page'));
    }

    public function test_per_page_is_capped_and_invalid_scope_rejected(): void
    {
        $ctx = $this->seedContext();
        Sanctum::actingAs($ctx['technicianUser']);

        $this->getJson('/api/v1/technician/orders?per_page=999')
            ->assertStatus(422);

        $this->getJson('/api/v1/technician/orders?scope=cancelled')
            ->assertStatus(422);

        $this->getJson('/api/v1/technician/orders?per_page=5')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 5);
    }
}
